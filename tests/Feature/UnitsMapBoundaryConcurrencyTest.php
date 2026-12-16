<?php

namespace Tests\Feature;

use App\Models\Boundary;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2295 (F-04): the map boundary save/delete paths were not serialized.
 *
 * Save ran with no transaction and no row lock, so two concurrent first saves
 * both created a boundary and left one orphan, and a save that overlapped a
 * delete updated a row the delete removed (0 rows) while still toasting
 * success. Delete already had a transaction and cleared units.boundary_id
 * before deleting the row, but did not lock it against a concurrent writer.
 *
 * Each test runs the real Livewire component in child processes against
 * committed rows. The class opts out of RefreshDatabase's wrapping transaction
 * so the children can see the fixture; cleanup is explicit.
 */
class UnitsMapBoundaryConcurrencyTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /**
     * Save a boundary when the unit has none. Both children pause in
     * `Boundary::creating`, after each decided the unit was boundary-less.
     * Without the unit-row lock both insert a boundary -> two rows (one
     * orphan). With the lock the second child waits, then finds the first
     * boundary and updates it instead of creating another.
     */
    public function test_two_concurrent_first_saves_create_one_boundary_and_no_orphan(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $preBoundaryIds = DB::table('boundaries')->pluck('id')->all();
        $fixture = null;
        $dir = storage_path('framework/testing/map-boundary-save-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $fixture = $this->createFixture();
            $go = $dir.'/go';

            for ($i = 0; $i < 2; $i++) {
                $ready = $dir.'/ready-'.$i;
                $processes[] = $this->startProcess(self::SAVE_WITH_CREATE_BARRIER, [
                    $fixture['unit']->id,
                    $fixture['user']->id,
                    $this->makePolygonGeoJson(48.0 + $i, 36.0 + $i),
                    $ready,
                    $go,
                ]);
            }

            // Old code: both children reach the creating event. Fixed code:
            // the first holds the unit lock in the creating event and the
            // second is provably parked on that row lock.
            $deadline = microtime(true) + 30;
            while (microtime(true) < $deadline) {
                $ready0 = is_file($dir.'/ready-0');
                $ready1 = is_file($dir.'/ready-1');

                if ($ready0 && $ready1) {
                    break;
                }

                if (is_file($dir.'/ready-0.pid') && is_file($dir.'/ready-1.pid')) {
                    $pid0 = (int) file_get_contents($dir.'/ready-0.pid');
                    $pid1 = (int) file_get_contents($dir.'/ready-1.pid');

                    if ((! $ready0 && $this->isBackendLocked($pid0))
                        || (! $ready1 && $this->isBackendLocked($pid1))) {
                        break;
                    }
                }

                usleep(20_000);
            }

            $this->assertTrue(
                is_file($dir.'/ready-0') || is_file($dir.'/ready-1'),
                'Neither save reached Boundary::creating.',
            );

            touch($go);

            foreach ($processes as $index => $process) {
                $result = $process->wait();
                $this->assertSame(0, $result->exitCode(), "Save child {$index} failed: ".$result->errorOutput());
                $this->assertSame('success', trim($result->output()), "Save child {$index} did not report success.");
            }

            $freshUnit = $fixture['unit']->fresh();
            $created = DB::table('boundaries')->whereNotIn('id', $preBoundaryIds)->get();

            $this->assertNotNull($freshUnit, 'The unit was cascade-deleted by a boundary delete.');
            $this->assertNotNull($freshUnit->boundary_id, 'The unit did not keep a boundary.');
            $this->assertSame(1, $created->count(), 'Two concurrent first saves left an orphan boundary row.');
            $this->assertSame((int) $created->first()->id, (int) $freshUnit->boundary_id);
        } finally {
            foreach ($processes as $process) {
                $process->stop(1);
            }

            $this->cleanUpFixture($fixture, $preBoundaryIds, $emptyLookupTables);
            $this->removeDir($dir);
        }
    }

    /**
     * Delete is parked in `Boundary::deleting` inside its transaction after
     * locking the unit/boundary and nulling units.boundary_id. A save starts
     * concurrently. With locks it waits, sees the committed null FK, creates
     * a fresh boundary and succeeds; without them it updates the soon-deleted
     * row and reports success while the unit ends up boundary-less.
     */
    public function test_concurrent_save_waits_for_delete_then_creates_a_new_boundary(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $preBoundaryIds = DB::table('boundaries')->pluck('id')->all();
        $fixture = null;
        $dir = storage_path('framework/testing/map-boundary-delete-save-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $fixture = $this->createFixture(withBoundary: true);
            $deletePrefix = $dir.'/delete';

            $deleteProcess = $this->startProcess(self::DELETE_WITH_DELETING_BARRIER, [
                $fixture['unit']->id,
                $fixture['user']->id,
                $deletePrefix,
            ]);
            $processes[] = $deleteProcess;

            $this->awaitFile($deletePrefix.'.paused', 'delete deleting-event pause');

            $saveDone = $dir.'/save-done';
            $savePid = $dir.'/save-pid';
            $saveProcess = $this->startProcess(self::PLAIN_SAVE, [
                $fixture['unit']->id,
                $fixture['user']->id,
                $this->makePolygonGeoJson(49.0, 37.0),
                $saveDone,
                $savePid,
            ]);
            $processes[] = $saveProcess;

            $this->awaitFile($savePid, 'save child pid');
            $saveBlocked = $this->awaitCompletionOrLock($saveDone, $savePid, $saveProcess);

            touch($deletePrefix.'.proceed');

            $deleteResult = $deleteProcess->wait();
            $this->assertSame(0, $deleteResult->exitCode(), 'Delete child failed: '.$deleteResult->errorOutput());
            $this->assertSame('success', trim($deleteResult->output()), 'Delete child did not report success.');

            $saveResult = $saveProcess->wait();
            $this->assertSame(0, $saveResult->exitCode(), 'Save child failed: '.$saveResult->errorOutput());
            $this->assertSame('success', trim($saveResult->output()), 'Save child did not report success.');

            $this->assertTrue(
                $saveBlocked,
                'The concurrent save did not wait for the in-flight delete row lock (false success window still open).',
            );

            $freshUnit = $fixture['unit']->fresh();
            $created = DB::table('boundaries')->whereNotIn('id', $preBoundaryIds)->get();

            $this->assertNotNull($freshUnit, 'The unit was cascade-deleted by the boundary delete.');
            $this->assertNotNull($freshUnit->boundary_id, 'The serialized save after delete must leave a boundary on the unit.');
            $this->assertSame(1, $created->count());
            $this->assertSame((int) $created->first()->id, (int) $freshUnit->boundary_id);
        } finally {
            foreach ($processes as $process) {
                $process->stop(1);
            }

            $this->cleanUpFixture($fixture, $preBoundaryIds, $emptyLookupTables);
            $this->removeDir($dir);
        }
    }

    /**
     * Save is parked in `Boundary::updating` inside its transaction (holding
     * the unit and boundary row locks). A delete starts concurrently. With
     * locks the delete waits until the save commits; without them it completes
     * mid-save and the save then updates zero rows yet still reports success.
     */
    public function test_concurrent_delete_waits_for_in_flight_save(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $preBoundaryIds = DB::table('boundaries')->pluck('id')->all();
        $fixture = null;
        $dir = storage_path('framework/testing/map-boundary-save-delete-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $fixture = $this->createFixture(withBoundary: true);
            $savePrefix = $dir.'/save';

            $saveProcess = $this->startProcess(self::SAVE_WITH_UPDATING_BARRIER, [
                $fixture['unit']->id,
                $fixture['user']->id,
                $this->makePolygonGeoJson(49.0, 37.0),
                $savePrefix,
            ]);
            $processes[] = $saveProcess;

            $this->awaitFile($savePrefix.'.paused', 'save updating-event pause');

            $deleteDone = $dir.'/delete-done';
            $deletePid = $dir.'/delete-pid';
            $deleteProcess = $this->startProcess(self::PLAIN_DELETE, [
                $fixture['unit']->id,
                $fixture['user']->id,
                $deleteDone,
                $deletePid,
            ]);
            $processes[] = $deleteProcess;

            $this->awaitFile($deletePid, 'delete child pid');
            $deleteBlocked = $this->awaitCompletionOrLock($deleteDone, $deletePid, $deleteProcess);

            touch($savePrefix.'.proceed');

            $saveResult = $saveProcess->wait();
            $this->assertSame(0, $saveResult->exitCode(), 'Save child failed: '.$saveResult->errorOutput());
            $this->assertSame('success', trim($saveResult->output()), 'Save child did not report success.');

            $deleteResult = $deleteProcess->wait();
            $this->assertSame(0, $deleteResult->exitCode(), 'Delete child failed: '.$deleteResult->errorOutput());
            $this->assertSame('success', trim($deleteResult->output()), 'Delete child did not report success.');

            $this->assertTrue(
                $deleteBlocked,
                'The concurrent delete completed while the save transaction still held its row locks.',
            );

            $freshUnit = $fixture['unit']->fresh();
            $remaining = DB::table('boundaries')->whereNotIn('id', $preBoundaryIds)->limit(3)->get();

            $this->assertNotNull($freshUnit, 'The unit was cascade-deleted by the boundary delete.');
            $this->assertNull($freshUnit->boundary_id);
            $this->assertSame(0, $remaining->count(), 'The delete done after the save must remove the boundary row.');
        } finally {
            foreach ($processes as $process) {
                $process->stop(1);
            }

            $this->cleanUpFixture($fixture, $preBoundaryIds, $emptyLookupTables);
            $this->removeDir($dir);
        }
    }

    /**
     * @var string
     */
    private const SAVE_WITH_CREATE_BARRIER = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$unitId = (int) $argv[2];
$userId = (int) $argv[3];
$geometry = $argv[4];
$ready = $argv[5];
$go = $argv[6];

$pid = (int) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;
file_put_contents($ready.'.pid', (string) $pid);

App\Models\Boundary::creating(function () use ($ready, $go): void {
    touch($ready);

    $deadline = microtime(true) + 30;
    while (! is_file($go) && microtime(true) < $deadline) {
        usleep(20_000);
    }

    if (! is_file($go)) {
        fwrite(STDERR, 'go marker timeout');

        exit(3);
    }
});

$user = App\Models\User::findOrFail($userId);
Livewire\Livewire::actingAs($user);
$component = Livewire\Livewire::test('units.map', ['id' => $unitId]);
$component->call('saveBoundary', $geometry);

$success = false;
foreach (array_column($component->effects['xjs'] ?? [], 'expression') as $expression) {
    if (! is_string($expression) || ! str_starts_with($expression, 'toast(')) {
        continue;
    }

    $inner = json_decode(substr($expression, strlen('toast('), -1), true);

    if (($inner['toast']['type'] ?? null) === 'success') {
        $success = true;
    }
}

echo $success ? 'success' : 'no-success';
PHP;

    /**
     * @var string
     */
    private const PLAIN_SAVE = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$unitId = (int) $argv[2];
$userId = (int) $argv[3];
$geometry = $argv[4];
$done = $argv[5];
$pidFile = $argv[6];

$pid = (int) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;
file_put_contents($pidFile, (string) $pid);

$user = App\Models\User::findOrFail($userId);
Livewire\Livewire::actingAs($user);
$component = Livewire\Livewire::test('units.map', ['id' => $unitId]);
$component->call('saveBoundary', $geometry);
file_put_contents($done, '1');

$success = false;
foreach (array_column($component->effects['xjs'] ?? [], 'expression') as $expression) {
    if (! is_string($expression) || ! str_starts_with($expression, 'toast(')) {
        continue;
    }

    $inner = json_decode(substr($expression, strlen('toast('), -1), true);

    if (($inner['toast']['type'] ?? null) === 'success') {
        $success = true;
    }
}

echo $success ? 'success' : 'no-success';
PHP;

    /**
     * @var string
     */
    private const DELETE_WITH_DELETING_BARRIER = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$unitId = (int) $argv[2];
$userId = (int) $argv[3];
$prefix = $argv[4];

$pid = (int) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;
file_put_contents($prefix.'.pid', (string) $pid);

App\Models\Boundary::deleting(function () use ($prefix): void {
    touch($prefix.'.paused');

    $deadline = microtime(true) + 30;
    while (! is_file($prefix.'.proceed') && microtime(true) < $deadline) {
        usleep(20_000);
    }

    if (! is_file($prefix.'.proceed')) {
        fwrite(STDERR, 'proceed marker timeout');

        exit(4);
    }
});

$user = App\Models\User::findOrFail($userId);
Livewire\Livewire::actingAs($user);
$component = Livewire\Livewire::test('units.map', ['id' => $unitId]);
$component->call('deleteBoundary');

$success = false;
foreach (array_column($component->effects['xjs'] ?? [], 'expression') as $expression) {
    if (! is_string($expression) || ! str_starts_with($expression, 'toast(')) {
        continue;
    }

    $inner = json_decode(substr($expression, strlen('toast('), -1), true);

    if (($inner['toast']['type'] ?? null) === 'success') {
        $success = true;
    }
}

echo $success ? 'success' : 'no-success';
PHP;

    /**
     * @var string
     */
    private const SAVE_WITH_UPDATING_BARRIER = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$unitId = (int) $argv[2];
$userId = (int) $argv[3];
$geometry = $argv[4];
$prefix = $argv[5];

$pid = (int) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;
file_put_contents($prefix.'.pid', (string) $pid);

$armed = true;
App\Models\Boundary::updating(function () use ($prefix, &$armed): void {
    if (! $armed) {
        return;
    }

    $armed = false;
    touch($prefix.'.paused');

    $deadline = microtime(true) + 30;
    while (! is_file($prefix.'.proceed') && microtime(true) < $deadline) {
        usleep(20_000);
    }

    if (! is_file($prefix.'.proceed')) {
        fwrite(STDERR, 'proceed marker timeout');

        exit(4);
    }
});

$user = App\Models\User::findOrFail($userId);
Livewire\Livewire::actingAs($user);
$component = Livewire\Livewire::test('units.map', ['id' => $unitId]);
$component->call('saveBoundary', $geometry);

$success = false;
foreach (array_column($component->effects['xjs'] ?? [], 'expression') as $expression) {
    if (! is_string($expression) || ! str_starts_with($expression, 'toast(')) {
        continue;
    }

    $inner = json_decode(substr($expression, strlen('toast('), -1), true);

    if (($inner['toast']['type'] ?? null) === 'success') {
        $success = true;
    }
}

echo $success ? 'success' : 'no-success';
PHP;

    /**
     * @var string
     */
    private const PLAIN_DELETE = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$unitId = (int) $argv[2];
$userId = (int) $argv[3];
$done = $argv[4];
$pidFile = $argv[5];

$pid = (int) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;
file_put_contents($pidFile, (string) $pid);

$user = App\Models\User::findOrFail($userId);
Livewire\Livewire::actingAs($user);
$component = Livewire\Livewire::test('units.map', ['id' => $unitId]);
$component->call('deleteBoundary');
file_put_contents($done, '1');

$success = false;
foreach (array_column($component->effects['xjs'] ?? [], 'expression') as $expression) {
    if (! is_string($expression) || ! str_starts_with($expression, 'toast(')) {
        continue;
    }

    $inner = json_decode(substr($expression, strlen('toast('), -1), true);

    if (($inner['toast']['type'] ?? null) === 'success') {
        $success = true;
    }
}

echo $success ? 'success' : 'no-success';
PHP;

    /**
     * @return array{user: User, unit: Unit, permissionId: int, permissionCreated: bool}
     */
    private function createFixture(bool $withBoundary = false): array
    {
        $permission = Permission::where('name', 'organization')->where('guard_name', 'web')->first();
        $permissionCreated = false;

        if (! $permission) {
            $permission = Permission::create(['name' => 'organization', 'guard_name' => 'web']);
            $permissionCreated = true;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);

        if ($withBoundary) {
            $feature = json_decode($this->makePolygonGeoJson(), true);
            $geometry = json_encode($feature['geometry']);

            $boundary = Boundary::create([
                'boundary' => DB::raw("ST_GeomFromGeoJSON('".$geometry."')"),
            ]);
            $unit->update(['boundary_id' => $boundary->id]);
        }

        return [
            'user' => $user,
            'unit' => $unit,
            'permissionId' => (int) $permission->id,
            'permissionCreated' => $permissionCreated,
        ];
    }

    private function makePolygonGeoJson(float $lng = 48.0, float $lat = 36.0): string
    {
        return json_encode([
            'type' => 'Feature',
            'properties' => (object) [],
            'geometry' => [
                'type' => 'Polygon',
                'coordinates' => [[
                    [$lng, $lat],
                    [$lng + 0.1, $lat],
                    [$lng + 0.1, $lat + 0.1],
                    [$lng, $lat + 0.1],
                    [$lng, $lat],
                ]],
            ],
        ]);
    }

    /**
     * @param  list<int|string>  $args
     */
    private function startProcess(string $script, array $args): InvokedProcess
    {
        return Process::env($this->childEnvironment())
            ->path(base_path())
            ->timeout(60)
            ->start([
                PHP_BINARY,
                '-r',
                $script,
                base_path(),
                ...array_map(static fn (int|string $arg): string => (string) $arg, $args),
            ]);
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
            'SESSION_DRIVER' => 'array',
        ];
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
     * Wait until the child either finishes its action (writes `$done`) or is
     * parked on a row lock. Returns true only in the parked case.
     */
    private function awaitCompletionOrLock(string $done, string $pidFile, InvokedProcess $process): bool
    {
        $deadline = microtime(true) + 30;
        $pid = (int) file_get_contents($pidFile);

        while (microtime(true) < $deadline) {
            if (is_file($done)) {
                return false;
            }

            if ($this->isBackendLocked($pid)) {
                return true;
            }

            if (! $process->running()) {
                return false;
            }

            usleep(20_000);
        }

        $this->fail('Timed out waiting for the child to complete or block on a row lock.');
    }

    private function isBackendLocked(int $pid): bool
    {
        return (bool) DB::selectOne(
            'select exists(select 1 from pg_stat_activity where pid = ? and wait_event_type = ?) as blocked',
            [$pid, 'Lock'],
        )->blocked;
    }

    /**
     * @return list<string>
     */
    private function emptyLookupTables(): array
    {
        return array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));
    }

    /**
     * @param  array{user: User, unit: Unit, permissionId: int, permissionCreated: bool}|null  $fixture
     * @param  list<int>  $preBoundaryIds
     * @param  list<string>  $emptyLookupTables
     */
    private function cleanUpFixture(?array $fixture, array $preBoundaryIds, array $emptyLookupTables): void
    {
        if ($fixture !== null) {
            $unitId = $fixture['unit']->id;
            $userId = $fixture['user']->id;
            $nCode = $fixture['user']->n_code;

            DB::table('units')->where('id', $unitId)->update(['boundary_id' => null]);
            DB::table('user_units')->where('user_id', $userId)->delete();
            DB::table('model_has_permissions')
                ->where('model_type', User::class)
                ->where('model_id', $userId)
                ->delete();
            DB::table('model_has_roles')
                ->where('model_type', User::class)
                ->where('model_id', $userId)
                ->delete();
            DB::table('notifications')->where('user_id', $userId)->delete();

            User::withTrashed()->find($userId)?->forceDelete();
            Person::where('n_code', $nCode)->delete();
            DB::table('units')->where('id', $unitId)->delete();

            if ($preBoundaryIds === []) {
                DB::table('boundaries')->delete();
            } else {
                DB::table('boundaries')->whereNotIn('id', $preBoundaryIds)->delete();
            }

            if ($fixture['permissionCreated']) {
                DB::table('role_has_permissions')->where('permission_id', $fixture['permissionId'])->delete();
                DB::table('model_has_permissions')->where('permission_id', $fixture['permissionId'])->delete();
                DB::table('permissions')->where('id', $fixture['permissionId'])->delete();
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Session::forget('current_unit_id');
        }

        foreach ($emptyLookupTables as $table) {
            DB::table($table)->delete();
        }
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($dir);
    }
}
