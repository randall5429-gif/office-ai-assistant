<?php

namespace App\Console\Commands;

use App\Models\WorkerJob;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Queues a ComSec lookup by hand, for testing the worker path before WhatsApp is
 * connected (M3).
 */
#[Signature('comsec:lookup {company : Company no (123456-X), new registration no or name}
    {--no-details : Read director/secretary lists without opening each person}
    {--wait=0 : Seconds to wait for the result (0 = just queue it)}')]
#[Description('Queue a ComSec company lookup for the worker')]
class QueueComsecLookup extends Command
{
    public function handle(): int
    {
        $job = WorkerJob::enqueue('comsec.lookup', [
            'company' => $this->argument('company'),
            'details' => ! $this->option('no-details'),
        ]);
        $this->info("Queued lookup {$job->uuid}");

        $deadline = now()->addSeconds((int) $this->option('wait'));
        while (now()->lt($deadline)) {
            sleep(2);
            $job->refresh();
            if (in_array($job->status, [WorkerJob::SUCCEEDED, WorkerJob::FAILED], true)) {
                return $this->report($job);
            }
        }
        if ((int) $this->option('wait') > 0) {
            $this->warn("Still {$job->status} after waiting.");
        }

        return self::SUCCESS;
    }

    private function report(WorkerJob $job): int
    {
        if ($job->status === WorkerJob::FAILED) {
            $this->error('Lookup failed: '.json_encode($job->error));

            return self::FAILURE;
        }
        $company = $job->result['company'] ?? [];
        $this->info('Lookup succeeded: '.($company['name'] ?? '?').' ('.($company['company_no'] ?? '?').')');
        $this->line('Directors: '.count($job->result['directors'] ?? []).', secretaries: '.count($job->result['secretaries'] ?? []));

        return self::SUCCESS;
    }
}
