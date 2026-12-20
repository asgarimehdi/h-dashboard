<?php

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(User::class);

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->seedLookupTables();

    $this->unit = Unit::create(['name' => 'واحد تست']);
    $this->person = Person::create([
        'n_code' => '1234567890',
        'f_name' => 'تست',
        'l_name' => 'کاربر',
        'u_id' => $this->unit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);

    $this->user = User::factory()->create([
        'n_code' => '1234567890',
        'password' => Hash::make('password'),
    ]);
    $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

    // #2047/#2075: these tests target permission behaviour, not the step-up
    // gate; the #2075 block below clears this when it exercises the gate.
    $this->confirmedPasswordSession();
});

test('guest is redirected from permissions page', function () {
    $this->get('/permissions')->assertRedirect('/login');
});

test('permissions page returns 403 without permission', function () {
    $this->actingAs($this->user);
    $this->get('/permissions')->assertStatus(403);
});

test('permissions page loads for authorized user', function () {
    $this->actingAs($this->user);
    $this->user->givePermissionTo('manage_roles');

    Livewire::test('permissions/index')->assertStatus(200);
});

test('permissions search resets pagination to page one (issue #2338)', function () {
    $this->user->givePermissionTo('manage_roles');

    Permission::create(['name' => 'reset_page_perm_a', 'label' => 'دسترسی آلفا']);
    Permission::create(['name' => 'reset_page_perm_b', 'label' => 'دسترسی بتا']);

    Livewire::actingAs($this->user)
        ->test('permissions/index')
        ->set('perPage', 1)
        ->call('gotoPage', 2)
        ->set('search', 'reset_page_perm_a')
        ->assertViewHas('permissions', fn ($p) => $p->currentPage() === 1 && $p->total() === 1)
        ->assertSee('دسترسی آلفا');
});

test('#2407: permissions listing starts with an empty search and no hidden password field', function () {
    $this->user->givePermissionTo('manage_roles');

    Permission::create(['name' => 'fresh_perm_a', 'label' => 'مجوز آلفا']);
    Permission::create(['name' => 'fresh_perm_b', 'label' => 'مجوز بتا']);

    $component = Livewire::actingAs($this->user)
        ->test('permissions/index')
        ->assertSet('search', '')
        ->assertSee('مجوز آلفا')
        ->assertSee('مجوز بتا')
        ->assertSeeHtml('autocomplete="off"')
        ->assertDontSeeHtml('type="password"');

    $component->set('showPasswordConfirmModal', true)
        ->assertSeeHtml('type="password"');

    $component->set('showPasswordConfirmModal', false)
        ->set('search', 'fresh_perm_a')
        ->assertSee('مجوز آلفا')
        ->assertDontSee('مجوز بتا');
});

// ======================================================================
// #1921 — delegation ceiling on permissions.index
// ======================================================================

test('#1921: a non-admin cannot delete an assigned permission', function () {
    ['user' => $actor] = $this->createUserWithUnit(['manage_roles']);

    // Assign it to a role so the delete would strip a real holder.
    Role::create(['name' => 'holderrole', 'label' => 'دارنده'])->givePermissionTo('organization');
    $permission = Permission::findByName('organization');

    Livewire::actingAs($actor)->test('permissions/index')
        ->call('delete', $permission->id)
        ->assertForbidden();

    $this->assertDatabaseHas('permissions', ['id' => $permission->id]);
});

test('#1921: a non-admin cannot delete a directly-assigned permission', function () {
    $permission = Permission::create(['name' => 'direct_only', 'label' => 'فقط مستقیم']);

    ['user' => $target] = $this->createUserWithUnit([]);
    $target->givePermissionTo('direct_only');

    ['user' => $actor] = $this->createUserWithUnit(['manage_roles']);

    Livewire::actingAs($actor)->test('permissions/index')
        ->call('delete', $permission->id)
        ->assertForbidden();

    $this->assertDatabaseHas('permissions', ['id' => $permission->id]);
});

test('#1921: a non-admin can delete an unassigned permission', function () {
    $permission = Permission::create(['name' => 'unused_perm', 'label' => 'بدون تخصیص']);

    ['user' => $actor] = $this->createUserWithUnit(['manage_roles']);

    Livewire::actingAs($actor)->test('permissions/index')
        ->call('delete', $permission->id);

    $this->assertDatabaseMissing('permissions', ['id' => $permission->id]);
});

test('#1921: a non-admin cannot rename a permission it does not hold', function () {
    ['user' => $actor] = $this->createUserWithUnit(['manage_roles', 'calendar']);
    $permission = Permission::findByName('manage_hardware');

    Livewire::actingAs($actor)->test('permissions/index')
        ->call('editPermission', $permission->id)
        ->set('name', 'hardwarehijacked')
        ->call('updatePermission')
        ->assertForbidden();

    $this->assertDatabaseHas('permissions', [
        'id' => $permission->id,
        'name' => 'manage_hardware',
    ]);
});

test('#1921: a non-admin cannot rename its own permission into a gate it does not hold', function () {
    ['user' => $actor] = $this->createUserWithUnit(['manage_roles', 'calendar']);

    // Simulate the freed name: the pivot is keyed by permission id, so deleting
    // the seeded `organization` row directly is what the attack does first.
    Permission::findByName('organization')->delete();

    $calendar = Permission::findByName('calendar');

    Livewire::actingAs($actor)->test('permissions/index')
        ->call('editPermission', $calendar->id)
        ->set('name', 'organization')
        ->call('updatePermission')
        ->assertForbidden();

    $this->assertDatabaseHas('permissions', ['id' => $calendar->id, 'name' => 'calendar']);
    $this->assertDatabaseMissing('permissions', ['name' => 'organization']);
});

test('#1921: an admin can delete and rename a non-critical permission', function () {
    ['user' => $admin] = $this->createUserWithUnit(['manage_roles'], 'admin');

    $calendar = Permission::findByName('calendar');

    Livewire::actingAs($admin)->test('permissions/index')
        ->call('editPermission', $calendar->id)
        ->set('name', 'calendarrenamed')
        ->call('updatePermission')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('permissions', ['id' => $calendar->id, 'name' => 'calendarrenamed']);

    $organization = Permission::findByName('organization');

    Livewire::actingAs($admin)->test('permissions/index')
        ->call('delete', $organization->id);

    $this->assertDatabaseMissing('permissions', ['id' => $organization->id]);
});

test('#1921: no one can delete or rename the manage_roles gate', function () {
    ['user' => $admin] = $this->createUserWithUnit(['manage_roles'], 'admin');
    $gate = Permission::findByName('manage_roles');

    Livewire::actingAs($admin)->test('permissions/index')
        ->call('delete', $gate->id)
        ->assertForbidden();

    Livewire::actingAs($admin)->test('permissions/index')
        ->call('editPermission', $gate->id)
        ->set('name', 'managerolesrenamed')
        ->set('label', 'برچسب تازه')
        ->call('updatePermission')
        ->assertForbidden();

    $this->assertDatabaseHas('permissions', ['id' => $gate->id, 'name' => 'manage_roles']);
});

/*
 * ---------------------------------------------------------------------------
 * Issue #2075 — step-up authentication on permission CRUD (owner decision #3)
 * ---------------------------------------------------------------------------
 * `createPermission` is always gated; `updatePermission` only when the NAME
 * changes (the access identity), never for a label-only edit. Deleting a
 * permission stays ungated (owner decision #4 — it takes privilege away).
 */
test('#2075: createPermission asks for the password before writing when the session is not confirmed', function () {
    Session::forget('auth.password_confirmed_at');

    ['user' => $admin] = $this->createUserWithUnit(['manage_roles'], 'admin');

    Livewire::actingAs($admin)->test('permissions/index')
        ->set('name', 'gated-permission')
        ->set('label', 'دسترسی گیت شده')
        ->call('createPermission')
        ->assertSet('showPasswordConfirmModal', true);

    $this->assertDatabaseMissing('permissions', ['name' => 'gated-permission']);
});

test('#2075: confirming through the modal writes the permission', function () {
    Session::forget('auth.password_confirmed_at');

    ['user' => $admin] = $this->createUserWithUnit(['manage_roles'], 'admin');

    $component = Livewire::actingAs($admin)->test('permissions/index')
        ->set('name', 'confirmed-permission')
        ->set('label', 'دسترسی تایید شده')
        ->call('createPermission')
        ->assertSet('showPasswordConfirmModal', true);

    $this->assertDatabaseMissing('permissions', ['name' => 'confirmed-permission']);

    $component
        ->set('confirmPassword', 'password')
        ->call('confirmPermissionSave')
        ->assertHasNoErrors()
        ->assertSet('showPasswordConfirmModal', false);

    $this->assertDatabaseHas('permissions', ['name' => 'confirmed-permission']);
    expect(session('auth.password_confirmed_at'))->not->toBeNull();
});

test('#2075: a permission rename is blocked without confirmation and applied with it', function () {
    Session::forget('auth.password_confirmed_at');

    ['user' => $admin] = $this->createUserWithUnit(['manage_roles'], 'admin');
    $calendar = Permission::findByName('calendar');

    Livewire::actingAs($admin)->test('permissions/index')
        ->call('editPermission', $calendar->id)
        ->set('name', 'calendarrenamed')
        ->call('updatePermission')
        ->assertSet('showPasswordConfirmModal', true);

    $this->assertDatabaseHas('permissions', ['id' => $calendar->id, 'name' => 'calendar']);

    Livewire::actingAs($admin)->test('permissions/index')
        ->call('editPermission', $calendar->id)
        ->set('name', 'calendarrenamed')
        ->set('confirmPassword', 'password')
        ->call('updatePermission')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('permissions', ['id' => $calendar->id, 'name' => 'calendarrenamed']);
});

test('#2075: a label-only permission edit is not gated', function () {
    Session::forget('auth.password_confirmed_at');

    ['user' => $admin] = $this->createUserWithUnit(['manage_roles'], 'admin');
    $calendar = Permission::findByName('calendar');

    Livewire::actingAs($admin)->test('permissions/index')
        ->call('editPermission', $calendar->id)
        ->set('label', 'برچسب تازه')
        ->call('updatePermission')
        ->assertHasNoErrors()
        ->assertSet('showPasswordConfirmModal', false);

    expect($calendar->fresh()->label)->toBe('برچسب تازه');
    expect($calendar->fresh()->name)->toBe('calendar');
});

test('#2075: deleting a permission is not gated', function () {
    Session::forget('auth.password_confirmed_at');

    ['user' => $admin] = $this->createUserWithUnit(['manage_roles'], 'admin');
    $unused = Permission::create(['name' => 'ungated_delete', 'label' => 'حذف بدون گیت']);

    Livewire::actingAs($admin)->test('permissions/index')
        ->call('delete', $unused->id)
        ->assertSet('showPasswordConfirmModal', false);

    $this->assertDatabaseMissing('permissions', ['id' => $unused->id]);
});

test('#2075: a confirmation older than password_timeout prompts again', function () {
    Session::put(
        'auth.password_confirmed_at',
        time() - (int) config('auth.password_timeout', 10800) - 60
    );

    ['user' => $admin] = $this->createUserWithUnit(['manage_roles'], 'admin');

    Livewire::actingAs($admin)->test('permissions/index')
        ->set('name', 'stale-permission')
        ->set('label', 'دسترسی کهنه')
        ->call('createPermission')
        ->assertSet('showPasswordConfirmModal', true);

    $this->assertDatabaseMissing('permissions', ['name' => 'stale-permission']);
});
