<?php

namespace App\Models;

use App\Forms\WordConverter;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** A file (image, PDF or Word form) sent with a chat message, stored as received. */
#[Fillable(['chat_message_id', 'original_name', 'media_type', 'size', 'path'])]
class Attachment extends Model
{
    public const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public const PDF = 'application/pdf';

    /** Word forms to fill in, by extension; .doc is turned into .docx by Word. */
    public const WORD_TYPES = [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'doc' => 'application/msword',
    ];

    /** @return BelongsTo<ChatMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class, 'chat_message_id');
    }

    public function isImage(): bool
    {
        return in_array($this->media_type, self::IMAGE_TYPES, true);
    }

    public function isWord(): bool
    {
        return in_array($this->media_type, self::WORD_TYPES, true);
    }

    /**
     * The Word form as .docx (storage path), converting a .doc once with Word; null if it
     * cannot be converted.
     */
    public function docxPath(): ?string
    {
        if ($this->media_type === self::WORD_TYPES['docx']) {
            return $this->path;
        }
        $docx = $this->path.'.docx';
        $disk = Storage::disk('local');
        if (! $disk->exists($docx) && ! app(WordConverter::class)->toDocx($disk->path($this->path), $disk->path($docx))) {
            return null;
        }

        return $docx;
    }
}
