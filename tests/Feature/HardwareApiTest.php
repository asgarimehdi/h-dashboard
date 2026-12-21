<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\HardwareController;
use App\Models\Hardware;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccessService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(HardwareController::class);

class HardwareApiTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected $tId;

    protected $eId;

    protected $sId;

    protected $rId;

    protected function setUp(): void
    {
        parent::setUp();
        Session::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();

        $this->tId = DB::table('tahsils')->first()->id;
        $this->eId = DB::table('estekhdams')->first()->id;
        $this->sId = DB::table('semats')->first()->id;
        $this->rId = DB::table('radifs')->first()->id;
    }

    /**
     * Verify that /hardware redirects unauthenticated users to login.
     * Issue #216: guests must NOT see sensitive hardware data (regression #124
     * was intentionally reverted — the redirect is now the expected behavior).
     */
    public function test_hardware_page_loads_without_auth(): void
    {
        $response = $this->get('/hardware');
        $response->assertStatus(302); // redirect to /login
        $response->assertRedirect(route('login'));
    }

    public function test_unauthenticated_user_cannot_access_hardware(): void
    {
        $response = $this->getJson('/api/hardware');
        $response->assertStatus(401);
    }

    public function test_authenticated_user_can_list_hardware(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'PC-001', 'type' => 'desktop']);

        $token = $this->createApiToken($user, ['hardware:read']);
        $response = $this->apiGet('/api/hardware', $token);

        $response->assertStatus(200)
            ->assertJsonStructure(['data', 'meta']);
    }

    /**
     * Issue #2152: `search[]=x` reached the typed filter scope as an array and
     * raised a TypeError (500). It must be rejected as 422, like #1777.
     */
    public function test_list_rejects_array_search(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $token = $this->createApiToken($user, ['hardware:read']);

        $this->apiGet('/api/hardware?search[]=x', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('search');
    }

    /**
     * Issue #2152: `sort_dir[]=x` reached `strtolower()` as an array (500).
     */
    public function test_list_rejects_array_sort_dir(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $token = $this->createApiToken($user, ['hardware:read']);

        $this->apiGet('/api/hardware?sort_dir[]=x', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort_dir');
    }

    /**
     * Issue #2152: one array-valued filter (`type[]`) must be rejected as 422,
     * not reach the typed `filterType(?string)` scope.
     */
    public function test_list_rejects_array_type(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $token = $this->createApiToken($user, ['hardware:read']);

        $this->apiGet('/api/hardware?type[]=x', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');
    }

    /**
     * Issue #2152: a valid scalar filter is unchanged — the fix only rejects
     * array input, it does not alter the valid-request contract.
     */
    public function test_list_accepts_valid_search(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'PC-001', 'type' => 'desktop']);

        $token = $this->createApiToken($user, ['hardware:read']);
        $this->apiGet('/api/hardware?search=PC-001', $token)->assertStatus(200);
    }

    public function test_index_eager_loads_select_only_the_columns_the_response_uses(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'PC-NARROW', 'type' => 'desktop']);

        $token = $this->createApiToken($user, ['hardware:read']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->apiGet('/api/hardware', $token)->assertStatus(200);
        $log = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $personSql = $log->first(fn (string $sql): bool => str_starts_with($sql, 'select ')
            && str_contains($sql, ' from "persons"')
            && str_contains($sql, '"persons"."n_code" in'));
        $unitSql = $log->first(fn (string $sql): bool => str_starts_with($sql, 'select ')
            && str_contains($sql, ' from "units"')
            && str_contains($sql, '"units"."id" in'));

        $this->assertNotNull($personSql, 'person eager-load query not found');
        $this->assertNotNull($unitSql, 'unit eager-load query not found');

        preg_match('/^select (.+?) from "persons"/s', (string) $personSql, $pm);
        $personColumns = array_map(fn (string $c): string => trim($c, ' "'), explode(',', $pm[1]));
        sort($personColumns);
        $this->assertSame(['f_name', 'id', 'l_name', 'n_code', 'u_id'], $personColumns);

        preg_match('/^select (.+?) from "units"/s', (string) $unitSql, $um);
        $unitColumns = array_map(fn (string $c): string => trim($c, ' "'), explode(',', $um[1]));
        sort($unitColumns);
        $this->assertSame(['id', 'name'], $unitColumns);
    }

    public function test_index_person_payload_survives_narrowed_eager_load(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'PC-PERSON', 'type' => 'desktop']);

        $token = $this->createApiToken($user, ['hardware:read']);
        $this->apiGet('/api/hardware', $token)
            ->assertStatus(200)
            ->assertJsonPath('data.0.person.n_code', $person->n_code)
            ->assertJsonPath('data.0.person.name', trim($person->f_name.' '.$person->l_name))
            ->assertJsonPath('data.0.person.unit', $unit->name);
    }

    public function test_nullable_hardware_columns_serialize_as_null(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        $hardware = Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'PC-NULL']);

        $nullable = [
            'type', 'os', 'ip_valid', 'ip_local', 'mac', 'net_type', 'switch', 'port',
            'vlan', 'motherboard', 'cpu', 'ram', 'hdd', 'comments',
        ];

        $token = $this->createApiToken($user, ['hardware:read']);

        $list = $this->apiGet('/api/hardware', $token)->assertStatus(200);
        foreach ($nullable as $field) {
            $this->assertArrayHasKey($field, $list->json('data.0'));
            $this->assertNull($list->json("data.0.{$field}"), "List {$field} must serialize as null.");
        }

        $show = $this->apiGet("/api/hardware/{$hardware->id}", $token)->assertStatus(200);
        foreach ($nullable as $field) {
            $this->assertArrayHasKey($field, $show->json('data'));
            $this->assertNull($show->json("data.{$field}"), "Show {$field} must serialize as null.");
        }
    }

    public function test_user_can_create_hardware(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();

        $token = $this->createApiToken($user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost('/api/hardware', [
            'n_code' => $person->n_code,
            'pc_name' => 'New PC',
            'type' => 'laptop',
        ], $token);

        $response->assertStatus(201)
            ->assertJson(['success' => true])
            ->assertJsonPath('data.person.n_code', $person->n_code)
            ->assertJsonPath('data.person.unit', $unit->name);
        $this->assertDatabaseHas('hardwares', ['pc_name' => 'New PC']);
    }

    public function test_user_can_update_hardware_with_partial_fields(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        $hardware = Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'Original PC', 'cpu' => 'Intel i3', 'ram' => '8GB']);

        $token = $this->createApiToken($user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPut("/api/hardware/{$hardware->id}", [
            'cpu' => 'Intel i7',
            'ram' => '16GB',
        ], $token);

        $response->assertStatus(200);
        $this->assertDatabaseHas('hardwares', ['id' => $hardware->id, 'cpu' => 'Intel i7', 'ram' => '16GB', 'pc_name' => 'Original PC']);

        $response->assertJsonPath('data.person.n_code', $person->n_code)
            ->assertJsonPath('data.person.unit', $unit->name);
    }

    public function test_user_can_update_hardware_n_code(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        $hardware = Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'PC-001']);

        $person2 = Person::create([
            'n_code' => '1111111111',
            'f_name' => 'Test2',
            'l_name' => 'User2',
            't_id' => $this->tId,
            'e_id' => $this->eId,
            's_id' => $this->sId,
            'r_id' => $this->rId,
            'u_id' => $unit->id,
        ]);

        $token = $this->createApiToken($user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPut("/api/hardware/{$hardware->id}", [
            'n_code' => $person2->n_code,
        ], $token);

        $response = $this->apiPut("/api/hardware/{$hardware->id}", [
            'n_code' => $person2->n_code,
        ], $token);

        $response->assertStatus(200);
        $this->assertDatabaseHas('hardwares', ['id' => $hardware->id, 'n_code' => $person2->n_code]);
    }

    public function test_user_can_show_hardware(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        $hardware = Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'PC-001']);

        $token = $this->createApiToken($user, ['hardware:read']);
        $response = $this->apiGet("/api/hardware/{$hardware->id}", $token);

        $response->assertStatus(200)
            ->assertJson(['data' => ['pc_name' => 'PC-001']])
            ->assertJsonPath('data.person.n_code', $person->n_code)
            ->assertJsonPath('data.person.unit', $unit->name);
    }

    /**
     * F07: timestamps use the canonical `toISOString()` wire format — UTC,
     * `Z` suffix and microseconds — while `clean_at` stays date-only.
     */
    public function test_show_uses_canonical_timestamps_and_keeps_clean_at_date_only(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        $hardware = Hardware::create([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-F07-TIMESTAMPS',
            'clean_at' => '2026-02-08',
        ]);

        $token = $this->createApiToken($user, ['hardware:read']);
        $response = $this->apiGet("/api/hardware/{$hardware->id}", $token)->assertOk();

        $createdAt = (string) $response->json('data.created_at');
        $updatedAt = (string) $response->json('data.updated_at');

        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/',
            $createdAt,
        );
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/',
            $updatedAt,
        );
        $this->assertSame($hardware->created_at->toISOString(), $createdAt);
        $this->assertSame($hardware->updated_at->toISOString(), $updatedAt);

        $this->assertSame('2026-02-08', $response->json('data.clean_at'));
    }

    public function test_user_gets_404_for_hardware_outside_scope(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $otherUnit = Unit::factory()->create();
        $otherPerson = Person::factory()->create(['u_id' => $otherUnit->id]);
        $hardware = Hardware::create(['n_code' => $otherPerson->n_code, 'pc_name' => 'HIDDEN-PC']);

        $token = $this->createApiToken($user, ['hardware:read']);
        // API audit: out-of-scope reads answer 404, not 403.
        $this->apiGet("/api/hardware/{$hardware->id}", $token)->assertNotFound();
    }

    public function test_user_can_delete_hardware(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        $hardware = Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'PC-001']);

        $token = $this->createApiToken($user, ['hardware:read', 'hardware:write']);
        $response = $this->apiDelete("/api/hardware/{$hardware->id}", $token);

        $response->assertStatus(200);
        $this->assertDatabaseMissing('hardwares', ['id' => $hardware->id]);
    }

    public function test_destroy_returns_403_when_owner_person_is_missing(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $hardware = Hardware::create(['n_code' => '9999999999', 'pc_name' => 'ORPHAN-PC']);

        $token = $this->createApiToken($user, ['hardware:read', 'hardware:write']);
        $response = $this->apiDelete("/api/hardware/{$hardware->id}", $token);

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Hardware record not accessible.');
        $this->assertDatabaseHas('hardwares', ['id' => $hardware->id]);
    }

    /**
     * #2174: a non-numeric `{hardware}` segment must be rejected by the route
     * constraint (404), never reach implicit binding — PostgreSQL then fails the
     * bigint comparison with SQLSTATE 22P02 and the API answers 500.
     */
    public function test_non_numeric_hardware_id_returns_404_on_read_routes(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $token = $this->createApiToken($user, ['hardware:read']);

        // The literal `export` URL from the bug report.
        $this->apiGet('/api/hardware/export', $token)->assertNotFound();
        // 20 digits: passes `whereNumber` but overflows bigint (22003) — must also 404.
        $this->apiGet('/api/hardware/99999999999999999999', $token)->assertNotFound();
        // Numeric but missing: normal 404 from implicit binding.
        $this->apiGet('/api/hardware/999999999', $token)->assertNotFound();
    }

    public function test_non_numeric_hardware_id_returns_404_on_write_routes(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $token = $this->createApiToken($user, ['hardware:read', 'hardware:write']);

        $this->apiPut('/api/hardware/export', ['pc_name' => 'x'], $token)->assertNotFound();
        $this->apiPatch('/api/hardware/export', ['pc_name' => 'x'], $token)->assertNotFound();
        $this->apiDelete('/api/hardware/export', $token)->assertNotFound();
        $this->apiPut('/api/hardware/99999999999999999999', ['pc_name' => 'x'], $token)->assertNotFound();
        $this->apiDelete('/api/hardware/99999999999999999999', $token)->assertNotFound();
    }

    /**
     * Regression control: the new `{hardware}` constraint must not swallow the
     * sibling literal POST routes (`bulk-mark` / `bulk-delete`).
     */
    public function test_bulk_routes_still_resolve_with_hardware_constraint(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        $hardware = Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'BULK-001', 'mark' => false]);

        $token = $this->createApiToken($user, ['hardware:read', 'hardware:write']);

        $this->apiPost('/api/hardware/bulk-mark', ['ids' => [$hardware->id], 'mark' => true], $token)
            ->assertStatus(200);
        $this->assertDatabaseHas('hardwares', ['id' => $hardware->id, 'mark' => true]);

        $this->apiPost('/api/hardware/bulk-delete', ['ids' => [$hardware->id]], $token)
            ->assertStatus(200);
        $this->assertDatabaseMissing('hardwares', ['id' => $hardware->id]);
    }

    public function test_create_hardware_requires_n_code_and_pc_name(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);

        $token = $this->createApiToken($user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost('/api/hardware', [
            'type' => 'laptop',
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['n_code', 'pc_name']);
    }

    public function test_create_hardware_rejects_invalid_n_code(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);

        $token = $this->createApiToken($user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost('/api/hardware', [
            'n_code' => '9999999999',
            'pc_name' => 'PC-002',
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['n_code']);
    }

    public function test_stats_endpoint_returns_aggregated_data(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        $person2 = Person::create([
            'n_code' => '2222222222',
            'f_name' => 'Test2',
            'l_name' => 'User2',
            't_id' => $this->tId,
            'e_id' => $this->eId,
            's_id' => $this->sId,
            'r_id' => $this->rId,
            'u_id' => $unit->id,
        ]);

        Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'PC-001', 'type' => 'desktop', 'shutdown' => false]);
        Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'PC-002', 'type' => 'laptop', 'shutdown' => true]);
        Hardware::create(['n_code' => $person2->n_code, 'pc_name' => 'PC-003', 'type' => 'desktop', 'shutdown' => false]);

        $token = $this->createApiToken($user, ['hardware:read']);
        $response = $this->apiGet('/api/hardware/stats', $token);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'total' => 3,
                    'shutdown' => 1,
                    'by_type' => ['desktop' => 2, 'laptop' => 1],
                ],
            ]);
    }

    public function test_stats_endpoint_respects_organizational_scope(): void
    {
        // User A in Unit A
        ['user' => $userA, 'unit' => $unitA] = $this->createUserWithUnit(['manage_hardware']);
        $personA = Person::first();
        $personA2 = Person::create([
            'n_code' => '3333333333',
            'f_name' => 'Test3',
            'l_name' => 'User3',
            't_id' => $this->tId,
            'e_id' => $this->eId,
            's_id' => $this->sId,
            'r_id' => $this->rId,
            'u_id' => $unitA->id,
        ]);

        // User B in Unit B (different unit)
        $tId = DB::table('tahsils')->insertGetId(['name' => 'Test']);
        $eId = DB::table('estekhdams')->insertGetId(['name' => 'Test']);
        $sId = DB::table('semats')->insertGetId(['name' => 'Test']);
        $rId = DB::table('radifs')->insertGetId(['name' => 'Test']);

        $unitB = Unit::create(['name' => 'Unit B']);
        $nCodeB = (string) fake()->unique()->numerify('##########');
        $personB = Person::create([
            'n_code' => $nCodeB,
            'f_name' => 'TestB',
            'l_name' => 'UserB',
            't_id' => $tId,
            'e_id' => $eId,
            's_id' => $sId,
            'r_id' => $rId,
            'u_id' => $unitB->id,
        ]);
        $userB = User::create(['n_code' => $nCodeB, 'password' => Hash::make('password')]);
        $userB->units()->attach($unitB->id, ['role' => 'staff', 'is_primary' => true]);
        $userB->givePermissionTo('manage_hardware');

        // Create hardware for both units
        Hardware::create(['n_code' => $personA->n_code, 'pc_name' => 'PC-A1', 'type' => 'desktop', 'shutdown' => false]);
        Hardware::create(['n_code' => $personA2->n_code, 'pc_name' => 'PC-A2', 'type' => 'laptop', 'shutdown' => true]);
        Hardware::create(['n_code' => $personB->n_code, 'pc_name' => 'PC-B1', 'type' => 'server', 'shutdown' => false]);

        // User A should only see their unit's hardware (2 items) - set session to Unit A
        Session::put('current_unit_id', $unitA->id);
        $tokenA = $this->createApiToken($userA, ['hardware:read']);
        $responseA = $this->apiGet('/api/hardware/stats', $tokenA);
        $responseA->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'total' => 2,
                    'shutdown' => 1,
                    'by_type' => ['desktop' => 1, 'laptop' => 1],
                ],
            ]);

        // User B should only see their unit's hardware (1 item) - set session to Unit B
        Session::put('current_unit_id', $unitB->id);
        $tokenB = $this->createApiToken($userB, ['hardware:read']);
        $responseB = $this->apiGet('/api/hardware/stats', $tokenB);
        $responseB->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'total' => 1,
                    'shutdown' => 0,
                    'by_type' => ['server' => 1],
                ],
            ]);
    }

    /**
     * Issue #217: stats are cached, and a hardware write invalidates the cache
     * so subsequent reads reflect fresh data.
     */
    public function test_stats_cache_is_invalidated_on_write(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();

        // Use a single token with both abilities to avoid Sanctum caching
        // issues when switching between tokens for the same user.
        $token = $this->createApiToken($user, ['hardware:read', 'hardware:write']);

        // Initial state: 1 device
        Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'PC-CACHE-1', 'type' => 'desktop', 'shutdown' => false]);
        $this->apiGet('/api/hardware/stats', $token)
            ->assertJsonPath('data.total', 1);

        // Create a new device → cache must be invalidated
        $this->apiPost('/api/hardware', [
            'n_code' => $person->n_code,
            'pc_name' => 'PC-CACHE-2',
            'type' => 'laptop',
            'shutdown' => true,
        ], $token)->assertStatus(201);

        $this->apiGet('/api/hardware/stats', $token)
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.shutdown', 1);

        // Delete one → cache invalidated again
        $target = Hardware::where('pc_name', 'PC-CACHE-1')->first();
        $this->apiDelete("/api/hardware/{$target->id}", $token)
            ->assertStatus(200);

        $this->apiGet('/api/hardware/stats', $token)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.shutdown', 1);
    }

    public function test_hardware_validation_rules_store_requires_n_code_and_pc_name(): void
    {
        $controller = new HardwareController;
        $reflection = new \ReflectionMethod($controller, 'hardwareValidationRules');

        $storeRules = $reflection->invoke($controller, required: true);

        $this->assertArrayHasKey('n_code', $storeRules);
        $this->assertArrayHasKey('pc_name', $storeRules);
        $this->assertStringContainsString('required', $storeRules['n_code']);
        $this->assertStringContainsString('required', $storeRules['pc_name']);
        $this->assertArrayNotHasKey('shutdown', $storeRules);
    }

    public function test_hardware_validation_rules_update_uses_sometimes_and_includes_shutdown(): void
    {
        $controller = new HardwareController;
        $reflection = new \ReflectionMethod($controller, 'hardwareValidationRules');

        $updateRules = $reflection->invoke($controller, required: false, includeShutdown: true);

        $this->assertStringContainsString('sometimes|required', $updateRules['n_code']);
        $this->assertStringContainsString('sometimes|required', $updateRules['pc_name']);
        $this->assertArrayHasKey('shutdown', $updateRules);
        $this->assertEquals('boolean', $updateRules['shutdown']);
    }

    public function test_hardware_validation_rules_has_all_expected_fields(): void
    {
        $controller = new HardwareController;
        $reflection = new \ReflectionMethod($controller, 'hardwareValidationRules');

        $rules = $reflection->invoke($controller, required: true);

        $expectedFields = [
            'n_code', 'pc_name', 'type', 'os', 'ip_valid', 'ip_local', 'mac',
            'net_type', 'switch', 'port', 'vlan', 'motherboard', 'cpu', 'ram',
            'hdd', 'comments', 'mark', 'clean_at',
        ];

        foreach ($expectedFields as $field) {
            $this->assertArrayHasKey($field, $rules, "Missing rule for field: {$field}");
        }
    }

    /**
     * Issue #1015: `index()` joins `persons` on `n_code`, and `persons.n_code`
     * is UNIQUE, so each hardware row matches at most one person. Several
     * hardware sharing one person (the shape that repeats `hardwares.n_code`)
     * therefore cannot duplicate a page row — `distinct()` was never needed.
     * This pins the behaviour it was masking.
     */
    public function test_index_returns_unique_ids_when_many_hardware_share_a_person(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();

        foreach (['PC-001', 'PC-002', 'PC-003'] as $pcName) {
            Hardware::create(['n_code' => $person->n_code, 'pc_name' => $pcName, 'type' => 'desktop']);
        }

        $token = $this->createApiToken($user, ['hardware:read']);
        $response = $this->apiGet('/api/hardware', $token);

        $response->assertStatus(200);
        $ids = array_column($response->json('data'), 'id');
        $this->assertCount(3, $ids);
        $this->assertSame(
            count($ids),
            count(array_unique($ids)),
            'the hardware page returned duplicate ids — the persons join is no longer one-to-one',
        );
    }

    /**
     * Issue #1015: dropping `distinct()` must not move the paginator's total,
     * which is computed by `count(*)` (unaffected by `distinct` on `*`).
     */
    public function test_index_meta_total_is_consistent_with_the_paged_rows(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();

        for ($i = 1; $i <= 25; $i++) {
            Hardware::create(['n_code' => $person->n_code, 'pc_name' => sprintf('PC-%03d', $i), 'type' => 'desktop']);
        }

        $token = $this->createApiToken($user, ['hardware:read']);
        $response = $this->apiGet('/api/hardware?per_page=10', $token);

        $response->assertStatus(200)
            ->assertJsonPath('meta.total', 25)
            ->assertJsonPath('meta.per_page', 10);
        $this->assertCount(10, $response->json('data'));
    }

    /**
     * Issue #1015: this query is an authorization boundary. An empty scope
     * (`[]`) means "in scope of nothing", never "unrestricted" (AGENTS.md), so
     * the response must be empty even though a matching row exists.
     */
    public function test_index_is_fail_closed_when_the_scope_is_empty(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'PC-FAIL-OPEN-WOULD-LEAK', 'type' => 'desktop']);

        // Same actor, same row — ONLY the resolved scope differs.
        $this->swap(AccessService::class, new class extends AccessService
        {
            public function accessibleUnitIds(?User $user = null): array
            {
                return [];
            }
        });

        $token = $this->createApiToken($user, ['hardware:read']);
        $response = $this->apiGet('/api/hardware', $token);

        $response->assertStatus(200)
            ->assertJsonPath('meta.total', 0)
            ->assertJsonCount(0, 'data');
    }

    /**
     * Issue #1015: a hardware row whose owner lives in a unit outside the
     * caller's scope must not appear.
     */
    public function test_index_hides_hardware_from_an_out_of_scope_unit(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $personInScope = Person::first();
        Hardware::create(['n_code' => $personInScope->n_code, 'pc_name' => 'PC-IN-SCOPE', 'type' => 'desktop']);

        $otherUnit = Unit::factory()->create();
        $personOutOfScope = Person::factory()->create(['u_id' => $otherUnit->id]);
        Hardware::create(['n_code' => $personOutOfScope->n_code, 'pc_name' => 'PC-OUT-OF-SCOPE', 'type' => 'desktop']);

        $token = $this->createApiToken($user, ['hardware:read']);
        $response = $this->apiGet('/api/hardware', $token);

        $response->assertStatus(200)
            ->assertJsonPath('meta.total', 1);

        $names = array_column($response->json('data'), 'pc_name');
        $this->assertContains('PC-IN-SCOPE', $names);
        $this->assertNotContains('PC-OUT-OF-SCOPE', $names);
    }

    /**
     * #1658: `comments` had no upper bound on the API write path. The cap is
     * 20000 characters (mirrors ticket content, #1652) — Laravel counts
     * characters (`mb_strlen`), not bytes.
     */
    public function test_store_rejects_comments_above_max_length(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();

        $token = $this->createApiToken($user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost('/api/hardware', [
            'n_code' => $person->n_code,
            'pc_name' => 'PC-1658',
            'comments' => str_repeat('ا', 20001),
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('comments');

        $this->assertDatabaseMissing('hardwares', ['pc_name' => 'PC-1658']);
    }

    public function test_update_rejects_comments_above_max_length_and_keeps_old(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        $hardware = Hardware::create(['n_code' => $person->n_code, 'pc_name' => 'PC-1658-UPD', 'comments' => 'old']);

        $token = $this->createApiToken($user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPut("/api/hardware/{$hardware->id}", [
            'comments' => str_repeat('ا', 20001),
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('comments');

        $this->assertDatabaseHas('hardwares', ['id' => $hardware->id, 'comments' => 'old']);
    }

    public function test_store_accepts_comments_at_exactly_max_length(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);
        $person = Person::first();
        $comments = str_repeat('ا', 20000);

        $token = $this->createApiToken($user, ['hardware:read', 'hardware:write']);
        $response = $this->apiPost('/api/hardware', [
            'n_code' => $person->n_code,
            'pc_name' => 'PC-1658-CAP',
            'comments' => $comments,
        ], $token);

        // Proves `max` counts characters, not bytes: 20000 Persian letters are
        // ~40KB in UTF-8.
        $response->assertStatus(201);

        $stored = Hardware::where('pc_name', 'PC-1658-CAP')->value('comments');
        $this->assertSame(20000, mb_strlen($stored));
    }
}
