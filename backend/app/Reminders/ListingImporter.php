<?php

namespace App\Reminders;

use App\Documents\CompanyFolders;
use App\Models\Activity;
use App\Models\Company;
use App\Models\ListingSync;
use App\Models\Secretary;
use App\Models\WorkerJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns a finished Master Listing job (the worker's CSV export of ComSec's Active
 * companies) into the `companies` table, records what changed in the activity log, and
 * then drops the full rows from the job (they hold every client's details).
 */
class ListingImporter
{
    /** Master Listing column → company field. */
    private const COLUMNS = [
        'Ref No' => 'ref_no',
        'Company Name' => 'name',
        'Register No' => 'registration_no',
        'New Register No' => 'new_registration_no',
        'Y/E' => 'year_end',
        'Date Incorporate' => 'incorporated_on',
        'Email' => 'email',
        'Secretary Name' => 'secretary_name',
        'Registered Address' => 'registered_address',
        'Tel Number' => 'tel',
        'HP Number' => 'hp',
    ];

    /** Columns kept in their own fields when the listing has them, not required. */
    private const OPTIONAL_COLUMNS = [
        'Type Of Shares' => 'type_of_shares',       // e.g. Ordinary
        'Details Of Shares' => 'details_of_shares', // e.g. Cash, Cash/ Otherwise
    ];

    /**
     * Queues a read unless one is already waiting. Returns the pending or new sync. With
     * $exportOnly the worker stops with the error if the Preview export fails, instead of
     * paging the grid (to test the export).
     */
    public static function queue(string $reason, bool $exportOnly = false): ListingSync
    {
        if ($pending = ListingSync::pending()) {
            return $pending;
        }
        $job = WorkerJob::enqueue('comsec.master_listing', $exportOnly ? ['export_only' => true] : []);

        return ListingSync::create(['worker_job_id' => $job->id, 'reason' => $reason, 'status' => ListingSync::QUEUED]);
    }

    /** Called when the worker reports a Master Listing job's outcome. */
    public function finished(WorkerJob $job): void
    {
        $sync = ListingSync::where('worker_job_id', $job->id)->first()
            ?? ListingSync::create(['worker_job_id' => $job->id, 'reason' => 'worker', 'status' => ListingSync::QUEUED]);

        if ($job->status !== WorkerJob::SUCCEEDED) {
            $sync->update(['status' => ListingSync::FAILED, 'error' => $job->error, 'finished_at' => now()]);
            Activity::record('listing.sync', 'Master Listing read failed: '.$this->reason($job->error), Activity::ERROR, details: ['error' => $job->error]);

            return;
        }

        $this->complete($sync, $job->result['rows'] ?? [], 'from ComSec\'s screens');
        // Keep the summary, not every client's details, on the job.
        $job->update(['result' => [
            'record_count' => $job->result['record_count'] ?? null,
            'companies' => $sync->fresh()->record_count,
            'warnings' => $job->result['warnings'] ?? [],
            'steps' => $job->result['steps'] ?? [],
        ]]);
    }

    /**
     * Imports a Master Listing's rows (read from ComSec's screens by the worker, or built from
     * its database, D-034) and records the outcome on the sync and in the activity log.
     *
     * @param  list<array<string, string>>  $rows
     */
    public function complete(ListingSync $sync, array $rows, string $source): void
    {
        try {
            $counts = $this->import($rows);
        } catch (Throwable $e) {
            report($e);
            $error = ['kind' => 'import_failed', 'reason' => $e->getMessage()];
            $sync->update(['status' => ListingSync::FAILED, 'error' => $error, 'finished_at' => now()]);
            Activity::record('listing.sync', "Master Listing read {$source}, but importing it failed: ".$e->getMessage(), Activity::ERROR);

            return;
        }

        $sync->update([
            'status' => ListingSync::SUCCEEDED,
            'record_count' => $counts['total'],
            'added' => count($counts['added']),
            'changed' => count($counts['changed']),
            'removed' => count($counts['removed']),
            'finished_at' => now(),
        ]);

        $summary = sprintf(
            'Master Listing read %s: %d companies (%d new, %d changed, %d no longer listed)',
            $source, $counts['total'], count($counts['added']), count($counts['changed']), count($counts['removed']),
        );
        // Every listed company has its folder in Google Drive (D-035).
        try {
            if ($made = app(CompanyFolders::class)->ensureAll()) {
                Activity::record('document', "Made Google Drive folders for {$made} new companies");
            }
        } catch (Throwable $e) {
            report($e);
            Activity::record('document', "Could not make the companies' Google Drive folders: ".$e->getMessage(), Activity::ERROR);
        }
        Activity::record('listing.sync', $summary, details: [
            'new' => $counts['added'],
            'changed' => $counts['changed'],
            'no_longer_listed' => $counts['removed'],
        ]);
    }

    /**
     * Upserts every row, marks companies missing from the listing as no longer listed,
     * and adds unknown secretaries. Returns the counts and names.
     *
     * @param  list<array<string, string>>  $rows
     * @return array{total: int, added: list<string>, changed: array<string, list<string>>, removed: list<string>}
     */
    public function import(array $rows): array
    {
        if ($rows === []) {
            throw new \RuntimeException('the export has no companies');
        }
        // A missing column would blank that field for every company: import nothing.
        $missing = array_diff(array_keys(self::COLUMNS), array_keys($rows[0]));
        if ($missing !== []) {
            throw new \RuntimeException('the listing has no column '.implode(', ', $missing));
        }

        return DB::transaction(function () use ($rows) {
            $now = now();
            $seen = [];
            $added = [];
            $changed = [];
            foreach ($rows as $row) {
                $fields = $this->fields($row);
                $key = $fields['new_registration_no'] ?? null;
                $company = $key
                    ? Company::firstWhere('new_registration_no', $key)
                    : Company::whereNull('new_registration_no')->firstWhere('registration_no', $fields['registration_no']);

                if (! $company) {
                    $company = Company::create([...$fields, 'listing_row' => $this->whole($row), 'in_listing' => true, 'first_seen_at' => $now, 'last_seen_at' => $now]);
                    $added[] = $company->name;
                } else {
                    $company->fill([...$fields, 'listing_row' => $this->whole($row), 'in_listing' => true, 'last_seen_at' => $now]);
                    $dirty = array_values(array_intersect(array_keys($company->getDirty()), Company::TRACKED));
                    if ($dirty !== []) {
                        $changed[$company->name] = $dirty;
                    }
                    $company->save();
                }
                $seen[] = $company->id;
            }

            $gone = Company::where('in_listing', true)->whereNotIn('id', $seen)->get();
            foreach ($gone as $company) {
                $company->update(['in_listing' => false]);
            }

            foreach (array_unique(array_filter(array_column($rows, 'Secretary Name'))) as $name) {
                Secretary::firstOrCreate(['name' => trim($name)]);
            }

            return [
                'total' => count($seen),
                'added' => $added,
                'changed' => $changed,
                'removed' => $gone->pluck('name')->all(),
            ];
        });
    }

    /**
     * The whole row, every column as read, also those not used yet.
     *
     * @param  array<string, string>  $row
     * @return array<string, string>
     */
    private function whole(array $row): array
    {
        $whole = [];
        foreach ($row as $column => $value) {
            if (trim((string) $column) !== '') {
                $whole[trim((string) $column)] = trim(str_replace("\r\n", "\n", (string) $value));
            }
        }

        return $whole;
    }

    /** @param array<string, string> $row */
    private function fields(array $row): array
    {
        $fields = [];
        foreach ([...self::COLUMNS, ...self::OPTIONAL_COLUMNS] as $column => $field) {
            $value = trim((string) ($row[$column] ?? ''));
            $fields[$field] = $value === '' ? null : $value;
        }
        if ($fields['name'] === null) {
            throw new \RuntimeException('a row has no company name');
        }
        $fields['incorporated_on'] = $this->date($fields['incorporated_on']);
        if ($fields['email'] !== null && ! str_contains($fields['email'], '@')) {
            $fields['email'] = null;
        }

        return $fields;
    }

    /** "9/5/2016" (ComSec's d/m/yyyy) → 2016-05-09. */
    private function date(?string $value): ?string
    {
        if ($value === null || ! preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $m)) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[1], (int) $m[3])
            ? CarbonImmutable::create((int) $m[3], (int) $m[2], (int) $m[1])->toDateString()
            : null;
    }

    private function reason(?array $error): string
    {
        return ($error['reason'] ?? null) ?: ($error['kind'] ?? 'unknown error');
    }
}
