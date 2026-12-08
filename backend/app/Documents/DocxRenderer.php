<?php

namespace App\Documents;

use PhpOffice\PhpWord\Element\AbstractContainer;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Shared\Converter;
use PhpOffice\PhpWord\SimpleType\Jc;
use PhpOffice\PhpWord\Style\Tab;
use RuntimeException;
use ZipArchive;

/** Renders a document spec (see DocumentWriter) as an editable Word file. */
class DocxRenderer
{
    private const INDENT = 567; // 1 cm in twips

    private const SIGN_LINE = '______________________________';

    public function render(array $spec, string $path): void
    {
        if (isset($spec['form'])) {
            Forms::docx($spec, $path);

            return;
        }
        Settings::setOutputEscapingEnabled(true);
        $word = new PhpWord;
        $word->setDefaultFontName(config('documents.font'));
        $word->setDefaultFontSize(config('documents.font_size'));
        // As in the office's documents: single-spaced, a blank line between paragraphs.
        $word->setDefaultParagraphStyle(['spaceAfter' => 230, 'spaceBefore' => 0]);
        $word->getDocInfo()->setTitle($spec['title']);

        $margin = Converter::cmToTwip(config('documents.margin_cm'));
        $this->landscape = ($spec['orientation'] ?? null) === 'landscape';
        $section = $word->addSection([
            'paperSize' => 'A4',
            'orientation' => $this->landscape ? 'landscape' : 'portrait',
            'marginTop' => $margin, 'marginBottom' => $margin, 'marginLeft' => $margin, 'marginRight' => $margin,
        ]);
        // Top right: DRAFT on a draft; on a final copy, which copy it is ("Client's Copy").
        if (! ($spec['final'] ?? false)) {
            $section->addHeader()->addText(config('documents.draft_label'), ['bold' => true, 'color' => 'C00000'], ['alignment' => Jc::END]);
        } elseif ($spec['copy'] ?? null) {
            $section->addHeader()->addText($spec['copy'], ['bold' => true, 'color' => '0033C0'], ['alignment' => Jc::END]); // blue
        }
        $footer = $section->addFooter();
        $firm = DocumentWriter::letterhead($spec['letterhead'] ?? null);
        $this->conditional = [];
        if ($signers = DocumentWriter::signers($spec)) {
            $this->pageSigning($footer, $signers);
        }
        if ($firm) {
            $this->letterheadFooter($footer, $firm);
        }
        $footer->addPreserveText('Page {PAGE} of {NUMPAGES}', ['size' => 8, 'color' => '666666'], ['alignment' => Jc::CENTER]);

        if ($firm) {
            $this->letterhead($section, $firm);
        }

        $number = 0;
        $blocks = array_values($spec['blocks']);
        foreach ($blocks as $i => $block) {
            $number = $block['kind'] === 'numbered' ? $number + 1 : 0;
            // The line before a signing block stays on its page ("I/We … acknowledge", "CONFIRMED BY …").
            $this->block($section, $block, $number, ($blocks[$i + 1]['kind'] ?? null) === 'signatures', $i === count($blocks) - 1);
        }

        IOFactory::createWriter($word, 'Word2007')->save($path);
        if ($this->conditional) {
            $this->showBeforeLastPage($path);
        }
    }

    /** Texts in the footer shown only on pages before the last (see showBeforeLastPage). */
    private array $conditional = [];

    /**
     * The signatories' signing lines at the foot of every page but the last:
     * a borderless table in the footer, each signatory with space to sign, a line, the name and
     * the designation. Each text is wrapped in an IF field that shows it only while there are
     * more pages, so on the last page (which has the signing block) the rows shrink to nothing.
     *
     * @param  list<array{0: string, 1: string}>  $signers
     */
    private function pageSigning(AbstractContainer $footer, array $signers): void
    {
        $per = max(2, min(PdfRenderer::PAGE_SIGN_PER_ROW, count($signers)));
        $slot = intdiv($this->contentWidth(), $per);
        $table = $footer->addTable(['cellMargin' => 0]);
        $tiny = ['spaceAfter' => 0, 'spaceBefore' => 0];
        foreach (array_chunk($signers, $per) as $row) {
            $lines = [
                ["\u{00A0}", ['size' => 30]],                                 // about 1.4 cm to sign (Word drops a plain space)
                [str_repeat('_', $per === 2 ? 46 : 22), ['size' => 7.5]],
                [null, ['size' => 7.5]],                                      // the name
                [null, ['size' => 7.5]],                                      // the designation
            ];
            foreach ($lines as $n => [$fixed, $font]) {
                $table->addRow();
                for ($c = 0; $c < $per; $c++) {
                    $text = $fixed ?? ($row[$c][$n - 2] ?? '');
                    $cell = $table->addCell($slot);
                    if (! isset($row[$c]) || trim($text) === '' && $fixed === null) {
                        $cell->addText('', ['size' => 1], $tiny);

                        continue;
                    }
                    $this->conditional[] = $text;
                    $cell->addText('@@IF'.(count($this->conditional) - 1).'@@', $font, $tiny);
                }
            }
        }
    }

    /**
     * Replaces each footer placeholder with { IF { PAGE } < { NUMPAGES } "text" "" }, and makes
     * its paragraph mark tiny, so the text is there only on pages before the last.
     */
    private function showBeforeLastPage(string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException("Cannot open {$path}");
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (! preg_match('#^word/footer\d*\.xml$#', $name)) {
                continue;
            }
            $xml = (string) $zip->getFromName($name);
            $xml = preg_replace_callback('#<w:r>(<w:rPr>.*?</w:rPr>)?<w:t[^>]*>@@IF(\d+)@@</w:t></w:r>#s',
                fn ($m) => self::ifBeforeLastPage($this->conditional[(int) $m[2]], $m[1]), $xml);
            // The paragraphs that held one: a 1 pt paragraph mark, so an empty row is no height.
            $xml = preg_replace('#<w:pPr>((?:(?!</w:pPr>).)*?)</w:pPr>(?=(?:(?!</w:p>).)*?w:fldCharType="begin")#s',
                '<w:pPr>$1<w:rPr><w:sz w:val="2"/><w:szCs w:val="2"/></w:rPr></w:pPr>', $xml);
            $zip->addFromString($name, $xml);
        }
        $zip->close();
    }

    /** The field runs for { IF { PAGE } < { NUMPAGES } "text" "" }, its last result the text. */
    private static function ifBeforeLastPage(string $text, string $rPr): string
    {
        $text = htmlspecialchars(str_replace('"', "'", $text), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $run = fn (string $inner) => "<w:r>{$rPr}{$inner}</w:r>";
        $code = fn (string $code) => $run('<w:instrText xml:space="preserve">'.$code.'</w:instrText>');
        $char = fn (string $type) => $run('<w:fldChar w:fldCharType="'.$type.'"/>');
        $field = fn (string $name, string $result) => $char('begin').$code(" {$name} ").$char('separate').$run("<w:t>{$result}</w:t>").$char('end');

        return $char('begin').$code(' IF ').$field('PAGE', '1').$code(' &lt; ').$field('NUMPAGES', '2')
            .$code(' "'.$text.'" "" ').$char('separate').$run('<w:t xml:space="preserve">'.$text.'</w:t>').$char('end');
    }

    /**
     * The firm's letterhead as on the office's own letters: the logo on
     * the left and, beside it, the firm's name (16 pt bold) with its registration number
     * below, centred; the address and contacts go in the footer (letterheadFooter).
     */
    private function letterhead(Section $section, array $firm): void
    {
        $width = $this->contentWidth();
        $logo = (int) Converter::cmToTwip(3.8);
        $table = $section->addTable(['cellMargin' => 0]);
        $table->addRow();
        $cell = $table->addCell($logo, ['valign' => 'center']);
        if ($firm['logo']) {
            $cell->addImage($firm['logo'], ['height' => 98, 'alignment' => Jc::START]); // about 2.6 cm
        } else {
            $cell->addText('', [], ['spaceAfter' => 0]);
        }
        $cell = $table->addCell($width - $logo, ['valign' => 'center']);
        $serif = $firm['style'] === 'serif';
        $cell->addText($firm['name'], ['bold' => true, 'size' => 16, 'name' => $serif ? 'Times New Roman' : 'Arial'], ['alignment' => Jc::CENTER, 'spaceAfter' => 0]);
        $cell->addText($firm['registration'], ['bold' => true, 'size' => 10, 'name' => $serif ? 'Times New Roman' : 'Arial'], ['alignment' => Jc::CENTER, 'spaceAfter' => 0]);
        $section->addText('', [], ['spaceAfter' => 240]);
    }

    /** The address on one line, then the phone on the left and the email on the right (Arial Narrow 9 pt). */
    private function letterheadFooter(AbstractContainer $footer, array $firm): void
    {
        [$address, $tel, $email] = $firm['footer'];
        $font = ['name' => 'Arial Narrow', 'size' => 9];
        $footer->addText($address, $font, ['spaceAfter' => 0]);
        $footer->addText("{$tel}\t{$email}", $font, ['spaceAfter' => 120, 'tabs' => [new Tab('right', $this->contentWidth())]]);
    }

    private function block(Section $section, array $block, int $number, bool $keepWithNext = false, bool $last = false): void
    {
        $text = $block['text'];
        $size = config('documents.font_size');
        $keep = $keepWithNext ? ['keepNext' => true, 'keepLines' => true] : [];
        match ($block['kind']) {
            'company_header' => $this->runs($section, DocumentWriter::companyHeader($text), ['alignment' => Jc::CENTER, 'keepNext' => true, 'keepLines' => true], [], ['size' => $size + 2]),
            'title' => $this->runs($section, $text, ['alignment' => Jc::CENTER, 'keepNext' => true], ['bold' => true]),
            'heading' => $this->runs($section, $text, ['keepNext' => true, 'spaceAfter' => 0], ['bold' => true]),
            'paragraph' => $this->runs($section, $text, ['alignment' => $this->alignment($text)] + $keep),
            'centred' => $this->runs($section, $text, ['alignment' => Jc::CENTER] + $keep),
            'bullet' => $this->runs($section, "•\t".$text, $this->hanging($text)),
            'numbered' => $this->runs($section, "{$number}.\t".$text, $this->hanging($text)),
            'details' => $this->table($section, $block['rows'], false),
            'table' => $this->table($section, $block['rows'], true, $block['widths'] ?? null, $block['min_height'] ?? null),
            'signatures' => $this->signatures($section, $block['rows'], $last),
            'rule' => $section->addText('', [], ['borderBottomSize' => 8, 'borderBottomColor' => '000000', 'spaceAfter' => 240]),
            'page_break' => $section->addPageBreak(),
        };
    }

    /**
     * Justified, except text with line breaks (an address, a list of lines): Word stretches
     * each line that ends in a line break across the page (an addressee's
     * name spread across the page).
     */
    private function alignment(string $text): string
    {
        return preg_match('/\R/', $text) ? Jc::START : Jc::BOTH;
    }

    private function hanging(string $text): array
    {
        return [
            'alignment' => $this->alignment($text),
            'indentation' => ['left' => self::INDENT, 'hanging' => self::INDENT],
            'tabs' => [new Tab('left', self::INDENT)],
        ];
    }

    /**
     * One paragraph with inline formatting; line breaks inside the text are kept. `$firstLine`
     * is added to the font of the first line (the company name in a header).
     */
    private function runs(AbstractContainer $container, string $text, array $paragraph = [], array $font = [], array $firstLine = []): void
    {
        $run = $container->addTextRun($paragraph);
        foreach (Inline::lines($text) as $i => $segments) {
            if ($i > 0) {
                $run->addTextBreak();
            }
            foreach ($segments as $s) {
                $style = $i === 0 ? $firstLine + $font : $font;
                if ($s['bold']) {
                    $style['bold'] = true;
                }
                if ($s['underline']) {
                    $style['underline'] = 'single';
                }
                if ($s['gap']) {
                    $style['fgColor'] = 'yellow';
                }
                $run->addText($s['text'], $style);
            }
        }
    }

    private bool $landscape = false;

    private function contentWidth(): int
    {
        return (int) Converter::cmToTwip(($this->landscape ? 29.7 : 21) - 2 * config('documents.margin_cm'));
    }

    /**
     * "details": borderless label/value rows. "table": a ruled table whose first row is
     * the header.
     */
    /**
     * @param  list<int|float>|null  $shares  relative column widths; equal without them
     * @param  int|float|null  $minHeight  points, for rows below the header (boxes to fill in)
     */
    private function table(Section $section, array $rows, bool $ruled, ?array $shares = null, int|float|null $minHeight = null): void
    {
        $columns = max(1, ...array_map('count', $rows ?: [[]]));
        $width = $this->contentWidth();
        $widths = $ruled || $columns !== 2
            ? array_fill(0, $columns, intdiv($width, $columns))
            : [intdiv($width * 35, 100), intdiv($width * 65, 100)];
        if ($shares !== null && count($shares) === $columns) {
            $widths = array_map(fn ($share) => (int) ($width * $share / array_sum($shares)), $shares);
        }
        $table = $section->addTable($ruled
            ? ['borderSize' => 4, 'borderColor' => '999999', 'cellMargin' => 80]
            : ['cellMargin' => 0]);
        foreach ($rows as $r => $cells) {
            // A table of boxes to fill in repeats its headings on every page, and a row stays whole.
            $table->addRow($minHeight !== null && $r > 0 ? (int) ($minHeight * 20) : null,
                $minHeight !== null ? ['tblHeader' => $r === 0, 'cantSplit' => true] : []);
            for ($c = 0; $c < $columns; $c++) {
                $cell = $table->addCell($widths[$c]);
                $text = (string) ($cells[$c] ?? '');
                // Amounts right-aligned, as in the office's schedules.
                $paragraph = ['spaceAfter' => $ruled ? 0 : 60] + ($ruled && $r > 0 && Inline::alignsRight($text) ? ['alignment' => Jc::END] : []);
                $this->runs($cell, $text, $paragraph, $ruled && $r === 0 ? ['bold' => true] : []);
            }
        }
        $section->addTextBreak(1, null, ['spaceAfter' => 0]);
    }

    /**
     * Signatories side by side, two per line: space to sign, a line, then each one's
     * lines (name, designation, ...).
     *
     * @param  list<list<string>>  $signatories
     */
    private function signatures(Section $section, array $signatories, bool $last = false): void
    {
        $half = intdiv($this->contentWidth(), 2);
        foreach (array_chunk($signatories, 2) as $pair) {
            $table = $section->addTable(['cellMargin' => 0]);
            // About 2.5 cm from the text above to the line, as measured on the office's own
            // documents (2.4-2.7 cm). Was 1.9 cm, then 3.4 cm with the paragraph gap.
            $table->addRow(1200, ['cantSplit' => true]);
            foreach ($pair as $lines) {
                $cell = $table->addCell($half, ['valign' => 'bottom']);
                $cell->addText(self::SIGN_LINE, [], ['spaceAfter' => 0, 'keepNext' => true]);
            }
            $table->addRow(null, ['cantSplit' => true]);
            foreach ($pair as $lines) {
                $this->runs($table->addCell($half), implode("\n", $lines), ['spaceAfter' => 0]);
            }
            // Word needs a paragraph after a table; at the end of the document a tiny one, so
            // it cannot push onto a blank page of its own.
            $section->addTextBreak(1, $last ? ['size' => 1] : null, ['spaceAfter' => $last ? 0 : 240]);
        }
    }
}
