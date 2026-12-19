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
 * #2273 — audit #2266 F-02: the descendant-cycle check and the parent write
 * were two autocommit steps outside any lock. Two concurrent reparents could
 * each run the check while the other's move was still uncommitted, see no
 * forbidden descendant, and both commit — producing a parent_id cycle that no
 * database constraint rejects.
 *
 * Sequential calls cannot show that: the second move has to run the check
 * before the first move commits. The fixture is committed (the class opts out
 * of transaction wrapping) so a second real PostgreSQL session can overlap
 * them.
 *
 * The first ("signal") process runs its PUT inside an outer transaction, writes
 * a marker once the response is back, holds the transaction open, then
 * commits. The second ("wait") process sends the opposite PUT right after the
 * marker appears. Without a hierarchy lock its cycle check cannot see the
 * uncommitted first move and both updates commit; with the lock it waits for
 * the first commit, re-runs the check under the lock, and is refused (422).
 */
class UnitReparentConcurrencyTest extends TestCase
{
    use InteractsWithApiTokens;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /**
     * Long enough for the waiting process to boot, send its request and reach
     * the hierarchy lock while the signalling process is still uncommitted.
     */
    private const HOLD_MICROSECONDS = 1_500_000;

    /**
     * Both processes hit the real `PUT /api/units/{unit}` endpoint through the
     * HTTP kernel, so the production route, FormRequest, controller and service
     * are what run. `signal` holds its transaction (and any lock the write
     * takes) open until after the marker, then commits.
     */
    private const CHILD_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$mode = (string) $argv[2];
$unitId = (int) $argv[3];
$parentId = (int) $argv[4];
$token = (string) $argv[5];
$dir = (string) $argv[6];
$hold = (int) $argv[7];

$locked = $dir.'/locked';
$result = $dir.'/result-'.$mode;

$awaitFile = function (string $path): void {
    $deadline = microtime(true) + 30;

    while (! is_file($path) && microtime(true) < $deadline) {
        usleep(10_000);
    }

    if (! is_file($path)) {
        fwrite(STDERR, 'timeout waiting for '.$path);

        exit(3);
    }
};

// Boot both processes BEFORE the race starts, so process startup can never
// decide who wins: the waiting child is already running and only needs to
// send its request once the asking child holds its uncommitted write.
touch($dir.'/ready-'.$mode);
$awaitFile($dir.'/go');

$send = function () use ($app, $unitId, $parentId, $token): array {
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

    $request = Illuminate\Http\Request::create(
        '/api/units/'.$unitId,
        'PUT',
        [],
        [],
        [],
        [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ],
        json_encode(['parent_id' => $parentId]),
    );

    $response = $kernel->handle($request);
    $status = $response->getStatusCode();
    $body = (string) $response->getContent();
    $kernel->terminate($request, $response);

    return [$status, $body];
};

if ($mode === 'signal') {
    Illuminate\Support\Facades\DB::beginTransaction();

    try {
        [$status, $body] = $send();
    } catch (Throwable $e) {
        Illuminate\Support\Facades\DB::rollBack();
        fwrite(STDERR, 'signal request failed: '.get_class($e).': '.$e->getMessage());

        exit(4);
    }

    file_put_contents($locked, json_encode(['status' => $status, 'body' => $body]));
    usleep($hold);
    Illuminate\Support\Facades\DB::commit();

    exit($status === 200 ? 0 : 5);
}

$awaitFile($locked);
[$status, $body] = $send();
file_put_contents($result, json_encode(['status' => $status, 'body' => $body]));

exit($status === 422 ? 0 : 6);
PHP;

    public function test_concurrent_opposite_reparents_allow_at_most_one_and_never_create_a_cycle(): void
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $dir = storage_path('framework/testing/unit-reparent-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;

        try {
            $userUnit = Unit::factory()->create(['name' => 'واحد کاربر تست']);
            $unitIds[] = $userUnit->id;

            $person = Person::factory()->create(['u_id' => $userUnit->id]);
            $nCodes[] = $person->n_code;

            $user = User::factory()->create(['n_code' => $person->n_code]);
            $userIds[] = $user->id;

            $permission = Permission::firstOrCreate(['name' => 'organization', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $user->givePermissionTo('organization');

            // Two parentless units: the classic X↔Y opposite-move race.
            $a = Unit::create(['name' => 'واحد الف']);
            $b = Unit::create(['name' => 'واحد ب']);
            $unitIds[] = $a->id;
            $unitIds[] = $b->id;

            $user->units()->attach($userUnit->id, ['role' => 'staff', 'is_primary' => true]);
            $user->units()->attach($a->id, ['role' => 'staff', 'is_primary' => false]);
            $user->units()->attach($b->id, ['role' => 'staff', 'is_primary' => false]);

            // One token per child: Sanctum updates `last_used_at` on the token
            // row during authentication, so a shared token would make the two
            // requests serialize on that row and mask the reparent race.
            $signalToken = $this->createApiToken($user, ['units:read', 'units:write']);
            $waitToken = $this->createApiToken($user, ['units:read', 'units:write']);

            // Signal: move A under B, hold the transaction open, then commit.
            // Wait: move B under A while A's move is still uncommitted.
            $signal = $this->startChild('signal', $a->id, $b->id, $signalToken, $dir, self::HOLD_MICROSECONDS);
            $wait = $this->startChild('wait', $b->id, $a->id, $waitToken, $dir, 0);

            $this->awaitFile($dir.'/ready-signal');
            $this->awaitFile($dir.'/ready-wait');

            // Both children are booted and parked; release them together.
            touch($dir.'/go');

            $signalResult = $signal->wait();
            $this->assertSame(
                0,
                $signalResult->exitCode(),
                'signal reparent failed: '.$signalResult->errorOutput().$signalResult->output(),
            );

            $waitResult = $wait->wait();
            $this->assertSame(
                0,
                $waitResult->exitCode(),
                'the opposite reparent was NOT refused with 422 — both moves committed: '
                .$waitResult->errorOutput().$waitResult->output().' result='
                .(string) @file_get_contents($dir.'/result-wait'),
            );

            $signalOutcome = json_decode((string) file_get_contents($dir.'/locked'), true);
            $waitOutcome = json_decode((string) file_get_contents($dir.'/result-wait'), true);

            $this->assertSame(200, $signalOutcome['status']);
            $this->assertSame(422, $waitOutcome['status']);
            $this->assertSame(
                'Cannot set a descendant or self as parent (would create a cycle).',
                $waitOutcome['body'] === '' ? null : json_decode($waitOutcome['body'], true)['message'],
            );

            // Exactly one edge exists, and it is the signal's move (A under B).
            $this->assertSame($b->id, (int) $a->fresh()->parent_id);
            $this->assertNull($b->fresh()->parent_id);

            $this->assertNoParentCycle($a->id);
            $this->assertNoParentCycle($b->id);
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            $this->removeDirectory($dir);
        }
    }

    /**
     * Holds an uncommitted hierarchy move open at the barrier, taking the same
     * hierarchy advisory lock a real `UnitReparentService` write takes. The
     * parent test process sends the API request while the move is uncommitted,
     * so its pre-flight checks run against the old snapshot; after the child
     * commits, the request waits for the hierarchy lock and must re-check the
     * fresh scope/root rule under it.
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

    public function test_concurrent_reparent_out_of_scope_makes_in_flight_put_refuse_without_changes(): void
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $dir = storage_path('framework/testing/unit-reparent-concurrency-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;

        try {
            $callerUnit = Unit::factory()->create(['name' => 'واحد پایه اسکوپ ویرایش']);
            $unitIds[] = $callerUnit->id;
            $person = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $person->n_code;
            $user = User::factory()->create(['n_code' => $person->n_code]);
            $userIds[] = $user->id;

            $permission = Permission::firstOrCreate(['name' => 'organization', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $user->givePermissionTo('organization');
            $user->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $target = Unit::create([
                'name' => 'هدف درون اسکوپ ویرایش',
                'parent_id' => $callerUnit->id,
            ]);
            $unitIds[] = $target->id;
            $outside = Unit::create(['name' => 'والد بیرون اسکوپ ویرایش']);
            $unitIds[] = $outside->id;

            $token = $this->createApiToken($user, ['units:read', 'units:write']);
            $marker = $dir.'/moved';

            $mover = $this->startMoveHolder($target->id, $outside->id, $marker, self::HOLD_MICROSECONDS);
            $signalled = $this->awaitMarkerContent($marker);
            $this->assertSame('moved', $signalled, 'mover child failed before the barrier: '.$signalled);

            try {
                $response = $this->apiPut("/api/units/{$target->id}", [
                    'name' => 'نام ویرایش‌شده در مسابقه',
                    'description' => 'توضیح ویرایش‌شده در مسابقه',
                ], $token);
            } finally {
                $result = $mover->wait();
            }

            $this->assertSame(0, $result->exitCode(), 'mover child failed: '.$result->errorOutput().$result->output());
            $response->assertStatus(403)
                ->assertJson(['message' => 'Unit not accessible.']);

            $fresh = $target->fresh();
            $this->assertSame('هدف درون اسکوپ ویرایش', $fresh->name);
            $this->assertNull($fresh->description);
            $this->assertSame($outside->id, (int) $fresh->parent_id);
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            $this->removeDirectory($dir);
        }
    }

    public function test_in_scope_put_rename_still_succeeds_without_a_concurrent_move(): void
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $dir = storage_path('framework/testing/unit-reparent-concurrency-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;

        try {
            $callerUnit = Unit::factory()->create(['name' => 'واحد پایه کنترل منفی ویرایش']);
            $unitIds[] = $callerUnit->id;
            $person = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $person->n_code;
            $user = User::factory()->create(['n_code' => $person->n_code]);
            $userIds[] = $user->id;

            $permission = Permission::firstOrCreate(['name' => 'organization', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $user->givePermissionTo('organization');
            $user->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $target = Unit::create([
                'name' => 'هدف کنترل منفی ویرایش',
                'parent_id' => $callerUnit->id,
            ]);
            $unitIds[] = $target->id;

            $token = $this->createApiToken($user, ['units:read', 'units:write']);

            $this->apiPut("/api/units/{$target->id}", [
                'name' => 'نام ویرایش‌شده کنترل منفی',
            ], $token)->assertOk();

            $this->assertSame('نام ویرایش‌شده کنترل منفی', $target->fresh()->name);
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            $this->removeDirectory($dir);
        }
    }

    public function test_concurrent_reparent_makes_stale_already_root_exemption_refuse_non_admin_detach(): void
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $dir = storage_path('framework/testing/unit-reparent-concurrency-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;
        $createdRootType = false;

        try {
            if (DB::table('unit_types')->where('id', 1)->doesntExist()) {
                DB::table('unit_types')->insert([
                    'id' => 1,
                    'name' => 'نوع ریشه',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $createdRootType = true;
            }

            $root = Unit::create([
                'name' => 'ریشه هدف بدون ادمین',
                'unit_type_id' => 1,
                'parent_id' => null,
            ]);
            $unitIds[] = $root->id;
            $parent = Unit::create(['name' => 'والد موقت ریشه']);
            $unitIds[] = $parent->id;

            $person = Person::factory()->create(['u_id' => $root->id]);
            $nCodes[] = $person->n_code;
            $user = User::factory()->create(['n_code' => $person->n_code]);
            $userIds[] = $user->id;

            $permission = Permission::firstOrCreate(['name' => 'organization', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $user->givePermissionTo('organization');
            $user->units()->attach($root->id, ['role' => 'staff', 'is_primary' => true]);
            $user->units()->attach($parent->id, ['role' => 'staff', 'is_primary' => false]);

            $token = $this->createApiToken($user, ['units:read', 'units:write']);
            $marker = $dir.'/moved';

            $mover = $this->startMoveHolder($root->id, $parent->id, $marker, self::HOLD_MICROSECONDS);
            $signalled = $this->awaitMarkerContent($marker);
            $this->assertSame('moved', $signalled, 'mover child failed before the barrier: '.$signalled);

            try {
                $response = $this->apiPut("/api/units/{$root->id}", [
                    'parent_id' => null,
                ], $token);
            } finally {
                $result = $mover->wait();
            }

            $this->assertSame(0, $result->exitCode(), 'mover child failed: '.$result->errorOutput().$result->output());
            $response->assertStatus(403)
                ->assertJson(['message' => 'Only an administrator can create or move a unit to the hierarchy root.']);

            $fresh = $root->fresh();
            $this->assertSame($parent->id, (int) $fresh->parent_id);
            $this->assertSame(1, (int) $fresh->unit_type_id);
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            if ($createdRootType) {
                DB::table('unit_types')->where('id', 1)->delete();
            }
            $this->removeDirectory($dir);
        }
    }

    public function test_already_root_exemption_still_allows_non_admin_re_submit_without_a_concurrent_move(): void
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $dir = storage_path('framework/testing/unit-reparent-concurrency-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;
        $createdRootType = false;

        try {
            if (DB::table('unit_types')->where('id', 1)->doesntExist()) {
                DB::table('unit_types')->insert([
                    'id' => 1,
                    'name' => 'نوع ریشه',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $createdRootType = true;
            }

            $root = Unit::create([
                'name' => 'ریشه کنترل منفی بدون ادمین',
                'unit_type_id' => 1,
                'parent_id' => null,
            ]);
            $unitIds[] = $root->id;

            $person = Person::factory()->create(['u_id' => $root->id]);
            $nCodes[] = $person->n_code;
            $user = User::factory()->create(['n_code' => $person->n_code]);
            $userIds[] = $user->id;

            $permission = Permission::firstOrCreate(['name' => 'organization', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $user->givePermissionTo('organization');
            $user->units()->attach($root->id, ['role' => 'staff', 'is_primary' => true]);

            $token = $this->createApiToken($user, ['units:read', 'units:write']);

            $this->apiPut("/api/units/{$root->id}", ['parent_id' => null], $token)->assertOk();

            $this->assertNull($root->fresh()->parent_id);
        } finally {
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            if ($createdRootType) {
                DB::table('unit_types')->where('id', 1)->delete();
            }
            $this->removeDirectory($dir);
        }
    }

    public function test_concurrent_reparent_out_of_scope_makes_in_flight_store_refuse_under_moved_parent(): void
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $dir = storage_path('framework/testing/unit-reparent-concurrency-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;
        $createdUnitTypeIds = [];
        $createdRelationship = false;
        $raceName = 'فرزند مسابقه ساخت '.Str::random(6);

        try {
            foreach ([1 => 'نوع ریشه', 2 => 'نوع فرزند'] as $typeId => $typeName) {
                if (DB::table('unit_types')->where('id', $typeId)->doesntExist()) {
                    DB::table('unit_types')->insert([
                        'id' => $typeId,
                        'name' => $typeName,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $createdUnitTypeIds[] = $typeId;
                }
            }

            if (DB::table('unit_type_relationships')
                ->where('child_unit_type_id', 2)
                ->where('allowed_parent_unit_type_id', 1)
                ->doesntExist()) {
                DB::table('unit_type_relationships')->insert([
                    'child_unit_type_id' => 2,
                    'allowed_parent_unit_type_id' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $createdRelationship = true;
            }

            $callerUnit = Unit::factory()->create([
                'name' => 'واحد پایه اسکوپ ساخت',
                'unit_type_id' => 1,
                'parent_id' => null,
            ]);
            $unitIds[] = $callerUnit->id;
            $outside = Unit::create([
                'name' => 'والد بیرون اسکوپ ساخت',
                'unit_type_id' => 1,
                'parent_id' => null,
            ]);
            $unitIds[] = $outside->id;
            $parent = Unit::create([
                'name' => 'والد جابه‌جا شده ساخت',
                'unit_type_id' => 1,
                'parent_id' => $callerUnit->id,
            ]);
            $unitIds[] = $parent->id;

            $person = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $person->n_code;
            $user = User::factory()->create(['n_code' => $person->n_code]);
            $userIds[] = $user->id;

            $permission = Permission::firstOrCreate(['name' => 'organization', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $user->givePermissionTo('organization');
            $user->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $token = $this->createApiToken($user, ['units:read', 'units:write']);
            $marker = $dir.'/moved';

            $mover = $this->startMoveHolder($parent->id, $outside->id, $marker, self::HOLD_MICROSECONDS);
            $signalled = $this->awaitMarkerContent($marker);
            $this->assertSame('moved', $signalled, 'mover child failed before the barrier: '.$signalled);

            try {
                $response = $this->apiPost('/api/units', [
                    'name' => $raceName,
                    'unit_type_id' => 2,
                    'parent_id' => $parent->id,
                ], $token);
            } finally {
                $result = $mover->wait();
            }

            $this->assertSame(0, $result->exitCode(), 'mover child failed: '.$result->errorOutput().$result->output());
            $response->assertStatus(403)
                ->assertJson(['message' => 'Parent unit not accessible.']);

            $this->assertDatabaseMissing('units', ['name' => $raceName]);
        } finally {
            foreach (Unit::query()->where('name', $raceName)->pluck('id')->all() as $createdId) {
                $unitIds[] = (int) $createdId;
            }
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            if ($createdRelationship) {
                DB::table('unit_type_relationships')
                    ->where('child_unit_type_id', 2)
                    ->where('allowed_parent_unit_type_id', 1)
                    ->delete();
            }
            if ($createdUnitTypeIds !== []) {
                DB::table('unit_types')->whereIn('id', $createdUnitTypeIds)->delete();
            }
            $this->removeDirectory($dir);
        }
    }

    public function test_in_scope_store_under_a_live_parent_still_returns_201(): void
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $dir = storage_path('framework/testing/unit-reparent-concurrency-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unitIds = [];
        $userIds = [];
        $nCodes = [];
        $createdPermissionId = null;
        $createdUnitTypeIds = [];
        $createdRelationship = false;
        $controlName = 'فرزند کنترل منفی ساخت '.Str::random(6);

        try {
            foreach ([1 => 'نوع ریشه', 2 => 'نوع فرزند'] as $typeId => $typeName) {
                if (DB::table('unit_types')->where('id', $typeId)->doesntExist()) {
                    DB::table('unit_types')->insert([
                        'id' => $typeId,
                        'name' => $typeName,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $createdUnitTypeIds[] = $typeId;
                }
            }

            if (DB::table('unit_type_relationships')
                ->where('child_unit_type_id', 2)
                ->where('allowed_parent_unit_type_id', 1)
                ->doesntExist()) {
                DB::table('unit_type_relationships')->insert([
                    'child_unit_type_id' => 2,
                    'allowed_parent_unit_type_id' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $createdRelationship = true;
            }

            $callerUnit = Unit::factory()->create([
                'name' => 'واحد پایه کنترل منفی ساخت',
                'unit_type_id' => 1,
                'parent_id' => null,
            ]);
            $unitIds[] = $callerUnit->id;
            $parent = Unit::create([
                'name' => 'والد زنده کنترل منفی ساخت',
                'unit_type_id' => 1,
                'parent_id' => $callerUnit->id,
            ]);
            $unitIds[] = $parent->id;

            $person = Person::factory()->create(['u_id' => $callerUnit->id]);
            $nCodes[] = $person->n_code;
            $user = User::factory()->create(['n_code' => $person->n_code]);
            $userIds[] = $user->id;

            $permission = Permission::firstOrCreate(['name' => 'organization', 'guard_name' => 'web']);
            if ($permission->wasRecentlyCreated) {
                $createdPermissionId = $permission->id;
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $user->givePermissionTo('organization');
            $user->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

            $token = $this->createApiToken($user, ['units:read', 'units:write']);

            $response = $this->apiPost('/api/units', [
                'name' => $controlName,
                'unit_type_id' => 2,
                'parent_id' => $parent->id,
            ], $token);

            $response->assertStatus(201);
            $created = Unit::query()->where('name', $controlName)->firstOrFail();
            $unitIds[] = $created->id;
            $this->assertSame($parent->id, (int) $created->parent_id);
        } finally {
            foreach (Unit::query()->where('name', $controlName)->pluck('id')->all() as $createdId) {
                $unitIds[] = (int) $createdId;
            }
            // Delete child rows before their parent units.
            $unitIds = array_values(array_unique($unitIds));
            usort($unitIds, static fn (int $a, int $b): int => $b <=> $a);
            $this->cleanUp($unitIds, $userIds, $nCodes, $createdPermissionId, $emptyLookupTables);
            if ($createdRelationship) {
                DB::table('unit_type_relationships')
                    ->where('child_unit_type_id', 2)
                    ->where('allowed_parent_unit_type_id', 1)
                    ->delete();
            }
            if ($createdUnitTypeIds !== []) {
                DB::table('unit_types')->whereIn('id', $createdUnitTypeIds)->delete();
            }
            $this->removeDirectory($dir);
        }
    }

    /**
     * Walk the parent chain and fail if any node repeats.
     */
    private function assertNoParentCycle(int $unitId): void
    {
        $seen = [$unitId => true];
        $cursor = Unit::query()->whereKey($unitId)->first();

        while ($cursor !== null && $cursor->parent_id !== null) {
            $parentId = (int) $cursor->parent_id;

            $this->assertArrayNotHasKey(
                $parentId,
                $seen,
                "parent_id cycle detected: unit {$parentId} is reachable from itself",
            );

            $seen[$parentId] = true;
            $cursor = Unit::query()->whereKey($parentId)->first();
        }
    }

    private function startChild(
        string $mode,
        int $unitId,
        int $parentId,
        string $token,
        string $dir,
        int $hold,
    ): InvokedProcess {
        return Process::env($this->childEnvironment())
            ->path(base_path())
            ->timeout(60)
            ->start([
                PHP_BINARY,
                '-r',
                self::CHILD_SCRIPT,
                base_path(),
                $mode,
                (string) $unitId,
                (string) $parentId,
                $token,
                $dir,
                (string) $hold,
            ]);
    }

    private function startMoveHolder(
        int $unitId,
        int $parentId,
        string $marker,
        int $hold,
    ): InvokedProcess {
        return Process::env($this->childEnvironment())
            ->path(base_path())
            ->timeout(60)
            ->start([
                PHP_BINARY,
                '-r',
                self::MOVE_HOLD_SCRIPT,
                base_path(),
                (string) $unitId,
                (string) $parentId,
                $marker,
                (string) $hold,
            ]);
    }

    private function awaitMarkerContent(string $marker): string
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) < $deadline) {
            if (is_file($marker) && ($content = (string) file_get_contents($marker)) !== '') {
                return $content;
            }

            usleep(10_000);
        }

        $this->fail('Timed out waiting for child barrier file '.$marker);
    }

    private function awaitFile(string $path): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) < $deadline) {
            if (is_file($path)) {
                return;
            }

            usleep(10_000);
        }

        $this->fail('Timed out waiting for child barrier file '.$path);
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

            // A pre-fix cycle makes `units_parent_fk` block deletion; break
            // any fixture edges first so cleanup never masks the assertion.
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
