<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One reminder: a company × type (FS, or AR & BO) × due date (REMINDERS.md §3). */
#[Fillable(['company_id', 'type', 'is_test', 'due_on', 'status', 'worker_job_id', 'note', 'sent_at'])]
class Reminder extends Model
{
    public const FS = 'fs';

    public const ARBO = 'arbo';

    public const TYPES = [self::FS => 'FS', self::ARBO => 'AR & BO'];

    public const SCHEDULED = 'scheduled';

    /** Released by staff from review ("Send now"): sent even if long overdue. */
    public const APPROVED = 'approved';

    /** Waiting for the worker to read the company's directors and members (AR & BO). */
    public const COLLECTING = 'collecting';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    /** Not sent, deliberately: due before go-live, or marked done by staff. */
    public const DONE = 'done';

    /** Held for staff: long overdue, an interrupted send, or a problem to look at. */
    public const REVIEW = 'review';

    public const SKIPPED = 'skipped';

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'is_test' => 'boolean'];
    }

    /**
     * Stored as a plain date ("2026-09-01"), so it can be matched and compared as text
     * (the `date` cast would store "2026-09-01 00:00:00").
     */
    protected function dueOn(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value ? CarbonImmutable::parse($value) : null,
            set: fn ($value) => CarbonImmutable::parse($value)->toDateString(),
        );
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return HasMany<ReminderMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(ReminderMessage::class);
    }

    /** @return BelongsTo<WorkerJob, $this> */
    public function workerJob(): BelongsTo
    {
        return $this->belongsTo(WorkerJob::class);
    }

    public function label(): string
    {
        return (self::TYPES[$this->type] ?? $this->type).($this->is_test ? ' test' : '');
    }

    /** Emails go to the test address only: test mode, or a test from the dashboard. */
    public function sendsToTestAddress(): bool
    {
        return $this->is_test || config('reminders.test_mode');
    }
}
