<?php

namespace App\Support;

/**
 * Builds every map-service URL from the shared MAP_SERVER_* gateway (#2194).
 *
 * `config/map.php` is the only caller. It publishes the composed
 * `tile_url_template`, `routing_url` and `geocoding_url`, so no controller,
 * Blade view or JavaScript file has to assemble a scheme, host, port or path
 * on its own. Callers may still append a fixed operation suffix (`/route/v1`,
 * `/search`) to the published base.
 */
final class MapGateway
{
    /**
     * Compose a service URL from the shared gateway plus that service's port
     * and path prefix. One leading slash, no duplicate or trailing slashes; a
     * query string on the path is preserved verbatim.
     */
    public static function serviceUrl(string $scheme, string $host, int|string $port, string $path): string
    {
        return $scheme.'://'.$host.':'.$port.self::normalizePath($path);
    }

    /**
     * The tile URL: a non-empty TILE_URL_TEMPLATE override wins, otherwise the
     * gateway path prefix is combined with the fixed tile coordinate pattern.
     *
     * An empty override must fall back to the gateway: env() returns '' for an
     * empty value instead of the default, so the caller checks !== '' and this
     * method treats only a non-empty string as an override.
     */
    public static function tileUrl(
        string $scheme,
        string $host,
        int|string $port,
        string $path,
        string $override,
    ): string {
        if ($override !== '') {
            return $override;
        }

        $prefix = self::serviceUrl($scheme, $host, $port, $path);
        $query = '';

        if (($position = strpos($prefix, '?')) !== false) {
            $query = substr($prefix, $position);
            $prefix = substr($prefix, 0, $position);
        }

        return $prefix.'/{z}/{x}/{y}.png'.$query;
    }

    /**
     * Normalise a path prefix: one leading slash, no duplicate slashes, no
     * trailing slash. An empty path stays empty (the service sits at the
     * gateway root). A query string is kept as-is.
     */
    public static function normalizePath(string $path): string
    {
        $path = trim($path);

        if ($path === '') {
            return '';
        }

        [$pathname, $query] = array_pad(explode('?', $path, 2), 2, null);

        $pathname = '/'.trim((string) preg_replace('#/+#', '/', '/'.$pathname), '/');

        if ($pathname === '/') {
            return $query === null ? '' : '?'.$query;
        }

        return $query === null ? $pathname : $pathname.'?'.$query;
    }
}
