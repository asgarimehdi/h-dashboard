<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\HardwareWriteException;
use App\Exports\HardwareAuditsExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\UnitScopedRequest;
use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Observers\HardwareAuditObserver;
use App\Rules\PerPage;
use App\Rules\StrictInteger;
use App\Services\HardwareAuditScope;
use App\Services\HardwareRestoreResolver;
use App\Services\HardwareWriteService;
use App\Support\ApiError;
use App\Support\DatabaseSnapshot;
use App\Support\HardwareAuditChange;
use App\Support\JalaliDateFormatter;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class HardwareAuditController extends Controller
{
    /**
     * Display a paginated list of audits for a hardware item.
     */
    public function index(UnitScopedRequest $request, Hardware $hardware): JsonResponse
    {
        // Read path: out-of-scope is a 404 (API audit).
        $this->assertAccessible($request, $hardware, read: true);

        // Issue #1777: these filters used to reach the query builder raw, so
        // `user_id=abc` raised 22P02 and `date_from=garbage` raised 22007 (both
        // 500). The `date` rule alone is not enough either: it accepts
        // `26-07-15` while Postgres rejects that literal with 22008, so dates
        // are bound as normalized `Y-m-d H:i:s` strings (same shape as
        // TodoController::index()).
        $validated = $request->validate([
            'field' => ['sometimes', 'nullable', 'string'],
            'user_id' => ['sometimes', 'nullable', 'integer'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'action' => ['sometimes', 'nullable', 'string'],
            'source' => ['sometimes', 'nullable', 'string'],
        ]);

        $query = HardwareAudit::where('hardware_id', $hardware->id)
            ->with('user.person:id,n_code,f_name,l_name')
            ->latest('created_at');

        // Filters
        $this->applyFilters($request, $validated, $query);

        // Issue #894: see UnitController::index(). `min(...)` bounds only the upper
        // side; a negative `per_page` reaches `limit(-1)`, which the query builder
        // drops, so the SQL loses its LIMIT clause. 422 is the contract; the
        // `min()` stays as defence in depth. This endpoint's own cap is 50, so
        // the rule is parametrised to match it.
        // #2293: strict T4 contract — booleans/floats/decimal/exponent strings
        // and arrays are a 422, not a silent fallback or clamp.
        $request->validate(['per_page' => ['sometimes', new StrictInteger, new PerPage(50)]]);
        $perPage = min((int) $request->get('per_page', 20), 50);
        $audits = $query->paginate($perPage)
            // #2293: T4 links keep the caller's filters and window.
            ->withQueryString();

        return response()->json([
            'data' => $audits->getCollection()->map(fn ($audit) => $this->transformAudit($audit))->all(),
            'links' => [
                'first' => $audits->url(1),
                'last' => $audits->url($audits->lastPage()),
                'prev' => $audits->previousPageUrl(),
                'next' => $audits->nextPageUrl(),
            ],
            'meta' => [
                'current_page' => $audits->currentPage(),
                'last_page' => $audits->lastPage(),
                'per_page' => $audits->perPage(),
                'total' => $audits->total(),
            ],
        ]);
    }

    /**
     * Display a single audit record with full diff.
     */
    public function show(UnitScopedRequest $request, Hardware $hardware, HardwareAudit $audit): JsonResponse
    {
        // Read path: out-of-scope is a 404 (API audit).
        $this->assertAccessible($request, $hardware, read: true);

        if ($audit->hardware_id !== $hardware->id) {
            return ApiError::notFound();
        }

        $audit->load('user.person:id,n_code,f_name,l_name');

        return response()->json([
            'data' => $this->transformAudit($audit, true),
        ]);
    }

    /**
     * Rollback a specific field to its previous value.
     */
    public function rollback(UnitScopedRequest $request, Hardware $hardware, HardwareAudit $audit): JsonResponse
    {
        $this->assertAccessible($request, $hardware);

        if ($audit->hardware_id !== $hardware->id) {
            return ApiError::notFound();
        }

        $allowed = (new Hardware)->getFillable();
        $request->validate([
            'field' => ['required', 'string', Rule::in($allowed)],
        ]);

        $changes = $audit->changes;
        if (! $changes) {
            return response()->json(['message' => 'No changes to rollback.'], 422);
        }

        $fieldChange = null;
        foreach ($changes as $change) {
            if (($change['field'] ?? '') === $request->field) {
                $fieldChange = $change;
                break;
            }
        }

        if (! $fieldChange) {
            return response()->json(['message' => 'Field not found in audit record.'], 422);
        }

        // #1736: a `created` audit has no previous value — the observer stores
        // the '—' sentinel as `old` for every field. Parsing it back yields
        // null, which wipes a nullable column, 500s on a NOT NULL one, and
        // leaves a `rollback` row certifying the wipe. The #1669 currency guard
        // passes exactly when nothing has changed since creation. Guard on the
        // action, not the sentinel: an `updated` row legitimately stores '—'
        // for a null → value transition. Restoring a deleted record is
        // restoreRecord()'s job.
        if ($audit->action === 'created') {
            return response()->json([
                'message' => 'Cannot roll back a "created" audit: there is no previous value to restore.',
            ], 422);
        }

        $oldValue = $fieldChange['old'] ?? '—';
        $newValue = $fieldChange['new'] ?? '—';

        // Parse the old value back to its original type
        $restoredValue = $this->parseValueForRestore($oldValue, $request->field);
        if (! HardwareAuditChange::valueFitsField($request->field, $restoredValue)) {
            return response()->json([
                'message' => "The stored value for field '{$request->field}' cannot be restored.",
            ], 422);
        }
        $accessibleIds = $request->accessibleIds();

        // Verify target unit is accessible when restoring n_code
        if ($request->field === 'n_code' && $restoredValue !== null) {
            $person = Person::where('n_code', $restoredValue)->first();
            if (! $person) {
                return response()->json(['message' => 'Person not found.'], 422);
            }
            if (! in_array($person->u_id, $accessibleIds, true)) {
                return response()->json(['message' => 'Cannot restore hardware to a person in an inaccessible unit.'], 403);
            }
        }

        $rollbackChanges = [[
            'field' => $request->field,
            'old' => $newValue,
            'new' => $oldValue,
        ]];

        // #1669: refuse to overwrite a value that moved on after this audit row
        // was written. bulk_delete rows store a sentinel in `new`, not a value.
        $guardApplies = $audit->action !== 'bulk_delete';

        try {
            $outcome = DB::transaction(function () use ($hardware, $request, $restoredValue, $newValue, $rollbackChanges, $guardApplies, $accessibleIds): string {
                $locked = Hardware::query()->whereKey($hardware->getKey())->lockForUpdate()->first();

                if ($locked === null) {
                    return 'missing';
                }

                if ($guardApplies
                    && ! HardwareAuditChange::storedValueMatches(
                        $locked->getAttribute($request->field),
                        $newValue,
                        $request->field
                    )) {
                    return 'stale';
                }

                // #2419: lock the current owner (and, when restoring `n_code`,
                // the destination) under the hardware lock for every field, not
                // only `n_code`. The pre-check above and the snapshot at the
                // top of this action are only fast paths; a transfer or
                // re-point that commits in between must not let the rollback
                // land on a record outside the caller's scope.
                $currentNCode = (string) $locked->n_code;
                $nCodes = [$currentNCode];
                if ($request->field === 'n_code' && $restoredValue !== null) {
                    $nCodes[] = (string) $restoredValue;
                }

                app(HardwareWriteService::class)->lockAccessiblePersons($nCodes, $accessibleIds, $currentNCode);

                $locked->update([$request->field => $restoredValue]);

                // Log the rollback as a new audit entry (same transaction).
                app(HardwareAuditObserver::class)
                    ->recordRollbackAudit($locked, $rollbackChanges, $request->user()?->id);

                return 'ok';
            });
        } catch (HardwareWriteException $e) {
            if ($e->forCurrentPerson) {
                return response()->json(['message' => 'Hardware record not accessible.'], 403);
            }

            if ($e->reason === HardwareWriteException::PERSON_MISSING) {
                return response()->json(['message' => 'Person not found.'], 422);
            }

            return response()->json(['message' => 'Cannot restore hardware to a person in an inaccessible unit.'], 403);
        }

        if ($outcome !== 'ok') {
            return response()->json([
                'message' => $outcome === 'stale'
                    ? "Field '{$request->field}' has changed since this audit entry; rollback refused."
                    : 'Hardware record no longer exists.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "فیلد {$request->field} به مقدار قبلی بازگردانده شد.",
            'data' => [
                'field' => $request->field,
                'restored_value' => $oldValue,
            ],
        ]);
    }

    /**
     * Restore a fully-deleted hardware record from its 'created' audit entry.
     *
     * #2473: the client still sends the `created` audit id, but scope, field
     * values, rollback trail and the locked owner all come from the FINAL
     * state resolved by HardwareRestoreResolver (deletion snapshot, or legacy
     * audit-chain reconstruction), never from the creation snapshot.
     */
    public function restoreRecord(UnitScopedRequest $request, HardwareAudit $audit): JsonResponse
    {
        if ($audit->action !== 'created') {
            return response()->json(['message' => 'Only "created" audits can be used to restore a record.'], 422);
        }

        // Verify the hardware was actually deleted. Use a direct query so this
        // works whether or not the Hardware model uses SoftDeletes.
        $exists = DB::table('hardwares')->where('id', $audit->hardware_id)->exists();
        if ($exists) {
            return response()->json(['message' => 'This hardware record still exists — use rollback instead.'], 422);
        }

        // Verify the audit is not orphaned (linked hardware has never existed or no changes)
        if (! $audit->changes) {
            return response()->json(['message' => 'No change data in audit to restore from.'], 422);
        }

        $resolution = app(HardwareRestoreResolver::class)->resolve($audit);
        $user = $request->user();

        // Scope FIRST, deny by default: final owner n_code → person's CURRENT
        // unit. This keeps the out-of-scope answer 403 even for stale,
        // permanently deleted, or corrupt chains.
        $this->assertAccessibleFromAudit($request, $audit, $resolution);

        if ($resolution['status'] !== HardwareRestoreResolver::STATUS_OK) {
            return response()->json([
                'message' => $resolution['message'] ?? HardwareRestoreResolver::CORRUPT_MESSAGE,
            ], 422);
        }

        /** @var array<string, mixed> $restoreData */
        $restoreData = $resolution['fields'];

        if (empty($restoreData)) {
            return response()->json(['message' => 'No field data found to restore.'], 422);
        }

        if (! array_key_exists('pc_name', $restoreData) || $restoreData['pc_name'] === null || $restoreData['pc_name'] === '') {
            return response()->json([
                'message' => "The stored value for field 'pc_name' cannot be restored.",
            ], 422);
        }

        $restoreData['n_code'] = (string) $resolution['n_code'];
        $restoreData['id'] = $audit->hardware_id;

        // #888: `id` is not in Hardware::$fillable, so Hardware::create() dropped
        // it silently and the row landed under a fresh auto-increment id. That
        // made the `exists` guard above permanently blind — it checks the
        // original id, which never came back — so restoring the same audit twice
        // created a duplicate row and orphaned the audit trail. forceFill()
        // bypasses $fillable; this mirrors HardwareIndexHelpers::restoreRecord()
        // so the two paths cannot drift apart again.
        //
        // #1698: the write block is one transaction. Because the id is explicit,
        // the primary key itself serialises two concurrent restores — the loser
        // fails with a unique violation that we map to the existing 422 below.
        $rollbackChanges = array_map(
            fn (array $change) => [
                'field' => $change['field'],
                'old' => 'حذف شده',
                'new' => $change['new'],
            ],
            $resolution['changes']
        );

        try {
            $hardware = DB::transaction(function () use ($restoreData, $rollbackChanges, $user, $request): Hardware {
                // #2274: lock the referenced person before inserting so a
                // concurrent PersonService::delete() either commits first
                // (this fails) or sees the restored hardware and refuses.
                app(HardwareWriteService::class)->lockAccessiblePerson(
                    (string) $restoreData['n_code'],
                    $request->accessibleIds()
                );

                $hardware = new Hardware;
                $hardware->forceFill($restoreData)->save();

                // Advance the Postgres sequence past the restored id so the next
                // auto-increment does not collide (duplicate key on hardwares_pkey).
                // pg_get_serial_sequence resolves the sequence name regardless of
                // SERIAL vs IDENTITY column definition.
                // #1698: setval is non-transactional and deliberately stays inside
                // the transaction — a rollback only leaves a harmless id gap,
                // whereas running it after commit risks the sequence lagging the
                // restored row if the process dies in between.
                if (DB::connection()->getDriverName() === 'pgsql') {
                    $seq = DB::selectOne("SELECT pg_get_serial_sequence('hardwares','id') as seq");
                    if ($seq && $seq->seq) {
                        // #2344 (F8): only advance, never rewind. A concurrent
                        // create may have drawn a higher id from the sequence
                        // that is still uncommitted (invisible to MAX(id));
                        // setval(MAX) would then move the sequence backwards
                        // and the next create would re-issue that id.
                        DB::statement(
                            'SELECT setval(?, GREATEST((SELECT COALESCE(MAX(id), 1) FROM hardwares), COALESCE(pg_sequence_last_value(?::regclass), 1)))',
                            [$seq->seq, $seq->seq]
                        );
                    }
                }

                // Hardware::save() already fired HardwareAuditObserver::created()
                // inside this transaction, so only the explicit 'rollback' audit
                // is written here (calling created() again would duplicate it).
                app(HardwareAuditObserver::class)->recordRollbackAudit(
                    $hardware,
                    $rollbackChanges,
                    $user?->id
                );

                return $hardware;
            });
        } catch (UniqueConstraintViolationException) {
            // hardwares has exactly one unique constraint — the primary key — so
            // losing the race can only mean the row was already restored.
            // Caught OUTSIDE the transaction: catching inside would leave the
            // Postgres transaction aborted (25P02).
            return response()->json(['message' => 'This hardware record still exists — use rollback instead.'], 422);
        } catch (HardwareWriteException $e) {
            if ($e->reason === HardwareWriteException::PERSON_MISSING) {
                return response()->json(['message' => 'Person not found.'], 422);
            }

            return response()->json(['message' => 'Cannot restore hardware to a person in an inaccessible unit.'], 403);
        }

        return response()->json([
            'success' => true,
            'message' => 'سخت‌افزار با موفقیت بازگردانده شد.',
            'data' => ['hardware_id' => $hardware->id],
        ]);
    }

    /**
     * Export audit trail as CSV/Excel for compliance.
     */
    public function export(UnitScopedRequest $request, Hardware $hardware)
    {
        // Read path: out-of-scope is a 404 (API audit).
        $this->assertAccessible($request, $hardware, read: true);

        // Issue #1777: same raw filters as index() — validate before they
        // reach the typed columns, and bind dates as normalized literals.
        $validated = $request->validate([
            'field' => ['sometimes', 'nullable', 'string'],
            'user_id' => ['sometimes', 'nullable', 'integer'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'action' => ['sometimes', 'nullable', 'string'],
            'source' => ['sometimes', 'nullable', 'string'],
        ]);

        $query = HardwareAudit::where('hardware_id', $hardware->id)
            ->with('user.person:id,n_code,f_name,l_name')
            ->latest('created_at');

        // Same filters as index()
        $this->applyFilters($request, $validated, $query);

        // #1766: format used to reach Excel::download unvalidated, which let a
        // caller select any writer the library accepts (html/xls/ods download
        // unexpected content; pdf/slk/xml/unknown typed 500). Only the two
        // formats the UI offers are allowed, case-insensitively (the writer
        // detector lowercases the extension too), and an array input is a
        // validation failure rather than a TypeError.
        $format = $request->query('format', 'xlsx');

        if (! is_string($format) || ! in_array(strtolower($format), ['xlsx', 'csv'], true)) {
            return response()->json([
                'message' => 'The format field must be one of: xlsx, csv.',
                'errors' => ['format' => ['The format field must be one of: xlsx, csv.']],
            ], 422);
        }

        $format = strtolower($format);
        // #2282: `pc_name` is user-controlled and Symfony's Content-Disposition
        // builder rejects `/`, `\` and `%` (500). Sanitize it before it reaches
        // the filename; an all-unsafe name falls back to a stable identifier.
        $pcName = $this->safeFilenameSegment((string) $hardware->pc_name) ?: "hardware-{$hardware->id}";
        $filename = "hardware-{$pcName}-audits-".now()->format('Ymd-His');

        // #2345: the chunked OFFSET read needs one stable snapshot.
        return DatabaseSnapshot::read(fn () => Excel::download(
            new HardwareAuditsExport($query, csv: $format === 'csv'),
            "{$filename}.{$format}"
        ));
    }

    /**
     * Keep Unicode letters/digits/marks plus simple filename punctuation and
     * replace every other run with a single dash.
     */
    private function safeFilenameSegment(string $value): string
    {
        $sanitized = preg_replace('/[^\p{L}\p{M}\p{N}._ -]+/u', '-', $value) ?? '';

        return trim($sanitized, ".- \t\n\r\0\x0B");
    }

    /**
     * Apply the audit-trail filters shared by index() and export().
     *
     * Both endpoints used to carry their own copy of this block, which is how
     * #2054's bound could live twice. Keep them here together so a filter can
     * never mean two different things in the list and in the export.
     *
     * Issue #2054: `date_to` is day-granular. Its upper bound is the start of
     * the NEXT day (`<`) — the old `<=` against midnight of the `to` day kept
     * only rows stamped at exactly 00:00:00 and dropped the rest of the day.
     *
     * @param  array<string, mixed>  $validated
     * @param  Builder<HardwareAudit>  $query
     */
    private function applyFilters(UnitScopedRequest $request, array $validated, Builder $query): void
    {
        if ($request->filled('field')) {
            // #2458: `changes` is a list of {field, old, new} objects, so the
            // containment value must be a list too — an object never matches.
            $query->whereJsonContains('changes', [['field' => $validated['field']]]);
        }
        if ($request->filled('user_id')) {
            $query->where('user_id', $validated['user_id']);
        }
        if ($request->filled('date_from')) {
            $query->where('created_at', '>=', Carbon::parse((string) $validated['date_from'])->toDateTimeString());
        }
        if ($request->filled('date_to')) {
            $query->where(
                'created_at',
                '<',
                Carbon::parse((string) $validated['date_to'])->startOfDay()->addDay()->toDateTimeString()
            );
        }
        if ($request->filled('action')) {
            $query->where('action', $validated['action']);
        }
        if ($request->filled('source')) {
            $query->where('source', $validated['source']);
        }
    }

    /**
     * Transform audit to array.
     */
    protected function transformAudit(HardwareAudit $audit, bool $withFullDiff = false): array
    {
        $data = [
            'id' => $audit->id,
            'action' => $audit->action,
            'action_label' => $this->getActionLabel($audit->action),
            'source' => $audit->source,
            'source_label' => $this->getSourceLabel($audit->source),
            'changes' => $audit->changes,
            'created_at' => $audit->created_at?->toISOString(),
            'created_at_jalali' => JalaliDateFormatter::format($audit->created_at, 'Y/m/d H:i:s', null),
            'user' => $audit->user ? [
                'id' => $audit->user->id,
                'n_code' => $audit->user->n_code,
                'name' => $audit->user->name,
            ] : null,
        ];

        if ($withFullDiff && $audit->changes) {
            $data['diff_summary'] = $this->buildDiffSummary($audit->changes);
        }

        return $data;
    }

    /**
     * Get Persian label for action.
     */
    protected function getActionLabel(string $action): string
    {
        return match ($action) {
            'created' => 'ایجاد',
            'updated' => 'بروزرسانی',
            'deleted' => 'حذف',
            'bulk_mark' => 'علامت‌گذاری گروهی',
            'bulk_delete' => 'حذف گروهی',
            'force_deleted' => 'حذف اجباری',
            'rollback' => 'بازگردانی',
            default => $action,
        };
    }

    /**
     * Get Persian label for source.
     */
    protected function getSourceLabel(string $source): string
    {
        return match ($source) {
            'web' => 'وب',
            'api' => 'API (موبایل)',
            'import' => 'ایمپورت',
            'bulk' => 'عملیات گروهی',
            default => $source,
        };
    }

    /**
     * Build human-readable diff summary.
     */
    protected function buildDiffSummary(array $changes): array
    {
        $summary = [];
        foreach ($changes as $change) {
            $summary[] = 'فیلد <strong>'.e($change['field'])."</strong>: از <span class='text-error'>".e($change['old'])."</span> به <span class='text-success'>".e($change['new']).'</span> تغییر یافت.';
        }

        return $summary;
    }

    /**
     * Parse value for restore (reverse of formatValueForDisplay).
     *
     * Kept as the API's named entry point; the field-aware implementation is
     * shared with the Livewire mirror via HardwareAuditChange (#2380).
     */
    protected function parseValueForRestore(string|bool $displayValue, string $field): mixed
    {
        return HardwareAuditChange::parseStoredValue($displayValue, $field);
    }

    /**
     * Check if the hardware is within user's organizational scope.
     *
     * `$read` selects the API-audit status for an out-of-scope record: read
     * endpoints answer 404, write endpoints keep the historical 403.
     */
    private function assertAccessible(UnitScopedRequest $request, Hardware $hardware, bool $read = false): void
    {
        $user = $request->user();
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
     * Check organizational access from an audit record (hardware may be gone).
     *
     * Scope resolution itself lives in App\Services\HardwareAuditScope, the
     * single implementation shared with the Livewire hardware trail.
     * #2473: when the restore resolution is supplied, scope comes from the
     * FINAL owner n_code resolved from the deletion snapshot / legacy chain,
     * looked up against the person's CURRENT unit.
     *
     * @param  array{status: string, message: ?string, fields: array<string, mixed>, changes: list<array{field: string, old: string, new: string}>, n_code: ?string, latest_created_id: int}|null  $resolution
     */
    private function assertAccessibleFromAudit(UnitScopedRequest $request, HardwareAudit $audit, ?array $resolution = null): void
    {
        $scope = app(HardwareAuditScope::class);

        $unitId = $resolution === null
            ? $scope->unitIdForAudit($audit)
            : $scope->unitIdForFinalNCode($resolution['n_code']);

        // Deny by default when scope cannot be proven — prevents IDOR when
        // audit data is missing n_code (legacy/corrupted/manual inserts).
        if ($unitId === null || ! in_array($unitId, $request->accessibleIds(), true)) {
            abort(403, 'Hardware record not accessible.');
        }
    }
}
