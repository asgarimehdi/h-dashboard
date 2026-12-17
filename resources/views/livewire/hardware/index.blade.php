<?php

use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Observers\HardwareAuditObserver;
use App\Services\AccessService;
use App\Services\CacheInvalidationServiceInterface;
use App\Services\HardwareBulkAuditWriter;
use App\Support\HardwareAuditChange;
use App\Support\HardwareRules;
use App\Support\SignedDownload;
use App\Traits\ClampsPageSize;
use App\Traits\HardwareIndexHelpers;
use App\Traits\PersianNormalizer;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Component;
use Livewire\WithPagination;
use Mary\Traits\Toast;

return new class extends Component
{
    use ClampsPageSize;
    use HardwareIndexHelpers;
    use PersianNormalizer;
    use Toast;
    use WithPagination;

    /**
     * Issue #2288 (#2265 audit, finding 1): the route gate
     * (`role_or_permission:manage_hardware`) runs once on the page load and
     * never on `/livewire/update`, so the read/render path had no
     * re-authorization after a mid-session revoke. `boot()` runs on mount AND
     * hydrate, before every public method and render.
     */
    public function boot(): void
    {
        $this->authorize('manage_hardware');
    }

    public string $search = '';

    public int $perPage = 20;

    public bool $showHelpModal = false;

    /**
     * Get accessible unit IDs for the current user.
     *
     * @return array<int>
     */
    private function accessibleUnitIds(): array
    {
        return app(AccessService::class)->accessibleUnitIds();
    }

    /**
     * #1973: normalise the client-settable bulk selection.
     *
     * `$selected` is public Livewire state, so `/livewire/update` can carry
     * strings or nested arrays. Accept only integers and digit-only strings,
     * cast to int, and collapse duplicates (#1670). A non-id entry returns
     * null so the caller can refuse the request instead of letting `whereIn`
     * throw a 500.
     *
     * @return list<int>|null
     */
    private function normalizedSelectedIds(): ?array
    {
        $ids = [];

        foreach ($this->selected as $id) {
            if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
                return null;
            }

            $ids[] = (int) $id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Apply organizational scope to a hardware query.
     */
    private function applyOrgScope($query)
    {
        $accessibleIds = $this->accessibleUnitIds();

        if (empty($accessibleIds)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('person', fn ($q) => $q->whereIn('u_id', $accessibleIds));
    }

    public bool $showForm = false;

    public bool $showFilters = false;

    public bool $showColPanel = false;

    public ?int $editingId = null;

    public array $sortBy = ['column' => 'id', 'direction' => 'desc'];

    // #914: `$sortBy` is client-settable public Livewire state and MaryUI
    // writes the clicked header's key into it, so it can never be trusted
    // as a column name. Only real `hardwares` columns are accepted here.
    private const SORTABLE_COLUMNS = [
        'id', 'pc_name', 'type', 'os', 'ip_valid', 'ip_local', 'mac',
        'net_type', 'switch', 'port', 'vlan', 'motherboard', 'cpu', 'ram',
        'hdd', 'shutdown', 'mark', 'comments', 'clean_at', 'n_code',
    ];

    // Filter fields
    public ?string $filterType = null;

    public ?string $filterOs = null;

    public ?string $filterCpu = null;

    public ?string $filterRam = null;

    public ?string $filterHdd = null;

    public ?string $filterShutdown = null;

    public ?string $filterNetType = null;

    public ?string $filterMark = null;

    // Related filters (Person/Unit/Semat)
    public ?string $filterPerson = null;

    public ?string $filterUnit = null;

    public ?string $filterSemat = null;

    // Bulk selection
    public array $selected = [];

    // Column visibility — all DB fields available, default hidden (#507)
    public array $visibleCols = [
        'type' => true,
        'os' => true,
        'unit_name' => true,
        'ip_valid' => false,
        'ip_local' => true,
        'mac' => false,
        'net_type' => false,
        'switch' => false,
        'port' => false,
        'vlan' => false,
        'motherboard' => false,
        'cpu' => true,
        'ram' => true,
        'hdd' => true,
        'shutdown' => false,
        'mark' => false,
        'comments' => false,
        'clean_at' => false,
        'status' => true,
    ];

    // Form fields
    public ?string $n_code = null;

    public ?string $n_code_status = null; // 'valid', 'invalid', or null

    public ?string $n_code_name = null;

    public ?string $n_code_unit = null;

    public ?string $pc_name = null;

    public ?string $type = null;

    public ?string $os = null;

    public ?string $ip_valid = null;

    public ?string $ip_local = null;

    public ?string $mac = null;

    public ?string $net_type = null;

    public ?string $switch = null;

    public ?string $port = null;

    public bool $shutdown = true;

    public ?string $vlan = null;

    public ?string $motherboard = null;

    public ?string $cpu = null;

    public ?string $ram = null;

    public ?string $hdd = null;

    public ?string $comments = null;

    public bool $mark = false;

    public ?string $clean_at = null;

    // Person search
    public string $personSearch = '';

    public array $personResults = [];

    public ?string $selectedPersonName = null;

    public function updatedPersonSearch(): void
    {
        $normalized = self::normalizeForQuery($this->personSearch);
        if (strlen($normalized) < 2) {
            $this->personResults = [];

            return;
        }

        $accessibleIds = $this->accessibleUnitIds();

        $this->personResults = Person::whereIn('u_id', $accessibleIds)
            ->where(function ($q) use ($normalized) {
                $q->where('n_code', 'LIKE', "%{$normalized}%")
                    ->orWhere('f_name', 'LIKE', "%{$normalized}%")
                    ->orWhere('l_name', 'LIKE', "%{$normalized}%")
                    // Issue #1009: `||` (NOT `concat()`) so the
                    // `persons_fullname_trgm_idx` expression index applies.
                    ->orWhereRaw("(f_name || ' ' || l_name) LIKE ?", ["%{$normalized}%"]);
            })
            ->limit(10)
            ->get()
            ->map(fn ($p) => ['n_code' => $p->n_code, 'name' => trim($p->f_name.' '.$p->l_name)])
            ->toArray();
    }

    public function updatedNCode($value): void
    {
        if (strlen($value) < 10) {
            $this->n_code_status = null;
            $this->n_code_name = null;
            $this->n_code_unit = null;

            return;
        }

        $accessibleIds = $this->accessibleUnitIds();

        $person = Person::whereIn('u_id', $accessibleIds)
            ->where('n_code', $value)
            ->first();

        if ($person) {
            $this->n_code_status = 'valid';
            $this->n_code_name = trim($person->f_name.' '.$person->l_name);
            $this->n_code_unit = $person->unit?->name;
        } else {
            $this->n_code_status = 'invalid';
            $this->n_code_name = null;
            $this->n_code_unit = null;
        }
    }

    /**
     * A filter change starts a new result set (issue #1024's contract).
     */
    public function updated(string $property): void
    {
        if ($property === 'search' || in_array($property, self::TOGGLE_FILTER_ALLOWLIST, true)) {
            $this->resetPage();
        }
    }

    public function selectPerson(string $nCode, string $name): void
    {
        $this->n_code = $nCode;
        $this->n_code_status = 'valid';
        $this->n_code_name = $name;
        $this->personSearch = '';
        $this->personResults = [];
    }

    private function resetForm(): void
    {
        $this->reset([
            'n_code', 'n_code_status', 'n_code_name', 'n_code_unit',
            'pc_name', 'type', 'os',
            'ip_valid', 'ip_local', 'mac', 'net_type', 'switch', 'port',
            'shutdown', 'vlan', 'motherboard', 'cpu', 'ram', 'hdd',
            'comments', 'mark', 'clean_at', 'personSearch', 'personResults', 'selectedPersonName',
        ]);
    }

    public function clearFilters(): void
    {
        $this->reset([
            'search',
            'filterType', 'filterOs', 'filterCpu', 'filterRam',
            'filterHdd', 'filterShutdown', 'filterNetType', 'filterMark',
            'filterPerson', 'filterUnit', 'filterSemat',
        ]);
        $this->resetPage();
    }

    /** @var list<string> Explicit allowlist of client-supplied property names. */
    private const TOGGLE_FILTER_ALLOWLIST = [
        'filterType',
        'filterOs',
        'filterCpu',
        'filterRam',
        'filterHdd',
        'filterShutdown',
        'filterNetType',
        'filterMark',
        'filterPerson',
        'filterUnit',
        'filterSemat',
    ];

    /**
     * Toggle a quick-preset filter on/off. Clicking an already-active preset
     * clears it (so users can remove a filter by clicking it again).
     */
    public function toggleFilter(string $property, string $value): void
    {
        if (in_array($property, self::TOGGLE_FILTER_ALLOWLIST, true)) {
            $this->$property = ($value === $this->$property) ? null : $value;
            $this->resetPage();
        }
    }

    public function toggleColPanel(): void
    {
        $this->showColPanel = ! $this->showColPanel;
    }

    public function hasActiveFilters(): bool
    {
        return collect([
            $this->filterType, $this->filterOs, $this->filterCpu,
            $this->filterRam, $this->filterHdd, $this->filterShutdown,
            $this->filterNetType, $this->filterMark,
            $this->filterPerson, $this->filterUnit, $this->filterSemat,
        ])->filter()->isNotEmpty();
    }

    public function cancelEdit(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->editingId = null;
        $this->showForm = false;
    }

    public function startCreate(): void
    {
        $this->resetValidation();
        $this->resetForm();
        $this->editingId = null;
        $this->showForm = true;
    }

    public function createHardware(): void
    {
        // Issue #892/#975: the route gate (`role_or_permission:manage_hardware`)
        // does not run on `/livewire/update`, so this mutator re-checks it here.
        // It must come FIRST — nothing below is scoped by anything a later
        // check could undo.
        $this->authorize('manage_hardware');

        $accessibleIds = $this->accessibleUnitIds();

        // #1730: an empty <input type="date"> sends '', and `Carbon::parse('')`
        // is "now" — it would store today. The API stores null (its HTTP
        // middleware converts empty strings first); normalise for parity.
        $this->clean_at = filled($this->clean_at) ? $this->clean_at : null;

        $this->validate(HardwareRules::webRules($accessibleIds));

        // #2274: the write path locks the person row and re-checks existence
        // and scope inside the transaction. The validation above is a
        // snapshot; a concurrent person delete/transfer must not leave an
        // orphan or out-of-scope hardware row behind.
        try {
            app(\App\Services\HardwareWriteService::class)->create($this->only([
                'n_code', 'pc_name', 'type', 'os', 'ip_valid', 'ip_local', 'mac',
                'net_type', 'switch', 'port', 'shutdown', 'vlan', 'motherboard',
                'cpu', 'ram', 'hdd', 'comments', 'mark', 'clean_at',
            ]), $accessibleIds);
        } catch (\App\Exceptions\HardwareWriteException $e) {
            $this->error(
                $e->reason === \App\Exceptions\HardwareWriteException::PERSON_MISSING
                    ? 'این پرسنل دیگر وجود ندارد.'
                    : 'شما به این پرسنل دسترسی ندارید.',
                position: 'toast-bottom'
            );

            return;
        }

        $this->success("سخت افزار {$this->pc_name} ایجاد شد", 'با موفقیت', position: 'toast-bottom');
        $this->cancelEdit();
    }

    public function editHardware($id): void
    {
        // Issue #975: deliberately NOT gated, unlike `edit*` on the kargozini
        // lookups. It writes no row and copies nothing sensitive into the
        // response beyond what `hardwares()` already renders to this actor; the
        // write is `updateHardware()` above, which is gated AND re-derives
        // `accessibleUnitIds()` itself. A client that skips this method and
        // sets `editingId` directly (it is not #[Locked]) still cannot write.
        $this->resetValidation();
        $hw = Hardware::with('person')->findOrFail($id);

        $accessibleIds = $this->accessibleUnitIds();
        if (! in_array($hw->person?->u_id, $accessibleIds)) {
            $this->error('شما به این سخت‌افزار دسترسی ندارید.', position: 'toast-bottom');

            return;
        }

        $this->editingId = (int) $id;
        $this->fill($hw->toArray());
        $this->clean_at = $hw->clean_at?->format('Y-m-d');
        $this->selectedPersonName = $hw->person ? trim($hw->person->f_name.' '.$hw->person->l_name) : null;
        $this->showForm = false;
    }

    public function updateHardware(): void
    {
        // Issue #892/#975: the route gate (`role_or_permission:manage_hardware`)
        // does not run on `/livewire/update`, so this mutator re-checks it here.
        // It must come FIRST — nothing below is scoped by anything a later
        // check could undo.
        $this->authorize('manage_hardware');

        $accessibleIds = $this->accessibleUnitIds();

        // Issue #842: the destination person must be inside the caller's scope before
        // anything is written. The explicit check comes FIRST so a legitimate user who
        // types another unit's n_code gets the Persian message instead of a bare
        // validation error; the scoped exists rule is the second layer of the same
        // contract (same two-layer shape as createHardware()).
        if (filled($this->n_code)) {
            $person = Person::where('n_code', $this->n_code)->first();

            if (! in_array($person?->u_id, $accessibleIds)) {
                $this->error('شما به این پرسنل دسترسی ندارید.', position: 'toast-bottom');

                return;
            }
        }

        // #1730: same '' → null normalisation as createHardware() — see there.
        $this->clean_at = filled($this->clean_at) ? $this->clean_at : null;

        $this->validate(HardwareRules::webRules($accessibleIds));

        $hw = Hardware::with('person')->findOrFail($this->editingId);

        if (! in_array($hw->person?->u_id, $accessibleIds)) {
            $this->error('شما به این سخت‌افزار دسترسی ندارید.', position: 'toast-bottom');

            return;
        }

        // #2274: lock and re-check both the current and destination person
        // under the transaction; the checks above remain the fast path.
        try {
            app(\App\Services\HardwareWriteService::class)->update($hw, $this->only([
                'n_code', 'pc_name', 'type', 'os', 'ip_valid', 'ip_local', 'mac',
                'net_type', 'switch', 'port', 'shutdown', 'vlan', 'motherboard',
                'cpu', 'ram', 'hdd', 'comments', 'mark', 'clean_at',
            ]), $accessibleIds);
        } catch (\App\Exceptions\HardwareWriteException $e) {
            $this->error(
                $e->forCurrentPerson || $e->reason === \App\Exceptions\HardwareWriteException::HARDWARE_MISSING
                    ? 'شما به این سخت‌افزار دسترسی ندارید.'
                    : 'شما به این پرسنل دسترسی ندارید.',
                position: 'toast-bottom'
            );

            return;
        }

        $this->success("سخت افزار {$this->pc_name} بروزرسانی شد", 'با موفقیت', position: 'toast-bottom');
        $this->cancelEdit();
    }

    public function delete(Hardware $hardware): void
    {
        // Issue #892/#975: the route gate (`role_or_permission:manage_hardware`)
        // does not run on `/livewire/update`, so this mutator re-checks it here.
        // It must come FIRST — nothing below is scoped by anything a later
        // check could undo.
        $this->authorize('manage_hardware');

        $hardware->load('person');

        $accessibleIds = $this->accessibleUnitIds();
        if (! in_array($hardware->person?->u_id, $accessibleIds)) {
            $this->error('شما به این سخت‌افزار دسترسی ندارید.', position: 'toast-bottom');

            return;
        }

        try {
            $hardware->delete();
            $this->warning("سخت افزار {$hardware->pc_name} حذف شد", 'با موفقیت', position: 'toast-bottom');
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            // Issue #892/#975: defence in depth. The `authorize()` above sits
            // OUTSIDE this try, so the 403 never actually reaches here today —
            // this clause exists so that a later edit which moves the check
            // inside the try cannot turn a revoked holder's delete back into a
            // friendly "امکان حذف وجود ندارد" toast, and so the #892/#975
            // static scan keeps a handle on the ordering.
            throw $e;
        } catch (Exception $e) {
            $this->error('امکان حذف وجود ندارد.', position: 'toast-bottom');
        }
    }

    public function bulkMark(bool $value): void
    {
        // Issue #892/#975: the route gate (`role_or_permission:manage_hardware`)
        // does not run on `/livewire/update`, so this mutator re-checks it here.
        // It must come FIRST — nothing below is scoped by anything a later
        // check could undo.
        $this->authorize('manage_hardware');

        if (empty($this->selected)) {
            $this->error('هیچ ردیفی انتخاب نشده است.', position: 'toast-bottom');

            return;
        }

        // #1778: same ceiling as the API. `$selected` is public component
        // state, so /livewire/update can carry an arbitrarily large array even
        // though the UI has no select-all.
        if (count($this->selected) > HardwareRules::MAX_BULK_IDS) {
            $this->error('حداکثر '.HardwareRules::MAX_BULK_IDS.' دستگاه در یک عملیات گروهی مجاز است.', position: 'toast-bottom');

            return;
        }

        // #1973: `$selected` is public Livewire state, so /livewire/update can
        // carry strings, nested arrays or foreign ids. Normalise once; reject
        // anything that is not an id instead of letting `whereIn` throw a 500.
        $selectedIds = $this->normalizedSelectedIds();
        if ($selectedIds === null) {
            $this->error('شناسه‌های انتخاب شده معتبر نیستند.', position: 'toast-bottom');

            return;
        }

        $accessibleIds = $this->accessibleUnitIds();

        // A query-builder update fires no model events, so the observer cannot
        // double-audit these rows; the window is kept for structural parity with
        // bulkDelete() / the API, and so a future per-model rewrite cannot
        // silently double-audit.
        request()->attributes->set('suppress_audit', true);
        try {
            // #2303 (F-09): the preload, scope check and audit diff run under
            // the target row lock inside the transaction. Loading the rows
            // outside it left a stale snapshot: a concurrent mark flip was
            // overwritten with no audit row for the real change, and a person
            // moved out of scope between preload and write still got updated.
            //
            // #1744: the mass update and its audit rows are one atomic unit — a
            // failed audit insert rolls the update back. Order stays write →
            // audit (#1675/#1362).
            $refusal = \Illuminate\Support\Facades\DB::transaction(function () use ($selectedIds, $accessibleIds, $value): ?string {
                // #1026/#1675: load the rows, not just the ids — the pre-update
                // `mark` is the audit diff's `old`, exactly like
                // HardwareController::bulkMark(). The join locks the `persons`
                // rows too, so a concurrent unit transfer cannot move a target
                // out of scope mid-transaction.
                $hardwares = Hardware::join('persons', 'hardwares.n_code', '=', 'persons.n_code')
                    ->whereIn('hardwares.id', $selectedIds)
                    ->whereIn('persons.u_id', $accessibleIds)
                    ->select('hardwares.*')
                    // #2344 (F9): deterministic lock order (see API bulkMark()).
                    ->orderBy('hardwares.id')
                    ->lockForUpdate()
                    ->get();

                if ($hardwares->isEmpty()) {
                    return 'empty';
                }

                // #1973: refuse the WHOLE request when any distinct submitted id is not
                // in the accessible subset — the API twin returns 403 here. Refusing
                // (not acting on the subset) makes a partial bulk delete impossible and
                // keeps `$this->selected` intact so the operator can correct it.
                // #1670: compare against the DISTINCT count, so a retried `[5, 5]` is
                // not treated as inaccessible.
                if ($hardwares->count() !== count($selectedIds)) {
                    return 'partial';
                }

                $scopedIds = $hardwares->pluck('id')->all();

                // #1670: the writer inserts one row per model it is handed (an empty diff
                // still lands as `changes = null`), so rows already at the target value
                // must be filtered out before the mass update.
                $auditTargets = $hardwares
                    ->filter(fn (Hardware $hw): bool => $hw->mark !== $value)
                    ->values();

                Hardware::whereIn('id', $scopedIds)->update(['mark' => $value]);

                // #1675/#1362: written only AFTER the update succeeds, and only for rows
                // whose value actually changed — same writer and shape as the API.
                if ($auditTargets->isNotEmpty()) {
                    app(HardwareBulkAuditWriter::class)->batchInsertAudits(
                        $auditTargets,
                        'bulk_mark',
                        null,
                        fn (Hardware $hw): array => [
                            ['field' => 'mark', 'old' => $hw->mark, 'new' => $value],
                        ],
                    );
                }

                return null;
            });
        } finally {
            request()->attributes->remove('suppress_audit');
        }

        if ($refusal === 'empty') {
            $this->error('هیچ ردیفی در محدوده دسترسی شما نیست.', position: 'toast-bottom');

            return;
        }

        if ($refusal === 'partial') {
            $this->error('برخی از دستگاه‌های انتخاب شده در محدوده دسترسی شما نیستند.', position: 'toast-bottom');

            return;
        }

        // After the commit, synchronously — not inside the transaction and not
        // via `afterCommit()`: `flushStatsCache()` touches no database.

        // #1026/#1675: parity with the API path — the stats cache must see a web
        // bulk mark too. Invalidation is `Hardware::flushStatsCache()`; there is
        // no event listener.
        app(CacheInvalidationServiceInterface::class)->batch(function () {
            Hardware::flushStatsCache(); // Issue #376: bulk update bypasses Eloquent events
        });

        // Keep the selection so the user can immediately toggle back (e.g. "برداشتن")
        // without having to re-select — do NOT clear $this->selected here.
        $this->success('وضعیت علامت‌گذاری تغییر کرد.', position: 'toast-bottom');
    }

    /**
     * Clear the bulk selection (used by the UI after operations if needed).
     */
    public function clearSelection(): void
    {
        $this->selected = [];
    }

    public function exportExcel(): void
    {
        // Issue #892/#975: the route gate (`role_or_permission:manage_hardware`)
        // does not run on `/livewire/update`, so this mutator re-checks it here.
        // It must come FIRST — nothing below is scoped by anything a later
        // check could undo.
        $this->authorize('manage_hardware');

        $columns = array_keys(array_filter($this->visibleCols));
        // Always include core columns
        $columns = array_unique(array_merge(['n_code', 'pc_name'], $columns));

        $params = [
            'columns' => implode(',', $columns),
            'search' => $this->search,
            'type' => $this->filterType,
            'os' => $this->filterOs,
            'cpu' => $this->filterCpu,
            'ram' => $this->filterRam,
            'hdd' => $this->filterHdd,
            'shutdown' => $this->filterShutdown,
            'net_type' => $this->filterNetType,
            'mark' => $this->filterMark,
            'person' => $this->filterPerson,
            'unit' => $this->filterUnit,
            'semat' => $this->filterSemat,
        ];

        // Remove empty values
        $params = array_filter($params, fn ($v) => $v !== null && $v !== '');

        $this->dispatch('download-export', SignedDownload::url('hardware.export', $params));
    }

    public function bulkDelete(): void
    {
        // Issue #892/#975: the route gate (`role_or_permission:manage_hardware`)
        // does not run on `/livewire/update`, so this mutator re-checks it here.
        // It must come FIRST — nothing below is scoped by anything a later
        // check could undo.
        $this->authorize('manage_hardware');

        if (empty($this->selected)) {
            return;
        }

        // #1778: same ceiling as the API (see bulkMark()) — the selection is
        // public component state and is not bounded by the UI.
        if (count($this->selected) > HardwareRules::MAX_BULK_IDS) {
            $this->error('حداکثر '.HardwareRules::MAX_BULK_IDS.' دستگاه در یک عملیات گروهی مجاز است.', position: 'toast-bottom');

            return;
        }

        // #1973: see bulkMark() — same normalisation, same refusal.
        $selectedIds = $this->normalizedSelectedIds();
        if ($selectedIds === null) {
            $this->error('شناسه‌های انتخاب شده معتبر نیستند.', position: 'toast-bottom');

            return;
        }

        $accessibleIds = $this->accessibleUnitIds();

        // #1026: a mass delete fires no model `deleting` event, so the audit must
        // be written manually — but only AFTER the delete succeeds to avoid
        // phantom rows on failure (Issue #1362). Same writer and shape as the API.
        // Suppress the per-model observer during the mass delete so each device
        // gets one `bulk_delete` row, not a duplicate `deleted` one. try/finally
        // mirrors HardwareController::bulkDelete().
        request()->attributes->set('suppress_audit', true);
        try {
            // #2303 (F-09): preload, scope check and deletion snapshot are all
            // read under the row lock inside the transaction, so a concurrent
            // update cannot interleave between the snapshot and the delete.
            //
            // #1744: the mass delete and its audit rows are one atomic unit — a
            // failed audit insert rolls the delete back. Order stays delete →
            // audit (#1362).
            $refusal = \Illuminate\Support\Facades\DB::transaction(function () use ($selectedIds, $accessibleIds): ?string {
                $hardwares = Hardware::join('persons', 'hardwares.n_code', '=', 'persons.n_code')
                    ->whereIn('hardwares.id', $selectedIds)
                    ->whereIn('persons.u_id', $accessibleIds)
                    ->select('hardwares.*')
                    // #2344 (F9): deterministic lock order (see API bulkDelete()).
                    ->orderBy('hardwares.id')
                    ->lockForUpdate()
                    ->get();

                if ($hardwares->isEmpty()) {
                    return 'empty';
                }

                // #1973: a partial delete reported as complete must be impossible.
                if ($hardwares->count() !== count($selectedIds)) {
                    return 'partial';
                }

                $scopedIds = $hardwares->pluck('id')->all();

                $count = Hardware::whereIn('id', $scopedIds)->delete();

                // #1026: a mass delete fires no model `deleting` event, so the audit must
                // be written manually — but only AFTER the delete succeeds to avoid
                // phantom rows on failure (Issue #1362). Same writer and shape as the API.
                if ($count > 0) {
                    app(HardwareBulkAuditWriter::class)->batchInsertAudits(
                        $hardwares,
                        'bulk_delete',
                        null,
                        fn (Hardware $hw) => HardwareAuditChange::deletionSnapshot($hw),
                    );
                }

                return null;
            });
        } finally {
            request()->attributes->remove('suppress_audit');
        }

        if ($refusal === 'empty') {
            $this->error('هیچ ردیفی در محدوده دسترسی شما نیست.', position: 'toast-bottom');

            return;
        }

        if ($refusal === 'partial') {
            $this->error('برخی از دستگاه‌های انتخاب شده در محدوده دسترسی شما نیستند.', position: 'toast-bottom');

            return;
        }

        // #1026: parity with the API path — the stats cache must see a web bulk
        // delete too. After the commit, synchronously — see bulkMark().
        app(CacheInvalidationServiceInterface::class)->batch(function () {
            Hardware::flushStatsCache(); // Issue #376: bulk delete bypasses Eloquent events
        });

        $this->selected = [];
        $this->warning('دستگاه‌های انتخاب شده حذف شدند.', position: 'toast-bottom');
    }

    public function headers(): array
    {
        // #914: the 8 keys marked `sortable => false` below are PHP-only
        // aliases fabricated in `with()` (or no column at all), so sorting by
        // them is impossible. Key names stay unchanged — `status` and
        // `person_name` are read by `hardware/table.blade.php`.
        return [
            ['key' => 'checkbox', 'label' => '', 'class' => 'w-10', 'sortable' => false],
            ['key' => 'id', 'label' => '#', 'class' => 'w-1 hidden sm:table-cell'],
            ['key' => 'pc_name', 'label' => 'نام دستگاه', 'class' => ''],
            ['key' => 'person_name', 'label' => 'صاحب', 'class' => '', 'sortable' => false],
            ['key' => 'unit_name', 'label' => 'واحد', 'class' => 'hidden md:table-cell', 'hidden' => ! $this->visibleCols['unit_name'], 'sortable' => false],
            ['key' => 'type', 'label' => 'نوع', 'class' => 'hidden md:table-cell', 'hidden' => ! $this->visibleCols['type']],
            ['key' => 'os', 'label' => 'OS', 'class' => 'hidden lg:table-cell', 'hidden' => ! $this->visibleCols['os']],
            ['key' => 'ip_valid', 'label' => 'IP عمومی', 'class' => 'hidden lg:table-cell', 'hidden' => ! $this->visibleCols['ip_valid']],
            ['key' => 'ip_local', 'label' => 'IP', 'class' => 'hidden lg:table-cell', 'hidden' => ! $this->visibleCols['ip_local']],
            ['key' => 'mac', 'label' => 'MAC', 'class' => 'hidden xl:table-cell', 'hidden' => ! $this->visibleCols['mac']],
            ['key' => 'net_type', 'label' => 'نوع اتصال', 'class' => 'hidden xl:table-cell', 'hidden' => ! $this->visibleCols['net_type']],
            ['key' => 'switch', 'label' => 'سوئیچ', 'class' => 'hidden 2xl:table-cell', 'hidden' => ! $this->visibleCols['switch']],
            ['key' => 'port', 'label' => 'پورت', 'class' => 'hidden 2xl:table-cell', 'hidden' => ! $this->visibleCols['port']],
            ['key' => 'vlan', 'label' => 'VLAN', 'class' => 'hidden 2xl:table-cell', 'hidden' => ! $this->visibleCols['vlan']],
            ['key' => 'motherboard', 'label' => 'مادربورد', 'class' => 'hidden 2xl:table-cell', 'hidden' => ! $this->visibleCols['motherboard']],
            ['key' => 'cpu', 'label' => 'CPU', 'class' => 'hidden xl:table-cell', 'hidden' => ! $this->visibleCols['cpu']],
            ['key' => 'ram', 'label' => 'RAM', 'class' => 'hidden xl:table-cell', 'hidden' => ! $this->visibleCols['ram']],
            ['key' => 'hdd', 'label' => 'HDD', 'class' => 'hidden xl:table-cell', 'hidden' => ! $this->visibleCols['hdd']],
            ['key' => 'shutdown_display', 'label' => 'خاموشی', 'class' => 'hidden 2xl:table-cell', 'hidden' => ! $this->visibleCols['shutdown'], 'sortable' => false],
            ['key' => 'mark_display', 'label' => 'علامت', 'class' => 'hidden 2xl:table-cell', 'hidden' => ! $this->visibleCols['mark'], 'sortable' => false],
            ['key' => 'comments_display', 'label' => 'توضیحات', 'class' => 'hidden 2xl:table-cell', 'hidden' => ! $this->visibleCols['comments'], 'sortable' => false],
            ['key' => 'clean_at_display', 'label' => 'تاریخ نظافت', 'class' => 'hidden 2xl:table-cell', 'hidden' => ! $this->visibleCols['clean_at'], 'sortable' => false],
            ['key' => 'status', 'label' => 'وضعیت', 'class' => 'w-24', 'hidden' => ! $this->visibleCols['status'], 'sortable' => false],
        ];
    }

    private ?LengthAwarePaginator $hardwaresCache = null;

    public function hardwares(): LengthAwarePaginator
    {
        if ($this->hardwaresCache !== null) {
            return $this->hardwaresCache;
        }

        $query = $this->applyOrgScope(Hardware::with('person.unit'));

        // Issue #1050: one shared filter implementation for the model scopes,
        // the export controller and here.
        \App\Support\HardwareFilters::apply($query, [
            'search' => $this->search,
            'type' => $this->filterType,
            'os' => $this->filterOs,
            'cpu' => $this->filterCpu,
            'ram' => $this->filterRam,
            'hdd' => $this->filterHdd,
            'shutdown' => $this->filterShutdown,
            'net_type' => $this->filterNetType,
            'mark' => $this->filterMark,
            'person' => $this->filterPerson,
            'unit' => $this->filterUnit,
            'semat' => $this->filterSemat,
        ]);

        $column = in_array($this->sortBy['column'] ?? '', self::SORTABLE_COLUMNS, true)
            ? $this->sortBy['column'] : 'id';
        $direction = ($this->sortBy['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $query->orderBy($column, $direction);

        return $this->hardwaresCache = $query->paginate($this->pageSize());
    }

    public function with(): array
    {
        return [
            'hardwares' => $this->hardwares()->through(fn ($hw) => [
                ...$hw->toArray(),
                'person_name' => $hw->person ? trim($hw->person->f_name.' '.$hw->person->l_name) : '-',
                'unit_name' => $hw->person?->unit?->name ?? '-',
                'shutdown_display' => $hw->shutdown ? 'بله' : 'خیر',
                'mark_display' => $hw->mark ? 'بله' : 'خیر',
                'clean_at_display' => $hw->clean_at?->format('Y/m/d') ?? '—',
                'comments_display' => $hw->comments ?? '—',
                'status' => $hw->mark ? 'mark' : ($hw->shutdown ? 'off' : 'on'),
            ]),
            'headers' => $this->headers(),
        ];
    }
}; ?>

<div>
    <x-card shadow>
    @include('livewire.hardware._toolbar')

        @if($showColPanel)
            <div class="mb-4 p-4 bg-base-200 rounded-lg border-l-4 border-primary">
                <div class="flex items-center gap-2 mb-2 font-bold text-sm">
                    <x-icon name="o-view-columns" class="w-4 h-4" />
                    مدیریت نمایش ستون‌ها
                </div>
                <div class="flex flex-wrap gap-3">
                    @foreach($visibleCols as $key => $visible)
                        <label class="flex items-center gap-2 cursor-pointer text-xs">
                            <input type="checkbox" wire:model.live="visibleCols.{{ $key }}" class="checkbox checkbox-xs" />
                            {{ collect($this->headers())->firstWhere('key', $key)['label'] ?? $key }}
                            <span class="text-xs opacity-50 ml-1">({{ $key }})</span>
                        </label>
                    @endforeach
                </div>
            </div>
        @endif

        @include('livewire.hardware._form-create')

        @include('livewire.hardware._form-edit')

        {{-- Audit History Modal (Blade partial) --}}
        @include('livewire.hardware.audit-modal')

        {{-- Trash Modal (Blade partial) --}}
        @include('livewire.hardware.trash-modal')

        {{-- Hardware Table: Mobile Cards + Desktop (Blade partial) --}}
        @include('livewire.hardware.table')
    </x-card>
</div>

