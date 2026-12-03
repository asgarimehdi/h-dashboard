<?php

namespace Tests\Support\Concerns;

use Illuminate\Support\Facades\URL;

/**
 * Helpers for the signed GET download routes (#2076).
 *
 * `signedDownloadUrl()` mints a relative, 60-minute signature independently of
 * `App\Support\SignedDownload` so a regression in the production helper cannot
 * make the route tests pass. `renderedSignedUrl()` extracts the link a page
 * actually rendered (decoding Blade's `&amp;`) so a test can follow it.
 */
trait InteractsWithSignedDownloads
{
    /**
     * @param  array<string, mixed>  $params
     */
    protected function signedDownloadUrl(string $name, array $params = []): string
    {
        return URL::temporarySignedRoute(
            $name,
            now()->addMinutes(60),
            $params,
            absolute: false,
        );
    }

    /**
     * The href targeting $path in rendered HTML, with entities decoded.
     */
    protected function renderedSignedUrl(string $html, string $path): string
    {
        $pattern = '/href="([^"]*'.preg_quote($path, '/').'[^"]*)"/';

        $this->assertSame(
            1,
            preg_match($pattern, $html, $matches),
            "No <a href> targeting [{$path}] in the rendered page."
        );

        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
    }
}
