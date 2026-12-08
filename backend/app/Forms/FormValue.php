<?php

namespace App\Forms;

use Carbon\CarbonImmutable;

/**
 * A value in a form-fill plan: plain text with {path|filter|…} placeholders filled from the
 * company's data (FormData), e.g. "{company.name|upper}", "{member.shares.ordinary.cash.units|number|default:-}",
 * "{today|malay_date}". A placeholder whose data nobody has (null), with no default, makes the
 * whole value a gap: "[Expiry date]", highlighted for staff to fill by hand.
 *
 * Filters, applied left to right:
 *   upper, lower, title           letter case
 *   number                        1234 → "1,234"; 0 → empty (use default:0 to print it)
 *   money                         1234 → "1,234.00"; 0 → empty (default:0.00 to print it)
 *   words                         1674140 → "One Million, Six Hundred And Seventy-Four Thousand, One Hundred And Forty"
 *   date:FORMAT                   a date in a PHP format, e.g. date:d/m/Y, date:d.m.Y
 *   english_date                  "13th October 2026"
 *   malay_date                    "13hb Oktober 2026"
 *   default:TEXT                  TEXT when the value is empty, null or zero
 *   gap:LABEL                     the gap's label when the value is missing
 */
class FormValue
{
    private const MALAY_MONTHS = [1 => 'Januari', 'Februari', 'Mac', 'April', 'Mei', 'Jun', 'Julai', 'Ogos', 'September', 'Oktober', 'November', 'Disember'];

    /** @return array{text: string, gap: ?string} */
    public static function render(string $template, array $context): array
    {
        $gap = null;
        $text = preg_replace_callback('/\{([^{}]+)\}/u', function ($m) use ($context, &$gap) {
            $parts = array_map('trim', explode('|', $m[1]));
            $path = array_shift($parts);
            $value = self::lookup($context, $path);
            $label = null;
            foreach ($parts as $filter) {
                [$name, $arg] = array_pad(explode(':', $filter, 2), 2, null);
                if ($name === 'gap') {
                    $label = $arg;

                    continue;
                }
                $value = self::filter($name, $arg, $value);
            }
            if ($value === null) {
                $gap ??= $label ?? self::label($path);

                return '';
            }

            return is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value;
        }, $template);

        return $gap !== null ? ['text' => "[{$gap}]", 'gap' => $gap] : ['text' => (string) $text, 'gap' => null];
    }

    /** A value by dotted path ("member.shares.ordinary.cash.units"); null if it is not there. */
    private static function lookup(array $context, string $path): mixed
    {
        $value = $context;
        foreach (explode('.', $path) as $key) {
            if (! is_array($value) || ! array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    private static function filter(string $name, ?string $arg, mixed $value): mixed
    {
        if ($name === 'default') {
            $empty = $value === null || $value === '' || $value === [] || (is_numeric(str_replace(',', '', (string) (is_array($value) ? '' : $value))) && (float) str_replace(',', '', (string) $value) == 0);

            return $empty ? (string) $arg : $value;
        }
        if ($value === null || is_array($value)) {
            return $value;
        }

        return match ($name) {
            'upper' => mb_strtoupper((string) $value),
            'lower' => mb_strtolower((string) $value),
            'title' => mb_convert_case((string) $value, MB_CASE_TITLE),
            // Zero is left empty: forms leave a row with no shares blank. default:0 prints it.
            'number' => is_numeric($n = str_replace(',', '', (string) $value)) ? ((float) $n == 0 ? '' : number_format((float) $n)) : $value,
            'money' => is_numeric($n = str_replace(',', '', (string) $value)) ? ((float) $n == 0 ? '' : number_format((float) $n, 2)) : $value,
            'words' => is_numeric($n = str_replace(',', '', (string) $value)) ? self::words((float) $n) : $value,
            'date' => ($d = self::date($value)) ? $d->format($arg ?: 'd/m/Y') : $value,
            'english_date' => ($d = self::date($value)) ? $d->format('jS F Y') : $value,
            'malay_date' => ($d = self::date($value)) ? $d->format('j').'hb '.self::MALAY_MONTHS[(int) $d->format('n')].' '.$d->format('Y') : $value,
            default => $value,
        };
    }

    /**
     * An amount in words as the office writes it: 1674140 -> "One Million, Six Hundred And
     * Seventy-Four Thousand, One Hundred And Forty"; sen after it: "… And Sen Fifty". Empty for 0.
     */
    private static function words(float $amount): string
    {
        $cents = (int) round($amount * 100);
        $whole = intdiv($cents, 100);
        $sen = $cents % 100;
        if ($cents === 0) {
            return '';
        }
        $parts = [];
        foreach ([1000000000 => 'Billion', 1000000 => 'Million', 1000 => 'Thousand', 1 => ''] as $size => $name) {
            $count = intdiv($whole, $size);
            $whole %= $size;
            if ($count > 0) {
                $parts[] = trim(self::belowThousand($count).' '.$name);
            }
        }
        $text = implode(', ', $parts);

        return $sen > 0 ? trim($text.($text !== '' ? ' And ' : '').'Sen '.self::belowThousand($sen)) : $text;
    }

    private static function belowThousand(int $n): string
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        $below = $n % 100;
        $rest = $below < 20 ? $ones[$below] : $tens[intdiv($below, 10)].($below % 10 ? '-'.$ones[$below % 10] : '');
        $hundreds = intdiv($n, 100);

        return $hundreds > 0 ? $ones[$hundreds].' Hundred'.($rest !== '' ? ' And '.$rest : '') : $rest;
    }

    /** Dates as the data gives them: "2026-10-13" or ComSec's "13/10/2026" (d/m/Y). */
    private static function date(mixed $value): ?CarbonImmutable
    {
        $value = trim((string) $value);
        if (preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $value, $m)) {
            return CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3]);
        }
        if (preg_match('#^(\d{1,2})[/.](\d{1,2})[/.](\d{4})$#', $value, $m)) {
            return CarbonImmutable::create((int) $m[3], (int) $m[2], (int) $m[1]);
        }

        return null;
    }

    /** "member.passport_expiry" → "Passport expiry". */
    private static function label(string $path): string
    {
        $last = str_replace('_', ' ', (string) last(explode('.', $path)));

        return ucfirst($last);
    }
}
