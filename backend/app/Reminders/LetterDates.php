<?php

namespace App\Reminders;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The dates printed in the reminder letters (REMINDERS.md §4), for a letter sent on
 * $sent:
 * - FS: the financial year ended on the last day of the Y/E month, in the latest year
 *   before the letter (sent 1/9/2026 → 30/06/2026); due 6 months later, as ComSec's
 *   "Acc. Next Due" (30/06/2026 → 30/12/2026; 31/01/2026 → 31/07/2026).
 * - AR: the incorporation anniversary the letter is a month ahead of (sent 15/6/2026 for
 *   15/7 → 15/07/2026); due 30 days after it ("not later than thirty days from the
 *   anniversary", s68).
 */
final class LetterDates
{
    public static function financialYearEnd(int $yearEndMonth, CarbonInterface $sent): CarbonImmutable
    {
        $sent = CarbonImmutable::instance($sent)->startOfDay();
        $end = CarbonImmutable::create($sent->year, $yearEndMonth, 1)->endOfMonth()->startOfDay();

        return $end->lt($sent) ? $end : $end->subYearNoOverflow()->endOfMonth()->startOfDay();
    }

    public static function financialStatementsDue(CarbonInterface $yearEnd): CarbonImmutable
    {
        return CarbonImmutable::instance($yearEnd)->addMonthsNoOverflow(6);
    }

    public static function anniversary(CarbonInterface $incorporated, CarbonInterface $sent): CarbonImmutable
    {
        $sent = CarbonImmutable::instance($sent)->startOfDay();
        for ($year = $sent->year; ; $year++) {
            $first = CarbonImmutable::create($year, $incorporated->month, 1);
            $date = $first->setDay(min($incorporated->day, $first->daysInMonth));
            if ($date->gte($sent)) {
                return $date;
            }
        }
    }

    public static function annualReturnDue(CarbonInterface $anniversary): CarbonImmutable
    {
        return CarbonImmutable::instance($anniversary)->addDays(30);
    }
}
