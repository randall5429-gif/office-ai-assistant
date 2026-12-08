<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Company scans (D-022): the Master Listing and every listed company's full record at
// 9 am, 12 pm and 5 pm office time. Checked every hour, so a scan missed while the PC
// was off runs at the next check.
Schedule::command('comsec:scan --if-due --reason=schedule')->hourly();
// Master Listing catch-up (REMINDERS.md §7): if the last good read is over 24 hours old.
Schedule::command('comsec:sync-listing --if-stale --reason=catch-up')->hourly();

// Automatic reminders (REMINDERS.md §7): plan, collect and send; sending only within
// office hours (config/reminders.php), so a run at any hour is safe.
Schedule::command('reminders:run')->everyFifteenMinutes();
