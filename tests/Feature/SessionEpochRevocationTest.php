<?php

use App\Listeners\StoreSessionEpoch;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2112 — a `user_units` membership removal must end the target's
 * existing sessions, not merely narrow their scope on the next request.
 *
 * The mechanism is a per-user `session_epoch`: the login writes the live value
 * into the session and a web/api middleware rejects any session whose epoch no
 * longer matches. It is driver-agnostic (database/file/redis) and exact, so a
 * revocation never touches another user's session.
 */
uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();
    config(['cache.default' => 'array']);
    Session::flush();
});

/**
 * Rebind the session store so a crafted session is the one the guard reads,
 * and so the next crafted session gets a fresh handler (#1979 harness shape).
 */
function epochFreshSessionStore()
{
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    app('auth')->forgetGuards();

    return app('session.store');
}

/**
 * Point the test at a session driver that is not the `array` driver pinned by
 * phpunit.xml.
 *
 * @param  array<string, mixed>  $config
 */
function epochUseDriver(array $config): void
{
    config($config);
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    app('auth')->forgetGuards();
}

/**
 * Craft an authenticated session under an explicit id.
 *
 * `Auth::login()` cannot be used: `SessionGuard::updateSession()` regenerates
 * the id this test needs to assert on (#1004/#1979 pattern).
 *
 * Pass `$epoch = null` to model a session minted before the `session_epoch`
 * column existed.
 */
function epochCraftSession(TestCase $test, string $prefix, User $user, ?int $epoch): string
{
    $id = str_pad($prefix, 40, 'x');

    $store = epochFreshSessionStore();
    $store->setId($id);
    $store->start();

    foreach (array_keys($store->all()) as $key) {
        $store->forget($key);
    }

    $test->actingAs($user);

    $store->put('login_web_'.sha1(SessionGuard::class), $user->id);
    $store->put('password_hash_web', $user->password);

    if ($epoch !== null) {
        $store->put('session_epoch', $epoch);
    }

    // Give the session a valid unit context, so a request that survives the
    // epoch check is not redirected by `unit_context` for another reason.
    $unit = $user->units()->orderBy('units.id')->first();

    if ($unit !== null) {
        $store->put('current_unit_id', $unit->id);
        $store->put('current_unit_name', $unit->name);
    }

    $store->put('_token', 'token-'.$id);
    $store->save();

    return $id;
}

/**
 * Send a request as a crafted session, with a fresh store and guard so state
 * from the previous request cannot leak into this one.
 */
function epochGet(TestCase $test, string $uri, string $sessionId): TestResponse
{
    app('session.store')->flush();
    app('auth')->forgetGuards();

    return $test->withCookie(config('session.cookie'), $sessionId)->get($uri);
}

/**
 * An actor who can edit users, holding one unit.
 *
 * @param  list<string>  $permissions
 * @return array{0: User, 1: Unit}
 */
function epochMakeActor(array $permissions = ['manage_users', 'manage_roles']): array
{
    $unit = Unit::factory()->create();
    $user = User::factory()->create();

    $user->givePermissionTo($permissions);
    $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

    return [$user, $unit];
}

/**
 * A target user with one role, holding the given units.
 *
 * @param  list<Unit>  $units
 */
function epochMakeTarget(Role $role, array $units): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    foreach ($units as $unit) {
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => false]);
    }

    return $user;
}

/**
 * Drive `users.index::updateUser()` for a target, the way the UI does.
 *
 * @param  list<int>  $unitIds
 */
function epochUpdateUnits(TestCase $test, User $actor, User $target, Role $role, array $unitIds): void
{
    // The Livewire call is the ACTOR's request. Give it its own session store
    // so it cannot overwrite the target session row crafted above.
    epochFreshSessionStore();

    $test->actingAs($actor);

    Livewire::actingAs($actor)
        ->test('users.index')
        ->set('editing_user_id', $target->id)
        ->set('n_code', $target->n_code)
        ->set('role_ids', [$role->id])
        ->set('unit_ids', $unitIds)
        ->call('updateUser');
}

test('removing a membership bumps the epoch, clears remember-me and kills the session', function () {
    epochUseDriver(['session.driver' => 'database']);

    $role = Role::create(['name' => 'operator', 'label' => 'اپراتور']);
    [$actor, $unit] = epochMakeActor();
    $target = epochMakeTarget($role, [$unit]);

    $sessionId = epochCraftSession($this, 'epochvictima', $target, 0);

    epochUpdateUnits($this, $actor, $target, $role, []);

    $target->refresh();

    expect($target->session_epoch)->toBe(1)
        ->and($target->remember_token)->toBeNull();

    $this->assertDatabaseHas('users', [
        'id' => $target->id,
        'session_epoch' => 1,
        'remember_token' => null,
    ]);

    // The browser's existing cookie no longer authenticates.
    epochGet($this, '/dashboard', $sessionId)->assertRedirect(route('login'));
});

test('adding a membership does not end the session', function () {
    epochUseDriver(['session.driver' => 'database']);

    $role = Role::create(['name' => 'operator', 'label' => 'اپراتور']);
    [$actor, $unitA] = epochMakeActor();
    $unitB = Unit::factory()->create(['parent_id' => $unitA->id]);
    $actor->units()->attach($unitB->id, ['role' => 'staff', 'is_primary' => false]);

    $target = epochMakeTarget($role, [$unitA]);
    $sessionId = epochCraftSession($this, 'epochaddb', $target, 0);

    epochUpdateUnits($this, $actor, $target, $role, [$unitA->id, $unitB->id]);

    expect($target->fresh()->session_epoch)->toBe(0);

    epochGet($this, '/dashboard', $sessionId)->assertOk();
});

test('a pre-deploy session without an epoch is adopted at zero and rejected after a revocation', function () {
    epochUseDriver(['session.driver' => 'database']);

    $role = Role::create(['name' => 'operator', 'label' => 'اپراتور']);
    [$actor, $unit] = epochMakeActor();
    $target = epochMakeTarget($role, [$unit]);

    // Before any revocation the account's epoch is 0, so a session minted
    // before this column shipped keeps working and is stamped in place.
    $legacySession = epochCraftSession($this, 'epochpredeploya', $target, null);
    epochGet($this, '/dashboard', $legacySession)->assertOk();

    $this->assertDatabaseHas('sessions', [
        'id' => $legacySession,
        'user_id' => $target->id,
    ]);

    // After a revocation the account names epoch 1; a session that cannot
    // name any epoch must not be silently adopted.
    $target->forceFill(['session_epoch' => 1])->save();
    $staleLegacySession = epochCraftSession($this, 'epochpredeployb', $target, null);

    epochGet($this, '/dashboard', $staleLegacySession)->assertRedirect(route('login'));
});

test('a self-revoke keeps the acting admin session alive but kills their other sessions', function () {
    epochUseDriver(['session.driver' => 'database']);

    [$admin, $unitA] = epochMakeActor();
    $unitB = Unit::factory()->create(['parent_id' => $unitA->id]);
    $admin->units()->attach($unitB->id, ['role' => 'staff', 'is_primary' => false]);
    $admin->assignRole(Role::findByName('admin'));

    $currentSession = epochCraftSession($this, 'epochadmincurrent', $admin, 0);

    // A second device of the same admin, signed in at the same epoch.
    $otherSession = epochCraftSession($this, 'epochadminother', $admin, 0);

    // Make the current session the one the component's session() writes to.
    $store = epochFreshSessionStore();
    $store->setId($currentSession);
    $store->start();
    $this->actingAs($admin);

    $adminRole = Role::findByName('admin');

    Livewire::actingAs($admin)
        ->test('users.index')
        ->set('editing_user_id', $admin->id)
        ->set('n_code', $admin->n_code)
        ->set('role_ids', [$adminRole->id])
        ->set('unit_ids', [$unitA->id])
        ->call('updateUser')
        ->assertHasNoErrors();

    // Persist the in-place epoch patch the component wrote to this session.
    app('session.store')->save();

    expect($admin->fresh()->session_epoch)->toBe(1)
        ->and(session('session_epoch'))->toBe(1);

    // The current device was patched in place, so its cookie still works.
    epochGet($this, '/dashboard', $currentSession)->assertOk();

    // Every other device of the same admin is stale.
    epochGet($this, '/dashboard', $otherSession)->assertRedirect(route('login'));
});

test('the livewire update route rejects a stale session', function () {
    epochUseDriver(['session.driver' => 'database']);

    $role = Role::create(['name' => 'operator', 'label' => 'اپراتور']);
    [$actor, $unit] = epochMakeActor();
    $target = epochMakeTarget($role, [$unit]);

    $sessionId = epochCraftSession($this, 'epochlivewirec', $target, 0);

    epochUpdateUnits($this, $actor, $target, $role, []);

    app('session.store')->flush();
    app('auth')->forgetGuards();

    $response = $this->withCredentials()->withCookie(config('session.cookie'), $sessionId)
        ->json('POST', route('livewire.update'), [
            'components' => [[
                'snapshot' => '{}',
                'updates' => [],
                'calls' => [],
            ]],
        ], [
            'X-Livewire' => 'true',
        ]);
    $response->assertStatus(401);
});

test('a same-origin stateful api call rejects a stale session', function () {
    epochUseDriver(['session.driver' => 'database']);

    $role = Role::create(['name' => 'operator', 'label' => 'اپراتور']);
    [$actor, $unit] = epochMakeActor();
    $target = epochMakeTarget($role, [$unit]);

    $sessionId = epochCraftSession($this, 'epochapid', $target, 0);

    epochUpdateUnits($this, $actor, $target, $role, []);

    app('session.store')->flush();
    app('auth')->forgetGuards();

    $this->withCredentials()->withCookie(config('session.cookie'), $sessionId)
        ->getJson('/api/user', ['Referer' => url('/')])
        ->assertStatus(401);
});

test('login writes the live epoch into the session', function () {
    $user = User::factory()->create(['n_code' => '1234567890', 'password' => 'secret123']);
    $user->forceFill(['session_epoch' => 3])->save();

    Livewire::test('auth.login')
        ->set('n_code', '1234567890')
        ->set('password', 'secret123')
        ->call('login')
        ->assertHasNoErrors();

    expect(session('session_epoch'))->toBe(3);
});

/**
 * Drive `users.index::delete()` for a target, the way the UI does.
 */
function epochDeleteUser(TestCase $test, User $actor, User $target): void
{
    epochFreshSessionStore();

    $test->actingAs($actor);

    Livewire::actingAs($actor)
        ->test('users.index')
        ->call('delete', $target->id);
}

/**
 * Drive `users.index::restore()` for a target, the way the UI does.
 */
function epochRestoreUser(TestCase $test, User $actor, User $target): void
{
    epochFreshSessionStore();

    $test->actingAs($actor);

    Livewire::actingAs($actor)
        ->test('users.index')
        ->call('restore', $target->id);
}

/**
 * Issue #2213 — deactivation must not leave a sleeping web session behind.
 *
 * `delete()` soft-deletes the account, but the browser keeps its session row
 * and remember-me cookie; before this fix both became valid again the moment
 * an admin called `restore()`. The fix bumps `session_epoch` and clears
 * `remember_token` in the same transaction, before the soft delete.
 */
test('#2213: deactivating a user bumps the epoch and clears the remember token', function () {
    epochUseDriver(['session.driver' => 'database']);

    $role = Role::create(['name' => 'operator', 'label' => 'اپراتور']);
    [$actor, $unit] = epochMakeActor();
    $target = epochMakeTarget($role, [$unit]);

    $target->forceFill(['remember_token' => 'remember-the-victim'])->save();

    epochDeleteUser($this, $actor, $target);

    $trashed = User::withTrashed()->find($target->id);

    expect($trashed->trashed())->toBeTrue()
        ->and($trashed->session_epoch)->toBe(1)
        ->and($trashed->remember_token)->toBeNull();

    // Assert the database, not only the component state: a save after the
    // soft delete passes through the soft-delete scope and matches zero rows.
    $this->assertDatabaseHas('users', [
        'id' => $target->id,
        'session_epoch' => 1,
        'remember_token' => null,
    ]);
});

test('#2213: a session minted before deactivation stays dead after restore', function () {
    epochUseDriver(['session.driver' => 'database']);

    $role = Role::create(['name' => 'operator', 'label' => 'اپراتور']);
    [$actor, $unit] = epochMakeActor();
    $target = epochMakeTarget($role, [$unit]);

    $sessionId = epochCraftSession($this, 'epochdeactivateda', $target, 0);

    epochDeleteUser($this, $actor, $target);
    epochRestoreUser($this, $actor, $target);

    expect($target->fresh()->trashed())->toBeFalse();

    epochGet($this, '/dashboard', $sessionId)->assertRedirect(route('login'));
});

test('#2213: a remember-me cookie minted before deactivation cannot authenticate after restore', function () {
    epochUseDriver(['session.driver' => 'database']);

    $role = Role::create(['name' => 'operator', 'label' => 'اپراتور']);
    [$actor, $unit] = epochMakeActor();
    $target = epochMakeTarget($role, [$unit]);

    $target->forceFill(['remember_token' => 'recaller-of-the-victim'])->save();

    $guard = app('auth')->guard('web');
    $recallerName = $guard->getRecallerName();
    $recaller = $target->id.'|'.$target->remember_token.'|'
        .$guard->hashPasswordForCookie($target->password);

    epochDeleteUser($this, $actor, $target);
    epochRestoreUser($this, $actor, $target);

    expect($target->fresh()->trashed())->toBeFalse();

    // No session cookie: the request can only authenticate through the
    // recaller cookie. A cleared remember token must make it inert.
    app('session.store')->flush();
    app('auth')->forgetGuards();

    $this->withCookie($recallerName, $recaller)
        ->get('/dashboard')
        ->assertRedirect(route('login'));
});

/**
 * Issue #2136 — the listener is registered by Laravel's event discovery, not
 * by a hand-maintained `EventServiceProvider::$listen` map. Assert on the raw
 * map: `getListeners()` resolves each entry into a Closure.
 */
test('StoreSessionEpoch is discovered for the Login event', function () {
    $listeners = app('events')->getRawListeners()[Login::class] ?? [];

    expect($listeners)->toContain(StoreSessionEpoch::class.'@handle');
});

/**
 * Issue #2263 — re-binding the account to another person (`users.n_code`)
 * must end every existing web session of the previous identity.
 */
test('#2263: changing n_code bumps the epoch, clears remember-me and kills the session', function () {
    epochUseDriver(['session.driver' => 'database']);

    $role = Role::create(['name' => 'rebind_operator', 'label' => 'اپراتور بازبستن']);
    [$actor, $unit] = epochMakeActor();
    $target = epochMakeTarget($role, [$unit]);
    Person::factory()->create(['n_code' => '7010000001', 'u_id' => $unit->id]);
    $target->forceFill(['n_code' => '7010000001', 'remember_token' => 'remember-of-old-holder'])->save();

    $newNCode = '7010000002';
    Person::factory()->create(['n_code' => $newNCode, 'u_id' => $unit->id]);

    $sessionId = epochCraftSession($this, 'epochncodea', $target, 0);

    epochFreshSessionStore();
    $this->actingAs($actor);

    Livewire::actingAs($actor)
        ->test('users.index')
        ->set('editing_user_id', $target->id)
        ->set('n_code', $newNCode)
        ->set('role_ids', [$role->id])
        ->set('unit_ids', [$unit->id])
        ->set('confirmPassword', 'password')
        ->call('updateUser')
        ->assertHasNoErrors();

    $fresh = $target->fresh();

    expect($fresh->n_code)->toBe($newNCode)
        ->and($fresh->session_epoch)->toBe(1)
        ->and($fresh->remember_token)->toBeNull();

    $this->assertDatabaseHas('users', [
        'id' => $target->id,
        'n_code' => $newNCode,
        'session_epoch' => 1,
        'remember_token' => null,
    ]);

    epochGet($this, '/dashboard', $sessionId)->assertRedirect(route('login'));
});

test('#2263: changing n_code together with removing a membership bumps the epoch exactly once', function () {
    epochUseDriver(['session.driver' => 'database']);

    $role = Role::create(['name' => 'rebind_operator2', 'label' => 'اپراتور بازبستن ۲']);
    [$actor, $unit] = epochMakeActor();
    $target = epochMakeTarget($role, [$unit]);
    Person::factory()->create(['n_code' => '7010000011', 'u_id' => $unit->id]);
    $target->forceFill(['n_code' => '7010000011', 'remember_token' => 'remember-of-old-holder'])->save();

    $newNCode = '7010000012';
    Person::factory()->create(['n_code' => $newNCode, 'u_id' => $unit->id]);

    epochFreshSessionStore();
    $this->actingAs($actor);

    Livewire::actingAs($actor)
        ->test('users.index')
        ->set('editing_user_id', $target->id)
        ->set('n_code', $newNCode)
        ->set('role_ids', [$role->id])
        ->set('unit_ids', [])
        ->set('confirmPassword', 'password')
        ->call('updateUser')
        ->assertHasNoErrors();

    $fresh = $target->fresh();

    expect($fresh->n_code)->toBe($newNCode)
        ->and($fresh->session_epoch)->toBe(1)
        ->and($fresh->remember_token)->toBeNull();
});
