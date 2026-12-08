<?php

namespace App\Jobs;

use App\Comsec\ComsecMirror;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Refreshes the copy of ComSec's database in the background (D-032), on the "forms" queue
 * with the other long jobs. One at a time; a failure is logged and the last copy kept.
 */
class RefreshComsecMirror implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public string $reason = 'scan')
    {
        $this->onQueue('forms');
    }

    public function handle(ComsecMirror $mirror): void
    {
        if (! $mirror->configured()) {
            return;
        }
        try {
            // A copy made in the last minute (e.g. by a lookup with refresh) is fresh enough.
            $mirror->freshen(60, $this->reason);
        } catch (Throwable $e) {
            report($e); // already in the activity log; the last copy stays in use
        }
    }
}
