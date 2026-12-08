<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A staff WhatsApp number allowed to instruct the assistant (D-031; Dashboard → WhatsApp). */
#[Fillable(['phone', 'name', 'enabled'])]
class AllowedSender extends Model
{
    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    /**
     * A number as WhatsApp gives it: digits with the country code. "012-345 6789" (a
     * Malaysian number written locally) becomes 60123456789.
     */
    public static function normalise(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);
        if (str_starts_with($digits, '0')) {
            $digits = '6'.$digits;
        }

        return $digits;
    }

    public static function allows(string $phone): ?self
    {
        return self::where('phone', self::normalise($phone))->where('enabled', true)->first();
    }
}
