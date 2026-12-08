<?php

namespace App\Console\Commands;

use App\Comsec\ComsecMirror;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/** Copies ComSec's database into the backend's copy now (D-032). */
#[Signature('comsec:mirror {--reason=command : Why it was started (shown in the activity log)}')]
#[Description("Copy ComSec's database (read-only) into the backend's copy")]
class MirrorComsec extends Command
{
    public function handle(ComsecMirror $mirror): int
    {
        if (! $mirror->configured()) {
            $this->error('The ComSec database login is not set up: add COMSEC_DB_SERVER, COMSEC_DB_DATABASE, COMSEC_DB_USERNAME and COMSEC_DB_PASSWORD to .env.');

            return self::FAILURE;
        }
        $this->line('Reading ComSec\'s database…');
        try {
            $done = $mirror->refresh($this->option('reason'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Copied {$done['tables']} tables, ".number_format($done['rows'])." rows, in {$done['seconds']} s.");

        return self::SUCCESS;
    }
}
