<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\TestCase;

/**
 * #2227 — login (#2224) serialised mint+prune on the user's row, but refresh
 * (#2168) locked only the token row. The two paths therefore did not
 * serialise against each other: a concurrent login could prune the
 * pre-rotation set while refresh minted a replacement outside login's
 * `id < L` cutoff, letting the live set grow past the cap, and (at the cap)
 * delete the refreshable row before rotation could lock it.
 *
 * The fix takes the same `users` row lock at the start of the refresh
 * transaction, before the token lock (`users → tokens`, the order login uses).
 *
 * The class opts out of `RefreshDatabase`'s wrapping transaction: a second
 * database session (child process) can only see committed rows, and the race
 * must run against real committed rows. Clean-up is explicit, mirroring
 * `ApiLoginConcurrencyTest` / `ApiTokenRefreshConcurrencyTest`.
 */
class ApiLoginRefreshConcurrencyTest extends TestCase
{
    use InteractsWithApiTokens;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /**
     * Every permission `User::getApiTokenAbilities()` probes. Spatie throws
     * `PermissionDoesNotExist` for a missing name, so an unseeded committed
     * database would turn login/refresh into a 500. Only the rows this test
     * creates are removed in `finally`.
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

    /**
     * The fixture starts below the cap (one refreshable token), so login's
     * prune cannot legitimately delete the refreshable row: both requests must
     * answer 200 regardless of which path wins the user lock. The cap is
     * asserted afterwards, which is the acceptance criterion (#2227), not
     * "every request wins" (a login at the cap may still prune the refreshable
     * token and send refresh to a documented 401).
     */
    private const CAP = 3;

    public function test_concurrent_login_and_refresh_keep_the_refresh_token_alive_within_the_cap(): void
    {
        $fixture = $this->createFixture();
        $dir = storage_path('framework/testing/login-refresh-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $go = $dir.'/go';

            $processes[] = $this->startLoginProcess($fixture['user']->n_code, $dir.'/ready-login', $go);
            $processes[] = $this->startRefreshProcess($fixture['plain'], $dir.'/ready-refresh', $go);

            $this->awaitBarrier($dir, 2);
            touch($go);

            [$loginStatus, $loginToken] = $this->awaitResult($processes[0], 'Login');
            [$refreshStatus, $refreshToken] = $this->awaitResult($processes[1], 'Refresh');

            $this->assertSame(200, $loginStatus, 'Login lost the cross-path race.');
            $this->assertSame(200, $refreshStatus, 'Refresh lost the cross-path race on a below-cap fixture.');

            // A login whose prune deleted the freshly rotated row would make
            // this 401. apiGet() forgets guards first, otherwise the cached
            // Sanctum user makes the assertion vacuous.
            $this->apiGet('/api/user', $loginToken)->assertOk();
            $this->apiGet('/api/user', $refreshToken)->assertOk();

            $live = $this->liveTokenCount($fixture['user']);
            $this->assertLessThanOrEqual(
                self::CAP,
                $live,
                'Concurrent login+refresh must not push the live token count past the cap.',
            );

            // Rotation is a soft revoke: the original row is kept for reuse
            // detection, never hard-deleted by the concurrent login's prune.
            $this->assertDatabaseHas('personal_access_tokens', ['id' => $fixture['tokenId']]);

            $original = DB::table('personal_access_tokens')->where('id', $fixture['tokenId'])->first();
            $this->assertNotNull($original->revoked_at);
            $this->assertNotNull($original->rotated_at);
        } finally {
            foreach ($processes as $process) {
                $process->stop(1);
            }

            $this->cleanUp($fixture);

            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    /**
     * @return array{user: User, person: Person, unit: Unit, plain: string, tokenId: int, permissionIds: list<int>, emptyLookupTables: list<string>}
     */
    private function createFixture(): array
    {
        // The fixture is committed (this class opts out of the wrapping
        // transaction), and the Person/User factories lazily create one row in
        // each empty reference table. Remember which tables were empty first so
        // cleanup removes only the rows this test caused; a leftover lookup row
        // poisons later tests that assert an empty database (BackupFullRestoreTest,
        // SeederGuardTest).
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

        // One refreshable token (the live set starts below CAP): 23h old, so it
        // sits in the last hour of its 24h life and refresh accepts it.
        $new = $user->createToken('flutter-app', ['notifications:read'], now()->addMinutes(60));

        DB::table('personal_access_tokens')->where('id', $new->accessToken->id)->update([
            'created_at' => now()->subMinutes(1380),
            'expires_at' => now()->addMinutes(60),
        ]);

        return [
            'user' => $user,
            'person' => $person,
            'unit' => $unit,
            'plain' => $new->plainTextToken,
            'tokenId' => (int) $new->accessToken->id,
            'permissionIds' => $permissionIds,
            'emptyLookupTables' => $emptyLookupTables,
        ];
    }

    private function startLoginProcess(string $nCode, string $ready, string $go): InvokedProcess
    {
        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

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
    '/api/login',
    'POST',
    ['n_code' => $argv[4], 'password' => $argv[5]],
    [], [],
    ['HTTP_ACCEPT' => 'application/json'],
);

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
echo $response->getStatusCode()."\n".$response->getContent();
$kernel->terminate($request, $response);
PHP;

        return $this->startChild($code, [$ready, $go, $nCode, 'password'], [
            'SANCTUM_MAX_TOKENS_PER_USER' => (string) self::CAP,
        ]);
    }

    private function startRefreshProcess(string $token, string $ready, string $go): InvokedProcess
    {
        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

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

        return $this->startChild($code, [$ready, $go, $token]);
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $extraEnv
     */
    private function startChild(string $code, array $arguments, array $extraEnv = []): InvokedProcess
    {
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
            ...$extraEnv,
        ])
            ->path(base_path())
            ->timeout(60)
            ->start([PHP_BINARY, '-r', $code, base_path(), ...$arguments]);
    }

    /**
     * @return array{0: int, 1: ?string}
     */
    private function awaitResult(InvokedProcess $process, string $label): array
    {
        $result = $process->wait();
        $this->assertSame(
            0,
            $result->exitCode(),
            "{$label} child failed: ".$result->errorOutput(),
        );

        $parts = explode("\n", trim($result->output()), 2);
        $status = (int) ($parts[0] ?? 0);
        $body = $parts[1] ?? '';

        $token = null;

        if ($status === 200) {
            $token = json_decode($body, true)['token'] ?? null;
            $this->assertIsString($token, "{$label} child returned no token: {$body}");
        }

        return [$status, $token];
    }

    private function awaitBarrier(string $dir, int $expected): void
    {
        $deadline = microtime(true) + 40;

        while (true) {
            $ready = count(glob($dir.'/ready-*') ?: []);

            if ($ready >= $expected) {
                return;
            }

            if (microtime(true) > $deadline) {
                $this->fail("Only {$ready}/{$expected} children reached the barrier.");
            }

            usleep(20_000);
        }
    }

    private function liveTokenCount(User $user): int
    {
        return DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->id)
            ->whereNull('revoked_at')
            ->count();
    }

    /**
     * @param  array{user: User, person: Person, unit: Unit, plain: string, tokenId: int, permissionIds: list<int>, emptyLookupTables: list<string>}  $fixture
     */
    private function cleanUp(array $fixture): void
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

        $user->forceDelete();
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
}
