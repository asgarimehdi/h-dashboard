<?php

use App\Models\User;
use App\Services\Backup\BackupService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #1692 — a backup archive must not outlive the download that served it,
 * and `backup:prune-archives` must sweep only the stale leftovers.
 *
 * The test client never sends a BinaryFileResponse body, so `deleteFileAfterSend`
 * only runs inside `streamedContent()`. An `assertOk()`-only test would see the
 * file still on disk and fail for the wrong reason.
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
 * Every archive the service has written to the isolated directory.
 *
 * @return list<string>
 */
function archivedBackupFiles(): array
{
    return glob(storage_path('app/private/backup').'/backup-*') ?: [];
}

/**
 * Drop a real file in the backup directory, back-dated by the given days.
 */
function seedBackupFile(string $name, int $ageInDays, string $contents = 'PK'): string
{
    $path = storage_path('app/private/backup').'/'.$name;

    file_put_contents($path, $contents);
    touch($path, now()->subDays($ageInDays)->getTimestamp());

    return $path;
}

test('a full backup download leaves no archive on disk', function () {
    $response = $this->actingAs($this->admin)->get(route('backup.full'));

    $response->assertOk()->assertDownload();

    // The archive exists while the response is being built…
    expect(archivedBackupFiles())->toHaveCount(1);

    // …and is gone once the body has been sent.
    $content = $response->streamedContent();

    expect($content)->toStartWith('PK');
    expect(archivedBackupFiles())->toBe([]);
});

test('a table backup download leaves no archive on disk', function () {
    $response = $this->actingAs($this->admin)->get(route('backup.table', 'users'));

    $response->assertOk()->assertDownload();

    expect(glob(storage_path('app/private/backup').'/backup-users-*.zip'))->toHaveCount(1);

    $content = $response->streamedContent();

    expect($content)->toStartWith('PK');
    expect(archivedBackupFiles())->toBe([]);
});

test('two downloads in a row both yield a valid archive', function () {
    foreach ([1, 2] as $attempt) {
        $response = $this->actingAs($this->admin)->get(route('backup.table', 'users'));

        $response->assertOk()->assertDownload();

        expect($response->streamedContent())->toStartWith('PK', "download {$attempt} must be a zip");
        expect(archivedBackupFiles())->toBe([], "download {$attempt} must leave no archive behind");
    }
});

test('the prune removes only archives older than the retention window', function () {
    $oldArchive = seedBackupFile('backup-full-20250101-000000-aaaaaaaa.zip', 8);
    $oldPartial = seedBackupFile('backup-users-20250101-000000-bbbbbbbb.json.part', 8);
    $freshArchive = seedBackupFile('backup-users-20260101-000000-cccccccc.zip', 0);
    $foreignFile = seedBackupFile('manual-restore.zip', 30);

    $this->artisan('backup:prune-archives')->assertExitCode(0);

    expect(file_exists($oldArchive))->toBeFalse();
    expect(file_exists($oldPartial))->toBeFalse();
    expect(file_exists($freshArchive))->toBeTrue();
    expect(file_exists($foreignFile))->toBeTrue();
});

test('a dry run reports the stale archives without deleting them', function () {
    $oldArchive = seedBackupFile('backup-full-20250101-000000-aaaaaaaa.zip', 8);
    $freshArchive = seedBackupFile('backup-users-20260101-000000-cccccccc.zip', 0);

    $this->artisan('backup:prune-archives', ['--dry-run' => true])
        ->expectsOutputToContain('backup-full-20250101-000000-aaaaaaaa.zip')
        ->assertExitCode(0);

    expect(file_exists($oldArchive))->toBeTrue();
    expect(file_exists($freshArchive))->toBeTrue();
});

test('a longer retention window keeps an eight day old archive', function () {
    $oldArchive = seedBackupFile('backup-full-20250101-000000-aaaaaaaa.zip', 8);

    $this->artisan('backup:prune-archives', ['--days' => 30])->assertExitCode(0);

    expect(file_exists($oldArchive))->toBeTrue();
});

test('a retention window below one day is refused', function () {
    $oldArchive = seedBackupFile('backup-full-20250101-000000-aaaaaaaa.zip', 8);

    $this->artisan('backup:prune-archives', ['--days' => 0])->assertExitCode(1);

    expect(file_exists($oldArchive))->toBeTrue();
});

test('a real prune writes one backup activity log row, a dry run writes none', function () {
    seedBackupFile('backup-full-20250101-000000-aaaaaaaa.zip', 8);

    $this->artisan('backup:prune-archives', ['--dry-run' => true])->assertExitCode(0);

    expect(DB::table('activity_logs')->where('type', 'backup')->count())->toBe(0);

    $this->artisan('backup:prune-archives')->assertExitCode(0);

    $row = DB::table('activity_logs')->where('type', 'backup')->sole();

    expect($row->user_id)->toBeNull();
    expect($row->description)->toContain('حذف شد');
});

/**
 * Drop a real file in the scheduled backup directory, back-dated.
 */
function seedScheduledArchiveFile(string $name, int $ageInDays, string $contents = 'PK'): string
{
    $directory = storage_path('app/private/backup/scheduled');

    if (! is_dir($directory)) {
        mkdir($directory, 0775, true);
    }

    $path = $directory.'/'.$name;

    file_put_contents($path, $contents);
    touch($path, now()->subDays($ageInDays)->getTimestamp());

    return $path;
}

/**
 * Issue #2056 — the scheduled archives live in their own directory because the
 * 05:00 sweep exists to clear download leftovers, not to enforce retention.
 * A scheduled archive inside its 14-version window must survive that sweep.
 */
test('the leftover sweep never deletes archives in the scheduled directory', function () {
    $scheduledOld = seedScheduledArchiveFile('backup-full-20250101-000000-ffffffff.zip', 30);

    $this->artisan('backup:prune-archives')->assertExitCode(0);

    expect(file_exists($scheduledOld))->toBeTrue();
});

/**
 * Issue #2056 — scheduled retention is count-based and confined to its own
 * directory, so it can never delete a manual backup, and the manual sweep can
 * never delete a scheduled one.
 */
test('scheduled retention keeps the newest fourteen and cannot delete manual archives', function () {
    $manualOld = seedBackupFile('backup-full-20250101-000000-aaaaaaaa.zip', 60);
    $stale = seedScheduledArchiveFile('backup-full-20250101-000000-bbbbbbbb.zip', 40);

    for ($index = 1; $index <= 14; $index++) {
        seedScheduledArchiveFile(sprintf('backup-full-202502%02d-000000-cccccccc.zip', $index), $index);
    }

    $removed = app(BackupService::class)->pruneScheduledArchives(14);

    expect($removed)->toHaveCount(1);
    expect(file_exists($stale))->toBeFalse();
    expect(file_exists($manualOld))->toBeTrue();
});
