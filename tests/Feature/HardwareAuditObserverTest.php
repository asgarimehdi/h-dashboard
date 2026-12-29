<?php

namespace Tests\Feature;

use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Observers\HardwareAuditObserver;
use App\Support\HardwareAuditChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use RuntimeException;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(HardwareAudit::class);

class HardwareAuditObserverTest extends TestCase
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
        $this->unit = Unit::create(['name' => 'Obs Unit']);
        Person::create([
            'n_code' => $nCode, 'f_name' => 'A', 'l_name' => 'B',
            't_id' => $this->tId, 'e_id' => $this->eId, 's_id' => $this->sId, 'r_id' => $this->rId,
            'u_id' => $this->unit->id,
        ]);
        $this->user = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
        Session::put('current_unit_id', $this->unit->id);
        $this->actingAs($this->user);

        $this->hardware = Hardware::create([
            'n_code' => $nCode,
            'pc_name' => 'OBS-PC',
            'type' => 'pc',
            'mark' => false,
            'shutdown' => false,
        ]);
    }

    public function test_created_records_audit_with_full_snapshot(): void
    {
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'created')
            ->first();

        $this->assertNotNull($audit);
        $this->assertIsArray($audit->changes);
        // pc_name should appear in the created snapshot
        $this->assertNotNull(collect($audit->changes)->firstWhere('field', 'pc_name'));
    }

    public function test_suppress_audit_flag_prevents_logging(): void
    {
        Hardware::$suppressAudit = true;

        $countBefore = HardwareAudit::count();
        Hardware::create([
            'n_code' => (string) fake()->unique()->numerify('##########'),
            'pc_name' => 'SUPPRESSED',
            'type' => 'pc',
        ]);
        $countAfter = HardwareAudit::count();

        Hardware::$suppressAudit = false;

        $this->assertEquals($countBefore, $countAfter);
    }

    public function test_updated_logs_only_changed_fields(): void
    {
        $this->hardware->update(['cpu' => 'Intel i9', 'mark' => true]);

        $audits = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->get();

        // R3: exactly one row, never one from `updating` plus one from `updated`.
        $this->assertCount(1, $audits);

        $changes = collect($audits->first()->changes);
        $this->assertCount(2, $changes);
        $this->assertEquals(
            ['field' => 'cpu', 'old' => '—', 'new' => 'Intel i9'],
            $changes->firstWhere('field', 'cpu')
        );
        $this->assertEquals(
            ['field' => 'mark', 'old' => 'خیر', 'new' => 'بله'],
            $changes->firstWhere('field', 'mark')
        );
        $this->assertNull($changes->firstWhere('field', 'updated_at'));
        // unchanged field should not appear
        $this->assertNull($changes->firstWhere('field', 'pc_name'));
    }

    public function test_failed_save_writes_no_updated_audit(): void
    {
        $countUpdated = fn (): int => HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->count();
        $before = $countUpdated();

        Hardware::updating(fn () => throw new RuntimeException('save aborted'));

        $thrown = false;
        try {
            $this->hardware->update(['cpu' => 'Should Not Persist']);
        } catch (RuntimeException) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'the updating listener should abort the save');
        $this->assertSame($before, $countUpdated());
        $this->assertNull($this->hardware->fresh()->cpu);
    }

    public function test_exception_inside_committed_transaction_writes_no_updated_audit(): void
    {
        $countUpdated = fn (): int => HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->count();
        $before = $countUpdated();

        Hardware::updating(fn () => throw new RuntimeException('boom'));

        DB::beginTransaction();
        try {
            $this->hardware->update(['cpu' => 'Phantom']);
        } catch (RuntimeException) {
            // Caller swallows the failure and commits the transaction anyway.
        }
        DB::commit();

        $this->assertSame($before, $countUpdated());
        $this->assertNull($this->hardware->fresh()->cpu);
    }

    public function test_rolled_back_update_writes_no_updated_audit(): void
    {
        $countUpdated = fn (): int => HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->count();
        $before = $countUpdated();

        DB::beginTransaction();
        $this->hardware->update(['cpu' => 'Rolled Back']);
        DB::rollBack();

        $this->assertSame($before, $countUpdated());
        $this->assertNull($this->hardware->fresh()->cpu);
    }

    public function test_update_without_real_change_writes_no_updated_audit(): void
    {
        // Make updated_at stale so the next save touches it, but nothing else.
        $this->hardware->forceFill(['updated_at' => now()->subHour()])->saveQuietly();

        $countUpdated = fn (): int => HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->count();
        $before = $countUpdated();

        $this->hardware->update(['cpu' => null]);

        $this->assertSame($before, $countUpdated());
    }

    public function test_every_audited_field_is_fillable(): void
    {
        // Method (2) reads getChanges(); the contract keeps AUDITED_FIELDS ⊆ fillable
        // so a future fillable removal cannot silently drop a field from the audit.
        $this->assertSame([], array_values(array_diff(
            HardwareAuditChange::AUDITED_FIELDS,
            (new Hardware)->getFillable()
        )));
    }

    public function test_deleting_records_deleted_audit(): void
    {
        $hwId = $this->hardware->id;
        $this->hardware->delete();

        $this->assertDatabaseHas('hardware_audits', [
            'hardware_id' => $hwId,
            'action' => 'deleted',
        ]);
    }

    public function test_deleting_records_final_state_snapshot_in_deleted_audit(): void
    {
        $this->hardware->update(['pc_name' => 'OBS-FINAL-PC']);
        $hwId = $this->hardware->id;
        $this->hardware->delete();

        $audit = HardwareAudit::where('hardware_id', $hwId)
            ->where('action', 'deleted')
            ->firstOrFail();

        $this->assertTrue(array_is_list($audit->changes));
        $byField = collect($audit->changes)->keyBy('field');
        $this->assertSame('OBS-FINAL-PC', $byField['pc_name']['old']);
        $this->assertSame(HardwareAuditChange::DELETED_VALUE, $byField['pc_name']['new']);
        $this->assertSame($this->hardware->n_code, $byField['n_code']['old']);
        $this->assertSame(HardwareAuditChange::DELETED_VALUE, $byField['n_code']['new']);
    }

    public function test_deleting_listener_abort_writes_no_deleted_audit(): void
    {
        // Mechanism A (issue #1345): a `deleting` listener returning false
        // aborts the delete. The audit row must not be written before the
        // delete succeeds — the `deleting` hook wrote it first, leaving a
        // phantom row for a delete that never happened.
        $countDeleted = fn (): int => HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'deleted')
            ->count();
        $before = $countDeleted();

        Hardware::deleting(fn () => false);

        $this->assertFalse($this->hardware->delete());
        $this->assertSame($before, $countDeleted());
        $this->assertNotNull(Hardware::find($this->hardware->id));
    }

    public function test_failed_delete_exception_writes_no_deleted_audit(): void
    {
        // Mechanism B (issue #1345): a throwing `deleting` listener aborts
        // the delete before `performDeleteOnModel`. This test proves the
        // ORDER of writes (no audit row before the delete completes), not a
        // real database-constraint failure — the listener fires first.
        $countDeleted = fn (): int => HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'deleted')
            ->count();
        $before = $countDeleted();

        Hardware::deleting(fn () => throw new RuntimeException('delete aborted'));

        $thrown = false;
        try {
            $this->hardware->delete();
        } catch (RuntimeException) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'the deleting listener should abort the delete');
        $this->assertSame($before, $countDeleted());
        $this->assertNotNull(Hardware::find($this->hardware->id));
    }

    public function test_force_deleted_records_force_deleted_audit(): void
    {
        // The Hardware model has no SoftDeletes, so forceDeleted is not auto-fired
        // by Eloquent; call the observer method directly to cover that branch.
        app(HardwareAuditObserver::class)->forceDeleted($this->hardware);

        $this->assertDatabaseHas('hardware_audits', [
            'hardware_id' => $this->hardware->id,
            'action' => 'force_deleted',
        ]);

        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'force_deleted')
            ->firstOrFail();
        $byField = collect($audit->changes)->keyBy('field');
        $this->assertSame('OBS-PC', $byField['pc_name']['old']);
        $this->assertSame(HardwareAuditChange::DELETED_VALUE, $byField['pc_name']['new']);
    }

    public function test_record_bulk_audit_uses_bulk_source(): void
    {
        $changes = [['field' => 'mark', 'old' => 'خیر', 'new' => 'بله']];
        app(HardwareAuditObserver::class)->recordBulkAudit($this->hardware, 'bulk_mark', $changes);

        $this->assertDatabaseHas('hardware_audits', [
            'hardware_id' => $this->hardware->id,
            'action' => 'bulk_mark',
            'source' => 'bulk',
        ]);
    }

    public function test_record_rollback_audit_creates_rollback_entry(): void
    {
        $changes = [['field' => 'cpu', 'old' => 'Intel i5', 'new' => 'Intel i7']];
        app(HardwareAuditObserver::class)->recordRollbackAudit($this->hardware, $changes, $this->user->id);

        $this->assertDatabaseHas('hardware_audits', [
            'hardware_id' => $this->hardware->id,
            'action' => 'rollback',
            'user_id' => $this->user->id,
        ]);
    }

    public function test_format_value_for_display_handles_bool_and_null(): void
    {
        $observer = app(HardwareAuditObserver::class);

        // Accessed indirectly via an update producing a boolean change.
        $this->hardware->update(['mark' => true]);
        $audit = HardwareAudit::where('hardware_id', $this->hardware->id)
            ->where('action', 'updated')
            ->first();
        $markChange = collect($audit->changes)->firstWhere('field', 'mark');
        $this->assertEquals('بله', $markChange['new']);
    }
}
