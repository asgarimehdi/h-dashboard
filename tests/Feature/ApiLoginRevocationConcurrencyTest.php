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
use Tests\TestCase;

/**
 * #2238 — login verified the password and snapshotted abilities BEFORE taking
 * the user-row lock. A revocation (password reset, deactivation, ability
 * downgrade) that committed while the login waited for that lock was
 * therefore invisible, and the login minted a fresh 24h token anyway.
 *
 * Each test holds the user row in a parent transaction, lets a real login
 * child read the old row and block on `SELECT … FOR UPDATE`, then mutates and
 * commits before releasing it. `pg_locks` (the child's backend pid, not a
 * sleep) proves the child is already past `Hash::check` and waiting on the
 * right relation, so the interleave is deterministic.
 *
 * The class opts out of `RefreshDatabase`'s wrapping transaction: a second
 * database session can only see committed rows, and the race must run against
 * real committed rows. Clean-up is explicit, mirroring
 * `ApiLoginConcurrencyTest`.
 */
class ApiLoginRevocationConcurrencyTest extends TestCase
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

    /**
     * A password reset committed while the login waits for the lock must make
     * the locked re-check fail: generic 401 and no token row.
     */
    public function test_password_reset_committed_before_the_lock_prevents_a_new_token(): void
    {
        $fixture = $this->createFixture();
        $user = $fixture['user'];

        try {
            [$status, $body] = $this->raceLogin($user, function () use ($user): void {
                DB::table('users')->where('id', $user->id)->update([
                    'password' => bcrypt('new-password'),
                    'updated_at' => now(),
                ]);
            });

            $this->assertSame(401, $status, $body);
            $this->assertSame(['message' => 'Credentials not match'], json_decode($body, true));
            $this->assertSame(0, $this->liveTokenCount($user), 'A reset password must not mint a token.');
        } finally {
            $this->cleanUp($fixture);
        }
    }

    /**
     * A deactivation (soft delete + token delete) committed before the lock
     * must reject the login, including after a later restore().
     */
    public function test_deactivation_committed_before_the_lock_prevents_a_new_token_even_after_restore(): void
    {
        $fixture = $this->createFixture();
        $user = $fixture['user'];

        try {
            [$status, $body] = $this->raceLogin($user, function () use ($user): void {
                DB::table('users')->where('id', $user->id)->update([
                    'deleted_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)
                    ->where('tokenable_id', $user->id)
                    ->delete();
            });

            $this->assertSame(401, $status, $body);
            $this->assertSame(['message' => 'Credentials not match'], json_decode($body, true));

            User::withTrashed()->findOrFail($user->id)->restore();

            $this->assertSame(
                0,
                $this->liveTokenCount($user),
                'restore() must not re-arm a token minted for a disabled account.',
            );
        } finally {
            $this->cleanUp($fixture);
        }
    }

    /**
     * An ability downgrade committed before the lock must be reflected in BOTH
     * the minted token and the login response — never the pre-lock snapshot.
     */
    public function test_downgrade_committed_before_the_lock_mints_the_new_abilities(): void
    {
        $fixture = $this->createFixture(withHardwarePermission: true);
        $user = $fixture['user'];

        try {
            [$status, $body] = $this->raceLogin($user, function () use ($user): void {
                DB::table('model_has_permissions')
                    ->where('model_type', User::class)
                    ->where('model_id', $user->id)
                    ->delete();
            });

            $this->assertSame(200, $status, $body);
            $json = json_decode($body, true);

            // `notifications:*` is always minted; hardware came from the
            // permission removed before the lock and must be gone.
            $this->assertSame(['notifications:read', 'notifications:write'], $json['abilities']);

            $row = DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)
                ->where('tokenable_id', $user->id)
                ->whereNull('revoked_at')
                ->latest('id')
                ->first();

            $this->assertNotNull($row);
            $this->assertSame(
                ['notifications:read', 'notifications:write'],
                json_decode($row->abilities, true),
                'The minted token must carry the post-lock ability set.',
            );
        } finally {
            $this->cleanUp($fixture);
        }
    }

    /**
     * Hold the user row in a parent transaction, run a real login child on the
     * old committed row, prove the child is blocked on that row, mutate,
     * commit, and return the child's response.
     *
     * @return array{0: int, 1: string}
     */
    private function raceLogin(User $user, callable $mutate): array
    {
        $dir = storage_path('framework/testing/login-recheck-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $ready = $dir.'/ready';
        $pidFile = $ready.'.pid';
        $go = $dir.'/go';

        /** @var InvokedProcess|null $process */
        $process = null;

        DB::beginTransaction();

        try {
            // Hold exactly the lock the login transaction will ask for, before
            // the child can reach it.
            DB::table('users')->where('id', $user->id)->lockForUpdate()->value('id');

            $process = $this->startLoginProcess($user, $ready, $go);

            $this->awaitFile($ready, 'login child barrier');
            touch($go);

            // The child has now read the OLD row, verified the OLD password and
            // is parked on `SELECT … FOR UPDATE`. Only now commit the change.
            $this->awaitChildWaitingOn((int) file_get_contents($pidFile), 'users', $dir);

            $mutate();

            DB::commit();
        } catch (\Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $process?->stop(1);
            $this->removeDir($dir);

            throw $exception;
        }

        $result = $process->wait();
        $this->removeDir($dir);

        $this->assertSame(
            0,
            $result->exitCode(),
            'Login child failed: '.$result->errorOutput(),
        );

        $parts = explode("\n", trim($result->output()), 2);

        return [(int) ($parts[0] ?? 0), $parts[1] ?? ''];
    }

    private function startLoginProcess(User $user, string $ready, string $go): InvokedProcess
    {
        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Publish the exact backend pid the parent will watch in pg_locks. This is
// the connection the request below reuses, so the lock wait is observable.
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
            'SANCTUM_MAX_TOKENS_PER_USER' => '10',
        ])
            ->path(base_path())
            ->timeout(60)
            ->start([PHP_BINARY, '-r', $code, base_path(), $ready, $go, $user->n_code, 'password']);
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
     * Poll `pg_locks` until the child pid holds a tuple lock on `$relation`
     * and is waiting on another lock (the parent's uncommitted xid). This is
     * the deterministic proof that the child finished the unlocked read/verify
     * and is parked on the row the parent holds.
     *
     * Postgres reports the wait as a `transactionid` ShareLock, not a
     * non-granted tuple lock, so both halves are checked.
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
            "Login child {$pid} never blocked on {$relation}. "
            .'locks='.json_encode($locks)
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

    /**
     * @return array{user: User, person: Person, unit: Unit, permissionIds: list<int>, emptyLookupTables: list<string>}
     */
    private function createFixture(bool $withHardwarePermission = false): array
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

        if ($withHardwarePermission) {
            $user->givePermissionTo('manage_hardware');
        }

        return [
            'user' => $user,
            'person' => $person,
            'unit' => $unit,
            'permissionIds' => $permissionIds,
            'emptyLookupTables' => $emptyLookupTables,
        ];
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
