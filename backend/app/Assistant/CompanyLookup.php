<?php

namespace App\Assistant;

/**
 * Looks a company up in Superior ComSec. Returns ['ok' => true, 'result' => ...] or
 * ['ok' => false, 'error' => ['kind' => ..., ...]] as defined in WORKER_PROTOCOL.md.
 */
interface CompanyLookup
{
    /** $refresh: read ComSec now even if a stored copy exists. */
    public function lookup(string $company, bool $details, bool $refresh = false): array;
}
