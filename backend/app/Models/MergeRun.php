<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A mail merge (D-038): `templates` are letters the assistant wrote once with {blanks},
 * `rows` the list they are made for, `results` the documents made per row.
 */
#[Fillable(['conversation_id', 'title', 'templates', 'rows', 'status', 'results', 'finished_at'])]
class MergeRun extends Model
{
    public const PREPARED = 'prepared';

    public const RUNNING = 'running';

    public const DONE = 'done';

    protected function casts(): array
    {
        return ['templates' => 'array', 'rows' => 'array', 'results' => 'array', 'finished_at' => 'datetime'];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
