<?php

namespace App\Console\Commands;

use App\Comsec\ComsecData;
use App\Comsec\ComsecMirror;
use App\Models\Company;
use App\Models\CompanyPerson;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;

/**
 * Finds where each Master Listing and Personal Listing column comes from in ComSec's database
 * (D-032), so the listings can be built from the copy instead of ComSec's screens: for every
 * column, the database columns whose values match it for the most companies (or people).
 * Writes only column names and counts, never values.
 */
#[Signature('comsec:columns {--out= : Where to write it (default: comsec-columns.txt in the Dropbox folder)}')]
#[Description('Find which database columns give each listing column (column names and counts only)')]
class FindComsecColumns extends Command
{
    private Connection $db;

    public function handle(): int
    {
        $db = ComsecMirror::db();
        $comsec = ComsecData::current();
        if (! $db || ! $comsec) {
            $this->error('There is no copy of ComSec\'s database yet: run comsec:mirror first.');

            return self::FAILURE;
        }
        $this->db = $db;
        $out = ['Where each listing column is in ComSec\'s database (column names and counts only), '.now()->format('Y-m-d H:i'), '',
            'exact = the listing value equals one of the column\'s values for that company (or person); within = it contains one (multi-value cells).', ''];

        // Our companies and their CompIds.
        $companies = [];
        foreach (Company::where('in_listing', true)->whereNotNull('listing_row')->get() as $company) {
            if ($id = $comsec->compId($company)) {
                $companies[$id] = $company;
            }
        }
        $ids = array_keys($companies);

        // Every value of every table with a CompId, per company, plus pairs such as TelNo0 + TelNo1.
        $tables = collect($db->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE '\\_%' ESCAPE '\\'"))->pluck('name');
        $byCompany = [];
        $byPerson = [];
        $personal = [];
        foreach ($tables as $table) {
            $columns = collect($db->select('PRAGMA table_info("'.$table.'")'))->pluck('name')->all();
            if ($table === 'Personal') {
                foreach ($db->table($table)->get() as $row) {
                    $personal[(int) $row->PersonId] = $this->forms((array) $row, $table);
                }

                continue;
            }
            if (! in_array('CompId', $columns, true)) {
                continue;
            }
            $hasPerson = in_array('PersonId', $columns, true);
            foreach ($db->table($table)->whereIn('CompId', $ids)->get() as $row) {
                $forms = $this->forms((array) $row, $table);
                foreach ($forms as $candidate => $values) {
                    foreach (array_keys($values) as $v) {
                        $byCompany[(int) $row->CompId][$candidate][$v] = true;
                        if ($hasPerson) {
                            $byPerson[(int) $row->CompId.':'.(int) $row->PersonId][$candidate][$v] = true;
                        }
                    }
                }
            }
        }
        // What ComsecData already derives (addresses, auditors …), as candidates too.
        foreach ($ids as $id) {
            $record = $comsec->record($id);
            foreach ([...$record['company'], ...$comsec->listing($id)] as $key => $value) {
                if (is_scalar($value)) {
                    foreach (self::valueForms((string) $value) as $v => $_) {
                        $byCompany[$id]["derived.{$key}"][$v] = true;
                    }
                }
            }
            foreach (['auditors', 'tax_agents'] as $list) {
                if ($record[$list]) {
                    $byCompany[$id]["derived.{$list} (joined)"][self::key(implode(' ', $record[$list]))] = true;
                }
            }
        }

        $out[] = '# Master Listing ('.count($companies).' companies)';
        $columns = collect($companies)->flatMap(fn (Company $c) => array_keys($c->listing_row))->unique()->values();
        foreach ($columns as $column) {
            $cells = [];
            foreach ($companies as $id => $company) {
                $cells[] = [$company->listing_row[$column] ?? '', $byCompany[$id] ?? []];
            }
            $out[] = $this->best($column, $cells);
        }

        // Personal Listing: each row's person, found by ID number among the company's people.
        $index = [];
        $idColumn = '/\.(ICNo0\+ICNo1\+ICNo2|PassportNo|OldICNo|CustomID|NewBusRegisterNumber|BusRegisterNo0\+BusRegisterNo1)$/';
        $holders = [...array_map(null, array_keys($personal), $personal)];
        foreach ($byPerson as $key => $forms) {
            $holders[] = [(int) explode(':', $key)[1], $forms];
        }
        foreach ($holders as [$personId, $forms]) {
            foreach ($forms as $c => $values) {
                if (preg_match($idColumn, $c)) {
                    foreach (array_keys($values) as $v) {
                        $index[$v][$personId] = $personId;
                    }
                }
            }
        }
        $byCompanyId = collect($companies)->mapWithKeys(fn (Company $c, $id) => [$c->id => $id]);
        $rows = [];
        $found = 0;
        $people = CompanyPerson::whereIn('company_id', $byCompanyId->keys())->get();
        foreach ($people as $p) {
            $compId = $byCompanyId[$p->company_id];
            $personId = collect($index[self::key((string) $p->id_number)] ?? [])->first(fn ($pid) => isset($byPerson["{$compId}:{$pid}"]));
            if ($personId === null) {
                continue;
            }
            $found++;
            $candidates = $personal[$personId] ?? [];
            foreach ($byPerson["{$compId}:{$personId}"] as $c => $values) {
                $candidates[$c] = ($candidates[$c] ?? []) + $values;
            }
            foreach ($byCompany[$compId] ?? [] as $c => $values) {
                if (str_starts_with($c, 'Company.')) {
                    $candidates[$c] = $values;
                }
            }
            $rows[] = [(array) json_decode((string) $p->getRawOriginal('row'), true), $candidates];
        }
        $out[] = '';
        $out[] = "# Personal Listing ({$people->count()} rows; {$found} matched to a person in the database by ID number)";
        $columns = collect($rows)->flatMap(fn ($r) => array_keys($r[0]))->unique()->values();
        foreach ($columns as $column) {
            $out[] = $this->best((string) $column, array_map(fn ($r) => [$r[0][$column] ?? '', $r[1]], $rows));
        }

        $path = $this->option('out') ?: (getenv('USERPROFILE') ?: sys_get_temp_dir()).DIRECTORY_SEPARATOR.'Dropbox'.DIRECTORY_SEPARATOR.'comsec-columns.txt';
        file_put_contents($path, implode("\n", $out)."\n");
        $this->line(implode("\n", $out));
        $this->info("Written to {$path}");

        return self::SUCCESS;
    }

    /**
     * One listing column's best database columns: "Column (n filled): Table.Column exact a / within b, …".
     *
     * @param  list<array{0: mixed, 1: array<string, array<string, true>>}>  $cells
     */
    private function best(string $column, array $cells): string
    {
        $filled = 0;
        $exact = [];
        $within = [];
        foreach ($cells as [$value, $candidates]) {
            $forms = self::valueForms((string) $value);
            if ($forms === []) {
                continue;
            }
            $filled++;
            $whole = self::key((string) $value);
            foreach ($candidates as $c => $values) {
                if (array_intersect_key($values, $forms)) {
                    $exact[$c] = ($exact[$c] ?? 0) + 1;
                } elseif (strlen($whole) >= 3) {
                    foreach (array_keys($values) as $v) {
                        if (strlen((string) $v) >= 3 && str_contains($whole, (string) $v)) {
                            $within[$c] = ($within[$c] ?? 0) + 1;
                            break;
                        }
                    }
                }
            }
        }
        $score = [];
        foreach (array_keys($exact + $within) as $c) {
            $score[$c] = ($exact[$c] ?? 0) * 1000 + ($within[$c] ?? 0);
        }
        arsort($score);
        $top = array_map(fn ($c) => sprintf('%s exact %d / within %d', $c, $exact[$c] ?? 0, $within[$c] ?? 0), array_slice(array_keys($score), 0, 4));

        return sprintf('  %-34s (%d filled): %s', $column, $filled, $top ? implode('; ', $top) : 'no match');
    }

    /**
     * A row's values as comparable forms, per "Table.Column", plus pairs X0 + X1 (+ X2).
     *
     * @return array<string, array<string, true>>
     */
    private function forms(array $row, string $table): array
    {
        $forms = [];
        foreach ($row as $column => $value) {
            if ($value === null || in_array($column, ['TrackId', 'CompId', 'PersonId'], true)) {
                continue;
            }
            foreach (self::valueForms((string) $value) as $v => $_) {
                $forms["{$table}.{$column}"][$v] = true;
            }
            if (preg_match('/^(.*)0$/', (string) $column, $m) && isset($row[$m[1].'1'])) {
                $joined = [$m[1].'0', $m[1].'1'];
                $parts = [(string) $value, (string) $row[$m[1].'1']];
                if (isset($row[$m[1].'2'])) {
                    $joined[] = $m[1].'2';
                    $parts[] = (string) $row[$m[1].'2'];
                }
                if (($k = self::key(implode('', $parts))) !== '') {
                    $forms["{$table}.".implode('+', $joined)][$k] = true;
                }
            }
        }

        return $forms;
    }

    /** A value's comparable forms: letters and digits only, and a date as yyyymmdd. @return array<string, true> */
    private static function valueForms(string $value): array
    {
        $value = trim($value);
        if ($value === '' || $value === '0' || strcasecmp($value, 'Unchecked') === 0) {
            return [];
        }
        $forms = [];
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $m)) {
            $forms[sprintf('%04d%02d%02d', $m[3], $m[2], $m[1])] = true;
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T]|$)/', $value, $m)) {
            $forms[$m[1].$m[2].$m[3]] = true;
        }
        if (($k = self::key($value)) !== '') {
            $forms[$k] = true;
        }

        return $forms;
    }

    private static function key(string $value): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($value));
    }
}
