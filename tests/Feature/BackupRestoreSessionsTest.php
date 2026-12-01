<?php

use App\Exceptions\BackupValidationException;
use App\Models\Unit;
use App\Models\User;
use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #1979 — a `users` restore revokes the pre-restore API tokens and
 * roles (#1617), but it left the WEB sessions alone: a browser session bound
 * to a replaced account kept authenticating as whoever holds that id after
 * the restore. The restore must invalidate those sessions too, for every
 * supported session driver, while leaving the session that runs the restore
 * alive.
 */
uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();
});

/**
 * An account with a fixed id and a unit, so it can load `/dashboard`.
 */
function makeRestoreSessionUser(int $id, string $nCode): User
{
    $unit = Unit::factory()->create();
    $user = User::factory()->create(['id' => $id, 'n_code' => $nCode]);
    $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

    return $user;
}

/**
 * Craft an authenticated session under an explicit id in the configured
 * session driver (#1004 pattern, extended to the database/file/redis stores).
 *
 * `Auth::login()` must NOT be used: `SessionGuard::updateSession()` regenerates
 * the id and destroys the one this test needs to assert on.
 */
function craftRestoreSession(TestCase $test, string $prefix, User $user): string
{
    $id = str_pad($prefix, 40, 'x');

    // A fresh handler per crafted session: DatabaseSessionHandler remembers
    // "this id already exists" between writes, so a shared handler would turn
    // the second session's insert into an UPDATE of the first id.
    $store = freshRestoreSessionStore();
    $store->setId($id);
    $store->start();

    foreach (array_keys($store->all()) as $key) {
        $store->forget($key);
    }

    $test->actingAs($user);

    $store->put('login_web_'.sha1(SessionGuard::class), $user->id);
    $store->put('password_hash_web', $user->password);
    $store->put('_token', 'token-'.$id);
    $store->save();

    return $id;
}

/**
 * Craft a session with NO login key: a visitor who never signed in.
 *
 * The file and redis stores have no owner index, so the restore cannot tell
 * these apart from an account's session and drops them too (the database
 * store keeps them, because its revocation filters on `user_id`).
 */
function craftRestoreGuestSession(string $prefix): string
{
    $id = str_pad($prefix, 40, 'x');

    $store = freshRestoreSessionStore();
    $store->setId($id);
    $store->start();

    foreach (array_keys($store->all()) as $key) {
        $store->forget($key);
    }

    $store->put('_token', 'guest-'.$id);
    $store->save();

    return $id;
}

/**
 * Rebind `session.store` to a brand-new driver, so each crafted session gets
 * its own handler (see craftRestoreSession) and any guard resolved later uses
 * the same instance the store writes through.
 *
 * @return Store
 */
function freshRestoreSessionStore()
{
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    app('auth')->forgetGuards();

    return app('session.store');
}

/**
 * Make the given session id the one the current request is using, so the
 * restore can tell "the admin who clicked restore" from "everyone else".
 */
function useRestoreSessionAsCurrent(string $sessionId): void
{
    // The last crafted session's store is the bound `session.store`; the
    // manager and the guard both resolve to it.
    $store = app('session.store');
    $store->setId($sessionId);
    $store->start();
}

/**
 * Send a GET as the given crafted session, with a fresh session store and a
 * fresh auth guard so the previous request's state cannot leak into this one.
 */
function getAsRestoreSession(TestCase $test, string $uri, string $sessionId): TestResponse
{
    // `Store::start()` merges the handler data into whatever attributes the
    // shared test store already holds, so a deleted row would leave the
    // previous session's login key in place. Flush it: a real request starts
    // from an empty store.
    app('session.store')->flush();
    app('auth')->forgetGuards();

    return $test->withCookie(config('session.cookie'), $sessionId)->get($uri);
}

/**
 * Point the test at a session driver that is NOT the array driver pinned by
 * phpunit.xml, and drop the resolved store so the new config takes effect.
 *
 * @param  array<string, mixed>  $config
 */
function useRestoreSessionDriver(array $config): void
{
    config($config);
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    app('auth')->forgetGuards();
}

test('a users restore deletes the database session of every pre-restore account and keeps the current one', function () {
    useRestoreSessionDriver(['session.driver' => 'database']);

    $victim = makeRestoreSessionUser(961, '6666666666');
    $admin = makeRestoreSessionUser(962, '7777777777');

    $this->resyncSequence('users');

    $victimSession = craftRestoreSession($this, 'victim961', $victim);
    $adminSession = craftRestoreSession($this, 'admin962', $admin);

    // The admin running the restore: their row is the session to keep.
    useRestoreSessionAsCurrent($adminSession);
    $this->actingAs($admin);

    $archive = app(BackupService::class)->exportTable('users');

    app(RestoreService::class)->restoreArchive($archive->path, 'users');

    expect(DB::table('sessions')->where('id', $victimSession)->exists())->toBeFalse();
    expect(DB::table('sessions')->where('id', $adminSession)->exists())->toBeTrue();

    // The replaced account's browser is logged out; the admin's is not.
    getAsRestoreSession($this, '/dashboard', $victimSession)->assertRedirect(route('login'));
    getAsRestoreSession($this, '/dashboard', $adminSession)->assertOk();
});

test('a rejected full restore rolls back the database session revocation', function () {
    useRestoreSessionDriver(['session.driver' => 'database']);

    $victim = makeRestoreSessionUser(963, '8888888888');
    $admin = makeRestoreSessionUser(964, '9999999999');

    $this->resyncSequence('users');

    $victimSession = craftRestoreSession($this, 'victim963', $victim);
    $adminSession = craftRestoreSession($this, 'admin964', $admin);

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);

    unset($entries['tickets.json']);

    $broken = $this->backupMakeZip(
        storage_path('app/private/backup/broken-sessions-'.Str::random(8).'.zip'),
        $entries
    );

    expect(fn () => app(RestoreService::class)->restoreArchive($broken))
        ->toThrow(BackupValidationException::class);

    // A refused restore never reaches the revocation, so both sessions stay.
    expect(DB::table('sessions')->whereIn('id', [$victimSession, $adminSession])->count())->toBe(2);
});

test('a users restore deletes the file session of every pre-restore account and keeps the current one', function () {
    $directory = storage_path('framework/testing/sessions-'.Str::random(8));
    File::ensureDirectoryExists($directory);

    useRestoreSessionDriver(['session.driver' => 'file', 'session.files' => $directory]);

    $victim = makeRestoreSessionUser(965, '1010101010');
    $admin = makeRestoreSessionUser(966, '1212121212');

    $this->resyncSequence('users');

    $victimSession = craftRestoreSession($this, 'victim965', $victim);
    $adminSession = craftRestoreSession($this, 'admin966', $admin);

    expect(File::exists($directory.'/'.$victimSession))->toBeTrue();
    expect(File::exists($directory.'/'.$adminSession))->toBeTrue();

    useRestoreSessionAsCurrent($adminSession);
    $this->actingAs($admin);

    $archive = app(BackupService::class)->exportTable('users');

    app(RestoreService::class)->restoreArchive($archive->path, 'users');

    expect(File::exists($directory.'/'.$victimSession))->toBeFalse();
    expect(File::exists($directory.'/'.$adminSession))->toBeTrue();

    File::deleteDirectory($directory);
});

test('a users restore deletes the redis session of every pre-restore account and keeps the current one', function () {
    try {
        app('redis')->connection('cache')->ping();
    } catch (Throwable $exception) {
        $this->markTestSkipped('Redis is not available: '.$exception->getMessage());
    }

    // A private key prefix keeps this test clear of the parallel test workers
    // and of every other entry in the shared Redis database.
    useRestoreSessionDriver([
        'session.driver' => 'redis',
        'session.store' => 'redis',
        'cache.prefix' => 'restore-sessions-'.Str::random(8).'_',
    ]);
    app('cache')->forgetDriver('redis');

    $victim = makeRestoreSessionUser(967, '1313131313');
    $admin = makeRestoreSessionUser(968, '1414141414');

    $this->resyncSequence('users');

    $victimSession = craftRestoreSession($this, 'victim967', $victim);
    $adminSession = craftRestoreSession($this, 'admin968', $admin);

    // `createRedisDriver()` overrides the cache store's connection with
    // `session.connection` (null here), so the sessions live on the DEFAULT
    // redis connection, not the one `cache()->store('redis')` uses. Assert
    // through the handler's own cache repository.
    $sessions = app('session')->driver()->getHandler()->getCache();

    expect($sessions->get($victimSession))->not->toBeNull();
    expect($sessions->get($adminSession))->not->toBeNull();

    useRestoreSessionAsCurrent($adminSession);
    $this->actingAs($admin);

    $archive = app(BackupService::class)->exportTable('users');

    app(RestoreService::class)->restoreArchive($archive->path, 'users');

    expect($sessions->get($victimSession))->toBeNull();
    expect($sessions->get($adminSession))->not->toBeNull();

    $sessions->forget($adminSession);
});

test('a users restore is refused when the session driver cannot be revoked', function () {
    useRestoreSessionDriver(['session.driver' => 'cookie']);

    $victim = makeRestoreSessionUser(970, '1515151515');
    $archive = app(BackupService::class)->exportTable('users');

    // A row the file does NOT contain: a restore that started would delete
    // it, so its survival proves the refusal ran before the transaction.
    $this->resyncSequence('users');
    $late = User::factory()->create(['id' => 971, 'n_code' => '1616161616']);

    expect(fn () => app(RestoreService::class)->restoreArchive($archive->path, 'users'))
        ->toThrow(RuntimeException::class);

    expect(User::query()->whereKey($late->id)->exists())->toBeTrue()
        ->and(User::query()->whereKey($victim->id)->exists())->toBeTrue();
});

test('a users restore is refused when the redis session handler is not cache based', function () {
    $directory = storage_path('framework/testing/sessions-'.Str::random(8));
    File::ensureDirectoryExists($directory);

    // A custom creator wins over the built-in `redis` driver, so the store
    // reports `redis` while its handler is a file handler.
    app('session')->extend('redis', fn () => new FileSessionHandler(app('files'), $directory, 120));
    useRestoreSessionDriver(['session.driver' => 'redis']);

    $victim = makeRestoreSessionUser(972, '1717171717');
    $archive = app(BackupService::class)->exportTable('users');

    $this->resyncSequence('users');
    $late = User::factory()->create(['id' => 973, 'n_code' => '1818181818']);

    expect(fn () => app(RestoreService::class)->restoreArchive($archive->path, 'users'))
        ->toThrow(RuntimeException::class);

    expect(User::query()->whereKey($late->id)->exists())->toBeTrue()
        ->and(User::query()->whereKey($victim->id)->exists())->toBeTrue();

    File::deleteDirectory($directory);
});

test('a users restore is refused when the redis session cache is not a RedisStore', function () {
    app('session')->extend('redis', fn () => new CacheBasedSessionHandler(
        new Repository(new ArrayStore),
        120
    ));
    useRestoreSessionDriver(['session.driver' => 'redis']);

    $victim = makeRestoreSessionUser(974, '1919191919');
    $archive = app(BackupService::class)->exportTable('users');

    $this->resyncSequence('users');
    $late = User::factory()->create(['id' => 975, 'n_code' => '2020202020']);

    expect(fn () => app(RestoreService::class)->restoreArchive($archive->path, 'users'))
        ->toThrow(RuntimeException::class);

    expect(User::query()->whereKey($late->id)->exists())->toBeTrue()
        ->and(User::query()->whereKey($victim->id)->exists())->toBeTrue();
});

test('a users restore is refused when the redis session client is neither PhpRedis nor Predis', function () {
    $factory = new class implements Factory
    {
        public function connection($name = null)
        {
            return new stdClass;
        }
    };

    app('session')->extend('redis', fn () => new CacheBasedSessionHandler(
        new Repository(new RedisStore($factory, 'restore-session-client-test_')),
        120
    ));
    useRestoreSessionDriver(['session.driver' => 'redis']);

    $victim = makeRestoreSessionUser(976, '2121212121');
    $archive = app(BackupService::class)->exportTable('users');

    $this->resyncSequence('users');
    $late = User::factory()->create(['id' => 977, 'n_code' => '2222222222']);

    expect(fn () => app(RestoreService::class)->restoreArchive($archive->path, 'users'))
        ->toThrow(RuntimeException::class);

    expect(User::query()->whereKey($late->id)->exists())->toBeTrue()
        ->and(User::query()->whereKey($victim->id)->exists())->toBeTrue();
});

test('a users restore also drops guest sessions from the file store', function () {
    $directory = storage_path('framework/testing/sessions-'.Str::random(8));
    File::ensureDirectoryExists($directory);

    useRestoreSessionDriver(['session.driver' => 'file', 'session.files' => $directory]);

    $admin = makeRestoreSessionUser(978, '2323232323');
    $this->resyncSequence('users');

    $guestSession = craftRestoreGuestSession('guest978');
    $adminSession = craftRestoreSession($this, 'admin979', $admin);

    expect(File::exists($directory.'/'.$guestSession))->toBeTrue();

    useRestoreSessionAsCurrent($adminSession);
    $this->actingAs($admin);

    $archive = app(BackupService::class)->exportTable('users');

    app(RestoreService::class)->restoreArchive($archive->path, 'users');

    // No owner index to narrow the purge: the guest goes with the accounts,
    // and only the session running the restore survives.
    expect(File::exists($directory.'/'.$guestSession))->toBeFalse()
        ->and(File::exists($directory.'/'.$adminSession))->toBeTrue();

    File::deleteDirectory($directory);
});

test('a users restore also drops guest sessions from the redis store', function () {
    try {
        app('redis')->connection('cache')->ping();
    } catch (Throwable $exception) {
        $this->markTestSkipped('Redis is not available: '.$exception->getMessage());
    }

    useRestoreSessionDriver([
        'session.driver' => 'redis',
        'session.store' => 'redis',
        'cache.prefix' => 'restore-guest-'.Str::random(8).'_',
    ]);
    app('cache')->forgetDriver('redis');

    $admin = makeRestoreSessionUser(980, '2424242424');
    $this->resyncSequence('users');

    $guestSession = craftRestoreGuestSession('guest980');
    $adminSession = craftRestoreSession($this, 'admin981', $admin);

    $sessions = app('session')->driver()->getHandler()->getCache();

    expect($sessions->get($guestSession))->not->toBeNull();

    useRestoreSessionAsCurrent($adminSession);
    $this->actingAs($admin);

    $archive = app(BackupService::class)->exportTable('users');

    app(RestoreService::class)->restoreArchive($archive->path, 'users');

    expect($sessions->get($guestSession))->toBeNull()
        ->and($sessions->get($adminSession))->not->toBeNull();

    $sessions->forget($adminSession);
});

test('a users restore keeps guest sessions of the database store, which belong to no account', function () {
    useRestoreSessionDriver(['session.driver' => 'database']);

    $admin = makeRestoreSessionUser(982, '2525252525');
    $this->resyncSequence('users');

    $guestSession = craftRestoreGuestSession('guest982');
    $adminSession = craftRestoreSession($this, 'admin983', $admin);

    useRestoreSessionAsCurrent($adminSession);
    $this->actingAs($admin);

    $archive = app(BackupService::class)->exportTable('users');

    app(RestoreService::class)->restoreArchive($archive->path, 'users');

    // The database revocation filters on `user_id`, so a guest row is not in
    // the revoked set; only the file/redis purge is broader.
    expect(DB::table('sessions')->where('id', $guestSession)->exists())->toBeTrue()
        ->and(DB::table('sessions')->where('id', $adminSession)->exists())->toBeTrue();
});
