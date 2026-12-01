<?php

namespace App\Services;

use App\Models\Unit;
use App\Support\UnitAncestry;
use App\Traits\PersianNormalizer;
use Illuminate\Support\Collection;

/**
 * Tree queries for the unit hierarchy, consumed by the Livewire `unit.tree`
 * component — its only real consumer today.
 *
 * Issue #704 (Plan 30). Every method takes the caller's accessible unit IDs as
 * an argument rather than resolving them from the session: a future API caller
 * gets its scope from `UnitScopedRequest`, not `auth()`, and passing them in
 * keeps the service testable without a session.
 *
 * The `/api/hr/org-chart*` endpoints deliberately stay inline (comment in
 * OrgChartController): they interleave person counts and Flutter-specific
 * shaping into the tree walk, and HrApiTest pins their payload structurally
 * (json structure, emit-once counts, exact subtree keys) — there is no
 * byte-identical gate. Converging them onto this service is a separate,
 * test-gated change.
 *
 * Extract the logic here rather than copy-pasting it — a second feature that
 * needs a unit tree (e.g. covered population per unit) plugs its own badge
 * view into `unit.tree` and gets all of this for free.
 *
 * Query-shape note (PHPStan level 6, with larastan in this repo): every chain
 * starts with `Unit::query()->with(...)`, where `query()` and `with()` are
 * declared on `Eloquent\Builder`. An IN-filter goes inside a `where(Closure)`
 * instead of a top-level `whereIn()`, because `whereIn` lives only on
 * `Query\Builder` and resolves through `@mixin` — which types the rest of the
 * chain as a query builder and makes `with()`/`get()` unreadable to PHPStan.
 */
class UnitTreeService
{
    use PersianNormalizer;

    /**
     * Shortest term (in CHARACTERS, not bytes) that triggers a search. The old
     * page gate was `strlen() > 2` — a byte count, so two Persian characters
     * (4 bytes) searched while one latin character did not. Two characters is
     * the closest deliberate equivalent; below it the result set is
     * effectively the whole scope, so the tree just resets its expansion.
     */
    private const MIN_SEARCH_LENGTH = 2;

    /**
     * Cap on `search()` matches (#2050). The tree is NOT filtered by search —
     * only the matching branches are revealed — so the cap hides nothing from
     * the view; it bounds the per-keystroke fan-out (hydration + ancestor
     * expansion + children loading) at the shared `unit.tree` search box.
     *
     * Same value as `units/chart.blade.php`'s `SEARCH_MATCH_LIMIT` (the
     * precedent); public because the component reads it to tell whether the
     * result set may have been truncated, and a second literal in the view
     * would be free to drift.
     */
    public const SEARCH_LIMIT = 50;

    /**
     * How many rows `search()` actually fetches: one past the cap. The extra
     * row is never shown — it exists only so the caller can tell "exactly 50
     * matches" from "at least 51" and set its truncation hint accordingly
     * (#2050 review). Returning exactly `SEARCH_LIMIT` rows cannot make that
     * distinction.
     */
    public const SEARCH_FETCH_LIMIT = self::SEARCH_LIMIT + 1;

    /**
     * The roots of an access-scoped tree: accessible units whose parent is
     * either absent or OUTSIDE the scope.
     *
     * Scoping roots this way is what lets a user who can see a child unit but
     * not its parent still see that child — otherwise their tree renders empty
     * because the real top of the tree is hidden from them.
     *
     * @param  array<int>  $accessibleIds
     * @return Collection<int, Unit>
     */
    public function roots(array $accessibleIds): Collection
    {
        if ($accessibleIds === []) {
            return collect();
        }

        return Unit::query()
            ->with(['unitType'])
            ->where(function ($query) use ($accessibleIds) {
                $query->whereIn('id', $accessibleIds);
            })
            ->where(function ($query) use ($accessibleIds) {
                $query->whereNull('parent_id')
                    ->orWhereNotIn('parent_id', $accessibleIds);
            })
            ->get();
    }

    /**
     * Direct children of a unit, restricted to the scope.
     *
     * @param  array<int>  $accessibleIds
     * @return Collection<int, Unit>
     */
    public function childrenOf(int $unitId, array $accessibleIds): Collection
    {
        if ($accessibleIds === [] || ! in_array($unitId, $accessibleIds, true)) {
            return collect();
        }

        return Unit::query()
            ->with(['unitType'])
            ->where('parent_id', $unitId)
            ->where(function ($query) use ($accessibleIds) {
                $query->whereIn('id', $accessibleIds);
            })
            ->get();
    }

    /**
     * Children of SEVERAL parents in ONE query — the batch counterpart of
     * `childrenOf()`, so a tree level paints with a single round trip
     * instead of one query per node (issue #722: a 1→6→36 tree cost ~44
     * queries on initial paint when each node asked for its own children).
     *
     * Scope contract mirrors `childrenOf()`: the requested parents are
     * intersected with the scope FIRST, so an out-of-scope parent yields no
     * children — exactly as if `childrenOf()` had been called for it (a child
     * can never be in scope while its parent is not, but the method must stay
     * safe on its own). Empty inputs return an empty collection without
     * touching the database.
     *
     * Parents with no (in-scope) children get NO key in the result — callers
     * read with `->get($parentId, collect())`.
     *
     * @param  array<int>  $unitIds
     * @param  array<int>  $accessibleIds
     * @return Collection<int, Collection<int, Unit>> parent id => its children
     */
    public function childrenOfMany(array $unitIds, array $accessibleIds): Collection
    {
        $parentIds = array_values(array_intersect($unitIds, $accessibleIds));

        if ($parentIds === []) {
            return collect();
        }

        return Unit::query()
            ->with(['unitType'])
            ->where(function ($query) use ($parentIds, $accessibleIds) {
                $query->whereIn('parent_id', $parentIds)
                    ->whereIn('id', $accessibleIds);
            })
            ->get()
            ->groupBy('parent_id');
    }

    /**
     * Whether a unit has at least one child the caller may see.
     *
     * Used by the tree's node template to decide whether to draw a toggle for
     * a unit whose children are not loaded yet. Existence only — the node
     * never needs the rows themselves, and this must not degrade into a
     * per-node full fetch on every render.
     *
     * @param  array<int>  $accessibleIds
     */
    public function hasChildren(int $unitId, array $accessibleIds): bool
    {
        if ($accessibleIds === [] || ! in_array($unitId, $accessibleIds, true)) {
            return false;
        }

        return Unit::query()
            ->where(function ($query) use ($unitId, $accessibleIds) {
                $query->where('parent_id', $unitId)
                    ->whereIn('id', $accessibleIds);
            })
            ->exists();
    }

    /**
     * Batch counterpart of `hasChildren()` — which of these units have at
     * least one in-scope child, in ONE query.
     *
     * Scope contract mirrors `hasChildren()` / `childrenOfMany()`: the
     * requested parents are intersected with the scope first, and a parent
     * with no in-scope child gets NO key (callers read `isset($set[$id])`).
     *
     * @param  array<int>  $unitIds
     * @param  array<int>  $accessibleIds
     * @return array<int, true> parent id => true
     */
    public function hasChildrenOfMany(array $unitIds, array $accessibleIds): array
    {
        $parentIds = array_values(array_intersect($unitIds, $accessibleIds));

        if ($parentIds === []) {
            return [];
        }

        $ids = Unit::query()
            ->where(function ($query) use ($parentIds, $accessibleIds) {
                $query->whereIn('parent_id', $parentIds)
                    ->whereIn('id', $accessibleIds);
            })
            ->distinct()
            ->pluck('parent_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_fill_keys($ids, true);
    }

    /**
     * Scope-restricted units whose name matches the term.
     *
     * Both sides of the comparison are folded: the term through
     * `foldedTerm()`, the column through the stored `name_folded` generated
     * column (#1482). Normalizing the term alone is not enough — the stored
     * text keeps its original code points, so "حرفه‌ای" (with a ZWNJ) stays
     * invisible to a search for "حرفه ای" and "آموزش" to a search for "اموزش"
     * (issue #705).
     *
     * `units` is small (834 rows on the reference DB), so a sequential scan is
     * the right plan; the win is that the fold is no longer evaluated per row.
     *
     * Bounded and deterministically ordered (#2050): `limit()` without an
     * `orderBy()` is non-deterministic in Postgres, and the cap is what keeps a
     * two-character term from hydrating every match plus six parent hops on
     * every debounced keystroke. The query fetches `SEARCH_FETCH_LIMIT` rows
     * (50 + 1 sentinel) so the caller can prove a 51st match exists; callers
     * that display matches must keep only the first `SEARCH_LIMIT`.
     *
     * @param  array<int>  $accessibleIds
     * @return Collection<int, Unit>
     */
    public function search(string $term, array $accessibleIds): Collection
    {
        $term = trim($term);

        if (mb_strlen($term) < self::MIN_SEARCH_LENGTH || $accessibleIds === []) {
            return collect();
        }

        $folded = self::foldedTerm($term);

        return Unit::query()
            // ۶ hop = عمیق‌ترین زنجیرهٔ dev (#1285)؛ hop ۷+ lazy می‌شود.
            ->with(['unitType', 'parent.parent.parent.parent.parent.parent'])
            ->where(function ($query) use ($accessibleIds, $folded) {
                $query->whereIn('id', $accessibleIds);
                $query->where('name_folded', 'LIKE', "%{$folded}%");
            })
            ->orderBy('id')
            ->limit(self::SEARCH_FETCH_LIMIT)
            ->get();
    }

    /**
     * The full ancestor chain of a unit, ordered root first, excluding the unit
     * itself. Stops at the scope boundary, so a chain never names a unit the
     * caller is not allowed to see.
     *
     * Adapter over `UnitAncestry::chain()` (#1302): this method only turns the
     * chain of already eager/pre-linked `parent` relations into the helper's
     * flat index and maps the answer back to the same models. The scope, cycle
     * and order rules live in the helper. Scope is checked on the `parent_id`
     * attribute BEFORE the `parent` relation is touched, so an out-of-scope
     * parent is never loaded — an eager chain costs 0 queries, and only the
     * one documented lazy hop (the seventh ancestor) costs a query.
     *
     * @param  array<int>  $accessibleIds
     * @return Collection<int, Unit>
     */
    public function ancestorChain(Unit $unit, array $accessibleIds): Collection
    {
        /** @var array<int, array{name: string, parent_id: int|null}> $index */
        $index = [];
        /** @var array<int, Unit> $models */
        $models = [];
        $current = $unit;

        // Prefetch the relation chain the helper will read. `$index` doubles as
        // the visited set here: an id already indexed is a cycle.
        for ($depth = 0; $depth <= UnitAncestry::MAX_DEPTH; $depth++) {
            $id = (int) $current->id;
            $index[$id] = ['name' => $current->name, 'parent_id' => $current->parent_id];
            $models[$id] = $current;

            $parentId = $current->parent_id;

            if ($parentId === null) {
                break;
            }

            $parentId = (int) $parentId;

            if (isset($index[$parentId]) || ! UnitAncestry::inScope($parentId, $accessibleIds)) {
                break;
            }

            $parent = $current->parent;

            if (! $parent) {
                break;
            }

            $current = $parent;
        }

        return collect(UnitAncestry::chain((int) $unit->id, $index, $accessibleIds))
            ->map(fn (array $entry) => $models[$entry['id']])
            ->values();
    }
}
