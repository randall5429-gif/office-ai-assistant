<?php

namespace App\Assistant;

use App\Comsec\ComsecData;
use App\Comsec\ComsecMirror;
use App\Models\Company;
use App\Models\Secretary;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * CompanyLookup from the copy of ComSec's database (D-032): every company of every status,
 * with its whole record (addresses, IDs, shares, the resolution basis) at once, without
 * opening ComSec. With refresh, or for a company not in a copy older than a few minutes, the
 * copy is made again first (about a minute). Without a copy, it falls back to the stored
 * screen reads and the worker.
 */
class DatabaseCompanyLookup implements CompanyLookup
{
    /** A refresh or a retry for a company not found uses a copy at most this old. */
    private const FRESH_SECONDS = 300;

    public function __construct(private CompanyLookup $screens, private ComsecMirror $mirror) {}

    public function lookup(string $company, bool $details, bool $refresh = false): array
    {
        $note = null;
        if ($refresh && $this->mirror->configured()) {
            $note = $this->freshen('lookup with refresh');
        }
        $comsec = ComsecData::current();
        if (! $comsec) {
            return $this->screens->lookup($company, $details, $refresh);
        }
        $ids = $comsec->find($company);
        // Not in the copy: a company added in ComSec since it was made? Copy again once.
        if (! $ids && ! $refresh && $this->mirror->configured()) {
            $note = $this->freshen('lookup of a company not in the copy');
            $comsec = ComsecData::current() ?? $comsec;
            $ids = $comsec->find($company);
        }
        if (! $ids) {
            return ['ok' => false, 'error' => ['kind' => 'not_found',
                'reason' => 'No company of any status in ComSec matches "'.$company.'".'.($note ? ' '.$note : '')]];
        }
        if (count($ids) > 1) {
            return ['ok' => false, 'error' => [
                'kind' => 'ambiguous',
                'reason' => 'Several companies in ComSec match.',
                'candidates' => collect($ids)->take(15)->map(fn ($id) => $comsec->record($id)['company'])
                    ->map(fn ($c) => ['name' => $c['name'], 'company_no' => $c['old_no'], 'new_registration_no' => $c['new_no'], 'status' => $c['status']])->all(),
            ]];
        }

        return ['ok' => true, 'source' => 'ComSec database copy'.($note ? ' ('.$note.')' : ''), 'result' => self::result($comsec, $ids[0])];
    }

    /** Makes a new copy; returns a note if it could not be made (the last copy is used). */
    private function freshen(string $reason): ?string
    {
        try {
            $this->mirror->freshen(self::FRESH_SECONDS, $reason);

            return null;
        } catch (Throwable $e) {
            return 'ComSec\'s database could not be read just now, so this is the last copy: '.mb_substr($e->getMessage(), 0, 200);
        }
    }

    /** A company's record for the assistant, in plain terms. */
    public static function result(ComsecData $comsec, int $compId): array
    {
        $record = $comsec->record($compId);
        $listing = $comsec->listing($compId);
        $c = $record['company'];
        $current = fn (array $people) => array_values(array_filter($people, fn ($p) => $p['in_office']));
        $former = fn (array $people) => array_values(array_map(fn ($p) => ['name' => $p['name'], 'id_no' => $p['id_no'], 'appointed_on' => $p['appointed_on'], 'left_on' => $p['left_on']],
            array_filter($people, fn ($p) => ! $p['in_office'])));
        $secretary = $current($record['secretaries'])[0] ?? null;
        $office = $secretary ? Secretary::where('name', $secretary['name'])->first() : null;
        $firm = Company::senderFor($c['ref_no']);
        $copied = $comsec->copiedAt();

        return array_filter([
            'read_at' => $copied ? CarbonImmutable::parse($copied)->format('j/n/Y g:i a') : null,
            'company' => [...$c, 'year_end' => $listing['year_end'], 'type_of_shares' => $listing['type_of_shares'], 'details_of_shares' => $listing['details_of_shares']],
            'directors' => $current($record['directors']),
            'former_directors' => $former($record['directors']) ?: null,
            'secretaries' => $current($record['secretaries']),
            'former_secretaries' => $former($record['secretaries']) ?: null,
            // One entry per member, with their current holdings (shares by category; cash, otherwise, total).
            'members' => $record['members'],
            'auditors' => $record['auditors'] ?: null,
            'tax_agents' => $record['tax_agents'] ?: null,
            // The firm that handles the company (Ref No K-/L-/W-: Firm B), and its full name for letters.
            'firm' => $firm,
            'firm_name' => config('reminders.firms.'.$firm.'.name'),
            'secretary' => $secretary ? array_filter([
                'name' => $secretary['name'],
                'mia_no' => $office?->mia_no ?? $secretary['licence_no'],
                'practising_certificate_no' => $office?->practising_certificate_no ?? $secretary['practising_certificate_no'],
            ]) : null,
        ], fn ($v) => $v !== null);
    }
}
