<?php

namespace App\Console\Commands;

use App\Companies\CompanyRecords;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Starts a company scan (D-022): the Master Listing and Personal Listing (Active).
 * Scheduled every hour with --if-due, which scans when a scan time (9 am, 12 pm, 5 pm) has
 * passed since the last scan, so a PC that was off catches up.
 */
#[Signature('comsec:scan
    {--if-due : Only if a scan time has passed since the last scan}
    {--reason=command : Why it was started (shown in the activity log)}')]
#[Description('Read the Master Listing and Personal Listing from ComSec into the stored copy')]
class ScanCompanies extends Command
{
    public function handle(): int
    {
        if ($this->option('if-due') && ! CompanyRecords::scanDue(CarbonImmutable::now())) {
            $this->line('No scan due (scans at '.CompanyRecords::scanTimesText().').');

            return self::SUCCESS;
        }
        CompanyRecords::scan($this->option('reason'));
        $this->info('Scan started: the Master Listing and Personal Listing are queued for the worker.');

        return self::SUCCESS;
    }
}
