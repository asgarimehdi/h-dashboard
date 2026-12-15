<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * #2251 — the self-service password change saved the new password and deleted
 * the account's Sanctum tokens as two separate statements, with no transaction
 * and no user-row lock. A concurrent `POST /api/token/refresh` could therefore
 * mint a replacement token that survived the revocation.
 *
 * Both paths now serialize on the user's row (`users → tokens`), so the two
 * possible commit orders are deterministic:
 *
 *  A. Password change commits first: a refresh that already passed the guard
 *     waits on the users row, then re-checks the token row and answers 401
 *     with zero live tokens.
 *  B. Refresh commits first: the password change waits on the users row and
 *     then deletes every token, including the replacement refresh minted.
 *
 * Each test runs the real Livewire action and the real refresh endpoint in
 * child processes, pausing one side inside its transaction through a query
 * listener. `pg_locks` proves the other side is blocked on the `users` row, so
 * no sleep decides the interleaving.
 *
 * The class opts out of `RefreshDatabase`'s wrapping transaction: a second
 * database session can only see committed rows, and the race must run against
 * real committed rows. Clean-up is explicit, mirroring the other concurrency
 * tests.
 */
class ChangePasswordRevocationConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /**
     * Every permission `User::getApiTokenAbilities()` may walk. Only rows this
     * test creates are removed in `cleanUp()`.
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

    public function test_password_change_commits_first_and_refresh_gets_401_with_zero_live_tokens(): void
    {
        $fixture = $this->createFixture();
        $dir = storage_path('framework/testing/password-refresh-race-a-'.Str::random(12));
        mkdir($dir, 0777, true);

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $go = $dir.'/go';

            $passwordProcess = $this->startPasswordChangeProcess(
                $fixture['user']->id,
                $dir.'/password-ready',
                $go,
                pause: true,
            );
            $processes[] = $passwordProcess;

            $this->awaitFile($dir.'/password-ready', 'password-change barrier');
            touch($go);

            // The password change is parked after its transaction's token
            // DELETE (uncommitted): it holds the users row lock and the token
            // row lock. Start the refresh while that transaction is open.
            $this->awaitFile($dir.'/password-ready.paused', 'password-change transaction pause');

            $refreshProcess = $this->startRefreshProcess(
                $fixture['plain'],
                $dir.'/refresh-ready',
                $go,
                $dir.'/refresh-ready',
                pauseBeforeCommit: false,
            );
            $processes[] = $refreshProcess;

            $this->awaitFile($dir.'/refresh-ready', 'refresh barrier');
            $this->awaitChildWaitingOn(
                (int) file_get_contents($dir.'/refresh-ready.pid'),
                'users',
                $dir,
            );

            // Release the password change: it commits first, then the refresh
            // acquires the users lock and re-checks the token row.
            touch($dir.'/password-ready.proceed');

            $passwordResult = $passwordProcess->wait();
            $this->assertSame(0, $passwordResult->exitCode(), 'Password-change child failed: '.$passwordResult->errorOutput());
            $this->assertSame('ok', trim($passwordResult->output()));

            $refreshResult = $refreshProcess->wait();
            $this->assertSame(0, $refreshResult->exitCode(), 'Refresh child failed: '.$refreshResult->errorOutput());

            [$status, $body] = $this->splitStatusAndBody($refreshResult->output());
            $this->assertSame(401, $status, $body);

            $this->assertSame(0, $this->liveTokenCount($fixture['user']));
            $this->assertSame(0, $this->totalTokenCount($fixture['user']));
            $this->assertTrue(Hash::check('new-password-123', $fixture['user']->fresh()->password));
        } finally {
            foreach ($processes as $process) {
                $process->stop(1);
            }

            $this->cleanUp($fixture);
            $this->removeDir($dir);
        }
    }

    public function test_refresh_commits_first_and_password_change_deletes_the_replacement_token(): void
    {
        $fixture = $this->createFixture();
        $dir = storage_path('framework/testing/password-refresh-race-b-'.Str::random(12));
        mkdir($dir, 0777, true);

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $go = $dir.'/go';

            $refreshProcess = $this->startRefreshProcess(
                $fixture['plain'],
                $dir.'/refresh-ready',
                $go,
                $dir.'/refresh-ready',
                pauseBeforeCommit: true,
            );
            $processes[] = $refreshProcess;

            $this->awaitFile($dir.'/refresh-ready', 'refresh barrier');
            touch($go);

            // The refresh is parked inside its transaction after minting the
            // replacement and soft-revoking the old row (uncommitted); it
            // holds the users row lock. Start the password change now.
            $this->awaitFile($dir.'/refresh-ready.paused', 'refresh transaction pause');

            $passwordProcess = $this->startPasswordChangeProcess(
                $fixture['user']->id,
                $dir.'/password-ready',
                $go,
                pause: false,
            );
            $processes[] = $passwordProcess;

            $this->awaitFile($dir.'/password-ready', 'password-change barrier');
            $this->awaitChildWaitingOn(
                (int) file_get_contents($dir.'/password-ready.pid'),
                'users',
                $dir,
            );

            // Let the refresh commit first. The password change then completes
            // and deletes all tokens, including the fresh replacement row.
            touch($dir.'/refresh-ready.proceed');

            $refreshResult = $refreshProcess->wait();
            $this->assertSame(0, $refreshResult->exitCode(), 'Refresh child failed: '.$refreshResult->errorOutput());

            [$status, $body] = $this->splitStatusAndBody($refreshResult->output());
            $this->assertSame(200, $status, $body);

            $replacementToken = json_decode($body, true)['token'] ?? null;
            $this->assertIsString($replacementToken, 'Refresh child returned no token: '.$body);
            $replacementId = (int) explode('|', $replacementToken, 2)[0];

            $passwordResult = $passwordProcess->wait();
            $this->assertSame(0, $passwordResult->exitCode(), 'Password-change child failed: '.$passwordResult->errorOutput());
            $this->assertSame('ok', trim($passwordResult->output()));

            $this->assertDatabaseMissing('personal_access_tokens', ['id' => $replacementId]);
            $this->assertSame(0, $this->liveTokenCount($fixture['user']));
            $this->assertSame(0, $this->totalTokenCount($fixture['user']));
            $this->assertTrue(Hash::check('new-password-123', $fixture['user']->fresh()->password));
        } finally {
            foreach ($processes as $process) {
                $process->stop(1);
            }

            $this->cleanUp($fixture);
            $this->removeDir($dir);
        }
    }

    private function startPasswordChangeProcess(int $userId, string $ready, string $go, bool $pause): InvokedProcess
    {
        $mode = $pause ? 'pause-delete' : 'plain';

        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$pid = (int) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;
file_put_contents($argv[2].'.pid', (string) $pid);

if ($argv[5] === 'pause-delete') {
    $armed = true;
    Illuminate\Support\Facades\DB::listen(function ($query) use ($argv, &$armed) {
        if (! $armed) {
            return;
        }

        if (str_starts_with(strtolower(ltrim($query->sql)), 'delete')
            && str_contains($query->sql, 'personal_access_tokens')) {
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
}

touch($argv[2]);

$deadline = microtime(true) + 30;
while (! is_file($argv[3]) && microtime(true) < $deadline) {
    usleep(20_000);
}

if (! is_file($argv[3])) {
    fwrite(STDERR, 'go marker timeout');

    exit(3);
}

$user = App\Models\User::findOrFail((int) $argv[4]);
Livewire\Livewire::actingAs($user);
Livewire\Livewire::test('auth.changepassword')
    ->set('currentPassword', 'password')
    ->set('newPassword', 'new-password-123')
    ->set('newPasswordConfirmation', 'new-password-123')
    ->call('changePassword');

echo 'ok';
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
            ->start([PHP_BINARY, '-r', $code, base_path(), $ready, $go, (string) $userId, $mode]);
    }

    private function startRefreshProcess(
        string $token,
        string $ready,
        string $go,
        string $controlPrefix,
        bool $pauseBeforeCommit,
    ): InvokedProcess {
        $mode = $pauseBeforeCommit ? 'pause-commit' : 'plain';

        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Keep the guard from writing last_used_at: in the password-change-first
// interleaving the token row is locked by the open password-change DELETE, and
// this test needs the refresh to reach the users row lock.
config(['sanctum.last_used_at' => false]);

$pid = (int) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;
file_put_contents($argv[2].'.pid', (string) $pid);

if ($argv[5] === 'pause-commit') {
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
}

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
        ])
            ->path(base_path())
            ->timeout(60)
            ->start([PHP_BINARY, '-r', $code, base_path(), $ready, $go, $token, $mode]);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function splitStatusAndBody(string $output): array
    {
        $parts = explode("\n", trim($output), 2);

        return [(int) ($parts[0] ?? 0), $parts[1] ?? ''];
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
     * Poll `pg_locks` until the child pid is parked on a lock while holding
     * the tuple lock on `$relation` (the parent/other transaction's row lock
     * is the blocker). Deterministic proof the second side reached the users
     * row lock instead of racing ahead.
     */
    private function awaitChildWaitingOn(int $pid, string $relation, string $dir): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) <= $deadline) {
            $holdsTupleLock = (int) DB::selectOne(
                'select count(*) as c
                   from pg_locks l
                   join pg_class c on c.oid = l.relation
                  where l.pid = ? and l.granted = true
                    and l.locktype = ? and c.relname = ?',
                [$pid, 'tuple', $relation],
            )->c;

            $waiting = (int) DB::selectOne(
                'select count(*) as c from pg_locks where pid = ? and granted = false',
                [$pid],
            )->c;

            if ($holdsTupleLock > 0 && $waiting > 0) {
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
            "Child {$pid} never blocked on {$relation}. locks=".json_encode($locks)
            .' files='.json_encode(array_map('basename', glob($dir.'/*') ?: [])),
        );
    }

    private function liveTokenCount(User $user): int
    {
        return DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->id)
            ->whereNull('revoked_at')
            ->count();
    }

    private function totalTokenCount(User $user): int
    {
        return DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->id)
            ->count();
    }

    /**
     * @return array{user: User, person: Person, unit: Unit, plain: string, tokenId: int, permissionIds: list<int>, emptyLookupTables: list<string>}
     */
    private function createFixture(): array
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
