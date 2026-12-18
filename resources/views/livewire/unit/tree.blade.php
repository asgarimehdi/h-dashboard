<?php

use App\Services\AccessService;
use App\Services\UnitTreeService;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Reusable unit tree (issue #704 — Plan 30).
 *
 * ============================ REUSE CONTRACT ============================
 * Owns ONLY tree mechanics: scope-rooted roots, lazy children, expanded
 * state, search, and expand/collapse-all. It knows nothing about any
 * particular kind of data.
 *
 * IN  (props):
 *   badgeView        string|null  Blade view rendered per node; receives
 *                               $unit and $badgeData. Omit for a bare tree.
 *   badgeData        array        Opaque per-unit payload (unit-id => data)
 *                               forwarded verbatim to badgeView. The tree
 *                               never interprets it.
 *   searchPlaceholder string      Search input placeholder.
 *
 * OUT (events):
 *   unit-selected    int          Fired on node click. The parent page listens
 *                               and fills its own detail panel — the tree
 *                               deliberately does not know what "selected"
 *                               means for the page embedding it. The listener
 *                               MUST re-check the id against its own
 *                               accessibleUnitIds(): selectNode is a public
 *                               Livewire method and forwards ANY id (pinned
 *                               by UnitTreeLivewireTest).
 *
 * A new feature (e.g. covered population per unit) needs ZERO tree code:
 *
 *     <livewire:unit.tree badge-view="livewire.population.coverage-badge" />
 *
 * plus a badge view and a `#[On('unit-selected')]` listener. Resist adding
 * further knobs until a second real consumer needs one.
 * =======================================================================
 */
return new class extends Component
{
    /** Levels open on first paint; deeper levels lazy-load on expand. */
    private const INITIAL_EXPAND_LEVELS = 3;

    /** Blade view rendered per node; receives $unit + $badgeData. */
    #[Locked]
    public ?string $badgeView = null;

    /**
     * Opaque per-unit payload forwarded verbatim to the badge view — the tree
     * does not know or care what it holds (counts, flags, anything keyed by
     * unit id).
     *
     * @var array<int, mixed>
     */
    #[Locked]
    public array $badgeData = [];

    /** Search input placeholder. */
    #[Locked]
    public string $searchPlaceholder = 'جستجوی واحد...';

    /**
     * Unit IDs expanded in the tree, as strings (wire:click payloads are strings).
     *
     * @var array<int, string>
     */
    public array $expanded = [];

    public string $search = '';

    /**
     * True when more units matched than the service's display cap (#2050), so
     * the revealed set is a prefix of all matches. Drives the hint next to the
     * search box; the tree itself is never filtered by the term.
     */
    public bool $searchTruncated = false;

    /**
     * Units matched by the current search (id => true). Nodes highlight from
     * THIS set instead of re-deriving a match against the raw term, so the
     * highlight and the search can never disagree about what matched.
     *
     * @var array<int, bool>
     */
    public array $matchIds = [];

    /**
     * Scope ids for the current request — resolved once, then memoized.
     *
     * @var array<int>|null
     */
    protected ?array $accessibleIds = null;

    /**
     * Presence of in-scope children for the nodes the current render can reach
     * but has not loaded. Non-snapshot: recomputed at most once per request.
     *
     * @var array<int, bool>|null
     */
    protected ?array $childPresence = null;

    /**
     * Toggle visibility for a node whose children are not in the lazy cache.
     *
     * ONE grouped query per request answers the whole render; only an id that
     * is not in that batch falls back to the per-node existence check.
     */
    protected function hasChildrenFor(int $unitId): bool
    {
        if ($this->childPresence === null) {
            $this->childPresence = $this->batchChildPresence();
        }

        return $this->childPresence[$unitId]
            ?? app(UnitTreeService::class)->hasChildren($unitId, $this->accessibleIds());
    }

    /**
     * Every node this render can show but has not loaded: the roots, plus the
     * children of every expanded node. Lazy — a fully expanded tree never asks,
     * so it pays nothing (pinned by the search query-count test).
     *
     * @return array<int, bool>
     */
    protected function batchChildPresence(): array
    {
        $candidates = [];

        foreach ($this->rootUnits as $root) {
            $candidates[(int) $root->id] = true;
        }

        foreach ($this->expanded as $expandedId) {
            $children = $this->lazyChildren[(int) $expandedId] ?? null;

            if ($children === null) {
                continue;
            }

            foreach ($children as $child) {
                $candidates[(int) $child->id] = true;
            }
        }

        if ($candidates === []) {
            return [];
        }

        $ids = array_keys($candidates);
        $withChildren = app(UnitTreeService::class)->hasChildrenOfMany($ids, $this->accessibleIds());

        $presence = [];

        foreach ($ids as $id) {
            $presence[$id] = isset($withChildren[$id]);
        }

        return $presence;
    }

    /**
     * Scope-rooted top of the tree.
     *
     * @var \Illuminate\Support\Collection<int, \App\Models\Unit>
     */
    public $rootUnits;

    /**
     * Lazily loaded children, keyed by parent unit ID.
     *
     * @var array<int, \Illuminate\Support\Collection<int, \App\Models\Unit>>
     */
    public array $lazyChildren = [];

    public function mount(): void
    {
        $this->loadData();
    }

    /**
     * The caller's accessible unit ids, resolved once per request so node
     * templates and recursive helpers never re-enter the container.
     *
     * @return array<int>
     */
    public function accessibleIds(): array
    {
        if ($this->accessibleIds === null) {
            $this->accessibleIds = app(AccessService::class)->accessibleUnitIds();
        }

        return $this->accessibleIds;
    }

    /**
     * Load the scope-rooted top of the tree, then open the first N levels.
     */
    public function loadData(): void
    {
        $accessibleIds = $this->accessibleIds();

        $this->rootUnits = app(UnitTreeService::class)->roots($accessibleIds);

        if ($this->expanded === []) {
            $this->expanded = $this->expandFirstNLevels($this->rootUnits, self::INITIAL_EXPAND_LEVELS);
        }

        $this->loadExpandedChildren();
    }

    /**
     * Expand up to maxLevel, loading children one LEVEL at a time.
     *
     * Each iteration collects the current level's ids and fetches their
     * children with a SINGLE `childrenOfMany()` call (issue #722) — the
     * recursion this replaced issued one `childrenOf()` per node, so a
     * 1→6→36 tree spent ~44 queries just to paint. Units with no children
     * get an EMPTY collection cached too, so the view renders them as leaves
     * without re-asking `hasChildren()` on every repaint.
     *
     * Deliberate behavior note: `$expanded` comes back in LEVEL order here,
     * not the old depth-first order. Every consumer is membership-only
     * (`in_array` in tree-node.blade.php, `in_array`/`array_diff` in
     * `toggle()`), so the order is unobservable.
     *
     * @param  iterable<mixed, \App\Models\Unit>  $nodes
     * @return array<int, string>
     */
    protected function expandFirstNLevels($nodes, int $maxLevel): array
    {
        $ids = [];
        $accessibleIds = $this->accessibleIds();
        $service = app(UnitTreeService::class);
        $level = collect($nodes);

        for ($depth = 1; $level->isNotEmpty() && $depth <= $maxLevel; $depth++) {
            $levelIds = [];

            foreach ($level as $node) {
                $ids[] = (string) $node->id;
                $levelIds[] = (int) $node->id;
            }

            // The deepest level that is OPENED is not descended into: its own
            // children stay lazy until the user toggles it (loadExpandedChildren
            // backfills them for the initial paint).
            if ($depth === $maxLevel) {
                break;
            }

            $grouped = $service->childrenOfMany($levelIds, $accessibleIds);

            foreach ($levelIds as $id) {
                $this->lazyChildren[$id] = $grouped->get($id, collect());
            }

            $level = $grouped->flatten();
        }

        return $ids;
    }

    /**
     * Load children for every expanded unit not yet in the lazy cache — ONE
     * batched query for all of them instead of one per node (issue #722).
     */
    public function loadExpandedChildren(): void
    {
        $missing = [];

        foreach ($this->expanded as $unitId) {
            $id = (int) $unitId;

            if (! isset($this->lazyChildren[$id])) {
                $missing[] = $id;
            }
        }

        if ($missing === []) {
            return;
        }

        $grouped = app(UnitTreeService::class)->childrenOfMany($missing, $this->accessibleIds());

        // Childless units are cached as EMPTY collections, so a repaint never
        // repeats the query for them.
        foreach ($missing as $id) {
            $this->lazyChildren[$id] = $grouped->get($id, collect());
        }
    }

    /**
     * Lazy-load the children of one unit. Out-of-scope units are ignored.
     */
    public function loadChildren(int $unitId): void
    {
        $accessibleIds = $this->accessibleIds();

        if (! in_array($unitId, $accessibleIds, true)) {
            return;
        }

        if (! isset($this->lazyChildren[$unitId])) {
            $this->lazyChildren[$unitId] = app(UnitTreeService::class)->childrenOf($unitId, $accessibleIds);
        }
    }

    /**
     * A node was clicked. Hand the id to the embedding page and let it decide
     * what to show — the tree has no opinion about the payload.
     */
    public function selectNode(int $id): void
    {
        $this->dispatch('unit-selected', unitId: $id);
    }

    /**
     * @param  int|string  $id  Unit id; wire:click delivers it unquoted, so both shapes arrive.
     */
    public function toggle($id): void
    {
        $id = (string) $id;

        if (in_array($id, $this->expanded, true)) {
            $this->expanded = array_values(array_diff($this->expanded, [$id]));
        } else {
            $this->expanded[] = $id;
            $this->loadChildren((int) $id);
        }
    }

    /**
     * Open every unit in scope: walk the hierarchy from the roots, loading
     * children as we go so the very next paint is already complete. (The old
     * org chart collected only the root ids here — "باز کردن همه" restored a
     * single level, which is not what the label promises.)
     */
    public function expandAll(): void
    {
        $accessibleIds = $this->accessibleIds();
        $this->expanded = array_values(array_unique(
            $this->collectAllIds($this->rootUnits, $accessibleIds, [])
        ));
        $this->loadExpandedChildren();
    }

    public function collapseAll(): void
    {
        $this->expanded = [];
        $this->lazyChildren = [];
    }

    /**
     * Reset the tree, then reveal every match together with its ancestor chain
     * so a deep hit is never hidden behind a collapsed branch.
     */
    public function updatedSearch(): void
    {
        $this->expanded = [];
        $this->lazyChildren = [];
        $this->matchIds = [];
        $this->searchTruncated = false;

        $accessibleIds = $this->accessibleIds();
        $matches = app(UnitTreeService::class)->search($this->search, $accessibleIds);

        // The service fetches one row past the cap (#2050 review): a 51st match
        // is the only proof that something was actually truncated. Exactly 50
        // matches must NOT raise the hint, and the sentinel row is never shown.
        $this->searchTruncated = $matches->count() > UnitTreeService::SEARCH_LIMIT;
        $matches = $matches->take(UnitTreeService::SEARCH_LIMIT);

        if ($matches->isEmpty()) {
            return;
        }

        foreach ($matches as $matched) {
            $this->matchIds[(int) $matched->id] = true;
        }

        $tree = app(UnitTreeService::class);

        foreach ($matches as $unit) {
            $this->expanded[] = (string) $unit->id;

            foreach ($tree->ancestorChain($unit, $accessibleIds) as $ancestor) {
                $this->expanded[] = (string) $ancestor->id;
            }
        }

        $this->expanded = array_values(array_unique($this->expanded));
        $this->loadExpandedChildren();
    }

    /**
     * Level-wise id walk that caches every level's children in one query
     * (`childrenOfMany`). The recursion this replaced issued one
     * `childrenOf()` per node — a 1→6→36 tree cost ~43 queries for one
     * "باز کردن همه" click, which this walk brings down to one query per
     * depth (issue #1013).
     *
     * The visited set spans the whole walk, so a `parent_id` cycle stops at
     * its own repeat instead of walking forever (same guard as
     * UnitTreeService::ancestorChain). A level whose every id is already
     * visited adds nothing and ends the loop.
     *
     * @param  iterable<mixed, \App\Models\Unit>  $nodes
     * @param  array<int>  $accessibleIds
     * @param  array<int, bool>  $visited
     * @return array<int, string>
     */
    protected function collectAllIds($nodes, array $accessibleIds, array $visited): array
    {
        $ids = [];
        $service = app(UnitTreeService::class);
        $level = collect($nodes);

        while ($level->isNotEmpty()) {
            $levelIds = [];

            foreach ($level as $node) {
                $id = (int) $node->id;

                if (isset($visited[$id])) {
                    continue;
                }

                $visited[$id] = true;
                $ids[] = (string) $node->id;
                $levelIds[] = $id;
            }

            if ($levelIds === []) {
                break;
            }

            $grouped = $service->childrenOfMany($levelIds, $accessibleIds);

            foreach ($levelIds as $id) {
                $this->lazyChildren[$id] = $grouped->get($id, collect());
            }

            $level = $grouped->flatten();
        }

        return $ids;
    }
};

?>

<div>
    {{-- Search and expand/collapse drive the TREE's state, so they live inside
         the tree component rather than on the embedding page — a parent cannot
         call into a child's state without a ref. --}}
    <div class="mb-4 flex items-center gap-2">
        <x-input
            wire:model.live.debounce.300ms="search"
            :placeholder="$searchPlaceholder"
            icon="o-magnifying-glass"
            clearable
        />
        <x-button
            wire:click="collapseAll"
            icon="o-arrows-pointing-in"
            label="جمع کردن"
            class="btn-ghost btn-sm"
        />
        <x-button
            wire:click="expandAll"
            icon="o-arrows-pointing-out"
            label="باز کردن همه"
            class="btn-ghost btn-sm"
        />
    </div>

    @if ($searchTruncated)
        {{-- سقف matchها (#2050): درخت با جستجو فیلتر نمی‌شود، پس این متن
             نمی‌گوید «۵۰ نتیجه نمایش داده شد» — فقط می‌گوید ۵۰ مورد نخست
             برجسته شده‌اند تا کاربر عبارت دقیق‌تری بجوید. --}}
        <div class="mb-3 -mt-2 text-xs text-base-content/60" dir="rtl">
            {{ \App\Services\UnitTreeService::SEARCH_LIMIT }} نتیجهٔ اول برجسته شد؛ عبارت دقیق‌تری بجویید.
        </div>
    @endif

    <x-card shadow>
        <div class="tree-container text-right" dir="rtl">
            @foreach ($rootUnits as $unit)
                @include('livewire.unit.tree-node', [
                    'unit' => $unit,
                    'level' => 0,
                    'isLast' => $loop->last,
                    'badgeView' => $badgeView,
                    'badgeData' => $badgeData,
                ])
            @endforeach

            @if ($rootUnits->isEmpty())
                <div class="text-center p-10 text-gray-400">واحدی یافت نشد.</div>
            @endif
        </div>
    </x-card>

    <style nonce="{{ Vite::cspNonce() }}">
        .tree-line-branch {
            position: absolute;
            right: -20px;
            top: 0;
            bottom: 0;
            width: 2px;
            background-color: #040505;
        }
        .tree-line-leaf {
            position: absolute;
            right: -20px;
            top: 24px;
            width: 20px;
            height: 2px;
            background-color: #040505;
        }
        .tree-node-dot {
            width: 8px;
            height: 8px;
            background-color: #040505;
            border-radius: 50%;
            position: absolute;
            right: -23px;
            top: 21px;
        }
        /* Issue #1352: half-height branch for the last child, and the
           per-level indent widths (capped at 12 levels) — formerly `style=`
           attributes in tree-node/tree-item. */
        .tree-line-branch-half {
            bottom: auto;
            height: 25px;
        }
        .tree-indent-1 { width: 28px; }
        .tree-indent-2 { width: 56px; }
        .tree-indent-3 { width: 84px; }
        .tree-indent-4 { width: 112px; }
        .tree-indent-5 { width: 140px; }
        .tree-indent-6 { width: 168px; }
        .tree-indent-7 { width: 196px; }
        .tree-indent-8 { width: 224px; }
        .tree-indent-9 { width: 252px; }
        .tree-indent-10 { width: 280px; }
        .tree-indent-11 { width: 308px; }
        .tree-indent-12 { width: 336px; }
    </style>
</div>
