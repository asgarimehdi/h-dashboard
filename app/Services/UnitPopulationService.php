<?php

namespace App\Services;

use App\Models\Unit;
use App\Models\UnitPopulation;
use Illuminate\Support\Facades\DB;

/**
 * #2330 (audit #2266 F6): the ONE writer for a unit's yearly population row.
 *
 * The old `updateOrCreate(['unit_id', 'year'], …)` read then inserted: two
 * concurrent first-population saves both missed the SELECT, both INSERTed, and
 * the second one died on the `(unit_id, year)` unique index after its unit
 * update had already committed. The write is now an atomic
 * `INSERT … ON CONFLICT (unit_id, year) DO UPDATE`, so a racing save waits on
 * the index and then takes the DO UPDATE branch instead of failing with 23505.
 *
 * The caller (`units.index` `saveUnit()`) runs this inside the SAME transaction
 * as the unit write, so a failed population write rolls the unit change back
 * and a retry cannot create a duplicate unit.
 */
class UnitPopulationService
{
    /**
     * Write (or delete) the population row for `($unit, $year)`.
     *
     * @param  ?int  $population  `null` deletes ONLY the given year's row
     *                            (decision ب: older years are the historical
     *                            record and are never touched)
     * @return bool whether the stored aggregate changed (drives cache bump)
     */
    public function sync(Unit $unit, int $year, ?int $population): bool
    {
        if ($population === null) {
            return UnitPopulation::query()
                ->where('unit_id', $unit->id)
                ->where('year', $year)
                ->delete() > 0;
        }

        // The read only decides whether the cache must be bumped; it is not
        // part of the write decision, so an uncommitted concurrent INSERT is
        // handled by the upsert's conflict clause rather than this select.
        $existing = UnitPopulation::query()
            ->where('unit_id', $unit->id)
            ->where('year', $year)
            ->value('population');

        $now = now();

        DB::table('unit_populations')->upsert(
            [[
                'unit_id' => $unit->id,
                'year' => $year,
                'population' => $population,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['unit_id', 'year'],
            ['population', 'updated_at'],
        );

        return $existing === null || (int) $existing !== $population;
    }
}
