<?php

namespace Tests\Feature;

use App\Imports\HardwareImport;
use App\Imports\UnitsImport;
use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2311 (review follow-up): the optimistic-lock snapshot check alone was
 * not enough.
 *
 * `verifyOptimisticSnapshots()` used to look records up in the preview-time
 * `loadExistingRecords()` index and then `FOR UPDATE` only the ids it found.
 * PostgreSQL row locks attach to rows that already exist — there is no
 * predicate/gap lock — so a writer that INSERTed a NEW matching row after the
 * load and before the lock was invisible: the confirm still saw
 * `currentId = null`, passed the snapshot check, and created a second row.
 *
 * This test reproduces exactly that interleaving with a real second process on
 * a second connection, for the two match keys without a unique index
 * (`hardwares` `pc_name`/`mac` and `units` derived `full_path`):
 *
 *   1. the child confirm runs `loadExistingRecords()` and parks on a file
 *      barrier (the exact window the review names);
 *   2. the parent INSERTs a matching row and commits;
 *   3. the child takes its matching-key serialization lock
 *      (`LOCK TABLE ... IN SHARE ROW EXCLUSIVE MODE`) and parks on a second
 *      barrier, so the parent can prove from `pg_locks` that the lock is
 *      really held for the whole lookup/flush section;
 *   4. the child re-reads the matching state, sees the new row, and rejects
 *      the whole sheet before any write.
 *
 * A third test proves the lock is not merely declared: a real current-beta
 * writer (`HardwareWriteService::create()`) trying to INSERT a matching row
 * while the confirm holds the lock is visibly blocked on it and only proceeds
 * after the confirm commits.
 *
 * The class opts out of `RefreshDatabase`'s wrapping transaction: a second
 * database session can only see committed rows, and the race must run against
 * real committed rows. Clean-up is explicit, mirroring
 * `ApiLoginRevocationConcurrencyTest`.
 */
class ImportOptimisticLockRaceTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    private const RACED_PC_NAME = 'PC-RACE-MATCH';

    private const FRESH_PC_NAME = 'PC-RACE-FRESH';

    private const SERIALIZED_PC_NAME = 'PC-RACE-SERIALIZED';

    public function test_a_matching_hardware_row_inserted_after_the_load_rejects_the_whole_sheet(): void
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $fixture = $this->createRaceFixture();
        $token = 'race-2311-'.Str::random(20);
        $dir = storage_path('framework/testing/import-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $sheet = $dir.'/hardware.csv';
        file_put_contents($sheet, $this->sheetCsv($fixture['person']->n_code));

        $process = null;

        try {
            // The preview half of the wizard: read-only, so it runs in-process
            // and hands its real snapshot to the confirm child.
            $preview = new HardwareImport;
            $preview->setCompareKey('both');
            $preview->setAccessibleUnitIds([$fixture['unit']->id]);
            Excel::import($preview, $sheet);

            $previewResults = $preview->getImportResults(true);
            $snapshot = $previewResults['optimistic_snapshots'];

            $this->assertSame('create', $previewResults['preview'][0]['status']);
            $this->assertSame('create', $previewResults['preview'][1]['status']);
            $this->assertSame([], $snapshot['rows'], 'a create-only preview matches no record');
            $this->assertSame([], $snapshot['records']);

            $process = $this->startConfirmProcess($dir, $sheet, $snapshot, $fixture, $token);

            // (1) The child finished loadExistingRecords() and is parked
            // before the confirm lock — the race window named in the review.
            $pid = (int) $this->awaitFile($dir.'/ready');

            // (2) A NEW matching row lands and commits in that window.
            $raced = Hardware::create([
                'n_code' => $fixture['person']->n_code,
                'pc_name' => self::RACED_PC_NAME,
                'type' => 'pc',
                'os' => 'Windows 10',
                'cpu' => 'Concurrent CPU',
                'mac' => '99:88:77:66:55:44',
            ]);
            $racedAuditCount = HardwareAudit::where('hardware_id', $raced->id)->count();

            touch($dir.'/go');

            // (3) The child has taken the serialization lock and parked again,
            // so the lock itself is observable before the decision is made.
            $this->awaitFile($dir.'/locked');
            $this->assertChildHoldsTableLock($pid);

            touch($dir.'/release');

            $result = $process->wait();

            // (4) Whole-sheet rejection, no duplicate and no partial write.
            $this->assertSame(0, $result->exitCode(), 'confirm child failed: '.$result->errorOutput());
            $this->assertStringContainsString('REJECTED', $result->output());
            $this->assertStringContainsString('تغییر', $result->output());

            $this->assertSame(
                1,
                Hardware::where('pc_name', self::RACED_PC_NAME)->count(),
                'the confirm must not create a duplicate matching row'
            );
            $this->assertSame(
                'Concurrent CPU',
                $raced->fresh()->cpu,
                'the concurrent row must win; the stale sheet must not be applied to it'
            );
            $this->assertSame(
                $racedAuditCount,
                HardwareAudit::where('hardware_id', $raced->id)->count(),
                'no audit row may be derived from the rejected confirm'
            );
            $this->assertSame(
                0,
                Hardware::where('pc_name', self::FRESH_PC_NAME)->count(),
                'the unrelated create row proves the WHOLE sheet was rejected, not just the raced row'
            );
            $this->assertSame(0, DB::table('import_runs')->where('token', $token)->count());
        } finally {
            $process?->stop(1);

            $this->removeDir($dir);
            $this->cleanUp($fixture, $token, $emptyLookupTables);
        }
    }

    public function test_a_matching_unit_row_inserted_after_the_load_rejects_the_whole_sheet(): void
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $fixture = $this->createUnitsRaceFixture();
        $token = 'race-2311-units-'.Str::random(20);
        $dir = storage_path('framework/testing/import-units-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $childName = 'فرزند هم‌زمان '.$fixture['suffix'];
        $freshName = 'فرزند تازه '.$fixture['suffix'];
        $sheet = $dir.'/units.csv';
        file_put_contents($sheet, $this->unitsSheetCsv(
            $fixture['root']->name,
            $childName,
            $fixture['child_type']->name,
            $freshName,
        ));

        $process = null;

        try {
            $preview = new UnitsImport;
            $preview->setAccessibleUnitIds([$fixture['root']->id]);
            $preview->setCanCreateRoot(false);
            Excel::import($preview, $sheet);

            $previewResults = $preview->getImportResults(true);
            $snapshot = $previewResults['optimistic_snapshots'];

            $this->assertSame('create', $previewResults['preview'][0]['status']);
            $this->assertSame('create', $previewResults['preview'][1]['status']);
            $this->assertSame([], $snapshot['rows'], 'a create-only preview matches no unit');
            $this->assertSame([], $snapshot['records']);

            $process = $this->startUnitsConfirmProcess($dir, $sheet, $snapshot, $fixture, $token);

            // (1) Park after loadExistingRecords(), before the lock.
            $pid = (int) $this->awaitFile($dir.'/ready');

            // (2) A new matching unit lands in that window.
            $raced = Unit::factory()->create([
                'name' => $childName,
                'unit_type_id' => $fixture['child_type']->id,
                'parent_id' => $fixture['root']->id,
                'region_id' => null,
                'is_active' => true,
                'can_receive_tickets' => false,
                'description' => 'توضیح هم‌زمان',
            ]);

            touch($dir.'/go');

            // (3) The child holds the units serialization lock before it
            // re-reads the tree.
            $this->awaitFile($dir.'/locked');
            $this->assertChildHoldsTableLock($pid, 'units');

            touch($dir.'/release');

            $result = $process->wait();

            // (4) Whole-sheet rejection: the raced unit wins, nothing else is written.
            $this->assertSame(0, $result->exitCode(), 'units confirm child failed: '.$result->errorOutput());
            $this->assertStringContainsString('REJECTED', $result->output());
            $this->assertStringContainsString('تغییر', $result->output());

            $this->assertSame(1, Unit::where('name', $childName)->count(), 'the confirm must not create a duplicate path');
            $this->assertSame('توضیح هم‌زمان', $raced->fresh()->description);
            $this->assertSame(
                0,
                Unit::where('name', $freshName)->count(),
                'the unrelated create row proves the WHOLE sheet was rejected',
            );
            $this->assertSame(0, DB::table('import_runs')->where('token', $token)->count());
        } finally {
            $process?->stop(1);

            $this->removeDir($dir);
            $this->cleanUpUnitsFixture($fixture, $token, $childName, $freshName, $emptyLookupTables);
        }
    }

    public function test_the_confirm_lock_serializes_a_current_writer_between_fresh_lookup_and_flush(): void
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $fixture = $this->createSerializedWriterFixture();
        $token = 'race-2311-writer-'.Str::random(20);
        $dir = storage_path('framework/testing/import-writer-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $sheet = $dir.'/hardware.csv';
        file_put_contents($sheet, $this->serializedWriterSheetCsv($fixture['sheet_person']->n_code));

        $process = null;
        $writer = null;

        try {
            $preview = new HardwareImport;
            $preview->setCompareKey('both');
            $preview->setAccessibleUnitIds([$fixture['unit']->id]);
            Excel::import($preview, $sheet);

            $previewResults = $preview->getImportResults(true);
            $snapshot = $previewResults['optimistic_snapshots'];

            $this->assertSame('create', $previewResults['preview'][0]['status']);
            $this->assertSame([], $snapshot['rows']);

            $process = $this->startSerializedConfirmProcess($dir, $sheet, $snapshot, $fixture, $token);

            // (1) The child has taken the lock and finished its fresh lookup,
            // but has not flushed yet.
            $pid = (int) $this->awaitFile($dir.'/ready');
            $this->assertChildHoldsTableLock($pid, 'hardwares');

            // (2) A current-beta writer (HardwareWriteService) tries to create
            // a matching row in that window. It must block on the table lock.
            $writer = $this->startWriterProcess($dir, $fixture);
            $writerPid = (int) $this->awaitFile($dir.'/writer.pid');

            $this->assertProcessBlockedOnTable($writerPid, 'hardwares', 'RowExclusiveLock');
            $this->assertSame(0, Hardware::where('pc_name', self::SERIALIZED_PC_NAME)->count());
            $this->assertFileDoesNotExist($dir.'/writer.done');

            // (3) Releasing the confirm commits its row first; the waiting
            // writer then proceeds sequentially instead of slipping in.
            touch($dir.'/release');

            $childResult = $process->wait();
            $writerResult = $writer->wait();

            $this->assertSame(0, $childResult->exitCode(), 'confirm child failed: '.$childResult->errorOutput());
            $this->assertStringContainsString('COMMITTED', $childResult->output());
            $this->assertSame(0, $writerResult->exitCode(), 'writer child failed: '.$writerResult->errorOutput());
            $this->assertStringContainsString('CREATED', $writerResult->output());

            $this->assertSame(2, Hardware::where('pc_name', self::SERIALIZED_PC_NAME)->count());
            $this->assertSame(
                1,
                Hardware::where('pc_name', self::SERIALIZED_PC_NAME)->where('cpu', 'Import Locked CPU')->count(),
            );
            $this->assertSame(
                1,
                Hardware::where('pc_name', self::SERIALIZED_PC_NAME)->where('cpu', 'Concurrent Writer CPU')->count(),
            );
            $this->assertSame(1, DB::table('import_runs')->where('token', $token)->count());
        } finally {
            $process?->stop(1);
            $writer?->stop(1);

            $this->removeDir($dir);
            $fixture['writer_person']->delete();
            $this->cleanUp([
                'unit' => $fixture['unit'],
                'person' => $fixture['sheet_person'],
                'user' => $fixture['user'],
            ], $token, $emptyLookupTables);
        }
    }

    /**
     * @return array{unit: Unit, person: Person, user: User}
     */
    private function createRaceFixture(): array
    {
        $unit = Unit::factory()->create();
        $person = Person::factory()->create(['u_id' => $unit->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        return ['unit' => $unit, 'person' => $person, 'user' => $user];
    }

    private function sheetCsv(string $nCode): string
    {
        return "n_code\tpc_name\ttype\tos\tcpu\tram\thdd\tmac\n"
            ."{$nCode}\t".self::RACED_PC_NAME."\tpc\tWindows 11\tImport CPU\t16384\tSSD 512GB\t11:22:33:44:55:66\n"
            ."{$nCode}\t".self::FRESH_PC_NAME."\tpc\tWindows 11\tFresh CPU\t16384\tSSD 512GB\t22:33:44:55:66:77\n";
    }

    /**
     * @return array{root: Unit, root_type: UnitType, child_type: UnitType, person: Person, user: User, suffix: string}
     */
    private function createUnitsRaceFixture(): array
    {
        $suffix = Str::random(8);
        $rootType = UnitType::create(['name' => 'نوع ریشه '.$suffix]);
        $childType = UnitType::create(['name' => 'نوع فرزند '.$suffix]);

        DB::table('unit_type_relationships')->insert([
            'child_unit_type_id' => $childType->id,
            'allowed_parent_unit_type_id' => $rootType->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $root = Unit::factory()->create([
            'name' => 'ریشه '.$suffix,
            'unit_type_id' => $rootType->id,
            'parent_id' => null,
            'region_id' => null,
            'is_active' => true,
            'can_receive_tickets' => false,
        ]);

        $person = Person::factory()->create(['u_id' => $root->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->units()->attach($root->id, ['role' => 'staff', 'is_primary' => true]);

        return [
            'root' => $root,
            'root_type' => $rootType,
            'child_type' => $childType,
            'person' => $person,
            'user' => $user,
            'suffix' => $suffix,
        ];
    }

    private function unitsSheetCsv(string $rootName, string $childName, string $childTypeName, string $freshName): string
    {
        $header = implode("\t", [
            'full_path', 'name', 'unit_type', 'province', 'county', 'parent_name',
            'depth', 'status', 'can_receive_tickets', 'description', 'lat', 'lng',
        ]);

        return $header."\n"
            ."{$rootName} > {$childName}\t{$childName}\t{$childTypeName}\t\t\t{$rootName}\t1\tفعال\t0\tتوضیح ایمپورتی\t\t\n"
            ."{$rootName} > {$freshName}\t{$freshName}\t{$childTypeName}\t\t\t{$rootName}\t1\tفعال\t0\tتوضیح تازه\t\t\n";
    }

    /**
     * @return array{unit: Unit, sheet_person: Person, writer_person: Person, user: User}
     */
    private function createSerializedWriterFixture(): array
    {
        $unit = Unit::factory()->create();
        $sheetPerson = Person::factory()->create(['u_id' => $unit->id]);
        $writerPerson = Person::factory()->create(['u_id' => $unit->id]);
        $user = User::factory()->create(['n_code' => $sheetPerson->n_code]);
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        return [
            'unit' => $unit,
            'sheet_person' => $sheetPerson,
            'writer_person' => $writerPerson,
            'user' => $user,
        ];
    }

    private function serializedWriterSheetCsv(string $nCode): string
    {
        return "n_code\tpc_name\ttype\tos\tcpu\tram\thdd\tmac\n"
            ."{$nCode}\t".self::SERIALIZED_PC_NAME."\tpc\tWindows 11\tImport Locked CPU\t16384\tSSD 512GB\t33:44:55:66:77:88\n";
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array{unit: Unit, person: Person, user: User}  $fixture
     */
    private function startConfirmProcess(
        string $dir,
        string $sheet,
        array $snapshot,
        array $fixture,
        string $token,
    ): InvokedProcess {
        $config = $dir.'/config.json';
        file_put_contents($config, json_encode([
            'ready' => $dir.'/ready',
            'go' => $dir.'/go',
            'locked' => $dir.'/locked',
            'release' => $dir.'/release',
            'sheet' => $sheet,
            'snapshot' => $snapshot,
            'user_id' => (int) $fixture['user']->id,
            'unit_id' => (int) $fixture['unit']->id,
            'token' => $token,
        ], JSON_THROW_ON_ERROR));

        $script = $dir.'/confirm.php';
        file_put_contents($script, $this->confirmScript());

        $connection = config('database.connections.pgsql');

        return ProcessFacade::env([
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
            'SESSION_DRIVER' => 'array',
        ])
            ->path(base_path())
            ->timeout(120)
            ->start([PHP_BINARY, $script, base_path(), $config]);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array{root: Unit, root_type: UnitType, child_type: UnitType, person: Person, user: User, suffix: string}  $fixture
     */
    private function startUnitsConfirmProcess(
        string $dir,
        string $sheet,
        array $snapshot,
        array $fixture,
        string $token,
    ): InvokedProcess {
        $config = $dir.'/units-config.json';
        file_put_contents($config, json_encode([
            'ready' => $dir.'/ready',
            'go' => $dir.'/go',
            'locked' => $dir.'/locked',
            'release' => $dir.'/release',
            'sheet' => $sheet,
            'snapshot' => $snapshot,
            'user_id' => (int) $fixture['user']->id,
            'unit_id' => (int) $fixture['root']->id,
            'token' => $token,
        ], JSON_THROW_ON_ERROR));

        $script = $dir.'/units-confirm.php';
        file_put_contents($script, $this->unitsConfirmScript());

        return ProcessFacade::env($this->childEnv())
            ->path(base_path())
            ->timeout(120)
            ->start([PHP_BINARY, $script, base_path(), $config]);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array{unit: Unit, sheet_person: Person, writer_person: Person, user: User}  $fixture
     */
    private function startSerializedConfirmProcess(
        string $dir,
        string $sheet,
        array $snapshot,
        array $fixture,
        string $token,
    ): InvokedProcess {
        $config = $dir.'/serialized-config.json';
        file_put_contents($config, json_encode([
            'ready' => $dir.'/ready',
            'release' => $dir.'/release',
            'sheet' => $sheet,
            'snapshot' => $snapshot,
            'user_id' => (int) $fixture['user']->id,
            'unit_id' => (int) $fixture['unit']->id,
            'token' => $token,
        ], JSON_THROW_ON_ERROR));

        $script = $dir.'/serialized-confirm.php';
        file_put_contents($script, $this->serializedConfirmScript());

        return ProcessFacade::env($this->childEnv())
            ->path(base_path())
            ->timeout(120)
            ->start([PHP_BINARY, $script, base_path(), $config]);
    }

    /**
     * @param  array{unit: Unit, sheet_person: Person, writer_person: Person, user: User}  $fixture
     */
    private function startWriterProcess(string $dir, array $fixture): InvokedProcess
    {
        $config = $dir.'/writer-config.json';
        file_put_contents($config, json_encode([
            'pid' => $dir.'/writer.pid',
            'done' => $dir.'/writer.done',
            'n_code' => $fixture['writer_person']->n_code,
            'pc_name' => self::SERIALIZED_PC_NAME,
            'unit_id' => (int) $fixture['unit']->id,
        ], JSON_THROW_ON_ERROR));

        $script = $dir.'/writer.php';
        file_put_contents($script, $this->writerScript());

        return ProcessFacade::env($this->childEnv())
            ->path(base_path())
            ->timeout(120)
            ->start([PHP_BINARY, $script, base_path(), $config]);
    }

    /**
     * @return array<string, string>
     */
    private function childEnv(): array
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
            'SESSION_DRIVER' => 'array',
        ];
    }

    /**
     * The confirm child. It is the real `HardwareImport` pipeline; only the
     * two barriers are added, at the exact points the review names.
     */
    private function confirmScript(): string
    {
        return <<<'PHP'
<?php

$base = $argv[1];
$config = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);

require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$import = new class($config['ready'], $config['go'], $config['locked'], $config['release']) extends App\Imports\HardwareImport
{
    private bool $loaded = false;

    private bool $locked = false;

    public function __construct(
        private string $readyFile,
        private string $goFile,
        private string $lockedFile,
        private string $releaseFile,
    ) {
        parent::__construct();
    }

    protected function loadExistingRecords(array $dataByRow): void
    {
        parent::loadExistingRecords($dataByRow);

        if ($this->loaded) {
            return;
        }

        $this->loaded = true;

        file_put_contents($this->readyFile, (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);
        $this->awaitMarker($this->goFile);
    }

    protected function lockMatchingTables(): void
    {
        parent::lockMatchingTables();

        if ($this->locked) {
            return;
        }

        $this->locked = true;

        file_put_contents($this->lockedFile, (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);
        $this->awaitMarker($this->releaseFile);
    }

    private function awaitMarker(string $marker): void
    {
        $deadline = microtime(true) + 30;

        while (! is_file($marker) && microtime(true) < $deadline) {
            usleep(20_000);
        }

        if (! is_file($marker)) {
            fwrite(STDERR, 'barrier timeout: '.$marker);

            exit(3);
        }
    }
};

$import->setCompareKey('both');
$import->setAccessibleUnitIds([(int) $config['unit_id']]);
$import->setSelectedActions(['row_2' => 'create', 'row_3' => 'create']);
$import->setAuditContext(null, 'import', null, null);
$import->setRunContext(
    $config['token'],
    (int) $config['user_id'],
    'hardware',
    $config['sheet'],
    $config['snapshot'],
);

try {
    Maatwebsite\Excel\Facades\Excel::import($import, $config['sheet']);
} catch (App\Exceptions\ImportStaleRecordException $exception) {
    echo 'REJECTED:'.$exception->getMessage();

    exit(0);
}

echo 'COMMITTED:'.json_encode($import->getImportResults());
PHP;
    }

    /**
     * The `UnitsImport` confirm child: parks after the preload and after the
     * table lock, same two barriers as the hardware race.
     */
    private function unitsConfirmScript(): string
    {
        return <<<'PHP'
<?php

$base = $argv[1];
$config = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);

require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$import = new class($config['ready'], $config['go'], $config['locked'], $config['release']) extends App\Imports\UnitsImport
{
    private bool $loaded = false;

    private bool $locked = false;

    public function __construct(
        private string $readyFile,
        private string $goFile,
        private string $lockedFile,
        private string $releaseFile,
    ) {
        parent::__construct();
    }

    protected function loadExistingRecords(array $dataByRow): void
    {
        parent::loadExistingRecords($dataByRow);

        if ($this->loaded) {
            return;
        }

        $this->loaded = true;

        file_put_contents($this->readyFile, (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);
        $this->awaitMarker($this->goFile);
    }

    protected function lockMatchingTables(): void
    {
        parent::lockMatchingTables();

        if ($this->locked) {
            return;
        }

        $this->locked = true;

        file_put_contents($this->lockedFile, (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);
        $this->awaitMarker($this->releaseFile);
    }

    private function awaitMarker(string $marker): void
    {
        $deadline = microtime(true) + 30;

        while (! is_file($marker) && microtime(true) < $deadline) {
            usleep(20_000);
        }

        if (! is_file($marker)) {
            fwrite(STDERR, 'barrier timeout: '.$marker);

            exit(3);
        }
    }
};

$import->setAccessibleUnitIds([(int) $config['unit_id']]);
$import->setCanCreateRoot(false);
$import->setSelectedActions(['row_2' => 'create', 'row_3' => 'create']);
$import->setRunContext(
    $config['token'],
    (int) $config['user_id'],
    'units',
    $config['sheet'],
    $config['snapshot'],
);

try {
    Maatwebsite\Excel\Facades\Excel::import($import, $config['sheet']);
} catch (App\Exceptions\ImportStaleRecordException $exception) {
    echo 'REJECTED:'.$exception->getMessage();

    exit(0);
}

echo 'COMMITTED:'.json_encode($import->getImportResults());
PHP;
    }

    /**
     * Hardware confirm child that parks after the fresh lookup (still holding
     * the matching-table lock) so a current writer can be shown waiting on it.
     */
    private function serializedConfirmScript(): string
    {
        return <<<'PHP'
<?php

$base = $argv[1];
$config = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);

require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$import = new class($config['ready'], $config['release']) extends App\Imports\HardwareImport
{
    private bool $parked = false;

    public function __construct(
        private string $readyFile,
        private string $releaseFile,
    ) {
        parent::__construct();
    }

    protected function refreshExistingRecords(array $dataByRow): void
    {
        parent::refreshExistingRecords($dataByRow);

        if ($this->parked) {
            return;
        }

        $this->parked = true;

        file_put_contents($this->readyFile, (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);
        $this->awaitMarker($this->releaseFile);
    }

    private function awaitMarker(string $marker): void
    {
        $deadline = microtime(true) + 30;

        while (! is_file($marker) && microtime(true) < $deadline) {
            usleep(20_000);
        }

        if (! is_file($marker)) {
            fwrite(STDERR, 'barrier timeout: '.$marker);

            exit(3);
        }
    }
};

$import->setCompareKey('both');
$import->setAccessibleUnitIds([(int) $config['unit_id']]);
$import->setSelectedActions(['row_2' => 'create']);
$import->setAuditContext(null, 'import', null, null);
$import->setRunContext(
    $config['token'],
    (int) $config['user_id'],
    'hardware',
    $config['sheet'],
    $config['snapshot'],
);

try {
    Maatwebsite\Excel\Facades\Excel::import($import, $config['sheet']);
} catch (App\Exceptions\ImportStaleRecordException $exception) {
    echo 'REJECTED:'.$exception->getMessage();

    exit(0);
}

echo 'COMMITTED:'.json_encode($import->getImportResults());
PHP;
    }

    /**
     * A real current-beta writer: `HardwareWriteService::create()` locks the
     * person row and INSERTs the hardware. While the confirm holds its table
     * lock the INSERT must wait.
     */
    private function writerScript(): string
    {
        return <<<'PHP'
<?php

$base = $argv[1];
$config = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);

require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

file_put_contents($config['pid'], (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

$hardware = app(App\Services\HardwareWriteService::class)->create([
    'n_code' => $config['n_code'],
    'pc_name' => $config['pc_name'],
    'type' => 'pc',
    'os' => 'Windows 10',
    'cpu' => 'Concurrent Writer CPU',
    'mac' => '44:55:66:77:88:99',
], [(int) $config['unit_id']]);

file_put_contents($config['done'], (string) $hardware->id);

echo 'CREATED:'.$hardware->id;
PHP;
    }

    /**
     * Poll `pg_locks` until the child holds the table lock the confirm takes.
     * A `ShareRowExclusiveLock` conflicts with the `RowExclusiveLock` every
     * INSERT/UPDATE/DELETE takes, which is what stops a new matching row from
     * landing between the fresh lookup and the flush.
     */
    private function assertChildHoldsTableLock(int $pid, string $table = 'hardwares'): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) <= $deadline) {
            $held = (int) DB::selectOne(
                'select count(*) as c
                   from pg_locks l
                   join pg_class c on c.oid = l.relation
                  where l.pid = ? and l.granted = true
                    and l.mode = ? and c.relname = ?',
                [$pid, 'ShareRowExclusiveLock', $table],
            )->c;

            if ($held > 0) {
                return;
            }

            usleep(20_000);
        }

        $locks = DB::select(
            'select l.granted, l.mode, l.locktype, c.relname
               from pg_locks l left join pg_class c on c.oid = l.relation
              where l.pid = ?',
            [$pid],
        );

        $this->fail('Confirm child '.$pid.' never took the '.$table.' serialization lock. locks='.json_encode($locks));
    }

    /**
     * Poll `pg_locks` until the writer process is visibly waiting on the same
     * table lock (an ungranted table-level lock in the requested mode).
     */
    private function assertProcessBlockedOnTable(int $pid, string $table, string $mode): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) <= $deadline) {
            $blocked = (int) DB::selectOne(
                'select count(*) as c
                   from pg_locks l
                   join pg_class c on c.oid = l.relation
                  where l.pid = ? and l.granted = false
                    and l.mode = ? and c.relname = ?',
                [$pid, $mode, $table],
            )->c;

            if ($blocked > 0) {
                return;
            }

            usleep(20_000);
        }

        $locks = DB::select(
            'select l.granted, l.mode, l.locktype, c.relname
               from pg_locks l left join pg_class c on c.oid = l.relation
              where l.pid = ?',
            [$pid],
        );

        $this->fail('Writer '.$pid.' never waited on the '.$table.' '.$mode.'. locks='.json_encode($locks));
    }

    /**
     * @return string contents of the file (the child writes its pid)
     */
    private function awaitFile(string $path): string
    {
        $deadline = microtime(true) + 30;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                $this->fail('Timed out waiting for the import child barrier ('.$path.').');
            }

            usleep(20_000);
        }

        return (string) file_get_contents($path);
    }

    /**
     * @param  array{unit: Unit, person: Person, user: User}  $fixture
     * @param  list<string>  $emptyLookupTables
     */
    private function cleanUp(array $fixture, string $token, array $emptyLookupTables): void
    {
        $hardwareIds = Hardware::query()
            ->where('pc_name', 'like', 'PC-RACE-%')
            ->pluck('id')
            ->all();

        HardwareAudit::whereIn('hardware_id', $hardwareIds)->delete();
        Hardware::whereIn('id', $hardwareIds)->delete();

        DB::table('import_runs')->where('token', $token)->delete();
        DB::table('notifications')->where('user_id', $fixture['user']->id)->delete();
        DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $fixture['user']->id)
            ->delete();
        DB::table('model_has_permissions')
            ->where('model_type', User::class)
            ->where('model_id', $fixture['user']->id)
            ->delete();
        DB::table('model_has_roles')
            ->where('model_type', User::class)
            ->where('model_id', $fixture['user']->id)
            ->delete();
        DB::table('user_units')->where('user_id', $fixture['user']->id)->delete();

        User::withTrashed()->find($fixture['user']->id)?->forceDelete();
        $fixture['person']->delete();

        if (! Person::where('u_id', $fixture['unit']->id)->exists()) {
            $fixture['unit']->delete();
        }

        foreach ($emptyLookupTables as $table) {
            DB::table($table)->delete();
        }

        cache()->flush();
    }

    /**
     * @param  array{root: Unit, root_type: UnitType, child_type: UnitType, person: Person, user: User, suffix: string}  $fixture
     * @param  list<string>  $emptyLookupTables
     */
    private function cleanUpUnitsFixture(
        array $fixture,
        string $token,
        string $childName,
        string $freshName,
        array $emptyLookupTables,
    ): void {
        Unit::whereIn('name', [$childName, $freshName])->delete();

        DB::table('import_runs')->where('token', $token)->delete();
        DB::table('notifications')->where('user_id', $fixture['user']->id)->delete();
        DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $fixture['user']->id)
            ->delete();
        DB::table('model_has_permissions')
            ->where('model_type', User::class)
            ->where('model_id', $fixture['user']->id)
            ->delete();
        DB::table('model_has_roles')
            ->where('model_type', User::class)
            ->where('model_id', $fixture['user']->id)
            ->delete();
        DB::table('user_units')->where('user_id', $fixture['user']->id)->delete();

        User::withTrashed()->find($fixture['user']->id)?->forceDelete();
        $fixture['person']->delete();

        Unit::whereKey($fixture['root']->id)->delete();
        DB::table('unit_type_relationships')
            ->where('child_unit_type_id', $fixture['child_type']->id)
            ->orWhere('child_unit_type_id', $fixture['root_type']->id)
            ->delete();
        UnitType::whereIn('id', [$fixture['root_type']->id, $fixture['child_type']->id])->delete();

        foreach ($emptyLookupTables as $table) {
            DB::table($table)->delete();
        }

        cache()->flush();
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($dir);
    }
}
