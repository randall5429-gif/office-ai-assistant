<?php

namespace App\Console\Commands;

use App\Models\Worker;
use App\Models\WorkerJob;
use App\Support\LocalTime;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Lists the latest worker jobs and workers, to see why something is (not) running. */
#[Signature('worker:jobs {--limit=15 : How many jobs to show} {--full : Show whole error messages}')]
#[Description('Show recent worker jobs (type, status, attempts, lease) and the workers')]
class ListWorkerJobs extends Command
{
    public function handle(): int
    {
        $this->table(['Worker', 'Version', 'Enabled', 'Last seen'], Worker::all()->map(fn (Worker $w) => [
            $w->name, $w->version, $w->enabled ? 'yes' : 'no', LocalTime::at($w->last_seen_at),
        ]));
        $this->table(['#', 'Type', 'Status', 'Attempts', 'Created', 'Lease until', 'Error / warnings'],
            WorkerJob::latest('id')->limit((int) $this->option('limit'))->get()->map(fn (WorkerJob $j) => [
                $j->id, $j->type, $j->status, "{$j->attempts}/{$j->max_attempts}", LocalTime::at($j->created_at),
                LocalTime::at($j->lease_expires_at),
                // A failure's reason, or a success's warnings (e.g. an export that fell back to paging).
                mb_substr((string) ($j->error['reason'] ?? $j->error['kind'] ?? implode('; ', (array) ($j->result['warnings'] ?? []))), 0, $this->option('full') ? 2000 : 60),
            ]));

        return self::SUCCESS;
    }
}
