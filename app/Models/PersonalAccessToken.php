<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * #2176 — Sanctum personal access token with refresh-token lineage.
 *
 * Every token belongs to a `family_id` (one family per login). Rotation
 * keeps the row and stamps `rotated_at` + `revoked_at`; a replayed rotated
 * token therefore still resolves through `findToken()` and the guard can
 * recognise it as reuse.
 */
class PersonalAccessToken extends SanctumPersonalAccessToken
{
    /**
     * @var array<string, string>
     */
    protected $casts = [
        'abilities' => 'json',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
        'rotated_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Every mint path (`createToken()` in login, refresh, tests, restore)
        // goes through Eloquent, so no token can be stored without a family.
        static::creating(function (self $token): void {
            $family = $token->getAttribute('family_id');

            if ($family === null || $family === '') {
                $token->setAttribute('family_id', (string) Str::uuid());
            }
        });
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function wasRotated(): bool
    {
        return $this->rotated_at !== null;
    }
}
