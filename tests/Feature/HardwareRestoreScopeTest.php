<?php

use App\Http\Controllers\Api\HardwareAuditController;
use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Observers\HardwareAuditObserver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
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

function makeScopeTestUser(): array
{
    $unit = Unit::create(['name' => 'Scope Test Unit']);
    $tId = DB::table('tahsils')->first()->id;
    $eId = DB::table('estekhdams')->first()->id;
    $sId = DB::table('semats')->first()->id;
    $rId = DB::table('radifs')->first()->id;
    $nCode = (string) fake()->unique()->numerify('##########');
    Person::create([
        'n_code' => $nCode, 'f_name' => 'Scope', 'l_name' => 'User',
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

it('restore denied when audit changes has no n_code', function () {
    [$user, , $unit, $token] = makeScopeTestUser();

    // Insert an audit directly — bypass observer so we can craft missing n_code
    $auditId = DB::table('hardware_audits')->insertGetId([
        'hardware_id' => 999901,
        'user_id' => $user->id,
        'action' => 'created',
        'changes' => json_encode([
            ['field' => 'pc_name', 'old' => null, 'new' => 'NO_NCODE_PC'],
            ['field' => 'type', 'old' => null, 'new' => 'pc'],
            // no n_code field
        ]),
        'source' => 'web',
        'ip_address' => '127.0.0.1',
        'user_agent' => 'test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $response = $this->withHeaders(['Authorization' => "Bearer $token"])
        ->postJson("/api/hardware/audits/{$auditId}/restore-record");

    $response->assertStatus(403)
        ->assertJsonPath('message', 'Hardware record not accessible.');
});

it('restore denied when audit changes is null', function () {
    [$user, , , $token] = makeScopeTestUser();

    $auditId = DB::table('hardware_audits')->insertGetId([
        'hardware_id' => 999902,
        'user_id' => $user->id,
        'action' => 'created',
        'changes' => null,
        'source' => 'web',
        'ip_address' => '127.0.0.1',
        'user_agent' => 'test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $response = $this->withHeaders(['Authorization' => "Bearer $token"])
        ->postJson("/api/hardware/audits/{$auditId}/restore-record");

    // The 422 guard catches null changes before scope check
    $response->assertStatus(422)
        ->assertJsonPath('message', 'No change data in audit to restore from.');
});

it('restore denied when audit n_code points to out-of-scope unit', function () {
    [$user, , , $token] = makeScopeTestUser();

    // Create a person in a DIFFERENT unit
    $otherUnit = Unit::create(['name' => 'Other Unit']);
    $tId = DB::table('tahsils')->first()->id;
    $eId = DB::table('estekhdams')->first()->id;
    $sId = DB::table('semats')->first()->id;
    $rId = DB::table('radifs')->first()->id;
    $outOfScopeNCode = (string) fake()->unique()->numerify('##########');
    Person::create([
        'n_code' => $outOfScopeNCode, 'f_name' => 'Out', 'l_name' => 'Scope',
        't_id' => $tId, 'e_id' => $eId, 's_id' => $sId, 'r_id' => $rId,
        'u_id' => $otherUnit->id,
    ]);

    // Create a hardware in the OTHER unit, delete it, then try to restore
    $hw = Hardware::create([
        'n_code' => $outOfScopeNCode, 'pc_name' => 'OTHER_HW', 'type' => 'laptop',
        'mac' => 'out-of-scope-mac', 'shutdown' => false, 'mark' => false,
    ]);
    $hw->delete();

    $audit = HardwareAudit::where('hardware_id', $hw->id)
        ->where('action', 'created')->firstOrFail();

    $response = $this->withHeaders(['Authorization' => "Bearer $token"])
        ->postJson("/api/hardware/audits/{$audit->id}/restore-record");

    $response->assertStatus(403)
        ->assertJsonPath('message', 'Hardware record not accessible.');
});

it('restore succeeds when audit n_code is in-scope', function () {
    [$user, $nCode, , $token] = makeScopeTestUser();

    $hw = Hardware::create([
        'n_code' => $nCode, 'pc_name' => 'INSOPE_HW', 'type' => 'pc',
        'mac' => 'in-scope-mac', 'shutdown' => false, 'mark' => false,
    ]);
    $hw->delete();

    $audit = HardwareAudit::where('hardware_id', $hw->id)
        ->where('action', 'created')->firstOrFail();

    $response = $this->withHeaders(['Authorization' => "Bearer $token"])
        ->postJson("/api/hardware/audits/{$audit->id}/restore-record");

    $response->assertStatus(200)->assertJsonPath('success', true);
    // The restore reuses the audit's original primary key (#888): Hardware::create()
    // dropped `id` because it is not in $fillable, which left the `exists` guard
    // blind and let a second restore of the same audit create a duplicate row.
    $restored = Hardware::where('pc_name', 'INSOPE_HW')->first();
    expect($restored)->not->toBeNull();
    expect($restored->id)->toBe($audit->hardware_id);
    $this->assertDatabaseHas('hardwares', ['pc_name' => 'INSOPE_HW', 'n_code' => $nCode]);
});

it('restore still checks exists guard when hardware row still exists', function () {
    [$user, $nCode, , $token] = makeScopeTestUser();

    $hw = Hardware::create([
        'n_code' => $nCode, 'pc_name' => 'EXISTS_PC', 'type' => 'pc',
        'mac' => 'exists-mac', 'shutdown' => false, 'mark' => false,
    ]);

    $audit = HardwareAudit::where('hardware_id', $hw->id)
        ->where('action', 'created')->firstOrFail();

    $response = $this->withHeaders(['Authorization' => "Bearer $token"])
        ->postJson("/api/hardware/audits/{$audit->id}/restore-record");

    $response->assertStatus(422)
        ->assertJsonPath('message', 'This hardware record still exists — use rollback instead.');
});

// ── #2473: restore must resolve the FINAL owner and final values ──────

function makeRestore2473Manager(string $name): array
{
    $unit = Unit::create(['name' => $name]);
    $tId = DB::table('tahsils')->first()->id;
    $eId = DB::table('estekhdams')->first()->id;
    $sId = DB::table('semats')->first()->id;
    $rId = DB::table('radifs')->first()->id;
    $nCode = (string) fake()->unique()->numerify('##########');
    $person = Person::create([
        'n_code' => $nCode, 'f_name' => $name, 'l_name' => 'Manager',
        't_id' => $tId, 'e_id' => $eId, 's_id' => $sId, 'r_id' => $rId,
        'u_id' => $unit->id,
    ]);
    $user = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
    Permission::firstOrCreate(['name' => 'manage_hardware']);
    $user->givePermissionTo('manage_hardware');
    $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);
    $token = $user->createToken('test')->plainTextToken;

    return ['unit' => $unit, 'person' => $person, 'user' => $user, 'n_code' => $nCode, 'token' => $token];
}

function restore2473Hardware(string $nCode, array $overrides = []): Hardware
{
    return Hardware::create(array_merge([
        'n_code' => $nCode,
        'pc_name' => 'RESTORE-2473-PC',
        'type' => 'pc',
        'cpu' => 'Old CPU',
        'mac' => 'restore-2473-mac',
        'shutdown' => false,
        'mark' => false,
    ], $overrides));
}

it('restores FINAL owner and values after transfer edit and single delete', function () {
    $u1 = makeRestore2473Manager('Restore Unit One');
    $u2 = makeRestore2473Manager('Restore Unit Two');

    $hw = restore2473Hardware($u1['n_code']);
    $originalId = $hw->id;
    $hw->update(['pc_name' => 'EDITED-2473', 'cpu' => 'New CPU']);
    $hw->update(['n_code' => $u2['n_code']]);
    $hw->delete();

    $created = HardwareAudit::where('hardware_id', $originalId)
        ->where('action', 'created')->firstOrFail();

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$u1['token']}"])
        ->postJson("/api/hardware/audits/{$created->id}/restore-record")
        ->assertStatus(403)
        ->assertJsonPath('message', 'Hardware record not accessible.');
    $this->assertDatabaseMissing('hardwares', ['id' => $originalId]);

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$u2['token']}"])
        ->postJson("/api/hardware/audits/{$created->id}/restore-record")
        ->assertOk()
        ->assertJsonPath('success', true);

    $restored = Hardware::findOrFail($originalId);
    expect($restored->n_code)->toBe($u2['n_code'])
        ->and($restored->pc_name)->toBe('EDITED-2473')
        ->and($restored->cpu)->toBe('New CPU');
});

it('restores FINAL owner and values after transfer edit and bulk delete', function () {
    $u1 = makeRestore2473Manager('Bulk Restore Unit One');
    $u2 = makeRestore2473Manager('Bulk Restore Unit Two');

    $hw = restore2473Hardware($u1['n_code']);
    $originalId = $hw->id;
    $hw->update(['pc_name' => 'BULK-EDITED-2473', 'cpu' => 'Bulk CPU']);
    $hw->update(['n_code' => $u2['n_code']]);

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$u2['token']}"])
        ->postJson('/api/hardware/bulk-delete', ['ids' => [$originalId]])
        ->assertOk();

    $created = HardwareAudit::where('hardware_id', $originalId)
        ->where('action', 'created')->firstOrFail();

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$u1['token']}"])
        ->postJson("/api/hardware/audits/{$created->id}/restore-record")
        ->assertStatus(403)
        ->assertJsonPath('message', 'Hardware record not accessible.');
    $this->assertDatabaseMissing('hardwares', ['id' => $originalId]);

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$u2['token']}"])
        ->postJson("/api/hardware/audits/{$created->id}/restore-record")
        ->assertOk();

    $restored = Hardware::findOrFail($originalId);
    expect($restored->n_code)->toBe($u2['n_code'])
        ->and($restored->pc_name)->toBe('BULK-EDITED-2473')
        ->and($restored->cpu)->toBe('Bulk CPU');
});

it('restores legacy deleted hardware by reconstructing the audit chain', function () {
    $u1 = makeRestore2473Manager('Legacy Unit One');
    $u2 = makeRestore2473Manager('Legacy Unit Two');

    $hw = restore2473Hardware($u1['n_code']);
    $originalId = $hw->id;
    $hw->update(['pc_name' => 'LEGACY-FINAL-2473', 'cpu' => 'Legacy Final CPU']);
    $hw->update(['n_code' => $u2['n_code']]);
    $hw->delete();

    // Simulate a deletion audit written before single-delete snapshots existed.
    DB::table('hardware_audits')
        ->where('hardware_id', $originalId)
        ->where('action', 'deleted')
        ->update(['changes' => null]);

    $created = HardwareAudit::where('hardware_id', $originalId)
        ->where('action', 'created')->firstOrFail();

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$u1['token']}"])
        ->postJson("/api/hardware/audits/{$created->id}/restore-record")
        ->assertStatus(403)
        ->assertJsonPath('message', 'Hardware record not accessible.');
    $this->assertDatabaseMissing('hardwares', ['id' => $originalId]);

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$u2['token']}"])
        ->postJson("/api/hardware/audits/{$created->id}/restore-record")
        ->assertOk();

    $restored = Hardware::findOrFail($originalId);
    expect($restored->n_code)->toBe($u2['n_code'])
        ->and($restored->pc_name)->toBe('LEGACY-FINAL-2473')
        ->and($restored->cpu)->toBe('Legacy Final CPU');
});

it('allows legacy deletion with no intermediate audits from creation state', function () {
    $manager = makeRestore2473Manager('Legacy Plain Unit');

    $hw = restore2473Hardware($manager['n_code'], ['pc_name' => 'LEGACY-PLAIN-2473']);
    $originalId = $hw->id;
    $hw->delete();

    DB::table('hardware_audits')
        ->where('hardware_id', $originalId)
        ->where('action', 'deleted')
        ->update(['changes' => null]);

    $created = HardwareAudit::where('hardware_id', $originalId)
        ->where('action', 'created')->firstOrFail();

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$manager['token']}"])
        ->postJson("/api/hardware/audits/{$created->id}/restore-record")
        ->assertOk();

    $restored = Hardware::findOrFail($originalId);
    expect($restored->n_code)->toBe($manager['n_code'])
        ->and($restored->pc_name)->toBe('LEGACY-PLAIN-2473');
});

it('fails closed when a legacy chain contains an unparseable field value', function () {
    $manager = makeRestore2473Manager('Corrupt Chain Unit');

    $hw = restore2473Hardware($manager['n_code'], [
        'pc_name' => 'CORRUPT-CHAIN-2473',
        'clean_at' => '2024-05-01',
    ]);
    $originalId = $hw->id;

    DB::table('hardware_audits')->insert([
        'hardware_id' => $originalId,
        'user_id' => $manager['user']->id,
        'action' => 'updated',
        'changes' => json_encode([
            ['field' => 'clean_at', 'old' => '2024-05-01', 'new' => 'not-a-date'],
        ]),
        'source' => 'web',
        'ip_address' => '127.0.0.1',
        'user_agent' => 'test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $hw->delete();
    DB::table('hardware_audits')
        ->where('hardware_id', $originalId)
        ->where('action', 'deleted')
        ->update(['changes' => null]);

    $created = HardwareAudit::where('hardware_id', $originalId)
        ->where('action', 'created')->firstOrFail();

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$manager['token']}"])
        ->postJson("/api/hardware/audits/{$created->id}/restore-record")
        ->assertStatus(422)
        ->assertJsonPath('message', "The stored value for field 'clean_at' cannot be restored.");
    $this->assertDatabaseMissing('hardwares', ['id' => $originalId]);
});

it('rejects a stale created audit after a restore and delete cycle', function () {
    $manager = makeRestore2473Manager('Cycle Unit');

    $hw = restore2473Hardware($manager['n_code'], ['pc_name' => 'CYCLE-2473']);
    $originalId = $hw->id;
    $hw->delete();
    $created1 = HardwareAudit::where('hardware_id', $originalId)
        ->where('action', 'created')->orderBy('id')->firstOrFail();

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$manager['token']}"])
        ->postJson("/api/hardware/audits/{$created1->id}/restore-record")
        ->assertOk();

    Hardware::findOrFail($originalId)->update(['pc_name' => 'CYCLE-2473-V2']);
    Hardware::findOrFail($originalId)->delete();

    $created2 = HardwareAudit::where('hardware_id', $originalId)
        ->where('action', 'created')->orderByDesc('id')->firstOrFail();
    expect($created2->id)->not->toBe($created1->id);

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$manager['token']}"])
        ->postJson("/api/hardware/audits/{$created1->id}/restore-record")
        ->assertStatus(422);
    $this->assertDatabaseMissing('hardwares', ['id' => $originalId]);

    $this->actingAs($manager['user']);
    Session::put('current_unit_id', $manager['unit']->id);
    $component = Livewire::test('hardware.index')->call('loadDeletedHardware');
    $rows = $component->get('trashRows');
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['id'])->toBe($created2->id)
        ->and(collect($rows[0]['changes'])->firstWhere('field', 'pc_name')['new'])->toBe('CYCLE-2473-V2');

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$manager['token']}"])
        ->postJson("/api/hardware/audits/{$created2->id}/restore-record")
        ->assertOk();
    expect(Hardware::findOrFail($originalId)->pc_name)->toBe('CYCLE-2473-V2');
});

it('rejects restore and hides from trash when the last deletion is force_deleted', function () {
    $manager = makeRestore2473Manager('Force Deleted Unit');

    $hw = restore2473Hardware($manager['n_code'], ['pc_name' => 'FORCE-GONE-2473']);
    $originalId = $hw->id;
    $hw->delete();

    $this->actingAs($manager['user']);
    app(HardwareAuditObserver::class)->forceDeleted($hw);

    $created = HardwareAudit::where('hardware_id', $originalId)
        ->where('action', 'created')->firstOrFail();

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$manager['token']}"])
        ->postJson("/api/hardware/audits/{$created->id}/restore-record")
        ->assertStatus(422);
    $this->assertDatabaseMissing('hardwares', ['id' => $originalId]);

    Session::put('current_unit_id', $manager['unit']->id);
    Livewire::test('hardware.index')
        ->call('loadDeletedHardware')
        ->assertSet('trashRows', [])
        ->assertDontSee('FORCE-GONE-2473');
});

it('denies restore with 403 when the final owner person is gone', function () {
    $u1 = makeRestore2473Manager('Gone Owner Unit One');
    $u2 = makeRestore2473Manager('Gone Owner Unit Two');
    $owner = Person::factory()->create(['u_id' => $u2['unit']->id]);

    $hw = restore2473Hardware($u1['n_code']);
    $originalId = $hw->id;
    $hw->update(['n_code' => $owner->n_code]);
    $hw->delete();

    $owner->delete();

    $created = HardwareAudit::where('hardware_id', $originalId)
        ->where('action', 'created')->firstOrFail();

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$u2['token']}"])
        ->postJson("/api/hardware/audits/{$created->id}/restore-record")
        ->assertStatus(403)
        ->assertJsonPath('message', 'Hardware record not accessible.');
    $this->assertDatabaseMissing('hardwares', ['id' => $originalId]);
});

it('denies restore with 403 when the final owner person has no unit', function () {
    $u1 = makeRestore2473Manager('No Unit Owner One');
    $u2 = makeRestore2473Manager('No Unit Owner Two');
    $owner = Person::factory()->create(['u_id' => $u2['unit']->id]);

    $hw = restore2473Hardware($u1['n_code']);
    $originalId = $hw->id;
    $hw->update(['n_code' => $owner->n_code]);
    $hw->delete();

    $owner->update(['u_id' => null]);

    $created = HardwareAudit::where('hardware_id', $originalId)
        ->where('action', 'created')->firstOrFail();

    Auth::forgetGuards();
    $this->withHeaders(['Authorization' => "Bearer {$u2['token']}"])
        ->postJson("/api/hardware/audits/{$created->id}/restore-record")
        ->assertStatus(403)
        ->assertJsonPath('message', 'Hardware record not accessible.');
    $this->assertDatabaseMissing('hardwares', ['id' => $originalId]);
});
