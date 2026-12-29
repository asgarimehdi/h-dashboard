<?php

namespace App\Traits;

use App\Exceptions\HardwareWriteException;
use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\User;
use App\Observers\HardwareAuditObserver;
use App\Services\CacheInvalidationServiceInterface;
use App\Services\HardwareAuditScope;
use App\Services\HardwareRestoreResolver;
use App\Services\HardwareWriteService;
use App\Support\HardwareAuditChange;
use App\Support\ScopeCacheKey;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

trait HardwareIndexHelpers
{
    // ── History modal properties ─────────────────────────────────────

    public bool $showHistoryModal = false;

    public bool $showTrashModal = false;

    /**
     * #1170: the trash modal's public payload is the CURRENT PAGE only —
     * never the whole deletion history. The chunked scan, the scope filter
     * and the paginator live in `fetchTrashPage()`; what reaches the
     * snapshot is at most `TRASH_PER_PAGE` rows of tiny scalars (#1041).
     *
     * @var array<int, array<string, mixed>>
     */
    public array $trashRows = [];

    public int $trashTotal = 0;

    public int $trashCurrentPage = 1;

    /**
     * #1170: the page size is fixed, not client-settable — a tampering
     * client could otherwise inflate the public payload it receives.
     */
    private const TRASH_PER_PAGE = 20;

    /**
     * Defence in depth (issue #816): the value is only ever written
     * server-side by loadHistory()/fetchHistory(), so the client has no
     * business changing it. The scope checks live inside the write methods
     * regardless — a locked property is not the security boundary.
     */
    #[Locked]
    public ?int $historyHardwareId = null;

    #[Locked]
    public array $history = [];

    /**
     * #1779: both pagination properties are server-written only — the modal's
     * prev/next buttons call historyPage(int $page), never write a property —
     * so the client has no business changing them. Without the lock a tampered
     * `updates` payload either divides by zero in the Blade (perPage = 0), or
     * drops the SQL LIMIT entirely (a negative perPage → the whole audit
     * history into public Livewire state), or lands on a page that does not
     * exist. Mirrors the `#[Locked] historyHardwareId` decision above.
     */
    #[Locked]
    public int $historyCurrentPage = 1;

    /** Same ceiling as ClampsPageSize::MAX_PER_PAGE / App\Rules\PerPage (#894/#909). */
    private const HISTORY_PER_PAGE_MAX = 100;

    #[Locked]
    public int $historyPerPage = 15;

    #[Locked]
    public int $historyTotal = 0;

    #[Locked]
    public ?string $historyActionFilter = null;

    // ── History methods ──────────────────────────────────────────────

    public function loadHistory(int $hardwareId): void
    {
        $this->historyHardwareId = $hardwareId;
        $this->historyCurrentPage = 1;
        $this->historyActionFilter = null;
        $this->fetchHistory();
        $this->showHistoryModal = true;
    }

    /**
     * Fetch history from DB (scoped to accessible units).
     */
    private function fetchHistory(): void
    {
        // #1779: defence in depth — the modal divides by this value, so it
        // must never reach 0 here even if a future refactor unlocks the
        // property. Runs before every early return below.
        $this->historyPerPage = max(1, min(self::HISTORY_PER_PAGE_MAX, $this->historyPerPage));

        if (! $this->historyHardwareId) {
            return;
        }

        $unitId = Hardware::where('hardwares.id', $this->historyHardwareId)
            ->join('persons', 'hardwares.n_code', '=', 'persons.n_code')
            ->value('persons.u_id');

        if (! $unitId) {
            $this->history = [];
            $this->historyTotal = 0;

            return;
        }

        $accessibleIds = $this->accessibleUnitIds();
        if (! in_array($unitId, $accessibleIds)) {
            $this->history = [];
            $this->historyTotal = 0;

            return;
        }

        // The User model has no `name` column — `name` is an accessor derived
        // from the related Person (f_name . ' ' . l_name). Eager-load the
        // person relation instead of selecting a nonexistent column. Mirrors
        // the API controller (HardwareAuditController::index).
        $query = HardwareAudit::with('user.person:id,n_code,f_name,l_name')
            ->where('hardware_id', $this->historyHardwareId);

        if ($this->historyActionFilter) {
            $query->where('action', $this->historyActionFilter);
        }

        $this->historyTotal = $query->count();

        // #1779: same bounds as fetchTrashPage() (#1170) — the last page
        // depends on the filtered total, so only the count knows it.
        $lastPage = max(1, (int) ceil($this->historyTotal / $this->historyPerPage));
        $this->historyCurrentPage = min(max(1, $this->historyCurrentPage), $lastPage);

        // #1925 / #2018: operator network identifiers never leave the server on
        // this read path — mirrors HardwareAuditController::transformAudit().
        $items = $query
            ->orderByDesc('created_at')
            ->forPage($this->historyCurrentPage, $this->historyPerPage)
            ->get()
            ->map(fn ($h) => [
                'id' => $h->id,
                'action' => $h->action,
                'source' => $h->source,
                'changes' => $h->changes,
                'created_at' => $h->created_at?->toIso8601String(),
                'user' => $h->user ? [
                    'id' => $h->user->id,
                    'n_code' => $h->user->n_code,
                    'name' => $h->user->name,
                ] : null,
            ])
            ->all();

        $this->history = $items;
    }

    /**
     * Pagination for history.
     */
    public function historyPage(int $page): void
    {
        $this->historyCurrentPage = max(1, $page);
        $this->fetchHistory();
    }

    /**
     * Filter history by action.
     */
    public function filterHistory(?string $action): void
    {
        $this->historyActionFilter = $action;
        $this->historyCurrentPage = 1;
        $this->fetchHistory();
    }

    /**
     * Rollback a single field to its previous value (Issue #246).
     *
     * Scope (issue #816) is resolved from the audit itself, inside this
     * method and ahead of every existence/shape guard — never from
     * historyHardwareId, which the caller can prime through loadHistory().
     */
    public function rollbackHistoryField(int $auditId, string $field): void
    {
        if (! auth()->user()->can('manage_hardware')) {
            $this->error('شما مجوز manage_hardware ندارید.', position: 'toast-bottom');

            return;
        }

        $audit = HardwareAudit::find($auditId);

        if (! $audit || ! $this->auditInScope($audit)) {
            $this->error('رکورد تاریخچه یافت نشد.', position: 'toast-bottom');

            return;
        }

        // Field allowlist — mirrors HardwareAuditController's Rule::in(getFillable()).
        if (! in_array($field, (new Hardware)->getFillable(), true)) {
            $this->error('فیلد درخواستی مجاز نیست.', position: 'toast-bottom');

            return;
        }

        // Consistency only: the audit must belong to the history on screen.
        // Scope was already proven above, so this is no longer the boundary.
        if ($audit->hardware_id !== $this->historyHardwareId) {
            $this->error('رکورد تاریخچه یافت نشد.', position: 'toast-bottom');

            return;
        }

        $changes = $audit->changes ?? [];
        $fieldChange = collect($changes)->firstWhere('field', $field);

        if (! $fieldChange) {
            $this->error('فیلد در رکورد تاریخچه یافت نشد.', position: 'toast-bottom');

            return;
        }

        $hw = Hardware::find($audit->hardware_id);
        if (! $hw) {
            $this->error('سخت افزار یافت نشد.', position: 'toast-bottom');

            return;
        }

        // #1736: a `created` audit has no previous value — the observer stores
        // the '—' sentinel as `old` for every field, so restoring it nulls the
        // column (500 on NOT NULL) and logs a `rollback` row for a wipe. Guard
        // on the action, not the sentinel: an `updated` row legitimately stores
        // '—' for a null → value transition.
        if ($audit->action === 'created') {
            $this->error('این ردیف تاریخچه مقدار قبلی ندارد؛ بازگردانی از ردیف «ایجاد» ممکن نیست.', position: 'toast-bottom');

            return;
        }

        // Parse old value and update
        $restoredValue = $this->restoreAuditValue($fieldChange['old'] ?? '—', $field);

        // The parsed value must survive the column's cast (boolean, date) —
        // otherwise the write fails mid-request or stores a mis-typed value.
        if (! $this->valueRoundTrips($field, $restoredValue)) {
            $this->error('مقدار بازگردانی‌شده با نوع ستون سازگار نیست.', position: 'toast-bottom');

            return;
        }

        // Re-pointing hardware at another person must stay inside the caller's
        // own scope — mirrors HardwareAuditController::rollback().
        if ($field === 'n_code' && $restoredValue !== null && ! $this->nCodeInScope((string) $restoredValue)) {
            $this->error('امکان انتقال سخت‌افزار به واحد سازمانی خارج از دسترس شما نیست.', position: 'toast-bottom');

            return;
        }

        // #1669: refuse to overwrite a value that moved on after this audit row
        // was written. bulk_delete rows store a sentinel in `new`, not a value.
        $guardApplies = $audit->action !== 'bulk_delete';
        $accessibleIds = $this->accessibleUnitIds();

        try {
            $outcome = DB::transaction(function () use ($audit, $field, $fieldChange, $restoredValue, $guardApplies, $accessibleIds): string {
                $locked = Hardware::query()->whereKey($audit->hardware_id)->lockForUpdate()->first();

                if ($locked === null) {
                    return 'missing';
                }

                if ($guardApplies
                    && ! HardwareAuditChange::storedValueMatches(
                        $locked->getAttribute($field),
                        $fieldChange['new'] ?? HardwareAuditChange::NO_VALUE,
                        $field
                    )) {
                    return 'stale';
                }

                // #2274: hardware first, then the destination person — the
                // same lock order as HardwareWriteService::update(), so this
                // write serializes with PersonService::delete().
                if ($field === 'n_code' && $restoredValue !== null) {
                    app(HardwareWriteService::class)->lockAccessiblePerson((string) $restoredValue, $accessibleIds);
                }

                $locked->update([$field => $restoredValue]);

                // Log rollback (same transaction).
                app(HardwareAuditObserver::class)->recordRollbackAudit(
                    $locked,
                    [[
                        'field' => $field,
                        'old' => $fieldChange['new'] ?? '—',
                        'new' => $fieldChange['old'] ?? '—',
                    ]],
                    auth()->id()
                );

                return 'ok';
            });
        } catch (HardwareWriteException) {
            $this->error('امکان انتقال سخت‌افزار به واحد سازمانی خارج از دسترس شما نیست.', position: 'toast-bottom');

            return;
        }

        if ($outcome !== 'ok') {
            $this->error(match ($outcome) {
                'stale' => 'مقدار فعلی فیلد با این ردیف تاریخچه مطابقت ندارد؛ فیلد بعد از آن تغییر کرده است.',
                default => 'سخت افزار یافت نشد.',
            }, position: 'toast-bottom');

            return;
        }

        $this->success("فیلد {$field} به مقدار قبلی بازگردانده شد.", position: 'toast-bottom');
        $this->fetchHistory();
    }

    /**
     * Is the audit's hardware inside the caller's organizational scope?
     * Deny by default — HardwareAuditScope returns null when unprovable.
     */
    private function auditInScope(HardwareAudit $audit): bool
    {
        return app(HardwareAuditScope::class)->isAccessible($audit, $this->accessibleUnitIds());
    }

    /**
     * Does the national code resolve to a person in the caller's scope?
     */
    private function nCodeInScope(string $nCode): bool
    {
        $unitId = DB::table('persons')->where('n_code', $nCode)->value('u_id');

        return $unitId !== null && in_array((int) $unitId, $this->accessibleUnitIds(), true);
    }

    /**
     * Can the parsed restore value be written to the column's cast?
     * Booleans must be boolean (or numeric), date columns must parse.
     */
    private function valueRoundTrips(string $field, mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        $cast = (new Hardware)->getCasts()[$field] ?? null;

        if ($cast === 'boolean') {
            return is_bool($value) || is_numeric($value);
        }

        if (in_array($cast, ['date', 'datetime', 'immutable_date', 'immutable_datetime'], true)) {
            if (! is_string($value) && ! is_numeric($value)) {
                return false;
            }

            try {
                Carbon::parse((string) $value);

                return true;
            } catch (\Throwable) {
                return false;
            }
        }

        return is_scalar($value);
    }

    /**
     * Parse a stored display value back for restore.
     *
     * Field-aware parsing is shared with the API via HardwareAuditChange
     * (#2380); valueRoundTrips() stays as the second-line cast defence.
     */
    private function restoreAuditValue(string|bool $displayValue, string $field): mixed
    {
        return HardwareAuditChange::parseStoredValue($displayValue, $field);
    }

    // ── Deleted-hardware restore ─────────────────────────────────────

    /**
     * Fetch deleted hardware visible to the caller from the audit trail and
     * open the trash modal.
     *
     * Scoped (issue #816): a row is listed only when its owning unit resolves
     * into the caller's accessible units — scope that cannot be proven is
     * denied, and a row whose hardware is live again (already restored) is
     * dropped from the list.
     *
     * #1170 (option B): the candidate set is scanned in chunks of 500 with
     * the scope resolved per chunk through `HardwareAuditScope::unitIdsForAudits()`
     * (same deny-by-default predicate the PHP filter always applied).
     *
     * #1991: that scan produces a cached, ordered index (see `trashIndex()`),
     * so opening the modal, paging it or restoring a row does not rescan the
     * candidate set; only the current page's rows are fetched from it — same
     * rows, same users, newest first, so the public payload never carries the
     * whole history.
     */
    public function loadDeletedHardware(): void
    {
        $this->trashCurrentPage = 1;
        $this->fetchTrashPage();
        $this->showTrashModal = true;
    }

    /**
     * #1170: jump to a page of the filtered trash set. The bounds are
     * clamped inside `fetchTrashPage()` because the last page depends on the
     * caller's scope, which only the scan knows.
     */
    public function trashPage(int $page): void
    {
        $this->trashCurrentPage = max(1, $page);
        $this->fetchTrashPage();
    }

    /**
     * #1991: the trash index for the caller's scope, cached for five minutes
     * under the shared `hardware_stats` namespace (every hardware write bumps
     * it — `Hardware::flushStatsCache()`) plus the `unit_hierarchy` version,
     * so a person moving between units also invalidates it.
     *
     * The scope is part of the key: two callers with different accessible
     * units can never read each other's index. An empty scope is a legitimate
     * answer and hashes to its own (empty) index — never the whole org.
     *
     * @param  array<int>  $accessibleIds
     * @return list<array{id: int, hardware_id: int, created_at: string, deleted_at: string|null}>
     */
    private function trashIndex(array $accessibleIds): array
    {
        $cache = app(CacheInvalidationServiceInterface::class);

        /** @var list<array{id: int, hardware_id: int, created_at: string, deleted_at: string|null}> $index */
        $index = $cache->remember(
            'hardware_stats',
            ScopeCacheKey::hash($accessibleIds),
            fn (): array => $this->buildTrashIndex($accessibleIds),
            5,
            [
                // Distinguishes this entry from the hardware stats payload,
                // which shares the namespace and scope hash.
                'trash_index' => true,
                // A person's unit move (`Person::saved`) bumps this version;
                // scope resolves through live `persons.u_id`, so the index
                // must not outlive it.
                'hierarchy' => $cache->getVersion('unit_hierarchy'),
                // #2473: the index now lists only the newest `created` audit
                // per record, scoped by the resolved FINAL owner. Bumping this
                // dimension retires indexes cached under the old algorithm.
                'restore_resolver' => 1,
            ],
        );

        return $index;
    }

    /**
     * Build the ordered trash index for a scope: the scan, the deny-by-default
     * scope filter, the delete timestamps and the newest-first sort — all of
     * it, once, so page reads are an `array_slice`.
     *
     * @param  array<int>  $accessibleIds
     * @return list<array{id: int, hardware_id: int, created_at: string, deleted_at: string|null}>
     */
    private function buildTrashIndex(array $accessibleIds): array
    {
        // Single efficient query: find created audits for deleted hardware
        // whose live row is really gone — #1026: "deleted" is every action
        // that means the device is gone — the observer's `deleted` and the
        // bulk path's `bulk_delete` — from one shared list. #1170: both the
        // has-deletion predicate and the not-live predicate are SQL now,
        // so the scanned set is already the final candidate set.
        //
        // The scan ends in `pluck('id')`: it yields candidate IDS only, so
        // the eager load and the column list of the per-page fetch live in
        // `trashRowsFor()`, not here.
        $scan = HardwareAudit::query()
            ->where('action', 'created')
            ->whereIn('hardware_id', function ($q) {
                $q->select('hardware_id')
                    ->from('hardware_audits')
                    ->whereIn('action', HardwareAudit::DELETING_ACTIONS);
            })
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('hardwares')
                    ->whereColumn('hardwares.id', 'hardware_audits.hardware_id');
            });

        // #1170: the scope is resolved from the audit's `changes` JSON in
        // PHP (HardwareAuditScope contract, shared with the API) — the
        // deny-by-default filter below must never be guarded around the
        // accessible set, which may be legitimately EMPTY (`[]` = in scope
        // of nothing).
        /** @var Collection<int, HardwareAudit> $allowed */
        $allowed = collect();

        // The scan itself is bounded to chunks of 500 audits (option B):
        // the id page is resolved first, then the models for the candidates
        // of that chunk are fetched WITHOUT the eager-loaded `user` — scope
        // resolution only needs `changes`. `orderBy('id')` keeps the offset
        // pagination deterministic.
        $page = 0;

        do {
            $pageIds = (clone $scan)->orderBy('id')->forPage(++$page, 500)->pluck('id');

            if ($pageIds->isEmpty()) {
                break;
            }

            // #1041: select only what the scope filter and the row below
            // need. `user_id` and the eager-loaded `user` belong to the
            // per-page fetch, not to the cached index.
            $chunk = HardwareAudit::query()
                ->whereKey($pageIds->all())
                ->get(['id', 'hardware_id', 'changes', 'created_at']);

            // #2473: resolve the FINAL state once per chunk. Only the newest
            // `created` audit of a record is listed, `force_deleted` (and
            // stale/corrupt chains) are excluded, and scope comes from the
            // final owner n_code — the same resolver the API restore uses.
            $resolutions = app(HardwareRestoreResolver::class)->resolveMany($chunk);

            /** @var Collection<int, HardwareAudit> $eligible */
            $eligible = $chunk->filter(function (HardwareAudit $audit) use ($resolutions): bool {
                $resolution = $resolutions[$audit->id] ?? null;

                return $resolution !== null
                    && $resolution['status'] === HardwareRestoreResolver::STATUS_OK
                    && $resolution['latest_created_id'] === (int) $audit->id;
            });

            if ($eligible->isNotEmpty()) {
                $nCodes = [];
                foreach ($eligible as $audit) {
                    $nCodes[$audit->id] = $resolutions[$audit->id]['n_code'];
                }

                $unitIds = app(HardwareAuditScope::class)->unitIdsForResolvedNCodes($nCodes);

                $eligible
                    ->filter(function (HardwareAudit $audit) use ($unitIds, $accessibleIds) {
                        $unitId = $unitIds[$audit->id] ?? null;

                        return $unitId !== null && in_array($unitId, $accessibleIds, true);
                    })
                    ->each(function (HardwareAudit $audit) use ($allowed) {
                        $allowed->push($audit);
                    });
            }
        } while ($pageIds->count() === 500);

        if ($allowed->isEmpty()) {
            return [];
        }

        // Batch-load the delete timestamps for ALLOWED ids only, so no
        // out-of-scope id ever grows a `whereIn`; the ids are chunked in the
        // same groups of 500. #1026: the same action list keeps a
        // `bulk_delete` row's «حذف شده در» timestamp; the latest delete wins
        // when a hardware was deleted more than once.
        /** @var Collection<int, Carbon> $deleteTimestamps */
        $deleteTimestamps = collect();
        $idChunks = array_chunk($allowed->pluck('hardware_id')->unique()->values()->all(), 500);

        foreach ($idChunks as $ids) {
            HardwareAudit::query()
                ->whereIn('hardware_id', $ids)
                ->whereIn('action', HardwareAudit::DELETING_ACTIONS)
                ->groupBy('hardware_id')
                ->select('hardware_id', DB::raw('max(created_at) as latest_deleted_at'))
                ->pluck('latest_deleted_at', 'hardware_id')
                ->each(function ($latestDeletedAt, $hardwareId) use ($deleteTimestamps) {
                    $at = $latestDeletedAt === null ? null : Carbon::parse($latestDeletedAt);

                    if ($at === null) {
                        return;
                    }

                    $previous = $deleteTimestamps->get((int) $hardwareId);

                    if ($previous === null || $at->gt($previous)) {
                        $deleteTimestamps->put((int) $hardwareId, $at);
                    }
                });
        }

        // #1170: newest first — the row the modal shows is keyed on the
        // delete timestamp, with the created audit's own timestamps as
        // deterministic tie-breakers. #1991: sort while the values are still
        // Carbon, then serialize to ISO for the cache — converting first
        // would compare strings and could reorder equal timestamps.
        $sorted = $allowed
            ->map(function (HardwareAudit $audit) use ($deleteTimestamps): array {
                return [
                    'id' => (int) $audit->id,
                    'hardware_id' => (int) $audit->hardware_id,
                    'created_at' => $audit->created_at,
                    'deleted_at' => $deleteTimestamps->get($audit->hardware_id),
                ];
            })
            ->sort(function (array $a, array $b): int {
                return [$b['deleted_at'], $b['created_at'], $b['id']]
                    <=> [$a['deleted_at'], $a['created_at'], $a['id']];
            })
            ->values();

        return $sorted
            ->map(fn (array $entry): array => [
                'id' => $entry['id'],
                'hardware_id' => $entry['hardware_id'],
                'created_at' => $entry['created_at']->toIso8601String(),
                'deleted_at' => $entry['deleted_at']?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Fetch the rows for the given index entries — one query for the page,
     * mapped back in index order with the modal's small-row shape.
     *
     * #1991: the index carries ids and timestamps only; `changes` and the
     * LIVE `user.n_code` are read here, per page. Reading `user` live keeps
     * the soft-deleted-user label («سیستم») correct without invalidating the
     * index on a user write.
     *
     * @param  list<array{id: int, hardware_id: int, created_at: string, deleted_at: string|null}>  $entries
     * @return array<int, array<string, mixed>>
     */
    private function trashRowsFor(array $entries): array
    {
        if ($entries === []) {
            return [];
        }

        /** @var Collection<int, HardwareAudit> $audits */
        $audits = HardwareAudit::query()
            ->with('user:id,n_code')
            ->whereKey(array_column($entries, 'id'))
            ->get(['id', 'hardware_id', 'user_id', 'changes', 'created_at'])
            ->keyBy('id');

        // #2473: the modal displays the FINAL values (same resolver as the
        // restored row), not the creation snapshot, so the final unit sees
        // the state it is about to restore.
        $resolutions = app(HardwareRestoreResolver::class)->resolveMany($audits->values());

        $rows = [];

        foreach ($entries as $entry) {
            $audit = $audits->get($entry['id']);

            if (! $audit instanceof HardwareAudit) {
                continue;
            }

            // #1041: hand the modal plain scalars, not the model. The public
            // property is re-serialized on every Livewire round-trip, so an
            // Eloquent row — with its `changes` JSON and eager-loaded `user`
            // — is the real cost here, not the query.
            //
            // The eager-loaded relation is read directly (not
            // `$audit->user?->n_code`): the model's PHPDoc declares `user`
            // non-nullable, so the nullsafe spelling is reported as
            // unnecessary even though a `user_id = null` row is real.
            $user = $audit->getRelation('user');
            $resolution = $resolutions[$audit->id] ?? null;

            $rows[] = [
                'id' => $entry['id'],
                'hardware_id' => $entry['hardware_id'],
                'changes' => $resolution['changes'] ?? $audit->changes,
                'created_at' => Carbon::parse($entry['created_at']),
                'deleted_at' => $entry['deleted_at'] === null ? null : Carbon::parse($entry['deleted_at']),
                'user_n_code' => $user instanceof User ? $user->n_code : null,
            ];
        }

        return $rows;
    }

    /**
     * The trash index + pagination for the CURRENT page.
     *
     * #1991: the candidate set is scanned once per cache entry (five
     * minutes, invalidated by any hardware write or unit-hierarchy change),
     * not once per modal open, per page or per restore. The page itself is an
     * `array_slice` of the cached index plus one model fetch.
     */
    private function fetchTrashPage(): void
    {
        $accessibleIds = $this->accessibleUnitIds();
        $index = $this->trashIndex($accessibleIds);

        $this->trashTotal = count($index);

        if ($this->trashTotal === 0) {
            $this->trashCurrentPage = 1;
            $this->trashRows = [];

            return;
        }

        // The last page depends on the caller's scope, so the clamp lives
        // here — after a restore the previous page may no longer exist.
        $lastPage = max(1, (int) ceil($this->trashTotal / self::TRASH_PER_PAGE));
        $this->trashCurrentPage = min($this->trashCurrentPage, $lastPage);

        $offset = ($this->trashCurrentPage - 1) * self::TRASH_PER_PAGE;
        $pageEntries = array_slice($index, $offset, self::TRASH_PER_PAGE);

        $this->trashRows = $this->trashRowsFor($pageEntries);
    }

    /**
     * Restore a fully-deleted hardware record from its 'created' audit entry.
     *
     * Issue #816: organizational scope is asserted first, before the action /
     * existence / shape guards, and it is resolved from the audit itself.
     * The restored row reuses the original primary key, so a second restore
     * of the same audit stops at the "still exists" guard instead of creating
     * a duplicate — and the row drops out of the trash list.
     */
    public function restoreRecord(int $auditId): void
    {
        if (! auth()->user()->can('manage_hardware')) {
            $this->error('شما مجوز manage_hardware ندارید.', position: 'toast-bottom');

            return;
        }

        $audit = HardwareAudit::find($auditId);

        // Scope first: an out-of-scope caller gets the same answer as a
        // missing audit, so neither existence nor shape of the record leaks.
        if (! $audit || ! $this->auditInScope($audit)) {
            $this->error('رکورد تاریخچه یافت نشد.', position: 'toast-bottom');

            return;
        }

        if ($audit->action !== 'created') {
            $this->error('رکورد تاریخچه یافت نشد.', position: 'toast-bottom');

            return;
        }

        // Check it was actually deleted
        $exists = Hardware::where('id', $audit->hardware_id)->exists();
        if ($exists) {
            $this->error('این سخت‌افزار هنوز وجود دارد — از بازگردانی فیلد استفاده کنید.', position: 'toast-bottom');

            return;
        }

        if (! is_array($audit->changes)) {
            $this->error('داده‌ای برای بازگردانی وجود ندارد.', position: 'toast-bottom');

            return;
        }

        // #2473: rebuild the row from the resolved FINAL state (deletion
        // snapshot or legacy audit chain), never from the creation snapshot.
        $resolution = app(HardwareRestoreResolver::class)->resolve($audit);

        if ($resolution['status'] !== HardwareRestoreResolver::STATUS_OK) {
            $this->error('این سخت‌افزار قابل بازگردانی نیست.', position: 'toast-bottom');

            return;
        }

        // Build restore data from the resolved final field values.
        $allowed = (new Hardware)->getFillable();
        $restoreData = [];
        $pcName = $audit->hardware_id;
        $nCode = $resolution['n_code'];
        foreach ($resolution['fields'] as $field => $value) {
            // Keys outside the allowlist would be dropped silently by mass
            // assignment anyway — skip them explicitly instead of pretending.
            if (! in_array($field, $allowed, true)) {
                continue;
            }

            $restoreData[$field] = $value;
            if ($field === 'pc_name') {
                $pcName = HardwareAuditChange::formatValueForDisplay($value);
            }
        }

        // If n_code not in audit (old records created before observer fix),
        // the hardware→person link was lost on delete.
        if ($nCode === null) {
            $this->error('این رکورد قبل از ثبت n_code در تاریخچه ایجاد شده و لینک شخص حذف شده است — لطفاً به صورت دستی ایجاد کنید.', position: 'toast-bottom');

            return;
        }

        // The record must be recreated inside the caller's own scope — the
        // audit's n_code and the snapshot's n_code are not always the same.
        if (! $this->nCodeInScope((string) $nCode)) {
            $this->error('رکورد تاریخچه یافت نشد.', position: 'toast-bottom');

            return;
        }

        $restoreData['n_code'] = $nCode;
        $restoreData['id'] = $audit->hardware_id;

        // #1698: the write block is one transaction. The explicit id means the
        // primary key serialises two concurrent restores — the loser fails with
        // a unique violation that is mapped to the existing "still exists" toast.
        $rollbackChanges = array_map(
            fn (array $c) => ['field' => $c['field'], 'old' => 'حذف شده', 'new' => $c['new']],
            $resolution['changes']
        );
        $accessibleIds = $this->accessibleUnitIds();

        try {
            DB::transaction(function () use ($restoreData, $rollbackChanges, $accessibleIds): void {
                // #2274: lock the person row before inserting the restored
                // row so this serializes with PersonService::delete().
                app(HardwareWriteService::class)->lockAccessiblePerson((string) $restoreData['n_code'], $accessibleIds);

                $restoredHardware = new Hardware;
                $restoredHardware->forceFill($restoreData)->save();

                // #1698: inside the transaction on purpose — setval is
                // non-transactional, so a rollback leaves only a harmless id gap,
                // while after-commit would risk the sequence lagging the row.
                $this->advanceHardwareSequence();

                // Hardware::save() already fired HardwareAuditObserver::created()
                // inside this transaction, so only the explicit rollback entry is
                // logged here (mirrors HardwareAuditController::restoreRecord()).
                app(HardwareAuditObserver::class)->recordRollbackAudit(
                    $restoredHardware,
                    $rollbackChanges,
                    auth()->id()
                );
            });
        } catch (UniqueConstraintViolationException) {
            // Caught OUTSIDE the transaction: catching inside would leave the
            // Postgres transaction aborted (25P02).
            $this->error('این سخت‌افزار هنوز وجود دارد — از بازگردانی فیلد استفاده کنید.', position: 'toast-bottom');

            return;
        } catch (HardwareWriteException) {
            $this->error('رکورد تاریخچه یافت نشد.', position: 'toast-bottom');

            return;
        }

        $this->success("سخت‌افزار {$pcName} با موفقیت بازگردانده شد.", position: 'toast-bottom');

        // #1991: `Hardware::save()` above bumped `hardware_stats` INSIDE the
        // transaction, so a concurrent reader could have re-cached the
        // pre-restore list under the post-bump version. Bump again after
        // commit so this request's own reload — and any later reader — sees
        // the restored row drop out of the index.
        Hardware::flushStatsCache();

        // #1170: only the current page reloads after a restore — the restored
        // row drops out, the total decrements, and the operator stays where
        // they were (fetchTrashPage() clamps if the last page shrank).
        $this->trashPage($this->trashCurrentPage);
    }

    /**
     * Advance the Postgres sequence past a restored id so the next
     * auto-increment cannot collide (duplicate key on hardwares_pkey).
     * Mirrors HardwareAuditController::restoreRecord().
     */
    private function advanceHardwareSequence(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $seq = DB::selectOne("SELECT pg_get_serial_sequence('hardwares','id') as seq");
        if ($seq && $seq->seq) {
            // #2344 (F8): only advance, never rewind below an id another
            // transaction already drew from the sequence (invisible to MAX).
            DB::statement(
                'SELECT setval(?, GREATEST((SELECT COALESCE(MAX(id), 1) FROM hardwares), COALESCE(pg_sequence_last_value(?::regclass), 1)))',
                [$seq->seq, $seq->seq]
            );
        }
    }
}
