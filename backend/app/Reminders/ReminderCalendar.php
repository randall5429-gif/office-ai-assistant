<?php

namespace App\Reminders;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * When reminders are due (REMINDERS.md §3):
 * - FS: the 1st of the month three months after the Y/E month, every year (only the
 *   month of "Jun-2025" counts → every 1 September);
 * - AR + BO: the incorporation day and month, one month earlier, every year (15/7 →
 *   15/6; a day past the month's end is clamped: 31/3 → 28 or 29/2).
 */
final class ReminderCalendar
{
    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    /** The month of a Master Listing Y/E such as "Jun-2025", or null if blank/unclear. */
    public static function yearEndMonth(?string $yearEnd): ?int
    {
        // As the grid shows it: "Jun-2025".
        if (preg_match('/^\s*([A-Za-z]{3})/', (string) $yearEnd, $m)) {
            return self::MONTHS[strtolower($m[1])] ?? null;
        }
        // As a date, d/m/yyyy (the Master Listing's XLS export, worker 0.13.0).
        if (preg_match('#^\s*\d{1,2}/(\d{1,2})/\d{4}\s*$#', (string) $yearEnd, $m) && (int) $m[1] >= 1 && (int) $m[1] <= 12) {
            return (int) $m[1];
        }

        return null;
    }

    /** The first FS reminder date on or after $today. */
    public static function nextFs(int $yearEndMonth, CarbonInterface $today): CarbonImmutable
    {
        $today = CarbonImmutable::instance($today)->startOfDay();
        $month = ($yearEndMonth + 2) % 12 + 1;
        $due = CarbonImmutable::create($today->year, $month, 1);

        return $due->lt($today) ? $due->addYear() : $due;
    }

    /** The AR/BO reminder date for the incorporation anniversary in $year. */
    public static function arForAnniversary(CarbonInterface $incorporated, int $year): CarbonImmutable
    {
        $monthBefore = CarbonImmutable::create($year, $incorporated->month, 1)->subMonth();

        return $monthBefore->setDay(min($incorporated->day, $monthBefore->daysInMonth));
    }

    /** The first AR/BO reminder date on or after $today, for an anniversary after incorporation. */
    public static function nextAr(CarbonInterface $incorporated, CarbonInterface $today): CarbonImmutable
    {
        $today = CarbonImmutable::instance($today)->startOfDay();
        for ($year = max($today->year, $incorporated->year + 1); ; $year++) {
            $due = self::arForAnniversary($incorporated, $year);
            if ($due->gte($today)) {
                return $due;
            }
        }
    }
}
