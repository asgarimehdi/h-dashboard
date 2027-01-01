<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DiseaseMapController;
use App\Models\Boundary;
use App\Models\Disease;
use App\Models\DiseaseCase;
use App\Models\DiseaseFieldDef;
use App\Models\Patient;
use App\Models\Region;
use App\Models\Unit;
use App\Models\UnitPopulation;
use App\Models\User;
use App\Services\Disease\DiseaseMapService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Testing\TestResponse;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #1245 — the three `GET /api/gis/disease*` endpoints (spec §6).
 *
 * Every request carries a real Bearer token (`InteractsWithApiTokens`) so the
 * `ability:gis:read` middleware is actually exercised. The aggregate payloads
 * are PII-free by construction: counts, rates and organizational names only.
 */
covers(DiseaseMapController::class);

class DiseaseApiTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Session::flush();
        Cache::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    /**
     * A real Bearer token minted the way the Flutter app gets one.
     *
     * @param  array<int, string>  $permissions
     * @param  array<int, string>|null  $abilities  null → the user's own abilities
     */
    private function tokenFor(array $permissions = ['map'], ?array $abilities = null): string
    {
        ['user' => $user] = $this->createUserWithUnit($permissions);

        return $this->createApiToken($user, $abilities ?? ['gis:read']);
    }

    private function tokenForUnit(Unit $unit, array $permissions = ['map']): string
    {
        $user = User::factory()->create();
        // #1830: scope comes from membership, not the person's HR unit.
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);
        $user->givePermissionTo($permissions);

        return $this->createApiToken($user, ['gis:read']);
    }

    private function caseOn(string $diagnosedAt, Unit $subject, Disease $disease, ?Unit $recorder = null): DiseaseCase
    {
        return DiseaseCase::factory()->create([
            'disease_id' => $disease->id,
            'unit_id' => ($recorder ?? $subject)->id,
            'subject_unit_id' => $subject->id,
            'diagnosed_at' => $diagnosedAt,
        ]);
    }

    public function test_unauthenticated_disease_endpoints_return_401(): void
    {
        $this->getJson('/api/gis/diseases')->assertUnauthorized();
        $this->getJson('/api/gis/disease-stats')->assertUnauthorized();
        $this->getJson('/api/gis/disease-map')->assertUnauthorized();
    }

    public function test_diseases_returns_active_only_sorted(): void
    {
        $third = Disease::factory()->create(['sort' => 2, 'is_active' => true]);
        $inactive = Disease::factory()->create(['sort' => 1, 'is_active' => false]);
        $first = Disease::factory()->create(['sort' => 0, 'is_active' => true]);
        $second = Disease::factory()->create(['sort' => 1, 'is_active' => true]);

        $response = $this->apiGet('/api/gis/diseases', $this->tokenFor());

        $response->assertOk();

        $payload = $response->json();

        $this->assertSame(
            [$first->id, $second->id, $third->id],
            array_column($payload, 'id')
        );
        $this->assertNotContains($inactive->id, array_column($payload, 'id'));
        $this->assertSame(['id', 'name_fa', 'slug'], array_keys($payload[0]));
        $this->assertSame($first->name_fa, $payload[0]['name_fa']);
        $this->assertSame($first->slug, $payload[0]['slug']);
    }

    public function test_diseases_requires_gis_ability(): void
    {
        // A `map` holder whose token was minted without `gis:read` is stopped
        // by the ability middleware, not by the permission gate.
        $token = $this->tokenFor(['map'], ['units:read']);

        $this->apiGet('/api/gis/diseases', $token)->assertForbidden();
    }

    public function test_diseases_requires_map_permission(): void
    {
        // A token carrying `gis:read` for a user with neither `map` nor `bw`
        // is stopped by the route gate.
        $token = $this->tokenFor([], ['gis:read']);

        $this->apiGet('/api/gis/diseases', $token)->assertForbidden();
    }

    public function test_disease_stats_requires_a_disease(): void
    {
        $this->apiGet('/api/gis/disease-stats', $this->tokenFor())
            ->assertStatus(422)
            ->assertJsonValidationErrors('disease');
    }

    public function test_disease_stats_rejects_an_unknown_disease(): void
    {
        $this->apiGet('/api/gis/disease-stats?disease=999999', $this->tokenFor())
            ->assertStatus(422)
            ->assertJsonValidationErrors('disease');
    }

    public function test_disease_stats_accepts_a_numeric_string_disease_id(): void
    {
        $disease = Disease::factory()->create();

        // Query-string values are always strings: `"12"` must stay valid.
        $this->apiGet("/api/gis/disease-stats?disease={$disease->id}", $this->tokenFor())
            ->assertOk()
            ->assertJsonStructure(['cases', 'population', 'rate', 'suppressed']);
    }

    public function test_disease_stats_rejects_a_non_numeric_disease(): void
    {
        $this->apiGet('/api/gis/disease-stats?disease=abc', $this->tokenFor())
            ->assertStatus(422)
            ->assertJsonValidationErrors('disease');
    }

    public function test_disease_stats_rejects_a_decimal_disease(): void
    {
        $this->apiGet('/api/gis/disease-stats?disease=12.5', $this->tokenFor())
            ->assertStatus(422)
            ->assertJsonValidationErrors('disease');
    }

    public function test_disease_endpoints_validate_the_org_scope_unit_id(): void
    {
        $disease = Disease::factory()->create();
        $token = $this->tokenFor();

        $this->apiGet("/api/gis/disease-stats?disease={$disease->id}&unit_id=abc", $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('unit_id');
        $this->apiGet("/api/gis/disease-stats?disease={$disease->id}&unit_id=12.5", $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('unit_id');
        $this->apiGet("/api/gis/disease-stats?disease={$disease->id}&unit_id=999999", $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('unit_id');

        $this->apiGet("/api/gis/disease-map?disease={$disease->id}&unit_id=999999", $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('unit_id');
    }

    public function test_disease_stats_accepts_an_inactive_disease(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['map']);
        $inactive = Disease::factory()->create(['is_active' => false]);

        foreach (range(1, 5) as $day) {
            $this->caseOn(sprintf('2026-04-0%d', $day), $unit, $inactive);
        }

        $response = $this->apiGet(
            "/api/gis/disease-stats?disease={$inactive->id}&from=1405/01/01&to=1405/12/29",
            $this->tokenForUnit($unit)
        );

        $response->assertOk();
        $this->assertSame(5, $response->json('cases'));
        $this->assertFalse($response->json('suppressed'));
    }

    public function test_disease_stats_rejects_an_impossible_jalali_date(): void
    {
        $disease = Disease::factory()->create();

        $this->apiGet(
            "/api/gis/disease-stats?disease={$disease->id}&from=1405/13/01",
            $this->tokenFor()
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors('from');
    }

    public function test_disease_stats_rejects_an_inverted_range(): void
    {
        $disease = Disease::factory()->create();

        $this->apiGet(
            "/api/gis/disease-stats?disease={$disease->id}&from=1405/06/01&to=1405/05/01",
            $this->tokenFor()
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');
    }

    /**
     * Both aggregate endpoints share DiseasePeriodRequest, so each period rule
     * must be enforced on both URLs (#2485).
     *
     * @param  array<string, int|string>  $period
     * @return array<int, string>
     */
    private function aggregateEndpoints(int $diseaseId, array $period = []): array
    {
        $query = http_build_query(array_merge(['disease' => $diseaseId], $period));

        return [
            "/api/gis/disease-stats?{$query}",
            "/api/gis/disease-map?{$query}",
        ];
    }

    public function test_disease_endpoints_accept_a_period_of_exactly_the_maximum_months(): void
    {
        $this->travelTo(Carbon::parse('2026-10-25 12:00:00'));
        $disease = Disease::factory()->create();
        $token = $this->tokenFor();

        // 1400/09 through 1405/08 inclusive = 60 Jalali months.
        $urls = $this->aggregateEndpoints($disease->id, [
            'from' => '1400/09/01',
            'to' => '1405/08/01',
        ]);

        foreach ($urls as $url) {
            $this->apiGet($url, $token)->assertOk();
        }
    }

    public function test_disease_endpoints_reject_a_period_over_the_maximum_months(): void
    {
        $this->travelTo(Carbon::parse('2026-10-25 12:00:00'));
        $disease = Disease::factory()->create();
        $token = $this->tokenFor();

        // 1400/09 through 1405/09 inclusive = 61 Jalali months.
        $urls = $this->aggregateEndpoints($disease->id, [
            'from' => '1400/09/01',
            'to' => '1405/09/01',
        ]);

        foreach ($urls as $url) {
            $this->apiGet($url, $token)
                ->assertStatus(422)
                ->assertJsonValidationErrors('to');
        }
    }

    public function test_disease_endpoints_reject_a_single_old_from_bound(): void
    {
        $this->travelTo(Carbon::parse('2026-10-25 12:00:00'));
        $disease = Disease::factory()->create();
        $token = $this->tokenFor();

        $urls = $this->aggregateEndpoints($disease->id, ['from' => '1400/01/01']);

        foreach ($urls as $url) {
            $this->apiGet($url, $token)
                ->assertStatus(422)
                ->assertJsonValidationErrors('from')
                ->assertJsonMissingValidationErrors('to');
        }
    }

    public function test_disease_endpoints_reject_a_single_future_to_bound(): void
    {
        $this->travelTo(Carbon::parse('2026-10-25 12:00:00'));
        $disease = Disease::factory()->create();
        $token = $this->tokenFor();

        $urls = $this->aggregateEndpoints($disease->id, ['to' => '1410/12/29']);

        foreach ($urls as $url) {
            $this->apiGet($url, $token)
                ->assertStatus(422)
                ->assertJsonValidationErrors('to')
                ->assertJsonMissingValidationErrors('from');
        }
    }

    public function test_disease_endpoints_reject_an_effective_inverted_single_bound(): void
    {
        $this->travelTo(Carbon::parse('2026-10-25 12:00:00'));
        $disease = Disease::factory()->create();
        $token = $this->tokenFor();

        // from defaults to 1405/01/01; to is before it.
        foreach ($this->aggregateEndpoints($disease->id, ['to' => '1404/12/29']) as $url) {
            $this->apiGet($url, $token)
                ->assertStatus(422)
                ->assertJsonValidationErrors('to')
                ->assertJsonMissingValidationErrors('from');
        }

        // to defaults to the end of 1405; from is after it.
        foreach ($this->aggregateEndpoints($disease->id, ['from' => '1406/01/01']) as $url) {
            $this->apiGet($url, $token)
                ->assertStatus(422)
                ->assertJsonValidationErrors('from')
                ->assertJsonMissingValidationErrors('to');
        }
    }

    public function test_disease_endpoints_accept_default_and_one_year_periods(): void
    {
        $this->travelTo(Carbon::parse('2026-10-25 12:00:00'));
        $disease = Disease::factory()->create();
        $token = $this->tokenFor();

        foreach ($this->aggregateEndpoints($disease->id) as $url) {
            $this->apiGet($url, $token)->assertOk();
        }

        $urls = $this->aggregateEndpoints($disease->id, [
            'from' => '1405/01/01',
            'to' => '1405/12/29',
        ]);

        foreach ($urls as $url) {
            $this->apiGet($url, $token)->assertOk();
        }
    }

    public function test_disease_stats_defaults_to_the_current_jalali_year(): void
    {
        $this->travelTo(Carbon::parse('2026-10-25 12:00:00'));

        ['unit' => $unit] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($unit);
        $disease = Disease::factory()->create();

        // 1404/12/29 — the day before the current Persian year.
        $this->caseOn('2026-03-20', $unit, $disease);
        // 1405/01/01..05 and 1405/12/25..29 — first and last days of the
        // current year. Each month cell has >= MIN_CELL cases so the annual
        // total stays exact under the unit x Jalali month rule (#2438).
        foreach (range(21, 25) as $day) {
            $this->caseOn(sprintf('2026-03-%02d', $day), $unit, $disease);
        }
        foreach (range(16, 20) as $day) {
            $this->caseOn(sprintf('2027-03-%02d', $day), $unit, $disease);
        }
        // 1406/01/01 — the day after.
        $this->caseOn('2027-03-21', $unit, $disease);

        $response = $this->apiGet("/api/gis/disease-stats?disease={$disease->id}", $token);

        $response->assertOk();
        $this->assertSame(10, $response->json('cases'));
        $this->assertFalse($response->json('suppressed'));
    }

    public function test_disease_stats_filters_by_the_requested_range(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($unit);
        $disease = Disease::factory()->create();

        // Five cases inside Farvardin 1405 (1405/01/01..01/31) and two out.
        $this->caseOn('2026-03-21', $unit, $disease);
        $this->caseOn('2026-03-30', $unit, $disease);
        $this->caseOn('2026-04-01', $unit, $disease);
        $this->caseOn('2026-04-04', $unit, $disease);
        $this->caseOn('2026-04-09', $unit, $disease);
        $this->caseOn('2026-03-20', $unit, $disease);
        $this->caseOn('2026-04-21', $unit, $disease);

        $response = $this->apiGet(
            "/api/gis/disease-stats?disease={$disease->id}&from=1405/01/11&to=1405/01/19",
            $token
        );

        $response->assertOk();
        $this->assertSame(5, $response->json('cases'));
        $this->assertFalse($response->json('suppressed'));
    }

    public function test_disease_stats_empty_scope_is_zero_and_null(): void
    {
        $user = User::factory()->create();
        $user->person()->update(['u_id' => null]);
        $user->givePermissionTo('map');
        $token = $this->createApiToken($user, ['gis:read']);
        $disease = Disease::factory()->create();

        $response = $this->apiGet("/api/gis/disease-stats?disease={$disease->id}", $token);

        $response->assertOk();
        $this->assertSame(
            ['cases' => 0, 'population' => null, 'rate' => null, 'suppressed' => false],
            $response->json()
        );
    }

    // ---------------------------------------------------------------------
    // #1245 Task 4 — region choropleth (zoom < ZOOM_SWITCH)
    // ---------------------------------------------------------------------

    private function boundary(string $wkt): int
    {
        DB::table('boundaries')->insert([
            'boundary' => DB::raw("ST_GeomFromText('{$wkt}', 4326)"),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) DB::getPdo()->lastInsertId();
    }

    private function square(float $minLon, float $minLat, float $maxLon, float $maxLat): string
    {
        return "MULTIPOLYGON((({$minLon} {$minLat},{$maxLon} {$minLat},{$maxLon} {$maxLat},{$minLon} {$maxLat},{$minLon} {$minLat})))";
    }

    private function region(string $type, ?Region $parent, ?int $boundaryId): Region
    {
        return Region::query()->create([
            'name' => $type.'-'.fake()->unique()->numberBetween(1, 100000),
            'type' => $type,
            'parent_id' => $parent?->id,
            'boundary_id' => $boundaryId,
        ]);
    }

    private function ensureUnitType(int $id, string $name): void
    {
        if (! DB::table('unit_types')->where('id', $id)->exists()) {
            DB::table('unit_types')->insert([
                'id' => $id,
                'name' => $name,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function baseUnit(Unit $parent, ?Region $region, string $name = 'خانه بهداشت'): Unit
    {
        return Unit::factory()->create([
            'name' => $name,
            'parent_id' => $parent->id,
            'region_id' => $region?->id,
            'unit_type_id' => 9,
            'is_active' => true,
            'lat' => 36.5,
            'lng' => 48.5,
        ]);
    }

    /**
     * province P (boundary) → C1 (boundary) + C2 (no boundary)  → fallback
     * province Q (boundary) → Q1 (boundary) + Q2 (boundary)      → counties
     * province R (no boundary) → R1 (boundary)                   → counties
     *
     * @return array{token: string, disease: Disease, units: array<string, Unit>, regions: array<string, Region>}
     */
    private function regionFixture(): array
    {
        ['unit' => $root] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($root);
        $disease = Disease::factory()->create();

        $this->ensureUnitType(9, 'خانه بهداشت');

        $p = $this->region('province', null, $this->boundary($this->square(48, 36, 49, 37)));
        $c1 = $this->region('county', $p, $this->boundary($this->square(48, 36, 48.5, 36.5)));
        $c2 = $this->region('county', $p, null);

        $q = $this->region('province', null, $this->boundary($this->square(50, 36, 51, 37)));
        $q1 = $this->region('county', $q, $this->boundary($this->square(50, 36, 50.5, 36.5)));
        // Two parts on purpose: the geometry must stay a MultiPolygon.
        $q2 = $this->region('county', $q, $this->boundary(
            'MULTIPOLYGON(((50.5 36.5,51 36.5,51 37,50.5 37,50.5 36.5)),((50.6 36.6,50.7 36.6,50.7 36.7,50.6 36.7,50.6 36.6)))'
        ));

        $r = $this->region('province', null, null);
        $r1 = $this->region('county', $r, $this->boundary($this->square(52, 36, 53, 37)));

        $unitC1 = $this->baseUnit($root, $c1, 'C1 base');
        $unitC2 = $this->baseUnit($root, $c2, 'C2 base');
        $unitQ1 = $this->baseUnit($root, $q1, 'Q1 base');
        $unitQ2 = $this->baseUnit($root, $q2, 'Q2 base');
        $unitR1 = $this->baseUnit($root, $r1, 'R1 base');
        $unitProvince = $this->baseUnit($root, $p, 'P direct base');
        $unitUnmapped = $this->baseUnit($root, null, 'No region base');

        $this->caseOn('2026-04-01', $unitC1, $disease, $root);
        $this->caseOn('2026-04-02', $unitC2, $disease, $root);
        $this->caseOn('2026-04-03', $unitQ1, $disease, $root);
        $this->caseOn('2026-04-04', $unitProvince, $disease, $root);
        $this->caseOn('2026-04-05', $unitUnmapped, $disease, $root);
        // Province P's fallback sums C1 + C2 + its direct row. Each of those
        // unit-month cells is >= MIN_CELL (#2438), so the 15-case total stays
        // exact; Q1 (1) and the unmapped row (1) stay suppressed.
        foreach (['2026-04-06', '2026-04-07', '2026-04-08', '2026-04-09'] as $day) {
            $this->caseOn($day, $unitC1, $disease, $root);
        }
        foreach (['2026-04-10', '2026-04-11', '2026-04-12', '2026-04-13'] as $day) {
            $this->caseOn($day, $unitC2, $disease, $root);
        }
        foreach (['2026-04-14', '2026-04-15', '2026-04-16', '2026-04-17'] as $day) {
            $this->caseOn($day, $unitProvince, $disease, $root);
        }

        DB::table('unit_populations')->insert([
            ['unit_id' => $unitC1->id, 'year' => 2026, 'population' => 1000, 'created_at' => now(), 'updated_at' => now()],
            ['unit_id' => $unitQ1->id, 'year' => 2026, 'population' => 0, 'created_at' => now(), 'updated_at' => now()],
        ]);

        return [
            'token' => $token,
            'disease' => $disease,
            'root' => $root,
            'units' => compact('unitC1', 'unitC2', 'unitQ1', 'unitQ2', 'unitR1', 'unitProvince', 'unitUnmapped'),
            'regions' => compact('p', 'c1', 'c2', 'q', 'q1', 'q2', 'r', 'r1'),
        ];
    }

    /**
     * province P (boundary) → C1 (boundary, has an in-scope unit) + C2 (boundary, out of scope)
     * province Z (boundary) → Z1 (boundary)                      ← whole branch out of scope, 1 case on Z1
     *
     * @return array{token: string, disease: Disease, root: Unit, units: array<string, Unit>, regions: array<string, Region>}
     */
    private function scopedRegionFixture(): array
    {
        ['unit' => $root] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($root);
        $disease = Disease::factory()->create();

        $this->ensureUnitType(9, 'خانه بهداشت');

        $p = $this->region('province', null, $this->boundary($this->square(48, 36, 49, 37)));
        $c1 = $this->region('county', $p, $this->boundary($this->square(48, 36, 48.5, 36.5)));
        $c2 = $this->region('county', $p, $this->boundary($this->square(48.5, 36, 49, 36.5)));

        $z = $this->region('province', null, $this->boundary($this->square(50, 36, 51, 37)));
        $z1 = $this->region('county', $z, $this->boundary($this->square(50, 36, 50.5, 36.5)));

        $unitC1 = $this->baseUnit($root, $c1, 'C1 base');

        $zRoot = Unit::factory()->create();
        $unitZ1 = $this->baseUnit($zRoot, $z1, 'Z1 base');

        $this->caseOn('2026-04-01', $unitC1, $disease, $root);
        $this->caseOn('2026-04-02', $unitZ1, $disease, $zRoot);

        return [
            'token' => $token,
            'disease' => $disease,
            'root' => $root,
            'units' => compact('unitC1', 'unitZ1'),
            'regions' => compact('p', 'c1', 'c2', 'z', 'z1'),
        ];
    }

    private function mapFor(array $fixture, array $query = []): TestResponse
    {
        $query = array_merge(['disease' => $fixture['disease']->id, 'zoom' => 8], $query);

        return $this->apiGet('/api/gis/disease-map?'.http_build_query($query), $fixture['token']);
    }

    /** @return array<int, array<string, mixed>> */
    private function featuresByRegion(TestResponse $response): array
    {
        $byRegion = [];

        foreach ($response->json('features') as $feature) {
            $byRegion[$feature['properties']['region_id']] = $feature;
        }

        return $byRegion;
    }

    public function test_region_map_returns_polygon_features(): void
    {
        $fixture = $this->regionFixture();

        $response = $this->mapFor($fixture);

        $response->assertOk();
        $this->assertSame('FeatureCollection', $response->json('type'));

        foreach ($response->json('features') as $feature) {
            $this->assertContains($feature['geometry']['type'], ['Polygon', 'MultiPolygon']);
            $this->assertContains($feature['properties']['level'], ['county', 'province']);
        }
    }

    public function test_region_map_falls_back_per_province_all_or_nothing(): void
    {
        $fixture = $this->regionFixture();

        $response = $this->mapFor($fixture);
        $features = $this->featuresByRegion($response);

        // P has one county without a boundary → one province feature summing
        // both counties plus the province's own direct row.
        $this->assertArrayHasKey($fixture['regions']['p']->id, $features);
        $this->assertSame('province', $features[$fixture['regions']['p']->id]['properties']['level']);
        $this->assertSame(15, $features[$fixture['regions']['p']->id]['properties']['cases']);
        $this->assertArrayNotHasKey($fixture['regions']['c1']->id, $features);
        $this->assertArrayNotHasKey($fixture['regions']['c2']->id, $features);

        // Q has complete county coverage → counties, no province feature.
        $this->assertSame('county', $features[$fixture['regions']['q1']->id]['properties']['level']);
        $this->assertNull($features[$fixture['regions']['q1']->id]['properties']['cases']);
        $this->assertTrue($features[$fixture['regions']['q1']->id]['properties']['suppressed']);
        $this->assertSame('county', $features[$fixture['regions']['q2']->id]['properties']['level']);
        $this->assertSame(0, $features[$fixture['regions']['q2']->id]['properties']['cases']);
        $this->assertFalse($features[$fixture['regions']['q2']->id]['properties']['suppressed']);
        $this->assertArrayNotHasKey($fixture['regions']['q']->id, $features);

        $this->assertSame('mixed', $response->json('meta.level'));
        $this->assertSame(1, $response->json('meta.fallback_provinces'));
    }

    public function test_region_feature_properties_are_the_whitelist(): void
    {
        $fixture = $this->regionFixture();

        foreach ($this->mapFor($fixture)->json('features') as $feature) {
            $this->assertSame(
                ['level', 'region_id', 'name', 'cases', 'population', 'rate', 'class', 'suppressed'],
                array_keys($feature['properties'])
            );
            $this->assertSame('region:'.$feature['properties']['region_id'], $feature['id']);
        }
    }

    public function test_region_rate_and_class_follow_population(): void
    {
        $fixture = $this->regionFixture();

        $features = $this->featuresByRegion($this->mapFor($fixture));

        $p = $features[$fixture['regions']['p']->id]['properties'];
        $this->assertSame(1000, $p['population']);
        // JSON drops the `.0`, so compare numerically (plan's test note).
        $this->assertEquals(150.0, $p['rate']);
        $this->assertNotNull($p['class']);
        $this->assertFalse($p['suppressed']);

        $q1 = $features[$fixture['regions']['q1']->id]['properties'];
        $this->assertSame(0, $q1['population']);
        $this->assertNull($q1['cases']);
        $this->assertNull($q1['rate']);
        $this->assertNull($q1['class']);
        $this->assertTrue($q1['suppressed']);

        $q2 = $features[$fixture['regions']['q2']->id]['properties'];
        $this->assertSame(0, $q2['cases']);
        $this->assertNull($q2['population']);
        $this->assertNull($q2['rate']);
        $this->assertNull($q2['class']);
        $this->assertFalse($q2['suppressed']);
    }

    public function test_region_geometry_keeps_islands_and_unwraps_single_parts(): void
    {
        $fixture = $this->regionFixture();

        $features = $this->featuresByRegion($this->mapFor($fixture));

        $p = $features[$fixture['regions']['p']->id];
        $this->assertSame('Polygon', $p['geometry']['type']);

        $q2 = $features[$fixture['regions']['q2']->id];
        $this->assertSame('MultiPolygon', $q2['geometry']['type']);
        $this->assertCount(2, $q2['geometry']['coordinates']);

        foreach ($features as $feature) {
            $this->assertNotNull($feature['geometry']);
            $this->assertNotEmpty($feature['geometry']['coordinates']);
        }
    }

    public function test_region_without_boundary_is_dropped_not_centroided(): void
    {
        $fixture = $this->regionFixture();

        $features = $this->featuresByRegion($this->mapFor($fixture));

        $this->assertArrayNotHasKey($fixture['regions']['r']->id, $features);
        $this->assertArrayHasKey($fixture['regions']['r1']->id, $features);
    }

    public function test_region_bbox_filters_features_without_changing_meta(): void
    {
        $fixture = $this->regionFixture();

        $response = $this->mapFor($fixture, ['bbox' => '49.5,35.5,51.5,37.5']);

        $response->assertOk();
        $features = $this->featuresByRegion($response);

        // Only province Q and its two counties fall inside the envelope.
        $this->assertArrayHasKey($fixture['regions']['q1']->id, $features);
        $this->assertArrayHasKey($fixture['regions']['q2']->id, $features);
        $this->assertArrayNotHasKey($fixture['regions']['p']->id, $features);
        $this->assertArrayNotHasKey($fixture['regions']['r1']->id, $features);
        $this->assertSame('mixed', $response->json('meta.level'));
    }

    public function test_region_map_never_leaks_pii(): void
    {
        $fixture = $this->regionFixture();

        $response = $this->mapFor($fixture);
        $content = $response->getContent();

        foreach (['patient_id', 'kod_melli', 'first_name', 'last_name', 'birth_date', 'gender', 'city', 'fields'] as $key) {
            $this->assertStringNotContainsString($key, $content);
        }

        foreach ($response->json('features') as $feature) {
            $this->assertSame([], array_diff(array_keys($feature['properties']), [
                'level', 'region_id', 'name', 'cases', 'population', 'rate', 'class', 'suppressed',
            ]));
        }
    }

    public function test_region_map_reports_unmapped_cases(): void
    {
        $fixture = $this->regionFixture();

        $response = $this->mapFor($fixture);

        // One unmapped case is in the suppression range (1..4).
        $this->assertNull($response->json('meta.unmapped_cases'));
        $this->assertTrue($response->json('meta.unmapped_suppressed'));
    }

    public function test_region_map_validates_zoom_and_bbox(): void
    {
        $fixture = $this->regionFixture();

        $this->mapFor($fixture, ['bbox' => '48,36,49'])->assertStatus(422)->assertJsonValidationErrors('bbox');
        $this->mapFor($fixture, ['bbox' => '49,36,48,37'])->assertStatus(422)->assertJsonValidationErrors('bbox');
        $this->mapFor($fixture, ['zoom' => 'abc'])->assertStatus(422)->assertJsonValidationErrors('zoom');
        $this->mapFor($fixture, ['zoom' => -1])->assertStatus(422)->assertJsonValidationErrors('zoom');
        $this->mapFor($fixture, ['zoom' => 23])->assertStatus(422)->assertJsonValidationErrors('zoom');
    }

    public function test_region_map_empty_scope_is_an_empty_collection(): void
    {
        $user = User::factory()->create();
        $user->person()->update(['u_id' => null]);
        $user->givePermissionTo('map');
        $token = $this->createApiToken($user, ['gis:read']);
        $disease = Disease::factory()->create();

        $response = $this->apiGet(
            "/api/gis/disease-map?disease={$disease->id}&zoom=8",
            $token
        );

        $response->assertOk();
        $this->assertSame('FeatureCollection', $response->json('type'));
        $this->assertCount(0, $response->json('features'));
        $this->assertSame('none', $response->json('meta.level'));
        $this->assertSame(0, $response->json('meta.unmapped_cases'));
        $this->assertFalse($response->json('meta.unmapped_suppressed'));
    }

    public function test_region_map_renders_only_in_scope_regions_and_falls_back(): void
    {
        $fixture = $this->scopedRegionFixture();

        foreach (range(1, 4) as $day) {
            $this->caseOn(sprintf('2026-04-0%d', $day + 2), $fixture['units']['unitC1'], $fixture['disease'], $fixture['root']);
        }

        $response = $this->mapFor($fixture);
        $features = $this->featuresByRegion($response);

        $p = $fixture['regions']['p'];

        // C2 is out of scope → no county layer for P.
        $this->assertSame([$p->id], array_keys($features));
        $this->assertSame('province', $features[$p->id]['properties']['level']);
        $this->assertSame(5, $features[$p->id]['properties']['cases']);
        $this->assertSame('province', $response->json('meta.level'));
        $this->assertSame(1, $response->json('meta.fallback_provinces'));
        $this->assertSame(0, $response->json('meta.unmapped_cases'));
        $this->assertFalse($response->json('meta.unmapped_suppressed'));
        // Out-of-scope province and county are never enumerated.
        $this->assertArrayNotHasKey($fixture['regions']['z']->id, $features);
        $this->assertArrayNotHasKey($fixture['regions']['z1']->id, $features);
    }

    public function test_region_map_draws_the_county_layer_when_every_county_is_in_scope(): void
    {
        $fixture = $this->scopedRegionFixture();
        $this->baseUnit($fixture['root'], $fixture['regions']['c2'], 'C2 base');

        $response = $this->mapFor($fixture);
        $features = $this->featuresByRegion($response);

        $c1 = $fixture['regions']['c1'];
        $c2 = $fixture['regions']['c2'];

        $this->assertSame([$c1->id, $c2->id], array_keys($features));
        $this->assertSame('county', $response->json('meta.level'));
        $this->assertSame(0, $response->json('meta.fallback_provinces'));
    }

    public function test_region_map_serializes_only_the_scoped_boundaries(): void
    {
        $fixture = $this->scopedRegionFixture();

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query;
        });

        $this->mapFor($fixture)->assertOk();

        $regionQueries = array_values(array_filter(
            $queries,
            fn ($query): bool => str_contains($query->sql, 'from "regions"')
        ));
        $geometryQueries = array_values(array_filter(
            $queries,
            fn ($query): bool => str_contains($query->sql, 'ST_AsGeoJSON')
        ));

        $this->assertCount(1, $regionQueries, 'the region enumeration must stay ONE query');
        $this->assertCount(1, $geometryQueries, 'the geometries must stay ONE batched query');

        $p = $fixture['regions']['p'];
        $c1 = $fixture['regions']['c1'];

        // Z/Z1's boundary ids must be absent: 2 geometries, not 5.
        $this->assertEqualsCanonicalizing(
            [$p->boundary_id, $c1->boundary_id],
            $geometryQueries[0]->bindings
        );
    }

    // ---------------------------------------------------------------------
    // #1245 Task 5 — unit markers (zoom >= ZOOM_SWITCH)
    // ---------------------------------------------------------------------

    /**
     * houseA / houseB / houseC are base units; houseNoGeo and houseInactive are
     * filtered out; `center` is not a base type; `outside` is out of scope.
     *
     * @return array<string, mixed>
     */
    private function unitFixture(): array
    {
        ['unit' => $root] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($root);
        $disease = Disease::factory()->create();

        $this->ensureUnitType(9, 'خانه بهداشت');
        $this->ensureUnitType(1, 'ستاد');

        $houseA = $this->baseUnit($root, null, 'House A');
        $houseA->update(['lat' => 36.5, 'lng' => 48.5]);

        $houseB = $this->baseUnit($root, null, 'House B');
        $houseB->update(['lat' => 37.5, 'lng' => 49.5]);

        $houseC = $this->baseUnit($root, null, 'House C');
        $houseC->update(['lat' => 38.5, 'lng' => 50.5]);

        $houseNoGeo = $this->baseUnit($root, null, 'No geo');
        $houseNoGeo->update(['lat' => null, 'lng' => null]);

        $houseInactive = $this->baseUnit($root, null, 'Inactive');
        $houseInactive->update(['is_active' => false]);

        $center = Unit::factory()->create([
            'name' => 'Center',
            'parent_id' => $root->id,
            'unit_type_id' => 1,
            'lat' => 36.6,
            'lng' => 48.6,
        ]);

        $outsideRoot = Unit::factory()->create();
        $outside = Unit::factory()->create([
            'parent_id' => $outsideRoot->id,
            'unit_type_id' => 9,
            'lat' => 36.7,
            'lng' => 48.7,
        ]);

        $this->caseOn('2026-04-01', $houseA, $disease, $root);
        $this->caseOn('2026-04-02', $houseB, $disease, $root);
        $this->caseOn('2026-04-03', $houseNoGeo, $disease, $root);
        $this->caseOn('2026-04-04', $houseInactive, $disease, $root);
        $this->caseOn('2026-04-05', $center, $disease, $root);
        $this->caseOn('2026-04-06', $outside, $disease, $root);

        return [
            'token' => $token,
            'disease' => $disease,
            'units' => compact('houseA', 'houseB', 'houseC', 'houseNoGeo', 'houseInactive', 'center', 'outside'),
        ];
    }

    public function test_unit_map_returns_points_for_every_base_unit(): void
    {
        $fixture = $this->unitFixture();

        $response = $this->mapFor($fixture, ['zoom' => DiseaseMapService::ZOOM_SWITCH]);

        $response->assertOk();

        $features = $response->json('features');
        $this->assertCount(3, $features);

        $byId = [];
        foreach ($features as $feature) {
            $this->assertSame('Point', $feature['geometry']['type']);
            $this->assertSame('unit', $feature['properties']['level']);
            $this->assertSame(
                ['level', 'unit_id', 'name', 'cases', 'suppressed'],
                array_keys($feature['properties'])
            );
            $this->assertSame('unit:'.$feature['properties']['unit_id'], $feature['id']);
            $byId[$feature['properties']['unit_id']] = $feature['properties'];
        }

        // Units without cases stay exact 0; single-case units are suppressed.
        $this->assertSame(0, $byId[$fixture['units']['houseC']->id]['cases']);
        $this->assertFalse($byId[$fixture['units']['houseC']->id]['suppressed']);
        $this->assertNull($byId[$fixture['units']['houseA']->id]['cases']);
        $this->assertTrue($byId[$fixture['units']['houseA']->id]['suppressed']);
        $this->assertSame([(float) 48.5, (float) 36.5], $features[0]['geometry']['coordinates']);
    }

    public function test_unit_map_skips_units_without_coordinates_or_inactive(): void
    {
        $fixture = $this->unitFixture();

        $response = $this->mapFor($fixture, ['zoom' => 9]);

        $ids = array_column($response->json('features'), 'id');

        $this->assertNotContains('unit:'.$fixture['units']['houseNoGeo']->id, $ids);
        $this->assertNotContains('unit:'.$fixture['units']['houseInactive']->id, $ids);
        $this->assertNotContains('unit:'.$fixture['units']['center']->id, $ids);
        $this->assertNotContains('unit:'.$fixture['units']['outside']->id, $ids);

        foreach ($response->json('features') as $feature) {
            $this->assertNotNull($feature['geometry']);
        }
    }

    public function test_unit_map_bbox_filters_on_coordinates(): void
    {
        $fixture = $this->unitFixture();

        $response = $this->mapFor($fixture, ['zoom' => 9, 'bbox' => '48,36,49,37']);

        $response->assertOk();

        $ids = array_column($response->json('features'), 'id');

        $this->assertSame(['unit:'.$fixture['units']['houseA']->id], $ids);
    }

    public function test_zoom_switch_separates_region_and_unit_modes(): void
    {
        $fixture = $this->unitFixture();

        $region = $this->mapFor($fixture, ['zoom' => DiseaseMapService::ZOOM_SWITCH - 1]);
        $unit = $this->mapFor($fixture, ['zoom' => DiseaseMapService::ZOOM_SWITCH]);

        foreach ($region->json('features') as $feature) {
            $this->assertNotSame('unit', $feature['properties']['level']);
        }

        foreach ($unit->json('features') as $feature) {
            $this->assertSame('Point', $feature['geometry']['type']);
        }

        $this->assertSame(9, DiseaseMapService::ZOOM_SWITCH);
        $this->assertSame(DiseaseMapService::ZOOM_SWITCH, $region->json('meta.zoom_switch'));
        $this->assertSame(DiseaseMapService::ZOOM_SWITCH, $unit->json('meta.zoom_switch'));
    }

    public function test_unit_map_meta_has_no_breaks(): void
    {
        $fixture = $this->unitFixture();

        $response = $this->mapFor($fixture, ['zoom' => 9]);

        $this->assertSame('unit', $response->json('meta.level'));
        $this->assertSame([], $response->json('meta.breaks'));
        $this->assertSame(0, $response->json('meta.classes'));
        $this->assertSame(0, $response->json('meta.fallback_provinces'));
        // 4 in-scope cases (the inactive unit is outside the scope); only
        // houseA (1) and houseB (1) sit on a marker, so the 2 unmapped cases
        // are in the suppression range.
        $this->assertNull($response->json('meta.unmapped_cases'));
        $this->assertTrue($response->json('meta.unmapped_suppressed'));
    }

    public function test_unit_map_never_leaks_pii(): void
    {
        $fixture = $this->unitFixture();

        $response = $this->mapFor($fixture, ['zoom' => 9]);

        foreach (['patient_id', 'kod_melli', 'first_name', 'last_name', 'birth_date', 'gender', 'city', 'fields'] as $key) {
            $this->assertStringNotContainsString($key, $response->getContent());
        }

        foreach ($response->json('features') as $feature) {
            $this->assertSame(
                ['level', 'unit_id', 'name', 'cases', 'suppressed'],
                array_keys($feature['properties'])
            );
        }
    }

    public function test_unit_map_suppresses_small_cells_and_keeps_zero_and_min_cell_exact(): void
    {
        ['unit' => $root] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($root);
        $disease = Disease::factory()->create();
        $this->ensureUnitType(9, 'خانه بهداشت');
        $this->ensureUnitType(1, 'ستاد');

        $houseK = $this->baseUnit($root, null, 'House K');
        $houseOne = $this->baseUnit($root, null, 'House One');
        $houseZero = $this->baseUnit($root, null, 'House Zero');
        $nonBase = Unit::factory()->create([
            'name' => 'Non-base',
            'parent_id' => $root->id,
            'unit_type_id' => 1,
            'is_active' => true,
        ]);

        foreach (range(1, 5) as $day) {
            $this->caseOn(sprintf('2026-04-0%d', $day), $houseK, $disease, $root);
            $this->caseOn(sprintf('2026-04-0%d', $day), $nonBase, $disease, $root);
        }
        $this->caseOn('2026-04-06', $houseOne, $disease, $root);

        $response = $this->mapFor([
            'disease' => $disease,
            'token' => $token,
        ], ['zoom' => 9, 'from' => '1405/01/01', 'to' => '1405/01/31']);

        $response->assertOk();

        $byUnit = [];
        foreach ($response->json('features') as $feature) {
            $byUnit[$feature['properties']['unit_id']] = $feature['properties'];
        }

        $this->assertSame(5, $byUnit[$houseK->id]['cases']);
        $this->assertFalse($byUnit[$houseK->id]['suppressed']);
        $this->assertNull($byUnit[$houseOne->id]['cases']);
        $this->assertTrue($byUnit[$houseOne->id]['suppressed']);
        $this->assertSame(0, $byUnit[$houseZero->id]['cases']);
        $this->assertFalse($byUnit[$houseZero->id]['suppressed']);
        $this->assertArrayNotHasKey($nonBase->id, $byUnit);

        // Five non-base cases stay exact and unsuppressed in meta.
        $this->assertSame(5, $response->json('meta.unmapped_cases'));
        $this->assertFalse($response->json('meta.unmapped_suppressed'));
    }

    // ---------------------------------------------------------------------
    // #1245 Task 6 — `disease_maps` cache and invalidation
    // ---------------------------------------------------------------------

    public function test_every_disease_model_invalidates_the_map_cache(): void
    {
        $unit = Unit::factory()->create();
        $disease = Disease::factory()->create();
        $patient = Patient::factory()->create();

        $boundaryId = DB::table('boundaries')->insertGetId([
            'boundary' => DB::raw("ST_GeomFromText('MULTIPOLYGON(((48 36,49 36,49 37,48 37,48 36)))', 4326)"),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $mutations = [
            'Disease' => fn () => Disease::factory()->create(),
            'DiseaseCase' => fn () => DiseaseCase::factory()->create([
                'disease_id' => $disease->id,
                'patient_id' => $patient->id,
                'unit_id' => $unit->id,
                'subject_unit_id' => $unit->id,
            ]),
            'DiseaseFieldDef' => fn () => DiseaseFieldDef::query()->create([
                'disease_id' => $disease->id,
                'field_key' => 'fever',
                'label_fa' => 'تب',
                'type' => 'number',
            ]),
            'Patient' => fn () => Patient::factory()->create(),
            'UnitPopulation' => fn () => UnitPopulation::query()->create([
                'unit_id' => $unit->id,
                'year' => (int) now()->year,
                'population' => 100,
            ]),
            'Unit' => fn () => Unit::factory()->create(),
            'Region' => fn () => Region::query()->create(['name' => 'x', 'type' => 'county']),
            'Boundary' => fn () => Boundary::query()->findOrFail($boundaryId)->delete(),
        ];

        foreach ($mutations as $label => $mutate) {
            $this->assertCacheInvalidated('disease_maps', $mutate);
        }
    }

    public function test_disease_map_cache_is_held_until_a_model_event(): void
    {
        $fixture = $this->unitFixture();
        $patient = Patient::factory()->create();

        $first = $this->mapFor($fixture, ['zoom' => 9])->json();
        $second = $this->mapFor($fixture, ['zoom' => 9])->json();

        $this->assertSame($first, $second);

        // A raw insert fires no model event, so the cached payload must stay.
        DB::table('disease_cases')->insert([
            'patient_id' => $patient->id,
            'disease_id' => $fixture['disease']->id,
            'unit_id' => $fixture['units']['houseC']->id,
            'subject_unit_id' => $fixture['units']['houseC']->id,
            'diagnosed_at' => '2026-04-10',
            'recorded_at' => '2026-04-10',
            'fields' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame($first, $this->mapFor($fixture, ['zoom' => 9])->json());

        // A model event bumps the namespace, so the next read sees the new case.
        $this->caseOn('2026-04-11', $fixture['units']['houseC'], $fixture['disease']);

        $third = $this->mapFor($fixture, ['zoom' => 9])->json();

        $this->assertNotSame($first, $third);

        $houseC = collect($third['features'])
            ->firstWhere('id', 'unit:'.$fixture['units']['houseC']->id);

        $this->assertNull($houseC['properties']['cases']);
        $this->assertTrue($houseC['properties']['suppressed']);
    }

    public function test_disease_stats_suppresses_small_cells_and_keeps_zero_and_min_cell_exact(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($unit);

        DB::table('unit_populations')->insert([
            'unit_id' => $unit->id,
            'year' => 2026,
            'population' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $one = Disease::factory()->create();
        $this->caseOn('2026-04-01', $unit, $one);

        $response = $this->apiGet(
            "/api/gis/disease-stats?disease={$one->id}&from=1405/01/01&to=1405/01/31",
            $token
        );
        $response->assertOk();
        $this->assertSame([
            'cases' => null,
            'population' => 1000,
            'rate' => null,
            'suppressed' => true,
        ], $response->json());

        $five = Disease::factory()->create();
        foreach (range(1, 5) as $day) {
            $this->caseOn(sprintf('2026-04-0%d', $day), $unit, $five);
        }

        $response = $this->apiGet(
            "/api/gis/disease-stats?disease={$five->id}&from=1405/01/01&to=1405/01/31",
            $token
        );
        $response->assertOk();
        $this->assertSame(5, $response->json('cases'));
        $this->assertEquals(50.0, $response->json('rate'));
        $this->assertFalse($response->json('suppressed'));

        $zero = Disease::factory()->create();
        $response = $this->apiGet(
            "/api/gis/disease-stats?disease={$zero->id}&from=1405/01/01&to=1405/01/31",
            $token
        );
        $response->assertOk();
        $this->assertSame(0, $response->json('cases'));
        $this->assertEquals(0.0, $response->json('rate'));
        $this->assertFalse($response->json('suppressed'));
    }

    public function test_region_map_suppresses_small_cells_and_excludes_their_rates_from_breaks(): void
    {
        ['unit' => $root] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($root);
        $disease = Disease::factory()->create();
        $this->ensureUnitType(9, 'خانه بهداشت');

        $province = $this->region('province', null, $this->boundary($this->square(48, 36, 49, 37)));
        $small = $this->region('county', $province, $this->boundary($this->square(48, 36, 48.5, 36.5)));
        $large = $this->region('county', $province, $this->boundary($this->square(48.5, 36, 49, 36.5)));

        $smallUnit = $this->baseUnit($root, $small, 'Small base');
        $largeUnit = $this->baseUnit($root, $large, 'Large base');

        $this->caseOn('2026-04-01', $smallUnit, $disease, $root);
        foreach (range(1, 5) as $day) {
            $this->caseOn(sprintf('2026-04-0%d', $day), $largeUnit, $disease, $root);
        }

        DB::table('unit_populations')->insert([
            ['unit_id' => $smallUnit->id, 'year' => 2026, 'population' => 1000, 'created_at' => now(), 'updated_at' => now()],
            ['unit_id' => $largeUnit->id, 'year' => 2026, 'population' => 1000, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $response = $this->mapFor([
            'disease' => $disease,
            'token' => $token,
        ], ['zoom' => 8, 'from' => '1405/01/01', 'to' => '1405/01/31']);

        $response->assertOk();
        $features = $this->featuresByRegion($response);

        $smallProps = $features[$small->id]['properties'];
        $this->assertNull($smallProps['cases']);
        $this->assertNull($smallProps['rate']);
        $this->assertNull($smallProps['class']);
        $this->assertTrue($smallProps['suppressed']);
        $this->assertSame(1000, $smallProps['population']);

        $largeProps = $features[$large->id]['properties'];
        $this->assertSame(5, $largeProps['cases']);
        $this->assertEquals(50.0, $largeProps['rate']);
        $this->assertFalse($largeProps['suppressed']);
        $this->assertNotNull($largeProps['class']);

        // The suppressed small cell's would-be rate (10.0) must not enter
        // the quantile scale; only the large cell's 50.0 does.
        $this->assertEquals([50.0], $response->json('meta.breaks'));
        $this->assertSame(0, $response->json('meta.unmapped_cases'));
        $this->assertFalse($response->json('meta.unmapped_suppressed'));
    }

    public function test_combined_map_and_stats_do_not_reveal_a_suppressed_unit_by_subtraction(): void
    {
        ['unit' => $root] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($root);
        $disease = Disease::factory()->create();
        $this->ensureUnitType(9, 'خانه بهداشت');

        $large = $this->baseUnit($root, null, 'Large base');
        $small = $this->baseUnit($root, null, 'Small base');

        foreach (range(1, 5) as $day) {
            $this->caseOn(sprintf('2026-04-0%d', $day), $large, $disease, $root);
        }
        $this->caseOn('2026-04-06', $small, $disease, $root);

        $map = $this->mapFor([
            'disease' => $disease,
            'token' => $token,
        ], ['zoom' => 9, 'from' => '1405/01/01', 'to' => '1405/01/31']);

        $map->assertOk();

        $byUnit = [];
        foreach ($map->json('features') as $feature) {
            $byUnit[$feature['properties']['unit_id']] = $feature['properties'];
        }

        $this->assertSame(5, $byUnit[$large->id]['cases']);
        $this->assertFalse($byUnit[$large->id]['suppressed']);
        $this->assertNull($byUnit[$small->id]['cases']);
        $this->assertTrue($byUnit[$small->id]['suppressed']);

        $stats = $this->apiGet(
            "/api/gis/disease-stats?disease={$disease->id}&from=1405/01/01&to=1405/01/31",
            $token
        );
        $stats->assertOk();

        // Total = 6 (5 + 1). An exact total would let `total - disclosed 5`
        // disclose the suppressed unit as 1; complementary suppression hides
        // the total too while keeping the per-unit map threshold at K=5.
        $this->assertNull($stats->json('cases'));
        $this->assertNull($stats->json('rate'));
        $this->assertTrue($stats->json('suppressed'));
    }

    public function test_one_day_window_matches_the_whole_jalali_month(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($unit);
        $disease = Disease::factory()->create();

        // Five cases in Farvardin 1405 and one in Ordibehesht 1405.
        foreach (range(1, 5) as $day) {
            $this->caseOn(sprintf('2026-04-0%d', $day), $unit, $disease);
        }
        $this->caseOn('2026-05-01', $unit, $disease);

        $oneDayStats = $this->apiGet(
            "/api/gis/disease-stats?disease={$disease->id}&from=1405/01/15&to=1405/01/15",
            $token
        );
        $wholeMonthStats = $this->apiGet(
            "/api/gis/disease-stats?disease={$disease->id}&from=1405/01/01&to=1405/01/31",
            $token
        );
        $otherMonthStats = $this->apiGet(
            "/api/gis/disease-stats?disease={$disease->id}&from=1405/02/01&to=1405/02/31",
            $token
        );

        $oneDayStats->assertOk();
        $wholeMonthStats->assertOk();
        $otherMonthStats->assertOk();
        $this->assertSame($wholeMonthStats->json(), $oneDayStats->json());
        $this->assertSame(5, $oneDayStats->json('cases'));
        $this->assertNotSame($wholeMonthStats->json(), $otherMonthStats->json());

        $fixture = ['disease' => $disease, 'token' => $token];
        $oneDayMap = $this->mapFor($fixture, [
            'zoom' => 9,
            'from' => '1405/01/15',
            'to' => '1405/01/15',
        ]);
        $wholeMonthMap = $this->mapFor($fixture, [
            'zoom' => 9,
            'from' => '1405/01/01',
            'to' => '1405/01/31',
        ]);

        $oneDayMap->assertOk();
        $wholeMonthMap->assertOk();
        $this->assertSame($wholeMonthMap->json(), $oneDayMap->json());
    }

    public function test_unit_map_unmapped_cases_suppress_a_small_unit_when_bbox_hides_all_markers(): void
    {
        ['unit' => $root] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($root);
        $disease = Disease::factory()->create();
        $this->ensureUnitType(9, 'خانه بهداشت');

        $large = $this->baseUnit($root, null, 'Large base');
        $small = $this->baseUnit($root, null, 'Small base');

        foreach (range(1, 10) as $day) {
            $this->caseOn(sprintf('2026-04-%02d', $day), $large, $disease, $root);
        }
        $this->caseOn('2026-04-11', $small, $disease, $root);
        $this->caseOn('2026-04-12', $small, $disease, $root);

        $fixture = ['disease' => $disease, 'token' => $token];
        $query = [
            'zoom' => DiseaseMapService::ZOOM_SWITCH,
            'from' => '1405/01/01',
            'to' => '1405/01/31',
            'unit_id' => $root->id,
        ];

        $visible = $this->mapFor($fixture, $query)->assertOk();

        $byUnit = [];
        foreach ($visible->json('features') as $feature) {
            $byUnit[$feature['properties']['unit_id']] = $feature['properties'];
        }

        $this->assertSame(10, $byUnit[$large->id]['cases']);
        $this->assertFalse($byUnit[$large->id]['suppressed']);
        $this->assertNull($byUnit[$small->id]['cases']);
        $this->assertTrue($byUnit[$small->id]['suppressed']);
        $this->assertSame(0, $visible->json('meta.unmapped_cases'));
        $this->assertFalse($visible->json('meta.unmapped_suppressed'));

        // An empty viewport puts every marker's cases into unmapped; without
        // the small-cell rule 12 - 10 would disclose the 2-case unit month.
        $empty = $this->mapFor($fixture, $query + ['bbox' => '0,0,1,1'])->assertOk();

        $this->assertSame([], $empty->json('features'));
        $this->assertNull($empty->json('meta.unmapped_cases'));
        $this->assertTrue($empty->json('meta.unmapped_suppressed'));
    }

    public function test_region_feature_suppresses_when_a_constituent_unit_has_a_small_month_cell(): void
    {
        ['unit' => $root] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($root);
        $disease = Disease::factory()->create();
        $this->ensureUnitType(9, 'خانه بهداشت');

        $province = $this->region('province', null, $this->boundary($this->square(48, 36, 49, 37)));
        $county = $this->region('county', $province, $this->boundary($this->square(48, 36, 48.5, 36.5)));

        $large = $this->baseUnit($root, $county, 'Large base');
        $small = $this->baseUnit($root, $county, 'Small base');

        foreach (range(1, 10) as $day) {
            $this->caseOn(sprintf('2026-04-%02d', $day), $large, $disease, $root);
        }
        $this->caseOn('2026-04-11', $small, $disease, $root);
        $this->caseOn('2026-04-12', $small, $disease, $root);

        DB::table('unit_populations')->insert([
            'unit_id' => $large->id,
            'year' => 2026,
            'population' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->mapFor([
            'disease' => $disease,
            'token' => $token,
        ], [
            'zoom' => 8,
            'from' => '1405/01/01',
            'to' => '1405/01/31',
            'unit_id' => $root->id,
        ])->assertOk();

        $features = $this->featuresByRegion($response);
        $this->assertArrayHasKey($county->id, $features);

        $props = $features[$county->id]['properties'];
        $this->assertSame('county', $props['level']);
        $this->assertNull($props['cases']);
        $this->assertNull($props['rate']);
        $this->assertNull($props['class']);
        $this->assertTrue($props['suppressed']);
        $this->assertSame(1000, $props['population']);
        $this->assertSame([], $response->json('meta.breaks'));
    }

    public function test_province_fallback_suppresses_when_a_county_has_a_small_unit_month_cell(): void
    {
        ['unit' => $root] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($root);
        $disease = Disease::factory()->create();
        $this->ensureUnitType(9, 'خانه بهداشت');

        $province = $this->region('province', null, $this->boundary($this->square(48, 36, 49, 37)));
        // The county has no boundary, so the province must fall back to a
        // single province polygon summing the county plus any direct units.
        $county = $this->region('county', $province, null);

        $large = $this->baseUnit($root, $county, 'Large base');
        $small = $this->baseUnit($root, $county, 'Small base');

        foreach (range(1, 10) as $day) {
            $this->caseOn(sprintf('2026-04-%02d', $day), $large, $disease, $root);
        }
        $this->caseOn('2026-04-11', $small, $disease, $root);
        $this->caseOn('2026-04-12', $small, $disease, $root);

        DB::table('unit_populations')->insert([
            'unit_id' => $large->id,
            'year' => 2026,
            'population' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->mapFor([
            'disease' => $disease,
            'token' => $token,
        ], [
            'zoom' => 8,
            'from' => '1405/01/01',
            'to' => '1405/01/31',
            'unit_id' => $root->id,
        ])->assertOk();

        $features = $this->featuresByRegion($response);
        $this->assertArrayHasKey($province->id, $features);
        $this->assertArrayNotHasKey($county->id, $features);

        $props = $features[$province->id]['properties'];
        $this->assertSame('province', $props['level']);
        $this->assertNull($props['cases']);
        $this->assertNull($props['rate']);
        $this->assertNull($props['class']);
        $this->assertTrue($props['suppressed']);
        $this->assertSame(1000, $props['population']);
    }

    public function test_region_unmapped_cases_suppress_when_a_dropped_province_contains_a_small_unit(): void
    {
        ['unit' => $root] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($root);
        $disease = Disease::factory()->create();
        $this->ensureUnitType(9, 'خانه بهداشت');

        $province = $this->region('province', null, null);
        $county = $this->region('county', $province, $this->boundary($this->square(48, 36, 48.5, 36.5)));
        // The second county keeps the fallback path incomplete while the
        // province itself has no boundary to draw on.
        $this->region('county', $province, $this->boundary($this->square(48.5, 36, 49, 36.5)));

        $large = $this->baseUnit($root, $county, 'Large base');
        $small = $this->baseUnit($root, $county, 'Small base');

        foreach (range(1, 10) as $day) {
            $this->caseOn(sprintf('2026-04-%02d', $day), $large, $disease, $root);
        }
        $this->caseOn('2026-04-11', $small, $disease, $root);
        $this->caseOn('2026-04-12', $small, $disease, $root);

        $response = $this->mapFor([
            'disease' => $disease,
            'token' => $token,
        ], [
            'zoom' => 8,
            'from' => '1405/01/01',
            'to' => '1405/01/31',
            'unit_id' => $root->id,
        ])->assertOk();

        $this->assertSame([], $response->json('features'));
        $this->assertNull($response->json('meta.unmapped_cases'));
        $this->assertTrue($response->json('meta.unmapped_suppressed'));
    }

    public function test_overlapping_time_windows_suppress_a_small_month_cell_in_stats(): void
    {
        ['unit' => $root] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($root);
        $disease = Disease::factory()->create();
        $this->ensureUnitType(9, 'خانه بهداشت');

        $unit = $this->baseUnit($root, null, 'Unit U');

        foreach (range(1, 10) as $day) {
            $this->caseOn(sprintf('2026-04-%02d', $day), $unit, $disease, $root);
        }
        $this->caseOn('2026-05-01', $unit, $disease, $root);
        $this->caseOn('2026-05-02', $unit, $disease, $root);

        DB::table('unit_populations')->insert([
            'unit_id' => $unit->id,
            'year' => 2026,
            'population' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $statsUrl = "/api/gis/disease-stats?disease={$disease->id}&unit_id={$root->id}";

        $both = $this->apiGet($statsUrl.'&from=1405/01/01&to=1405/02/31', $token)->assertOk();
        $farvardin = $this->apiGet($statsUrl.'&from=1405/01/01&to=1405/01/31', $token)->assertOk();
        $ordibehesht = $this->apiGet($statsUrl.'&from=1405/02/01&to=1405/02/31', $token)->assertOk();

        $this->assertNull($both->json('cases'));
        $this->assertNull($both->json('rate'));
        $this->assertTrue($both->json('suppressed'));
        $this->assertSame(1000, $both->json('population'));

        $this->assertSame(10, $farvardin->json('cases'));
        $this->assertEquals(100.0, $farvardin->json('rate'));
        $this->assertFalse($farvardin->json('suppressed'));

        $this->assertNull($ordibehesht->json('cases'));
        $this->assertTrue($ordibehesht->json('suppressed'));
    }

    public function test_two_month_unit_marker_is_suppressed_by_a_small_month_cell(): void
    {
        ['unit' => $root] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($root);
        $disease = Disease::factory()->create();
        $this->ensureUnitType(9, 'خانه بهداشت');

        $unit = $this->baseUnit($root, null, 'Unit U');

        foreach (range(1, 10) as $day) {
            $this->caseOn(sprintf('2026-04-%02d', $day), $unit, $disease, $root);
        }
        $this->caseOn('2026-05-01', $unit, $disease, $root);
        $this->caseOn('2026-05-02', $unit, $disease, $root);

        $fixture = ['disease' => $disease, 'token' => $token];
        $farvardin = $this->mapFor($fixture, [
            'zoom' => DiseaseMapService::ZOOM_SWITCH,
            'from' => '1405/01/01',
            'to' => '1405/01/31',
            'unit_id' => $root->id,
        ])->assertOk();
        $both = $this->mapFor($fixture, [
            'zoom' => DiseaseMapService::ZOOM_SWITCH,
            'from' => '1405/01/01',
            'to' => '1405/02/31',
            'unit_id' => $root->id,
        ])->assertOk();

        $farvardinProps = collect($farvardin->json('features'))
            ->firstWhere('id', 'unit:'.$unit->id)['properties'];
        $bothProps = collect($both->json('features'))
            ->firstWhere('id', 'unit:'.$unit->id)['properties'];

        $this->assertSame(10, $farvardinProps['cases']);
        $this->assertFalse($farvardinProps['suppressed']);
        $this->assertNull($bothProps['cases']);
        $this->assertTrue($bothProps['suppressed']);
    }

    public function test_healthy_unit_month_cells_keep_stats_map_and_unmapped_exact(): void
    {
        ['unit' => $root] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($root);
        $disease = Disease::factory()->create();
        $this->ensureUnitType(9, 'خانه بهداشت');
        $this->ensureUnitType(1, 'ستاد');

        $province = $this->region('province', null, $this->boundary($this->square(48, 36, 49, 37)));
        $county = $this->region('county', $province, $this->boundary($this->square(48, 36, 48.5, 36.5)));

        $large = $this->baseUnit($root, $county, 'Large base');
        $zero = $this->baseUnit($root, $county, 'Zero base');

        $nonBase = Unit::factory()->create([
            'name' => 'Non-base',
            'parent_id' => $root->id,
            'region_id' => $county->id,
            'unit_type_id' => 1,
            'is_active' => true,
        ]);
        $unmapped = Unit::factory()->create([
            'name' => 'No region',
            'parent_id' => $root->id,
            'region_id' => null,
            'unit_type_id' => 1,
            'is_active' => true,
        ]);

        foreach (range(1, 5) as $day) {
            $this->caseOn(sprintf('2026-04-%02d', $day), $large, $disease, $root);
            $this->caseOn(sprintf('2026-05-%02d', $day), $large, $disease, $root);
            $this->caseOn(sprintf('2026-04-%02d', $day + 5), $nonBase, $disease, $root);
            $this->caseOn(sprintf('2026-04-%02d', $day + 10), $unmapped, $disease, $root);
        }

        DB::table('unit_populations')->insert([
            'unit_id' => $large->id,
            'year' => 2026,
            'population' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $range = ['from' => '1405/01/01', 'to' => '1405/02/31', 'unit_id' => $root->id];

        $stats = $this->apiGet(
            "/api/gis/disease-stats?disease={$disease->id}&from=1405/01/01&to=1405/02/31&unit_id={$root->id}",
            $token
        )->assertOk();

        $this->assertSame(20, $stats->json('cases'));
        $this->assertSame(1000, $stats->json('population'));
        $this->assertEquals(200.0, $stats->json('rate'));
        $this->assertFalse($stats->json('suppressed'));

        $fixture = ['disease' => $disease, 'token' => $token];

        $unitMap = $this->mapFor($fixture, ['zoom' => DiseaseMapService::ZOOM_SWITCH] + $range)->assertOk();

        $byUnit = [];
        foreach ($unitMap->json('features') as $feature) {
            $byUnit[$feature['properties']['unit_id']] = $feature['properties'];
        }

        $this->assertSame(10, $byUnit[$large->id]['cases']);
        $this->assertFalse($byUnit[$large->id]['suppressed']);
        $this->assertSame(0, $byUnit[$zero->id]['cases']);
        $this->assertFalse($byUnit[$zero->id]['suppressed']);
        $this->assertSame(10, $unitMap->json('meta.unmapped_cases'));
        $this->assertFalse($unitMap->json('meta.unmapped_suppressed'));

        $regionMap = $this->mapFor($fixture, ['zoom' => 8] + $range)->assertOk();
        $features = $this->featuresByRegion($regionMap);
        $props = $features[$county->id]['properties'];

        $this->assertSame(15, $props['cases']);
        $this->assertSame(1000, $props['population']);
        $this->assertEquals(150.0, $props['rate']);
        $this->assertNotNull($props['class']);
        $this->assertFalse($props['suppressed']);
        $this->assertSame(5, $regionMap->json('meta.unmapped_cases'));
        $this->assertFalse($regionMap->json('meta.unmapped_suppressed'));
    }
}
