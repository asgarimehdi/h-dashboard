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
 * #2224 — the login cap (`SANCTUM_MAX_TOKENS_PER_USER`) used to be enforced by
 * a mint-then-prune transaction with no user-row lock. Two simultaneous
 * logins each pruned against the same committed set, so both committed and
 * the live set could exceed the cap; worse, one login's prune could delete
 * the token the other had just returned.
 *
 * The class opts out of `RefreshDatabase`'s wrapping transaction: a second
 * database session (child process) can only see committed rows, and the race
 * must run against real committed rows. Clean-up is explicit, mirroring
 * `ApiTokenRefreshConcurrencyTest` / `HardwareRestoreConcurrencyTest`.
 */
class ApiLoginConcurrencyTest extends TestCase
{
    use InteractsWithApiTokens;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /**
     * Every permission `User::getApiTokenAbilities()` probes. Spatie throws
     * `PermissionDoesNotExist` for a missing name, so an unseeded committed
     * database would turn the login into a 500. Only the rows this test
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
     * Two real logins start from a shared barrier while the user already holds
     * a full set of live tokens (cap = 3). Both requests must succeed, exactly
     * three tokens may stay live, and both returned tokens must still work.
     *
     * Before the user-row lock this test failed with four live tokens: the two
     * transactions both minted, neither saw the other's uncommitted insert, and
     * both pruned the same committed row.
     */
    public function test_two_concurrent_logins_respect_the_live_token_cap(): void
    {
        config(['sanctum.max_tokens_per_user' => 3]);

        $fixture = $this->createFixture(preExistingTokens: 3);
        $dir = storage_path('framework/testing/login-cap-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $go = $dir.'/go';

            for ($i = 0; $i < 2; $i++) {
                $processes[] = $this->startLoginProcess($fixture['user']->n_code, $dir.'/ready-'.$i, $go, $dir.'/inserted-'.$i);
            }

            $this->awaitBarrier($dir, 2);
            touch($go);

            $tokens = [];

            foreach ($processes as $index => $process) {
                $result = $process->wait();
                $this->assertSame(
                    0,
                    $result->exitCode(),
                    "Login child {$index} failed: ".$result->errorOutput(),
                );

                $parts = explode("\n", trim($result->output()), 2);
                $status = (int) ($parts[0] ?? 0);
                $body = $parts[1] ?? '';

                $this->assertSame(
                    200,
                    $status,
                    "Login child {$index} answered {$status}: {$body}",
                );

                $token = json_decode($body, true)['token'] ?? null;
                $this->assertIsString($token, "Login child {$index} returned no token: {$body}");
                $tokens[] = $token;
            }

            $this->assertSame(
                3,
                $this->liveTokenCount($fixture['user']),
                'Two concurrent logins on a full token set must not push the live count past the cap.',
            );

            // A login whose prune deleted the other login's fresh token would
            // answer 401 here. apiGet() calls forgetGuards() first, otherwise
            // the cached Sanctum user makes this assertion vacuous.
            foreach ($tokens as $token) {
                $this->apiGet('/api/user', $token)->assertOk();
            }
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
     * @return array{user: User, person: Person, unit: Unit, permissionIds: list<int>, emptyLookupTables: list<string>}
     */
    private function createFixture(int $preExistingTokens): array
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

        // Seed the cap directly instead of through `POST /api/login`: the
        // api-login budget is 5/min per account, and these tokens are what the
        // two real logins must prune correctly.
        for ($i = 0; $i < $preExistingTokens; $i++) {
            $user->createToken('flutter-app', ['notifications:read'], now()->addMinutes(1440));
        }

        return [
            'user' => $user,
            'person' => $person,
            'unit' => $unit,
            'permissionIds' => $permissionIds,
            'emptyLookupTables' => $emptyLookupTables,
        ];
    }

    private function startLoginProcess(string $nCode, string $ready, string $go, string $inserted): InvokedProcess
    {
        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// #2224 determinism: hold the window between mint and prune open until BOTH
// logins have inserted their token (or the peer is provably blocked by the
// user-row lock). Without the lock both inserts are uncommitted here, so
// neither transaction can see the other — the exact race the route fix closes.
// With the lock the second child cannot insert yet, the marker never appears,
// and this wait simply times out before the first child prunes and commits.
Illuminate\Support\Facades\DB::listen(static function ($query) use ($argv): void {
    $sql = strtolower($query->sql);

    if (! str_contains($sql, 'personal_access_tokens')) {
        return;
    }

    if (str_starts_with($sql, 'insert into')) {
        touch($argv[6]);

        $deadline = microtime(true) + 1.5;
        while (count(glob(dirname($argv[6]).'/inserted-*') ?: []) < 2 && microtime(true) < $deadline) {
            usleep(10_000);
        }
    }

    // Give the competing cutoff SELECT time to run before this transaction
    // commits. On the unfixed route that makes both prunes target the same
    // committed row and leave one token over the cap.
    if (str_starts_with($sql, 'delete from')) {
        usleep(1_000_000);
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
            'SANCTUM_MAX_TOKENS_PER_USER' => '3',
        ])
            ->path(base_path())
            ->timeout(60)
            ->start([PHP_BINARY, '-r', $code, base_path(), $ready, $go, $nCode, 'password', $inserted]);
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
                $this->fail("Only {$ready}/{$expected} login children reached the barrier.");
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
     * @param  array{user: User, person: Person, unit: Unit, permissionIds: list<int>, emptyLookupTables: list<string>}  $fixture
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
