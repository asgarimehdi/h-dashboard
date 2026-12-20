<?php

use App\Models\Region;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\UnitTypeRelationship;
use App\Services\AccessService;
use App\Services\UnitDeletionImpact;
use App\Services\UnitDeletionService;
use App\Traits\ClampsPageSize;
use App\Traits\PersianNormalizer;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Mary\Traits\Toast;

return new class extends Component
{
    use ClampsPageSize;
    use PersianNormalizer;
    use Toast;
    use WithPagination;

    /**
     * Issue #2288 (#2265 audit, findings 1 and 2): #975 deliberately left
     * `mount()` ungated because every WRITE re-checked `organization`. The
     * audit showed the READ/render path (`units()`, the dropdown computeds,
     * and `toggleTicketCapability`) had no re-authorization at all, so a
     * mid-session revoke kept the open tab readable. `boot()` runs on mount
     * AND hydrate, before every public method and render.
     */
    public function boot(): void
    {
        $this->authorize('organization');
    }

    public $name;

    public $description;

    public $unit_type_id;

    public $region_id;

    public $province_id;

    public $parent_id;

    /**
     * #2044: the parent picker is search-gated. This is the typed term, not
     * the list page's `$search`.
     */
    public string $parentSearch = '';

    public bool $can_receive_tickets = false;

    /**
     * «جمعیت تحت پوشش» for the CURRENT Gregorian year (#1246).
     *
     * Only base units may carry one. The year is `now()->year` — the Persian
     * label is display only; a Jalali year must never reach `unit_populations`.
     *
     * @var int|string|null string because an empty form input arrives as ''
     */
    public $population = null;

    #[Locked]
    public ?int $editingId = null;

    public string $search = '';

    public int $perPage = 20;

    public bool $modal = false;

    public bool $showHelpModal = false;

    public array $sortBy = ['column' => 'id', 'direction' => 'asc'];

    // #914: `sortBy` is client-settable, so only real columns are sortable.
    // The `*_name` entries are the `withAggregate` aliases loaded in units().
    private const SORTABLE_COLUMNS = ['id', 'name', 'description', 'unit_type_name', 'region_name', 'parent_name', 'can_receive_tickets', 'is_active'];

    #[Locked]
    public $userUnitLevel;

    #[Locked]
    public $userRegionId;

    #[Locked]
    public $fixedRegionId;

    #[Locked]
    public $userUnitTypeId;

    #[Locked]
    public $userUnitId;

    public function mount(): void
    {
        // Issue #2288: the read path is now gated in `boot()` (`organization`).
        // This mount stays lean — no second gate call here, `mount()` only
        // seeds the level logic once `boot()` has authorized the request.
        $this->determineUserLevel();
    }

    public function determineUserLevel(): void
    {
        $user = auth()->user();
        $person = $user->person;
        $unit = $person?->unit;

        if (! $unit) {
            $this->userUnitLevel = null;
            $this->userUnitId = null;

            return;
        }

        $this->userUnitTypeId = $unit->unit_type_id;
        $this->userUnitId = $unit->id;

        if ($unit->id === 1) {
            $this->userUnitLevel = 'ministry';
            $this->userRegionId = null;
        } elseif ($unit->region && $unit->region->type === 'province') {
            $this->userUnitLevel = 'province';
            $this->userRegionId = $unit->region_id;
        } elseif ($unit->region && $unit->region->type === 'county') {
            $this->userUnitLevel = 'county';
            $this->userRegionId = $unit->region_id;
            $this->fixedRegionId = $unit->region_id;
        } else {
            $this->userUnitLevel = null;
            $this->userUnitId = null;
        }
    }

    public function units(): LengthAwarePaginator
    {
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        $query = Unit::query()
            ->withAggregate('unitType', 'name')
            ->withAggregate('region', 'name')
            ->withAggregate('parent', 'name')
            ->addSelect('can_receive_tickets', 'is_active');

        $query->whereIn('id', $accessibleIds);

        if ($this->userUnitId) {
            $query->where('id', '!=', $this->userUnitId);
        }

        if (! empty($this->search)) {
            $query->where('name', 'LIKE', '%'.self::escapeLikeWildcards($this->search).'%');
        }

        $column = in_array($this->sortBy['column'] ?? '', self::SORTABLE_COLUMNS, true)
            ? $this->sortBy['column'] : 'id';
        $direction = ($this->sortBy['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $query->orderBy($column, $direction);

        return $query->paginate($this->pageSize());
    }

    /**
     * Issue #817: the org tree IS the authorization model — every write
     * must prove the target (and the new parent) sit inside the caller's
     * reachable set. Returns true when in scope, flashes an error toast
     * and returns false otherwise.
     */
    private function assertUnitInScope(int $unitId): bool
    {
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        if (! in_array($unitId, $accessibleIds, true)) {
            $this->error('شما مجاز به انجام این عملیات روی این واحد نیستید.', position: 'toast-bottom');

            return false;
        }

        return true;
    }

    /**
     * #2073: the unit-type dropdown is a render-time option list, not
     * component state. As a public property it was dehydrated to model keys
     * and lazily restored on every round-trip; as an ungated computed the
     * non-ministry BFS walk would run on every render instead. The modal gate
     * keeps both costs off the table/round-trip path.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\UnitType>
     */
    #[\Livewire\Attributes\Computed]
    public function unitTypes(): \Illuminate\Support\Collection
    {
        if (! $this->modal) {
            return collect();
        }

        return $this->getAllowedUnitTypes();
    }

    /**
     * #2073: ministry-level province dropdown, modal-gated for the same reason.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\Region>
     */
    #[\Livewire\Attributes\Computed]
    public function provinces(): \Illuminate\Support\Collection
    {
        if (! $this->modal) {
            return collect();
        }

        if ($this->userUnitLevel === 'ministry') {
            return Region::where('type', 'province')->get(['id', 'name']);
        }

        return collect();
    }

    /**
     * #2073: county dropdown, narrowed to the picked province (ministry) or
     * the caller's province (province level), modal-gated.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\Region>
     */
    #[\Livewire\Attributes\Computed]
    public function counties(): \Illuminate\Support\Collection
    {
        if (! $this->modal) {
            return collect();
        }

        if ($this->userUnitLevel === 'ministry') {
            return $this->province_id
                ? Region::where('type', 'county')->where('parent_id', $this->province_id)->get(['id', 'name'])
                : collect();
        }

        if ($this->userUnitLevel === 'province') {
            return Region::where('type', 'county')->where('parent_id', $this->userRegionId)->get(['id', 'name']);
        }

        return collect();
    }

    /**
     * How deep the unit-type walk may descend before it is truncated.
     *
     * The relationship table is shallow — the deepest real walk is 7 rounds
     * from type 1 — so this is a belt-and-braces guard, not a design limit:
     * it turns a future bad import into a short dropdown instead of a hung
     * request. The visited set is what actually makes the walk terminate.
     */
    private const int ALLOWED_UNIT_TYPES_MAX_DEPTH = 10;

    public function getAllowedUnitTypes()
    {
        if ($this->userUnitLevel === 'ministry') {
            // #1934: order the dropdown by id. `where()` without an ORDER BY
            // leaves PostgreSQL free to answer in physical heap order, which
            // the suite's inserts/rollbacks leave unsorted — the same rows
            // then come back in a different order from run to run.
            return UnitType::where('id', '!=', UnitType::ROOT_ID)->orderBy('id')->get();
        }

        return $this->walkAllowedUnitTypes();
    }

    /**
     * Breadth-first walk over unit_type_relationships.
     *
     * Issue #875: the previous loop replaced the frontier with its own
     * children and had no visited set, so the two seeded self-referencing
     * rows ([22,22] ستادی under ستادی and [17,17] فوریت under فوریت) kept the
     * frontier non-empty forever — one SELECT per round until the request
     * timed out. This mirrors the reasoning behind the UNION (not UNION ALL)
     * in Unit::recursiveDescendantQuery(): the set operator dedupes so a
     * cycle terminates; here the visited set does the same job in PHP.
     *
     * The self-edges stay in the seeder — they encode real intent, so a
     * ستادی manager must still be offered ستادی. That is why every child is
     * *collected* into the result while only the not-yet-visited ones are
     * *queued* for the next round: skipping already-seen ids before collecting
     * would return an empty dropdown for exactly the accounts the rows exist
     * for.
     *
     * @return \Illuminate\Support\Collection<int, UnitType>
     */
    private function walkAllowedUnitTypes(): \Illuminate\Support\Collection
    {
        $visited = [$this->userUnitTypeId => true];
        $frontier = [$this->userUnitTypeId];
        $allowedUnitTypeIds = [];

        for ($depth = 0; $depth < self::ALLOWED_UNIT_TYPES_MAX_DEPTH && $frontier !== []; $depth++) {
            // distinct() bounds the round's own result even if a bad import
            // ever inserts the same edge twice. #1934: order the round by id
            // so the walk visits the same types in the same order every time
            // — without it, which types the depth cap drops depends on the
            // physical row order of the pivot table.
            $childUnitTypeIds = UnitTypeRelationship::whereIn('allowed_parent_unit_type_id', $frontier)
                ->distinct()
                ->orderBy('child_unit_type_id')
                ->pluck('child_unit_type_id')
                ->all();

            $allowedUnitTypeIds = array_merge($allowedUnitTypeIds, $childUnitTypeIds);

            $frontier = [];
            foreach ($childUnitTypeIds as $childUnitTypeId) {
                if (! isset($visited[$childUnitTypeId])) {
                    $visited[$childUnitTypeId] = true;
                    $frontier[] = $childUnitTypeId;
                }
            }
        }

        $allowedUnitTypeIds = array_values(array_unique($allowedUnitTypeIds));

        if (empty($allowedUnitTypeIds)) {
            return collect();
        }

        // #1934: order by id. `whereIn` over a small table takes a Seq Scan,
        // so PostgreSQL answers in physical heap order — and the suite's
        // inserts/rollbacks leave that heap unsorted, which is how the
        // dropdown came back as [5, 3, 4] instead of [3, 4, 5] in CI.
        return UnitType::whereIn('id', $allowedUnitTypeIds)->orderBy('id')->get();
    }

    /**
     * A filter change starts a new result set (issue #1024's contract).
     */
    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedUnitTypeId($value): void
    {
        $this->reset(['province_id', 'region_id', 'parent_id']);
    }

    public function updatedProvinceId($value): void
    {
        $this->region_id = null;
        $this->parent_id = null;
    }

    public function updatedRegionId($value): void
    {
        $this->parent_id = null;
    }

    /**
     * #1040: «واحد بالادستی» is a render-time option list, not component
     * state. Under the old `public $parentUnits` every roundtrip carried the
     * whole parent list (as model keys in the snapshot — Livewire 4
     * dehydrates models/collections to just their ids) and re-fetched it back
     * to the client. As a computed property it lives per-request only: it is
     * re-built from `unit_type_id` on the next request after
     * `wire:model.live`, so the dropdown stays in sync without a snapshot.
     *
     * #2044: the modal slot renders on every request (MaryUI renders the slot
     * unconditionally), so the `$modal` gate below is what keeps list/search/
     * pagination round-trips from re-running this query at all. While the modal
     * IS open the picker is search-gated (2+ characters) and capped — the
     * ministry fallback rides the same capped, searched query instead of being
     * an uncapped second one.
     *
     * The query is deliberately NOT `accessible()`-scoped here (parity with
     * the old `getAllowedParentUnitsProperty()`): allowed-parent TYPES are
     * filtered below by the caller's provincial/county reach through the
     * `userUnitLevel`-conditional whens. The series of whens must stay
     * unconditional their-selves — an empty `region_id` list means "nothing
     * in scope", never "no filter" (AGENTS.md fail-closed rule).
     *
     * The edited unit's stored parent is always injected into the option list
     * (owner decision on #2044): it is pre-filled into a required select, so
     * hiding it behind the search term would render the field blank.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\Unit>
     */
    #[\Livewire\Attributes\Computed]
    public function parentUnits(): \Illuminate\Support\Collection
    {
        if (! $this->modal) {
            return collect();
        }

        if (! $this->unit_type_id) {
            return collect();
        }

        if ($this->unit_type_id == UnitType::ROOT_ID) {
            return collect();
        }

        $allowedParentTypeIds = UnitTypeRelationship::where('child_unit_type_id', $this->unit_type_id)
            ->pluck('allowed_parent_unit_type_id');

        $term = trim((string) $this->parentSearch);

        $parentUnits = collect();

        if (mb_strlen($term) >= self::PARENT_SEARCH_MIN_LENGTH) {
            $query = Unit::query()->whereIn('unit_type_id', $allowedParentTypeIds)
                ->when($this->userUnitLevel === 'county', function ($query) {
                    return $query->where('region_id', $this->userRegionId);
                })
                ->when($this->userUnitLevel === 'province', function ($query) {
                    return $query->whereIn('region_id', Region::where('parent_id', $this->userRegionId)->pluck('id')->push($this->userRegionId));
                });

            // The old fallback was an uncapped second query that ran whenever
            // the allowed-parent query came back empty. Decide it on the
            // term-free query (a search miss must not surface an invalid
            // parent type) and run the fallback through the same cap.
            if ($this->userUnitLevel === 'ministry' && ! (clone $query)->exists()) {
                $query = Unit::query()->where('unit_type_id', UnitType::ROOT_ID);
            }

            $parentUnits = $query
                ->where('name_folded', 'LIKE', '%'.self::foldedTerm($term).'%')
                ->orderBy('name_folded')
                ->take(self::PARENT_SEARCH_LIMIT)
                ->get(['id', 'name']);
        }

        if ($this->editingId && $this->parent_id) {
            $selectedParent = Unit::query()->whereKey($this->parent_id)->first(['id', 'name']);

            if ($selectedParent && ! $parentUnits->contains('id', $selectedParent->id)) {
                // Keep the hard ceiling: the injected option replaces the last
                // search hit rather than pushing the list to LIMIT + 1.
                $parentUnits = $parentUnits
                    ->take(self::PARENT_SEARCH_LIMIT - 1)
                    ->prepend($selectedParent)
                    ->values();
            }
        }

        return $parentUnits;
    }

    /** #2044: the parent picker only queries once the term is this long. */
    private const int PARENT_SEARCH_MIN_LENGTH = 2;

    /** #2044: hard ceiling on parent-picker options, never a scope limit. */
    private const int PARENT_SEARCH_LIMIT = 20;

    /**
     * Is the type currently selected in the form a base unit?
     *
     * The single source is `App\Support\BaseUnitTypes::IDS` (#1245) — the map
     * layer reads the same constant, so the population UI and the map can
     * never disagree about which units carry people. Do not add a second list.
     */
    public function isBaseUnitType(): bool
    {
        return in_array((int) $this->unit_type_id, \App\Support\BaseUnitTypes::IDS, true);
    }

    /**
     * Bilingual year for the population label (decision ج): the Persian year
     * is display only, the Gregorian year is what `unit_populations.year` stores.
     */
    public function populationYearLabel(): string
    {
        return \Morilog\Jalali\Jalalian::now()->getYear().' / '.now()->year;
    }

    public function saveUnit(): void
    {
        // Issue #892/#975: the route gate (`role_or_permission:organization`)
        // does not run on `/livewire/update`. Permission first, scope second —
        // they answer different questions and neither substitutes for the other.
        $this->authorize('organization');

        $rules = [
            'name' => 'required|string|max:255',
            'unit_type_id' => 'required|exists:unit_types,id',
            'region_id' => 'nullable|exists:regions,id',
            'parent_id' => $this->unit_type_id == UnitType::ROOT_ID ? 'nullable' : 'required|exists:units,id',
            'can_receive_tickets' => 'boolean',
            // #1658: free-text cap on both write paths (mirrors ticket content, #1652).
            'description' => 'nullable|string|max:20000',
            // #1246: validated only where it can be written. Hiding the input
            // in Blade is not the guard — the server must ignore the payload
            // for a non-base unit.
            // #2330 (audit #2266 F-8 a): `unit_populations.population` is a PG
            // `integer` (max 2147483647); without the cap an extra digit was
            // accepted, the unit committed, and the population INSERT threw a
            // DB overflow (500) outside the guarded unit write.
            'population' => $this->isBaseUnitType() ? 'nullable|integer|min:0|max:2147483647' : 'nullable',
        ];

        if ($this->userUnitLevel === 'ministry') {
            // #2111: the province picker must resolve to a province, not just
            // any region — `exists:regions,id` alone let a ministry write file
            // a county id under «استان», which empties the county dropdown and
            // leaves `determineRegionId()` sitting on a county id.
            $rules['province_id'] = [
                'required',
                \Illuminate\Validation\Rule::exists('regions', 'id')->where('type', 'province'),
            ];
        }

        $this->validate($rules);

        // #817: scope-check the unit being edited AND the new parent — the
        // parent check below only validates type compatibility, never scope.
        if ($this->editingId && ! $this->assertUnitInScope((int) $this->editingId)) {
            return;
        }

        if ($this->parent_id && ! $this->assertUnitInScope((int) $this->parent_id)) {
            return;
        }

        // Issue #1864: only a transition INTO the root is privileged.
        // `getAllowedUnitTypes()` hides the root type from the dropdown, but
        // `unit_type_id`/`parent_id` are client-settable on /livewire/update —
        // hiding an option is presentation, not authorization.
        $editingUnit = $this->editingId ? Unit::find($this->editingId) : null;
        $alreadyRoot = $editingUnit !== null
            && $editingUnit->parent_id === null
            && (int) $editingUnit->unit_type_id === UnitType::ROOT_ID;

        if (! $this->parent_id
            && (int) $this->unit_type_id === UnitType::ROOT_ID
            && ! $alreadyRoot
            && ! \App\Support\RootUnitPrivilege::allows(auth()->user())) {
            $this->error('ایجاد یا انتقال واحد به سطح ریشه فقط توسط مدیر سیستم مجاز است.', position: 'toast-bottom');

            return;
        }

        // Issue #2111: `region_id`/`province_id` are client-settable and the
        // value that actually lands comes from `determineRegionId()`, so the
        // region is an authorization boundary, not just an `exists` rule — a
        // unit filed into a region the caller cannot see pollutes the disease
        // aggregates and the exported county column. `RegionScope` is the ONE
        // definition, shared with Api\UnitController (FQCN on purpose: a `use`
        // import would shift this anonymous class and break its line-keyed
        // PHPStan baseline).
        $targetRegionId = $this->determineRegionId();
        $regionUnchanged = $editingUnit !== null
            && $targetRegionId !== null
            && (int) $targetRegionId === (int) $editingUnit->region_id;

        // #1864 precedent (`$alreadyRoot`): re-submitting the STORED region of
        // a legacy row must stay editable by whoever has that unit in scope —
        // name/data-repair edits are not an attribution change.
        if (! \App\Support\RegionScope::for(auth()->user())->allows($targetRegionId) && ! $regionUnchanged) {
            $this->error('منطقه انتخاب‌شده خارج از محدوده دسترسی شماست.', position: 'toast-bottom');

            return;
        }

        // Issue #2111 (owner decision 5): a ministry write carries BOTH a
        // province and a region, and `determineRegionId()` reads `region_id`
        // first — so without this a unit could be filed under a county of a
        // DIFFERENT province. Same data-integrity class as the scope gap.
        if ($this->userUnitLevel === 'ministry') {
            $provinceId = (int) $this->province_id;
            $targetRegion = Region::query()->whereKey($targetRegionId)->first(['id', 'parent_id']);

            $regionInProvince = $targetRegion !== null
                && ((int) $targetRegion->id === $provinceId || (int) $targetRegion->parent_id === $provinceId);

            if ($targetRegionId !== null && ! $regionInProvince) {
                $this->error('منطقه انتخاب‌شده با استان انتخاب‌شده همخوانی ندارد.', position: 'toast-bottom');

                return;
            }
        }

        if ($this->parent_id) {
            $parentUnit = Unit::find($this->parent_id);

            // Issue #1649: shared rule with Api\UnitController — one definition
            // of "allowed parent type", no duplicated relationship query here.
            if (! $parentUnit || ! UnitTypeRelationship::allowsParentType(
                (int) $this->unit_type_id,
                $parentUnit->unit_type_id,
            )) {
                $this->error('واحد بالادستی انتخاب‌شده مجاز نیست.');

                return;
            }
        }

        $data = [
            'name' => $this->name,
            'description' => $this->description,
            'unit_type_id' => $this->unit_type_id,
            'region_id' => $this->determineRegionId(),
            'parent_id' => $this->parent_id,
        ];

        $ticketsEnabled = \App\Support\Features::ticketsEnabled();
        if ($this->editingId) {
            // #1679: a field this actor may not write is OMITTED, not
            // overwritten with a default — `update()` then leaves the stored
            // value untouched. Same boundary as toggleTicketCapability() below.
            // #2411: the ticket capability is not writable while Tickets is disabled.
            if ($ticketsEnabled && auth()->user()->can('manage_unit_tickets')) {
                $data['can_receive_tickets'] = (bool) $this->can_receive_tickets;
            }
        } else {
            // #1679: a creator without the permission can never mint a
            // receiving unit, whatever the payload says (the #1246 doctrine:
            // the server ignores the payload; hiding the input is not a guard).
            $data['can_receive_tickets'] = (bool) (
                $ticketsEnabled
                && auth()->user()->can('manage_unit_tickets')
                && $this->can_receive_tickets
            );
        }

        $created = ! $this->editingId;
        $populationChanged = false;

        try {
            // #2330 (audit #2266 F6): the unit write and the population write
            // are ONE transaction. `UnitReparentService::update()` opens a
            // nested transaction (a savepoint), so the edit path still takes
            // the hierarchy lock while the population write stays inside the
            // same commit boundary as the unit row. A failing population write
            // rolls the unit back — and on create, a retry cannot duplicate it.
            $unit = \Illuminate\Support\Facades\DB::transaction(function () use ($data, &$populationChanged): Unit {
                if ($this->editingId) {
                    $unit = Unit::findOrFail($this->editingId);
                    // #2273 (audit #2266 F-02): the descendant-cycle guard and the
                    // parent write are one locked transaction in the shared
                    // service (same as UnitController::update), so a concurrent
                    // opposite reparent cannot close a cycle in the window. The
                    // structural/inactive-descendant rule (#817/#1737) lives there.
                    // #2384: the locked service also re-checks fresh scope, region
                    // and root authorization; pass the authenticated actor.
                    $actor = auth()->user();
                    $unit = app(\App\Services\UnitReparentService::class)->update(
                        $unit,
                        $data,
                        $actor instanceof \App\Models\User ? $actor : null,
                    );
                } else {
                    $unit = Unit::create($data);
                }

                // Only a stored unit may own a population row; the closure
                // runs after the unit row exists, in the same transaction.
                $populationChanged = $this->syncPopulation($unit);

                return $unit;
            });

            $this->success($created
                ? "واحد '{$this->name}' ایجاد شد"
                : "واحد '{$this->name}' به‌روزرسانی شد");
        } catch (\App\Exceptions\UnitCycleException $e) {
            $this->error('نمی‌توان واحد را زیرمجموعه خودش یا یکی از زیرمجموعه‌هایش قرار داد.', position: 'toast-bottom');

            return;
        } catch (\App\Exceptions\UnitParentMissingException $e) {
            $this->error('واحد والد دیگر وجود ندارد.', position: 'toast-bottom');

            return;
        } catch (\App\Exceptions\UnitWriteScopeException $e) {
            $this->error(match ($e->reason) {
                \App\Exceptions\UnitWriteScopeException::REGION => 'منطقه انتخاب‌شده خارج از محدوده دسترسی شماست.',
                \App\Exceptions\UnitWriteScopeException::ROOT => 'ایجاد یا انتقال واحد به سطح ریشه فقط توسط مدیر سیستم مجاز است.',
                default => 'شما مجاز به انجام این عملیات روی این واحد نیستید.',
            }, position: 'toast-bottom');

            return;
        } catch (\Exception $e) {
            // #1707: a failed write must leave the modal open with the user's
            // input, and must not reach the success tail (population write,
            // cache invalidation, form reset, modal close). FQCN, not a `use`
            // import: the PHPStan baseline for this file is line-keyed, so one
            // added `use` above `return new class` shifts all its entries.
            \Illuminate\Support\Facades\Log::warning('units.saveUnit failed', [
                'editing_id' => $this->editingId,
                'exception' => $e,
            ]);
            $this->error('خطا ', position: 'toast-bottom');

            return;
        }

        // #2330: bump only AFTER the transaction committed, so a rolled-back
        // population write never invalidates the map cache for nothing.
        if ($populationChanged) {
            app(\App\Services\CacheInvalidationServiceInterface::class)->increment('disease_maps');
        }

        app(\App\Services\AccessService::class)->clearAllCaches();

        $this->resetForm();
        $this->modal = false;
    }

    /**
     * Write (or delete) the current-year population row for a saved unit.
     *
     * The server-side `isBaseUnitType()` check is the real guard: a client can
     * submit `population` for a non-base unit, but it is ignored rather than
     * rejected, matching the "field does not exist for this type" contract.
     *
     * An empty value deletes ONLY `now()->year` (decision ب) — older rows are
     * the historical record and are never touched.
     */
    private function syncPopulation(Unit $unit): bool
    {
        if (! $this->isBaseUnitType()) {
            return false;
        }

        $empty = $this->population === null || $this->population === '';

        // #2330 (audit #2266 F6): delegated to the shared service, which
        // upserts atomically on the `(unit_id, year)` unique index — a
        // concurrent first-population save no longer dies with 23505. The
        // cache bump for `disease_maps` lives in `saveUnit()` after commit:
        // `UnitPopulation` has no model events, and a rolled-back write must
        // not invalidate the map cache.
        return app(\App\Services\UnitPopulationService::class)->sync(
            $unit,
            now()->year,
            $empty ? null : (int) $this->population,
        );
    }

    public function determineRegionId()
    {
        if ($this->userUnitLevel === 'county') {
            return $this->fixedRegionId;
        } elseif ($this->userUnitLevel === 'province') {
            return $this->region_id ?: $this->userRegionId;
        } elseif ($this->userUnitLevel === 'ministry') {
            return $this->region_id ?: $this->province_id;
        }

        return null;
    }

    public function editUnit($id): void
    {
        // Issue #892/#975: the route gate (`role_or_permission:organization`)
        // does not run on `/livewire/update`. Permission first, scope second —
        // they answer different questions and neither substitutes for the other.
        $this->authorize('organization');

        // #817: no scope check here used to leak any unit's data into the form.
        if (! $this->assertUnitInScope((int) $id)) {
            return;
        }

        $unit = Unit::findOrFail($id);
        $this->editingId = $id;
        $this->name = $unit->name;
        $this->description = $unit->description;
        $this->unit_type_id = $unit->unit_type_id;

        // #1246: pre-fill from the CURRENT year only. A base unit with no row
        // this year starts empty — an older year is not a fallback (decision 10:
        // never read population from another row).
        $this->population = $this->isBaseUnitType()
            ? \App\Models\UnitPopulation::query()
                ->where('unit_id', $unit->id)
                ->where('year', now()->year)
                ->value('population')
            : null;

        $this->region_id = $unit->region_id;
        $this->parent_id = $unit->parent_id;
        $this->can_receive_tickets = (bool) $unit->can_receive_tickets;

        if ($this->userUnitLevel === 'ministry' && $unit->region) {
            if ($unit->region->type === 'county') {
                $this->province_id = $unit->region->parent_id;
            } elseif ($unit->region->type === 'province') {
                $this->province_id = $unit->region_id;
            }
        }

        $this->modal = true;
    }

    public function deleteUnit(Unit $unit): void
    {
        // Issue #892/#975: the route gate (`role_or_permission:organization`)
        // does not run on `/livewire/update`. Permission first, scope second —
        // they answer different questions and neither substitutes for the other.
        $this->authorize('organization');

        // #817: Livewire model hydration applies no scope — check it here.
        if (! $this->assertUnitInScope($unit->id)) {
            return;
        }

        // #817: explicit children guard (parity with UnitController::destroy)
        // instead of relying on the swallowed FK exception below.
        if ($unit->children()->exists()) {
            $this->error('امکان حذف واحدی که زیرمجموعه دارد وجود ندارد.', position: 'toast-bottom');

            return;
        }

        // #949 steps 2–4: refuse, and say what is actually in the way.
        // Six of the eleven inbound FKs on `units` are not RESTRICT, so a delete
        // here used to silently NULL `persons.u_id`, NULL `todos.unit_id` and
        // CASCADE away `user_units` rows — orphaning 155 of 318 accounts from
        // the org tree while reporting a green toast. The counts, not this
        // component, decide what blocks: `UnitDeletionService` is shared with
        // `UnitController::destroy()` so the two surfaces cannot disagree.
        //
        // #2272 (audit #2266 F-01): `delete()` counts and deletes in one
        // transaction with the unit row locked. A write that commits while the
        // delete is in flight is either counted here (refusal) or rejected by
        // its foreign key after the delete commits — the old window between
        // the count and the delete that silently NULLed / CASCADEd a row is
        // closed.
        try {
            $actor = auth()->user();
            $impact = app(UnitDeletionService::class)->delete(
                $unit,
                $actor instanceof \App\Models\User ? $actor : null,
            );
        } catch (\App\Exceptions\UnitWriteScopeException $e) {
            $this->error('شما مجاز به انجام این عملیات روی این واحد نیستید.', position: 'toast-bottom');

            return;
        } catch (\Throwable $e) {
            report($e);
            $this->error('حذف واحد انجام نشد؛ هم‌زمان تغییری در اطلاعات آن رخ داد. دوباره تلاش کنید.', position: 'toast-bottom');
            app(\App\Services\AccessService::class)->clearAllCaches();

            return;
        }

        if (! $impact->isClear()) {
            $this->error($this->describeImpact($impact), position: 'toast-bottom');

            return;
        }

        $this->warning("$unit->name حذف شد ", 'با موفقیت', position: 'toast-bottom');

        app(\App\Services\AccessService::class)->clearAllCaches();
    }

    /**
     * #949 step 4 — the refusal names each blocking table and its count, in the
     * Persian the rest of this page is written in. The old text
     * («…زیرا در جدول دیگری استفاده شده است») described only the two RESTRICT
     * rows and implied the six cascade tables were protected — which is exactly
     * the belief that made the delete destructive.
     */
    private function describeImpact(UnitDeletionImpact $impact): string
    {
        $labels = [
            'children' => 'زیرمجموعه',
            'tickets' => 'تیکت',
            'disease_cases' => 'پرونده بیماری',
            'populations' => 'ردیف جمعیت',
            'persons' => 'پرسنل',
            'hardware' => 'سخت‌افزار',
            'todos' => 'وظیفه',
            'accounts' => 'حساب کاربری',
        ];

        $blocking = [];

        foreach ($impact->blockers() as $key => $count) {
            // `?? $key` because the keys live on `UnitDeletionImpact` and the
            // labels here; nothing links the two at compile time, and an
            // undefined index would render «» 12 «» instead of a table name.
            $blocking[] = $count.' '.($labels[$key] ?? $key);
        }

        return 'امکان حذف این واحد وجود ندارد؛ این واحد هنوز دارد: '
            .implode('، ', $blocking)
            .'. ابتدا آن‌ها را به واحد دیگری منتقل کنید یا واحد را غیرفعال کنید.';
    }

    /**
     * #949 step 1 — deactivation is the primary way to retire a unit.
     *
     * `units.is_active` already existed, already gated ticket routing
     * (`App\Rules\TicketTargetUnit`) and already had a `غیرفعال` label in the
     * export, but nothing in `app/` or `resources/` ever wrote `false`. The
     * only writer was `ZabbixDevice`. So the destructive option was the only
     * option on offer, and deleting a unit is a six-table cascade.
     *
     * This is the missing half of that feature: retire a unit and **no row is
     * touched**. `persons.u_id` stays set (a delete sets it to NULL),
     * `user_units` stays (a delete cascades it), and the unit itself stays
     * queryable. That is the half of #949's harm a delete causes and
     * deactivation does not.
     *
     * What deactivation DOES change — stated plainly, because it is easy to
     * mistake for the above — is the caller's *ancestors'* view.
     * `Unit::recursiveDescendantQuery()` filters the recursive step with
     * `WHERE u.is_active = true`, so a retired unit leaves the subtree of
     * every operator above it, and so do the still-active descendants below
     * it: retiring C in P→C→D→E moves a P-level operator's scope from
     * {P,C,D,E} to {P}. Nothing is destroyed, but from above the unit is
     * invisible — including in this list, which is how the operator would
     * otherwise have re-activated it.
     *
     * That asymmetry is deliberate and pre-existing: that filter is pinned by
     * `UnitModelTest::test_descendant_ids_still_terminates_on_an_inactive_node_in_a_cycle`
     * ("the inactive unit is EXCLUDED from the result, not included"), and
     * `TicketTargetUnit`, the users unit picker and the ticket pickers all
     * agree with it. Before this method existed nothing ever wrote `false`, so
     * the filter was inert. Whether retiring a unit should also hide it from
     * its ancestors is a product decision, not an implementation detail — see
     * the `wire:confirm` text for the decision this implementation makes
     * visible to the operator, and issue #949 for the open question.
     */
    public function setInactive(Unit $unit, bool $active): void
    {
        // Issue #892/#975: the route gate (`role_or_permission:organization`)
        // does not run on `/livewire/update`. Permission first, scope second —
        // they answer different questions and neither substitutes for the other.
        $this->authorize('organization');

        // #817 parity with `deleteUnit`: a public Livewire method hydrates its
        // model from a client-supplied id, so the scope check is not optional.
        if (! $this->assertUnitInScope($unit->id)) {
            return;
        }

        $unit->is_active = $active;
        $unit->saveQuietly();

        $status = $active ? 'فعال' : 'غیرفعال';
        $this->success("واحد «{$unit->name}» {$status} شد.", position: 'toast-bottom');

        // `is_active` is a predicate of `recursiveDescendantQuery()`, so a
        // retired unit leaves its parent's subtree — a stale `unit_hierarchy`
        // would keep serving the old tree to every caller.
        //
        // `saveQuietly()` skips the `Unit::updated` hook that invalidates
        // `report_units` and `hr_stats` as well. That is safe today because
        // every one of those keys hashes `accessibleUnitIds()` into its own
        // key, so a scope change self-invalidates; it matches
        // `toggleTicketCapability()` below. Do not "fix" this by dropping
        // `saveQuietly()` without re-checking those keys.
        app(AccessService::class)->clearAllCaches();
    }

    public function resetForm(): void
    {
        $this->reset(['name', 'description', 'unit_type_id', 'region_id', 'province_id', 'parent_id', 'parentSearch', 'editingId', 'can_receive_tickets', 'population']);
    }

    public function openModalForCreate(): void
    {
        $this->resetForm();
        $this->modal = true;
    }

    public function headers(): array
    {
        $headers = [
            ['key' => 'id', 'label' => '#', 'class' => 'w-1 hidden 2xl:table-cell'],
            ['key' => 'name', 'label' => 'نام', 'class' => 'w-40'],
            ['key' => 'description', 'label' => 'توضیحات', 'class' => 'w-8 hidden 2xl:table-cell'],
            ['key' => 'unit_type_name', 'label' => 'نوع واحد', 'class' => 'w-50 hidden sm:table-cell'],
            ['key' => 'region_name', 'label' => 'منطقه', 'class' => 'w-8 hidden sm:table-cell'],
            ['key' => 'parent_name', 'label' => 'واحد بالادستی', 'class' => 'w-20 hidden xl:table-cell'],
        ];

        // #2411: the ticket-capability column is absent in the preview edition.
        if (\App\Support\Features::ticketsEnabled()) {
            $headers[] = ['key' => 'can_receive_tickets', 'label' => 'پذیرش تیکت', 'class' => 'w-5 hidden lg:table-cell'];
        }

        $headers[] = ['key' => 'is_active', 'label' => 'وضعیت', 'class' => 'w-5 hidden lg:table-cell'];

        return $headers;
    }

    public function toggleTicketCapability($unitId): void
    {
        // #2411: fail closed while Tickets is disabled (Livewire update
        // bypasses route middleware).
        \App\Support\Features::ensureTicketsEnabled();

        // Issue #2288 (#2265 audit, finding 2): the page itself is gated by
        // `organization` on `/units`; revoking it must stop this write even on
        // an open tab (`/livewire/update` runs no route middleware).
        $this->authorize('organization');

        if (! auth()->user()->can('manage_unit_tickets')) {
            $this->error('شما مجوز مدیریت تیکت‌ها را ندارید.', position: 'toast-bottom');

            return;
        }

        $unit = Unit::find($unitId);
        if (! $unit) {
            $this->error('واحد یافت نشد.', position: 'toast-bottom');

            return;
        }

        // #817: the permission check above is not a scope check.
        if (! $this->assertUnitInScope($unit->id)) {
            return;
        }

        // #1849: read-invert-save loses concurrent toggles. Lock the row, derive
        // the new value from the LOCKED read, write inside the same transaction.
        // FQCN on purpose: no new `use` here (a shifted anonymous-class line
        // would unmatch every phpstan-baseline entry for this file).
        $toggled = \Illuminate\Support\Facades\DB::transaction(function () use ($unit): ?bool {
            $rows = \Illuminate\Support\Facades\DB::select(
                'SELECT id, can_receive_tickets FROM units WHERE id = ? FOR UPDATE',
                [$unit->id],
            );

            if ($rows === []) {
                return null;
            }

            $new = ! (bool) $rows[0]->can_receive_tickets;
            $unit->can_receive_tickets = $new;
            $unit->saveQuietly(); // deliberate: skips Unit::updated, see the is_active comment above

            return $new;
        });

        if ($toggled === null) {
            $this->error('واحد یافت نشد.', position: 'toast-bottom');

            return;
        }

        $status = $toggled ? 'فعال شد' : 'غیرفعال شد';
        $this->success("واحد «{$unit->name}» برای پذیرش تیکت {$status}.", position: 'toast-bottom');

        // After the transaction commits: bumping before commit lets a concurrent
        // reader cache the pre-commit row under the NEW version.
        app(\App\Services\AccessService::class)->clearAllCaches();
    }

    public function with(): array
    {
        return [
            'units' => $this->units(),
            'headers' => $this->headers(),
            'userUnitLevel' => $this->userUnitLevel,
        ];
    }
}; ?>

<div>
    <!-- HEADER -->
    <x-header title="مدیریت واحدهای زیر مجموعه" separator progress-indicator>
        <x-slot:middle class="!justify-end">
        </x-slot:middle>
        <x-slot:actions>
            <x-help:button section="units" wireModel="showHelpModal" />
            <x-theme-selector/>
        </x-slot:actions>
    </x-header>

    <x-help:modal wireModel="showHelpModal" section="units" />

    <!-- TABLE -->
    <x-card shadow>
        <div class="breadcrumbs flex gap-2 items-center">
            <x-ui.icon-button name="واحد جدید" label="واحد جدید" class="btn-success" wire:click="openModalForCreate" responsive icon="o-plus"/>
            <a href="{{ \App\Support\SignedDownload::url('units.export') }}"
               class="btn btn-outline btn-sm"
               title="خروجی اکسل واحدهای در دسترس">
                <x-icon name="o-arrow-down-tray" class="w-5 h-5"/>
                <span class="hidden 2xl:inline">خروجی اکسل</span>
            </a>
            @can('import-units')
                <a href="{{ route('units.import') }}"
                   class="btn btn-outline btn-sm"
                   title="ورود واحدها از فایل اکسل">
                    <x-icon name="o-arrow-up-tray" class="w-5 h-5"/>
                    <span class="hidden 2xl:inline">ورود از اکسل</span>
                </a>
            @endcan
            <div class="flex-1">
                <x-input
                    placeholder="جستجو..."
                    wire:model.live.debounce="search"
                    clearable
                    icon="o-magnifying-glass"
                    class="w-full"
                />
            </div>
        </div>
        
        <x-table :headers="$headers" :rows="$units" :sort-by="$sortBy" with-pagination per-page="perPage"
                 :per-page-values="[10, 20, 50]">
            @scope('actions', $unit)
                <div class="flex w-1/12">
                    <a href="/units/{{ $unit->id }}/map"
                       aria-label="نقشهٔ واحد"
                       title="{{ $unit->boundary_id ? 'مرز تعریف شده' : 'بدون مرز' }}"
                       class="btn btn-ghost btn-sm {{ $unit->boundary_id ? 'text-success' : 'text-base-content/50' }}">
                        <x-icon name="o-map" class="w-5 h-5"/>
                        <span class="hidden 2xl:inline">نقشه</span>
                    </a>
                    <x-ui.icon-button name="ویرایش واحد" icon="o-pencil"
                              wire:click="editUnit({{ $unit->id }})"
                              class="btn-ghost btn-sm text-primary"
                              @click="$wire.modal = true" />
                    <x-ui.icon-button name="حذف واحد" icon="o-trash"
                              wire:click="deleteUnit({{ $unit->id }})"
                              wire:confirm="حذف واحد تنها وقتی انجام می‌شود که هیچ پرسنل، سخت‌افزار، وظیفه،{{ \App\Support\Features::ticketsEnabled() ? ' تیکت' : '' }} یا حساب کاربری‌ای به آن وابسته نباشد؛ در غیر این صورت حذف رد می‌شود و دلیل آن اعلام می‌گردد. اگر قصد بازنشستگی واحد را دارید، به‌جای حذف آن را غیرفعال کنید. مطمئن هستید؟"
                              spinner
                              class="btn-ghost btn-sm text-error" />
                </div>
            @endscope

            @scope('cell_can_receive_tickets', $unit)
                <button wire:click="toggleTicketCapability({{ $unit->id }})" class="btn btn-ghost btn-sm" title="تغییر وضعیت پذیرش تیکت">
                    @if($unit->can_receive_tickets)
                        <x-icon name="o-check-circle" class="w-6 h-6 text-success" />
                        <span class="text-xs text-success hidden lg:inline">فعال</span>
                    @else
                        <x-icon name="o-x-circle" class="w-6 h-6 text-base-content/40" />
                        <span class="text-xs text-base-content/40 hidden lg:inline">غیرفعال</span>
                    @endif
                </button>
            @endscope

            {{-- #949 step 1: the non-destructive way to retire a unit. --}}
            @scope('cell_is_active', $unit)
                <button wire:click="setInactive({{ $unit->id }}, {{ $unit->is_active ? 'false' : 'true' }})"
                        wire:confirm="{{ $unit->is_active
                            ? 'این واحد و تمام زیرمجموعه‌های فعال آن از دید مدیران بالادستی حذف می‌شود. اطلاعات آن حفظ می‌شود و هر زمان می‌توانید دوباره آن را فعال کنید. مطمئن هستید؟'
                            : 'این واحد دوباره در دسترس مدیران بالادستی'.(\App\Support\Features::ticketsEnabled() ? ' و در مسیرهای تیکت' : '').' قرار می‌گیرد. مطمئن هستید؟' }}"
                        class="btn btn-ghost btn-sm"
                        title="{{ $unit->is_active ? 'غیرفعال کردن واحد' : 'فعال کردن واحد' }}">
                    @if($unit->is_active)
                        <x-icon name="o-check-circle" class="w-6 h-6 text-success" />
                        <span class="text-xs text-success hidden lg:inline">فعال</span>
                    @else
                        <x-icon name="o-x-circle" class="w-6 h-6 text-warning" />
                        <span class="text-xs text-warning hidden lg:inline">غیرفعال</span>
                    @endif
                </button>
            @endscope
        </x-table>
    </x-card>

    <!-- MODAL -->
    <x-modal wire:model="modal" title="{{ $editingId ? 'ویرایش واحد' : 'ثبت واحد جدید' }}" separator persistent>
        <x-form wire:submit.prevent="saveUnit" class="grid grid-cols-2 gap-4">
            <x-input wire:model="name" label="نام واحد" placeholder="نام واحد" required/>
            <x-input wire:model="description" label="توضیحات" placeholder="توضیحات" maxlength="20000"/>
            
            <x-select wire:model.live="unit_type_id" label="نوع واحد" :options="$this->unitTypes" option-value="id"
                      option-label="name" required placeholder="انتخاب کنید"/>

            @if($userUnitLevel === 'ministry')
                <x-select wire:model.live="province_id" label="استان" :options="$this->provinces" option-value="id"
                          option-label="name" placeholder="انتخاب کنید" required/>
            @endif

            @if($userUnitLevel === 'ministry' || $userUnitLevel === 'province')
                <x-select wire:model.live="region_id" label="شهرستان" :options="$this->counties" option-value="id"
                          option-label="name" placeholder="انتخاب کنید"/>
            @endif

            {{-- #2044: the parent picker is search-gated and capped (20 rows)
                 so the modal never ships the whole parent table. --}}
            <x-input wire:model.live.debounce.300ms="parentSearch" label="جست‌وجوی واحد بالادستی"
                     placeholder="حداقل ۲ حرف از نام واحد" icon="o-magnifying-glass"
                     hint="برای دیدن گزینه‌ها حداقل ۲ حرف از نام واحد بالادستی را بنویسید."/>

            <x-select wire:model.live="parent_id" label="واحد بالادستی" :options="$this->parentUnits" option-value="id"
                      option-label="name" :required="$unit_type_id != \App\Models\UnitType::ROOT_ID" placeholder="انتخاب کنید"/>

            {{-- #1246: only base units carry a population; the server ignores
                 the field for every other type. --}}
            @if($this->isBaseUnitType())
                <div class="col-span-2">
                    <x-input wire:model="population" type="number" min="0"
                             label="جمعیت تحت پوشش (سال {{ $this->populationYearLabel() }})"
                             hint="فقط برای واحدهای پایه؛ خالی گذاشتن یعنی جمعیت ثبت نشده." />
                </div>
            @endif

            @if(\App\Support\Features::ticketsEnabled())
            <div class="col-span-2">
                @can('manage_unit_tickets')
                    <x-toggle wire:model="can_receive_tickets" label="پذیرش تیکت"
                              hint="اگر فعال باشد، این واحد می‌تواند تیکت دریافت کند." />
                @else
                    {{-- Presentation only: saveUnit() is the guard (#1246). --}}
                    <p class="text-sm text-base-content/70">
                        پذیرش تیکت: {{ $can_receive_tickets ? 'فعال' : 'غیرفعال' }}
                        — تغییر این وضعیت نیاز به مجوز «مدیریت تیکت‌های واحد» دارد.
                    </p>
                @endcan
            </div>
            @endif

            <div class="col-span-2 flex justify-end space-x-2">
                <x-button type="submit" label="{{ $editingId ? 'به‌روزرسانی' : 'ذخیره' }}" icon="o-check"
                          class="btn-primary"/>
                <x-button label="لغو" wire:click="resetForm" @click="$wire.modal = false" icon="o-x-mark"
                          class="btn-outline"/>
            </div>
        </x-form>
    </x-modal>
</div>