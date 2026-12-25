<?php

namespace Tests\Feature;

use App\Models\Unit;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Morilog\Jalali\Jalalian;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(Unit::class);

class MapDashboardLivewireTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    // ==================== Auth / permission ====================

    public function test_guest_302(): void
    {
        $this->get('/map')->assertRedirect('/login');
    }

    public function test_unauthorized_403(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_users']);
        $this->actingAs($user);

        $this->get('/map')->assertStatus(403);
    }

    // ==================== Render ====================

    public function test_renders_map(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        Livewire::test('map.map-dashboard')
            ->assertOk()
            ->assertSee('map-container')
            ->assertSee('بیماری‌ها');
    }

    /**
     * #2452: /map uses the shared page header (title, separator, progress,
     * help action) and the regular global theme selector instead of a
     * map-local replacement or a duplicate toolbar action.
     */
    public function test_renders_shared_header_with_the_global_theme_selector(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        $html = Livewire::test('map.map-dashboard')
            ->assertOk()
            ->assertSee('نقشه بیماری‌ها')
            ->assertSee('aria-label="نمایش راهنمای maps"', false)
            ->assertSee('class="theme-controller opacity-0"', false)
            ->html();

        $this->assertSame(1, substr_count($html, 'class="theme-controller opacity-0"'));
        $this->assertSame(1, substr_count($html, 'aria-label="نمایش راهنمای maps"'));
        $this->assertSame(0, substr_count($html, 'map-theme-mode'));

        $headerHelp = strpos($html, 'aria-label="نمایش راهنمای maps"');
        $mapContainer = strpos($html, 'id="map-container"');
        $this->assertNotFalse($headerHelp);
        $this->assertNotFalse($mapContainer);
        $this->assertLessThan($mapContainer, $headerHelp, 'the shared header actions must render above the map');
    }

    /**
     * #2450: the disease map follows the global app theme; no map-local
     * Auto/Light/Dark selector or independent mode state is rendered.
     */
    public function test_map_has_no_local_theme_selector(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        $html = Livewire::test('map.map-dashboard')
            ->assertOk()
            ->assertSee('disease-markers-toggle', false)
            ->html();

        $this->assertStringContainsString('id="map-container"', $html);
        $this->assertStringNotContainsString('map-theme-auto', $html);
        $this->assertStringNotContainsString('map-theme-light', $html);
        $this->assertStringNotContainsString('map-theme-dark', $html);
        $this->assertStringNotContainsString('data-map-theme-mode', $html);
        $this->assertStringNotContainsString('setMapThemeMode', $html);
        $this->assertStringNotContainsString('mapThemeMode', $html);
    }

    // ==================== Marker scoping ====================

    public function test_markers_scoped(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);

        // Create an accessible unit (child of user's unit)
        $accessible = Unit::create(['name' => 'واحد قابل دسترس', 'lat' => 36.70, 'lng' => 48.50, 'parent_id' => $user->units()->first()->id]);

        // Create an inaccessible unit (root, not in user's tree)
        Unit::create(['name' => 'واحد غیرقابل دسترس', 'lat' => 37.00, 'lng' => 49.00]);

        $this->actingAs($user);

        $component = Livewire::test('map.map-dashboard')
            ->assertOk();

        // The component should render without errors
        $component->assertSee('map-container');
    }

    // ==================== Marker detail ====================

    public function test_marker_detail(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        $unit = Unit::create(['name' => 'unit-detail-test', 'lat' => 36.67, 'lng' => 48.47]);

        $component = Livewire::test('map.map-dashboard')
            ->assertOk();

        // loadUnitDetails should not throw for a valid, accessible unit
        $component->call('loadUnitDetails', $unit->id)
            ->assertOk();
    }

    // ==================== Interaction: layer toggle ====================

    public function test_layer_toggled(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        Livewire::test('map.map-dashboard')
            ->assertOk()
            ->assertSet('layers', 'diseases')
            ->call('onLayerToggled', 'hardware')
            ->assertSet('layers', 'diseases')
            ->call('onLayerToggled', 'units')
            ->assertSet('layers', 'diseases')
            ->call('onLayerToggled', 'diseases')
            ->assertSet('layers', '');
    }

    // ==================== Interaction: unit selected ====================

    public function test_unit_selected_dispatches_event(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        Livewire::test('map.map-dashboard')
            ->assertOk()
            ->call('onUnitSelected', 42)
            ->assertDispatched('showUnitDetails', ['unitId' => 42]);
    }

    // ==================== Edge: loadUnitDetails inaccessible unit ====================

    public function test_load_unit_details_inaccessible_unit(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        // Create a unit that is NOT in the user's accessible tree
        $remoteUnit = Unit::create(['name' => 'remote', 'lat' => 38.0, 'lng' => 49.0]);

        $component = Livewire::test('map.map-dashboard')
            ->assertOk();

        // loadUnitDetails should return error for inaccessible unit
        // (method returns array; we verify it completes without error)
        $component->call('loadUnitDetails', $remoteUnit->id)
            ->assertOk();
    }

    // ==================== Disease-only layers (#2433) ====================

    public function test_public_layer_controls_and_general_stats_are_absent(): void
    {
        ['user' => $full] = $this->createUserWithUnit(['map', 'manage_hardware', 'view_all_tickets']);
        $this->actingAs($full);

        $html = Livewire::test('map.map-dashboard')
            ->assertOk()
            ->html();

        $this->assertStringContainsString("toggleLayer('diseases')", $html);
        $this->assertStringNotContainsString("toggleLayer('units')", $html);
        $this->assertStringNotContainsString("toggleLayer('hardware')", $html);
        $this->assertStringNotContainsString("toggleLayer('tickets')", $html);
        $this->assertStringNotContainsString('filters.hardware_type', $html);
        $this->assertStringNotContainsString('filters.ticket_priority', $html);
        $this->assertStringNotContainsString('filters.ticket_status', $html);
        $this->assertStringNotContainsString('stats.open_tickets', $html);
    }

    // ==================== Disease layer (#1246) ====================

    /**
     * #2432: `/map` is now a disease-first page. The disease layer is on by
     * default and its controls render immediately; the pre-existing public
     * layers remain available as secondary layers.
     */
    public function test_disease_layer_is_on_by_default(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        Livewire::test('map.map-dashboard')
            ->assertOk()
            ->assertSet('layers', 'diseases')
            ->assertSee('disease-controls')
            ->assertSee('بیماری‌ها')
            ->assertSee('نقشه بیماری‌ها')
            ->assertDontSee("toggleLayer('units')", false)
            ->assertDontSee("toggleLayer('hardware')", false)
            ->assertDontSee("toggleLayer('tickets')", false);
    }

    /**
     * #1246/#2432/#2433: only the disease layer can be toggled on this page.
     */
    public function test_disease_layer_toggles_on_and_off(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        Livewire::test('map.map-dashboard')
            ->assertOk()
            ->call('onLayerToggled', 'diseases')
            ->assertSet('layers', '')
            ->call('onLayerToggled', 'diseases')
            ->assertSet('layers', 'diseases');
    }

    /**
     * #1246/#2432: the default period is the current Persian year (1 Farvardin
     * → today), shown through the month-based UI (full-Jalali-month snap).
     */
    public function test_disease_controls_default_to_the_current_persian_year(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        $now = Jalalian::now();
        $year = $now->getYear();

        Livewire::test('map.map-dashboard')
            ->assertOk()
            ->assertSet('diseaseFrom', $year.'/01/01')
            ->assertSet('diseaseTo', Jalalian::now()->format('Y/m/d'))
            ->assertSet('diseaseMonthFrom', $year.'/01')
            ->assertSet('diseaseMonthTo', sprintf('%04d/%02d', $year, $now->getMonth()))
            ->assertSee('disease-select')
            ->assertSee('disease_month_from')
            ->assertSee('disease_month_to')
            ->assertSee('disease-scope')
            ->assertSee('disease-view-heatmap')
            ->assertSee('disease-view-choropleth')
            ->assertSee('disease-summary')
            ->assertSee('disease-legend')
            ->assertSee('انتخاب بیماری');
    }

    /**
     * #2432: the organization-scope selector lists only the caller's
     * accessible tree, with depth indentation for the hierarchy. The server
     * still re-enforces the scope on the API; this only avoids offering
     * out-of-scope choices.
     */
    public function test_disease_scope_options_only_include_accessible_units(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['map']);
        $child = Unit::create(['name' => 'مرکز مجاز', 'parent_id' => $unit->id]);
        Unit::create(['name' => 'واحد غیرمجاز']);

        $this->actingAs($user);

        $options = Livewire::test('map.map-dashboard')->instance()->diseaseScopeOptions();
        $labels = array_column($options, 'label');
        $values = array_column($options, 'value');

        $this->assertSame('همه محدوده‌های مجاز', $labels[0]);
        $this->assertSame('', $values[0]);
        $this->assertContains((string) $unit->id, $values);
        $this->assertContains((string) $child->id, $values);
        $this->assertNotContains('واحد غیرمجاز', $labels);
        $childOption = collect($options)->firstWhere('value', (string) $child->id);
        $this->assertStringStartsWith('— ', $childOption['label']);
    }
}
