<?php

namespace App\Forms;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * A Word form someone else made (a government form, a bank's form) filled in place: the
 * file's own layout is kept and only the filled text changes ("it
 * shouldn't change the format").
 *
 * Opening it numbers what can be filled:
 *   - B<n>: each top-level block of the body (paragraph or table), for repeating or removing
 *     a range ("Table B" once per shareholder);
 *   - P<n>: every paragraph, in tables, headers and footers too, for adding text after a
 *     label, into an empty cell, or in place of a placeholder ("………", "____");
 *   - F<n>: each run of red text, the form's own "fill this" marks.
 * The assistant writes a plan against those ids (see fill()); the values come from FormValue.
 * Filled text is black; a value nobody has is left as a highlighted gap.
 */
class WordForm
{
    public const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /** Our own marks on the elements while filling; removed before saving. */
    private const FF = 'urn:officeai:form';

    /** @var array<string, DOMDocument> part name => XML, the body first, then headers and footers */
    private array $parts = [];

    /** @var array<string, string> field id => example text */
    private array $fields = [];

    /** @var array<string, ?int> field id => the body block it is in (null in a header or footer) */
    private array $fieldBlock = [];

    private int $blocks = 0;

    private int $paragraphs = 0;

    private function __construct(private string $path) {}

    public static function open(string $path): self
    {
        $form = new self($path);
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('Not a Word (.docx) file.');
        }
        $names = ['word/document.xml'];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (preg_match('#^word/(header|footer)\d*\.xml$#', $name)) {
                $names[] = $name;
            }
        }
        foreach ($names as $name) {
            $xml = $zip->getFromName($name);
            if ($xml === false) {
                throw new RuntimeException("The file has no {$name}.");
            }
            $dom = new DOMDocument;
            $dom->preserveWhiteSpace = true;
            if (! $dom->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE)) {
                throw new RuntimeException("Cannot read {$name}.");
            }
            $form->parts[$name] = $dom;
        }
        $zip->close();
        $form->number();

        return $form;
    }

    /** Numbers the blocks, paragraphs and red fields, in document order. */
    private function number(): void
    {
        $f = 0;
        foreach ($this->parts as $name => $dom) {
            $x = self::xpath($dom);
            if ($name === 'word/document.xml') {
                foreach ($x->query('/w:document/w:body/*[not(self::w:sectPr)]') as $block) {
                    $block->setAttributeNS(self::FF, 'ff:b', (string) $this->blocks++);
                }
            }
            foreach ($x->query('//w:p') as $p) {
                $p->setAttributeNS(self::FF, 'ff:p', (string) $this->paragraphs++);
                $group = [];
                foreach (self::runs($p) as $run) {
                    $text = self::runText($run);
                    if (self::isRed($run) && $text !== '') {
                        $group[] = $run;

                        continue;
                    }
                    // A space between two red runs stays inside the field.
                    if ($group && trim($text) === '' && $text !== '' && self::nextIsRed($run)) {
                        $group[] = $run;

                        continue;
                    }
                    $this->closeField($group, $f);
                    $group = [];
                }
                $this->closeField($group, $f);
            }
        }
    }

    /** @param  list<DOMElement>  $runs */
    private function closeField(array $runs, int &$f): void
    {
        if ($runs === []) {
            return;
        }
        $id = 'F'.(++$f);
        foreach ($runs as $i => $run) {
            $run->setAttributeNS(self::FF, 'ff:f', $id);
            $run->setAttributeNS(self::FF, 'ff:first', $i === 0 ? '1' : '0');
        }
        $this->fields[$id] = implode('', array_map(fn ($r) => self::runText($r), $runs));
        $block = self::ancestorWith($runs[0], 'b');
        $this->fieldBlock[$id] = $block ? (int) $block->getAttributeNS(self::FF, 'b') : null;
    }

    /** @return array<string, string> field id => example text */
    public function fields(): array
    {
        return $this->fields;
    }

    /**
     * The form as the assistant reads it: every block, table row and paragraph with its
     * id, red fields as ⟦F3: example⟧, and empty paragraphs (empty cells) as ∅.
     */
    public function outline(): string
    {
        $out = [];
        foreach ($this->parts as $name => $dom) {
            $x = self::xpath($dom);
            if ($name === 'word/document.xml') {
                $out[] = '# Body';
                foreach ($x->query('/w:document/w:body/*[not(self::w:sectPr)]') as $block) {
                    $b = 'B'.$block->getAttributeNS(self::FF, 'b');
                    if ($block->localName === 'tbl') {
                        $out[] = "{$b} table:";
                        foreach ($x->query('./w:tr', $block) as $r => $tr) {
                            $cells = [];
                            foreach ($x->query('./w:tc', $tr) as $tc) {
                                $cells[] = implode(' / ', array_map(fn ($p) => $this->paragraphLine($p), iterator_to_array($x->query('.//w:p', $tc))));
                            }
                            $out[] = "  row {$r}: ".implode(' | ', $cells);
                        }
                    } elseif ($block->localName === 'p') {
                        // Empty body paragraphs are spacing; empty cells (in tables) are kept.
                        if (($line = $this->paragraphLine($block, false)) !== '') {
                            $out[] = "{$b} {$line}";
                        }
                    } else {
                        $out[] = "{$b} ({$block->localName})";
                    }
                }
            } else {
                $lines = array_filter(array_map(fn ($p) => $this->paragraphLine($p, false), iterator_to_array($x->query('//w:p'))));
                if ($lines) {
                    $out[] = '# '.(str_contains($name, 'header') ? 'Header' : 'Footer').' ('.basename($name).')';
                    array_push($out, ...array_values($lines));
                }
            }
        }

        return implode("\n", $out);
    }

    private function paragraphLine(DOMElement $p, bool $keepEmpty = true): string
    {
        $id = 'P'.$p->getAttributeNS(self::FF, 'p');
        $text = '';
        $open = null;
        foreach (self::runs($p) as $run) {
            $field = $run->getAttributeNS(self::FF, 'f');
            if ($field !== $open) {
                $text .= $open ? '⟧' : '';
                $text .= $field ? "⟦{$field}: " : '';
                $open = $field ?: null;
            }
            $text .= self::runText($run);
        }
        $text .= $open ? '⟧' : '';
        if (trim($text) === '') {
            return $keepEmpty ? "[{$id}] ∅" : '';
        }

        // One line per paragraph: its own line breaks shown as ⏎.
        return "[{$id}] ".preg_replace(['/[ \t]{3,}/', '/\s*\n\s*/'], ['   ', ' ⏎ '], $text);
    }

    /**
     * Fills the form for one set of data and returns the gaps left (labels of values nobody
     * has). The plan:
     *   repeat: [{from: "B12", to: "B15", for_each: "members"}]  the blocks once per item; the
     *           values inside see that item as `member` (or `director`), `item` and `index`;
     *   remove: [{from: "B16", to: "B35"}]  blocks dropped (e.g. the form's other example copies);
     *   edits:  [{target: "F3", find: "", value: "{company.name}"}]  a red field's text;
     *           [{target: "P40", find: "", value: " {today|date:d/m/Y}"}]  added at the end;
     *           [{target: "P41", find: "………", value: "{today|english_date}"}]  in place of text.
     * Every red field outside the removed blocks must be given a value.
     *
     * @return list<string>
     */
    public function fill(array $plan, array $data): array
    {
        $this->check($plan);
        $body = $this->parts['word/document.xml'];
        foreach ($plan['repeat'] ?? [] as $repeat) {
            $this->repeat($body, $repeat, $data);
        }
        foreach ($plan['remove'] ?? [] as $range) {
            foreach ($this->range($body, $range['from'], $range['to']) as $block) {
                self::removeBlock($block);
            }
        }
        $gaps = [];
        foreach ($plan['edits'] ?? [] as $edit) {
            foreach ($this->parts as $dom) {
                $this->apply($dom, $edit, $data, $gaps);
            }
        }

        return array_values(array_unique($gaps));
    }

    /** Refuses a plan with unknown ids, overlapping ranges or red fields left unfilled. */
    public function check(array $plan): void
    {
        $problems = [];
        $removed = [];
        foreach ([...($plan['repeat'] ?? []), ...($plan['remove'] ?? [])] as $range) {
            [$from, $to] = [self::number_of($range['from'] ?? '', 'B'), self::number_of($range['to'] ?? '', 'B')];
            if ($from === null || $to === null || $from > $to || $to >= $this->blocks) {
                $problems[] = 'blocks '.($range['from'] ?? '?').'–'.($range['to'] ?? '?').' are not a range of this form\'s blocks (B0–B'.($this->blocks - 1).')';
            }
        }
        foreach ($plan['remove'] ?? [] as $range) {
            [$from, $to] = [self::number_of($range['from'] ?? '', 'B'), self::number_of($range['to'] ?? '', 'B')];
            if ($from !== null && $to !== null) {
                $removed = [...$removed, ...range($from, $to)];
            }
        }
        $edited = [];
        foreach ($plan['edits'] ?? [] as $i => $edit) {
            $target = (string) ($edit['target'] ?? '');
            if (isset($this->fields[$target])) {
                $edited[$target] = true;
            } elseif (($n = self::number_of($target, 'P')) === null || $n >= $this->paragraphs) {
                $problems[] = "edit {$i}: no field or paragraph {$target}";
            }
        }
        $missing = array_filter(array_keys($this->fields), fn ($id) => ! isset($edited[$id]) && ! in_array($this->fieldBlock[$id], $removed, true));
        if ($missing) {
            $problems[] = 'red fields with no value (give each one a value, or remove its block): '.implode(', ', $missing);
        }
        if ($problems) {
            throw new InvalidArgumentException(implode('; ', $problems));
        }
    }

    private function repeat(DOMDocument $dom, array $repeat, array $data): void
    {
        $list = (string) ($repeat['for_each'] ?? '');
        $items = array_values($data[$list] ?? []);
        $blocks = $this->range($dom, $repeat['from'], $repeat['to']);
        if ($items === []) {
            foreach ($blocks as $block) {
                self::removeBlock($block);
            }

            return;
        }
        $after = end($blocks);
        foreach ($blocks as $block) {
            $block->setAttributeNS(self::FF, 'ff:list', $list);
            $block->setAttributeNS(self::FF, 'ff:item', '0');
        }
        for ($k = 1; $k < count($items); $k++) {
            foreach ($blocks as $block) {
                $copy = $block->cloneNode(true);
                $copy->setAttributeNS(self::FF, 'ff:item', (string) $k);
                $after->parentNode->insertBefore($copy, $after->nextSibling);
                $after = $copy;
            }
        }
    }

    /** @return list<DOMElement> the body blocks from..to, as they are now */
    private function range(DOMDocument $dom, string $from, string $to): array
    {
        [$a, $b] = [self::number_of($from, 'B'), self::number_of($to, 'B')];
        $x = self::xpath($dom);

        return array_values(array_filter(iterator_to_array($x->query('/w:document/w:body/*[@ff:b]')),
            fn ($el) => ($n = (int) $el->getAttributeNS(self::FF, 'b')) >= $a && $n <= $b && $el->getAttributeNS(self::FF, 'item') === ''));
    }

    /** Removes a block; a paragraph that ends a section keeps its section settings. */
    private static function removeBlock(DOMElement $block): void
    {
        $x = self::xpath($block->ownerDocument);
        $sect = $x->query('./w:pPr/w:sectPr', $block)->item(0);
        if ($sect) {
            foreach (iterator_to_array($block->childNodes) as $child) {
                if (! ($child instanceof DOMElement && $child->localName === 'pPr')) {
                    $block->removeChild($child);
                }
            }

            return;
        }
        $block->parentNode->removeChild($block);
    }

    /** @param  list<string>  $gaps */
    private function apply(DOMDocument $dom, array $edit, array $data, array &$gaps): void
    {
        $x = self::xpath($dom);
        $target = (string) $edit['target'];
        $find = (string) ($edit['find'] ?? '');
        if ($target[0] === 'F') {
            foreach ($x->query('//w:r[@ff:f="'.$target.'"][@ff:first="1"]') as $first) {
                $value = self::struck(FormValue::render((string) $edit['value'], $this->context($first, $data)));
                $this->gap($value, $gaps);
                $p = $first->parentNode;
                foreach (iterator_to_array($x->query('.//w:r[@ff:f="'.$target.'"]', $p)) as $run) {
                    if ($run !== $first) {
                        $run->parentNode->removeChild($run);
                    }
                }
                self::setText($first, $value['text']);
                self::black($first, $value['gap'] !== null);
                $value['strike'] && self::strike($first);
            }

            return;
        }
        $n = substr($target, 1);
        foreach (iterator_to_array($x->query('//w:p[@ff:p="'.$n.'"]')) as $p) {
            $value = self::struck(FormValue::render((string) $edit['value'], $this->context($p, $data)));
            if ($find === '') {
                $this->gap($value, $gaps);
                $this->append($p, $value);
            } elseif ($this->replace($p, $find, $value)) {
                $this->gap($value, $gaps);
            }
        }
    }

    /** @param  array{text: string, gap: ?string}  $value */
    private function gap(array $value, array &$gaps): void
    {
        if ($value['gap'] !== null) {
            $gaps[] = $value['gap'];
        }
    }

    /** The data a value sees: everything, plus the repeated item it is in (as `member`, `item`, `index`). */
    private function context(DOMNode $node, array $data): array
    {
        $block = self::ancestorWith($node, 'list');
        if (! $block) {
            return $data;
        }
        $list = $block->getAttributeNS(self::FF, 'list');
        $index = (int) $block->getAttributeNS(self::FF, 'item');
        $item = $data[$list][$index] ?? [];
        $singular = rtrim($list, 's');

        return [...$data, $singular => $item, 'item' => $item, 'index' => $index + 1];
    }

    /** Adds the value at the end of the paragraph, in the type of its last run (or of the paragraph mark). */
    private function append(DOMElement $p, array $value): void
    {
        $runs = self::runs($p);
        $model = $runs ? end($runs) : null;
        $run = $p->ownerDocument->createElementNS(self::W, 'w:r');
        $rPr = $model ? self::xpath($p->ownerDocument)->query('./w:rPr', $model)->item(0)
            : self::xpath($p->ownerDocument)->query('./w:pPr/w:rPr', $p)->item(0);
        if ($rPr) {
            $copy = $p->ownerDocument->createElementNS(self::W, 'w:rPr');
            foreach ($rPr->childNodes as $child) {
                $copy->appendChild($child->cloneNode(true));
            }
            $run->appendChild($copy);
        }
        self::setText($run, $value['text']);
        self::black($run, $value['gap'] !== null);
        ($value['strike'] ?? false) && self::strike($run);
        $model && $model->parentNode === $p ? $p->insertBefore($run, $model->nextSibling) : $p->appendChild($run);
    }

    /** Puts the value in place of the first `find` in the paragraph (it may span runs). */
    private function replace(DOMElement $p, string $find, array $value): bool
    {
        $runs = self::runs($p);
        $texts = array_map(fn ($r) => self::runText($r), $runs);
        $all = implode('', $texts);
        $start = mb_strpos($all, $find);
        if ($start === false) {
            return false;
        }
        $end = $start + mb_strlen($find);
        $pos = 0;
        $first = null;
        foreach ($runs as $i => $run) {
            $len = mb_strlen($texts[$i]);
            [$a, $b] = [$pos, $pos + $len];
            $pos = $b;
            if ($b <= $start || $a >= $end) {
                continue;
            }
            $before = mb_substr($texts[$i], 0, max(0, $start - $a));
            $after = mb_substr($texts[$i], min($len, $end - $a));
            if ($first === null) {
                $first = $run;
                $inserted = $run->cloneNode(true);
                $inserted->removeAttributeNS(self::FF, 'f');
                self::setText($inserted, $value['text']);
                self::black($inserted, $value['gap'] !== null);
                ($value['strike'] ?? false) && self::strike($inserted);
                $run->parentNode->insertBefore($inserted, $run->nextSibling);
                self::setText($run, $before);
                if ($after !== '') {
                    $tail = $run->cloneNode(true);
                    self::setText($tail, $after);
                    $run->parentNode->insertBefore($tail, $inserted->nextSibling);
                }
            } else {
                self::setText($run, $after);
            }
        }

        return true;
    }

    /** Writes the filled form beside the original's other parts (styles, images, numbering…). */
    public function save(string $path): void
    {
        if (! copy($this->path, $path)) {
            throw new RuntimeException("Cannot write {$path}");
        }
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException("Cannot open {$path}");
        }
        foreach ($this->parts as $name => $dom) {
            $copy = $dom->cloneNode(true);
            foreach (iterator_to_array(self::xpath($copy)->query('//*[@ff:*]')) as $el) {
                foreach (iterator_to_array($el->attributes) as $attr) {
                    if ($attr->namespaceURI === self::FF) {
                        $el->removeAttributeNode($attr);
                    }
                }
            }
            $xml = preg_replace('/\sxmlns:ff="'.preg_quote(self::FF, '/').'"/', '', $copy->saveXML());
            $zip->addFromString($name, $xml);
        }
        $zip->close();
    }

    // --- XML helpers -------------------------------------------------------------------

    private static function xpath(DOMDocument $dom): DOMXPath
    {
        $x = new DOMXPath($dom);
        $x->registerNamespace('w', self::W);
        $x->registerNamespace('ff', self::FF);

        return $x;
    }

    /** The paragraph's own runs (also inside hyperlinks and smart tags), not those of text boxes in it. @return list<DOMElement> */
    private static function runs(DOMElement $p): array
    {
        return array_values(array_filter(iterator_to_array(self::xpath($p->ownerDocument)->query('.//w:r', $p)),
            fn (DOMElement $r) => self::closestParagraph($r) === $p));
    }

    private static function closestParagraph(DOMNode $node): ?DOMElement
    {
        for ($n = $node->parentNode; $n; $n = $n->parentNode) {
            if ($n instanceof DOMElement && $n->localName === 'p' && $n->namespaceURI === self::W) {
                return $n;
            }
        }

        return null;
    }

    private static function ancestorWith(DOMNode $node, string $attr): ?DOMElement
    {
        for ($n = $node; $n; $n = $n->parentNode) {
            if ($n instanceof DOMElement && $n->hasAttributeNS(self::FF, $attr)) {
                return $n;
            }
        }

        return null;
    }

    private static function runText(DOMElement $run): string
    {
        $text = '';
        foreach ($run->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            $text .= match ($child->localName) {
                't' => $child->textContent,
                'tab' => "\t",
                'br', 'cr' => "\n",
                'sym' => '□',
                default => '',
            };
        }

        return $text;
    }

    /** Red text marks a field: a colour clearly red (e.g. FF0000, EE0000, C00000). */
    private static function isRed(DOMElement $run): bool
    {
        $color = self::xpath($run->ownerDocument)->query('./w:rPr/w:color', $run)->item(0);
        $hex = $color instanceof DOMElement ? strtoupper($color->getAttributeNS(self::W, 'val')) : '';
        if (! preg_match('/^[0-9A-F]{6}$/', $hex)) {
            return false;
        }
        [$r, $g, $b] = [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];

        return $r >= 0xB0 && $g <= 0x50 && $b <= 0x50;
    }

    private static function nextIsRed(DOMElement $run): bool
    {
        for ($n = $run->nextSibling; $n; $n = $n->nextSibling) {
            if ($n instanceof DOMElement && $n->localName === 'r') {
                return self::isRed($n);
            }
        }

        return false;
    }

    /** Sets a run's text (line breaks become breaks, tabs tabs), keeping its formatting. */
    private static function setText(DOMElement $run, string $text): void
    {
        foreach (iterator_to_array($run->childNodes) as $child) {
            if ($child instanceof DOMElement && in_array($child->localName, ['t', 'tab', 'br', 'cr', 'sym'], true)) {
                $run->removeChild($child);
            }
        }
        $dom = $run->ownerDocument;
        foreach (preg_split('/(\R|\t)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $piece) {
            if ($piece === "\t") {
                $run->appendChild($dom->createElementNS(self::W, 'w:tab'));
            } elseif (preg_match('/^\R$/u', $piece)) {
                $run->appendChild($dom->createElementNS(self::W, 'w:br'));
            } elseif ($piece !== '') {
                $t = $dom->createElementNS(self::W, 'w:t');
                $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
                $t->appendChild($dom->createTextNode($piece));
                $run->appendChild($t);
            }
        }
    }

    /**
     * A value written "~~Secretary~~" is that text struck through, for forms that say
     * "strike out which is not applicable" (PD 11).
     *
     * @param  array{text: string, gap: ?string}  $value
     * @return array{text: string, gap: ?string, strike: bool}
     */
    private static function struck(array $value): array
    {
        if ($value['gap'] === null && preg_match('/^~~(.+)~~$/su', $value['text'], $m)) {
            return ['text' => $m[1], 'gap' => null, 'strike' => true];
        }

        return $value + ['strike' => false];
    }

    /** Strikes a run through (w:strike goes before w:color in w:rPr's fixed order). */
    private static function strike(DOMElement $run): void
    {
        $dom = $run->ownerDocument;
        $x = self::xpath($dom);
        $rPr = $x->query('./w:rPr', $run)->item(0);
        if (! $rPr) {
            $rPr = $dom->createElementNS(self::W, 'w:rPr');
            $run->insertBefore($rPr, $run->firstChild);
        }
        if ($x->query('./w:strike', $rPr)->length) {
            return;
        }
        $before = $x->query('./w:dstrike|./w:outline|./w:shadow|./w:emboss|./w:imprint|./w:noProof|./w:snapToGrid|./w:vanish|./w:webHidden|./w:color|./w:spacing|./w:w|./w:kern|./w:position|./w:sz|./w:szCs|./w:highlight|./w:u|./w:effect|./w:bdr|./w:shd|./w:fitText|./w:vertAlign|./w:rtl|./w:cs|./w:em|./w:lang|./w:eastAsianLayout|./w:specVanish|./w:oMath', $rPr)->item(0);
        $rPr->insertBefore($dom->createElementNS(self::W, 'w:strike'), $before);
    }

    /** The run in black, highlighted yellow when it is a gap to fill by hand. */
    private static function black(DOMElement $run, bool $gap): void
    {
        $dom = $run->ownerDocument;
        $x = self::xpath($dom);
        $rPr = $x->query('./w:rPr', $run)->item(0);
        if (! $rPr) {
            $rPr = $dom->createElementNS(self::W, 'w:rPr');
            $run->insertBefore($rPr, $run->firstChild);
        }
        foreach (iterator_to_array($x->query('./w:color|./w:highlight', $rPr)) as $old) {
            $rPr->removeChild($old);
        }
        $color = $dom->createElementNS(self::W, 'w:color');
        $color->setAttributeNS(self::W, 'w:val', '000000');
        // w:rPr children have a fixed order; colour and highlight go before size.
        $before = $x->query('./w:spacing|./w:w|./w:kern|./w:position|./w:sz|./w:szCs|./w:highlight|./w:u|./w:effect|./w:bdr|./w:shd|./w:fitText|./w:vertAlign|./w:rtl|./w:cs|./w:em|./w:lang|./w:eastAsianLayout|./w:specVanish|./w:oMath', $rPr)->item(0);
        $rPr->insertBefore($color, $before);
        if ($gap) {
            $highlight = $dom->createElementNS(self::W, 'w:highlight');
            $highlight->setAttributeNS(self::W, 'w:val', 'yellow');
            $after = $x->query('./w:u|./w:effect|./w:bdr|./w:shd|./w:fitText|./w:vertAlign|./w:rtl|./w:cs|./w:em|./w:lang|./w:eastAsianLayout|./w:specVanish|./w:oMath', $rPr)->item(0);
            $rPr->insertBefore($highlight, $after);
        }
    }

    private static function number_of(string $id, string $prefix): ?int
    {
        return preg_match('/^'.$prefix.'(\d+)$/', trim($id), $m) ? (int) $m[1] : null;
    }
}
