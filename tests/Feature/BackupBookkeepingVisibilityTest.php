<?php

use App\Models\BackupRun;
use App\Models\User;
use App\Services\Backup\BackupService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2110 — since #2082 a failed success-row insert and a failed prune
 * only log and exit 0, and the scheduled run's output goes to /dev/null. The
 * backup page therefore has to derive the failure from the disk itself: a
 * COMPLETE scheduled archive that is older than the 15-minute grace and newer
 * than the newest `backup_runs` row means a good run was never recorded, and
 * more than `SCHEDULED_RETENTION` complete archives means the prune fell
 * behind.
 */
uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();

    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');

    $this->useIsolatedBackupStorage();
});

afterEach(function () {
    $this->removeIsolatedBackupStorage();
});

/**
 * Write a COMPLETE scheduled archive with a back-dated mtime.
 *
 * Retention and the bookkeeping warning both only trust readable zips, so the
 * fixture has to be a real archive — a bare file would be a leftover, not a
 * run.
 */
function seedScheduledArchiveForVisibility(string $name, int $ageInMinutes): string
{
    $directory = storage_path('app/private/backup/scheduled');

    File::ensureDirectoryExists($directory);

    $path = $directory.'/'.$name;

    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('users.json', '[]');
    $zip->close();

    touch($path, now()->subMinutes($ageInMinutes)->getTimestamp());

    return $path;
}

/**
 * A recorded run created `$ageInMinutes` ago, with a back-dated `created_at`.
 */
function seedRecordedRunForVisibility(int $ageInMinutes, string $status = BackupRun::STATUS_SUCCESS): BackupRun
{
    $run = BackupRun::create([
        'status' => $status,
        'archive' => $status === BackupRun::STATUS_SUCCESS
            ? 'backup-full-20261201-020000-recorded.zip'
            : null,
        'message' => $status === BackupRun::STATUS_FAILURE ? 'seeded failure' : null,
    ]);

    $run->forceFill(['created_at' => now()->subMinutes($ageInMinutes)])->saveQuietly();

    return $run->refresh();
}

test('an archive settled beyond the grace and newer than the newest run is reported as unrecorded', function () {
    seedRecordedRunForVisibility(120);

    seedScheduledArchiveForVisibility('backup-full-20261201-030000-00000000.zip', 90);
    $archive = seedScheduledArchiveForVisibility('backup-full-20261202-020000-aaaaaaaa.zip', 30);

    $this->actingAs($this->admin);

    Livewire::test('backup.index')
        ->assertSee('آرشیو ثبت‌نشده')
        ->assertSee(basename($archive))
        ->assertSee(Carbon::createFromTimestamp((int) filemtime($archive))->format('Y-m-d H:i'))
        // Only the NEWEST archive is compared with the newest row.
        ->assertDontSee('backup-full-20261201-030000-00000000.zip');
});

test('an archive with no recorded run at all is reported as unrecorded', function () {
    seedScheduledArchiveForVisibility('backup-full-20261202-020000-bbbbbbbb.zip', 30);

    $this->actingAs($this->admin);

    Livewire::test('backup.index')->assertSee('آرشیو ثبت‌نشده');
});

test('a fresh archive inside the grace window is not reported', function () {
    seedRecordedRunForVisibility(120);
    seedScheduledArchiveForVisibility('backup-full-20261202-020000-cccccccc.zip', 1);

    $this->actingAs($this->admin);

    Livewire::test('backup.index')->assertDontSee('آرشیو ثبت‌نشده');
});

test('an archive older than the newest run is not reported', function () {
    seedRecordedRunForVisibility(5);
    seedScheduledArchiveForVisibility('backup-full-20261202-020000-dddddddd.zip', 60);

    $this->actingAs($this->admin);

    Livewire::test('backup.index')->assertDontSee('آرشیو ثبت‌نشده');
});

test('an in-progress run\'s staged file is never mistaken for an unrecorded archive', function () {
    seedRecordedRunForVisibility(120);

    $directory = storage_path('app/private/backup/scheduled');
    File::ensureDirectoryExists($directory);
    file_put_contents($directory.'/backup-full-20261202-020000-eeeeeeee.zip.part', 'PK');
    file_put_contents($directory.'/backup-full-20261202-020000-ffffffff.users.json.part', '[]');

    $this->actingAs($this->admin);

    Livewire::test('backup.index')->assertDontSee('آرشیو ثبت‌نشده');
});

test('more complete archives than the retention window warn that the prune fell behind', function () {
    // The newest archive is older than the newest row, so only the retention
    // warning can fire — the two signals are independent.
    seedRecordedRunForVisibility(5);

    for ($index = 0; $index < BackupService::SCHEDULED_RETENTION + 1; $index++) {
        seedScheduledArchiveForVisibility(
            sprintf('backup-full-202611%02d-020000-%08d.zip', $index + 1, $index),
            120 + $index,
        );
    }

    $this->actingAs($this->admin);

    Livewire::test('backup.index')
        ->assertSee('پاک‌سازی آرشیوهای قدیمی عقب افتاده است')
        ->assertSee((string) (BackupService::SCHEDULED_RETENTION + 1))
        ->assertDontSee('آرشیو ثبت‌نشده');
});

test('exactly the retention window of archives does not warn', function () {
    seedRecordedRunForVisibility(5);

    for ($index = 0; $index < BackupService::SCHEDULED_RETENTION; $index++) {
        seedScheduledArchiveForVisibility(
            sprintf('backup-full-202611%02d-020000-%08d.zip', $index + 1, $index),
            120 + $index,
        );
    }

    $this->actingAs($this->admin);

    Livewire::test('backup.index')
        ->assertDontSee('پاک‌سازی آرشیوهای قدیمی عقب افتاده است')
        ->assertDontSee('آرشیو ثبت‌نشده');
});

test('a fresh archive suppresses the retention warning too, because a run may be in progress', function () {
    seedRecordedRunForVisibility(5);

    for ($index = 0; $index < BackupService::SCHEDULED_RETENTION; $index++) {
        seedScheduledArchiveForVisibility(
            sprintf('backup-full-202611%02d-020000-%08d.zip', $index + 1, $index),
            120 + $index,
        );
    }

    seedScheduledArchiveForVisibility('backup-full-20261202-020000-99999999.zip', 1);

    $this->actingAs($this->admin);

    Livewire::test('backup.index')->assertDontSee('پاک‌سازی آرشیوهای قدیمی عقب افتاده است');
});
