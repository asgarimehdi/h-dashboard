<?php

namespace App\Imports;

use App\Models\Region;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\UnitTypeRelationship;
use App\Services\CacheInvalidationServiceInterface;
use App\Services\UnitReparentService;
use App\Support\BooleanTokenParser;
use App\Support\ExcelCell;
use App\Support\RegionScope;
use App\Support\RootUnitPrivilege;
use App\Support\UnitAncestry;
use App\Traits\PersianNormalizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithCustomCsvSettings;

/**
 * Issue #2055 — the units half of the sheet-import family, built on the
 * shared {@see AbstractImportPipeline} exactly like HardwareImport and
 * PersonImport.
 *
 * ## Sheet contract
 *
 * Canonical headers are the export's own (`app/Exports/UnitsExport.php`):
 * `id`, `name`, `unit_type`, `province`, `county`, `parent_name`, `full_path`,
 * `depth`, `status`, `is_active`, `can_receive_tickets`, `description`, `lat`,
 * `lng`. The Persian export labels («شناسه»، «نام واحد»، …) are accepted as
 * aliases, so an exported file imports back without hand-editing; an unknown
 * header rejects every row instead of being silently dropped (the issue's
 * maintenance note).
 *
 * Owner decisions recorded on #2055:
 * - identity is `full_path` (names are not unique, `full_path` is the tree);
 * - `province` and `county` are separate columns (a county alone must be
 *   unambiguous, otherwise the row is rejected);
 * - the export's `id` is a system id and is ignored, never trusted;
 * - an existing path is an upsert (fields, type, region, parent, status),
 *   not a skip;
 * - the gate is ministry/admin (`import-units` in AppServiceProvider);
 * - `is_active`, `can_receive_tickets`, `description`, `lat`/`lng` are part of
 *   the contract even though the export does not emit them.
 *
 * ## Parent resolution and cycles
 *
 * `parent_id` is derived from the path prefix, never from a claimed `id`, and
 * a parent's path is always a strict prefix of its child's. A `parent_id`
 * cycle is therefore structurally impossible: no row can make an existing
 * unit its own ancestor. The importer still refuses paths whose declared
 * `depth`/`parent_name` disagree with `full_path`, and it rejects a row whose
 * parent path exists neither in the database nor earlier/later in the sheet.
 *
 * New units in the same sheet get reserved ids (`nextval('units_id_seq')`, the
 * HardwareImport pattern) before the bulk INSERT, so a child can point at a
 * parent that is only queued, and inserts are ordered parents-first.
 *
 * Writes bypass Eloquent events, so {@see afterFlush()} bumps the five unit
 * cache namespaces itself. Atomicity comes from `excel.transactions.handler =
 * 'db'` (the whole sheet is one transaction, #2045's settled behaviour).
 *
 * @extends AbstractImportPipeline<array{data: array<string, mixed>, row: int, path: string, depth: int, parent_path: string|null}>
 */
class UnitsImport extends AbstractImportPipeline implements ToCollection, WithCustomCsvSettings
{
    use PersianNormalizer;

    /**
     * Queued creates, extended with the tree coordinates the parent-id
     * reservation needs before the bulk insert.
     *
     * @var list<array{data: array<string, mixed>, row: int, path: string, parent_path: string|null, depth: int}>
     */
    protected array $pendingCreates = [];

    /** Columns the importer actually writes (id/timestamps excluded). */
    private const WRITE_FIELDS = [
        'name',
        'unit_type_id',
        'region_id',
        'parent_id',
        'description',
        'lat',
        'lng',
        'is_active',
        'can_receive_tickets',
    ];

    /**
     * Canonical header key => accepted labels (export labels first, then the
     * English form used by a hand-made import sheet).
     *
     * @var array<string, list<string>>
     */
    private const HEADER_ALIASES = [
        'id' => ['شناسه', 'id'],
        'name' => ['نام واحد', 'نام', 'name'],
        'unit_type' => ['نوع واحد', 'نوع', 'unit_type'],
        'province' => ['استان', 'province'],
        'county' => ['شهرستان', 'منطقه', 'county', 'region'],
        'parent_name' => ['والد مستقیم', 'والد', 'parent_name'],
        'full_path' => ['مسیر کامل', 'full_path'],
        'depth' => ['سطح', 'depth'],
        'status' => ['وضعیت', 'status'],
        'is_active' => ['فعال', 'is_active'],
        'can_receive_tickets' => ['پذیرش تیکت', 'can_receive_tickets'],
        'description' => ['توضیحات', 'description'],
        'lat' => ['عرض جغرافیایی', 'lat'],
        'lng' => ['طول جغرافیایی', 'lng'],
    ];

    private const PATH_SEPARATOR = ' > ';

    /** Maximum accepted `description`, mirroring units.index::saveUnit() (#1658). */
    private const DESCRIPTION_MAX = 20000;

    /**
     * Issue #1864: creating a root unit is a top-level action. The preview
     * request has an auth user; the queued job does not, so it injects the
     * actor's decision explicitly.
     */
    private bool $canCreateRoot;

    /**
     * #2133: the region set derived from this import's effective unit scope.
     * Memoized so a 5,000-row sheet adds one query, not one per row. Derived
     * from `$accessibleUnitIds` (already re-validated by the queued job), never
     * from the session-bound `RegionScope::for()`.
     */
    private ?RegionScope $regionScope = null;

    private ?BooleanTokenParser $booleanParser = null;

    /** @var list<string> headers the importer does not know (rejects every row) */
    private array $unknownHeaders = [];

    /**
     * Every unit's id => name/parent, for path reconstruction. Deliberately
     * org-wide: the export already walks all units to build breadcrumbs, and
     * a path that exists outside the caller's scope must be reported, not
     * duplicated.
     *
     * @var array<int, array{name: string, parent_id: int|null, unit_type_id: int|null}>
     */
    private array $unitIndex = [];

    /**
     * Normalized path => unit id. A path with two existing rows is ambiguous
     * and recorded in {@see $ambiguousPaths} instead.
     *
     * @var array<string, int>
     */
    private array $unitIdByPath = [];

    /** @var array<string, true> */
    private array $ambiguousPaths = [];

    /** @var array<int, Unit> in-scope units, full models, keyed by id */
    private array $scopeUnits = [];

    /** @var array<string, list<int>> normalized sheet path => sheet row numbers */
    private array $sheetPathRows = [];

    /**
     * Normalized sheet path => normalized parent path (`null` for a root).
     *
     * @var array<string, string|null>
     */
    private array $sheetParentPathByPath = [];

    /**
     * Row number => "this row would be a create if its parent resolved",
     * computed once per pass from the mapped sheet. The writability closure
     * (#2121) needs it for arbitrary rows, in any order.
     *
     * @var array<int, bool>
     */
    private array $creatableRows = [];

    /**
     * #2121: sheet paths this run will actually create, memoized per pass
     * (the preview pass has no action map, the confirm pass does).
     *
     * @var array<string, true>|null
     */
    private ?array $createdPathCache = null;

    /** Whether {@see $createdPathCache} was computed with the action map. */
    private bool $createdPathCacheForConfirm = false;

    /** @var array<string, true> */
    private array $sheetDuplicatePaths = [];

    /** Unit type id claimed by a sheet path (for a queued parent's type check).
     * @var array<string, int|null> */
    private array $sheetTypeByPath = [];

    /** @var array<string, int> normalized unit-type name => id */
    private array $unitTypeIdByName = [];

    /**
     * @var array<string, array<string, list<array{id: int, parent_id: int|null}>>>
     *                                                                              type ('province'|'county') => normalized name => rows
     */
    private array $regionsByName = [];

    public function __construct()
    {
        parent::__construct();

        $this->canCreateRoot = RootUnitPrivilege::allows(auth()->user());
    }

    /**
     * The queued job has no auth context; the dispatcher's actor decision is
     * passed in so a ministry account can be told apart from an admin.
     */
    public function setCanCreateRoot(bool $allowed): void
    {
        $this->canCreateRoot = $allowed;
    }

    /**
     * Maatwebsite's heading formatter (`slug`) strips Persian labels, so the
     * first row is mapped here instead: canonical keys for English and export
     * labels, and an explicit rejection for anything else.
     *
     * @param  Collection<array-key, mixed>  $rows
     */
    public function collection(Collection $rows): void
    {
        $rows = $rows->values();

        if ($rows->isEmpty()) {
            return;
        }

        // #2273 / #2316: the confirmed pass writes `parent_id` for every row,
        // so it must hold the same hierarchy lock as UnitReparentService.
        // Taken here — inside the sheet transaction and BEFORE
        // `loadExistingRecords()` — so the path→id/parent snapshot the
        // importer derives its writes from cannot straddle a concurrent
        // reparent (or another import). A preview has no actions and writes
        // nothing, so it never blocks reparents.
        if ($this->selectedActions !== []) {
            UnitReparentService::lockHierarchy();
        }

        /** @var Collection<int, mixed> $headingRow */
        $headingRow = $rows->shift();
        $map = [];

        foreach ($headingRow->toArray() as $index => $cell) {
            $label = trim((string) $cell);

            if ($label === '') {
                continue;
            }

            $key = $this->canonicalHeader($label);

            if ($key === null) {
                $this->unknownHeaders[] = $label;

                continue;
            }

            $map[(int) $index] = $key;
        }

        $normalized = $rows->map(function (mixed $row) use ($map): Collection {
            /** @var array<int, mixed> $cells */
            $cells = is_object($row) && method_exists($row, 'toArray') ? $row->toArray() : (array) $row;
            $mapped = [];

            foreach ($map as $index => $key) {
                $mapped[$key] = $cells[$index] ?? null;
            }

            return collect($mapped);
        });

        parent::collection($normalized);
    }

    private function canonicalHeader(string $label): ?string
    {
        $needle = self::normalizeForSearch($label);

        foreach (self::HEADER_ALIASES as $key => $aliases) {
            foreach ($aliases as $alias) {
                if (self::normalizeForSearch($alias) === $needle) {
                    return $key;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<int, array{data: array<string, mixed>, invalid: array<string, string>}>  $dataByRow
     */
    protected function loadExistingRecords(array $dataByRow): void
    {
        $this->createdPathCache = null;
        $this->loadLookups();
        $this->loadUnitIndex();
        $this->loadSheetIndex($dataByRow);
        $this->markCreatableRows($dataByRow);
    }

    /**
     * Pre-compute the preview's own create/not-create verdict per row, so the
     * parent-writability closure can ask about any row without depending on
     * the order the preview pass visited them in (#2121).
     *
     * @param  array<int, array{data: array<string, mixed>, invalid: array<string, string>}>  $dataByRow
     */
    private function markCreatableRows(array $dataByRow): void
    {
        $this->creatableRows = [];

        foreach ($dataByRow as $rowNumber => $mapped) {
            if ($mapped['invalid'] !== []) {
                continue;
            }

            $evaluated = $this->evaluateRow($mapped['data']);

            $this->creatableRows[$rowNumber] = $evaluated['error'] === null && $evaluated['existing'] === null;
        }
    }

    /**
     * One query for the whole tree. Paths are then answered from memory, so a
     * 5,000-row sheet never walks `parent_id` per row.
     */
    private function loadUnitIndex(): void
    {
        $this->unitIndex = [];
        $this->unitIdByPath = [];
        $this->ambiguousPaths = [];

        foreach (Unit::query()->get(['id', 'name', 'parent_id', 'unit_type_id']) as $unit) {
            $this->unitIndex[(int) $unit->id] = [
                'name' => (string) $unit->name,
                'parent_id' => $unit->parent_id === null ? null : (int) $unit->parent_id,
                'unit_type_id' => $unit->unit_type_id === null ? null : (int) $unit->unit_type_id,
            ];
        }

        foreach ($this->unitIndex as $id => $row) {
            $ancestors = array_column(UnitAncestry::chain($id, $this->unitIndex, null), 'name');
            $path = $this->pathKey([...$ancestors, $row['name']]);

            if (isset($this->unitIdByPath[$path])) {
                $this->ambiguousPaths[$path] = true;

                continue;
            }

            if (isset($this->ambiguousPaths[$path])) {
                continue;
            }

            $this->unitIdByPath[$path] = $id;
        }

        // Scope predicate is UNCONDITIONAL (issue #839): `[]` is a legitimate
        // AccessService answer and compiles to `0 = 1` — fail-closed. Never
        // re-add `when($this->accessibleUnitIds, …)` here.
        $this->scopeUnits = Unit::query()
            ->whereIn('id', $this->accessibleUnitIds)
            ->get()
            ->keyBy('id')
            ->all();
    }

    private function loadLookups(): void
    {
        $this->unitTypeIdByName = [];

        foreach (UnitType::query()->get(['id', 'name']) as $type) {
            $this->unitTypeIdByName[self::normalizeForSearch((string) $type->name)] = (int) $type->id;
        }

        $this->regionsByName = [];

        foreach (Region::query()->get(['id', 'name', 'type', 'parent_id']) as $region) {
            $type = (string) $region->type;

            if ($type !== 'province' && $type !== 'county') {
                continue;
            }

            $this->regionsByName[$type][self::normalizeForSearch((string) $region->name)][] = [
                'id' => (int) $region->id,
                'parent_id' => $region->parent_id === null ? null : (int) $region->parent_id,
            ];
        }
    }

    /**
     * Index the sheet's own paths so a child can name a parent that appears
     * earlier or later in the file, and so a duplicated path is rejected in
     * dry-run instead of creating two identical branches.
     *
     * @param  array<int, array{data: array<string, mixed>, invalid: array<string, string>}>  $dataByRow
     */
    private function loadSheetIndex(array $dataByRow): void
    {
        $this->sheetPathRows = [];
        $this->sheetDuplicatePaths = [];
        $this->sheetTypeByPath = [];
        $this->sheetParentPathByPath = [];

        foreach ($dataByRow as $rowNumber => $mapped) {
            $fullPath = $mapped['data']['full_path'] ?? null;

            if (! is_string($fullPath) || trim($fullPath) === '') {
                continue;
            }

            $segments = $this->splitPath($fullPath);

            if ($segments === null || $segments === []) {
                continue; // buildPreview reports the malformed path
            }

            $key = $this->pathKey($segments);
            $this->sheetPathRows[$key][] = $rowNumber;

            $parentSegments = array_slice($segments, 0, -1);
            $this->sheetParentPathByPath[$key] = $parentSegments === [] ? null : $this->pathKey($parentSegments);

            $typeName = $mapped['data']['unit_type'] ?? null;
            if (is_string($typeName) && trim($typeName) !== '') {
                $this->sheetTypeByPath[$key] = $this->unitTypeIdByName[self::normalizeForSearch(trim($typeName))] ?? null;
            }
        }

        foreach ($this->sheetPathRows as $key => $rows) {
            if (count($rows) > 1) {
                $this->sheetDuplicatePaths[$key] = true;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{data: array<string, mixed>, invalid: array<string, string>}
     */
    protected function mapRowToData(array $row): array
    {
        $data = [];

        foreach (array_keys(self::HEADER_ALIASES) as $key) {
            $data[$key] = $this->cleanCell($row[$key] ?? null);
        }

        $invalid = [];

        if ($this->unknownHeaders !== []) {
            $invalid['__sheet'] = 'ستون‌های ناشناخته در فایل: '.implode('، ', array_values(array_unique($this->unknownHeaders)));
        }

        foreach (['lat', 'lng', 'depth'] as $column) {
            if ($data[$column] === null) {
                continue;
            }

            if (! is_numeric($this->foldDigits((string) $data[$column]))) {
                $invalid[$column] = "مقدار {$column} باید عدد باشد؛ مقدار سلول: {$data[$column]}";
            }
        }

        return ['data' => $data, 'invalid' => $invalid];
    }

    private function cleanCell(mixed $value): ?string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $cleaned = $this->clean($value);

        if ($cleaned === null) {
            return null;
        }

        // The export escapes a formula-looking cell with a leading quote
        // (`ExcelCell::escape`); the stored value is the unescaped text.
        return ExcelCell::unescape($cleaned);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $invalid
     */
    protected function buildPreview(array $data, int $rowNumber, array $invalid = []): void
    {
        if (isset($invalid['__sheet'])) {
            $this->recordRejectedRow($rowNumber, $invalid['__sheet'], $data);

            return;
        }

        foreach ($invalid as $column => $message) {
            // One merged message per row: the preview derives the sheet row
            // number from the entry's position (#1697).
            $this->recordRejectedRow($rowNumber, $message, $data);

            return;
        }

        $evaluated = $this->evaluateRow($data);

        if (is_string($evaluated['error'])) {
            $this->recordRejectedRow($rowNumber, $evaluated['error'], $data);

            return;
        }

        $existing = $evaluated['existing'];
        $write = $evaluated['write'];

        if ($existing instanceof Unit) {
            $this->captureOptimisticSnapshot($rowNumber, $existing);

            $changes = $this->detectChanges($existing, $write);

            if ($changes !== []) {
                $this->importResults['preview'][] = [
                    'row' => $rowNumber,
                    'status' => 'update',
                    'full_path' => $data['full_path'],
                    'changes' => $changes,
                    'data' => $data,
                ];
                $this->importResults['updated']++;
            } else {
                $this->importResults['preview'][] = [
                    'row' => $rowNumber,
                    'status' => 'unchanged',
                    'full_path' => $data['full_path'],
                    'message' => 'بدون تغییر',
                    'data' => $data,
                ];
                $this->importResults['skipped']++;
            }

            return;
        }

        // #2121: a create whose sheet parent will not be written either can
        // never reach the insert. Reject it here — in both passes — so the
        // preview never offers a green `create` for it, and the confirm pass
        // publishes the same message instead of throwing at flush time (#1209).
        $unwritableParent = $this->unwritableParentError($evaluated['segments'], $this->createdSheetPaths());

        if ($unwritableParent !== null) {
            $this->recordRejectedRow($rowNumber, $unwritableParent, $data);

            return;
        }

        $this->importResults['preview'][] = [
            'row' => $rowNumber,
            'status' => 'create',
            'full_path' => $data['full_path'],
            'data' => $data,
        ];
        $this->importResults['created']++;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function processRow(array $data, int $rowNumber, string $action = 'auto', bool $isConfirmation = false): void
    {
        $evaluated = $this->evaluateRow($data);

        if (is_string($evaluated['error'])) {
            $this->importResults['errors'][] = [
                'row' => $rowNumber,
                'error' => $evaluated['error'],
                'data' => $data,
            ];
            $this->importResults['skipped']++;

            return;
        }

        $existing = $evaluated['existing'];
        $write = $evaluated['write'];
        $segments = $evaluated['segments'];

        if ($existing instanceof Unit) {
            $changes = $this->detectChanges($existing, $write);

            if ($changes === []) {
                $this->importResults['skipped']++;

                return;
            }

            $this->importResults['changes'][] = [
                'row' => $rowNumber,
                'full_path' => $data['full_path'],
                'changes' => $changes,
            ];

            if ($action === 'update' || $action === 'auto') {
                $this->pendingUpdates[] = [
                    'id' => (int) $existing->id,
                    'data' => $this->normalizeWriteData($write),
                ];

                $existing->fill($this->normalizeWriteData($write));
                $this->importResults['updated']++;
            } else {
                $this->importResults['skipped']++;
            }

            return;
        }

        if ($action === 'create' || $action === 'auto') {
            $parentSegments = array_slice($segments, 0, -1);

            // #2121: a create whose sheet parent is not written either must be
            // skipped here, with its own error, instead of reaching the
            // flush-time throw and rolling the whole sheet back.
            $unwritableParent = $this->unwritableParentError($segments, $this->createdSheetPaths());

            if ($unwritableParent !== null) {
                $this->importResults['errors'][] = [
                    'row' => $rowNumber,
                    'error' => $unwritableParent,
                    'data' => $data,
                ];
                $this->importResults['skipped']++;

                return;
            }

            $this->pendingCreates[] = [
                'data' => $this->normalizeWriteData($write),
                'path' => $this->pathKey($segments),
                'parent_path' => $parentSegments === [] ? null : $this->pathKey($parentSegments),
                'depth' => count($segments) - 1,
            ];
            $this->importResults['created']++;
        } else {
            $this->importResults['skipped']++;
        }
    }

    /**
     * Resolve one sheet row into a create or an update without touching data.
     *
     * Both passes call this: the preview counts/`detectChanges`, the confirm
     * queues. Keeping the rules in one method is what stops the two passes
     * from disagreeing about what a row means.
     *
     * @param  array<string, mixed>  $data
     * @return array{error: string|null, existing: Unit|null, write: array<string, mixed>, segments: list<string>}
     */
    private function evaluateRow(array $data): array
    {
        $error = static fn (string $message): array => [
            'error' => $message,
            'existing' => null,
            'write' => [],
            'segments' => [],
        ];

        $fullPath = $data['full_path'] ?? null;

        if (! is_string($fullPath) || trim($fullPath) === '') {
            return $error('ستون مسیر کامل (full_path) خالی است');
        }

        $segments = $this->splitPath($fullPath);

        if ($segments === null || $segments === []) {
            return $error("مسیر کامل نامعتبر است: {$fullPath}");
        }

        if (count($segments) > UnitAncestry::MAX_DEPTH) {
            return $error('عمق مسیر بیش از حد مجاز است');
        }

        foreach ($segments as $segment) {
            if (mb_strlen($segment) > 255) {
                return $error('نام هر بخش از مسیر باید حداکثر ۲۵۵ کاراکتر باشد');
            }
        }

        $pathKey = $this->pathKey($segments);
        $name = $segments[count($segments) - 1];

        $declaredName = $data['name'] ?? null;
        if (is_string($declaredName) && $declaredName !== ''
            && self::normalizeForSearch(trim($declaredName)) !== self::normalizeForSearch($name)) {
            return $error("ستون نام با آخرین بخش مسیر کامل نمی‌خواند («{$declaredName}» در برابر «{$name}»)");
        }

        $parentSegments = array_slice($segments, 0, -1);
        $parentKey = $parentSegments === [] ? null : $this->pathKey($parentSegments);

        $declaredParent = $data['parent_name'] ?? null;
        if (is_string($declaredParent) && $declaredParent !== '' && $declaredParent !== '-') {
            if ($parentSegments === []) {
                return $error('برای یک واحد ریشه، والد مستقیم باید خالی یا «-» باشد');
            }

            if (self::normalizeForSearch(trim($declaredParent)) !== self::normalizeForSearch($parentSegments[count($parentSegments) - 1])) {
                return $error('ستون والد مستقیم با مسیر کامل نمی‌خواند');
            }
        }

        if (isset($this->sheetDuplicatePaths[$pathKey])) {
            return $error('مسیر کامل در فایل تکراری است؛ برای هر واحد فقط یک ردیف مجاز است');
        }

        if (isset($this->ambiguousPaths[$pathKey])) {
            return $error('بیش از یک واحد با این مسیر در سیستم وجود دارد؛ ابتدا تکرار را رفع کنید');
        }

        if ($data['depth'] !== null) {
            $depth = $this->toInt($data['depth']);

            if ($depth === null || $depth !== count($segments) - 1) {
                return $error('ستون سطح با مسیر کامل نمی‌خواند');
            }
        }

        $unitTypeName = $data['unit_type'] ?? null;

        if (! is_string($unitTypeName) || trim($unitTypeName) === '') {
            return $error('ستون نوع واحد (unit_type) خالی است');
        }

        $unitTypeId = $this->unitTypeIdByName[self::normalizeForSearch(trim($unitTypeName))] ?? null;

        if ($unitTypeId === null) {
            return $error("نوع واحد «{$unitTypeName}» یافت نشد");
        }

        $isRoot = $parentSegments === [];

        if ($isRoot && $unitTypeId !== UnitType::ROOT_ID) {
            return $error('واحد ریشه باید نوع «وزارت بهداشت» داشته باشد');
        }

        if (! $isRoot && $unitTypeId === UnitType::ROOT_ID) {
            return $error('نوع «وزارت بهداشت» فقط برای واحد ریشه مجاز است');
        }

        [$regionId, $regionError] = $this->resolveRegion($data['province'] ?? null, $data['county'] ?? null);

        if ($regionError !== null) {
            return $error($regionError);
        }

        [$isActive, $activeError] = $this->resolveActive($data['is_active'] ?? null, $data['status'] ?? null);

        if ($activeError !== null) {
            return $error($activeError);
        }

        [$canReceiveTickets, $ticketsError] = $this->resolveBoolean($data['can_receive_tickets'] ?? null);

        if ($ticketsError !== null) {
            return $error($ticketsError);
        }

        if ($data['description'] !== null && mb_strlen((string) $data['description']) > self::DESCRIPTION_MAX) {
            return $error('ستون توضیحات بیش از حد مجاز است');
        }

        [$lat, $latError] = $this->resolveCoordinate($data['lat'] ?? null, 90);
        if ($latError !== null) {
            return $error($latError);
        }

        [$lng, $lngError] = $this->resolveCoordinate($data['lng'] ?? null, 180);
        if ($lngError !== null) {
            return $error($lngError);
        }

        $existingId = $this->unitIdByPath[$pathKey] ?? null;

        if ($existingId !== null) {
            // UNCONDITIONAL membership test (#839). `[]` means "nothing",
            // never "everything", so a row for an out-of-scope unit is
            // rejected here rather than updated.
            if (! in_array($existingId, $this->accessibleUnitIds, true)) {
                return $error('این واحد در دامنه دسترسی شما نیست');
            }

            $existing = $this->scopeUnits[$existingId] ?? null;

            if (! $existing instanceof Unit) {
                return $error('این واحد در دامنه دسترسی شما نیست');
            }

            // #2133: region_id is an authorization boundary too. Resubmitting
            // the unit's stored region stays allowed (legacy rows), but moving
            // it to a region outside this import's scope is refused.
            $regionScopeError = $this->regionScopeError($regionId, $existing);

            if ($regionScopeError !== null) {
                return $error($regionScopeError);
            }

            [$parentId, $parentError] = $this->resolveExistingParentId($parentKey);

            if ($parentError !== null) {
                return $error($parentError);
            }

            // The unit itself is in scope, but its parent may legitimately sit
            // one level above the caller's subtree — only a CHANGE to an
            // out-of-scope parent is refused (the tree page allows the same
            // boundary unit to be edited in place).
            if (is_int($parentId)
                && $parentId !== ($existing->parent_id === null ? null : (int) $existing->parent_id)
                && ! in_array($parentId, $this->accessibleUnitIds, true)) {
                return $error('والد جدید این واحد در دامنه دسترسی شما نیست');
            }

            $typeError = $this->parentTypeError($unitTypeId, $parentId, $parentKey);
            if ($typeError !== null) {
                return $error($typeError);
            }

            return [
                'error' => null,
                'existing' => $existing,
                'write' => $this->writeData(
                    $name,
                    $unitTypeId,
                    $regionId,
                    $parentId,
                    $isActive,
                    $canReceiveTickets ?? false,
                    $data,
                    $lat,
                    $lng,
                ),
                'segments' => $segments,
            ];
        }

        // Create path. A root is a top-level action (#1864): the admin ROLE,
        // not the ministry level, owns it.
        if ($isRoot && ! $this->canCreateRoot) {
            return $error('ایجاد واحد ریشه فقط توسط مدیر سیستم مجاز است');
        }

        $regionScopeError = $this->regionScopeError($regionId, null);

        if ($regionScopeError !== null) {
            return $error($regionScopeError);
        }

        [$parentId, $parentError] = $this->resolveCreateParentId($parentKey);

        if ($parentError !== null) {
            return $error($parentError);
        }

        if (is_int($parentId) && ! in_array($parentId, $this->accessibleUnitIds, true)) {
            return $error('والد این واحد در دامنه دسترسی شما نیست');
        }

        $typeError = $this->parentTypeError($unitTypeId, $parentId, $parentKey);
        if ($typeError !== null) {
            return $error($typeError);
        }

        return [
            'error' => null,
            'existing' => null,
            'write' => $this->writeData(
                $name,
                $unitTypeId,
                $regionId,
                $parentId === 'pending' ? null : $parentId,
                $isActive,
                $canReceiveTickets ?? false,
                $data,
                $lat,
                $lng,
            ),
            'segments' => $segments,
        ];
    }

    /**
     * #2133: one region-scope check shared by the update and create paths, so
     * preview and confirm (both run through {@see evaluateRow()}) cannot drift.
     */
    private function regionScopeError(?int $regionId, ?Unit $existing): ?string
    {
        $regionUnchanged = $existing instanceof Unit
            && $regionId !== null
            && $regionId === (int) $existing->region_id;

        if ($this->regionScope()->allows($regionId) || $regionUnchanged) {
            return null;
        }

        return 'این منطقه در دامنه دسترسی شما نیست';
    }

    /**
     * #2133: derive the allowed regions from the exact scope this import writes
     * under, once per run.
     */
    private function regionScope(): RegionScope
    {
        return $this->regionScope ??= RegionScope::fromAccessibleUnitIds($this->accessibleUnitIds);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function writeData(
        string $name,
        int $unitTypeId,
        ?int $regionId,
        ?int $parentId,
        bool $isActive,
        bool $canReceiveTickets,
        array $data,
        ?float $lat,
        ?float $lng,
    ): array {
        return [
            'name' => $name,
            'unit_type_id' => $unitTypeId,
            'region_id' => $regionId,
            'parent_id' => $parentId,
            'description' => $data['description'] ?? null,
            'lat' => $lat,
            'lng' => $lng,
            'is_active' => $isActive,
            'can_receive_tickets' => $canReceiveTickets,
        ];
    }

    /**
     * An existing parent: it is in the id map (in scope was checked by the
     * caller) and its child type must be allowed.
     *
     * @return array{0: int|null, 1: string|null}
     */
    private function resolveExistingParentId(?string $parentKey): array
    {
        if ($parentKey === null) {
            return [null, null];
        }

        $id = $this->unitIdByPath[$parentKey] ?? null;

        if ($id === null) {
            return [null, 'والد در سیستم یافت نشد'];
        }

        return [$id, null];
    }

    /**
     * A create's parent may be an existing unit or another row of the same
     * sheet. The latter has no id yet; it is reserved at flush time, so this
     * only proves the parent path is resolvable.
     *
     * @return array{0: int|string|null, 1: string|null} string 'pending' when
     *                                                   the parent is a queued sheet row
     */
    private function resolveCreateParentId(?string $parentKey): array
    {
        if ($parentKey === null) {
            return [null, null];
        }

        $id = $this->unitIdByPath[$parentKey] ?? null;

        if ($id !== null) {
            return [$id, null];
        }

        if (isset($this->sheetPathRows[$parentKey]) && ! isset($this->sheetDuplicatePaths[$parentKey])) {
            return ['pending', null];
        }

        return [null, 'والد در سیستم و در فایل یافت نشد؛ ابتدا ردیف والد را اضافه کنید'];
    }

    /**
     * #2121: the sheet paths this run will actually create, as a transitive
     * closure over the sheet's own parent graph.
     *
     * A sheet row is created only when its own row is clean and its parent is
     * either an existing unit or a sheet row that is itself created. So a
     * parent that sits in the sheet but is rejected in the preview — or that
     * the operator skipped, or asked to `update` although it does not exist —
     * makes every descendant unwritable too. The flush-time throw in
     * {@see assignIdsAndParents()} stays as a safety net; it is no longer the
     * first line of defence.
     *
     * A parent path is always a strict prefix of its child's, so one pass in
     * depth order is enough (no fixpoint loop) and the answer never depends on
     * the row order of the sheet.
     *
     * @return array<string, true>
     */
    private function createdSheetPaths(): array
    {
        $confirm = $this->selectedActions !== [];

        if ($this->createdPathCache !== null && $this->createdPathCacheForConfirm === $confirm) {
            return $this->createdPathCache;
        }

        $paths = array_keys($this->sheetPathRows);

        usort(
            $paths,
            static fn (string $a, string $b): int => substr_count($a, self::PATH_SEPARATOR) <=> substr_count($b, self::PATH_SEPARATOR),
        );

        $created = [];

        foreach ($paths as $path) {
            if (isset($this->unitIdByPath[$path])) {
                continue; // an existing unit is an update, never a create
            }

            $rowNumber = $this->sheetPathRows[$path][0] ?? null;

            if ($rowNumber === null || ! $this->rowIsCreatable($rowNumber) || ! $this->rowActionCreates($rowNumber)) {
                continue;
            }

            $parentKey = $this->sheetParentPathByPath[$path] ?? null;

            if ($parentKey !== null && ! isset($this->unitIdByPath[$parentKey]) && ! isset($created[$parentKey])) {
                continue;
            }

            $created[$path] = true;
        }

        $this->createdPathCacheForConfirm = $confirm;

        return $this->createdPathCache = $created;
    }

    /**
     * Would this sheet row be a create if its parent resolved?
     */
    private function rowIsCreatable(int $rowNumber): bool
    {
        return $this->creatableRows[$rowNumber] ?? false;
    }

    /**
     * The preview pass has no action map yet, so its own status decides. The
     * confirm pass writes a create only for `create`/`auto`: a missing entry
     * means the operator skipped the row, and `update` on a row that has no
     * unit writes nothing (see {@see processRow()}).
     */
    private function rowActionCreates(int $rowNumber): bool
    {
        if ($this->selectedActions === []) {
            return true;
        }

        $action = $this->selectedActions['row_'.$rowNumber] ?? null;

        return $action === 'create' || $action === 'auto';
    }

    /**
     * The operator-facing reason a create cannot be written because its sheet
     * parent is not written either, or `null` when the parent is fine.
     *
     * @param  list<string>  $segments  the row's own path segments, already validated
     * @param  array<string, true>  $created
     */
    private function unwritableParentError(array $segments, array $created): ?string
    {
        if (count($segments) < 2) {
            return null; // a root row has no parent
        }

        $parentSegments = array_slice($segments, 0, -1);
        $parentKey = $this->pathKey($parentSegments);

        if (isset($this->unitIdByPath[$parentKey]) || isset($created[$parentKey])) {
            return null;
        }

        $parentPath = implode(self::PATH_SEPARATOR, $parentSegments);
        $parentRow = $this->sheetPathRows[$parentKey][0] ?? null;

        if ($parentRow === null) {
            return "والد این واحد «{$parentPath}» در سیستم و در فایل یافت نشد؛ این ردیف ساخته نمی‌شود";
        }

        $reason = $this->rowIsCreatable($parentRow)
            ? 'در این ایمپورت ساخته نمی‌شود'
            : 'در پیش‌نمایش رد شده است';

        return "والد این واحد «{$parentPath}» (سطر {$parentRow}) {$reason}؛ این ردیف ساخته نمی‌شود";
    }

    private function parentTypeError(int $unitTypeId, int|string|null $parentId, ?string $parentKey): ?string
    {
        if ($parentId === null) {
            return null;
        }

        $parentTypeId = $parentId === 'pending' || $parentKey === null
            ? ($this->sheetTypeByPath[$parentKey] ?? null)
            : ($this->unitIndex[(int) $parentId]['unit_type_id'] ?? null);

        // A queued parent whose own row is missing/bad is caught at flush; the
        // relationship rule itself is fail-closed (#1649).
        if ($parentTypeId === null) {
            return $parentId === 'pending' ? null : 'نوع والد نامشخص است؛ ابتدا نوع واحد والد را اصلاح کنید';
        }

        if (! UnitTypeRelationship::allowsParentType($unitTypeId, $parentTypeId)) {
            return 'نوع واحد با نوع والد مجاز نیست';
        }

        return null;
    }

    /**
     * @return array{0: int|null, 1: string|null}
     */
    private function resolveRegion(?string $province, ?string $county): array
    {
        $province = $this->placeholderToNull($province);
        $county = $this->placeholderToNull($county);

        $provinceId = null;

        if ($province !== null) {
            [$provinceId, $error] = $this->resolveRegionId('province', $province);

            if ($error !== null) {
                return [null, $error];
            }
        }

        if ($county !== null) {
            [$countyMatches, $error] = $this->resolveRegionMatches('county', $county);

            if ($error !== null) {
                return [null, $error];
            }

            if ($provinceId !== null) {
                $countyMatches = array_values(array_filter(
                    $countyMatches,
                    static fn (array $row): bool => $row['parent_id'] === $provinceId,
                ));

                if ($countyMatches === []) {
                    return [null, 'شهرستان انتخاب‌شده زیر استان اعلام‌شده نیست'];
                }
            }

            if (count($countyMatches) !== 1) {
                return [null, 'شهرستان «'.$county.'» یکتا نیست؛ ستون استان را هم پر کنید'];
            }

            return [$countyMatches[0]['id'], null];
        }

        return [$provinceId, null];
    }

    /**
     * @return array{0: int|null, 1: string|null}
     */
    private function resolveRegionId(string $type, string $name): array
    {
        [$matches, $error] = $this->resolveRegionMatches($type, $name);

        if ($error !== null) {
            return [null, $error];
        }

        if (count($matches) !== 1) {
            $label = $type === 'province' ? 'استان' : 'شهرستان';

            return [null, "{$label} «{$name}» یکتا نیست"];
        }

        return [$matches[0]['id'], null];
    }

    /**
     * @return array{0: list<array{id: int, parent_id: int|null}>, 1: string|null}
     */
    private function resolveRegionMatches(string $type, string $name): array
    {
        $matches = $this->regionsByName[$type][self::normalizeForSearch(trim($name))] ?? [];

        if ($matches === []) {
            $label = $type === 'province' ? 'استان' : 'شهرستان';

            return [[], "{$label} «{$name}» یافت نشد"];
        }

        return [$matches, null];
    }

    private function placeholderToNull(?string $value): ?string
    {
        if ($value === null || $value === '' || $value === '-') {
            return null;
        }

        return $value;
    }

    /**
     * `status` carries the export's «فعال»/«غیرفعال»; `is_active` is the
     * explicit contract column. When both are present the explicit column
     * wins; with neither, a unit is active (the column default).
     *
     * @return array{0: bool, 1: string|null}
     */
    private function resolveActive(?string $isActive, ?string $status): array
    {
        if ($isActive !== null && $isActive !== '') {
            [$value, $error] = $this->resolveBoolean($isActive);

            return $value === null ? [true, $error] : [$value, null];
        }

        if ($status === null || $status === '' || $status === '-') {
            return [true, null];
        }

        $normalized = self::normalizeForSearch(trim($status));

        if (in_array($normalized, ['فعال', 'active'], true)) {
            return [true, null];
        }

        if (in_array($normalized, ['غیرفعال', 'غيرفعال', 'inactive'], true)) {
            return [false, null];
        }

        [$value, $error] = $this->resolveBoolean($status);

        return $value === null ? [true, $error] : [$value, null];
    }

    /**
     * #2175: the shared tri-state parser, with the units importer's own token
     * table. `-` has always meant "not stated" here (unlike hardware `mark`,
     * where the exporter writes `-` as an explicit false), so the sentinel
     * policy stays per column/import.
     */
    private function booleanParser(): BooleanTokenParser
    {
        return $this->booleanParser ??= new BooleanTokenParser(
            trueTokens: ['1', 'true', 'yes', 'بله', 'فعال', 'دارد'],
            falseTokens: ['0', 'false', 'no', 'خیر', 'غیرفعال', 'ندارد'],
            notStatedTokens: ['', '-'],
        );
    }

    /**
     * @return array{0: bool|null, 1: string|null}
     */
    private function resolveBoolean(?string $value): array
    {
        $parsed = $this->booleanParser()->parse($value);

        if ($parsed['unknown'] !== null) {
            return [null, "مقدار «{$parsed['unknown']}» برای ستون بولی معتبر نیست"];
        }

        return [$parsed['value'], null];
    }

    /**
     * @return array{0: float|null, 1: string|null}
     */
    private function resolveCoordinate(?string $value, int $limit): array
    {
        if ($value === null || $value === '' || $value === '-') {
            return [null, null];
        }

        $numeric = $this->foldDigits(trim($value));

        if (! is_numeric($numeric)) {
            return [null, "مختصات «{$value}» عدد نیست"];
        }

        $number = (float) $numeric;

        if (! is_finite($number) || abs($number) > $limit) {
            return [null, "مختصات «{$value}» خارج از بازه مجاز است"];
        }

        return [$number, null];
    }

    private function toInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === '-') {
            return null;
        }

        $digits = $this->foldDigits(trim((string) $value));

        return preg_match('/^[0-9]+$/', $digits) === 1 ? (int) $digits : null;
    }

    private function foldDigits(string $value): string
    {
        return strtr($value, self::digitMap());
    }

    /**
     * @return list<string>|null null when the path is malformed (empty segment)
     */
    private function splitPath(string $path): ?array
    {
        $parts = preg_split('/\s*>\s*/u', trim($path));

        if ($parts === false) {
            return null;
        }

        $segments = [];

        foreach ($parts as $part) {
            $part = trim($part);

            if ($part === '') {
                return null;
            }

            $segments[] = $part;
        }

        return $segments;
    }

    /**
     * Path identity: Persian variants are folded (names are free text), so
     * «بیمارستان ك» and «بیمارستان ک» are the same node.
     *
     * @param  list<string>  $segments
     */
    private function pathKey(array $segments): string
    {
        return implode(self::PATH_SEPARATOR, array_map(
            static fn (string $segment): string => self::normalizeForSearch($segment),
            $segments,
        ));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{record: Unit, key: string|null}|null
     */
    protected function findExistingRecord(array $data): ?array
    {
        $fullPath = $data['full_path'] ?? null;

        if (! is_string($fullPath) || trim($fullPath) === '') {
            return null;
        }

        $segments = $this->splitPath($fullPath);

        if ($segments === null || $segments === []) {
            return null;
        }

        $unitId = $this->unitIdByPath[$this->pathKey($segments)] ?? null;

        if ($unitId === null) {
            return null;
        }

        // #2311: resolve the current path owner even when it is not in the
        // preview's frozen accessible-id set. A unit inserted after the
        // preview can carry a new id that is absent from `$scopeUnits`; the
        // optimistic-lock check still has to see it and reject the whole
        // sheet instead of letting the confirm treat the path as a create.
        $record = $this->scopeUnits[$unitId] ?? Unit::query()->find($unitId);

        return $record instanceof Unit ? ['record' => $record, 'key' => 'full_path'] : null;
    }

    protected function snapshotModelClass(): string
    {
        return Unit::class;
    }

    /**
     * #2331: lock the existing unit rows the flush will touch BEFORE the
     * `units` table lock.
     *
     * `UnitDeletionService::delete()` locks the unit row and then DELETEs
     * (which needs `ROW EXCLUSIVE`, conflicting with our `SHARE ROW
     * EXCLUSIVE`). Taking the same row locks first — every matched unit from
     * the preview plus every existing parent the sheet writes under, sorted
     * by id — means a concurrent delete waits on the row lock instead of
     * holding one while waiting for the table lock. The hierarchy advisory
     * lock (collection()) is already first, matching UnitReparentService.
     *
     * @param  array<int, array{data: array<string, mixed>, invalid: array<string, string>}>  $candidates
     */
    protected function lockFlushRowsBeforeMatchingTables(array $candidates): void
    {
        $snapshot = $this->optimisticSnapshots;
        $snapshotRows = is_array($snapshot['rows'] ?? null) ? $snapshot['rows'] : [];
        $ids = [];

        foreach ($candidates as $rowNumber => $mapped) {
            $previewId = $snapshotRows[$rowNumber] ?? $snapshotRows[(string) $rowNumber] ?? null;

            if ($previewId !== null) {
                $ids[(int) $previewId] = true;
            }

            $fullPath = $mapped['data']['full_path'] ?? null;
            if (! is_string($fullPath) || trim($fullPath) === '') {
                continue;
            }

            $segments = $this->splitPath($fullPath);
            if ($segments === null || count($segments) <= 1) {
                continue;
            }

            $parentKey = $this->pathKey(array_slice($segments, 0, -1));
            $parentId = $this->unitIdByPath[$parentKey] ?? null;

            if ($parentId !== null) {
                $ids[(int) $parentId] = true;
            }
        }

        if ($ids === []) {
            return;
        }

        $ids = array_map('intval', array_keys($ids));
        sort($ids);

        Unit::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    /**
     * #2311: a unit's identity is its derived `full_path`, which is not a
     * column and therefore cannot carry a unique index. A concurrent INSERT (or
     * a rename that creates the path) would otherwise land between the fresh
     * lookup and the flush, so the confirm locks the table first — see
     * AbstractImportPipeline::lockMatchingTables().
     *
     * @return list<string>
     */
    protected function matchLockTables(): array
    {
        return ['units'];
    }

    /**
     * @return list<string>
     */
    protected function compareFields(): array
    {
        return self::WRITE_FIELDS;
    }

    /**
     * Unit has no `saving` normalization hook (its names are stored as typed,
     * unlike Person), so there is no field to re-apply here.
     *
     * @return list<string>
     */
    protected function normalizedFields(): array
    {
        return [];
    }

    protected function normalizeSearchValue(string $value): string
    {
        return self::normalizeForSearch($value);
    }

    /**
     * @param  mixed  $value
     */
    protected function normalizeForComparison($value): ?string
    {
        if ($value === null || $value === '' || $value === '\\N') {
            return null;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return trim((string) $value);
    }

    /**
     * @return list<string>
     */
    protected function updateColumns(): array
    {
        return self::WRITE_FIELDS;
    }

    /**
     * Two sheet rows can carry the same path only when the preview already
     * rejected them; the dedupe is defence in depth and mirrors the other
     * importers' last-write-wins.
     */
    protected function dedupePendingCreates(): void
    {
        $deduped = [];

        foreach ($this->pendingCreates as $item) {
            $key = $item['path'];

            if ($key === '') {
                $deduped[] = $item;

                continue;
            }

            $deduped['path:'.$key] = $item;
        }

        $dropped = count($this->pendingCreates) - count($deduped);

        if ($dropped > 0) {
            $this->importResults['created'] = max(0, $this->importResults['created'] - $dropped);
        }

        $this->pendingCreates = array_values($deduped);
    }

    /**
     * Reserve every create's id before the bulk INSERT, resolve its parent
     * (existing id or another reserved id), then let the shared pipeline
     * write in 500-row chunks.
     *
     * Ordering is by path depth so a parent's row is inserted before its
     * children in the same chunk sequence — `units.parent_id` is `restrict`,
     * so PostgreSQL checks it row by row.
     */
    protected function flushPendingWrites(): void
    {
        $this->dedupePendingCreates();
        $this->assignIdsAndParents();

        parent::flushPendingWrites();
    }

    private function assignIdsAndParents(): void
    {
        if ($this->pendingCreates === []) {
            return;
        }

        usort(
            $this->pendingCreates,
            static fn (array $a, array $b): int => $a['depth'] <=> $b['depth'],
        );

        $ids = $this->reserveIds(count($this->pendingCreates));
        $reservedByPath = [];

        foreach ($this->pendingCreates as $index => $item) {
            $reservedByPath[$item['path']] = $ids[$index];
        }

        foreach ($this->pendingCreates as $index => $item) {
            /** @var array<string, mixed> $write */
            $write = $item['data'];
            $parentKey = $item['parent_path'] ?? null;
            $parentId = null;

            if ($parentKey !== null) {
                $parentId = $this->unitIdByPath[$parentKey] ?? $reservedByPath[$parentKey] ?? null;

                if ($parentId === null) {
                    // The preview proved every parent path is resolvable; a
                    // miss here means a rejected parent row slipped through.
                    // Throwing rolls the whole sheet back (excel.transactions).
                    throw new \RuntimeException("والد مسیر «{$parentKey}» در زمان نوشتن یافت نشد");
                }

                if (! isset($reservedByPath[$parentKey]) && ! in_array($parentId, $this->accessibleUnitIds, true)) {
                    throw new \RuntimeException('والد یک ردیف خارج از دامنه دسترسی است');
                }
            } elseif (! $this->canCreateRoot) {
                throw new \RuntimeException('ایجاد واحد ریشه فقط توسط مدیر سیستم مجاز است');
            }

            $write['id'] = $ids[$index];
            $write['parent_id'] = $parentId;
            $this->pendingCreates[$index]['data'] = $write;
        }
    }

    /**
     * PostgreSQL's `nextval()` is atomic and gap-tolerant; the explicit ids
     * then let a child point at a parent that is inserted in a later chunk.
     *
     * @return list<int>
     */
    private function reserveIds(int $count): array
    {
        $rows = DB::select("SELECT nextval('units_id_seq') AS id FROM generate_series(1, ?::int)", [$count]);

        return array_map(static fn (object $row): int => (int) $row->id, $rows);
    }

    /**
     * @param  list<array<string, mixed>>  $chunk
     */
    protected function insertCreateChunk(array $chunk): void
    {
        $now = now();
        $rows = [];

        foreach ($chunk as $item) {
            /** @var array<string, mixed> $data */
            $data = $item['data'];
            $rows[] = array_merge($data, [
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        Unit::query()->insert($rows);
    }

    /**
     * @param  list<array<string, mixed>>  $chunk
     */
    protected function updateChunk(array $chunk): void
    {
        $now = now();
        $rows = [];

        foreach ($chunk as $item) {
            /** @var array<string, mixed> $data */
            $data = $item['data'];
            $rows[] = array_merge($data, [
                'id' => $item['id'],
                'updated_at' => $now,
            ]);
        }

        Unit::query()->upsert(
            $rows,
            ['id'],
            array_merge($this->updateColumns(), ['updated_at'])
        );
    }

    protected function shouldBumpCaches(bool $hadQueued, bool $hasAfterDedupe): bool
    {
        return $hadQueued;
    }

    /**
     * Bulk writes fire no Unit model events, so the same five namespaces
     * AppServiceProvider bumps are bumped here once (the pipeline's
     * `batch()` collapses repeats).
     */
    protected function afterFlush(): void
    {
        $cache = app(CacheInvalidationServiceInterface::class);

        foreach (['report_units', 'unit_hierarchy', 'gis', 'hr_stats', 'disease_maps'] as $namespace) {
            $cache->increment($namespace);
        }
    }
}
