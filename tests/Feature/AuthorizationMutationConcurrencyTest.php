<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Issue #2327 — the role/permission revocation paths used to capture their
 * holder ids BEFORE the transaction, while the assignment path
 * (`users.index::updateUser`) synced role/permission pivots under only the
 * users-row lock. A concurrent assignment that committed between holder
 * capture and the revocation left the new holder's Sanctum token alive with
 * the ability that had just been revoked.
 *
 * The parent transaction holds the shared `AuthorizationMutationLock` (key
 * 2327) plus the role/permission row: the child runs the REAL Livewire
 * revocation action in a second DB session (blocked on the advisory lock with
 * the fix, on the row lock without it) while the parent performs the REAL
 * `users.index::updateUser` assignment and mints the holder's login token.
 * After the parent commits, the revocation must include and revoke that new
 * holder's token. `pg_locks` proves the child is parked in the interleaving;
 * no sleeps decide the ordering.
 */
class AuthorizationMutationConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /**
     * Must match `App\Support\AuthorizationMutationLock::KEY`. Kept as a
     * literal so the test still runs against the pre-fix code (which ignores
     * the lock) and fails on the stale-holder assertion instead of a missing
     * class.
     */
    private const AUTH_MUTATION_LOCK_KEY = 2327;

    public function test_role_delete_revokes_a_holder_assigned_while_the_delete_is_in_flight(): void
    {
        $fixture = $this->seedFixture('hardwarerole2327', 'سخت‌افزار ۲۳۲۷', ['manage_hardware']);

        $dir = storage_path('framework/testing/auth-mutation-race-'.Str::random(12));
        mkdir($dir, 0777, true);
        $ready = $dir.'/ready';
        $pidFile = $ready.'.pid';
        $go = $dir.'/go';

        /** @var InvokedProcess|null $process */
        $process = null;

        try {
            DB::beginTransaction();

            try {
                // Block the fixed child at the shared authorization lock and
                // the pre-fix child at the role row it tries to delete.
                DB::statement('SELECT pg_advisory_xact_lock(?)', [self::AUTH_MUTATION_LOCK_KEY]);
                DB::table('roles')->where('id', $fixture['role']->id)->lockForUpdate()->value('id');

                $process = $this->startRoleDeleteProcess(
                    $fixture['admin']->id,
                    $fixture['role']->id,
                    $ready,
                    $go,
                );

                $this->awaitFile($ready, 'role-delete child barrier');
                touch($go);
                $this->awaitChildBlocked((int) file_get_contents($pidFile), $process);

                // Admin B assigns the role to a new holder while the delete is
                // already in flight, and the holder logs in (token snapshots
                // the role's abilities).
                $this->assignRoleViaUpdateUser($fixture['admin'], $fixture['target'], $fixture['role']);

                $freshTarget = User::findOrFail($fixture['target']->id);
                $freshTarget->createToken(
                    'flutter-app',
                    $freshTarget->getApiTokenAbilities(),
                    now()->addMinutes(1440),
                );

                DB::commit();
            } catch (\Throwable $exception) {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }

                $process?->stop(1);

                throw $exception;
            }

            $result = $process->wait();
            $this->assertSame(
                0,
                $result->exitCode(),
                'Role-delete child failed: '.$result->errorOutput(),
            );

            $this->assertNull(Role::find($fixture['role']->id), 'The role must be deleted.');
            $this->assertSame(
                0,
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)
                    ->where('tokenable_id', $fixture['target']->id)
                    ->count(),
                'A holder assigned before the revocation lock was released must have its token revoked.',
            );
        } finally {
            if ($process !== null && $process->running()) {
                $process->stop(1);
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $this->removeDir($dir);
            $this->cleanUp($fixture);
        }
    }

    public function test_role_permission_removal_revokes_a_holder_assigned_while_the_update_is_in_flight(): void
    {
        $fixture = $this->seedFixture(
            'permissionremovalrole2327',
            'حذف مجوز ۲۳۲۷',
            ['manage_hardware', 'manage_roles'],
        );

        $dir = storage_path('framework/testing/auth-role-update-race-'.Str::random(12));
        mkdir($dir, 0777, true);
        $ready = $dir.'/ready';
        $pidFile = $ready.'.pid';
        $go = $dir.'/go';

        /** @var InvokedProcess|null $process */
        $process = null;

        try {
            DB::beginTransaction();

            try {
                DB::statement('SELECT pg_advisory_xact_lock(?)', [self::AUTH_MUTATION_LOCK_KEY]);
                DB::table('roles')->where('id', $fixture['role']->id)->lockForUpdate()->value('id');

                $process = $this->startRoleUpdateProcess(
                    $fixture['admin']->id,
                    $fixture['role']->id,
                    $ready,
                    $go,
                );

                $this->awaitFile($ready, 'role-update child barrier');
                touch($go);
                $this->awaitChildBlocked((int) file_get_contents($pidFile), $process);

                $this->assignRoleViaUpdateUser($fixture['admin'], $fixture['target'], $fixture['role']);

                $freshTarget = User::findOrFail($fixture['target']->id);
                $freshTarget->createToken(
                    'flutter-app',
                    $freshTarget->getApiTokenAbilities(),
                    now()->addMinutes(1440),
                );

                DB::commit();
            } catch (\Throwable $exception) {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }

                $process?->stop(1);

                throw $exception;
            }

            $result = $process->wait();
            $this->assertSame(
                0,
                $result->exitCode(),
                'Role-update child failed: '.$result->errorOutput(),
            );

            $role = Role::find($fixture['role']->id);
            $this->assertNotNull($role, 'The role must survive a permission removal.');
            $this->assertFalse(
                $role->permissions()->where('name', 'manage_hardware')->exists(),
                'The permission must be removed from the role.',
            );
            $this->assertSame(
                0,
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)
                    ->where('tokenable_id', $fixture['target']->id)
                    ->count(),
                'A holder assigned before the revocation lock was released must have its token revoked.',
            );
        } finally {
            if ($process !== null && $process->running()) {
                $process->stop(1);
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $this->removeDir($dir);
            $this->cleanUp($fixture);
        }
    }

    public function test_permission_delete_revokes_a_holder_assigned_while_the_delete_is_in_flight(): void
    {
        $fixture = $this->seedFixture(
            'permissiondeleterole2327',
            'حذف دسترسی ۲۳۲۷',
            ['organization'],
            actorIsAdmin: true,
        );
        $organization = $fixture['permissions']['organization'];

        $dir = storage_path('framework/testing/auth-permission-delete-race-'.Str::random(12));
        mkdir($dir, 0777, true);
        $ready = $dir.'/ready';
        $pidFile = $ready.'.pid';
        $go = $dir.'/go';

        /** @var InvokedProcess|null $process */
        $process = null;

        try {
            DB::beginTransaction();

            try {
                DB::statement('SELECT pg_advisory_xact_lock(?)', [self::AUTH_MUTATION_LOCK_KEY]);
                DB::table('permissions')->where('id', $organization->id)->lockForUpdate()->value('id');

                $process = $this->startPermissionDeleteProcess(
                    $fixture['admin']->id,
                    $organization->id,
                    $ready,
                    $go,
                );

                $this->awaitFile($ready, 'permission-delete child barrier');
                touch($go);
                $this->awaitChildBlocked((int) file_get_contents($pidFile), $process);

                $this->assignRoleViaUpdateUser($fixture['admin'], $fixture['target'], $fixture['role']);

                $freshTarget = User::findOrFail($fixture['target']->id);
                $freshTarget->createToken(
                    'flutter-app',
                    $freshTarget->getApiTokenAbilities(),
                    now()->addMinutes(1440),
                );

                DB::commit();
            } catch (\Throwable $exception) {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }

                $process?->stop(1);

                throw $exception;
            }

            $result = $process->wait();
            $this->assertSame(
                0,
                $result->exitCode(),
                'Permission-delete child failed: '.$result->errorOutput(),
            );

            $this->assertNull(Permission::find($organization->id), 'The permission must be deleted.');
            $this->assertSame(
                0,
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)
                    ->where('tokenable_id', $fixture['target']->id)
                    ->count(),
                'A holder assigned before the revocation lock was released must have its token revoked.',
            );
        } finally {
            if ($process !== null && $process->running()) {
                $process->stop(1);
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $this->removeDir($dir);
            $this->cleanUp($fixture);
        }
    }

    public function test_user_assignment_waits_for_the_authorization_mutation_lock(): void
    {
        $fixture = $this->seedFixture('lockedassignrole2327', 'نقش همگام ۲۳۲۷', ['manage_hardware']);

        $dir = storage_path('framework/testing/auth-assignment-lock-'.Str::random(12));
        mkdir($dir, 0777, true);
        $ready = $dir.'/ready';
        $pidFile = $ready.'.pid';
        $go = $dir.'/go';

        /** @var InvokedProcess|null $process */
        $process = null;

        try {
            DB::beginTransaction();

            try {
                // Hold the shared authorization lock; a role/permission
                // mutation in flight would hold it exactly like this.
                DB::statement('SELECT pg_advisory_xact_lock(?)', [self::AUTH_MUTATION_LOCK_KEY]);

                $process = $this->startUserAssignmentProcess(
                    $fixture['admin']->id,
                    $fixture['target']->id,
                    $fixture['role']->id,
                    $fixture['unit']->id,
                    $ready,
                    $go,
                );

                $this->awaitFile($ready, 'assignment child barrier');
                touch($go);
                $this->awaitChildWaitingOnLock((int) file_get_contents($pidFile), 'advisory', $process);

                DB::rollBack();
            } catch (\Throwable $exception) {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }

                $process?->stop(1);

                throw $exception;
            }

            $result = $process->wait();
            $this->assertSame(
                0,
                $result->exitCode(),
                'Assignment child failed: '.$result->errorOutput(),
            );

            $freshTarget = User::findOrFail($fixture['target']->id);
            $this->assertTrue(
                $freshTarget->hasRole($fixture['role']),
                'The assignment must complete once the authorization lock is released.',
            );
        } finally {
            if ($process !== null && $process->running()) {
                $process->stop(1);
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $this->removeDir($dir);
            $this->cleanUp($fixture);
        }
    }

    // =====================================================================
    // Issue #2412 — delegation ceiling must be re-checked under the lock
    // =====================================================================

    public function test_delegated_user_edit_rechecks_the_ceiling_under_the_authorization_lock(): void
    {
        $fixture = $this->seedDelegatedFixture(
            ['manage_users', 'manage_roles'],
            ['manage_hardware'],
            '2412user',
        );
        $fixture['target']->givePermissionTo('manage_hardware');

        $dir = storage_path('framework/testing/delegation-user-race-'.Str::random(12));
        mkdir($dir, 0777, true);
        $ready = $dir.'/ready';
        $pidFile = $ready.'.pid';
        $go = $dir.'/go';
        $resultFile = $dir.'/result';

        /** @var InvokedProcess|null $process */
        $process = null;

        try {
            DB::beginTransaction();

            try {
                DB::statement('SELECT pg_advisory_xact_lock(?)', [self::AUTH_MUTATION_LOCK_KEY]);

                $process = $this->startChildProcess($this->delegatedUserUpdateChildCode(), [
                    $ready,
                    $go,
                    $fixture['admin']->id,
                    $fixture['target']->id,
                    $fixture['unit']->id,
                    $fixture['bareRole']->id,
                    $resultFile,
                ]);

                $this->awaitFile($ready, 'delegated user child barrier');
                touch($go);
                $this->awaitChildWaitingOnLock((int) file_get_contents($pidFile), 'advisory', $process);

                User::query()->findOrFail($fixture['target']->id)
                    ->revokePermissionTo('manage_hardware');

                DB::commit();
            } catch (\Throwable $exception) {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }

                $process?->stop(1);

                throw $exception;
            }

            $result = $process->wait();
            $childResult = is_file($resultFile) ? (string) file_get_contents($resultFile) : '<missing>';
            $this->assertSame(
                0,
                $result->exitCode(),
                'Delegated user-edit child failed: '.$result->errorOutput().' result='.$childResult,
            );
            $this->assertSame('403', $childResult, 'The in-lock ceiling check must abort with 403.');

            $freshTarget = User::findOrFail($fixture['target']->id);
            $this->assertNotContains(
                'manage_hardware',
                $freshTarget->getAllPermissions()->pluck('name')->all(),
                'The removed permission must not be restored above the delegated ceiling.',
            );
        } finally {
            if ($process !== null && $process->running()) {
                $process->stop(1);
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $this->removeDir($dir);
            $this->cleanUp($fixture);
        }
    }

    public function test_delegated_noop_user_edit_above_ceiling_still_saves(): void
    {
        $fixture = $this->seedDelegatedFixture(
            ['manage_users', 'manage_roles'],
            ['manage_hardware'],
            '2412noop',
        );
        $fixture['target']->givePermissionTo('manage_hardware');

        try {
            Session::put('current_unit_id', $fixture['unit']->id);
            Session::put('auth.password_confirmed_at', time());

            Livewire::actingAs($fixture['admin'])->test('users.index')
                ->call('edit', $fixture['target']->id)
                ->set('role_ids', [$fixture['bareRole']->id])
                ->set('user_permissions', ['manage_hardware'])
                ->set('unit_ids', [$fixture['unit']->id])
                ->call('updateUser')
                ->assertHasNoErrors();

            $freshTarget = User::findOrFail($fixture['target']->id);
            $this->assertContains(
                'manage_hardware',
                $freshTarget->getAllPermissions()->pluck('name')->all(),
                'The pre-existing permission above the ceiling must survive an unchanged edit.',
            );
        } finally {
            $this->cleanUp($fixture);
        }
    }

    public function test_delegated_role_rename_rechecks_reserved_name_under_the_authorization_lock(): void
    {
        $fixture = $this->seedDelegatedFixture(
            ['manage_roles'],
            [],
            '2412role',
        );

        $role = Role::create(['name' => 'racerole2412', 'label' => 'نقش رقابت ۲۴۱۲']);
        $role->givePermissionTo('manage_roles');
        $fixture['role'] = $role;

        $reservedName = 'reservedrace2412';

        $dir = storage_path('framework/testing/delegation-role-race-'.Str::random(12));
        mkdir($dir, 0777, true);
        $ready = $dir.'/ready';
        $pidFile = $ready.'.pid';
        $go = $dir.'/go';
        $resultFile = $dir.'/result';

        /** @var InvokedProcess|null $process */
        $process = null;

        try {
            DB::beginTransaction();

            try {
                DB::statement('SELECT pg_advisory_xact_lock(?)', [self::AUTH_MUTATION_LOCK_KEY]);

                $process = $this->startChildProcess($this->delegatedRoleUpdateChildCode(), [
                    $ready,
                    $go,
                    $fixture['admin']->id,
                    $role->id,
                    $reservedName,
                    $resultFile,
                ]);

                $this->awaitFile($ready, 'delegated role child barrier');
                touch($go);
                $this->awaitChildWaitingOnLock((int) file_get_contents($pidFile), 'advisory', $process);

                $permission = Permission::create([
                    'name' => $reservedName,
                    'label' => 'دسترسی هم‌زمان ۲۴۱۲',
                ]);
                if ($permission->wasRecentlyCreated) {
                    $fixture['createdPermissionIds'][] = (int) $permission->id;
                }

                DB::commit();
            } catch (\Throwable $exception) {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }

                $process?->stop(1);

                throw $exception;
            }

            $result = $process->wait();
            $childResult = is_file($resultFile) ? (string) file_get_contents($resultFile) : '<missing>';
            $this->assertSame(
                0,
                $result->exitCode(),
                'Delegated role-edit child failed: '.$result->errorOutput().' result='.$childResult,
            );
            $this->assertSame('403', $childResult, 'The in-lock reserved-name check must abort with 403.');

            $this->assertDatabaseHas('roles', ['id' => $role->id, 'name' => 'racerole2412']);
        } finally {
            if ($process !== null && $process->running()) {
                $process->stop(1);
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $this->removeDir($dir);
            $this->cleanUp($fixture);
        }
    }

    public function test_delegated_permission_edit_rechecks_actor_permission_under_the_authorization_lock_with_403(): void
    {
        $fixture = $this->seedDelegatedFixture(
            ['manage_roles', 'raceperm2412'],
            [],
            '2412perm',
        );

        $permission = $fixture['permissions']['raceperm2412'];
        $permission->update(['label' => 'برچسب اولیه ۲۴۱۲']);
        $newLabel = 'برچسب تازه ۲۴۱۲';

        $dir = storage_path('framework/testing/delegation-permission-race-'.Str::random(12));
        mkdir($dir, 0777, true);
        $ready = $dir.'/ready';
        $pidFile = $ready.'.pid';
        $go = $dir.'/go';
        $resultFile = $dir.'/result';

        /** @var InvokedProcess|null $process */
        $process = null;

        try {
            DB::beginTransaction();

            try {
                DB::statement('SELECT pg_advisory_xact_lock(?)', [self::AUTH_MUTATION_LOCK_KEY]);

                $process = $this->startChildProcess($this->delegatedPermissionUpdateChildCode(), [
                    $ready,
                    $go,
                    $fixture['admin']->id,
                    $permission->id,
                    $newLabel,
                    $resultFile,
                ]);

                $this->awaitFile($ready, 'delegated permission child barrier');
                touch($go);
                $this->awaitChildWaitingOnLock((int) file_get_contents($pidFile), 'advisory', $process);

                User::query()->findOrFail($fixture['admin']->id)
                    ->revokePermissionTo('raceperm2412');

                DB::commit();
            } catch (\Throwable $exception) {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }

                $process?->stop(1);

                throw $exception;
            }

            $result = $process->wait();
            $childResult = is_file($resultFile) ? (string) file_get_contents($resultFile) : '<missing>';
            $this->assertSame(
                0,
                $result->exitCode(),
                'Delegated permission-edit child failed: '.$result->errorOutput().' result='.$childResult,
            );
            $this->assertSame('403', $childResult, 'The in-lock permission guard must surface as 403, not a toast.');

            $this->assertDatabaseHas('permissions', [
                'id' => $permission->id,
                'name' => 'raceperm2412',
                'label' => 'برچسب اولیه ۲۴۱۲',
            ]);
        } finally {
            if ($process !== null && $process->running()) {
                $process->stop(1);
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $this->removeDir($dir);
            $this->cleanUp($fixture);
        }
    }

    private function startChildProcess(string $code, array $arguments): InvokedProcess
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
            ->start(array_merge([PHP_BINARY, '-r', $code, base_path()], $arguments));
    }

    private function delegatedUserUpdateChildCode(): string
    {
        return <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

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

session(['current_unit_id' => (int) $argv[6]]);
session(['auth.password_confirmed_at' => time()]);

$actor = App\Models\User::findOrFail((int) $argv[4]);
Livewire\Livewire::actingAs($actor);

try {
    $component = Livewire\Livewire::test('users.index')
        ->call('edit', (int) $argv[5])
        ->set('role_ids', [(int) $argv[7]])
        ->set('user_permissions', ['manage_hardware'])
        ->set('unit_ids', [(int) $argv[6]])
        ->call('updateUser');

    $component->assertForbidden();
    file_put_contents($argv[8], '403');
} catch (\Throwable $e) {
    file_put_contents($argv[8], get_class($e).': '.$e->getMessage());

    exit(2);
}

echo 'ok';
PHP;
    }

    private function delegatedRoleUpdateChildCode(): string
    {
        return <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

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

$actor = App\Models\User::findOrFail((int) $argv[4]);
Livewire\Livewire::actingAs($actor);

try {
    $component = Livewire\Livewire::test('roles/index')
        ->call('editRole', (int) $argv[5])
        ->set('name', $argv[6])
        ->set('permissions', ['manage_roles'])
        ->call('updateRole');

    $component->assertForbidden();
    file_put_contents($argv[7], '403');
} catch (\Throwable $e) {
    file_put_contents($argv[7], get_class($e).': '.$e->getMessage());

    exit(2);
}

echo 'ok';
PHP;
    }

    private function delegatedPermissionUpdateChildCode(): string
    {
        return <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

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

session(['auth.password_confirmed_at' => time()]);

$actor = App\Models\User::findOrFail((int) $argv[4]);
Livewire\Livewire::actingAs($actor);

try {
    $component = Livewire\Livewire::test('permissions/index')
        ->call('editPermission', (int) $argv[5])
        ->set('label', $argv[6])
        ->call('updatePermission');

    $component->assertForbidden();
    file_put_contents($argv[7], '403');
} catch (\Throwable $e) {
    file_put_contents($argv[7], get_class($e).': '.$e->getMessage());

    exit(2);
}

echo 'ok';
PHP;
    }

    /**
     * @param  array<int, string>  $actorPermissions
     * @param  array<int, string>  $extraPermissions
     * @return array{
     *     unit: Unit,
     *     admin: User,
     *     target: User,
     *     bareRole: Role,
     *     role: Role|null,
     *     adminRole: Role|null,
     *     adminRoleCreated: bool,
     *     permissions: array<string, Permission>,
     *     people: array<int, Person>,
     *     createdPermissionIds: array<int, int>,
     *     emptyLookupTables: array<int, string>
     * }
     */
    private function seedDelegatedFixture(
        array $actorPermissions,
        array $extraPermissions,
        string $suffix,
    ): array {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $createdPermissionIds = [];
        $permissionModels = [];
        $names = array_unique(array_merge(
            ['manage_roles', 'manage_users'],
            $actorPermissions,
            $extraPermissions,
        ));

        foreach ($names as $name) {
            $permission = Permission::firstOrCreate(
                ['name' => $name, 'guard_name' => 'web'],
                ['label' => $name],
            );
            $permissionModels[$name] = $permission;

            if ($permission->wasRecentlyCreated) {
                $createdPermissionIds[] = (int) $permission->id;
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $unit = Unit::factory()->create();

        $managerPerson = Person::factory()->create(['u_id' => $unit->id]);
        $manager = User::factory()->create(['n_code' => $managerPerson->n_code]);
        $manager->givePermissionTo($actorPermissions);
        $manager->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        $targetPerson = Person::factory()->create(['u_id' => $unit->id]);
        $target = User::factory()->create(['n_code' => $targetPerson->n_code]);
        $target->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        $bareRole = Role::create(['name' => 'bare'.$suffix, 'label' => 'بدون دسترسی '.$suffix]);
        $target->assignRole($bareRole);

        return [
            'unit' => $unit,
            'admin' => $manager,
            'target' => $target,
            'bareRole' => $bareRole,
            'role' => null,
            'adminRole' => null,
            'adminRoleCreated' => false,
            'permissions' => $permissionModels,
            'people' => [$managerPerson, $targetPerson],
            'createdPermissionIds' => $createdPermissionIds,
            'emptyLookupTables' => $emptyLookupTables,
        ];
    }

    /**
     * @param  array<int, string>  $permissions
     * @return array{
     *     unit: Unit,
     *     admin: User,
     *     target: User,
     *     bareRole: Role,
     *     role: Role,
     *     adminRole: Role|null,
     *     adminRoleCreated: bool,
     *     permissions: array<string, Permission>,
     *     people: array<int, Person>,
     *     createdPermissionIds: array<int, int>,
     *     emptyLookupTables: array<int, string>
     * }
     */
    private function seedFixture(
        string $roleName,
        string $roleLabel,
        array $permissions,
        bool $actorIsAdmin = false,
    ): array {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $createdPermissionIds = [];
        $permissionModels = [];

        foreach (array_unique(array_merge(['manage_roles', 'manage_users'], $permissions)) as $name) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
            $permissionModels[$name] = $permission;

            if ($permission->wasRecentlyCreated) {
                $createdPermissionIds[] = (int) $permission->id;
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $unit = Unit::factory()->create();

        $adminPerson = Person::factory()->create(['u_id' => $unit->id]);
        $admin = User::factory()->create(['n_code' => $adminPerson->n_code]);
        $admin->givePermissionTo(array_values(array_unique(array_merge(['manage_roles', 'manage_users'], $permissions))));
        $admin->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        $adminRole = null;
        $adminRoleCreated = false;

        if ($actorIsAdmin) {
            $adminRole = Role::firstOrCreate(
                ['name' => 'admin', 'guard_name' => 'web'],
                ['label' => 'مدیر'],
            );
            $adminRoleCreated = $adminRole->wasRecentlyCreated;
            $admin->assignRole($adminRole);
        }

        $targetPerson = Person::factory()->create(['u_id' => $unit->id]);
        $target = User::factory()->create(['n_code' => $targetPerson->n_code]);
        $target->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        $bareRole = Role::create(['name' => 'bare'.$roleName, 'label' => 'بدون دسترسی']);
        $target->assignRole($bareRole);

        $role = Role::create(['name' => $roleName, 'label' => $roleLabel]);
        $role->givePermissionTo($permissions);

        return [
            'unit' => $unit,
            'admin' => $admin,
            'target' => $target,
            'bareRole' => $bareRole,
            'role' => $role,
            'adminRole' => $adminRole,
            'adminRoleCreated' => $adminRoleCreated,
            'permissions' => $permissionModels,
            'people' => [$adminPerson, $targetPerson],
            'createdPermissionIds' => $createdPermissionIds,
            'emptyLookupTables' => $emptyLookupTables,
        ];
    }

    private function assignRoleViaUpdateUser(User $admin, User $target, Role $role): void
    {
        Session::put('current_unit_id', $target->units()->value('units.id'));
        Session::put('auth.password_confirmed_at', time());

        Livewire::actingAs($admin)->test('users.index')
            ->call('edit', $target->id)
            ->set('role_ids', [$role->id])
            ->set('user_permissions', [])
            ->call('updateUser')
            ->assertHasNoErrors();
    }

    private function startRoleDeleteProcess(int $adminId, int $roleId, string $ready, string $go): InvokedProcess
    {
        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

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

$admin = App\Models\User::findOrFail((int) $argv[4]);

Livewire\Livewire::actingAs($admin);
Livewire\Livewire::test('roles/index')->call('delete', (int) $argv[5]);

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
            ->start([PHP_BINARY, '-r', $code, base_path(), $ready, $go, $adminId, $roleId]);
    }

    private function startRoleUpdateProcess(int $adminId, int $roleId, string $ready, string $go): InvokedProcess
    {
        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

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

$admin = App\Models\User::findOrFail((int) $argv[4]);

Livewire\Livewire::actingAs($admin);
Livewire\Livewire::test('roles/index')
    ->call('editRole', (int) $argv[5])
    ->set('permissions', ['manage_roles'])
    ->call('updateRole');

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
            ->start([PHP_BINARY, '-r', $code, base_path(), $ready, $go, $adminId, $roleId]);
    }

    private function startPermissionDeleteProcess(int $adminId, int $permissionId, string $ready, string $go): InvokedProcess
    {
        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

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

$admin = App\Models\User::findOrFail((int) $argv[4]);

Livewire\Livewire::actingAs($admin);
Livewire\Livewire::test('permissions/index')
    ->call('delete', (int) $argv[5]);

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
            ->start([PHP_BINARY, '-r', $code, base_path(), $ready, $go, $adminId, $permissionId]);
    }

    private function startUserAssignmentProcess(
        int $adminId,
        int $targetId,
        int $roleId,
        int $unitId,
        string $ready,
        string $go,
    ): InvokedProcess {
        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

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

session(['current_unit_id' => (int) $argv[6]]);
session(['auth.password_confirmed_at' => time()]);

$admin = App\Models\User::findOrFail((int) $argv[4]);
Livewire\Livewire::actingAs($admin);

Livewire\Livewire::test('users.index')
    ->call('edit', (int) $argv[5])
    ->set('role_ids', [(int) $argv[7]])
    ->set('user_permissions', [])
    ->call('updateUser');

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
            ->start([PHP_BINARY, '-r', $code, base_path(), $ready, $go, $adminId, $targetId, $unitId, $roleId]);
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
     * Wait until the child is parked on any lock (the pre-fix child parks on
     * the role row, the fixed child on the advisory lock).
     */
    private function awaitChildBlocked(int $pid, ?InvokedProcess $process = null): void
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

            if ($process !== null && ! $process->running()) {
                $this->fail('Child exited before parking on the expected lock.');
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
            "Child {$pid} never blocked on the authorization/role lock. locks=".json_encode($locks),
        );
    }

    private function awaitChildWaitingOnLock(int $pid, string $locktype, ?InvokedProcess $process = null): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) <= $deadline) {
            $waiting = (int) DB::selectOne(
                'select count(*) as c from pg_locks where pid = ? and granted = false and locktype = ?',
                [$pid, $locktype],
            )->c;

            if ($waiting > 0) {
                return;
            }

            if ($process !== null && ! $process->running()) {
                $this->fail('Assignment child exited without waiting on the authorization lock.');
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
            "Child {$pid} never blocked on {$locktype}. locks=".json_encode($locks),
        );
    }

    /**
     * @param  array{
     *     unit: Unit,
     *     admin: User,
     *     target: User,
     *     bareRole: Role,
     *     role: Role,
     *     adminRole: Role|null,
     *     adminRoleCreated: bool,
     *     permissions: array<string, Permission>,
     *     people: array<int, Person>,
     *     createdPermissionIds: array<int, int>,
     *     emptyLookupTables: array<int, string>
     * }  $fixture
     */
    private function cleanUp(array $fixture): void
    {
        $userIds = array_filter([
            $fixture['admin']?->id,
            $fixture['target']?->id,
        ]);

        DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->whereIn('tokenable_id', $userIds)
            ->delete();
        DB::table('model_has_permissions')
            ->where('model_type', User::class)
            ->whereIn('model_id', $userIds)
            ->delete();
        DB::table('model_has_roles')
            ->where('model_type', User::class)
            ->whereIn('model_id', $userIds)
            ->delete();
        DB::table('user_units')->whereIn('user_id', $userIds)->delete();

        $rolesToDelete = [$fixture['role'] ?? null, $fixture['bareRole'] ?? null];

        if (($fixture['adminRoleCreated'] ?? false) && ($fixture['adminRole'] ?? null) instanceof Role) {
            $rolesToDelete[] = $fixture['adminRole'];
        }

        foreach (array_filter($rolesToDelete) as $role) {
            if ($role instanceof Role) {
                DB::table('role_has_permissions')->where('role_id', $role->id)->delete();
                DB::table('roles')->where('id', $role->id)->delete();
            }
        }

        User::withTrashed()->whereIn('id', $userIds)->forceDelete();

        foreach ($fixture['people'] as $person) {
            $person->delete();
        }

        if ($fixture['unit'] !== null && ! Person::where('u_id', $fixture['unit']->id)->exists()) {
            $fixture['unit']->delete();
        }

        foreach ($fixture['createdPermissionIds'] as $permissionId) {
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
