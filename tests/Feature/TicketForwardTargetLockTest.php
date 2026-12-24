<?php

namespace Tests\Feature;

use App\Models\TaskActivity;
use App\Models\Ticket;
use App\Models\Unit;
use App\Models\User;
use App\Rules\TicketTargetUnit;
use App\Services\TicketTransitionFailure;
use App\Services\TicketTransitionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2307 (audit #2266 F-12): the destination unit was validated in the adapter,
 * BEFORE `TicketTransitionService::forward()` opened its transaction and took
 * its locks. A concurrent `toggleTicketCapability`/deactivation could commit in
 * that window, and the forward then moved the ticket into a unit that no
 * longer receives tickets (and wrote the preloaded, possibly renamed unit name
 * into the activity description).
 *
 * The service now locks the destination row inside the forward transaction and
 * re-applies the shared `TicketTargetUnit` predicate to the locked row, so the
 * eligibility at commit time — not the eligibility the adapter saw — decides.
 *
 * Each race test runs the interleaving sequentially on purpose: the competing
 * writer's COMMIT is what the forward transaction's READ COMMITTED snapshot
 * sees, so "validate passes → competing write commits → forward runs" is the
 * exact state that produced the violation (two overlapping processes are not
 * needed to observe visibility). `test_forward_takes_the_destination_lock_after_the_ticket_lock`
 * pins the lock itself, which is what serialises a truly simultaneous toggle.
 */
class TicketForwardTargetLockTest extends TestCase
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
     * @param  array<string>  $permissions
     * @return array{user: User, unit: Unit}
     */
    private function actor(array $permissions = ['view_assigned_tickets', 'manage_unit_tickets']): array
    {
        return $this->createUserWithUnit($permissions, 'admin');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeTicket(User $user, Unit $unit, array $overrides = []): Ticket
    {
        return Ticket::create(array_merge([
            'ticket_code' => 'T'.fake()->unique()->numerify('######'),
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'موضوع ارجاع',
            'content' => 'متن تیکت',
            'priority' => 'normal',
            'status' => 'created',
            'current_assignee_id' => $user->id,
        ], $overrides));
    }

    private function makeTarget(string $name = 'واحد مقصد'): Unit
    {
        return Unit::create([
            'name' => $name,
            'is_active' => true,
            'can_receive_tickets' => true,
        ]);
    }

    /**
     * The adapter's `TicketTargetUnit` validation — the gate the issue says
     * ran outside the transaction.
     */
    private function passesTargetValidation(int $unitId): bool
    {
        return Validator::make(
            ['unit_id' => $unitId],
            ['unit_id' => [new TicketTargetUnit]],
        )->passes();
    }

    private function assertTicketUnmoved(Ticket $ticket, Unit $origin, User $assignee): void
    {
        $ticket->refresh();

        $this->assertSame($origin->id, $ticket->unit_id);
        $this->assertSame('created', $ticket->status);
        $this->assertSame($assignee->id, $ticket->current_assignee_id);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
        $this->assertSame(0, DB::table('notifications')->where('type', 'ticket_forwarded')->count());
    }

    public function test_forward_refuses_a_destination_that_stopped_accepting_tickets_after_validation(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->actor();
        $target = $this->makeTarget();
        $ticket = $this->makeTicket($user, $unit);

        // The adapter's validation sees an eligible destination...
        $this->assertTrue($this->passesTargetValidation($target->id));

        // ...and another session commits `toggleTicketCapability` before the
        // forward transaction takes the lock.
        Unit::query()->whereKey($target->id)->update(['can_receive_tickets' => false]);

        $result = app(TicketTransitionService::class)->forward($ticket, $user->id, $target->id);

        $this->assertFalse($result->ok);
        $this->assertTrue($result->has(TicketTransitionFailure::IneligibleTarget));
        $this->assertTicketUnmoved($ticket, $unit, $user);
    }

    public function test_forward_refuses_a_destination_deactivated_after_validation(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->actor();
        $target = $this->makeTarget();
        $ticket = $this->makeTicket($user, $unit);

        $this->assertTrue($this->passesTargetValidation($target->id));

        Unit::query()->whereKey($target->id)->update(['is_active' => false]);

        $result = app(TicketTransitionService::class)->forward($ticket, $user->id, $target->id);

        $this->assertFalse($result->ok);
        $this->assertTrue($result->has(TicketTransitionFailure::IneligibleTarget));
        $this->assertTicketUnmoved($ticket, $unit, $user);
    }

    public function test_forward_refuses_a_destination_deleted_after_validation(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->actor();
        $target = $this->makeTarget();
        $ticket = $this->makeTicket($user, $unit);

        $this->assertTrue($this->passesTargetValidation($target->id));

        DB::table('units')->where('id', $target->id)->delete();

        // A deleted destination must be a typed refusal, not an FK 500.
        $result = app(TicketTransitionService::class)->forward($ticket, $user->id, $target->id);

        $this->assertFalse($result->ok);
        $this->assertTrue($result->has(TicketTransitionFailure::MissingTargetUnit));
        $this->assertTicketUnmoved($ticket, $unit, $user);
    }

    public function test_forward_takes_the_destination_lock_after_the_ticket_lock(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->actor();
        $target = $this->makeTarget();
        $ticket = $this->makeTicket($user, $unit);

        /** @var list<string> $sql */
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = (string) $query->sql;
        });

        $result = app(TicketTransitionService::class)->forward($ticket, $user->id, $target->id);
        $this->assertTrue($result->ok);

        // `lockTicket()` is raw SQL (unquoted table), the unit lock is Eloquent.
        $ticketLock = $this->firstLockingIndex($sql, 'from tickets');
        $unitLock = $this->firstLockingIndex($sql, 'from "units"');

        $this->assertNotNull($ticketLock, 'the ticket row must be locked');
        $this->assertNotNull($unitLock, 'the destination unit row must be locked FOR UPDATE');
        $this->assertLessThan($unitLock, $ticketLock, 'lock order must stay tickets -> destination unit');
    }

    public function test_forward_records_the_destination_name_read_under_the_lock(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->actor();
        $target = $this->makeTarget('نام پیش از تغییر');
        $ticket = $this->makeTicket($user, $unit);

        $this->assertTrue($this->passesTargetValidation($target->id));

        // A concurrent rename after validation; the activity row must carry the
        // locked row's name, not the adapter's preload.
        Unit::query()->whereKey($target->id)->update(['name' => 'نام پس از تغییر']);

        $result = app(TicketTransitionService::class)->forward($ticket, $user->id, $target->id, 'یادداشت');
        $this->assertTrue($result->ok);

        $activity = TaskActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('action', 'forwarded')
            ->firstOrFail();

        $this->assertStringContainsString('نام پس از تغییر', (string) $activity->description);
        $this->assertSame($target->id, $ticket->fresh()->unit_id);
    }

    /**
     * #2442 decision 3: an attachment-bearing web forward opts out of the
     * same-unit no-op. The adapter already stored the file before the service
     * transaction, so the normal transition must still run and record the
     * Activity + attachment row instead of orphaning the file.
     */
    public function test_forward_repeat_to_current_unit_with_attachments_still_records_activity_and_attachment(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->actor();
        $unit->update(['is_active' => true, 'can_receive_tickets' => true]);

        $ticket = $this->makeTicket($user, $unit, [
            'status' => 'forwarded',
            'current_assignee_id' => $user->id,
            'accepted_at' => now()->subHour(),
        ]);

        $result = app(TicketTransitionService::class)->forward(
            $ticket,
            $user->id,
            $unit->id,
            'یادداشت پیوست',
            [['path' => 'attachments/keep.pdf', 'file_name' => 'keep.pdf', 'file_size' => 123]],
        );

        $this->assertTrue($result->ok);

        $fresh = $ticket->fresh();
        $this->assertSame('forwarded', $fresh->status);
        $this->assertSame($unit->id, $fresh->unit_id);
        $this->assertNull($fresh->current_assignee_id);
        $this->assertNull($fresh->accepted_at);

        $activity = TaskActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('action', 'forwarded')
            ->sole();

        $this->assertDatabaseHas('attachments', [
            'ticket_id' => $ticket->id,
            'activity_id' => $activity->id,
            'file_path' => 'attachments/keep.pdf',
            'file_name' => 'keep.pdf',
            'file_size' => 123,
        ]);
        $this->assertSame(1, DB::table('notifications')
            ->where('type', 'ticket_forwarded')
            ->count());
    }

    /**
     * @param  list<string>  $sql
     */
    private function firstLockingIndex(array $sql, string $needle): ?int
    {
        foreach ($sql as $index => $statement) {
            $lower = strtolower($statement);

            if (str_contains($lower, $needle) && str_contains($lower, 'for update')) {
                return $index;
            }
        }

        return null;
    }
}
