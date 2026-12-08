<?php

namespace App\Comsec;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Exports ComSec's database tables to JSON files (resources/scripts/comsec-export.ps1) with
 * the read-only login (D-032). The login travels in environment variables, never on the
 * command line. Swapped for a fake in tests.
 */
class ComsecExporter
{
    public function configured(): bool
    {
        return filled(config('comsec.db.server')) && filled(config('comsec.db.username')) && filled(config('comsec.db.password'));
    }

    /** Writes manifest.json and one file per table into $dir. */
    public function export(string $dir): void
    {
        if (! $this->configured()) {
            throw new RuntimeException('ComSec database login is not set up (COMSEC_DB_* in .env).');
        }
        $process = new Process(
            ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', resource_path('scripts/comsec-export.ps1'), '-OutDir', $dir],
            null,
            [
                'COMSEC_DB_SERVER' => (string) config('comsec.db.server'),
                'COMSEC_DB_DATABASE' => (string) config('comsec.db.database'),
                'COMSEC_DB_USERNAME' => (string) config('comsec.db.username'),
                'COMSEC_DB_PASSWORD' => (string) config('comsec.db.password'),
            ],
        );
        $process->setTimeout((float) config('comsec.export_timeout'));
        $process->run();
        if (! $process->isSuccessful() || ! is_file($dir.DIRECTORY_SEPARATOR.'manifest.json')) {
            $error = trim($process->getErrorOutput()) ?: trim($process->getOutput());
            throw new RuntimeException('ComSec database export failed: '.self::explain($error));
        }
    }

    /** The reason in plain words, without the PowerShell noise around it. */
    private static function explain(string $error): string
    {
        return match (true) {
            str_contains($error, 'Login failed') => 'the read-only login was refused (check COMSEC_DB_USERNAME / COMSEC_DB_PASSWORD in .env).',
            str_contains($error, 'network-related') || str_contains($error, 'server was not found') => 'the ComSec database server could not be reached (is the ComSec server PC on?).',
            default => mb_substr(preg_replace('/\s+/', ' ', $error), 0, 400),
        };
    }
}
