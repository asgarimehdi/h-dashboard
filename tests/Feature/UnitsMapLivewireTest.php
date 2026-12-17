<?php

namespace Tests\Feature;

use App\Models\Unit;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

class UnitsMapLivewireTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    protected function makePolygonGeoJson(float $lng = 48.0, float $lat = 36.0): string
    {
        return json_encode([
            'type' => 'Feature',
            'properties' => (object) [],
            'geometry' => [
                'type' => 'Polygon',
                'coordinates' => [[
                    [$lng, $lat],
                    [$lng + 0.1, $lat],
                    [$lng + 0.1, $lat + 0.1],
                    [$lng, $lat + 0.1],
                    [$lng, $lat],
                ]],
            ],
        ]);
    }

    protected function makeMultiPolygonGeoJson(): string
    {
        return json_encode([
            'type' => 'Feature',
            'properties' => (object) [],
            'geometry' => [
                'type' => 'MultiPolygon',
                'coordinates' => [[
                    [
                        [48.0, 36.0],
                        [48.1, 36.0],
                        [48.1, 36.1],
                        [48.0, 36.1],
                        [48.0, 36.0],
                    ],
                ], [
                    [
                        [49.0, 37.0],
                        [49.1, 37.0],
                        [49.1, 37.1],
                        [49.0, 37.1],
                        [49.0, 37.0],
                    ],
                ]],
            ],
        ]);
    }

    private function toastTypeContaining(Testable $component, string $needle): ?string
    {
        $expressions = array_column($component->effects['xjs'] ?? [], 'expression');

        foreach ($expressions as $expression) {
            if (! is_string($expression) || ! str_starts_with($expression, 'toast(')) {
                continue;
            }

            $inner = json_decode(substr($expression, strlen('toast('), -1), true);

            if (is_array($inner) && str_contains($inner['toast']['title'] ?? '', $needle)) {
                return $inner['toast']['type'] ?? null;
            }
        }

        return null;
    }

    // ==================== S1: Guest 302 ====================

    public function test_guest_302(): void
    {
        $unit = Unit::create(['name' => 'واحد تست']);
        $this->get("/units/{$unit->id}/map")->assertRedirect('/login');
    }

    // ==================== S2: No-perm 403 ====================

    public function test_unauthorized_403(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_users']);
        $this->actingAs($user);

        $this->get("/units/{$unit->id}/map")->assertStatus(403);
    }

    // ==================== S3: Authed+perm renders ====================

    public function test_renders(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        Livewire::test('units.map', ['id' => $unit->id])
            ->assertStatus(200)
            ->assertSee($unit->name)
            ->assertSee('unitMap');
    }

    // #2343: the `{id}` segment is numeric-only so malformed ids 404 at route
    // matching rather than reaching `mount(int $id)` and producing a 500.
    public function test_non_numeric_unit_id_route_is_not_found(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $this->get('/units/abc/map')->assertNotFound();
    }

    public function test_overflow_unit_id_route_is_not_found(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $this->get('/units/9999999999999999999/map')->assertNotFound();
    }

    public function test_numeric_unit_id_route_still_renders(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $this->get("/units/{$unit->id}/map")->assertOk();
    }

    // ==================== #1023: payload shape ====================

    public function test_unit_payload_exposes_expected_keys(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $payload = Livewire::test('units.map', ['id' => $unit->id])->get('unit');

        // #1023: the single-join load still returns the unit itself (the LEFT
        // join keeps boundary-less units) with its name reachable for the header.
        $this->assertIsArray($payload);
        $this->assertArrayHasKey('id', $payload);
        $this->assertArrayHasKey('name', $payload);
        $this->assertSame($unit->name, $payload['name']);
    }

    // ==================== S4: Mount unknown id ====================
    public function test_mount_unknown(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        Livewire::test('units.map', ['id' => 99999])
            ->assertSet('hasBoundary', false)
            ->assertSet('unit', null);
    }

    // ==================== S5: saveBoundary valid Polygon ====================

    public function test_save_polygon_creates(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $this->makePolygonGeoJson())
            ->assertSet('hasBoundary', true)
            ->assertDispatched('boundaryUpdated');

        $unit->refresh();
        $this->assertNotNull($unit->boundary_id);
        $this->assertDatabaseHas('boundaries', ['id' => $unit->boundary_id]);
    }

    // ==================== S6: Second polygon updates same row ====================

    public function test_save_second_updates(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $this->makePolygonGeoJson())
            ->assertSet('hasBoundary', true);

        $unit->refresh();
        $firstBoundaryId = $unit->boundary_id;

        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $this->makePolygonGeoJson(49.0, 37.0))
            ->assertSet('hasBoundary', true);

        $unit->refresh();
        $this->assertEquals($firstBoundaryId, $unit->boundary_id);
        $this->assertEquals(1, DB::table('boundaries')->count());
    }

    // ==================== S7: Invalid geometry rejected ====================

    public function test_invalid_geometry_rejected(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $pointGeoJson = json_encode([
            'type' => 'Feature',
            'properties' => (object) [],
            'geometry' => [
                'type' => 'Point',
                'coordinates' => [48.0, 36.0],
            ],
        ]);

        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $pointGeoJson)
            ->assertSet('hasBoundary', false);

        $this->assertDatabaseCount('boundaries', 0);
    }

    public function test_linestring_rejected(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $lineGeoJson = json_encode([
            'type' => 'Feature',
            'properties' => (object) [],
            'geometry' => [
                'type' => 'LineString',
                'coordinates' => [[48.0, 36.0], [48.1, 36.1]],
            ],
        ]);

        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $lineGeoJson)
            ->assertSet('hasBoundary', false);

        $this->assertDatabaseCount('boundaries', 0);
    }

    public function test_malformed_json_rejected(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', 'not json at all')
            ->assertSet('hasBoundary', false);

        $this->assertDatabaseCount('boundaries', 0);
    }

    // ==================== S8: deleteBoundary clears ====================

    public function test_delete_clears(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $this->makePolygonGeoJson())
            ->assertSet('hasBoundary', true);

        $unit->refresh();
        $this->assertNotNull($unit->boundary_id);

        Livewire::test('units.map', ['id' => $unit->id])
            ->call('deleteBoundary')
            ->assertSet('hasBoundary', false)
            ->assertDispatched('boundaryUpdated');

        $unit->refresh();
        $this->assertNull($unit->boundary_id);
    }

    public function test_delete_noop_when_none(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        Livewire::test('units.map', ['id' => $unit->id])
            ->call('deleteBoundary')
            ->assertSet('hasBoundary', false);

        $unit->refresh();
        $this->assertNull($unit->boundary_id);
    }

    // ==================== E1: MultiPolygon accepted ====================

    public function test_multipolygon_accepted(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $this->makeMultiPolygonGeoJson())
            ->assertSet('hasBoundary', true)
            ->assertDispatched('boundaryUpdated');

        $unit->refresh();
        $this->assertNotNull($unit->boundary_id);
        $this->assertDatabaseHas('boundaries', ['id' => $unit->boundary_id]);
    }

    // ==================== E2: Empty drawn geometry -> delete path ====================

    public function test_empty_geojson_triggers_delete_path(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        // Save a boundary first
        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $this->makePolygonGeoJson())
            ->assertSet('hasBoundary', true);

        $unit->refresh();
        $this->assertNotNull($unit->boundary_id);

        // Calling deleteBoundary (what happens client-side when no drawn geometry)
        Livewire::test('units.map', ['id' => $unit->id])
            ->call('deleteBoundary')
            ->assertSet('hasBoundary', false);

        $unit->refresh();
        $this->assertNull($unit->boundary_id);
    }

    // ==================== E3: Existing boundary pre-renders geojson ====================

    public function test_existing_boundary_renders_geojson(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        // Save a boundary first
        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $this->makePolygonGeoJson())
            ->assertSet('hasBoundary', true);

        // Mount again — should have geojson and hasBoundary
        Livewire::test('units.map', ['id' => $unit->id])
            ->assertSet('hasBoundary', true)
            ->assertSet('geojson', fn ($val) => $val !== null && str_contains($val, 'Polygon'));
    }

    // ==================== #702: deleteBoundary must not orphan the row ====================

    public function test_delete_boundary_removes_the_boundaries_row(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $this->makePolygonGeoJson())
            ->assertSet('hasBoundary', true);

        $unit->refresh();
        $boundaryId = $unit->boundary_id;
        $this->assertNotNull($boundaryId);
        $this->assertDatabaseHas('boundaries', ['id' => $boundaryId]);

        Livewire::test('units.map', ['id' => $unit->id])->call('deleteBoundary');

        // #702: nulling boundary_id alone left the geometry row behind forever.
        $this->assertDatabaseMissing('boundaries', ['id' => $boundaryId]);
    }

    public function test_delete_boundary_keeps_other_units_boundaries(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $otherUnit = Unit::create(['name' => 'واحد دیگر']);

        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $this->makePolygonGeoJson());

        $otherBoundaryId = DB::table('boundaries')->insertGetId([
            'boundary' => DB::raw("ST_GeomFromGeoJSON('".json_encode([
                'type' => 'Polygon',
                'coordinates' => [[[50.0, 37.0], [50.1, 37.0], [50.1, 37.1], [50.0, 37.1], [50.0, 37.0]]],
            ])."' )"),
        ]);
        $otherUnit->update(['boundary_id' => $otherBoundaryId]);

        $unit->refresh();
        $mineId = $unit->boundary_id;

        Livewire::test('units.map', ['id' => $unit->id])->call('deleteBoundary');

        $this->assertDatabaseMissing('boundaries', ['id' => $mineId]);
        $this->assertDatabaseHas('boundaries', ['id' => $otherBoundaryId]);
    }

    public function test_delete_boundary_does_not_cascade_delete_the_unit(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $this->makePolygonGeoJson());

        $unit->refresh();
        $this->assertNotNull($unit->boundary_id);

        Livewire::test('units.map', ['id' => $unit->id])->call('deleteBoundary');

        // units.boundary_id is ON DELETE CASCADE — removing the `boundaries` row
        // first would take the unit (and its whole subtree) with it. Clearing the
        // boundary must never delete the unit it belonged to.
        $this->assertDatabaseHas('units', ['id' => $unit->id]);
        $this->assertNull($unit->fresh()->boundary_id);
    }

    // ==================== #817: cross-unit boundary writes refused ====================

    public function test_mount_out_of_scope_renders_no_unit(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $outsider = Unit::create(['name' => 'واحد خارجی']);

        Livewire::test('units.map', ['id' => $outsider->id])
            ->assertSet('unit', null)
            ->assertSet('hasBoundary', false);
    }

    public function test_save_boundary_denied_out_of_scope(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $outsider = Unit::create(['name' => 'واحد خارجی']);

        Livewire::test('units.map', ['id' => $outsider->id])
            ->call('saveBoundary', $this->makePolygonGeoJson());

        $this->assertNull($outsider->fresh()->boundary_id);
        $this->assertDatabaseCount('boundaries', 0);
    }

    public function test_delete_boundary_denied_out_of_scope(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $outsider = Unit::create(['name' => 'واحد خارجی']);
        $boundaryId = DB::table('boundaries')->insertGetId([
            'boundary' => DB::raw("ST_GeomFromGeoJSON('".json_encode([
                'type' => 'Polygon',
                'coordinates' => [[[50.0, 37.0], [50.1, 37.0], [50.1, 37.1], [50.0, 37.1], [50.0, 37.0]]],
            ])."' )"),
        ]);
        $outsider->update(['boundary_id' => $boundaryId]);

        Livewire::test('units.map', ['id' => $outsider->id])
            ->call('deleteBoundary');

        // Foreign boundary row untouched.
        $this->assertDatabaseHas('boundaries', ['id' => $boundaryId]);
        $this->assertEquals($boundaryId, $outsider->fresh()->boundary_id);
    }

    // ==================== #1626: revoked permission is refused, not just scope ====================

    public function test_save_boundary_forbidden_after_organization_revoked(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        // 1. Mount while the permission is still held. The read probe gets its
        //    own instance: a non-2xx Livewire test response leaves the harness
        //    without a snapshot, so a second call on the same instance is 404.
        $component = Livewire::test('units.map', ['id' => $unit->id])->assertStatus(200);
        $readTab = Livewire::test('units.map', ['id' => $unit->id])->assertStatus(200);

        // 2. Seed the row the mutator touches, BEFORE the revoke. This also
        //    proves the pre-revoke write works: a typo in the permission name
        //    would fail here instead of letting the negative half pass vacuously.
        $component->call('saveBoundary', $this->makePolygonGeoJson());
        $unit->refresh();
        $boundaryId = $unit->boundary_id;
        $this->assertNotNull($boundaryId, 'setup: organization holder could not save');

        $wkt = fn (): string => DB::selectOne(
            'SELECT ST_AsText(boundary) AS wkt FROM boundaries WHERE id = ?', [$boundaryId]
        )->wkt;
        $before = $wkt();

        // 3. Revoke mid-session and flush Spatie's cache (#975 contract).
        $user->revokePermissionTo('organization');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // 4. The boot() guard (#1632/#1926) refuses the read itself. After the
        //    revoke, a Livewire call can no longer distinguish authorization
        //    from scope: the guard short-circuits before the #817 predicate.
        $readTab->call('loadUnit')->assertForbidden();

        // 5. Same mounted instance, different geometry.
        $component->call('saveBoundary', $this->makePolygonGeoJson(49.0, 37.0))->assertForbidden();

        $this->assertSame($before, $wkt(), 'boundary geometry changed after the permission was revoked');
        $this->assertEquals($boundaryId, $unit->fresh()->boundary_id);
    }

    public function test_delete_boundary_forbidden_after_organization_revoked(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $component = Livewire::test('units.map', ['id' => $unit->id])->assertStatus(200);
        $readTab = Livewire::test('units.map', ['id' => $unit->id])->assertStatus(200);
        $component->call('saveBoundary', $this->makePolygonGeoJson());

        $unit->refresh();
        $boundaryId = $unit->boundary_id;
        $this->assertNotNull($boundaryId, 'setup: organization holder could not save');

        $user->revokePermissionTo('organization');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // The boot() guard (#1632/#1926) now refuses the read itself; scope and
        // authorization are no longer distinguishable through a Livewire call.
        $readTab->call('loadUnit')->assertForbidden();

        $component->call('deleteBoundary')->assertForbidden();

        $this->assertDatabaseHas('boundaries', ['id' => $boundaryId]);
        $this->assertEquals($boundaryId, $unit->fresh()->boundary_id);
    }

    // ==================== #2295: atomic boundary save ====================

    public function test_save_failure_after_boundary_create_rolls_back_and_reports_error(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $thrown = false;
        Unit::updating(function (Unit $updating) use ($unit, &$thrown): void {
            if ($updating->id === $unit->id) {
                $thrown = true;
                throw new \RuntimeException('simulated boundary link failure');
            }
        });

        try {
            $component = Livewire::test('units.map', ['id' => $unit->id])
                ->call('saveBoundary', $this->makePolygonGeoJson());
        } finally {
            Unit::getEventDispatcher()->forget('eloquent.updating: '.Unit::class);
        }

        $this->assertTrue($thrown, 'The injected failure never fired.');

        $component
            ->assertNotDispatched('boundaryUpdated')
            ->assertSet('hasBoundary', false);

        $this->assertSame(
            'error',
            $this->toastTypeContaining($component, 'ذخیره مرز ناموفق بود.'),
            'A rolled-back save must report an error toast.',
        );
        $this->assertDatabaseCount('boundaries', 0);
        $this->assertNull($unit->fresh()->boundary_id);
    }

    // ==================== #1419: boundary writes roll the `maps` namespace ====================

    public function test_save_boundary_bumps_maps_cache(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        Cache::set('maps_version', 1);

        // create path: Boundary insert + $unit->update(['boundary_id' => …])
        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $this->makePolygonGeoJson());
        $afterCreate = Cache::get('maps_version');
        $this->assertGreaterThan(1, $afterCreate);

        // in-place geometry update: the path that invalidated nothing before this fix
        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $this->makePolygonGeoJson(49.0, 37.0));
        $this->assertGreaterThan($afterCreate, Cache::get('maps_version'));
    }

    public function test_delete_boundary_bumps_maps_cache(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        Livewire::test('units.map', ['id' => $unit->id])
            ->call('saveBoundary', $this->makePolygonGeoJson());   // setup, before measuring

        Cache::set('maps_version', 1);
        Livewire::test('units.map', ['id' => $unit->id])->call('deleteBoundary');

        $this->assertGreaterThan(1, Cache::get('maps_version'));
    }
}
