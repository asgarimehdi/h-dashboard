<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Livewire\Features\SupportLifecycleHooks\DirectlyCallingLifecycleHooksNotAllowedException;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

class MapsRoute2LivewireTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    // ==================== Guest / Auth gates ====================

    public function test_guest_302(): void
    {
        $this->get('/maps/route2')->assertRedirect('/login');
    }

    public function test_unauthorized_403(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_users']);
        $this->actingAs($user);
        $this->get('/maps/route2')->assertStatus(403);
    }

    public function test_renders(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);
        session()->put('current_unit_id', $unit->id);

        Livewire::test('maps/route2')
            ->assertStatus(200)
            ->assertSee('محاسبه فاصله جاده‌ای');
    }

    // ==================== Interaction tests ====================

    public function test_mount_sets_routing_url(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);
        session()->put('current_unit_id', $unit->id);

        // Parity with MapsRouteLivewireTest (#2194): both map pages consume the
        // same Gateway-prefixed routing URL from config('map.routing_url').
        $this->assertSame('http://127.0.0.1:8080/routing', config('map.routing_url'));

        Livewire::test('maps/route2')
            ->assertSet('routing_url', 'http://127.0.0.1:8080/routing');
    }

    /**
     * #2048 behavioural ratchet. This page is presentation-only: it persists
     * nothing and dispatches no event, so the server-side outcome it owns is
     * `mount()` — the method that reads the Gateway routing URL (#2190) and
     * seeds the routing state. Livewire refuses lifecycle hooks as remote
     * actions, so a delegated client action cannot re-run `mount()` to reset
     * the page, and `swapPoints` stays the only client-callable action.
     */
    public function test_mount_cannot_be_called_as_a_client_action(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);
        session()->put('current_unit_id', $unit->id);

        Config::set('map.routing_url', 'http://gateway.test/routing');

        $page = Livewire::test('maps/route2')
            ->assertSet('routing_url', 'http://gateway.test/routing');

        $this->expectException(DirectlyCallingLifecycleHooksNotAllowedException::class);

        $page->call('mount');
    }

    public function test_create_route(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);
        session()->put('current_unit_id', $unit->id);

        Livewire::test('maps/route2')
            ->set('start_point', '35.6892,51.3890')
            ->set('end_point', '32.6546,51.6675')
            ->assertSet('start_point', '35.6892,51.3890')
            ->assertSet('end_point', '32.6546,51.6675');
    }

    public function test_edit_route(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);
        session()->put('current_unit_id', $unit->id);

        Livewire::test('maps/route2')
            ->set('start_point', '35.6892,51.3890')
            ->set('end_point', '32.6546,51.6675')
            ->set('start_point', '36.3200,53.3200')
            ->assertSet('start_point', '36.3200,53.3200')
            ->assertSet('end_point', '32.6546,51.6675');
    }

    public function test_delete_route(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);
        session()->put('current_unit_id', $unit->id);

        Livewire::test('maps/route2')
            ->set('start_point', '35.6892,51.3890')
            ->set('end_point', '32.6546,51.6675')
            ->set('start_point', '')
            ->set('end_point', '')
            ->assertSet('start_point', '')
            ->assertSet('end_point', '');
    }

    // ==================== Swap points ====================

    public function test_swap_points(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);
        session()->put('current_unit_id', $unit->id);

        Livewire::test('maps/route2')
            ->set('start_point', '35.6892,51.3890')
            ->set('end_point', '32.6546,51.6675')
            ->call('swapPoints')
            ->assertSet('start_point', '32.6546,51.6675')
            ->assertSet('end_point', '35.6892,51.3890');
    }
}
