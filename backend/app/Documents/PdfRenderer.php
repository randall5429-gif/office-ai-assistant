<?php

namespace App\Documents;

use Dompdf\Dompdf;
use Dompdf\Options;
use setasign\Fpdi\Fpdi;

/**
 * Renders a document spec (see DocumentWriter) as a PDF, laid out like the Word file.
 * Pure PHP (Dompdf), so the AI PC needs no Word or LibreOffice.
 */
class PdfRenderer
{
    private const SIGN_LINE = '______________________________';

    /** Height kept free at the foot of each page for one row of page signing lines. */
    private const PAGE_SIGN_ROW_CM = 2.6;

    /** Signatories side by side in one row of page signing lines. */
    public const PAGE_SIGN_PER_ROW = 4;

    /**
     * Writes the PDF and returns its page count. A document that runs over more than one page
     * and has signatures gets the signatories' signing lines at the foot of every page before
     * the last ("if second page got signature, the first page also need
     * signature"); it is laid out again with room kept for them.
     */
    public function render(array $spec, string $path): int
    {
        $count = $this->output($this->html($spec), $path, self::marks($spec));
        $signers = DocumentWriter::signers($spec);
        if ($count > 1 && $signers) {
            $rows = (int) ceil(count($signers) / self::PAGE_SIGN_PER_ROW);
            $count = $this->output($this->html($spec, $rows * self::PAGE_SIGN_ROW_CM), $path, ['signers' => $signers] + self::marks($spec));
        }

        return $count;
    }

    /**
     * Joins documents already rendered (each with its own page numbers, marks and footers)
     * into one PDF to check and print, and returns its page count (one PDF
     * per request).
     *
     * @param  list<string>  $paths
     */
    public function renderAll(string $title, array $paths, string $path): int
    {
        $pdf = new Fpdi;
        $pdf->SetTitle($title, true);
        $pdf->SetAutoPageBreak(false);
        // A document whose PDF could not be made (e.g. Word failed on a filled form) is left out.
        foreach (array_filter($paths, fn ($p) => is_file($p) && filesize($p) > 0) as $source) {
            $pages = $pdf->setSourceFile($source);
            for ($i = 1; $i <= $pages; $i++) {
                $template = $pdf->importPage($i);
                $size = $pdf->getTemplateSize($template);
                $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
                $pdf->useTemplate($template);
            }
        }
        $pdf->Output('F', $path);

        return $pdf->PageNo();
    }

    /**
     * What is drawn on each page of a document: its letterhead footer lines (address; phone
     * and email) or null, whether it is marked DRAFT (not on a final copy) or which copy it
     * is, and the page signing lines (signers) if any.
     *
     * @return array{footer: ?array, draft: bool, copy: ?string}
     */
    private static function marks(array $spec): array
    {
        return [
            'footer' => isset($spec['form']) ? null : (DocumentWriter::letterhead($spec['letterhead'] ?? null)['footer'] ?? null),
            'draft' => ! ($spec['final'] ?? false),
            'copy' => ($spec['final'] ?? false) ? ($spec['copy'] ?? null) : null,
            'orientation' => $spec['orientation'] ?? 'portrait',
        ];
    }

    private function output(string $html, string $path, array $marks): int
    {
        $options = new Options([
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'fontCache' => storage_path('framework/cache'),
            'tempDir' => storage_path('framework/cache'),
            'defaultPaperSize' => 'a4',
        ]);
        $pdf = new Dompdf($options);
        $pdf->setPaper('a4', $marks['orientation'] ?? 'portrait');
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->render();
        $this->pageMarks($pdf, $marks);
        file_put_contents($path, $pdf->output());

        return $pdf->getCanvas()->get_page_count();
    }

    /**
     * Drawn on every page (Dompdf's CSS has no page total): "Page X of Y" centred in the
     * bottom margin; above it, on a document with the firm's letterhead, the firm's address,
     * then its phone (left) and email (right), as on the office's letters; "DRAFT" (or which
     * final copy) at the top right; and on every page but the last, the page signing lines.
     */
    private function pageMarks(Dompdf $pdf, array $marks): void
    {
        $canvas = $pdf->getCanvas();
        $metrics = $pdf->getFontMetrics();
        $font = $metrics->getFont(config('documents.pdf_font'));
        $bold = $metrics->getFont(config('documents.pdf_font'), 'bold');
        $margin = config('documents.margin_cm') * 72 / 2.54;
        $label = config('documents.draft_label');
        $canvas->page_script(function (int $page, int $count, $canvas) use ($marks, $metrics, $font, $bold, $margin, $label) {
            $width = $canvas->get_width();
            $height = $canvas->get_height();
            // Top right: DRAFT (red) on a draft; which copy it is (blue) on a final copy.
            $mark = $marks['draft'] ? $label : $marks['copy'];
            if ($mark !== null) {
                $size = config('documents.font_size');
                $colour = $mark === $label ? [0.75, 0, 0] : [0, 0.2, 0.75]; // DRAFT red, the copies blue
                $canvas->text($width - $margin - $metrics->getTextWidth($mark, $bold, $size), $margin - 40, $mark, $bold, $size, $colour);
            }
            if ($page < $count && ($marks['signers'] ?? [])) {
                $this->pageSigning($canvas, $metrics, $font, $marks['signers'], $margin, $width, $height);
            }
            if ($footer = $marks['footer']) {
                [$address, $tel, $email] = $footer;
                $size = 7.5;
                $room = $width - 2 * $margin;
                while ($size > 5 && $metrics->getTextWidth($address, $font, $size) > $room) {
                    $size -= 0.25;
                }
                $canvas->text($margin, $height - $margin + 10, $address, $font, $size, [0, 0, 0]);
                $canvas->text($margin, $height - $margin + 20, $tel, $font, 7.5, [0, 0, 0]);
                $canvas->text($width - $margin - $metrics->getTextWidth($email, $font, 7.5), $height - $margin + 20, $email, $font, 7.5, [0, 0, 0]);
            }
            $text = "Page {$page} of {$count}";
            $canvas->text(($width - $metrics->getTextWidth($text, $font, 8)) / 2, $height - $margin / 2 + 4, $text, $font, 8, [0.4, 0.4, 0.4]);
        });
    }

    /**
     * The signatories' signing lines in the room kept above the bottom margin: up to four
     * side by side, each a line with the name and designation below.
     *
     * @param  list<array{0: string, 1: string}>  $signers
     */
    private function pageSigning($canvas, $metrics, $font, array $signers, float $margin, float $width, float $height): void
    {
        $rowHeight = self::PAGE_SIGN_ROW_CM * 72 / 2.54;
        $rows = array_chunk($signers, self::PAGE_SIGN_PER_ROW);
        // As wide as the signing block's lines for two; narrower for three or four.
        $slot = ($width - 2 * $margin) / max(2, min(self::PAGE_SIGN_PER_ROW, count($signers)));
        foreach ($rows as $r => $row) {
            $top = $height - $margin - (count($rows) - $r) * $rowHeight;
            $y = $top + $rowHeight - 24; // about 1.6 cm to sign above the line
            foreach ($row as $c => [$name, $designation]) {
                $x = $margin + $c * $slot;
                $canvas->line($x, $y, $x + $slot - 14, $y, [0, 0, 0], 0.6);
                $canvas->text($x, $y + 3, $metrics->getTextWidth($name, $font, 7.5) > $slot - 14 ? mb_substr($name, 0, 28).'…' : $name, $font, 7.5, [0, 0, 0]);
                $canvas->text($x, $y + 12, $designation, $font, 7.5, [0, 0, 0]);
            }
        }
    }

    /** @param  float  $reserveCm  extra room at the foot of each page (for page signing lines) */
    public function html(array $spec, float $reserveCm = 0): string
    {
        return $this->page($spec['title'], [$this->body($spec)], $reserveCm);
    }

    /** A document's letterhead (if any) and blocks. */
    private function body(array $spec): string
    {
        if (isset($spec['form'])) {
            return Forms::html($spec);
        }
        $body = $this->letterhead(DocumentWriter::letterhead($spec['letterhead'] ?? null))."\n";
        $number = 0;
        $blocks = array_values($spec['blocks']);
        $joined = [];
        foreach ($blocks as $i => $block) {
            $number = $block['kind'] === 'numbered' ? $number + 1 : 0;
            if (isset($joined[$i])) {
                continue;
            }
            $html = $this->block($block, $number);
            // The line before a signing block stays on its page with it, as in the Word file.
            if ($block['kind'] !== 'signatures' && ($blocks[$i + 1]['kind'] ?? null) === 'signatures') {
                $html = '<div class="keep">'.$html.$this->block($blocks[$i + 1], 0).'</div>';
                $joined[$i + 1] = true;
            }
            $body .= $html."\n";
        }

        return $body;
    }

    /** @param  list<string>  $bodies  documents, each starting on a new page */
    private function page(string $title, array $bodies, float $reserveCm = 0): string
    {
        $margin = config('documents.margin_cm');
        $bottom = $margin + $reserveCm;
        $font = config('documents.pdf_font');
        $size = config('documents.font_size');
        $body = implode("<div class=\"break\"></div>\n", $bodies);
        $title = e($title);
        $forms = Forms::CSS;

        return <<<HTML
<!doctype html>
<html><head><meta charset="utf-8"><title>{$title}</title>
<style>
@page { margin: {$margin}cm {$margin}cm {$bottom}cm {$margin}cm; }
body { font-family: {$font}; font-size: {$size}pt; line-height: 1.15; color: #000; }
p { margin: 0 0 11.5pt; } /* a blank line between paragraphs, as in the office's documents */
.justify { text-align: justify; }
.company { text-align: center; page-break-after: avoid; }
.company .name { font-size: 1.2em; }
.title { text-align: center; font-weight: bold; page-break-after: avoid; }
.heading { font-weight: bold; margin-bottom: 0; page-break-after: avoid; } /* the text follows straight on */
.keep { page-break-inside: avoid; }
.centred { text-align: center; }
.rule { border-bottom: 1pt solid #000; margin: 0 0 10pt; }
table { border-collapse: collapse; width: 100%; margin: 0 0 10pt; }
td { vertical-align: top; padding: 0 0 3pt; }
table.item td.n { width: 1cm; }
table.item { margin-bottom: 8pt; }
table.details td.label { width: 35%; padding-right: 6pt; }
table.ruled td { border: 0.5pt solid #999; padding: 3pt 4pt; }
table.ruled tr.first td { font-weight: bold; }
table.ruled td.amount { text-align: right; }
table.sign { margin-top: 60pt; margin-bottom: 6pt; page-break-inside: avoid; } /* about 2.5 cm to sign with the paragraph gap, as on the office's documents */
table.sign td { width: 50%; padding-right: 12pt; }
.gap { display: inline-block; vertical-align: -2.5pt; background: #fff200; font-weight: bold; } /* a box of its own: Dompdf misplaces inline backgrounds on centred lines */
.break { page-break-after: always; }
table.letterhead { width: 100%; margin: 0 0 16pt; }
table.letterhead td { vertical-align: middle; padding: 0; }
table.letterhead td.logo { width: 3.8cm; }
table.letterhead td.logo img { height: 2.6cm; }
table.letterhead td.firm { text-align: center; }
table.letterhead .name { font-family: Helvetica, Arial, sans-serif; font-weight: bold; font-size: 16pt; }
table.letterhead .reg { font-family: Helvetica, Arial, sans-serif; font-weight: bold; font-size: 10pt; }
table.letterhead.serif .name, table.letterhead.serif .reg { font-family: Times-Roman, "Times New Roman", serif; }
{$forms}
</style></head>
<body>
{$body}
</body></html>
HTML;
    }

    /** The firm's letterhead (as on its reminder letters), or "" for none. */
    private function letterhead(?array $firm): string
    {
        if (! $firm) {
            return '';
        }
        $logo = $firm['logo'] ? '<img src="data:image/png;base64,'.base64_encode((string) file_get_contents($firm['logo'])).'" alt="">' : '';

        // As on the office's letters: the logo on the left, the name and number beside it;
        // the address and contacts are in the footer (pageNumbers).
        return '<table class="letterhead '.e($firm['style']).'"><tr><td class="logo">'.$logo.'</td>'
            .'<td class="firm"><div class="name">'.e($firm['name']).'</div><div class="reg">'.e($firm['registration']).'</div></td></tr></table>';
    }

    private function block(array $block, int $number): string
    {
        $text = $this->inline($block['text']);
        // Justified, as the office's documents are (gaps are boxes of their own, so they stay
        // on their text); text with line breaks is left-aligned, as in the Word file.
        $align = preg_match('/\R/', $block['text']) ? '' : ' class="justify"';

        return match ($block['kind']) {
            'company_header' => $this->companyHeader($block['text']),
            'title' => "<p class=\"title\">{$text}</p>",
            'heading' => "<p class=\"heading\">{$text}</p>",
            'paragraph' => "<p{$align}>{$text}</p>",
            'centred' => "<p class=\"centred\">{$text}</p>",
            'bullet' => "<table class=\"item\"><tr><td class=\"n\">&bull;</td><td{$align}>{$text}</td></tr></table>",
            'numbered' => "<table class=\"item\"><tr><td class=\"n\">{$number}.</td><td{$align}>{$text}</td></tr></table>",
            'details' => $this->table($block['rows'], false),
            'table' => $this->table($block['rows'], true, $block['widths'] ?? null, $block['min_height'] ?? null),
            'signatures' => $this->signatures($block['rows']),
            'rule' => '<div class="rule"></div>',
            'page_break' => '<div class="break"></div>',
        };
    }

    /** Centred lines, the company name a size larger (as DocxRenderer). */
    private function companyHeader(string $text): string
    {
        $lines = explode("\n", DocumentWriter::companyHeader($text));
        $name = '<span class="name">'.$this->inline(array_shift($lines)).'</span>';

        return '<p class="company">'.implode('<br>', [$name, ...array_map(fn ($l) => $this->inline($l), $lines)]).'</p>';
    }

    /**
     * @param  list<int|float>|null  $shares  relative column widths; automatic without them
     * @param  int|float|null  $minHeight  points, for rows below the header (boxes to fill in)
     */
    private function table(array $rows, bool $ruled, ?array $shares = null, int|float|null $minHeight = null): string
    {
        $columns = max(1, ...array_map('count', $rows ?: [[]]));
        $style = fn (int $r, int $c) => trim(($shares !== null && count($shares) === $columns && $r === 0 ? 'width:'.round(100 * $shares[$c] / array_sum($shares), 2).'%;' : '')
            .($minHeight !== null && $r > 0 ? "height:{$minHeight}pt;" : ''));
        $html = '<table class="'.($ruled ? 'ruled' : 'details').'"'.($shares !== null ? ' style="table-layout:fixed"' : '').'>';
        // A table of boxes to fill in repeats its headings on every page.
        $repeat = $minHeight !== null;
        foreach ($rows as $r => $cells) {
            $html .= ($repeat && $r === 0 ? '<thead>' : '').'<tr'.($ruled && $r === 0 ? ' class="first"' : '').'>';
            for ($c = 0; $c < $columns; $c++) {
                $text = (string) ($cells[$c] ?? '');
                $class = match (true) {
                    ! $ruled && $c === 0 && $columns === 2 => ' class="label"',
                    $ruled && $r > 0 && Inline::alignsRight($text) => ' class="amount"',
                    default => '',
                };
                $css = $style($r, $c);
                $html .= "<td{$class}".($css !== '' ? " style=\"{$css}\"" : '').'>'.$this->inline($text).'</td>';
            }
            $html .= '</tr>'.($repeat && $r === 0 ? '</thead>' : '');
        }

        return $html.'</table>';
    }

    /** Signatories side by side, two per line (as in DocxRenderer). */
    private function signatures(array $signatories): string
    {
        $html = '';
        foreach (array_chunk($signatories, 2) as $pair) {
            $html .= '<table class="sign"><tr>';
            foreach ($pair as $lines) {
                $html .= '<td>'.self::SIGN_LINE.'<br>'.$this->inline(implode("\n", $lines)).'</td>';
            }
            $html .= str_repeat('<td></td>', 2 - count($pair)).'</tr></table>';
        }

        return $html;
    }

    private function inline(string $text): string
    {
        $lines = [];
        foreach (Inline::lines($text) as $segments) {
            $line = '';
            foreach ($segments as $s) {
                $t = e($s['text']);
                if ($s['bold']) {
                    $t = "<b>{$t}</b>";
                }
                if ($s['underline']) {
                    $t = "<u>{$t}</u>";
                }
                if ($s['gap']) {
                    $t = "<span class=\"gap\">{$t}</span>";
                }
                $line .= $t;
            }
            $lines[] = $line;
        }

        return implode('<br>', $lines);
    }
}
