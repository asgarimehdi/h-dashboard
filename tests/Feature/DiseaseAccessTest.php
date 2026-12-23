<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\DiseaseMapController;
use App\Models\Disease;
use App\Models\DiseaseCase;
use App\Models\Region;
use App\Models\Unit;
use App\Models\User;
use App\Services\Disease\DiseaseMapService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Spatie\Permission\Models\Permission;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #1245 — the access contract of the three disease endpoints (spec §4.1/§6).
 *
 * Aggregate payloads are PII-free by construction, the read gate is the
 * existing `gis` group (`gis:read` + `map|bw`), `manage_diseases` is a write
 * permission with no bearing on these reads, the scope is fail-closed, and
 * every route under `api/gis/disease*` is a read.
 */
class DiseaseAccessTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    /**
     * The keys that must never appear in any disease payload (decision 18).
     *
     * @var list<string>
     */
    private const PII_KEYS = [
        'patient_id', 'kod_melli', 'first_name', 'last_name',
        'birth_date', 'gender', 'city', 'fields',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Session::flush();
        Cache::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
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

    private function boundary(string $wkt): int
    {
        return (int) DB::table('boundaries')->insertGetId([
            'boundary' => DB::raw("ST_GeomFromText('{$wkt}', 4326)"),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function square(float $minLon, float $minLat, float $maxLon, float $maxLat): string
    {
        return sprintf(
            'MULTIPOLYGON(((%F %F,%F %F,%F %F,%F %F,%F %F)))',
            $minLon, $minLat, $maxLon, $minLat, $maxLon, $maxLat, $minLon, $maxLat, $minLon, $minLat
        );
    }

    private function region(string $type, ?Region $parent, ?int $boundaryId): Region
    {
        return Region::query()->create([
            'name' => $type.'-'.fake()->unique()->numberBetween(1, 100000),
            'parent_id' => $parent?->id,
            'type' => $type,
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

    private function baseUnit(Unit $parent, ?Region $region, string $name): Unit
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
     * province P (boundary) → county C1 (boundary).
     *
     * `houseX` sits on C1 under the center-A branch; `houseY` sits on C1 under
     * the sibling center-B branch. One case, recorded by center-A staff, on
     * houseX — the mandatory V2/V5 shape of spec §4.1.
     *
     * @return array{province: Unit, centerA: Unit, centerB: Unit, houseX: Unit, houseY: Unit, disease: Disease, provinceToken: string, centerBToken: string}
     */
    private function visibilityFixture(): array
    {
        $province = Unit::factory()->create();
        $centerA = Unit::factory()->create(['parent_id' => $province->id]);
        $centerB = Unit::factory()->create(['parent_id' => $province->id]);

        $this->ensureUnitType(9, 'خانه بهداشت');

        $p = $this->region('province', null, $this->boundary($this->square(48, 36, 49, 37)));
        $c1 = $this->region('county', $p, $this->boundary($this->square(48, 36, 48.5, 36.5)));

        $houseX = $this->baseUnit($centerA, $c1, 'House X');
        $houseY = $this->baseUnit($centerB, $c1, 'House Y');

        $disease = Disease::factory()->create();
        // Five cases on one house clear MIN_CELL, so the count is exact.
        foreach (range(1, 5) as $day) {
            $this->caseOn(sprintf('2026-04-0%d', $day), $houseX, $disease, $centerA);
        }

        return [
            'province' => $province,
            'centerA' => $centerA,
            'centerB' => $centerB,
            'houseX' => $houseX,
            'houseY' => $houseY,
            'disease' => $disease,
            'provinceToken' => $this->tokenForUnit($province),
            'centerBToken' => $this->tokenForUnit($centerB),
        ];
    }

    private function mapQuery(array $fixture, array $query = []): string
    {
        $query = array_merge(['disease' => $fixture['disease']->id, 'zoom' => 8], $query);

        return '/api/gis/disease-map?'.http_build_query($query);
    }

    public function test_all_three_payloads_carry_only_the_pii_whitelist(): void
    {
        $fixture = $this->visibilityFixture();

        $diseases = $this->apiGet('/api/gis/diseases', $fixture['provinceToken'])->assertOk();
        $stats = $this->apiGet(
            "/api/gis/disease-stats?disease={$fixture['disease']->id}",
            $fixture['provinceToken']
        )->assertOk();
        $regionMap = $this->apiGet($this->mapQuery($fixture), $fixture['provinceToken'])->assertOk();
        $unitMap = $this->apiGet(
            $this->mapQuery($fixture, ['zoom' => DiseaseMapService::ZOOM_SWITCH]),
            $fixture['provinceToken']
        )->assertOk();

        foreach ([$diseases, $stats, $regionMap, $unitMap] as $response) {
            foreach (self::PII_KEYS as $key) {
                $this->assertStringNotContainsString($key, $response->getContent());
            }
        }

        // The catalogue is exactly the three public columns.
        $this->assertSame(['id', 'name_fa', 'slug'], array_keys($diseases->json()[0]));

        // The stats envelope is exactly cases / population / rate / suppressed.
        $this->assertSame(
            ['cases', 'population', 'rate', 'suppressed'],
            array_keys($stats->json())
        );

        // Region feature properties are the exact whitelist, with the exact
        // meta keys beside them.
        foreach ($regionMap->json('features') as $feature) {
            $this->assertSame(
                ['type', 'id', 'geometry', 'properties'],
                array_keys($feature)
            );
            $this->assertSame(
                ['level', 'region_id', 'name', 'cases', 'population', 'rate', 'class', 'suppressed'],
                array_keys($feature['properties'])
            );
        }
        $this->assertSame(
            ['level', 'zoom_switch', 'classes', 'breaks', 'fallback_provinces', 'unmapped_cases', 'unmapped_suppressed'],
            array_keys($regionMap->json('meta'))
        );

        // Unit markers carry the suppression flag too.
        foreach ($unitMap->json('features') as $feature) {
            $this->assertSame(
                ['level', 'unit_id', 'name', 'cases', 'suppressed'],
                array_keys($feature['properties'])
            );
        }
        $this->assertSame(
            ['level', 'zoom_switch', 'classes', 'breaks', 'fallback_provinces', 'unmapped_cases', 'unmapped_suppressed'],
            array_keys($unitMap->json('meta'))
        );
    }

    public function test_map_reads_do_not_require_manage_diseases(): void
    {
        // A plain `map` holder reads every aggregate — `manage_diseases` is a
        // write permission and these endpoints have no write.
        ['unit' => $unit] = $this->createUserWithUnit(['map']);
        $token = $this->tokenForUnit($unit);
        $disease = Disease::factory()->create();

        $this->apiGet('/api/gis/diseases', $token)->assertOk();
        $this->apiGet("/api/gis/disease-stats?disease={$disease->id}", $token)->assertOk();
        $this->apiGet("/api/gis/disease-map?disease={$disease->id}", $token)->assertOk();
    }

    public function test_manage_diseases_alone_cannot_read_the_disease_endpoints(): void
    {
        // `manage_diseases` is owned by #1242 and deliberately NOT seeded;
        // create it here only to prove the read gate ignores it. Adding it to
        // the seeder from this test would leak a write permission everywhere.
        Permission::firstOrCreate(['name' => 'manage_diseases']);

        $unit = Unit::factory()->create();
        $user = User::factory()->create();
        $user->person()->update(['u_id' => $unit->id]);
        $user->givePermissionTo('manage_diseases');
        $token = $this->createApiToken($user, ['gis:read']);
        $disease = Disease::factory()->create();

        $this->apiGet('/api/gis/diseases', $token)->assertForbidden();
        $this->apiGet("/api/gis/disease-stats?disease={$disease->id}", $token)->assertForbidden();
        $this->apiGet("/api/gis/disease-map?disease={$disease->id}", $token)->assertForbidden();
    }

    public function test_an_empty_scope_sees_zero_and_no_features(): void
    {
        $disease = Disease::factory()->create();

        // A case exists in the world — the empty scope must not see it.
        $unit = Unit::factory()->create();
        $this->caseOn('2026-04-01', $unit, $disease);

        $user = User::factory()->create();
        $user->person()->update(['u_id' => null]);
        $user->givePermissionTo('map');
        $token = $this->createApiToken($user, ['gis:read']);

        $this->apiGet("/api/gis/disease-stats?disease={$disease->id}", $token)
            ->assertOk()
            ->assertJson([
                'cases' => 0,
                'population' => null,
                'rate' => null,
                'suppressed' => false,
            ]);

        $this->apiGet("/api/gis/disease-map?disease={$disease->id}", $token)
            ->assertOk()
            ->assertJsonCount(0, 'features');
    }

    public function test_the_disease_gis_routes_are_read_only(): void
    {
        $routes = collect(app(Router::class)->getRoutes())
            ->filter(fn (Route $route) => str_starts_with($route->uri(), 'api/gis/disease'))
            ->values();

        $this->assertSame(
            ['api/gis/disease-map', 'api/gis/disease-stats', 'api/gis/diseases'],
            $routes->map(fn (Route $route) => $route->uri())->sort()->values()->all()
        );

        foreach ($routes as $route) {
            $this->assertContains('GET', $route->methods());
            $this->assertEmpty(
                array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods()),
                "Route '{$route->uri()}' must not accept a write method."
            );
            $this->assertSame(
                DiseaseMapController::class,
                $route->getControllerClass(),
                "Route '{$route->uri()}' must be served by the aggregate controller."
            );
        }
    }

    /**
     * root → centerA → houseA, root → centerB → houseB.
     *
     * @return array{root: Unit, centerA: Unit, centerB: Unit, houseA: Unit, houseB: Unit, disease: Disease, rootToken: string, centerBToken: string}
     */
    private function orgFilterFixture(): array
    {
        $root = Unit::factory()->create(['name' => 'Province root']);
        $centerA = Unit::factory()->create(['parent_id' => $root->id, 'name' => 'Center A']);
        $centerB = Unit::factory()->create(['parent_id' => $root->id, 'name' => 'Center B']);

        $this->ensureUnitType(9, 'خانه بهداشت');
        $houseA = $this->baseUnit($centerA, null, 'House A');
        $houseB = $this->baseUnit($centerB, null, 'House B');

        $disease = Disease::factory()->create();

        foreach (range(1, 5) as $day) {
            $this->caseOn(sprintf('2026-04-0%d', $day), $houseA, $disease, $centerA);
            $this->caseOn(sprintf('2026-04-0%d', $day), $houseB, $disease, $centerB);
        }

        return [
            'root' => $root,
            'centerA' => $centerA,
            'centerB' => $centerB,
            'houseA' => $houseA,
            'houseB' => $houseB,
            'disease' => $disease,
            'rootToken' => $this->tokenForUnit($root),
            'centerBToken' => $this->tokenForUnit($centerB),
        ];
    }

    public function test_org_scope_filter_narrows_stats_and_map_to_the_selected_subtree(): void
    {
        $fixture = $this->orgFilterFixture();

        $allStats = $this->apiGet(
            "/api/gis/disease-stats?disease={$fixture['disease']->id}",
            $fixture['rootToken']
        )->assertOk();
        $this->assertSame(10, $allStats->json('cases'));

        $filteredStats = $this->apiGet(
            "/api/gis/disease-stats?disease={$fixture['disease']->id}&unit_id={$fixture['centerA']->id}",
            $fixture['rootToken']
        )->assertOk();
        $this->assertSame(5, $filteredStats->json('cases'));
        $this->assertFalse($filteredStats->json('suppressed'));

        $filteredMap = $this->apiGet(
            $this->mapQuery($fixture, [
                'zoom' => DiseaseMapService::ZOOM_SWITCH,
                'unit_id' => $fixture['centerA']->id,
            ]),
            $fixture['rootToken']
        )->assertOk();

        $this->assertSame(
            ['unit:'.$fixture['houseA']->id],
            array_column($filteredMap->json('features'), 'id')
        );
        $this->assertSame(5, $filteredMap->json('features.0.properties.cases'));

        // The ancestor root includes both centres (subtree filter is inclusive).
        $rootMap = $this->apiGet(
            $this->mapQuery($fixture, [
                'zoom' => DiseaseMapService::ZOOM_SWITCH,
                'unit_id' => $fixture['root']->id,
            ]),
            $fixture['rootToken']
        )->assertOk();
        $this->assertEqualsCanonicalizing(
            ['unit:'.$fixture['houseA']->id, 'unit:'.$fixture['houseB']->id],
            array_column($rootMap->json('features'), 'id')
        );
    }

    public function test_org_scope_filter_is_fail_closed_for_out_of_scope_units(): void
    {
        $fixture = $this->orgFilterFixture();

        // Center B's user asks for sibling Center A: no data, never Center A's total.
        $siblingStats = $this->apiGet(
            "/api/gis/disease-stats?disease={$fixture['disease']->id}&unit_id={$fixture['centerA']->id}",
            $fixture['centerBToken']
        )->assertOk();
        $this->assertSame(
            ['cases' => 0, 'population' => null, 'rate' => null, 'suppressed' => false],
            $siblingStats->json()
        );

        $siblingMap = $this->apiGet(
            $this->mapQuery($fixture, [
                'zoom' => DiseaseMapService::ZOOM_SWITCH,
                'unit_id' => $fixture['centerA']->id,
            ]),
            $fixture['centerBToken']
        )->assertOk();
        $this->assertSame([], $siblingMap->json('features'));

        // An out-of-scope ancestor of the caller's accessible unit is also
        // rejected (the requested root itself must be accessible).
        $ancestorStats = $this->apiGet(
            "/api/gis/disease-stats?disease={$fixture['disease']->id}&unit_id={$fixture['root']->id}",
            $fixture['centerBToken']
        )->assertOk();
        $this->assertSame(0, $ancestorStats->json('cases'));

        $ancestorMap = $this->apiGet(
            $this->mapQuery($fixture, [
                'zoom' => DiseaseMapService::ZOOM_SWITCH,
                'unit_id' => $fixture['root']->id,
            ]),
            $fixture['centerBToken']
        )->assertOk();
        $this->assertSame([], $ancestorMap->json('features'));
    }

    public function test_org_scope_filter_is_part_of_the_cache_key(): void
    {
        $fixture = $this->orgFilterFixture();

        $rootUrl = "/api/gis/disease-stats?disease={$fixture['disease']->id}&from=1405/01/01&to=1405/01/31";
        $childUrl = $rootUrl."&unit_id={$fixture['centerA']->id}";

        $this->assertSame(10, $this->apiGet($rootUrl, $fixture['rootToken'])->assertOk()->json('cases'));
        $this->assertSame(5, $this->apiGet($childUrl, $fixture['rootToken'])->assertOk()->json('cases'));
        // Reading again must keep both cache entries distinct.
        $this->assertSame(10, $this->apiGet($rootUrl, $fixture['rootToken'])->assertOk()->json('cases'));

        $allMap = $this->apiGet(
            $this->mapQuery($fixture, ['zoom' => DiseaseMapService::ZOOM_SWITCH]),
            $fixture['rootToken']
        )->assertOk();
        $childMap = $this->apiGet(
            $this->mapQuery($fixture, [
                'zoom' => DiseaseMapService::ZOOM_SWITCH,
                'unit_id' => $fixture['centerA']->id,
            ]),
            $fixture['rootToken']
        )->assertOk();

        $this->assertCount(2, $allMap->json('features'));
        $this->assertCount(1, $childMap->json('features'));
    }

    public function test_an_unrelated_house_sees_none_of_another_houses_cases(): void
    {
        $fixture = $this->visibilityFixture();

        // V2: the staff-level record about houseX is visible up the tree —
        // the province sees the case in stats and in the county polygon.
        $stats = $this->apiGet(
            "/api/gis/disease-stats?disease={$fixture['disease']->id}",
            $fixture['provinceToken']
        )->assertOk();
        $this->assertSame(5, $stats->json('cases'));
        $this->assertFalse($stats->json('suppressed'));

        $map = $this->apiGet($this->mapQuery($fixture), $fixture['provinceToken'])->assertOk();
        $this->assertCount(1, $map->json('features'));
        $this->assertSame(5, $map->json('features.0.properties.cases'));
        $this->assertFalse($map->json('features.0.properties.suppressed'));

        // V5: houseY's branch sees none of it — zero cases, a zero-count
        // polygon, and houseX absent from the marker layer.
        $otherStats = $this->apiGet(
            "/api/gis/disease-stats?disease={$fixture['disease']->id}",
            $fixture['centerBToken']
        )->assertOk();
        $this->assertSame(0, $otherStats->json('cases'));
        $this->assertFalse($otherStats->json('suppressed'));

        $otherMap = $this->apiGet($this->mapQuery($fixture), $fixture['centerBToken'])->assertOk();

        foreach ($otherMap->json('features') as $feature) {
            $this->assertSame(0, $feature['properties']['cases']);
            $this->assertFalse($feature['properties']['suppressed']);
        }

        $this->assertSame(0, $otherMap->json('meta.unmapped_cases'));
        $this->assertFalse($otherMap->json('meta.unmapped_suppressed'));

        $unitMap = $this->apiGet(
            $this->mapQuery($fixture, ['zoom' => DiseaseMapService::ZOOM_SWITCH]),
            $fixture['centerBToken']
        )->assertOk();

        $this->assertSame(
            ['unit:'.$fixture['houseY']->id],
            array_column($unitMap->json('features'), 'id')
        );
    }
}
