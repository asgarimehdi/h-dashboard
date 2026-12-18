<?php

namespace Tests\Feature;

use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2380: restore/rollback parsing and the #1669 currency guard are field-aware.
 * Values are asserted in the database (per AGENTS.md), not component state.
 */
class HardwareAuditRestoreFieldAwareTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    /**
     * @return array{0: User, 1: string}
     */
    private function makeUserAndToken(): array
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);

        return [$user, 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    private function makeHardware(User $user, array $overrides = []): Hardware
    {
        return Hardware::create(array_merge([
            'n_code' => $user->n_code,
            'pc_name' => 'FIELD-AWARE-PC',
            'type' => 'pc',
            'mark' => false,
            'shutdown' => false,
        ], $overrides));
    }

    private function latestAudit(Hardware $hardware, string $action): HardwareAudit
    {
        return HardwareAudit::where('hardware_id', $hardware->id)
            ->where('action', $action)
            ->latest('id')
            ->firstOrFail();
    }

    private function apiRollback(Hardware $hardware, HardwareAudit $audit, string $field, string $token)
    {
        return $this->withHeaders(['Authorization' => $token])
            ->postJson("/api/hardware/{$hardware->id}/audits/{$audit->id}/rollback", [
                'field' => $field,
            ]);
    }

    public function test_api_restore_record_keeps_em_dash_pc_name_verbatim(): void
    {
        [$user, $token] = $this->makeUserAndToken();
        $hardware = $this->makeHardware($user, ['pc_name' => '—']);
        $originalId = $hardware->id;
        $hardware->delete();

        $audit = $this->latestAudit($hardware, 'created');

        $this->withHeaders(['Authorization' => $token])
            ->postJson("/api/hardware/audits/{$audit->id}/restore-record")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('hardwares', [
            'id' => $originalId,
            'pc_name' => '—',
        ]);
    }

    public function test_api_rollback_restores_json_like_comments_verbatim(): void
    {
        [$user, $token] = $this->makeUserAndToken();
        $hardware = $this->makeHardware($user, ['comments' => '["x"]']);
        $hardware->update(['comments' => 'plain']);

        $audit = $this->latestAudit($hardware, 'updated');

        $response = $this->apiRollback($hardware, $audit, 'comments', $token);

        $response->assertOk();
        $this->assertSame('["x"]', $response->json('data.restored_value'));
        $this->assertSame('["x"]', $hardware->fresh()->comments);
    }

    public function test_api_restore_record_keeps_json_like_comments_verbatim(): void
    {
        [$user, $token] = $this->makeUserAndToken();
        $hardware = $this->makeHardware($user, ['comments' => '["x"]']);
        $originalId = $hardware->id;
        $hardware->delete();

        $audit = $this->latestAudit($hardware, 'created');

        $this->withHeaders(['Authorization' => $token])
            ->postJson("/api/hardware/audits/{$audit->id}/restore-record")
            ->assertOk();

        $restored = Hardware::findOrFail($originalId);
        $this->assertSame('["x"]', $restored->comments);
    }

    public function test_api_rollback_keeps_persian_yes_as_string_on_string_field_and_boolean_on_mark(): void
    {
        [$user, $token] = $this->makeUserAndToken();
        $hardware = $this->makeHardware($user, ['type' => 'بله']);
        $hardware->update(['type' => 'pc']);

        $typeAudit = $this->latestAudit($hardware, 'updated');
        $response = $this->apiRollback($hardware, $typeAudit, 'type', $token);

        $response->assertOk();
        $this->assertSame('بله', $response->json('data.restored_value'));
        $this->assertSame('بله', $hardware->fresh()->type);

        // Boolean fields keep the Persian sentinel semantics.
        $hardware->update(['mark' => true]);
        $markAudit = $this->latestAudit($hardware, 'updated');
        $this->assertSame('بله', $markAudit->changes[0]['new']);

        $markResponse = $this->apiRollback($hardware, $markAudit, 'mark', $token);
        $markResponse->assertOk();
        $this->assertFalse($hardware->fresh()->mark);
    }

    public function test_api_restore_record_preserves_numeric_looking_strings(): void
    {
        [$user, $token] = $this->makeUserAndToken();
        $hardware = $this->makeHardware($user, [
            'ram' => '016',
            'port' => '1e3',
        ]);
        $originalId = $hardware->id;
        $hardware->delete();

        $audit = $this->latestAudit($hardware, 'created');

        $this->withHeaders(['Authorization' => $token])
            ->postJson("/api/hardware/audits/{$audit->id}/restore-record")
            ->assertOk();

        $restored = Hardware::findOrFail($originalId);
        $this->assertSame('016', $restored->ram);
        $this->assertSame('1e3', $restored->port);
    }

    public function test_api_rollback_preserves_numeric_looking_strings(): void
    {
        [$user, $token] = $this->makeUserAndToken();
        $hardware = $this->makeHardware($user, [
            'ram' => '016',
            'port' => '1e3',
        ]);
        $hardware->update(['ram' => '32', 'port' => '2e3']);

        $audit = $this->latestAudit($hardware, 'updated');

        $this->apiRollback($hardware, $audit, 'ram', $token)->assertOk();
        $this->apiRollback($hardware, $audit, 'port', $token)->assertOk();

        $fresh = $hardware->fresh();
        $this->assertSame('016', $fresh->ram);
        $this->assertSame('1e3', $fresh->port);
    }

    public function test_api_rollback_guard_treats_current_literal_em_dash_as_stale_for_nullable_new_dash(): void
    {
        [$user, $token] = $this->makeUserAndToken();
        $hardware = $this->makeHardware($user, ['cpu' => 'Intel i5']);

        // null becomes a display '—' in the audit row (legacy nullable meaning).
        $hardware->update(['cpu' => null]);
        $nullAudit = $this->latestAudit($hardware, 'updated');

        // Current column holds the literal string '—' instead.
        $hardware->update(['cpu' => '—']);
        $this->assertSame('—', $hardware->fresh()->cpu);

        $response = $this->apiRollback($hardware, $nullAudit, 'cpu', $token);

        $response->assertStatus(422)
            ->assertJsonPath('message', "Field 'cpu' has changed since this audit entry; rollback refused.");
        $this->assertSame('—', $hardware->fresh()->cpu);
        $this->assertDatabaseMissing('hardware_audits', [
            'hardware_id' => $hardware->id,
            'action' => 'rollback',
        ]);
    }

    public function test_api_rollback_guard_allows_legitimate_null_value_on_nullable_field(): void
    {
        [$user, $token] = $this->makeUserAndToken();
        $hardware = $this->makeHardware($user, ['cpu' => 'Intel i5']);
        $hardware->update(['cpu' => null]);

        $audit = $this->latestAudit($hardware, 'updated');

        $this->apiRollback($hardware, $audit, 'cpu', $token)->assertOk();

        $this->assertSame('Intel i5', $hardware->fresh()->cpu);
    }

    public function test_api_rollback_rejects_unparseable_date_with_422(): void
    {
        [$user, $token] = $this->makeUserAndToken();
        $hardware = $this->makeHardware($user, ['clean_at' => '2024-05-01']);

        $audit = HardwareAudit::create([
            'hardware_id' => $hardware->id,
            'user_id' => $user->id,
            'action' => 'updated',
            'changes' => [
                ['field' => 'clean_at', 'old' => 'not-a-date', 'new' => '2024-05-01'],
            ],
            'source' => 'web',
        ]);

        $this->apiRollback($hardware, $audit, 'clean_at', $token)->assertStatus(422);

        $this->assertSame('2024-05-01', $hardware->fresh()->clean_at?->toDateString());
        $this->assertDatabaseMissing('hardware_audits', [
            'hardware_id' => $hardware->id,
            'action' => 'rollback',
        ]);
    }

    public function test_api_rollback_restores_valid_date_string(): void
    {
        [$user, $token] = $this->makeUserAndToken();
        $hardware = $this->makeHardware($user, ['clean_at' => '2024-06-01']);

        $audit = HardwareAudit::create([
            'hardware_id' => $hardware->id,
            'user_id' => $user->id,
            'action' => 'updated',
            'changes' => [
                ['field' => 'clean_at', 'old' => '2024-05-01', 'new' => '2024-06-01'],
            ],
            'source' => 'web',
        ]);

        $this->apiRollback($hardware, $audit, 'clean_at', $token)->assertOk();

        $this->assertSame('2024-05-01', $hardware->fresh()->clean_at?->toDateString());
    }

    public function test_web_rollback_keeps_em_dash_pc_name_and_persian_yes_string(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);
        $hardware = $this->makeHardware($user, [
            'pc_name' => '—',
            'type' => 'بله',
        ]);
        $hardware->update(['pc_name' => 'OTHER', 'type' => 'pc']);
        $audit = $this->latestAudit($hardware, 'updated');

        Livewire::actingAs($user)->test('hardware.index')
            ->call('loadHistory', $hardware->id)
            ->call('rollbackHistoryField', $audit->id, 'pc_name')
            ->call('rollbackHistoryField', $audit->id, 'type');

        $fresh = $hardware->fresh();
        $this->assertSame('—', $fresh->pc_name);
        $this->assertSame('بله', $fresh->type);
    }
}
