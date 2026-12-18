<?php

use App\Console\Commands\CreateBackup;
use App\Models\BackupRun;
use App\Models\User;
use App\Services\Backup\BackupService;
use App\Support\Backup\TableRegistry;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2056 — backup creation used to be manual-only while pruning was
 * already scheduled. These tests pin the scheduled path: one archive per run,
 * a dedicated directory, a 14-archive retention window, a real lock, and a
 * failure that is recorded and announced instead of swallowed.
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
 * Every archive the scheduled command has written.
 *
 * @return list<string>
 */
function scheduledBackupFiles(): array
{
    return glob(storage_path('app/private/backup/scheduled').'/backup-*') ?: [];
}

/**
 * Drop a real file in the scheduled backup directory, back-dated.
 *
 * A `.zip` name gets a COMPLETE archive: retention only counts archives that
 * are actually readable (review on #2071).
 */
function seedScheduledBackupFile(string $name, int $ageInDays, ?string $contents = null): string
{
    $directory = storage_path('app/private/backup/scheduled');

    if (! is_dir($directory)) {
        mkdir($directory, 0775, true);
    }

    $path = $directory.'/'.$name;

    if (str_ends_with($name, '.zip') && $contents === null) {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('users.json', '[]');
        $zip->close();
    } else {
        file_put_contents($path, $contents ?? 'PK');
    }

    touch($path, now()->subDays($ageInDays)->getTimestamp());

    return $path;
}

/**
 * Make the scheduled directory impossible to create: the export then fails
 * with the service's own RuntimeException, which is the real failure path.
 */
function blockScheduledBackupDirectory(): string
{
    $path = storage_path('app/private/backup/scheduled');

    File::deleteDirectory($path);
    file_put_contents($path, 'not a directory');

    return $path;
}

test('the command writes one full archive into the scheduled directory only', function () {
    $this->artisan('backup:create')->assertExitCode(0);

    expect(glob(storage_path('app/private/backup/scheduled').'/backup-full-*.zip'))->toHaveCount(1);
    expect(glob(storage_path('app/private/backup').'/backup-*'))->toBe([]);

    $run = BackupRun::query()->latest('id')->first();

    expect($run->status)->toBe(BackupRun::STATUS_SUCCESS);
    expect($run->archive)->toContain('backup-full-');
});

test('a dry run reports the target and writes nothing', function () {
    $this->artisan('backup:create', ['--dry-run' => true])
        ->expectsOutputToContain('scheduled')
        ->assertExitCode(0);

    expect(scheduledBackupFiles())->toBe([]);
    expect(BackupRun::query()->count())->toBe(0);
});

test('the retention window keeps the fourteen newest scheduled archives', function () {
    $oldest = seedScheduledBackupFile('backup-full-20250101-000000-aaaaaaaa.zip', 30);

    for ($index = 1; $index <= 13; $index++) {
        seedScheduledBackupFile(sprintf('backup-full-202501%02d-000000-bbbbbbbb.zip', $index), $index);
    }

    // 14 seeded + 1 new = 15; exactly the oldest has to go.
    $this->artisan('backup:create')->assertExitCode(0);

    expect(file_exists($oldest))->toBeFalse();
    expect(scheduledBackupFiles())->toHaveCount(14);
});

test('a prune failure after a successful export keeps the success row and exits zero', function () {
    Log::spy();

    $backups = new class(app(TableRegistry::class)) extends BackupService
    {
        public function pruneScheduledArchives(int $keep = self::SCHEDULED_RETENTION, bool $dryRun = false): array
        {
            throw new RuntimeException('prune exploded');
        }
    };

    $this->app->instance(BackupService::class, $backups);

    $this->artisan('backup:create')->assertExitCode(0);

    expect(scheduledBackupFiles())->toHaveCount(1);

    $run = BackupRun::query()->latest('id')->first();

    expect($run->status)->toBe(BackupRun::STATUS_SUCCESS);
    expect($run->archive)->toContain('backup-full-');
    expect(BackupRun::query()->where('status', BackupRun::STATUS_FAILURE)->count())->toBe(0);

    Log::shouldHaveReceived('error')
        ->with(Mockery::pattern('/prune failed/'))
        ->once();
});

test('a success-row write failure keeps the archive and exits zero', function () {
    Log::spy();

    // `backup_runs` is deliberately outside the TableRegistry, so the export
    // still succeeds; only the bookkeeping insert fails.
    Schema::drop('backup_runs');

    $this->artisan('backup:create')->assertExitCode(0);

    expect(scheduledBackupFiles())->toHaveCount(1);

    Log::shouldHaveReceived('error')
        ->with(Mockery::pattern('/could not record the successful run/'))
        ->once();
    Log::shouldNotHaveReceived('error', [Mockery::pattern('/backup:create failed/')]);
});

test('a success-row write failure is also reported to the exception handler', function () {
    Exceptions::fake();

    // `backup_runs` is deliberately outside the TableRegistry, so the export
    // still succeeds; only the bookkeeping insert fails.
    Schema::drop('backup_runs');

    $this->artisan('backup:create')->assertExitCode(0);

    // #2110: the log line alone is invisible for a scheduled run (its output
    // goes to /dev/null), so the failure must also reach the exception
    // handler — a no-op without a Sentry DSN, an alert with one.
    Exceptions::assertReported(QueryException::class);
    Exceptions::assertReportedCount(1);
});

test('a second consecutive failure records the error and announces it once', function () {
    Log::spy();
    blockScheduledBackupDirectory();

    $this->artisan('backup:create')->assertExitCode(1);

    expect(BackupRun::query()->latest('id')->first()->status)->toBe(BackupRun::STATUS_FAILURE);
    expect(DB::table('notifications')->count())->toBe(0, 'one failure is not a streak');

    $this->artisan('backup:create')->assertExitCode(1);

    expect(DB::table('notifications')->where('user_id', $this->admin->id)->count())->toBe(1);
    Log::shouldHaveReceived('error')->twice();
});

test('a third failure does not duplicate the notification', function () {
    blockScheduledBackupDirectory();

    $this->artisan('backup:create')->assertExitCode(1);
    $this->artisan('backup:create')->assertExitCode(1);
    $this->artisan('backup:create')->assertExitCode(1);

    expect(DB::table('notifications')->where('user_id', $this->admin->id)->count())->toBe(1);
});

test('a success resets the streak and a later streak can notify again', function () {
    $scheduled = blockScheduledBackupDirectory();

    $this->artisan('backup:create')->assertExitCode(1);
    $this->artisan('backup:create')->assertExitCode(1);

    expect(DB::table('notifications')->count())->toBe(1);

    // Recovery: the directory becomes creatable again.
    File::delete($scheduled);
    $this->artisan('backup:create')->assertExitCode(0);

    expect(BackupRun::query()->latest('id')->first()->status)->toBe(BackupRun::STATUS_SUCCESS);

    // A new streak starts from zero and notifies under a fresh dedupe key.
    blockScheduledBackupDirectory();
    $this->artisan('backup:create')->assertExitCode(1);
    $this->artisan('backup:create')->assertExitCode(1);

    expect(DB::table('notifications')->where('user_id', $this->admin->id)->count())->toBe(2);
});

/**
 * Seed consecutive failure rows directly, so a 150-failure streak does not
 * need 150 command runs.
 */
function seedBackupFailureStreak(int $count): void
{
    for ($index = 0; $index < $count; $index++) {
        BackupRun::create([
            'status' => BackupRun::STATUS_FAILURE,
            'message' => 'seeded failure',
        ]);
    }
}

test('a single failure is recorded without notifying', function () {
    blockScheduledBackupDirectory();

    $this->artisan('backup:create')->assertExitCode(1);

    expect(BackupRun::query()->where('status', BackupRun::STATUS_FAILURE)->count())->toBe(1);
    expect(DB::table('notifications')->count())->toBe(0);
});

test('exactly one hundred consecutive failures keep the original dedupe key', function () {
    blockScheduledBackupDirectory();

    $this->artisan('backup:create')->assertExitCode(1);
    $this->artisan('backup:create')->assertExitCode(1);

    $startId = BackupRun::failureStreakStartId();

    expect($startId)->not->toBeNull();
    expect(DB::table('notifications')->count())->toBe(1);

    // 2 recorded + 97 seeded = 99; the 100th comes from the command below.
    seedBackupFailureStreak(97);

    expect(BackupRun::consecutiveFailureCount())->toBe(99);
    expect(BackupRun::failureStreakStartId())->toBe($startId);

    $this->artisan('backup:create')->assertExitCode(1);

    expect(BackupRun::consecutiveFailureCount())->toBe(100);
    expect(BackupRun::failureStreakStartId())->toBe($startId);
    expect(DB::table('notifications')->count())->toBe(1);
});

test('more than one hundred consecutive failures do not re-notify', function () {
    blockScheduledBackupDirectory();

    $this->artisan('backup:create')->assertExitCode(1);
    $this->artisan('backup:create')->assertExitCode(1);

    $startId = BackupRun::failureStreakStartId();

    // 2 recorded + 98 seeded = 100; the command below crosses the limit.
    seedBackupFailureStreak(98);
    $this->artisan('backup:create')->assertExitCode(1);

    expect(BackupRun::consecutiveFailureCount())->toBe(100, 'the displayed count stays capped');
    expect(BackupRun::failureStreakStartId())->toBe($startId);
    expect(DB::table('notifications')->count())->toBe(1);

    // Keep the streak going well past the old 100-row scan window.
    seedBackupFailureStreak(49);
    $this->artisan('backup:create')->assertExitCode(1);

    expect(BackupRun::failureStreakStartId())->toBe($startId);
    expect(DB::table('notifications')->count())->toBe(1);
});

test('the dedupe key stays fixed throughout a long failure streak', function () {
    blockScheduledBackupDirectory();
    seedBackupFailureStreak(150);

    $firstFailureId = BackupRun::query()->orderBy('id')->value('id');
    $startId = BackupRun::failureStreakStartId();

    expect($startId)->toBe($firstFailureId);

    $this->artisan('backup:create')->assertExitCode(1);

    expect(BackupRun::failureStreakStartId())->toBe($startId);
    expect(DB::table('notifications')->count())->toBe(1);
});

test('a warning run starts a new failure streak boundary like a success', function () {
    BackupRun::create(['status' => BackupRun::STATUS_FAILURE, 'message' => 'first']);
    $firstStreakStart = BackupRun::failureStreakStartId();

    BackupRun::create(['status' => BackupRun::STATUS_WARNING, 'message' => 'skipped attachment payload']);
    $newFailure = BackupRun::create(['status' => BackupRun::STATUS_FAILURE, 'message' => 'after warning']);

    expect(BackupRun::consecutiveFailureCount())->toBe(1);
    expect(BackupRun::failureStreakStartId())->toBe($newFailure->id);
    expect(BackupRun::failureStreakStartId())->not->toBe($firstStreakStart);
});

test('a success starts a new streak with a new dedupe key', function () {
    $scheduled = blockScheduledBackupDirectory();

    $this->artisan('backup:create')->assertExitCode(1);
    $this->artisan('backup:create')->assertExitCode(1);

    $firstKey = BackupRun::failureStreakStartId();

    expect(DB::table('notifications')->count())->toBe(1);

    File::delete($scheduled);
    $this->artisan('backup:create')->assertExitCode(0);

    blockScheduledBackupDirectory();
    $this->artisan('backup:create')->assertExitCode(1);

    expect(DB::table('notifications')->count())->toBe(1, 'one failure in the new streak is not a streak');

    $this->artisan('backup:create')->assertExitCode(1);

    $secondKey = BackupRun::failureStreakStartId();

    expect($secondKey)->not->toBe($firstKey);
    expect(DB::table('notifications')->count())->toBe(2);
});

test('recovery after a long streak notifies once when a new streak begins', function () {
    $scheduled = blockScheduledBackupDirectory();

    seedBackupFailureStreak(150);
    $this->artisan('backup:create')->assertExitCode(1);

    expect(DB::table('notifications')->count())->toBe(1);

    File::delete($scheduled);
    $this->artisan('backup:create')->assertExitCode(0);

    expect(BackupRun::consecutiveFailureCount())->toBe(0);
    expect(BackupRun::failureStreakStartId())->toBeNull();

    blockScheduledBackupDirectory();
    $this->artisan('backup:create')->assertExitCode(1);
    $this->artisan('backup:create')->assertExitCode(1);

    expect(DB::table('notifications')->count())->toBe(2);
});

test('the in-command lock stops a manual run racing the scheduled one', function () {
    $lock = Cache::lock(CreateBackup::LOCK_KEY, 60);

    expect($lock->get())->toBeTrue();

    try {
        $this->artisan('backup:create')
            ->expectsOutputToContain('is in progress')
            ->assertExitCode(0);
    } finally {
        $lock->release();
    }

    expect(scheduledBackupFiles())->toBe([]);
    expect(BackupRun::query()->count())->toBe(0);
});

test('pruning scheduled archives leaves the manual directory untouched', function () {
    $manual = storage_path('app/private/backup/backup-full-20250101-000000-manual01.zip');
    $zip = new ZipArchive;
    $zip->open($manual, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('users.json', '[]');
    $zip->close();

    $scheduled = seedScheduledBackupFile('backup-full-20250101-000000-cccccccc.zip', 40);

    app(BackupService::class)->pruneScheduledArchives(14);

    expect(file_exists($manual))->toBeTrue();
    expect(file_exists($scheduled))->toBeTrue();
});

test('pruning a missing scheduled directory is a safe no-op', function () {
    expect(app(BackupService::class)->pruneScheduledArchives(14))->toBe([]);
});
