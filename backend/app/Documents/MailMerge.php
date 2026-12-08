<?php

namespace App\Documents;

use App\Forms\FormValue;
use App\Jobs\ProcessMergeRun;
use App\Models\Activity;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\MergeRun;

/**
 * One letter for every row of a list (D-038). The assistant writes each letter once, with
 * blanks such as {selling_price|money}, and gives the rows; the backend fills them in. So
 * a long list costs the assistant one letter's writing, the wording is identical in every
 * letter, and the files are made in the background.
 *
 * A template with for_groups is made only for rows of those groups (e.g. a letter of sale for
 * "related" and "third_party" sellers). A blank with no value in a row becomes a [[gap]], as
 * in any draft, so the row's documents go to the "needs details" set.
 */
class MailMerge
{
    /** Blanks: {field}, with FormValue's filters: {price|money}, {date|english_date}, {x|gap:Label}. */
    private const BLANK = '/\{([A-Za-z_][A-Za-z0-9_]*)((?:\|[^{}|]+)*)\}/u';

    /** Rows of a check list table that fit on a landscape page with their boxes. */
    private const ROWS_PER_PAGE = 10;

    public function __construct(private DocumentWriter $writer) {}

    /**
     * Stores the templates and rows, and makes the samples and a table of the rows to check.
     *
     * @return array{ok: bool, run_id?: int, documents?: list<Document>, error?: array}
     */
    public function prepare(Conversation $conversation, array $input): array
    {
        $templates = self::templates($input['templates'] ?? []);
        $rows = self::rows($input['rows'] ?? []);
        $title = trim((string) ($input['title'] ?? ''));
        $problems = $title === '' ? ['title is empty'] : [];
        $problems = [...$problems, ...($templates === [] ? ['no templates given'] : []), ...($rows === [] ? ['no rows given'] : [])];
        $problems = [...$problems, ...self::check($templates, $rows, $title)];
        if ($problems) {
            return ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => implode('; ', $problems)]];
        }
        $run = MergeRun::create(['conversation_id' => $conversation->id, 'title' => $title, 'templates' => $templates, 'rows' => $rows, 'status' => MergeRun::PREPARED]);
        Activity::record('document', "Prepared the mail merge \"{$title}\": ".count($rows).' rows', subject: $title, details: ['merge_run_id' => $run->id]);

        return ['ok' => true, 'run_id' => $run->id, 'documents' => $this->samples($conversation, $run)] + self::summary($run);
    }

    /** Changes or adds rows by ref (e.g. when the client's details come back) and templates. */
    public function update(Conversation $conversation, MergeRun $run, array $input): array
    {
        $rows = collect($run->rows)->keyBy('ref')->except(array_map('strval', (array) ($input['remove'] ?? [])))->all();
        foreach (self::rows($input['rows'] ?? []) as $row) {
            $rows[$row['ref']] = [...($rows[$row['ref']] ?? []), ...array_filter($row, fn ($v) => $v !== '')];
        }
        $templates = ($input['templates'] ?? []) !== [] ? self::templates($input['templates']) : $run->templates;
        $problems = self::check($templates, array_values($rows), $run->title);
        if ($problems) {
            return ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => implode('; ', $problems)]];
        }
        $run->update(['rows' => array_values($rows), 'templates' => $templates, 'status' => MergeRun::PREPARED]);

        return ['ok' => true, 'run_id' => $run->id] + self::summary($run->fresh());
    }

    /**
     * The check list of what is missing: landscape, with boxes for staff to fill in and hand
     * back (readChecklist). Only what is missing is asked; details a seller shares across rows
     * (licence, address, owner) are asked once per seller. Above the tables: what to collect
     * (needs) and questions to answer (questions). ask_fields are questions for each row of some
     * groups, whose answers are read back like any box and reported in row_answers.
     *
     * @param  array{needs?: list<string>, questions?: list<string>, context?: list<string>, shared_by?: string, shared_fields?: list<string>, group_titles?: array<string, string>, extra_columns?: list<string>, ask_fields?: list<array{field: string, label: string, groups: list<string>}>}  $input
     */
    public function checklist(Conversation $conversation, MergeRun $run, array $input): array
    {
        $labels = self::labels($run);
        $context = array_values(array_map('strval', (array) ($input['context'] ?? ['item'])));
        $sharedBy = trim((string) ($input['shared_by'] ?? ''));
        $shared = $sharedBy === '' ? [] : array_values(array_map('strval', (array) ($input['shared_fields'] ?? [])));
        $extras = array_values(array_map('strval', (array) ($input['extra_columns'] ?? [])));
        $titles = (array) ($input['group_titles'] ?? []);
        $asks = array_values(array_filter((array) ($input['ask_fields'] ?? []), fn ($a) => is_array($a) && trim((string) ($a['field'] ?? '')) !== '' && trim((string) ($a['label'] ?? '')) !== ''));
        $name = fn (string $f) => $labels[$f] ?? self::label($f, []);
        $blocks = [['kind' => 'title', 'text' => 'CHECK LIST - '.mb_strtoupper($run->title)]];
        $company = trim((string) ($run->templates[0]['company'] ?? ''));
        if ($company !== '') {
            $blocks[] = ['kind' => 'centred', 'text' => "**{$company}**"];
        }
        $needs = array_values(array_filter(array_map('strval', (array) ($input['needs'] ?? []))));
        if ($needs) {
            $blocks[] = ['kind' => 'heading', 'text' => 'What we need'];
            foreach ($needs as $need) {
                $blocks[] = ['kind' => 'numbered', 'text' => $need];
            }
        }
        $questions = array_values(array_filter(array_map('strval', (array) ($input['questions'] ?? []))));
        if ($questions) {
            $blocks[] = ['kind' => 'heading', 'text' => 'Please confirm'];
            $blocks[] = ['kind' => 'table', 'widths' => [70, 30], 'min_height' => 24, 'rows' => [['Question', 'Answer'], ...array_map(fn ($q) => [$q, ''], $questions)]];
        }
        // Details shared by a seller: once per seller.
        $sellers = [];
        foreach ($shared === [] ? [] : $run->rows as $row) {
            $seller = trim((string) ($row[$sharedBy] ?? ''));
            foreach ($seller === '' ? [] : $shared as $field) {
                if ($this->usesField($run, $row, $field) && trim((string) ($row[$field] ?? '')) === '') {
                    $sellers[$seller] ??= $row;
                }
            }
        }
        if ($sellers) {
            $rows = [[$name($sharedBy), ...array_map($name, $shared)]];
            foreach ($sellers as $seller => $first) {
                $rows[] = [$seller, ...array_map(fn ($f) => trim((string) ($first[$f] ?? '')), $shared)];
            }
            $blocks[] = ['kind' => 'heading', 'text' => 'Each seller, once'];
            $blocks[] = ['kind' => 'table', 'widths' => [25, ...array_fill(0, count($shared), 75 / count($shared))], 'min_height' => 30, 'rows' => $rows];
        }
        // One table per group: only the rows and columns with something missing.
        $order = array_flip(array_keys($titles));
        $groups = collect($run->rows)->groupBy(fn ($r) => (string) ($r['group'] ?? ''))->sortBy(fn ($rows, $g) => $order[$g] ?? 99);
        $complete = 0;
        foreach ($groups as $group => $rows) {
            $missing = fn (array $row, string $field) => $this->usesField($run, $row, $field) && trim((string) ($row[$field] ?? '')) === ''
                && ! (in_array($field, $shared, true) && trim((string) ($row[$sharedBy] ?? '')) !== '');
            $fields = array_values(array_filter(array_keys($labels), fn ($f) => ! in_array($f, $context, true) && $rows->contains(fn ($r) => $missing($r, $f))));
            // Questions for each row of a group: first in the table, as their answer decides the rest.
            $questionsHere = collect($asks)->filter(fn ($a) => in_array((string) $group, (array) ($a['groups'] ?? []), true))->values();
            $askFields = $questionsHere->pluck('field')->all();
            $open = $extras !== [] || $askFields !== [] ? $rows : $rows->filter(fn ($r) => collect($fields)->contains(fn ($f) => $missing($r, $f)));
            $complete += $rows->count() - $open->count();
            if ($open->isEmpty()) {
                continue;
            }
            $head = ['Ref', ...array_map($name, $context), ...$questionsHere->pluck('label')->all(), ...array_map($name, $fields), ...$extras];
            $boxes = count($askFields) + count($fields) + count($extras);
            $title = $titles[$group] ?? ($group !== '' ? ucfirst(str_replace('_', ' ', (string) $group)) : 'Rows');
            // A page's worth at a time, each with its headings, so every printed page has its labels.
            foreach ($open->values()->chunk(self::ROWS_PER_PAGE) as $n => $part) {
                $blocks[] = ['kind' => 'page_break'];
                $blocks[] = ['kind' => 'heading', 'text' => $title.($n === 0 ? ' ('.$open->count().' items)' : ' (continued)')];
                $blocks[] = ['kind' => 'table', 'min_height' => 22, 'widths' => self::columnWidths(count($context), $boxes),
                    'rows' => [$head, ...$part->map(fn ($row) => [$row['ref'], ...array_map(fn ($f) => (string) ($row[$f] ?? ''), $context), ...array_map(fn ($f) => (string) ($row[$f] ?? ''), $askFields), ...array_map(fn ($f) => $this->usesField($run, $row, $f) ? (string) ($row[$f] ?? '') : '-', $fields), ...array_fill(0, count($extras), '')])->values()->all()]];
            }
        }
        $document = $this->writer->write($conversation, ['title' => "Check list - {$run->title}", 'file_name' => "Check list - {$run->title}", 'company' => $company, 'blocks' => $blocks],
            ['orientation' => 'landscape', 'final' => true, 'checklist' => true]);
        $run->update(['results' => [...($run->results ?? []), 'checklist' => ['shared_by' => $sharedBy, 'shared_fields' => $shared, 'labels' => $labels + array_column($asks, 'label', 'field'), 'asks' => array_column($asks, 'field')]]]);
        $conversation->say("📋 *{$document->title}* (fill in the boxes and send it back, {$document->pages} pages)", $document);

        return ['ok' => true, 'run_id' => $run->id, 'posted' => true, 'rows_with_nothing_missing' => $complete] + self::summary($run->fresh());
    }

    /**
     * Reads a filled check list (a Word file sent back in the chat) into the rows, by its
     * tables' headings and the Ref or seller in each row, so nothing is retyped.
     *
     * @return array<string, mixed> updated_rows, answers, unknown_refs and the summary
     */
    public function readChecklist(MergeRun $run, string $docx): array
    {
        $tables = self::wordTables($docx);
        if ($tables === null) {
            return ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => 'the Word file could not be read']];
        }
        $meta = $run->results['checklist'] ?? [];
        $labels = $meta['labels'] ?? self::labels($run);
        $fields = array_flip($labels);
        $sharedBy = (string) ($meta['shared_by'] ?? '');
        $sellerHead = $sharedBy !== '' ? ($labels[$sharedBy] ?? self::label($sharedBy, [])) : null;
        $rows = collect($run->rows)->keyBy('ref')->all();
        $changed = [];
        $answers = [];
        $unknown = [];
        $apply = function (string $ref, array $head, array $cells) use (&$rows, &$changed, $fields) {
            foreach ($head as $c => $label) {
                $value = trim((string) ($cells[$c] ?? ''));
                $field = $fields[$label] ?? null;
                if ($c > 0 && $field !== null && ! in_array($value, ['', '-'], true) && $value !== trim((string) ($rows[$ref][$field] ?? ''))) {
                    $rows[$ref][$field] = $value;
                    $changed[$ref] = true;
                }
            }
        };
        foreach ($tables as $table) {
            $head = array_map('trim', $table[0] ?? []);
            $first = $head[0] ?? '';
            foreach (array_slice($table, 1) as $cells) {
                $key = trim((string) ($cells[0] ?? ''));
                if ($first === 'Question') {
                    $answers[] = ['question' => $key, 'answer' => trim((string) ($cells[1] ?? ''))];
                } elseif ($first === 'Ref' && isset($rows[$key])) {
                    $apply($key, $head, $cells);
                } elseif ($first === 'Ref' && $key !== '') {
                    $unknown[] = $key;
                } elseif ($sellerHead !== null && $first === $sellerHead && $key !== '') {
                    foreach ($rows as $ref => $row) {
                        if (trim((string) ($row[$sharedBy] ?? '')) === $key) {
                            $apply($ref, $head, $cells);
                        }
                    }
                }
            }
        }
        $run->update(['rows' => array_values($rows), 'status' => MergeRun::PREPARED]);
        Activity::record('document', "Read the check list of \"{$run->title}\": ".count($changed).' rows updated', subject: $run->title, details: ['merge_run_id' => $run->id]);

        $rowAnswers = [];
        foreach ($meta['asks'] ?? [] as $field) {
            foreach ($rows as $ref => $row) {
                if (trim((string) ($row[$field] ?? '')) !== '') {
                    $rowAnswers[$field][trim((string) $row[$field])][] = $ref;
                }
            }
        }

        return ['ok' => true, 'run_id' => $run->id, 'updated_rows' => count($changed), 'answers' => $answers, 'row_answers' => $rowAnswers, 'unknown_refs' => $unknown] + self::summary($run->fresh());
    }

    /** @return list<list<list<string>>>|null every table in the Word file, as rows of cell texts */
    private static function wordTables(string $docx): ?array
    {
        $zip = new \ZipArchive;
        if ($zip->open($docx) !== true) {
            return null;
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        $dom = new \DOMDocument;
        if ($xml === false || ! @$dom->loadXML($xml)) {
            return null;
        }
        $x = new \DOMXPath($dom);
        $x->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $tables = [];
        foreach ($x->query('//w:tbl') as $tbl) {
            $rows = [];
            foreach ($x->query('./w:tr', $tbl) as $tr) {
                $cells = [];
                foreach ($x->query('./w:tc', $tr) as $tc) {
                    $lines = [];
                    foreach ($x->query('.//w:p', $tc) as $p) {
                        $text = '';
                        foreach ($x->query('.//w:t', $p) as $t) {
                            $text .= $t->textContent;
                        }
                        if (trim($text) !== '') {
                            $lines[] = trim($text);
                        }
                    }
                    $cells[] = implode("\n", $lines);
                }
                $rows[] = $cells;
            }
            $tables[] = $rows;
        }

        return $tables;
    }

    /** Ref narrow, the first context column (the item) wide, other context narrow, the boxes share the rest. */
    private static function columnWidths(int $context, int $boxes): array
    {
        $item = $context > 0 ? [22] : [];
        $others = array_fill(0, max(0, $context - 1), 8);
        $used = 5 + array_sum($item) + array_sum($others);

        return [5, ...$item, ...$others, ...array_fill(0, $boxes, (100 - $used) / max(1, $boxes))];
    }

    /** Whether a row's documents use this field. */
    private function usesField(MergeRun $run, array $row, string $field): bool
    {
        foreach ($run->templates as $template) {
            if (self::applies($template, $row) && collect(self::blanks($template))->contains(fn ($b) => $b[0] === $field)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> every field the templates use, field => its label */
    private static function labels(MergeRun $run): array
    {
        $labels = [];
        foreach ($run->templates as $template) {
            foreach (self::blanks($template) as [$field, $filters]) {
                $labels[$field] ??= self::label($field, $filters);
            }
        }

        return $labels;
    }

    /** Starts making every document (or the final copies) in the background. */
    public function start(MergeRun $run, string $mode = ProcessMergeRun::DRAFTS): array
    {
        if ($mode === ProcessMergeRun::FINALS && empty($run->results['documents'])) {
            return ['ok' => false, 'error' => ['kind' => 'invalid', 'reason' => 'make the documents first (action "run")']];
        }
        $run->update(['status' => MergeRun::RUNNING]);
        ProcessMergeRun::dispatch($run->id, $mode);

        return ['ok' => true, 'run_id' => $run->id, 'started' => $mode] + self::summary($run);
    }

    /**
     * How many documents, and which details are still missing.
     *
     * @return array{rows: int, documents: int, per_template: array<string, int>, missing: array<string, int>}
     */
    public static function summary(MergeRun $run): array
    {
        $perTemplate = [];
        $missing = [];
        foreach ($run->templates as $template) {
            $perTemplate[$template['title']] = 0;
        }
        foreach ($run->rows as $row) {
            $gaps = [];
            foreach ($run->templates as $template) {
                if (self::applies($template, $row)) {
                    $perTemplate[$template['title']]++;
                    foreach (self::blanks($template) as [$field, $filters]) {
                        if (trim((string) ($row[$field] ?? '')) === '') {
                            $gaps[self::label($field, $filters)] = true;
                        }
                    }
                }
            }
            foreach (array_keys($gaps) as $gap) {
                $missing[$gap] = ($missing[$gap] ?? 0) + 1;
            }
        }

        return ['rows' => count($run->rows), 'documents' => array_sum($perTemplate), 'per_template' => $perTemplate, 'missing' => $missing];
    }

    public static function applies(array $template, array $row): bool
    {
        // A field that is empty or "-" (nothing on the list) does not count as present.
        $has = fn (string $field) => ! in_array(trim((string) ($row[$field] ?? '')), ['', '-'], true);
        if (($template['only_if_field'] ?? '') !== '' && ! $has($template['only_if_field'])) {
            return false;
        }
        if (($template['unless_field'] ?? '') !== '' && $has($template['unless_field'])) {
            return false;
        }

        return ($template['for_groups'] ?? []) === [] || in_array($row['group'] ?? '', $template['for_groups'], true);
    }

    /** A template filled in for one row: a document spec for DocumentWriter. */
    public static function fill(array $template, array $row, string $set): array
    {
        return [
            'title' => self::text($template['title'], $row, false),
            'file_name' => self::text($template['file_name'], $row, false),
            'company' => trim((string) ($template['company'] ?? '')),
            'set' => $set,
            'letterhead' => $template['letterhead'] ?? null,
            'blocks' => array_map(fn (array $b) => [
                'kind' => $b['kind'],
                'text' => self::text((string) ($b['text'] ?? ''), $row),
                'rows' => array_map(fn (array $r) => array_map(fn ($c) => self::text((string) $c, $row), $r), $b['rows'] ?? []),
            ], $template['blocks']),
        ];
    }

    /** Fills the blanks of a text; one with no value is a [[gap]], or nothing in a file name. */
    private static function text(string $text, array $row, bool $gaps = true): string
    {
        return (string) preg_replace_callback(self::BLANK, function ($m) use ($row, $gaps) {
            $filters = array_values(array_filter(explode('|', $m[2])));
            $value = trim((string) ($row[$m[1]] ?? ''));
            $shown = $value === '' ? '' : FormValue::render('{v'.implode('', array_map(fn ($f) => "|{$f}", array_filter($filters, fn ($f) => ! str_starts_with($f, 'gap:')))).'}', ['v' => $value])['text'];
            if ($shown !== '') {
                return $shown;
            }

            return $gaps ? '[['.self::label($m[1], $filters).']]' : '';
        }, $text);
    }

    /** The samples: the first row of each template, and a table of every row with its details. */
    private function samples(Conversation $conversation, MergeRun $run): array
    {
        $documents = [];
        foreach ($run->templates as $template) {
            $row = collect($run->rows)->first(fn ($r) => self::applies($template, $r));
            if ($row) {
                $documents[] = $this->writer->write($conversation, self::fill($template, $row, "{$run->title} - samples"));
            }
        }
        $fields = [];
        foreach ($run->templates as $template) {
            foreach (self::blanks($template) as [$field, $filters]) {
                $fields[$field] ??= self::label($field, $filters);
            }
        }
        unset($fields['ref']);
        $table = [['Ref', ...array_values($fields)]];
        foreach ($run->rows as $row) {
            $cells = [$row['ref']];
            foreach (array_keys($fields) as $field) {
                $used = collect($run->templates)->contains(fn ($t) => self::applies($t, $row) && collect(self::blanks($t))->contains(fn ($b) => $b[0] === $field));
                $value = trim((string) ($row[$field] ?? ''));
                $cells[] = ! $used ? '-' : ($value !== '' ? $value : '[[missing]]');
            }
            $table[] = $cells;
        }
        $documents[] = $this->writer->write($conversation, [
            'title' => "{$run->title} - rows to check", 'file_name' => "{$run->title} - rows to check", 'set' => "{$run->title} - samples",
            'blocks' => [
                ['kind' => 'title', 'text' => strtoupper($run->title).' - ROWS TO CHECK', 'rows' => []],
                ['kind' => 'paragraph', 'text' => count($run->rows).' rows, '.self::summary($run)['documents'].' documents. Highlighted: details still missing.', 'rows' => []],
                ['kind' => 'table', 'text' => '', 'rows' => $table],
            ],
        ]);

        return $documents;
    }

    /** @return list<array{0: string, 1: list<string>}> a template's blanks, as [field, filters] */
    private static function blanks(array $template): array
    {
        $texts = [(string) $template['title'], (string) $template['file_name']];
        foreach ($template['blocks'] as $block) {
            $texts[] = (string) ($block['text'] ?? '');
            foreach ($block['rows'] ?? [] as $r) {
                array_push($texts, ...array_map('strval', $r));
            }
        }
        $blanks = [];
        foreach ($texts as $i => $text) {
            if ($i < 2) {
                continue; // a file name's blanks may stay empty
            }
            preg_match_all(self::BLANK, $text, $found, PREG_SET_ORDER);
            foreach ($found as $m) {
                $blanks[] = [$m[1], array_values(array_filter(explode('|', $m[2])))];
            }
        }

        return $blanks;
    }

    /** "selling_price" -> "Selling price"; a gap:Label filter wins. */
    private static function label(string $field, array $filters): string
    {
        foreach ($filters as $f) {
            if (str_starts_with($f, 'gap:')) {
                return substr($f, 4);
            }
        }

        return ucfirst(str_replace('_', ' ', $field));
    }

    /** @return list<string> what is wrong with the templates, using the first row each applies to */
    private static function check(array $templates, array $rows, string $title): array
    {
        $problems = [];
        foreach ($templates as $i => $template) {
            $row = collect($rows)->first(fn ($r) => self::applies($template, $r));
            if (! $row && $rows !== []) {
                $problems[] = "template {$i} (\"{$template['title']}\"): no row is in its groups (".implode(', ', $template['for_groups']).')';

                continue;
            }
            foreach (DocumentWriter::problems(self::fill($template, $row ?? [], $title)) as $p) {
                $problems[] = "template {$i}: {$p}";
            }
        }
        $refs = array_column($rows, 'ref');
        if (count($refs) !== count(array_unique($refs))) {
            $problems[] = 'two rows have the same ref';
        }

        return $problems;
    }

    /** The tool is not strict (see fill_form): loose input is put in shape here. */
    private static function templates(mixed $templates): array
    {
        return array_values(array_map(fn (array $t) => [
            'title' => trim((string) ($t['title'] ?? '')),
            'file_name' => trim((string) ($t['file_name'] ?? ($t['title'] ?? ''))),
            'company' => trim((string) ($t['company'] ?? '')),
            'letterhead' => $t['letterhead'] ?? null,
            'for_groups' => array_values(array_map('strval', (array) ($t['for_groups'] ?? []))),
            'only_if_field' => trim((string) ($t['only_if_field'] ?? '')),
            'unless_field' => trim((string) ($t['unless_field'] ?? '')),
            'blocks' => array_values(array_filter((array) ($t['blocks'] ?? []), 'is_array')),
        ], array_filter((array) $templates, 'is_array')));
    }

    private static function rows(mixed $rows): array
    {
        $out = [];
        foreach (array_values(array_filter((array) $rows, 'is_array')) as $i => $row) {
            $row = array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $row);
            $row['ref'] = ($row['ref'] ?? '') !== '' ? $row['ref'] : (string) ($i + 1);
            $out[] = $row;
        }

        return $out;
    }
}
