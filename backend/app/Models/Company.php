<?php

namespace App\Models;

use App\Companies\CompanyRecords;
use App\Reminders\ReminderCalendar;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A client company as listed in ComSec's Master Listing (Company Status Active), kept up
 * to date by the Master Listing read (App\Reminders\ListingImporter), with a stored copy
 * of its full ComSec record (`comsec_record`, App\Companies\CompanyRecords).
 */
#[Fillable([
    'new_registration_no', 'registration_no', 'ref_no', 'name', 'year_end', 'incorporated_on',
    'email', 'secretary_name', 'registered_address', 'tel', 'hp', 'type_of_shares', 'details_of_shares', 'in_listing',
    'first_seen_at', 'last_seen_at', 'comsec_record', 'record_read_at', 'listing_row',
])]
class Company extends Model
{
    public const FIRM_B = 'Firm B';

    public const FIRM_A = 'Firm A';

    /** Fields compared to report what changed between two reads. */
    public const TRACKED = [
        'registration_no', 'ref_no', 'name', 'year_end', 'incorporated_on', 'email',
        'secretary_name', 'registered_address', 'tel', 'hp', 'type_of_shares', 'details_of_shares',
    ];

    protected function casts(): array
    {
        return [
            'incorporated_on' => 'date',
            'in_listing' => 'boolean',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'comsec_record' => 'array',
            'listing_row' => 'array',
            'record_read_at' => 'datetime',
        ];
    }

    /** Whether the stored ComSec record (D-022) was read within $hours of $now. */
    public function hasFreshRecord(CarbonInterface $now, int $hours = CompanyRecords::FRESH_HOURS): bool
    {
        return $this->comsec_record !== null && $this->record_read_at?->gte($now->copy()->subHours($hours)) === true;
    }

    /** @return BelongsTo<Secretary, $this> */
    public function secretary(): BelongsTo
    {
        return $this->belongsTo(Secretary::class, 'secretary_name', 'name');
    }

    /** @return HasMany<Reminder, $this> */
    public function reminders(): HasMany
    {
        return $this->hasMany(Reminder::class);
    }

    /** The latest real reminder of a type (by due date), for the status columns. */
    public function latestReminder(string $type): ?Reminder
    {
        return $this->reminders->where('type', $type)->where('is_test', false)->sortByDesc('due_on')->first();
    }

    /** The latest test of a type ("Send test now" on the dashboard). */
    public function latestTest(string $type): ?Reminder
    {
        return $this->reminders->where('type', $type)->where('is_test', true)->sortByDesc('id')->first();
    }

    /** People from Personal Listing (Active) (D-022). @return HasMany<CompanyPerson, $this> */
    public function people(): HasMany
    {
        return $this->hasMany(CompanyPerson::class);
    }

    /** @return HasMany<Activity, $this> */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    /** Which firm sends this company's reminders: Ref No K-, L- or W- → Firm B. */
    public function sender(): string
    {
        return self::senderFor($this->ref_no);
    }

    public static function senderFor(?string $refNo): string
    {
        return preg_match('/^\s*[KLW]-/i', (string) $refNo) ? self::FIRM_B : self::FIRM_A;
    }

    public function yearEndMonth(): ?int
    {
        return ReminderCalendar::yearEndMonth($this->year_end);
    }

    public function nextFsReminder(?CarbonInterface $today = null): ?CarbonImmutable
    {
        $month = $this->yearEndMonth();

        return $month ? ReminderCalendar::nextFs($month, $today ?? now()) : null;
    }

    public function nextArReminder(?CarbonInterface $today = null): ?CarbonImmutable
    {
        return $this->incorporated_on ? ReminderCalendar::nextAr($this->incorporated_on, $today ?? now()) : null;
    }

    /**
     * Data that stops reminders (REMINDERS.md §3): no Y/E → no FS reminder; no secretary
     * → no reminders at all. A missing email only means the secretary is told instead.
     *
     * @return list<string>
     */
    public function issues(): array
    {
        return array_values(array_filter([
            $this->yearEndMonth() ? null : 'no Y/E',
            filled($this->secretary_name) ? null : 'no secretary',
            filled($this->email) ? null : 'no email',
            $this->in_listing ? null : 'not in the latest listing',
        ]));
    }
}
