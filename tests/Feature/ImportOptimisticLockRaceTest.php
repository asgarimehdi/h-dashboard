<?php

namespace Tests\Feature;

use App\Imports\HardwareImport;
use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Unit;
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
 * a second connection:
 *
 *   1. the child confirm runs `loadExistingRecords()` and parks on a file
 *      barrier (the exact window the review names);
 *   2. the parent INSERTs a matching hardware row and commits;
 *   3. the child takes its matching-key serialization lock
 *      (`LOCK TABLE hardwares IN SHARE ROW EXCLUSIVE MODE`) and parks on a
 *      second barrier, so the parent can prove from `pg_locks` that the lock
 *      is really held for the whole lookup/flush section;
 *   4. the child re-reads the matching state, sees the new row, and rejects
 *      the whole sheet before any write.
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
     * Poll `pg_locks` until the child holds the table lock the confirm takes.
     * A `ShareRowExclusiveLock` conflicts with the `RowExclusiveLock` every
     * INSERT/UPDATE/DELETE takes, which is what stops a new matching row from
     * landing between the fresh lookup and the flush.
     */
    private function assertChildHoldsTableLock(int $pid): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) <= $deadline) {
            $held = (int) DB::selectOne(
                'select count(*) as c
                   from pg_locks l
                   join pg_class c on c.oid = l.relation
                  where l.pid = ? and l.granted = true
                    and l.mode = ? and c.relname = ?',
                [$pid, 'ShareRowExclusiveLock', 'hardwares'],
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

        $this->fail('Confirm child '.$pid.' never took the hardwares serialization lock. locks='.json_encode($locks));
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

    private function removeDir(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($dir);
    }
}
