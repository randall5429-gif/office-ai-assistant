<?php

namespace App\Assistant;

use Anthropic\Core\Exceptions\BadRequestException;
use App\Companies\CompanyRecords;
use App\Documents\CompanyFolders;
use App\Documents\DocumentWriter;
use App\Documents\Forms;
use App\Documents\MailMerge;
use App\Forms\FormCompanies;
use App\Forms\FormTemplates;
use App\Forms\PdfRebuilder;
use App\Forms\WordForm;
use App\Jobs\ProcessMergeRun;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\SentLetter;
use App\Models\MergeRun;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Handles new chat messages with Claude: a manual tool loop over the conversation's
 * stored transcript. Every step is saved before the next, so a crash loses at most
 * the call in flight.
 *
 * The transcript is append-only, in API wire format, and replayed unchanged; thinking
 * blocks stay valid across turns (preserved thinking).
 *
 * Preserved thinking binds each thinking block to the model, system prompt and tools it
 * was made with; replaying it after any of them changed is rejected with a 400. So when
 * a new version changes the prompt or tools, an existing conversation's thinking blocks
 * are removed once (alignPrefix), and the conversation then continues append-only.
 */
class Assistant
{
    /**
     * Documents drafted in the current turn, posted together when it ends.
     *
     * @var list<Document>
     */
    private array $drafted = [];

    public function __construct(
        private ClaudeClient $claude,
        private CompanyLookup $lookup,
        private DocumentWriter $documents,
        private OfficeRecords $records,
        private Precedents $precedents = new Precedents,
    ) {}

    public static function tools(): array
    {
        return [[
            'name' => 'lookup_company',
            'description' => 'Get a company\'s record from Superior ComSec: company info (names, registration numbers, dates, contacts, '
                .'resolution basis), registered address, directors and secretaries with their details, and members (shareholders). '
                .'Answers at once from the office\'s copy of ComSec\'s database: every company of every status, with the whole record '
                .'(addresses, tax file no., the resolution basis, current and former directors and secretaries with full personal details, '
                .'members with their current shares by category, cash and otherwise). Copied every day at '.CompanyRecords::scanTimesText().' and on demand; "read_at" says when. '
                .'With refresh true it makes a new copy first (about a minute). Only if there is no copy does it fall back to reading ComSec\'s screens '
                .'on the office AI PC (1-3 minutes). '
                .'Returns {"ok": true, "source": ..., "result": {...}} or {"ok": false, "error": {"kind": ...}} where kind is '
                .'ambiguous (with candidates), not_found, busy, server_unreachable (the ComSec server PC is off), blocked (ComSec shows a window a person must close), worker_offline, timeout or failed.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'company' => [
                        'type' => 'string',
                        'description' => 'Old company number (e.g. 123456-X), 12-digit new registration number, or the company name as given.',
                    ],
                    'details' => [
                        'type' => 'boolean',
                        'description' => 'Only when ComSec\'s screens have to be read (no database copy): true to also open each director, secretary and member for full personal details (slower). The database copy always has full details; pass true.',
                    ],
                    'refresh' => [
                        'type' => 'boolean',
                        'description' => 'true to copy ComSec\'s database again first (about a minute): only when the staff member asks for fresh data or says the record was changed in ComSec since it was copied.',
                    ],
                ],
                'required' => ['company', 'details', 'refresh'],
                'additionalProperties' => false,
            ],
            'strict' => true,
        ], [
            'name' => 'create_document',
            'description' => 'Create a draft document (letter, resolution, invoice, agreement, etc.) as a Word file and a PDF preview, '
                .'and attach both to the chat. You write the full content; this tool only lays it out on A4 with a DRAFT mark and page numbers. '
                .'Call it once per document; to revise a document, call it again with the complete new content. '
                .'Block kinds: "company_header" (the company\'s header at the top of its documents: every line centred, the name bold and a size larger, the registration number bold; '
                .'"COMPANY NAME\\n<new no.> (<old no.>)\\n(Incorporated in Malaysia)"), "title" (centred, bold), "heading" (bold), "paragraph", "centred" (a plain centred line, e.g. a person\'s name and NRIC set on its own in a resolution), "bullet", "numbered" (numbered automatically; '
                .'consecutive numbered blocks form one list), "details" (two columns of label/value rows without lines, e.g. company particulars), '
                .'"table" (ruled; first row is the header), "signatures" (one row per signatory with their lines, e.g. ["NAME", "Director"]; '
                .'laid out two per line, each with space to sign and a signing line), "rule" (a horizontal line across the page), "page_break". '
                .'Use "text" for title/heading/paragraph/centred/bullet/numbered and set it to "" for the others; use "rows" only for '
                .'details/table/signatures and set it to [] for the others. Separate lines inside one block with \\n. In text, **bold** makes bold, '
                .'__underline__ underlines, and [[description]] marks information that is still missing; it is shown highlighted. '
                .'Returns {"ok": true, "document": {"id", "title", "files", "pages", "unresolved": [missing items]}}.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'title' => [
                        'type' => 'string',
                        'description' => 'What the document is, e.g. "Directors\' Resolution - Disposal of Motor Vehicle".',
                    ],
                    'file_name' => [
                        'type' => 'string',
                        'description' => 'What the document is, as a short file name without extension and without the company, '
                            .'e.g. "Directors Resolution - Disposal of Motor Vehicle". The company name is added at the end.',
                    ],
                    'company' => [
                        'type' => 'string',
                        'description' => 'The company the document is for, exactly as in ComSec (e.g. "ABC SDN. BHD."). It ends the file '
                            .'name, as on the reminder letters: "<document> - <COMPANY>". "" for a document not about a company.',
                    ],
                    'set' => [
                        'type' => 'string',
                        'description' => 'The matter of the request this document belongs to, the same for every document you create for it, '
                            .'e.g. "Adoption of Accounts" or "Disposal of Motor Vehicle". The documents of one reply are sent together as one PDF '
                            .'and one zip of the Word files, named after it.',
                    ],
                    // A plain string enum ("none" first): the API rejects an enum with the type
                    // ['string', 'null'] ("Enum value ... does not match declared type").
                    'letterhead' => [
                        'type' => 'string',
                        'enum' => [DocumentWriter::NO_LETTERHEAD, ...DocumentWriter::letterheads()],
                        'description' => '"none" unless the staff member explicitly asks for the Firm A or Firm B letterhead for this document '
                            .'(e.g. "use Firm A letterhead"); then that firm\'s logo, name, registration and address go at the top. '
                            .'Company documents otherwise carry the company\'s own header in the blocks.',
                    ],
                    'blocks' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'kind' => ['type' => 'string', 'enum' => DocumentWriter::KINDS],
                                'text' => ['type' => 'string'],
                                'rows' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'string']]],
                            ],
                            'required' => ['kind', 'text', 'rows'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'required' => ['title', 'file_name', 'company', 'set', 'letterhead', 'blocks'],
                'additionalProperties' => false,
            ],
            'strict' => true,
        ], [
            'name' => 'create_form',
            'description' => 'Fill in a statutory form from the office\'s own form (exact wording and layout), as a Word file and a PDF marked DRAFT, '
                .'and attach both to the chat. Forms: "section_201" = Companies Act 2016 Section 201, the declaration by a person before '
                .'appointment as director (one per new director; paragraphs 4 and 5 on court leave and "Promoter" are struck out). '
                .'Returns {"ok": true, "document": {"id", "title", "files", "pages"}}.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'form' => ['type' => 'string', 'enum' => array_keys(Forms::FORMS)],
                    'set' => [
                        'type' => 'string',
                        'description' => 'The matter of the request, the same as for its other documents (e.g. "Appointment of Director").',
                    ],
                    'company' => ['type' => 'string', 'description' => 'The company name exactly as in ComSec, e.g. "ABC SDN. BHD.".'],
                    'company_no' => [
                        'type' => 'string',
                        'description' => 'The registration number as "<new no.> (<old no.>)", e.g. "202001000001 (100001-A)".',
                    ],
                    'name' => ['type' => 'string', 'description' => 'The person\'s full name exactly as on their IC or passport.'],
                    'id_type' => ['type' => 'string', 'enum' => Forms::ID_TYPES],
                    'id_no' => ['type' => 'string', 'description' => 'The NRIC or passport number exactly as on the document.'],
                    'date' => [
                        'type' => 'string',
                        'description' => 'Date of declaration as "13th October 2026" if the staff member gave it; "" to leave it to be written in by hand.',
                    ],
                ],
                'required' => ['form', 'set', 'company', 'company_no', 'name', 'id_type', 'id_no', 'date'],
                'additionalProperties' => false,
            ],
            'strict' => true,
        ], [
            'name' => 'issue_final',
            'description' => 'Issue final copies of documents already created in this chat: the same content, as Word files and PDFs without '
                .'the DRAFT mark, in three copies marked "Secretary File", "Client\'s Copy" and "Minutes Copy", sent together like new documents '
                .'(the drafts are kept). Only when the staff member asks for final or clean '
                .'copies, or copies without DRAFT. A document that still has [[gaps]] is refused: create it again complete first, then issue that one. '
                .'Each set is also logged as sent to the client today (see sent_letters). '
                .'Returns {"ok": true, "issued": [{"draft_id", "id", "title", "copy"}], "refused": [{"id", "reason"}], "logged_as_sent": [{"id", "company", "matter", "sent_on"}]}.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'document_ids' => [
                        'type' => 'array',
                        'items' => ['type' => 'integer'],
                        'description' => 'The ids of the drafts, from create_document or create_form results (the latest version of each).',
                    ],
                ],
                'required' => ['document_ids'],
                'additionalProperties' => false,
            ],
            'strict' => true,
        ], [
            'name' => 'select_companies',
            'description' => 'Choose active companies (those in the Master Listing) by Master Listing columns, e.g. Type Of Shares "Ordinary" and '
                .'Details Of Shares "Cash/ Otherwise". Matching ignores case, spaces and punctuation; use the values exactly as listed under "values". '
                .'Returns {"ok": true, "count", "companies": [first 40 names], "values": {column: {value: count}}, "columns": [all columns]}.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'filters' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => ['column' => ['type' => 'string'], 'value' => ['type' => 'string']],
                            'required' => ['column', 'value'],
                            'additionalProperties' => false,
                        ],
                        'description' => 'Each a Master Listing column (e.g. "Type Of Shares") and its value; [] for all active companies.',
                    ],
                ],
                'required' => ['filters'],
                'additionalProperties' => false,
            ],
            'strict' => false, // see fill_form
        ], [
            'name' => 'form_data',
            'description' => 'The data a form can be filled from for one company, as fill_form values see it: company, listing (every Master Listing column), '
                .'firm, secretary, members (one per person, with shares.<category>.<cash|otherwise|total>.<units|amount>), directors, share_capital, today. '
                .'Without a full ComSec record it has only company, listing, firm and today (fill_form reads the rest first). Use it to check the paths for a plan.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['company' => ['type' => 'string', 'description' => 'Company name or registration number.']],
                'required' => ['company'],
                'additionalProperties' => false,
            ],
            'strict' => true,
        ], [
            'name' => 'fill_form',
            'description' => 'Fill in Word forms sent in this chat, or a saved form by its name ("template"), (government or other forms, not the office\'s own documents) for one or many companies, '
                .'keeping each form\'s own layout: only the filled text changes, in black. Runs in the background: it reads any missing ComSec records first, '
                .'then sends one message with every company\'s forms in one PDF and one zip, and what is left to fill by hand. '
                .'Each form gets a plan against its outline: "edits" give text for red fields (target "F3", find "") and for paragraphs: added at the end '
                .'(target "P40", find "") or in place of text (target "P41", find "………"); "repeat" copies body blocks once per member or director '
                .'(from "B73", to "B81", for_each "members"; inside, use {member.…}); "remove" drops blocks (e.g. the example\'s other copies). '
                .'Values are text with {path|filter} placeholders: filters upper, lower, title, number, money, date:d/m/Y, english_date, malay_date, '
                .'default:TEXT (when empty or zero), gap:LABEL. A value whose data nobody has becomes a highlighted gap. A value "~~text~~" is that text struck through '
                .'(e.g. find "Secretary", value "~~Secretary~~" where the form says to strike out what does not apply). Every red field outside removed '
                .'blocks needs a value. Returns {"ok": true, "run_id", "companies", "to_read"} or the plan\'s problems.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string', 'description' => 'What is being filled, e.g. "PD 11/2026 share information notice". Names the files. "" with a template: its own.'],
                    'template' => ['type' => 'string', 'description' => 'A saved form\'s name (form_templates), e.g. "PD 11": its Word files and approved plans are used, with forms []. "" to fill the forms sent in this chat.'],
                    'forms' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'attachment_id' => ['type' => 'integer'],
                                'file_name' => ['type' => 'string', 'description' => 'The filled file\'s name without the company, e.g. "Cover PD 11 2026".'],
                                'edits' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => ['target' => ['type' => 'string'], 'find' => ['type' => 'string'], 'value' => ['type' => 'string']],
                                        'required' => ['target', 'find', 'value'],
                                        'additionalProperties' => false,
                                    ],
                                ],
                                'repeat' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'from' => ['type' => 'string'],
                                            'to' => ['type' => 'string'],
                                            'for_each' => ['type' => 'string', 'enum' => ['members', 'directors']],
                                        ],
                                        'required' => ['from', 'to', 'for_each'],
                                        'additionalProperties' => false,
                                    ],
                                ],
                                'remove' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => ['from' => ['type' => 'string'], 'to' => ['type' => 'string']],
                                        'required' => ['from', 'to'],
                                        'additionalProperties' => false,
                                    ],
                                ],
                            ],
                            'required' => ['attachment_id', 'file_name', 'edits', 'repeat', 'remove'],
                            'additionalProperties' => false,
                        ],
                    ],
                    'companies' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Companies by name or registration number; [] to use "filters" instead.',
                    ],
                    'filters' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => ['column' => ['type' => 'string'], 'value' => ['type' => 'string']],
                            'required' => ['column', 'value'],
                            'additionalProperties' => false,
                        ],
                        'description' => 'With companies []: the active companies matching these Master Listing columns, as in select_companies.',
                    ],
                ],
                'required' => ['title', 'forms', 'companies', 'filters'],
                'additionalProperties' => false,
            ],
            // Not strict: with its nested edits, repeats and removals the API's compiled grammar
            // for strict tools grew too large and every request was refused (400).
            // FormCompanies::start and WordForm::check validate the input instead.
            'strict' => false,
        ], [
            'name' => 'form_templates',
            'description' => 'The office\'s saved forms (government and other forms filled before, e.g. "PD 11"): each is the Word files with the fill plan staff approved. '
                .'"list" shows them; fill one with fill_form and its name as template, with nothing sent. '
                .'"save" keeps a form run of this chat (run_id from fill_form) under a name, when the staff member asks ("save this as PD 11") or agrees '
                .'after approving the result; saving a name again replaces it with the new version (e.g. when SSM changes the form). '
                .'Returns {"ok": true, "saved": [...]} for list, {"ok": true, "saved": name, "replaced"} for save.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'action' => ['type' => 'string', 'enum' => ['list', 'save']],
                    'name' => ['type' => 'string', 'description' => 'For save: the name staff use, e.g. "PD 11". "" for list.'],
                    'run_id' => ['type' => 'integer', 'description' => 'For save: the form run to keep. 0 for list.'],
                ],
                'required' => ['action', 'name', 'run_id'],
                'additionalProperties' => false,
            ],
            'strict' => false, // see fill_form
        ], [
            'name' => 'mail_merge',
            'description' => 'One document for every row of a list (D-038): write each letter ONCE with blanks and give the rows; the backend fills them in, so a list of any length '
                .'costs one letter\'s writing and every letter has the same wording. Use it whenever the same document is needed for more than about 5 rows, instead of create_document for each. '
                .'"prepare": stores it and posts a sample of each template and a table of all rows for the staff member to check, and returns {"run_id", "rows", "documents", "per_template", "missing"}. '
                .'"checklist": posts a landscape Word check list of what is missing for staff to fill in and send back: questions and things to collect at the top ("needs", "questions"), details a seller shares asked once per seller ("shared_by", "shared_fields"), then a table per group with only what is missing ("group_titles", "context" columns to show, "extra_columns" to tick). '
                .'"read_checklist": reads a filled check list sent back as a Word file ("attachment_id") into the rows; returns {"updated_rows", "missing", "answers", "row_answers" (each asked field\'s answers with their refs), "unknown_refs"}. '
                .'"update": changes or adds rows by ref (only the changed fields; e.g. details sent as a photo or message, or in parts for a long list), removes rows ("remove": refs) and/or replaces the templates. '
                .'"run": after the staff member approves, makes every document in the background and posts two sets: complete, and needs details. '
                .'"final": issues the final copies of the rows with nothing missing, in the office\'s three copies, in the background, and files them. '
                .'A template is as for create_document (title, file_name, company, blocks), and "for_groups" limits it to rows of those groups ([] for all); "only_if_field" or "unless_field" limits it to rows that have, or do not have, a value in that field (e.g. the hire purchase form only for rows with a "financier"). In any text, {field} is the row\'s value; '
                .'filters as in fill_form, e.g. {selling_price|money}, {selling_price|words} for the amount in words, {date|english_date}, {seller_id|gap:NRIC or company no.}. A blank with no value in a row becomes a highlighted gap. '
                .'A row is an object: "ref" (unique), "group", and its fields. Use the same company details (header, directors) as literal text in the template.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'action' => ['type' => 'string', 'enum' => ['prepare', 'checklist', 'read_checklist', 'update', 'run', 'final']],
                    'attachment_id' => ['type' => 'integer', 'description' => 'For read_checklist: the filled check list sent in this chat.'],
                    'remove' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For update: refs of rows to take out.'],
                    'needs' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For checklist: what to collect, one line each.'],
                    'questions' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For checklist: questions with a box to answer in.'],
                    'context' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For checklist: row fields shown to identify a row, e.g. ["item"].'],
                    'shared_by' => ['type' => 'string', 'description' => 'For checklist: the field rows share details by, e.g. "seller".'],
                    'shared_fields' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For checklist: the fields asked once per seller, e.g. ["seller_id", "seller_address", "owner"].'],
                    'group_titles' => ['type' => 'object', 'description' => 'For checklist: each group\'s heading, in the order wanted.'],
                    'extra_columns' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For checklist: columns to tick, e.g. ["Reg. card"].'],
                    'ask_fields' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'For checklist: a question for each row of some groups, read back and reported in row_answers: [{"field": "continue_paying", "label": "Will continue to pay? (Yes / No)", "groups": ["..."]}].'],
                    'run_id' => ['type' => 'integer', 'description' => 'For update, run and final; 0 for prepare.'],
                    'title' => ['type' => 'string', 'description' => 'For prepare: names the set, e.g. "Purchase of vehicles".'],
                    'templates' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'title' => ['type' => 'string'],
                                'file_name' => ['type' => 'string', 'description' => 'With a blank so files differ, e.g. "{ref} DR Purchase of vehicle".'],
                                'company' => ['type' => 'string'],
                                'for_groups' => ['type' => 'array', 'items' => ['type' => 'string']],
                                'only_if_field' => ['type' => 'string'],
                                'unless_field' => ['type' => 'string'],
                                'blocks' => ['type' => 'array', 'items' => ['type' => 'object']],
                            ],
                            'required' => ['title', 'file_name', 'company', 'for_groups', 'blocks'],
                        ],
                        'description' => 'For prepare, or update to replace them; [] otherwise.',
                    ],
                    'rows' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'For prepare and update; [] otherwise.'],
                ],
                'required' => ['action', 'run_id', 'title', 'templates', 'rows'],
            ],
            'strict' => false, // see fill_form
        ], [
            'name' => 'recreate_in_word',
            'description' => 'Rebuild a PDF form sent in this chat as a Word document that looks the same (D-037), so it can be filled with fill_form and saved '
                .'with form_templates like any Word form. Tables become real Word tables, text stays text, boxes become cells to fill. '
                .'"elements" lists the boxes and pictures that can be left out (e.g. a coloured box at the top right on every page) without building; '
                .'"build" rebuilds it leaving out the given element ids, has Word render it and compares every page with the PDF. '
                .'Returns for build {"ok": true, "attachment_id" (the Word copy, for fill_form), "outline" (as for a Word form), "pages_pdf", "pages_word", '
                .'"similarity" (1.0 identical; removed elements lower it), "pages", "removed", "scanned_pages", "elements"}. '
                .'The Word file and a PDF of each original page beside its rebuilt page are posted for the staff member to check.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'attachment_id' => ['type' => 'integer', 'description' => 'The PDF sent in this chat.'],
                    'action' => ['type' => 'string', 'enum' => ['elements', 'build']],
                    'remove' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For build: element ids to leave out, e.g. ["E1"]; [] for none.'],
                    'name' => ['type' => 'string', 'description' => 'The Word file\'s name, e.g. "PD 11 2026"; "" for the PDF\'s own.'],
                ],
                'required' => ['attachment_id', 'action', 'remove', 'name'],
                'additionalProperties' => false,
            ],
            'strict' => false, // see fill_form
        ], [
            'name' => 'sent_letters',
            'description' => 'The office\'s log of letters sent to clients: each set of final copies, with the company, the matter, the date sent '
                .'and the date it was settled. A set is logged by issue_final. Use it when staff ask what was sent to a company or what is '
                .'still not done, and when they say a letter is done, settled, signed or returned ("#12 done", "ABC bank closure done"). '
                .'Actions: "list" (entries not done and those done in the last 30 days, or every entry of a company); "done" marks ids as '
                .'done on `date` (today when null); "not_done" undoes that; "change_sent_date" sets the date sent to `date`. '
                .'Returns {"ok": true, "today", "not_done", "letters": [{"id", "company", "matter", "documents", "sent_on", "days_out", "done_on", "note"}]} '
                .'or {"ok": true, "updated": [...], "not_done"}.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'action' => ['type' => 'string', 'enum' => ['list', 'done', 'not_done', 'change_sent_date']],
                    'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'The entries\' ids (the #numbers); [] for list.'],
                    'company' => ['type' => ['string', 'null'], 'description' => 'For list: part of a company name, to see everything sent to it; null for all companies.'],
                    'date' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD: the date done, or the date sent for change_sent_date; null for today.'],
                    'note' => ['type' => ['string', 'null'], 'description' => 'For done: a short note staff gave, e.g. "signed copies filed"; else null.'],
                ],
                'required' => ['action', 'ids', 'company', 'date', 'note'],
                'additionalProperties' => false,
            ],
            // Not strict: one more strict tool makes the API's compiled grammar too large; the input is checked in SentLetter::tool.
            'strict' => false,
        ], [
            'name' => 'office_records',
            'description' => 'Read what the AI PC has done and will do: the automatic compliance reminders (FS, AR & BO) sent, held '
                .'or coming up for a company, with recipients, CC and times, and the activity log (Master Listing reads, ComSec lookups, '
                .'documents drafted, reminders). Read-only: it cannot send, change or release anything. Use it to answer questions '
                .'such as "when did you send the reminder for ABC?", "what is due next week?" or "what did you do yesterday?". '
                .'It also gives the progress of form runs (fill_form): each running one and those ended in the last day, with the step '
                .'it is at, a percentage, the companies filled and whether it looks stopped. '
                .'Returns {"ok": true, "today", "automatic_reminders", "test_mode", "reminders", "upcoming", "activity", "form_runs"}.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'company' => [
                        'type' => ['string', 'null'],
                        'description' => 'Part of a company name, its ref no or a registration number; null for all companies.',
                    ],
                    'from' => [
                        'type' => ['string', 'null'],
                        'description' => 'Start date YYYY-MM-DD for activity (default 30 days ago).',
                    ],
                    'to' => [
                        'type' => ['string', 'null'],
                        'description' => 'End date YYYY-MM-DD for activity (default today).',
                    ],
                ],
                'required' => ['company', 'from', 'to'],
                'additionalProperties' => false,
            ],
            'strict' => true,
        ], [
            'name' => 'precedent',
            'description' => 'The office\'s precedents for company-secretarial documents: the usual wording and layout of each matter\'s '
                .'resolutions, extracts and letters (e.g. change of business address, appointment or resignation of director, change of '
                .'secretary, transfer or allotment of shares, dividend, audited accounts, bank account opening or closure, disposal or '
                .'purchase of property or vehicles, hire purchase, bank facilities, discharge of charge, strike off), and the house style. '
                .'Call it before drafting any such document. With name null it lists the matters; with the name "menu" it returns the '
                .'numbered menu of events and the office\'s steps; with a matter\'s name, or the words '
                .'the staff member used, it returns that precedent and the house style. They are guides to adapt, not fixed forms. '
                .'Returns {"ok": true, "matters": [...]}, {"ok": true, "menu": [...], "steps": [...]} or {"ok": true, "name", "title", '
                .'"sop": {"scenarios", "documents", "needs", "steps"}, "precedent", "house_style"}.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => [
                        'type' => ['string', 'null'],
                        'description' => 'A matter\'s name from the list (e.g. "transfer-of-shares"), or the staff member\'s words (e.g. "close bank account"); null for the list.',
                    ],
                ],
                'required' => ['name'],
                'additionalProperties' => false,
            ],
            'strict' => true,
        ]];
    }

    public static function systemPrompt(): string
    {
        return file_get_contents(resource_path('prompts/assistant.md'));
    }

    /**
     * Hands every unprocessed incoming message to Claude, then runs the tool loop until
     * Claude ends its turn. Loops again if more messages arrived meanwhile.
     */
    public function respond(Conversation $conversation): void
    {
        $this->alignPrefix($conversation);
        while ($pending = $this->takePending($conversation)) {
            $conversation->appendUserTurn($pending);
            $this->runTurn($conversation);
        }
    }

    /**
     * Unprocessed incoming messages, marked processed, as one user turn: their text after
     * the time they were sent (so "today" is known), then any attached images and PDFs.
     */
    private function takePending(Conversation $conversation): string|array|null
    {
        $messages = $conversation->messages()
            ->where('direction', ChatMessage::IN)
            ->whereNull('processed_at')
            ->with('attachments')
            ->orderBy('id')
            ->get();
        if ($messages->isEmpty()) {
            return null;
        }
        $conversation->messages()->whereIn('id', $messages->pluck('id'))->update(['processed_at' => now()]);

        $sent = $messages->first()->created_at->timezone(config('assistant.timezone'))->format('D j M Y, g:i a');
        $text = "[Sent {$sent}]\n".$messages->pluck('body')->filter(fn ($b) => trim($b) !== '')->implode("\n\n");
        $attachments = $messages->flatMap->attachments;
        if ($attachments->isEmpty()) {
            return $text;
        }

        return [['type' => 'text', 'text' => $text], ...$attachments->flatMap(fn ($a) => AttachmentContent::blocks($a))->all()];
    }

    private function runTurn(Conversation $conversation): void
    {
        $this->drafted = [];
        try {
            $this->loop($conversation);
        } finally {
            $this->postDrafts($conversation);
        }
    }

    private function loop(Conversation $conversation): void
    {
        for ($step = 1; $step <= config('assistant.max_steps'); $step++) {
            $response = $this->send($conversation);
            $content = $response['content'] ?? [];
            $conversation->input_tokens += (int) ($response['usage']['input_tokens'] ?? 0);
            $conversation->output_tokens += (int) ($response['usage']['output_tokens'] ?? 0);
            $conversation->appendTurns(['role' => 'assistant', 'content' => $content]);

            // The documents go above the closing reply that describes them.
            if (($response['stop_reason'] ?? null) !== 'tool_use') {
                $this->postDrafts($conversation);
            }
            foreach ($content as $block) {
                if (($block['type'] ?? null) === 'text' && trim($block['text']) !== '') {
                    $conversation->say(trim($block['text']));
                }
            }

            switch ($response['stop_reason'] ?? null) {
                case 'tool_use':
                    $conversation->appendTurns(['role' => 'user', 'content' => $this->runTools($conversation, $content)]);
                    break;
                case 'refusal':
                    $conversation->say('Sorry, I can\'t help with that request.');

                    return;
                case 'max_tokens':
                    $conversation->say('(My reply was cut off because it was too long. Ask me to continue, or to keep it shorter.)');

                    return;
                default:
                    return;
            }
        }
        $conversation->say('I stopped because this request needed more steps than I am allowed to take at once. Please tell me how to continue.');
    }

    /** Identifies the model, system prompt and tools that thinking blocks are bound to. */
    public static function prefixHash(): string
    {
        return hash('sha256', json_encode([config('assistant.model'), self::systemPrompt(), self::tools()]));
    }

    /**
     * If this conversation was started with another model, prompt or tools (a new
     * version was installed), removes its thinking blocks once so the API accepts the
     * history; the text and tool calls stay.
     */
    private function alignPrefix(Conversation $conversation): void
    {
        $hash = self::prefixHash();
        if ($conversation->prompt_hash === $hash) {
            return;
        }
        $conversation->stripThinking();
        $conversation->prompt_hash = $hash;
        $conversation->save();
    }

    /**
     * One Claude call. If the API still rejects a thinking block as bound to a different
     * conversation, removes the thinking blocks and retries once.
     */
    private function send(Conversation $conversation): array
    {
        $request = fn () => $this->claude->send([
            'system' => self::systemPrompt(),
            'tools' => self::tools(),
            'messages' => $conversation->transcript,
        ]);
        try {
            return $request();
        } catch (BadRequestException $e) {
            if (! str_contains($e->getMessage(), '`thinking` block')) {
                throw $e;
            }
            report($e);
            $conversation->stripThinking();
            $conversation->save();

            return $request();
        }
    }

    /** Runs every tool call in the response; all results go back in one user turn. */
    private function runTools(Conversation $conversation, array $content): array
    {
        $results = [];
        foreach ($content as $block) {
            if (($block['type'] ?? null) !== 'tool_use') {
                continue;
            }
            $results[] = [
                'type' => 'tool_result',
                'tool_use_id' => $block['id'],
                ...$this->runTool($conversation, $block['name'], $block['input'] ?? []),
            ];
        }

        return $results;
    }

    private function runTool(Conversation $conversation, string $name, array $input): array
    {
        try {
            $output = match ($name) {
                'lookup_company' => $this->lookup->lookup((string) ($input['company'] ?? ''), (bool) ($input['details'] ?? true), (bool) ($input['refresh'] ?? false)),
                'create_document' => $this->createDocument($conversation, $input),
                'create_form' => $this->createForm($conversation, $input),
                'issue_final' => $this->issueFinal($conversation, $input['document_ids'] ?? []),
                'select_companies' => FormCompanies::select($input['filters'] ?? []),
                'form_data' => FormCompanies::data((string) ($input['company'] ?? '')),
                'fill_form' => FormCompanies::start($conversation, $input),
                'recreate_in_word' => $this->recreateInWord($conversation, $input),
                'mail_merge' => $this->mailMerge($conversation, $input),
                'form_templates' => ($input['action'] ?? 'list') === 'save'
                    ? FormTemplates::save($conversation, (string) ($input['name'] ?? ''), (int) ($input['run_id'] ?? 0))
                    : FormTemplates::list(),
                'sent_letters' => SentLetter::tool($input),
                'office_records' => $this->records->search($input['company'] ?? null, $input['from'] ?? null, $input['to'] ?? null),
                'precedent' => $this->precedents->find($input['name'] ?? null),
                default => ['ok' => false, 'error' => ['kind' => 'unknown_tool', 'reason' => "No tool named {$name}."]],
            };
        } catch (Throwable $e) {
            report($e);
            $output = ['ok' => false, 'error' => ['kind' => 'failed', 'reason' => 'The tool failed unexpectedly.']];
        }

        // "ambiguous" and "not_found" are answers to act on, not tool failures.
        $kind = $output['error']['kind'] ?? null;

        return [
            'content' => json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'is_error' => ! ($output['ok'] ?? false) && ! in_array($kind, ['ambiguous', 'not_found'], true),
        ];
    }

    /**
     * Posts the documents drafted in this turn: one alone as it is; several as one message
     * with all PDFs in one file and all Word files in one zip, and each
     * document listed below. A document created again in the same turn under the same name
     * replaces the earlier one.
     */
    private function postDrafts(Conversation $conversation): void
    {
        $documents = [];
        foreach ($this->drafted as $document) {
            // In the order drafted, a replaced one at its new place (as the bundle lists them).
            unset($documents[strtolower($document->file_name)]);
            $documents[strtolower($document->file_name)] = $document;
        }
        $documents = array_values($documents);
        $this->drafted = [];
        if (count($documents) > 1) {
            try {
                $bundle = $this->documents->bundle($conversation, $documents);
                $copies = array_values(array_unique(array_filter(array_map(fn (Document $d) => $d->spec['copy'] ?? null, $documents))));
                $n = $copies ? intdiv(count($documents), count($copies)) : count($documents);
                $count = ($n === 1 ? '1 document' : "{$n} documents").($copies ? ' × '.count($copies).' copies ('.implode(', ', $copies).')' : '');
                $conversation->say('📦 *'.$bundle->title.'* ('.$count.', '.self::status($documents).', '.self::pages($bundle->pages).')', bundle: $bundle);

                return;
            } catch (Throwable $e) {
                report($e);
            }
        }
        foreach ($documents as $document) {
            $conversation->say("📄 *{$document->title}* (".self::status([$document]).', '.self::pages($document->pages).')', $document);
        }
    }

    /** @param  list<Document>  $documents */
    private static function status(array $documents): string
    {
        $final = array_map(fn (Document $d) => (bool) ($d->spec['final'] ?? false), $documents);

        return match (true) {
            count($documents) === 1 && ($documents[0]->spec['rebuilt'] ?? false) => 'Word copy, with the PDF beside it to compare',
            ! in_array(false, $final, true) => 'final',
            ! in_array(true, $final, true) => 'draft',
            default => 'drafts and final copies',
        };
    }

    private static function pages(int $pages): string
    {
        return $pages === 1 ? '1 page' : "{$pages} pages";
    }

    /**
     * Final copies (no DRAFT mark) of this chat's drafts that have no gaps left, one set for
     * each of config documents.final_copies (Secretary File, Client's Copy, Minutes Copy),
     * set after set so each prints in one go; posted with the turn's documents.
     */
    private function issueFinal(Conversation $conversation, array $ids): array
    {
        $issued = [];
        $refused = [];
        $ready = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $draft = $conversation->documents()->find($id);
            $reason = match (true) {
                ! $draft => 'no document with this id in this chat',
                (bool) ($draft->spec['final'] ?? false) => 'already a final copy',
                $draft->unresolved !== [] => 'still has gaps: '.implode(', ', $draft->unresolved),
                default => null,
            };
            if ($reason) {
                $refused[] = ['id' => $id, 'reason' => $reason];

                continue;
            }
            $ready[] = $draft;
        }
        $finals = [];
        foreach (config('documents.final_copies') ?: [null] as $copy) {
            foreach ($ready as $draft) {
                $final = $this->documents->finalCopy($conversation, $draft, $copy);
                $finals[] = $final;
                $this->drafted[] = $final;
                $issued[] = ['draft_id' => $draft->id, 'id' => $final->id, 'title' => $final->title, 'copy' => $copy];
                Activity::record('document', 'Issued final "'.$final->title.'"'.($copy ? " ({$copy})" : ''), subject: $final->title, details: ['document_id' => $final->id, 'draft_id' => $draft->id]);
            }
        }

        return ['ok' => $issued !== [], 'issued' => $issued, 'refused' => $refused, 'filed' => $this->fileFinals($finals),
            'logged_as_sent' => SentLetter::log($conversation, $finals)]
            + ($issued === [] ? ['error' => ['kind' => 'refused', 'reason' => 'No final copy was issued.']] : []);
    }

    /**
     * Saves final copies into each company's "1 Drafted" folder in Google Drive (D-035), a
     * folder per matter. Reports where, or why a company's could not be filed.
     *
     * @param  list<Document>  $finals
     * @return list<array<string, string>>
     */
    private function fileFinals(array $finals): array
    {
        $folders = app(CompanyFolders::class);
        if (! $folders->enabled() || $finals === []) {
            return [];
        }
        $out = [];
        foreach (collect($finals)->groupBy(fn (Document $d) => mb_strtoupper(trim((string) ($d->spec['company'] ?? '')))) as $group) {
            $first = $group->first();
            $company = CompanyFolders::companyFor($first);
            $label = trim((string) ($first->spec['company'] ?? '')) ?: $first->title;
            if (! $company) {
                $out[] = ['company' => $label, 'not_filed' => 'the company is not among the office\'s companies, so it has no folder'];

                continue;
            }
            $matter = $group->map(fn (Document $d) => trim((string) ($d->spec['set'] ?? '')))->filter()->first() ?: $first->title;
            try {
                $out[] = ['company' => $company->name, 'filed_in' => CompanyFolders::describe((string) $folders->saveDrafted($company, $matter, $group->all()))];
            } catch (Throwable $e) {
                report($e);
                $out[] = ['company' => $company->name, 'not_filed' => 'Google Drive could not be written ('.$e->getMessage().')'];
            }
        }

        return $out;
    }

    /** One document per row of a list (D-038); the samples are posted with the turn's documents. */
    private function mailMerge(Conversation $conversation, array $input): array
    {
        $merge = app(MailMerge::class);
        $action = (string) ($input['action'] ?? '');
        if ($action === 'prepare') {
            $result = $merge->prepare($conversation, $input);
            array_push($this->drafted, ...($result['documents'] ?? []));
            unset($result['documents']);

            return $result;
        }
        $run = MergeRun::where('conversation_id', $conversation->id)->find((int) ($input['run_id'] ?? 0));
        if (! $run) {
            return ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => 'no mail merge '.($input['run_id'] ?? '?').' in this chat']];
        }

        if ($action === 'read_checklist') {
            $file = Attachment::find((int) ($input['attachment_id'] ?? 0));
            $docx = $file && $file->message?->conversation_id === $conversation->id && $file->isWord() ? $file->docxPath() : null;

            return $docx === null
                ? ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => 'attachment '.($input['attachment_id'] ?? '?').' is not a Word file sent in this chat']]
                : $merge->readChecklist($run, Storage::disk('local')->path($docx));
        }

        return match ($action) {
            'checklist' => $merge->checklist($conversation, $run, $input),
            'update' => $merge->update($conversation, $run, $input),
            'run' => $merge->start($run),
            'final' => $merge->start($run, ProcessMergeRun::FINALS),
            default => ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => "unknown action {$action}"]],
        };
    }

    /** Rebuilds a PDF form of this chat in Word (D-037); the result is posted with the turn's documents. */
    private function recreateInWord(Conversation $conversation, array $input): array
    {
        $pdf = Attachment::find((int) ($input['attachment_id'] ?? 0));
        if (! $pdf || $pdf->message?->conversation_id !== $conversation->id || $pdf->media_type !== Attachment::PDF) {
            return ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => 'attachment '.($input['attachment_id'] ?? '?').' is not a PDF sent in this chat']];
        }
        $rebuilder = app(PdfRebuilder::class);
        try {
            if (($input['action'] ?? 'build') === 'elements') {
                return $rebuilder->elements($pdf);
            }
            $result = $rebuilder->rebuild($conversation, $pdf, array_values(array_map('strval', (array) ($input['remove'] ?? []))), (string) ($input['name'] ?? ''));
        } catch (Throwable $e) {
            report($e);

            return ['ok' => false, 'error' => ['kind' => 'failed', 'reason' => 'the PDF could not be rebuilt in Word: '.mb_substr($e->getMessage(), 0, 300)]];
        }
        $this->drafted[] = $result['document'];
        unset($result['document']);
        $word = Attachment::find($result['attachment_id']);

        return $result + ['outline' => WordForm::open(Storage::disk('local')->path($word->path))->outline()];
    }

    /** Fills in a statutory form; posted with the turn's other documents. */
    private function createForm(Conversation $conversation, array $input): array
    {
        $form = (string) ($input['form'] ?? '');
        if ($problems = Forms::problems($form, $input)) {
            return ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => implode('; ', $problems)]];
        }
        $document = $this->documents->writeForm($conversation, $form, $input, (string) ($input['set'] ?? ''));
        $this->drafted[] = $document;
        Activity::record('document', "Filled in \"{$document->title}\"", subject: $document->title, details: ['document_id' => $document->id]);

        return ['ok' => true, 'document' => [
            'id' => $document->id,
            'title' => $document->title,
            'files' => ["{$document->file_name}.docx", "{$document->file_name}.pdf"],
            'pages' => $document->pages,
        ]];
    }

    /** Renders the draft, keeps it for the chat (posted when the turn ends) and reports back to Claude. */
    private function createDocument(Conversation $conversation, array $input): array
    {
        if ($problems = DocumentWriter::problems($input)) {
            return ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => implode('; ', $problems)]];
        }
        $document = $this->documents->write($conversation, $input);
        $this->drafted[] = $document;
        $pages = self::pages($document->pages);
        Activity::record('document', "Drafted \"{$document->title}\" ({$pages})", subject: $document->title, details: ['document_id' => $document->id, 'unresolved' => $document->unresolved]);

        return ['ok' => true, 'document' => [
            'id' => $document->id,
            'title' => $document->title,
            'files' => ["{$document->file_name}.docx", "{$document->file_name}.pdf"],
            'pages' => $document->pages,
            'unresolved' => $document->unresolved,
        ]];
    }
}
