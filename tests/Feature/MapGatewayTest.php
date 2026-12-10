<?php

namespace Tests\Feature;

use App\Support\MapGateway;
use Tests\TestCase;

/**
 * Issue #2194 — every map-service URL is composed from one shared Gateway.
 *
 * The builder must normalise path joins (one leading slash, no duplicate or
 * trailing slashes), preserve query strings, keep both HTTP and HTTPS working,
 * and treat only a non-empty TILE_URL_TEMPLATE as an override.
 */
final class MapGatewayTest extends TestCase
{
    public function test_service_url_composes_gateway_host_port_and_path(): void
    {
        $this->assertSame(
            'http://127.0.0.1:8080/routing',
            MapGateway::serviceUrl('http', '127.0.0.1', 8080, '/routing'),
        );
    }

    public function test_switching_the_shared_scheme_to_https_changes_every_service(): void
    {
        $this->assertSame(
            'https://maps.example.com:8443/tiles',
            MapGateway::serviceUrl('https', 'maps.example.com', 8443, '/tiles'),
        );
        $this->assertSame(
            'https://maps.example.com:8443/routing',
            MapGateway::serviceUrl('https', 'maps.example.com', 8443, '/routing'),
        );
        $this->assertSame(
            'https://maps.example.com:8443/nominatim',
            MapGateway::serviceUrl('https', 'maps.example.com', 8443, '/nominatim'),
        );
    }

    public function test_an_empty_path_leaves_the_service_at_the_gateway_root(): void
    {
        $this->assertSame(
            'http://127.0.0.1:8080',
            MapGateway::serviceUrl('http', '127.0.0.1', 8080, ''),
        );
        $this->assertSame(
            'http://127.0.0.1:8080',
            MapGateway::serviceUrl('http', '127.0.0.1', 8080, '/'),
        );
    }

    public function test_duplicate_and_trailing_slashes_are_normalised(): void
    {
        $this->assertSame(
            'http://127.0.0.1:8080/routing/route',
            MapGateway::serviceUrl('http', '127.0.0.1', 8080, '//routing//route/'),
        );
        $this->assertSame('/nominatim', MapGateway::normalizePath('///nominatim///'));
        $this->assertSame('', MapGateway::normalizePath('///'));
    }

    public function test_a_query_string_on_the_path_is_preserved(): void
    {
        $this->assertSame(
            'http://127.0.0.1:8080/routing?overview=false&alternatives=true',
            MapGateway::serviceUrl('http', '127.0.0.1', 8080, '/routing?overview=false&alternatives=true'),
        );
    }

    public function test_tile_url_combines_the_gateway_path_with_the_fixed_pattern(): void
    {
        $this->assertSame(
            'http://127.0.0.1:8080/tiles/{z}/{x}/{y}.png',
            MapGateway::tileUrl('http', '127.0.0.1', 8080, '/tiles', ''),
        );
    }

    public function test_tile_url_appends_the_pattern_even_with_an_empty_tiles_path(): void
    {
        $this->assertSame(
            'http://127.0.0.1:8080/{z}/{x}/{y}.png',
            MapGateway::tileUrl('http', '127.0.0.1', 8080, '', ''),
        );
    }

    public function test_a_non_empty_tile_override_wins_verbatim(): void
    {
        $override = 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png';

        $this->assertSame(
            $override,
            MapGateway::tileUrl('http', '127.0.0.1', 8080, '/tiles', $override),
        );
    }

    public function test_config_publishes_the_shared_gateway_urls(): void
    {
        // .env.testing pins the shared gateway contract (#2195/#2196) and leaves
        // TILE_URL_TEMPLATE empty, so an empty override must fall through to the
        // Gateway-derived tile URL rather than to a public provider.
        $this->assertSame('http://127.0.0.1:8080/tiles/{z}/{x}/{y}.png', config('map.tile_url_template'));
        $this->assertSame('http://127.0.0.1:8080/routing', config('map.routing_url'));
        $this->assertSame('http://127.0.0.1:8080/nominatim', config('map.geocoding_url'));
    }

    public function test_geocoding_search_lands_under_the_nominatim_prefix(): void
    {
        // The client appends the fixed /search suffix (Q6); the published base
        // must carry /nominatim so the request is /nominatim/search.
        $this->assertSame(
            'http://127.0.0.1:8080/nominatim/search',
            config('map.geocoding_url').'/search',
        );
    }
}
