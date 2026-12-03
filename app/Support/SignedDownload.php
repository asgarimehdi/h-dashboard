<?php

namespace App\Support;

use Illuminate\Support\Facades\URL;

/**
 * Relative, time-limited signed URLs for the GET download routes (#2076, #2049).
 *
 * Livewire cannot return a file download (#1375), so the export buttons are
 * plain GET links — and a GET is CSRF-exempt by design. `signed:relative` on
 * the route plus this helper makes the browser's URL the authorisation: an
 * unsigned request is rejected (403) even for an authenticated user with the
 * right role.
 *
 * The signature is **relative** (`absolute: false`, matching `signed:relative`)
 * so a host/proxy mismatch cannot 403 a legitimate user (#855), and it covers
 * the query string, including the Persian search terms the persons export
 * carries, without depending on `APP_URL` / `trustHosts`.
 *
 * A link stays valid for {@see self::TTL_MINUTES}. Pages re-render and mint a
 * fresh link on every visit/filter change, so only a completely idle tab can
 * reach the expiry — and it then gets a 403, never a stale download.
 *
 * The signature is not bound to a user: any other caller who already passes
 * the route's auth/role gates can use the link until it expires. Those gates
 * stay in place; the signature only proves the URL was minted by the app.
 */
final class SignedDownload
{
    /** Minutes a minted download link stays valid (owner decision, #2076). */
    public const TTL_MINUTES = 60;

    /**
     * Mint a relative signed URL for a named download route.
     *
     * @param  array<string, mixed>  $params
     */
    public static function url(string $name, array $params = []): string
    {
        return URL::temporarySignedRoute(
            $name,
            now()->addMinutes(self::TTL_MINUTES),
            $params,
            absolute: false,
        );
    }
}
