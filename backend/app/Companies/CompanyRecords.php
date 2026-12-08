<?php

namespace App\Companies;

use App\Comsec\ComsecMirror;
use App\Jobs\ImportListingsFromDatabase;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Setting;
use App\Models\WorkerJob;
use App\Reminders\ListingImporter;
use App\Support\LocalTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The stored copy of ComSec (D-022), so drafting and reminders do not have to wait for it.
 *  - A scan at 9 am, 12 pm and 5 pm office time reads two listings: the Master Listing
 *    (every company) and Personal Listing (Active) (every director, member and secretary,
 *    with ID numbers and emails). About 25 minutes in all (reading every
 *    company one by one made a scan take most of the day).
 *  - A company's full record (Company Info, addresses, people's details, shares) is read
 *    one company at a time only when needed: before its AR & BO reminder, when staff ask
 *    for fresh details, or "Read now" on the Companies page. Every full lookup refreshes
 *    the company's stored record.
 */
class CompanyRecords
{
    /** Scan times, office time. */
    public const SCAN_TIMES = ['09:00', '12:00', '17:00'];

    public const SCAN_STARTED = 'company_scan.started_at';

    public const SCAN_REPORTED = 'company_scan.reported_at';

    /** A scan skips companies read this recently (by the previous scan, still running, or a lookup). */
    public const SKIP_READ_WITHIN_HOURS = 4;

    /** How old a stored record may be for an AR & BO reminder to use it instead of reading ComSec. */
    public const FRESH_HOURS = 36;

    /**
     * Queues a full read of one company, unless one is already waiting (a waiting
     * background read is moved ahead when the read is wanted now). Null if the company
     * has no registration number to look it up by.
     */
    public static function queueRead(Company $company, bool $background): ?WorkerJob
    {
        $number = $company->new_registration_no ?: $company->registration_no;
        if (blank($number)) {
            return null;
        }
        $pending = WorkerJob::where('type', 'comsec.lookup')->where('company_id', $company->id)
            ->whereIn('status', [WorkerJob::QUEUED, WorkerJob::CLAIMED])->first();
        if ($pending) {
            if (! $background && $pending->background) {
                $pending->update(['background' => false]);
            }

            return $pending;
        }

        return WorkerJob::enqueue('comsec.lookup', ['company' => $number, 'details' => true, 'members' => true],
            background: $background, companyId: $company->id);
    }

    /**
     * Starts a scan: the Master Listing and Personal Listing (Active). With ComSec's database
     * (D-034) they are built from a fresh copy of it, without opening ComSec; otherwise the
     * worker reads them from ComSec's screens.
     */
    public static function scan(string $reason): void
    {
        Setting::put(self::SCAN_STARTED, now()->toIso8601String());
        if (self::fromDatabase()) {
            ImportListingsFromDatabase::start($reason);
            Activity::record('comsec.scan', "Company scan started ({$reason}): copying ComSec's database and building the Master Listing and Personal Listing from it");

            return;
        }
        ListingImporter::queue($reason);
        PersonalListingImporter::queue();
        Activity::record('comsec.scan', "Company scan started ({$reason}): the Master Listing and Personal Listing queued for reading");
    }

    /** Whether the listings come from ComSec's database (D-034) rather than its screens. */
    public static function fromDatabase(): bool
    {
        return app(ComsecMirror::class)->configured();
    }

    /**
     * Queues a full read of every listed company not read in the last few hours, oldest
     * first, as background jobs (they wait behind everything else). Takes hours; not on the
     * dashboard (the listings give what the scans need). Returns how many.
     */
    public static function readAll(string $reason): int
    {
        Setting::put(self::SCAN_STARTED, now()->toIso8601String());
        $queued = 0;
        $companies = Company::where('in_listing', true)
            ->where(fn ($q) => $q->whereNull('record_read_at')->orWhere('record_read_at', '<', now()->subHours(self::SKIP_READ_WITHIN_HOURS)))
            ->orderByRaw('record_read_at is not null')->orderBy('record_read_at')->orderBy('id')->get();
        foreach ($companies as $company) {
            $queued += self::queueRead($company, true)?->wasRecentlyCreated ? 1 : 0;
        }
        Activity::record('comsec.scan', "Reading every company in full ({$reason}): {$queued} companies queued");

        return $queued;
    }

    /** The scan time (9 am, 12 pm or 5 pm, office time) most recently passed at $now. */
    public static function lastScanTime(CarbonImmutable $now): CarbonImmutable
    {
        $local = $now->setTimezone(config('assistant.timezone'));
        $times = collect(self::SCAN_TIMES)->map(fn ($t) => $local->setTimeFromTimeString($t))
            ->merge(collect(self::SCAN_TIMES)->map(fn ($t) => $local->subDay()->setTimeFromTimeString($t)));

        return $times->filter(fn ($t) => $t->lte($local))->sortDesc()->first();
    }

    /** Whether the latest scan time has passed without a scan (the PC was off, or the first start). */
    public static function scanDue(CarbonImmutable $now): bool
    {
        $started = Setting::get(self::SCAN_STARTED);

        return ! $started || CarbonImmutable::parse($started)->lt(self::lastScanTime($now));
    }

    /**
     * Called with every finished lookup. A successful full read (details and members)
     * becomes the company's stored record; a background read then keeps only a summary
     * on the job (the record holds the personal details).
     */
    public static function finished(WorkerJob $job): void
    {
        $full = ($job->payload['details'] ?? false) && ($job->payload['members'] ?? false);
        if ($job->status === WorkerJob::SUCCEEDED && $full) {
            $company = self::companyFor($job);
            if ($company) {
                $company->update([
                    'comsec_record' => Arr::except($job->result ?? [], ['steps', 'login', 'query', 'status_filter']),
                    'record_read_at' => now(),
                ]);
            }
            if ($job->background) {
                $job->update(['result' => ['stored' => (bool) $company, 'name' => $job->result['company']['name'] ?? null]]);
            }
        }
        if ($job->background) {
            self::reportIfScanDone();
        }
    }

    /**
     * The company a lookup read: the one it was queued for, if ComSec's registration
     * number agrees, otherwise the company with the registration number read.
     */
    private static function companyFor(WorkerJob $job): ?Company
    {
        $read = trim((string) ($job->result['company']['new_registration_no'] ?? ''));
        if ($job->company_id && ($company = Company::find($job->company_id))) {
            if ($read === '' || blank($company->new_registration_no) || $read === $company->new_registration_no) {
                return $company;
            }
            Activity::record('comsec.scan', "ComSec returned a different company ({$read}) when {$company->name} was read; not stored",
                Activity::WARNING, $company);

            return null;
        }

        return $read !== '' ? Company::firstWhere('new_registration_no', $read) : null;
    }

    /** One line in the activity log when the last background read of a scan is done. */
    private static function reportIfScanDone(): void
    {
        $started = Setting::get(self::SCAN_STARTED);
        $reported = Setting::get(self::SCAN_REPORTED);
        if (! $started || ($reported && $reported >= $started)) {
            return;
        }
        $jobs = WorkerJob::where('type', 'comsec.lookup')->where('background', true)
            ->where('created_at', '>=', CarbonImmutable::parse($started)->subMinute())->get();
        if ($jobs->contains(fn ($j) => in_array($j->status, [WorkerJob::QUEUED, WorkerJob::CLAIMED], true))) {
            return;
        }
        Setting::put(self::SCAN_REPORTED, now()->toIso8601String());
        $failed = $jobs->where('status', WorkerJob::FAILED);
        $names = Company::whereIn('id', $failed->pluck('company_id'))->pluck('name')->all();
        Activity::record('comsec.scan',
            sprintf('Company scan finished: %d companies read%s', $jobs->count() - $failed->count(),
                $failed->isEmpty() ? '' : ", {$failed->count()} could not be read: ".implode(', ', $names)),
            $failed->isEmpty() ? Activity::OK : Activity::WARNING,
            details: ['failed' => $failed->map(fn ($j) => ['company' => $j->payload['company'] ?? null, 'error' => $j->error])->values()->all()]);
    }

    /**
     * Stored companies matching what staff typed: a 12-digit registration number, an old
     * number (123456-X), a Ref No, or a name. Names match exactly first, then as the
     * start of the name ("maju" → "MAJU SDN. BHD.", not "MAJURAMA …"), then anywhere.
     *
     * @return Collection<int, Company>
     */
    public static function find(string $query): Collection
    {
        $query = trim(preg_replace('/\s+/', ' ', $query));
        if ($query === '') {
            return collect();
        }
        // Every company known from the Master Listing or read in full.
        $known = fn () => Company::where(fn ($q) => $q->where('in_listing', true)->orWhereNotNull('comsec_record'));
        $compact = strtoupper(preg_replace('/[\s-]+/', '', $query));
        if (preg_match('/^\d{12}$/', $compact)) {
            return $known()->where('new_registration_no', $compact)->get();
        }
        if (preg_match('/^\d{1,8}[A-Z]$/', $compact)) {
            return $known()->whereRaw("replace(upper(registration_no), '-', '') = ?", [$compact])->get();
        }
        $byRef = $known()->whereRaw('upper(ref_no) = ?', [strtoupper($query)])->get();
        if ($byRef->isNotEmpty()) {
            return $byRef;
        }
        $upper = mb_strtoupper($query);
        $names = $known()->where('name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $query).'%')->get();
        foreach ([
            fn (Company $c) => mb_strtoupper($c->name) === $upper,
            fn (Company $c) => preg_match('/^'.preg_quote($upper, '/').'\b/u', mb_strtoupper($c->name)) === 1,
            fn (Company $c) => str_starts_with(mb_strtoupper($c->name), $upper),
            fn () => true,
        ] as $tier) {
            $hits = $names->filter($tier)->values();
            if ($hits->isNotEmpty()) {
                return $hits;
            }
        }

        return collect();
    }

    /**
     * What the stored copy holds for a company, for the assistant: its full record if it
     * was read, the Master Listing details, and the people from Personal Listing.
     */
    public static function stored(Company $company): array
    {
        $peopleReadAt = Setting::get(PersonalListingImporter::READ_AT);
        $people = $company->people()->orderBy('name')->get();

        return array_filter([
            'full_record' => $company->comsec_record,
            'full_record_read_at' => $company->record_read_at ? LocalTime::at($company->record_read_at) : null,
            // Every Master Listing column as read (including those not used yet).
            'master_listing' => $company->listing_row ? array_filter($company->listing_row) + ['name' => $company->name]
                : array_filter($company->only(['name', 'ref_no', 'registration_no', 'new_registration_no', 'year_end',
                    'email', 'secretary_name', 'registered_address', 'tel', 'hp']) + ['incorporated_on' => $company->incorporated_on?->format('j/n/Y')]),
            'master_listing_read_at' => $company->last_seen_at ? LocalTime::at($company->last_seen_at) : null,
            'people' => $people->isEmpty() ? null : $people->map->summary()->all(),
            // The firm that handles the company (Ref No K-/L-/W-: Firm B), for letters from the firm.
            'firm' => $company->sender(),
            // Its full name, for "TO: …" and the text of letters (a receipt said "TO: FIRM B").
            'firm_name' => config('reminders.firms.'.$company->sender().'.name'),
            'secretary' => ($s = $company->secretary) ? array_filter(['name' => $s->name, 'mia_no' => $s->mia_no,
                'practising_certificate_no' => $s->practising_certificate_no]) : null,
            'people_read_at' => $people->isNotEmpty() && $peopleReadAt ? LocalTime::at(CarbonImmutable::parse($peopleReadAt)) : null,
            'note' => $company->comsec_record ? null
                : 'Only the listings are stored for this company. People\'s addresses and other personal details, shares, '
                    .'the resolution clauses and other Company Info fields are in the full record: look it up with refresh true when they are needed.',
        ], fn ($v) => $v !== null);
    }

    /** Scan progress for the dashboard. */
    public static function status(): array
    {
        $listed = Company::where('in_listing', true);
        $oldest = (clone $listed)->whereNotNull('comsec_record')->min('record_read_at');
        $started = Setting::get(self::SCAN_STARTED);

        return [
            'listed' => (clone $listed)->count(),
            'stored' => (clone $listed)->whereNotNull('comsec_record')->count(),
            'oldest' => $oldest ? CarbonImmutable::parse($oldest) : null,
            'waiting' => WorkerJob::where('type', 'comsec.lookup')->where('background', true)
                ->whereIn('status', [WorkerJob::QUEUED, WorkerJob::CLAIMED])->count(),
            'started' => $started ? CarbonImmutable::parse($started) : null,
            'times' => self::scanTimesText(),
        ];
    }

    /** "9 am, 12 pm and 5 pm". */
    public static function scanTimesText(): string
    {
        $times = array_map(fn ($t) => CarbonImmutable::createFromFormat('H:i', $t)->format('g a'), self::SCAN_TIMES);

        return implode(', ', array_slice($times, 0, -1)).' and '.end($times);
    }
}
