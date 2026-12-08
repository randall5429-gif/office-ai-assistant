<?php

namespace App\Documents;

/**
 * The little inline markup the assistant may use in document text: **bold**,
 * __underline__ and [[gap]] for information still missing (shown highlighted so nobody
 * misses it). Marks may be nested (**__BOLD AND UNDERLINED__**). Line breaks inside a
 * text are kept.
 */
class Inline
{
    /**
     * A mark's text must not start or end with its own mark character, so a signing line
     * "______" stays a line (it was read as underlined "_").
     */
    private const MARKS = '/(\*\*(?!\*).+?(?<!\*)\*\*|__(?!_).+?(?<!_)__|\[\[.+?\]\])/u';

    /**
     * Splits text into lines of segments.
     *
     * @return list<list<array{text: string, bold: bool, underline: bool, gap: bool}>>
     */
    public static function lines(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) as $line) {
            $lines[] = self::segments($line, ['bold' => false, 'underline' => false]);
        }

        return $lines;
    }

    /**
     * The segments of one line, with the marks around each part applied on top of
     * `$style` (so "**__X__**" is bold and underlined; reading only the outer mark
     * left a heading's underscores in the text).
     *
     * @param  array{bold: bool, underline: bool}  $style
     * @return list<array{text: string, bold: bool, underline: bool, gap: bool}>
     */
    private static function segments(string $text, array $style): array
    {
        $segments = [];
        foreach (preg_split(self::MARKS, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
            if (preg_match('/^\*\*(?!\*)(.+)(?<!\*)\*\*$/us', $part, $m)) {
                array_push($segments, ...self::segments($m[1], [...$style, 'bold' => true]));
            } elseif (preg_match('/^__(?!_)(.+)(?<!_)__$/us', $part, $m)) {
                array_push($segments, ...self::segments($m[1], [...$style, 'underline' => true]));
            } elseif (preg_match('/^\[\[(.+)\]\]$/us', $part, $m)) {
                $segments[] = ['text' => '['.trim($m[1]).']', 'bold' => true, 'underline' => $style['underline'], 'gap' => true];
            } else {
                $segments[] = ['text' => $part, ...$style, 'gap' => false];
            }
        }

        return $segments;
    }

    /**
     * Whether a table cell is an amount ("RM12,345.67", "1,111.80", "NIL"), which is set
     * right-aligned as in the office's schedules.
     */
    public static function isAmount(string $text): bool
    {
        $plain = trim(str_replace(['**', '__'], '', $text));

        return (bool) preg_match('/^(\(?(RM\s?)?-?\d[\d,]*(\.\d+)?\)?|NIL|-)$/iu', $plain);
    }

    /** The text without its marks: "**ALI**" -> "ALI", "[[name]]" -> "[name]". */
    public static function plain(string $text): string
    {
        return implode(' ', array_map(fn ($segments) => implode('', array_column($segments, 'text')), self::lines($text)));
    }

    /** Whether a table cell is set right-aligned: an amount, or the "Total" label (office's schedules). */
    public static function alignsRight(string $text): bool
    {
        return self::isAmount($text) || strcasecmp(trim(str_replace(['**', '__'], '', $text)), 'Total') === 0;
    }

    /**
     * Every [[gap]] in the given texts, once each, in order.
     *
     * @param  iterable<string>  $texts
     * @return list<string>
     */
    public static function gaps(iterable $texts): array
    {
        $gaps = [];
        foreach ($texts as $text) {
            preg_match_all('/\[\[(.+?)\]\]/us', $text, $m);
            foreach ($m[1] as $gap) {
                $gaps[trim($gap)] = true;
            }
        }

        return array_keys($gaps);
    }
}
