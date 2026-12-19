<?php

namespace App\Support;

use App\Models\PersonalAccessToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;

/**
 * #2176 — central Sanctum token-lineage hooks.
 *
 * Sanctum's guard resolves a bearer token with `findToken()` BEFORE it asks
 * the authentication callback, so a rotated row that we kept (soft-revoked)
 * still reaches us. The callback is the one central place that can reject
 * such a row and turn a replay into a family-wide revocation.
 *
 * Verified against the installed laravel/sanctum v4.5.0:
 *  - `Sanctum::usePersonalAccessTokenModel()` swaps the model the guard,
 *    `findToken()`, the prune command and `tokens()` all use.
 *  - `Sanctum::authenticateAccessTokensUsing(callable)` receives
 *    `($accessToken, bool $isValid)` AFTER expiry/provider validation and its
 *    return value is cast to bool. It runs even when `$isValid` is false, so
 *    an expired row can be rejected without being mistaken for reuse.
 */
final class ApiTokenFamilies
{
    public const REUSE_EVENT = 'api.token.reuse_detected';

    public static function register(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        Sanctum::authenticateAccessTokensUsing(function ($accessToken, bool $isValid): bool {
            if (! $accessToken instanceof PersonalAccessToken) {
                return $isValid;
            }

            // A rotated or revoked row never authenticates. Reuse — and
            // therefore the family-wide revocation — only applies to a
            // rotated token that Sanctum still considers valid. Sanctum runs
            // this callback after expiry/provider validation, so an expired
            // rotated row arrives with `$isValid === false`: it is plain
            // expiration, must answer the same 401, and must NOT revoke the
            // live replacement in its family (#2176). A plain expired,
            // unknown, logged-out or otherwise revoked token is not reuse.
            if ($accessToken->wasRotated() || $accessToken->isRevoked()) {
                if ($isValid && $accessToken->wasRotated()) {
                    self::revokeFamilyOf($accessToken);
                }

                return false;
            }

            return $isValid;
        });
    }

    /**
     * Revoke every still-active token in the token's current session family.
     *
     * Shared by refresh-token reuse detection (#2176) and API logout (#2398).
     * Serialised on the holder's `users` row — the same lock, taken in the same
     * `users → tokens` order, that login, refresh and the password change take
     * (#2257). Without it a whole-family revocation raced a rotation: in READ
     * COMMITTED the family `UPDATE` waited on the row the refresh had locked,
     * re-checked it as already revoked after that commit, and never saw the
     * successor the refresh inserted after the statement's snapshot — so the
     * replacement stayed live for the rest of its lifetime. Taking the lock
     * first means either the rotation committed before this transaction
     * started scanning (so its successor is included) or it reaches its own
     * re-check after this commit and answers the ordinary 401.
     *
     * The conditional UPDATE is still the idempotency boundary: concurrent
     * revocations serialise on the holder row and only rows still active are
     * changed, so callers can use the returned count to decide whether to log.
     * A legacy row with no family only revokes itself. A hard-deleted holder
     * has no row to lock — the lock is then a no-op and the family UPDATE still
     * runs. Exceptions are deliberately not caught or retried here: failing
     * loudly beats answering a 401 while the family may still be live.
     *
     * @return int The number of rows actually soft-revoked.
     */
    public static function revokeSession(PersonalAccessToken $token): int
    {
        return DB::transaction(function () use ($token): int {
            // The query builder has no soft-delete scope, so this locks a
            // soft-deleted holder exactly like login's `withTrashed()` lock: its
            // paths must contend with this one too.
            DB::table('users')
                ->where('id', (int) $token->tokenable_id)
                ->lockForUpdate()
                ->value('id');

            $family = (string) $token->family_id;

            if ($family === '') {
                return DB::table('personal_access_tokens')
                    ->where('id', (int) $token->getKey())
                    ->whereNull('revoked_at')
                    ->update([
                        'revoked_at' => now(),
                        'updated_at' => now(),
                    ]);
            }

            return DB::table('personal_access_tokens')
                ->where('family_id', $family)
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => now(),
                    'updated_at' => now(),
                ]);
        });
    }

    /**
     * Revoke the replayed token's whole family and audit only a real change.
     *
     * The caller's response is unaffected — the guard rejects the token and
     * Laravel renders the ordinary generic 401.
     */
    private static function revokeFamilyOf(PersonalAccessToken $token): void
    {
        $family = (string) $token->family_id;

        if ($family === '') {
            return;
        }

        $revoked = self::revokeSession($token);

        if ($revoked === 0) {
            return;
        }

        // Structured, family-scoped only. Never log the bearer token, its
        // hash, the Authorization header or any secret.
        Log::warning(self::REUSE_EVENT, [
            'token_id' => (int) $token->getKey(),
            'user_id' => (int) $token->tokenable_id,
            'family_id' => $family,
            'timestamp' => now()->toIso8601String(),
        ]);
    }
}
