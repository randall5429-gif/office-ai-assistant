<?php

namespace App\Assistant;

/**
 * The office's precedents for company-secretarial documents (resources/precedents): the
 * usual wording and layout of each matter's resolutions, extracts and letters, written
 * from the office's own documents with every client detail replaced by a placeholder.
 * The assistant reads one before drafting and adapts it to the facts (they are guides,
 * not fixed forms). `_common.md` is the house style for all of them.
 */
class Precedents
{
    /** The menu's groups, in the order staff see them (each precedent names its group). */
    public const GROUPS = ['Directors and secretary', 'Shares and dividend', 'Accounts and yearly filings', 'Bank and financing',
        'Property, vehicles and assets', 'Company details', 'Other'];

    /** Precedents that are not events of their own, so not on the menu. */
    private const NOT_EVENTS = ['documents-receipt-memo', 'office-checklists'];

    /** Words that ask for the menu instead of a matter. */
    private const MENU_WORDS = ['menu', 'help', 'sop', 'events'];

    /** The office's way of working with the assistant, the same for every event. */
    public const STEPS = [
        'Tell the assistant the event in your own words, or send "menu" and reply with a number.',
        'Give it the details it asks for. Photos, PDFs and Word files are fine. If ComSec was just changed, say so and it reads ComSec again.',
        'Check the drafts. Each is marked DRAFT, and a detail that is missing is highlighted in yellow.',
        'Tell it what to correct. When the drafts are right, ask for the final copies.',
        'Hand the set to the client with the memo output, which lists every document. The client signs the memo for what they received.',
        'When the signed documents come back, file them in the company\'s folder and tell the assistant it is done (for example "#12 done"), or mark it on the dashboard under Sent. Until then the chat reminds you once a day.',
    ];

    public function __construct(private ?string $folder = null)
    {
        $this->folder ??= resource_path('precedents');
    }

    /**
     * With no name: the list of matters. With a name (a matter's name, or words staff
     * would use): that matter's precedent and the house style, or the list if none fits.
     */
    public function find(?string $name): array
    {
        $all = $this->all();
        $name = trim((string) $name);
        if ($name === '' || strtolower($name) === 'list') {
            return ['ok' => true, 'matters' => $this->index($all)];
        }
        if (in_array(strtolower($name), self::MENU_WORDS, true)) {
            return ['ok' => true, 'menu' => $this->menu(), 'steps' => self::STEPS];
        }
        $match = $all[$name] ?? $this->best($all, $name);
        if (! $match) {
            return ['ok' => false, 'error' => ['kind' => 'not_found', 'reason' => "No precedent matches \"{$name}\"."],
                'matters' => $this->index($all)];
        }

        return ['ok' => true, 'name' => $match['name'], 'title' => $match['title'], 'sop' => $this->sop($match),
            'precedent' => $match['body'], 'house_style' => $this->common()];
    }

    /**
     * The numbered menu of events: every matter the assistant drafts, in
     * the office's groups, each with its scenarios where it has more than one. The numbers
     * are the same every time, so staff can learn them.
     *
     * @return list<array{no: int, name: string, title: string, group: string, scenarios: list<string>}>
     */
    public function menu(): array
    {
        $events = array_filter($this->all(), fn ($m) => ! in_array($m['name'], self::NOT_EVENTS, true));
        $order = array_flip(self::GROUPS);
        uasort($events, fn ($a, $b) => [$order[$a['group']] ?? 99, $a['title']] <=> [$order[$b['group']] ?? 99, $b['title']]);
        $menu = [];
        foreach (array_values($events) as $i => $m) {
            $menu[] = ['no' => $i + 1, 'name' => $m['name'], 'title' => $m['title'], 'group' => $m['group'],
                'scenarios' => array_column($this->scenarios($m['body']), 'name')];
        }

        return $menu;
    }

    /**
     * One event's procedure for staff: its scenarios, the documents the assistant prepares,
     * what it needs, and the steps.
     */
    private function sop(array $m): array
    {
        return [
            'scenarios' => $this->scenarios($m['body']),
            'documents' => $this->items($m['body'], 'The set'),
            'needs' => $this->items($m['body'], 'What you need'),
            'steps' => self::STEPS,
        ];
    }

    /**
     * The scenarios under "## Which scenario": each bullet's bold name and what it covers.
     *
     * @return list<array{no: int, name: string, what: string}>
     */
    private function scenarios(string $body): array
    {
        if (! preg_match('/^## Which scenario[^\n]*\n(.*?)(?=^\#\#|\z)/ms', $body, $m)) {
            return [];
        }
        $scenarios = [];
        foreach (explode("\n", $m[1]) as $line) {
            if (preg_match('/^- \*\*(.+?):?\*\*:?\s*(.*)$/', $line, $item)) {
                $scenarios[] = ['no' => count($scenarios) + 1, 'name' => rtrim(trim($item[1]), ':'), 'what' => str_replace(['**', '__'], '', trim($item[2]))];
            }
        }

        return $scenarios;
    }

    /**
     * The whole procedure as a document for the office to read and print: the steps and the
     * menu first, then a section for each event.
     */
    public function sopDocument(): array
    {
        $all = $this->all();
        $menu = $this->menu();
        $blocks = [
            ['kind' => 'title', 'text' => 'OFFICE AI ASSISTANT: STANDARD OPERATING PROCEDURE'],
            ['kind' => 'paragraph', 'text' => 'This is how staff ask the assistant for documents. It lists every event the assistant handles, the documents it prepares for each, and what it needs from you. It is made from the assistant\'s own precedents, so it always matches what the assistant does.'],
            ['kind' => 'heading', 'text' => 'The steps, for every event'],
        ];
        foreach (self::STEPS as $step) {
            $blocks[] = ['kind' => 'numbered', 'text' => $step];
        }
        $blocks[] = ['kind' => 'heading', 'text' => 'The menu'];
        $blocks[] = ['kind' => 'paragraph', 'text' => 'Send "menu" in the chat to see this list, and reply with a number. You can always type what you need in your own words instead.'];
        $group = null;
        foreach ($menu as $event) {
            if ($event['group'] !== $group) {
                $group = $event['group'];
                $blocks[] = ['kind' => 'heading', 'text' => $group];
            }
            $blocks[] = ['kind' => 'paragraph', 'text' => $event['no'].'.  '.$event['title']
                .($event['scenarios'] ? ' ('.count($event['scenarios']).' scenarios)' : '')];
        }
        foreach ($menu as $event) {
            $m = $all[$event['name']];
            $sop = $this->sop($m);
            $blocks[] = ['kind' => 'page_break', 'text' => ''];
            $blocks[] = ['kind' => 'title', 'text' => $event['no'].'. '.mb_strtoupper($m['title'])];
            $blocks[] = ['kind' => 'paragraph', 'text' => $m['summary']];
            if ($m['aliases']) {
                $blocks[] = ['kind' => 'paragraph', 'text' => '**Ask with words such as:** '.implode(', ', array_slice($m['aliases'], 0, 5)).'.'];
            }
            if ($sop['scenarios']) {
                $blocks[] = ['kind' => 'heading', 'text' => 'Scenarios'];
                foreach ($sop['scenarios'] as $scenario) {
                    $blocks[] = ['kind' => 'numbered', 'text' => '**'.$scenario['name'].':** '.self::forStaff($scenario['what'])];
                }
            }
            $blocks[] = ['kind' => 'heading', 'text' => 'Documents the assistant prepares'];
            foreach ($sop['documents'] as $document) {
                $blocks[] = ['kind' => 'numbered', 'text' => self::forStaff($document)];
            }
            $blocks[] = ['kind' => 'heading', 'text' => 'What the assistant needs'];
            foreach ($sop['needs'] as $need) {
                $blocks[] = ['kind' => 'bullet', 'text' => self::forStaff($need)];
            }
        }

        return ['title' => 'Office AI assistant - SOP', 'final' => true, 'blocks' => $blocks];
    }

    /**
     * Every matter for the dashboard's Letters page: its title, summary, the documents in
     * its set (each marked whether the assistant drafts it), what it needs and the words
     * staff can use.
     *
     * @return list<array{name: string, title: string, summary: string, aliases: list<string>, documents: list<array{text: string, drafted: bool}>, needs: list<string>}>
     */
    public function catalogue(): array
    {
        return array_values(array_map(fn ($m) => [
            'name' => $m['name'],
            'title' => $m['title'],
            'summary' => $m['summary'],
            'aliases' => $m['aliases'],
            'documents' => array_map(fn ($line) => [
                'text' => trim(preg_replace('/\s*[—-]+\s*not drafted yet\.?$/u', '', $line)),
                'drafted' => ! str_contains($line, 'not drafted yet'),
            ], $this->items($m['body'], 'The set')),
            'needs' => $this->items($m['body'], 'What you need'),
        ], $this->all()));
    }

    /**
     * A precedent's line in words for staff: where a detail comes from said plainly, and no
     * tool names or dated notes.
     */
    private static function forStaff(string $line): string
    {
        $line = preg_replace('/^Stored copy:\s*/', 'From ComSec (you need not give these): ', $line);
        $line = preg_replace('/^Staff:\s*/', 'From you: ', $line);
        $line = preg_replace('/\s*\((?:user|office), \d{4}-\d{2}-\d{2}[^)]*\)/', '', $line);

        return str_replace('`', '', $line);
    }

    /** The list items under a "## <heading>" section, without their numbers or bullets. */
    private function items(string $body, string $heading): array
    {
        // The heading may go on ("## The set: take over as company secretary"); a sub-heading ends the list.
        if (! preg_match('/^## '.preg_quote($heading, '/').'[^\n]*\n(.*?)(?=^\#\#|\z)/ms', $body, $m)) {
            return [];
        }
        $items = [];
        foreach (explode("\n", $m[1]) as $line) {
            if (preg_match('/^\s*(?:\d+\.|-)\s+(.*)$/', $line, $item)) {
                $items[] = str_replace(['**', '__'], '', trim($item[1]));
            }
        }

        return $items;
    }

    /** @return array<string, array{name: string, title: string, aliases: list<string>, summary: string, body: string}> */
    private function all(): array
    {
        $matters = [];
        foreach (glob($this->folder.'/*.md') ?: [] as $file) {
            $name = basename($file, '.md');
            if (str_starts_with($name, '_')) {
                continue;
            }
            [$meta, $body] = $this->parse((string) file_get_contents($file));
            $matters[$name] = [
                'name' => $name,
                'title' => $meta['title'] ?? $name,
                'group' => in_array($meta['group'] ?? null, self::GROUPS, true) ? $meta['group'] : 'Other',
                'aliases' => array_values(array_filter(array_map('trim', explode(',', $meta['aliases'] ?? '')))),
                'summary' => $meta['summary'] ?? '',
                'body' => $body,
            ];
        }
        ksort($matters);

        return $matters;
    }

    private function index(array $all): array
    {
        return array_values(array_map(fn ($m) => ['name' => $m['name'], 'title' => $m['title'], 'summary' => $m['summary']], $all));
    }

    /** The matter whose name, title or aliases share the most words with the request. */
    private function best(array $all, string $request): ?array
    {
        $words = fn (string $s) => array_filter(preg_split('/[^a-z0-9&]+/', strtolower($s)), fn ($w) => strlen($w) > 1);
        $wanted = $words($request);
        $best = null;
        $bestScore = 0;
        foreach ($all as $m) {
            $haystack = strtolower($m['name'].' '.$m['title'].' '.implode(' ', $m['aliases']));
            $score = 0;
            foreach ($m['aliases'] as $alias) {
                if ($alias !== '' && str_contains(strtolower($request), strtolower($alias))) {
                    $score += 3;
                }
            }
            foreach ($wanted as $w) {
                $score += str_contains($haystack, $w) ? 1 : 0;
            }
            if ($score > $bestScore) {
                [$best, $bestScore] = [$m, $score];
            }
        }

        return $bestScore >= 2 ? $best : null;
    }

    private function common(): string
    {
        $file = $this->folder.'/_common.md';

        return is_file($file) ? $this->parse((string) file_get_contents($file))[1] : '';
    }

    /** @return array{0: array<string, string>, 1: string} front matter and body */
    private function parse(string $text): array
    {
        $text = str_replace("\r\n", "\n", $text);
        if (! preg_match('/^---\n(.*?)\n---\n(.*)$/s', $text, $m)) {
            return [[], trim($text)];
        }
        $meta = [];
        foreach (explode("\n", $m[1]) as $line) {
            if (str_contains($line, ':')) {
                [$key, $value] = explode(':', $line, 2);
                $meta[trim($key)] = trim($value);
            }
        }

        return [$meta, trim($m[2])];
    }
}
