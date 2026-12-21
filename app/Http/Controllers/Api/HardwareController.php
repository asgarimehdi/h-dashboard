<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\HardwareWriteException;
use App\Http\Controllers\Controller;
use App\Http\Requests\UnitScopedRequest;
use App\Models\Hardware;
use App\Rules\PerPage;
use App\Rules\StrictInteger;
use App\Services\CacheInvalidationServiceInterface;
use App\Services\HardwareBulkAuditWriter;
use App\Services\HardwareWriteService;
use App\Support\ApiError;
use App\Support\HardwareAuditChange;
use App\Support\HardwareRules;
use App\Support\ScopeCacheKey;
use App\Traits\PersianNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class HardwareController extends Controller
{
    use PersianNormalizer;

    /**
     * Shared hardware validation rules — see `App\Support\HardwareRules`.
     *
     * @param  bool  $required  true = store (n_code/pc_name required), false = update (sometimes|required)
     * @param  bool  $includeShutdown  true = include shutdown boolean (update only)
     * @return array<string, string>
     */
    private function hardwareValidationRules(bool $required = true, bool $includeShutdown = false): array
    {
        return HardwareRules::apiRules($required, $includeShutdown);
    }

    /**
     * Check if the given hardware record is within the user's accessible organizational scope.
     *
     * `$read` selects the API-audit status for an out-of-scope record: reads
     * answer 404 (no existence disclosure), writes keep the historical 403.
     */
    private function assertAccessible(UnitScopedRequest $request, Hardware $hardware, bool $read = false): void
    {
        $accessibleIds = $request->accessibleIds();

        $unitId = $hardware->relationLoaded('person')
            ? $hardware->person?->u_id
            : $hardware->person()->value('u_id');

        if (! $unitId || ! in_array($unitId, $accessibleIds)) {
            if ($read) {
                // #2287: out-of-scope reads are a generic 404 (no oracle).
                abort(404);
            }

            abort(403, 'Hardware record not accessible.');
        }
    }

    /**
     * Transform hardware model to array (inline resource logic).
     */
    private function transformHardware(Hardware $hardware): array
    {
        return [
            'id' => $hardware->id,
            'n_code' => $hardware->n_code,
            'pc_name' => $hardware->pc_name,
            'type' => $hardware->type,
            'os' => $hardware->os,
            'ip_valid' => $hardware->ip_valid,
            'ip_local' => $hardware->ip_local,
            'mac' => $hardware->mac,
            'net_type' => $hardware->net_type,
            'switch' => $hardware->switch,
            'port' => $hardware->port,
            'shutdown' => (bool) $hardware->shutdown,
            'vlan' => $hardware->vlan,
            'motherboard' => $hardware->motherboard,
            'cpu' => $hardware->cpu,
            'ram' => $hardware->ram,
            'hdd' => $hardware->hdd,
            'comments' => $hardware->comments,
            'mark' => (bool) $hardware->mark,
            'clean_at' => $hardware->clean_at?->format('Y-m-d'),
            'created_at' => $hardware->created_at?->toISOString(),
            'updated_at' => $hardware->updated_at?->toISOString(),
            'person' => $hardware->relationLoaded('person') && $hardware->person ? [
                'n_code' => $hardware->person->n_code,
                'name' => trim($hardware->person->f_name.' '.$hardware->person->l_name),
                'unit' => $hardware->person->unit?->name,
            ] : null,
        ];
    }

    public function index(UnitScopedRequest $request): array
    {
        // Issue #2152: `search[]=x` used to blow up inside the typed filter
        // scopes (TypeError) and `sort_dir[]=x` inside strtolower(), both 500s.
        // This is the same failure mode #1777 fixed on PersonController; the
        // hardware list was missed. `sort_by` stays unvalidated on purpose: an
        // unknown value already falls back to `id` and never reaches orderBy(),
        // so rejecting it would be a contract change.
        $request->validate([
            'search' => ['sometimes', 'nullable', 'string'],
            'type' => ['sometimes', 'nullable', 'string'],
            'os' => ['sometimes', 'nullable', 'string'],
            'cpu' => ['sometimes', 'nullable', 'string'],
            'ram' => ['sometimes', 'nullable', 'string'],
            'hdd' => ['sometimes', 'nullable', 'string'],
            'shutdown' => ['sometimes', 'nullable', 'string'],
            'net_type' => ['sometimes', 'nullable', 'string'],
            'mark' => ['sometimes', 'nullable', 'string'],
            'person' => ['sometimes', 'nullable', 'string'],
            'unit' => ['sometimes', 'nullable', 'string'],
            'semat' => ['sometimes', 'nullable', 'string'],
            'sort_dir' => ['sometimes', 'nullable', 'string'],
        ]);

        $accessibleIds = $request->accessibleIds();

        // Issue #1015: no SELECT DISTINCT here. The join key `persons.n_code` is
        // UNIQUE, so each `hardwares` row matches at most one person and no
        // result row can repeat; a DISTINCT only added a sort over all 22
        // `hardwares` columns before `LIMIT` could apply. Note this is an INNER
        // join: a hardware row whose `n_code` matches no person is dropped
        // (pre-existing behaviour, not introduced here).
        $query = Hardware::join('persons', 'hardwares.n_code', '=', 'persons.n_code')
            ->whereIn('persons.u_id', $accessibleIds)
            ->select('hardwares.*');

        // Apply query scopes for filters
        $query->filterSearch($request->input('search'))
            ->filterType($request->input('type'))
            ->filterOs($request->input('os'))
            ->filterCpu($request->input('cpu'))
            ->filterRam($request->input('ram'))
            ->filterHdd($request->input('hdd'))
            ->filterShutdown($request->input('shutdown'))
            ->filterNetType($request->input('net_type'))
            ->filterMark($request->input('mark'))
            ->filterPerson($request->input('person'))
            ->filterUnit($request->input('unit'))
            ->filterSemat($request->input('semat'));

        $allowedSortColumns = ['id', 'n_code', 'pc_name', 'type', 'os', 'created_at', 'shutdown', 'mark', 'ip_valid', 'ip_local', 'mac', 'cpu', 'ram', 'hdd'];
        $sortBy = $request->get('sort_by', 'id');
        if (! in_array($sortBy, $allowedSortColumns)) {
            $sortBy = 'id';
        }

        $sortDir = strtolower($request->get('sort_dir', 'desc'));
        if (! in_array($sortDir, ['asc', 'desc'])) {
            $sortDir = 'desc';
        }

        $query->orderBy($sortBy, $sortDir);

        // Issue #894: see UnitController::index(). `min(...)` bounds only the upper
        // side; a negative `per_page` reaches `limit(-1)`, which the query builder
        // drops, so the SQL loses its LIMIT clause. 422 is the contract; the
        // `min()` stays as defence in depth.
        // #2293: `StrictInteger` rejects booleans/floats/decimal/exponent strings
        // and arrays, matching the T4 contract on every `per_page` endpoint.
        $request->validate(['per_page' => ['sometimes', new StrictInteger, new PerPage(100)]]);
        $perPage = min((int) $request->get('per_page', 10), 100);

        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->load(['person:id,n_code,f_name,l_name,u_id', 'person.unit:id,name']);
        $items = $paginator->getCollection()->map(fn ($hw) => $this->transformHardware($hw))->all();

        return [
            'data' => $items,
            'links' => [
                'first' => $paginator->url(1),
                'last' => $paginator->url($paginator->lastPage()),
                'prev' => $paginator->previousPageUrl(),
                'next' => $paginator->nextPageUrl(),
            ],
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'from' => $paginator->firstItem(),
                'last_page' => $paginator->lastPage(),
                'path' => $paginator->path(),
                'per_page' => $paginator->perPage(),
                'to' => $paginator->lastItem(),
                'total' => $paginator->total(),
            ],
        ];
    }

    public function store(UnitScopedRequest $request): JsonResponse
    {
        $validated = $request->validate($this->hardwareValidationRules(required: true));

        // #2274: lock the person row and re-check existence + scope inside the
        // transaction. The validation `exists` rule is only a snapshot.
        try {
            $hardware = app(HardwareWriteService::class)->create($validated, $request->accessibleIds());
        } catch (HardwareWriteException $e) {
            if ($e->reason === HardwareWriteException::PERSON_MISSING) {
                return response()->json(['message' => 'Person no longer exists.'], 422);
            }

            return response()->json(['message' => 'Person not accessible.'], 403);
        }

        $hardware->load(['person:id,n_code,f_name,l_name,u_id', 'person.unit:id,name']);

        return response()->json([
            'success' => true,
            'data' => $this->transformHardware($hardware),
        ], 201);
    }

    public function show(UnitScopedRequest $request, Hardware $hardware): JsonResponse
    {
        // Read path: out-of-scope is a 404 (API audit).
        $this->assertAccessible($request, $hardware, read: true);

        $hardware->load(['person:id,n_code,f_name,l_name,u_id', 'person.unit:id,name']);

        return response()->json([
            'success' => true,
            'data' => $this->transformHardware($hardware),
        ]);
    }

    public function update(UnitScopedRequest $request, Hardware $hardware): JsonResponse
    {
        $this->assertAccessible($request, $hardware);

        $validated = $request->validate($this->hardwareValidationRules(required: false, includeShutdown: true));

        // #2274: lock the hardware row and both person rows, then re-check
        // existence + scope inside the transaction. The checks above are only
        // snapshots; a concurrent delete/transfer must not leave an orphan.
        try {
            $hardware = app(HardwareWriteService::class)->update($hardware, $validated, $request->accessibleIds());
        } catch (HardwareWriteException $e) {
            if ($e->reason === HardwareWriteException::HARDWARE_MISSING) {
                return ApiError::notFound();
            }

            if ($e->forCurrentPerson) {
                return response()->json(['message' => 'Hardware record not accessible.'], 403);
            }

            if ($e->reason === HardwareWriteException::PERSON_MISSING) {
                return response()->json(['message' => 'Cannot assign hardware to a person that no longer exists.'], 422);
            }

            return response()->json(['message' => 'Cannot assign hardware to a person in an inaccessible unit.'], 403);
        }

        $hardware->load(['person:id,n_code,f_name,l_name,u_id', 'person.unit:id,name']);

        return response()->json([
            'success' => true,
            'data' => $this->transformHardware($hardware),
        ]);
    }

    public function destroy(UnitScopedRequest $request, Hardware $hardware): JsonResponse
    {
        $this->assertAccessible($request, $hardware);

        // #2419: lock the hardware row and its current owner, then re-check
        // scope inside the transaction. The check above is only a snapshot; a
        // concurrent transfer/re-point must not delete a record that has left
        // the caller's scope. The observer's `deleted` audit row now commits or
        // rolls back atomically with the delete.
        try {
            app(HardwareWriteService::class)->delete($hardware, $request->accessibleIds());
        } catch (HardwareWriteException $e) {
            if ($e->reason === HardwareWriteException::HARDWARE_MISSING) {
                return ApiError::notFound();
            }

            return response()->json(['message' => 'Hardware record not accessible.'], 403);
        }

        return response()->json(['success' => true, 'message' => 'حذف شد']);
    }

    /**
     * @response array{success: true, data: array{total: int, by_type: array<string, int>, shutdown: int}}
     */
    public function stats(UnitScopedRequest $request): JsonResponse
    {
        $accessibleIds = $request->accessibleIds();

        // Issue #217: cache stats to avoid 3 heavy queries per request.
        // Key is scoped by (version, accessible units): the version counter is
        // bumped on every hardware write (Hardware::flushStatsCache()), which
        // invalidates all previously cached scopes without flushing the whole
        // cache. Stale entries expire naturally via the 10-minute TTL.
        // Issue #1290: the version and the data key are built by the service,
        // never by hand — `CacheVersionKeyGuardTest` pins that.
        $data = app(CacheInvalidationServiceInterface::class)->remember('hardware_stats', ScopeCacheKey::hash($accessibleIds), function () use ($accessibleIds) {
            $baseQuery = Hardware::join('persons', 'hardwares.n_code', '=', 'persons.n_code')
                ->whereIn('persons.u_id', $accessibleIds)
                ->select('hardwares.*');

            return [
                'total' => $baseQuery->count(),
                'by_type' => (clone $baseQuery)->select('type', DB::raw('count(*) as count'))
                    ->groupBy('type')
                    ->pluck('count', 'type')
                    ->toArray(),
                'shutdown' => (clone $baseQuery)->where('shutdown', true)->count(),
            ];
        }, 10);

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function bulkMark(UnitScopedRequest $request): JsonResponse
    {
        // #1778: bound the array BEFORE the per-element rules exist. Laravel
        // expands `ids.*` into one rule set per element when the validator is
        // built (ValidationRuleParser::explode -> explodeWildcardRules), so a
        // lone `max` on `ids` still runs one `exists` query per submitted id
        // before rejecting the request. Two stages keep an oversized payload
        // O(1) in queries.
        $request->validate([
            'ids' => 'required|array|max:'.HardwareRules::MAX_BULK_IDS,
        ]);

        $validated = $request->validate([
            'ids' => 'required|array',
            // #2218: `StrictInteger` rejects JSON booleans (`true` used to
            // pass `integer` as id 1) while keeping the #2192 422 shape.
            'ids.*' => [new StrictInteger, 'exists:hardwares,id'],
            'mark' => 'required|boolean',
        ]);

        // #1670: `whereIn` collapses duplicates, so the count check must compare
        // against the distinct ids — a retried `ids: [5, 5]` is not "inaccessible".
        $ids = array_values(array_unique($validated['ids']));
        // `boolean` validation does not cast the payload; normalise once so the
        // comparison, the update and the audit `new` value are all real booleans.
        $targetMark = (bool) $validated['mark'];

        $accessibleIds = $request->accessibleIds();

        // Suppress individual audit entries during bulk operations
        request()->attributes->set('suppress_audit', true);
        try {
            // #2303 (F-09): the preload, the scope check and the audit diff
            // must be read under the same row lock as the update. Loading the
            // rows outside the transaction left a stale snapshot between
            // preload and write: a concurrent mark flip was overwritten with
            // no audit row for the real change (the filter below dropped it
            // as "unchanged"), and a person transferred out of scope in that
            // window was still modified.
            //
            // #1744: the mass update and its audit rows are one atomic unit — a
            // failed audit insert rolls the update back instead of leaving a
            // mutation with no trail. Order stays write → audit (#1362).
            $count = DB::transaction(function () use ($ids, $accessibleIds, $targetMark): ?int {
                // Single query: lock and load accessible hardwares. The join
                // also locks the `persons` rows, so a concurrent unit transfer
                // cannot move a target out of scope mid-transaction.
                $hardwares = Hardware::join('persons', 'hardwares.n_code', '=', 'persons.n_code')
                    ->whereIn('hardwares.id', $ids)
                    ->whereIn('persons.u_id', $accessibleIds)
                    ->select('hardwares.*')
                    // #2344 (F9): deterministic lock order — overlapping
                    // bulks must not acquire the same rows in planner order.
                    ->orderBy('hardwares.id')
                    ->lockForUpdate()
                    ->get();

                if ($hardwares->count() !== count($ids)) {
                    return null;
                }

                $accessibleHardwareIds = $hardwares->pluck('id')->toArray();

                // #1670: the writer inserts one row per model it is handed — an empty diff
                // still lands as `changes = null` — so unchanged rows must be filtered out
                // here, before the mass update (which does not touch these instances).
                $auditTargets = $hardwares
                    ->filter(fn (Hardware $hw): bool => $hw->mark !== $targetMark)
                    ->values();

                // Single update query on the verified IDs
                $count = Hardware::whereIn('id', $accessibleHardwareIds)
                    ->update(['mark' => $targetMark]);

                // Batch insert audit entries, one field-level diff per actually changed row
                if ($auditTargets->isNotEmpty()) {
                    app(HardwareBulkAuditWriter::class)->batchInsertAudits(
                        $auditTargets,
                        'bulk_mark',
                        null,
                        fn (Hardware $hw): array => [
                            ['field' => 'mark', 'old' => $hw->mark, 'new' => $targetMark],
                        ],
                    );
                }

                return $count;
            });
        } finally {
            request()->attributes->remove('suppress_audit');
        }

        if ($count === null) {
            return response()->json(['message' => 'Some hardware records are not accessible.'], 403);
        }

        // After the commit, synchronously — not inside the transaction and not
        // via `afterCommit()`: `flushStatsCache()` touches no database.
        app(CacheInvalidationServiceInterface::class)->batch(function () {
            Hardware::flushStatsCache(); // Issue #376: bulk update bypasses Eloquent events
        });

        return response()->json(['success' => true, 'message' => "$count device(s) updated", 'count' => $count]);
    }

    public function bulkDelete(UnitScopedRequest $request): JsonResponse
    {
        // #1778: see bulkMark() — size first, element rules second.
        $request->validate([
            'ids' => 'required|array|max:'.HardwareRules::MAX_BULK_IDS,
        ]);

        $validated = $request->validate([
            'ids' => 'required|array',
            // #2218: see bulkMark() — a boolean id is a 422, never row 1.
            'ids.*' => [new StrictInteger, 'exists:hardwares,id'],
        ]);

        // #1670: `whereIn` collapses duplicates, so the count check must compare
        // against the distinct ids — a retried `ids: [5, 5]` is not "inaccessible".
        $ids = array_values(array_unique($validated['ids']));

        $accessibleIds = $request->accessibleIds();

        // Suppress individual audit entries during bulk operations
        request()->attributes->set('suppress_audit', true);
        try {
            // #2303 (F-09): see bulkMark() — the preload, scope check and the
            // deletion snapshot are read under the row lock inside the
            // transaction, so a concurrent update cannot interleave between
            // the snapshot and the delete and leave a stale deletion audit.
            //
            // #1744: the mass delete and its audit rows are one atomic unit — a
            // failed audit insert rolls the delete back. Order stays delete →
            // audit (#1362).
            $count = DB::transaction(function () use ($ids, $accessibleIds): ?int {
                // Single query: lock and load accessible hardwares. The join
                // also locks the `persons` rows (scope cannot move mid-tx).
                $hardwares = Hardware::join('persons', 'hardwares.n_code', '=', 'persons.n_code')
                    ->whereIn('hardwares.id', $ids)
                    ->whereIn('persons.u_id', $accessibleIds)
                    ->select('hardwares.*')
                    // #2344 (F9): deterministic lock order (see bulkMark()).
                    ->orderBy('hardwares.id')
                    ->lockForUpdate()
                    ->get();

                if ($hardwares->count() !== count($ids)) {
                    return null;
                }

                $accessibleHardwareIds = $hardwares->pluck('id')->toArray();

                $count = Hardware::whereIn('id', $accessibleHardwareIds)->delete();

                // #1362: write the bulk_delete audit only AFTER the delete succeeds. The
                // batch delete bypasses Eloquent events, so this is the only place the trail
                // can be reconciled with the outcome; writing it first left phantom rows on a
                // failed delete. #927: `changes` is a field-level diff list [{field,old,new}].
                if ($count > 0) {
                    app(HardwareBulkAuditWriter::class)->batchInsertAudits(
                        $hardwares,
                        'bulk_delete',
                        null,
                        fn (Hardware $hw) => HardwareAuditChange::deletionSnapshot($hw),
                    );
                }

                return $count;
            });
        } finally {
            request()->attributes->remove('suppress_audit');
        }

        if ($count === null) {
            return response()->json(['message' => 'Some hardware records are not accessible.'], 403);
        }

        // After the commit, synchronously — see bulkMark() for why.
        app(CacheInvalidationServiceInterface::class)->batch(function () {
            Hardware::flushStatsCache(); // Issue #376: bulk delete bypasses Eloquent events
        });

        return response()->json(['success' => true, 'message' => "$count device(s) deleted", 'count' => $count]);
    }
}
