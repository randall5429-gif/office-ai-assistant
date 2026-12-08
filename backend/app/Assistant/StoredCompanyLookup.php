<?php

namespace App\Assistant;

use App\Companies\CompanyRecords;
use App\Companies\ComsecServer;
use App\Models\Company;

/**
 * CompanyLookup that answers from the stored copy of ComSec (D-022) at once, and reads
 * ComSec through the worker only when asked to refresh or when the company is not stored
 * (e.g. a company that is not active).
 */
class StoredCompanyLookup implements CompanyLookup
{
    public function __construct(private CompanyLookup $comsec) {}

    public function lookup(string $company, bool $details, bool $refresh = false): array
    {
        if (! $refresh) {
            $matches = CompanyRecords::find($company);
            if ($matches->count() === 1) {
                return ['ok' => true, 'source' => 'stored copy of ComSec', 'result' => CompanyRecords::stored($matches->first())];
            }
            if ($matches->count() > 1) {
                return ['ok' => false, 'error' => [
                    'kind' => 'ambiguous',
                    'reason' => 'Several stored companies match.',
                    'candidates' => $matches->take(15)->map(fn (Company $c) => [
                        'name' => $c->name, 'company_no' => $c->registration_no, 'new_registration_no' => $c->new_registration_no,
                        'status' => $c->comsec_record['company']['status'] ?? ($c->in_listing ? 'Active' : null),
                    ])->all(),
                ]];
            }
        }

        $outcome = $this->comsec->lookup($company, $details, $refresh);
        if ($outcome['ok'] ?? false) {
            return ['ok' => true, 'source' => 'ComSec, read just now', ...$outcome];
        }
        // ComSec is not available right now (server PC off, a window open, in use): the
        // stored copy is the best there is.
        $kind = $outcome['error']['kind'] ?? null;
        $matches = in_array($kind, ComsecServer::WAIT_KINDS, true) ? CompanyRecords::find($company) : collect();
        if ($matches->count() === 1) {
            return ['ok' => true, 'source' => 'stored copy of ComSec, because ComSec is not available right now: '.ComsecServer::describe($outcome['error']),
                'result' => CompanyRecords::stored($matches->first())];
        }

        return $outcome;
    }
}
