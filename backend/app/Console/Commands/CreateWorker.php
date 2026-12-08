<?php

namespace App\Console\Commands;

use App\Models\Worker;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('worker:create {name : A name for the worker, e.g. ai-pc} {--new-token : Replace the token of an existing worker (the old token stops working)}')]
#[Description('Register a desktop worker (or give it a new token) and print its token (shown once)')]
class CreateWorker extends Command
{
    public function handle(): int
    {
        $name = $this->argument('name');
        $existing = Worker::where('name', $name)->first();
        if ($existing && ! $this->option('new-token')) {
            $this->error("A worker named \"{$name}\" already exists. To give it a new token, add --new-token.");

            return self::FAILURE;
        }
        if ($existing) {
            [$worker, $token] = [$existing, $existing->replaceToken()];
            $this->info("Worker \"{$worker->name}\" has a new token; the old one no longer works.");
        } else {
            [$worker, $token] = Worker::register($name);
            $this->info("Worker \"{$worker->name}\" registered.");
        }
        $this->line('Token (shown once; store it on the AI PC with comsec-worker menu option 7):');
        $this->line($token);

        return self::SUCCESS;
    }
}
