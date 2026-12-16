<?php

namespace App\Services;

use App\Models\Boundary;
use App\Models\Unit;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * #2295 (F-04): the unit ↔ boundary link spans two rows in two tables while
 * `units.boundary_id` is ON DELETE CASCADE (#702). Every write therefore runs
 * in one transaction with the unit row locked first and the referenced
 * boundary row locked second. Both save and delete use that same lock order so
 * they cannot deadlock, and the unit row is the serialization point that stops
 * two first saves from each creating a boundary or a save from updating a row
 * a concurrent delete already removed.
 */
final class MapBoundaryService
{
    /**
     * Save geometry to the unit's existing boundary, or create and link one.
     * Returns false only when the unit no longer exists.
     */
    public function save(int $unitId, string $geometry): bool
    {
        return DB::transaction(function () use ($unitId, $geometry): bool {
            $unit = Unit::query()
                ->whereKey($unitId)
                ->lockForUpdate()
                ->first();

            if (! $unit) {
                return false;
            }

            $boundary = null;

            if ($unit->boundary_id !== null) {
                $boundary = Boundary::query()
                    ->whereKey($unit->boundary_id)
                    ->lockForUpdate()
                    ->first();
            }

            if ($boundary !== null) {
                $boundary->update(['boundary' => $this->geometryExpression($geometry)]);

                return true;
            }

            // No boundary, or a stale id whose row is gone: create a fresh row
            // and link it in the same transaction so a failure in the unit
            // update rolls the boundary insert back (no orphan, #2295).
            $boundary = Boundary::create(['boundary' => $this->geometryExpression($geometry)]);
            $unit->update(['boundary_id' => $boundary->id]);

            return true;
        });
    }

    /**
     * Remove the unit's boundary. Returns false when the unit does not exist
     * or has no boundary to remove.
     */
    public function delete(int $unitId): bool
    {
        return DB::transaction(function () use ($unitId): bool {
            $unit = Unit::query()
                ->whereKey($unitId)
                ->lockForUpdate()
                ->first();

            if (! $unit || $unit->boundary_id === null) {
                return false;
            }

            $boundary = Boundary::query()
                ->whereKey($unit->boundary_id)
                ->lockForUpdate()
                ->first();

            // ORDER MATTERS (#702): units.boundary_id is ON DELETE CASCADE.
            // Clear the FK before deleting the boundaries row or the unit (and
            // its people links) disappears with it. Both rows stay locked in
            // this transaction until the delete commits.
            $unit->update(['boundary_id' => null]);

            if ($boundary !== null) {
                $boundary->delete();
            }

            return true;
        });
    }

    private function geometryExpression(string $geometry): Expression
    {
        return DB::raw('ST_GeomFromGeoJSON('.DB::getPdo()->quote($geometry).')');
    }
}
