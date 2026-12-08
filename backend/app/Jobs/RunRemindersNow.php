<?php

namespace App\Jobs;

use App\Reminders\ReminderRunner;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A reminders run started from the dashboard ("Run now"), in the queue worker. */
class RunRemindersNow implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1200;

    public int $tries = 1;

    public function handle(ReminderRunner $runner): void
    {
        $runner->run();
    }
}
