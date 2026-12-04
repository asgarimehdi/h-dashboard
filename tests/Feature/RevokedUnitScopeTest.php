<?php

namespace Tests\Feature;

use App\Models\Hardware;
use App\Models\Person;
use App\Models\Unit;
use App\Services\AccessService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(AccessService::class);

/**
 * Issue #2105 — a revoked `user_units` membership must stop being the scope
 * base on the two surfaces that never run `ValidateUnitContext`:
 *
 *   1. `POST /livewire/update` (every action on an already-loaded page), and
 *   2. same-origin session-cookie API calls (`statefulApi()`).
 *
 * The fix lives in `AccessService::accessibleUnitIds()` because both surfaces
 * resolve scope through it. After a revocation the resolver must fall back to
 * the live memberships (owner decision D1: the union, equivalent to a Bearer
 * request), never to the revoked unit and its subtree, and never to every unit.
 */
class RevokedUnitScopeTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
        Session::flush();
        config(['cache.default' => 'array']);
    }

    private function makeHardwareInUnit(Unit $unit, string $pcName): Hardware
    {
        $person = Person::factory()->create(['u_id' => $unit->id]);

        return Hardware::factory()->create([
            'n_code' => $person->n_code,
            'pc_name' => $pcName,
        ]);
    }

    public function test_revoked_session_unit_falls_back_to_live_memberships(): void
    {
        ['user' => $user, 'unit' => $revokedUnit] = $this->createUserWithUnit();
        $liveUnit = Unit::factory()->create();
        $user->units()->attach($liveUnit->id, ['role' => 'staff', 'is_primary' => false]);
        $this->actingAs($user);

        Session::put('current_unit_id', $revokedUnit->id);
        Session::put('current_unit_name', $revokedUnit->name);

        $user->units()->detach($revokedUnit->id);

        $ids = app(AccessService::class)->accessibleUnitIds($user);

        $this->assertSame([$liveUnit->id], $ids);
        $this->assertNotContains($revokedUnit->id, $ids);
        $this->assertNull(session('current_unit_id'));
        $this->assertNull(session('current_unit_name'));
    }

    /**
     * Livewire actions on an open tab re-render the component in a new request;
     * `unit_context` is not in Livewire's persistent-middleware list, so the
     * session unit must be re-validated by the scope resolver itself.
     */
    public function test_livewire_action_stops_seeing_a_revoked_session_unit(): void
    {
        ['user' => $user, 'unit' => $revokedUnit] = $this->createUserWithUnit(['manage_hardware']);
        $liveUnit = Unit::factory()->create();
        $user->units()->attach($liveUnit->id, ['role' => 'staff', 'is_primary' => false]);

        $this->makeHardwareInUnit($revokedUnit, 'REVOKED-HW-B');
        $this->makeHardwareInUnit($liveUnit, 'LIVE-HW-C');

        $this->actingAs($user);
        Session::put('current_unit_id', $revokedUnit->id);

        // Mount while the membership is still held, exactly like an open tab.
        $component = Livewire::test('hardware.index')
            ->assertSee('REVOKED-HW-B')
            ->assertDontSee('LIVE-HW-C');

        // An admin removes the membership. No page load follows.
        $user->units()->detach($revokedUnit->id);

        // A real Livewire action is a new HTTP request, so the request-scoped
        // AccessService (and its per-request memo) is rebuilt. The test process
        // keeps the container alive, so clear it explicitly.
        app()->forgetScopedInstances();

        $component->call('$refresh')
            ->assertDontSee('REVOKED-HW-B')
            ->assertSee('LIVE-HW-C');
    }

    /**
     * A same-origin browser fetch carries the session cookie, so
     * `statefulApi()` routes it through the unit-scoped request and the same
     * stale session unit. `Referer` is required for Sanctum's `fromFrontend()`
     * gate; without it the request is a 401 and proves nothing.
     */
    public function test_stateful_api_call_stops_seeing_a_revoked_session_unit(): void
    {
        ['user' => $user, 'unit' => $revokedUnit] = $this->createUserWithUnit(['map', 'manage_hardware']);
        $revokedUnit->update(['lat' => 36.6, 'lng' => 48.5]);

        $liveUnit = Unit::factory()->create(['lat' => 36.7, 'lng' => 48.6]);
        $user->units()->attach($liveUnit->id, ['role' => 'staff', 'is_primary' => false]);

        $this->makeHardwareInUnit($revokedUnit, 'REVOKED-HW-B');
        $this->makeHardwareInUnit($liveUnit, 'LIVE-HW-C');

        $this->actingAs($user);
        Session::put('current_unit_id', $revokedUnit->id);

        $before = $this->getJson('/api/gis/hardware?bbox=48,36,49,37', ['Referer' => url('/map')]);
        $before->assertOk();

        $beforeNames = collect($before->json('features'))->pluck('properties.pc_name');
        $this->assertContains('REVOKED-HW-B', $beforeNames);
        $this->assertNotContains('LIVE-HW-C', $beforeNames);

        $user->units()->detach($revokedUnit->id);

        // A real browser fetch is a new HTTP request; rebuild the request-scoped
        // service the test container otherwise keeps (see the Livewire test).
        app()->forgetScopedInstances();

        $after = $this->getJson('/api/gis/hardware?bbox=48,36,49,37', ['Referer' => url('/map')]);
        $after->assertOk();

        $afterNames = collect($after->json('features'))->pluck('properties.pc_name');
        $this->assertNotContains('REVOKED-HW-B', $afterNames);
        $this->assertContains('LIVE-HW-C', $afterNames);
    }

    /**
     * Healthy session unit: the membership check runs once per request (the
     * memo makes every later resolution free), and the unit is still honoured.
     */
    public function test_current_member_keeps_the_session_unit_and_is_checked_once(): void
    {
        ['user' => $user, 'unit' => $sessionUnit] = $this->createUserWithUnit();
        $otherUnit = Unit::factory()->create();
        $user->units()->attach($otherUnit->id, ['role' => 'staff', 'is_primary' => false]);
        $this->actingAs($user);
        Session::put('current_unit_id', $sessionUnit->id);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $service = app(AccessService::class);
        $first = $service->accessibleUnitIds($user);
        $second = $service->accessibleUnitIds($user);

        $this->assertSame($first, $second);
        $this->assertContains($sessionUnit->id, $first);
        $this->assertNotContains($otherUnit->id, $first);
        $this->assertSame($sessionUnit->id, session('current_unit_id'));

        $membershipQueries = array_filter(
            $queries,
            fn (string $sql): bool => str_contains($sql, 'user_units')
        );
        $this->assertCount(1, $membershipQueries, 'the membership check must run once per request');
    }

    /**
     * Policies call `accessibleUnitIds($otherUser)` for someone who is not the
     * authenticated user. That call must never clear the current user's session.
     */
    public function test_resolving_scope_for_another_user_does_not_clear_the_current_session(): void
    {
        ['user' => $currentUser, 'unit' => $currentUnit] = $this->createUserWithUnit();
        $other = $this->createUserWithUnit();

        $this->actingAs($currentUser);
        Session::put('current_unit_id', $currentUnit->id);

        app(AccessService::class)->accessibleUnitIds($other['user']);

        $this->assertSame($currentUnit->id, session('current_unit_id'));
    }

    /**
     * Flutter uses a Bearer token and has no session at all: its scope must
     * keep coming from live `user_units`, never from a stale session unit.
     */
    public function test_bearer_token_scope_still_comes_from_live_memberships(): void
    {
        ['user' => $user, 'unit' => $revokedUnit] = $this->createUserWithUnit(['map']);
        $liveUnit = Unit::factory()->create(['lat' => 36.6, 'lng' => 48.5]);
        $revokedUnit->update(['lat' => 36.7, 'lng' => 48.6]);
        $user->units()->attach($liveUnit->id, ['role' => 'staff', 'is_primary' => false]);
        Session::put('current_unit_id', $revokedUnit->id);

        $user->units()->detach($revokedUnit->id);
        Session::forget('current_unit_id');

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/units?bbox=48,36,49,37', $token);

        $response->assertOk();
        $unitIds = collect($response->json('features'))->pluck('properties.id');

        $this->assertContains($liveUnit->id, $unitIds);
        $this->assertNotContains($revokedUnit->id, $unitIds);
    }
}
