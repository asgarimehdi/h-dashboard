<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2272 — audit #2266 F-01: `UnitDeletionService::impact()` and the delete
 * itself used to be two separate autocommit steps, so a `persons.u_id`,
 * `todos.unit_id` or `user_units` row that committed between them was
 * invisible to the counts and the delete went ahead, silently NULLing or
 * CASCADing it while reporting success.
 *
 * Sequential calls cannot show that: the write has to be in flight while the
 * delete runs. The fixture is committed (the class opts out of transaction
 * wrapping) so a real second PostgreSQL session can hold an uncommitted row
 * that references the unit.
 */
class UnitDeleteConcurrencyTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /**
     * Long enough for the parent to start its request / child and be blocked
     * on the lock, short enough not to slow the suite.
     */
    private const HOLD_MICROSECONDS = 1_500_000;

    /**
     * A second session inserts one dependent row referencing the unit, leaves
     * it UNCOMMITTED while signalling the parent, holds for a moment, then
     * commits. It is the write that used to slip into the gap between the
     * impact count and the delete.
     */
    private const WRITER_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$unitId = (int) $argv[2];
$kind = (string) $argv[3];
$userId = (int) $argv[4];
$marker = (string) $argv[5];
$hold = (int) $argv[6];

try {
    Illuminate\Support\Facades\DB::beginTransaction();

    match ($kind) {
        'person' => App\Models\Person::factory()->create(['u_id' => $unitId]),
        'todo' => App\Models\Todo::factory()->create(['unit_id' => $unitId]),
        'account' => Illuminate\Support\Facades\DB::table('user_units')->insert([
            'user_id' => $userId,
            'unit_id' => $unitId,
            'role' => 'staff',
            'is_primary' => false,
        ]),
    };

    file_put_contents($marker, '1');
    usleep($hold);
    Illuminate\Support\Facades\DB::commit();
} catch (Throwable $e) {
    Illuminate\Support\Facades\DB::rollBack();
    file_put_contents($marker, 'error:'.get_class($e).':'.$e->getMessage());

    exit(5);
}
PHP;

    /**
     * The deleting session runs the real service inside an outer transaction,
     * marks when the service returned, and holds the transaction open so the
     * unit-row lock is still held while the parent attempts its write.
     */
    private const DELETER_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$unitId = (int) $argv[2];
$marker = (string) $argv[3];
$hold = (int) $argv[4];
$actorId = (int) $argv[5];

try {
    Illuminate\Support\Facades\DB::beginTransaction();

    $impact = app(App\Services\UnitDeletionService::class)->delete(
        App\Models\Unit::findOrFail($unitId),
        App\Models\User::findOrFail($actorId),
    );

    file_put_contents($marker, $impact->isClear() ? 'deleted' : json_encode($impact->blockers()));
    usleep($hold);

    Illuminate\Support\Facades\DB::commit();
} catch (Throwable $e) {
    Illuminate\Support\Facades\DB::rollBack();
    file_put_contents($marker, 'error:'.get_class($e).':'.$e->getMessage());

    exit(4);
}

exit($impact->isClear() ? 0 : 6);
PHP;

    /**
     * Attempts the write once the delete already holds the lock. A serialized
     * delete makes this wait for the commit and then fail with 23503 (the
     * unit row is gone), never succeed.
     */
    private const ATTEMPT_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$unitId = (int) $argv[2];

Illuminate\Support\Facades\DB::statement("SET lock_timeout = '15s'");

try {
    App\Models\Person::factory()->create(['u_id' => $unitId]);
} catch (Illuminate\Database\QueryException $e) {
    if ((string) $e->getCode() === '23503') {
        exit(0);
    }

    fwrite(STDERR, 'unexpected database error: '.$e->getMessage());

    exit(2);
}

fwrite(STDERR, 'the insert committed: the in-flight write was applied');

exit(1);
PHP;

    /**
     * The regression test for F-01: a staff, todo or user_unit write that is
     * in flight when the API delete starts must be seen in the impact count
     * (delete refused, 422) — not committed into the gap and silently
     * NULLed/CASCADEd by a 200.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function concurrentWrites(): array
    {
        return [
            'person (ON DELETE SET NULL)' => ['person', 'persons'],
            'todo (ON DELETE SET NULL)' => ['todo', 'todos'],
            'account (ON DELETE CASCADE)' => ['account', 'accounts'],
        ];
    }

    #[DataProvider('concurrentWrites')]
    public function test_a_write_committed_while_the_delete_is_in_flight_is_counted_and_the_delete_is_refused(string $kind, string $blockerKey): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $dir = storage_path('framework/testing/unit-delete-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;

        try {
            $callerUnit = Unit::factory()->create();
            $unitIds[] = $callerUnit->id;

            $callerPerson = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $callerPerson->n_code;

            $caller = User::factory()->create(['n_code' => $callerPerson->n_code]);
            $userIds[] = $caller->id;

            $permission = Permission::firstOrCreate(['name' => 'organization', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $caller->givePermissionTo('organization');
            $caller->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $target = Unit::create(['name' => 'واحد تست هم‌زمانی حذف', 'parent_id' => $callerUnit->id]);
            $unitIds[] = $target->id;

            $staffPerson = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $staffPerson->n_code;
            $staff = User::factory()->create(['n_code' => $staffPerson->n_code]);
            $userIds[] = $staff->id;

            $token = $this->createApiToken($caller, ['units:read', 'units:write']);

            $marker = $dir.'/writer-ready';
            $writer = $this->startChild(self::WRITER_SCRIPT, [
                $target->id,
                $kind,
                $staff->id,
                $marker,
                self::HOLD_MICROSECONDS,
            ]);

            $signalled = $this->awaitMarker($marker);
            $this->assertSame('1', $signalled, 'writer child failed before the barrier: '.$signalled);

            // Blocks on the uncommitted write's FK lock until the child
            // commits 1.5s later, then must re-count and refuse.
            $response = $this->apiDelete("/api/units/{$target->id}", $token);

            $result = $writer->wait();
            $this->assertSame(0, $result->exitCode(), 'writer child failed: '.$result->errorOutput().$result->output());

            $response->assertStatus(422)
                ->assertJson([
                    'message' => 'Cannot delete unit.',
                    'blockers' => [$blockerKey => 1],
                ]);

            $this->assertDatabaseHas('units', ['id' => $target->id]);

            match ($kind) {
                'person' => $this->assertDatabaseHas('persons', ['u_id' => $target->id]),
                'todo' => $this->assertDatabaseHas('todos', ['unit_id' => $target->id]),
                'account' => $this->assertDatabaseHas('user_units', [
                    'user_id' => $staff->id,
                    'unit_id' => $target->id,
                ]),
            };
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            $this->removeDirectory($dir);
        }
    }

    public function test_a_write_started_while_the_delete_holds_the_unit_lock_is_rejected(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $dir = storage_path('framework/testing/unit-delete-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];

        try {
            $actorUnit = Unit::factory()->create(['name' => 'واحد پایه حذف قفل']);
            $unitIds[] = $actorUnit->id;
            $target = Unit::create([
                'name' => 'واحد هدف حذف قفل',
                'parent_id' => $actorUnit->id,
            ]);
            $unitIds[] = $target->id;

            $actorPerson = Person::factory()->create(['u_id' => $actorUnit->id]);
            $nCodes[] = $actorPerson->n_code;
            $actor = User::factory()->create(['n_code' => $actorPerson->n_code]);
            $userIds[] = $actor->id;
            $actor->units()->attach($actorUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $marker = $dir.'/deleter-ready';
            $deleter = $this->startChild(self::DELETER_SCRIPT, [
                $target->id,
                $marker,
                self::HOLD_MICROSECONDS,
                $actor->id,
            ]);

            $signalled = $this->awaitMarker($marker);
            $this->assertSame('deleted', $signalled, 'deleter child: '.$signalled);

            $attempt = Process::env($this->childEnvironment())
                ->path(base_path())
                ->timeout(60)
                ->run([
                    PHP_BINARY,
                    '-r',
                    self::ATTEMPT_SCRIPT,
                    base_path(),
                    (string) $target->id,
                ]);

            $this->assertSame(
                0,
                $attempt->exitCode(),
                'A write started while the delete holds the unit lock must be rejected (23503): '
                .$attempt->errorOutput().$attempt->output(),
            );

            $deleterResult = $deleter->wait();
            $this->assertSame(0, $deleterResult->exitCode(), 'deleter child failed: '.$deleterResult->errorOutput().$deleterResult->output());

            $this->assertDatabaseMissing('units', ['id' => $target->id]);
            $this->assertSame(0, Person::query()->where('u_id', $target->id)->count());
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, null, $emptyLookupTables);
            $this->removeDirectory($dir);
        }
    }

    /**
     * Holds an uncommitted out-of-scope move of the delete target under the
     * hierarchy advisory lock until the parent's DELETE request has passed
     * its stale pre-flight checks and is waiting on the lock.
     */
    private const MOVE_HOLD_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$unitId = (int) $argv[2];
$parentId = (int) $argv[3];
$marker = (string) $argv[4];
$hold = (int) $argv[5];

try {
    Illuminate\Support\Facades\DB::beginTransaction();
    App\Services\UnitReparentService::lockHierarchy();
    Illuminate\Support\Facades\DB::table('units')
        ->where('id', $unitId)
        ->update(['parent_id' => $parentId]);
    file_put_contents($marker, 'moved');
    usleep($hold);
    Illuminate\Support\Facades\DB::commit();
} catch (Throwable $e) {
    Illuminate\Support\Facades\DB::rollBack();
    file_put_contents($marker, 'error:'.get_class($e).':'.$e->getMessage());

    exit(5);
}

exit(0);
PHP;

    /**
     * The regression test for #2384 (delete): a unit moved out of the caller's
     * scope while the API DELETE is in flight must not be deleted by the stale
     * pre-lock scope snapshot.
     */
    public function test_delete_of_a_unit_moved_out_of_scope_concurrently_is_refused(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $dir = storage_path('framework/testing/unit-delete-scope-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;

        try {
            $callerUnit = Unit::factory()->create(['name' => 'واحد پایه حذف هم‌زمان']);
            $unitIds[] = $callerUnit->id;
            $outside = Unit::create(['name' => 'والد بیرون اسکوپ حذف هم‌زمان']);
            $unitIds[] = $outside->id;
            $target = Unit::create([
                'name' => 'واحد هدف حذف هم‌زمان',
                'parent_id' => $callerUnit->id,
            ]);
            $unitIds[] = $target->id;

            $callerPerson = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $callerPerson->n_code;
            $caller = User::factory()->create(['n_code' => $callerPerson->n_code]);
            $userIds[] = $caller->id;

            $permission = Permission::firstOrCreate(['name' => 'organization', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $caller->givePermissionTo('organization');
            $caller->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $token = $this->createApiToken($caller, ['units:read', 'units:write']);
            $marker = $dir.'/moved';

            $mover = $this->startChild(self::MOVE_HOLD_SCRIPT, [
                $target->id,
                $outside->id,
                $marker,
                self::HOLD_MICROSECONDS,
            ]);

            $signalled = $this->awaitMarker($marker);
            $this->assertSame('moved', $signalled, 'mover child failed before the barrier: '.$signalled);

            try {
                $response = $this->apiDelete("/api/units/{$target->id}", $token);
            } finally {
                $moverResult = $mover->wait();
            }

            $this->assertSame(0, $moverResult->exitCode(), 'mover child failed: '.$moverResult->errorOutput().$moverResult->output());
            $response->assertStatus(403)
                ->assertJson(['message' => 'Unit not accessible.']);

            $this->assertDatabaseHas('units', [
                'id' => $target->id,
                'parent_id' => $outside->id,
            ]);
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            $this->removeDirectory($dir);
        }
    }

    public function test_delete_of_an_in_scope_unit_still_succeeds_without_a_concurrent_move(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $dir = storage_path('framework/testing/unit-delete-scope-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;

        try {
            $callerUnit = Unit::factory()->create(['name' => 'واحد پایه کنترل منفی حذف']);
            $unitIds[] = $callerUnit->id;
            $target = Unit::create([
                'name' => 'واحد هدف کنترل منفی حذف',
                'parent_id' => $callerUnit->id,
            ]);
            $unitIds[] = $target->id;

            $callerPerson = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $callerPerson->n_code;
            $caller = User::factory()->create(['n_code' => $callerPerson->n_code]);
            $userIds[] = $caller->id;

            $permission = Permission::firstOrCreate(['name' => 'organization', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $caller->givePermissionTo('organization');
            $caller->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $token = $this->createApiToken($caller, ['units:read', 'units:write']);

            $this->apiDelete("/api/units/{$target->id}", $token)->assertOk();

            $this->assertDatabaseMissing('units', ['id' => $target->id]);
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            $this->removeDirectory($dir);
        }
    }

    /**
     * @param  list<int>  $args
     */
    private function startChild(string $script, array $args): InvokedProcess
    {
        return Process::env($this->childEnvironment())
            ->path(base_path())
            ->timeout(60)
            ->start([
                PHP_BINARY,
                '-r',
                $script,
                base_path(),
                ...array_map(static fn (int|string $arg): string => (string) $arg, $args),
            ]);
    }

    private function awaitMarker(string $marker): string
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) < $deadline) {
            if (is_file($marker) && ($content = (string) file_get_contents($marker)) !== '') {
                return $content;
            }

            usleep(20_000);
        }

        $this->fail('Timed out waiting for the child barrier at '.$marker);
    }

    /**
     * @return array<string, string>
     */
    private function childEnvironment(): array
    {
        $connection = config('database.connections.pgsql');

        return [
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
        ];
    }

    /**
     * @return list<string>
     */
    private function emptyLookupTables(): array
    {
        return array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));
    }

    /**
     * @param  list<int>  $unitIds  creation order; deleted in reverse
     * @param  list<int>  $userIds
     * @param  list<string>  $nCodes
     * @param  list<string>  $emptyLookupTables
     */
    private function cleanUp(
        array $unitIds,
        array $userIds,
        array $nCodes,
        ?int $createdPermissionId,
        array $emptyLookupTables,
    ): void {
        if ($userIds !== []) {
            $userMorph = (new User)->getMorphClass();

            DB::table('personal_access_tokens')
                ->where('tokenable_type', $userMorph)
                ->whereIn('tokenable_id', $userIds)
                ->delete();
            DB::table('notifications')->whereIn('user_id', $userIds)->delete();
            DB::table('model_has_permissions')
                ->where('model_type', $userMorph)
                ->whereIn('model_id', $userIds)
                ->delete();
            DB::table('model_has_roles')
                ->where('model_type', $userMorph)
                ->whereIn('model_id', $userIds)
                ->delete();
            DB::table('user_units')->whereIn('user_id', $userIds)->delete();
            User::whereIn('id', $userIds)->forceDelete();
        }

        if ($unitIds !== []) {
            DB::table('user_units')->whereIn('unit_id', $unitIds)->delete();
            DB::table('todos')->whereIn('unit_id', $unitIds)->delete();
            Person::whereIn('u_id', $unitIds)->delete();

            foreach (array_reverse($unitIds) as $unitId) {
                DB::table('units')->where('id', $unitId)->delete();
            }
        }

        if ($nCodes !== []) {
            Person::whereIn('n_code', $nCodes)->delete();
        }

        if ($createdPermissionId !== null) {
            DB::table('role_has_permissions')->where('permission_id', $createdPermissionId)->delete();
            DB::table('model_has_permissions')->where('permission_id', $createdPermissionId)->delete();
            DB::table('permissions')->where('id', $createdPermissionId)->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        foreach ($emptyLookupTables as $table) {
            DB::table($table)->delete();
        }
    }

    private function removeDirectory(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($dir);
    }
}
