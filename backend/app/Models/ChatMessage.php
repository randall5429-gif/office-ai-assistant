<?php

namespace App\Models;

use App\Assistant\ChatLog;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['conversation_id', 'direction', 'body', 'document_id', 'bundle_id', 'external_id', 'delivery', 'delivery_error', 'processed_at'])]
class ChatMessage extends Model
{
    public const IN = 'in';

    public const OUT = 'out';

    protected function casts(): array
    {
        return ['processed_at' => 'datetime'];
    }

    /** Each message, in or out, brings the chat's text file up to date (ChatLog). */
    protected static function booted(): void
    {
        static::created(fn (self $message) => $message->conversation && ChatLog::write($message->conversation));
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** @return HasMany<Attachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** @return BelongsTo<DocumentBundle, $this> */
    public function bundle(): BelongsTo
    {
        return $this->belongsTo(DocumentBundle::class);
    }
}
