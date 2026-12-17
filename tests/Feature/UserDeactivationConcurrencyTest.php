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
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * #2252 — deactivation (`users.index::delete()`) locked only the OTHER admins
 * before writing the target, while `updateUser()` locked the target before the
 * admins. Two concurrent admin writes could therefore each hold the row the
 * other wanted and Postgres aborted one with SQLSTATE 40P01. Both paths now
 * take `RoleGuard::lockAdminSurvivorSet()` (target ∪ every live admin, one
 * `users.id` order) before the guard and before any write.
 *
 * The refresh ↔ deactivation tests run the real Livewire action and the real
 * refresh endpoint in child processes, pausing one side inside its transaction
 * through a query listener. `pg_locks` proves the other side is blocked on the
 * `users` row, so no sleep decides the interleaving. Both commit orders must
 * end with zero live tokens, and `restore()` must not re-arm one.
 *
 * The class opts out of `RefreshDatabase`'s wrapping transaction: a second
 * database session (child process) can only see committed rows, and the race
 * must run against real committed rows. Clean-up is explicit, mirroring
 * `ChangePasswordRevocationConcurrencyTest` / `ApiTokenRefreshConcurrencyTest`.
 */
class UserDeactivationConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /**
     * Every permission `User::getApiTokenAbilities()` may walk. Spatie throws
     * `PermissionDoesNotExist` for a missing name, so an unseeded committed
     * database would turn refresh into a 500. Only rows this test creates are
     * removed in `cleanUp()`.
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
        'manage_users',
        'manage_roles',
    ];

    public function test_refresh_that_loses_to_deactivation_gets_401_and_restore_revives_nothing(): void
    {
        $fixture = $this->createFixture();
        $dir = storage_path('framework/testing/deactivation-refresh-race-a-'.Str::random(12));
        mkdir($dir, 0777, true);

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $go = $dir.'/go';

            $deactivation = $this->startDeactivationProcess(
                $fixture['actor']->id,
                $fixture['target']->id,
                $fixture['unit']->id,
                $dir.'/deactivation-ready',
                $go,
                pause: true,
            );
            $processes[] = $deactivation;

            $this->awaitFile($dir.'/deactivation-ready', 'deactivation barrier');
            touch($go);

            // The deactivation is parked after its token DELETE (uncommitted):
            // it holds the target's `users` row and its token rows.
            $this->awaitFile($dir.'/deactivation-ready.paused', 'deactivation transaction pause');

            $refresh = $this->startRefreshProcess(
                $fixture['plain'],
                $dir.'/refresh-ready',
                $go,
                $dir.'/refresh-ready',
                pauseBeforeCommit: false,
            );
            $processes[] = $refresh;

            $this->awaitFile($dir.'/refresh-ready', 'refresh barrier');
            $this->awaitChildWaitingOn(
                (int) file_get_contents($dir.'/refresh-ready.pid'),
                'users',
                $dir,
            );

            // Deactivation commits first; the refresh then acquires the users
            // lock, sees a trashed holder and must answer 401 without minting.
            touch($dir.'/deactivation-ready.proceed');

            $deactivationResult = $deactivation->wait();
            $this->assertSame(0, $deactivationResult->exitCode(), 'Deactivation child failed: '.$deactivationResult->errorOutput());
            $this->assertSame('ok', trim($deactivationResult->output()));

            $refreshResult = $refresh->wait();
            $this->assertSame(0, $refreshResult->exitCode(), 'Refresh child failed: '.$refreshResult->errorOutput());

            [$status, $body] = $this->splitStatusAndBody($refreshResult->output());
            $this->assertSame(401, $status, $body);

            $this->assertSame(0, $this->liveTokenCount($fixture['target']));
            $this->assertSame(0, $this->totalTokenCount($fixture['target']));
            $this->assertTrue(User::withTrashed()->findOrFail($fixture['target']->id)->trashed());

            // A later restore must not bring an API session back.
            session(['current_unit_id' => $fixture['unit']->id]);
            Livewire::actingAs($fixture['actor'])->test('users.index')
                ->call('restore', $fixture['target']->id);

            $this->assertFalse(User::withTrashed()->findOrFail($fixture['target']->id)->trashed());
            $this->assertSame(0, $this->liveTokenCount($fixture['target']));
            $this->assertSame(0, $this->totalTokenCount($fixture['target']));
        } finally {
            foreach ($processes as $process) {
                $process->stop(1);
            }

            $this->cleanUp($fixture);
            $this->removeDir($dir);
        }
    }

    public function test_deactivation_that_loses_to_refresh_deletes_the_replacement_token(): void
    {
        $fixture = $this->createFixture();
        $dir = storage_path('framework/testing/deactivation-refresh-race-b-'.Str::random(12));
        mkdir($dir, 0777, true);

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $go = $dir.'/go';

            $refresh = $this->startRefreshProcess(
                $fixture['plain'],
                $dir.'/refresh-ready',
                $go,
                $dir.'/refresh-ready',
                pauseBeforeCommit: true,
            );
            $processes[] = $refresh;

            $this->awaitFile($dir.'/refresh-ready', 'refresh barrier');
            touch($go);

            // The refresh is parked after minting the replacement and
            // soft-revoking the old row (uncommitted); it holds the users row.
            $this->awaitFile($dir.'/refresh-ready.paused', 'refresh transaction pause');

            $deactivation = $this->startDeactivationProcess(
                $fixture['actor']->id,
                $fixture['target']->id,
                $fixture['unit']->id,
                $dir.'/deactivation-ready',
                $go,
                pause: false,
            );
            $processes[] = $deactivation;

            $this->awaitFile($dir.'/deactivation-ready', 'deactivation barrier');
            $this->awaitChildWaitingOn(
                (int) file_get_contents($dir.'/deactivation-ready.pid'),
                'users',
                $dir,
            );

            // Let the refresh commit first. Deactivation then proceeds and its
            // token DELETE must remove the fresh replacement as well.
            touch($dir.'/refresh-ready.proceed');

            $refreshResult = $refresh->wait();
            $this->assertSame(0, $refreshResult->exitCode(), 'Refresh child failed: '.$refreshResult->errorOutput());

            [$status, $body] = $this->splitStatusAndBody($refreshResult->output());
            $this->assertSame(200, $status, $body);

            $replacementToken = json_decode($body, true)['token'] ?? null;
            $this->assertIsString($replacementToken, 'Refresh child returned no token: '.$body);
            $replacementId = (int) explode('|', $replacementToken, 2)[0];

            $deactivationResult = $deactivation->wait();
            $this->assertSame(0, $deactivationResult->exitCode(), 'Deactivation child failed: '.$deactivationResult->errorOutput());
            $this->assertSame('ok', trim($deactivationResult->output()));

            $this->assertDatabaseMissing('personal_access_tokens', ['id' => $replacementId]);
            $this->assertSame(0, $this->liveTokenCount($fixture['target']));
            $this->assertSame(0, $this->totalTokenCount($fixture['target']));

            session(['current_unit_id' => $fixture['unit']->id]);
            Livewire::actingAs($fixture['actor'])->test('users.index')
                ->call('restore', $fixture['target']->id);

            $this->assertFalse(User::withTrashed()->findOrFail($fixture['target']->id)->trashed());
            $this->assertSame(0, $this->totalTokenCount($fixture['target']));
        } finally {
            foreach ($processes as $process) {
                $process->stop(1);
            }

            $this->cleanUp($fixture);
            $this->removeDir($dir);
        }
    }

    /**
     * Before #2252 each deactivation locked only the OTHER admin and then wrote
     * its own target, so two admins deactivating each other formed a lock
     * cycle. The shared `users.id`-ordered set serialises them: one wins, the
     * other is refused by the last-admin guard (403), and neither is a 500.
     */
    public function test_two_admins_deactivating_each_other_do_not_deadlock(): void
    {
        $world = $this->createWorld();
        $adminA = $this->makeManager($world['unit'], '2252100001', $world['adminRoleId']);
        $adminB = $this->makeManager($world['unit'], '2252100002', $world['adminRoleId']);

        $dir = storage_path('framework/testing/mutual-deactivation-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $go = $dir.'/go';

            $processes[] = $this->startDeactivationProcess(
                $adminA->id,
                $adminB->id,
                $world['unit']->id,
                $dir.'/ready-a',
                $go,
                pause: false,
            );
            $processes[] = $this->startDeactivationProcess(
                $adminB->id,
                $adminA->id,
                $world['unit']->id,
                $dir.'/ready-b',
                $go,
                pause: false,
            );

            $this->awaitBarrier($dir, 2);
            touch($go);

            $outcomes = [];

            foreach ($processes as $index => $process) {
                $result = $process->wait();
                $this->assertSame(
                    0,
                    $result->exitCode(),
                    "Deactivation child {$index} crashed (deadlock/500): ".$result->errorOutput(),
                );
                $outcomes[] = trim($result->output());
            }

            sort($outcomes);

            $this->assertTrue(
                in_array($outcomes, [['forbidden', 'ok'], ['ok', 'ok']], true),
                'Mutual deactivation must never 500/40P01: '.json_encode($outcomes),
            );

            $activeAdmins = User::query()
                ->whereIn('id', [$adminA->id, $adminB->id])
                ->whereHas('roles', fn ($query) => $query->where('roles.name', 'admin'))
                ->count();

            $this->assertGreaterThanOrEqual(1, $activeAdmins, 'The last-admin guard must leave a survivor.');
            $this->assertLessThanOrEqual(1, $activeAdmins, 'Two simultaneous deactivations must not leave both admins active.');
        } finally {
            foreach ($processes as $process) {
                $process->stop(1);
            }

            $this->cleanUpWorld($world, [$adminA, $adminB]);
            $this->removeDir($dir);
        }
    }

    /**
     * `updateUser()` used to lock the target and only then the other admins,
     * while `delete()` took the admins first — the same cycle in the opposite
     * order. Editing and deactivating the same admin concurrently must
     * serialise on the shared set, not abort with 40P01.
     */
    public function test_editing_and_deactivating_the_same_admin_do_not_deadlock(): void
    {
        $world = $this->createWorld();
        $editor = $this->makeManager($world['unit'], '2252200001', $world['adminRoleId']);
        $deleter = $this->makeManager($world['unit'], '2252200002', $world['adminRoleId']);
        $target = $this->makeManager($world['unit'], '2252200003', $world['adminRoleId']);

        $dir = storage_path('framework/testing/edit-deactivation-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        /** @var list<InvokedProcess> $processes */
        $processes = [];

        try {
            $go = $dir.'/go';

            $processes[] = $this->startEditProcess(
                $editor->id,
                $target->id,
                $target->n_code,
                $world['unit']->id,
                $world['adminRoleId'],
                $dir.'/ready-edit',
                $go,
            );
            $processes[] = $this->startDeactivationProcess(
                $deleter->id,
                $target->id,
                $world['unit']->id,
                $dir.'/ready-delete',
                $go,
                pause: false,
            );

            $this->awaitBarrier($dir, 2);
            touch($go);

            foreach ($processes as $index => $process) {
                $result = $process->wait();
                $this->assertSame(
                    0,
                    $result->exitCode(),
                    "Admin-write child {$index} crashed (deadlock/500): ".$result->errorOutput(),
                );
                $this->assertContains(trim($result->output()), ['ok', 'forbidden']);
            }

            $this->assertTrue(User::withTrashed()->findOrFail($target->id)->trashed());
        } finally {
            foreach ($processes as $process) {
                $process->stop(1);
            }

            $this->cleanUpWorld($world, [$editor, $deleter, $target]);
            $this->removeDir($dir);
        }
    }

    /**
     * @return array{unit: Unit, actor: User, target: User, plain: string, tokenId: int, adminRoleId: int, adminRoleCreated: bool, permissionIds: list<int>, emptyLookupTables: list<string>}
     */
    private function createFixture(): array
    {
        $world = $this->createWorld();

        $actor = $this->makeManager($world['unit'], '2252000001', $world['adminRoleId']);
        $target = $this->makeUser($world['unit'], '2252000002');

        // One refreshable token (23h old, so it sits in the last hour of its
        // 24h life) plus the session epoch the component bumps.
        $new = $target->createToken('flutter-app', ['notifications:read'], now()->addMinutes(60));

        DB::table('personal_access_tokens')->where('id', $new->accessToken->id)->update([
            'created_at' => now()->subMinutes(1380),
            'expires_at' => now()->addMinutes(60),
        ]);

        return [
            'unit' => $world['unit'],
            'actor' => $actor,
            'target' => $target,
            'plain' => $new->plainTextToken,
            'tokenId' => (int) $new->accessToken->id,
            'adminRoleId' => $world['adminRoleId'],
            'adminRoleCreated' => $world['adminRoleCreated'],
            'permissionIds' => $world['permissionIds'],
            'emptyLookupTables' => $world['emptyLookupTables'],
        ];
    }

    /**
     * @return array{unit: Unit, adminRoleId: int, adminRoleCreated: bool, permissionIds: list<int>, emptyLookupTables: list<string>}
     */
    private function createWorld(): array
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

        $adminRole = Role::firstOrCreate(
            ['name' => 'admin', 'guard_name' => 'web'],
            ['label' => 'مدیر سیستم']
        );

        // This class commits (it opts out of the wrapping transaction), so this
        // row outlives the test and is inherited by tests in other parallel
        // workers. `roles.label` is nullable, and a NULL here crashes the
        // roles edit modal's typed `$label`; keep the shared row labeled.
        if ($adminRole->label === null) {
            $adminRole->update(['label' => 'مدیر سیستم']);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return [
            'unit' => Unit::factory()->create(),
            'adminRoleId' => (int) $adminRole->id,
            'adminRoleCreated' => $adminRole->wasRecentlyCreated,
            'permissionIds' => $permissionIds,
            'emptyLookupTables' => $emptyLookupTables,
        ];
    }

    private function makeUser(Unit $unit, string $nCode): User
    {
        Person::factory()->create(['n_code' => $nCode, 'u_id' => $unit->id]);

        $user = User::factory()->create(['n_code' => $nCode]);
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        return $user;
    }

    private function makeManager(Unit $unit, string $nCode, int $adminRoleId): User
    {
        $user = $this->makeUser($unit, $nCode);
        $user->roles()->attach($adminRoleId);
        $user->givePermissionTo(['manage_users', 'manage_roles']);

        return $user;
    }

    private function startDeactivationProcess(
        int $actorId,
        int $targetId,
        int $unitId,
        string $ready,
        string $go,
        bool $pause,
    ): InvokedProcess {
        $mode = $pause ? 'pause-token-delete' : 'plain';

        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$pid = (int) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;
file_put_contents($argv[2].'.pid', (string) $pid);

if ($argv[7] === 'pause-token-delete') {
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

session(['current_unit_id' => (int) $argv[6]]);

$actor = App\Models\User::findOrFail((int) $argv[4]);
Livewire\Livewire::actingAs($actor);

try {
    Livewire\Livewire::test('users.index')->call('delete', (int) $argv[5]);
    echo 'ok';
} catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
    echo $e->getStatusCode() === 403 ? 'forbidden' : 'http-'.$e->getStatusCode();
}
PHP;

        return $this->runChild($code, $ready, $go, [(string) $actorId, (string) $targetId, (string) $unitId, $mode]);
    }

    private function startEditProcess(
        int $actorId,
        int $targetId,
        string $targetNCode,
        int $unitId,
        int $adminRoleId,
        string $ready,
        string $go,
    ): InvokedProcess {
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

session(['current_unit_id' => (int) $argv[6]]);

$actor = App\Models\User::findOrFail((int) $argv[4]);
Livewire\Livewire::actingAs($actor);

try {
    Livewire\Livewire::test('users.index')
        ->set('editing_user_id', (int) $argv[5])
        ->set('n_code', $argv[7])
        ->set('role_ids', [(int) $argv[8]])
        ->set('user_permissions', [])
        ->set('unit_ids', [(int) $argv[6]])
        ->call('updateUser');
    echo 'ok';
} catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
    echo $e->getStatusCode() === 403 ? 'forbidden' : 'http-'.$e->getStatusCode();
}
PHP;

        return $this->runChild($code, $ready, $go, [
            (string) $actorId,
            (string) $targetId,
            (string) $unitId,
            $targetNCode,
            (string) $adminRoleId,
        ]);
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

// Keep the guard from writing last_used_at: in the deactivation-first
// interleaving the token row is locked by the open deactivation DELETE, and
// this test needs the refresh to reach the users row lock instead.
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

        return $this->runChild($code, $ready, $go, [$token, $mode]);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function runChild(string $code, string $ready, string $go, array $arguments): InvokedProcess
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
        ])
            ->path(base_path())
            ->timeout(60)
            ->start([PHP_BINARY, '-r', $code, base_path(), $ready, $go, ...$arguments]);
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

    private function awaitBarrier(string $dir, int $expected): void
    {
        $deadline = microtime(true) + 40;

        while (true) {
            $ready = count(array_filter(
                glob($dir.'/ready-*') ?: [],
                static fn (string $file): bool => ! preg_match('/\.(pid|paused|proceed)$/', $file),
            ));

            if ($ready >= $expected) {
                return;
            }

            if (microtime(true) > $deadline) {
                $this->fail("Only {$ready}/{$expected} children reached the barrier.");
            }

            usleep(20_000);
        }
    }

    /**
     * Poll `pg_locks` until the child pid is parked on a lock while holding
     * the tuple lock on `$relation` (the other transaction's row lock is the
     * blocker). Deterministic proof the second side reached the users row lock
     * instead of racing ahead.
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
     * @param  array{unit: Unit, actor: User, target: User, plain: string, tokenId: int, adminRoleId: int, adminRoleCreated: bool, permissionIds: list<int>, emptyLookupTables: list<string>}  $fixture
     */
    private function cleanUp(array $fixture): void
    {
        $this->cleanUpWorld([
            'unit' => $fixture['unit'],
            'adminRoleId' => $fixture['adminRoleId'],
            'adminRoleCreated' => $fixture['adminRoleCreated'],
            'permissionIds' => $fixture['permissionIds'],
            'emptyLookupTables' => $fixture['emptyLookupTables'],
        ], [$fixture['actor'], $fixture['target']]);
    }

    /**
     * @param  array{unit: Unit, adminRoleId: int, adminRoleCreated: bool, permissionIds: list<int>, emptyLookupTables: list<string>}  $world
     * @param  list<User>  $users
     */
    private function cleanUpWorld(array $world, array $users): void
    {
        foreach ($users as $user) {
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
        }

        Person::query()->where('u_id', $world['unit']->id)->delete();
        $world['unit']->delete();

        foreach ($world['permissionIds'] as $permissionId) {
            DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('model_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }

        if ($world['adminRoleCreated']) {
            DB::table('role_has_permissions')->where('role_id', $world['adminRoleId'])->delete();
            DB::table('model_has_roles')->where('role_id', $world['adminRoleId'])->delete();
            DB::table('roles')->where('id', $world['adminRoleId'])->delete();
        }

        foreach ($world['emptyLookupTables'] as $table) {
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
