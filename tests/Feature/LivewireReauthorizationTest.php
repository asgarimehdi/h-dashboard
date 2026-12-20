<?php

use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2288 — the #975/#1632 remainder, from the #2265 audit (finding 1).
 *
 * The read-only pages fixed by #1632 got a single `boot()` guard. The pages
 * below were left out because they also own mutators: every write re-checks
 * its permission, but the READ/render path (a public data method, a filter
 * `set`, a computed rendered from `with()`) did not. Livewire's route
 * middleware runs once on the full page load and never on
 * `POST /livewire/update`, so a holder whose route permission was revoked
 * mid-session could keep pulling the page's data from the open tab.
 *
 * Each component now carries one `boot()` guard that mirrors its route gate.
 * Livewire runs `boot()` on mount AND on hydrate, before `mount()`/`hydrate()`
 * and before any client-callable public method, so one guard closes the whole
 * surface.
 *
 * The contract each revoke test proves:
 *
 *   1. MOUNT the component while the gate permission is still held.
 *   2. REVOKE the permission and flush Spatie's cache.
 *   3. Trigger an update on the SAME mounted instance (the open-tab
 *      reproduction) and assert 403.
 *
 * The positive tests are not decoration: Spatie answers `false` for an
 * unknown permission name, so a typo would fail CLOSED and every negative
 * test would still pass while the page is locked for legitimate holders.
 */
uses(TestCase::class, RefreshDatabase::class);
uses(InteractsWithTestSetup::class);

beforeEach(function () {
    // #2411: legacy suite exercises the enabled modules.
    config(['features.tickets' => true]);
    config(['features.zabbix' => true]);
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();

    // `units.index` mounts through `determineUserLevel()` and reads the unit
    // type/region tables. Mirrors `RevokedPermissionMutatorTest::beforeEach()`.
    DB::table('unit_types')->insert([
        ['id' => 1, 'name' => 'وزارت بهداشت', 'created_at' => now(), 'updated_at' => now()],
        ['id' => 2, 'name' => 'دانشگاه علوم پزشکی', 'created_at' => now(), 'updated_at' => now()],
        ['id' => 3, 'name' => 'معاونت بهداشت', 'created_at' => now(), 'updated_at' => now()],
        ['id' => 4, 'name' => 'شبکه بهداشت', 'created_at' => now(), 'updated_at' => now()],
        ['id' => 5, 'name' => 'مرکز خدمات جامع سلامت شهری', 'created_at' => now(), 'updated_at' => now()],
    ]);

    DB::table('unit_type_relationships')->insert([
        ['child_unit_type_id' => 2, 'allowed_parent_unit_type_id' => 1, 'created_at' => now(), 'updated_at' => now()],
        ['child_unit_type_id' => 3, 'allowed_parent_unit_type_id' => 2, 'created_at' => now(), 'updated_at' => now()],
        ['child_unit_type_id' => 4, 'allowed_parent_unit_type_id' => 3, 'created_at' => now(), 'updated_at' => now()],
        ['child_unit_type_id' => 5, 'allowed_parent_unit_type_id' => 4, 'created_at' => now(), 'updated_at' => now()],
    ]);

    DB::table('regions')->insert([
        ['id' => 1, 'name' => 'استان تست', 'type' => 'province', 'parent_id' => null, 'created_at' => now(), 'updated_at' => now()],
        ['id' => 2, 'name' => 'شهرستان الف', 'type' => 'county', 'parent_id' => 1, 'created_at' => now(), 'updated_at' => now()],
    ]);

    foreach (['unit_types', 'regions'] as $table) {
        DB::statement("SELECT setval('{$table}_id_seq', (SELECT MAX(id) FROM {$table}), true)");
    }

    DB::statement("SELECT setval('units_id_seq', GREATEST(COALESCE((SELECT MAX(id) FROM units), 1), 1))");
});

/**
 * Mount while the gate is held, revoke, flush Spatie's cache, and return the
 * ALREADY-MOUNTED instance — the open-tab reproduction.
 *
 * @param  array<string>  $abilities
 * @return array{0: Testable, 1: User}
 */
function revokedReauthorizationTab(string $component, array $abilities, array $params = []): array
{
    ['user' => $user] = test()->createUserWithUnit($abilities);
    test()->actingAs($user);

    $instance = Livewire::test($component, $params)->assertStatus(200);

    foreach ($abilities as $ability) {
        $user->revokePermissionTo($ability);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return [$instance, $user];
}

/**
 * One row per component named in #2288 finding 1: the component, the gate its
 * route uses, and a probe that forces an update request.
 *
 * `tickets.ticket-comments` has no route of its own; it is rendered inside
 * `tickets.inbox`, whose gate is `view_assigned_tickets`.
 */
dataset('reauthorizedComponents', [
    'hardware.index' => ['hardware.index', ['manage_hardware'], fn (Testable $c) => $c->set('search', 'x')],
    'users.index' => ['users.index', ['manage_users'], fn (Testable $c) => $c->set('search', 'x')],
    'units.index' => ['units.index', ['organization'], fn (Testable $c) => $c->set('search', 'x')],
    'kargozini.person' => ['kargozini.person', ['manage_personnel'], fn (Testable $c) => $c->set('search', 'x')],
    'tickets.inbox' => ['tickets.inbox', ['view_assigned_tickets'], fn (Testable $c) => $c->set('search', 'x')],
    'tickets.create' => ['tickets.create', ['create_ticket'], fn (Testable $c) => $c->set('search', 'x')],
    'tickets.ticket-comments' => ['tickets.ticket-comments', ['view_assigned_tickets'], fn (Testable $c) => $c->set('body', 'x')],
    'todo.todo' => ['todo.todo', ['calendar'], fn (Testable $c) => $c->call('fetchEvents', '2026-10-01', '2026-10-31')],
    'maintenance.index' => ['maintenance.index', ['manage_hardware'], fn (Testable $c) => $c->set('search', 'x')],
    'it.zabbix-devices' => ['it.zabbix-devices', ['manage_zabbix'], fn (Testable $c) => $c->set('search', 'x')],
    'roles.index' => ['roles.index', ['manage_roles'], fn (Testable $c) => $c->set('search', 'x')],
    'permissions.index' => ['permissions.index', ['manage_roles'], fn (Testable $c) => $c->set('search', 'x')],
    'disease.manage' => ['disease.manage', ['manage_diseases'], fn (Testable $c) => $c->set('search', 'x')],
    'kargozini.estekhdam' => ['kargozini.estekhdam', ['kargozini'], fn (Testable $c) => $c->set('search', 'x')],
    'kargozini.radif' => ['kargozini.radif', ['kargozini'], fn (Testable $c) => $c->set('search', 'x')],
    'kargozini.semat' => ['kargozini.semat', ['kargozini'], fn (Testable $c) => $c->set('search', 'x')],
    'kargozini.tahsil' => ['kargozini.tahsil', ['kargozini'], fn (Testable $c) => $c->set('search', 'x')],
    'disease.index' => ['disease.index', ['manage_diseases'], fn (Testable $c) => $c->call('diseaseOptions')],
    'disease.create' => ['disease.create', ['manage_diseases'], fn (Testable $c) => $c->call('diseaseOptions')],
    'disease.patients' => ['disease.patients', ['manage_diseases'], fn (Testable $c) => $c->call('genderOptions')],
]);

test('an update request is refused after the page permission is revoked', function (string $component, array $abilities, Closure $probe) {
    [$instance] = revokedReauthorizationTab($component, $abilities);

    $probe($instance)->assertForbidden();
})->with('reauthorizedComponents');

test('a holder of the page permission can still mount and read', function (string $component, array $abilities, Closure $probe) {
    ['user' => $user] = $this->createUserWithUnit($abilities);
    $this->actingAs($user);

    $instance = Livewire::test($component)->assertStatus(200);

    $probe($instance)->assertStatus(200);
})->with('reauthorizedComponents');

test('kargozini.person accepts either half of its union gate', function (string $ability) {
    ['user' => $user] = $this->createUserWithUnit([$ability]);
    $this->actingAs($user);

    Livewire::test('kargozini.person')
        ->assertStatus(200)
        ->set('search', 'x')
        ->assertStatus(200);
})->with(['kargozini', 'manage_personnel']);

test('kargozini.person refuses an update once both halves are revoked', function () {
    ['user' => $user] = $this->createUserWithUnit(['kargozini', 'manage_personnel']);
    $this->actingAs($user);

    $instance = Livewire::test('kargozini.person')->assertStatus(200);

    $user->revokePermissionTo('kargozini');
    $user->revokePermissionTo('manage_personnel');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $instance->set('search', 'x')->assertForbidden();
});

test('a user with neither half of the kargozini.person union gate is refused', function () {
    ['user' => $user] = $this->createUserWithUnit(['organization']);
    $this->actingAs($user);

    Livewire::test('kargozini.person')->assertStatus(403);
});

// ======================================================================
// backup.index — the route is `role:admin`, not a permission
// ======================================================================

test('backup.index refuses an update after the admin role is removed', function () {
    ['user' => $admin] = $this->createUserWithUnit([], 'admin');
    $this->actingAs($admin);

    $instance = Livewire::test('backup.index')->assertStatus(200);

    $admin->removeRole('admin');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $instance->set('restoreTarget', 'users')->assertForbidden();
});

test('backup.index refuses a non-admin mount', function () {
    ['user' => $user] = $this->createUserWithUnit(['manage_users']);
    $this->actingAs($user);

    Livewire::test('backup.index')->assertStatus(403);
});

// ======================================================================
// units.index::toggleTicketCapability — the #2288 finding 2
// ======================================================================

test('toggleTicketCapability is refused after organization is revoked', function () {
    ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization', 'manage_unit_tickets']);
    $this->actingAs($user);

    $target = Unit::factory()->create([
        'name' => 'واحد-تیکت-۲۲۸۸',
        'parent_id' => $unit->id,
        'can_receive_tickets' => false,
    ]);

    $instance = Livewire::test('units.index')->assertStatus(200);

    $user->revokePermissionTo('organization');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $instance->call('toggleTicketCapability', $target->id)->assertForbidden();

    $this->assertDatabaseHas('units', ['id' => $target->id, 'can_receive_tickets' => false]);
});

test('toggleTicketCapability still works for a holder of both permissions', function () {
    ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization', 'manage_unit_tickets']);
    $this->actingAs($user);

    $target = Unit::factory()->create([
        'name' => 'واحد-تیکت-مجاز-۲۲۸۸',
        'parent_id' => $unit->id,
        'can_receive_tickets' => false,
    ]);

    Livewire::test('units.index')
        ->call('toggleTicketCapability', $target->id)
        ->assertStatus(200);

    $this->assertDatabaseHas('units', ['id' => $target->id, 'can_receive_tickets' => true]);
});

test('toggleTicketCapability still refuses a holder without manage_unit_tickets', function () {
    ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
    $this->actingAs($user);

    $target = Unit::factory()->create([
        'name' => 'واحد-تیکت-بدون-مجوز-۲۲۸۸',
        'parent_id' => $unit->id,
        'can_receive_tickets' => false,
    ]);

    Livewire::test('units.index')
        ->call('toggleTicketCapability', $target->id);

    $this->assertDatabaseHas('units', ['id' => $target->id, 'can_receive_tickets' => false]);
});

// ======================================================================
// Static pin — every component named in #2288 carries the route's gate
// ======================================================================

test('every mutator-bearing page pins the same gate its route uses', function () {
    $single = [
        'resources/views/livewire/hardware/index.blade.php' => 'manage_hardware',
        'resources/views/livewire/users/index.blade.php' => 'manage_users',
        'resources/views/livewire/units/index.blade.php' => 'organization',
        'resources/views/livewire/tickets/⚡inbox.blade.php' => 'view_assigned_tickets',
        'resources/views/livewire/tickets/⚡create.blade.php' => 'create_ticket',
        'resources/views/livewire/tickets/ticket-comments.blade.php' => 'view_assigned_tickets',
        'resources/views/livewire/todo/todo.blade.php' => 'calendar',
        'resources/views/livewire/maintenance/index.blade.php' => 'manage_hardware',
        'resources/views/livewire/it/zabbix-devices.blade.php' => 'manage_zabbix',
        'resources/views/livewire/roles/index.blade.php' => 'manage_roles',
        'resources/views/livewire/permissions/index.blade.php' => 'manage_roles',
        'resources/views/livewire/disease/manage.blade.php' => 'manage_diseases',
        'resources/views/livewire/disease/index.blade.php' => 'manage_diseases',
        'resources/views/livewire/disease/create.blade.php' => 'manage_diseases',
        'resources/views/livewire/disease/patients.blade.php' => 'manage_diseases',
        'resources/views/livewire/kargozini/estekhdam.blade.php' => 'kargozini',
        'resources/views/livewire/kargozini/radif.blade.php' => 'kargozini',
        'resources/views/livewire/kargozini/semat.blade.php' => 'kargozini',
        'resources/views/livewire/kargozini/tahsil.blade.php' => 'kargozini',
    ];

    foreach ($single as $file => $permission) {
        $contents = file_get_contents(base_path($file));
        $this->assertIsString($contents);
        $this->assertMatchesRegularExpression('/public function boot\(\): void/', $contents, "{$file} has no boot() guard");

        // The guard is the FIRST authorize() in the file — a mutator's own
        // check further down must not stand in for a missing boot().
        preg_match("/public function boot\(\): void\s*\{[^}]*authorize\('([^']+)'\)/s", $contents, $match);
        $this->assertNotEmpty($match, "{$file} has no authorize() inside boot()");
        $this->assertSame($permission, $match[1], "{$file} authorizes '{$match[1]}' in boot() instead of '{$permission}'");
    }

    $union = [
        'resources/views/livewire/kargozini/person.blade.php' => ['kargozini', 'manage_personnel'],
    ];

    foreach ($union as $file => $abilities) {
        $contents = file_get_contents(base_path($file));
        $this->assertIsString($contents);
        $this->assertMatchesRegularExpression('/public function boot\(\): void/', $contents, "{$file} has no boot() guard");
        preg_match('/canAny\(\[([^\]]+)\]\)/', $contents, $match);
        $this->assertNotEmpty($match, "{$file} has no canAny() union guard");
        foreach ($abilities as $ability) {
            $this->assertStringContainsString("'{$ability}'", $match[1], "{$file} is missing '{$ability}'");
        }
    }

    $backup = file_get_contents(base_path('resources/views/livewire/backup/index.blade.php'));
    $this->assertIsString($backup);
    $this->assertMatchesRegularExpression('/public function boot\(\): void/', $backup);
    $this->assertMatchesRegularExpression('/public function boot\(\): void\s*\{[^}]*isAdmin\(\)/s', $backup, 'backup.index boot() must use isAdmin() (the route is role:admin)');
});
