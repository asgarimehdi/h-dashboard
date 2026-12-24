<?php

namespace App\Services\Disease;

use App\Support\BaseUnitTypes;
use App\Support\QuantileBuckets;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * GeoJSON builder for the disease map (issue #1245, spec §6).
 *
 * Two shapes share one entry point:
 *   - `zoom < ZOOM_SWITCH` → region choropleth (county, per-province fallback)
 *   - `zoom >= ZOOM_SWITCH` → unit markers
 *
 * The service is pure: scope ids and dates are arguments, never `auth()` or
 * `session()`, so it runs in a queue worker too (#836). Caching lives in the
 * controller. Features never carry PII — only counts, rates and the
 * organizational name.
 */
final class DiseaseMapService
{
    /**
     * The single source of the region/unit boundary in the map. It is returned
     * in `meta.zoom_switch` so the client never hard-codes 9.
     */
    public const ZOOM_SWITCH = 9;

    public function __construct(private readonly DiseaseAggregationService $aggregation) {}

    /**
     * @param  array<int>  $accessibleIds
     * @param  array{minLon: float, minLat: float, maxLon: float, maxLat: float}|null  $bbox
     * @return array{features: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function map(
        int $diseaseId,
        array $accessibleIds,
        Carbon $from,
        Carbon $to,
        int $zoom,
        ?array $bbox
    ): array {
        if ($zoom >= self::ZOOM_SWITCH) {
            return $this->unitMap($diseaseId, $accessibleIds, $from, $to, $bbox);
        }

        return $this->regionMap($diseaseId, $accessibleIds, $from, $to, $bbox);
    }

    /**
     * The accessible base units that can carry a marker: active, a base type,
     * and with coordinates. Ordered by id for a deterministic layer.
     *
     * @param  array<int>  $accessibleIds
     * @return list<int>
     */
    public function baseUnitIds(array $accessibleIds): array
    {
        return $this->baseUnitQuery($accessibleIds, null)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @param  array<int>  $accessibleIds
     * @param  array{minLon: float, minLat: float, maxLon: float, maxLat: float}|null  $bbox
     */
    private function baseUnitQuery(array $accessibleIds, ?array $bbox): Builder
    {
        $query = DB::table('units')
            ->whereIn('id', $accessibleIds)
            ->whereIn('unit_type_id', BaseUnitTypes::IDS)
            ->where('is_active', true)
            ->whereNotNull('lat')
            ->whereNotNull('lng');

        if ($bbox !== null) {
            $query->whereBetween('lat', [$bbox['minLat'], $bbox['maxLat']])
                ->whereBetween('lng', [$bbox['minLon'], $bbox['maxLon']]);
        }

        return $query->orderBy('id');
    }

    /**
     * Unit markers above the zoom switch.
     *
     * Two queries: the base units and the per-unit counts (over the WHOLE
     * scope, so cases on non-base units are reported as unmapped rather than
     * silently dropped).
     *
     * @param  array<int>  $accessibleIds
     * @param  array{minLon: float, minLat: float, maxLon: float, maxLat: float}|null  $bbox
     * @return array{features: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    private function unitMap(
        int $diseaseId,
        array $accessibleIds,
        Carbon $from,
        Carbon $to,
        ?array $bbox
    ): array {
        $units = $this->baseUnitQuery($accessibleIds, $bbox)
            ->get(['id', 'name', 'lat', 'lng']);

        $summary = $this->aggregation->unitCellSummary($diseaseId, $accessibleIds, $from, $to);
        $counts = $summary['counts'];
        $smallUnitIds = $summary['smallUnitIds'];

        $features = [];
        $placedCases = 0;
        $placedUnitIds = [];

        foreach ($units as $unit) {
            $unitId = (int) $unit->id;
            $cases = $counts[$unitId] ?? 0;
            $placedCases += $cases;
            $placedUnitIds[$unitId] = true;
            $suppressed = $this->aggregation->isSuppressed($cases) || isset($smallUnitIds[$unitId]);

            $features[] = [
                'type' => 'Feature',
                'id' => 'unit:'.$unit->id,
                'geometry' => [
                    'type' => 'Point',
                    'coordinates' => [(float) $unit->lng, (float) $unit->lat],
                ],
                'properties' => [
                    'level' => 'unit',
                    'unit_id' => $unitId,
                    'name' => $unit->name,
                    'cases' => $suppressed ? null : $cases,
                    'suppressed' => $suppressed,
                ],
            ];
        }

        $hasSmallUnmappedUnit = false;

        foreach (array_keys($smallUnitIds) as $unitId) {
            if (! isset($placedUnitIds[$unitId])) {
                $hasSmallUnmappedUnit = true;

                break;
            }
        }

        $unmappedSuppression = $this->aggregation->suppress(
            max(0, array_sum($counts) - $placedCases)
        );
        $unmappedSuppressed = $unmappedSuppression['suppressed'] || $hasSmallUnmappedUnit;

        return [
            'features' => $features,
            'meta' => [
                'level' => 'unit',
                'zoom_switch' => self::ZOOM_SWITCH,
                'classes' => 0,
                'breaks' => [],
                'fallback_provinces' => 0,
                'unmapped_cases' => $unmappedSuppressed ? null : $unmappedSuppression['cases'],
                'unmapped_suppressed' => $unmappedSuppressed,
            ],
        ];
    }

    /**
     * County polygons with a per-province, all-or-nothing fallback:
     * a province whose counties are incomplete renders as ONE province polygon
     * (never a centroid, never a half-empty county layer). The enumeration is
     * scope-aware: only regions holding an accessible unit (plus their parent
     * province) are considered, and the fallback also covers "not every county
     * is in scope".
     *
     * @param  array<int>  $accessibleIds
     * @param  array{minLon: float, minLat: float, maxLon: float, maxLat: float}|null  $bbox
     * @return array{features: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    private function regionMap(
        int $diseaseId,
        array $accessibleIds,
        Carbon $from,
        Carbon $to,
        ?array $bbox
    ): array {
        $counts = $this->aggregation->regionCaseCounts($diseaseId, $accessibleIds, $from, $to);
        $populations = $this->aggregation->regionPopulations($accessibleIds);
        $smallUnitIds = $this->aggregation->unitCellSummary($diseaseId, $accessibleIds, $from, $to)['smallUnitIds'];
        $smallUnitRegions = $smallUnitIds === []
            ? []
            : DB::table('units')
                ->whereIn('id', array_keys($smallUnitIds))
                ->pluck('region_id', 'id')
                ->all();
        $smallRegionIds = [];

        foreach ($smallUnitRegions as $regionId) {
            if ($regionId !== null) {
                $smallRegionIds[(int) $regionId] = true;
            }
        }

        $provinces = [];
        $countiesByProvince = [];
        $scopedCountyCounts = [];
        $boundaryIds = [];
        $regionParents = [];
        $placedRegionIds = [];

        $unitRegions = DB::table('units')
            ->select('region_id')
            ->whereIn('id', $accessibleIds)
            ->whereNotNull('region_id');

        $regions = DB::table('regions')
            ->whereIn('regions.type', ['province', 'county'])
            ->where(function ($query) use ($unitRegions): void {
                $query->whereIn('regions.id', $unitRegions)                  // the region the unit sits in
                    ->orWhereIn('regions.id', DB::table('regions as c')      // the province of an in-scope county
                        ->select('c.parent_id')
                        ->where('c.type', 'county')
                        ->whereIn('c.id', $unitRegions));
            })
            ->orderBy('regions.id')
            ->get([
                'regions.id',
                'regions.name',
                'regions.parent_id',
                'regions.type',
                'regions.boundary_id',
                DB::raw("(SELECT COUNT(*) FROM regions c2 WHERE c2.parent_id = regions.id AND c2.type = 'county') AS county_total"),
            ]);

        foreach ($regions as $region) {
            $regionId = (int) $region->id;
            $regionParents[$regionId] = $region->parent_id === null ? null : (int) $region->parent_id;

            if ($region->boundary_id !== null) {
                $boundaryIds[(int) $region->boundary_id] = true;
            }

            if ($region->type === 'province') {
                $provinces[] = $region;
            } else {
                $countiesByProvince[(int) $region->parent_id][] = $region;
                $scopedCountyCounts[(int) $region->parent_id] = ($scopedCountyCounts[(int) $region->parent_id] ?? 0) + 1;
            }
        }

        // A small unit's province aggregate contains it too when the unit sits
        // in a county below that province.
        foreach (array_keys($smallRegionIds) as $regionId) {
            $parentId = $regionParents[$regionId] ?? null;

            if ($parentId !== null) {
                $smallRegionIds[$parentId] = true;
            }
        }

        $geometries = $this->geometries(array_keys($boundaryIds), $bbox);

        /** @var list<array{region: object, level: string, cases: int|null, suppressed: bool, population: int|null, rate: float|null}> $plans */
        $plans = [];
        $fallbackProvinces = 0;
        $placedCases = 0;

        foreach ($provinces as $province) {
            $counties = $countiesByProvince[(int) $province->id] ?? [];
            $allCountiesMapped = $counties !== []
                && ($scopedCountyCounts[(int) $province->id] ?? 0) === (int) $province->county_total
                && $this->everyBoundaryMapped($counties);

            if ($allCountiesMapped) {
                foreach ($counties as $county) {
                    $countyId = (int) $county->id;
                    $cases = $counts['byRegion'][$countyId] ?? 0;
                    $placedCases += $cases;
                    $placedRegionIds[$countyId] = true;
                    $population = $populations[$countyId] ?? null;
                    $suppression = $this->aggregation->suppress($cases);
                    $suppressed = $suppression['suppressed'] || isset($smallRegionIds[$countyId]);

                    $plans[] = [
                        'region' => $county,
                        'level' => 'county',
                        'cases' => $suppressed ? null : $cases,
                        'suppressed' => $suppressed,
                        'population' => $population,
                        'rate' => $suppressed
                            ? null
                            : $this->aggregation->rate($cases, $population),
                    ];
                }

                continue;
            }

            // No polygon to draw the province on: drop it entirely (escape
            // hatch #3 forbids inventing a centroid).
            if ($province->boundary_id === null) {
                continue;
            }

            $provinceId = (int) $province->id;
            $cases = $counts['byRegion'][$provinceId] ?? 0;
            $placedRegionIds[$provinceId] = true;
            $population = $populations[$provinceId] ?? null;
            $hasPopulation = $population !== null;

            foreach ($counties as $county) {
                $countyId = (int) $county->id;
                $cases += $counts['byRegion'][$countyId] ?? 0;
                $placedRegionIds[$countyId] = true;
                $countyPopulation = $populations[$countyId] ?? null;

                if ($countyPopulation !== null) {
                    $population = ($population ?? 0) + $countyPopulation;
                    $hasPopulation = true;
                }
            }

            $placedCases += $cases;

            if ($counties !== []) {
                $fallbackProvinces++;
            }

            $provincePopulation = $hasPopulation ? $population : null;
            $suppression = $this->aggregation->suppress($cases);
            $suppressed = $suppression['suppressed'] || isset($smallRegionIds[$provinceId]);

            $plans[] = [
                'region' => $province,
                'level' => 'province',
                'cases' => $suppressed ? null : $cases,
                'suppressed' => $suppressed,
                'population' => $provincePopulation,
                'rate' => $suppressed
                    ? null
                    : $this->aggregation->rate($cases, $provincePopulation),
            ];
        }

        $breaks = QuantileBuckets::breaks(array_map(
            fn (array $plan): ?float => $plan['rate'],
            $plans
        ));

        $features = [];
        $levels = [];

        foreach ($plans as $plan) {
            $levels[$plan['level']] = true;

            $region = $plan['region'];
            $boundaryId = $region->boundary_id;

            if ($boundaryId === null) {
                continue;
            }

            $geometry = $geometries[(int) $boundaryId] ?? null;

            if ($geometry === null) {
                continue; // outside the requested bbox
            }

            $population = $plan['population'];
            $rate = $plan['rate'];

            $features[] = [
                'type' => 'Feature',
                'id' => 'region:'.$region->id,
                'geometry' => $geometry,
                'properties' => [
                    'level' => $plan['level'],
                    'region_id' => (int) $region->id,
                    'name' => $region->name,
                    'cases' => $plan['cases'],
                    'population' => $population,
                    'rate' => $rate,
                    'class' => QuantileBuckets::classOf($rate, $breaks),
                    'suppressed' => $plan['suppressed'],
                ],
            ];
        }

        $totalCases = array_sum($counts['byRegion']) + $counts['unmapped'];
        $unmappedSuppression = $this->aggregation->suppress(max(0, $totalCases - $placedCases));
        $hasSmallUnmappedUnit = false;

        foreach ($smallUnitRegions as $regionId) {
            if ($regionId === null || ! isset($placedRegionIds[(int) $regionId])) {
                $hasSmallUnmappedUnit = true;

                break;
            }
        }

        $unmappedSuppressed = $unmappedSuppression['suppressed'] || $hasSmallUnmappedUnit;

        return [
            'features' => $features,
            'meta' => [
                'level' => $this->levelOf(array_keys($levels)),
                'zoom_switch' => self::ZOOM_SWITCH,
                'classes' => $breaks === [] ? 0 : count($breaks) + 1,
                'breaks' => $breaks,
                'fallback_provinces' => $fallbackProvinces,
                'unmapped_cases' => $unmappedSuppressed ? null : $unmappedSuppression['cases'],
                'unmapped_suppressed' => $unmappedSuppressed,
            ],
        ];
    }

    /**
     * @param  array<int, object>  $counties
     */
    private function everyBoundaryMapped(array $counties): bool
    {
        foreach ($counties as $county) {
            if ($county->boundary_id === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, string>  $levels
     */
    private function levelOf(array $levels): string
    {
        if ($levels === []) {
            return 'none';
        }

        if (count($levels) > 1) {
            return 'mixed';
        }

        return $levels[0];
    }

    /**
     * Batch-load GeoJSON for the boundaries, optionally clipped by the viewport.
     * Never the `Boundary::geojson` accessor in a loop — that is N+1.
     *
     * @param  array<int, int>  $boundaryIds
     * @param  array{minLon: float, minLat: float, maxLon: float, maxLat: float}|null  $bbox
     * @return array<int, array{type: string, coordinates: mixed}>
     */
    private function geometries(array $boundaryIds, ?array $bbox): array
    {
        if ($boundaryIds === []) {
            return [];
        }

        $query = DB::table('boundaries')
            ->whereIn('id', $boundaryIds)
            ->select('id')
            ->selectRaw('ST_AsGeoJSON(boundary) AS geojson');

        if ($bbox !== null) {
            $query->whereRaw('ST_Intersects(boundary, ST_MakeEnvelope(?, ?, ?, ?, 4326))', [
                $bbox['minLon'],
                $bbox['minLat'],
                $bbox['maxLon'],
                $bbox['maxLat'],
            ]);
        }

        $geometries = [];

        foreach ($query->get() as $row) {
            $decoded = json_decode((string) $row->geojson, true);

            if (! is_array($decoded) || ! isset($decoded['type'], $decoded['coordinates'])) {
                continue;
            }

            if (! is_string($decoded['type']) || ! is_array($decoded['coordinates'])) {
                continue;
            }

            // One island → Polygon; several → keep every part.
            if ($decoded['type'] === 'MultiPolygon' && count($decoded['coordinates']) === 1) {
                $decoded = [
                    'type' => 'Polygon',
                    'coordinates' => $decoded['coordinates'][0],
                ];
            }

            $geometries[(int) $row->id] = [
                'type' => $decoded['type'],
                'coordinates' => $decoded['coordinates'],
            ];
        }

        return $geometries;
    }
}
