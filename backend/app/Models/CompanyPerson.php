<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person in one company, from ComSec's Personal Listing (Active) (D-022). */
#[Fillable([
    'company_id', 'company_name', 'company_no', 'new_registration_no', 'name', 'id_type', 'id_number',
    'nationality', 'lodge_by', 'is_director', 'is_alt_director', 'is_member', 'is_secretary',
    'director_email', 'member_email', 'secretary_email', 'row',
])]
class CompanyPerson extends Model
{
    protected $table = 'company_people';

    protected function casts(): array
    {
        return [
            'is_director' => 'boolean',
            'is_alt_director' => 'boolean',
            'is_member' => 'boolean',
            'is_secretary' => 'boolean',
            'row' => 'array',
        ];
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return list<string> e.g. ["director", "member"] */
    public function roles(): array
    {
        return array_keys(array_filter([
            'director' => $this->is_director,
            'alternate director' => $this->is_alt_director,
            'member' => $this->is_member,
            'secretary' => $this->is_secretary,
        ]));
    }

    /** For the assistant and the dashboard. */
    public function summary(): array
    {
        return array_filter([
            'name' => $this->name,
            'id_type' => $this->id_type,
            'id_number' => $this->id_number,
            'nationality' => $this->nationality,
            'roles' => $this->roles(),
            'director_email' => $this->director_email,
            'member_email' => $this->member_email,
            'secretary_email' => $this->secretary_email,
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);
    }
}
