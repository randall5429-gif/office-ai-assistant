<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Sends one plain test email through the reminders' mailer, to check the Gmail login. */
#[Signature('reminders:test-email {to? : Address to send to (default: the test address)}')]
#[Description('Send a test email through the reminders mailer (checks the Gmail App Password)')]
class ReminderTestEmail extends Command
{
    public function handle(): int
    {
        $to = $this->argument('to') ?: config('reminders.test_email');
        $mailer = config('reminders.mailer');
        $this->line("Mailer: {$mailer}, from ".config('mail.from.address').", to {$to}");
        try {
            Mail::mailer($mailer)->raw(
                "This is a test email from the Office Assistant on the AI PC.\n\nIf you can read this, reminder emails can be sent.",
                fn ($m) => $m->from(config('mail.from.address'), 'Office Assistant')->to($to)->subject('[TEST] Office Assistant email check'),
            );
        } catch (Throwable $e) {
            $this->error('Not sent: '.$e->getMessage());
            if (str_contains($e->getMessage(), '535') || str_contains(strtolower($e->getMessage()), 'username and password')) {
                $this->line('Gmail refused the login: check MAIL_USERNAME and MAIL_PASSWORD (the App Password, without spaces) in .env.');
            }

            return self::FAILURE;
        }
        $this->info("Sent. Check the inbox of {$to}.");

        return self::SUCCESS;
    }
}
