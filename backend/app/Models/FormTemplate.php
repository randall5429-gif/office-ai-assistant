<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A saved form (D-036): one or more Word forms (e.g. PD 11's notice and cover letter) with
 * the fill plan of a run staff approved, so it can be filled again by name without being
 * sent, and comes out the same each time.
 */
#[Fillable(['name', 'title', 'forms', 'form_run_id', 'used', 'last_used_at'])]
class FormTemplate extends Model
{
    protected function casts(): array
    {
        return ['forms' => 'array', 'last_used_at' => 'datetime'];
    }

    /** By the name staff use, ignoring case, spaces and punctuation ("pd11" is "PD 11"). */
    public static function named(string $name): ?self
    {
        $key = self::key($name);
        if ($key === '') {
            return null;
        }

        return self::all()->first(fn (self $t) => self::key($t->name) === $key)
            ?? (($found = self::all()->filter(fn (self $t) => str_contains(self::key($t->name), $key) || str_contains($key, self::key($t->name))))->count() === 1 ? $found->first() : null);
    }

    public static function key(string $text): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower($text));
    }
}
