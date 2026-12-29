<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\GisController;
use App\Http\Requests\GisRequest;
use App\Http\Requests\UnitScopedRequest;
use App\Models\Hardware;
use App\Models\Person;
use App\Models\Ticket;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(GisController::class);

class GisApiTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Session::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    protected function createChildUnit(Unit $parent, string $name, float $lat, float $lng): Unit
    {
        return Unit::create([
            'name' => $name,
            'parent_id' => $parent->id,
            'lat' => $lat,
            'lng' => $lng,
        ]);
    }

    /**
     * Bulk-insert located child units under $parent.
     *
     * Raw inserts on purpose: 1,000+ factory rows would dominate the suite's
     * runtime, and the endpoints only need rows the scope CTE can find.
     *
     * @return array<int, int> child ids ascending
     */
    private function seedLocatedUnits(int $parentId, int $count): array
    {
        $now = now();
        $rows = [];

        for ($i = 1; $i <= $count; $i++) {
            $rows[] = [
                'name' => 'Located '.$i,
                'parent_id' => $parentId,
                'lat' => 36.5 + ($i / 100000),
                'lng' => 48.5 + ($i / 100000),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            Unit::insert($chunk);
        }

        return Unit::where('parent_id', $parentId)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * UnitFactory assigns random lat/lng that may fall outside the test bbox
     * (48-49E, 36-37N), hiding units/hardware/tickets from GIS responses.
     * Pin the user's unit inside the bbox after creation.
     *
     * @param  array<int, string>  $permissions
     */
    private function createBBoxUserWith(array $permissions = ['map']): array
    {
        $result = $this->createUserWithUnit($permissions);
        $result['unit']->update(['lat' => 36.669343, 'lng' => 48.47163]);

        return $result;
    }

    private function createBBoxUser(): array
    {
        return $this->createBBoxUserWith(['map']);
    }

    /**
     * Create a second user whose unit scope is identical to the first user's.
     *
     * @param  array<int, string>  $permissions
     */
    private function createSameUnitUser(Unit $unit, array $permissions): User
    {
        $person = Person::factory()->create(['u_id' => $unit->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->givePermissionTo($permissions);
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);
        Session::put('current_unit_id', $unit->id);

        return $user;
    }

    private function seedStatsData(Unit $unit, User $user): void
    {
        $person = Person::where('u_id', $unit->id)->firstOrFail();

        Hardware::create([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-STATS-001',
            'type' => 'laptop',
        ]);
        Ticket::create([
            'ticket_code' => 'TKT-STATS-001',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Stats ticket',
            'content' => 'Stats ticket',
            'priority' => 'normal',
            'status' => 'created',
        ]);
    }

    /** @test */
    public function test_unauthenticated_user_cannot_access_gis_apis(): void
    {
        $this->getJson('/api/gis/units')->assertStatus(401);
        $this->getJson('/api/gis/hardware')->assertStatus(401);
        $this->getJson('/api/gis/tickets')->assertStatus(401);
        $this->getJson('/api/gis/stats')->assertStatus(401);
        $this->getJson('/api/gis/clusters')->assertStatus(401);
    }

    /** @test */
    public function test_gis_units_returns_geojson_feature_collection(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUser();
        $this->createChildUnit($unit, 'Child Unit', 36.7, 48.5);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/units?bbox=48,36,49,37', $token);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'type', 'features' => [
                    '*' => ['type', 'id', 'geometry', 'properties'],
                ],
            ]);

        $this->assertEquals('FeatureCollection', $response->json('type'));
        $this->assertCount(2, $response->json('features'));
    }

    /** @test */
    public function test_gis_units_filters_by_bbox(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUser();
        $unit->update(['lat' => 36.669343, 'lng' => 48.47163]);
        $this->createChildUnit($unit, 'Child In BBox', 36.67, 48.48);
        $this->createChildUnit($unit, 'Child Out BBox', 38.0, 50.0); // clearly outside

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/units?bbox=48,36,49,37', $token);

        // Parent unit + Child In BBox = 2; Child Out BBox filtered out
        $features = $response->json('features');
        $this->assertCount(2, $features);
        $names = array_column(array_column($features, 'properties'), 'name');
        $this->assertContains($unit->name, $names);
        $this->assertContains('Child In BBox', $names);
    }

    /** @test */
    public function test_gis_hardware_returns_geojson_feature_collection(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'manage_hardware']);
        $person = Person::where('u_id', $unit->id)->first();

        Hardware::create([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-001',
            'type' => 'laptop',
            'cpu' => 'Intel i5',
            'ram' => '8GB',
        ]);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/hardware?bbox=48,36,49,37', $token);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'type', 'features' => [
                    '*' => ['type', 'id', 'geometry', 'properties'],
                ],
            ]);

        $this->assertEquals('FeatureCollection', $response->json('type'));
        $this->assertCount(1, $response->json('features'));
    }

    /** @test */
    public function test_gis_hardware_serializes_nullable_columns_and_integer_unit_id(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'manage_hardware']);
        $person = Person::where('u_id', $unit->id)->first();

        Hardware::create([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-NULL',
        ]);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/hardware?bbox=48,36,49,37', $token)->assertStatus(200);

        $properties = $response->json('features.0.properties');
        $this->assertIsArray($properties);

        foreach (['type', 'os', 'cpu', 'ram', 'hdd'] as $field) {
            $this->assertArrayHasKey($field, $properties);
            $this->assertNull($properties[$field], "{$field} must serialize as null.");
        }

        $this->assertIsInt($properties['unit']['id']);
        $this->assertSame($unit->id, $properties['unit']['id']);
    }

    /** @test */
    public function test_gis_hardware_filters_by_type(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'manage_hardware']);
        $person = Person::where('u_id', $unit->id)->first();

        Hardware::create([
            'n_code' => $person->n_code,
            'pc_name' => 'Laptop-001',
            'type' => 'laptop',
        ]);
        Hardware::create([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-001',
            'type' => 'desktop',
        ]);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/hardware?bbox=48,36,49,37&type=laptop', $token);

        $this->assertCount(1, $response->json('features'));
        $this->assertEquals('laptop', $response->json('features.0.properties.type'));
    }

    // === Issue #1811: array params are 422, not a TypeError 500 ===

    /** @test */
    public function test_gis_hardware_rejects_array_type(): void
    {
        ['user' => $user] = $this->createBBoxUserWith(['map', 'manage_hardware']);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/hardware?bbox=48,36,49,37&type[]=x', $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('type');
    }

    /** @test */
    public function test_gis_hardware_type_filter_keeps_the_raw_like_semantics(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'manage_hardware']);
        $person = Person::where('u_id', $unit->id)->first();

        Hardware::create([
            'n_code' => $person->n_code,
            'pc_name' => 'Laptop-001',
            'type' => 'laptop',
        ]);
        Hardware::create([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-001',
            'type' => 'desktop',
        ]);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/hardware?bbox=48,36,49,37&type=desktop', $token);

        // #1811: the inline LIKE is kept (no HardwareFilters alias mapping),
        // so `desktop` matches the stored `desktop` row verbatim.
        $this->assertCount(1, $response->json('features'));
        $this->assertEquals('desktop', $response->json('features.0.properties.type'));
    }

    // === Issue #2109: bounded, canonical filter values in the cache key ===

    /**
     * `type` is free text, so it is capped at the column's own width (255).
     * A longer value used to be accepted and written under its own cache key;
     * it must be a 422 that never reaches the cache, like every other bad
     * parameter (#1721).
     *
     * @test
     */
    public function test_gis_hardware_type_is_bounded_to_the_column_length(): void
    {
        ['user' => $user] = $this->createBBoxUserWith(['map', 'manage_hardware']);
        $token = $this->createApiToken($user, ['gis:read']);

        $this->apiGet('/api/gis/hardware?bbox=48,36,49,37&type='.str_repeat('a', 255), $token)
            ->assertOk();

        Cache::spy();
        Cache::shouldReceive('remember')->never();

        $this->apiGet('/api/gis/hardware?bbox=48,36,49,37&type='.str_repeat('a', 256), $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');
    }

    /**
     * The key must carry the same canonical `type` the `LIKE` uses. Today the
     * query normalises and the key does not, so `desktop  pc` and `desktop pc`
     * are two cache entries for one SQL query (#2109). Surrounding whitespace
     * never gets this far (TrimStrings), but the normaliser also collapses
     * internal runs — and that divergence is reachable.
     *
     * @test
     */
    public function test_gis_hardware_type_cache_key_uses_the_normalised_value(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'manage_hardware']);
        $person = Person::where('u_id', $unit->id)->firstOrFail();

        Hardware::create([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-001',
            'type' => 'desktop pc',
        ]);

        $token = $this->createApiToken($user, ['gis:read']);
        Cache::flush();

        $this->apiGet('/api/gis/hardware?bbox=48,36,49,37&type=desktop%20pc', $token)
            ->assertOk()
            ->assertJsonCount(1, 'features');

        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->apiGet('/api/gis/hardware?bbox=48,36,49,37&type=desktop%20%20pc', $token)
            ->assertOk()
            ->assertJsonCount(1, 'features');

        $sqls = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertFalse(
            collect($sqls)->contains(fn (string $sql) => str_contains($sql, 'from "hardwares"')),
            'A differently-spaced type rebuilt the hardware query instead of reusing the canonical cache entry.'
        );
    }

    /**
     * `priority` and `status` now share the ticket vocabulary with
     * `/api/tickets` instead of accepting any string and caching an empty
     * collection (#2109).
     *
     * @return array<string, array{string, string}>
     */
    public static function invalidTicketFilterSamples(): array
    {
        return [
            'priority outside the app vocabulary' => ['priority', 'high'],
            'unknown status' => ['status', 'bogus'],
        ];
    }

    /** @test */
    #[DataProvider('invalidTicketFilterSamples')]
    public function test_gis_tickets_rejects_values_outside_the_ticket_vocabulary(string $param, string $value): void
    {
        ['user' => $user] = $this->createBBoxUserWith(['map', 'view_all_tickets']);
        $token = $this->createApiToken($user, ['gis:read']);

        $this->apiGet("/api/gis/tickets?bbox=48,36,49,37&{$param}={$value}", $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors($param);
    }

    // === Issue #2080: shutdown/mark are validated and filtered ===

    /**
     * Four rows covering every shutdown/mark combination.
     *
     * @return array<string, array{string, string, list<string>}>
     */
    public static function booleanFilterCases(): array
    {
        return [
            'shutdown "1"' => ['shutdown', '1', ['PC-OFF', 'PC-OFF-MARK']],
            'shutdown "0"' => ['shutdown', '0', ['PC-ON', 'PC-MARK']],
            'shutdown "true" (hardware parity)' => ['shutdown', 'true', ['PC-OFF', 'PC-OFF-MARK']],
            'shutdown "false" (hardware parity)' => ['shutdown', 'false', ['PC-ON', 'PC-MARK']],
            'mark "1"' => ['mark', '1', ['PC-MARK', 'PC-OFF-MARK']],
            'mark "0"' => ['mark', '0', ['PC-ON', 'PC-OFF']],
            'mark "true" (hardware parity)' => ['mark', 'true', ['PC-MARK', 'PC-OFF-MARK']],
            'mark "false" (hardware parity)' => ['mark', 'false', ['PC-ON', 'PC-OFF']],
        ];
    }

    #[DataProvider('booleanFilterCases')]
    public function test_gis_hardware_filters_by_shutdown_and_mark(string $param, string $value, array $expected): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'manage_hardware']);
        $person = Person::where('u_id', $unit->id)->first();

        foreach ([
            'PC-ON' => [false, false],
            'PC-OFF' => [true, false],
            'PC-MARK' => [false, true],
            'PC-OFF-MARK' => [true, true],
        ] as $pcName => [$shutdown, $mark]) {
            Hardware::create([
                'n_code' => $person->n_code,
                'pc_name' => $pcName,
                'type' => 'laptop',
                'shutdown' => $shutdown,
                'mark' => $mark,
            ]);
        }

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet("/api/gis/hardware?bbox=48,36,49,37&{$param}={$value}", $token);

        $response->assertOk();
        $names = array_column(array_column($response->json('features'), 'properties'), 'pc_name');
        sort($expected);
        sort($names);
        $this->assertSame($expected, $names);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidBooleanSamples(): array
    {
        return [
            'shutdown maybe' => ['shutdown', 'maybe'],
            'shutdown on' => ['shutdown', 'on'],
            'mark maybe' => ['mark', 'maybe'],
            'mark yes' => ['mark', 'yes'],
        ];
    }

    #[DataProvider('invalidBooleanSamples')]
    public function test_gis_hardware_rejects_invalid_booleans(string $param, string $value): void
    {
        ['user' => $user] = $this->createBBoxUserWith(['map', 'manage_hardware']);

        $token = $this->createApiToken($user, ['gis:read']);
        $this->apiGet("/api/gis/hardware?bbox=48,36,49,37&{$param}={$value}", $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors($param);
    }

    /** @test */
    public function test_gis_hardware_rejects_an_array_boolean(): void
    {
        ['user' => $user] = $this->createBBoxUserWith(['map', 'manage_hardware']);

        $token = $this->createApiToken($user, ['gis:read']);
        $this->apiGet('/api/gis/hardware?bbox=48,36,49,37&mark[]=1', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('mark');
    }

    /**
     * A rejected boolean never reaches the cache — otherwise `shutdown=maybe`
     * would write the wrong payload under the `shutdown=false` key (#2080).
     *
     * @test
     */
    public function test_invalid_boolean_never_touches_the_cache(): void
    {
        ['user' => $user] = $this->createBBoxUserWith(['map', 'manage_hardware']);
        $token = $this->createApiToken($user, ['gis:read']);

        Cache::spy();
        Cache::shouldReceive('remember')->never();

        $this->apiGet('/api/gis/hardware?bbox=48,36,49,37&shutdown=maybe', $token)
            ->assertStatus(422);
    }

    /** @test */
    public function test_gis_tickets_returns_geojson_feature_collection(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'view_all_tickets']);
        Ticket::create([
            'ticket_code' => 'TKT-001',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Test Ticket',
            'content' => 'Test content',
            'priority' => 'normal',
            'status' => 'created',
        ]);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/tickets?bbox=48,36,49,37', $token);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'type', 'features' => [
                    '*' => ['type', 'id', 'geometry', 'properties'],
                ],
            ]);

        $this->assertEquals('FeatureCollection', $response->json('type'));
        $this->assertCount(1, $response->json('features'));
    }

    /** @test */
    public function test_gis_tickets_filters_by_priority_and_status(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'view_all_tickets']);

        Ticket::create([
            'ticket_code' => 'TKT-001',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Urgent Ticket',
            'content' => 'Test',
            'priority' => 'urgent',
            'status' => 'created',
        ]);
        Ticket::create([
            'ticket_code' => 'TKT-002',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Normal Ticket',
            'content' => 'Test',
            'priority' => 'normal',
            'status' => 'created',
        ]);
        Ticket::create([
            'ticket_code' => 'TKT-003',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Completed Ticket',
            'content' => 'Test',
            'priority' => 'normal',
            'status' => 'completed',
        ]);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/tickets?bbox=48,36,49,37&priority=urgent', $token);

        $this->assertCount(1, $response->json('features'));
        $this->assertEquals('urgent', $response->json('features.0.properties.priority'));

        // Test status filter
        $response = $this->apiGet('/api/gis/tickets?bbox=48,36,49,37&status=completed', $token);

        $this->assertCount(1, $response->json('features'));
        $this->assertEquals('completed', $response->json('features.0.properties.status'));
    }

    // === Issue #1811: array params are 422, not a silently coerced 200 ===

    /** @test */
    public function test_gis_tickets_rejects_array_priority(): void
    {
        ['user' => $user] = $this->createBBoxUserWith(['map', 'view_all_tickets']);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/tickets?bbox=48,36,49,37&priority[]=x', $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('priority');
    }

    /** @test */
    public function test_gis_tickets_rejects_array_status(): void
    {
        ['user' => $user] = $this->createBBoxUserWith(['map', 'view_all_tickets']);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/tickets?bbox=48,36,49,37&status[]=x', $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    /**
     * The GIS ticket layer serializes 6 fields only — the ticket body
     * (`content`) must never be hydrated into the response.
     *
     * @test
     */
    public function test_gis_tickets_response_omits_the_content_column(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'view_all_tickets']);
        $marker = 'SECRET-TICKET-BODY-MARKER';
        Ticket::create([
            'ticket_code' => 'TKT-LONG',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Long Content Ticket',
            'content' => str_repeat('متن بلند تیکت '.$marker.' ', 400),
            'priority' => 'normal',
            'status' => 'created',
        ]);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/tickets?bbox=48,36,49,37', $token);

        $response->assertStatus(200);

        $properties = $response->json('features.0.properties');
        $this->assertIsArray($properties);
        $this->assertCount(6, $properties);
        $this->assertEqualsCanonicalizing(
            ['id', 'ticket_code', 'title', 'priority', 'status', 'unit'],
            array_keys($properties)
        );

        $response->assertJsonMissingPath('features.0.properties.content');
        $this->assertStringNotContainsString($marker, $response->getContent());
    }

    /**
     * #1743: authorized callers keep the exact payload they had — the fix only
     * narrows WHO may read it, never what it contains.
     *
     * @test
     */
    public function test_gis_data_payloads_are_unchanged_for_authorized_callers(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'manage_hardware', 'view_all_tickets']);
        $person = Person::where('u_id', $unit->id)->first();

        Hardware::create([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-001',
            'type' => 'laptop',
        ]);
        Ticket::create([
            'ticket_code' => 'TKT-001',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Test Ticket',
            'content' => 'x',
            'priority' => 'normal',
            'status' => 'created',
        ]);

        $token = $this->createApiToken($user, $user->getApiTokenAbilities());

        $this->apiGet('/api/gis/hardware?bbox=48,36,49,37', $token)
            ->assertOk()
            ->assertJsonPath('features.0.properties.pc_name', 'PC-001')
            ->assertJsonPath('features.0.properties.person.n_code', $person->n_code);

        $this->apiGet('/api/gis/tickets?bbox=48,36,49,37', $token)
            ->assertOk()
            ->assertJsonPath('features.0.properties.title', 'Test Ticket');
    }

    /**
     * #1743 Step-3 verdict pin: `/gis/tickets` and `/api/tickets` must return the
     * same rows for the same caller — `Api\TicketController::index()` has no
     * permission-based assignment scoping, so GIS must not invent one.
     *
     * @test
     */
    public function test_gis_tickets_matches_the_tickets_api_scope(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'view_assigned_tickets']);
        $token = $this->createApiToken($user, $user->getApiTokenAbilities());

        foreach (['TKT-A', 'TKT-B'] as $code) {
            Ticket::create([
                'ticket_code' => $code,
                'user_id' => $user->id,
                'unit_id' => $unit->id,
                'subject' => $code,
                'content' => 'x',
                'priority' => 'normal',
                'status' => 'created',
            ]);
        }

        $gisIds = collect($this->apiGet('/api/gis/tickets?bbox=48,36,49,37', $token)->json('features'))
            ->pluck('id')->sort()->values()->all();
        $apiIds = collect($this->apiGet('/api/tickets', $token)->json('data'))
            ->pluck('id')->sort()->values()->all();

        $this->assertCount(2, $gisIds);
        $this->assertSame($apiIds, $gisIds);
    }

    /**
     * #1964: when the layer is truncated at 1000 rows, the kept subset must be
     * the lowest ids — the same subset on every call, not an arbitrary slice.
     *
     * @test
     */
    public function test_gis_units_truncation_keeps_the_lowest_ids_deterministically(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUser();
        $childIds = $this->seedLocatedUnits($unit->id, 1004); // 1005 located units in scope
        $allIds = array_merge([(int) $unit->id], $childIds);
        sort($allIds);
        $expected = array_slice($allIds, 0, 1000);

        $token = $this->createApiToken($user, ['gis:read']);

        // No bbox: the spatial filter is a no-op and every located unit is in scope.
        $first = array_map('intval', collect(
            $this->apiGet('/api/gis/units', $token)->assertOk()->json('features')
        )->pluck('id')->all());

        Cache::flush(); // without this the second call is served from cache and proves nothing

        $second = array_map('intval', collect(
            $this->apiGet('/api/gis/units', $token)->assertOk()->json('features')
        )->pluck('id')->all());

        $this->assertCount(1000, $first);
        $this->assertSame($expected, $first);
        $this->assertSame($first, $second);
        $this->assertNotContains($allIds[1000], $first);
    }

    /**
     * @test
     */
    public function test_gis_hardware_truncation_keeps_the_lowest_ids_deterministically(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'manage_hardware']);
        $person = Person::where('u_id', $unit->id)->firstOrFail();

        $now = now();
        $rows = [];
        for ($i = 1; $i <= 1001; $i++) {
            $rows[] = [
                'n_code' => $person->n_code,
                'pc_name' => "PC-{$i}",
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('hardwares')->insert($chunk);
        }

        $expected = DB::table('hardwares')
            ->where('n_code', $person->n_code)
            ->orderBy('id')
            ->limit(1000)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $token = $this->createApiToken($user, ['gis:read']);

        $first = array_map('intval', collect(
            $this->apiGet('/api/gis/hardware', $token)->assertOk()->json('features')
        )->pluck('id')->all());

        Cache::flush();

        $second = array_map('intval', collect(
            $this->apiGet('/api/gis/hardware', $token)->assertOk()->json('features')
        )->pluck('id')->all());

        $this->assertCount(1000, $first);
        $this->assertSame($expected, $first);
        $this->assertSame($first, $second);
        $this->assertNotContains((int) DB::table('hardwares')->max('id'), $first);
    }

    /**
     * @test
     */
    public function test_gis_tickets_truncation_keeps_the_lowest_ids_deterministically(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'view_all_tickets']);

        $now = now();
        $rows = [];
        for ($i = 1; $i <= 1001; $i++) {
            $rows[] = [
                'ticket_code' => "TKT-{$i}",
                'user_id' => $user->id,
                'unit_id' => $unit->id,
                'subject' => "T-{$i}",
                'content' => 'x',
                'priority' => 'normal',
                'status' => 'created',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('tickets')->insert($chunk);
        }

        $expected = DB::table('tickets')
            ->where('unit_id', $unit->id)
            ->orderBy('id')
            ->limit(1000)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $token = $this->createApiToken($user, ['gis:read']);

        $first = array_map('intval', collect(
            $this->apiGet('/api/gis/tickets', $token)->assertOk()->json('features')
        )->pluck('id')->all());

        Cache::flush();

        $second = array_map('intval', collect(
            $this->apiGet('/api/gis/tickets', $token)->assertOk()->json('features')
        )->pluck('id')->all());

        $this->assertCount(1000, $first);
        $this->assertSame($expected, $first);
        $this->assertSame($first, $second);
        $this->assertNotContains((int) DB::table('tickets')->max('id'), $first);
    }

    /**
     * Structural guard: the truncation must be ordered on the driving table's
     * unique id, so a future refactor cannot silently drop the tie-breaker.
     *
     * @test
     */
    public function test_gis_truncated_queries_carry_an_order_by_on_the_driving_table(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'manage_hardware', 'view_all_tickets']);
        $person = Person::where('u_id', $unit->id)->firstOrFail();

        Hardware::create([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-ORDER',
        ]);
        Ticket::create([
            'ticket_code' => 'TKT-ORDER',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Order By',
            'content' => 'x',
            'priority' => 'normal',
            'status' => 'created',
        ]);

        $token = $this->createApiToken($user, ['gis:read']);

        DB::enableQueryLog();
        foreach ([
            ['/api/gis/units', 'order by "units"."id" asc'],
            ['/api/gis/hardware', 'order by "hardwares"."id" asc'],
            ['/api/gis/tickets', 'order by "tickets"."id" asc'],
        ] as [$uri, $needle]) {
            Cache::flush();
            DB::flushQueryLog();

            $this->apiGet($uri, $token)->assertOk();

            $sqls = array_column(DB::getQueryLog(), 'query');
            $this->assertTrue(
                collect($sqls)->contains(fn (string $sql) => str_contains($sql, $needle)),
                "{$uri} lacks `{$needle}`"
            );
        }
        DB::disableQueryLog();
    }

    /** @test */
    public function test_gis_stats_returns_counts(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'manage_hardware', 'view_all_tickets']);
        $this->createChildUnit($unit, 'Child Unit', 36.67, 48.48);
        $person = Person::where('u_id', $unit->id)->first();

        Hardware::create([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-001',
            'type' => 'laptop',
        ]);
        Ticket::create([
            'ticket_code' => 'TKT-001',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Test',
            'content' => 'Test',
            'priority' => 'normal',
            'status' => 'created',
        ]);
        Ticket::create([
            'ticket_code' => 'TKT-002',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Test 2',
            'content' => 'Test',
            'priority' => 'normal',
            'status' => 'completed',
        ]);
        // #1728: a rejected ticket is closed, so it must not inflate the count.
        Ticket::create([
            'ticket_code' => 'TKT-003',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Test 3',
            'content' => 'Test',
            'priority' => 'normal',
            'status' => 'rejected',
        ]);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/stats?bbox=48,36,49,37', $token);

        $response->assertStatus(200)
            ->assertJsonStructure(['units', 'hardware', 'open_tickets']);

        $this->assertEquals(2, $response->json('units'));
        $this->assertEquals(1, $response->json('hardware'));
        $this->assertEquals(1, $response->json('open_tickets')); // #1728: only open (not completed/rejected)
    }

    /**
     * #2469: a tight bbox around one named unit must not turn the aggregate
     * into a per-unit hardware/ticket count for a map-only token.
     *
     * @test
     */
    public function test_gis_stats_pinpoint_bbox_suppresses_data_counts_for_map_only_user(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map']);
        $this->seedStatsData($unit, $user);
        $token = $this->createApiToken($user, ['gis:read']);

        $response = $this->apiGet('/api/gis/stats?bbox=48.4716,36.6693,48.4717,36.6694', $token);

        $response->assertOk();
        $payload = $response->json();
        $this->assertSame(1, $payload['units']);
        $this->assertArrayHasKey('hardware', $payload);
        $this->assertNull($payload['hardware']);
        $this->assertArrayHasKey('open_tickets', $payload);
        $this->assertNull($payload['open_tickets']);
    }

    /**
     * #2469: same pinpoint viewport, `bw`-only token — `units` remains, counts null.
     *
     * @test
     */
    public function test_gis_stats_pinpoint_bbox_suppresses_data_counts_for_bw_only_user(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['bw']);
        $this->seedStatsData($unit, $user);
        $token = $this->createApiToken($user, ['gis:read']);

        $response = $this->apiGet('/api/gis/stats?bbox=48.4716,36.6693,48.4717,36.6694', $token);

        $response->assertOk();
        $payload = $response->json();
        $this->assertSame(1, $payload['units']);
        $this->assertArrayHasKey('hardware', $payload);
        $this->assertNull($payload['hardware']);
        $this->assertArrayHasKey('open_tickets', $payload);
        $this->assertNull($payload['open_tickets']);
    }

    /** @test */
    public function test_gis_stats_manage_hardware_only_sees_hardware_count(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'manage_hardware']);
        $this->seedStatsData($unit, $user);
        $token = $this->createApiToken($user, ['gis:read']);

        $response = $this->apiGet('/api/gis/stats?bbox=48,36,49,37', $token);

        $response->assertOk();
        $payload = $response->json();
        $this->assertSame(1, $payload['units']);
        $this->assertSame(1, $payload['hardware']);
        $this->assertArrayHasKey('open_tickets', $payload);
        $this->assertNull($payload['open_tickets']);
    }

    /** @test */
    #[DataProvider('ticketPermissionProvider')]
    public function test_gis_stats_ticket_permission_only_sees_open_ticket_count(string $permission): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['map', $permission]);
        $this->seedStatsData($unit, $user);
        $token = $this->createApiToken($user, ['gis:read']);

        $response = $this->apiGet('/api/gis/stats?bbox=48,36,49,37', $token);

        $response->assertOk();
        $payload = $response->json();
        $this->assertSame(1, $payload['units']);
        $this->assertArrayHasKey('hardware', $payload);
        $this->assertNull($payload['hardware']);
        $this->assertSame(1, $payload['open_tickets']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function ticketPermissionProvider(): array
    {
        return [
            'view_assigned_tickets' => ['view_assigned_tickets'],
            'view_all_tickets' => ['view_all_tickets'],
        ];
    }

    /**
     * #2469: the cache entry is shared by scope+bbox, so permission filtering
     * must happen after Cache::remember in both request orders.
     *
     * @test
     */
    #[DataProvider('cacheOrderProvider')]
    public function test_gis_stats_cache_does_not_leak_counts_between_permission_levels(bool $authorizedFirst): void
    {
        ['user' => $authorized, 'unit' => $unit] = $this->createBBoxUserWith(['map', 'manage_hardware', 'view_all_tickets']);
        $restricted = $this->createSameUnitUser($unit, ['map']);
        $this->seedStatsData($unit, $authorized);

        $authorizedToken = $this->createApiToken($authorized, ['gis:read']);
        $restrictedToken = $this->createApiToken($restricted, ['gis:read']);
        $url = '/api/gis/stats?bbox=48.4716,36.6693,48.4717,36.6694';

        $first = $this->apiGet($url, $authorizedFirst ? $authorizedToken : $restrictedToken);
        $second = $this->apiGet($url, $authorizedFirst ? $restrictedToken : $authorizedToken);
        $authorizedResponse = $authorizedFirst ? $first : $second;
        $restrictedResponse = $authorizedFirst ? $second : $first;

        $authorizedResponse->assertOk();
        $this->assertSame(1, $authorizedResponse->json('units'));
        $this->assertSame(1, $authorizedResponse->json('hardware'));
        $this->assertSame(1, $authorizedResponse->json('open_tickets'));

        $restrictedResponse->assertOk();
        $restrictedPayload = $restrictedResponse->json();
        $this->assertSame(1, $restrictedPayload['units']);
        $this->assertArrayHasKey('hardware', $restrictedPayload);
        $this->assertNull($restrictedPayload['hardware']);
        $this->assertArrayHasKey('open_tickets', $restrictedPayload);
        $this->assertNull($restrictedPayload['open_tickets']);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function cacheOrderProvider(): array
    {
        return [
            'authorized then map-only' => [true],
            'map-only then authorized' => [false],
        ];
    }

    /** @test */
    public function test_gis_clusters_returns_clustered_data(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUser();
        $this->createChildUnit($unit, 'Cluster Unit 1', 36.669, 48.471);
        $this->createChildUnit($unit, 'Cluster Unit 2', 36.670, 48.472);
        $this->createChildUnit($unit, 'Cluster Unit 3', 37.0, 49.0); // far away

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/clusters?zoom=10&bbox=48,36,49,37', $token);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'type', 'features' => [
                    '*' => ['type', 'geometry', 'properties' => ['count']],
                ],
            ]);

        $this->assertEquals('FeatureCollection', $response->json('type'));
        // At least one cluster in the bbox (all parent units cluster together at low zoom)
        $this->assertGreaterThan(0, count($response->json('features')));
    }

    /**
     * #1805: a zoom the grid maths cannot survive. `-2000` underflows pow() to
     * 0.0, so `0.5 / 0.0` throws DivisionByZeroError; `-1023` overflows the
     * quotient to INF, which `sprintf('%f')` writes into the raw SQL. `-5`
     * returns 200 today — this pins the 0..22 contract instead. `23` pins
     * `max:22` exactly, and `abc` proves validation runs before the
     * controller's `(int)` cast.
     *
     * @return array<string, array{string}>
     */
    public static function invalidZoomSamples(): array
    {
        return [
            'division-by-zero band' => ['-2000'],
            'INF-in-SQL band' => ['-1023'],
            'ordinary negative' => ['-5'],
            'above the Leaflet max' => ['23'],
            'not an integer' => ['abc'],
        ];
    }

    /** @test */
    #[DataProvider('invalidZoomSamples')]
    public function test_gis_clusters_rejects_invalid_zoom(string $zoom): void
    {
        ['user' => $user] = $this->createBBoxUser();
        $token = $this->createApiToken($user, ['gis:read']);

        $this->apiGet("/api/gis/clusters?zoom={$zoom}&bbox=48,36,49,37", $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('zoom');
    }

    /** @test */
    public function test_gis_clusters_accepts_the_zoom_boundaries(): void
    {
        ['user' => $user] = $this->createBBoxUser();
        $token = $this->createApiToken($user, ['gis:read']);

        foreach ([0, 22] as $zoom) {
            $this->apiGet("/api/gis/clusters?zoom={$zoom}&bbox=48,36,49,37", $token)
                ->assertStatus(200)
                ->assertJsonPath('type', 'FeatureCollection');
        }
    }

    /** @test */
    public function test_gis_clusters_defaults_to_zoom_ten(): void
    {
        ['user' => $user] = $this->createBBoxUser();
        $token = $this->createApiToken($user, ['gis:read']);

        $this->apiGet('/api/gis/clusters?bbox=48,36,49,37', $token)
            ->assertStatus(200)
            ->assertJsonPath('type', 'FeatureCollection');
    }

    /**
     * #1721 precedent: a rejected request must never reach the cache.
     *
     * @test
     */
    public function test_invalid_zoom_never_touches_the_cache(): void
    {
        ['user' => $user] = $this->createBBoxUser();
        $token = $this->createApiToken($user, ['gis:read']);

        Cache::spy();
        Cache::shouldReceive('remember')->never();

        $this->apiGet('/api/gis/clusters?zoom=-2000&bbox=48,36,49,37', $token)
            ->assertStatus(422);
    }

    /** @test */
    public function test_gis_apis_respect_accessible_units(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUser();
        $unit->update(['name' => 'Unit A', 'lat' => 36.669, 'lng' => 48.471]);
        $this->createChildUnit($unit, 'Unit A Child', 36.67, 48.48);

        // Create another unit not accessible to user
        $unitB = Unit::create(['name' => 'Unit B', 'lat' => 36.7, 'lng' => 48.5]);
        Person::factory()->create(['u_id' => $unitB->id]);
        Hardware::create([
            'n_code' => (string) fake()->unique()->numerify('##########'),
            'pc_name' => 'PC-B',
            'type' => 'laptop',
        ]);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/units?bbox=48,36,49,37', $token);

        // Should only see Unit A and its child, not Unit B
        $features = $response->json('features');
        $this->assertCount(2, $response->json('features'));
        $names = array_column($features, 'properties.name');
        $this->assertNotContains('Unit B', $names);
    }

    /** @test */
    public function test_gis_cache_key_is_independent_of_accessible_ids_order(): void
    {
        $controller = $this->app->make(GisController::class);

        $method = new \ReflectionMethod($controller, 'gisCacheKey');
        $method->setAccessible(true);

        $key1 = $method->invoke($controller, 'units', [3, 1, 2], 'bbox');
        $key2 = $method->invoke($controller, 'units', [1, 2, 3], 'bbox');
        $key3 = $method->invoke($controller, 'units', [2, 3, 1], 'bbox');

        $this->assertSame($key1, $key2);
        $this->assertSame($key1, $key3);
    }

    /**
     * Every shape a client can get wrong: part count, non-numeric parts,
     * reversed axes, a degenerate box, and out-of-range coordinates.
     *
     * @return array<string, array{string}>
     */
    public static function malformedBboxSamples(): array
    {
        return [
            'three parts' => ['48,36,49'],
            'five parts' => ['48,36,49,37,5'],
            'non numeric' => ['abc,def,ghi,jkl'],
            'partially non numeric' => ['48,36,abc,37'],
            'reversed lon' => ['49,36,48,37'],
            'reversed lat' => ['48,37,49,36'],
            'degenerate' => ['48,36,48,37'],
            'out of range lon' => ['-181,36,49,37'],
            'out of range lat' => ['48,-91,49,37'],
        ];
    }

    /**
     * #1721: a malformed viewport used to be a silent 200 — full data for a
     * 3/5-part box, empty data for a non-numeric 4-part box. It must be a 422
     * on every GIS endpoint, not an ignored filter.
     */
    #[DataProvider('malformedBboxSamples')]
    public function test_every_gis_endpoint_rejects_a_malformed_bbox(string $bbox): void
    {
        ['user' => $user] = $this->createBBoxUserWith(['map', 'manage_hardware', 'view_all_tickets']);
        $token = $this->createApiToken($user, ['gis:read']);

        foreach (['units', 'hardware', 'tickets', 'stats', 'clusters'] as $endpoint) {
            $this->apiGet("/api/gis/{$endpoint}?bbox=".urlencode($bbox), $token)
                ->assertStatus(422)
                ->assertJsonValidationErrors('bbox');
        }
    }

    /**
     * An array bbox used to reach `explode(',', array)` and 500 (#1721).
     *
     * @test
     */
    public function test_gis_rejects_an_array_bbox_instead_of_500(): void
    {
        ['user' => $user] = $this->createBBoxUser();
        $token = $this->createApiToken($user, ['gis:read']);

        $this->apiGet('/api/gis/units?bbox[]=1', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('bbox');
    }

    /**
     * An empty bbox means "no viewport", not "invalid viewport" (#1721).
     *
     * @test
     */
    public function test_gis_treats_an_empty_bbox_as_absent(): void
    {
        ['user' => $user] = $this->createBBoxUser();
        $token = $this->createApiToken($user, ['gis:read']);

        $this->apiGet('/api/gis/units?bbox=', $token)->assertStatus(200);
    }

    /**
     * A rejected viewport never reaches the cache, so it cannot write an
     * unfiltered payload under any key (#1721).
     *
     * @test
     */
    public function test_malformed_bbox_never_touches_the_cache(): void
    {
        ['user' => $user] = $this->createBBoxUser();
        $token = $this->createApiToken($user, ['gis:read']);

        Cache::spy();
        Cache::shouldReceive('remember')->never();

        $this->apiGet('/api/gis/units?bbox=48,36,49', $token)->assertStatus(422);
    }

    /**
     * The cache key format for a valid viewport is unchanged by #1721
     * (4 decimals, `all` only when the parameter is absent).
     *
     * @test
     */
    public function test_normalized_bbox_key_format_is_unchanged(): void
    {
        $controller = $this->app->make(GisController::class);

        $method = new \ReflectionMethod($controller, 'normalizedBbox');
        $method->setAccessible(true);

        $withBbox = UnitScopedRequest::create('/api/gis/units', 'GET', ['bbox' => '48.47163,36.669343,49,37']);
        $withoutBbox = UnitScopedRequest::create('/api/gis/units', 'GET');

        $this->assertSame('48.4716,36.6693,49,37', $method->invoke($controller, $withBbox));
        $this->assertSame('all', $method->invoke($controller, $withoutBbox));
    }

    /**
     * #2109: the cache-key segments are built from the exact values the
     * queries use — the normalised `type`, and the validated ticket
     * vocabulary — so no two spellings of one filter can mint two entries.
     *
     * @test
     */
    public function test_gis_filter_key_segments_are_canonical(): void
    {
        $hardware = GisRequest::create('/api/gis/hardware', 'GET', [
            'type' => '  desktop  ',
            'shutdown' => 'true',
        ]);
        $tickets = GisRequest::create('/api/gis/tickets', 'GET', [
            'priority' => 'urgent',
            'status' => 'completed',
        ]);
        $empty = GisRequest::create('/api/gis/hardware', 'GET');

        $this->assertSame(['type' => 'desktop', 'shutdown' => true], $hardware->hardwareKeySegment());
        $this->assertSame(['priority' => 'urgent', 'status' => 'completed'], $tickets->ticketsKeySegment());
        $this->assertSame([], $empty->hardwareKeySegment());
        $this->assertSame([], $empty->ticketsKeySegment());
    }
}
