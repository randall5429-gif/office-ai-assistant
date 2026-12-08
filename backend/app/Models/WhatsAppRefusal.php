<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A number not on the allowed list that messaged the assistant (D-031; shown on Dashboard → WhatsApp). */
#[Fillable(['phone', 'profile_name', 'messages', 'told_at'])]
class WhatsAppRefusal extends Model
{
    protected $table = 'whatsapp_refusals';

    protected function casts(): array
    {
        return ['told_at' => 'datetime'];
    }
}
