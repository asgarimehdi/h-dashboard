<?php

// Routing (OSRM) connection — each env key is read once here so the exposed
// routing_server_* values and the composed routing_url cannot drift apart.
$routingScheme = env('ROUTING_SERVER_SCHEME', 'http');
$routingHost = env('ROUTING_SERVER_IP', '127.0.0.1');
$routingPort = env('ROUTING_SERVER_PORT', 5000);

// Gateway prefix in front of OSRM (e.g. /routing). Normalised to one leading
// slash and no trailing slash; empty restores a root-level OSRM URL.
$routingPath = trim(trim((string) env('ROUTING_SERVER_PATH', '/routing')), '/');
$routingPath = $routingPath === '' ? '' : '/'.$routingPath;

return [
    // ── Tile / basemap server (سرور تایل / نقشه) ──
    // Full tile URL template (the on-prem server uses /tile/{z}/{x}/{y}.png, OSM uses
    // https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png). Keep the {z}/{x}/{y} tokens.
    'tile_url_template' => env(
        'TILE_URL_TEMPLATE',
        'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png'
    ),

    // ── Routing server (OSRM) (سرور مسیریابی) ──
    'routing_server_ip' => $routingHost,
    'routing_server_port' => $routingPort,
    'routing_server_scheme' => $routingScheme,
    'routing_url' => $routingScheme.'://'.$routingHost.':'.$routingPort.$routingPath,

    // ── Geocoding server (Nominatim) (سرور آدرس‌یابی) ──
    'geocoding_server_ip' => env('GEOCODING_SERVER_IP', '127.0.0.1'),
    'geocoding_server_port' => env('GEOCODING_SERVER_PORT', 8088),
    'geocoding_server_scheme' => env('GEOCODING_SERVER_SCHEME', 'http'),
    'geocoding_url' => rtrim(
        env('GEOCODING_SERVER_SCHEME', 'http').'://'.env('GEOCODING_SERVER_IP', '127.0.0.1')
        .':'.env('GEOCODING_SERVER_PORT', 8088),
        '/'
    ),
];
