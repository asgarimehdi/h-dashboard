<?php

use App\Models\BackupRun;
use App\Models\Hardware;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use App\Support\Backup\TableRegistry;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();

    $this->unit = Unit::create(['name' => 'واحد تست']);
    $this->person = Person::create([
        'n_code' => '1234567890',
        'f_name' => 'تست', 'l_name' => 'کاربر',
        'u_id' => $this->unit->id,
        's_id' => 1, 't_id' => 1, 'e_id' => 1, 'r_id' => 1,
    ]);

    $this->user = User::factory()->create(['password' => Hash::make('password')]);
    $this->admin = User::factory()->create(['password' => Hash::make('password')]);
    $this->admin->assignRole('admin');

    // Membership (`user_units`) is the sole source of scope (#1830, owner
    // decision D1=B). The fixture must hold it explicitly instead of leaning
    // on the person's HR `u_id`, which is no longer an access grant.
    $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
    $this->admin->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
});

test('the backup section lists every registered table for an admin', function () {
    $this->actingAs($this->admin);

    $component = Livewire::test('backup.index')
        ->assertSee('بک‌آپ و بازگردانی جداول');

    foreach (app(TableRegistry::class)->tables() as $table) {
        $component->assertSee($table);
    }
});

test('a non admin is refused the table download', function () {
    $this->actingAs($this->user)
        ->get($this->signedBackupUrl('backup.table', ['table' => 'users']))
        ->assertForbidden();
});

test('a non admin is refused the full download', function () {
    $this->actingAs($this->user)
        ->get($this->signedBackupUrl('backup.full'))
        ->assertForbidden();
});

test('a guest is refused the table download', function () {
    $this->get($this->signedBackupUrl('backup.table', ['table' => 'users']))
        ->assertRedirect('/login');
});

test('an admin downloads the table backup as a zip', function () {
    $response = $this->actingAs($this->admin)
        ->get($this->signedBackupUrl('backup.table', ['table' => 'users']));

    $response->assertOk();
    expect($response->headers->get('content-disposition'))->toContain('backup-users-');
});

test('an admin downloads the full backup as a zip', function () {
    $response = $this->actingAs($this->admin)
        ->get($this->signedBackupUrl('backup.full'));

    $response->assertOk();
    expect($response->headers->get('content-disposition'))->toContain('backup-full-');
});

test('an unknown table is not downloadable', function () {
    $this->actingAs($this->admin)
        ->get($this->signedBackupUrl('backup.table', ['table' => 'cache']))
        ->assertNotFound();
});

test('the download button is a signed plain link and not a livewire action', function () {
    $this->actingAs($this->admin);

    $html = Livewire::test('backup.index')->html();

    // #2049 — every link to the two download routes is signed (relative, with
    // an `expires` stamp), never a bare `route('backup…')` URL.
    expect($html)->toContain('/tools/backup/table/users?expires=')
        ->and($html)->toContain('/tools/backup/full?expires=')
        ->and($html)->not->toContain('wire:click="backupTable');

    preg_match('~href="(/tools/backup/table/users\?[^"]+)"~', $html, $matches);

    expect($matches)->not->toBeEmpty();
    expect(html_entity_decode($matches[1], ENT_QUOTES))->toContain('signature=');
});

test('a non admin cannot run the restore action', function () {
    $archive = app(BackupService::class)->exportTable('users');

    $file = UploadedFile::fake()->createWithContent(
        'backup-users.zip',
        (string) file_get_contents($archive->path)
    );

    // #2288: the admin role is re-checked in-component on every update, so
    // mount as admin, stage the restore, then drop the role mid-session.
    $component = Livewire::actingAs($this->admin)
        ->test('backup.index')
        ->set('backupFile', $file)
        ->set('restoreTarget', 'users');

    $this->admin->removeRole('admin');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $component
        ->call('restoreBackup')
        ->assertForbidden();
});

test('an admin restores a table from an uploaded zip', function () {
    $archive = app(BackupService::class)->exportTable('users');
    $rows = $this->backupZipJson($archive->path, 'users.json');

    $file = UploadedFile::fake()->createWithContent(
        'backup-users.zip',
        (string) file_get_contents($archive->path)
    );

    Livewire::actingAs($this->admin)
        ->test('backup.index')
        ->set('backupFile', $file)
        ->set('restoreTarget', 'users')
        ->set('confirmPassword', 'password')
        ->call('restoreBackup')
        ->assertHasNoErrors();

    expect(DB::table('users')->count())->toBe(count($rows));
});

test('an admin restores a 600-row table from an uploaded zip', function () {
    Hardware::factory()->create();

    $path = $this->backupMakeGeneratedZip(
        storage_path('app/private/backup/livewire-hardwares-'.Str::random(8).'.zip'),
        'hardwares',
        600,
    );

    $file = UploadedFile::fake()->createWithContent(
        'backup-hardwares.zip',
        (string) file_get_contents($path)
    );

    Livewire::actingAs($this->admin)
        ->test('backup.index')
        ->set('backupFile', $file)
        ->set('restoreTarget', 'hardwares')
        ->set('confirmPassword', 'password')
        ->call('restoreBackup')
        ->assertHasNoErrors();

    expect(DB::table('hardwares')->count())->toBe(600);
});

test('a broken zip fails with a persian error and changes nothing', function () {
    $before = DB::table('users')->count();

    $file = UploadedFile::fake()->createWithContent('broken.zip', 'this is not a zip');

    Livewire::actingAs($this->admin)
        ->test('backup.index')
        ->set('backupFile', $file)
        ->set('restoreTarget', 'users')
        ->set('confirmPassword', 'password')
        ->call('restoreBackup')
        ->assertHasNoErrors();

    expect(DB::table('users')->count())->toBe($before);
});

test('an archive with a null id is refused with a persian error and changes nothing', function () {
    $archive = app(BackupService::class)->exportTable('users');
    $rows = $this->backupZipJson($archive->path, 'users.json');
    $rows[0]['id'] = null;

    $broken = $this->backupMakeZip(
        storage_path('app/private/backup/null-id-livewire-'.Str::random(8).'.zip'),
        ['users.json' => json_encode($rows)]
    );

    $before = json_encode(DB::table('users')->orderBy('id')->get());

    $file = UploadedFile::fake()->createWithContent(
        'backup-users.zip',
        (string) file_get_contents($broken)
    );

    Livewire::actingAs($this->admin)
        ->test('backup.index')
        ->set('backupFile', $file)
        ->set('restoreTarget', 'users')
        ->set('restoreConfirmed', true)
        ->set('confirmPassword', 'password')
        ->call('restoreBackup')
        ->assertHasNoErrors();

    expect(json_encode(DB::table('users')->orderBy('id')->get()))->toBe($before);
});

test('the warning about the users table is shown when users is the target', function () {
    $this->actingAs($this->admin);

    Livewire::test('backup.index')
        ->set('restoreTarget', 'users')
        ->assertSee('نقش‌ها و مجوزها، توکن‌ها و نشست‌های وب همهٔ حساب‌های پیش از بازگردانی باطل می‌شوند و بازنمی‌گردند');

    Livewire::test('backup.index')
        ->set('restoreTarget', 'tickets')
        ->assertDontSee('نقش‌ها و مجوزها، توکن‌ها و نشست‌های وب همهٔ حساب‌های پیش از بازگردانی باطل می‌شوند و بازنمی‌گردند');
});

test('the users restore only runs after the warning was confirmed', function () {
    $archive = app(BackupService::class)->exportTable('users');

    $file = UploadedFile::fake()->createWithContent(
        'backup-users.zip',
        (string) file_get_contents($archive->path)
    );

    Livewire::actingAs($this->admin)
        ->test('backup.index')
        ->set('backupFile', $file)
        ->set('restoreTarget', 'users')
        ->set('confirmPassword', 'password')
        ->call('restoreBackup')
        ->assertSet('restoreConfirmed', false);

    Livewire::actingAs($this->admin)
        ->test('backup.index')
        ->set('backupFile', $file)
        ->set('restoreTarget', 'users')
        ->set('restoreConfirmed', true)
        ->set('confirmPassword', 'password')
        ->call('restoreBackup')
        ->assertHasNoErrors();
});

test('the backup page shows the latest scheduled run status and failure', function () {
    BackupRun::create([
        'status' => BackupRun::STATUS_SUCCESS,
        'archive' => 'backup-full-20261201-020000-aaaaaaaa.zip',
    ]);

    $this->actingAs($this->admin);

    Livewire::test('backup.index')
        ->assertSee('آخرین بک‌آپ خودکار')
        ->assertSee('موفق');

    BackupRun::create([
        'status' => BackupRun::STATUS_FAILURE,
        'message' => 'پوشهٔ بک‌آپ ساخته نشد',
    ]);

    Livewire::test('backup.index')
        ->assertSee('ناموفق')
        ->assertSee('پوشهٔ بک‌آپ ساخته نشد');
});

test('the backup page shows a warning run with its message', function () {
    BackupRun::create([
        'status' => BackupRun::STATUS_WARNING,
        'archive' => 'backup-full-20261201-020000-bbbbbbbb.zip',
        'message' => '2 فایل پیوست گمشده یا نامعتبر در بک‌آپ رد شد؛ آرشیو ناقص است.',
    ]);

    $this->actingAs($this->admin);

    Livewire::test('backup.index')
        ->assertSee('هشدار')
        ->assertSee('backup-full-20261201-020000-bbbbbbbb.zip')
        ->assertSee('2 فایل پیوست گمشده');
});

test('non-admin does not see the backup menu item', function () {
    $this->actingAs($this->user);

    $html = $this->get('/dashboard')->assertOk()->getContent();

    expect($html)->not->toContain('بک‌آپ جدول‌ها');
});

test('non-admin gets 403 on /tools/backup', function () {
    $this->actingAs($this->user)
        ->get('/tools/backup')
        ->assertForbidden();
});

test('non-admin gets 403 on backup.table route', function () {
    $this->actingAs($this->user)
        ->get($this->signedBackupUrl('backup.table', ['table' => 'users']))
        ->assertForbidden();
});

test('non-admin gets 403 on backup.full route', function () {
    $this->actingAs($this->user)
        ->get($this->signedBackupUrl('backup.full'))
        ->assertForbidden();
});

// --- #2047: a restore needs a fresh password confirmation every time ---

test('#2047: restore without a password confirmation replaces nothing and opens the prompt', function () {
    Hardware::factory()->create(['pc_name' => 'archived-row']);

    $archive = app(BackupService::class)->exportTable('hardwares');
    $rows = $this->backupZipJson($archive->path, 'hardwares.json');

    // Created AFTER the archive, so a blocked restore leaves one extra row.
    Hardware::factory()->create(['pc_name' => 'extra-row']);
    $before = DB::table('hardwares')->count();
    expect($before)->toBe(count($rows) + 1);

    $file = UploadedFile::fake()->createWithContent(
        'backup-hardwares.zip',
        (string) file_get_contents($archive->path)
    );

    Livewire::actingAs($this->admin)
        ->test('backup.index')
        ->set('backupFile', $file)
        ->set('restoreTarget', 'hardwares')
        ->call('restoreBackup')
        ->assertSet('showPasswordConfirmModal', true);

    expect(DB::table('hardwares')->count())->toBe($before);
});

test('#2047: restore with a wrong password is rejected and replaces nothing', function () {
    Hardware::factory()->create(['pc_name' => 'archived-row']);

    $archive = app(BackupService::class)->exportTable('hardwares');
    Hardware::factory()->create(['pc_name' => 'extra-row']);
    $before = DB::table('hardwares')->count();

    $file = UploadedFile::fake()->createWithContent(
        'backup-hardwares.zip',
        (string) file_get_contents($archive->path)
    );

    Livewire::actingAs($this->admin)
        ->test('backup.index')
        ->set('backupFile', $file)
        ->set('restoreTarget', 'hardwares')
        ->set('confirmPassword', 'wrong-password')
        ->call('restoreBackup')
        ->assertHasErrors(['confirmPassword']);

    expect(DB::table('hardwares')->count())->toBe($before);
});

test('#2047: restore with the correct password proceeds and a later restore prompts again', function () {
    Hardware::factory()->create(['pc_name' => 'archived-row']);

    $archive = app(BackupService::class)->exportTable('hardwares');
    $rows = $this->backupZipJson($archive->path, 'hardwares.json');

    $file = UploadedFile::fake()->createWithContent(
        'backup-hardwares.zip',
        (string) file_get_contents($archive->path)
    );

    Livewire::actingAs($this->admin)
        ->test('backup.index')
        ->set('backupFile', $file)
        ->set('restoreTarget', 'hardwares')
        ->set('confirmPassword', 'password')
        ->call('restoreBackup')
        ->assertHasNoErrors();

    expect(DB::table('hardwares')->count())->toBe(count($rows));

    // Owner decision #1: restore is confirmed fresh each time, not once per
    // session timeout.
    Livewire::actingAs($this->admin)
        ->test('backup.index')
        ->set('backupFile', $file)
        ->set('restoreTarget', 'hardwares')
        ->call('restoreBackup')
        ->assertSet('showPasswordConfirmModal', true);
});

test('#2324: a restore refused because another restore is running shows a persian error and changes nothing', function () {
    Hardware::factory()->create(['pc_name' => 'archived-row']);

    $archive = app(BackupService::class)->exportTable('hardwares');
    Hardware::factory()->create(['pc_name' => 'extra-row']);
    $before = DB::table('hardwares')->count();

    $file = UploadedFile::fake()->createWithContent(
        'backup-hardwares.zip',
        (string) file_get_contents($archive->path)
    );

    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL advisory locks are required for this test.');
    }

    config(['database.connections.pgsql_probe' => config('database.connections.pgsql')]);
    DB::purge('pgsql_probe');
    $probe = DB::connection('pgsql_probe');

    try {
        $probe->beginTransaction();
        $probe->selectOne('SELECT pg_advisory_xact_lock(?) AS held', [RestoreService::RESTORE_LOCK_KEY]);

        $component = Livewire::actingAs($this->admin)
            ->test('backup.index')
            ->set('backupFile', $file)
            ->set('restoreTarget', 'hardwares')
            ->set('confirmPassword', 'password')
            ->call('restoreBackup')
            ->assertHasNoErrors();

        $expressions = array_column($component->effects['xjs'] ?? [], 'expression');
        $messages = array_map(static function (string $expression): string {
            $inner = json_decode(substr($expression, strlen('toast('), -1), true);

            return (string) ($inner['toast']['title'] ?? '');
        }, $expressions);

        expect(implode(' | ', $messages))->toContain('بازگردانی دیگری');
        expect(DB::table('hardwares')->count())->toBe($before);
        expect($component->get('backupFile'))->not->toBeNull();
    } finally {
        if ($probe->transactionLevel() > 0) {
            $probe->rollBack();
        }

        DB::purge('pgsql_probe');
    }
});
