<?php

use App\Exceptions\BackupValidationException;
use App\Models\Hardware;
use App\Models\Person;
use App\Models\Ticket;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use App\Support\Backup\TableRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

/**
 * Seed a small but REAL graph: a unit tree, a person in a unit, a user
 * bound to that person, a ticket with a comment, and the rows that hang on
 * them. The full restore has to empty all 37 tables and fill them again —
 * with the foreign keys switched on — so the graph is what proves the
 * ordering.
 *
 * @return array<string, mixed>
 */
function seedBackupGraph(): array
{
    $unitType = UnitType::create(['name' => 'بیمارستان']);

    $parentUnit = Unit::create(['name' => 'اداره کل']);
    $childUnit = Unit::create([
        'name' => 'بیمارستان تست',
        'parent_id' => $parentUnit->id,
        'unit_type_id' => $unitType->id,
    ]);

    DB::table('unit_type_relationships')->insert([
        'child_unit_type_id' => $unitType->id,
        'allowed_parent_unit_type_id' => $unitType->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $person = Person::factory()->create([
        'n_code' => '1234567890',
        'u_id' => $childUnit->id,
    ]);

    $user = User::factory()->create(['id' => 1001, 'n_code' => $person->n_code]);

    DB::table('user_units')->insert([
        'user_id' => $user->id,
        'unit_id' => $childUnit->id,
        'role' => 'responsible',
        'is_primary' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $todo = Todo::factory()->create(['unit_id' => $childUnit->id]);
    DB::table('todos')->where('id', $todo->id)->update(['user_id' => $user->id]);

    $ticket = Ticket::factory()->create([
        'id' => 2001,
        'unit_id' => $childUnit->id,
        'user_id' => $user->id,
        'task_id' => $todo->id,
    ]);

    $commentId = DB::table('ticket_comments')->insertGetId([
        'ticket_id' => $ticket->id,
        'user_id' => $user->id,
        'parent_id' => null,
        'body' => 'اولین نظر',
        'is_system' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // A reply — a self-referencing foreign key inside one table.
    DB::table('ticket_comments')->insert([
        'ticket_id' => $ticket->id,
        'user_id' => $user->id,
        'parent_id' => $commentId,
        'body' => 'پاسخ',
        'is_system' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('activity_logs')->insert([
        'user_id' => $user->id,
        'type' => 'created',
        'subject_type' => Ticket::class,
        'subject_id' => $ticket->id,
        'description' => 'تیکت ساخته شد',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('notifications')->insert([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'type' => 'ticket_created',
        'title' => 'تیکت جدید',
        'body' => 'یک تیکت جدید دارید',
        'icon' => 'o-bell',
        'color' => 'text-info',
        'is_read' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $hardware = Hardware::factory()->create(['n_code' => $person->n_code]);

    DB::table('hardware_audits')->insert([
        'hardware_id' => $hardware->id,
        'user_id' => $user->id,
        'action' => 'created',
        'changes' => json_encode(['status' => ['قدیمی' => null, 'جدید' => 'فعال']]),
        'source' => 'web',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('daily_reports')->insert([
        'unit_id' => $childUnit->id,
        'report_date' => now()->toDateString(),
        'summary' => 'گزارش روزانه',
        'generated_by' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return [
        'unitType' => $unitType,
        'parentUnit' => $parentUnit,
        'childUnit' => $childUnit,
        'person' => $person,
        'user' => $user,
        'todo' => $todo,
        'ticket' => $ticket,
        'commentId' => $commentId,
        'hardware' => $hardware,
    ];
}

test('a full backup restores every table without a foreign key error', function () {
    seedBackupGraph();

    $archive = app(BackupService::class)->exportAll();
    $manifest = $this->backupZipJson($archive->path, 'manifest.json');

    $result = app(RestoreService::class)->restoreArchive($archive->path);

    expect($result->full)->toBeTrue();
    expect($result->tables)->toHaveCount(37);

    // Every table holds exactly what the file carried.
    foreach ($manifest['tables'] as $entry) {
        expect(DB::table($entry['table'])->count())->toBe($entry['rows'], "Table {$entry['table']} does not match the file.");
    }

    // The graph is back, in one piece.
    expect(DB::table('users')->where('id', 1001)->where('n_code', '1234567890')->count())->toBe(1);
    expect(DB::table('persons')->where('n_code', '1234567890')->count())->toBe(1);
    expect(DB::table('tickets')->where('id', 2001)->count())->toBe(1);
    expect(DB::table('ticket_comments')->where('ticket_id', 2001)->count())->toBe(2);
    expect(DB::table('ticket_comments')->whereNotNull('parent_id')->count())->toBe(1);
    expect(DB::table('user_units')->where('user_id', 1001)->count())->toBe(1);
    expect(DB::table('notifications')->where('user_id', 1001)->count())->toBe(1);
    expect(DB::table('hardware_audits')->where('user_id', 1001)->count())->toBe(1);
    expect(DB::table('daily_reports')->where('generated_by', 1001)->count())->toBe(1);
});

test('a full restore drops the rows that were written after the backup', function () {
    $graph = seedBackupGraph();

    $archive = app(BackupService::class)->exportAll();

    // A row that is NOT in the file — the restore has to remove it.
    $lateUnit = Unit::create(['name' => 'واحد دیرهنگام']);
    $latePerson = Person::factory()->create(['n_code' => '0987654321', 'u_id' => $lateUnit->id]);
    User::factory()->create(['id' => 1002, 'n_code' => $latePerson->n_code]);

    app(RestoreService::class)->restoreArchive($archive->path);

    expect(DB::table('units')->where('id', $lateUnit->id)->count())->toBe(0);
    expect(DB::table('persons')->where('n_code', '0987654321')->count())->toBe(0);
    expect(DB::table('users')->where('id', 1002)->count())->toBe(0);

    // ... and the rows that WERE in the file are still there.
    expect(DB::table('units')->where('id', $graph['childUnit']->id)->count())->toBe(1);
    expect(DB::table('users')->where('id', 1001)->count())->toBe(1);
});

test('an archive that carries only some tables is refused as a full backup', function () {
    seedBackupGraph();

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);

    // Two tables make the archive a FULL backup — but a full backup has to
    // carry all 37 of them. The name carries a random suffix: the backup
    // directory is shared by the parallel test workers, and a fixed name
    // would let one worker overwrite another one's archive.
    $partial = $this->backupMakeZip(
        storage_path('app/private/backup/partial-full-'.Str::random(8).'.zip'),
        [
            'persons.json' => $entries['persons.json'],
            'users.json' => $entries['users.json'],
            'manifest.json' => $entries['manifest.json'],
        ]
    );

    $before = DB::table('users')->count();

    expect(fn () => app(RestoreService::class)->restoreArchive($partial))
        ->toThrow(BackupValidationException::class);

    expect(DB::table('users')->count())->toBe($before);
});

test('a full backup of an empty database restores cleanly', function () {
    $archive = app(BackupService::class)->exportAll();

    $result = app(RestoreService::class)->restoreArchive($archive->path);

    expect($result->full)->toBeTrue();
    expect($result->rowCount)->toBe(0);

    foreach (app(TableRegistry::class)->tables() as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

test('a full restore can be applied twice with the same archive', function () {
    seedBackupGraph();

    $archive = app(BackupService::class)->exportAll();
    $manifest = $this->backupZipJson($archive->path, 'manifest.json');
    $expectedRows = array_sum(array_column($manifest['tables'], 'rows'));

    $first = app(RestoreService::class)->restoreArchive($archive->path);
    $second = app(RestoreService::class)->restoreArchive($archive->path);

    $unitsRows = collect($manifest['tables'])->firstWhere('table', 'units')['rows'];

    expect($first->full)->toBeTrue()
        ->and($second->full)->toBeTrue()
        ->and($first->rowCount)->toBe($expectedRows)
        ->and($second->rowCount)->toBe($expectedRows)
        ->and(DB::table('units')->count())->toBe($unitsRows)
        ->and(DB::table('hardwares')->where('n_code', '1234567890')->count())->toBe(1)
        ->and(DB::table('hardware_audits')->where('user_id', 1001)->count())->toBe(1);
});

test('a full restore leaves the sequences ready for the next create', function () {
    seedBackupGraph();

    $archive = app(BackupService::class)->exportAll();

    app(RestoreService::class)->restoreArchive($archive->path);

    $unit = Unit::create(['name' => 'واحد تازه']);

    expect($unit->id)->toBeGreaterThan(0);
    expect(DB::table('units')->where('id', $unit->id)->count())->toBe(1);
});

test('a full restore inserts a table larger than one chunk', function () {
    $graph = seedBackupGraph();

    // Put 3,000 hardware rows in the database through the per-table restore,
    // then back the whole database up and restore it again. 3,000 × 22
    // columns is 66,000 bind parameters: the full writer must batch them.
    app(RestoreService::class)->restoreArchive($this->backupMakeGeneratedZip(
        storage_path('app/private/backup/full-wide-hardwares-'.Str::random(8).'.zip'),
        'hardwares',
        3_000,
    ));

    expect(DB::table('hardwares')->count())->toBe(3_000);

    $archive = app(BackupService::class)->exportAll();
    $manifest = $this->backupZipJson($archive->path, 'manifest.json');
    $expectedRows = array_sum(array_column($manifest['tables'], 'rows'));

    $result = app(RestoreService::class)->restoreArchive($archive->path);

    expect($result->full)->toBeTrue();
    expect($result->rowCount)->toBe($expectedRows);
    expect(DB::table('hardwares')->count())->toBe(3_000);

    // The graph is back, in one piece.
    expect(DB::table('users')->where('id', 1001)->count())->toBe(1);
    expect(DB::table('tickets')->where('id', 2001)->count())->toBe(1);
    expect(DB::table('hardware_audits')
        ->where('hardware_id', $graph['hardware']->id)
        ->where('user_id', 1001)
        ->count())->toBe(1);
});

test('a full restore refuses an archive whose table rows do not match the manifest count', function () {
    seedBackupGraph();

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);
    $users = json_decode($entries['users.json'], true, 512, JSON_THROW_ON_ERROR);

    expect($users)->not->toBeEmpty();
    array_pop($users);
    $entries['users.json'] = json_encode($users, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    $tampered = $this->backupMakeZip(
        storage_path('app/private/backup/tampered-row-count-'.Str::random(8).'.zip'),
        $entries
    );

    $before = DB::table('users')->count();
    $caught = null;

    try {
        app(RestoreService::class)->restoreArchive($tampered);
    } catch (BackupValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(BackupValidationException::class);
    expect($caught->getMessage())->toContain('users');
    expect(DB::table('users')->count())->toBe($before);
});

test('a full restore accepts an older manifest without per-table row counts', function () {
    seedBackupGraph();

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);
    $manifest = $this->backupZipJson($archive->path, 'manifest.json');

    // Pre-count manifests listed table names only; no row-count metadata.
    $entries['manifest.json'] = json_encode([
        'version' => 1,
        'exported_at' => $manifest['exported_at'],
        'app_version' => $manifest['app_version'],
        'tables' => array_column($manifest['tables'], 'table'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    $legacy = $this->backupMakeZip(
        storage_path('app/private/backup/legacy-manifest-'.Str::random(8).'.zip'),
        $entries
    );

    $result = app(RestoreService::class)->restoreArchive($legacy);

    expect($result->full)->toBeTrue();
    expect($result->tables)->toHaveCount(37);
    expect(DB::table('users')->where('id', 1001)->count())->toBe(1);
});

test('a full backup accepts a parent in a later chunk and rejects a missing one', function () {
    for ($index = 1; $index <= 600; $index++) {
        Person::factory()->create(['n_code' => sprintf('1%09d', $index)]);
    }

    for ($index = 1; $index <= 600; $index++) {
        User::factory()->create(['id' => 1000 + $index, 'n_code' => sprintf('1%09d', $index)]);
    }

    $archive = app(BackupService::class)->exportAll();

    $result = app(RestoreService::class)->restoreArchive($archive->path);

    expect($result->full)->toBeTrue();
    expect(DB::table('persons')->count())->toBe(600);
    expect(DB::table('users')->count())->toBe(600);

    // One user now points at a person the file does not carry. The person
    // sits 600 rows into the file — past the first 500-value chunk.
    $entries = $this->backupZipEntries($archive->path);
    $users = json_decode($entries['users.json'], true);
    $users[0]['n_code'] = '0000000000';
    $entries['users.json'] = json_encode($users);

    $broken = $this->backupMakeZip(
        storage_path('app/private/backup/full-missing-parent-'.Str::random(8).'.zip'),
        $entries
    );

    expect(fn () => app(RestoreService::class)->restoreArchive($broken))
        ->toThrow(BackupValidationException::class);

    // Validation runs before the first write: nothing changed.
    expect(DB::table('users')->count())->toBe(600);
    expect(DB::table('users')->where('n_code', '0000000000')->count())->toBe(0);
});
