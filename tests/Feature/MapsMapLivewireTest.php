<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Livewire\Features\SupportLifecycleHooks\DirectlyCallingLifecycleHooksNotAllowedException;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

class MapsMapLivewireTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    // ==================== Standalone render ====================

    public function test_standalone_renders(): void
    {
        Livewire::test('maps.map')
            ->assertStatus(200)
            ->assertSee('wire:ignore')
            ->assertSeeHtml('id="map"')
            ->assertSee('h-[80lvh]');
    }

    // ==================== Mount defaults ====================

    public function test_mount_defaults(): void
    {
        // No local fallback: the default is the Gateway-derived tile URL (#2194).
        Livewire::test('maps.map')
            ->assertStatus(200)
            ->assertSet('map_tile_template', 'http://127.0.0.1:8080/tiles/{z}/{x}/{y}.png')
            ->assertSet('setview', '[36.558188, 48.716125]')
            ->assertSet('zoom', '8');
    }

    // ==================== Config override ====================

    public function test_config_override(): void
    {
        Config::set('map.tile_url_template', 'https://custom-tiles.example.com/{z}/{x}/{y}.png');

        Livewire::test('maps.map')
            ->assertSet('map_tile_template', 'https://custom-tiles.example.com/{z}/{x}/{y}.png');
    }

    /**
     * #2048 behavioural ratchet. maps.map is presentation-only (it publishes
     * the Gateway tile URL and creates no rows/events), so the outcome it owns
     * is `mount()`: the component must not expose that lifecycle hook as a
     * remote action. Mirrors the guard on maps.route / maps.route2 (#2194).
     */
    public function test_mount_cannot_be_called_as_a_client_action(): void
    {
        $page = Livewire::test('maps.map')
            ->assertSet('map_tile_template', 'http://127.0.0.1:8080/tiles/{z}/{x}/{y}.png');

        $this->expectException(DirectlyCallingLifecycleHooksNotAllowedException::class);

        $page->call('mount');
    }

    // ==================== Parent embedding ====================

    public function test_parent_embedding(): void
    {
        // maps.map is embedded via <livewire:maps.map/> in multiple parents
        // (maps.point, maps.county, maps.route, maps.route2,
        //  reports.map-no-boundary, maps.unit).
        // Verify the component renders consistently with its map container
        // regardless of parent context, and keeps the shared Gateway URL.
        Livewire::test('maps.map')
            ->assertStatus(200)
            ->assertSet('map_tile_template', 'http://127.0.0.1:8080/tiles/{z}/{x}/{y}.png')
            ->assertSeeHtml('id="map"');
    }

    // ==================== Assets present ====================

    public function test_assets_present(): void
    {
        $component = Livewire::test('maps.map')
            ->assertStatus(200);

        // The component owns the Leaflet lifecycle through Alpine (#028), so the
        // @script block that used to hold initMap/waitForEl is gone. What the
        // view must now carry is the x-data lifecycle plus the resize handling
        // that keeps the map out of the half-width state (the E2E spec
        // `map is not half-width` asserts clientWidth > 400).
        $html = $component->html();

        $this->assertStringContainsString('x-data', $html, 'x-data lifecycle missing');
        $this->assertStringContainsString('x-ref="map"', $html, 'map container ref missing');

        // The instance must be owned by the store, never by a window global:
        // a stale window.map survived SPA navigation and broke every host page.
        $this->assertStringNotContainsString('window.map = map', $html, 'window.map assignment must be gone');

        // Issue #1352: the store wiring, the resize handling and the style
        // asset block moved out of the template into resources/js/map-host.js
        // (Alpine.data('mapHost')) and the view's @assets block. The pins
        // follow the code; the contract (store-owned instance, resize kept,
        // dark-mode style asset present) is unchanged.
        $host = (string) file_get_contents(resource_path('js/map-host.js'));
        $this->assertStringContainsString('$store.map', $host, 'map store wiring missing');
        $this->assertStringContainsString('invalidateSize', $host, 'invalidateSize missing');
        $this->assertStringContainsString('resize', $host, 'resize listener missing');

        $view = (string) file_get_contents(resource_path('views/livewire/maps/map.blade.php'));
        $this->assertStringContainsString('@assets', $view, 'style asset block missing');
        $this->assertStringContainsString('#map', $view, 'map container style missing');

        // #2393: Leaflet theming (dark tile inversion + token-based controls)
        // moved out of the component's scoped style block into the global
        // stylesheet: Livewire v4 wraps component styles in
        // `[wire\:name="maps.map"]`, which made `.dark .leaflet-layer` dead.
        $appCss = (string) file_get_contents(resource_path('css/app.css'));
        $this->assertStringContainsString(
            '.leaflet-container.leaflet-container .leaflet-layer',
            $appCss,
            'dark-mode tile filter missing from app.css'
        );
        $this->assertStringContainsString(
            'background-color: var(--color-base-100);',
            $appCss,
            'token-based Leaflet control theming missing from app.css'
        );
    }

    // ==================== SPA re-render safe ====================

    public function test_spa_rerender_safe(): void
    {
        // First render — confirms component initialises without error.
        Livewire::test('maps.map')
            ->assertStatus(200);

        // Second render — SPA navigation re-mounts the same component;
        // the JS initMap guard (checking _leaflet_id) prevents double-init.
        Livewire::test('maps.map')
            ->assertStatus(200)
            ->assertSeeHtml('id="map"')
            ->assertSee('wire:ignore');
    }
}
