<?php

namespace App\Services\Disease;

use App\Models\DiseaseCase;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Morilog\Jalali\Jalalian;

/**
 * Count / population / rate for a unit's subtree (spec §5).
 *
 * Count is deliberately one-sided: only `subject_unit_id` is filtered inside
 * the subtree. Adding the bidirectional `visibleTo` predicate here would count
 * recorder-side cases whose patient lives elsewhere and make the aggregate
 * wrong. Population is the sum of each unit's latest year — no layer override,
 * no manual number, no cache.
 */
final class DiseaseAggregationService
{
    /**
     * Small-cell suppression threshold (#2430): exact counts in 1..MIN_CELL-1
     * are reported as null with `suppressed: true`; 0 and >= MIN_CELL stay
     * exact. This is the single source of the threshold.
     */
    public const MIN_CELL = 5;

    public function __construct(private readonly DiseaseScope $scope) {}

    /**
     * Apply the small-cell suppression rule to an exact count.
     *
     * @return array{cases: int|null, suppressed: bool}
     */
    public function suppress(int $cases): array
    {
        if ($this->isSuppressed($cases)) {
            return ['cases' => null, 'suppressed' => true];
        }

        return ['cases' => $cases, 'suppressed' => false];
    }

    public function isSuppressed(int $cases): bool
    {
        return $cases > 0 && $cases < self::MIN_CELL;
    }

    /**
     * @param  array<int>  $accessibleUnitIds
     */
    public function cases(
        int $diseaseId,
        int $unitId,
        array $accessibleUnitIds,
        ?DateTimeInterface $from = null,
        ?DateTimeInterface $to = null
    ): int {
        $this->assertRange($from, $to);

        $subtree = $this->scope->subtreeIds($unitId, $accessibleUnitIds);

        if ($subtree === []) {
            return 0;
        }

        return $this->countIn($diseaseId, $subtree, $from, $to);
    }

    /**
     * Cases for a SET of unit ids — the scope of a multi-unit actor, not one
     * subtree (decision 12). The predicate is unconditional `whereIn`, so an
     * empty set compiles to `0 = 1`; the early return only spares the query.
     *
     * @param  array<int>  $unitIds
     */
    public function countIn(
        int $diseaseId,
        array $unitIds,
        ?DateTimeInterface $from = null,
        ?DateTimeInterface $to = null
    ): int {
        $this->assertRange($from, $to);

        if ($unitIds === []) {
            return 0;
        }

        $query = DiseaseCase::query()
            ->where('disease_id', $diseaseId)
            ->where(function ($query) use ($unitIds): void {
                $query->whereIn('subject_unit_id', $unitIds);
            });

        if ($from !== null) {
            $query->where('diagnosed_at', '>=', $from->format('Y-m-d'));
        }

        if ($to !== null) {
            $query->where('diagnosed_at', '<=', $to->format('Y-m-d'));
        }

        return (int) $query->count();
    }

    /**
     * Sum of each unit's latest recorded year in the subtree, or null when
     * no unit has a population row at all.
     *
     * @param  array<int>  $accessibleUnitIds
     */
    public function population(int $unitId, array $accessibleUnitIds): ?int
    {
        $subtree = $this->scope->subtreeIds($unitId, $accessibleUnitIds);

        if ($subtree === []) {
            return null;
        }

        return $this->populationOf($subtree);
    }

    /**
     * Sum of each unit's latest recorded year over a SET of units.
     *
     * Population is never read from an upper-layer row (decision 10): the
     * subtree sum is the only source of truth.
     *
     * @param  array<int>  $unitIds
     */
    public function populationOf(array $unitIds): ?int
    {
        if ($unitIds === []) {
            return null;
        }

        $latestPerUnit = DB::table('unit_populations')
            ->selectRaw('DISTINCT ON (unit_id) unit_id, population')
            ->whereIn('unit_id', $unitIds)
            ->orderBy('unit_id')
            ->orderByDesc('year');

        $row = DB::query()
            ->fromSub($latestPerUnit, 'latest')
            ->selectRaw('COUNT(*) AS units, COALESCE(SUM(population), 0) AS total')
            ->first();

        if ($row === null || (int) $row->units === 0) {
            return null;
        }

        return (int) $row->total;
    }

    /**
     * Rate per 10,000 with one decimal; null when the population is missing
     * or zero (decision 17).
     */
    public function rate(int $cases, ?int $population): ?float
    {
        return ($population === null || $population === 0)
            ? null
            : round($cases / $population * 10000, 1);
    }

    /**
     * @param  array<int>  $accessibleUnitIds
     * @return array{cases: int, population: int|null, rate: float|null}
     */
    public function stats(
        int $diseaseId,
        int $unitId,
        array $accessibleUnitIds,
        ?DateTimeInterface $from = null,
        ?DateTimeInterface $to = null
    ): array {
        $cases = $this->cases($diseaseId, $unitId, $accessibleUnitIds, $from, $to);
        $population = $this->population($unitId, $accessibleUnitIds);

        return [
            'cases' => $cases,
            'population' => $population,
            'rate' => $this->rate($cases, $population),
        ];
    }

    /**
     * Stats across the actor's whole scope (a SET of units, possibly several
     * roots). `[]` means "in scope of nothing" — zero/null without a query.
     *
     * Small-cell suppression (#2430): counts in 1..MIN_CELL-1 return
     * `cases: null`, `suppressed: true` and `rate: null`; population stays.
     * Complementary suppression (#2433, #2438): the finest cell is unit x
     * Jalali month. When any such cell in the scope is primary-suppressed,
     * the scope total is suppressed too — otherwise `total - disclosed map
     * cells` (or differencing overlapping month windows) would reveal that
     * cell. Totals whose positive unit-month cells are all exact (>= MIN_CELL)
     * stay exact.
     *
     * @param  array<int>  $accessibleUnitIds
     * @return array{cases: int|null, population: int|null, rate: float|null, suppressed: bool}
     */
    public function scopeStats(
        int $diseaseId,
        array $accessibleUnitIds,
        ?DateTimeInterface $from = null,
        ?DateTimeInterface $to = null
    ): array {
        $unitIds = array_map(intval(...), $accessibleUnitIds);

        if ($unitIds === []) {
            return ['cases' => 0, 'population' => null, 'rate' => null, 'suppressed' => false];
        }

        $summary = $this->unitCellSummary($diseaseId, $unitIds, $from, $to);
        $cases = array_sum($summary['counts']);
        $hasSmallUnitCell = $summary['smallUnitIds'] !== [];

        $population = $this->populationOf($unitIds);
        $suppression = $this->suppress($cases);
        $suppressed = $suppression['suppressed'] || $hasSmallUnitCell;

        return [
            'cases' => $suppressed ? null : $cases,
            'population' => $population,
            'rate' => $suppressed ? null : $this->rate($cases, $population),
            'suppressed' => $suppressed,
        ];
    }

    /**
     * Per-unit period totals plus the units holding at least one
     * primary-suppressed unit x Jalali month cell (#2438).
     *
     * One grouped query returns both so complementary suppression never needs
     * N+1 lookups. When either period bound is absent (a direct service call
     * without a Jalali window), the unbounded range is one cell and only the
     * per-unit totals are checked; every API aggregate passes snapped bounds.
     *
     * @param  array<int>  $unitIds
     * @return array{counts: array<int, int>, smallUnitIds: array<int, true>}
     */
    public function unitCellSummary(
        int $diseaseId,
        array $unitIds,
        ?DateTimeInterface $from = null,
        ?DateTimeInterface $to = null
    ): array {
        $this->assertRange($from, $to);

        if ($unitIds === []) {
            return ['counts' => [], 'smallUnitIds' => []];
        }

        $query = DB::table('disease_cases')
            ->where('disease_id', $diseaseId)
            ->whereIn('subject_unit_id', $unitIds);

        if ($from !== null) {
            $query->where('diagnosed_at', '>=', $from->format('Y-m-d'));
        }

        if ($to !== null) {
            $query->where('diagnosed_at', '<=', $to->format('Y-m-d'));
        }

        if ($from === null || $to === null) {
            $rows = $query
                ->selectRaw('subject_unit_id, COUNT(*) AS cases')
                ->groupBy('subject_unit_id')
                ->get();

            $counts = [];
            $smallUnitIds = [];

            foreach ($rows as $row) {
                $unitId = (int) $row->subject_unit_id;
                $cases = (int) $row->cases;
                $counts[$unitId] = $cases;

                if ($this->isSuppressed($cases)) {
                    $smallUnitIds[$unitId] = true;
                }
            }

            return ['counts' => $counts, 'smallUnitIds' => $smallUnitIds];
        }

        $monthCells = $this->monthCellCounts($query, $from, $to);
        $counts = [];
        $smallUnitIds = [];

        foreach ($monthCells as $unitId => $months) {
            $counts[$unitId] = array_sum($months);

            foreach ($months as $cases) {
                if ($this->isSuppressed($cases)) {
                    $smallUnitIds[$unitId] = true;

                    break;
                }
            }
        }

        return ['counts' => $counts, 'smallUnitIds' => $smallUnitIds];
    }

    /**
     * Case counts per unit and Jalali month, in one query.
     *
     * Bounded windows bucket dates with one CASE expression per Jalali month
     * (month ends derived from the same calendar as periodBounds); unusually
     * long ranges fall back to grouping by unit/day and folding months in PHP.
     *
     * @return array<int, array<int, int>>
     */
    private function monthCellCounts(Builder $query, DateTimeInterface $from, DateTimeInterface $to): array
    {
        $ends = $this->jalaliMonthEnds($from, $to);
        $buckets = count($ends);
        $cells = [];

        if ($buckets === 1) {
            $rows = $query
                ->selectRaw('subject_unit_id, COUNT(*) AS cases')
                ->groupBy('subject_unit_id')
                ->get();

            foreach ($rows as $row) {
                $cells[(int) $row->subject_unit_id][0] = (int) $row->cases;
            }

            return $cells;
        }

        if ($buckets <= 48) {
            $caseSql = 'CASE';
            $bindings = [];
            $last = $buckets - 1;

            for ($index = 0; $index < $last; $index++) {
                $caseSql .= ' WHEN diagnosed_at <= ? THEN ?';
                $bindings[] = $ends[$index]->format('Y-m-d');
                $bindings[] = $index;
            }

            $caseSql .= ' ELSE ? END';
            $bindings[] = $last;

            $rows = $query
                ->selectRaw("subject_unit_id, {$caseSql} AS month_bucket, COUNT(*) AS cases", $bindings)
                ->groupBy('subject_unit_id')
                ->groupByRaw('2')
                ->get();

            foreach ($rows as $row) {
                $unitId = (int) $row->subject_unit_id;
                $cells[$unitId][(int) $row->month_bucket] = (int) $row->cases;
            }

            return $cells;
        }

        $rows = $query
            ->selectRaw('subject_unit_id, diagnosed_at, COUNT(*) AS cases')
            ->groupBy('subject_unit_id', 'diagnosed_at')
            ->get();

        foreach ($rows as $row) {
            $unitId = (int) $row->subject_unit_id;
            $month = Jalalian::fromCarbon(Carbon::parse((string) $row->diagnosed_at));
            $key = $month->getYear() * 12 + $month->getMonth();
            $cells[$unitId][$key] = ($cells[$unitId][$key] ?? 0) + (int) $row->cases;
        }

        return $cells;
    }

    /**
     * Last calendar day of every Jalali month intersecting the range.
     *
     * @return list<Carbon>
     */
    private function jalaliMonthEnds(DateTimeInterface $from, DateTimeInterface $to): array
    {
        $start = Jalalian::fromCarbon(Carbon::instance($from));
        $finish = Jalalian::fromCarbon(Carbon::instance($to));

        $year = (int) $start->getYear();
        $month = (int) $start->getMonth();
        $lastKey = (int) $finish->getYear() * 12 + (int) $finish->getMonth();

        $ends = [];

        while (true) {
            $jalaliMonth = new Jalalian($year, $month, 1);
            $ends[] = $jalaliMonth->toCarbon()->addDays((int) $jalaliMonth->getMonthDays() - 1);

            if ($year * 12 + $month >= $lastKey) {
                break;
            }

            $month++;

            if ($month > 12) {
                $month = 1;
                $year++;
            }
        }

        return $ends;
    }

    /**
     * Cases attributed to each region for the choropleth, in one query.
     *
     * `unmapped` holds the cases whose subject unit has no region — reported in
     * `meta`, never guessed into a neighbouring polygon (escape hatch #3).
     *
     * @param  array<int>  $accessibleUnitIds
     * @return array{byRegion: array<int, int>, unmapped: int}
     */
    public function regionCaseCounts(
        int $diseaseId,
        array $accessibleUnitIds,
        ?DateTimeInterface $from = null,
        ?DateTimeInterface $to = null
    ): array {
        $this->assertRange($from, $to);

        if ($accessibleUnitIds === []) {
            return ['byRegion' => [], 'unmapped' => 0];
        }

        $query = DB::table('disease_cases')
            ->join('units', 'units.id', '=', 'disease_cases.subject_unit_id')
            ->where('disease_cases.disease_id', $diseaseId)
            ->whereIn('disease_cases.subject_unit_id', $accessibleUnitIds)
            ->selectRaw('units.region_id AS region_id, COUNT(*) AS cases')
            ->groupBy('units.region_id');

        if ($from !== null) {
            $query->where('disease_cases.diagnosed_at', '>=', $from->format('Y-m-d'));
        }

        if ($to !== null) {
            $query->where('disease_cases.diagnosed_at', '<=', $to->format('Y-m-d'));
        }

        $byRegion = [];
        $unmapped = 0;

        foreach ($query->get() as $row) {
            $cases = (int) $row->cases;

            if ($row->region_id === null) {
                $unmapped += $cases;
            } else {
                $byRegion[(int) $row->region_id] = $cases;
            }
        }

        return ['byRegion' => $byRegion, 'unmapped' => $unmapped];
    }

    /**
     * Population per region: each unit's latest year, summed. One query.
     *
     * A unit whose region is null contributes to no region; a unit with no
     * population row contributes nothing (never read from a parent row).
     *
     * @param  array<int>  $accessibleUnitIds
     * @return array<int, int>
     */
    public function regionPopulations(array $accessibleUnitIds): array
    {
        if ($accessibleUnitIds === []) {
            return [];
        }

        $latestPerUnit = DB::table('unit_populations')
            ->selectRaw('DISTINCT ON (unit_id) unit_id, population')
            ->whereIn('unit_id', $accessibleUnitIds)
            ->orderBy('unit_id')
            ->orderByDesc('year');

        $rows = DB::query()
            ->fromSub($latestPerUnit, 'up')
            ->join('units', 'units.id', '=', 'up.unit_id')
            ->whereIn('up.unit_id', $accessibleUnitIds)
            ->whereNotNull('units.region_id')
            ->selectRaw('units.region_id AS region_id, SUM(up.population) AS population')
            ->groupBy('units.region_id')
            ->get();

        $populations = [];

        foreach ($rows as $row) {
            $populations[(int) $row->region_id] = (int) $row->population;
        }

        return $populations;
    }

    /**
     * Cases per subject unit, in one query. Units without cases are absent —
     * the marker layer fills 0 so the layer never looks empty.
     *
     * @param  array<int>  $unitIds
     * @return array<int, int>
     */
    public function unitCaseCounts(
        int $diseaseId,
        array $unitIds,
        ?DateTimeInterface $from = null,
        ?DateTimeInterface $to = null
    ): array {
        $this->assertRange($from, $to);

        if ($unitIds === []) {
            return [];
        }

        $query = DiseaseCase::query()
            ->where('disease_id', $diseaseId)
            ->whereIn('subject_unit_id', $unitIds)
            ->selectRaw('subject_unit_id, COUNT(*) AS cases')
            ->groupBy('subject_unit_id');

        if ($from !== null) {
            $query->where('diagnosed_at', '>=', $from->format('Y-m-d'));
        }

        if ($to !== null) {
            $query->where('diagnosed_at', '<=', $to->format('Y-m-d'));
        }

        $counts = [];

        foreach ($query->get() as $row) {
            $counts[(int) $row->subject_unit_id] = (int) $row->cases;
        }

        return $counts;
    }

    private function assertRange(?DateTimeInterface $from, ?DateTimeInterface $to): void
    {
        if ($from !== null && $to !== null && $from > $to) {
            throw new InvalidArgumentException('The aggregation start date must not be after the end date.');
        }
    }
}
