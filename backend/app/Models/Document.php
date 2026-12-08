<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A draft document written by the assistant, with its DOCX and PDF renderings. */
#[Fillable(['conversation_id', 'bundle_id', 'title', 'file_name', 'spec', 'unresolved', 'pages', 'docx_path', 'pdf_path'])]
class Document extends Model
{
    protected function casts(): array
    {
        return ['spec' => 'array', 'unresolved' => 'array'];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** @return BelongsTo<DocumentBundle, $this> */
    public function bundle(): BelongsTo
    {
        return $this->belongsTo(DocumentBundle::class);
    }
}
