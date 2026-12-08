<?php

namespace Tests\Feature;

use App\Assistant\Assistant;
use App\Assistant\AttachmentContent;
use App\Assistant\OfficeRecords;
use App\Companies\CompanyRecords;
use App\Documents\DocumentWriter;
use App\Documents\Inline;
use App\Documents\PdfRenderer;
use App\Jobs\ProcessConversation;
use App\Models\ChatMessage;
use App\Models\Company;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\DocumentBundle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Drafts written by the assistant, and photos/PDFs sent in the chat. All data invented. */
class DocumentsTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj <<>> endobj\ntrailer <<>>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function spec(): array
    {
        $b = fn (string $kind, string $text = '', array $rows = []) => ['kind' => $kind, 'text' => $text, 'rows' => $rows];

        return [
            'title' => "Directors' Resolution - Disposal of Motor Vehicle",
            'file_name' => 'Contoh Test Sdn Bhd / disposal',
            'blocks' => [
                $b('company_header', "CONTOH TEST SDN. BHD.\n202001000001 (100001-A)\n(Incorporated in Malaysia)"),
                $b('title', "DIRECTORS' RESOLUTION IN WRITING"),
                $b('rule'),
                $b('heading', '__DISPOSAL OF MOTOR VEHICLE__'),
                $b('paragraph', '**RESOLVED** that the Company dispose of WXX 1234 to [[buyer]] for RM [[price]] & more.'),
                $b('numbered', 'First.'),
                $b('numbered', 'Second.'),
                $b('details', '', [['Vehicle', 'WXX 1234'], ['Buyer', '[[buyer]]']]),
                $b('table', '', [['Item', 'Amount'], ['Vehicle', '[[price]]']]),
                $b('signatures', '', [['ALI BIN TEST', 'Director'], ['SITI BINTI CONTOH', 'Director'], ['TAN DUMMY', 'Director']]),
                $b('page_break'),
                $b('paragraph', 'Dated: 13th October 2026'),
            ],
        ];
    }

    public function test_spec_problems_and_gaps(): void
    {
        $this->assertSame([], DocumentWriter::problems($this->spec()));
        $this->assertSame(['buyer', 'price'], DocumentWriter::gaps($this->spec()));
        $this->assertNotEmpty(DocumentWriter::problems(['title' => 'X', 'blocks' => [['kind' => 'script', 'text' => 'x', 'rows' => []]]]));
        $this->assertNotEmpty(DocumentWriter::problems(['title' => 'X', 'blocks' => [['kind' => 'table', 'text' => '', 'rows' => []]]]));
        $this->assertNotEmpty(DocumentWriter::problems(['title' => '', 'blocks' => []]));
        $this->assertSame('Contoh Test Sdn Bhd disposal', DocumentWriter::fileName('Contoh Test Sdn Bhd / disposal'));
        $this->assertSame('A and B', DocumentWriter::fileName('A & B'));
        $this->assertSame('Document', DocumentWriter::fileName('../..'));
        // Named like the reminder letters: "<document> - <COMPANY>" (once).
        $this->assertSame('Directors Resolution - Closure of Bank Account - ABC SDN. BHD',
            DocumentWriter::fileName(DocumentWriter::withCompany('Directors Resolution - Closure of Bank Account', 'ABC SDN. BHD.')));
        $this->assertSame('ABC Sdn Bhd - Disposal resolution', DocumentWriter::withCompany('ABC Sdn Bhd - Disposal resolution', 'ABC SDN. BHD.'));
        $this->assertSame('Invitation for coffee', DocumentWriter::withCompany('Invitation for coffee', ''));
    }

    public function test_create_document_tool_renders_and_attaches_the_draft(): void
    {
        $claude = new FakeClaude([
            ['stop_reason' => 'tool_use', 'content' => [
                ['type' => 'tool_use', 'id' => 'toolu_d', 'name' => 'create_document', 'input' => $this->spec()],
            ]],
            ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Draft ready; buyer and price missing.']]],
        ]);
        $conversation = Conversation::create(['channel' => 'mock', 'participant' => 'test']);
        $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => 'Draft the disposal resolution']);

        (new Assistant($claude, new FakeLookup([]), app(DocumentWriter::class), app(OfficeRecords::class)))->respond($conversation);

        $document = Document::sole();
        $this->assertSame('Contoh Test Sdn Bhd disposal', $document->file_name);
        $this->assertSame(['buyer', 'price'], $document->unresolved);
        $this->assertSame(2, $document->pages);
        Storage::disk('local')->assertExists([$document->docx_path, $document->pdf_path]);
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($document->pdf_path));
        $this->assertStringStartsWith('PK', Storage::disk('local')->get($document->docx_path));

        $posted = $conversation->messages()->where('direction', ChatMessage::OUT)->orderBy('id')->get();
        $this->assertSame($document->id, $posted[0]->document_id);
        $this->assertStringContainsString('(draft, 2 pages)', $posted[0]->body);
        $this->assertSame('Draft ready; buyer and price missing.', $posted[1]->body);

        $result = $claude->requests[1]['messages'][2]['content'][0];
        $this->assertFalse($result['is_error']);
        $this->assertSame(['buyer', 'price'], json_decode($result['content'], true)['document']['unresolved']);

        $this->get("/chat/documents/{$document->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get("/chat/documents/{$document->id}/docx")->assertOk();
        $this->get("/chat/documents/{$document->id}/exe")->assertNotFound();
    }

    public function test_several_documents_in_one_reply_are_sent_as_one_pdf_and_one_zip(): void
    {
        $doc = fn (string $name, string $text) => ['type' => 'tool_use', 'id' => 'toolu_'.md5($name.$text), 'name' => 'create_document', 'input' => [
            'title' => $name, 'file_name' => $name, 'company' => 'CONTOH TEST SDN. BHD.', 'set' => 'Adoption of Accounts', 'letterhead' => 'none',
            'blocks' => [['kind' => 'paragraph', 'text' => $text, 'rows' => []]],
        ]];
        $claude = new FakeClaude([
            ['stop_reason' => 'tool_use', 'content' => [
                ['type' => 'text', 'text' => 'Drafting the set now.'],
                $doc('Directors Resolution', 'First version.'),
                $doc('Members Resolution', 'Members.'),
            ]],
            // A revision in the same reply replaces the earlier version in the set.
            ['stop_reason' => 'tool_use', 'content' => [$doc('Directors Resolution', 'Corrected version.')]],
            ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Two documents ready.']]],
        ]);
        $conversation = Conversation::mock();
        $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => 'adoption of accounts for contoh']);

        (new Assistant($claude, new FakeLookup([]), app(DocumentWriter::class), app(OfficeRecords::class)))->respond($conversation);

        $posted = $conversation->messages()->where('direction', ChatMessage::OUT)->orderBy('id')->get();
        $this->assertSame(['Drafting the set now.', '📦 *Adoption of Accounts - CONTOH TEST SDN. BHD.* (2 documents, draft, 2 pages)', 'Two documents ready.'],
            $posted->pluck('body')->all());
        $bundle = $posted[1]->bundle;
        $this->assertNull($posted[1]->document_id);
        $this->assertSame(['Members Resolution', 'Directors Resolution'], $bundle->documents->pluck('title')->all());
        $this->assertSame('Corrected version.', $bundle->documents[1]->spec['blocks'][0]['text']);

        $disk = Storage::disk('local');
        $this->assertStringEndsWith('Adoption of Accounts - CONTOH TEST SDN. BHD (all documents).pdf', $bundle->pdf_path);
        $this->assertStringStartsWith('%PDF', $disk->get($bundle->pdf_path));
        $zip = new \ZipArchive;
        $zip->open($disk->path($bundle->zip_path));
        $names = array_map(fn ($i) => $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
        $this->assertSame(['Members Resolution - CONTOH TEST SDN. BHD.docx', 'Directors Resolution - CONTOH TEST SDN. BHD.docx'], $names);
        $zip->close();

        $this->get("/chat/bundles/{$bundle->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get("/chat/bundles/{$bundle->id}/zip")->assertOk()->assertHeader('Content-Type', 'application/zip');
        $this->get("/chat/bundles/{$bundle->id}/docx")->assertNotFound();
        $json = $this->getJson('/chat/messages')->json('messages');
        $this->assertCount(2, $json[2]['bundle']['documents']);
    }

    public function test_a_section_201_declaration_is_filled_in_on_the_offices_form(): void
    {
        $input = ['form' => 'section_201', 'set' => 'Appointment of Director', 'company' => 'CONTOH TEST SDN. BHD.', 'company_no' => '202001000001 (100001-A)',
            'name' => 'ALI BIN TEST', 'id_type' => 'NRIC', 'id_no' => '000000-00-0000', 'date' => ''];
        $claude = new FakeClaude([
            ['stop_reason' => 'tool_use', 'content' => [
                ['type' => 'tool_use', 'id' => 'toolu_f1', 'name' => 'create_form', 'input' => $input],
                ['type' => 'tool_use', 'id' => 'toolu_f2', 'name' => 'create_form', 'input' => ['id_type' => 'IC', 'name' => ''] + $input],
            ]],
            ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Section 201 ready.']]],
        ]);
        $conversation = Conversation::mock();
        $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => 's201 for ali']);
        (new Assistant($claude, new FakeLookup([]), app(DocumentWriter::class), app(OfficeRecords::class)))->respond($conversation);

        $results = $claude->requests[1]['messages'][2]['content'];
        $this->assertFalse($results[0]['is_error']);
        $this->assertTrue($results[1]['is_error']);
        $this->assertStringContainsString('name is empty; id_type must be NRIC or Passport', $results[1]['content']);

        $document = Document::sole();
        $this->assertSame('Section 201 Declaration - ALI BIN TEST - CONTOH TEST SDN. BHD', $document->file_name);
        $this->assertSame(1, $document->pages);
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path($document->docx_path));
        $text = strip_tags($zip->getFromName('word/document.xml'));
        $zip->close();
        foreach (['202001000001 (100001-A)', 'I hereby consent to act as Director of CONTOH TEST SDN. BHD.', 'Name : ALI BIN TEST', 'NRIC No. : 000000-00-0000', 'involving bribery, fraud or dishonesty'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->assertStringNotContainsString('${', $text);

        $html = app(PdfRenderer::class)->html($document->spec);
        $this->assertStringContainsString('<div class="no">202001000001 (100001-A)</div>', $html);
        $this->assertStringContainsString('Sign by Director / <s>Promoter</s>', $html);
    }

    public function test_final_copies_are_issued_without_the_draft_mark_and_never_with_gaps(): void
    {
        $doc = fn (string $name, string $text) => ['type' => 'tool_use', 'id' => 'toolu_'.md5($name), 'name' => 'create_document', 'input' => [
            'title' => $name, 'file_name' => $name, 'company' => 'CONTOH TEST SDN. BHD.', 'set' => 'Adoption of Accounts', 'letterhead' => 'none',
            'blocks' => [['kind' => 'paragraph', 'text' => $text, 'rows' => []]],
        ]];
        $claude = new FakeClaude([
            ['stop_reason' => 'tool_use', 'content' => [$doc('Directors Resolution', 'Complete.'), $doc('Members Resolution', 'Dated [[date]].')]],
            ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Drafts ready.']]],
            ['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'toolu_f', 'name' => 'issue_final', 'input' => ['document_ids' => [1, 2, 99]]]]],
            ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Final copy of the directors\' resolution sent.']]],
        ]);
        $conversation = Conversation::mock();
        $assistant = new Assistant($claude, new FakeLookup([]), app(DocumentWriter::class), app(OfficeRecords::class));
        $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => 'adoption for contoh']);
        $assistant->respond($conversation);
        $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => 'give without the draft']);
        $assistant->respond($conversation);

        $result = json_decode($claude->requests[3]['messages'][6]['content'][0]['content'], true);
        // Three copies of the one complete draft, each marked.
        $this->assertSame([[1, 3, 'Secretary File'], [1, 4, "Client's Copy"], [1, 5, 'Minutes Copy']],
            array_map(fn ($i) => [$i['draft_id'], $i['id'], $i['copy']], $result['issued']));
        $this->assertSame(['still has gaps: date', 'no document with this id in this chat'], array_column($result['refused'], 'reason'));

        $this->assertTrue(Document::find(4)->spec['final']);
        $this->assertSame("Directors Resolution - CONTOH TEST SDN. BHD (Client's Copy)", Document::find(4)->file_name);
        $message = $conversation->messages()->whereNotNull('bundle_id')->latest('id')->first();
        $this->assertStringContainsString("(1 document × 3 copies (Secretary File, Client's Copy, Minutes Copy), final, 3 pages)", $message->body);
        $this->assertStringEndsWith('(final, all documents).pdf', $message->bundle->pdf_path);

        $zip = new \ZipArchive;
        foreach ([1 => 'DRAFT', 3 => 'Secretary File', 4 => "Client's Copy", 5 => 'Minutes Copy'] as $id => $mark) {
            $zip->open(Storage::disk('local')->path(Document::find($id)->docx_path));
            $headers = implode('', array_map(fn ($i) => str_contains($zip->getNameIndex($i), 'header') ? $zip->getFromIndex($i) : '', range(0, $zip->numFiles - 1)));
            $zip->close();
            $this->assertStringContainsString($mark, $headers, "document {$id}");
            $this->assertSame($id === 1, str_contains($headers, 'DRAFT'), "document {$id}");
        }
    }

    public function test_one_document_in_a_reply_is_sent_alone(): void
    {
        $claude = new FakeClaude([
            ['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'create_document', 'input' => ['set' => 'Disposal', ...$this->spec()]]]],
            ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Done.']]],
        ]);
        $conversation = Conversation::mock();
        $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => 'x']);
        (new Assistant($claude, new FakeLookup([]), app(DocumentWriter::class), app(OfficeRecords::class)))->respond($conversation);

        $this->assertSame(0, DocumentBundle::count());
        $this->assertNotNull($conversation->messages()->whereNotNull('document_id')->sole());
    }

    public function test_the_combined_pdf_numbers_each_document_on_its_own(): void
    {
        $spec = fn (string $text) => ['title' => 'T', 'letterhead' => null, 'blocks' => [
            ['kind' => 'paragraph', 'text' => $text, 'rows' => []], ['kind' => 'page_break', 'text' => '', 'rows' => []],
            ['kind' => 'paragraph', 'text' => 'Page two.', 'rows' => []]]];
        $dir = Storage::disk('local')->path('');
        @mkdir($dir, 0777, true);
        $renderer = app(PdfRenderer::class);
        $this->assertSame(2, $renderer->render($spec('One.'), $dir.'one.pdf'));
        $this->assertSame(2, $renderer->render($spec('Two.'), $dir.'two.pdf'));
        // The documents' own PDFs joined, each with its own page numbers.
        $this->assertSame(4, $renderer->renderAll('All', [$dir.'one.pdf', $dir.'two.pdf'], $dir.'all.pdf'));
        $this->assertStringStartsWith('%PDF', (string) file_get_contents($dir.'all.pdf'));
    }

    public function test_a_document_running_over_a_page_keeps_room_for_page_signing_lines(): void
    {
        $long = str_repeat('It was resolved that the Audited Financial reports be approved and circulated to the members. ', 12);
        $spec = ['title' => 'T', 'letterhead' => null, 'blocks' => [
            ...array_fill(0, 6, ['kind' => 'paragraph', 'text' => $long, 'rows' => []]),
            ['kind' => 'signatures', 'text' => '', 'rows' => [['ALI BIN TEST', 'Director'], ['SITI BINTI CONTOH', 'Director']]],
        ]];
        $dir = Storage::disk('local')->path('');
        @mkdir($dir, 0777, true);
        $this->assertGreaterThan(1, app(PdfRenderer::class)->render($spec, $dir.'long.pdf'));
        // Room for one row of signing lines (2.6 cm) above the usual 2.5 cm bottom margin.
        $this->assertStringContainsString('@page { margin: 2.5cm 2.5cm 5.1cm 2.5cm; }', app(PdfRenderer::class)->html($spec, 2.6));
        $this->assertStringContainsString('@page { margin: 2.5cm 2.5cm 2.5cm 2.5cm; }', app(PdfRenderer::class)->html($spec));
    }

    public function test_nested_marks_amounts_and_lines_are_laid_out(): void
    {
        $this->assertSame([[['text' => 'TITLE', 'bold' => true, 'underline' => true, 'gap' => false]]], Inline::lines('**__TITLE__**'));
        $this->assertSame([[['text' => 'TITLE', 'bold' => true, 'underline' => true, 'gap' => false]]], Inline::lines('__**TITLE**__'));
        $this->assertSame([[['text' => 'A ', 'bold' => true, 'underline' => false, 'gap' => false], ['text' => 'B', 'bold' => true, 'underline' => true, 'gap' => false]]],
            Inline::lines('**A __B__**'));
        // A typed signing line stays a line, not an underlined "_".
        $this->assertSame([[['text' => '______________', 'bold' => false, 'underline' => false, 'gap' => false]]], Inline::lines('______________'));
        $this->assertSame('X', Inline::lines('__X__')[0][0]['text']);
        foreach (['12,345.67', 'RM12,345.67', 'RM 1,111.80', '**23,456.70**', 'NIL', '4400'] as $amount) {
            $this->assertTrue(Inline::isAmount($amount), $amount);
        }
        foreach (['Ali Test', 'Total', 'Salary 1,000.00', ''] as $text) {
            $this->assertFalse(Inline::isAmount($text), $text);
        }

        $html = app(PdfRenderer::class)->html(['title' => 'T', 'blocks' => [
            ['kind' => 'paragraph', 'text' => "ALI BIN TEST\n(NRIC No.: 000000-00-0000)\nJalan Contoh,", 'rows' => []],
            ['kind' => 'paragraph', 'text' => 'One line.', 'rows' => []],
            ['kind' => 'centred', 'text' => 'ALI BIN TEST (NRIC No.: 000000-00-0000)', 'rows' => []],
            ['kind' => 'table', 'text' => '', 'rows' => [['Name', 'RM'], ['ALI BIN TEST', '1,000.00'], ['Total', '1,000.00']]],
        ]]);
        $this->assertStringContainsString('<p>ALI BIN TEST<br>', $html);
        $this->assertStringContainsString('<p class="justify">One line.</p>', $html);
        $this->assertStringContainsString('<p class="centred">ALI BIN TEST (NRIC No.: 000000-00-0000)</p>', $html);
        $this->assertStringContainsString('<td class="amount">Total</td><td class="amount">1,000.00</td>', $html);

        $document = app(DocumentWriter::class)->write(Conversation::mock(), ['title' => 'T', 'blocks' => [
            ['kind' => 'paragraph', 'text' => "ALI BIN TEST\nJalan Contoh,", 'rows' => []],
            ['kind' => 'paragraph', 'text' => 'One line.', 'rows' => []],
        ]]);
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path($document->docx_path));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        $this->assertMatchesRegularExpression('/<w:jc w:val="start"\/>.*ALI BIN TEST/s', $xml);
        $this->assertMatchesRegularExpression('/<w:jc w:val="both"\/>.*One line\./s', $xml);
    }

    public function test_the_line_before_signatures_stays_with_them(): void
    {
        $sign = ['kind' => 'signatures', 'text' => '', 'rows' => [['ALI BIN TEST', 'Member']]];
        $html = app(PdfRenderer::class)->html(['title' => 'T', 'blocks' => [
            $sign,
            ['kind' => 'paragraph', 'text' => 'I/We acknowledge receipt.', 'rows' => []],
            $sign, $sign,
        ]]);
        $this->assertSame(3, substr_count($html, 'ALI BIN TEST'));
        $this->assertMatchesRegularExpression('/<div class="keep"><p class="justify">I\/We acknowledge receipt\.<\/p><table class="sign">/', $html);
    }

    public function test_the_company_header_is_centred_with_the_name_and_number_bold(): void
    {
        $this->assertSame("**ABC SDN. BHD.**\n**202001000001 (100001-A)**\n(Incorporated in Malaysia)",
            DocumentWriter::companyHeader("ABC SDN. BHD.\n202001000001 (100001-A)\n(Incorporated in Malaysia)"));
        // A letter from the company: the address lines stay plain.
        $this->assertSame("**ABC SDN. BHD.**\n**202001000001 (100001-A)**\nLot 1, Jalan Contoh,\n88000 Kota Kinabalu, Sabah.",
            DocumentWriter::companyHeader("ABC SDN. BHD.\n202001000001 (100001-A)\nLot 1, Jalan Contoh,\n88000 Kota Kinabalu, Sabah."));
        $html = app(PdfRenderer::class)->html(['title' => 'T', 'blocks' => [
            ['kind' => 'company_header', 'text' => "ABC SDN. BHD.\n202001000001 (100001-A)\n(Incorporated in Malaysia)", 'rows' => []]]]);
        $this->assertStringContainsString('<p class="company"><span class="name"><b>ABC SDN. BHD.</b></span><br><b>202001000001 (100001-A)</b><br>(Incorporated in Malaysia)</p>', $html);
        $this->assertStringContainsString('.company { text-align: center;', $html);
    }

    public function test_a_letter_on_the_firms_letterhead(): void
    {
        $spec = ['letterhead' => 'Firm B', ...$this->spec()];
        $this->assertSame([], DocumentWriter::problems($spec));
        $this->assertSame(['letterhead must be one of Firm A, Firm B or none'], DocumentWriter::problems(['letterhead' => 'Other', ...$this->spec()]));
        $this->assertSame([], DocumentWriter::problems(['letterhead' => 'none', ...$this->spec()]));

        $html = app(PdfRenderer::class)->html(['letterhead' => 'Firm B', 'title' => 'T', 'blocks' => [['kind' => 'paragraph', 'text' => 'Hello', 'rows' => []]]]);
        $this->assertStringContainsString('Sample Services Sdn. Bhd.', $html);
        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringNotContainsString('class="letterhead', app(PdfRenderer::class)->html(['title' => 'T', 'blocks' => [['kind' => 'paragraph', 'text' => 'Hello', 'rows' => []]]]));

        $document = app(DocumentWriter::class)->write(Conversation::create(['channel' => 'mock', 'participant' => 'test']), $spec);
        $docx = new \ZipArchive;
        $docx->open(Storage::disk('local')->path($document->docx_path));
        $this->assertStringContainsString('Sample Services Sdn. Bhd.', $docx->getFromName('word/document.xml'));
        $this->assertTrue(collect(range(0, $docx->numFiles - 1))->contains(fn ($i) => str_starts_with($docx->getNameIndex($i), 'word/media/')), 'the logo is in the Word file');
        $docx->close();

        // No letterhead unless the staff member asks for one: "none" first.
        $tool = collect(Assistant::tools())->firstWhere('name', 'create_document');
        $this->assertSame(['none', 'Firm A', 'Firm B'], $tool['inputSchema']['properties']['letterhead']['enum']);
        $this->assertContains('company', $tool['inputSchema']['required']);
        $company = Company::create(['name' => 'CONTOH K SDN. BHD.', 'new_registration_no' => '202001000009', 'ref_no' => 'K-009', 'in_listing' => true]);
        $this->assertSame('Firm B', CompanyRecords::stored($company)['firm']);
    }

    public function test_invalid_document_is_returned_to_claude_as_an_error(): void
    {
        $claude = new FakeClaude([
            ['stop_reason' => 'tool_use', 'content' => [
                ['type' => 'tool_use', 'id' => 'toolu_d', 'name' => 'create_document', 'input' => ['title' => 'X', 'file_name' => 'x', 'blocks' => []]],
            ]],
        ]);
        $conversation = Conversation::create(['channel' => 'mock', 'participant' => 'test']);
        $conversation->messages()->create(['direction' => ChatMessage::IN, 'body' => 'Draft']);

        (new Assistant($claude, new FakeLookup([]), app(DocumentWriter::class), app(OfficeRecords::class)))->respond($conversation);

        $result = $claude->requests[1]['messages'][2]['content'][0];
        $this->assertTrue($result['is_error']);
        $this->assertSame('invalid', json_decode($result['content'], true)['error']['kind']);
        $this->assertSame(0, Document::count());
    }

    public function test_photos_and_pdfs_sent_in_the_chat_reach_claude(): void
    {
        Queue::fake();
        $photo = UploadedFile::fake()->image('geran.jpg', 3000, 2000);
        $pdf = UploadedFile::fake()->createWithContent('buyer ic.pdf', self::PDF);

        $this->post('/chat/messages', ['body' => 'Buyer details attached', 'files' => [$photo, $pdf]], ['Accept' => 'application/json'])->assertOk();
        Queue::assertPushed(ProcessConversation::class);

        $listed = $this->getJson('/chat/messages?after=0')->assertOk()->json('messages.0.attachments');
        $this->assertSame(['geran.jpg', 'buyer ic.pdf'], array_column($listed, 'name'));

        $claude = new FakeClaude([['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Got them.']]]]);
        (new Assistant($claude, new FakeLookup([]), app(DocumentWriter::class), app(OfficeRecords::class)))->respond(Conversation::mock());

        $content = $claude->requests[0]['messages'][0]['content'];
        $this->assertSame(['text', 'text', 'image', 'text', 'document'], array_column($content, 'type'));
        $this->assertStringEndsWith('Buyer details attached', $content[0]['text']);
        $this->assertSame('Attachment: geran.jpg', $content[1]['text']);
        $this->assertSame('image/jpeg', $content[2]['source']['media_type']);
        $size = getimagesizefromstring(base64_decode($content[2]['source']['data']));
        $this->assertSame([1568, 1045], [$size[0], $size[1]], 'photos are scaled to 1568 px on the long edge');
        $this->assertSame('application/pdf', $content[4]['source']['media_type']);
        $this->assertSame(self::PDF, base64_decode($content[4]['source']['data']));
    }

    public function test_message_needs_text_or_a_file_and_only_images_or_pdfs(): void
    {
        $this->postJson('/chat/messages', ['body' => ''])->assertUnprocessable();
        $exe = UploadedFile::fake()->createWithContent('tool.exe', "MZ\x90\x00binary");
        $this->post('/chat/messages', ['files' => [$exe]], ['Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_photo_is_turned_upright_from_its_exif_orientation(): void
    {
        $image = imagecreatetruecolor(400, 200);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();
        // APP1 Exif segment with one IFD0 entry: Orientation (0x0112) = 6 (rotate 90° CW).
        $tiff = 'MM'."\x00\x2A".pack('N', 8).pack('n', 1).pack('nnN', 0x0112, 3, 1).pack('n', 6)."\x00\x00".pack('N', 0);
        $app1 = "\xFF\xE1".pack('n', 2 + 6 + strlen($tiff))."Exif\x00\x00".$tiff;
        $rotated = substr($jpeg, 0, 2).$app1.substr($jpeg, 2);

        $this->assertSame(6, AttachmentContent::jpegOrientation($rotated));
        $this->assertSame(1, AttachmentContent::jpegOrientation($jpeg));
        [$out] = AttachmentContent::image($rotated, 'image/jpeg');
        $size = getimagesizefromstring($out);
        $this->assertSame([200, 400], [$size[0], $size[1]]);
    }
}
