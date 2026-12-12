<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\UnitController;
use App\Models\DiseaseCase;
use App\Models\Person;
use App\Models\Ticket;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\UnitPopulation;
use App\Models\UnitType;
use App\Models\UnitTypeRelationship;
use App\Models\User;
use App\Services\CacheInvalidationServiceInterface;
use App\Support\RoleGuard;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(UnitController::class);

class UnitApiTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    /**
     * Issue #1880: internal generated search column.
     *
     * Issue #1954: the raw PostGIS `geom` column is also excluded from every
     * Unit payload (nothing in the app writes it; the documented geometry path
     * is `GET /api/gis/units`, which selects lat/lng explicitly).
     */
    private const INTERNAL = ['name_folded', 'geom'];

    protected function setUp(): void
    {
        parent::setUp();
        Session::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    public function test_unauthenticated_user_cannot_access_units(): void
    {
        $response = $this->getJson('/api/units');

        $response->assertStatus(401);
    }

    public function test_authenticated_user_can_list_units(): void
    {
        $this->createUserWithUnit(['organization']);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read']);

        $response = $this->apiGet('/api/units', $token);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data',
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            ]);
    }

    public function test_unit_list_respects_accessible_scope(): void
    {
        ['unit' => $accessible] = $this->createUserWithUnit(['organization']);
        $accessible->update(['name' => 'Accessible']);
        $inaccessible = Unit::create(['name' => 'Inaccessible']);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read']);

        $response = $this->apiGet('/api/units', $token);

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->toArray();
        $this->assertNotContains($inaccessible->id, $ids);
    }

    public function test_user_can_show_accessible_unit(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read']);

        $response = $this->apiGet("/api/units/{$unit->id}", $token);

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => ['id', 'name']]);
    }

    /**
     * #2186: a non-numeric or overflow `{unit}` segment must be rejected by the
     * route constraint (404) before implicit binding — PostgreSQL then fails the
     * bigint comparison with SQLSTATE 22P02/22003 and the API answered 500.
     */
    public function test_invalid_unit_id_returns_404(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $this->apiGet('/api/units/abc', $token)->assertNotFound();
        $this->apiGet('/api/units/9999999999999999999', $token)->assertNotFound();
        // Numeric but missing: normal 404 from implicit binding.
        $this->apiGet('/api/units/999999', $token)->assertNotFound();

        $this->apiPut('/api/units/abc', ['name' => 'x'], $token)->assertNotFound();
        $this->apiDelete('/api/units/9999999999999999999', $token)->assertNotFound();
    }

    public function test_user_cannot_show_inaccessible_unit(): void
    {
        $this->createUserWithUnit(['organization']);
        $inaccessible = Unit::create(['name' => 'Hidden']);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read']);

        $response = $this->apiGet("/api/units/{$inaccessible->id}", $token);

        // API audit: out-of-scope reads answer 404, not a 403 that confirms existence.
        $response->assertNotFound();
    }

    public function test_admin_can_create_root_unit(): void
    {
        $this->createUserWithUnit(['organization']);
        // Issue #1649: a non-root unit now requires an allowed parent, so the
        // create happy path uses the root type (id = ROOT_ID, parentless) and
        // pins the id instead of depending on the sequence.
        DB::table('unit_types')->insert([
            'id' => UnitType::ROOT_ID,
            'name' => 'Test Type',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->resyncSequence('unit_types');
        $user = User::first();
        // Issue #1864: minting a root is admin-only.
        $this->promoteToAdmin($user);
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiPost('/api/units', [
            'name' => 'New Unit',
            'unit_type_id' => UnitType::ROOT_ID,
        ], $token);

        $response->assertStatus(201)
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('units', ['name' => 'New Unit', 'unit_type_id' => UnitType::ROOT_ID]);
    }

    /**
     * #2192: `region_id`, `parent_id` and `unit_type_id` are bigint FK columns.
     * Without `integer` the raw payload reached the existence verifier and
     * PostgreSQL raised `22P02` (or `22003` for an overflowing literal), which
     * this app answers as a 500. `integer` makes both a 422 before the query.
     *
     * @return array<string, array{string}>
     */
    public static function malformedForeignIdProvider(): array
    {
        return [
            'non-numeric string' => ['abc'],
            // 19 digits, beyond bigint's range — PostgreSQL raised `22003`.
            'overflowing integer' => ['9999999999999999999'],
        ];
    }

    #[DataProvider('malformedForeignIdProvider')]
    public function test_store_rejects_non_integer_foreign_keys(string $value): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $this->seedRootUnitType();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        foreach (['region_id', 'parent_id', 'unit_type_id'] as $field) {
            $payload = ['name' => 'Unit-2192', 'unit_type_id' => UnitType::ROOT_ID];
            $payload[$field] = $value;

            $this->apiPost('/api/units', $payload, $token)
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $this->assertDatabaseMissing('units', ['name' => 'Unit-2192']);
    }

    #[DataProvider('malformedForeignIdProvider')]
    public function test_update_rejects_non_integer_foreign_keys(string $value): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->seedRootUnitType();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        foreach (['region_id', 'parent_id', 'unit_type_id'] as $field) {
            $this->apiPut("/api/units/{$unit->id}", [$field => $value], $token)
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $this->assertSame($unit->unit_type_id, $unit->fresh()->unit_type_id);
    }

    /**
     * #2218: a JSON `true` passes `integer` (`filter_var(true) === 1`) and the
     * loose parent-scope `in_array`, so the unit was filed under out-of-scope
     * unit 1 — or, worse, moved there on update.
     */
    public function test_store_rejects_a_boolean_parent_id_with_422(): void
    {
        $this->seedRootUnitType();
        UnitTypeRelationship::create([
            'child_unit_type_id' => UnitType::ROOT_ID,
            'allowed_parent_unit_type_id' => UnitType::ROOT_ID,
        ]);
        // Unit 1 exists and is the allowed parent type, but is out of scope.
        Unit::factory()->create(['id' => 1, 'unit_type_id' => UnitType::ROOT_ID]);
        $this->resyncSequence('units');

        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $this->apiPost('/api/units', [
            'name' => 'Unit-bool-parent',
            'unit_type_id' => UnitType::ROOT_ID,
            'parent_id' => true,
        ], $token)->assertStatus(422)
            ->assertJsonValidationErrors('parent_id');

        $this->assertDatabaseMissing('units', ['name' => 'Unit-bool-parent']);
    }

    public function test_store_rejects_a_boolean_region_id_with_422(): void
    {
        $this->seedRootUnitType();
        DB::table('regions')->insert([
            'id' => 1,
            'name' => 'Region-1',
            'type' => 'province',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->resyncSequence('regions');

        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $this->apiPost('/api/units', [
            'name' => 'Unit-bool-region',
            'unit_type_id' => UnitType::ROOT_ID,
            'region_id' => true,
        ], $token)->assertStatus(422)
            ->assertJsonValidationErrors('region_id');

        $this->assertDatabaseMissing('units', ['name' => 'Unit-bool-region']);
    }

    public function test_update_rejects_a_boolean_parent_id_with_422(): void
    {
        Unit::factory()->create(['id' => 1]);
        $this->resyncSequence('units');

        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->assertNotSame(1, $unit->id);
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $this->apiPut("/api/units/{$unit->id}", ['parent_id' => true], $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('parent_id');

        $this->assertNull($unit->fresh()->parent_id);
    }

    public function test_user_can_update_accessible_unit(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiPut("/api/units/{$unit->id}", [
            'name' => 'Updated Unit',
        ], $token);

        $response->assertStatus(200)
            ->assertJson(['success' => true, 'data' => ['name' => 'Updated Unit']]);
    }

    public function test_user_cannot_update_inaccessible_unit(): void
    {
        $this->createUserWithUnit(['organization']);
        $inaccessible = Unit::create(['name' => 'Hidden']);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiPut("/api/units/{$inaccessible->id}", [
            'name' => 'Hacked',
        ], $token);

        $response->assertStatus(403);
    }

    // ==================== #1737: structural descendant-cycle guard ====================

    public function test_update_rejects_reparent_under_an_inactive_descendant(): void
    {
        // #1737: deactivating a descendant must not remove it from the cycle
        // guard's forbidden set. The API is the genuinely exploitable surface:
        // the parent-scope gate reads the same active-only CTE, so it only lets
        // the request through when the user holds BOTH the ancestor and the
        // inactive descendant in `user_units` (both enter scope as seed rows).
        ['user' => $user, 'unit' => $a] = $this->createUserWithUnit(['organization']);
        $b = Unit::factory()->create(['parent_id' => $a->id, 'is_active' => false]);
        $user->units()->attach($b->id, ['role' => 'staff', 'is_primary' => false]);

        // Vital: `createUserWithUnit()` sets `current_unit_id`, which makes the
        // scope single-branch and refuses this with 403 before the guard runs —
        // a green test for the wrong reason. The unchanged-parent assertion
        // alone cannot tell 403 from 422.
        Session::flush();

        $token = $this->createApiToken($user, ['units:read', 'units:write']);
        $originalParentId = $a->parent_id;

        $response = $this->apiPut("/api/units/{$a->id}", [
            'parent_id' => $b->id,
        ], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Cannot set a descendant or self as parent (would create a cycle).']);

        $this->assertSame($originalParentId, $a->fresh()->parent_id);
    }

    public function test_update_rejects_reparent_under_an_active_descendant(): void
    {
        // Positive control: the active-descendant refusal is the pre-existing
        // #324 behaviour and must survive the structural variant.
        ['user' => $user, 'unit' => $a] = $this->createUserWithUnit(['organization']);
        $b = Unit::factory()->create(['parent_id' => $a->id, 'is_active' => true]);
        $user->units()->attach($b->id, ['role' => 'staff', 'is_primary' => false]);
        Session::flush();

        $token = $this->createApiToken($user, ['units:read', 'units:write']);
        $originalParentId = $a->parent_id;

        $response = $this->apiPut("/api/units/{$a->id}", [
            'parent_id' => $b->id,
        ], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Cannot set a descendant or self as parent (would create a cycle).']);

        $this->assertSame($originalParentId, $a->fresh()->parent_id);
    }

    public function test_update_accepts_reparent_under_an_unrelated_active_unit(): void
    {
        // The structural variant must not over-reject: a unit outside the
        // subtree is a legal parent.
        ['user' => $user, 'unit' => $a] = $this->createUserWithUnit(['organization']);
        $unrelated = Unit::factory()->create(['is_active' => true]);
        $user->units()->attach($unrelated->id, ['role' => 'staff', 'is_primary' => false]);
        Session::flush();

        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiPut("/api/units/{$a->id}", [
            'parent_id' => $unrelated->id,
        ], $token);

        $response->assertStatus(200);

        $this->assertSame($unrelated->id, $a->fresh()->parent_id);
    }

    /**
     * #949: the happy path is now "a unit with nothing left in it". The old
     * version deleted `createUserWithUnit()`'s own unit — which carries that
     * helper's person and its `user_units` row — so it pinned the contract that a
     * populated unit deletes cleanly. That contract is the defect.
     */
    public function test_user_can_delete_accessible_unit(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $target = Unit::create(['name' => 'Empty', 'parent_id' => $unit->id]);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiDelete("/api/units/{$target->id}", $token);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertDatabaseMissing('units', ['id' => $target->id]);
    }

    public function test_user_cannot_delete_unit_with_children(): void
    {
        ['unit' => $parent] = $this->createUserWithUnit(['organization']);
        $child = Unit::create(['name' => 'Child', 'parent_id' => $parent->id]);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiDelete("/api/units/{$parent->id}", $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Cannot delete unit with children.']);
    }

    // ==================== #949 step 5: API parity with the Livewire list ====================

    /**
     * Step 5, first half: the API was strictly weaker than the UI and failed
     * with an uncaught 500. `tickets_unit_fk` is RESTRICT, so the database
     * refused the delete and the exception escaped the controller. The UI
     * counts it and refuses with a reason.
     */
    public function test_user_cannot_delete_unit_with_tickets_returns_422_not_500(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $target = Unit::create(['name' => 'Ticketed', 'parent_id' => $unit->id]);
        Ticket::create([
            'ticket_code' => 'T-API-949',
            'subject' => 's',
            'content' => 'c',
            'status' => 'open',
            'priority' => 'normal',
            'unit_id' => $target->id,
        ]);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiDelete("/api/units/{$target->id}", $token);

        $response->assertStatus(422);
        $this->assertDatabaseHas('units', ['id' => $target->id]);
    }

    /**
     * Step 5, second half: the API ignored the six non-RESTRICT FKs entirely,
     * so the mobile client could strip staff the web UI would have refused.
     * Same guard, same answer as `UnitsIndexLivewireTest`.
     */
    public function test_user_cannot_delete_unit_with_personnel(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $target = Unit::create(['name' => 'Staffed', 'parent_id' => $unit->id]);
        $person = Person::factory()->create(['u_id' => $target->id]);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiDelete("/api/units/{$target->id}", $token);

        $response->assertStatus(422);
        $this->assertDatabaseHas('units', ['id' => $target->id]);
        // SET NULL would still leave the row — the column value is the contract.
        $this->assertDatabaseHas('persons', ['n_code' => $person->n_code, 'u_id' => $target->id]);
    }

    /**
     * Step 4 on the API surface: the refusal must be machine-readable, not
     * just prose. The counts are the whole value of the impact report, and a
     * client that can only read a sentence cannot show the user what a delete
     * is about to cost.
     */
    public function test_delete_refusal_reports_the_blocking_counts(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $target = Unit::create(['name' => 'Staffed', 'parent_id' => $unit->id]);
        Person::factory()->count(3)->create(['u_id' => $target->id]);
        Todo::factory()->count(2)->create(['unit_id' => $target->id]);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiDelete("/api/units/{$target->id}", $token);

        $response->assertStatus(422)
            ->assertJson([
                'message' => 'Cannot delete unit.',
                'blockers' => ['persons' => 3, 'todos' => 2],
            ]);
    }

    /**
     * #1791: the two RESTRICT FKs added by the disease/population feature are
     * now counted, so the API reports them instead of letting the delete fail
     * at the database and return a bare 422.
     */
    public function test_delete_refusal_reports_disease_and_population_blockers(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $target = Unit::create(['name' => 'Diseased', 'parent_id' => $unit->id]);
        DiseaseCase::factory()->create(['unit_id' => $target->id]);
        UnitPopulation::create([
            'unit_id' => $target->id,
            'year' => now()->year,
            'population' => 100,
        ]);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiDelete("/api/units/{$target->id}", $token);

        $response->assertStatus(422)
            ->assertJson([
                'message' => 'Cannot delete unit.',
                'blockers' => ['disease_cases' => 1, 'populations' => 1],
            ]);
    }

    /**
     * `uu_unit_fk` is CASCADE — the only one of the six that destroys the row
     * outright, so the mobile client could silently unassign an account that
     * the web UI now refuses to unassign.
     */
    public function test_user_cannot_delete_unit_with_accounts(): void
    {
        // The caller must be the account created by the helper, not
        // `User::first()`: Postgres seq scan has no ORDER BY and dead tuples
        // from earlier tests leave holes, so the second account below can come
        // first. A staff account holds no unit, which turned the expected 422
        // into a 403 (PHP 8.6 job, PR #2166).
        ['unit' => $unit, 'user' => $user] = $this->createUserWithUnit(['organization']);
        $target = Unit::create(['name' => 'Assigned', 'parent_id' => $unit->id]);
        $staff = User::factory()->create();
        DB::table('user_units')->insert([
            'user_id' => $staff->id,
            'unit_id' => $target->id,
            'role' => 'staff',
            'is_primary' => true,
        ]);
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiDelete("/api/units/{$target->id}", $token);

        $response->assertStatus(422);
        $this->assertDatabaseHas('units', ['id' => $target->id]);
        $this->assertDatabaseHas('user_units', ['user_id' => $staff->id, 'unit_id' => $target->id]);
    }

    /**
     * #1403 — a delete that fails inside `delete()` must not bump the access
     * cache versions. On beta the 422 below arrived with `unit_hierarchy` and
     * `gis` already incremented, so every later reader paid a cold recompute
     * for a hierarchy that never changed.
     */
    public function test_failed_delete_does_not_invalidate_access_caches(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $target = Unit::create(['name' => 'Empty', 'parent_id' => $unit->id]);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $cache = app(CacheInvalidationServiceInterface::class);
        $before = [$cache->getVersion('unit_hierarchy'), $cache->getVersion('gis')];

        // `impact()` already refuses every RESTRICT blocker before the delete, so
        // a plain Ticket row never reaches the catch. Force the throw from the
        // model event: it fires before any SQL, so the RefreshDatabase
        // transaction stays usable (a real 23503 poisons it with 25P02).
        Unit::deleting(fn () => throw new RuntimeException('forced delete failure'));

        $response = $this->apiDelete("/api/units/{$target->id}", $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Cannot delete unit.']);
        $this->assertDatabaseHas('units', ['id' => $target->id]);
        $this->assertSame($before, [
            $cache->getVersion('unit_hierarchy'),
            $cache->getVersion('gis'),
        ], 'a failed delete must not orphan the access caches (#1403)');
    }

    /**
     * #1403 success-path guard: the reorder must not silence the invalidation.
     * `assertGreaterThan`, not an exact delta — the observer inside delete() and
     * the explicit call both bump (two increments today, before and after the
     * fix), and that count is an implementation detail, not the contract.
     */
    public function test_successful_delete_still_invalidates_access_caches(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $target = Unit::create(['name' => 'Empty', 'parent_id' => $unit->id]);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $cache = app(CacheInvalidationServiceInterface::class);
        $before = [$cache->getVersion('unit_hierarchy'), $cache->getVersion('gis')];

        $response = $this->apiDelete("/api/units/{$target->id}", $token);

        $response->assertStatus(200)->assertJson(['success' => true]);
        $this->assertDatabaseMissing('units', ['id' => $target->id]);
        $this->assertGreaterThan($before[0], $cache->getVersion('unit_hierarchy'));
        $this->assertGreaterThan($before[1], $cache->getVersion('gis'));
    }

    public function test_pagination_per_page_is_limited(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);

        // Create additional units within the same scope
        for ($i = 0; $i < 150; $i++) {
            Unit::create([
                'name' => "Unit {$i}",
                'parent_id' => $unit->id,
            ]);
        }

        $user = User::first();
        $token = $this->createApiToken($user, ['units:read']);

        // Issue #894: over the cap is now a 422 rather than a silent clamp —
        // the `min(...)` stays as defence in depth, but the contract the client
        // sees is a validation error, matching `ReportDays` for `?days`.
        $this->apiGet('/api/units?per_page=1000', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        // The cap itself still succeeds and is still honoured.
        $response = $this->apiGet('/api/units?per_page=100', $token);

        $response->assertStatus(200);
        $this->assertEquals(100, $response->json('meta.per_page'));
        $this->assertCount(100, $response->json('data'));
    }

    /**
     * Issue #894: the test above asserts the upper bound only, never a row
     * count, which is how a one-sided clamp survived — `per_page=-1` is
     * truthy, reaches `limit(-1)`, and the query builder DROPS the clause, so
     * the SQL loses its LIMIT and returns all 151 units while still reporting a
     * plausible `meta.per_page`. `per_page=0` fell back to the model default via
     * paginate()'s `?:` and was silently accepted.
     *
     * The contract is now 422 for both, matching `ReportDays` for `?days`.
     */
    public function test_pagination_rejects_out_of_range_per_page(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);

        for ($i = 0; $i < 150; $i++) {
            Unit::create([
                'name' => "Unit {$i}",
                'parent_id' => $unit->id,
            ]);
        }

        $user = User::first();
        $token = $this->createApiToken($user, ['units:read']);

        $this->apiGet('/api/units?per_page=-1', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        $this->apiGet('/api/units?per_page=0', $token)->assertStatus(422);

        // Both bounds are 422 and no rows are silently dropped; a valid page is
        // still bounded.
        $ok = $this->apiGet('/api/units?per_page=20', $token);
        $ok->assertStatus(200);
        $this->assertCount(20, $ok->json('data'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidPerPageProvider(): array
    {
        return [
            'boolean true' => ['true'],
            'float' => ['1.5'],
            'quoted decimal' => ['"1.5"'],
            'zero' => ['0'],
            'negative' => ['-1'],
            'malformed string' => ['abc'],
            'scientific notation' => ['1e2'],
        ];
    }

    /**
     * T4 (#2211): units use the same strict `per_page` contract as tickets and
     * notifications, so a sloppy value is a 422 rather than a silent fallback.
     */
    #[DataProvider('invalidPerPageProvider')]
    public function test_pagination_rejects_non_strict_per_page(string $value): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);

        Unit::create(['name' => 'Child', 'parent_id' => $unit->id]);

        $user = User::first();
        $token = $this->createApiToken($user, ['units:read']);
        $countBefore = Unit::count();

        $this->apiGet('/api/units?per_page='.urlencode($value), $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        $this->assertSame($countBefore, Unit::count());
    }

    public function test_pagination_rejects_an_array_per_page(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        Unit::create(['name' => 'Child', 'parent_id' => $unit->id]);

        $user = User::first();
        $token = $this->createApiToken($user, ['units:read']);

        $this->apiGet('/api/units?per_page[]=1', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);
    }

    public function test_pagination_accepts_the_full_strict_integer_range(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);

        for ($i = 0; $i < 30; $i++) {
            Unit::create(['name' => "Child {$i}", 'parent_id' => $unit->id]);
        }

        $user = User::first();
        $token = $this->createApiToken($user, ['units:read']);

        $one = $this->apiGet('/api/units?per_page=1', $token)->assertOk();
        $this->assertSame(1, $one->json('meta.per_page'));
        $this->assertCount(1, $one->json('data'));
        $this->assertSame(31, $one->json('meta.total'));

        $hundred = $this->apiGet('/api/units?per_page=100', $token)->assertOk();
        $this->assertSame(100, $hundred->json('meta.per_page'));
        $this->assertCount(31, $hundred->json('data'));

        // Omitting the parameter still uses the endpoint default (15).
        $default = $this->apiGet('/api/units', $token)->assertOk();
        $this->assertSame(15, $default->json('meta.per_page'));
        $this->assertCount(15, $default->json('data'));
    }

    public function test_pagination_adds_links_without_changing_data_and_meta(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);

        for ($i = 0; $i < 30; $i++) {
            Unit::create(['name' => "Child {$i}", 'parent_id' => $unit->id]);
        }

        $user = User::first();
        $token = $this->createApiToken($user, ['units:read']);

        $response = $this->apiGet('/api/units?per_page=15&page=1', $token)->assertOk();

        $response->assertJsonStructure([
            'data',
            'links' => ['first', 'last', 'prev', 'next'],
            'meta' => ['current_page', 'last_page', 'per_page', 'total'],
        ]);

        $this->assertCount(15, $response->json('data'));
        $this->assertSame(1, $response->json('meta.current_page'));
        $this->assertSame(3, $response->json('meta.last_page'));
        $this->assertSame(15, $response->json('meta.per_page'));
        $this->assertSame(31, $response->json('meta.total'));

        $links = $response->json('links');
        $this->assertNull($links['prev']);
        $this->assertSame(1, (int) $this->queryValue($links['first'], 'page'));
        $this->assertSame(2, (int) $this->queryValue($links['next'], 'page'));
        $this->assertSame(3, (int) $this->queryValue($links['last'], 'page'));
        // Links keep the caller's window/filters so following one is safe.
        $this->assertSame('15', $this->queryValue($links['next'], 'per_page'));
    }

    public function test_pagination_links_are_correct_on_the_middle_and_last_pages(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);

        for ($i = 0; $i < 30; $i++) {
            Unit::create(['name' => "Child {$i}", 'parent_id' => $unit->id]);
        }

        $user = User::first();
        $token = $this->createApiToken($user, ['units:read']);

        $middle = $this->apiGet('/api/units?per_page=15&page=2', $token)->assertOk();
        $middle->assertJsonPath('meta.current_page', 2);
        $this->assertCount(15, $middle->json('data'));

        $middleLinks = $middle->json('links');
        $this->assertSame(1, (int) $this->queryValue($middleLinks['first'], 'page'));
        $this->assertSame(3, (int) $this->queryValue($middleLinks['last'], 'page'));
        $this->assertSame(1, (int) $this->queryValue($middleLinks['prev'], 'page'));
        $this->assertSame(3, (int) $this->queryValue($middleLinks['next'], 'page'));

        $last = $this->apiGet('/api/units?per_page=15&page=3', $token)->assertOk();
        $last->assertJsonPath('meta.current_page', 3);
        $this->assertCount(1, $last->json('data'));

        $lastLinks = $last->json('links');
        $this->assertSame(1, (int) $this->queryValue($lastLinks['first'], 'page'));
        $this->assertSame(3, (int) $this->queryValue($lastLinks['last'], 'page'));
        $this->assertSame(2, (int) $this->queryValue($lastLinks['prev'], 'page'));
        $this->assertNull($lastLinks['next']);
    }

    public function test_pagination_default_and_scope_are_unchanged(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);

        for ($i = 0; $i < 15; $i++) {
            Unit::create(['name' => "Visible {$i}", 'parent_id' => $unit->id]);
        }

        for ($i = 0; $i < 5; $i++) {
            Unit::create(['name' => "Hidden {$i}"]);
        }

        $user = User::first();
        $token = $this->createApiToken($user, ['units:read']);

        $default = $this->apiGet('/api/units', $token)->assertOk();
        $this->assertSame(15, $default->json('meta.per_page'));
        $this->assertSame(16, $default->json('meta.total'));
        $this->assertCount(15, $default->json('data'));

        // Pagination never widens the fail-closed unit scope.
        $pageTwo = $this->apiGet('/api/units?per_page=15&page=2', $token)->assertOk();
        $this->assertCount(1, $pageTwo->json('data'));

        $this->apiGet('/api/units?per_page=100', $token)
            ->assertOk()
            ->assertJsonPath('meta.per_page', 100);

        $this->apiGet('/api/units?per_page=101', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);
    }

    /**
     * Read the value of one query-string key from a pagination URL.
     */
    private function queryValue(?string $url, string $key): ?string
    {
        if ($url === null) {
            return null;
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return isset($query[$key]) ? (string) $query[$key] : null;
    }

    /**
     * #1658: `description` had no upper bound on either API write path. The cap
     * is 20000 characters (mirrors ticket content, #1652) — Laravel counts
     * characters (`mb_strlen`), not bytes.
     */
    private function seedRootUnitType(): void
    {
        DB::table('unit_types')->insert([
            'id' => UnitType::ROOT_ID,
            'name' => 'Test Type',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->resyncSequence('unit_types');
    }

    /**
     * Issue #1864: the root-privilege fixtures need parent/child TYPES, and
     * `units.unit_type_id` carries `units_type_fk` — a type id without a row
     * fails the insert. `seedRootUnitType()` only seeds id 1.
     */
    private function seedUnitTypes(): void
    {
        DB::table('unit_types')->insert([
            ['id' => 1, 'name' => 'Test Root', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Test University', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'name' => 'Test Deputy', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->resyncSequence('unit_types');
    }

    private function promoteToAdmin(User $user): void
    {
        Role::firstOrCreate(['name' => RoleGuard::ADMIN, 'guard_name' => 'web']);
        $user->assignRole(RoleGuard::ADMIN);
    }

    public function test_store_rejects_description_above_max_length(): void
    {
        $this->createUserWithUnit(['organization']);
        $this->seedRootUnitType();
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiPost('/api/units', [
            'name' => 'Unit-1658',
            'unit_type_id' => UnitType::ROOT_ID,
            'description' => str_repeat('ا', 20001),
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('description');

        $this->assertDatabaseMissing('units', ['name' => 'Unit-1658']);
    }

    public function test_update_rejects_description_above_max_length_and_keeps_old(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['description' => 'old']);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiPut("/api/units/{$unit->id}", [
            'description' => str_repeat('ا', 20001),
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('description');

        $this->assertDatabaseHas('units', ['id' => $unit->id, 'description' => 'old']);
    }

    public function test_store_accepts_description_at_exactly_max_length(): void
    {
        $this->createUserWithUnit(['organization']);
        $this->seedRootUnitType();
        $user = User::first();
        // Issue #1864: creating a root is admin-only.
        $this->promoteToAdmin($user);
        $token = $this->createApiToken($user, ['units:read', 'units:write']);
        $description = str_repeat('ا', 20000);

        $response = $this->apiPost('/api/units', [
            'name' => 'Unit-1658-CAP',
            'unit_type_id' => UnitType::ROOT_ID,
            'description' => $description,
        ], $token);

        // Proves `max` counts characters, not bytes.
        $response->assertStatus(201);

        $stored = Unit::where('name', 'Unit-1658-CAP')->value('description');
        $this->assertSame(20000, mb_strlen($stored));
    }

    // ==================== #1880: internal columns stay out of the payload ====================

    public function test_unit_list_does_not_expose_internal_columns(): void
    {
        $this->createUserWithUnit(['organization']);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read']);

        $item = $this->apiGet('/api/units', $token)
            ->assertOk()
            ->json('data.0');

        foreach (self::INTERNAL as $key) {
            $this->assertArrayNotHasKey($key, $item);
        }

        foreach (['id', 'name', 'region_id', 'parent_id', 'unit_type_id', 'lat', 'lng', 'description', 'boundary_id', 'is_active', 'can_receive_tickets', 'created_at', 'updated_at', 'unit_type'] as $key) {
            $this->assertArrayHasKey($key, $item);
        }
    }

    public function test_unit_show_does_not_expose_internal_columns(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read']);

        $data = $this->apiGet("/api/units/{$unit->id}", $token)
            ->assertOk()
            ->json('data');

        foreach (self::INTERNAL as $key) {
            $this->assertArrayNotHasKey($key, $data);
        }

        foreach (['id', 'name', 'region_id', 'parent_id', 'unit_type_id', 'lat', 'lng', 'description', 'boundary_id', 'is_active', 'can_receive_tickets', 'created_at', 'updated_at', 'unit_type', 'region', 'parent'] as $key) {
            $this->assertArrayHasKey($key, $data);
        }
    }

    public function test_unit_update_does_not_expose_internal_columns(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $user = User::first();
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiPut("/api/units/{$unit->id}", ['name' => 'Updated Unit'], $token)
            ->assertOk();

        $data = $response->json('data');
        foreach (self::INTERNAL as $key) {
            $this->assertArrayNotHasKey($key, $data);
        }

        $this->assertSame('Updated Unit', $data['name']);
        $this->assertArrayHasKey('is_active', $data);
    }

    public function test_unit_create_response_never_contains_internal_columns(): void
    {
        $this->createUserWithUnit(['organization']);
        $this->seedRootUnitType();
        $user = User::first();
        // Issue #1864: minting a root is admin-only.
        $this->promoteToAdmin($user);
        $token = $this->createApiToken($user, ['units:read', 'units:write']);

        $response = $this->apiPost('/api/units', [
            'name' => 'New Unit',
            'unit_type_id' => UnitType::ROOT_ID,
        ], $token);

        $response->assertStatus(201);
        foreach (self::INTERNAL as $key) {
            $this->assertArrayNotHasKey($key, $response->json('data'));
        }
        $this->assertSame('New Unit', $response->json('data.name'));
    }

    public function test_unit_column_allowlist_matches_the_schema_minus_internal_columns(): void
    {
        $expected = array_values(array_diff(Schema::getColumnListing('units'), self::INTERNAL));

        $this->assertEqualsCanonicalizing($expected, UnitController::UNIT_COLUMNS);
    }

    // ==================== #1864: root creation/move is admin-only ====================

    public function test_scoped_manager_cannot_create_root_unit(): void
    {
        $this->createUserWithUnit(['organization']);
        $this->seedRootUnitType();
        $token = $this->createApiToken(User::first(), ['units:read', 'units:write']);

        $this->apiPost('/api/units', [
            'name' => 'Root-1864',
            'unit_type_id' => UnitType::ROOT_ID,
        ], $token)->assertStatus(403);

        $this->assertDatabaseMissing('units', ['name' => 'Root-1864']);
    }

    /**
     * Issue #1864: having the root in your own unit scope must not stand in for
     * the admin role — the scope check and the root privilege answer different
     * questions.
     */
    public function test_scope_covering_the_root_does_not_replace_the_admin_role(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->seedRootUnitType();
        $unit->update(['unit_type_id' => UnitType::ROOT_ID]); // actor's own scope IS the root
        $token = $this->createApiToken(User::first(), ['units:read', 'units:write']);

        $this->apiPost('/api/units', [
            'name' => 'Root-1864-b',
            'unit_type_id' => UnitType::ROOT_ID,
        ], $token)->assertStatus(403);

        $this->assertDatabaseMissing('units', ['name' => 'Root-1864-b']);
    }

    public function test_scoped_manager_cannot_detach_root_typed_unit_to_root(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->seedUnitTypes();
        $parent = Unit::factory()->create(['unit_type_id' => 2]);
        $unit->update(['unit_type_id' => UnitType::ROOT_ID, 'parent_id' => $parent->id]);
        $token = $this->createApiToken(User::first(), ['units:read', 'units:write']);

        $this->apiPut("/api/units/{$unit->id}", ['parent_id' => null], $token)->assertStatus(403);

        $fresh = $unit->fresh();
        $this->assertSame($parent->id, $fresh->parent_id);
        $this->assertSame(UnitType::ROOT_ID, (int) $fresh->unit_type_id);
    }

    public function test_scoped_manager_cannot_change_type_to_root(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->seedUnitTypes();
        $parent = Unit::factory()->create(['unit_type_id' => 2]);
        $unit->update(['unit_type_id' => 3, 'parent_id' => $parent->id]);
        $token = $this->createApiToken(User::first(), ['units:read', 'units:write']);

        $this->apiPut("/api/units/{$unit->id}", [
            'unit_type_id' => UnitType::ROOT_ID,
            'parent_id' => null,
        ], $token)->assertStatus(403);

        $fresh = $unit->fresh();
        $this->assertSame($parent->id, $fresh->parent_id);
        $this->assertSame(3, (int) $fresh->unit_type_id);
    }

    /**
     * Covers both privileged shapes (type change + detach in one write) and the
     * idempotency exemption: re-submitting the stored root pair is a no-op
     * edit, not a new transition into the root.
     */
    public function test_admin_can_move_unit_to_root_and_re_submit_the_root_pair(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->seedUnitTypes();
        $parent = Unit::factory()->create(['unit_type_id' => 2]);
        $unit->update(['unit_type_id' => 3, 'parent_id' => $parent->id]);
        $this->promoteToAdmin($user);
        $token = $this->createApiToken($user, ['units:read', 'units:write']);
        $payload = ['unit_type_id' => UnitType::ROOT_ID, 'parent_id' => null];

        // (a) type change + detach in one write
        $this->apiPut("/api/units/{$unit->id}", $payload, $token)->assertOk();
        $this->assertNull($unit->fresh()->parent_id);

        // (b) re-submitting the stored root pair must not 403 (alreadyRoot exemption)
        $this->apiPut("/api/units/{$unit->id}", $payload, $token)->assertOk();
    }

    // ==================== #2111: region scope on unit write ====================

    /**
     * #2111: a unit may only be attributed to a region the caller's accessible
     * units already cover (data-derived set). These fixtures need real
     * `unit_types` + the 3→2 parent relationship, because the #1649 type rule
     * runs before the write.
     */
    private function seedRegionScopeFixture(): void
    {
        $this->seedUnitTypes();

        DB::table('unit_type_relationships')->insert([
            'child_unit_type_id' => 3,
            'allowed_parent_unit_type_id' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('regions')->insert([
            ['id' => 1, 'name' => 'Province A', 'type' => 'province', 'parent_id' => null, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'County A', 'type' => 'county', 'parent_id' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'name' => 'Province B', 'type' => 'province', 'parent_id' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->resyncSequence('regions');
        $this->resyncSequence('unit_type_relationships');
    }

    public function test_store_rejects_a_region_outside_the_accessible_scope(): void
    {
        $this->seedRegionScopeFixture();
        ['unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2, 'region_id' => 1]);
        $token = $this->createApiToken(User::first(), ['units:read', 'units:write']);

        $response = $this->apiPost('/api/units', [
            'name' => 'Out-of-scope-region',
            'unit_type_id' => 3,
            'parent_id' => $parent->id,
            'region_id' => 3, // foreign province
        ], $token);

        $response->assertStatus(403);
        $this->assertDatabaseMissing('units', ['name' => 'Out-of-scope-region']);
    }

    public function test_store_accepts_a_region_inside_the_accessible_scope(): void
    {
        $this->seedRegionScopeFixture();
        ['unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2, 'region_id' => 1]);
        $token = $this->createApiToken(User::first(), ['units:read', 'units:write']);

        $response = $this->apiPost('/api/units', [
            'name' => 'In-scope-region',
            'unit_type_id' => 3,
            'parent_id' => $parent->id,
            'region_id' => 1,
        ], $token);

        $response->assertStatus(201);
        $this->assertDatabaseHas('units', ['name' => 'In-scope-region', 'region_id' => 1]);
    }

    public function test_update_refuses_a_region_move_outside_the_scope(): void
    {
        $this->seedRegionScopeFixture();
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 2, 'region_id' => 1]);
        $legacy = Unit::create([
            'name' => 'Legacy-row', 'unit_type_id' => 3,
            'region_id' => 3, 'parent_id' => $unit->id,
        ]);
        $token = $this->createApiToken(User::first(), ['units:read', 'units:write']);

        // County A (2) is inside the caller's province but no accessible unit
        // sits in it, so the data-derived set does not contain it.
        $this->apiPut("/api/units/{$legacy->id}", ['region_id' => 2], $token)
            ->assertStatus(403);
        $this->assertSame(3, (int) $legacy->fresh()->region_id);

        // Re-submitting the STORED region is not an attribution change.
        $this->apiPut("/api/units/{$legacy->id}", [
            'name' => 'Legacy-row-edited',
            'region_id' => 3,
        ], $token)->assertOk();
        $this->assertDatabaseHas('units', [
            'id' => $legacy->id,
            'name' => 'Legacy-row-edited',
            'region_id' => 3,
        ]);
    }
}
