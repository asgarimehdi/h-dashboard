<?php

namespace Tests\Feature;

use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Spatie\Permission\Models\Permission;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(HardwareAudit::class);

class HardwareAuditTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected $tId;

    protected $eId;

    protected $sId;

    protected $rId;

    protected $unit;

    protected $user;

    protected $hardware;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedLookupTables();
        Session::flush();

        $this->tId = DB::table('tahsils')->first()->id;
        $this->eId = DB::table('estekhdams')->first()->id;
        $this->sId = DB::table('semats')->first()->id;
        $this->rId = DB::table('radifs')->first()->id;

        $nCode = (string) fake()->unique()->numerify('##########');
        $this->unit = Unit::create(['name' => 'Test Unit']);
        Person::create([
            'n_code' => $nCode,
            'f_name' => 'Test',
            'l_name' => 'User',
            't_id' => $this->tId,
            'e_id' => $this->eId,
            's_id' => $this->sId,
            'r_id' => $this->rId,
            'u_id' => $this->unit->id,
        ]);
        $this->user = User::create([
            'n_code' => $nCode,
            'password' => Hash::make('password'),
        ]);
        $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
        // Ensure permission exists and give to user for rollback test
        Permission::firstOrCreate(['name' => 'manage_hardware']);
        $this->user->givePermissionTo('manage_hardware');
        Session::put('current_unit_id', $this->unit->id);

        $this->actingAs($this->user);

        $this->hardware = Hardware::create([
            'n_code' => $nCode,
            'pc_name' => 'TEST-PC-001',
            'type' => 'pc',
            'os' => 'Windows 11',
            'cpu' => 'Intel i5',
            'ram' => '8192',
            'hdd' => 'SSD 256GB',
        ]);
    }

    public function test_audit_endpoint_returns_history_for_new_hardware(): void
    {
        $token = $this->user->createToken('test')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->getJson("/api/hardware/{$this->hardware->id}/audits");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data',
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            ])
            ->assertJsonPath('meta.total', 1); // created event from observer

        $data = $response->json('data');
        $this->assertEquals(1, count($data));
        $this->assertEquals('created', $data[0]['action']);
        $this->assertEquals('web', $data[0]['source']);
    }

    public function test_history_alias_endpoint_works_backward_compat(): void
    {
        $token = $this->user->createToken('test')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->getJson("/api/hardware/{$this->hardware->id}/audits");

        $response->assertStatus(200)
            ->assertJsonPath('meta.total', 1);
    }

    public function test_audit_logs_created_action(): void
    {
        $this->assertDatabaseHas('hardware_audits', [
            'hardware_id' => $this->hardware->id,
            'action' => 'created',
            'user_id' => $this->user->id,
        ]);

        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'created')
            ->first();

        $this->assertNotNull($audit);
        $this->assertNotNull($audit->changes);
        $this->assertEquals('created', $audit->action);
    }

    public function test_audit_logs_updated_action_with_field_diff(): void
    {
        $originalCpu = $this->hardware->cpu;
        $this->hardware->update(['cpu' => 'Intel i7', 'ram' => '16384']);

        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->first();

        $this->assertNotNull($audit);
        $this->assertEquals('updated', $audit->action);

        $changes = $audit->changes;
        $this->assertIsArray($changes);

        $cpuChange = collect($changes)->firstWhere('field', 'cpu');
        $this->assertNotNull($cpuChange);
        $this->assertEquals($originalCpu, $cpuChange['old']);
        $this->assertEquals('Intel i7', $cpuChange['new']);

        $ramChange = collect($changes)->firstWhere('field', 'ram');
        $this->assertNotNull($ramChange);
        $this->assertEquals('8192', $ramChange['old']);
        $this->assertEquals('16384', $ramChange['new']);
    }

    public function test_audit_logs_deleted_action(): void
    {
        $hardwareId = $this->hardware->id;
        $this->hardware->delete();

        $this->assertDatabaseHas('hardware_audits', [
            'hardware_id' => $hardwareId,
            'action' => 'deleted',
            'user_id' => $this->user->id,
        ]);
    }

    public function test_audit_api_respects_organizational_scope(): void
    {
        $otherUnit = Unit::create(['name' => 'Other Unit']);
        $otherNCode = (string) fake()->unique()->numerify('##########');

        Person::create([
            'n_code' => $otherNCode,
            'f_name' => 'Other',
            'l_name' => 'User',
            't_id' => $this->tId,
            'e_id' => $this->eId,
            's_id' => $this->sId,
            'r_id' => $this->rId,
            'u_id' => $otherUnit->id,
        ]);
        $otherUser = User::create([
            'n_code' => $otherNCode,
            'password' => Hash::make('password'),
        ]);
        $otherUser->units()->attach($otherUnit->id, ['role' => 'staff', 'is_primary' => true]);

        $otherHardware = Hardware::create([
            'n_code' => $otherNCode,
            'pc_name' => 'OTHER-PC',
            'type' => 'laptop',
        ]);

        $token = $this->user->createToken('test')->plainTextToken;
        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->getJson("/api/hardware/{$otherHardware->id}/audits");

        // API audit: out-of-scope reads answer 404, not 403.
        $response->assertNotFound();
    }

    public function test_audit_api_filters_by_action(): void
    {
        $token = $this->user->createToken('test')->plainTextToken;

        $this->hardware->update(['cpu' => 'Intel i7']);
        $this->hardware->update(['ram' => '16384']);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->getJson("/api/hardware/{$this->hardware->id}/audits?action=created");

        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertEquals(1, count($data));
        $this->assertEquals('created', $data[0]['action']);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->getJson("/api/hardware/{$this->hardware->id}/audits?action=updated");

        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertEquals(2, count($data));
        foreach ($data as $entry) {
            $this->assertEquals('updated', $entry['action']);
        }
    }

    public function test_audit_api_pagination(): void
    {
        $token = $this->user->createToken('test')->plainTextToken;

        for ($i = 0; $i < 5; $i++) {
            $this->hardware->update(['comments' => "Update {$i}"]);
        }

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->getJson("/api/hardware/{$this->hardware->id}/audits?per_page=3");

        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertEquals(3, count($data));
        $this->assertEquals(6, $response->json('meta.total')); // 1 created + 5 updated
        $this->assertEquals(1, $response->json('meta.current_page'));

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->getJson("/api/hardware/{$this->hardware->id}/audits?per_page=3&page=2");

        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertEquals(3, count($data));
        $this->assertEquals(2, $response->json('meta.current_page'));
    }

    public function test_bulk_mark_logs_audit(): void
    {
        $token = $this->user->createToken('test')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->postJson('/api/hardware/bulk-mark', [
            'ids' => [$this->hardware->id],
            'mark' => true,
        ]);

        $response->assertStatus(200);

        $this->assertDatabaseHas('hardware_audits', [
            'hardware_id' => $this->hardware->id,
            'action' => 'bulk_mark',
            'user_id' => $this->user->id,
            'source' => 'bulk',
        ]);
    }

    public function test_rollback_endpoint_restores_field_and_logs(): void
    {
        $token = $this->user->createToken('test')->plainTextToken;

        $this->hardware->update(['cpu' => 'Intel i7']);

        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->first();

        $this->assertNotNull($audit);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->postJson("/api/hardware/{$this->hardware->id}/audits/{$audit->id}/rollback", [
            'field' => 'cpu',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true);

        // Hardware cpu restored to original
        $this->assertDatabaseHas('hardwares', [
            'id' => $this->hardware->id,
            'cpu' => 'Intel i5',
        ]);

        // A new rollback audit entry created
        $this->assertDatabaseHas('hardware_audits', [
            'hardware_id' => $this->hardware->id,
            'action' => 'rollback',
            'user_id' => $this->user->id,
        ]);
    }

    public function test_audit_includes_user_info(): void
    {
        $this->hardware->update(['cpu' => 'Intel i9']);

        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->with('user')
            ->first();

        $this->assertNotNull($audit->user);
        $this->assertEquals($this->user->id, $audit->user->id);
        $this->assertEquals($this->user->n_code, $audit->user->n_code);
    }
}
