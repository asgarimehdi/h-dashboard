<?php

namespace Tests\Feature;

use App\Models\Hardware;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Services\CacheInvalidationServiceInterface;
use App\Services\PersonDeletionOutcome;
use App\Services\PersonService;
use App\Services\PersonUpdateOutcome;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #1896 — `PersonService::update()` is the single write path for a person
 * update that may transfer units. `persons.u_id` and the linked user's
 * `user_units.is_primary` must move together, and a no-op edit must leave the
 * pivot and the access cache alone.
 */
covers(PersonService::class);

class PersonServiceTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected Unit $unitA;

    protected Unit $unitB;

    protected Person $person;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedLookupTables();

        $this->unitA = Unit::create(['name' => 'واحد الف']);
        $this->unitB = Unit::create(['name' => 'واحد ب']);

        $nCode = (string) fake()->unique()->numerify('##########');
        $this->person = Person::create([
            'n_code' => $nCode, 'f_name' => 'علی', 'l_name' => 'احمدی',
            't_id' => 1, 'e_id' => 1, 's_id' => 1, 'r_id' => 1, 'u_id' => $this->unitA->id,
        ]);
        $this->user = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $this->user->units()->attach($this->unitA->id, ['role' => 'staff', 'is_primary' => true]);

        // Re-read the person: `create()` leaves `wasRecentlyCreated` true on the
        // in-memory instance, which makes every later `saved` event bump the
        // `unit_hierarchy` cache version (Person::saved) and would mask the
        // no-op contract this suite pins.
        $this->person = $this->person->fresh();
    }

    public function test_update_without_unit_change_leaves_pivot_and_cache_untouched(): void
    {
        $cache = app(CacheInvalidationServiceInterface::class);
        $versionBefore = $cache->getVersion('unit_hierarchy');

        $this->assertSame(
            PersonUpdateOutcome::Updated,
            app(PersonService::class)->update($this->person, ['f_name' => 'رضا'], [$this->unitA->id])
        );
        $this->assertSame(
            PersonUpdateOutcome::Updated,
            app(PersonService::class)->update($this->person, ['f_name' => 'رضا', 'u_id' => $this->unitA->id], [$this->unitA->id])
        );

        $this->assertSame('رضا', $this->person->fresh()->f_name);
        $this->assertSame($this->unitA->id, $this->user->fresh()->primaryUnit()?->id);
        $this->assertSame(1, DB::table('user_units')->where('user_id', $this->user->id)->count());
        $this->assertSame($versionBefore, $cache->getVersion('unit_hierarchy'));
    }

    public function test_update_transfer_moves_primary_unit(): void
    {
        $this->assertSame(
            PersonUpdateOutcome::Updated,
            app(PersonService::class)->update($this->person, ['u_id' => $this->unitB->id], [$this->unitA->id, $this->unitB->id])
        );

        $this->assertSame($this->unitB->id, $this->person->fresh()->u_id);
        $this->assertSame($this->unitB->id, $this->user->fresh()->primaryUnit()?->id);
        $this->assertSame(
            [$this->unitB->id],
            DB::table('user_units')
                ->where('user_id', $this->user->id)
                ->where('is_primary', true)
                ->pluck('unit_id')
                ->all()
        );
    }

    /**
     * #1896: the person update and the pivot sync share one transaction, so a
     * failing pivot write must roll the `u_id` change back too.
     *
     * No real constraint can be violated by `setPrimaryUnit()` (the partial
     * unique index is preserved by its clear-then-set order and every FK is
     * pre-validated), so force the failure with a temporary CHECK constraint.
     * `RefreshDatabase` wraps the test in a transaction, which makes the
     * service's `DB::transaction` a savepoint: the failure rolls back to it and
     * the outer transaction survives, so the constraint can be dropped again.
     */
    public function test_failed_pivot_write_rolls_back_the_person_update(): void
    {
        DB::statement(
            'ALTER TABLE user_units ADD CONSTRAINT person_transfer_block_primary '.
            "CHECK (NOT is_primary OR unit_id <> {$this->unitB->id})"
        );

        try {
            app(PersonService::class)->update($this->person, ['u_id' => $this->unitB->id], [$this->unitA->id, $this->unitB->id]);
            $this->fail('pivot write was expected to fail');
        } catch (QueryException) {
            // expected
        } finally {
            DB::statement('ALTER TABLE user_units DROP CONSTRAINT IF EXISTS person_transfer_block_primary');
        }

        $this->assertSame($this->unitA->id, $this->person->fresh()->u_id);
        $this->assertSame($this->unitA->id, $this->user->fresh()->primaryUnit()?->id);
        $this->assertDatabaseMissing('user_units', [
            'user_id' => $this->user->id,
            'unit_id' => $this->unitB->id,
        ]);
    }

    public function test_update_refuses_when_the_locked_row_is_out_of_scope(): void
    {
        // Simulate a concurrent transfer that committed after the model was
        // bound: the stale model still says unitA, the locked row says unitB.
        DB::table('persons')->where('id', $this->person->id)->update(['u_id' => $this->unitB->id]);

        $outcome = app(PersonService::class)->update($this->person, ['f_name' => 'رضا'], [$this->unitA->id]);

        $this->assertSame(PersonUpdateOutcome::OutOfScope, $outcome);
        $this->assertSame('علی', $this->person->fresh()->f_name);
        $this->assertSame($this->unitB->id, $this->person->fresh()->u_id);
        $this->assertSame($this->unitA->id, $this->user->fresh()->primaryUnit()?->id);
        $this->assertSame(1, DB::table('user_units')->where('user_id', $this->user->id)->count());
    }

    public function test_update_refuses_a_destination_unit_out_of_scope(): void
    {
        $outcome = app(PersonService::class)->update(
            $this->person,
            ['u_id' => $this->unitB->id, 'f_name' => 'رضا'],
            [$this->unitA->id],
        );

        $this->assertSame(PersonUpdateOutcome::DestinationOutOfScope, $outcome);
        $this->assertSame('علی', $this->person->fresh()->f_name);
        $this->assertSame($this->unitA->id, $this->person->fresh()->u_id);
        $this->assertSame($this->unitA->id, $this->user->fresh()->primaryUnit()?->id);
        $this->assertSame(1, DB::table('user_units')->where('user_id', $this->user->id)->count());
    }

    public function test_update_returns_deleted_when_the_row_vanished_before_the_lock(): void
    {
        $person = Person::create([
            'n_code' => (string) fake()->unique()->numerify('##########'),
            'f_name' => 'علی',
            'l_name' => 'احمدی',
            't_id' => $this->person->t_id,
            'e_id' => $this->person->e_id,
            's_id' => $this->person->s_id,
            'r_id' => $this->person->r_id,
            'u_id' => $this->unitA->id,
        ]);

        DB::table('persons')->where('id', $person->id)->delete();

        $this->assertSame(
            PersonUpdateOutcome::Deleted,
            app(PersonService::class)->update($person, ['f_name' => 'رضا'], [$this->unitA->id])
        );
    }

    public function test_update_refuses_when_n_code_changed_under_the_lock(): void
    {
        $oldNCode = (string) fake()->unique()->numerify('##########');
        $newNCode = (string) fake()->unique()->numerify('##########');
        $person = Person::create([
            'n_code' => $oldNCode,
            'f_name' => 'علی',
            'l_name' => 'احمدی',
            't_id' => $this->person->t_id,
            'e_id' => $this->person->e_id,
            's_id' => $this->person->s_id,
            'r_id' => $this->person->r_id,
            'u_id' => $this->unitA->id,
        ]);

        DB::table('persons')->where('id', $person->id)->update(['n_code' => $newNCode]);

        $this->assertSame(
            PersonUpdateOutcome::NCodeChanged,
            app(PersonService::class)->update($person, ['f_name' => 'رضا'], [$this->unitA->id])
        );
        $this->assertSame($newNCode, $person->fresh()->n_code);
        $this->assertSame('علی', $person->fresh()->f_name);
    }

    public function test_delete_rechecks_scope_before_deleting(): void
    {
        $outcome = app(PersonService::class)->delete($this->person, [$this->unitB->id]);

        $this->assertSame(PersonDeletionOutcome::OutOfScope, $outcome);
        $this->assertDatabaseHas('persons', ['id' => $this->person->id]);
    }

    public function test_delete_refuses_when_hardware_exists(): void
    {
        Hardware::factory()->create(['n_code' => $this->person->n_code]);

        $outcome = app(PersonService::class)->delete($this->person, [$this->unitA->id]);

        $this->assertSame(PersonDeletionOutcome::HardwareExists, $outcome);
        $this->assertDatabaseHas('persons', ['id' => $this->person->id]);
        $this->assertDatabaseHas('hardwares', ['n_code' => $this->person->n_code]);
    }
}
