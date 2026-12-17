<?php

namespace Tests\Feature;

use App\Exceptions\HardwareWriteException;
use App\Models\Hardware;
use App\Models\Person;
use App\Models\Unit;
use App\Services\HardwareWriteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2274: the hardware write service re-checks existence and organizational
 * scope inside its transaction under a `FOR UPDATE` person-row lock, so a
 * stale caller snapshot (person deleted or transferred between the validation
 * pre-check and the write) cannot produce an orphan or out-of-scope row.
 */
covers(HardwareWriteService::class);

class HardwareWriteServiceTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    private Unit $accessibleUnit;

    private Unit $otherUnit;

    private Person $accessiblePerson;

    private Person $otherPerson;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedLookupTables();

        $this->accessibleUnit = Unit::factory()->create();
        $this->otherUnit = Unit::factory()->create();
        $this->accessiblePerson = Person::factory()->create(['u_id' => $this->accessibleUnit->id]);
        $this->otherPerson = Person::factory()->create(['u_id' => $this->otherUnit->id]);
    }

    public function test_create_rechecks_scope_before_writing(): void
    {
        try {
            app(HardwareWriteService::class)->create([
                'n_code' => $this->otherPerson->n_code,
                'pc_name' => 'OUT_OF_SCOPE_CREATE',
            ], [$this->accessibleUnit->id]);
            $this->fail('Expected an out-of-scope hardware create to be refused.');
        } catch (HardwareWriteException $e) {
            $this->assertSame(HardwareWriteException::PERSON_OUT_OF_SCOPE, $e->reason);
        }

        $this->assertSame(0, Hardware::where('n_code', $this->otherPerson->n_code)->count());
    }

    public function test_create_rejects_a_person_deleted_before_the_write(): void
    {
        $nCode = $this->accessiblePerson->n_code;
        $this->accessiblePerson->delete();

        try {
            app(HardwareWriteService::class)->create([
                'n_code' => $nCode,
                'pc_name' => 'MISSING_PERSON_CREATE',
            ], [$this->accessibleUnit->id]);
            $this->fail('Expected a hardware create for a deleted person to be refused.');
        } catch (HardwareWriteException $e) {
            $this->assertSame(HardwareWriteException::PERSON_MISSING, $e->reason);
        }

        $this->assertSame(0, Hardware::where('n_code', $nCode)->count());
    }

    public function test_update_rechecks_current_and_destination_scope_before_writing(): void
    {
        $hardware = Hardware::create([
            'n_code' => $this->accessiblePerson->n_code,
            'pc_name' => 'SCOPE_TARGET',
        ]);

        // Destination person moved out of the caller's accessible units after
        // the route/form pre-check: the update must be refused and the row unchanged.
        try {
            app(HardwareWriteService::class)->update(
                $hardware,
                ['n_code' => $this->otherPerson->n_code, 'pc_name' => 'SCOPE_TARGET'],
                [$this->accessibleUnit->id],
            );
            $this->fail('Expected an out-of-scope destination person to be refused.');
        } catch (HardwareWriteException $e) {
            $this->assertSame(HardwareWriteException::PERSON_OUT_OF_SCOPE, $e->reason);
            $this->assertFalse($e->forCurrentPerson);
        }
        $this->assertSame($this->accessiblePerson->n_code, $hardware->fresh()->n_code);

        // Current person is now outside the caller's scope: even a payload
        // without n_code must not update the hardware.
        $outOfScopeHardware = Hardware::create([
            'n_code' => $this->otherPerson->n_code,
            'pc_name' => 'CURRENT_PERSON_OUT_OF_SCOPE',
        ]);

        try {
            app(HardwareWriteService::class)->update(
                $outOfScopeHardware,
                ['pc_name' => 'SHOULD_NOT_SAVE'],
                [$this->accessibleUnit->id],
            );
            $this->fail('Expected a hardware update for an out-of-scope current person to be refused.');
        } catch (HardwareWriteException $e) {
            $this->assertSame(HardwareWriteException::PERSON_OUT_OF_SCOPE, $e->reason);
            $this->assertTrue($e->forCurrentPerson);
        }
        $this->assertSame('CURRENT_PERSON_OUT_OF_SCOPE', $outOfScopeHardware->fresh()->pc_name);
    }

    public function test_update_rejects_missing_destination_person_and_missing_hardware(): void
    {
        $hardware = Hardware::create([
            'n_code' => $this->accessiblePerson->n_code,
            'pc_name' => 'MISSING_TARGET',
        ]);

        try {
            app(HardwareWriteService::class)->update(
                $hardware,
                ['n_code' => '9999999999', 'pc_name' => 'MISSING_TARGET'],
                [$this->accessibleUnit->id],
            );
            $this->fail('Expected a hardware update to a deleted destination person to be refused.');
        } catch (HardwareWriteException $e) {
            $this->assertSame(HardwareWriteException::PERSON_MISSING, $e->reason);
            $this->assertFalse($e->forCurrentPerson);
        }
        $this->assertSame($this->accessiblePerson->n_code, $hardware->fresh()->n_code);

        $staleHardware = Hardware::create([
            'n_code' => $this->accessiblePerson->n_code,
            'pc_name' => 'STALE_HARDWARE',
        ]);
        $staleHardware->delete();

        try {
            app(HardwareWriteService::class)->update(
                $staleHardware,
                ['pc_name' => 'SHOULD_NOT_SAVE'],
                [$this->accessibleUnit->id],
            );
            $this->fail('Expected an update to a deleted hardware row to be refused.');
        } catch (HardwareWriteException $e) {
            $this->assertSame(HardwareWriteException::HARDWARE_MISSING, $e->reason);
        }
    }
}
