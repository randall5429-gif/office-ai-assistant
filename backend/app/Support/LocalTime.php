<?php

namespace App\Support;

use Carbon\CarbonInterface;

/** Times and dates as staff read them: the office's time zone, d/m/yyyy. */
final class LocalTime
{
    public static function at(?CarbonInterface $time): string
    {
        return $time ? $time->copy()->timezone(config('assistant.timezone'))->format('j/n/Y g:i a') : '—';
    }

    public static function date(?CarbonInterface $date): string
    {
        return $date ? $date->format('j/n/Y') : '—';
    }

    public static function ago(?CarbonInterface $time): string
    {
        return $time ? $time->diffForHumans() : 'never';
    }
}
