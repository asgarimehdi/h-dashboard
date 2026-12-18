<?php

use App\Console\Commands\PruneStaleCache;
use App\Exceptions\BackupValidationException;
use App\Models\Attachment;
use App\Models\BackupRun;
use App\Models\Person;
use App\Models\Ticket;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use App\Services\Backup\BackupImportValidator;
use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use App\Services\CacheInvalidationServiceInterface;
use App\Support\Backup\ArchiveAttachments;
use App\Support\Backup\TableRegistry;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2270 — a backup that omits the Spatie role/permission tables and the
 * attachment bytes is not a complete backup: a full restore used to bring
 * accounts back without roles and rows back whose files no longer existed.
 */
uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seedLookupTables();

    $this->useIsolatedBackupStorage();
    File::ensureDirectoryExists(storage_path('framework/testing/disks/local'));
    Storage::fake('local');
});

afterEach(function () {
    $this->removeIsolatedBackupStorage();
});

/**
 * Smallest complete graph the restore service requires, with a real direct
 * user permission so every Spatie table carries at least one row.
 *
 * @return array{0: Unit, 1: Person, 2: User, 3: Ticket, 4: Attachment}
 */
function seedBackupCompletenessGraph(): array
{
    $unitType = UnitType::create(['name' => 'بیمارستان']);
    $unit = Unit::create(['name' => 'واحد کامل بودن بک‌آپ', 'unit_type_id' => $unitType->id]);
    $person = Person::factory()->create(['n_code' => '1234567890', 'u_id' => $unit->id]);

    $user = User::factory()->create(['id' => 1901, 'n_code' => $person->n_code]);
    $user->assignRole('admin');
    $user->givePermissionTo('view_all_tickets');

    $ticket = Ticket::create([
        'ticket_code' => 'T-2270-'.Str::upper(Str::random(8)),
        'user_id' => $user->id,
        'unit_id' => $unit->id,
        'subject' => 'تیکت پیوست بک‌آپ',
        'content' => 'متن',
        'priority' => 'normal',
        'status' => 'created',
    ]);

    $path = 'attachments/'.Str::lower(Str::random(10)).'.pdf';
    $bytes = "PDF\x00\x01binary-\xFF-bytes";

    Storage::disk('local')->put($path, $bytes);

    $attachment = Attachment::create([
        'ticket_id' => $ticket->id,
        'user_id' => $user->id,
        'file_path' => $path,
        'file_name' => 'report.pdf',
        'file_size' => strlen($bytes),
    ]);

    return [$unit, $person, $user, $ticket, $attachment];
}

/**
 * @return array<string, int>
 */
function backupCompletenessTableCounts(): array
{
    $counts = [];

    foreach (app(TableRegistry::class)->tables() as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

test('a full export carries every spatie table and the attachment bytes', function () {
    [, , , , $attachment] = seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);

    foreach (['permissions', 'roles', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
        expect($entries)->toHaveKey($table.'.json');
        expect($this->backupZipJson($archive->path, $table.'.json'))->not->toBeEmpty();
    }

    $entry = ArchiveAttachments::entryName($attachment->file_path);
    expect($entries)->toHaveKey($entry);
    expect($entries[$entry])->toBe(Storage::disk('local')->get($attachment->file_path));
});

test('a full restore brings every spatie grant and the attachment bytes back', function () {
    [, , $user, , $attachment] = seedBackupCompletenessGraph();

    $before = backupCompletenessTableCounts();
    $bytes = Storage::disk('local')->get($attachment->file_path);
    $archive = app(BackupService::class)->exportAll();

    // Simulate losing the grants and the attachment file after the backup.
    DB::table('model_has_permissions')->delete();
    DB::table('model_has_roles')->delete();
    DB::table('role_has_permissions')->delete();
    DB::table('roles')->delete();
    DB::table('permissions')->delete();
    Storage::disk('local')->delete($attachment->file_path);
    Storage::disk('local')->assertMissing($attachment->file_path);

    expect(DB::table('model_has_roles')->count())->toBe(0);
    expect(DB::table('role_has_permissions')->count())->toBe(0);

    app(RestoreService::class)->restoreArchive($archive->path);

    foreach ($before as $table => $count) {
        expect(DB::table($table)->count())->toBe($count, "Table «{$table}» was not restored to its backed-up row count.");
    }

    expect(DB::table('model_has_roles')
        ->where('model_type', User::class)
        ->where('model_id', $user->id)
        ->count())->toBe(1);
    expect(DB::table('model_has_permissions')
        ->where('model_type', User::class)
        ->where('model_id', $user->id)
        ->count())->toBe(1);
    expect(DB::table('role_has_permissions')->count())->toBeGreaterThan(0);

    expect(Storage::disk('local')->get($attachment->file_path))->toBe($bytes);
    expect(DB::table('attachments')->where('id', $attachment->id)->value('file_path'))->toBe($attachment->file_path);

    // The restoration cleared Spatie's permission cache: restored grants take
    // effect immediately instead of waiting for the cache TTL.
    expect(User::find($user->id)?->hasRole('admin'))->toBeTrue();
    expect(User::find($user->id)?->can('view_all_tickets'))->toBeTrue();
});

test('a failed attachment write still deletes stale files and invalidates caches after commit', function (bool $throw) {
    [, , $user, $ticket, $attachment] = seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportAll();

    // A row and file written after the export are stale on restore.
    $stalePath = 'attachments/stale-'.Str::lower(Str::random(10)).'.pdf';
    Storage::disk('local')->put($stalePath, 'stale-bytes');
    Attachment::create([
        'ticket_id' => $ticket->id,
        'user_id' => $user->id,
        'file_path' => $stalePath,
        'file_name' => 'stale.pdf',
        'file_size' => 11,
    ]);

    // The restored payload is missing, so the restore tries to write it.
    Storage::disk('local')->delete($attachment->file_path);

    $cache = app(CacheInvalidationServiceInterface::class);
    $before = [];
    foreach (PruneStaleCache::NAMESPACES as $namespace) {
        $before[$namespace] = $cache->getVersion($namespace);
    }

    $registrar = app(PermissionRegistrar::class);
    $registrar->forgetCachedPermissions();
    $registrar->getPermissions();
    expect(Cache::has($registrar->cacheKey))->toBeTrue();

    $realLocal = Storage::disk('local');
    $failingLocal = new class($realLocal->getDriver(), $realLocal->getAdapter(), $realLocal->getConfig(), $throw) extends FilesystemAdapter
    {
        public function __construct($driver, $adapter, array $config, private readonly bool $throw)
        {
            parent::__construct($driver, $adapter, $config);
        }

        public function writeStream($path, $resource, array $options = [])
        {
            if ($this->throw) {
                throw new RuntimeException('disk is read-only');
            }

            return false;
        }
    };
    Storage::set('local', $failingLocal);

    expect(fn () => app(RestoreService::class)->restoreArchive($archive->path))
        ->toThrow(RuntimeException::class);

    Storage::set('local', $realLocal);

    Storage::disk('local')->assertMissing($stalePath);
    expect(DB::table('attachments')->where('file_path', $stalePath)->count())->toBe(0);

    foreach ($before as $namespace => $version) {
        expect($cache->getVersion($namespace))
            ->toBe($version + 1, "The «{$namespace}» namespace was not bumped after a failed attachment write.");
    }

    expect(Cache::has($registrar->cacheKey))->toBeFalse();
})->with([
    'writeStream returns false' => [false],
    'writeStream throws' => [true],
]);

test('a per-table attachments backup carries and restores its payload', function () {
    [, , , , $attachment] = seedBackupCompletenessGraph();

    $bytes = Storage::disk('local')->get($attachment->file_path);
    $archive = app(BackupService::class)->exportTable('attachments');
    $entries = $this->backupZipEntries($archive->path);

    $entry = ArchiveAttachments::entryName($attachment->file_path);
    expect($entries)->toHaveKey($entry);
    expect($entries[$entry])->toBe($bytes);

    Storage::disk('local')->delete($attachment->file_path);
    Storage::disk('local')->assertMissing($attachment->file_path);

    app(RestoreService::class)->restoreArchive($archive->path);

    expect(Storage::disk('local')->get($attachment->file_path))->toBe($bytes);
    expect(DB::table('attachments')->where('file_path', $attachment->file_path)->count())->toBe(1);
});

test('an archive entry not referenced by any restored attachment row is never written', function () {
    [, , , , $attachment] = seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);
    $entries['files/attachments/unreferenced.pdf'] = 'must-not-be-written';

    $forged = $this->backupMakeZip(
        storage_path('app/private/backup/forged-'.Str::random(8).'.zip'),
        $entries
    );

    Storage::disk('local')->delete($attachment->file_path);
    Storage::disk('local')->assertMissing($attachment->file_path);
    Storage::disk('local')->assertMissing('attachments/unreferenced.pdf');

    app(RestoreService::class)->restoreArchive($forged);

    expect(Storage::disk('local')->get($attachment->file_path))->toBe(
        $this->backupZipEntries($archive->path)[ArchiveAttachments::entryName($attachment->file_path)]
    );
    Storage::disk('local')->assertMissing('attachments/unreferenced.pdf');
});

test('an archive with an unsafe attachment entry is refused before any write', function () {
    [, , $user, , $attachment] = seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);
    $entries['files/../escape.pdf'] = 'escape';

    $forged = $this->backupMakeZip(
        storage_path('app/private/backup/unsafe-'.Str::random(8).'.zip'),
        $entries
    );

    // Changes after the archive was created: a rejected restore must not
    // touch either the database or the disk.
    DB::table('model_has_roles')->where('model_id', $user->id)->delete();
    Storage::disk('local')->delete($attachment->file_path);

    expect(fn () => app(RestoreService::class)->restoreArchive($forged))
        ->toThrow(BackupValidationException::class);

    expect(DB::table('model_has_roles')->where('model_id', $user->id)->count())->toBe(0);
    Storage::disk('local')->assertMissing($attachment->file_path);
    expect(file_exists(storage_path('app/private/escape.pdf')))->toBeFalse();
    expect(file_exists(storage_path('framework/testing/disks/local/../escape.pdf')))->toBeFalse();
});

test('an archive with an attachment entry outside attachments/ is refused before any write', function () {
    [, , $user, , $attachment] = seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);
    $entries['files/outside/escape.pdf'] = 'escape';

    $forged = $this->backupMakeZip(
        storage_path('app/private/backup/outside-attachments-'.Str::random(8).'.zip'),
        $entries
    );

    DB::table('model_has_roles')->where('model_id', $user->id)->delete();
    Storage::disk('local')->delete($attachment->file_path);

    expect(fn () => app(RestoreService::class)->restoreArchive($forged))
        ->toThrow(BackupValidationException::class);

    expect(DB::table('model_has_roles')->where('model_id', $user->id)->count())->toBe(0);
    Storage::disk('local')->assertMissing($attachment->file_path);
    expect(file_exists(storage_path('app/private/outside/escape.pdf')))->toBeFalse();
    expect(file_exists(storage_path('framework/testing/disks/local/outside/escape.pdf')))->toBeFalse();
});

test('a restore refuses an archive that references an attachment payload it does not carry', function () {
    [, , $user, , $attachment] = seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);
    $entry = ArchiveAttachments::entryName($attachment->file_path);

    expect($entries)->toHaveKey($entry);
    unset($entries[$entry]);

    $incomplete = $this->backupMakeZip(
        storage_path('app/private/backup/incomplete-'.Str::random(8).'.zip'),
        $entries
    );

    // Changes made after the export: a refused restore must leave both the
    // database and the disk exactly as they are.
    DB::table('model_has_roles')->where('model_id', $user->id)->delete();
    Storage::disk('local')->delete($attachment->file_path);

    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|create|drop|alter|truncate|setval)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    expect(fn () => app(RestoreService::class)->restoreArchive($incomplete))
        ->toThrow(BackupValidationException::class, $attachment->file_path);

    expect($writes)->toBeEmpty('The missing payload must be refused before ANY database write.');
    expect(DB::table('model_has_roles')->where('model_id', $user->id)->count())->toBe(0);
    Storage::disk('local')->assertMissing($attachment->file_path);
});

test('a per-table attachments restore refuses an archive whose payload is missing', function () {
    [, , , , $attachment] = seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportTable('attachments');
    $entries = $this->backupZipEntries($archive->path);
    $entry = ArchiveAttachments::entryName($attachment->file_path);

    expect($entries)->toHaveKey($entry);
    unset($entries[$entry]);

    $incomplete = $this->backupMakeZip(
        storage_path('app/private/backup/incomplete-attachments-'.Str::random(8).'.zip'),
        $entries
    );

    // The row is gone after export: the refused restore must not re-insert it
    // or write the missing payload.
    DB::table('attachments')->where('id', $attachment->id)->delete();
    Storage::disk('local')->delete($attachment->file_path);

    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|create|drop|alter|truncate|setval)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    expect(fn () => app(RestoreService::class)->restoreArchive($incomplete))
        ->toThrow(BackupValidationException::class, $attachment->file_path);

    expect($writes)->toBeEmpty('The missing payload must be refused before ANY database write.');
    expect(DB::table('attachments')->where('id', $attachment->id)->count())->toBe(0);
    Storage::disk('local')->assertMissing($attachment->file_path);
});

test('a symlinked attachments directory cannot write outside the local disk root', function () {
    [, , $user, , $attachment] = seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportAll();
    $root = Storage::disk('local')->path('');
    $outside = storage_path('framework/testing/escape-'.Str::random(8));

    File::ensureDirectoryExists($outside);
    File::deleteDirectory($root.'/attachments');
    expect(symlink($outside, $root.'/attachments'))->toBeTrue();

    // Changes made after the export: an unsafe destination is refused before
    // the transaction, so the database and the disk stay untouched too.
    DB::table('model_has_roles')->where('model_id', $user->id)->delete();
    Storage::disk('local')->delete($attachment->file_path);

    expect(fn () => app(RestoreService::class)->restoreArchive($archive->path))
        ->toThrow(BackupValidationException::class, $attachment->file_path);

    expect(file_exists($outside.'/'.basename($attachment->file_path)))->toBeFalse();
    expect(File::files($outside))->toBeEmpty();
    expect(DB::table('model_has_roles')->where('model_id', $user->id)->count())->toBe(0);
    Storage::disk('local')->assertMissing($attachment->file_path);
});

test('a symlinked attachments subdirectory cannot write outside the local disk root', function () {
    [, , $user, $ticket, $attachment] = seedBackupCompletenessGraph();

    $nestedDirectory = 'attachments/nested-'.Str::lower(Str::random(6));
    $nestedPath = $nestedDirectory.'/'.Str::lower(Str::random(10)).'.pdf';
    Storage::disk('local')->put($nestedPath, 'nested-bytes');

    Attachment::create([
        'ticket_id' => $ticket->id,
        'user_id' => $user->id,
        'file_path' => $nestedPath,
        'file_name' => 'nested.pdf',
        'file_size' => strlen('nested-bytes'),
    ]);

    $archive = app(BackupService::class)->exportAll();
    $root = Storage::disk('local')->path('');
    $outside = storage_path('framework/testing/nested-escape-'.Str::random(8));

    File::ensureDirectoryExists($outside);
    File::deleteDirectory($root.'/'.$nestedDirectory);
    expect(symlink($outside, $root.'/'.$nestedDirectory))->toBeTrue();

    DB::table('model_has_roles')->where('model_id', $user->id)->delete();
    Storage::disk('local')->delete($attachment->file_path);

    expect(fn () => app(RestoreService::class)->restoreArchive($archive->path))
        ->toThrow(BackupValidationException::class, $nestedPath);

    expect(file_exists($outside.'/'.basename($nestedPath)))->toBeFalse();
    expect(File::files($outside))->toBeEmpty();
    expect(DB::table('model_has_roles')->where('model_id', $user->id)->count())->toBe(0);
    Storage::disk('local')->assertMissing($attachment->file_path);
    Storage::disk('local')->assertMissing($nestedPath);
});

test('a legacy attachment path spelling round-trips through export and restore', function () {
    [, , $user, $ticket] = seedBackupCompletenessGraph();

    $diskPath = 'attachments/legacy-'.Str::lower(Str::random(10)).'.pdf';
    $legacyStoredPath = '/storage/'.$diskPath;
    $bytes = 'legacy-attachment-bytes';
    Storage::disk('local')->put($diskPath, $bytes);

    $attachment = Attachment::create([
        'ticket_id' => $ticket->id,
        'user_id' => $user->id,
        'file_path' => $legacyStoredPath,
        'file_name' => 'legacy.pdf',
        'file_size' => strlen($bytes),
    ]);

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);

    expect($entries)->toHaveKey(ArchiveAttachments::entryName($diskPath));

    Storage::disk('local')->delete($diskPath);
    Storage::disk('local')->assertMissing($diskPath);

    app(RestoreService::class)->restoreArchive($archive->path);

    expect(Storage::disk('local')->get($diskPath))->toBe($bytes);
    expect(DB::table('attachments')->where('id', $attachment->id)->value('file_path'))
        ->toBe($legacyStoredPath);
});

test('export skips missing and escaping attachment paths and records the count', function () {
    [, , $user, $ticket, $attachment] = seedBackupCompletenessGraph();

    Attachment::create([
        'ticket_id' => $ticket->id,
        'user_id' => $user->id,
        'file_path' => 'attachments/missing-file.pdf',
        'file_name' => 'missing.pdf',
        'file_size' => 5,
    ]);

    Attachment::create([
        'ticket_id' => $ticket->id,
        'user_id' => $user->id,
        'file_path' => '../outside.pdf',
        'file_name' => 'outside.pdf',
        'file_size' => 7,
    ]);

    Log::spy();

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);
    $manifest = $this->backupZipJson($archive->path, 'manifest.json');

    expect($entries)->toHaveKey(ArchiveAttachments::entryName($attachment->file_path));
    expect(array_keys($entries))->not->toContain('files/attachments/missing-file.pdf');
    foreach (array_keys($entries) as $entry) {
        expect(str_contains($entry, '..'))->toBeFalse("Archive entry «{$entry}» must not carry a traversal segment.");
    }

    expect($manifest['skipped_attachments'])->toBe(2);
    expect($archive->skippedAttachments)->toBe(2);

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(function (string $message, array $context): bool {
            return str_contains($message, 'attachment')
                && ($context['skipped_attachments'] ?? null) === 2
                && is_array($context['attachment_ids'] ?? null);
        });
});

test('a scheduled backup with a missing attachment payload is flagged in backup_runs and the manifest', function () {
    [, , $user, $ticket, $attachment] = seedBackupCompletenessGraph();

    $missing = Attachment::create([
        'ticket_id' => $ticket->id,
        'user_id' => $user->id,
        'file_path' => 'attachments/missing-'.Str::lower(Str::random(8)).'.pdf',
        'file_name' => 'missing.pdf',
        'file_size' => 5,
    ]);

    Log::spy();

    $this->artisan('backup:create')->assertExitCode(0);

    $run = BackupRun::query()->latest('id')->firstOrFail();

    expect($run->status)->toBe(BackupRun::STATUS_WARNING);
    expect($run->archive)->toBeString();
    expect($run->message)->toContain('1')->toContain('پیوست');

    $archivePath = storage_path('app/private/backup/scheduled').'/'.$run->archive;
    expect(file_exists($archivePath))->toBeTrue();

    $manifest = $this->backupZipJson($archivePath, 'manifest.json');
    expect($manifest['skipped_attachments'])->toBe(1);

    $entries = $this->backupZipEntries($archivePath);
    expect($entries)->toHaveKey(ArchiveAttachments::entryName($attachment->file_path));
    expect($entries)->not->toHaveKey(ArchiveAttachments::entryName($missing->file_path));

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => ($context['skipped_attachments'] ?? null) === 1);
});

test('a per-table attachments export records its skipped payload count', function () {
    [, , $user, $ticket] = seedBackupCompletenessGraph();

    Attachment::create([
        'ticket_id' => $ticket->id,
        'user_id' => $user->id,
        'file_path' => 'attachments/missing-table-'.Str::lower(Str::random(8)).'.pdf',
        'file_name' => 'missing.pdf',
        'file_size' => 5,
    ]);

    Log::spy();

    $archive = app(BackupService::class)->exportTable('attachments');

    expect($archive->skippedAttachments)->toBe(1);
    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => ($context['skipped_attachments'] ?? null) === 1);
});

test('per-table composite-key spatie tables restore exactly', function (string $table) {
    seedBackupCompletenessGraph();

    $keys = app(TableRegistry::class)->primaryKey($table);
    $keyOf = static function (array $row) use ($keys): string {
        return implode('|', array_map(static fn (string $key): string => (string) ($row[$key] ?? ''), $keys));
    };

    $expected = [];
    foreach (DB::table($table)->get() as $row) {
        $row = (array) $row;
        $expected[$keyOf($row)] = $row;
    }
    expect($expected)->not->toBeEmpty();

    $archive = app(BackupService::class)->exportTable($table);

    DB::table($table)->delete();
    expect(DB::table($table)->count())->toBe(0);

    app(RestoreService::class)->restoreArchive($archive->path);

    $actual = [];
    foreach (DB::table($table)->get() as $row) {
        $row = (array) $row;
        $actual[$keyOf($row)] = $row;
    }

    expect(array_keys($actual))->toEqualCanonicalizing(array_keys($expected));
    foreach ($expected as $key => $row) {
        expect($actual[$key])->toEqual($row);
    }
})->with([
    'permissions' => ['permissions'],
    'roles' => ['roles'],
    'model_has_roles' => ['model_has_roles'],
    'model_has_permissions' => ['model_has_permissions'],
    'role_has_permissions' => ['role_has_permissions'],
]);

test('a duplicate composite key row is reported by the validator', function () {
    seedBackupCompletenessGraph();

    $rows = DB::table('model_has_roles')->get()->map(static fn (object $row): array => (array) $row)->all();
    expect($rows)->not->toBeEmpty();

    expect(fn () => app(BackupImportValidator::class)->validateTable('model_has_roles', [...$rows, $rows[0]]))
        ->toThrow(BackupValidationException::class);
});
