<?php

namespace Tests\Feature;

use App\Models\Hardware;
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
 * #2274 (audit #2266 F-03): `hardwares.n_code` has no FK to `persons.n_code`.
 * Person deletion and hardware create/update therefore raced between the
 * exists/scope pre-check and the write: deleting a person while a hardware
 * write committed left an orphan row invisible to every scope.
 *
 * Both routes now serialize on a `FOR UPDATE` lock of the person row, and
 * re-check existence + organizational scope while holding that lock. These
 * tests run the real API and Livewire actions in child processes; the delete
 * side pauses immediately after its hardware pre-check (inside its transaction
 * in the fixed code), so the competing write either commits cleanly in the old
 * code (producing an orphan) or blocks on the person row in the new code.
 *
 * The fixture is committed (no wrapping transaction), so the class opts out of
 * transaction wrapping and cleans up after itself.
 */
class PersonHardwareConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    private const PERMISSIONS = ['manage_personnel', 'manage_hardware'];

    private const API_DELETE_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$nCode = (string) $argv[2];
$token = (string) $argv[3];
$pause = (string) $argv[4];

$armed = true;
Illuminate\Support\Facades\DB::listen(function ($query) use ($pause, &$armed): void {
    if (! $armed) {
        return;
    }

    $sql = strtolower(ltrim($query->sql));
    if (! str_starts_with($sql, 'select') || ! str_contains($sql, 'from "hardwares"')) {
        return;
    }

    $armed = false;
    touch($pause.'.paused');
    $deadline = microtime(true) + 30;
    while (! is_file($pause.'.proceed') && microtime(true) < $deadline) {
        usleep(20_000);
    }
    if (! is_file($pause.'.proceed')) {
        fwrite(STDERR, 'proceed timeout');

        exit(4);
    }
});

$request = Illuminate\Http\Request::create(
    '/api/persons/'.$nCode,
    'DELETE',
    [], [], [],
    [
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'HTTP_ACCEPT' => 'application/json',
    ]
);

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
echo $response->getStatusCode();
$kernel->terminate($request, $response);
PHP;

    private const LIVEWIRE_DELETE_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$personId = (int) $argv[2];
$actorId = (int) $argv[3];
$unitId = (int) $argv[4];
$pause = (string) $argv[5];

$armed = true;
Illuminate\Support\Facades\DB::listen(function ($query) use ($pause, &$armed): void {
    if (! $armed) {
        return;
    }

    $sql = strtolower(ltrim($query->sql));
    if (! str_starts_with($sql, 'select') || ! str_contains($sql, 'from "hardwares"')) {
        return;
    }

    $armed = false;
    touch($pause.'.paused');
    $deadline = microtime(true) + 30;
    while (! is_file($pause.'.proceed') && microtime(true) < $deadline) {
        usleep(20_000);
    }
    if (! is_file($pause.'.proceed')) {
        fwrite(STDERR, 'proceed timeout');

        exit(4);
    }
});

session(['current_unit_id' => $unitId]);
$actor = App\Models\User::findOrFail($actorId);
Livewire\Livewire::actingAs($actor);
Livewire\Livewire::test('kargozini.person')->call('delete', $personId);
echo 'ok';
PHP;

    private const API_CREATE_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$nCode = (string) $argv[2];
$token = (string) $argv[3];
$done = (string) $argv[4];

file_put_contents($done.'.pid', (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

$request = Illuminate\Http\Request::create(
    '/api/hardware',
    'POST',
    ['n_code' => $nCode, 'pc_name' => 'RACE_HW_API'],
    [], [],
    [
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'HTTP_ACCEPT' => 'application/json',
    ]
);

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
echo $response->getStatusCode();
$kernel->terminate($request, $response);
touch($done.'.done');
PHP;

    private const LIVEWIRE_CREATE_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$nCode = (string) $argv[2];
$actorId = (int) $argv[3];
$unitId = (int) $argv[4];
$done = (string) $argv[5];

file_put_contents($done.'.pid', (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

session(['current_unit_id' => $unitId]);
$actor = App\Models\User::findOrFail($actorId);
Livewire\Livewire::actingAs($actor);
Livewire\Livewire::test('hardware.index')
    ->call('startCreate')
    ->set('n_code', $nCode)
    ->set('pc_name', 'RACE_HW_LIVEWIRE')
    ->call('createHardware');
echo 'ok';
touch($done.'.done');
PHP;

    private const API_UPDATE_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$hardwareId = (int) $argv[2];
$nCode = (string) $argv[3];
$token = (string) $argv[4];
$done = (string) $argv[5];

file_put_contents($done.'.pid', (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

$request = Illuminate\Http\Request::create(
    '/api/hardware/'.$hardwareId,
    'PUT',
    ['n_code' => $nCode],
    [], [],
    [
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'HTTP_ACCEPT' => 'application/json',
    ]
);

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
echo $response->getStatusCode();
$kernel->terminate($request, $response);
touch($done.'.done');
PHP;

    public function test_api_person_delete_racing_hardware_create_leaves_no_orphan_hardware(): void
    {
        $fixture = $this->createFixture();
        $dir = $this->makeDir('api-create-race');
        $processes = [];

        try {
            $delete = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::API_DELETE_CHILD, base_path(), $fixture['target']->n_code, $fixture['token'], $dir.'/delete',
            ]);
            $processes[] = $delete;

            $this->awaitFile($dir.'/delete.paused', 'person delete pre-check pause');

            $create = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::API_CREATE_CHILD, base_path(), $fixture['target']->n_code, $fixture['token'], $dir.'/create',
            ]);
            $processes[] = $create;

            $this->awaitDoneOrWaitingOn($dir.'/create', 'persons');

            touch($dir.'/delete.proceed');

            $deleteResult = $delete->wait();
            $createResult = $create->wait();

            $this->assertSame(0, $deleteResult->exitCode(), 'Delete child failed: '.$deleteResult->errorOutput());
            $this->assertSame(0, $createResult->exitCode(), 'Create child failed: '.$createResult->errorOutput());
            $this->assertSame('200', trim($deleteResult->output()));
            $this->assertNotSame('201', trim($createResult->output()), 'Hardware create must not commit for a deleted person.');

            $this->assertSame(0, $this->orphanHardwareCount($fixture['target']->n_code));
            $this->assertSame(0, Hardware::where('n_code', $fixture['target']->n_code)->count());
        } finally {
            $this->stopProcesses($processes);
            $this->cleanUp($fixture);
            $this->removeDir($dir);
        }
    }

    public function test_livewire_person_delete_racing_hardware_create_leaves_no_orphan_hardware(): void
    {
        $fixture = $this->createFixture();
        $dir = $this->makeDir('livewire-create-race');
        $processes = [];

        try {
            $delete = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::LIVEWIRE_DELETE_CHILD, base_path(), $fixture['target']->id, $fixture['user']->id, $fixture['unit']->id, $dir.'/delete',
            ]);
            $processes[] = $delete;

            $this->awaitFile($dir.'/delete.paused', 'Livewire person delete pre-check pause');

            $create = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::LIVEWIRE_CREATE_CHILD, base_path(), $fixture['target']->n_code, $fixture['user']->id, $fixture['unit']->id, $dir.'/create',
            ]);
            $processes[] = $create;

            $this->awaitDoneOrWaitingOn($dir.'/create', 'persons');

            touch($dir.'/delete.proceed');

            $deleteResult = $delete->wait();
            $createResult = $create->wait();

            $this->assertSame(0, $deleteResult->exitCode(), 'Livewire delete child failed: '.$deleteResult->errorOutput());
            $this->assertSame(0, $createResult->exitCode(), 'Livewire create child failed: '.$createResult->errorOutput());
            $this->assertSame('ok', trim($deleteResult->output()));
            $this->assertSame('ok', trim($createResult->output()));

            $this->assertSame(0, $this->orphanHardwareCount($fixture['target']->n_code));
            $this->assertSame(0, Hardware::where('n_code', $fixture['target']->n_code)->count());
        } finally {
            $this->stopProcesses($processes);
            $this->cleanUp($fixture);
            $this->removeDir($dir);
        }
    }

    public function test_api_hardware_update_racing_person_delete_leaves_no_orphan_hardware(): void
    {
        $fixture = $this->createFixture();
        $hardware = Hardware::create([
            'n_code' => $fixture['actorPerson']->n_code,
            'pc_name' => 'RACE_UPDATE_TARGET',
            'shutdown' => false,
            'mark' => false,
        ]);
        $dir = $this->makeDir('api-update-race');
        $processes = [];

        try {
            $delete = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::API_DELETE_CHILD, base_path(), $fixture['target']->n_code, $fixture['token'], $dir.'/delete',
            ]);
            $processes[] = $delete;

            $this->awaitFile($dir.'/delete.paused', 'person delete pre-check pause');

            $update = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::API_UPDATE_CHILD, base_path(), (string) $hardware->id, $fixture['target']->n_code, $fixture['token'], $dir.'/update',
            ]);
            $processes[] = $update;

            $this->awaitDoneOrWaitingOn($dir.'/update', 'persons');

            touch($dir.'/delete.proceed');

            $deleteResult = $delete->wait();
            $updateResult = $update->wait();

            $this->assertSame(0, $deleteResult->exitCode(), 'Delete child failed: '.$deleteResult->errorOutput());
            $this->assertSame(0, $updateResult->exitCode(), 'Update child failed: '.$updateResult->errorOutput());
            $this->assertSame('200', trim($deleteResult->output()));
            $this->assertNotSame('200', trim($updateResult->output()), 'Hardware update must not commit against a deleted person.');

            $this->assertSame(0, $this->orphanHardwareCount($fixture['target']->n_code));
            $this->assertSame(0, Hardware::where('n_code', $fixture['target']->n_code)->count());
        } finally {
            $this->stopProcesses($processes);
            $this->cleanUp($fixture, [$hardware->id]);
            $this->removeDir($dir);
        }
    }

    /**
     * @return array{unit: Unit, user: User, actorPerson: Person, target: Person, token: string, emptyLookupTables: list<string>, permissionIds: list<int>}
     */
    private function createFixture(): array
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $permissionIds = [];
        foreach (self::PERMISSIONS as $name) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $permissionIds[] = (int) $permission->id;
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $unit = Unit::factory()->create();
        $actorPerson = Person::factory()->create(['u_id' => $unit->id]);
        $target = Person::factory()->create(['u_id' => $unit->id]);
        $user = User::factory()->create(['n_code' => $actorPerson->n_code]);
        $user->givePermissionTo(self::PERMISSIONS);
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        $token = $user->createToken('race', ['persons:read', 'persons:write', 'hardware:read', 'hardware:write'])->plainTextToken;

        return [
            'unit' => $unit,
            'user' => $user,
            'actorPerson' => $actorPerson,
            'target' => $target,
            'token' => $token,
            'emptyLookupTables' => $emptyLookupTables,
            'permissionIds' => $permissionIds,
        ];
    }

    private function orphanHardwareCount(string $nCode): int
    {
        return DB::table('hardwares as h')
            ->leftJoin('persons as p', 'p.n_code', '=', 'h.n_code')
            ->where('h.n_code', $nCode)
            ->whereNull('p.id')
            ->count();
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

    private function makeDir(string $label): string
    {
        $dir = storage_path('framework/testing/person-hardware-'.$label.'-'.Str::random(12));
        mkdir($dir, 0777, true);

        return $dir;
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
     * Wait until the competing write either finished (old code: no lock) or
     * parked on the person row lock (fixed code). No fixed sleep decides the
     * interleaving.
     */
    private function awaitDoneOrWaitingOn(string $prefix, string $relation): void
    {
        $done = $prefix.'.done';
        $pidFile = $prefix.'.pid';
        $deadline = microtime(true) + 30;

        while (microtime(true) <= $deadline) {
            if (is_file($done)) {
                return;
            }

            if (is_file($pidFile)) {
                $pid = (int) file_get_contents($pidFile);
                // A SELECT ... FOR UPDATE waiter can park on the holder's
                // transaction id rather than a relation lock, so any ungranted
                // lock for this child proves it reached the person-row lock.
                $waiting = (int) DB::selectOne(
                    'select count(*) as c from pg_locks where pid = ? and granted = false',
                    [$pid],
                )->c;

                if ($waiting > 0) {
                    return;
                }
            }

            usleep(20_000);
        }

        $this->fail("Child {$prefix} neither finished nor blocked on {$relation}.");
    }

    /**
     * @param  list<InvokedProcess>  $processes
     */
    private function stopProcesses(array $processes): void
    {
        foreach ($processes as $process) {
            if ($process->running()) {
                $process->stop(1);
            }
        }
    }

    /**
     * @param  list<int>  $extraHardwareIds
     */
    private function cleanUp(array $fixture, array $extraHardwareIds = []): void
    {
        $nCodes = [$fixture['actorPerson']->n_code, $fixture['target']->n_code];
        $hardwareIds = Hardware::whereIn('n_code', $nCodes)->pluck('id')->all();
        $hardwareIds = array_values(array_unique(array_merge($hardwareIds, $extraHardwareIds)));

        if ($hardwareIds !== []) {
            DB::table('hardware_audits')->whereIn('hardware_id', $hardwareIds)->delete();
            DB::table('hardwares')->whereIn('id', $hardwareIds)->delete();
        }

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

        Person::whereIn('id', [$fixture['actorPerson']->id, $fixture['target']->id])->delete();
        $fixture['unit']->delete();

        foreach ($fixture['permissionIds'] as $permissionId) {
            DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('model_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ($fixture['emptyLookupTables'] as $table) {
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
