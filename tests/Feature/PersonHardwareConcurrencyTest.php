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
use Illuminate\Support\Facades\Storage;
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

    private const API_AUDIT_ROLLBACK_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$hardwareId = (int) $argv[2];
$auditId = (int) $argv[3];
$token = (string) $argv[4];
$done = (string) $argv[5];

file_put_contents($done.'.pid', (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

$request = Illuminate\Http\Request::create(
    '/api/hardware/'.$hardwareId.'/audits/'.$auditId.'/rollback',
    'POST',
    ['field' => 'n_code'],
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

    private const API_DELETE_HARDWARE_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$hardwareId = (int) $argv[2];
$token = (string) $argv[3];
$done = (string) $argv[4];

file_put_contents($done.'.pid', (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

$request = Illuminate\Http\Request::create(
    '/api/hardware/'.$hardwareId,
    'DELETE',
    [], [], [],
    [
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'HTTP_ACCEPT' => 'application/json',
    ]
);

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
echo $response->getStatusCode(), "\n", $response->getContent();
$kernel->terminate($request, $response);
touch($done.'.done');
PHP;

    private const API_AUDIT_ROLLBACK_FIELD_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$hardwareId = (int) $argv[2];
$auditId = (int) $argv[3];
$token = (string) $argv[4];
$field = (string) $argv[5];
$done = (string) $argv[6];

file_put_contents($done.'.pid', (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

$request = Illuminate\Http\Request::create(
    '/api/hardware/'.$hardwareId.'/audits/'.$auditId.'/rollback',
    'POST',
    ['field' => $field],
    [], [],
    [
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'HTTP_ACCEPT' => 'application/json',
    ]
);

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
echo $response->getStatusCode(), "\n", $response->getContent();
$kernel->terminate($request, $response);
touch($done.'.done');
PHP;

    private const PERSON_TRANSFER_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$nCode = (string) $argv[2];
$unitId = (int) $argv[3];
$pause = (string) $argv[4];

$db = Illuminate\Support\Facades\DB::connection();
$db->beginTransaction();
$db->table('persons')->where('n_code', $nCode)->lockForUpdate()->first();
$db->table('persons')->where('n_code', $nCode)->update(['u_id' => $unitId]);
touch($pause.'.paused');
$deadline = microtime(true) + 30;
while (! is_file($pause.'.proceed') && microtime(true) < $deadline) {
    usleep(20_000);
}
if (! is_file($pause.'.proceed')) {
    fwrite(STDERR, 'proceed timeout');
    exit(4);
}
$db->commit();
echo 'ok';
PHP;

    private const LIVEWIRE_AUDIT_ROLLBACK_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$hardwareId = (int) $argv[2];
$auditId = (int) $argv[3];
$actorId = (int) $argv[4];
$unitId = (int) $argv[5];
$done = (string) $argv[6];

file_put_contents($done.'.pid', (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

session(['current_unit_id' => $unitId]);
$actor = App\Models\User::findOrFail($actorId);
Livewire\Livewire::actingAs($actor);
Livewire\Livewire::test('hardware.index')
    ->call('loadHistory', $hardwareId)
    ->call('rollbackHistoryField', $auditId, 'n_code');
echo 'ok';
touch($done.'.done');
PHP;

    private const API_RESTORE_RECORD_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$auditId = (int) $argv[2];
$token = (string) $argv[3];
$done = (string) $argv[4];

file_put_contents($done.'.pid', (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

$request = Illuminate\Http\Request::create(
    '/api/hardware/audits/'.$auditId.'/restore-record',
    'POST',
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
touch($done.'.done');
PHP;

    private const LIVEWIRE_RESTORE_RECORD_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$auditId = (int) $argv[2];
$actorId = (int) $argv[3];
$unitId = (int) $argv[4];
$done = (string) $argv[5];

file_put_contents($done.'.pid', (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

session(['current_unit_id' => $unitId]);
$actor = App\Models\User::findOrFail($actorId);
Livewire\Livewire::actingAs($actor);
Livewire\Livewire::test('hardware.index')->call('restoreRecord', $auditId);
echo 'ok';
touch($done.'.done');
PHP;

    private const IMPORT_HARDWARE_JOB_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$path = (string) $argv[2];
$action = (string) $argv[3];
$unitId = (int) $argv[4];
$userId = (int) $argv[5];
$done = (string) $argv[6];

file_put_contents($done.'.pid', (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

$job = new App\Jobs\ImportHardwareJob(
    path: $path,
    compareKey: 'pc_name',
    selectedActions: ['row_2' => $action],
    accessibleUnitIds: [$unitId],
    userId: $userId,
    source: 'import',
);

try {
    $job->handle();
    echo 'ok';
} catch (Throwable $e) {
    echo 'rejected';
}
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

    public function test_api_audit_n_code_rollback_racing_person_delete_leaves_no_orphan_hardware(): void
    {
        $fixture = $this->createFixture();
        $hardware = Hardware::create([
            'n_code' => $fixture['target']->n_code,
            'pc_name' => 'RACE_ROLLBACK_TARGET',
            'shutdown' => false,
            'mark' => false,
        ]);
        $hardware->update(['n_code' => $fixture['actorPerson']->n_code]);
        $audit = HardwareAudit::where('hardware_id', $hardware->id)
            ->where('action', 'updated')
            ->latest('id')
            ->firstOrFail();
        $dir = $this->makeDir('api-rollback-race');
        $processes = [];

        try {
            $delete = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::API_DELETE_CHILD, base_path(), $fixture['target']->n_code, $fixture['token'], $dir.'/delete',
            ]);
            $processes[] = $delete;

            $this->awaitFile($dir.'/delete.paused', 'person delete pre-check pause');

            $rollback = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::API_AUDIT_ROLLBACK_CHILD, base_path(), (string) $hardware->id, (string) $audit->id, $fixture['token'], $dir.'/rollback',
            ]);
            $processes[] = $rollback;

            $this->awaitDoneOrWaitingOn($dir.'/rollback', 'persons');

            touch($dir.'/delete.proceed');

            $deleteResult = $delete->wait();
            $rollbackResult = $rollback->wait();

            $this->assertSame(0, $deleteResult->exitCode(), 'Delete child failed: '.$deleteResult->errorOutput());
            $this->assertSame(0, $rollbackResult->exitCode(), 'Rollback child failed: '.$rollbackResult->errorOutput());
            $this->assertSame('200', trim($deleteResult->output()));
            $this->assertSame('422', trim($rollbackResult->output()), 'Audit rollback must refuse a deleted destination person.');

            $this->assertSame(0, $this->orphanHardwareCount($fixture['target']->n_code));
            $this->assertSame($fixture['actorPerson']->n_code, $hardware->fresh()->n_code);
        } finally {
            $this->stopProcesses($processes);
            $this->cleanUp($fixture, [$hardware->id]);
            $this->removeDir($dir);
        }
    }

    public function test_livewire_audit_n_code_rollback_racing_person_delete_leaves_no_orphan_hardware(): void
    {
        $fixture = $this->createFixture();
        $hardware = Hardware::create([
            'n_code' => $fixture['target']->n_code,
            'pc_name' => 'RACE_LW_ROLLBACK_TARGET',
            'shutdown' => false,
            'mark' => false,
        ]);
        $hardware->update(['n_code' => $fixture['actorPerson']->n_code]);
        $audit = HardwareAudit::where('hardware_id', $hardware->id)
            ->where('action', 'updated')
            ->latest('id')
            ->firstOrFail();
        $dir = $this->makeDir('livewire-rollback-race');
        $processes = [];

        try {
            $delete = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::LIVEWIRE_DELETE_CHILD, base_path(), (string) $fixture['target']->id, (string) $fixture['user']->id, (string) $fixture['unit']->id, $dir.'/delete',
            ]);
            $processes[] = $delete;

            $this->awaitFile($dir.'/delete.paused', 'Livewire person delete pre-check pause');

            $rollback = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::LIVEWIRE_AUDIT_ROLLBACK_CHILD, base_path(), (string) $hardware->id, (string) $audit->id, (string) $fixture['user']->id, (string) $fixture['unit']->id, $dir.'/rollback',
            ]);
            $processes[] = $rollback;

            $this->awaitDoneOrWaitingOn($dir.'/rollback', 'persons');

            touch($dir.'/delete.proceed');

            $deleteResult = $delete->wait();
            $rollbackResult = $rollback->wait();

            $this->assertSame(0, $deleteResult->exitCode(), 'Livewire delete child failed: '.$deleteResult->errorOutput());
            $this->assertSame(0, $rollbackResult->exitCode(), 'Livewire rollback child failed: '.$rollbackResult->errorOutput());
            $this->assertSame('ok', trim($deleteResult->output()));
            $this->assertSame('ok', trim($rollbackResult->output()));

            $this->assertSame(0, $this->orphanHardwareCount($fixture['target']->n_code));
            $this->assertSame($fixture['actorPerson']->n_code, $hardware->fresh()->n_code);
        } finally {
            $this->stopProcesses($processes);
            $this->cleanUp($fixture, [$hardware->id]);
            $this->removeDir($dir);
        }
    }

    public function test_api_restore_record_racing_person_delete_leaves_no_orphan_hardware(): void
    {
        $fixture = $this->createFixture();
        $hardware = Hardware::create([
            'n_code' => $fixture['target']->n_code,
            'pc_name' => 'RACE_RESTORE_TARGET',
            'shutdown' => false,
            'mark' => false,
        ]);
        $hardwareId = $hardware->id;
        $audit = HardwareAudit::where('hardware_id', $hardwareId)
            ->where('action', 'created')
            ->firstOrFail();
        $hardware->delete();
        $dir = $this->makeDir('api-restore-race');
        $processes = [];

        try {
            $delete = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::API_DELETE_CHILD, base_path(), $fixture['target']->n_code, $fixture['token'], $dir.'/delete',
            ]);
            $processes[] = $delete;

            $this->awaitFile($dir.'/delete.paused', 'person delete pre-check pause');

            $restore = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::API_RESTORE_RECORD_CHILD, base_path(), (string) $audit->id, $fixture['token'], $dir.'/restore',
            ]);
            $processes[] = $restore;

            $this->awaitDoneOrWaitingOn($dir.'/restore', 'persons');

            touch($dir.'/delete.proceed');

            $deleteResult = $delete->wait();
            $restoreResult = $restore->wait();

            $this->assertSame(0, $deleteResult->exitCode(), 'Delete child failed: '.$deleteResult->errorOutput());
            $this->assertSame(0, $restoreResult->exitCode(), 'Restore child failed: '.$restoreResult->errorOutput());
            $this->assertSame('200', trim($deleteResult->output()));
            $this->assertNotSame('200', trim($restoreResult->output()), 'Restore must not commit against a deleted person.');

            $this->assertSame(0, $this->orphanHardwareCount($fixture['target']->n_code));
            $this->assertFalse(Hardware::whereKey($hardwareId)->exists());
        } finally {
            $this->stopProcesses($processes);
            $this->cleanUp($fixture, [$hardwareId]);
            $this->removeDir($dir);
        }
    }

    public function test_livewire_restore_record_racing_person_delete_leaves_no_orphan_hardware(): void
    {
        $fixture = $this->createFixture();
        $hardware = Hardware::create([
            'n_code' => $fixture['target']->n_code,
            'pc_name' => 'RACE_LW_RESTORE_TARGET',
            'shutdown' => false,
            'mark' => false,
        ]);
        $hardwareId = $hardware->id;
        $audit = HardwareAudit::where('hardware_id', $hardwareId)
            ->where('action', 'created')
            ->firstOrFail();
        $hardware->delete();
        $dir = $this->makeDir('livewire-restore-race');
        $processes = [];

        try {
            $delete = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::LIVEWIRE_DELETE_CHILD, base_path(), (string) $fixture['target']->id, (string) $fixture['user']->id, (string) $fixture['unit']->id, $dir.'/delete',
            ]);
            $processes[] = $delete;

            $this->awaitFile($dir.'/delete.paused', 'Livewire person delete pre-check pause');

            $restore = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::LIVEWIRE_RESTORE_RECORD_CHILD, base_path(), (string) $audit->id, (string) $fixture['user']->id, (string) $fixture['unit']->id, $dir.'/restore',
            ]);
            $processes[] = $restore;

            $this->awaitDoneOrWaitingOn($dir.'/restore', 'persons');

            touch($dir.'/delete.proceed');

            $deleteResult = $delete->wait();
            $restoreResult = $restore->wait();

            $this->assertSame(0, $deleteResult->exitCode(), 'Livewire delete child failed: '.$deleteResult->errorOutput());
            $this->assertSame(0, $restoreResult->exitCode(), 'Livewire restore child failed: '.$restoreResult->errorOutput());
            $this->assertSame('ok', trim($deleteResult->output()));
            $this->assertSame('ok', trim($restoreResult->output()));

            $this->assertSame(0, $this->orphanHardwareCount($fixture['target']->n_code));
            $this->assertFalse(Hardware::whereKey($hardwareId)->exists());
        } finally {
            $this->stopProcesses($processes);
            $this->cleanUp($fixture, [$hardwareId]);
            $this->removeDir($dir);
        }
    }

    public function test_hardware_import_create_racing_person_delete_leaves_no_orphan_hardware(): void
    {
        $fixture = $this->createFixture();
        $path = 'imports/race-create-'.Str::random(10).'.csv';
        Storage::disk('local')->put($path, $this->hardwareImportCsv($fixture['target']->n_code, 'RACE_IMPORT_CREATE'));
        $dir = $this->makeDir('import-create-race');
        $processes = [];

        try {
            $delete = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::API_DELETE_CHILD, base_path(), $fixture['target']->n_code, $fixture['token'], $dir.'/delete',
            ]);
            $processes[] = $delete;

            $this->awaitFile($dir.'/delete.paused', 'person delete pre-check pause');

            $import = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::IMPORT_HARDWARE_JOB_CHILD, base_path(), $path, 'create', (string) $fixture['unit']->id, (string) $fixture['user']->id, $dir.'/import',
            ]);
            $processes[] = $import;

            $this->awaitDoneOrWaitingOn($dir.'/import', 'persons');

            touch($dir.'/delete.proceed');

            $deleteResult = $delete->wait();
            $importResult = $import->wait();

            $this->assertSame(0, $deleteResult->exitCode(), 'Delete child failed: '.$deleteResult->errorOutput());
            $this->assertSame(0, $importResult->exitCode(), 'Import child failed: '.$importResult->errorOutput());
            $this->assertSame('200', trim($deleteResult->output()));
            $this->assertSame('rejected', trim($importResult->output()), 'Import must not commit hardware against a deleted person.');

            $this->assertSame(0, $this->orphanHardwareCount($fixture['target']->n_code));
            $this->assertSame(0, Hardware::where('pc_name', 'RACE_IMPORT_CREATE')->count());
        } finally {
            $this->stopProcesses($processes);
            Storage::disk('local')->delete($path);
            $this->cleanUp($fixture);
            $this->removeDir($dir);
        }
    }

    public function test_hardware_import_update_racing_person_delete_leaves_no_orphan_hardware(): void
    {
        $fixture = $this->createFixture();
        $hardware = Hardware::create([
            'n_code' => $fixture['actorPerson']->n_code,
            'pc_name' => 'RACE_IMPORT_UPDATE',
            'shutdown' => false,
            'mark' => false,
        ]);
        $path = 'imports/race-update-'.Str::random(10).'.csv';
        Storage::disk('local')->put($path, $this->hardwareImportCsv($fixture['target']->n_code, 'RACE_IMPORT_UPDATE'));
        $dir = $this->makeDir('import-update-race');
        $processes = [];

        try {
            $delete = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::API_DELETE_CHILD, base_path(), $fixture['target']->n_code, $fixture['token'], $dir.'/delete',
            ]);
            $processes[] = $delete;

            $this->awaitFile($dir.'/delete.paused', 'person delete pre-check pause');

            $import = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::IMPORT_HARDWARE_JOB_CHILD, base_path(), $path, 'update', (string) $fixture['unit']->id, (string) $fixture['user']->id, $dir.'/import',
            ]);
            $processes[] = $import;

            $this->awaitDoneOrWaitingOn($dir.'/import', 'persons');

            touch($dir.'/delete.proceed');

            $deleteResult = $delete->wait();
            $importResult = $import->wait();

            $this->assertSame(0, $deleteResult->exitCode(), 'Delete child failed: '.$deleteResult->errorOutput());
            $this->assertSame(0, $importResult->exitCode(), 'Import child failed: '.$importResult->errorOutput());
            $this->assertSame('200', trim($deleteResult->output()));
            $this->assertSame('rejected', trim($importResult->output()), 'Import update must not commit hardware against a deleted person.');

            $this->assertSame(0, $this->orphanHardwareCount($fixture['target']->n_code));
            $this->assertSame($fixture['actorPerson']->n_code, $hardware->fresh()->n_code);
        } finally {
            $this->stopProcesses($processes);
            Storage::disk('local')->delete($path);
            $this->cleanUp($fixture, [$hardware->id]);
            $this->removeDir($dir);
        }
    }

    public function test_api_hardware_destroy_racing_person_transfer_is_refused(): void
    {
        $fixture = $this->createFixture();
        $otherUnit = Unit::factory()->create();
        $hardware = Hardware::create([
            'n_code' => $fixture['target']->n_code,
            'pc_name' => 'RACE_DESTROY_TARGET',
            'shutdown' => false,
            'mark' => false,
        ]);
        $hardwareId = $hardware->id;
        $dir = $this->makeDir('api-destroy-race');
        $processes = [];

        try {
            $transfer = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::PERSON_TRANSFER_CHILD, base_path(), $fixture['target']->n_code, (string) $otherUnit->id, $dir.'/transfer',
            ]);
            $processes[] = $transfer;

            $this->awaitFile($dir.'/transfer.paused', 'person transfer pause');

            $delete = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::API_DELETE_HARDWARE_CHILD, base_path(), (string) $hardwareId, $fixture['token'], $dir.'/delete',
            ]);
            $processes[] = $delete;

            $this->awaitDoneOrWaitingOn($dir.'/delete', 'persons');

            touch($dir.'/transfer.proceed');

            $transferResult = $transfer->wait();
            $deleteResult = $delete->wait();

            $this->assertSame(0, $transferResult->exitCode(), 'Transfer child failed: '.$transferResult->errorOutput());
            $this->assertSame(0, $deleteResult->exitCode(), 'Delete child failed: '.$deleteResult->errorOutput());

            [$status, $body] = $this->childResponse($deleteResult->output());
            $this->assertSame('403', $status);
            $this->assertSame(['message' => 'Hardware record not accessible.'], $body);

            $this->assertDatabaseHas('hardwares', ['id' => $hardwareId, 'n_code' => $fixture['target']->n_code]);
            $this->assertSame(0, HardwareAudit::where('hardware_id', $hardwareId)->where('action', 'deleted')->count());
        } finally {
            $this->stopProcesses($processes);
            $this->cleanUp($fixture, [$hardwareId]);
            $otherUnit->delete();
            $this->removeDir($dir);
        }
    }

    public function test_api_hardware_destroy_succeeds_under_person_lock_contention(): void
    {
        $fixture = $this->createFixture();
        $hardware = Hardware::create([
            'n_code' => $fixture['target']->n_code,
            'pc_name' => 'RACE_DESTROY_CONTENTION',
            'shutdown' => false,
            'mark' => false,
        ]);
        $hardwareId = $hardware->id;
        $dir = $this->makeDir('api-destroy-contention');
        $processes = [];

        try {
            $transfer = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::PERSON_TRANSFER_CHILD, base_path(), $fixture['target']->n_code, (string) $fixture['unit']->id, $dir.'/transfer',
            ]);
            $processes[] = $transfer;

            $this->awaitFile($dir.'/transfer.paused', 'person lock pause');

            $delete = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::API_DELETE_HARDWARE_CHILD, base_path(), (string) $hardwareId, $fixture['token'], $dir.'/delete',
            ]);
            $processes[] = $delete;

            $this->awaitDoneOrWaitingOn($dir.'/delete', 'persons');

            touch($dir.'/transfer.proceed');

            $transferResult = $transfer->wait();
            $deleteResult = $delete->wait();

            $this->assertSame(0, $transferResult->exitCode(), 'Transfer child failed: '.$transferResult->errorOutput());
            $this->assertSame(0, $deleteResult->exitCode(), 'Delete child failed: '.$deleteResult->errorOutput());

            [$status, $body] = $this->childResponse($deleteResult->output());
            $this->assertSame('200', $status);
            $this->assertSame(['success' => true, 'message' => 'حذف شد'], $body);

            $this->assertFalse(Hardware::whereKey($hardwareId)->exists());
            $this->assertSame(1, HardwareAudit::where('hardware_id', $hardwareId)->where('action', 'deleted')->count());
        } finally {
            $this->stopProcesses($processes);
            $this->cleanUp($fixture, [$hardwareId]);
            $this->removeDir($dir);
        }
    }

    public function test_api_audit_rollback_non_n_code_racing_person_transfer_is_refused(): void
    {
        $fixture = $this->createFixture();
        $otherUnit = Unit::factory()->create();
        $hardware = Hardware::create([
            'n_code' => $fixture['target']->n_code,
            'pc_name' => 'RACE_PC_OLD',
            'shutdown' => false,
            'mark' => false,
        ]);
        $hardware->update(['pc_name' => 'RACE_PC_NEW']);
        $audit = HardwareAudit::where('hardware_id', $hardware->id)
            ->where('action', 'updated')
            ->latest('id')
            ->firstOrFail();
        $hardwareId = $hardware->id;
        $dir = $this->makeDir('api-rollback-field-race');
        $processes = [];

        try {
            $transfer = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::PERSON_TRANSFER_CHILD, base_path(), $fixture['target']->n_code, (string) $otherUnit->id, $dir.'/transfer',
            ]);
            $processes[] = $transfer;

            $this->awaitFile($dir.'/transfer.paused', 'person transfer pause');

            $rollback = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::API_AUDIT_ROLLBACK_FIELD_CHILD, base_path(), (string) $hardwareId, (string) $audit->id, $fixture['token'], 'pc_name', $dir.'/rollback',
            ]);
            $processes[] = $rollback;

            $this->awaitDoneOrWaitingOn($dir.'/rollback', 'persons');

            touch($dir.'/transfer.proceed');

            $transferResult = $transfer->wait();
            $rollbackResult = $rollback->wait();

            $this->assertSame(0, $transferResult->exitCode(), 'Transfer child failed: '.$transferResult->errorOutput());
            $this->assertSame(0, $rollbackResult->exitCode(), 'Rollback child failed: '.$rollbackResult->errorOutput());

            [$status, $body] = $this->childResponse($rollbackResult->output());
            $this->assertSame('403', $status);
            $this->assertSame(['message' => 'Hardware record not accessible.'], $body);

            $this->assertSame('RACE_PC_NEW', $hardware->fresh()->pc_name);
            $this->assertSame(0, HardwareAudit::where('hardware_id', $hardwareId)->where('action', 'rollback')->count());
        } finally {
            $this->stopProcesses($processes);
            $this->cleanUp($fixture, [$hardwareId]);
            $otherUnit->delete();
            $this->removeDir($dir);
        }
    }

    public function test_api_audit_n_code_rollback_racing_person_transfer_refuses_out_of_scope_current_owner(): void
    {
        $fixture = $this->createFixture();
        $otherUnit = Unit::factory()->create();
        $hardware = Hardware::create([
            'n_code' => $fixture['target']->n_code,
            'pc_name' => 'RACE_NCODE_TARGET',
            'shutdown' => false,
            'mark' => false,
        ]);
        $audit = HardwareAudit::create([
            'hardware_id' => $hardware->id,
            'user_id' => $fixture['user']->id,
            'action' => 'updated',
            'changes' => [[
                'field' => 'n_code',
                'old' => $fixture['actorPerson']->n_code,
                'new' => $fixture['target']->n_code,
            ]],
            'source' => 'api',
        ]);
        $hardwareId = $hardware->id;
        $dir = $this->makeDir('api-rollback-ncode-race');
        $processes = [];

        try {
            $transfer = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::PERSON_TRANSFER_CHILD, base_path(), $fixture['target']->n_code, (string) $otherUnit->id, $dir.'/transfer',
            ]);
            $processes[] = $transfer;

            $this->awaitFile($dir.'/transfer.paused', 'person transfer pause');

            $rollback = Process::env($this->childEnvironment())->path(base_path())->timeout(60)->start([
                PHP_BINARY, '-r', self::API_AUDIT_ROLLBACK_FIELD_CHILD, base_path(), (string) $hardwareId, (string) $audit->id, $fixture['token'], 'n_code', $dir.'/rollback',
            ]);
            $processes[] = $rollback;

            $this->awaitDoneOrWaitingOn($dir.'/rollback', 'persons');

            touch($dir.'/transfer.proceed');

            $transferResult = $transfer->wait();
            $rollbackResult = $rollback->wait();

            $this->assertSame(0, $transferResult->exitCode(), 'Transfer child failed: '.$transferResult->errorOutput());
            $this->assertSame(0, $rollbackResult->exitCode(), 'Rollback child failed: '.$rollbackResult->errorOutput());

            [$status, $body] = $this->childResponse($rollbackResult->output());
            $this->assertSame('403', $status);
            $this->assertSame(['message' => 'Hardware record not accessible.'], $body);

            $this->assertSame($fixture['target']->n_code, $hardware->fresh()->n_code);
            $this->assertSame(0, HardwareAudit::where('hardware_id', $hardwareId)->where('action', 'rollback')->count());
        } finally {
            $this->stopProcesses($processes);
            $this->cleanUp($fixture, [$hardwareId]);
            $otherUnit->delete();
            $this->removeDir($dir);
        }
    }

    /**
     * @return array{0: string, 1: array<mixed>}
     */
    private function childResponse(string $output): array
    {
        $parts = explode("\n", trim($output), 2);
        $this->assertCount(2, $parts, 'Child did not emit status + body: '.$output);
        $decoded = json_decode($parts[1], true);
        $this->assertIsArray($decoded, 'Child body is not a JSON object: '.$parts[1]);

        return [trim($parts[0]), $decoded];
    }

    private function hardwareImportCsv(string $nCode, string $pcName): string
    {
        return "n_code\tpc_name\ttype\tos\tcpu\tram\thdd\tmac\n"
            ."{$nCode}\t{$pcName}\tpc\tWindows 11\tIntel i7\t16384\tSSD 512GB\t11:22:33:44:55:66\n";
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
