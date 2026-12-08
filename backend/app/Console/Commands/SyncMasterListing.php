<?php

namespace App\Console\Commands;

use App\Companies\CompanyRecords;
use App\Jobs\ImportListingsFromDatabase;
use App\Models\ListingSync;
use App\Reminders\ListingImporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Queues a read of ComSec's Master Listing for the worker (REMINDERS.md §2). Scheduled
 * nightly; with --if-stale it only queues when the last good read is over 24 hours old
 * (after the PC was off) and no read failed in the last 6 hours, so it can run at every
 * start and every hour.
 */
#[Signature('comsec:sync-listing
    {--if-stale : Only if the last successful read is over 24 hours old}
    {--reason=command : Why it was queued (shown on the dashboard)}')]
#[Description('Queue a read of the ComSec Master Listing for the worker')]
class SyncMasterListing extends Command
{
    public function handle(): int
    {
        if ($this->option('if-stale')) {
            $last = ListingSync::lastSucceeded();
            if ($last && $last->finished_at->gt(now()->subDay())) {
                $this->line('Master Listing is up to date (read '.$last->finished_at->diffForHumans().').');

                return self::SUCCESS;
            }
            // A failing export is not retried every hour: wait 6 hours after a failure.
            $failed = ListingSync::where('status', ListingSync::FAILED)->latest('id')->first();
            if ($failed && $failed->created_at->gt(now()->subHours(6)) && (! $last || $failed->id > $last->id)) {
                $this->line('The last Master Listing read failed '.$failed->created_at->diffForHumans().'; retrying later.');

                return self::SUCCESS;
            }
        }
        $pending = ListingSync::pending();
        $sync = CompanyRecords::fromDatabase() ? ImportListingsFromDatabase::start($this->option('reason')) : ListingImporter::queue($this->option('reason'));
        $this->info($pending ? "A Master Listing read is already queued (#{$sync->id})." : "Queued Master Listing read #{$sync->id}.");

        return self::SUCCESS;
    }
}
