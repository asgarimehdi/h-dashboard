<?php

namespace Tests\Feature;

use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * #2303 (F-09): the hardware bulk mark/delete writers preloaded the target
 * rows OUTSIDE their transaction. A concurrent write between the preload and
 * the write could then be overwritten from a stale snapshot with no audit row
 * for the real change; a bulk delete could snapshot the row after racing a
 * concurrent update and persist a stale deletion trail.
 *
 * Two real PHP processes drive the API endpoints. Process B is parked right
 * after its hardware preload SELECT:
 *
 *  - `FOR UPDATE` inside the transaction (the fix): B holds the row lock, so
 *    process A blocks until B commits and then re-reads the committed row.
 *  - Outside the transaction without a lock (before the fix): A commits while
 *    B is parked and B proceeds on its stale in-memory snapshot.
 *
 * The fixture is committed (no wrapping transaction) so a second process can
 * see it; the class opts out of transaction wrapping and cleans up after
 * itself, like `HardwareRestoreConcurrencyTest`.
 */
class HardwareBulkMarkConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    private const CHILD_CODE = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$prefix = $argv[6];
$pid = (int) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;
file_put_contents($prefix.'.pid', (string) $pid);
touch($prefix.'.ready');

if ($argv[5] === 'pause') {
    $armed = true;
    Illuminate\Support\Facades\DB::listen(function ($query) use ($prefix, &$armed) {
        if (! $armed) {
            return;
        }

        $sql = strtolower($query->sql);

        if (str_starts_with(ltrim($sql), 'select')
            && str_contains($sql, 'from "hardwares"')
            && str_contains($sql, 'persons')
            && (str_contains($sql, 'where "hardwares"."id" in') || str_contains($sql, 'where "id" in'))) {
            $armed = false;
            touch($prefix.'.paused');

            $deadline = microtime(true) + 30;
            while (! is_file($prefix.'.proceed') && microtime(true) < $deadline) {
                usleep(20_000);
            }

            if (! is_file($prefix.'.proceed')) {
                fwrite(STDERR, 'proceed timeout');

                exit(4);
            }
        }
    });
}

$action = $argv[4];
$payload = $action === 'bulk-delete'
    ? ['ids' => [(int) $argv[2]]]
    : ['ids' => [(int) $argv[2]], 'mark' => $action === 'bulk-mark:1'];

$request = Illuminate\Http\Request::create(
    $action === 'bulk-delete' ? '/api/hardware/bulk-delete' : '/api/hardware/bulk-mark',
    'POST',
    $payload,
    [],
    [],
    [
        'HTTP_AUTHORIZATION' => 'Bearer '.$argv[3],
        'HTTP_ACCEPT' => 'application/json',
    ]
);

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
echo $response->getStatusCode();
$kernel->terminate($request, $response);
PHP;

    public function test_opposing_bulk_marks_serialise_on_the_locked_row_and_keep_the_audit_consistent(): void
    {
        $fixture = $this->createCommittedFixture('CONCURRENT_BULK_MARK', false);
        $dir = $this->makeControlDir('hardware-bulk-mark-race');

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $aPrefix = $dir.'/a';
            $bPrefix = $dir.'/b';

            // B: no-op bulk-mark(false) on a row already false; parks after
            // its preload SELECT (inside the transaction with the fix).
            $b = $this->startChild($fixture['hardwareId'], $fixture['token'], 'bulk-mark:0', 'pause', $bPrefix);
            $processes[] = $b;

            $this->awaitFile($bPrefix.'.ready', 'B ready');
            $this->awaitFile($bPrefix.'.paused', 'B paused after preload');

            // A: opposing bulk-mark(true), started only while B is parked.
            $a = $this->startChild($fixture['hardwareId'], $fixture['token'], 'bulk-mark:1', 'plain', $aPrefix);
            $processes[] = $a;

            $this->awaitFile($aPrefix.'.ready', 'A ready');
            $this->awaitChildBlockedOrFinished($a, (int) file_get_contents($aPrefix.'.pid'));

            // Release B. With the fix B commits first (no mark change, no
            // audit), then A flips mark to true and audits false→true.
            touch($bPrefix.'.proceed');

            $bResult = $b->wait();
            $aResult = $a->wait();

            $this->assertSame(0, $bResult->exitCode(), 'B child failed: '.$bResult->errorOutput());
            $this->assertSame(0, $aResult->exitCode(), 'A child failed: '.$aResult->errorOutput());
            $this->assertSame('200', trim($bResult->output()), 'B child status');
            $this->assertSame('200', trim($aResult->output()), 'A child status');

            $fresh = Hardware::findOrFail($fixture['hardwareId']);

            $latestAudit = HardwareAudit::where('hardware_id', $fixture['hardwareId'])
                ->where('action', 'bulk_mark')
                ->latest('id')
                ->firstOrFail();
            $changes = $latestAudit->changes;

            $this->assertSame(
                $fresh->mark,
                $changes[0]['new'] ?? null,
                'The latest bulk_mark audit must describe the final mark value; a stale preload left it inconsistent.'
            );
            $this->assertTrue($fresh->mark, 'The opposing mark(true) must win the serialised race.');
            $this->assertFalse($changes[0]['old'] ?? null, 'The winning flip audited old=false.');
        } finally {
            $this->stopProcesses($processes);
            $this->cleanUpCommittedFixture($fixture);
            $this->removeDir($dir);
        }
    }

    public function test_bulk_delete_serialises_against_a_concurrent_bulk_mark_and_snapshots_the_locked_row(): void
    {
        $fixture = $this->createCommittedFixture('CONCURRENT_BULK_DELETE', false);
        $dir = $this->makeControlDir('hardware-bulk-delete-race');

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $bPrefix = $dir.'/b';
            $aPrefix = $dir.'/a';

            // B: bulk-delete; parks after its preload SELECT.
            $b = $this->startChild($fixture['hardwareId'], $fixture['token'], 'bulk-delete', 'pause', $bPrefix);
            $processes[] = $b;

            $this->awaitFile($bPrefix.'.ready', 'B ready');
            $this->awaitFile($bPrefix.'.paused', 'B paused after preload');

            // A: concurrent mark(true), started only while B is parked.
            $a = $this->startChild($fixture['hardwareId'], $fixture['token'], 'bulk-mark:1', 'plain', $aPrefix);
            $processes[] = $a;

            $this->awaitFile($aPrefix.'.ready', 'A ready');
            $this->awaitChildBlockedOrFinished($a, (int) file_get_contents($aPrefix.'.pid'));

            touch($bPrefix.'.proceed');

            $bResult = $b->wait();
            $aResult = $a->wait();

            $this->assertSame(0, $bResult->exitCode(), 'B child failed: '.$bResult->errorOutput());
            $this->assertSame(0, $aResult->exitCode(), 'A child failed: '.$aResult->errorOutput());

            // With the fix B locks and deletes the row first; A then finds no
            // accessible hardware and is refused (403). Before the fix A
            // commits true, then B deletes from its stale snapshot (mark=false).
            $this->assertSame('200', trim($bResult->output()), 'B delete status');
            $this->assertSame(
                '403',
                trim($aResult->output()),
                'The concurrent mark must be refused after the deletion committed under lock.'
            );

            $this->assertDatabaseMissing('hardwares', ['id' => $fixture['hardwareId']]);

            $deletion = HardwareAudit::where('hardware_id', $fixture['hardwareId'])
                ->where('action', 'bulk_delete')
                ->latest('id')
                ->firstOrFail();
            $snapshot = collect($deletion->changes)->keyBy('field');

            // The deletion trail was taken from the locked row, so no earlier
            // bulk_mark row may claim a different mark value than the snapshot.
            $markAudits = HardwareAudit::where('hardware_id', $fixture['hardwareId'])
                ->where('action', 'bulk_mark')
                ->orderByDesc('id')
                ->get();

            foreach ($markAudits as $audit) {
                $this->assertSame(
                    $snapshot['mark']['old'] ?? null,
                    ($audit->changes[0]['new'] ?? null) === true ? 'بله' : 'خیر',
                    'A bulk_mark committed before the deletion must match the locked deletion snapshot.'
                );
            }

            $this->assertSame('خیر', $snapshot['mark']['old'] ?? null);
        } finally {
            $this->stopProcesses($processes);
            $this->cleanUpCommittedFixture($fixture);
            $this->removeDir($dir);
        }
    }

    /**
     * @return array{
     *     unit: Unit,
     *     person: Person,
     *     user: User,
     *     hardwareId: int,
     *     token: string,
     *     emptyLookupTables: list<string>,
     *     noUnitsBefore: bool,
     *     permissionExisted: bool
     * }
     */
    private function createCommittedFixture(string $pcName, bool $mark): array
    {
        // Committed fixtures poison SeederGuardTest unless every row this test
        // caused is removed. Remember what the database looked like first.
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            fn (string $table) => DB::table($table)->doesntExist(),
        ));
        $noUnitsBefore = Unit::query()->doesntExist();
        $permissionExisted = Permission::where('name', 'manage_hardware')->exists();

        $unit = Unit::factory()->create();
        $person = Person::factory()->create(['u_id' => $unit->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->givePermissionTo(Permission::firstOrCreate(['name' => 'manage_hardware']));
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        $hardware = Hardware::create([
            'n_code' => $user->n_code,
            'pc_name' => $pcName,
            'type' => 'pc',
            'shutdown' => false,
            'mark' => $mark,
        ]);

        return [
            'unit' => $unit,
            'person' => $person,
            'user' => $user,
            'hardwareId' => (int) $hardware->id,
            'token' => $user->createToken('concurrency')->plainTextToken,
            'emptyLookupTables' => $emptyLookupTables,
            'noUnitsBefore' => $noUnitsBefore,
            'permissionExisted' => $permissionExisted,
        ];
    }

    /**
     * @param  array{
     *     unit: Unit,
     *     person: Person,
     *     user: User,
     *     hardwareId: int,
     *     token: string,
     *     emptyLookupTables: list<string>,
     *     noUnitsBefore: bool,
     *     permissionExisted: bool
     * }  $fixture
     */
    private function cleanUpCommittedFixture(array $fixture): void
    {
        HardwareAudit::where('hardware_id', $fixture['hardwareId'])->delete();
        Hardware::where('id', $fixture['hardwareId'])->delete();

        DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $fixture['user']->id)
            ->delete();
        DB::table('model_has_permissions')
            ->where('model_type', User::class)
            ->where('model_id', $fixture['user']->id)
            ->delete();
        DB::table('user_units')->where('user_id', $fixture['user']->id)->delete();
        $fixture['user']->forceDelete();

        $fixture['person']->delete();

        if ($fixture['noUnitsBefore'] && ! Person::where('u_id', $fixture['unit']->id)->exists()) {
            $fixture['unit']->delete();
        }

        if (! $fixture['permissionExisted']) {
            $permission = Permission::where('name', 'manage_hardware')->first();

            if ($permission !== null) {
                DB::table('role_has_permissions')->where('permission_id', $permission->id)->delete();
                DB::table('model_has_permissions')->where('permission_id', $permission->id)->delete();
                $permission->delete();
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        foreach ($fixture['emptyLookupTables'] as $table) {
            DB::table($table)->delete();
        }
    }

    private function makeControlDir(string $prefix): string
    {
        $dir = storage_path('framework/testing/'.$prefix.'-'.Str::random(12));
        mkdir($dir, 0777, true);

        return $dir;
    }

    /**
     * @param  list<InvokedProcess>  $processes
     */
    private function stopProcesses(array $processes): void
    {
        foreach ($processes as $process) {
            $process->stop(1);
        }
    }

    private function startChild(int $hardwareId, string $token, string $action, string $mode, string $prefix): InvokedProcess
    {
        $connection = config('database.connections.pgsql');

        return Process::env([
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
            ->timeout(60)
            ->start([
                PHP_BINARY,
                '-r',
                self::CHILD_CODE,
                base_path(),
                (string) $hardwareId,
                $token,
                $action,
                $mode,
                $prefix,
            ]);
    }

    private function awaitFile(string $path, string $label): void
    {
        $deadline = microtime(true) + 30;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                $this->fail("Timed out waiting for {$label} ({$path}).");
            }

            usleep(20_000);
        }
    }

    /**
     * Wait until the child either exits (the pre-fix race: no row lock held by
     * the paused process, so A races ahead) or is blocked on a lock (the fix:
     * A waits on B's `FOR UPDATE` row lock).
     */
    private function awaitChildBlockedOrFinished(InvokedProcess $process, int $pid): void
    {
        $deadline = microtime(true) + 15;

        while (microtime(true) <= $deadline) {
            if (! $process->running()) {
                return;
            }

            $waiting = (int) DB::selectOne(
                'select count(*) as c from pg_locks where pid = ? and granted = false',
                [$pid],
            )->c;

            if ($waiting > 0) {
                return;
            }

            usleep(20_000);
        }

        $this->fail("Child {$pid} neither finished nor blocked on the bulk row lock.");
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
}
