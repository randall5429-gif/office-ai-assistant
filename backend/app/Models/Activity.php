<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in the activity log: something the AI PC did, when, and how it went. Shown
 * on the dashboard; the assistant will answer "when did you…?" questions from it.
 */
#[Fillable(['occurred_at', 'kind', 'company_id', 'subject', 'summary', 'outcome', 'details'])]
class Activity extends Model
{
    public const OK = 'ok';

    public const WARNING = 'warning';

    public const ERROR = 'error';

    /** Kinds, with their dashboard labels. */
    public const KINDS = [
        'listing.sync' => 'Master Listing read',
        'comsec.lookup' => 'ComSec lookup',
        'comsec.scan' => 'Company scan',
        'comsec.server' => 'ComSec server',
        'document' => 'Document drafted',
        'reminder' => 'Reminder',
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'details' => 'array'];
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public static function record(
        string $kind,
        string $summary,
        string $outcome = self::OK,
        ?Company $company = null,
        ?array $details = null,
        ?string $subject = null,
    ): self {
        return self::create([
            'occurred_at' => now(),
            'kind' => $kind,
            'company_id' => $company?->id,
            'subject' => $subject ?? $company?->name,
            'summary' => $summary,
            'outcome' => $outcome,
            'details' => $details,
        ]);
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }
}
