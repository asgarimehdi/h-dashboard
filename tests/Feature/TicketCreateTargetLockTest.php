<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Ticket;
use App\Models\Unit;
use App\Models\User;
use App\Rules\TicketTargetUnit;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2344 F10: ticket creation validated target-unit eligibility in the adapter,
 * BEFORE opening its transaction, and never re-checked under a lock. A
 * concurrent deactivation / capability toggle committed in that window let the
 * ticket, its todo and its unit-wide notification fan-out land in a unit that
 * no longer receives tickets.
 *
 * Mirrors #2307 (forward): the destination row is locked inside the create
 * transaction and `TicketTargetUnit::isEligible()` is re-applied to the locked
 * row before any insert.
 */
class TicketCreateTargetLockTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // #2411: legacy suite exercises the Tickets-enabled surface.
        config(['features.tickets' => true]);
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    private function makeTarget(string $name = 'واحد مقصد مسابقه'): Unit
    {
        return Unit::create([
            'name' => $name,
            'is_active' => true,
            'can_receive_tickets' => true,
        ]);
    }

    private function addRecipient(Unit $unit): User
    {
        $person = Person::factory()->create(['u_id' => $unit->id]);
        $recipient = User::factory()->create(['n_code' => $person->n_code]);
        $recipient->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        return $recipient;
    }

    /**
     * Flip the target flag right AFTER the validator's eligibility EXISTS query
     * has passed — the exact seam between adapter validation and the create
     * transaction's locked re-check.
     */
    private function flipAfterValidation(Unit $target, string $column, bool &$flipped): void
    {
        DB::listen(function ($query) use ($target, $column, &$flipped): void {
            if ($flipped) {
                return;
            }

            $sql = strtolower($query->sql);

            if (! str_contains($sql, 'select exists')
                || ! str_contains($sql, '"can_receive_tickets"')
                || ! str_contains($sql, '"is_active"')) {
                return;
            }

            $flipped = true;
            DB::table('units')->where('id', $target->id)->update([$column => false]);
        });
    }

    private function assertNothingCreated(): void
    {
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('todos', 0);
        $this->assertDatabaseCount('task_activities', 0);
        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_web_create_refuses_a_target_that_stops_being_eligible_after_validation(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket']);
        Session::put('current_unit_id', $unit->id);

        $target = $this->makeTarget();
        $this->addRecipient($target);

        $component = Livewire::actingAs($user)->test('tickets.create')
            ->set('unit_id', $target->id)
            ->set('subject', 'موضوع تست قفل مقصد')
            ->set('content', 'محتوای تست برای بررسی بازبینی صلاحیت مقصد');

        $flipped = false;
        $this->flipAfterValidation($target, 'can_receive_tickets', $flipped);

        $component->call('saveTicket')->assertHasErrors(['unit_id']);

        $this->assertTrue($flipped, 'the flip must happen between validation and the locked re-check');
        $this->assertSame(
            TicketTargetUnit::INELIGIBLE_REFUSAL,
            $component->errors()->first('unit_id'),
        );
        $this->assertNothingCreated();
        $this->assertDatabaseMissing('tickets', ['unit_id' => $target->id]);
    }

    public function test_api_create_refuses_a_target_that_stops_being_eligible_after_validation(): void
    {
        ['user' => $user] = $this->createUserWithUnit(
            ['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'],
            'admin',
        );
        $target = $this->makeTarget();
        $this->addRecipient($target);

        $token = $this->createApiToken($user, ['tickets:write']);

        $flipped = false;
        $this->flipAfterValidation($target, 'is_active', $flipped);

        $response = $this->apiPost('/api/tickets', [
            'subject' => 'موضوع تست قفل مقصد API',
            'content' => 'محتوای تست برای بررسی بازبینی صلاحیت مقصد',
            'priority' => 'normal',
            'unit_id' => $target->id,
        ], $token);

        $this->assertTrue($flipped, 'the flip must happen between validation and the locked re-check');
        $response->assertStatus(422)
            ->assertJsonValidationErrors('unit_id')
            ->assertJsonPath('errors.unit_id.0', TicketTargetUnit::INELIGIBLE_REFUSAL)
            ->assertJsonPath('message', TicketTargetUnit::INELIGIBLE_REFUSAL);

        $this->assertNothingCreated();
        $this->assertDatabaseMissing('tickets', ['unit_id' => $target->id]);
    }
}
