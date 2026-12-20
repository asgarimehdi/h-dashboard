<?php

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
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

    // #2047/#2075: these tests target role behaviour, not the step-up gate;
    // the #2075 block below clears this when it exercises the gate.
    $this->confirmedPasswordSession();
});

test('guest is redirected from roles page', function () {
    $this->get('/roles')->assertRedirect('/login');
});

test('roles page returns 403 without permission', function () {
    $this->actingAs($this->user);
    $this->get('/roles')->assertStatus(403);
});

test('roles page loads for authorized user', function () {
    $this->actingAs($this->user);
    $this->user->givePermissionTo('manage_roles');

    Livewire::test('roles/index')->assertStatus(200);
});

test('roles search resets pagination to page one (issue #2338)', function () {
    $this->user->givePermissionTo('manage_roles');

    Role::create(['name' => 'reset_page_role_a', 'label' => 'نقش آلفا']);
    Role::create(['name' => 'reset_page_role_b', 'label' => 'نقش بتا']);

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->set('perPage', 1)
        ->call('gotoPage', 2)
        ->set('search', 'reset_page_role_a')
        ->assertViewHas('roles', fn ($p) => $p->currentPage() === 1 && $p->total() === 1)
        ->assertSee('نقش آلفا');
});

test('#2407: roles listing starts with an empty search and no hidden password field', function () {
    $this->user->givePermissionTo('manage_roles');

    Role::create(['name' => 'fresh_role_a', 'label' => 'نقش آلفا']);
    Role::create(['name' => 'fresh_role_b', 'label' => 'نقش بتا']);

    $component = Livewire::actingAs($this->user)
        ->test('roles/index')
        ->assertSet('search', '')
        ->assertSee('نقش آلفا')
        ->assertSee('نقش بتا')
        ->assertSeeHtml('autocomplete="off"')
        ->assertDontSeeHtml('type="password"');

    $component->set('showPasswordConfirmModal', true)
        ->assertSeeHtml('type="password"');

    $component->set('showPasswordConfirmModal', false)
        ->set('search', 'fresh_role_a')
        ->assertSee('نقش آلفا')
        ->assertDontSee('نقش بتا');
});

/*
 * ---------------------------------------------------------------------------
 * Issue #1607 — the delegation ceiling on roles.index
 * ---------------------------------------------------------------------------
 * `manage_roles` alone must not be able to reach above its own permission
 * ceiling, and the `admin` role (identity AND name) is admin-only. A
 * non-admin actor here holds `manage_roles` and nothing else, so the ceiling
 * is the only thing that can refuse — not the route gate.
 */
test('#1607: a non-admin cannot delete the admin role', function () {
    $this->user->givePermissionTo('manage_roles');
    $adminRole = Role::where('name', 'admin')->firstOrFail();

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('delete', $adminRole->id)
        ->assertForbidden();

    $this->assertDatabaseHas('roles', ['id' => $adminRole->id, 'name' => 'admin']);
});

test('#1607: a non-admin cannot rename or re-permission the admin role', function () {
    $this->user->givePermissionTo('manage_roles');
    $adminRole = Role::where('name', 'admin')->firstOrFail();

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('editRole', $adminRole->id)
        ->set('name', 'adminrenamed')
        ->set('label', 'مدیر تغییرنام‌یافته')
        ->set('permissions', ['manage_roles'])
        ->call('updateRole')
        ->assertForbidden();

    expect($adminRole->fresh()->name)->toBe('admin');
    expect($adminRole->fresh()->label)->not->toBe('مدیر تغییرنام‌یافته');
});

test('#1607: a non-admin cannot add a permission it does not hold to an existing role', function () {
    // Probe 6 of the issue: `manage_roles`-only, editing a role it already
    // carries, was enough to reach every permission without touching `admin`.
    $this->user->givePermissionTo('manage_roles');
    $role = Role::create(['name' => 'operator', 'label' => 'اپراتور']);
    $this->user->assignRole($role);

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('editRole', $role->id)
        ->set('permissions', ['manage_diseases'])
        ->call('updateRole')
        ->assertForbidden();

    expect($role->fresh()->permissions)->toBeEmpty();
});

test('#1607: a non-admin cannot mint a role carrying permissions it does not hold', function () {
    $this->user->givePermissionTo('manage_roles');

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->set('name', 'allpowerful')
        ->set('label', 'همه کاره')
        ->set('permissions', ['manage_diseases', 'manage_users', 'manage_roles'])
        ->call('createRole')
        ->assertForbidden();

    $this->assertDatabaseMissing('roles', ['name' => 'allpowerful']);
});

test('#1607: a non-admin can create a role whose permissions it holds', function () {
    // Anti-over-blocking: delegation itself must keep working.
    $this->user->givePermissionTo('manage_roles');

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->set('name', 'delegated')
        ->set('label', 'تفویضی')
        ->set('permissions', ['manage_roles'])
        ->call('createRole')
        ->assertHasNoErrors();

    $created = Role::where('name', 'delegated')->first();
    expect($created)->not->toBeNull();
    expect($created->permissions->pluck('name')->all())->toBe(['manage_roles']);
});

test('#1607: a non-admin cannot create a role named admin', function () {
    // With the admin role gone, a role named `admin` would pick up the
    // `role:admin` route access (backup) that no permission represents.
    Role::where('name', 'admin')->firstOrFail()->delete();
    $this->user->givePermissionTo('manage_roles');

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->set('name', 'admin')
        ->set('label', 'مدیر جعلی')
        ->set('permissions', ['manage_roles'])
        ->call('createRole')
        ->assertForbidden();

    expect(Role::where('name', 'admin')->exists())->toBeFalse();
});

test('#1607: a non-admin cannot rename a role to admin', function () {
    Role::where('name', 'admin')->firstOrFail()->delete();
    $this->user->givePermissionTo('manage_roles');
    $role = Role::create(['name' => 'operator', 'label' => 'اپراتور']);
    $this->user->assignRole($role);

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('editRole', $role->id)
        ->set('name', 'admin')
        ->set('permissions', ['manage_roles'])
        ->call('updateRole')
        ->assertForbidden();

    expect($role->fresh()->name)->toBe('operator');
});

/*
 * ---------------------------------------------------------------------------
 * Issue #2317 — a permission name is a reserved ROLE name too
 * ---------------------------------------------------------------------------
 * API gates use `role_or_permission:<name>`, so a role named like a permission
 * passes the gate without holding that permission. The reserved set is read
 * from the `permissions` table, never a hard-coded list.
 */
test('#2317: a non-admin cannot create a role named like a permission', function () {
    $this->user->givePermissionTo('manage_roles');

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->set('name', 'organization')
        ->set('label', 'سازمان جعلی')
        ->set('permissions', ['manage_roles'])
        ->call('createRole')
        ->assertForbidden();

    expect(Role::where('name', 'organization')->exists())->toBeFalse();
});

test('#2317: a non-admin cannot rename its own role to a permission name', function () {
    // No permission change: only the reserved NAME must refuse the write.
    $this->user->givePermissionTo('manage_roles');
    $role = Role::create(['name' => 'operator', 'label' => 'اپراتور']);
    $role->syncPermissions(['manage_roles']);
    $this->user->assignRole($role);

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('editRole', $role->id)
        ->set('name', 'organization')
        ->call('updateRole')
        ->assertForbidden();

    expect($role->fresh()->name)->toBe('operator');
    expect($role->fresh()->permissions->pluck('name')->all())->toBe(['manage_roles']);
});

test('#2317: a non-admin cannot rename a role to the map gate name', function () {
    $this->user->givePermissionTo('manage_roles');
    $role = Role::create(['name' => 'operator', 'label' => 'اپراتور']);
    $role->syncPermissions(['manage_roles']);
    $this->user->assignRole($role);

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('editRole', $role->id)
        ->set('name', 'map')
        ->call('updateRole')
        ->assertForbidden();

    expect($role->fresh()->name)->toBe('operator');
});

test('#2317: the reservation is independent of the alpha_num role-name rule', function () {
    // `manage_hardware` cannot pass `alpha_num:ascii`, but createRole() calls
    // the guard BEFORE validation — the reservation must still refuse it.
    $this->user->givePermissionTo('manage_roles');

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->set('name', 'manage_hardware')
        ->set('label', 'سخت‌افزار جعلی')
        ->set('permissions', ['manage_roles'])
        ->call('createRole')
        ->assertForbidden();

    expect(Role::where('name', 'manage_hardware')->exists())->toBeFalse();
});

test('#2317: a legacy role already named like a permission stays editable', function () {
    // The reservation applies to a rename, not to the unchanged name, so
    // pre-existing data is not locked out of permission/label edits.
    $this->user->givePermissionTo('manage_roles');
    $role = Role::create(['name' => 'organization', 'label' => 'سازمان قدیمی']);
    $role->syncPermissions(['manage_roles']);
    $this->user->assignRole($role);

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('editRole', $role->id)
        ->set('label', 'سازمان ویرایش‌شده')
        ->call('updateRole')
        ->assertHasNoErrors();

    expect($role->fresh()->name)->toBe('organization');
    expect($role->fresh()->label)->toBe('سازمان ویرایش‌شده');
});

test('#2317: an admin-role holder can still create a role named like a permission', function () {
    // The admin exemption is preserved, exactly like the `admin` name.
    $this->user->givePermissionTo('manage_roles');
    $this->user->assignRole('admin');

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->set('name', 'organization')
        ->set('label', 'سازمان')
        ->set('permissions', ['manage_roles'])
        ->call('createRole')
        ->assertHasNoErrors();

    expect(Role::where('name', 'organization')->exists())->toBeTrue();
});

test('#1607: an admin-role holder can create, rename and delete a role', function () {
    // The bypass is on the ROLE, not the permission: the seeded `admin` role
    // does not carry `manage_roles`, so both are granted here.
    $this->user->givePermissionTo('manage_roles');
    $this->user->assignRole('admin');

    $component = Livewire::actingAs($this->user)->test('roles/index');

    $component
        ->set('name', 'auditor')
        ->set('label', 'بازرس')
        ->set('permissions', ['manage_diseases', 'manage_users'])
        ->call('createRole')
        ->assertHasNoErrors();

    $created = Role::where('name', 'auditor')->first();
    expect($created)->not->toBeNull();

    $component
        ->call('editRole', $created->id)
        ->set('name', 'auditorrenamed')
        ->set('label', 'بازرس تغییرنام‌یافته')
        ->set('permissions', ['manage_diseases', 'manage_users'])
        ->call('updateRole')
        ->assertHasNoErrors();

    expect($created->fresh()->name)->toBe('auditorrenamed');

    $component->call('delete', $created->id);

    $this->assertDatabaseMissing('roles', ['id' => $created->id]);
});

/*
 * ---------------------------------------------------------------------------
 * Issue #1860 — an unknown permission name must not 500 after the role row
 * has been persisted. The actor is an admin-role holder on purpose: a
 * non-admin never reaches validation, the #1607 ceiling 403s first.
 * ---------------------------------------------------------------------------
 */
test('#1860: an unknown permission name is a validation error and creates no role', function () {
    $this->user->givePermissionTo('manage_roles');
    $this->user->assignRole('admin');

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->set('name', 'ghostrole')
        ->set('label', 'نقش ناموجود')
        ->set('permissions', ['does_not_exist'])
        ->call('createRole')
        ->assertHasErrors(['permissions.0']);

    $this->assertDatabaseMissing('roles', ['name' => 'ghostrole']);
});

test('#1860: creating a role with valid permissions still works', function () {
    $this->user->givePermissionTo('manage_roles');
    $this->user->assignRole('admin');

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->set('name', 'validrole')
        ->set('label', 'نقش معتبر')
        ->set('permissions', ['manage_roles', 'manage_users'])
        ->call('createRole')
        ->assertHasNoErrors();

    $created = Role::where('name', 'validrole')->first();
    expect($created)->not->toBeNull();
    expect($created->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['manage_roles', 'manage_users']);
});

test('#1860: a failed create leaves no role behind, so a retry with the same name succeeds', function () {
    $this->user->givePermissionTo('manage_roles');
    $this->user->assignRole('admin');

    $component = Livewire::actingAs($this->user)->test('roles/index');

    $component
        ->set('name', 'retryrole')
        ->set('label', 'نقش تلاش دوباره')
        ->set('permissions', ['does_not_exist'])
        ->call('createRole')
        ->assertHasErrors(['permissions.0']);

    $this->assertDatabaseMissing('roles', ['name' => 'retryrole']);

    // همان کامپوننت، همان name/label — دیگر به unique:roles,name نمی‌خورد.
    $component
        ->set('permissions', ['manage_roles'])
        ->call('createRole')
        ->assertHasNoErrors();

    expect(Role::where('name', 'retryrole')->exists())->toBeTrue();
});

/*
 * ---------------------------------------------------------------------------
 * Issue #1663 — the last-admin safeguard on roles.index
 * ---------------------------------------------------------------------------
 * #1607 stops a NON-admin from touching `admin`; the admin-role holder was
 * deliberately exempt. These are the reachable lockouts: with the role gone
 * (or renamed) `role:admin` matches nobody and the backup page — the only
 * in-app recovery route — is closed to everyone.
 */
test('#1663: even an admin-role holder cannot delete the admin role', function () {
    $this->user->givePermissionTo('manage_roles');
    $this->user->assignRole('admin');
    $adminRole = Role::where('name', 'admin')->firstOrFail();

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('delete', $adminRole->id)
        ->assertForbidden();

    $this->assertDatabaseHas('roles', ['id' => $adminRole->id, 'name' => 'admin']);
    expect($this->user->fresh()->hasRole('admin'))->toBeTrue();
});

test('#1663: even an admin-role holder cannot rename the admin role', function () {
    $this->user->givePermissionTo('manage_roles');
    $this->user->assignRole('admin');
    $adminRole = Role::where('name', 'admin')->firstOrFail();

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('editRole', $adminRole->id)
        ->set('name', 'superadmin')
        ->set('label', 'مدیر کل')
        ->set('permissions', ['manage_roles'])
        ->call('updateRole')
        ->assertForbidden();

    expect($adminRole->fresh()->name)->toBe('admin');
});

test('#1663: an admin-role holder can still save the admin role unchanged', function () {
    // Anti-over-blocking: a label/permission edit is not a lockout.
    $this->user->givePermissionTo('manage_roles');
    $this->user->assignRole('admin');
    $adminRole = Role::where('name', 'admin')->firstOrFail();

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('editRole', $adminRole->id)
        ->set('label', 'مدیر سیستم')
        ->set('permissions', ['manage_roles'])
        ->call('updateRole')
        ->assertHasNoErrors();

    expect($adminRole->fresh()->label)->toBe('مدیر سیستم');
});

/*
 * ---------------------------------------------------------------------------
 * Regression — `roles.label` is nullable in the schema (and therefore NULL on
 * rows that predate the column), so opening the edit modal must not assign
 * null into the component's typed string.
 * ---------------------------------------------------------------------------
 */
test('editRole tolerates a role stored without a label', function () {
    $this->user->givePermissionTo('manage_roles');
    $adminRole = Role::where('name', 'admin')->firstOrFail();
    $adminRole->forceFill(['label' => null])->saveQuietly();

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('editRole', $adminRole->id)
        ->assertSet('label', '')
        ->assertSet('name', 'admin');
});

/*
 * ---------------------------------------------------------------------------
 * Issue #2075 — step-up authentication on role CRUD (owner decisions #3/#4)
 * ---------------------------------------------------------------------------
 * `createRole` is always gated (a new role's current set is ∅); `updateRole`
 * is gated only when a permission is ADDED. Removing a permission, renaming a
 * role and a label-only edit stay ungated. The gate lives in the action, so a
 * direct Livewire call cannot skip it.
 */
test('#2075: createRole asks for the password before writing when the session is not confirmed', function () {
    Session::forget('auth.password_confirmed_at');

    $this->user->givePermissionTo('manage_roles');
    $this->user->assignRole('admin');

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->set('name', 'gatedrole')
        ->set('label', 'نقش گیت‌شده')
        ->set('permissions', ['manage_roles'])
        ->call('createRole')
        ->assertSet('showPasswordConfirmModal', true);

    $this->assertDatabaseMissing('roles', ['name' => 'gatedrole']);
});

test('#2075: createRole rejects a wrong confirmation password and writes nothing', function () {
    Session::forget('auth.password_confirmed_at');

    $this->user->givePermissionTo('manage_roles');
    $this->user->assignRole('admin');

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->set('name', 'gatedrole2')
        ->set('label', 'نقش گیت‌شده ۲')
        ->set('permissions', ['manage_roles'])
        ->set('confirmPassword', 'wrong-password')
        ->call('createRole')
        ->assertHasErrors(['confirmPassword'])
        // #1912: the plaintext never survives the request.
        ->assertSet('confirmPassword', '');

    $this->assertDatabaseMissing('roles', ['name' => 'gatedrole2']);
});

test('#2075: confirming through the modal writes the role', function () {
    Session::forget('auth.password_confirmed_at');

    $this->user->givePermissionTo('manage_roles');
    $this->user->assignRole('admin');

    $component = Livewire::actingAs($this->user)
        ->test('roles/index')
        ->set('name', 'confirmedrole')
        ->set('label', 'نقش تأییدشده')
        ->set('permissions', ['manage_roles'])
        ->call('createRole')
        ->assertSet('showPasswordConfirmModal', true);

    $this->assertDatabaseMissing('roles', ['name' => 'confirmedrole']);

    $component
        ->set('confirmPassword', 'password')
        ->call('confirmRoleSave')
        ->assertHasNoErrors()
        ->assertSet('showPasswordConfirmModal', false);

    $created = Role::where('name', 'confirmedrole')->first();
    expect($created)->not->toBeNull();
    expect($created->permissions->pluck('name')->all())->toBe(['manage_roles']);
    expect(session('auth.password_confirmed_at'))->not->toBeNull();
});

test('#2075: updateRole adding a permission is blocked without confirmation and applied with it', function () {
    Session::forget('auth.password_confirmed_at');

    // The actor holds the permission it grants, so only the step-up gate can
    // refuse — not the #1607 delegation ceiling.
    $this->user->givePermissionTo(['manage_roles', 'manage_users']);
    $role = Role::create(['name' => 'operator', 'label' => 'اپراتور']);
    $role->givePermissionTo('manage_roles');
    $this->user->assignRole($role);

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('editRole', $role->id)
        ->set('permissions', ['manage_roles', 'manage_users'])
        ->call('updateRole')
        ->assertSet('showPasswordConfirmModal', true);

    expect($role->fresh()->permissions->pluck('name')->all())->toBe(['manage_roles']);

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('editRole', $role->id)
        ->set('permissions', ['manage_roles', 'manage_users'])
        ->set('confirmPassword', 'password')
        ->call('updateRole')
        ->assertHasNoErrors();

    expect($role->fresh()->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['manage_roles', 'manage_users']);
});

test('#2075: removing a permission or a rename-only edit is not gated', function () {
    Session::forget('auth.password_confirmed_at');

    $this->user->givePermissionTo(['manage_roles', 'manage_users']);
    $role = Role::create(['name' => 'operator2', 'label' => 'اپراتور ۲']);
    $role->givePermissionTo(['manage_roles', 'manage_users']);
    $this->user->assignRole($role);

    // Removal: the submitted set is a subset of the current one.
    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('editRole', $role->id)
        ->set('permissions', ['manage_roles'])
        ->call('updateRole')
        ->assertHasNoErrors()
        ->assertSet('showPasswordConfirmModal', false);

    expect($role->fresh()->permissions->pluck('name')->all())->toBe(['manage_roles']);

    // Rename-only: same permission set, no access granted.
    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->call('editRole', $role->id)
        ->set('name', 'operatorrenamed')
        ->set('label', 'اپراتور تغییرنام‌یافته')
        ->call('updateRole')
        ->assertHasNoErrors()
        ->assertSet('showPasswordConfirmModal', false);

    expect($role->fresh()->name)->toBe('operatorrenamed');
});

test('#2075: a confirmation older than password_timeout prompts again', function () {
    Session::put(
        'auth.password_confirmed_at',
        time() - (int) config('auth.password_timeout', 10800) - 60
    );

    $this->user->givePermissionTo('manage_roles');
    $this->user->assignRole('admin');

    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->set('name', 'stalerole')
        ->set('label', 'نقش کهنه')
        ->set('permissions', ['manage_roles'])
        ->call('createRole')
        ->assertSet('showPasswordConfirmModal', true);

    $this->assertDatabaseMissing('roles', ['name' => 'stalerole']);
});

test('#2075: repeated wrong confirmations are rate limited per account', function () {
    Session::forget('auth.password_confirmed_at');

    $this->user->givePermissionTo('manage_roles');
    $this->user->assignRole('admin');

    for ($attempt = 0; $attempt < 5; $attempt++) {
        Livewire::actingAs($this->user)
            ->test('roles/index')
            ->set('name', 'throttledrole')
            ->set('label', 'نقش قفل‌شده')
            ->set('permissions', ['manage_roles'])
            ->set('confirmPassword', 'wrong-password')
            ->call('createRole')
            ->assertHasErrors(['confirmPassword']);
    }

    // The sixth attempt is refused before the password is checked, even with
    // the correct password, and nothing is written.
    Livewire::actingAs($this->user)
        ->test('roles/index')
        ->set('name', 'throttledrole')
        ->set('label', 'نقش قفل‌شده')
        ->set('permissions', ['manage_roles'])
        ->set('confirmPassword', 'password')
        ->call('createRole')
        ->assertHasErrors(['confirmPassword']);

    $this->assertDatabaseMissing('roles', ['name' => 'throttledrole']);
});
