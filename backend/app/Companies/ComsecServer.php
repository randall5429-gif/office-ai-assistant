<?php

namespace App\Companies;

use App\Models\Activity;
use App\Models\Setting;
use App\Models\WorkerJob;
use App\Support\LocalTime;
use Carbon\CarbonImmutable;

/**
 * Whether ComSec is available to the worker. When the worker reports that it is not, work
 * that can wait (scan reads, the Master Listing, reminder and dashboard reads) goes back to
 * the queue and is retried every RETRY_MINUTES, instead of failing one job after another.
 * Chat lookups still run (someone is waiting, and they show when ComSec is back). Reasons:
 *  - server_unreachable: ComSec cannot reach its database server (the ComSec server PC is
 *    off);
 *  - blocked: ComSec shows a window the worker did not expect, which a person must close
 *    (e.g. "Allotment Info (for Company)" before worker 0.10.0);
 *  - busy: a person is using ComSec's lookup windows on the AI PC.
 */
class ComsecServer
{
    public const DOWN_SINCE = 'comsec.server_down_since';

    public const RETRY_AT = 'comsec.server_retry_at';

    /** Why ComSec is unavailable: ['kind' => ..., 'window' => ..., 'reason' => ...]. */
    public const PROBLEM = 'comsec.problem';

    public const RETRY_MINUTES = 15;

    /** Error kinds that mean "wait and retry", not "this job failed". */
    public const WAIT_KINDS = ['server_unreachable', 'blocked', 'busy'];

    public static function downSince(): ?CarbonImmutable
    {
        $since = Setting::get(self::DOWN_SINCE);

        return $since ? CarbonImmutable::parse($since) : null;
    }

    /** Until when work that can wait is held back (null when not waiting). */
    public static function retryAt(): ?CarbonImmutable
    {
        $at = Setting::get(self::RETRY_AT);

        return $at && CarbonImmutable::parse($at)->isFuture() ? CarbonImmutable::parse($at) : null;
    }

    /** The problem in plain words, for the dashboard and the log (null when ComSec is available). */
    public static function problem(): ?string
    {
        if (! self::downSince()) {
            return null;
        }

        return self::describe(Setting::get(self::PROBLEM, ['kind' => 'server_unreachable']));
    }

    /** Work that waits instead of failing: everything except chat lookups. */
    public static function canWait(WorkerJob $job): bool
    {
        return $job->background || in_array($job->type, ['comsec.master_listing', 'comsec.personal_listing'], true) || $job->company_id !== null;
    }

    /**
     * A job failed because ComSec is not available (WAIT_KINDS). Records the problem (once
     * per kind) and puts the job back to wait if it can. Returns whether it was put back.
     */
    public static function unavailable(WorkerJob $job, array $error): bool
    {
        $before = Setting::get(self::PROBLEM);
        if (! self::downSince() || ($before['kind'] ?? null) !== ($error['kind'] ?? null)) {
            Setting::put(self::DOWN_SINCE, self::downSince()?->toIso8601String() ?? now()->toIso8601String());
            Setting::put(self::PROBLEM, array_filter(['kind' => $error['kind'] ?? null, 'window' => $error['window'] ?? null, 'reason' => $error['reason'] ?? null]));
            Activity::record('comsec.server', self::describe($error).' Scans, the Master Listing and reminder reads wait and are retried every '
                .self::RETRY_MINUTES.' minutes.', Activity::WARNING, details: ['error' => $error]);
        }
        Setting::put(self::RETRY_AT, now()->addMinutes(self::RETRY_MINUTES)->toIso8601String());
        if (! self::canWait($job)) {
            return false;
        }
        $job->update(['status' => WorkerJob::QUEUED, 'worker_id' => null, 'attempts' => 0, 'lease_expires_at' => null,
            'claimed_at' => null, 'error' => $error]);

        return true;
    }

    /** A job succeeded: if ComSec was unavailable, it is back. */
    public static function reachable(): void
    {
        $since = self::downSince();
        if (! $since) {
            return;
        }
        Setting::put(self::DOWN_SINCE, null);
        Setting::put(self::RETRY_AT, null);
        Setting::put(self::PROBLEM, null);
        Activity::record('comsec.server', 'ComSec is available again (unavailable since '.LocalTime::at($since).'); waiting work continues.');
    }

    public static function describe(array $error): string
    {
        return match ($error['kind'] ?? null) {
            'blocked' => 'ComSec on the AI PC is showing "'.($error['window'] ?? 'a window').'", which a person needs to close.',
            'busy' => 'ComSec on the AI PC is in use (a search or company window is open).',
            default => 'ComSec cannot reach its database server (the ComSec server PC may be off).',
        };
    }
}
