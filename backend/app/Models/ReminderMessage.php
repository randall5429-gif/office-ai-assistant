<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One email of a reminder, sent at most once: marked `sending` before the SMTP call and
 * `sent` after it, so an interrupted send is held for review, never repeated.
 */
#[Fillable(['reminder_id', 'kind', 'to_email', 'to_name', 'roles', 'cc', 'subject', 'letters', 'body', 'status', 'sent_as', 'sent_at', 'error'])]
class ReminderMessage extends Model
{
    public const LETTERS = 'letters';

    public const NOTICE = 'notice';

    public const PENDING = 'pending';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const REVIEW = 'review';

    public const FAILED = 'failed';

    protected function casts(): array
    {
        return ['roles' => 'array', 'cc' => 'array', 'letters' => 'array', 'sent_as' => 'array', 'sent_at' => 'datetime'];
    }

    /** @return BelongsTo<Reminder, $this> */
    public function reminder(): BelongsTo
    {
        return $this->belongsTo(Reminder::class);
    }
}
