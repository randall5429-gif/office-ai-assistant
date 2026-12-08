<?php

namespace App\Models;

use App\Companies\ComsecServer;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One desktop operation for a worker (WORKER_PROTOCOL.md). Lifecycle:
 * queued → claimed (under a lease) → succeeded | failed. An expired lease puts the job
 * back in the queue until max_attempts is reached.
 */
#[Fillable([
    'uuid', 'type', 'payload', 'status', 'worker_id', 'attempts', 'max_attempts',
    'lease_expires_at', 'claimed_at', 'finished_at', 'result', 'error', 'background', 'company_id',
])]
class WorkerJob extends Model
{
    public const QUEUED = 'queued';

    public const CLAIMED = 'claimed';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    /** Job types a worker may be asked to run. */
    public const TYPES = ['comsec.lookup', 'comsec.master_listing', 'comsec.personal_listing'];

    /**
     * A lookup takes about 80 s on the AI PC, but starting and logging in to ComSec first
     * can take several minutes on its modest hardware (the worker allows 300 s to start and 180 s to log in).
     */
    public const LEASE_SECONDS = 900;

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'background' => 'boolean',
            'result' => 'array',
            'error' => 'array',
            'lease_expires_at' => 'datetime',
            'claimed_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Worker, $this> */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    /** A background job (a company scan read) is given out only when no other job is waiting. */
    public static function enqueue(string $type, array $payload, bool $background = false, ?int $companyId = null): self
    {
        return self::create(['uuid' => (string) Str::uuid(), 'type' => $type, 'payload' => $payload,
            'background' => $background, 'company_id' => $companyId]);
    }

    /**
     * Gives the oldest available job of the given types to $worker under a new lease, or
     * returns null. Background jobs (company scan reads) come after all others, so a chat
     * lookup or a reminder waits at most for the one scan read in progress. Available means queued, or claimed with an expired lease and attempts
     * left. One desktop, one operation at a time (D-010).
     *
     * The worker asks for a job only when it is not running one, so a lease it still
     * holds when it asks belongs to a job it abandoned (it was restarted mid-job, e.g. to
     * install a new version). That job is released at once instead of blocking the worker
     * until its lease runs out (up to LEASE_SECONDS; seen on the AI PC).
     *
     * @param  list<string>  $types
     */
    public static function claimFor(Worker $worker, array $types): ?self
    {
        return DB::transaction(function () use ($worker, $types) {
            self::expireLeases();

            self::where('worker_id', $worker->id)
                ->where('status', self::CLAIMED)
                ->get()
                ->each(fn (self $abandoned) => $abandoned->release('the worker was restarted while running it'));

            $job = self::where('status', self::QUEUED)
                ->whereIn('type', $types)
                // While ComSec cannot reach its server, only chat lookups are given out;
                // the rest waits for the next retry (App\Companies\ComsecServer).
                ->when(ComsecServer::retryAt(), fn ($q) => $q->where('type', 'comsec.lookup')
                    ->where('background', false)->whereNull('company_id'))
                ->orderBy('background')
                ->orderBy('id')
                ->first();
            if ($job === null) {
                return null;
            }

            $job->update([
                'status' => self::CLAIMED,
                'worker_id' => $worker->id,
                'attempts' => $job->attempts + 1,
                'claimed_at' => now(),
                'lease_expires_at' => now()->addSeconds(self::LEASE_SECONDS),
            ]);

            return $job;
        });
    }

    /**
     * Claimed jobs whose lease ran out go back to the queue, or fail after max_attempts.
     * Lookups only read ComSec, so running one again is safe.
     */
    public static function expireLeases(?Carbon $now = null): void
    {
        $now ??= now();
        self::where('status', self::CLAIMED)
            ->where('lease_expires_at', '<=', $now)
            ->get()
            ->each(fn (self $job) => $job->release('the worker stopped reporting'));
    }

    /** Back to the queue if it has attempts left, otherwise failed (lease_expired). */
    public function release(string $why): void
    {
        $exhausted = $this->attempts >= $this->max_attempts;
        $this->update([
            'status' => $exhausted ? self::FAILED : self::QUEUED,
            'worker_id' => $exhausted ? $this->worker_id : null,
            'lease_expires_at' => null,
            'finished_at' => $exhausted ? now() : null,
            'error' => $exhausted ? ['kind' => 'lease_expired', 'reason' => $why] : $this->error,
        ]);
    }

    /** Whether $worker currently holds this job's lease. */
    public function isLeasedTo(Worker $worker): bool
    {
        return $this->status === self::CLAIMED
            && $this->worker_id === $worker->id
            && $this->lease_expires_at !== null
            && $this->lease_expires_at->isFuture();
    }
}
