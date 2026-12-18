<?php

use App\Models\BackupRun;
use App\Models\User;
use App\Services\Backup\BackupService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2270 — the scheduled archive used to exist only on the same host.
 * The off-host destination is env/config-driven (no secrets in code) and a
 * completed export is copied automatically; a failed copy fails the run.
 */
uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

beforeEach(function () {
    $this->seedLookupTables();
    $this->useIsolatedBackupStorage();
});

afterEach(function () {
    $this->removeIsolatedBackupStorage();
});

test('the off-host destination is env-driven and local-only by default', function () {
    $names = ['BACKUP_OFFHOST_DISK', 'BACKUP_OFFHOST_PATH'];
    $original = [];

    foreach ($names as $name) {
        $original[$name] = [
            'env' => $_ENV[$name] ?? null,
            'server' => $_SERVER[$name] ?? null,
            'getenv' => getenv($name),
        ];

        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
    }

    try {
        $default = require config_path('backup.php');

        expect(array_keys($default))->toBe(['offhost']);
        expect(array_keys($default['offhost']))->toBe(['disk', 'path']);
        expect($default['offhost']['disk'])->toBeNull();
        expect($default['offhost']['path'])->toBe('backups');

        putenv('BACKUP_OFFHOST_DISK=fake-offhost-disk');
        putenv('BACKUP_OFFHOST_PATH=hospital/backups');

        $configured = require config_path('backup.php');

        expect($configured['offhost']['disk'])->toBe('fake-offhost-disk');
        expect($configured['offhost']['path'])->toBe('hospital/backups');
    } finally {
        foreach ($original as $name => $saved) {
            putenv($name);

            if ($saved['getenv'] !== false) {
                putenv($name.'='.$saved['getenv']);
            }

            if ($saved['env'] !== null) {
                $_ENV[$name] = $saved['env'];
            }

            if ($saved['server'] !== null) {
                $_SERVER[$name] = $saved['server'];
            }
        }
    }
});

test('shipped env templates leave the off-host destination empty and secret-free', function () {
    foreach (['.env.example', '.env.example.pgsql', '.env-example-github'] as $template) {
        $contents = file_get_contents(base_path($template));

        expect($contents)->toBeString();
        expect(preg_match('/^BACKUP_OFFHOST_DISK=$/m', $contents))->toBe(1);
        expect(preg_match('/^BACKUP_OFFHOST_PATH=backups$/m', $contents))->toBe(1);
    }
});

test('a full export is copied automatically to the configured off-host disk', function () {
    File::ensureDirectoryExists(storage_path('framework/testing/disks/offhost_test'));
    Storage::fake('offhost_test');

    config([
        'backup.offhost.disk' => 'offhost_test',
        'backup.offhost.path' => 'hospital/backups',
    ]);

    $archive = app(BackupService::class)->exportAll();

    expect(file_exists($archive->path))->toBeTrue();
    Storage::disk('offhost_test')->assertExists('hospital/backups/'.$archive->filename);
    expect(Storage::disk('offhost_test')->get('hospital/backups/'.$archive->filename))
        ->toBe(file_get_contents($archive->path));
});

test('the scheduled backup command copies its archive to the off-host disk', function () {
    File::ensureDirectoryExists(storage_path('framework/testing/disks/offhost_command'));
    Storage::fake('offhost_command');

    config([
        'backup.offhost.disk' => 'offhost_command',
        'backup.offhost.path' => 'hospital/scheduled',
    ]);

    $this->artisan('backup:create')->assertExitCode(0);

    $run = BackupRun::query()->latest('id')->firstOrFail();

    expect($run->status)->toBe(BackupRun::STATUS_SUCCESS);
    Storage::disk('offhost_command')->assertExists('hospital/scheduled/'.$run->archive);
});

test('a failed off-host copy fails backup:create and records the failure', function () {
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->andThrow(new RuntimeException('off-host unavailable'));

    Storage::set('offhost_failing', $disk);

    config([
        'backup.offhost.disk' => 'offhost_failing',
        'backup.offhost.path' => 'backups',
    ]);

    $this->artisan('backup:create')->assertExitCode(1);

    $run = BackupRun::query()->latest('id')->firstOrFail();

    expect($run->status)->toBe(BackupRun::STATUS_FAILURE);
    expect($run->message)->toContain('off-host');
});

test('an off-host copy whose size does not match the local archive fails the scheduled run', function () {
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->andReturn(true);
    $disk->shouldReceive('size')->once()->andReturn(1);

    Storage::set('offhost_size_mismatch', $disk);

    config([
        'backup.offhost.disk' => 'offhost_size_mismatch',
        'backup.offhost.path' => 'backups',
    ]);

    $this->artisan('backup:create')->assertExitCode(1);

    $run = BackupRun::query()->latest('id')->firstOrFail();

    expect($run->status)->toBe(BackupRun::STATUS_FAILURE);
    expect($run->message)->toContain('off-host');
});

test('an off-host copy whose checksum does not match the local archive fails the scheduled run', function () {
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->andReturn(true);
    $disk->shouldReceive('size')->once()->andReturnUsing(function (): int {
        $archives = glob(storage_path('app/private/backup/scheduled').'/backup-full-*.zip') ?: [];

        return (int) filesize($archives[0]);
    });
    $disk->shouldReceive('checksum')->once()->andReturn(str_repeat('0', 64));

    Storage::set('offhost_checksum_mismatch', $disk);

    config([
        'backup.offhost.disk' => 'offhost_checksum_mismatch',
        'backup.offhost.path' => 'backups',
    ]);

    $this->artisan('backup:create')->assertExitCode(1);

    $run = BackupRun::query()->latest('id')->firstOrFail();

    expect($run->status)->toBe(BackupRun::STATUS_FAILURE);
    expect($run->message)->toContain('off-host');
});

test('a manual backup download still serves the local archive and logs when the off-host copy fails', function (string $route, array $parameters) {
    $this->seed(PermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->andThrow(new RuntimeException('off-host unavailable'));
    Storage::set('offhost_failing', $disk);

    config([
        'backup.offhost.disk' => 'offhost_failing',
        'backup.offhost.path' => 'backups',
    ]);

    Log::spy();

    $response = $this->actingAs($admin)
        ->get($this->signedBackupUrl($route, $parameters));

    $response->assertOk()->assertDownload();
    expect($response->streamedContent())->toStartWith('PK');

    // The local archive was served and removed; no orphan stays behind.
    expect(glob(storage_path('app/private/backup').'/backup-*') ?: [])->toBe([]);

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(function (string $message, array $context): bool {
            return str_contains($message, 'off-host')
                && isset($context['archive'], $context['error']);
        });
})->with([
    'full' => ['backup.full', []],
    'table' => ['backup.table', ['table' => 'users']],
]);
