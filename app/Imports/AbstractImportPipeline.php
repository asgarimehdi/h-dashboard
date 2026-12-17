<?php

namespace App\Imports;

use App\Exceptions\ImportStaleRecordException;
use App\Models\ImportRun;
use App\Services\AccessService;
use App\Services\CacheInvalidationServiceInterface;
use App\Support\ImportStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * #1813: the orchestration/bookkeeping half of the three sheet importers.
 *
 * HardwareImport, PersonImport and UnitsImport differ in what a row means and
 * how it is validated, but the preview → confirm → chunked-write pipeline is
 * identical. This class owns that pipeline (and the shared state it needs);
 * subclasses supply the entity-specific hooks only. Every hook is `protected`
 * on purpose: two tests reflect into the importers (`normalizeForComparison`,
 * `updateColumns`, `detectChanges`), and a `private` move would break them.
 *
 * @template TCreate of array{data: array<string, mixed>, row: int}
 */
abstract class AbstractImportPipeline
{
    /**
     * Writes are grouped per chunk. 500 keeps each statement well inside
     * PostgreSQL's 65535 bind-parameter ceiling.
     *
     * The chunks are NOT independent commits. maatwebsite/excel wraps the
     * entire sheet in one DB transaction (`config/excel.php`
     * `transactions.handler = 'db'`), so a failure in any chunk rolls back
     * every chunk written before it. Do not add a `DB::transaction` per chunk:
     * inside that outer transaction it would only create a nested savepoint
     * and could never make the import more atomic. Pinned by
     * `HardwareBulkAuditAtomicityTest::test_whole_sheet_rolls_back_when_a_later_row_fails`.
     */
    protected const CHUNK_SIZE = 500;

    protected array $accessibleUnitIds = [];

    protected array $existingRecords = [];

    protected array $selectedActions = [];

    /**
     * #2108: the queued-run identity. Only the jobs set it, so the synchronous
     * preview never writes a run row.
     */
    protected ?string $runToken = null;

    protected ?int $runUserId = null;

    protected ?string $runEntity = null;

    protected ?string $runPath = null;

    /**
     * #1209: sheet rows the preview rejected, keyed by spreadsheet row number
     * with the preview's own error message. The confirm pass uses this to
     * carry every rejected row — with the same message — into the published
     * result instead of dropping it.
     *
     * @var array<int, string>
     */
    protected array $previewErrorMessages = [];

    /**
     * Queued creates. `row` is the sheet row number, so a write that loses a
     * race at flush time can be reported per row (#2024). Each importer adds
     * the metadata it needs: Hardware `changes` for its audit trail, Units
     * `path`/`parent_path`/`depth` to resolve parent ids before the insert.
     *
     * @var list<TCreate>
     */
    protected array $pendingCreates = [];

    /** @var list<array<string, mixed>> */
    protected array $pendingUpdates = [];

    protected array $importResults = [
        'created' => 0,
        'updated' => 0,
        'skipped' => 0,
        'errors' => [],
        'changes' => [],
        'preview' => [],
    ];

    /**
     * #2311: the optimistic-lock snapshot supplied by the confirm job
     * (`rows` = row number => record id, `records` = id => normalised field
     * values captured at preview time). Null disables the check for callers
     * that never went through the wizard (including legacy job payloads).
     *
     * @var array<string, mixed>|null
     */
    protected ?array $optimisticSnapshots = null;

    /**
     * #2311: the snapshot captured by the preview pass, handed to the wizard
     * and stored with the preview token.
     *
     * @var array{rows: array<int, int>, records: array<int, array<string, ?string>>}
     */
    protected array $capturedSnapshots = ['rows' => [], 'records' => []];

    public function __construct()
    {
        $this->accessibleUnitIds = app(AccessService::class)->accessibleUnitIds();
    }

    public function setAccessibleUnitIds(array $ids): void
    {
        $this->accessibleUnitIds = $ids;
    }

    public function setSelectedActions(array $actions): void
    {
        $this->selectedActions = $actions;
    }

    /**
     * #2108: identify the queued run so the pipeline can write its durable
     * `import_runs` row inside the sheet transaction. The preview path never
     * calls this.
     *
     * #2311: the confirm job also passes the preview-time snapshot here, so
     * the importer's public method surface stays unchanged.
     *
     * @param  array<string, mixed>|null  $optimisticSnapshots
     */
    public function setRunContext(?string $token, ?int $userId, string $entity, string $path, ?array $optimisticSnapshots = null): void
    {
        $this->runToken = $token;
        $this->runUserId = $userId;
        $this->runEntity = $entity;
        $this->runPath = $path;
        $this->optimisticSnapshots = $optimisticSnapshots;
    }

    /**
     * Map once, then run the preview pass and (when the operator supplied
     * actions) the confirm pass over the same mapped rows. #1167: every cache
     * bump is collected into one flush per namespace by the surrounding batch.
     *
     * @param  Collection<array-key, mixed>  $rows
     */
    public function collection(Collection $rows): void
    {
        $dataByRow = [];

        foreach ($rows as $index => $row) {
            $dataByRow[$index + 2] = $this->mapRowToData($row->toArray());
        }

        app(CacheInvalidationServiceInterface::class)->batch(function () use ($dataByRow) {
            $this->loadExistingRecords($dataByRow);

            // #2311: a confirm may only apply when every record the preview
            // diff was computed against is still identical. Matching keys are
            // serialized first, then the matching state is re-read under that
            // lock, and only then are the matched rows locked FOR UPDATE and
            // compared with the preview snapshot.
            if ($this->optimisticSnapshots !== null && $this->selectedActions !== []) {
                $this->verifyOptimisticSnapshots($dataByRow);
            }

            // First pass: build preview data
            foreach ($dataByRow as $rowNumber => $mapped) {
                $this->buildPreview($mapped['data'], $rowNumber, $mapped['invalid']);
            }

            // Second pass: apply selected actions if provided
            if (! empty($this->selectedActions)) {
                // Reset counters since they were incremented during preview pass.
                // #1209: `errors` is reset too — the confirm pass re-derives
                // every preview-rejected row below (with the preview's own
                // message), instead of letting the buckets double up.
                $this->importResults['created'] = 0;
                $this->importResults['updated'] = 0;
                $this->importResults['skipped'] = 0;
                $this->importResults['changes'] = [];
                $this->importResults['errors'] = [];

                foreach ($dataByRow as $rowNumber => $mapped) {
                    $this->applySelectedAction($mapped['data'], $rowNumber);
                }

                $this->flushPendingWrites();
            }
        });

        // #2108: still inside the sheet transaction (maatwebsite/excel wraps
        // `collection()`), so the run row commits or rolls back with the rows.
        $this->recordImportRun();
    }

    /**
     * #2311: remember a record the preview matched, together with the exact
     * values the preview diff was computed against.
     */
    protected function captureOptimisticSnapshot(int $rowNumber, Model $record): void
    {
        $id = (int) $record->getKey();
        $fields = [];

        foreach ($this->updateColumns() as $field) {
            $fields[$field] = $this->normalizeForComparison($record->getAttribute($field));
        }

        $this->capturedSnapshots['rows'][$rowNumber] = $id;
        $this->capturedSnapshots['records'][$id] = $fields;
    }

    /**
     * #2311: verify the preview snapshot under row locks before the confirm
     * pass is allowed to queue any write. Any drift — a changed field, a
     * deleted row, or a row that now matches but did not at preview time —
     * rejects the entire sheet.
     *
     * A `FOR UPDATE` on the ids the preview matched is not enough on its own:
     * PostgreSQL row locks attach to rows that already exist, so a concurrent
     * INSERT of a NEW matching row (hardware `pc_name`/`mac`, unit
     * `full_path`) takes no conflicting lock and can slip in after
     * `loadExistingRecords()`. The confirm therefore serializes the matching
     * keys first ({@see lockMatchingTables()}), re-reads the matching state
     * fresh, and only then compares identities.
     *
     * @param  array<int, array{data: array<string, mixed>, invalid: array<string, string>}>  $dataByRow
     */
    protected function verifyOptimisticSnapshots(array $dataByRow): void
    {
        $snapshot = $this->optimisticSnapshots;

        if ($snapshot === null) {
            return;
        }

        $snapshotRows = is_array($snapshot['rows'] ?? null) ? $snapshot['rows'] : [];
        $snapshotRecords = is_array($snapshot['records'] ?? null) ? $snapshot['records'] : [];

        // Only rows the confirm will actually write have matching keys to
        // serialize; a fully skipped sheet needs no lock and no re-read.
        /** @var array<int, array{data: array<string, mixed>, invalid: array<string, string>}> $candidates */
        $candidates = [];

        foreach ($dataByRow as $rowNumber => $mapped) {
            $action = $this->selectedActions['row_'.$rowNumber] ?? null;

            if (! is_string($action) || $action === 'skip') {
                continue;
            }

            if (isset($this->previewErrorMessages[$rowNumber])) {
                continue;
            }

            $candidates[(int) $rowNumber] = $mapped;
        }

        if ($candidates === []) {
            return;
        }

        // Both halves are required: the lock stops a new matching row from
        // landing between the read and the flush, the fresh re-read stops a
        // row that landed before the lock from hiding behind the preview-time
        // index.
        //
        // #2331: the row locks the flush will need are taken BEFORE the
        // matching-table lock, so the importer takes locks in the same order
        // as single-row writers (row lock -> DML/table lock) and cannot
        // deadlock against one holding a row lock while waiting for
        // ROW EXCLUSIVE.
        $this->lockFlushRowsBeforeMatchingTables($candidates);
        $this->lockMatchingTables();
        $this->refreshExistingRecords($dataByRow);

        /** @var list<array{row: int, previewId: int|null, currentId: int|null}> $targets */
        $targets = [];
        $ids = [];

        foreach ($candidates as $rowNumber => $mapped) {
            $previewIdRaw = $snapshotRows[$rowNumber] ?? $snapshotRows[(string) $rowNumber] ?? null;
            $previewId = $previewIdRaw === null ? null : (int) $previewIdRaw;

            $existing = $this->findExistingRecord($mapped['data']);
            $currentId = null;

            if ($existing !== null && ($existing['conflict'] ?? null) === null) {
                $currentId = (int) $existing['record']->getKey();
            }

            if ($previewId !== null) {
                $ids[$previewId] = true;
            }

            if ($currentId !== null) {
                $ids[$currentId] = true;
            }

            $targets[] = [
                'row' => (int) $rowNumber,
                'previewId' => $previewId,
                'currentId' => $currentId,
            ];
        }

        $ids = array_map('intval', array_keys($ids));
        sort($ids);

        /** @var array<int, Model> $locked */
        $locked = [];

        if ($ids !== []) {
            /** @var class-string<Model> $modelClass */
            $modelClass = $this->snapshotModelClass();
            $fields = array_values(array_unique(array_merge(['id'], $this->updateColumns())));
            $models = $modelClass::query()
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get($fields);

            foreach ($models as $model) {
                $locked[(int) $model->getKey()] = $model;
            }
        }

        foreach ($targets as $target) {
            $rowNumber = $target['row'];
            $previewId = $target['previewId'];
            $currentId = $target['currentId'];

            if ($previewId !== $currentId) {
                throw new ImportStaleRecordException($this->staleRecordMessage($rowNumber));
            }

            if ($previewId === null) {
                continue;
            }

            if (! isset($locked[$previewId])) {
                throw new ImportStaleRecordException($this->staleRecordMessage($rowNumber));
            }

            $expected = $snapshotRecords[$previewId] ?? $snapshotRecords[(string) $previewId] ?? null;

            if (! is_array($expected)) {
                throw new ImportStaleRecordException($this->staleRecordMessage($rowNumber));
            }

            $record = $locked[$previewId];

            foreach ($expected as $field => $value) {
                if (! is_string($field)) {
                    continue;
                }

                if ($this->normalizeForComparison($record->getAttribute($field)) !== $value) {
                    throw new ImportStaleRecordException($this->staleRecordMessage($rowNumber));
                }
            }
        }
    }

    private function staleRecordMessage(int $rowNumber): string
    {
        return "رکورد سطر {$rowNumber} از زمان پیش‌نمایش تغییر کرده است؛ هیچ ردیفی اعمال نشد. لطفاً پیش‌نمایش را دوباره بگیرید.";
    }

    /**
     * #2331: acquire the row locks the confirm's flush will need BEFORE
     * {@see lockMatchingTables()}.
     *
     * Single-row writers lock the row first (a person for hardware creates,
     * the hardware row then persons for hardware updates, the unit row for a
     * unit delete) and only then run DML against `hardwares`/`units`, which
     * needs a `ROW EXCLUSIVE` table lock. If the confirm took its
     * `SHARE ROW EXCLUSIVE` table lock first and only later waited for one of
     * those rows, the two sessions would deadlock (40P01) and the whole sheet
     * or the single write would abort. Taking the same row locks first keeps
     * the global order row lock -> table lock/DML on both sides.
     *
     * Default no-op: subclasses whose confirm takes no matching-table lock,
     * or whose lock order already matches single-row writers, keep their
     * existing path.
     *
     * @param  array<int, array{data: array<string, mixed>, invalid: array<string, string>}>  $candidates
     */
    protected function lockFlushRowsBeforeMatchingTables(array $candidates): void {}

    /**
     * #2311: serialize the matching keys of this confirm.
     *
     * `SELECT ... FOR UPDATE` cannot lock a row that does not exist yet and
     * PostgreSQL has no predicate/gap lock, so an INSERT of a new matching row
     * after `loadExistingRecords()` was invisible to the snapshot check. For
     * every table whose match key has no unique index the confirm takes a
     * transaction-scoped `SHARE ROW EXCLUSIVE` lock: INSERT/UPDATE/DELETE all
     * take `ROW EXCLUSIVE`, which conflicts with it, so no writer — importer,
     * form, API, `HardwareWriteService`, audit rollback/restore, or unit
     * management — can create or change a matching row between the fresh
     * lookup and the flush. Writers do not need to opt in to a lock protocol
     * for that to hold; every DML statement on the table conflicts with this
     * table lock.
     *
     * This is deliberately stronger than an advisory lock on the normalized
     * keys: advisory locks only serialize writers that take the same lock, and
     * every other hardware/unit writer would have to be taught the protocol.
     * It also preserves the documented model instead of adding a constraint —
     * `hardwares.pc_name`/`mac` are intentionally not unique and a unit's
     * identity is a derived `full_path`, not a column.
     *
     * `LOCK TABLE` requires a transaction block; the confirm always runs
     * inside the sheet transaction maatwebsite/excel opens
     * (`config/excel.php` → `transactions.handler = 'db'`), which is also what
     * makes the sheet atomic.
     */
    protected function lockMatchingTables(): void
    {
        foreach ($this->matchLockTables() as $table) {
            DB::statement("LOCK TABLE {$table} IN SHARE ROW EXCLUSIVE MODE");
        }
    }

    /**
     * #2311: re-read the matching state after the serialization lock, so the
     * snapshot comparison runs against current rows and never the preview-time
     * index (`loadExistingRecords()` may have been executed before the lock).
     *
     * @param  array<int, array{data: array<string, mixed>, invalid: array<string, string>}>  $dataByRow
     */
    protected function refreshExistingRecords(array $dataByRow): void
    {
        $this->existingRecords = [];
        $this->resetEntityRecordIndexes();
        $this->loadExistingRecords($dataByRow);
    }

    /**
     * #2311: drop the subclass-side indexes `loadExistingRecords()` fills next
     * to `$existingRecords`, so the re-read cannot answer from an entry whose
     * row was deleted between the two loads.
     */
    protected function resetEntityRecordIndexes(): void {}

    /**
     * #2108: persist the result of a queued run atomically with the sheet.
     *
     * The row is the durable answer to "did this run commit?" — `failed()`
     * reads it when the worker dies between the commit and the volatile
     * `ImportStatus::publish()`. The preview never sets a run context, so it
     * never writes here.
     */
    protected function recordImportRun(): void
    {
        if ($this->runToken === null || $this->runEntity === null || $this->runPath === null) {
            return;
        }

        $errors = $this->importResults['errors'] ?? [];

        ImportRun::create([
            'token' => $this->runToken,
            'user_id' => $this->runUserId,
            'entity' => $this->runEntity,
            'path' => $this->runPath,
            'created' => (int) ($this->importResults['created'] ?? 0),
            'updated' => (int) ($this->importResults['updated'] ?? 0),
            'skipped' => (int) ($this->importResults['skipped'] ?? 0),
            'errors' => is_array($errors) ? count($errors) : 0,
            'error_messages' => is_array($errors) ? ImportStatus::errorMessages($errors, PHP_INT_MAX) : [],
            'committed_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function applySelectedAction(array $data, int $rowNumber): void
    {
        // #1209: a row the preview rejected is never written, and the
        // operator's action map cannot resurrect it. Count it as skipped and
        // carry the preview's own error message into the confirm result, so
        // the published error list matches what the operator approved.
        $previewMessage = $this->previewErrorMessages[$rowNumber] ?? null;
        if (is_string($previewMessage)) {
            $this->importResults['skipped']++;
            $this->importResults['errors'][] = [
                'row' => $rowNumber,
                'error' => $previewMessage,
                'data' => $data,
            ];

            return;
        }

        // Check if this row has a selected action. #1209: a row the operator
        // skipped — or that never received an action — must still be counted,
        // not dropped silently.
        $actionKey = "row_{$rowNumber}";
        if (! isset($this->selectedActions[$actionKey]) || $this->selectedActions[$actionKey] === 'skip') {
            $this->importResults['skipped']++;

            return;
        }

        $this->processRow($data, $rowNumber, $this->selectedActions[$actionKey], true);
    }

    /**
     * #1209: record one sheet row the preview rejected.
     *
     * The row is written twice on purpose: the `preview` entry drives the
     * operator-facing preview table, the `errors` entry publishes the same
     * rejection in the result (both passes read the same counter buckets),
     * and the message is remembered so the confirm pass can re-publish it
     * verbatim.
     *
     * @param  array<string, mixed>  $data
     */
    protected function recordRejectedRow(int $rowNumber, string $message, array $data): void
    {
        $this->importResults['preview'][] = [
            'row' => $rowNumber,
            'status' => 'error',
            'message' => $message,
            'data' => $data,
        ];
        $this->importResults['errors'][] = [
            'row' => $rowNumber,
            'error' => $message,
            'data' => $data,
        ];
        $this->previewErrorMessages[$rowNumber] = $message;
    }

    /**
     * #1866: format the first row-validation failure for the preview.
     *
     * The rules are the shared `PersonRules`/`HardwareRules` cap sets; the
     * messages come from `lang/fa/validation.php` (the app locale is `fa`), so the
     * operator sees the same limits the API enforces. Several failures on one row
     * are joined like the #1697 lookup message: one preview entry per sheet row.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     */
    protected function validationMessage(array $data, array $rules): ?string
    {
        $validator = Validator::make($data, $rules);

        if ($validator->fails()) {
            return implode('؛ ', $validator->errors()->all());
        }

        return null;
    }

    protected function clean($value): ?string
    {
        if ($value === null || $value === '' || $value === '\\N' || trim((string) $value) === '') {
            return null;
        }

        return trim((string) $value);
    }

    /**
     * Compare the columns the upsert actually writes (#1758), after applying
     * the same folding the model's `saving` hook would.
     *
     * @param  array<string, mixed>  $newData
     * @return array<string, mixed>
     */
    protected function detectChanges(Model $existing, array $newData): array
    {
        $newData = $this->normalizeWriteData($newData);

        $changes = [];

        foreach ($this->compareFields() as $field) {
            $oldValue = $existing->$field;
            $newValue = $newData[$field] ?? null;

            // Normalize for comparison
            $oldNormalized = $this->normalizeForComparison($oldValue);
            $newNormalized = $this->normalizeForComparison($newValue);

            if ($oldNormalized !== $newNormalized) {
                $changes[$field] = [
                    'old' => $oldValue,
                    'new' => $newValue,
                ];
            }
        }

        return $changes;
    }

    /**
     * Apply the model's `saving` normalization to every written value.
     *
     * A bulk INSERT/UPDATE never dispatches `saving`, so skipping this would
     * persist Arabic Yeh/Kaf and Persian digits exactly as typed — a regression
     * against every other write path in the app (#1167).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeWriteData(array $data): array
    {
        foreach ($this->normalizedFields() as $field) {
            if (isset($data[$field]) && is_string($data[$field]) && $data[$field] !== '') {
                $data[$field] = $this->normalizeSearchValue($data[$field]);
            }
        }

        return $data;
    }

    /**
     * Hook for subclasses that must acquire row locks (or re-validate against
     * locked rows) after dedupe and before the first chunk write.
     *
     * Runs inside the sheet-wide transaction opened by maatwebsite/excel.
     */
    protected function beforeFlushWrites(): void {}

    /**
     * Dedupe the queued creates, write both queues in chunks, then let the
     * entity bump its cache namespaces.
     *
     * Runs inside the sheet-wide transaction opened by maatwebsite/excel
     * (`config/excel.php` → `transactions.handler = 'db'`): a failure in any
     * chunk, or in {@see afterFlush()}, rolls back the whole sheet — including
     * the chunks already written. There is deliberately no per-chunk commit
     * boundary and therefore no "partial import" state to report.
     *
     * The `$hadQueued` / `$hasAfterDedupe` pair exists because the two
     * importers deliberately disagree: Person bumps when anything was queued
     * (before dedupe), Hardware only when a write survived dedupe. Subclasses
     * choose via `shouldBumpCaches()`; do not unify it.
     */
    protected function flushPendingWrites(): void
    {
        $hadQueued = ! empty($this->pendingCreates) || ! empty($this->pendingUpdates);

        $this->dedupePendingCreates();
        $hasAfterDedupe = ! empty($this->pendingCreates) || ! empty($this->pendingUpdates);

        $this->beforeFlushWrites();

        foreach (array_chunk($this->pendingCreates, static::CHUNK_SIZE) as $chunk) {
            $this->insertCreateChunk($chunk);
        }

        // #1194: two sheet rows can resolve to the same existing id. PostgreSQL
        // rejects an upsert whose VALUES list contains the same conflict target
        // twice, so collapse duplicate ids here — last write wins, matching
        // row-by-row semantics.
        $dedupedUpdates = [];
        foreach ($this->pendingUpdates as $item) {
            $dedupedUpdates[$item['id']] = $item;
        }
        $this->pendingUpdates = array_values($dedupedUpdates);

        foreach (array_chunk($this->pendingUpdates, static::CHUNK_SIZE) as $chunk) {
            $this->updateChunk($chunk);
        }

        $this->pendingCreates = [];
        $this->pendingUpdates = [];

        if ($this->shouldBumpCaches($hadQueued, $hasAfterDedupe)) {
            $this->afterFlush();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getImportResults(bool $includeOptimisticSnapshots = false): array
    {
        if (! $includeOptimisticSnapshots) {
            return $this->importResults;
        }

        return $this->importResults + [
            'optimistic_snapshots' => $this->capturedSnapshots,
        ];
    }

    /**
     * @return array<string, string|bool>
     */
    public function getCsvSettings(): array
    {
        return [
            'delimiter' => "\t",
            'enclosure' => '"',
            'escape_character' => '\\',
            'contiguous' => false,
            'input_encoding' => 'UTF-8',
        ];
    }

    /**
     * Map one sheet row to the data array plus any per-row invalidity the
     * preview needs (Person: bad lookup ids; Hardware: an unparseable date).
     *
     * @param  array<string, mixed>  $row
     * @return array{data: array<string, mixed>, invalid: array<string, string>}
     */
    abstract protected function mapRowToData(array $row): array;

    /**
     * @param  array<int, array{data: array<string, mixed>, invalid: array<string, string>}>  $dataByRow
     */
    abstract protected function loadExistingRecords(array $dataByRow): void;

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $invalid
     */
    abstract protected function buildPreview(array $data, int $rowNumber, array $invalid = []): void;

    /**
     * @param  array<string, mixed>  $data
     */
    abstract protected function processRow(array $data, int $rowNumber, string $action = 'auto', bool $isConfirmation = false): void;

    /**
     * @param  array<string, mixed>  $data
     * @return array{record: Model, key: string|null, conflict?: Model|null}|null
     */
    abstract protected function findExistingRecord(array $data): ?array;

    /**
     * #2311: the model class whose rows are locked and compared against the
     * preview snapshot.
     *
     * @return class-string<Model>
     */
    abstract protected function snapshotModelClass(): string;

    /**
     * #2311: tables whose matching keys have no unique index, and therefore
     * need a table-level serialization lock for the confirm (see
     * {@see lockMatchingTables()}). A match key backed by a unique index
     * (`persons.n_code`) is protected by that index plus the conflict-safe
     * insert path instead, so it returns no table here.
     *
     * @return list<string>
     */
    abstract protected function matchLockTables(): array;

    /**
     * @return list<string>
     */
    abstract protected function compareFields(): array;

    /**
     * @return list<string>
     */
    abstract protected function normalizedFields(): array;

    abstract protected function normalizeSearchValue(string $value): string;

    /**
     * @param  mixed  $value
     */
    abstract protected function normalizeForComparison($value): ?string;

    /**
     * @return list<string>
     */
    abstract protected function updateColumns(): array;

    abstract protected function dedupePendingCreates(): void;

    /**
     * @param  list<array<string, mixed>>  $chunk
     */
    abstract protected function insertCreateChunk(array $chunk): void;

    /**
     * @param  list<array<string, mixed>>  $chunk
     */
    abstract protected function updateChunk(array $chunk): void;

    abstract protected function shouldBumpCaches(bool $hadQueued, bool $hasAfterDedupe): bool;

    abstract protected function afterFlush(): void;
}
