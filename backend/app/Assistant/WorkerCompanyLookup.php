<?php

namespace App\Assistant;

use App\Models\Worker;
use App\Models\WorkerJob;

/**
 * CompanyLookup through the desktop worker: queues a comsec.lookup job and waits for
 * the worker's result (WORKER_PROTOCOL.md).
 */
class WorkerCompanyLookup implements CompanyLookup
{
    public function __construct(private int $timeoutSeconds, private int $onlineSeconds) {}

    public function lookup(string $company, bool $details, bool $refresh = false): array
    {
        $online = Worker::where('enabled', true)
            ->where('last_seen_at', '>=', now()->subSeconds($this->onlineSeconds))
            ->exists();
        if (! $online) {
            return ['ok' => false, 'error' => [
                'kind' => 'worker_offline',
                'reason' => 'The ComSec worker on the AI PC is not running, so ComSec cannot be checked right now.',
            ]];
        }

        // A lookup with details also reads the members, so it can refresh the stored copy.
        $job = WorkerJob::enqueue('comsec.lookup', ['company' => $company, 'details' => $details, 'members' => $details]);
        $deadline = now()->addSeconds($this->timeoutSeconds);
        while (now()->lt($deadline)) {
            sleep(2);
            $job->refresh();
            if ($job->status === WorkerJob::SUCCEEDED) {
                return ['ok' => true, 'result' => self::trim($job->result)];
            }
            if ($job->status === WorkerJob::FAILED) {
                return ['ok' => false, 'error' => $job->error];
            }
        }

        return ['ok' => false, 'error' => [
            'kind' => 'timeout',
            'reason' => "The ComSec lookup did not finish within {$this->timeoutSeconds} seconds; it may still be running.",
        ]];
    }

    /** Drops worker bookkeeping (timings, login details) that Claude does not need. */
    private static function trim(array $result): array
    {
        unset($result['steps'], $result['login']);

        return $result;
    }
}
