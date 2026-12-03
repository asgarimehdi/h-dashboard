<?php

namespace App\Support;

use App\Models\User;
use App\Services\CacheInvalidationServiceInterface;

/**
 * #2074 — a cheap, non-PII fingerprint of the scope a rendered page belongs
 * to. The page embeds it in `<meta name="scope-fingerprint">`; the client
 * guard re-reads it from `/scope/fingerprint` before trusting a restored
 * document and reloads when the two differ.
 *
 * The `unit_hierarchy` version is the revocation signal: every
 * `AccessService::clearCache()` / `clearAllCaches()` bumps it (user-unit
 * sync, unit tree edits, person moves), so an admin revoking a unit makes
 * every open page's fingerprint stale. It over-invalidates when an unrelated
 * unit changes — that costs one reload, never stale PII.
 *
 * Neither the version nor the session unit is PII; the user id is hashed in
 * so a fingerprint cannot be replayed across accounts.
 */
final class ScopeFingerprint
{
    public static function for(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        $version = app(CacheInvalidationServiceInterface::class)->getVersion('unit_hierarchy');
        $unitId = (string) session('current_unit_id', 'none');

        return hash('sha256', $user->getKey().'|'.$unitId.'|'.$version);
    }
}
