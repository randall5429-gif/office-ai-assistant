<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A desktop worker (comsec-worker on the AI PC) that may claim jobs.
 */
#[Fillable(['name', 'token_hash', 'enabled', 'version', 'last_status', 'last_seen_at'])]
#[Hidden(['token_hash'])]
class Worker extends Model
{
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'last_status' => 'array',
            'last_seen_at' => 'datetime',
        ];
    }

    /** @return HasMany<WorkerJob, $this> */
    public function jobs(): HasMany
    {
        return $this->hasMany(WorkerJob::class);
    }

    /**
     * Creates a worker and returns it with its plain token, which is shown once and
     * never stored.
     *
     * @return array{0: self, 1: string}
     */
    public static function register(string $name): array
    {
        $token = 'ow_'.Str::random(48);
        $worker = self::create(['name' => $name, 'token_hash' => self::hashToken($token)]);

        return [$worker, $token];
    }

    /** Issues a new token for this worker; the old one stops working. Returns the token. */
    public function replaceToken(): string
    {
        $token = 'ow_'.Str::random(48);
        $this->update(['token_hash' => self::hashToken($token)]);

        return $token;
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function findByToken(string $token): ?self
    {
        return self::where('token_hash', self::hashToken($token))->where('enabled', true)->first();
    }
}
