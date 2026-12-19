<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2273 / #2316 — the units import writes `parent_id` through the bulk
 * pipeline, not through `UnitReparentService`. Without the hierarchy lock the
 * importer's snapshot (path → id/parent) and its writes can straddle a
 * concurrent reparent: two reparents move the tree while the import is paused,
 * then the import writes the parent id it read before the moves and closes a
 * `parent_id` cycle. Two overlapping imports can likewise both read a tree
 * without the other's new rows and create the same subtree twice.
 *
 * These tests use real PostgreSQL sessions (the fixture is committed; the
 * class opts out of transaction wrapping) and the same child-process pattern
 * as {@see UnitReparentConcurrencyTest}. The import child holds the sheet
 * transaction open at a barrier; the second process acts while it is still
 * uncommitted. With the hierarchy lock the second process waits for the
 * import to commit and therefore sees (or is refused by) its writes.
 */
class UnitImportLockConcurrencyTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /**
     * Long enough for the competing process to boot, reach the lock and be
     * blocked by it while the import transaction is still open.
     */
    private const HOLD_MICROSECONDS = 2_000_000;

    private const SHEET_HEADERS = [
        'full_path',
        'name',
        'unit_type',
        'province',
        'county',
        'parent_name',
        'depth',
        'status',
        'can_receive_tickets',
        'description',
        'lat',
        'lng',
    ];

    /**
     * Child process shared by both races.
     *
     * - `import-hold-snapshot` imports and signals after loading the tree,
     *   then holds the sheet transaction open.
     * - `import-hold-flush` imports and signals after the rows are written,
     *   then holds the transaction open.
     * - `import-wait` waits for the first import's write marker, then imports
     *   the same sheet.
     * - `reparent` waits for the snapshot marker, then runs the configured
     *   reparent moves through `UnitReparentService`.
     */
    private const CHILD_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$mode = (string) $argv[2];
$dir = (string) $argv[3];
$sheet = (string) $argv[4];
$hold = (int) $argv[5];

$awaitFile = function (string $path): void {
    $deadline = microtime(true) + 30;

    while (! is_file($path) && microtime(true) < $deadline) {
        usleep(10_000);
    }

    if (! is_file($path)) {
        fwrite(STDERR, 'timeout waiting for '.$path);

        exit(3);
    }
};

touch($dir.'/ready-'.$mode);
$awaitFile($dir.'/go');

$config = json_decode((string) file_get_contents($dir.'/import-config.json'), true);

if ($mode === 'reparent') {
    $awaitFile($dir.'/snapshot-taken');

    $service = $app->make(App\Services\UnitReparentService::class);
    $actor = App\Models\User::findOrFail((int) $config['actor_id']);
    $out = [];

    foreach ($config['reparent_moves'] as [$unitId, $parentId]) {
        try {
            $service->update(App\Models\Unit::findOrFail((int) $unitId), ['parent_id' => (int) $parentId], $actor);
            $out[] = 200;
        } catch (App\Exceptions\UnitCycleException $e) {
            $out[] = 422;
        }
    }

    file_put_contents($dir.'/reparent-result', json_encode($out));

    exit(in_array(422, $out, true) ? 6 : 0);
}

if ($mode === 'import-wait') {
    $awaitFile($dir.'/import-written');
}

$signal = str_starts_with($mode, 'import-hold');
$signalAtSnapshot = $mode === 'import-hold-snapshot';

$import = new class($dir, $hold, $signal, $signalAtSnapshot) extends App\Imports\UnitsImport
{
    public function __construct(
        private string $dir,
        private int $hold,
        private bool $signal,
        private bool $signalAtSnapshot,
    ) {
        parent::__construct();
    }

    protected function loadExistingRecords(array $dataByRow): void
    {
        parent::loadExistingRecords($dataByRow);

        if ($this->signal && $this->signalAtSnapshot) {
            touch($this->dir.'/snapshot-taken');
            usleep($this->hold);
        }
    }

    protected function afterFlush(): void
    {
        parent::afterFlush();

        if ($this->signal && ! $this->signalAtSnapshot) {
            touch($this->dir.'/import-written');
            usleep($this->hold);
        }
    }
};

$import->setAccessibleUnitIds($config['scope']);
$import->setSelectedActions($config['actions']);
$import->setCanCreateRoot(false);

Maatwebsite\Excel\Facades\Excel::import($import, $sheet);

file_put_contents($dir.'/import-result-'.$mode, json_encode($import->getImportResults()));

exit(0);
PHP;

    public function test_import_and_reparent_are_serialized_so_no_cycle_is_closed(): void
    {
        $dir = storage_path('framework/testing/unit-import-lock-'.Str::random(12));
        mkdir($dir, 0777, true);
        $emptyLookupTables = [];
        $actor = null;
        $actorPerson = null;

        try {
            $emptyLookupTables = array_values(array_filter(
                ['tahsils', 'estekhdams', 'radifs', 'semats'],
                static fn (string $table): bool => DB::table($table)->doesntExist(),
            ));

            // Root A > Child X, plus a second root Q.
            $this->seedUnitTypes();
            $this->insertUnits([
                ['id' => 1, 'name' => 'Root A', 'unit_type_id' => 1, 'parent_id' => null],
                ['id' => 2, 'name' => 'Child X', 'unit_type_id' => 2, 'parent_id' => 1],
                ['id' => 3, 'name' => 'Root Q', 'unit_type_id' => 1, 'parent_id' => null],
            ]);
            $this->resyncUnitSequences();

            $actorPerson = Person::factory()->create(['u_id' => 1]);
            $actor = User::factory()->create(['n_code' => $actorPerson->n_code]);
            $actor->units()->attach([1, 2, 3], ['role' => 'staff', 'is_primary' => false]);

            $sheet = $this->writeSheet($dir, [
                ['Root A > Child X', 'Child X', 'دانشگاه علوم پزشکی', '', '', 'Root A', '1', 'فعال', '', 'changed', '', ''],
            ]);

            // The import only changes the description; its write still carries
            // the stale `parent_id = 1` it read before the reparents.
            $this->writeConfig($dir, [
                'scope' => [1, 2],
                'actions' => ['row_2' => 'update'],
                'reparent_moves' => [[2, 3], [1, 2]],
                'actor_id' => $actor->id,
            ]);

            $import = $this->startChild('import-hold-snapshot', $dir, $sheet, self::HOLD_MICROSECONDS);
            $reparent = $this->startChild('reparent', $dir, $sheet, 0);

            $this->awaitFile($dir.'/ready-import-hold-snapshot');
            $this->awaitFile($dir.'/ready-reparent');

            touch($dir.'/go');

            $importResult = $import->wait();
            $this->assertSame(
                0,
                $importResult->exitCode(),
                'import failed: '.$importResult->errorOutput().$importResult->output(),
            );

            $reparentResult = $reparent->wait();
            $this->assertSame(
                0,
                $reparentResult->exitCode(),
                'reparent failed: '.$reparentResult->errorOutput().$reparentResult->output()
                .' result='.(string) @file_get_contents($dir.'/reparent-result'),
            );

            $this->assertSame(
                [200, 200],
                json_decode((string) file_get_contents($dir.'/reparent-result'), true),
            );

            // Locked order: import commits (X under A), then X→Q and A→X.
            $this->assertSame(3, (int) Unit::find(2)->parent_id);
            $this->assertSame(2, (int) Unit::find(1)->parent_id);

            $this->assertNoParentCycle(1);
            $this->assertNoParentCycle(2);
            $this->assertNoParentCycle(3);
        } finally {
            $this->cleanUp($dir, [1, 2, 3], ['Root A', 'Child X', 'Root Q'], $actor, $actorPerson);

            foreach ($emptyLookupTables as $table) {
                DB::table($table)->delete();
            }
        }
    }

    public function test_two_overlapping_imports_are_serialized_and_do_not_duplicate_the_subtree(): void
    {
        $dir = storage_path('framework/testing/unit-import-lock-'.Str::random(12));
        mkdir($dir, 0777, true);

        try {
            $this->seedUnitTypes();
            $this->insertUnits([
                ['id' => 1, 'name' => 'Root A', 'unit_type_id' => 1, 'parent_id' => null],
            ]);
            $this->resyncUnitSequences();

            $sheet = $this->writeSheet($dir, [
                ['Root A > B', 'B', 'دانشگاه علوم پزشکی', '', '', 'Root A', '1', 'فعال', '', '', '', ''],
                ['Root A > B > C', 'C', 'معاونت بهداشت', '', '', 'B', '2', 'فعال', '', '', '', ''],
            ]);

            $this->writeConfig($dir, [
                'scope' => [1],
                'actions' => ['row_2' => 'create', 'row_3' => 'create'],
                'reparent_moves' => [],
            ]);

            $first = $this->startChild('import-hold-flush', $dir, $sheet, self::HOLD_MICROSECONDS);
            $second = $this->startChild('import-wait', $dir, $sheet, 0);

            $this->awaitFile($dir.'/ready-import-hold-flush');
            $this->awaitFile($dir.'/ready-import-wait');

            touch($dir.'/go');

            $firstResult = $first->wait();
            $this->assertSame(
                0,
                $firstResult->exitCode(),
                'first import failed: '.$firstResult->errorOutput().$firstResult->output(),
            );

            $secondResult = $second->wait();
            $this->assertSame(
                0,
                $secondResult->exitCode(),
                'second import failed: '.$secondResult->errorOutput().$secondResult->output(),
            );

            // Without serialization both sessions snapshot the tree before the
            // other's commit and insert the same two paths.
            $this->assertSame(1, Unit::query()->where('name', 'B')->count(), 'unit B was duplicated by the overlapping import');
            $this->assertSame(1, Unit::query()->where('name', 'C')->count(), 'unit C was duplicated by the overlapping import');

            $b = Unit::query()->where('name', 'B')->firstOrFail();
            $c = Unit::query()->where('name', 'C')->firstOrFail();

            $this->assertSame(1, (int) $b->parent_id);
            $this->assertSame((int) $b->id, (int) $c->parent_id);

            $this->assertNoParentCycle((int) $b->id);
            $this->assertNoParentCycle((int) $c->id);
        } finally {
            $this->cleanUp($dir, [1, 2, 3, 4, 5, 6, 7], ['Root A', 'B', 'C']);
        }
    }

    /**
     * Walk the parent chain and fail if any node repeats.
     */
    private function assertNoParentCycle(int $unitId): void
    {
        $seen = [$unitId => true];
        $cursor = Unit::query()->whereKey($unitId)->first();

        while ($cursor !== null && $cursor->parent_id !== null) {
            $parentId = (int) $cursor->parent_id;

            $this->assertArrayNotHasKey(
                $parentId,
                $seen,
                "parent_id cycle detected: unit {$parentId} is reachable from itself",
            );

            $seen[$parentId] = true;
            $cursor = Unit::query()->whereKey($parentId)->first();
        }
    }

    private function seedUnitTypes(): void
    {
        DB::table('unit_types')->insert([
            ['id' => 1, 'name' => 'وزارت بهداشت', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'دانشگاه علوم پزشکی', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'name' => 'معاونت بهداشت', 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('unit_type_relationships')->insert([
            ['child_unit_type_id' => 2, 'allowed_parent_unit_type_id' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['child_unit_type_id' => 3, 'allowed_parent_unit_type_id' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    /**
     * @param  list<array{id: int, name: string, unit_type_id: int, parent_id: int|null}>  $units
     */
    private function insertUnits(array $units): void
    {
        $rows = [];

        foreach ($units as $unit) {
            $rows[] = [
                'id' => $unit['id'],
                'name' => $unit['name'],
                'unit_type_id' => $unit['unit_type_id'],
                'parent_id' => $unit['parent_id'],
                'region_id' => null,
                'is_active' => true,
                'can_receive_tickets' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        DB::table('units')->insert($rows);
    }

    private function resyncUnitSequences(): void
    {
        $this->resyncSequence('unit_types');
        $this->resyncSequence('unit_type_relationships');
        $this->resyncSequence('units');
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function writeSheet(string $dir, array $rows): string
    {
        $content = implode("\t", self::SHEET_HEADERS)."\n";

        foreach ($rows as $row) {
            $content .= implode("\t", $row)."\n";
        }

        $path = $dir.'/sheet.csv';
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * @param  array{scope: list<int>, actions: array<string, string>, reparent_moves: list<array{0: int, 1: int}>}  $config
     */
    private function writeConfig(string $dir, array $config): void
    {
        file_put_contents($dir.'/import-config.json', json_encode($config));
    }

    private function startChild(string $mode, string $dir, string $sheet, int $hold): InvokedProcess
    {
        return Process::env($this->childEnvironment())
            ->path(base_path())
            ->timeout(60)
            ->start([
                PHP_BINARY,
                '-r',
                self::CHILD_SCRIPT,
                base_path(),
                $mode,
                $dir,
                $sheet,
                (string) $hold,
            ]);
    }

    private function awaitFile(string $path): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) < $deadline) {
            if (is_file($path)) {
                return;
            }

            usleep(10_000);
        }

        $this->fail('Timed out waiting for child barrier file '.$path);
    }

    /**
     * @return array<string, string>
     */
    private function childEnvironment(): array
    {
        $connection = config('database.connections.pgsql');

        return [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => $connection['database'],
            'DB_USERNAME' => $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
        ];
    }

    /**
     * @param  list<int>  $unitIds
     * @param  list<string>  $unitNames
     */
    private function cleanUp(
        string $dir,
        array $unitIds,
        array $unitNames,
        ?User $actor = null,
        ?Person $actorPerson = null,
    ): void {
        if ($actor !== null) {
            DB::table('user_units')->where('user_id', $actor->id)->delete();
            $actor->forceDelete();
        }

        if ($actorPerson !== null) {
            $actorPerson->delete();
        }

        $matchingIds = DB::table('units')
            ->where(static function ($query) use ($unitIds, $unitNames): void {
                $query->whereIn('id', $unitIds)->orWhereIn('name', $unitNames);
            })
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        DB::table('units')->whereIn('id', $matchingIds)->update(['parent_id' => null]);

        foreach (array_reverse($matchingIds) as $unitId) {
            DB::table('units')->where('id', $unitId)->delete();
        }

        DB::table('unit_type_relationships')->delete();
        DB::table('unit_types')->whereIn('id', [1, 2, 3])->delete();

        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($dir);
    }
}
