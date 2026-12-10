<?php

use App\Support\MapGateway;

// #2194: every map service shares one gateway host and scheme. Each service
// adds its own port and path prefix, and the composed URLs below are the only
// values consumers read — nobody assembles a scheme/IP/port/path separately.
$gatewayScheme = trim((string) env('MAP_SERVER_SCHEME', 'http')) ?: 'http';
$gatewayHost = trim((string) env('MAP_SERVER_IP', '127.0.0.1')) ?: '127.0.0.1';

$tilesPort = trim((string) env('MAP_TILES_PORT', 8080)) ?: '8080';
$tilesPath = (string) env('MAP_TILES_PATH', '/tiles');
$routingPort = trim((string) env('MAP_ROUTING_PORT', 8080)) ?: '8080';
$routingPath = (string) env('MAP_ROUTING_PATH', '/routing');
$geocodingPort = trim((string) env('MAP_GEOCODING_PORT', 8080)) ?: '8080';
$geocodingPath = (string) env('MAP_GEOCODING_PATH', '/nominatim');

// Optional compatibility override for a custom/legacy tile source (for
// example public OSM or a same-origin proxy). Only a NON-EMPTY value wins:
// env() returns '' for an empty value instead of the default, so an explicit
// empty TILE_URL_TEMPLATE must still use the shared gateway.
$tileUrlOverride = (string) env('TILE_URL_TEMPLATE', '');

return [
    // ── Tiles (کاشی‌های نقشه) ──
    // Gateway URL with the fixed {z}/{x}/{y}.png pattern, unless overridden.
    'tile_url_template' => MapGateway::tileUrl(
        $gatewayScheme,
        $gatewayHost,
        $tilesPort,
        $tilesPath,
        $tileUrlOverride,
    ),

    // ── Routing (OSRM) (سرور مسیریابی) ──
    // Gateway base; the client appends the library's fixed /route/v1 suffix.
    'routing_url' => MapGateway::serviceUrl(
        $gatewayScheme,
        $gatewayHost,
        $routingPort,
        $routingPath,
    ),

    // ── Geocoding (Nominatim) (سرور آدرس‌یابی) ──
    // Gateway base INCLUDING /nominatim; the client appends /search, yielding
    // /nominatim/search rather than the gateway root.
    'geocoding_url' => MapGateway::serviceUrl(
        $gatewayScheme,
        $gatewayHost,
        $geocodingPort,
        $geocodingPath,
    ),
];
