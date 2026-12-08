<?php

namespace App\Console\Commands;

use App\Reminders\ReminderRunner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Plans and sends the automatic reminders (REMINDERS.md §7). Scheduled every 15 minutes. */
#[Signature('reminders:run')]
#[Description('Plan and send the automatic compliance reminders that are due')]
class RunReminders extends Command
{
    public function handle(ReminderRunner $runner): int
    {
        $counts = $runner->run();
        if (! ReminderRunner::enabled()) {
            $this->line('Automatic reminders are switched off (dashboard → Reminders); only tests were run.');

            return self::SUCCESS;
        }
        $this->info(sprintf(
            'Reminders: %d planned, %d sent, %d waiting for ComSec, %d held for review.',
            $counts['planned'], $counts['sent'], $counts['collecting'], $counts['held'],
        ));

        return self::SUCCESS;
    }
}
