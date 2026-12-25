<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\CoversNothing;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

#[CoversNothing]
class ApiLogoutTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase {
        connectionsToTransact as private refreshDatabaseConnectionsToTransact;
    }

    /**
     * The refresh/logout concurrency test must use committed rows visible to
     * child processes; every other test in this class keeps the standard
     * wrapping transaction.
     */
    private const CONCURRENCY_TEST = 'test_refresh_committed_before_logout_lock_revokes_the_successor_in_the_same_family';

    /**
     * Every permission `User::getApiTokenAbilities()` may walk for the real
     * refresh child in the concurrency test. Only rows this test creates are
     * removed in cleanup.
     */
    private const PERMISSIONS = [
        'organization',
        'manage_hardware',
        'view_assigned_tickets',
        'view_all_tickets',
        'create_ticket',
        'manage_unit_tickets',
        'kargozini',
        'manage_personnel',
        'calendar',
        'view_hr_dashboard',
        'map',
        'bw',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->name() === self::CONCURRENCY_TEST) {
            return;
        }

        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    /**
     * @return array<int, string>
     */
    protected function connectionsToTransact(): array
    {
        if ($this->name() === self::CONCURRENCY_TEST) {
            return [];
        }

        return $this->refreshDatabaseConnectionsToTransact();
    }

    /**
     * Create a user and a real Bearer token with the user's own abilities,
     * returning the plain-text token and the stored PersonalAccessToken id.
     *
     * @return array{token: string, id: int}
     */
    private function userWithToken(): array
    {
        ['user' => $user] = $this->createUserWithUnit();
        $new = $user->createToken('flutter-app', $user->getApiTokenAbilities());

        return ['token' => $new->plainTextToken, 'id' => $new->accessToken->id];
    }

    public function test_logout_revokes_the_current_token(): void
    {
        ['token' => $token, 'id' => $tokenId] = $this->userWithToken();

        $this->apiPost('/api/logout', [], $token)->assertNoContent();

        // Assert on the DATABASE, not on a status code alone — a swallowed
        // failure must not pass (the #936 lesson). The row is soft-revoked so
        // its lineage survives for reuse detection (#2398).
        $row = $this->tokenRow($tokenId);
        $this->assertNotNull($row->revoked_at);
        $this->assertNull($row->rotated_at);

        // The now-revoked token is rejected on the next request.
        $this->apiGet('/api/user', $token)->assertUnauthorized();
    }

    public function test_logout_keeps_other_device_tokens(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $first = $user->createToken('flutter-app', $user->getApiTokenAbilities());
        $second = $user->createToken('flutter-app', $user->getApiTokenAbilities());

        $this->apiPost('/api/logout', [], $first->plainTextToken)->assertNoContent();

        // Only the current session dies — NOT `tokens()->delete()`.
        $this->assertNotNull($this->tokenRow($first->accessToken->id)->revoked_at);
        $this->assertNull($this->tokenRow($second->accessToken->id)->revoked_at);

        $this->apiGet('/api/user', $second->plainTextToken)->assertOk();
    }

    public function test_logout_without_token_returns_401(): void
    {
        $this->forgetGuards();

        $this->postJson('/api/logout')->assertUnauthorized();
    }

    /**
     * With `statefulApi()` enabled, a browser/session request reaches the
     * Sanctum guard as a `TransientToken`, which has no `delete()` method.
     * The handler must be conditional or this is a 500.
     */
    public function test_logout_via_session_cookie_does_not_500(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $this->actingAs($user)->postJson('/api/logout')->assertNoContent();
    }

    /**
     * #2448 — a cookie-authenticated logout must actually end the web session,
     * not return 204 and leave the cookie usable. It must not touch the same
     * user's Bearer tokens.
     */
    public function test_logout_via_session_cookie_closes_the_session_and_keeps_bearer_tokens(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $bearer = $user->createToken('flutter-app', $user->getApiTokenAbilities());
        $sessionId = $this->startWebSession($user);

        $logout = $this->withCredentials()
            ->withCookie(config('session.cookie'), $sessionId)
            ->postJson('/api/logout', [], ['Referer' => url('/map')]);

        $logout->assertNoContent();

        // Same session cookie must be dead on the next request.
        app('session.store')->flush();
        Auth::forgetGuards();
        $this->withCredentials()
            ->withCookie(config('session.cookie'), $sessionId)
            ->getJson('/api/user', ['Referer' => url('/map')])
            ->assertUnauthorized();

        $logout->assertHeader('Clear-Site-Data', '"cache"');
        $this->assertDatabaseHas('activity_logs', [
            'type' => 'logout',
            'user_id' => $user->id,
        ]);

        // Cookie logout is not a token endpoint: the user's Bearer tokens live.
        $this->assertNull($this->tokenRow($bearer->accessToken->id)->revoked_at);
        $this->apiGet('/api/user', $bearer->plainTextToken)->assertOk();
    }

    /**
     * #2448 — logging out via the API must also invalidate an old remember-me
     * recaller cookie instead of letting it re-authenticate the session.
     */
    public function test_logout_via_session_cookie_invalidates_remember_me(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $sessionId = $this->startWebSession($user, remember: true);

        $guard = Auth::guard('web');
        $this->assertInstanceOf(SessionGuard::class, $guard);
        $oldRememberToken = (string) $user->fresh()->remember_token;
        $this->assertNotSame('', $oldRememberToken);
        $recaller = $user->id.'|'.$oldRememberToken.'|'.$guard->hashPasswordForCookie($user->password);

        $this->withCredentials()
            ->withCookie(config('session.cookie'), $sessionId)
            ->withCookie($guard->getRecallerName(), $recaller)
            ->postJson('/api/logout', [], ['Referer' => url('/map')])
            ->assertNoContent();

        $this->assertNotSame($oldRememberToken, $user->fresh()->remember_token);

        // Only the old recaller remains: it must not revive the session.
        $this->defaultCookies = [];
        app('session.store')->flush();
        Auth::forgetGuards();
        $this->withCredentials()
            ->withCookie($guard->getRecallerName(), $recaller)
            ->getJson('/api/user', ['Referer' => url('/map')])
            ->assertUnauthorized();
    }

    public function test_logout_does_not_revoke_another_users_token(): void
    {
        ['token' => $actorToken, 'id' => $actorTokenId] = $this->userWithToken();
        ['user' => $other] = $this->createUserWithUnit();
        $otherToken = $other->createToken('flutter-app', $other->getApiTokenAbilities());

        $this->apiPost('/api/logout', [], $actorToken)->assertNoContent();

        $this->assertNotNull($this->tokenRow($actorTokenId)->revoked_at);
        $this->assertNull($this->tokenRow($otherToken->accessToken->id)->revoked_at);
        $this->apiGet('/api/user', $otherToken->plainTextToken)->assertOk();
    }

    /**
     * #2398 — a concurrent refresh commits successor B in the same family
     * while logout has already resolved token A through the guard. Logout must
     * wait on the users-row lock (users -> tokens), then soft-revoke the whole
     * family so B cannot survive logout. Other sessions of the same user stay
     * live.
     */
    public function test_refresh_committed_before_logout_lock_revokes_the_successor_in_the_same_family(): void
    {
        $fixture = $this->createConcurrencyFixture();
        $dir = storage_path('framework/testing/logout-refresh-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $go = $dir.'/go';

            // The real refresh child mints the successor, soft-revokes token A
            // and pauses inside its transaction before commit. It therefore
            // holds the users row lock while the replacement is uncommitted.
            $refreshProcess = $this->startRefreshProcess(
                $fixture['plain'],
                $dir.'/refresh-ready',
                $go,
            );
            $processes[] = $refreshProcess;

            $this->awaitFile($dir.'/refresh-ready', 'refresh barrier');
            touch($go);
            $this->awaitFile($dir.'/refresh-ready.paused', 'refresh transaction pause');

            // Start logout with token A while the refresh is still uncommitted.
            // The guard resolves the still-committed A row, then the logout
            // transaction blocks on the users row held by refresh.
            $logoutProcess = $this->startLogoutProcess(
                $fixture['plain'],
                $dir.'/logout-ready',
                $go,
            );
            $processes[] = $logoutProcess;

            $this->awaitFile($dir.'/logout-ready', 'logout barrier');
            $this->awaitChildWaiting((int) file_get_contents($dir.'/logout-ready.pid'), $dir);

            // Let refresh commit first. Logout then acquires the users lock and
            // must revoke the whole family, including the fresh successor.
            touch($dir.'/refresh-ready.proceed');

            $refreshResult = $refreshProcess->wait();
            $this->assertSame(
                0,
                $refreshResult->exitCode(),
                'Refresh child failed: '.$refreshResult->errorOutput(),
            );

            [$refreshStatus, $refreshBody] = $this->splitStatusAndBody($refreshResult->output());
            $this->assertSame(200, $refreshStatus, $refreshBody);

            $successorToken = json_decode($refreshBody, true)['token'] ?? null;
            $this->assertIsString($successorToken, 'Refresh child returned no token: '.$refreshBody);
            $successorId = (int) explode('|', $successorToken, 2)[0];

            $logoutResult = $logoutProcess->wait();
            $this->assertSame(
                0,
                $logoutResult->exitCode(),
                'Logout child failed: '.$logoutResult->errorOutput(),
            );

            [$logoutStatus, $logoutBody] = $this->splitStatusAndBody($logoutResult->output());
            $this->assertSame(204, $logoutStatus, $logoutBody);
            $this->assertSame('', trim($logoutBody));

            // The successor minted by refresh must not survive logout. The
            // unfixed hard-delete only deleted stale row A, leaving B live.
            $this->assertSame(0, $this->activeCountInFamily($fixture['family']));
            $this->apiGet('/api/user', $successorToken)->assertUnauthorized();

            // Both lineage rows survive, soft-revoked — including the successor.
            $familyRows = DB::table('personal_access_tokens')
                ->where('family_id', $fixture['family'])
                ->orderBy('id')
                ->get();

            $this->assertCount(2, $familyRows);
            $this->assertSame(
                [$fixture['tokenId'], $successorId],
                $familyRows->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            );

            foreach ($familyRows as $row) {
                $this->assertNotNull(
                    $row->revoked_at,
                    "Token row {$row->id} in the logged-out family must be revoked.",
                );
            }

            // Another session (different family) of the same user is untouched.
            $this->assertNull(
                DB::table('personal_access_tokens')->where('id', $fixture['otherId'])->value('revoked_at'),
            );
            $this->apiGet('/api/user', $fixture['otherPlain'])->assertOk();
        } finally {
            foreach ($processes as $process) {
                $process->stop(1);
            }

            $this->cleanUpConcurrencyFixture($fixture);
            $this->removeDir($dir);
        }
    }

    public function test_logout_route_is_throttled(): void
    {
        $route = app('router')->getRoutes()->match(
            Request::create('/api/logout', 'POST')
        );

        $this->assertNotNull($route);

        $middleware = collect($route->gatherMiddleware())->map(fn ($m) => (string) $m);
        $this->assertTrue(
            $middleware->contains(fn ($m) => str_contains($m, 'throttle:api-user')),
            'POST /api/logout must sit inside the auth:sanctum + throttle:api-user group'
        );
        $this->assertTrue(
            $middleware->contains(fn ($m) => str_contains($m, 'auth:sanctum')),
            'POST /api/logout must require auth:sanctum'
        );
    }

    private function tokenRow(int $id): object
    {
        $row = DB::table('personal_access_tokens')->where('id', $id)->first();

        $this->assertNotNull($row, "Token row {$id} should still exist.");

        return $row;
    }

    /**
     * Seed a real web session in the array session driver and return its id.
     */
    private function startWebSession(User $user, bool $remember = false): string
    {
        if ($remember) {
            $user->forceFill(['remember_token' => Str::random(60)])->save();
        }

        $guard = Auth::guard('web');
        $this->assertInstanceOf(SessionGuard::class, $guard);

        $store = app('session.store');
        $store->start();
        $store->flush();
        $store->put('login_web_'.sha1(SessionGuard::class), $user->id);
        $store->put('password_hash_web', $user->password);
        $store->put('session_epoch', $user->session_epoch);
        $store->put('_token', Str::random(40));
        $store->save();

        return $store->getId();
    }

    private function activeCountInFamily(string $family): int
    {
        return DB::table('personal_access_tokens')
            ->where('family_id', $family)
            ->whereNull('revoked_at')
            ->count();
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function splitStatusAndBody(string $output): array
    {
        $parts = explode("\n", trim($output), 2);

        return [(int) ($parts[0] ?? 0), $parts[1] ?? ''];
    }

    private function startRefreshProcess(string $token, string $ready, string $go): InvokedProcess
    {
        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Keep the guard from writing last_used_at while the transaction is paused on
// the token row; the test needs the other side to reach the users row lock.
config(['sanctum.last_used_at' => false]);

$pid = (int) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;
file_put_contents($argv[2].'.pid', (string) $pid);

$armed = true;
Illuminate\Support\Facades\DB::listen(function ($query) use ($argv, &$armed) {
    if (! $armed) {
        return;
    }

    if (str_contains($query->sql, 'personal_access_tokens')
        && str_contains($query->sql, 'rotated_at')) {
        $armed = false;
        touch($argv[2].'.paused');
        $deadline = microtime(true) + 30;
        while (! is_file($argv[2].'.proceed') && microtime(true) < $deadline) {
            usleep(20_000);
        }
        if (! is_file($argv[2].'.proceed')) {
            fwrite(STDERR, 'proceed timeout');

            exit(4);
        }
    }
});

touch($argv[2]);

$deadline = microtime(true) + 30;
while (! is_file($argv[3]) && microtime(true) < $deadline) {
    usleep(20_000);
}

if (! is_file($argv[3])) {
    fwrite(STDERR, 'go marker timeout');

    exit(3);
}

$request = Illuminate\Http\Request::create(
    '/api/token/refresh',
    'POST',
    [], [], [],
    ['HTTP_AUTHORIZATION' => 'Bearer '.$argv[4], 'HTTP_ACCEPT' => 'application/json'],
);

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
echo $response->getStatusCode()."\n".$response->getContent();
$kernel->terminate($request, $response);
PHP;

        $connection = config('database.connections.pgsql');

        return ProcessFacade::env([
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => $connection['database'],
            'DB_USERNAME' => $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
            'SANCTUM_MAX_TOKENS_PER_USER' => '10',
        ])
            ->path(base_path())
            ->timeout(60)
            ->start([PHP_BINARY, '-r', $code, base_path(), $ready, $go, $token]);
    }

    private function startLogoutProcess(string $token, string $ready, string $go): InvokedProcess
    {
        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

config(['sanctum.last_used_at' => false]);

$pid = (int) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;
file_put_contents($argv[2].'.pid', (string) $pid);
touch($argv[2]);

$deadline = microtime(true) + 30;
while (! is_file($argv[3]) && microtime(true) < $deadline) {
    usleep(20_000);
}

if (! is_file($argv[3])) {
    fwrite(STDERR, 'go marker timeout');

    exit(3);
}

$request = Illuminate\Http\Request::create(
    '/api/logout',
    'POST',
    [], [], [],
    ['HTTP_AUTHORIZATION' => 'Bearer '.$argv[4], 'HTTP_ACCEPT' => 'application/json'],
);

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
echo $response->getStatusCode()."\n".$response->getContent();
$kernel->terminate($request, $response);
PHP;

        $connection = config('database.connections.pgsql');

        return ProcessFacade::env([
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => $connection['database'],
            'DB_USERNAME' => $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
            'SANCTUM_MAX_TOKENS_PER_USER' => '10',
        ])
            ->path(base_path())
            ->timeout(60)
            ->start([PHP_BINARY, '-r', $code, base_path(), $ready, $go, $token]);
    }

    private function awaitFile(string $path, string $label): void
    {
        $deadline = microtime(true) + 30;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                $this->fail("Timed out waiting for {$label} ({$path}).");
            }

            usleep(20_000);
        }
    }

    /**
     * Poll `pg_locks` until the logout child is blocked on the lock held by
     * the paused refresh transaction. The refresh transaction is still open,
     * so the child can only be waiting after it passed the guard with token A.
     */
    private function awaitChildWaiting(int $pid, string $dir): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) <= $deadline) {
            $waiting = (int) DB::selectOne(
                'select count(*) as c from pg_locks where pid = ? and granted = false',
                [$pid],
            )->c;

            if ($waiting > 0) {
                return;
            }

            usleep(20_000);
        }

        $locks = DB::select(
            'select l.granted, l.mode, l.locktype, c.relname
               from pg_locks l left join pg_class c on c.oid = l.relation
              where l.pid = ?',
            [$pid],
        );

        $this->fail(
            "Logout child {$pid} never blocked on the held lock. locks=".json_encode($locks)
            .' files='.json_encode(array_map('basename', glob($dir.'/*') ?: [])),
        );
    }

    /**
     * @return array{user: User, person: Person, unit: Unit, plain: string, tokenId: int, family: string, otherPlain: string, otherId: int, permissionIds: list<int>, emptyLookupTables: list<string>}
     */
    private function createConcurrencyFixture(): array
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $permissionIds = [];

        foreach (self::PERMISSIONS as $name) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);

            if ($permission->wasRecentlyCreated) {
                $permissionIds[] = (int) $permission->id;
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $unit = Unit::factory()->create();
        $person = Person::factory()->create(['u_id' => $unit->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        $current = $user->createToken('flutter-app', ['notifications:read'], now()->addMinutes(1440));
        $currentId = (int) $current->accessToken->id;

        DB::table('personal_access_tokens')->where('id', $currentId)->update([
            'created_at' => now()->subMinutes(1380),
            'expires_at' => now()->addMinutes(60),
        ]);

        $family = (string) DB::table('personal_access_tokens')->where('id', $currentId)->value('family_id');

        $other = $user->createToken('flutter-app', ['notifications:read'], now()->addMinutes(1440));

        return [
            'user' => $user,
            'person' => $person,
            'unit' => $unit,
            'plain' => $current->plainTextToken,
            'tokenId' => $currentId,
            'family' => $family,
            'otherPlain' => $other->plainTextToken,
            'otherId' => (int) $other->accessToken->id,
            'permissionIds' => $permissionIds,
            'emptyLookupTables' => $emptyLookupTables,
        ];
    }

    /**
     * @param  array{user: User, person: Person, unit: Unit, plain: string, tokenId: int, family: string, otherPlain: string, otherId: int, permissionIds: list<int>, emptyLookupTables: list<string>}  $fixture
     */
    private function cleanUpConcurrencyFixture(array $fixture): void
    {
        $user = $fixture['user'];

        DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->id)
            ->delete();
        DB::table('model_has_permissions')
            ->where('model_type', User::class)
            ->where('model_id', $user->id)
            ->delete();
        DB::table('model_has_roles')
            ->where('model_type', User::class)
            ->where('model_id', $user->id)
            ->delete();
        DB::table('user_units')->where('user_id', $user->id)->delete();
        DB::table('notifications')->where('user_id', $user->id)->delete();

        User::withTrashed()->find($user->id)?->forceDelete();
        $fixture['person']->delete();

        if (! Person::where('u_id', $fixture['unit']->id)->exists()) {
            $fixture['unit']->delete();
        }

        foreach ($fixture['permissionIds'] as $permissionId) {
            DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('model_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }

        foreach ($fixture['emptyLookupTables'] as $table) {
            DB::table($table)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($dir);
    }
}
