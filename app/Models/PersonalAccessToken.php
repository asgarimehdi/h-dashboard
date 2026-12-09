<?php

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * Issue #2176 — Sanctum's token model with lineage columns.
 *
 * Registered with `Sanctum::usePersonalAccessTokenModel()` in
 * `AppServiceProvider`, so `User::tokens()` and `PersonalAccessToken::findToken()`
 * resolve this class everywhere (the guard, login, refresh, logout, prune).
 *
 * `family_id` is the id of the first token in the login chain. It cannot be
 * passed to `createToken()` (Sanctum's `$fillable` does not include it and
 * `HasApiTokens::createToken()` takes no extra arguments), and it cannot be a
 * database default because it equals the row's own id, which is only known
 * after the INSERT. The `created` hook fills it in right after the row gets
 * its key; rotation then overwrites it with the parent chain's id.
 */
class PersonalAccessToken extends SanctumPersonalAccessToken
{
    /**
     * Keep Sanctum's casts and add the lineage columns.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'abilities' => 'json',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
        'family_id' => 'integer',
        'rotated_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::created(function (self $token): void {
            if ($token->getAttribute('family_id') === null) {
                // First token of a chain is its own family. `saveQuietly()`
                // keeps this from re-entering the model event cycle.
                $token->forceFill(['family_id' => $token->getKey()])->saveQuietly();
            }
        });
    }

    /**
     * Whether the guard should treat this row as live.
     */
    public function isActive(): bool
    {
        return $this->getAttribute('revoked_at') === null;
    }
}
