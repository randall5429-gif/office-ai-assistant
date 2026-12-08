<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One read of ComSec's Master Listing (a worker job on its screens, or built from its database, D-034). */
#[Fillable(['worker_job_id', 'reason', 'status', 'record_count', 'added', 'changed', 'removed', 'error', 'finished_at'])]
class ListingSync extends Model
{
    public const QUEUED = 'queued';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    protected function casts(): array
    {
        return ['error' => 'array', 'finished_at' => 'datetime'];
    }

    /** @return BelongsTo<WorkerJob, $this> */
    public function workerJob(): BelongsTo
    {
        return $this->belongsTo(WorkerJob::class);
    }

    public static function lastSucceeded(): ?self
    {
        return self::where('status', self::SUCCEEDED)->latest('finished_at')->first();
    }

    /**
     * The read still waiting for or running in the worker. A queued read whose job has
     * ended without a result (e.g. its lease ran out) is marked failed on the way.
     */
    public static function pending(): ?self
    {
        foreach (self::where('status', self::QUEUED)->with('workerJob')->latest('id')->get() as $sync) {
            $job = $sync->workerJob;
            if ($job && in_array($job->status, [WorkerJob::QUEUED, WorkerJob::CLAIMED], true)) {
                return $sync;
            }
            // Built from ComSec's database (D-034): no worker job; it takes minutes, not hours.
            if (! $sync->worker_job_id && $sync->created_at->gt(now()->subHour())) {
                return $sync;
            }
            $sync->update(['status' => self::FAILED, 'error' => $job?->error ?? ['kind' => 'lost'], 'finished_at' => now()]);
        }

        return null;
    }
}
