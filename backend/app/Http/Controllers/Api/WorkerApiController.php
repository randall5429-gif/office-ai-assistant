<?php

namespace App\Http\Controllers\Api;

use App\Companies\CompanyRecords;
use App\Companies\ComsecServer;
use App\Companies\PersonalListingImporter;
use App\Http\Controllers\Controller;
use App\Jobs\RunRemindersNow;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Reminder;
use App\Models\Worker;
use App\Models\WorkerJob;
use App\Reminders\ListingImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Worker protocol v1 (WORKER_PROTOCOL.md): heartbeat, claim a job, report its result.
 */
class WorkerApiController extends Controller
{
    public const PROTOCOL = 1;

    public function heartbeat(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', 'array']]);
        $worker = $this->worker($request);
        $worker->forceFill(['last_status' => $data['status'] ?? null])->save();

        return response()->json(['protocol' => self::PROTOCOL, 'server_time' => now()->toIso8601String()]);
    }

    public function claim(Request $request): JsonResponse|Response
    {
        $data = $request->validate([
            'types' => ['required', 'array', 'min:1'],
            'types.*' => ['string'],
        ]);
        $job = WorkerJob::claimFor($this->worker($request), $data['types']);
        if ($job === null) {
            return response()->noContent();
        }

        return response()->json(['job' => [
            'id' => $job->uuid,
            'type' => $job->type,
            'payload' => $job->payload,
            'attempt' => $job->attempts,
            'lease_expires_at' => $job->lease_expires_at->toIso8601String(),
        ]]);
    }

    /** Extends the lease of a job still in progress. */
    public function progress(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['step' => ['nullable', 'string', 'max:200']]);
        $job = $this->leasedJob($request, $uuid);
        $job->update(['lease_expires_at' => now()->addSeconds(WorkerJob::LEASE_SECONDS)]);

        return response()->json(['lease_expires_at' => $job->lease_expires_at->toIso8601String(), 'step' => $data['step'] ?? null]);
    }

    public function result(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'ok' => ['required', 'boolean'],
            'result' => ['nullable', 'array'],
            'error' => ['nullable', 'array'],
        ]);
        $job = $this->leasedJob($request, $uuid);
        // ComSec is not available (server PC off, a window left open, in use): work that
        // can wait goes back to the queue.
        if (! $data['ok'] && in_array($data['error']['kind'] ?? null, ComsecServer::WAIT_KINDS, true)
            && ComsecServer::unavailable($job, $data['error'])) {
            return response()->json(['id' => $job->uuid, 'status' => $job->status]);
        }
        if ($data['ok']) {
            ComsecServer::reachable();
        }
        $job->update([
            'status' => $data['ok'] ? WorkerJob::SUCCEEDED : WorkerJob::FAILED,
            'result' => $data['ok'] ? ($data['result'] ?? []) : null,
            'error' => $data['ok'] ? null : ($data['error'] ?? ['kind' => 'unknown']),
            'finished_at' => now(),
            'lease_expires_at' => null,
        ]);
        match ($job->type) {
            'comsec.master_listing' => app(ListingImporter::class)->finished($job),
            'comsec.personal_listing' => app(PersonalListingImporter::class)->finished($job),
            'comsec.lookup' => $this->lookupFinished($job),
            default => null,
        };
        // A reminder waiting for this lookup (AR & BO) carries on now, not at the next run.
        if (Reminder::where('worker_job_id', $job->id)->where('status', Reminder::COLLECTING)->exists()) {
            RunRemindersNow::dispatch();
        }

        return response()->json(['id' => $job->uuid, 'status' => $job->status]);
    }

    /** Stores a full read as the company's record (D-022); scan reads are summed up at the end of the scan instead of logged one by one. */
    private function lookupFinished(WorkerJob $job): void
    {
        if (! $job->background) {
            $this->recordLookup($job);
        }
        CompanyRecords::finished($job);
    }

    /** A line in the activity log for each ComSec lookup. */
    private function recordLookup(WorkerJob $job): void
    {
        $asked = (string) ($job->payload['company'] ?? '');
        if ($job->status === WorkerJob::SUCCEEDED) {
            $found = $job->result['company'] ?? [];
            $company = filled($found['new_registration_no'] ?? null)
                ? Company::firstWhere('new_registration_no', $found['new_registration_no'])
                : null;
            Activity::record('comsec.lookup', "Looked up \"{$asked}\" in ComSec", company: $company, subject: $found['name'] ?? $asked);

            return;
        }
        $kind = $job->error['kind'] ?? 'failed';
        $outcome = in_array($kind, ['ambiguous', 'not_found'], true) ? Activity::WARNING : Activity::ERROR;
        $what = match ($kind) {
            'ambiguous' => count($job->error['candidates'] ?? []).' companies matched',
            'not_found' => 'not found',
            default => 'stopped: '.(($job->error['reason'] ?? null) ?: $kind),
        };
        Activity::record('comsec.lookup', "Lookup of \"{$asked}\": {$what}", $outcome, subject: $asked);
    }

    private function worker(Request $request): Worker
    {
        return $request->attributes->get('worker');
    }

    /** The job, if this worker holds its lease; otherwise 409 (lease lost or not yours). */
    private function leasedJob(Request $request, string $uuid): WorkerJob
    {
        $job = WorkerJob::where('uuid', $uuid)->firstOrFail();
        abort_unless($job->isLeasedTo($this->worker($request)), 409, 'lease not held by this worker');

        return $job;
    }
}
