<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A secretary of the firm, as named in ComSec, with the email reminders are CC'd to and the
 * MIA and practising certificate numbers the documents show.
 */
#[Fillable(['name', 'email', 'mia_no', 'practising_certificate_no'])]
class Secretary extends Model
{
    /** @return HasMany<Company, $this> */
    public function companies(): HasMany
    {
        return $this->hasMany(Company::class, 'secretary_name', 'name');
    }
}
