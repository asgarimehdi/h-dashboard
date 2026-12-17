<?php

use App\Http\Controllers\Api\HardwareAuditController;
use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(HardwareAuditController::class);

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    $this->seedLookupTables();
});

function makeSequenceTestUser(): array
{
    $unit = Unit::create(['name' => 'Seq Test Unit']);
    $tId = DB::table('tahsils')->first()->id;
    $eId = DB::table('estekhdams')->first()->id;
    $sId = DB::table('semats')->first()->id;
    $rId = DB::table('radifs')->first()->id;
    $nCode = (string) fake()->unique()->numerify('##########');
    Person::create([
        'n_code' => $nCode, 'f_name' => 'Seq', 'l_name' => 'User',
        't_id' => $tId, 'e_id' => $eId, 's_id' => $sId, 'r_id' => $rId,
        'u_id' => $unit->id,
    ]);
    $user = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
    Permission::firstOrCreate(['name' => 'manage_hardware']);
    $user->givePermissionTo('manage_hardware');
    $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);
    Session::put('current_unit_id', $unit->id);
    $token = $user->createToken('test')->plainTextToken;

    return [$user, $nCode, $unit, $token];
}

it('restore advances sequence so next auto-insert succeeds', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Sequence reset only applies to PostgreSQL.');
    }

    [$user, $nCode, , $token] = makeSequenceTestUser();

    // Create hardware with a high explicit id via restore — craft an audit with
    // hardware_id that does not yet exist, then restore it.
    $targetId = 900001;
    $auditId = DB::table('hardware_audits')->insertGetId([
        'hardware_id' => $targetId,
        'user_id' => $user->id,
        'action' => 'created',
        'changes' => json_encode([
            ['field' => 'n_code', 'old' => null, 'new' => $nCode],
            ['field' => 'pc_name', 'old' => null, 'new' => 'SEQ_RESTORED'],
            ['field' => 'type', 'old' => null, 'new' => 'pc'],
            ['field' => 'mac', 'old' => null, 'new' => 'seq-mac'],
            ['field' => 'shutdown', 'old' => null, 'new' => 'خیر'],
            ['field' => 'mark', 'old' => null, 'new' => 'خیر'],
        ]),
        'source' => 'web',
        'ip_address' => '127.0.0.1',
        'user_agent' => 'test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Restore the hardware
    $response = $this->withHeaders(['Authorization' => "Bearer $token"])
        ->postJson("/api/hardware/audits/{$auditId}/restore-record");

    $response->assertStatus(200)->assertJsonPath('success', true);

    // The restored hardware reuses the audit's original primary key.
    // #888: Hardware::create() dropped `id` (not in $fillable), so the restore
    // inserted under a fresh auto-increment id, the `exists` guard could never
    // see it and a second restore of the same audit succeeded again. The
    // controller must forceFill the key, mirroring HardwareIndexHelpers.
    $restored = Hardware::where('pc_name', 'SEQ_RESTORED')->first();
    expect($restored)->not->toBeNull();
    expect($restored->pc_name)->toBe('SEQ_RESTORED');
    expect($restored->id)->toBe($targetId);

    // Sequence is now advanced — next auto-insert should NOT collide
    $next = Hardware::create([
        'n_code' => $nCode, 'pc_name' => 'AFTER_RESTORE', 'type' => 'laptop',
        'mac' => 'after-restore-mac', 'shutdown' => false, 'mark' => false,
    ]);

    expect($next->id)->toBeGreaterThan($restored->id);

    // Verify sequence value is >= MAX(id)
    $seqVal = DB::selectOne('SELECT last_value FROM hardwares_id_seq');
    $maxId = DB::selectOne('SELECT MAX(id) as m FROM hardwares');
    expect((int) $seqVal->last_value)->toBeGreaterThanOrEqual((int) $maxId->m);
});

it('next auto-insert cannot collide with a restored id', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Sequence reset only applies to PostgreSQL.');
    }

    [$user, $nCode, , $token] = makeSequenceTestUser();

    // A high id well above the current sequence: restoring it must not let the
    // NEXT auto-increment land on it (duplicate key on hardwares_pkey).
    $seqRow = DB::selectOne('SELECT last_value FROM hardwares_id_seq');
    $targetId = (int) $seqRow->last_value + 5000;

    $auditId = DB::table('hardware_audits')->insertGetId([
        'hardware_id' => $targetId,
        'user_id' => $user->id,
        'action' => 'created',
        'changes' => json_encode([
            ['field' => 'n_code', 'old' => null, 'new' => $nCode],
            ['field' => 'pc_name', 'old' => null, 'new' => 'COLLISION_RESTORED'],
            ['field' => 'type', 'old' => null, 'new' => 'pc'],
            ['field' => 'mac', 'old' => null, 'new' => 'collision-mac'],
            ['field' => 'shutdown', 'old' => null, 'new' => 'خیر'],
            ['field' => 'mark', 'old' => null, 'new' => 'خیر'],
        ]),
        'source' => 'web',
        'ip_address' => '127.0.0.1',
        'user_agent' => 'test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withHeaders(['Authorization' => "Bearer $token"])
        ->postJson("/api/hardware/audits/{$auditId}/restore-record")
        ->assertStatus(200)->assertJsonPath('success', true);

    $restored = Hardware::where('pc_name', 'COLLISION_RESTORED')->first();
    expect($restored)->not->toBeNull();
    expect($restored->id)->toBe($targetId);

    // The setval block is load-bearing here, not redundant: MAX(id) now
    // includes the restored id, so the sequence must have been advanced past it.
    $seqVal = DB::selectOne('SELECT last_value FROM hardwares_id_seq');
    expect((int) $seqVal->last_value)->toBeGreaterThanOrEqual($targetId);

    // The real proof: an ordinary auto-increment insert gets a fresh id.
    $next = Hardware::create([
        'n_code' => $nCode, 'pc_name' => 'AFTER_RESTORED_ID', 'type' => 'laptop',
        'mac' => 'after-restored-id-mac', 'shutdown' => false, 'mark' => false,
    ]);

    expect($next->id)->not->toBe($targetId);
    expect($next->id)->toBeGreaterThan($targetId);
});

it('restoring the same audit twice is refused with 422', function () {
    [$user, $nCode, , $token] = makeSequenceTestUser();

    $hw = Hardware::create([
        'n_code' => $nCode, 'pc_name' => 'DOUBLE_RESTORE', 'type' => 'pc',
        'mac' => 'double-restore-mac', 'shutdown' => false, 'mark' => false,
    ]);
    $hardwareId = $hw->id;
    $hw->delete();

    $audit = HardwareAudit::where('hardware_id', $hardwareId)
        ->where('action', 'created')->firstOrFail();

    $this->withHeaders(['Authorization' => "Bearer $token"])
        ->postJson("/api/hardware/audits/{$audit->id}/restore-record")
        ->assertStatus(200)->assertJsonPath('success', true);

    // Exactly one row carries the restored id...
    $restored = Hardware::where('pc_name', 'DOUBLE_RESTORE')->first();
    expect($restored)->not->toBeNull();
    expect($restored->id)->toBe($hardwareId);
    expect(Hardware::where('pc_name', 'DOUBLE_RESTORE')->count())->toBe(1);

    // ...so the `exists` guard can finally see it and refuses the replay.
    $this->withHeaders(['Authorization' => "Bearer $token"])
        ->postJson("/api/hardware/audits/{$audit->id}/restore-record")
        ->assertStatus(422)
        ->assertJsonPath('message', 'This hardware record still exists — use rollback instead.');
});

it('restore-record source code contains pgsql sequence guard', function () {
    // Source-level assertion: the controller has the setval/pg_get_serial_sequence logic
    $controllerFile = file_get_contents(
        app_path('Http/Controllers/Api/HardwareAuditController.php')
    );

    expect($controllerFile)->toContain('pg_get_serial_sequence');
    expect($controllerFile)->toContain('setval');
    expect($controllerFile)->toContain('hardwares');
});

/**
 * Create a deleted hardware row and its `created` audit for the sequence clamp
 * tests (#2344 F8).
 *
 * @return array{hardwareId: int, audit: HardwareAudit}
 */
function makeSequenceRewindAudit(User $user, string $nCode): array
{
    $suffix = uniqid('rew-');
    $hardware = Hardware::create([
        'n_code' => $nCode,
        'pc_name' => 'SEQ_OLD_'.$suffix,
        'type' => 'pc',
        'mac' => 'seq-old-'.$suffix,
        'shutdown' => false,
        'mark' => false,
    ]);
    $hardwareId = (int) $hardware->id;
    $audit = HardwareAudit::where('hardware_id', $hardwareId)
        ->where('action', 'created')
        ->firstOrFail();
    $hardware->delete();

    return ['hardwareId' => $hardwareId, 'audit' => $audit];
}

/**
 * A real second database session that holds an uncommitted hardware INSERT
 * with a higher id than the row being restored (#2344 F8).
 */
function openSequenceRaceConnection(): PDO
{
    $config = config('database.connections.pgsql');

    return new PDO(
        sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $config['host'],
            $config['port'],
            $config['database'],
        ),
        (string) $config['username'],
        (string) $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

/**
 * @param  array{hardwareId: int, audit: HardwareAudit}  $fixture
 * @return array{issuedId: int, nextId: int}
 */
function runSequenceRestoreRace(array $fixture, string $nCode, callable $restore): array
{
    $pdo = openSequenceRaceConnection();
    $pdo->beginTransaction();
    $committed = false;
    $issuedId = 0;

    try {
        $statement = $pdo->prepare(
            "INSERT INTO hardwares (n_code, pc_name, type, created_at, updated_at)
             VALUES (?, 'SEQ_CONCURRENT_CREATE', 'pc', now(), now())
             RETURNING id"
        );
        $statement->execute([$nCode]);
        $issuedId = (int) $statement->fetchColumn();

        expect($issuedId)->toBeGreaterThan($fixture['hardwareId']);

        // Restore the OLD id while the competing create's higher id is
        // uncommitted and therefore invisible to MAX(id).
        $restore();

        $pdo->commit();
        $committed = true;

        // The competing create commits. The next auto-increment must never
        // reuse the already-issued id.
        $next = Hardware::create([
            'n_code' => $nCode,
            'pc_name' => 'SEQ_AFTER_'.$issuedId,
            'type' => 'laptop',
            'mac' => 'seq-after-'.$issuedId,
            'shutdown' => false,
            'mark' => false,
        ]);

        return ['issuedId' => $issuedId, 'nextId' => (int) $next->id];
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($committed) {
            $pdo->prepare('DELETE FROM hardwares WHERE id = ?')->execute([$issuedId]);
        }

        $pdo = null;
    }
}

it('API restore never rewinds the sequence below an uncommitted create id', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Sequence reset only applies to PostgreSQL.');
    }

    [$user, $nCode, , $token] = makeSequenceTestUser();
    $fixture = makeSequenceRewindAudit($user, $nCode);

    $result = runSequenceRestoreRace($fixture, $nCode, function () use ($fixture, $token): void {
        $this->withHeaders(['Authorization' => "Bearer $token"])
            ->postJson("/api/hardware/audits/{$fixture['audit']->id}/restore-record")
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    });

    expect($result['nextId'])->toBeGreaterThan($result['issuedId']);
});

it('Livewire restore never rewinds the sequence below an uncommitted create id', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Sequence reset only applies to PostgreSQL.');
    }

    [$user, $nCode] = makeSequenceTestUser();
    $fixture = makeSequenceRewindAudit($user, $nCode);

    $result = runSequenceRestoreRace($fixture, $nCode, function () use ($user, $fixture): void {
        $this->actingAs($user);
        Livewire::test('hardware.index')->call('restoreRecord', $fixture['audit']->id);
    });

    expect($result['nextId'])->toBeGreaterThan($result['issuedId']);
});
