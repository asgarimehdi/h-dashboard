<?php

use App\Support\CspPolicy;
use Tests\TestCase;

uses(TestCase::class);

describe('CspPolicy', function () {
    it('embeds the nonce in script-src and style-src', function () {
        $csp = CspPolicy::for('NONCE123');
        expect($csp)->toContain("script-src 'self' 'nonce-NONCE123'");
        expect($csp)->toContain("style-src 'self' 'nonce-NONCE123'");
        // #1352 PR 1: style-src-attr is gone with the migrated `style=` sites.
        expect($csp)->not->toContain('style-src-attr');
        // #1352 PR 2: unsafe-eval is gone with the CSP-safe Livewire build.
        expect($csp)->not->toContain("'unsafe-eval'");
    });

    it('connect-src carries routing and geocoding origins from config', function () {
        config(['map.routing_url' => 'http://127.0.0.1:8080']);
        config(['map.geocoding_url' => 'http://127.0.0.1:8080/nominatim']);
        $csp = CspPolicy::for('N');
        expect($csp)->toContain('connect-src \'self\' http://127.0.0.1:8080');
    });

    it('drops the gateway path from connect-src, keeping only the origin (#2190)', function () {
        config(['map.routing_url' => 'http://10.0.0.5:8080/routing']);
        config(['map.geocoding_url' => 'http://10.0.0.5:8080/nominatim']);
        $csp = CspPolicy::for('N');
        expect($csp)->toContain('connect-src \'self\' http://10.0.0.5:8080');
        expect($csp)->not->toContain('/routing');
        expect($csp)->not->toContain('/nominatim');
    });

    it('allows the configured tile origin in img-src (#2194)', function () {
        // The default tile source is the internal HTTP Gateway, so the origin
        // must be present or the enforcing gate blocks every tile.
        config(['map.tile_url_template' => 'http://10.0.0.5:8080/tiles/{z}/{x}/{y}.png']);
        $csp = CspPolicy::for('N');
        expect($csp)->toContain("img-src 'self' data: blob: http://10.0.0.5:8080 https:");
        expect($csp)->not->toContain('{z}');
        expect($csp)->not->toContain('/tiles');
    });

    it('keeps https: in img-src when the tile template is empty', function () {
        config(['map.tile_url_template' => '']);
        $csp = CspPolicy::for('N');
        expect($csp)->toContain("img-src 'self' data: blob: https:");
    });

    it('no longer allows data: fonts after the FullCalendar v7 migration (#2081)', function () {
        // v7 ships CSS as a file and the classic theme carries no data: font,
        // so the phase-1 `font-src 'self' data:` exception is gone.
        $csp = CspPolicy::for('N');
        expect($csp)->toContain("font-src 'self'");
        expect($csp)->not->toContain("font-src 'self' data:");
    });

    it('omits empty/invalid origins', function () {
        config(['map.routing_url' => '']);
        config(['map.geocoding_url' => 'not a url']);
        $csp = CspPolicy::for('N');
        expect($csp)->toContain("connect-src 'self'");
        expect($csp)->not->toContain('not a url');
    });
});
