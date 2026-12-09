<?php

namespace App\Support;

use App\Models\PersonalAccessToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Issue #2176 — refresh-token reuse detection.
 *
 * Registered centrally via `Sanctum::authenticateAccessTokensUsing()` in
 * `AppServiceProvider`, so every guard resolution (not just the refresh
 * route) sees a rotated tombstone before the route closure can run.
 *
 * Semantics:
 * - A live row (`revoked_at` NULL) is left to Sanctum's own expiry/provider
 *   checks.
 * - A revoked row with no `rotated_at` is a legitimate close (historically a
 *   hard delete; now possibly a revocation) — reject it, never touch the
 *   family.
 * - A revoked row WITH `rotated_at` is a replay of a rotated token. Inside
 *   the 60-second grace window on the refresh endpoint it is allowed through
 *   so the route can idempotently return the same replacement token (a lost
 *   response must stay retryable). Outside the window it is reuse: revoke
 *   every still-active token in the family and reject with Sanctum's generic
 *   401. The caller never learns which case it hit.
 *
 * Only token id, owner id, family id and a timestamp are logged — never the
 * raw bearer value or its hash.
 */
final class TokenReuseDetector
{
    /**
     * How long a rotated token can be replayed on the refresh endpoint and
     * still receive the same replacement token. Matches the owner decision on
     * #2176 (60 seconds), not the 60-minute refresh window.
     */
    public const GRACE_SECONDS = 60;

    /**
     * Cache key for the replacement payload handed to a grace replay. Kept
     * slightly longer than the grace window; the window check itself is
     * driven by `rotated_at`, not by the cache TTL.
     */
    public static function rotationCacheKey(int|string $tokenId): string
    {
        return 'api.token.rotation:'.$tokenId;
    }

    /**
     * Sanctum token authentication callback.
     */
    public static function handle(mixed $accessToken, bool $isValid): bool
    {
        if (! $accessToken instanceof PersonalAccessToken) {
            return $isValid;
        }

        if ($accessToken->revoked_at === null) {
            return $isValid;
        }

        // A revoked row without a rotation marker is an ordinary close
        // (logout, password change, prune). It must not revoke the family.
        if ($accessToken->rotated_at === null) {
            return false;
        }

        if ($isValid && self::isGraceReplay($accessToken)) {
            // Let the refresh closure decide: it either returns the cached
            // replacement token (idempotent retry) or a generic 401 when the
            // cache is gone. No family revoke here — a concurrent second
            // refresh of the same token is not theft.
            return true;
        }

        self::revokeFamily($accessToken);

        return false;
    }

    private static function isGraceReplay(PersonalAccessToken $token): bool
    {
        if (! request()->is('api/token/refresh')) {
            return false;
        }

        return $token->rotated_at->gt(now()->subSeconds(self::GRACE_SECONDS));
    }

    /**
     * Revoke every still-active token in the family. Idempotent: the
     * conditional UPDATE only touches rows that are not revoked yet, so
     * concurrent replays cannot double-apply or race unsafely.
     */
    private static function revokeFamily(PersonalAccessToken $token): void
    {
        $familyId = (int) ($token->family_id ?? $token->getKey());

        DB::table('personal_access_tokens')
            ->where('family_id', $familyId)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => now(),
                'updated_at' => now(),
            ]);

        // One structured warning per family per short interval, even when
        // several replays arrive together. The throttle key is not security
        // state — the UPDATE above is the actual idempotent revoke. A cache
        // outage must not turn the 401 into a 500.
        try {
            $shouldLog = Cache::add('api.token.reuse:'.$familyId, true, now()->addMinutes(5));
        } catch (\Throwable) {
            $shouldLog = true;
        }

        if ($shouldLog) {
            Log::warning('api.token.reuse_detected', [
                'token_id' => (int) $token->getKey(),
                'user_id' => (int) $token->tokenable_id,
                'family_id' => $familyId,
                'detected_at' => now()->toIso8601String(),
            ]);
        }
    }
}
