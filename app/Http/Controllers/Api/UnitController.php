<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\UnitCycleException;
use App\Exceptions\UnitParentMissingException;
use App\Exceptions\UnitWriteScopeException;
use App\Http\Controllers\Controller;
use App\Http\Requests\UnitScopedRequest;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\UnitTypeRelationship;
use App\Models\User;
use App\Rules\PerPage;
use App\Rules\StrictInteger;
use App\Services\AccessService;
use App\Services\UnitDeletionService;
use App\Services\UnitReparentService;
use App\Support\ApiError;
use App\Support\RegionScope;
use App\Support\RootUnitPrivilege;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class UnitController extends Controller
{
    /**
     * Issue #1880: explicit allowlist for every Unit payload this controller
     * returns (index/show/update).
     *
     * `name_folded` is excluded on purpose: it is the generated Persian search
     * column (`2026_11_14_000001_...`), query-time only.
     *
     * The raw PostGIS geom column is excluded on purpose (#1954): it is a
     * stale internal WKB duplicate of lat/lng with no consumer, and nothing in
     * `app/` writes it. The documented geometry path is `GET /api/gis/units`,
     * which selects lat/lng explicitly — GisController.php:109-112.
     *
     * FK columns (`unit_type_id`, `region_id`, `parent_id`) are MANDATORY: a
     * select without them silently nulls the eager-loaded relations (#1689).
     * A new legitimate units column must be added here — the schema-pin test in
     * UnitApiTest fails until it is.
     *
     * @var list<string>
     */
    public const UNIT_COLUMNS = [
        'id', 'region_id', 'parent_id', 'name', 'unit_type_id',
        'lat', 'lng', 'description', 'boundary_id',
        'is_active', 'can_receive_tickets', 'created_at', 'updated_at',
    ];

    /**
     * @response array{data: list<Unit>, links: array{first: string, last: string, prev: string|null, next: string|null}, meta: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    #[QueryParameter('per_page', type: 'integer', description: 'Number of results per page (1-100). Defaults to 15.', default: 15, infer: false)]
    public function index(UnitScopedRequest $request): array
    {
        $ids = $request->accessibleIds();
        // Issue #894: `min(...)` alone bounds the upper side only. A negative
        // value is truthy, survives paginate()'s `?:` fallback and reaches
        // limit(-1), which the query builder drops — the SQL loses its LIMIT and
        // returns the whole scoped table. `PerPage` turns that into a 422, the
        // contract `ReportDays` already sets for `?days`. The `min()` stays as
        // defence in depth in case validation is ever bypassed.
        $request->validate([
            // T4 (#2211): the same strict contract as tickets/notifications —
            // booleans, floats, decimal/exponent/malformed strings and arrays
            // are a 422, not a silent fallback or clamp.
            'per_page' => ['sometimes', new StrictInteger, new PerPage(100)],
        ]);
        $perPage = min($request->integer('per_page', 15), 100);
        $units = Unit::query()
            ->select(self::UNIT_COLUMNS)
            ->whereIn('id', $ids)
            ->with('unitType:id,name')
            ->paginate($perPage)
            // Additive T4 (#2211): links keep the caller's filters and window.
            ->withQueryString();

        return [
            'data' => $units->items(),
            'links' => [
                'first' => $units->url(1),
                'last' => $units->url($units->lastPage()),
                'prev' => $units->previousPageUrl(),
                'next' => $units->nextPageUrl(),
            ],
            'meta' => [
                'current_page' => $units->currentPage(),
                'last_page' => $units->lastPage(),
                'per_page' => $units->perPage(),
                'total' => $units->total(),
            ],
        ];
    }

    public function show(UnitScopedRequest $request, Unit $unit): JsonResponse
    {
        $ids = $request->accessibleIds();

        // Read path: out-of-scope is a generic 404 (#2287).
        if (! in_array($unit->id, $ids)) {
            return ApiError::notFound();
        }

        $data = Unit::query()
            ->select(self::UNIT_COLUMNS)
            ->with(['unitType:id,name', 'region:id,name', 'parent:id,name'])
            ->whereKey($unit->getKey())
            ->firstOrFail();

        return response()->json([
            'data' => $data,
        ]);
    }

    public function store(UnitScopedRequest $request): JsonResponse
    {
        // #2192 + #2218: `StrictInteger` must precede `exists` on every numeric
        // FK column — the raw value otherwise reaches the verifier and
        // PostgreSQL raises `22P02`, answered as a 500; and plain `integer`
        // accepts `true`, which then matches row 1. `bail` is not the
        // mechanism; it only keeps the 422 to a single message (#2173).
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:20000',
            'region_id' => ['bail', 'nullable', new StrictInteger, 'exists:regions,id'],
            'parent_id' => ['bail', 'nullable', new StrictInteger, 'exists:units,id'],
            'unit_type_id' => ['bail', 'required', new StrictInteger, 'exists:unit_types,id'],
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
        ]);

        // Check organizational scope for parent_id and region_id. The region
        // half used to be missing here while this comment claimed it ran
        // (#2111).
        $accessibleIds = $request->accessibleIds();

        // #2218: strict int comparison (defence in depth, same behaviour for
        // valid int/integer-string payloads).
        if (! empty($validated['parent_id'])
            && ! in_array((int) $validated['parent_id'], array_map('intval', $accessibleIds), true)) {
            return response()->json(['message' => 'Parent unit not accessible.'], 403);
        }

        // Issue #2111: `units.region_id` is an authorization boundary, not just
        // an FK — the disease aggregates and the exported county column group by
        // it, so a unit must not be filed into a region the caller cannot see.
        // `RegionScope` is the same predicate the Livewire form uses, and `null`
        // ("no region") is always allowed.
        if (! RegionScope::for($request->user())->allows(
            isset($validated['region_id']) ? (int) $validated['region_id'] : null,
        )) {
            return response()->json(['message' => 'Region not accessible.'], 403);
        }

        // Issue #1649: enforce the allowed-parent-type rule (web/API parity).
        // Ordering is deliberate: authorization (403) first, then the business
        // rule (422), then the cycle guard — a parent outside the caller's
        // scope must never have its type read out.
        $childTypeId = (int) $validated['unit_type_id'];

        if (empty($validated['parent_id'])) {
            if ($childTypeId !== UnitType::ROOT_ID) {
                return response()->json(['message' => 'A parent unit is required for this unit type.'], 422);
            }

            // Issue #1864: minting a root is a top-level action — a root has no
            // scope anchor, so the parent-scope check above never runs for it.
            // Kept inside the null-parent branch: the #1649 contract
            // (non-root without a parent is 422) must not become 403.
            if (! RootUnitPrivilege::allows($request->user())) {
                return response()->json([
                    'message' => 'Only an administrator can create or move a unit to the hierarchy root.',
                ], 403);
            }
        } else {
            $parentTypeId = Unit::query()->whereKey($validated['parent_id'])->value('unit_type_id');

            if (! UnitTypeRelationship::allowsParentType(
                $childTypeId,
                $parentTypeId === null ? null : (int) $parentTypeId,
            )) {
                return response()->json(['message' => 'Parent unit type is not allowed for this unit type.'], 422);
            }
        }

        // Issue #1880: deliberately NOT projected. `create()` only carries the
        // submitted attributes, so DB-generated columns (`name_folded`) cannot
        // appear here — verified against the live model. The regression test
        // pins this so a future `->refresh()`/`fresh()` on this path is caught.
        //
        // #2384: creation takes the hierarchy advisory lock before any row
        // lock and re-checks the parent/region/root authorization on the fresh
        // locked state, the same rule `UnitReparentService::update()` applies.
        $actor = $request->user();
        $actor = $actor instanceof User ? $actor : null;

        try {
            $unit = DB::transaction(function () use ($validated, $actor): Unit {
                UnitReparentService::lockHierarchy();

                $parentId = isset($validated['parent_id'])
                    ? (int) $validated['parent_id']
                    : null;

                if ($parentId !== null) {
                    $lockedParent = Unit::query()
                        ->whereKey($parentId)
                        ->lockForUpdate()
                        ->first();

                    if ($lockedParent === null) {
                        throw new UnitParentMissingException(null, $parentId);
                    }
                }

                $freshScope = app(AccessService::class)->freshUncachedAccessibleUnitIds($actor);

                if ($parentId !== null && ! in_array($parentId, $freshScope, true)) {
                    throw UnitWriteScopeException::parentUnit($parentId);
                }

                $regionId = array_key_exists('region_id', $validated) && $validated['region_id'] !== null
                    ? (int) $validated['region_id']
                    : null;

                if (! RegionScope::fromAccessibleUnitIds($freshScope)->allows($regionId)) {
                    throw UnitWriteScopeException::region($regionId);
                }

                if ($parentId === null
                    && (int) $validated['unit_type_id'] === UnitType::ROOT_ID
                    && ! RootUnitPrivilege::allows($actor)) {
                    throw UnitWriteScopeException::root();
                }

                return Unit::create($validated);
            });
        } catch (UnitWriteScopeException $e) {
            return response()->json(['message' => $e->apiMessage()], 403);
        } catch (UnitParentMissingException) {
            return response()->json(['message' => 'Parent unit not found.'], 422);
        }

        // Invalidate AccessService cache if hierarchy changed (new child created)
        if (! empty($unit->parent_id)) {
            app(AccessService::class)->clearAllCaches();
        }

        return response()->json([
            'success' => true,
            'data' => $unit,
        ], 201);
    }

    public function update(UnitScopedRequest $request, Unit $unit): JsonResponse
    {
        $ids = $request->accessibleIds();

        if (! in_array($unit->id, $ids)) {
            return response()->json(['message' => 'Unit not accessible.'], 403);
        }

        // #2192 + #2218: same strict integer-before-exists rule as store().
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string|max:20000',
            'region_id' => ['bail', 'nullable', new StrictInteger, 'exists:regions,id'],
            'parent_id' => ['bail', 'nullable', new StrictInteger, 'exists:units,id'],
            'unit_type_id' => ['bail', 'sometimes', 'required', new StrictInteger, 'exists:unit_types,id'],
            'lat' => 'nullable|numeric|between:-90,90',
            'lng' => 'nullable|numeric|between:-180,180',
        ]);

        // Check organizational scope for parent_id and region_id (#2111: the
        // region half was missing while this comment claimed it ran).
        $accessibleIds = $request->accessibleIds();

        // #2218: strict int comparison (defence in depth).
        if (! empty($validated['parent_id'])
            && ! in_array((int) $validated['parent_id'], array_map('intval', $accessibleIds), true)) {
            return response()->json(['message' => 'Parent unit not accessible.'], 403);
        }

        // Issue #2111: same region-scope rule as store(). A re-submitted STORED
        // region is exempt so a legacy row outside the caller's region stays
        // editable (name/data repair) — the #1864 `$alreadyRoot` precedent.
        if (array_key_exists('region_id', $validated)) {
            $submittedRegionId = $validated['region_id'] === null ? null : (int) $validated['region_id'];
            $regionUnchanged = $submittedRegionId !== null
                && $submittedRegionId === (int) $unit->region_id;

            if (! RegionScope::for($request->user())->allows($submittedRegionId) && ! $regionUnchanged) {
                return response()->json(['message' => 'Region not accessible.'], 403);
            }
        }

        // Issue #1649: enforce the allowed-parent-type rule on the FINAL
        // combination, not just the submitted fields — an update may change the
        // type, the parent, or both. It fires only when the payload touches the
        // hierarchy, so a name-only edit of a legacy unit is never blocked.
        $hierarchyTouched = array_key_exists('parent_id', $validated)
            || array_key_exists('unit_type_id', $validated);

        if ($hierarchyTouched) {
            $finalTypeId = array_key_exists('unit_type_id', $validated)
                ? (int) $validated['unit_type_id']
                : ($unit->unit_type_id === null ? null : (int) $unit->unit_type_id);

            // A null unit_type_id only exists on factory/seeder/legacy rows —
            // neither write surface can produce one — so the type rule is not
            // defined for it; the cycle guard still applies below.
            if ($finalTypeId !== null) {
                $finalParentId = array_key_exists('parent_id', $validated)
                    ? $validated['parent_id']
                    : $unit->parent_id;

                if ($finalParentId === null) {
                    if ($finalTypeId !== UnitType::ROOT_ID) {
                        return response()->json(['message' => 'A parent unit is required for this unit type.'], 422);
                    }

                    // Issue #1864: privileged only when this update MOVES the
                    // unit to the root. Re-submitting the stored parent/type of
                    // a unit that is already a root must stay editable by
                    // whoever has it in scope (legacy/data-repair edits).
                    $alreadyRoot = $unit->parent_id === null
                        && (int) $unit->unit_type_id === UnitType::ROOT_ID;

                    if (! $alreadyRoot && ! RootUnitPrivilege::allows($request->user())) {
                        return response()->json([
                            'message' => 'Only an administrator can create or move a unit to the hierarchy root.',
                        ], 403);
                    }
                } else {
                    $parentTypeId = Unit::query()->whereKey($finalParentId)->value('unit_type_id');

                    if (! UnitTypeRelationship::allowsParentType(
                        $finalTypeId,
                        $parentTypeId === null ? null : (int) $parentTypeId,
                    )) {
                        return response()->json(['message' => 'Parent unit type is not allowed for this unit type.'], 422);
                    }
                }
            }
        }

        $oldParentId = $unit->parent_id; // Capture before update for hierarchy-change detection (#371)

        // Prevent hierarchy cycles: parent cannot be the unit itself or one of
        // its descendants (#324). #1737: the forbidden set must be STRUCTURAL —
        // an inactive descendant is still a descendant, and traversing it is
        // exactly how the cycle gets created.
        // #2273 (audit #2266 F-02): the cycle check and the parent write are
        // one transaction under the unit-hierarchy lock in
        // `UnitReparentService` (shared with the Livewire form), so a
        // concurrent opposite reparent can no longer slip a cycle between the
        // check and the update.
        try {
            $actor = $request->user();
            $unit = app(UnitReparentService::class)->update(
                $unit,
                $validated,
                $actor instanceof User ? $actor : null,
            );
        } catch (UnitWriteScopeException $e) {
            return response()->json(['message' => $e->apiMessage()], 403);
        } catch (UnitCycleException) {
            return response()->json(['message' => 'Cannot set a descendant or self as parent (would create a cycle).'], 422);
        } catch (UnitParentMissingException) {
            return response()->json(['message' => 'Parent unit not found.'], 422);
        }

        // Check if hierarchy is being changed (compare against pre-update value)
        $hierarchyChanged = $request->has('parent_id') && $request->input('parent_id') !== $oldParentId;

        // Invalidate AccessService cache for all users if hierarchy changed
        if ($hierarchyChanged) {
            app(AccessService::class)->clearAllCaches();
        }

        return response()->json([
            'success' => true,
            'data' => Unit::query()
                ->select(self::UNIT_COLUMNS)
                ->whereKey($unit->getKey())
                ->firstOrFail(),
        ]);
    }

    public function destroy(UnitScopedRequest $request, Unit $unit): JsonResponse
    {
        $ids = $request->accessibleIds();

        if (! in_array($unit->id, $ids)) {
            return response()->json(['message' => 'Unit not accessible.'], 403);
        }

        if ($unit->children()->exists()) {
            return response()->json(['message' => 'Cannot delete unit with children.'], 422);
        }

        // #949 step 5 — parity with `units.index::deleteUnit`. This endpoint
        // used to check children only, so it was strictly weaker than the UI on
        // two counts: the six non-RESTRICT inbound FKs were invisible to it
        // (a mobile client could strip staff the web UI would have refused),
        // and the one blocker the database could see — `tickets_unit_fk` —
        // escaped as an uncaught 500 instead of a 422.
        //
        // `UnitDeletionService` is shared with the Livewire list, so "what makes
        // a unit safe to delete" has exactly one definition. The counts travel
        // with the refusal: a client that can only read a sentence cannot show
        // the user what the delete is about to cost.
        //
        // #2272 (audit #2266 F-01): `delete()` counts and deletes in one
        // transaction with the unit row locked, so a write that commits while
        // the delete is in flight is either counted here (refusal) or rejected
        // by its foreign key after the delete commits — never silently NULLed
        // or CASCADEd into the gap.
        try {
            $actor = $request->user();
            $impact = app(UnitDeletionService::class)->delete(
                $unit,
                $actor instanceof User ? $actor : null,
            );
        } catch (UnitWriteScopeException $e) {
            return response()->json(['message' => $e->apiMessage()], 403);
        } catch (\Throwable $e) {
            // A RESTRICT FK can still fire here if a writer slipped in before
            // the lock. Keep a blocked delete a 422 with a reason rather than
            // an unhandled 500, and log it: a user complaint is the only other
            // evidence this branch ever fired.
            report($e);

            return response()->json(['message' => 'Cannot delete unit.'], 422);
        }

        if (! $impact->isClear()) {
            return response()->json([
                'message' => 'Cannot delete unit.',
                'blockers' => $impact->blockers(),
            ], 422);
        }

        // Invalidate AccessService cache as hierarchy is changing. Placement is
        // the fix (#1403): the bump is only legitimate after a COMMITTED delete,
        // and it stays outside the try so a cache-backend failure cannot be
        // reported as "Cannot delete unit." for a delete that succeeded.
        app(AccessService::class)->clearAllCaches();

        return response()->json(['success' => true]);
    }
}
