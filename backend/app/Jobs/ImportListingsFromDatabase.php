<?php

namespace App\Jobs;

use App\Companies\PersonalListingImporter;
use App\Comsec\ComsecData;
use App\Comsec\ComsecMirror;
use App\Models\Activity;
use App\Models\ListingSync;
use App\Models\Setting;
use App\Models\Worker;
use App\Models\WorkerJob;
use App\Reminders\ListingImporter;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * A scan without opening ComSec (D-034): copies ComSec's database, then builds the Master
 * Listing and Personal Listing (Active) from the copy, every column as ComSec's reports show
 * them (comsec:compare), and imports them as the worker's exports were. If the
 * database cannot be read (mostly a network hiccup), it tries again in a few
 * minutes; only after that, and only if the worker is running, are ComSec's screens read.
 */
class ImportListingsFromDatabase implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    /** A copy made this recently (e.g. by an assistant lookup) is used as it is. */
    private const FRESH_SECONDS = 120;

    /** When ComSec's database cannot be read: tries again this often, this many times in all. */
    public const RETRY_MINUTES = 10;

    public const TRIES = 3;

    public function __construct(public string $reason = 'scan', public int $syncId = 0, public int $attempt = 1)
    {
        $this->onQueue('forms');
    }

    /** Queues a database scan unless one is waiting; returns its Master Listing sync. */
    public static function start(string $reason): ListingSync
    {
        if ($pending = ListingSync::pending()) {
            return $pending;
        }
        $sync = ListingSync::create(['reason' => $reason, 'status' => ListingSync::QUEUED]);
        self::dispatch($reason, $sync->id);

        return $sync;
    }

    public function handle(ComsecMirror $mirror, ListingImporter $master, PersonalListingImporter $people): void
    {
        $sync = ListingSync::find($this->syncId) ?? ListingSync::create(['reason' => $this->reason, 'status' => ListingSync::QUEUED]);
        try {
            $mirror->freshen(self::FRESH_SECONDS, "scan ({$this->reason})");
            $comsec = ComsecData::current() ?? throw new \RuntimeException('there is no copy of the database');
            $active = $comsec->activeCompIds();
            $rows = array_values(array_filter(array_map(fn ($id) => $comsec->masterListingRow($id), $active)));
            $personRows = array_merge(...array_map(fn ($id) => $comsec->personalListingRows($id), $active));
        } catch (Throwable $e) {
            report($e);
            $sync->update(['status' => ListingSync::FAILED, 'error' => ['kind' => 'database', 'reason' => $e->getMessage()], 'finished_at' => now()]);
            $this->retry($e);

            return;
        }

        $master->complete($sync, $rows, 'from ComSec\'s database');
        if ($sync->fresh()->status !== ListingSync::SUCCEEDED) {
            return;
        }
        try {
            $counts = $people->import($personRows);
        } catch (Throwable $e) {
            report($e);
            Activity::record('listing.sync', 'Personal Listing built from ComSec\'s database, but importing it failed: '.$e->getMessage(), Activity::ERROR);

            return;
        }
        Setting::put(PersonalListingImporter::READ_AT, now()->toIso8601String());
        // Screen reads still waiting from an earlier failed copy are not needed any more.
        WorkerJob::whereIn('type', ['comsec.master_listing', PersonalListingImporter::TYPE])->where('status', WorkerJob::QUEUED)->get()
            ->each(fn (WorkerJob $job) => $job->update(['status' => WorkerJob::FAILED, 'error' => ['kind' => 'not_needed', 'reason' => 'the listings were built from ComSec\'s database']]));
        Activity::record('listing.sync', sprintf('Personal Listing from ComSec\'s database: %d people for %d companies', $counts['rows'], $counts['companies']));
    }

    /** After a failed copy: again in a few minutes; then the worker if it runs; else the next scan. */
    private function retry(Throwable $e): void
    {
        $why = mb_substr($e->getMessage(), 0, 200);
        if ($this->attempt < self::TRIES) {
            $next = ListingSync::create(['reason' => $this->reason, 'status' => ListingSync::QUEUED]);
            self::dispatch($this->reason, $next->id, $this->attempt + 1)->delay(now()->addMinutes(self::RETRY_MINUTES));
            Activity::record('listing.sync', "ComSec's database could not be read for the scan ({$why}); trying again in ".self::RETRY_MINUTES.' minutes', Activity::ERROR);
        } elseif (self::workerOnline()) {
            Activity::record('listing.sync', "ComSec's database could not be read after ".self::TRIES." tries ({$why}); the worker reads the listings from ComSec's screens instead", Activity::ERROR);
            ListingImporter::queue($this->reason);
            PersonalListingImporter::queue();
        } else {
            Activity::record('listing.sync', "ComSec's database could not be read after ".self::TRIES." tries ({$why}). The next scan tries again: check that the ComSec server PC is on and connected.", Activity::ERROR);
        }
    }

    private static function workerOnline(): bool
    {
        return Worker::where('enabled', true)->where('last_seen_at', '>=', now()->subSeconds(config('assistant.worker_online_seconds')))->exists();
    }

    public function uniqueId(): string
    {
        return 'listings';
    }
}
