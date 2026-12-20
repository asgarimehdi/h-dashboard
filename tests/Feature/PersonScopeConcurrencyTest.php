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
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\TestCase;

/**
 * #2400: the API person write paths must re-check organizational scope on the
 * locked rows, not on the request-bound snapshot.
 *
 * Sequential calls cannot show the race: the competing transfer has to be
 * uncommitted while the API request runs its pre-flight checks and then waits
 * for the lock. The fixture is committed (no transaction wrapping) so a second
 * real PostgreSQL session can hold the uncommitted write open across the
 * barrier.
 */
class PersonScopeConcurrencyTest extends TestCase
{
    use InteractsWithApiTokens;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    private const HOLD_MICROSECONDS = 1_500_000;

    /**
     * Holds an uncommitted person transfer open until the parent request has
     * passed its stale pre-flight scope check and is waiting on the row lock.
     */
    private const MOVE_PERSON_HOLD_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$personId = (int) $argv[2];
$unitId = (int) $argv[3];
$marker = (string) $argv[4];
$hold = (int) $argv[5];

try {
    Illuminate\Support\Facades\DB::beginTransaction();
    Illuminate\Support\Facades\DB::table('persons')
        ->where('id', $personId)
        ->update(['u_id' => $unitId]);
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
     * Holds an uncommitted delete of the person row open until the parent
     * request has passed route-model binding on the old committed row.
     */
    private const DELETE_PERSON_HOLD_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$personId = (int) $argv[2];
$marker = (string) $argv[3];
$hold = (int) $argv[4];

try {
    Illuminate\Support\Facades\DB::beginTransaction();
    Illuminate\Support\Facades\DB::table('persons')
        ->where('id', $personId)
        ->delete();
    file_put_contents($marker, 'deleted');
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
     * Holds an uncommitted n_code rename open until the parent request has
     * bound the old route key and passed its snapshot immutability check.
     */
    private const RENAME_PERSON_HOLD_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$personId = (int) $argv[2];
$newNCode = (string) $argv[3];
$marker = (string) $argv[4];
$hold = (int) $argv[5];

try {
    Illuminate\Support\Facades\DB::beginTransaction();
    Illuminate\Support\Facades\DB::table('persons')
        ->where('id', $personId)
        ->update(['n_code' => $newNCode]);
    file_put_contents($marker, 'renamed');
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
     * Holds an uncommitted reparent of a unit out of the caller's subtree open,
     * taking the same hierarchy advisory lock as UnitReparentService.
     */
    private const MOVE_UNIT_HOLD_SCRIPT = <<<'PHP'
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

    public function test_update_of_a_person_moved_out_of_scope_concurrently_is_refused_without_field_changes(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $dir = storage_path('framework/testing/person-update-scope-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;

        try {
            $callerUnit = Unit::factory()->create(['name' => 'واحد پایه ویرایش پرسنل']);
            $unitIds[] = $callerUnit->id;
            $outside = Unit::create(['name' => 'واحد بیرون اسکوپ ویرایش پرسنل']);
            $unitIds[] = $outside->id;

            $callerPerson = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $callerPerson->n_code;
            $caller = User::factory()->create(['n_code' => $callerPerson->n_code]);
            $userIds[] = $caller->id;

            $permission = Permission::firstOrCreate(['name' => 'manage_personnel', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $caller->givePermissionTo('manage_personnel');
            $caller->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $targetNCode = (string) fake()->unique()->numerify('##########');
            $target = Person::factory()->create([
                'n_code' => $targetNCode,
                'f_name' => 'علی',
                'l_name' => 'احمدی',
                'u_id' => $callerUnit->id,
            ]);
            $nCodes[] = $targetNCode;

            $linked = User::factory()->create(['n_code' => $targetNCode]);
            $userIds[] = $linked->id;
            $linked->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $token = $this->createApiToken($caller, ['persons:read', 'persons:write']);
            $marker = $dir.'/moved';

            $mover = $this->startChild(self::MOVE_PERSON_HOLD_SCRIPT, [
                $target->id,
                $outside->id,
                $marker,
                self::HOLD_MICROSECONDS,
            ]);

            $signalled = $this->awaitMarker($marker);
            $this->assertSame('moved', $signalled, 'mover child failed before the barrier: '.$signalled);

            try {
                $response = $this->apiPut("/api/persons/{$targetNCode}", [
                    'f_name' => 'تغییر یافته',
                ], $token);
            } finally {
                $moverResult = $mover->wait();
            }

            $this->assertSame(0, $moverResult->exitCode(), 'mover child failed: '.$moverResult->errorOutput().$moverResult->output());

            $response->assertStatus(403)
                ->assertJson(['message' => 'Person not accessible.']);

            $fresh = $target->fresh();
            $this->assertSame('علی', $fresh->f_name);
            $this->assertSame($outside->id, (int) $fresh->u_id);
            $this->assertSame(
                $callerUnit->id,
                (int) DB::table('user_units')
                    ->where('user_id', $linked->id)
                    ->where('is_primary', true)
                    ->value('unit_id'),
            );
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            $this->removeDirectory($dir);
        }
    }

    public function test_update_does_not_return_a_concurrently_moved_person_to_scope_or_move_primary_unit(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $dir = storage_path('framework/testing/person-update-scope-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;

        try {
            $callerUnit = Unit::factory()->create(['name' => 'واحد پایه بازگردانی پرسنل']);
            $unitIds[] = $callerUnit->id;
            $outside = Unit::create(['name' => 'واحد بیرون اسکوپ بازگردانی پرسنل']);
            $unitIds[] = $outside->id;
            $destination = Unit::create([
                'name' => 'واحد مقصد درون اسکوپ بازگردانی پرسنل',
                'parent_id' => $callerUnit->id,
            ]);
            $unitIds[] = $destination->id;

            $callerPerson = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $callerPerson->n_code;
            $caller = User::factory()->create(['n_code' => $callerPerson->n_code]);
            $userIds[] = $caller->id;

            $permission = Permission::firstOrCreate(['name' => 'manage_personnel', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $caller->givePermissionTo('manage_personnel');
            $caller->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $targetNCode = (string) fake()->unique()->numerify('##########');
            $target = Person::factory()->create([
                'n_code' => $targetNCode,
                'f_name' => 'علی',
                'l_name' => 'احمدی',
                'u_id' => $callerUnit->id,
            ]);
            $nCodes[] = $targetNCode;

            $linked = User::factory()->create(['n_code' => $targetNCode]);
            $userIds[] = $linked->id;
            $linked->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $token = $this->createApiToken($caller, ['persons:read', 'persons:write']);
            $marker = $dir.'/moved';

            $mover = $this->startChild(self::MOVE_PERSON_HOLD_SCRIPT, [
                $target->id,
                $outside->id,
                $marker,
                self::HOLD_MICROSECONDS,
            ]);

            $signalled = $this->awaitMarker($marker);
            $this->assertSame('moved', $signalled, 'mover child failed before the barrier: '.$signalled);

            try {
                $response = $this->apiPut("/api/persons/{$targetNCode}", [
                    'u_id' => $destination->id,
                    'f_name' => 'تغییر یافته',
                ], $token);
            } finally {
                $moverResult = $mover->wait();
            }

            $this->assertSame(0, $moverResult->exitCode(), 'mover child failed: '.$moverResult->errorOutput().$moverResult->output());

            $response->assertStatus(403)
                ->assertJson(['message' => 'Person not accessible.']);

            $fresh = $target->fresh();
            $this->assertSame($outside->id, (int) $fresh->u_id);
            $this->assertSame('علی', $fresh->f_name);
            $this->assertSame(
                $callerUnit->id,
                (int) DB::table('user_units')
                    ->where('user_id', $linked->id)
                    ->where('is_primary', true)
                    ->value('unit_id'),
            );
            $this->assertSame(1, DB::table('user_units')->where('user_id', $linked->id)->count());
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            $this->removeDirectory($dir);
        }
    }

    public function test_update_of_a_person_deleted_concurrently_returns_404(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $dir = storage_path('framework/testing/person-update-scope-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;

        try {
            $callerUnit = Unit::factory()->create(['name' => 'واحد پایه حذف هم‌زمان پرسنل']);
            $unitIds[] = $callerUnit->id;

            $callerPerson = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $callerPerson->n_code;
            $caller = User::factory()->create(['n_code' => $callerPerson->n_code]);
            $userIds[] = $caller->id;

            $permission = Permission::firstOrCreate(['name' => 'manage_personnel', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $caller->givePermissionTo('manage_personnel');
            $caller->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $targetNCode = (string) fake()->unique()->numerify('##########');
            $target = Person::factory()->create([
                'n_code' => $targetNCode,
                'u_id' => $callerUnit->id,
            ]);
            $nCodes[] = $targetNCode;

            $token = $this->createApiToken($caller, ['persons:read', 'persons:write']);
            $marker = $dir.'/deleted';

            $deleter = $this->startChild(self::DELETE_PERSON_HOLD_SCRIPT, [
                $target->id,
                $marker,
                self::HOLD_MICROSECONDS,
            ]);

            $signalled = $this->awaitMarker($marker);
            $this->assertSame('deleted', $signalled, 'deleter child failed before the barrier: '.$signalled);

            try {
                $response = $this->apiPut("/api/persons/{$targetNCode}", [
                    'f_name' => 'تغییر یافته',
                ], $token);
            } finally {
                $deleterResult = $deleter->wait();
            }

            $this->assertSame(0, $deleterResult->exitCode(), 'deleter child failed: '.$deleterResult->errorOutput().$deleterResult->output());

            $response->assertStatus(404)
                ->assertJson(['message' => 'Not Found']);
            $this->assertDatabaseMissing('persons', ['id' => $target->id]);
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            $this->removeDirectory($dir);
        }
    }

    public function test_update_of_a_person_renamed_concurrently_returns_422_and_keeps_the_new_n_code(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $dir = storage_path('framework/testing/person-update-scope-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;

        try {
            $callerUnit = Unit::factory()->create(['name' => 'واحد پایه تغییر کد ملی هم‌زمان']);
            $unitIds[] = $callerUnit->id;

            $callerPerson = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $callerPerson->n_code;
            $caller = User::factory()->create(['n_code' => $callerPerson->n_code]);
            $userIds[] = $caller->id;

            $permission = Permission::firstOrCreate(['name' => 'manage_personnel', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $caller->givePermissionTo('manage_personnel');
            $caller->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $oldNCode = (string) fake()->unique()->numerify('##########');
            $newNCode = (string) fake()->unique()->numerify('##########');
            $target = Person::factory()->create([
                'n_code' => $oldNCode,
                'f_name' => 'علی',
                'l_name' => 'احمدی',
                'u_id' => $callerUnit->id,
            ]);
            $nCodes[] = $oldNCode;
            $nCodes[] = $newNCode;

            $token = $this->createApiToken($caller, ['persons:read', 'persons:write']);
            $marker = $dir.'/renamed';

            $renamer = $this->startChild(self::RENAME_PERSON_HOLD_SCRIPT, [
                $target->id,
                $newNCode,
                $marker,
                self::HOLD_MICROSECONDS,
            ]);

            $signalled = $this->awaitMarker($marker);
            $this->assertSame('renamed', $signalled, 'renamer child failed before the barrier: '.$signalled);

            try {
                $response = $this->apiPut("/api/persons/{$oldNCode}", [
                    'f_name' => 'تغییر یافته',
                ], $token);
            } finally {
                $renamerResult = $renamer->wait();
            }

            $this->assertSame(0, $renamerResult->exitCode(), 'renamer child failed: '.$renamerResult->errorOutput().$renamerResult->output());

            $response->assertStatus(422)
                ->assertJson([
                    'message' => 'n_code cannot be changed.',
                    'errors' => ['n_code' => ['n_code cannot be changed.']],
                ]);

            $fresh = $target->fresh();
            $this->assertSame($newNCode, $fresh->n_code);
            $this->assertSame('علی', $fresh->f_name);
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            $this->removeDirectory($dir);
        }
    }

    public function test_store_under_a_unit_moved_out_of_scope_concurrently_is_refused_without_creating_a_person(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $dir = storage_path('framework/testing/person-store-scope-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;
        $raceNCode = (string) fake()->unique()->numerify('##########');

        try {
            $callerUnit = Unit::factory()->create(['name' => 'واحد پایه ساخت پرسنل']);
            $unitIds[] = $callerUnit->id;
            $outside = Unit::create(['name' => 'والد بیرون اسکوپ ساخت پرسنل']);
            $unitIds[] = $outside->id;
            $destination = Unit::create([
                'name' => 'واحد مقصد جابه‌جا شده ساخت پرسنل',
                'parent_id' => $callerUnit->id,
            ]);
            $unitIds[] = $destination->id;

            $callerPerson = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $callerPerson->n_code;
            $caller = User::factory()->create(['n_code' => $callerPerson->n_code]);
            $userIds[] = $caller->id;

            $permission = Permission::firstOrCreate(['name' => 'manage_personnel', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $caller->givePermissionTo('manage_personnel');
            $caller->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $token = $this->createApiToken($caller, ['persons:read', 'persons:write']);
            $marker = $dir.'/moved';
            $nCodes[] = $raceNCode;

            $mover = $this->startChild(self::MOVE_UNIT_HOLD_SCRIPT, [
                $destination->id,
                $outside->id,
                $marker,
                self::HOLD_MICROSECONDS,
            ]);

            $signalled = $this->awaitMarker($marker);
            $this->assertSame('moved', $signalled, 'mover child failed before the barrier: '.$signalled);

            try {
                $response = $this->apiPost('/api/persons', [
                    'n_code' => $raceNCode,
                    'f_name' => 'جان',
                    'l_name' => 'دو',
                    't_id' => $callerPerson->t_id,
                    'e_id' => $callerPerson->e_id,
                    's_id' => $callerPerson->s_id,
                    'r_id' => $callerPerson->r_id,
                    'u_id' => $destination->id,
                ], $token);
            } finally {
                $moverResult = $mover->wait();
            }

            $this->assertSame(0, $moverResult->exitCode(), 'mover child failed: '.$moverResult->errorOutput().$moverResult->output());

            $response->assertStatus(403)
                ->assertJson(['message' => 'Unit not accessible.']);

            $this->assertDatabaseMissing('persons', ['n_code' => $raceNCode]);
            $this->assertSame($outside->id, (int) $destination->fresh()->parent_id);
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            $this->removeDirectory($dir);
        }
    }

    public function test_in_scope_update_transfer_still_returns_200_and_moves_primary_unit(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;

        try {
            $callerUnit = Unit::factory()->create(['name' => 'واحد پایه کنترل منفی ویرایش']);
            $unitIds[] = $callerUnit->id;
            $destination = Unit::create([
                'name' => 'واحد مقصد کنترل منفی ویرایش',
                'parent_id' => $callerUnit->id,
            ]);
            $unitIds[] = $destination->id;

            $callerPerson = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $callerPerson->n_code;
            $caller = User::factory()->create(['n_code' => $callerPerson->n_code]);
            $userIds[] = $caller->id;

            $permission = Permission::firstOrCreate(['name' => 'manage_personnel', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $caller->givePermissionTo('manage_personnel');
            $caller->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $targetNCode = (string) fake()->unique()->numerify('##########');
            $target = Person::factory()->create([
                'n_code' => $targetNCode,
                'u_id' => $callerUnit->id,
            ]);
            $nCodes[] = $targetNCode;

            $linked = User::factory()->create(['n_code' => $targetNCode]);
            $userIds[] = $linked->id;
            $linked->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $token = $this->createApiToken($caller, ['persons:read', 'persons:write']);

            $this->apiPut("/api/persons/{$targetNCode}", [
                'u_id' => $destination->id,
            ], $token)->assertOk();

            $this->assertSame($destination->id, (int) $target->fresh()->u_id);
            $this->assertSame($destination->id, $linked->fresh()->primaryUnit()?->id);
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
        }
    }

    public function test_in_scope_store_still_returns_201(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;
        $nCode = (string) fake()->unique()->numerify('##########');

        try {
            $callerUnit = Unit::factory()->create(['name' => 'واحد پایه کنترل منفی ساخت']);
            $unitIds[] = $callerUnit->id;

            $callerPerson = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $callerPerson->n_code;
            $caller = User::factory()->create(['n_code' => $callerPerson->n_code]);
            $userIds[] = $caller->id;

            $permission = Permission::firstOrCreate(['name' => 'manage_personnel', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $caller->givePermissionTo('manage_personnel');
            $caller->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $token = $this->createApiToken($caller, ['persons:read', 'persons:write']);
            $nCodes[] = $nCode;

            $this->apiPost('/api/persons', [
                'n_code' => $nCode,
                'f_name' => 'جان',
                'l_name' => 'دو',
                't_id' => $callerPerson->t_id,
                'e_id' => $callerPerson->e_id,
                's_id' => $callerPerson->s_id,
                'r_id' => $callerPerson->r_id,
                'u_id' => $callerUnit->id,
            ], $token)->assertStatus(201);

            $this->assertDatabaseHas('persons', [
                'n_code' => $nCode,
                'u_id' => $callerUnit->id,
            ]);
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
        }
    }

    /**
     * @param  list<int|string>  $args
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

            usleep(10_000);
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

            DB::table('units')->whereIn('id', $unitIds)->update(['parent_id' => null]);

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
