<?php

namespace App\Documents;

use App\Models\Conversation;
use App\Models\Document;
use App\Models\DocumentBundle;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Turns document content written by Claude into a stored draft with DOCX and PDF files.
 *
 * Claude writes each document from scratch (plan §3.3); this class only lays it out. The
 * content ("spec") is a title, a file name and a list of blocks:
 *   title | heading | paragraph | bullet | numbered: `text`
 *   details (label/value rows, no lines) | table (ruled, first row = header) |
 *   signatures (one row per signatory: name, designation, ...; two per line): `rows`
 *   rule (horizontal line) | page_break
 * Text may contain **bold**, __underline__ and [[gap]] markers (see Inline).
 */
class DocumentWriter
{
    public const KINDS = ['company_header', 'title', 'heading', 'paragraph', 'centred', 'bullet', 'numbered', 'details', 'table', 'signatures', 'rule', 'page_break'];

    /**
     * A company header's text as on the office's resolutions (the samples
     * in "Current Procedure"): every line centred, the company name in bold (and a size
     * larger: the renderers enlarge the first line), the registration number in bold, and
     * "(Incorporated in Malaysia)" and an address plain.
     */
    public static function companyHeader(string $text): string
    {
        $lines = array_map(fn ($l) => trim(str_replace('**', '', $l)), preg_split('/\R/', trim($text)));
        $marked = [];
        foreach ($lines as $i => $line) {
            $registration = $i === 1 && preg_match('/\d{4,}/', $line) && ! str_contains($line, ',');
            $marked[] = $line !== '' && ($i === 0 || $registration) ? "**{$line}**" : $line;
        }

        return implode("\n", $marked);
    }

    /**
     * Who signs the document (its last signing block): each one's name and first label, e.g.
     * ["ALI BIN TEST", "Director"]. They also sign at the foot of every page but the last.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function signers(array $spec): array
    {
        $blocks = array_values(array_filter($spec['blocks'] ?? [], fn ($b) => ($b['kind'] ?? null) === 'signatures'));
        $rows = $blocks ? end($blocks)['rows'] : [];

        return array_values(array_map(fn ($r) => [Inline::plain((string) ($r[0] ?? '')), Inline::plain((string) ($r[1] ?? ''))],
            array_filter($rows, fn ($r) => trim((string) ($r[0] ?? '')) !== '')));
    }

    /** Kinds laid out from `rows`; `text` is unused. */
    private const ROW_KINDS = ['details', 'table', 'signatures'];

    private const MAX_BLOCKS = 400;

    private const MAX_TEXT = 8000;

    public function __construct(private DocxRenderer $docx, private PdfRenderer $pdf) {}

    /**
     * The tool's value for a document without a letterhead: the default. A drafted document
     * carries the firm's letterhead only when the staff member explicitly asks for it;
     * otherwise only the AR, BO and FS reminder letters do.
     */
    public const NO_LETTERHEAD = 'none';

    /** The firms whose letterhead a document can carry (config/reminders.php "firms"). */
    public static function letterheads(): array
    {
        return array_keys(config('reminders.firms', []));
    }

    /**
     * A firm's letterhead for a document: its name, registration, address line and logo
     * file (null if the firm is unknown or has no name set up).
     */
    public static function letterhead(?string $firm): ?array
    {
        $details = $firm ? config("reminders.firms.{$firm}") : null;
        if (! $details || blank($details['name'] ?? null)) {
            return null;
        }
        $logo = resource_path('letterheads/'.($details['logo'] ?? ''));

        return [
            'name' => $details['name'],
            'registration' => $details['registration'] ?? '',
            'contact' => trim(implode('  ·  ', array_filter([
                $details['address'] ?? null,
                ($details['tel'] ?? null) ? 'Tel: '.$details['tel'] : null,
                ($details['email'] ?? null) ? 'Email: '.$details['email'] : null,
            ]))),
            // The footer lines on the office's letters: the address, then phone and email.
            'footer' => [
                (string) ($details['address'] ?? ''),
                trim(($details['tel'] ?? null) ? 'Tel: '.$details['tel'] : ''),
                trim(($details['email'] ?? null) ? 'Email: '.$details['email'] : ''),
            ],
            'logo' => ($details['logo'] ?? null) && is_file($logo) ? $logo : null,
            'style' => $details['style'] ?? '',
        ];
    }

    /** @return list<string> what is wrong with the spec (empty if it can be rendered) */
    public static function problems(array $spec): array
    {
        $problems = [];
        $letterhead = $spec['letterhead'] ?? null;
        if (! in_array($letterhead, [null, self::NO_LETTERHEAD], true) && ! self::letterhead($letterhead)) {
            $problems[] = 'letterhead must be one of '.implode(', ', self::letterheads()).' or '.self::NO_LETTERHEAD;
        }
        if (trim((string) ($spec['title'] ?? '')) === '') {
            $problems[] = 'title is empty';
        }
        $blocks = $spec['blocks'] ?? null;
        if (! is_array($blocks) || $blocks === []) {
            return [...$problems, 'blocks is empty'];
        }
        if (count($blocks) > self::MAX_BLOCKS) {
            $problems[] = 'more than '.self::MAX_BLOCKS.' blocks';
        }
        foreach (array_values($blocks) as $i => $block) {
            $kind = $block['kind'] ?? null;
            if (! in_array($kind, self::KINDS, true)) {
                $problems[] = "block {$i}: unknown kind ".json_encode($kind);

                continue;
            }
            if (! is_string($block['text'] ?? '') || mb_strlen($block['text'] ?? '') > self::MAX_TEXT) {
                $problems[] = "block {$i}: text must be a string of at most ".self::MAX_TEXT.' characters';
            }
            $rows = $block['rows'] ?? [];
            if (in_array($kind, self::ROW_KINDS, true)) {
                $valid = is_array($rows) && $rows !== [] && collect($rows)->every(
                    fn ($r) => is_array($r) && collect($r)->every(fn ($c) => is_string($c))
                );
                if (! $valid) {
                    $problems[] = "block {$i}: {$kind} needs rows of text cells";
                }
            } elseif (trim($block['text'] ?? '') === '' && ! in_array($kind, ['rule', 'page_break'], true)) {
                $problems[] = "block {$i}: {$kind} has no text";
            }
        }

        return $problems;
    }

    /** Every [[gap]] in the spec, once each. */
    public static function gaps(array $spec): array
    {
        $texts = [];
        foreach ($spec['blocks'] as $block) {
            $texts[] = $block['text'] ?? '';
            foreach ($block['rows'] ?? [] as $row) {
                array_push($texts, ...array_map('strval', $row));
            }
        }

        return Inline::gaps($texts);
    }

    /** A safe file name (no path or reserved characters), without extension. */
    public static function fileName(string $name): string
    {
        $name = str_replace('&', 'and', $name);
        $name = preg_replace('/[^\pL\pN ._(),\'-]+/u', ' ', $name);
        $name = trim(preg_replace('/\s+/', ' ', $name), ' .');

        return Str::limit($name, 150, '') ?: 'Document';
    }

    /**
     * "<document> - <COMPANY>", as the reminder letters are named, unless
     * the name already has the company in it.
     */
    public static function withCompany(string $name, string $company): string
    {
        $company = trim($company);
        $key = fn (string $s) => preg_replace('/[^a-z0-9]+/', '', strtolower(str_replace('&', 'and', $s)));
        if ($company === '' || ($key($company) !== '' && str_contains($key($name), $key($company)))) {
            return $name;
        }

        return trim($name).' - '.$company;
    }

    /** @param  array<string, mixed>  $extra  from the backend, not the assistant: e.g. orientation, final */
    public function write(Conversation $conversation, array $spec, array $extra = []): Document
    {
        $spec = [
            'title' => trim($spec['title']),
            'file_name' => (string) ($spec['file_name'] ?? ''),
            'company' => trim((string) ($spec['company'] ?? '')),
            'set' => trim((string) ($spec['set'] ?? '')),
            'letterhead' => ($spec['letterhead'] ?? null) === self::NO_LETTERHEAD ? null : ($spec['letterhead'] ?? null),
            'blocks' => array_values(array_map(fn ($b) => [
                'kind' => $b['kind'],
                'text' => (string) ($b['text'] ?? ''),
                'rows' => array_values(array_map(fn ($r) => array_values(array_map('strval', $r)), $b['rows'] ?? [])),
            ] + array_intersect_key($b, ['widths' => 1, 'min_height' => 1]), $spec['blocks'])),
        ] + $extra;
        $name = self::fileName(self::withCompany($spec['file_name'] !== '' ? $spec['file_name'] : $spec['title'], $spec['company']));

        return $this->store($conversation, $spec, $name);
    }

    /**
     * A statutory form filled in from the office's own Word file (see Forms), e.g. a Section
     * 201 declaration named "Section 201 - <person> - <COMPANY>".
     */
    public function writeForm(Conversation $conversation, string $form, array $fields, string $set = ''): Document
    {
        $fields = array_map(fn ($v) => trim((string) $v), array_intersect_key($fields, array_flip(Forms::FORMS[$form]['fields'])));
        $title = Forms::FORMS[$form]['title'].' - '.$fields['name'];
        $spec = [
            'title' => $title,
            'file_name' => $title,
            'company' => $fields['company'],
            'set' => trim($set),
            'letterhead' => null,
            'form' => $form,
            'fields' => $fields,
            'blocks' => [],
        ];

        return $this->store($conversation, $spec, self::fileName(self::withCompany($title, $fields['company'])));
    }

    /**
     * A final copy of a draft: the same content without the DRAFT mark, as a new document
     * (the draft is kept), marked with which copy it is ("Client's Copy") at the top right
     * and in its file name. Only for a draft with no [[gaps]] left.
     */
    public function finalCopy(Conversation $conversation, Document $draft, ?string $copy = null): Document
    {
        $spec = ['final' => true, 'copy' => $copy] + $draft->spec;

        return $this->store($conversation, $spec, self::fileName($copy ? "{$draft->file_name} ({$copy})" : $draft->file_name));
    }

    private function store(Conversation $conversation, array $spec, string $name): Document
    {
        $document = Document::create([
            'conversation_id' => $conversation->id,
            'title' => Str::limit($spec['title'], 250, ''),
            'file_name' => $name,
            'spec' => $spec,
            'unresolved' => self::gaps($spec),
            'docx_path' => '',
            'pdf_path' => '',
        ]);
        $disk = Storage::disk('local');
        $dir = "documents/{$conversation->id}/{$document->id}";
        $disk->makeDirectory($dir);
        $docx = "{$dir}/{$name}.docx";
        $pdf = "{$dir}/{$name}.pdf";
        $this->docx->render($spec, $disk->path($docx));
        $pages = $this->pdf->render($spec, $disk->path($pdf));
        $document->update(['docx_path' => $docx, 'pdf_path' => $pdf, 'pages' => $pages]);

        return $document;
    }

    /**
     * The documents drafted for one request as one combined PDF (to check and print) and
     * one zip of the Word files (to edit), named after their matter and company,
     * e.g. "Adoption of Accounts - ABC SDN. BHD. (all documents).pdf".
     *
     * @param  list<Document>  $documents
     */
    public function bundle(Conversation $conversation, array $documents, ?string $part = null): DocumentBundle
    {
        // The matter most of them name (the first named, on a tie), and the part of it ("complete").
        $sets = array_count_values(array_filter(array_map(fn (Document $d) => trim((string) ($d->spec['set'] ?? '')), $documents)));
        arsort($sets);
        $set = (string) (array_key_first($sets) ?? 'Documents').($part !== null ? " - {$part}" : '');
        $companies = array_unique(array_map(fn (Document $d) => (string) ($d->spec['company'] ?? ''), $documents));
        $title = count($companies) === 1 ? self::withCompany($set, $companies[0]) : $set;
        $name = self::fileName($title);

        $bundle = DocumentBundle::create([
            'conversation_id' => $conversation->id,
            'title' => Str::limit($title, 250, ''),
            'file_name' => $name,
            'pdf_path' => '',
            'zip_path' => '',
        ]);
        $disk = Storage::disk('local');
        $dir = "documents/{$conversation->id}/bundles/{$bundle->id}";
        $disk->makeDirectory($dir);
        // Final copies are named so, beside the drafts' files; filled-in forms as forms.
        $all = fn (string $key) => ! in_array(false, array_map(fn (Document $d) => (bool) ($d->spec[$key] ?? false), $documents), true);
        [$pdfLabel, $zipLabel] = match (true) {
            $all('filled') => ['all forms', 'Word files'],
            $all('final') => ['final, all documents', 'final Word files'],
            default => ['all documents', 'Word files'],
        };
        $pdf = "{$dir}/{$name} ({$pdfLabel}).pdf";
        $zip = "{$dir}/{$name} ({$zipLabel}).zip";

        $pages = $this->pdf->renderAll($title, array_map(fn (Document $d) => $disk->path($d->pdf_path), $documents), $disk->path($pdf));

        $archive = new ZipArchive;
        if ($archive->open($disk->path($zip), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Cannot create {$zip}");
        }
        $used = [];
        foreach ($documents as $document) {
            $entry = $document->file_name;
            for ($n = 2; isset($used[strtolower($entry)]); $n++) {
                $entry = "{$document->file_name} ({$n})";
            }
            $used[strtolower($entry)] = true;
            $archive->addFile($disk->path($document->docx_path), "{$entry}.docx");
        }
        $archive->close();

        $bundle->update(['pdf_path' => $pdf, 'zip_path' => $zip, 'pages' => $pages]);
        Document::whereIn('id', array_map(fn (Document $d) => $d->id, $documents))->update(['bundle_id' => $bundle->id]);

        return $bundle;
    }
}
