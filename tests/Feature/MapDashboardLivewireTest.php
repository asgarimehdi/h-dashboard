<?php

namespace Tests\Feature;

use App\Models\Ticket;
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
            ->assertSee('واحدها');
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
            ->assertSet('layers', 'diseases,units')
            ->call('onLayerToggled', 'hardware')
            ->assertSet('layers', 'diseases,units,hardware')
            ->call('onLayerToggled', 'units')
            ->assertSet('layers', 'diseases,hardware');
    }

    // ==================== Interaction: filter changed ====================

    public function test_filter_changed(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        Livewire::test('map.map-dashboard')
            ->assertOk()
            ->call('onFilterChanged', ['hardware_type' => 'laptop'])
            ->assertSet('filterHardware', 'laptop');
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

    // ==================== Priority filter vocabulary (#954) ====================

    /**
     * Issue #954: the priority filter offered all five DB values, so a user
     * could filter to «بالا»/«متوسط» and select a bucket no report reads —
     * every aggregation is three-valued. The filter must offer exactly
     * `Ticket::PRIORITIES` (plus the "all" option), so it can never select
     * a bucket that reports nothing.
     */
    public function test_priority_filter_offers_exactly_the_reported_buckets(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        $html = Livewire::test('map.map-dashboard')->html();

        $matched = preg_match(
            '/<select[^>]*x-model="filters\.ticket_priority"[^>]*>.*?<\/select>/s',
            $html,
            $block
        );
        $this->assertSame(1, $matched, 'ticket_priority filter select not found in rendered HTML');

        preg_match_all('/<option value="([^"]*)"/', $block[0], $matches);

        $this->assertSame(['', ...Ticket::PRIORITIES], $matches[1]);
    }

    // ==================== Data layer buttons (#1743) ====================

    /**
     * #1743: `/api/gis/hardware` and `/api/gis/tickets` now carry their own
     * data permission, and `apiFetch()`'s 403 latch is page-terminal — so a
     * viewer without the permission must not be given the button at all.
     *
     * `toggleLayer(...)` is asserted instead of the Persian label because
     * «سخت‌افزار» also appears in the stats badge, and the unescaped form is
     * needed: htmlspecialchars would turn `'` into `&#039;`.
     */
    public function test_data_layer_buttons_follow_the_data_permissions(): void
    {
        ['user' => $mapOnly] = $this->createUserWithUnit(['map']);
        $this->actingAs($mapOnly);
        Livewire::test('map.map-dashboard')
            ->assertSee("toggleLayer('units')", false)
            ->assertDontSee("toggleLayer('hardware')", false)
            ->assertDontSee("toggleLayer('tickets')", false);

        ['user' => $full] = $this->createUserWithUnit(['map', 'manage_hardware', 'view_all_tickets']);
        $this->actingAs($full);
        Livewire::test('map.map-dashboard')
            ->assertSee("toggleLayer('hardware')", false)
            ->assertSee("toggleLayer('tickets')", false);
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
            ->assertSet('layers', 'diseases,units')
            ->assertSee('disease-controls')
            ->assertSee('بیماری‌ها')
            ->assertSee('نقشه بیماری‌ها');
    }

    /**
     * #1246/#2432: one toggle removes the layer key `diseases` (plural — the
     * service accepts any string, but the URL and `layerGroups` must agree),
     * and a second toggle adds it back without disturbing the others.
     */
    public function test_disease_layer_toggles_on_and_off(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        Livewire::test('map.map-dashboard')
            ->assertOk()
            ->call('onLayerToggled', 'diseases')
            ->assertSet('layers', 'units')
            ->call('onLayerToggled', 'diseases')
            ->assertSet('layers', 'units,diseases');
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
