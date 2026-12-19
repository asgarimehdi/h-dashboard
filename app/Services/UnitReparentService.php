<?php

namespace App\Services;

use App\Exceptions\UnitCycleException;
use App\Exceptions\UnitParentMissingException;
use App\Exceptions\UnitWriteScopeException;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use App\Support\RegionScope;
use App\Support\RootUnitPrivilege;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * #2273 (audit #2266 F-02): the ONE write path for a unit reparent.
 *
 * The bulk units importer (#2316) is the other `parent_id` writer; its
 * confirmed pass takes the same lock via {@see lockHierarchy()}.
 *
 * The descendant-cycle check and the `parent_id` write used to be two
 * autocommit steps. Under READ COMMITTED two opposite reparents (X under Y and
 * Y under X) could each run the check while the other's move was uncommitted,
 * both see an empty forbidden set, and both commit — closing an X↔Y cycle that
 * `units_parent_fk` cannot reject (it only checks that the referenced unit
 * exists, not that the graph is acyclic).
 *
 * Why a hierarchy-wide advisory lock and not just the two touched rows:
 * locking only `{unit, newParent}` stops the direct X↔Y pair, but a cycle can
 * close through a third move (A: X→Y, B: W→Z where Y is an uncommitted
 * descendant of W and Z is an uncommitted descendant of X). The cycle check
 * reads descendants nobody holds a lock on, so the only cheap way to make it
 * see a stable graph is to serialize every reparent on one transaction-scoped
 * advisory lock. Reparents are rare manual operations, so the serialization
 * costs nothing noticeable, and a single lock key taken before any row lock
 * cannot deadlock with another reparent.
 *
 * The involved rows (`unit` and its new `parent`) are then locked `FOR UPDATE`
 * in ascending id order — deterministic, so no ordering inversion — which is
 * the same row-lock pattern `UnitDeletionService::delete()` uses and keeps the
 * move serialized with FK-keyed writers (a person/todo write referencing the
 * unit blocks until the move commits).
 */
class UnitReparentService
{
    /**
     * Transaction-scoped advisory lock key guarding every reparent on the unit
     * hierarchy. The issue number is arbitrary but unique: this is the only
     * advisory lock in the application — grep before reusing a key.
     */
    private const int HIERARCHY_LOCK_KEY = 2273;

    /**
     * Take the hierarchy advisory lock for the rest of the current transaction.
     *
     * Public because the bulk units importer is the second `parent_id` writer
     * (#2316): its confirmed pass takes this lock inside the sheet transaction
     * before it reads the tree, so its path→id snapshot and bulk writes are
     * serialized with every reparent and with any other import.
     */
    public static function lockHierarchy(): void
    {
        DB::statement('SELECT pg_advisory_xact_lock(?)', [self::HIERARCHY_LOCK_KEY]);
    }

    /**
     * Apply an update to a unit inside one transaction, re-checking scope,
     * region, root and descendant-cycle rules under the hierarchy lock.
     *
     * #2384: the request-scoped pre-flight scope is a snapshot. A unit or
     * ancestor moved out of the caller's scope while this write waited for
     * the lock must be refused on the freshly locked rows, using an uncached
     * database scope — never the request memo or the cached hierarchy.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws UnitCycleException when the submitted `parent_id` is the unit
     *                            itself or one of its structural descendants
     * @throws UnitParentMissingException when the submitted `parent_id` was
     *                                    deleted before the lock
     * @throws UnitWriteScopeException when the locked target/parent/region/root
     *                                 transition is no longer authorized
     * @throws ModelNotFoundException when the unit was deleted before the lock
     */
    public function update(Unit $unit, array $attributes, ?User $actor = null): Unit
    {
        $hasParent = array_key_exists('parent_id', $attributes);
        $parentId = $hasParent && $attributes['parent_id'] !== null
            ? (int) $attributes['parent_id']
            : null;

        return DB::transaction(function () use ($unit, $attributes, $hasParent, $parentId, $actor): Unit {
            // #2384: always take the hierarchy lock first — a rename can race
            // an ancestor move just like a reparent can.
            self::lockHierarchy();

            $unitId = (int) $unit->getKey();

            $ids = [$unitId];
            if ($parentId !== null) {
                $ids[] = $parentId;
            }
            sort($ids);

            $lockedUnits = Unit::query()
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var Unit|null $locked */
            $locked = $lockedUnits->get($unitId);

            if ($locked === null) {
                throw (new ModelNotFoundException)->setModel(Unit::class, [$unitId]);
            }

            if ($parentId !== null) {
                // #2345: the parent was in the requested id set but absent from
                // the locked rows — it was deleted after validation. Reject it
                // here instead of letting the FK fail as an unhandled 500.
                if (! $lockedUnits->has($parentId)) {
                    throw new UnitParentMissingException($unitId, $parentId);
                }
            }

            $freshScope = app(AccessService::class)->freshUncachedAccessibleUnitIds($actor);

            if (! in_array($unitId, $freshScope, true)) {
                throw UnitWriteScopeException::unit($unitId);
            }

            if ($parentId !== null && ! in_array($parentId, $freshScope, true)) {
                throw UnitWriteScopeException::parentUnit($parentId);
            }

            if (array_key_exists('region_id', $attributes)) {
                $submittedRegionId = $attributes['region_id'] === null ? null : (int) $attributes['region_id'];
                $regionUnchanged = $submittedRegionId !== null
                    && $submittedRegionId === ($locked->region_id === null ? null : (int) $locked->region_id);

                if (! RegionScope::fromAccessibleUnitIds($freshScope)->allows($submittedRegionId) && ! $regionUnchanged) {
                    throw UnitWriteScopeException::region($submittedRegionId);
                }
            }

            $hierarchyTouched = array_key_exists('parent_id', $attributes)
                || array_key_exists('unit_type_id', $attributes);

            if ($hierarchyTouched) {
                $finalTypeId = array_key_exists('unit_type_id', $attributes)
                    ? (int) $attributes['unit_type_id']
                    : ($locked->unit_type_id === null ? null : (int) $locked->unit_type_id);

                $finalParentId = $hasParent
                    ? $parentId
                    : ($locked->parent_id === null ? null : (int) $locked->parent_id);

                if ($finalTypeId === UnitType::ROOT_ID && $finalParentId === null) {
                    $alreadyRoot = $locked->parent_id === null
                        && (int) $locked->unit_type_id === UnitType::ROOT_ID;

                    if (! $alreadyRoot && ! RootUnitPrivilege::allows($actor)) {
                        throw UnitWriteScopeException::root();
                    }
                }
            }

            if ($parentId !== null) {
                // The check runs AFTER the lock and reads the committed graph,
                // so any reparent that committed while this call waited is
                // visible here. `structuralDescendantIds` is deliberately
                // uncached and structural (inactive nodes count, #1737).
                $forbiddenIds = Unit::structuralDescendantIds($unitId)
                    ->push($unitId)
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();

                if (in_array($parentId, $forbiddenIds, true)) {
                    throw new UnitCycleException($unitId, $parentId);
                }
            }

            $locked->update($attributes);

            return $locked;
        });
    }
}
