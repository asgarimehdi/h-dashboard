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
     * Revoke every still-active token of the replayed token's family.
     *
     * The conditional UPDATE is the idempotency boundary: concurrent replays
     * serialise on the family rows, exactly one of them changes a row, and
     * only that one logs. The caller's response is unaffected — the guard
     * rejects the token and Laravel renders the ordinary generic 401.
     */
    private static function revokeFamilyOf(PersonalAccessToken $token): void
    {
        $family = (string) $token->family_id;

        if ($family === '') {
            return;
        }

        $revoked = DB::table('personal_access_tokens')
            ->where('family_id', $family)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => now(),
                'updated_at' => now(),
            ]);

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
