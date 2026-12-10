<?php

namespace App\Support;

/**
 * Single source of truth for the Content-Security-Policy value (#1281).
 *
 * Phase 1 (enforcing behind `config('csp.enforcing')`):
 *   - `'unsafe-inline'` is gone from `script-src` and `style-src` (nonce carries
 *     them).
 * Phase 2 (#1352): `style-src-attr 'unsafe-inline'` is gone (PR 1 — the 37
 *   inline `style=` attributes were migrated) and `'unsafe-eval'` is gone
 *   (PR 2 — Livewire serves its CSP-safe build via `config('livewire.csp_safe')`,
 *   proven by Gate 1). The one remaining `:style` binding is a CSSOM
 *   assignment, not a style attribute.
 *   - `font-src 'self'` — the `data:` exception was removed in #2081: v7's
 *     FullCalendar ships its CSS as a file and the classic theme has no
 *     `data:` font, so nothing loads one any more. The e2e security walk
 *     (tests/e2e/security/csp.spec.ts) is the zero-violation gate.
 *
 * One nonce per request; connect-src origins come from config('map.*_url'),
 * and img-src carries the configured tile origin (#2194: the default tile
 * source is the internal Gateway, which is usually plain HTTP).
 */
class CspPolicy
{
    public static function for(string $nonce): string
    {
        $connectOrigins = array_values(array_filter(array_unique([
            self::origin(config('map.routing_url')),
            self::origin(config('map.geocoding_url')),
        ])));

        $imgOrigins = array_values(array_filter(array_unique([
            self::origin(config('map.tile_url_template')),
            'https:',
        ])));

        $parts = [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            "style-src 'self' 'nonce-{$nonce}' 'sha256-BBzkWIzm0YA2BW8GhdAiRj7WWVwUUNJkZzZ5sQBqj54=' 'sha256-C9H3lAsLru1Z0l4uwPBsvav9owaH3ui/wZpBqFhVa6o='",
            // shortcut: Leaflet Draw injects a <style> element at runtime; its
            // hash is pinned here for phase 1. Recompute on Leaflet Draw upgrade.
            // #2194: the tile origin is derived from config so an HTTP Gateway
            // tile source is not blocked when CSP is enforced.
            "img-src 'self' data: blob: ".implode(' ', $imgOrigins),
            'connect-src '.implode(' ', array_merge(["'self'"], $connectOrigins)),
            "font-src 'self'",
            "frame-ancestors 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "object-src 'none'",
            'report-to csp-endpoint',
        ];

        return implode('; ', $parts);
    }

    /**
     * Turn a URL (config('map.routing_url')) into its scheme+host+port origin,
     * or null when the value is empty/invalid.
     */
    private static function origin(mixed $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }

        $parsed = parse_url($url);
        if ($parsed === false || ! isset($parsed['scheme'], $parsed['host'])) {
            return null;
        }

        $origin = $parsed['scheme'].'://'.$parsed['host'];
        if (isset($parsed['port'])) {
            $origin .= ':'.$parsed['port'];
        }

        return $origin;
    }
}
