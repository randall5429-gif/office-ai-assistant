<?php

namespace App\Companies;

use App\Models\Activity;
use App\Models\Company;
use App\Models\CompanyPerson;
use App\Models\Setting;
use App\Models\WorkerJob;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Turns a finished Personal Listing (Active) job (every director, member and secretary of
 * every company) into the `company_people` table, replacing the previous read, and drops
 * the rows from the job afterwards (they hold everyone's ID numbers).
 */
class PersonalListingImporter
{
    public const TYPE = 'comsec.personal_listing';

    public const READ_AT = 'people.read_at';

    /** The read waiting for or running in the worker, if any. */
    public static function pending(): ?WorkerJob
    {
        return WorkerJob::where('type', self::TYPE)->whereIn('status', [WorkerJob::QUEUED, WorkerJob::CLAIMED])->first();
    }

    /**
     * Queues a read unless one is waiting or running. With $exportOnly the worker stops with
     * the error if the Preview export fails, instead of paging the grid (to test the export).
     */
    public static function queue(bool $exportOnly = false): WorkerJob
    {
        return self::pending() ?? WorkerJob::enqueue(self::TYPE, $exportOnly ? ['export_only' => true] : [], background: true);
    }

    public function finished(WorkerJob $job): void
    {
        if ($job->status !== WorkerJob::SUCCEEDED) {
            Activity::record('listing.sync', 'Personal Listing read failed: '.(($job->error['reason'] ?? null) ?: ($job->error['kind'] ?? 'unknown error')),
                Activity::ERROR, details: ['error' => $job->error]);

            return;
        }
        try {
            $counts = $this->import($job->result['rows'] ?? []);
        } catch (Throwable $e) {
            report($e);
            Activity::record('listing.sync', 'Personal Listing read, but importing it failed: '.$e->getMessage(), Activity::ERROR);

            return;
        }
        Setting::put(self::READ_AT, now()->toIso8601String());
        $job->update(['result' => ['record_count' => $job->result['record_count'] ?? null, 'rows' => $counts['rows'],
            'warnings' => $job->result['warnings'] ?? [], 'steps' => $job->result['steps'] ?? []]]);
        Activity::record('listing.sync', sprintf(
            'Personal Listing read: %d rows (%d people) for %d companies%s',
            $counts['rows'], $counts['people'], $counts['companies'],
            $counts['unmatched'] ? "; {$counts['unmatched']} rows for companies not in the Master Listing" : '',
        ));
    }

    /**
     * Replaces `company_people` with these rows (column header → value).
     *
     * @param  list<array<string, string>>  $rows
     * @return array{rows: int, people: int, companies: int, unmatched: int}
     */
    public function import(array $rows): array
    {
        if ($rows === []) {
            throw new RuntimeException('the listing has no rows');
        }
        $byNew = Company::whereNotNull('new_registration_no')->pluck('id', 'new_registration_no');
        $byOld = Company::whereNotNull('registration_no')->get(['id', 'registration_no'])
            ->mapWithKeys(fn (Company $c) => [self::compact($c->registration_no) => $c->id]);

        return DB::transaction(function () use ($rows, $byNew, $byOld) {
            CompanyPerson::query()->delete();
            $now = now();
            $people = [];
            $companies = [];
            $unmatched = 0;
            foreach (array_chunk($rows, 200) as $chunk) {
                $insert = [];
                foreach ($chunk as $row) {
                    $get = fn (string $column) => ($v = trim((string) ($row[$column] ?? ''))) === '' ? null : $v;
                    $name = $get('Person Name');
                    if ($name === null) {
                        continue;
                    }
                    $new = $get('(C) New Registration No');
                    $old = $get('(C) Company No');
                    $companyId = ($new ? $byNew[$new] ?? null : null) ?? ($old ? $byOld[self::compact($old)] ?? null : null);
                    $companyId ? $companies[$companyId] = true : $unmatched++;
                    $people[$get('Identification Number') ?? $name] = true;
                    $insert[] = [
                        'company_id' => $companyId,
                        'company_name' => $get('Company Name'),
                        'company_no' => $old,
                        'new_registration_no' => $new,
                        'name' => $name,
                        'id_type' => $get('ID Type'),
                        'id_number' => $get('Identification Number'),
                        'nationality' => $get('Nationality'),
                        'lodge_by' => $get('Lodge By'),
                        'is_director' => self::checked($row['Director'] ?? null),
                        'is_alt_director' => self::checked($row['Alt Dir'] ?? null),
                        'is_member' => self::checked($row['Member'] ?? null),
                        'is_secretary' => self::checked($row['Secretary'] ?? null),
                        'director_email' => self::email($get('Director Email')),
                        'member_email' => self::email($get('Member Email')),
                        'secretary_email' => self::email($get('Secretary Email')),
                        'row' => json_encode($row, JSON_UNESCAPED_UNICODE),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                CompanyPerson::insert($insert);
            }

            return ['rows' => CompanyPerson::count(), 'people' => count($people), 'companies' => count($companies), 'unmatched' => $unmatched];
        });
    }

    private static function checked(?string $value): bool
    {
        return in_array(strtolower(trim((string) $value)), ['checked', 'true', 'yes', '1'], true);
    }

    private static function email(?string $value): ?string
    {
        return $value !== null && str_contains($value, '@') ? str_replace(["\r", "\n", ' '], '', $value) : null;
    }

    private static function compact(string $number): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', $number));
    }
}
