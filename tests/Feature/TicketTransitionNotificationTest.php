<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Ticket;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #1909: assignment notifies the assignee, acceptance/completion notifies the
 * ticket creator. Every assertion is scoped by notification `type`, never by a
 * global row count, so unrelated notifications cannot mask a regression.
 */
class TicketTransitionNotificationTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    /**
     * A plain user attached to $unit — `createUserWithUnit()` creates its own
     * unit, so a second party on a *specific* unit needs this. Defaults to an
     * eligible ticket expert (#2467): the assign predicate requires both
     * view (`view_assigned_tickets|view_all_tickets`) and act
     * (`create_ticket|manage_unit_tickets`) permissions.
     *
     * @param  list<string>  $permissions
     */
    private function teammateOnUnit(Unit $unit, array $permissions = ['view_assigned_tickets', 'create_ticket']): User
    {
        $person = Person::factory()->create(['u_id' => $unit->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeTicket(Unit $unit, ?User $creator, array $overrides = []): Ticket
    {
        return Ticket::create(array_merge([
            'ticket_code' => 'T'.fake()->unique()->numerify('######'),
            'user_id' => $creator?->id,
            'unit_id' => $unit->id,
            'subject' => 'موضوع اعلان',
            'content' => 'محتوای اعلان',
            'priority' => 'normal',
            'status' => 'created',
        ], $overrides));
    }

    private function notificationsOfType(string $type): int
    {
        return DB::table('notifications')->where('type', $type)->count();
    }

    private function notificationsOfTypeFor(string $type, int $userId): int
    {
        return DB::table('notifications')
            ->where('type', $type)
            ->where('user_id', $userId)
            ->count();
    }

    /**
     * The same `FOR UPDATE` probe fake used by `TicketApiTest`, so a rolled-back
     * accept can be exercised without a second connection.
     */
    private function fakeLockedTicketRow(?object $row): void
    {
        /** @var DatabaseManager $inner */
        $inner = DB::getFacadeRoot();

        DB::swap(new class(app(), app('db.factory'), $inner, $row) extends DatabaseManager
        {
            public function __construct($app, $factory, private DatabaseManager $inner, private ?object $row)
            {
                parent::__construct($app, $factory);
            }

            public function connection($name = null)
            {
                return $this->inner->connection($name);
            }

            public function select($query, $bindings = [], $useReadPdo = true)
            {
                if (str_contains($query, 'FOR UPDATE')) {
                    return $this->row === null ? [] : [$this->row];
                }

                return $this->inner->connection()->select($query, $bindings, $useReadPdo);
            }
        });
    }

    // =====================================================================
    // assign (API) → assignee
    // =====================================================================

    public function test_api_assign_notifies_the_assignee_once(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $assignee = $this->teammateOnUnit($unit);
        $ticket = $this->makeTicket($unit, $actor);

        $token = $this->createApiToken($actor, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/assign", ['assignee_id' => $assignee->id], $token)
            ->assertStatus(200);

        $this->assertSame(1, $this->notificationsOfTypeFor('ticket_assigned', $assignee->id));
        $this->assertSame(1, $this->notificationsOfType('ticket_assigned'));

        $row = DB::table('notifications')
            ->where('type', 'ticket_assigned')
            ->where('user_id', $assignee->id)
            ->first();

        $this->assertSame('تیکت به شما ارجاع شد', $row->title);
        $this->assertStringContainsString($ticket->ticket_code, (string) $row->body);
        $this->assertSame(['ticket_id' => $ticket->id], json_decode((string) $row->data, true));
    }

    public function test_api_assign_to_self_sends_no_notification(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->makeTicket($unit, $actor);

        $token = $this->createApiToken($actor, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/assign", ['assignee_id' => $actor->id], $token)
            ->assertStatus(200);

        $this->assertSame(0, $this->notificationsOfType('ticket_assigned'));
    }

    public function test_api_assign_on_closed_ticket_sends_no_notification(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $assignee = $this->teammateOnUnit($unit);
        $ticket = $this->makeTicket($unit, $actor, ['status' => 'completed']);

        $token = $this->createApiToken($actor, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/assign", ['assignee_id' => $assignee->id], $token)
            ->assertStatus(422);

        $this->assertSame(0, $this->notificationsOfType('ticket_assigned'));
    }

    /**
     * #2434 (a): a repeated assign to the same person on an already forwarded
     * ticket is a no-op under the lock — one Activity row and one notification
     * for the one real assignment.
     */
    public function test_api_repeated_assign_to_same_assignee_is_a_noop(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $assignee = $this->teammateOnUnit($unit);
        $ticket = $this->makeTicket($unit, $actor);

        $token = $this->createApiToken($actor, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/assign", ['assignee_id' => $assignee->id], $token)
            ->assertStatus(200);

        $this->apiPost("/api/tickets/{$ticket->id}/assign", ['assignee_id' => $assignee->id], $token)
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'forwarded')
            ->assertJsonPath('data.current_assignee_id', $assignee->id);

        $activities = DB::table('task_activities')
            ->where('ticket_id', $ticket->id)
            ->where('action', 'assigned')
            ->get();

        $this->assertCount(1, $activities);
        $this->assertSame($actor->id, (int) $activities[0]->user_id);
        $this->assertSame($assignee->id, (int) $activities[0]->to_user_id);
        $this->assertSame(1, $this->notificationsOfTypeFor('ticket_assigned', $assignee->id));
        $this->assertSame(1, $this->notificationsOfType('ticket_assigned'));
    }

    /**
     * #2434 (b): A -> B -> A are three real hand-offs: each writes its own
     * Activity and notifies the recipient, so the event-scoped dedupe key
     * never suppresses a later assignment to the same person.
     */
    public function test_api_reassignment_to_the_same_assignee_notifies_again_for_each_real_event(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $first = $this->teammateOnUnit($unit);
        $second = $this->teammateOnUnit($unit);
        $ticket = $this->makeTicket($unit, $actor);

        $token = $this->createApiToken($actor, ['tickets:write']);

        $this->apiPost("/api/tickets/{$ticket->id}/assign", ['assignee_id' => $first->id], $token)
            ->assertStatus(200);
        $this->apiPost("/api/tickets/{$ticket->id}/assign", ['assignee_id' => $second->id], $token)
            ->assertStatus(200);
        $this->apiPost("/api/tickets/{$ticket->id}/assign", ['assignee_id' => $first->id], $token)
            ->assertStatus(200);

        $activities = DB::table('task_activities')
            ->where('ticket_id', $ticket->id)
            ->where('action', 'assigned')
            ->orderBy('id')
            ->get();

        $this->assertCount(3, $activities);
        $this->assertSame([$first->id, $second->id, $first->id], $activities->map(fn ($row): int => (int) $row->to_user_id)->all());
        $this->assertSame([$actor->id, $actor->id, $actor->id], $activities->map(fn ($row): int => (int) $row->user_id)->all());

        $firstName = trim($first->person->f_name.' '.$first->person->l_name);
        $secondName = trim($second->person->f_name.' '.$second->person->l_name);

        $this->assertStringContainsString($firstName, (string) $activities[0]->description);
        $this->assertStringContainsString($firstName, (string) $activities[1]->description);
        $this->assertStringContainsString($secondName, (string) $activities[1]->description);
        $this->assertStringContainsString($secondName, (string) $activities[2]->description);
        $this->assertStringContainsString($firstName, (string) $activities[2]->description);

        $this->assertSame(2, $this->notificationsOfTypeFor('ticket_assigned', $first->id));
        $this->assertSame(1, $this->notificationsOfTypeFor('ticket_assigned', $second->id));
        $this->assertSame(3, $this->notificationsOfType('ticket_assigned'));
        $this->assertSame(
            3,
            DB::table('notifications')->where('type', 'ticket_assigned')->distinct()->count('dedupe_key')
        );
    }

    /**
     * #2434 (c): assign back to `forwarded` clears `accepted_at`, in the DB and
     * API payload, including when the same assignee keeps the ticket (that is
     * a real transition, not the no-op).
     */
    public function test_api_assign_clears_accepted_at_when_returning_to_forwarded(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $assignee = $this->teammateOnUnit($unit);
        $ticket = $this->makeTicket($unit, $actor, [
            'status' => 'accepted',
            'current_assignee_id' => $assignee->id,
            'accepted_at' => now()->subDay()->startOfSecond(),
        ]);

        $token = $this->createApiToken($actor, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/assign", ['assignee_id' => $assignee->id], $token)
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'forwarded')
            ->assertJsonPath('data.accepted_at', null);

        $fresh = $ticket->fresh();
        $this->assertSame('forwarded', $fresh->status);
        $this->assertSame($assignee->id, $fresh->current_assignee_id);
        $this->assertNull($fresh->accepted_at);
        $this->assertSame(1, DB::table('task_activities')
            ->where('ticket_id', $ticket->id)
            ->where('action', 'assigned')
            ->count());
    }

    /**
     * #2434 (d): a rejected assign (403 out-of-scope or 422 closed) writes no
     * Activity and sends no notification.
     */
    public function test_api_failed_assign_writes_no_activity_and_sends_no_notification(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $assignee = $this->teammateOnUnit($unit);
        ['user' => $foreign] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');

        $open = $this->makeTicket($unit, $actor);
        $closed = $this->makeTicket($unit, $actor, ['status' => 'completed']);

        $token = $this->createApiToken($actor, ['tickets:write']);

        $this->apiPost("/api/tickets/{$open->id}/assign", ['assignee_id' => $foreign->id], $token)
            ->assertStatus(403);
        $this->apiPost("/api/tickets/{$closed->id}/assign", ['assignee_id' => $assignee->id], $token)
            ->assertStatus(422);

        $this->assertSame(0, DB::table('task_activities')->whereIn('ticket_id', [$open->id, $closed->id])->count());
        $this->assertSame(0, $this->notificationsOfType('ticket_assigned'));
        $this->assertSame('created', $open->fresh()->status);
        $this->assertSame('completed', $closed->fresh()->status);
    }

    /**
     * #2434 owner decision 3: notification dispatch runs after the commit and a
     * queue/bus failure must not turn a committed assignment into a 500.
     */
    public function test_api_assign_survives_notification_dispatch_failure(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $assignee = $this->teammateOnUnit($unit);
        $ticket = $this->makeTicket($unit, $actor);

        $this->mock(Dispatcher::class, function ($mock): void {
            $mock->shouldReceive('dispatch')->andThrow(new \RuntimeException('queue unavailable'));
        });
        Log::spy();

        $token = $this->createApiToken($actor, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/assign", ['assignee_id' => $assignee->id], $token)
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'forwarded')
            ->assertJsonPath('data.current_assignee_id', $assignee->id);

        $fresh = $ticket->fresh();
        $this->assertSame('forwarded', $fresh->status);
        $this->assertSame($assignee->id, $fresh->current_assignee_id);
        $this->assertSame(1, DB::table('task_activities')
            ->where('ticket_id', $ticket->id)
            ->where('action', 'assigned')
            ->count());
        $this->assertSame(0, $this->notificationsOfType('ticket_assigned'));
        Log::shouldHaveReceived('error')
            ->with('Ticket assignment notification dispatch failed', \Mockery::on(fn ($context): bool => ($context['ticket_id'] ?? null) === $ticket->id))
            ->once();
    }

    // =====================================================================
    // accept (API + Livewire) → creator
    // =====================================================================

    public function test_api_accept_notifies_the_creator_once(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $creator = $this->teammateOnUnit($unit);
        $ticket = $this->makeTicket($unit, $creator, [
            'status' => 'forwarded',
            'current_assignee_id' => $actor->id,
        ]);

        $token = $this->createApiToken($actor, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token)
            ->assertStatus(200);

        $this->assertSame(1, $this->notificationsOfTypeFor('ticket_accepted', $creator->id));
        $this->assertSame(1, $this->notificationsOfType('ticket_accepted'));

        $row = DB::table('notifications')
            ->where('type', 'ticket_accepted')
            ->where('user_id', $creator->id)
            ->first();

        $this->assertSame('تیکت شما پذیرفته شد', $row->title);
        $this->assertSame(['ticket_id' => $ticket->id], json_decode((string) $row->data, true));
    }

    public function test_api_accept_by_creator_sends_no_notification(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->makeTicket($unit, $actor, [
            'status' => 'forwarded',
            'current_assignee_id' => $actor->id,
        ]);

        $token = $this->createApiToken($actor, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token)
            ->assertStatus(200);

        $this->assertSame(0, $this->notificationsOfType('ticket_accepted'));
    }

    public function test_livewire_accept_notifies_the_creator_once(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'create_ticket']);
        $this->actingAs($actor);

        $creator = $this->teammateOnUnit($unit);
        $ticket = $this->makeTicket($unit, $creator, [
            'status' => 'created',
            'current_assignee_id' => $actor->id,
        ]);

        Livewire::test('tickets.inbox')
            ->call('acceptTicket', $ticket->id)
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت پذیرفته شد';
            });

        $this->assertSame(1, $this->notificationsOfTypeFor('ticket_accepted', $creator->id));
        $this->assertSame(1, $this->notificationsOfType('ticket_accepted'));
    }

    public function test_failed_accept_creates_no_notification(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $creator = $this->teammateOnUnit($unit);
        $ticket = $this->makeTicket($unit, $creator, [
            'status' => 'forwarded',
            'current_assignee_id' => $actor->id,
        ]);

        // The locked row says `accepted`: the transition is rejected, so the
        // service returns before registering its afterCommit callback.
        $this->fakeLockedTicketRow((object) [
            'id' => $ticket->id,
            'unit_id' => $ticket->unit_id,
            'status' => 'accepted',
            'current_assignee_id' => $actor->id,
        ]);

        $token = $this->createApiToken($actor, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token)
            ->assertStatus(422);

        $this->assertSame(0, $this->notificationsOfType('ticket_accepted'));
        $this->assertSame('forwarded', $ticket->fresh()->status);
    }

    // =====================================================================
    // complete (API + Livewire) → creator
    // =====================================================================

    public function test_api_complete_notifies_the_creator_once(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $creator = $this->teammateOnUnit($unit);
        $ticket = $this->makeTicket($unit, $creator, [
            'status' => 'accepted',
            'current_assignee_id' => $actor->id,
        ]);

        $token = $this->createApiToken($actor, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/complete", [], $token)
            ->assertStatus(200);

        $this->assertSame(1, $this->notificationsOfTypeFor('ticket_completed', $creator->id));
        $this->assertSame(1, $this->notificationsOfType('ticket_completed'));

        $row = DB::table('notifications')
            ->where('type', 'ticket_completed')
            ->where('user_id', $creator->id)
            ->first();

        $this->assertSame('تیکت شما مختومه شد', $row->title);
        $this->assertSame(['ticket_id' => $ticket->id], json_decode((string) $row->data, true));
    }

    public function test_api_complete_by_creator_sends_no_notification(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->makeTicket($unit, $actor, [
            'status' => 'accepted',
            'current_assignee_id' => $actor->id,
        ]);

        $token = $this->createApiToken($actor, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/complete", [], $token)
            ->assertStatus(200);

        $this->assertSame(0, $this->notificationsOfType('ticket_completed'));
    }

    public function test_livewire_complete_notifies_the_creator_once(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($actor);

        $creator = $this->teammateOnUnit($unit);
        $ticket = $this->makeTicket($unit, $creator, [
            'status' => 'accepted',
            'current_assignee_id' => $actor->id,
        ]);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('completionNote', 'گزارش نهایی تست')
            ->call('submitAction')
            ->assertDispatched('swal');

        $this->assertSame(1, $this->notificationsOfTypeFor('ticket_completed', $creator->id));
        $this->assertSame(1, $this->notificationsOfType('ticket_completed'));
    }

    // =====================================================================
    // no double notification on the forward path
    // =====================================================================

    public function test_livewire_forward_does_not_send_ticket_assigned(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($actor);

        $target = Unit::create([
            'name' => 'واحد مقصد اعلان',
            'is_active' => true,
            'can_receive_tickets' => true,
        ]);
        $recipient = $this->teammateOnUnit($target);

        $ticket = $this->makeTicket($unit, $actor);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('forwardNote', 'لطفا بررسی شود')
            ->call('forward');

        // The existing forward notification is unchanged, and the new
        // assignment type never fires on this path.
        $this->assertSame(1, $this->notificationsOfTypeFor('ticket_forwarded', $recipient->id));
        $this->assertSame(0, $this->notificationsOfType('ticket_assigned'));
    }

    // =====================================================================
    // creator == assignee on the accept step
    // =====================================================================

    /**
     * #2434 owner decision 1: forward returns the ticket to `forwarded`, so the
     * previous acceptance timestamp is cleared in both the locked write and
     * the API response.
     */
    public function test_api_forward_clears_accepted_at_and_records_forwarded_activity(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);
        $recipient = $this->teammateOnUnit($target);
        $ticket = $this->makeTicket($unit, $actor, [
            'status' => 'accepted',
            'current_assignee_id' => $actor->id,
            'accepted_at' => now()->subDay()->startOfSecond(),
        ]);

        $token = $this->createApiToken($actor, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
        ], $token)
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'forwarded')
            ->assertJsonPath('data.accepted_at', null);

        $fresh = $ticket->fresh();
        $this->assertSame('forwarded', $fresh->status);
        $this->assertSame($target->id, $fresh->unit_id);
        $this->assertNull($fresh->current_assignee_id);
        $this->assertNull($fresh->accepted_at);
        $this->assertSame(1, DB::table('task_activities')
            ->where('ticket_id', $ticket->id)
            ->where('action', 'forwarded')
            ->count());
        $this->assertSame(1, $this->notificationsOfTypeFor('ticket_forwarded', $recipient->id));
    }

    public function test_assign_to_creator_then_accept_by_creator_sends_only_assignment(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $creator = $this->teammateOnUnit($unit);
        $ticket = $this->makeTicket($unit, $creator);

        $actorToken = $this->createApiToken($actor, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/assign", ['assignee_id' => $creator->id], $actorToken)
            ->assertStatus(200);

        $creatorToken = $this->createApiToken($creator, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $creatorToken)
            ->assertStatus(200);

        $this->assertSame(1, $this->notificationsOfTypeFor('ticket_assigned', $creator->id));
        $this->assertSame(0, $this->notificationsOfType('ticket_accepted'));
    }
}
