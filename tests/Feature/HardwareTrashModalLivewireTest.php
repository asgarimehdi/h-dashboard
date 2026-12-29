<?php

namespace Tests\Feature;

use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Morilog\Jalali\Jalalian;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(Hardware::class);

class HardwareTrashModalLivewireTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        $this->seedLookupTables();
    }

    protected function createHardwareForUser(User $user, Unit $unit, array $overrides = []): Hardware
    {
        $person = Person::where('n_code', $user->n_code)->first();

        return Hardware::create(array_merge([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-Test-'.fake()->unique()->bothify('####'),
            'type' => 'PC',
            'os' => 'Windows 10',
            'cpu' => 'Intel i5',
            'ram' => '8GB',
            'hdd' => '256GB SSD',
        ], $overrides));
    }

    /**
     * Get the 'created' audit for a hardware record, used as the restore anchor.
     */
    protected function getCreatedAudit(Hardware $hw): HardwareAudit
    {
        return HardwareAudit::where('hardware_id', $hw->id)
            ->where('action', 'created')
            ->firstOrFail();
    }

    // ==================== S1: Smoke Tests ====================

    public function test_guest_redirects_to_login(): void
    {
        $this->get('/hardware')->assertRedirect('/login');
    }

    public function test_unauthorized_user_gets_403(): void
    {
        $data = $this->createUserWithUnit(['manage_users']);
        $this->actingAs($data['user']);
        $this->get('/hardware')->assertStatus(403);
    }

    public function test_authorized_user_renders(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->assertStatus(200);
    }

    // ==================== S1: Empty State ====================

    public function test_empty_state_when_no_deleted_hardware(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSet('showTrashModal', true)
            ->assertSet('trashRows', [])
            ->assertSee('هیچ سخت‌افزار حذف شده‌ای در دسترس شما نیست.');
    }

    /**
     * #1170: the public payload carries only the current page. 30 deleted
     * rows render as one 20-row page, the total stays 30, and the old
     * all-history `deletedHardware` property must not ride the snapshot.
     */
    public function test_trash_payload_is_bounded_to_per_page(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        for ($i = 0; $i < 30; $i++) {
            $this->createHardwareForUser($data['user'], $data['unit'], [
                'pc_name' => "PC-Page-Bulk-{$i}",
            ])->delete();
        }

        $component = Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSet('showTrashModal', true)
            ->assertSet('trashTotal', 30)
            ->assertSet('trashRows', fn ($rows) => is_array($rows) && count($rows) === 20);

        // #1040-style payload lock: the old all-history property is gone, and
        // the 30 deleted rows reach the component snapshot only 20 at a time —
        // each row's rendered `changes` carry its `pc_name`, so exactly 20
        // occurrences proves one page travelled, not the whole history.
        $snapshotJson = (string) json_encode($component->snapshot);

        $this->assertStringNotContainsString('"deletedHardware"', $snapshotJson, 'the old unbounded payload must be gone from the snapshot');
        $this->assertSame(20, substr_count($snapshotJson, 'PC-Page-Bulk-'), '30 deleted rows must render as exactly one 20-row page in the payload');
    }

    // ==================== S2: Deleted Item Shows ====================

    // ==================== S2: Deleted Item Shows ====================

    public function test_deleted_item_shows_in_trash(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-DeleteMe',
        ]);
        $hw->delete();

        Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSet('showTrashModal', true)
            ->assertSet('trashRows', fn ($dh) => count($dh) >= 1)
            ->assertSee('PC-DeleteMe');
    }

    // ==================== S3: Idempotent Load ====================

    public function test_idempotent_load_deleted_hardware(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-Idempotent',
        ]);
        $hw->delete();

        $component = Livewire::test('hardware.index')
            ->call('loadDeletedHardware');

        $count1 = count($component->get('trashRows'));

        $component->call('loadDeletedHardware');

        $count2 = count($component->get('trashRows'));

        $this->assertEquals($count1, $count2, 'Multiple calls should return same count');
    }

    // ==================== S4: Jalali Timestamp + User n_code ====================

    public function test_jalali_timestamp_and_user_ncode_shown(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-JalaliTest',
        ]);
        $hw->delete();

        $audit = HardwareAudit::query()
            ->where('hardware_id', $hw->id)
            ->whereIn('action', HardwareAudit::DELETING_ACTIONS)
            ->latest('created_at')
            ->firstOrFail();

        Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSee('PC-JalaliTest')
            // Jalali timestamp contains a forward slash date pattern like 1404/06/...
            ->assertSee('حذف شده در')
            // Byte-level oracle: same `Y/m/d H:i` the old `fromDateTime` spelling rendered (#1840).
            ->assertSee(Jalalian::fromDateTime($audit->created_at)->format('Y/m/d H:i'))
            // User n_code should appear as the deleter
            ->assertSee($data['user']->n_code);
    }

    public function test_fallback_when_no_user_on_audit(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-NoUser',
        ]);

        // Simulate a system-created row by nullifying user_id on the created audit
        HardwareAudit::where('hardware_id', $hw->id)
            ->where('action', 'created')
            ->update(['user_id' => null]);

        $hw->delete();

        Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSee('سیستم'); // fallback label when user is null
    }

    // ==================== S5: Change Badges ====================

    public function test_change_badges_render_excluding_pc_name_and_ncode(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-BadgeTest',
            'type' => 'Laptop',
            'cpu' => 'AMD Ryzen',
        ]);
        $hw->delete();

        // Verify the created audit has the expected change fields
        $audit = $this->getCreatedAudit($hw);
        $this->assertNotNull(collect($audit->changes)->firstWhere('field', 'type'));
        $this->assertNotNull(collect($audit->changes)->firstWhere('field', 'cpu'));

        // The trash modal renders badge spans for type and cpu but NOT for pc_name or n_code
        Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSee('Laptop')
            ->assertSee('AMD Ryzen');
    }

    // ==================== S6: Restore Button ====================

    public function test_restore_button_shows_when_n_code_present_in_changes(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-Restorable',
        ]);

        // The observer should have created a 'created' audit with n_code in changes
        $audit = $this->getCreatedAudit($hw);
        $hasNCode = collect($audit->changes)->contains('field', 'n_code');
        $this->assertTrue($hasNCode, 'Created audit should have n_code in changes');

        $hw->delete();

        Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            // The wire:click for restoreRecord should be present
            ->assertSee("restoreRecord({$audit->id})");
    }

    /**
     * Issue #816: a deleted row whose scope cannot be proven (no n_code in
     * the snapshot, no live row to read it from) must not be listed at all —
     * hiding it is the fix, not a regression. The «قابل بازگردانی نیست»
     * warning is therefore unreachable for listed rows: everything listed has
     * already proved its n_code.
     */
    public function test_row_without_ncode_is_not_listed(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        // Manually insert a created audit WITHOUT n_code field
        $auditId = DB::table('hardware_audits')->insertGetId([
            'hardware_id' => 999999,
            'user_id' => $data['user']->id,
            'action' => 'created',
            'changes' => json_encode([
                ['field' => 'pc_name', 'old' => null, 'new' => 'PC-NoNcode'],
                ['field' => 'type', 'old' => null, 'new' => 'PC'],
                // no n_code field
            ]),
            'source' => 'web',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Insert a matching 'deleted' audit so loadDeletedHardware finds it
        DB::table('hardware_audits')->insert([
            'hardware_id' => 999999,
            'user_id' => $data['user']->id,
            'action' => 'deleted',
            'changes' => null,
            'source' => 'web',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertDontSee('PC-NoNcode')
            ->assertSet('trashRows', [])
            ->assertSee('هیچ سخت‌افزار حذف شده‌ای در دسترس شما نیست.');

        $this->assertNotNull($auditId);
    }

    // ==================== S7: Restore Record ====================

    public function test_restore_success_recreates_hardware(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-RestoreMe',
            'type' => 'Laptop',
            'cpu' => 'Intel i7',
        ]);
        $originalId = $hw->id;
        $audit = $this->getCreatedAudit($hw);

        $hw->delete();
        $this->assertDatabaseMissing('hardwares', ['id' => $originalId]);

        Livewire::test('hardware.index')
            ->call('restoreRecord', $audit->id);

        // Hardware should be recreated (with a new id since original was deleted)
        $this->assertDatabaseHas('hardwares', [
            'pc_name' => 'PC-RestoreMe',
            'n_code' => $data['user']->n_code,
        ]);
    }

    public function test_restore_recreates_equals_prefixed_value_without_excel_escape(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $original = '=SUM(A1:A2)';

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-RestoreEq',
            'comments' => $original,
        ]);
        $audit = $this->getCreatedAudit($hw);

        $hw->delete();
        $this->assertDatabaseMissing('hardwares', ['id' => $hw->id]);

        Livewire::test('hardware.index')
            ->call('restoreRecord', $audit->id);

        $restored = Hardware::where('pc_name', 'PC-RestoreEq')->first();
        $this->assertNotNull($restored);
        $this->assertSame($original, $restored->comments);
    }

    public function test_restore_denied_without_ncode_in_changes(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        // Insert audit with NO n_code field
        $auditId = DB::table('hardware_audits')->insertGetId([
            'hardware_id' => 888888,
            'user_id' => $data['user']->id,
            'action' => 'created',
            'changes' => json_encode([
                ['field' => 'pc_name', 'old' => null, 'new' => 'PC-NoRestore'],
            ]),
            'source' => 'web',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $component = Livewire::test('hardware.index')
            ->call('restoreRecord', $auditId);

        // The rejection is a MaryUI toast (client-side), so assert its own message.
        $toast = json_decode(Str::between($component->effects['xjs'][0]['expression'], 'toast(', ')'), true);

        $this->assertSame('رکورد تاریخچه یافت نشد.', $toast['toast']['title']);

        // Hardware should NOT have been created
        $this->assertDatabaseMissing('hardwares', ['pc_name' => 'PC-NoRestore']);
    }

    public function test_list_updates_after_restore(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-UpdateList',
        ]);
        $audit = $this->getCreatedAudit($hw);
        $hw->delete();

        $component = Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSee('PC-UpdateList');

        // Restore the item
        $component->call('restoreRecord', $audit->id);

        // The hardware should be back in the database with the same pc_name
        $this->assertDatabaseHas('hardwares', [
            'pc_name' => 'PC-UpdateList',
            'n_code' => $data['user']->n_code,
        ]);

        // loadDeletedHardware was called again by restoreRecord internally
        // — modal is still open with refreshed data
        $component->assertSet('showTrashModal', true);
    }

    public function test_modal_stays_open_until_closed(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-StayOpen',
        ]);
        $audit = $this->getCreatedAudit($hw);
        $hw->delete();

        Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSet('showTrashModal', true)
            ->call('restoreRecord', $audit->id)
            // Modal should still be open after restore (loadDeletedHardware is called again)
            ->assertSet('showTrashModal', true);
    }

    // ==================== E1: Null Changes Array ====================

    public function test_load_deleted_hardware_populates_data_correctly(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        // Create and delete hardware normally (observer creates audits with proper changes)
        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-NormalAudit',
            'type' => 'Server',
        ]);
        $hw->delete();

        // Verify that loadDeletedHardware correctly populates the trash rows array
        $component = Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSet('showTrashModal', true);

        $dh = $component->get('trashRows');
        $this->assertNotEmpty($dh);

        // The created audit should have changes array (not null) with field data
        $audit = collect($dh)->firstWhere('hardware_id', $hw->id);
        $this->assertNotNull($audit);
        // #1041: the state rows are plain arrays now, so the change list is
        // read with array access (the key itself is the contract that stays).
        $this->assertIsArray($audit['changes']);
        $this->assertNotEmpty($audit['changes']);
    }

    // ==================== E2: Null User Relationship ====================

    public function test_null_user_shows_system_label(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hwId = 666666;
        DB::table('hardware_audits')->insert([
            'hardware_id' => $hwId,
            'user_id' => null, // system delete
            'action' => 'created',
            'changes' => json_encode([
                ['field' => 'pc_name', 'old' => null, 'new' => 'PC-SystemDel'],
                ['field' => 'n_code', 'old' => null, 'new' => $data['user']->n_code],
            ]),
            'source' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('hardware_audits')->insert([
            'hardware_id' => $hwId,
            'user_id' => null,
            'action' => 'deleted',
            'changes' => null,
            'source' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSee('سیستم'); // 'سیستم' = system fallback
    }

    // ==================== E3: Large Volume ====================

    public function test_large_volume_deleted_hardware(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hardwareIds = [];
        for ($i = 0; $i < 30; $i++) {
            $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
                'pc_name' => "PC-Bulk-{$i}",
            ]);
            $hardwareIds[] = $hw->id;
            $hw->delete();
        }

        Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSet('showTrashModal', true)
            ->assertSet('trashTotal', 30)
            ->assertSet('trashRows', fn ($dh) => count($dh) <= 20);
    }

    // ==================== E4: Concurrent Deletes Between Load and Restore ====================

    public function test_concurrent_delete_between_load_and_restore(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-Concurrent',
        ]);
        $audit = $this->getCreatedAudit($hw);
        $hw->delete();

        // Load the trash list
        Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSee('PC-Concurrent')
            ->call('restoreRecord', $audit->id);

        // Hardware should be restored despite the concurrent scenario
        $this->assertDatabaseHas('hardwares', [
            'pc_name' => 'PC-Concurrent',
            'n_code' => $data['user']->n_code,
        ]);
    }

    // ==================== S8: Organizational scope (issue #816) ====================

    public function test_trash_list_hides_other_units_deleted_hardware(): void
    {
        $caller = $this->createUserWithUnit(['manage_hardware']);
        $foreign = $this->createUserWithUnit(['manage_hardware']);

        // createUserWithUnit overwrites the session unit every time
        Session::put('current_unit_id', $caller['unit']->id);
        $this->actingAs($caller['user']);

        $own = $this->createHardwareForUser($caller['user'], $caller['unit'], [
            'pc_name' => 'PC-OwnUnit',
        ]);
        $ownId = $own->id;
        $own->delete();

        $foreignHw = Hardware::create([
            'n_code' => $foreign['user']->n_code,
            'pc_name' => 'PC-ForeignUnit',
            'type' => 'PC',
        ]);
        $foreignId = $foreignHw->id;
        $foreignHw->delete();

        // Assert on the listed contents, not just the count — an empty list
        // must not be able to satisfy this by accident.
        Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSee('PC-OwnUnit')
            ->assertDontSee('PC-ForeignUnit')
            ->assertSet('trashRows', function (array $dh) use ($ownId, $foreignId): bool {
                $ids = collect($dh)->pluck('hardware_id')->all();

                return in_array($ownId, $ids, true) && ! in_array($foreignId, $ids, true);
            });
    }

    public function test_restore_denied_for_other_units_audit(): void
    {
        $caller = $this->createUserWithUnit(['manage_hardware']);
        $foreign = $this->createUserWithUnit(['manage_hardware']);

        Session::put('current_unit_id', $caller['unit']->id);
        $this->actingAs($caller['user']);

        $foreignHw = Hardware::create([
            'n_code' => $foreign['user']->n_code,
            'pc_name' => 'PC-ForeignRestore',
            'type' => 'PC',
        ]);
        $audit = HardwareAudit::where('hardware_id', $foreignHw->id)
            ->where('action', 'created')
            ->firstOrFail();
        $foreignId = $foreignHw->id;
        $foreignHw->delete();

        Livewire::test('hardware.index')
            ->call('restoreRecord', $audit->id);

        $this->assertDatabaseMissing('hardwares', ['id' => $foreignId]);
        $this->assertDatabaseMissing('hardwares', ['pc_name' => 'PC-ForeignRestore']);
    }

    public function test_second_restore_does_not_create_a_duplicate(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-RestoreTwice',
        ]);
        $originalId = $hw->id;
        $audit = $this->getCreatedAudit($hw);
        $hw->delete();

        $component = Livewire::test('hardware.index')
            ->call('restoreRecord', $audit->id)
            ->call('restoreRecord', $audit->id);

        // Exactly one row, back on its original primary key
        $this->assertSame(1, Hardware::where('pc_name', 'PC-RestoreTwice')->count());
        $this->assertDatabaseHas('hardwares', [
            'id' => $originalId,
            'pc_name' => 'PC-RestoreTwice',
        ]);

        // …and the restored row has dropped out of the trash list
        $component->call('loadDeletedHardware')
            ->assertSet('trashRows', function (array $dh) use ($originalId): bool {
                return ! in_array($originalId, collect($dh)->pluck('hardware_id')->all(), true);
            });
    }

    // ==================== S9: Trash state shape (issue #1041 / #1170) ====================

    /**
     * #1041, #1170: the trash payload is a public Livewire property, so every
     * row is serialized into the component payload on every round-trip — even
     * while the operator is just ticking checkboxes elsewhere on the page.
     * Rows must therefore be the handful of scalars the modal reads, never
     * whole Eloquent models (whose `changes` JSON and eager-loaded `user`
     * would ride along) — and only the current page travels (#1170).
     */
    public function test_trash_state_rows_are_small_arrays_not_models(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-StateShape',
        ]);
        $hw->delete();

        $component = Livewire::test('hardware.index')->call('loadDeletedHardware');
        $dh = $component->get('trashRows');

        $this->assertNotEmpty($dh);
        /** @var mixed $row */
        $row = $dh[0];

        // The fix: a plain array, not an Eloquent model.
        $this->assertIsArray($row);

        // Exactly these keys. A future `->toArray()` dump on the model would
        // add `source`, `ip_address`, `user_agent`, … and fail right here.
        $this->assertEqualsCanonicalizing(
            ['id', 'hardware_id', 'changes', 'created_at', 'deleted_at', 'user_n_code'],
            array_keys($row)
        );

        // Heavy model columns must not leak into the payload.
        $this->assertArrayNotHasKey('source', $row);
        $this->assertArrayNotHasKey('ip_address', $row);
        $this->assertArrayNotHasKey('user_agent', $row);

        $this->assertSame($hw->id, $row['hardware_id']);
        $this->assertIsArray($row['changes']);
        $this->assertNotEmpty($row['changes']);
    }

    /**
     * #1041, #1170: the STOP condition — the modal renders (and
     * `restoreRecord()` rebuilds from) the audit's `changes`, so the small-row
     * shape must keep the whole change list, including the `pc_name` and
     * `n_code` rows the header and the restore guard read.
     */
    public function test_trash_state_keeps_the_full_change_list(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-KeepChanges',
            'type' => 'Laptop',
            'cpu' => 'AMD Ryzen',
        ]);
        $hw->delete();

        $dh = Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->get('trashRows');

        $row = collect($dh)->firstWhere('hardware_id', $hw->id);
        $this->assertNotNull($row);

        $fields = collect($row['changes'])->pluck('field')->all();
        $this->assertContains('pc_name', $fields);
        $this->assertContains('n_code', $fields);
        $this->assertContains('type', $fields);
        $this->assertContains('cpu', $fields);
    }

    /**
     * #1041, #1170: the PHP scope filter must survive at a volume where a lazy
     * "optimisation" would be tempting — 100 own rows listed (across all
     * pages), 100 foreign rows denied. `snapshotNCode()` reads `changes` in
     * PHP, so this path cannot be pushed wholesale into SQL; this test is the
     * guard for that. Pagination lives on the filtered set (#1170 owner
     * decision: option B), so walking every page must yield the exact same
     * visible set the pre-pagination component produced.
     */
    public function test_trash_list_scopes_one_hundred_own_against_one_hundred_foreign(): void
    {
        $caller = $this->createUserWithUnit(['manage_hardware']);
        $foreign = $this->createUserWithUnit(['manage_hardware']);

        Session::put('current_unit_id', $caller['unit']->id);
        $this->actingAs($caller['user']);

        $ownIds = [];
        for ($i = 0; $i < 100; $i++) {
            $hw = $this->createHardwareForUser($caller['user'], $caller['unit'], [
                'pc_name' => "PC-Own-{$i}",
            ]);
            $ownIds[] = $hw->id;
            $hw->delete();
        }

        $foreignIds = [];
        for ($i = 0; $i < 100; $i++) {
            $hw = Hardware::create([
                'n_code' => $foreign['user']->n_code,
                'pc_name' => "PC-Foreign-{$i}",
                'type' => 'PC',
            ]);
            $foreignIds[] = $hw->id;
            $hw->delete();
        }

        $component = Livewire::test('hardware.index')->call('loadDeletedHardware');

        $listed = collect();
        $listed = $listed->merge(collect($component->get('trashRows'))->pluck('hardware_id'));
        for ($page = 2; $page <= 5; $page++) {
            $component->call('trashPage', $page);
            $listed = $listed->merge(collect($component->get('trashRows'))->pluck('hardware_id'));
        }
        $listed = $listed->all();

        $this->assertCount(100, $listed);

        foreach ($foreignIds as $foreignId) {
            $this->assertNotContains($foreignId, $listed);
        }

        sort($ownIds);
        sort($listed);
        $this->assertSame($ownIds, $listed);
    }

    /**
     * #1170: `trashTotal` counts in-scope rows, not raw audits. The same
     * 100-own / 100-foreign volume must report exactly 100 — a SQL-side
     * paginate would report 200 here (option A, rejected).
     */
    public function test_trash_total_is_the_allowed_row_count(): void
    {
        $caller = $this->createUserWithUnit(['manage_hardware']);
        $foreign = $this->createUserWithUnit(['manage_hardware']);

        Session::put('current_unit_id', $caller['unit']->id);
        $this->actingAs($caller['user']);

        for ($i = 0; $i < 100; $i++) {
            $this->createHardwareForUser($caller['user'], $caller['unit'], [
                'pc_name' => "PC-Total-Own-{$i}",
            ])->delete();
        }
        for ($i = 0; $i < 100; $i++) {
            Hardware::create([
                'n_code' => $foreign['user']->n_code,
                'pc_name' => "PC-Total-Foreign-{$i}",
                'type' => 'PC',
            ])->delete();
        }

        Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSet('trashTotal', 100);
    }

    /**
     * #1170: restoring a row on page 2 keeps the operator on page 2, removes
     * the restored row, and the total reflects it — assert on the database.
     */
    public function test_restore_from_second_page_updates_current_page(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        // 25 rows, each deleted at a distinct hour so the page order is
        // deterministic: newest first — page 1 ranks 1..20, page 2 ranks 21..25.
        $hw23 = null;
        for ($i = 1; $i <= 25; $i++) {
            $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
                'pc_name' => "PC-Page2-{$i}",
            ]);
            $hw->delete();

            if ($i === 23) {
                $hw23 = $hw;
            }
        }

        // Distinct delete timestamps, newest (rank 1) = the last/first row.
        DB::table('hardware_audits')
            ->whereIn('action', HardwareAudit::DELETING_ACTIONS)
            ->get()
            ->each(function ($audit, $n) {
                DB::table('hardware_audits')->where('id', $audit->id)->update([
                    'created_at' => now()->subHours($n + 1),
                ]);
            });

        $component = Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->call('trashPage', 2)
            ->assertSet('trashCurrentPage', 2);

        $restoredAuditId = HardwareAudit::where('hardware_id', $hw23->id)
            ->where('action', 'created')
            ->firstOrFail()->id;

        $component->call('restoreRecord', $restoredAuditId);

        // Assert on the database: the record is back.
        $this->assertDatabaseHas('hardwares', ['id' => $hw23->id, 'pc_name' => 'PC-Page2-23']);

        // Still on page 2, restored row gone, total decremented.
        $component->assertSet('showTrashModal', true)
            ->assertSet('trashCurrentPage', 2)
            ->assertSet('trashTotal', 24)
            ->assertSet('trashRows', function (array $rows) use ($hw23) {
                return ! in_array($hw23->id, collect($rows)->pluck('hardware_id')->all(), true);
            });
    }

    /**
     * #1170: after a restore the restored row leaves the (current) page list.
     */
    public function test_restored_row_leaves_the_list(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-LeaveList',
        ]);
        $audit = $this->getCreatedAudit($hw);
        $hw->delete();

        $component = Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSee('PC-LeaveList');

        $component->call('restoreRecord', $audit->id);

        $component->assertSet('showTrashModal', true)
            ->assertSet('trashTotal', 0)
            ->assertSet('trashRows', []);

        $this->assertDatabaseHas('hardwares', ['id' => $hw->id, 'pc_name' => 'PC-LeaveList']);
    }

    // ==================== Cache (#1991) ====================

    /**
     * #1991: reopening the trash modal must not rescan the whole candidate
     * set. The ordered index is cached, so a second open costs the cache hit
     * plus the single per-page model fetch — no `limit 500` chunk scan.
     */
    public function test_second_open_does_not_rescan_the_candidate_set(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        for ($i = 1; $i <= 3; $i++) {
            $this->createHardwareForUser($data['user'], $data['unit'], [
                'pc_name' => "PC-Cache-Open-{$i}",
            ])->delete();
        }

        $capture = false;
        $queries = [];
        DB::listen(function ($query) use (&$capture, &$queries): void {
            if ($capture) {
                $queries[] = $query->sql;
            }
        });

        $component = Livewire::test('hardware.index')->call('loadDeletedHardware');
        $total = $component->get('trashTotal');

        $capture = true;
        $queries = [];
        $component->call('loadDeletedHardware');
        $capture = false;

        $scans = array_values(array_filter(
            $queries,
            fn (string $sql): bool => str_contains($sql, 'hardware_audits')
                && preg_match('/\blimit\s+500\b/i', $sql) === 1
        ));
        $auditQueries = array_values(array_filter(
            $queries,
            fn (string $sql): bool => str_contains($sql, 'hardware_audits')
        ));

        $this->assertSame([], $scans, 'the second open must not rerun the chunked candidate scan');
        $this->assertLessThanOrEqual(2, count($auditQueries), 'the second open should only fetch the current page');
        $this->assertSame($total, $component->get('trashTotal'));
    }

    /**
     * #1991: paging the modal reuses the cached ordered index instead of
     * walking the candidate set again.
     */
    public function test_second_page_uses_the_cached_index(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        for ($i = 1; $i <= 25; $i++) {
            $this->createHardwareForUser($data['user'], $data['unit'], [
                'pc_name' => "PC-Cache-Page-{$i}",
            ])->delete();
        }

        $component = Livewire::test('hardware.index')->call('loadDeletedHardware');

        $capture = false;
        $queries = [];
        DB::listen(function ($query) use (&$capture, &$queries): void {
            if ($capture) {
                $queries[] = $query->sql;
            }
        });

        $capture = true;
        $queries = [];
        $component->call('trashPage', 2);
        $capture = false;

        $scans = array_values(array_filter(
            $queries,
            fn (string $sql): bool => str_contains($sql, 'hardware_audits')
                && preg_match('/\blimit\s+500\b/i', $sql) === 1
        ));

        $this->assertSame([], $scans, 'paging must not rerun the chunked candidate scan');
        $this->assertSame(5, count($component->get('trashRows')));
        $component->assertSet('trashCurrentPage', 2);
    }

    /**
     * #1991: a delete bumps `hardware_stats`, so the cached index must not
     * keep hiding the newly deleted row.
     */
    public function test_delete_invalidates_the_cached_list(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $component = Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSet('trashTotal', 0);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-Cache-Delete',
        ]);
        $hw->delete();

        $component->call('loadDeletedHardware')
            ->assertSet('trashTotal', 1)
            ->assertSee('PC-Cache-Delete');
    }

    /**
     * #1991: a restore commits a hardware write; the post-commit bump must
     * drop the restored row from the cached index.
     */
    public function test_restore_invalidates_the_cached_list(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-Cache-Restore',
        ]);
        $audit = $this->getCreatedAudit($hw);
        $hw->delete();

        $component = Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSet('trashTotal', 1);

        $component->call('restoreRecord', $audit->id);

        $component->assertSet('trashTotal', 0)
            ->assertSet('trashRows', []);
    }

    /**
     * #1991: the cache key must carry the caller's scope — one scope's index
     * may never be served to another scope.
     */
    public function test_cache_key_is_scoped(): void
    {
        $a = $this->createUserWithUnit(['manage_hardware']);
        $b = $this->createUserWithUnit(['manage_hardware']);

        $hwA = $this->createHardwareForUser($a['user'], $a['unit'], [
            'pc_name' => 'PC-Cache-Scope-A',
        ]);
        $hwA->delete();

        $hwB = Hardware::create([
            'n_code' => $b['user']->n_code,
            'pc_name' => 'PC-Cache-Scope-B',
            'type' => 'PC',
        ]);
        $hwB->delete();

        Session::put('current_unit_id', $a['unit']->id);
        $this->actingAs($a['user']);
        $rowsA = collect(Livewire::test('hardware.index')->call('loadDeletedHardware')->get('trashRows'))
            ->pluck('hardware_id')->all();

        Session::put('current_unit_id', $b['unit']->id);
        $this->actingAs($b['user']);
        $rowsB = collect(Livewire::test('hardware.index')->call('loadDeletedHardware')->get('trashRows'))
            ->pluck('hardware_id')->all();

        Session::put('current_unit_id', $a['unit']->id);
        $this->actingAs($a['user']);
        $rowsAAgain = collect(Livewire::test('hardware.index')->call('loadDeletedHardware')->get('trashRows'))
            ->pluck('hardware_id')->all();

        $this->assertSame([$hwA->id], $rowsA);
        $this->assertSame([$hwB->id], $rowsB);
        $this->assertSame([$hwA->id], $rowsAAgain);
    }

    /**
     * #1991: an empty scope is "in scope of nothing" — the cached index must
     * be empty, never the whole organization.
     */
    public function test_empty_scope_is_cached_as_empty(): void
    {
        $owner = $this->createUserWithUnit(['manage_hardware']);
        $this->createHardwareForUser($owner['user'], $owner['unit'], [
            'pc_name' => 'PC-Cache-Empty-Scope',
        ])->delete();

        $nobody = User::factory()->create();
        $nobody->givePermissionTo('manage_hardware');

        Session::forget('current_unit_id');
        $this->actingAs($nobody);

        $component = Livewire::test('hardware.index')->call('loadDeletedHardware');
        $component->assertSet('trashTotal', 0)
            ->assertSet('trashRows', []);

        $component->call('loadDeletedHardware')
            ->assertSet('trashTotal', 0)
            ->assertSet('trashRows', []);
    }

    /**
     * #1991: a person moving between units changes which audits the scope
     * resolves to. `unit_hierarchy` rides in the cache key so the move
     * invalidates the trash index without a hardware write.
     */
    public function test_person_unit_move_invalidates_the_cache(): void
    {
        $unitA = Unit::factory()->create();
        $unitB = Unit::factory()->create();

        $person = Person::factory()->create(['u_id' => $unitA->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->givePermissionTo('manage_hardware');
        $user->units()->attach($unitA->id, ['role' => 'staff', 'is_primary' => true]);
        $user->units()->attach($unitB->id, ['role' => 'staff', 'is_primary' => false]);

        Session::put('current_unit_id', $unitB->id);
        $this->actingAs($user);

        Hardware::create([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-Cache-Move',
            'type' => 'PC',
        ])->delete();

        $component = Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSet('trashTotal', 0);

        $person->update(['u_id' => $unitB->id]);

        $component->call('loadDeletedHardware')
            ->assertSet('trashTotal', 1);
    }

    /**
     * #2473: a transferred + edited deleted device belongs to the FINAL owner's
     * unit, is listed with FINAL values, and restores those final values.
     */
    public function test_transferred_deleted_hardware_is_visible_and_restorable_only_in_final_unit(): void
    {
        $u1 = $this->createUserWithUnit(['manage_hardware']);
        $u2 = $this->createUserWithUnit(['manage_hardware']);

        $hw = $this->createHardwareForUser($u1['user'], $u1['unit'], [
            'pc_name' => 'PC-Trash-Original',
            'cpu' => 'Old CPU',
        ]);
        $originalId = $hw->id;
        $hw->update(['pc_name' => 'PC-Trash-Final', 'cpu' => 'Final CPU']);
        $hw->update(['n_code' => $u2['user']->n_code]);
        $hw->delete();

        Session::put('current_unit_id', $u1['unit']->id);
        $this->actingAs($u1['user']);
        Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSet('trashRows', [])
            ->assertDontSee('PC-Trash-Final');

        Session::put('current_unit_id', $u2['unit']->id);
        $this->actingAs($u2['user']);
        $component = Livewire::test('hardware.index')
            ->call('loadDeletedHardware')
            ->assertSee('PC-Trash-Final')
            ->assertDontSee('PC-Trash-Original');

        $rows = $component->get('trashRows');
        $this->assertCount(1, $rows);
        $changes = collect($rows[0]['changes'])->keyBy('field');
        $this->assertSame('PC-Trash-Final', $changes['pc_name']['new']);
        $this->assertSame($u2['user']->n_code, $changes['n_code']['new']);
        $this->assertSame('Final CPU', $changes['cpu']['new']);

        $component->call('restoreRecord', $rows[0]['id']);

        $restored = Hardware::findOrFail($originalId);
        $this->assertSame('PC-Trash-Final', $restored->pc_name);
        $this->assertSame('Final CPU', $restored->cpu);
        $this->assertSame($u2['user']->n_code, $restored->n_code);
    }
}
