<?php

use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLifecycleHooks\DirectlyCallingLifecycleHooksNotAllowedException;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

class MapsRouteLivewireTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    // ==================== Auth & permissions ====================

    public function test_guest_302(): void
    {
        $this->get('/maps/route')->assertRedirect('/login');
    }

    public function test_unauthorized_403(): void
    {
        $result = $this->createUserWithUnit(['manage_users']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($result['user']);
        DB::table('user_units')->where('user_id', $result['user']->id)->update(['is_primary' => true]);
        session()->put('current_unit_id', $result['unit']->id);

        $this->get('/maps/route')->assertStatus(403);
    }

    public function test_renders(): void
    {
        $result = $this->createUserWithUnit(['map']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($result['user']);
        session()->put('current_unit_id', $result['unit']->id);

        Livewire::test('maps/route')
            ->assertStatus(200)
            ->assertSee('محاسبه فاصله جاده‌ای بدون API');
    }

    // ==================== Mount / properties ====================

    public function test_mount_sets_default_waypoints(): void
    {
        $result = $this->createUserWithUnit(['map']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($result['user']);
        session()->put('current_unit_id', $result['unit']->id);

        Livewire::test('maps/route')
            ->assertSet('waypoint1', '36.149617, 49.217189')
            ->assertSet('waypoint2', '36.146862, 49.229586');
    }

    public function test_mount_sets_routing_url(): void
    {
        $result = $this->createUserWithUnit(['map']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($result['user']);
        session()->put('current_unit_id', $result['unit']->id);

        // #2194: the default points at the shared maps Gateway's /routing
        // prefix, not at OSRM's old root-level port. Assert the literal value,
        // not the config compared with itself.
        $this->assertSame('http://127.0.0.1:8080/routing', config('map.routing_url'));

        Livewire::test('maps/route')
            ->assertSet('routing_url', 'http://127.0.0.1:8080/routing');
    }

    public function test_mount_sets_tile_template(): void
    {
        $result = $this->createUserWithUnit(['map']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($result['user']);
        session()->put('current_unit_id', $result['unit']->id);

        // #2194: tiles come from the Gateway unless TILE_URL_TEMPLATE overrides.
        $expectedTemplate = 'http://127.0.0.1:8080/tiles/{z}/{x}/{y}.png';

        $this->assertSame($expectedTemplate, config('map.tile_url_template'));

        Livewire::test('maps/route')
            ->assertSet('map_tile_template', $expectedTemplate);
    }

    /**
     * #2048 behavioural ratchet. This page is presentation-only: it persists
     * nothing and dispatches no event, so the server-side outcome it owns is
     * `mount()` — the one method that reads the Gateway routing URL (#2190) and
     * seeds the waypoints. Livewire refuses lifecycle hooks as remote actions,
     * so a delegated client action cannot re-run `mount()` to reset that state.
     */
    public function test_mount_cannot_be_called_as_a_client_action(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);
        session()->put('current_unit_id', $unit->id);

        Config::set('map.routing_url', 'http://gateway.test/routing');

        $page = Livewire::test('maps/route')
            ->assertSet('routing_url', 'http://gateway.test/routing');

        $this->expectException(DirectlyCallingLifecycleHooksNotAllowedException::class);

        $page->call('mount');
    }

    // ==================== Content ====================

    public function test_renders_distance_elements(): void
    {
        $result = $this->createUserWithUnit(['map']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($result['user']);
        session()->put('current_unit_id', $result['unit']->id);

        Livewire::test('maps/route')
            ->assertSee('فاصله جاده‌ای')
            ->assertSee('زمان تقریبی سفر');
    }

    public function test_renders_toggle_label(): void
    {
        $result = $this->createUserWithUnit(['map']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($result['user']);
        session()->put('current_unit_id', $result['unit']->id);

        Livewire::test('maps/route')
            ->assertSee('نمایش متنی مسیر')
            ->assertSee('می‌توانید نقاط را جابجا کنید');
    }
}
