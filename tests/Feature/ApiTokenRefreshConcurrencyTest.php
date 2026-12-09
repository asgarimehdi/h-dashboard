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
use Symfony\Component\Process\Process;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\TestCase;

/**
 * #2168 — rotation of `POST /api/token/refresh` must be serialised on the
 * caller's row. Two refreshes of the same token used to pass `auth:sanctum`,
 * both mint a new row, and the second `delete()` silently removed nothing, so
 * the account ended up with two live tokens.
 *
 * The class opts out of `RefreshDatabase`'s wrapping transaction: a second
 * database session (or a child process) can only see committed rows, and the
 * race must run against real committed rows. Clean-up is explicit, mirroring
 * `HardwareRestoreConcurrencyTest` / `UserPrimaryUnitConcurrencyTest`.
 */
class ApiTokenRefreshConcurrencyTest extends TestCase
{
    use InteractsWithApiTokens;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /**
     * Every permission `User::getApiTokenAbilities()` probes. Spatie throws
     * `PermissionDoesNotExist` for a missing name, so an unseeded committed
     * database would turn the refresh into a 500. Only the rows this test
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
     * Two real HTTP requests, booted from a shared barrier. One rotates the
     * token, the other loses the row lock and gets a plain 401. The live set
     * must stay at one, so the login cap is not bypassed.
     */
    public function test_two_concurrent_refreshes_produce_one_200_one_401_and_one_live_token(): void
    {
        $fixture = $this->createFixture();
        $dir = storage_path('framework/testing/token-refresh-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $go = $dir.'/go';

            for ($i = 0; $i < 2; $i++) {
                $processes[] = $this->startRefreshProcess($fixture['plain'], $dir.'/ready-'.$i, $go);
            }

            $this->awaitBarrier($dir, 2);
            touch($go);

            $statuses = [];

            foreach ($processes as $index => $process) {
                $result = $process->wait();
                $this->assertSame(
                    0,
                    $result->exitCode(),
                    "Refresh child {$index} failed: ".$result->errorOutput(),
                );
                $statuses[] = (int) trim($result->output());
            }

            sort($statuses);

            $this->assertSame(
                [200, 401],
                $statuses,
                'Two concurrent refreshes of one token must yield exactly one success and one refusal.',
            );

            $this->assertSame(1, $this->liveTokenCount($fixture['user']));
            $this->assertDatabaseHas('personal_access_tokens', ['id' => $fixture['tokenId']]);
            $this->assertNotNull(
                DB::table('personal_access_tokens')->where('id', $fixture['tokenId'])->value('rotated_at')
            );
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
     * Deterministic lock proof: a competing rotation holds the caller's row
     * inside an open transaction (the exact state a refresh leaves between its
     * mint and commit). The real request blocks on `SELECT … FOR UPDATE`, then
     * finds the row gone after the holder commits and must answer 401 without
     * minting a second live token.
     *
     * Against the unfixed route this request answered 200 (its delete removed
     * zero rows silently), leaving the holder's token *and* its own token live.
     * No arbitrary sleep decides the assertion: the holder keeps the lock open
     * while the request is already blocked on it.
     */
    public function test_refresh_loses_cleanly_when_the_token_was_already_rotated(): void
    {
        $fixture = $this->createFixture();
        $connection = config('database.connections.pgsql');
        $holder = null;

        $holderCode = <<<'PHP'
$pdo = new PDO(
    sprintf('pgsql:host=%s;port=%s;dbname=%s', $argv[1], $argv[2], $argv[3]),
    $argv[4],
    $argv[5],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$pdo->beginTransaction();
$pdo->prepare('select id from personal_access_tokens where id = ? for update')->execute([$argv[6]]);
echo "locked\n";
flush();

// Keep the row lock while the real request reaches the guard and blocks on
// its own `last_used_at` UPDATE / our row lock. The window is a failsafe,
// not the assertion: the request can only finish after this commit.
usleep(1_500_000);

$pdo->prepare('insert into personal_access_tokens (tokenable_type, tokenable_id, name, token, abilities, created_at, updated_at, expires_at) values (?, ?, ?, ?, ?, now(), now(), ?)')
    ->execute([$argv[7], $argv[8], 'flutter-app', hash('sha256', random_bytes(32)), '["notifications:read"]', date('Y-m-d H:i:s', time() + 86400)]);
$pdo->prepare('delete from personal_access_tokens where id = ?')->execute([$argv[6]]);
$pdo->commit();
PHP;

        try {
            $holder = new Process([
                PHP_BINARY,
                '-r',
                $holderCode,
                (string) $connection['host'],
                (string) $connection['port'],
                (string) $connection['database'],
                (string) $connection['username'],
                (string) $connection['password'],
                (string) $fixture['tokenId'],
                User::class,
                (string) $fixture['user']->id,
            ], base_path());
            $holder->setTimeout(30);
            $holder->start();

            $deadline = microtime(true) + 10;
            while (microtime(true) < $deadline && ! str_contains($holder->getOutput(), 'locked')) {
                if (! $holder->isRunning()) {
                    break;
                }
                usleep(20_000);
            }

            $this->assertStringContainsString(
                'locked',
                $holder->getOutput(),
                'The competing rotation never took the token row lock: '.$holder->getErrorOutput(),
            );

            // Blocks on the holder's `FOR UPDATE` / `last_used_at` UPDATE, then
            // resumes after the holder deletes the row and commits.
            $this->apiPost('/api/token/refresh', [], $fixture['plain'])->assertUnauthorized();

            $this->assertSame(0, $holder->wait(), 'The competing rotation failed: '.$holder->getErrorOutput());
            $this->assertSame(1, $this->liveTokenCount($fixture['user']));
            $this->assertDatabaseMissing('personal_access_tokens', ['id' => $fixture['tokenId']]);
        } finally {
            $holder?->stop(1);
            $this->cleanUp($fixture);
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

        $new = $user->createToken('flutter-app', ['notifications:read'], now()->addMinutes(1440));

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
echo $response->getStatusCode();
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
        ])
            ->path(base_path())
            ->timeout(60)
            ->start([PHP_BINARY, '-r', $code, base_path(), $ready, $go, $token]);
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
                $this->fail("Only {$ready}/{$expected} refresh children reached the barrier.");
            }

            usleep(20_000);
        }
    }

    private function liveTokenCount(User $user): int
    {
        // #2176: rotated tombstones remain in the table but are not live.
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
