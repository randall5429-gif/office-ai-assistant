<?php

namespace App\Console\Commands;

use App\Comsec\ComsecData;
use App\Models\Company;
use App\Models\CompanyPerson;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Checks the copy of ComSec's database against what was read from ComSec's screens (D-032):
 * the Master Listing, the Personal Listing and the full records. Writes only counts of what
 * agrees and, for what does not, ComSec's internal company number (CompId) and which field:
 * no names, numbers or addresses.
 */
#[Signature('comsec:compare {--out= : Where to write it (default: comsec-compare.txt in the Dropbox folder)}')]
#[Description('Check the copy of ComSec\'s database against what the screens gave (counts only)')]
class CompareComsec extends Command
{
    public function handle(): int
    {
        $comsec = ComsecData::current();
        if (! $comsec) {
            $this->error('There is no copy of ComSec\'s database yet: run comsec:mirror first.');

            return self::FAILURE;
        }
        $out = ['ComSec database copy compared with what the screens gave (counts only), '.now()->format('Y-m-d H:i'), ''];
        $tally = [];
        $misses = [];
        $count = function (string $what, bool $ok, ?int $compId = null) use (&$tally, &$misses) {
            $tally[$what] ??= [0, 0];
            $tally[$what][$ok ? 0 : 1]++;
            if (! $ok && $compId !== null && count($misses[$what] ?? []) < 15) {
                $misses[$what][] = $compId;
            }
        };
        $key = fn (?string $s) => preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $s));
        $why = [];

        foreach (Company::where('in_listing', true)->get() as $company) {
            $compId = $comsec->compId($company);
            $count('Master Listing company found in the database', $compId !== null);
            if ($compId === null) {
                continue;
            }
            $record = $comsec->record($compId);
            $c = $record['company'];
            $count('status Active', $c['status'] === 'Active', $compId);
            $count('company name', $key($c['name']) === $key($company->name), $compId);
            $count('ref no', $key($c['ref_no']) === $key($company->ref_no), $compId);
            $count('registered address', $key($c['registered_address']) === $key($company->registered_address) || str_contains($key($c['registered_address']), $key($company->registered_address)), $compId);

            // Every Master Listing column the backend keeps, as derived from the database.
            $derived = $comsec->listing($compId);
            $shape = fn (?string $v) => $v === null || trim($v) === '' ? '(blank)' : preg_replace(['/[0-9]/', '/[A-Za-z]/'], ['9', 'A'], trim($v));
            $digits = fn (?string $v) => preg_replace('/\D/', '', (string) $v);
            foreach (['registration_no' => $key, 'new_registration_no' => $key, 'year_end' => $key, 'email' => fn ($v) => strtolower(trim((string) $v)),
                'secretary_name' => $key, 'tel' => $digits, 'hp' => $digits, 'type_of_shares' => $key, 'details_of_shares' => $key] as $field => $norm) {
                $ours = $company->{$field};
                $same = $norm($ours) === $norm($derived[$field]);
                $count("listing: {$field}", $same, $compId);
                if (! $same) {
                    $reason = "listing {$field}: Master Listing ".$shape($ours).' vs database '.$shape($derived[$field]);
                    if (in_array($field, ['type_of_shares', 'details_of_shares', 'year_end'], true)) {
                        $reason = "listing {$field}: Master Listing \"".($ours ?? '').'" vs database "'.($derived[$field] ?? '').'"';
                    }
                    if ($field === 'type_of_shares') {
                        $rows = fn (string $table) => $comsec->rows($table, $compId);
                        $reason .= ' (from '.($derived['type_of_shares_from'] ?? 'nothing').'; rows: certificates '.$rows('CompanyCertificate')
                            .', share capital '.$rows('CompanyShareInfo').', share events '.$rows('MemberActivity').')';
                    }
                    if ($field === 'year_end') {
                        $reason .= ' (Master Listing read '.($company->last_seen_at?->diffForHumans() ?? 'at an unknown time').')';
                    }
                    $why[$reason] = ($why[$reason] ?? 0) + 1;
                }
            }
            $count('listing: incorporated_on', $company->incorporated_on?->format('d/m/Y') === $derived['incorporated_on'], $compId);

            $this->compareRows($comsec, $compId, $company, $count, $why);

            // Personal Listing: directors and members by ID number.
            $people = CompanyPerson::where('company_id', $company->id)->get();
            if ($people->isNotEmpty()) {
                $ids = fn ($list) => collect($list)->pluck('id_no')->filter()->map(fn ($id) => $key($id))->unique()->sort()->values()->all();
                $listed = fn (string $role) => $people->filter(fn ($p) => in_array($role, $p->roles(), true))->pluck('id_number')->filter()->map(fn ($id) => $key($id))->unique()->sort()->values()->all();
                $directors = array_values(array_filter($record['directors'], fn ($d) => $d['in_office']));
                // ComSec's Personal Listing lists people only, so corporate members are counted apart.
                $individuals = array_values(array_filter($record['members'], fn ($m) => ! ($m['listed_as_company'] ?? $m['is_company'])));
                $corporate = count($record['members']) - count($individuals);
                if ($corporate > 0) {
                    $why['corporate members (not in the Personal Listing, by design)'] = ($why['corporate members (not in the Personal Listing, by design)'] ?? 0) + $corporate;
                }
                foreach (['director' => $directors, 'member' => $individuals] as $role => $dbPeople) {
                    $same = $ids($dbPeople) === $listed($role);
                    $count("current {$role}s (Personal Listing)", $same, $compId);
                    if (! $same) {
                        $this->explain($role, $dbPeople, $people->filter(fn ($p) => in_array($role, $p->roles(), true))->values()->all(), $key, $why);
                    }
                }
            }

            // Full records read from the screens: members' units.
            $screen = $company->comsec_record;
            if (is_array($screen) && isset($screen['members'])) {
                $units = [];
                foreach ($screen['members'] as $row) {
                    $name = $key($row['details']['txtName']['value'] ?? ($row['listed']['Name'] ?? ''));
                    $units[$name] = ($units[$name] ?? 0) + (float) str_replace(',', '', (string) ($row['listed']['Total Share'] ?? 0));
                }
                $db = [];
                foreach ($record['members'] as $m) {
                    $db[$key($m['name'])] = ($db[$key($m['name'])] ?? 0) + $m['shares']['all']['total']['units'];
                }
                ksort($units);
                ksort($db);
                $count('members and their units (full record)', $units == $db, $compId);
                if ($units != $db) {
                    $reason = array_keys($units) == array_keys($db)
                        ? 'full record: same people, units differ (screen sum '.array_sum($units).' vs database '.array_sum($db).')'
                        : 'full record: people differ ('.count(array_diff_key($units, $db)).' only on screen, '.count(array_diff_key($db, $units)).' only in the database)';
                    $why[$reason.($company->record_read_at ? ', screen read '.$company->record_read_at->diffForHumans() : '')] = 1 + ($why[$reason] ?? 0);
                }
            }
        }

        $listed = Company::where('in_listing', true)->count();
        $active = $comsec->activeCount();
        $out[] = '# Why people differ (counts; ID shapes with digits as 9 and letters as A)';
        foreach ($why as $reason => $n) {
            $out[] = sprintf('  %4d  %s', $n, $reason);
        }
        $out[] = '';
        $out[] = "Active companies: Master Listing {$listed}, database {$active}";
        $out[] = '';
        foreach ($tally as $what => [$ok, $bad]) {
            $out[] = sprintf('%-48s %4d agree, %4d differ%s', $what, $ok, $bad, $bad ? ' (CompId '.implode(', ', $misses[$what] ?? []).')' : '');
        }
        $path = $this->option('out') ?: (getenv('USERPROFILE') ?: sys_get_temp_dir()).DIRECTORY_SEPARATOR.'Dropbox'.DIRECTORY_SEPARATOR.'comsec-compare.txt';
        file_put_contents($path, implode("\n", $out)."\n");
        $this->line(implode("\n", $out));
        $this->info("Written to {$path}");
        // On this screen only, never in the file: which companies, where only a few differ.
        $names = [];
        foreach ($misses as $what => $ids) {
            if (($tally[$what][1] ?? 0) <= 5) {
                foreach ($ids as $id) {
                    $names[] = "  {$what}: ".($comsec->record($id)['company']['name'] ?? "CompId {$id}")." (CompId {$id})";
                }
            }
        }
        if ($names) {
            $this->line('');
            $this->warn('Companies to check in ComSec (shown here only, not in the file):');
            $this->line(implode("\n", $names));
        }

        return self::SUCCESS;
    }

    /**
     * The whole Master Listing and Personal Listing rows built from the database against the
     * ones read from the screens, column by column. Differences are explained by shapes, or by
     * values for columns that hold only codes and words (ID type, nationality, ticks, day/month).
     *
     * @param  array<string, int>  $why
     */
    private function compareRows(ComsecData $comsec, int $compId, Company $company, \Closure $count, array &$why): void
    {
        $key = fn (?string $s) => preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $s));
        $norm = fn (?string $s) => preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', trim((string) $s), $m) ? sprintf('%04d%02d%02d', $m[3], $m[2], $m[1]) : $key($s);
        $shape = fn (?string $v) => trim((string) $v) === '' ? '(blank)' : mb_substr(preg_replace(['/[0-9]/', '/[A-Za-z]/', '/\R/'], ['9', 'A', '⏎'], trim((string) $v)), 0, 40);
        $values = ['DI(D)', 'DI(M)', 'ID Type', 'Nationality', 'Director', 'Alt Dir', 'Member', 'Secretary', 'Type Of Shares', 'Details Of Shares'];
        $add = function (string $reason) use (&$why) {
            $why[$reason] = ($why[$reason] ?? 0) + 1;
        };
        $explain = fn (string $list, string $column, ?string $ours, ?string $db) => in_array($column, $values, true)
            ? "{$list} {$column}: listing \"{$ours}\" vs database \"{$db}\""
            : "{$list} {$column}: listing {$shape($ours)} vs database {$shape($db)}";

        $row = $comsec->masterListingRow($compId);
        if (is_array($company->listing_row) && $row) {
            $record = $comsec->record($compId)['company'];
            foreach ($company->listing_row as $column => $ours) {
                if (! array_key_exists($column, $row)) {
                    $add("Master Listing column not built from the database: {$column}");

                    continue;
                }
                // ComSec lists MSIC codes in no fixed order (comsec:compare): compare them as a set.
                $codes = fn (?string $v) => collect(preg_split('/\R/', trim((string) $v)))->map($key)->filter()->sort()->implode(',');
                $same = $column === 'MSIC Code(s)' ? $codes($ours) === $codes($row[$column]) : $norm($ours) === $norm($row[$column]);
                $count("row: {$column}", $same, $compId);
                if ($same) {
                    continue;
                }
                $reason = $explain('Master Listing', $column, $ours, $row[$column]);
                if (in_array($column, ["Employer's No", 'MSIC Code(s)'], true)) {
                    // The letters only (prefixes such as E, or a placeholder), never the digits.
                    $letters = fn (?string $v) => str_replace("\n", '⏎', preg_replace('/[0-9]/', '9', trim((string) $v)));
                    $reason = "Master Listing {$column}: listing {$letters($ours)} vs database {$letters($row[$column])}";
                }
                if (str_contains($column, 'kept Address')) {
                    $use = (string) ($comsec->companyValue($compId, str_starts_with($column, 'Register') ? 'BookKeptAddressUse' : 'FinancialKeptAddressUse') ?? '?');
                    $matches = collect(['registered_address', 'business_address', 'books_kept_address', 'financial_records_address'])
                        ->filter(fn ($a) => $key($record[$a]) !== '' && $key($record[$a]) === $key($ours))->implode('/');
                    $reason = "Master Listing {$column}: address use {$use}, listing is ".($matches ?: 'none of the addresses');
                }
                $add($reason);
            }
        }

        $listed = CompanyPerson::where('company_id', $company->id)->get();
        if ($listed->isEmpty()) {
            return;
        }
        $db = collect($comsec->personalListingRows($compId))->keyBy(fn ($r) => $key($r['Identification Number']) ?: $key($r['Person Name']));
        $secretaries = collect($comsec->record($compId)['secretaries'])->where('in_office', true)->pluck('name')->map($key)->all();
        foreach ($listed as $person) {
            $ours = (array) $person->row;
            $theirs = $db->get($key($ours['Identification Number'] ?? '') ?: $key($ours['Person Name'] ?? ''));
            $count('Personal Listing person built from the database', $theirs !== null, $compId);
            if (! $theirs) {
                continue;
            }
            foreach ($ours as $column => $value) {
                if (str_contains((string) $column, '(H)')) {
                    continue;
                }
                if (! array_key_exists($column, $theirs)) {
                    $add("Personal Listing column not built from the database: {$column}");

                    continue;
                }
                $same = $norm($value) === $norm($theirs[$column]);
                $count("person: {$column}", $same, $compId);
                if ($same) {
                    continue;
                }
                $reason = $explain('Personal Listing', (string) $column, $value, $theirs[$column]);
                if ($column === 'Lodge By') {
                    $v = $key($value);
                    $lodgers = $comsec->lodgers($compId);
                    $sources = $comsec->lodgeSources($compId);
                    $found = array_keys(array_filter($sources, fn ($names) => in_array($v, array_map($key, $names), true)));
                    $reason = 'Personal Listing Lodge By ('.count($lodgers).' SignLodger rows; ours is '.($lodgers ? 'the first' : 'the first secretary').'): listing is '.match (true) {
                        $v === $key($ours['Person Name'] ?? '') => 'the person themself',
                        $found !== [] => 'in '.implode(', ', $found),
                        in_array($v, $secretaries, true) => 'a secretary in office',
                        $v === $key($company->name) => 'the company',
                        default => 'something else ('.$shape($value).')',
                    };
                }
                $add($reason);
            }
        }
        $only = $db->count() - $listed->count();
        if ($only !== 0) {
            $add('Personal Listing: the database has '.($only > 0 ? 'more' : 'fewer').' people for a company');
        }
    }

    /**
     * Why a company's people differ, without naming anyone: each person on one side only is
     * counted by whether the same name is on the other side (then the two ID shapes are shown,
     * digits as 9 and letters as A) or not at all.
     *
     * @param  list<array>  $dbPeople
     * @param  list<CompanyPerson>  $listedPeople
     * @param  array<string, int>  $why
     */
    private function explain(string $role, array $dbPeople, array $listedPeople, \Closure $key, array &$why): void
    {
        $shape = fn (?string $id) => $id === null || trim($id) === '' ? '(none)' : preg_replace(['/[0-9]/', '/[A-Za-z]/'], ['9', 'A'], trim($id));
        $dbById = collect($dbPeople)->keyBy(fn ($p) => $key($p['id_no']));
        $listById = collect($listedPeople)->keyBy(fn ($p) => $key($p->id_number));
        $dbByName = collect($dbPeople)->keyBy(fn ($p) => $key($p['name']));
        $listByName = collect($listedPeople)->keyBy(fn ($p) => $key($p->name));
        $add = function (string $reason) use (&$why) {
            $why[$reason] = ($why[$reason] ?? 0) + 1;
        };
        foreach ($listedPeople as $p) {
            if ($dbById->has($key($p->id_number)) && $key($p->id_number) !== '') {
                continue;
            }
            $twin = $dbByName->get($key($p->name));
            $add($twin
                ? "{$role}: same name, ID differs: listing {$p->id_type} ".$shape($p->id_number).' vs database '.($twin['id_type'] ?? '?').' '.$shape($twin['id_no'])
                : "{$role}: in the listing only (".($p->id_type ?: 'no ID type').' '.$shape($p->id_number).')');
        }
        foreach ($dbPeople as $d) {
            if ($listById->has($key($d['id_no'])) && $key($d['id_no']) !== '') {
                continue;
            }
            if ($listByName->has($key($d['name']))) {
                continue; // counted above, from the listing's side
            }
            $units = $d['shares']['all']['total']['units'] ?? null;
            $add("{$role}: in the database only (".($d['id_type'] ?? 'no ID type').' '.$shape($d['id_no']).($units !== null ? ($units > 0 ? ', holds shares' : ', 0 units') : '').')');
        }
    }
}
