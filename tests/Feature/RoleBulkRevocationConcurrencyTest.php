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
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * #2238 — the bulk revocations (role/permission delete and rename) used to
 * delete the role/permission first and only then delete the holders' tokens.
 * The pivot cascade locks `model_has_roles`/`role_has_permissions` rows, while
 * `users.index::updateUser` locks the users row first and then syncs those
 * same pivots. A role delete that starts with the role therefore establishes
 * the opposite lock order and can deadlock.
 *
 * This test holds a holder's users row (exactly what the login/user-edit
 * transaction holds) and runs the real `roles/index::delete()` Livewire action
 * in a child process. With the fix the child must block on the holder row
 * BEFORE it can delete the role; without the holder lock it never blocks and
 * the deterministic `pg_locks` wait fails.
 */
class RoleBulkRevocationConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    public function test_role_delete_waits_for_the_holder_row_before_deleting_the_role(): void
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $createdPermissionIds = [];

        $unit = null;
        $person = null;
        $targetPerson = null;
        $target = null;
        $admin = null;
        $role = null;
        $process = null;

        $dir = storage_path('framework/testing/role-bulk-revocation-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $ready = $dir.'/ready';
        $pidFile = $ready.'.pid';
        $go = $dir.'/go';

        try {
            foreach (['manage_roles', 'manage_hardware'] as $name) {
                $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);

                if ($permission->wasRecentlyCreated) {
                    $createdPermissionIds[] = (int) $permission->id;
                }
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $unit = Unit::factory()->create();
            $person = Person::factory()->create(['u_id' => $unit->id]);

            $admin = User::factory()->create(['n_code' => $person->n_code]);
            $admin->givePermissionTo('manage_roles');

            $targetPerson = Person::factory()->create(['u_id' => $unit->id]);
            $target = User::factory()->create(['n_code' => $targetPerson->n_code]);

            $role = Role::create(['name' => 'hardwarerole', 'label' => 'سخت‌افزار']);
            $role->givePermissionTo('manage_hardware');
            $target->assignRole($role);
            $target->createToken('flutter-app', $target->getApiTokenAbilities(), now()->addMinutes(1440));

            DB::beginTransaction();
            DB::table('users')->where('id', $target->id)->lockForUpdate()->value('id');

            $process = $this->startRoleDeleteProcess($admin->id, (int) $role->id, $ready, $go);

            $this->awaitFile($ready, 'role-delete child barrier');
            touch($go);

            // With #2238 the child's first transactional statement is the
            // holder lock, so it is parked on the users row the parent holds.
            // Without it the role is already deleted and the child finishes.
            $this->awaitChildWaitingOn((int) file_get_contents($pidFile), 'users');

            DB::commit();
        } catch (\Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $process?->stop(1);
            $this->removeDir($dir);

            throw $exception;
        }

        try {
            $result = $process->wait();
            $this->assertSame(
                0,
                $result->exitCode(),
                'Role-delete child failed: '.$result->errorOutput(),
            );

            $this->assertNull(Role::find($role->id), 'The role must be deleted after the holder lock is released.');

            $this->assertSame(
                0,
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)
                    ->where('tokenable_id', $target->id)
                    ->count(),
                'Deleting the role must revoke its holders\' tokens.',
            );
        } finally {
            $this->removeDir($dir);

            DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)
                ->whereIn('tokenable_id', array_filter([$target?->id, $admin?->id]))
                ->delete();
            DB::table('model_has_permissions')
                ->where('model_type', User::class)
                ->whereIn('model_id', array_filter([$target?->id, $admin?->id]))
                ->delete();
            DB::table('model_has_roles')
                ->where('model_type', User::class)
                ->whereIn('model_id', array_filter([$target?->id, $admin?->id]))
                ->delete();
            DB::table('user_units')->whereIn('user_id', array_filter([$target?->id, $admin?->id]))->delete();

            if ($role !== null) {
                DB::table('role_has_permissions')->where('role_id', $role->id)->delete();
                DB::table('roles')->where('id', $role->id)->delete();
            }

            User::withTrashed()->whereIn('id', array_filter([$target?->id, $admin?->id]))->forceDelete();
            $person?->delete();
            $targetPerson?->delete();

            if ($unit !== null && ! Person::where('u_id', $unit->id)->exists()) {
                $unit->delete();
            }

            foreach ($createdPermissionIds as $permissionId) {
                DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
                DB::table('model_has_permissions')->where('permission_id', $permissionId)->delete();
                DB::table('permissions')->where('id', $permissionId)->delete();
            }

            foreach ($emptyLookupTables as $table) {
                DB::table($table)->delete();
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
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

    private function awaitChildWaitingOn(int $pid, string $relation): void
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
            "Role-delete child {$pid} never blocked on {$relation}. locks=".json_encode($locks),
        );
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($dir);
    }
}
