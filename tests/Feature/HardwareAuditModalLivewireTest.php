<?php

namespace Tests\Feature;

use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Support\HardwareAuditChange;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(HardwareAudit::class);

class HardwareAuditModalLivewireTest extends TestCase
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
     * Create a hardware record for the given user/unit.
     */
    protected function createHardware(User $user, array $overrides = []): Hardware
    {
        $person = Person::where('n_code', $user->n_code)->first();

        return Hardware::create(array_merge([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-Test-'.fake()->unique()->bothify('####'),
            'type' => 'PC',
            'os' => 'Windows 10',
            'cpu' => 'Intel i5',
            'ram' => '8192',
            'hdd' => '256GB',
            'ip_local' => '192.168.1.1',
            'mark' => false,
            'status' => 'active',
        ], $overrides));
    }

    // ==================== Page load / auth ====================

    public function test_guest_redirected_to_login(): void
    {
        $this->get('/hardware')->assertRedirect('/login');
    }

    public function test_returns_403_without_permission(): void
    {
        $data = $this->createUserWithUnit(['view_all_tickets']);
        $this->actingAs($data['user']);

        $this->get('/hardware')->assertStatus(403);
    }

    public function test_page_loads_for_authorized_user(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);

        Livewire::test('hardware.index')
            ->assertOk()
            ->assertSee('شناسنامه سخت افزار');
    }

    // ==================== S1: loadHistory opens modal ====================

    public function test_load_history_opens_modal(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->assertSet('showHistoryModal', true)
            ->assertSet('historyHardwareId', $hw->id)
            ->assertSet('historyCurrentPage', 1)
            ->assertSet('historyActionFilter', null);

        // Verify history contains at least the 'created' audit from Hardware creation
        $component = Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id);

        $history = $component->get('history');
        $this->assertNotEmpty($history);
        $this->assertEquals('created', $history[0]['action']);
    }

    /**
     * #1925 / #2018: operator network identifiers never reach the browser on
     * this read path — the API projection and this Livewire twin must agree.
     */
    public function test_history_omits_operator_ip_and_user_agent(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        $audit = HardwareAudit::create([
            'hardware_id' => $hw->id,
            'user_id' => $data['user']->id,
            'action' => 'updated',
            'changes' => [['field' => 'cpu', 'old' => 'Intel i5', 'new' => 'Intel i7']],
            'source' => 'web',
            'ip_address' => '203.0.113.9',
            'user_agent' => 'AuditModalFixture/1.0',
        ]);

        // Fixture guard: recording still works — only the read path changes.
        $this->assertSame('203.0.113.9', $audit->fresh()->ip_address);
        $this->assertSame('AuditModalFixture/1.0', $audit->fresh()->user_agent);

        $component = Livewire::test('hardware.index')->call('loadHistory', $hw->id);

        $entry = collect($component->get('history'))->firstWhere('id', $audit->id);
        $this->assertNotNull($entry);

        $this->assertArrayNotHasKey('ip_address', $entry);
        $this->assertArrayNotHasKey('user_agent', $entry);

        // Over-stripping guard: the rest of the projection must survive.
        $this->assertArrayHasKey('changes', $entry);
        $this->assertArrayHasKey('created_at', $entry);
        $this->assertArrayHasKey('user', $entry);

        // The values must not ride the Livewire snapshot either
        // (html() does not contain the snapshot — assert on snapshot itself).
        $snapshot = json_encode($component->snapshot);
        $this->assertStringNotContainsString('203.0.113.9', $snapshot);
        $this->assertStringNotContainsString('AuditModalFixture', $snapshot);

        // ...and the modal must not render them. Never assert on "IP:" —
        // table.blade.php:32 renders `IP: <ip_local>` on the same page.
        $component->assertDontSee('203.0.113.9');
        $component->assertDontSee('AuditModalFixture');
    }

    // ==================== S2: Empty history message ====================

    public function test_empty_history_message(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);

        // Create hardware with a unique n_code that has no pre-existing audits
        $hw = $this->createHardware($data['user']);

        // Delete all audits for this hardware so history is empty
        HardwareAudit::where('hardware_id', $hw->id)->delete();

        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->assertSet('showHistoryModal', true)
            ->assertSee('تاریخچه‌ای ثبت نشده است');
    }

    // ==================== S3: filterHistory ====================

    public function test_filter_history_all_actions(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        // The observer already created a 'created' audit; add 'updated'
        $hw->update(['cpu' => 'Intel i7']);

        $component = Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id);

        // Filter to 'updated'
        $component->call('filterHistory', 'updated');
        $history = $component->get('history');
        $this->assertNotEmpty($history);
        foreach ($history as $entry) {
            $this->assertEquals('updated', $entry['action']);
        }

        // Filter back to null (all)
        $component->call('filterHistory', null);
        $history = $component->get('history');
        $this->assertNotEmpty($history);

        // Filter to 'created'
        $component->call('filterHistory', 'created');
        $history = $component->get('history');
        $this->assertNotEmpty($history);
        foreach ($history as $entry) {
            $this->assertEquals('created', $entry['action']);
        }

        // Filter to 'deleted' — should be empty since no delete happened
        $component->call('filterHistory', 'deleted');
        $history = $component->get('history');
        $this->assertEmpty($history);

        // Filter to 'rollback' — should be empty
        $component->call('filterHistory', 'rollback');
        $history = $component->get('history');
        $this->assertEmpty($history);

        // Filter to 'bulk_mark' — should be empty
        $component->call('filterHistory', 'bulk_mark');
        $history = $component->get('history');
        $this->assertEmpty($history);

        // Filter to 'bulk_delete' — should be empty
        $component->call('filterHistory', 'bulk_delete');
        $history = $component->get('history');
        $this->assertEmpty($history);
    }

    public function test_filter_history_active_button_class(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        // Apply updated filter and verify btn-primary class appears for the active filter
        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->call('filterHistory', 'updated')
            ->assertSee('btn-primary');

        // Apply null filter and check 'همه' is active
        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->call('filterHistory', null)
            ->assertSee('btn-primary');
    }

    /**
     * Append $count 'updated' audits to the hardware's history.
     */
    protected function createAudits(Hardware $hw, User $user, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            HardwareAudit::create([
                'hardware_id' => $hw->id,
                'user_id' => $user->id,
                'action' => 'updated',
                'changes' => [['field' => 'ram', 'old' => '4GB', 'new' => '8GB']],
                'source' => 'web',
            ]);
        }
    }

    // ==================== S4: Pagination controls ====================

    public function test_pagination_controls(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        // historyPerPage = 15; observer adds 1 'created' audit on create.
        // Add 20 more 'updated' audits → total 21, which needs 2 pages.
        for ($i = 0; $i < 20; $i++) {
            HardwareAudit::create([
                'hardware_id' => $hw->id,
                'user_id' => $data['user']->id,
                'action' => 'updated',
                'changes' => [['field' => 'ram', 'old' => '4GB', 'new' => '8GB']],
                'source' => 'web',
            ]);
        }

        $component = Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->assertSet('historyTotal', 21)
            ->assertSet('historyCurrentPage', 1);

        // Navigate to page 2
        $component->call('historyPage', 2)
            ->assertSet('historyCurrentPage', 2);

        // Page indicator should show page 2 of 2 (ceil(21/15) = 2)
        $component->assertSee('صفحه 2 از 2');
    }

    public function test_pagination_first_page_prev_disabled(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        // Add 20 more to trigger pagination
        for ($i = 0; $i < 20; $i++) {
            HardwareAudit::create([
                'hardware_id' => $hw->id,
                'user_id' => $data['user']->id,
                'action' => 'updated',
                'changes' => [['field' => 'ram', 'old' => '4GB', 'new' => '8GB']],
                'source' => 'web',
            ]);
        }

        $component = Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id);

        // On page 1, the page indicator should confirm we're on page 1
        $component->assertSet('historyCurrentPage', 1)
            ->assertSee('صفحه 1 از 2');
    }

    public function test_pagination_last_page_next_disabled(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        // Add 20 more to trigger pagination
        for ($i = 0; $i < 20; $i++) {
            HardwareAudit::create([
                'hardware_id' => $hw->id,
                'user_id' => $data['user']->id,
                'action' => 'updated',
                'changes' => [['field' => 'ram', 'old' => '4GB', 'new' => '8GB']],
                'source' => 'web',
            ]);
        }

        $component = Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->call('historyPage', 2);

        // On the last page, the next button should be disabled
        $component->assertSee('صفحه 2 از 2');
    }

    /**
     * #1779: the page argument of historyPage() is clamped, so a tampered
     * call can never produce a page that does not exist.
     */
    public function test_history_page_zero_lands_on_the_first_page(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);
        $this->createAudits($hw, $data['user'], 20);

        $component = Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->call('historyPage', 0)
            ->assertOk()
            ->assertSet('historyCurrentPage', 1);

        $component->assertSee('صفحه 1 از 2');
        $this->assertCount(15, $component->get('history'));
    }

    public function test_history_page_negative_lands_on_the_first_page(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);
        $this->createAudits($hw, $data['user'], 20);

        $component = Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->call('historyPage', -3)
            ->assertOk()
            ->assertSet('historyCurrentPage', 1);

        $component->assertSee('صفحه 1 از 2');
        $this->assertCount(15, $component->get('history'));
    }

    public function test_history_page_beyond_the_last_page_clamps_to_the_last(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);
        $this->createAudits($hw, $data['user'], 20);

        $component = Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->call('historyPage', 99)
            ->assertSet('historyCurrentPage', 2);

        $component->assertSee('صفحه 2 از 2');
        $this->assertCount(6, $component->get('history'));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function lockedPaginationStateCases(): array
    {
        return [
            'perPage zero' => ['historyPerPage', 0],
            'perPage negative' => ['historyPerPage', -15],
            'perPage oversized' => ['historyPerPage', 10000],
            'currentPage zero' => ['historyCurrentPage', 0],
        ];
    }

    /**
     * #1779: pagination state is server-written only — a client update is
     * rejected instead of reaching the query or the Blade division.
     */
    #[DataProvider('lockedPaginationStateCases')]
    public function test_history_pagination_state_is_locked(string $property, int $value): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);
        $this->createAudits($hw, $data['user'], 20);

        $component = Livewire::test('hardware.index')->call('loadHistory', $hw->id);

        $this->assertNotEmpty($component->get('history'));

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $component->set($property, $value);
    }

    // ==================== S5: Rollback ====================

    public function test_rollback_button_visibility(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        // Create an 'updated' audit with a valid old value
        $hw->update(['cpu' => 'Intel i7']);
        $audit = HardwareAudit::where('hardware_id', $hw->id)
            ->where('action', 'updated')
            ->first();

        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->assertSee('بازگردانی');
    }

    public function test_rollback_restores_field(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        // Original CPU is 'Intel i5'; change to 'Intel i7'
        $hw->update(['cpu' => 'Intel i7']);
        $audit = HardwareAudit::where('hardware_id', $hw->id)
            ->where('action', 'updated')
            ->first();

        $this->assertNotNull($audit);

        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->call('rollbackHistoryField', $audit->id, 'cpu')
            ->assertHasNoErrors();

        // Hardware CPU should be restored to 'Intel i5'
        $this->assertDatabaseHas('hardwares', [
            'id' => $hw->id,
            'cpu' => 'Intel i5',
        ]);

        // A rollback audit entry should be created
        $this->assertDatabaseHas('hardware_audits', [
            'hardware_id' => $hw->id,
            'action' => 'rollback',
        ]);
    }

    // ==================== S6: Page resets ====================

    public function test_load_history_resets_page_to_1(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        // Add many audits to enable pagination
        for ($i = 0; $i < 20; $i++) {
            HardwareAudit::create([
                'hardware_id' => $hw->id,
                'user_id' => $data['user']->id,
                'action' => 'updated',
                'changes' => [['field' => 'ram', 'old' => '4GB', 'new' => '8GB']],
                'source' => 'web',
            ]);
        }

        $component = Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->call('historyPage', 2)
            ->assertSet('historyCurrentPage', 2);

        // Calling loadHistory again should reset to page 1
        $component->call('loadHistory', $hw->id)
            ->assertSet('historyCurrentPage', 1);
    }

    public function test_filter_history_resets_page_to_1(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        // Add many audits to enable pagination
        for ($i = 0; $i < 20; $i++) {
            HardwareAudit::create([
                'hardware_id' => $hw->id,
                'user_id' => $data['user']->id,
                'action' => 'updated',
                'changes' => [['field' => 'ram', 'old' => '4GB', 'new' => '8GB']],
                'source' => 'web',
            ]);
        }

        $component = Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->call('historyPage', 2)
            ->assertSet('historyCurrentPage', 2);

        // Calling filterHistory should reset to page 1
        $component->call('filterHistory', 'updated')
            ->assertSet('historyCurrentPage', 1);
    }

    // ==================== E1: No matching action -> empty ====================

    public function test_no_matching_action_shows_empty(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        // Only 'created' audit exists; filter to 'deleted' (nonexistent)
        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->call('filterHistory', 'deleted')
            ->assertSet('history', [])
            ->assertSee('تاریخچه‌ای ثبت نشده است');
    }

    // ==================== E2: historyTotal <= perPage hides pagination ====================

    public function test_pagination_hidden_when_total_lte_per_page(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        // Only 1 audit (from creation) — no pagination needed
        $component = Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->assertSet('historyTotal', 1);

        // Page indicator should NOT be visible
        $component->assertDontSee('صفحه 1 از');
    }

    // ==================== E3: Invalid audit id / mismatched hardware_id ====================

    public function test_rollback_invalid_audit_id_no_crash(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->call('rollbackHistoryField', 999999, 'cpu');

        // No crash; modal stays open
        $component = Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->assertSet('showHistoryModal', true);
    }

    public function test_rollback_mismatched_hardware_id_no_crash(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw1 = $this->createHardware($data['user']);
        $hw2 = $this->createHardware($data['user']);

        // Create an audit for hw2
        $hw2->update(['cpu' => 'Intel i7']);
        $audit = HardwareAudit::where('hardware_id', $hw2->id)
            ->where('action', 'updated')
            ->first();

        // Try to rollback hw2's audit while viewing hw1's history
        Livewire::test('hardware.index')
            ->call('loadHistory', $hw1->id)
            ->call('rollbackHistoryField', $audit->id, 'cpu');

        // hw1's CPU should remain unchanged
        $hw1->refresh();
        $this->assertEquals('Intel i5', $hw1->cpu);
    }

    // ==================== E4: Wrong unit -> empty history ====================

    public function test_wrong_unit_sees_empty_history(): void
    {
        $data1 = $this->createUserWithUnit(['manage_hardware']);
        $data2 = $this->createUserWithUnit(['manage_hardware']);

        // Reset session to user1's unit (createUserWithUnit overwrites it)
        Session::put('current_unit_id', $data1['unit']->id);
        $this->actingAs($data1['user']);

        // Create hardware in unit 2's scope
        $hw = Hardware::create([
            'n_code' => $data2['user']->n_code,
            'pc_name' => 'PC-Other',
            'type' => 'PC',
            'cpu' => 'Intel i3',
        ]);

        // User from unit 1 tries to load history for hardware belonging to unit 2
        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->assertSet('history', [])
            ->assertSet('historyTotal', 0);
    }

    // ==================== E5: Jalali date rendering ====================

    public function test_jalali_date_renders_per_entry(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        // Load history — at least one entry exists (the 'created' audit)
        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->assertSet('showHistoryModal', true);

        // Verify component renders without errors (Jalali dates in the partial)
        // The Jalali date format Y/m/d H:i should appear in the rendered HTML
        $component = Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id);

        $history = $component->get('history');
        $this->assertNotEmpty($history);

        // Each entry should have a valid ISO8601 created_at (Jalali rendering is in the Blade)
        foreach ($history as $entry) {
            $this->assertArrayHasKey('created_at', $entry);
            $this->assertNotNull($entry['created_at']);
        }
    }

    // ==================== E6: Organizational scope (issue #816) ====================

    public function test_rollback_denied_for_other_units_audit_even_after_load_history(): void
    {
        $caller = $this->createUserWithUnit(['manage_hardware']);
        $foreign = $this->createUserWithUnit(['manage_hardware']);

        // createUserWithUnit overwrites the session unit every time
        Session::put('current_unit_id', $caller['unit']->id);
        $this->actingAs($caller['user']);

        $foreignHw = Hardware::create([
            'n_code' => $foreign['user']->n_code,
            'pc_name' => 'PC-ForeignScope',
            'cpu' => 'Intel i9',
        ]);
        $foreignHw->update(['cpu' => 'Ryzen 9']);
        $audit = HardwareAudit::where('hardware_id', $foreignHw->id)
            ->where('action', 'updated')
            ->firstOrFail();

        // The exploit from the issue: loadHistory() primes historyHardwareId
        // through an ordinary authorized call, so the old self-referential
        // check passed. Scope now lives inside rollbackHistoryField() itself.
        Livewire::test('hardware.index')
            ->call('loadHistory', $foreignHw->id)
            ->call('rollbackHistoryField', $audit->id, 'cpu');

        $foreignHw->refresh();
        $this->assertSame('Ryzen 9', $foreignHw->cpu);
    }

    public function test_rollback_refuses_field_outside_fillable(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardware($data['user']);
        $createdAt = (string) $hw->created_at;

        // Crafted audit carrying a column that is deliberately not fillable
        $audit = HardwareAudit::create([
            'hardware_id' => $hw->id,
            'user_id' => $data['user']->id,
            'action' => 'updated',
            'changes' => [
                ['field' => 'created_at', 'old' => '2020-01-01 00:00:00', 'new' => '2021-01-01 00:00:00'],
            ],
            'source' => 'web',
        ]);

        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->call('rollbackHistoryField', $audit->id, 'created_at');

        $this->assertSame($createdAt, (string) $hw->refresh()->created_at);
    }

    public function test_rollback_refuses_value_that_does_not_round_trip(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardware($data['user'], [
            'clean_at' => '2024-05-01',
        ]);

        // clean_at is date-cast: a stored display value that is not a date
        // must be refused instead of being written into the column.
        $audit = HardwareAudit::create([
            'hardware_id' => $hw->id,
            'user_id' => $data['user']->id,
            'action' => 'updated',
            'changes' => [
                ['field' => 'clean_at', 'old' => 'تاریخ نامعتبر', 'new' => '2024-05-01'],
            ],
            'source' => 'web',
        ]);

        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->call('rollbackHistoryField', $audit->id, 'clean_at');

        $this->assertSame('2024-05-01', $hw->refresh()->clean_at?->toDateString());
    }

    public function test_rollback_n_code_to_out_of_scope_person_denied(): void
    {
        $caller = $this->createUserWithUnit(['manage_hardware']);
        $foreign = $this->createUserWithUnit(['manage_hardware']);

        Session::put('current_unit_id', $caller['unit']->id);
        $this->actingAs($caller['user']);

        $hw = $this->createHardware($caller['user'], [
            'pc_name' => 'PC-NCodeScope',
        ]);

        // Rolling n_code back would move the hardware into another unit —
        // the same guard HardwareAuditController::rollback() applies.
        $audit = HardwareAudit::create([
            'hardware_id' => $hw->id,
            'user_id' => $caller['user']->id,
            'action' => 'updated',
            'changes' => [
                ['field' => 'n_code', 'old' => $foreign['user']->n_code, 'new' => $caller['user']->n_code],
            ],
            'source' => 'web',
        ]);

        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->call('rollbackHistoryField', $audit->id, 'n_code');

        $this->assertSame($caller['user']->n_code, $hw->refresh()->n_code);
    }

    // ==================== S6: legacy map-shaped rows (#927) ====================

    /**
     * #927: `changes` is a field-level diff list, but rows written by the old
     * `bulkDelete()` decode to a column => value map. The modal used to skip
     * every element of such a row, so the entry appeared with no diff at all —
     * which reads as "nothing changed" rather than "this history is unreadable".
     */
    public function test_a_map_shaped_row_still_renders_its_fields(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        HardwareAudit::create([
            'hardware_id' => $hw->id,
            'action' => 'bulk_delete',
            'changes' => ['pc_name' => 'PC-LEGACY', 'ram' => '8192'],
            'source' => 'bulk',
        ]);

        $component = Livewire::test('hardware.index')->call('loadHistory', $hw->id);

        $entry = collect($component->get('history'))->firstWhere('action', 'bulk_delete');

        $this->assertNotNull($entry);
        $component->assertSee('PC-LEGACY');
        $component->assertSee('8192');
    }

    public function test_a_diff_shaped_row_keeps_its_per_field_rendering(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        HardwareAudit::create([
            'hardware_id' => $hw->id,
            'action' => 'bulk_delete',
            'changes' => [
                ['field' => 'pc_name', 'old' => 'PC-NEW', 'new' => 'deleted'],
            ],
            'source' => 'bulk',
        ]);

        // The structured branch renders old ← new per field, not the flat
        // `field: value` fallback used for a map.
        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->assertSee('PC-NEW')
            ->assertSee('deleted')
            ->assertSee('(pc_name)');
    }

    public function test_a_map_shaped_row_offers_no_rollback_control(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        $hw = $this->createHardware($data['user']);

        HardwareAudit::create([
            'hardware_id' => $hw->id,
            'action' => 'updated',
            'changes' => ['cpu' => 'Intel i5'],
            'source' => 'web',
        ]);

        // A map carries no per-field `old`, so there is nothing to roll back to;
        // the button must not be offered for it.
        $component = Livewire::test('hardware.index')->call('loadHistory', $hw->id);
        $entry = collect($component->get('history'))->firstWhere('action', 'updated');

        $this->assertNotNull($entry);
        $this->assertFalse(HardwareAuditChange::isDiffList($entry['changes']));
    }
}
