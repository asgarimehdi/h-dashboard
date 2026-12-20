<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2378: API ticket writes must re-check unit scope against the LOCKED row's
 * unit_id. A concurrent committed forward can move the ticket to a unit
 * outside the caller's scope between route-model binding and the lock; the
 * waiting write must lose with the existing 403 instead of landing on the
 * other unit's ticket (including deleting it).
 */
class TicketLockScopeRaceTest extends TestCase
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
        Storage::fake('local');
        Session::flush();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeTicket(User $user, Unit $unit, string $status = 'created', array $overrides = []): Ticket
    {
        return Ticket::create(array_merge([
            'ticket_code' => 'T-2378-'.fake()->unique()->numerify('#####'),
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Original',
            'content' => 'Original body',
            'priority' => 'normal',
            'status' => $status,
            'current_assignee_id' => null,
        ], $overrides));
    }

    /**
     * @return array{user: User, unit: Unit, token: string}
     */
    private function actor(): array
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(
            ['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'],
            'admin',
        );

        return ['user' => $user, 'unit' => $unit, 'token' => $this->createApiToken($user, ['tickets:read', 'tickets:write'])];
    }

    private function createSecondUserInUnit(Unit $unit): User
    {
        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode, 'f_name' => 'A', 'l_name' => 'B',
            't_id' => DB::table('tahsils')->first()->id,
            'e_id' => DB::table('estekhdams')->first()->id,
            's_id' => DB::table('semats')->first()->id,
            'r_id' => DB::table('radifs')->first()->id,
            'u_id' => $unit->id,
        ]);
        $user = User::factory()->create(['n_code' => $nCode]);
        $user->assignRole('admin');
        $user->givePermissionTo(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets']);
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        return $user;
    }

    /**
     * Make every raw `FOR UPDATE` probe return the given fabricated row.
     * Same mechanism as TicketApiTest::fakeLockedTicketRow().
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

    private function lockedRow(Ticket $ticket, int $unitId, string $status, ?int $assigneeId = null): object
    {
        return (object) [
            'id' => $ticket->id,
            'status' => $status,
            'current_assignee_id' => $assigneeId,
            'archived_at' => null,
            'unit_id' => $unitId,
        ];
    }

    public function test_update_locked_row_out_of_scope_returns_403_and_preserves_ticket(): void
    {
        ['user' => $user, 'unit' => $unit, 'token' => $token] = $this->actor();
        $otherUnit = Unit::factory()->create();
        $ticket = $this->makeTicket($user, $unit, 'created', ['current_assignee_id' => $user->id]);

        $this->fakeLockedTicketRow($this->lockedRow($ticket, $otherUnit->id, 'forwarded', null));

        $this->apiPut("/api/tickets/{$ticket->id}", ['subject' => 'Hijacked'], $token)
            ->assertStatus(403)
            ->assertJson(['message' => 'Unit not accessible.']);

        $fresh = $ticket->fresh();
        $this->assertSame('Original', $fresh->subject);
        $this->assertSame($unit->id, $fresh->unit_id);
    }

    public function test_destroy_locked_row_out_of_scope_returns_403_and_keeps_ticket(): void
    {
        ['user' => $user, 'unit' => $unit, 'token' => $token] = $this->actor();
        $otherUnit = Unit::factory()->create();
        $ticket = $this->makeTicket($user, $unit);

        $this->fakeLockedTicketRow($this->lockedRow($ticket, $otherUnit->id, 'forwarded', null));

        $this->apiDelete("/api/tickets/{$ticket->id}", $token)
            ->assertStatus(403)
            ->assertJson(['message' => 'Unit not accessible.']);

        $this->assertDatabaseHas('tickets', ['id' => $ticket->id, 'unit_id' => $unit->id]);
        $this->assertDatabaseMissing('activity_logs', [
            'type' => 'deleted',
            'subject_type' => Ticket::class,
            'subject_id' => $ticket->id,
        ]);
    }

    public function test_assign_locked_row_out_of_scope_returns_403_and_does_not_notify(): void
    {
        ['user' => $user, 'unit' => $unit, 'token' => $token] = $this->actor();
        $teammate = $this->createSecondUserInUnit($unit);
        $otherUnit = Unit::factory()->create();
        $ticket = $this->makeTicket($user, $unit, 'created', ['current_assignee_id' => $user->id]);

        $this->fakeLockedTicketRow($this->lockedRow($ticket, $otherUnit->id, 'forwarded', null));

        $this->apiPost("/api/tickets/{$ticket->id}/assign", ['assignee_id' => $teammate->id], $token)
            ->assertStatus(403)
            ->assertJson(['message' => 'Unit not accessible.']);

        $fresh = $ticket->fresh();
        $this->assertSame($user->id, $fresh->current_assignee_id);
        $this->assertSame('created', $fresh->status);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_reject_locked_row_out_of_scope_returns_403_and_keeps_ticket(): void
    {
        ['user' => $user, 'unit' => $unit, 'token' => $token] = $this->actor();
        $otherUnit = Unit::factory()->create();
        $ticket = $this->makeTicket($user, $unit);

        $this->fakeLockedTicketRow($this->lockedRow($ticket, $otherUnit->id, 'forwarded', null));

        $this->apiPost("/api/tickets/{$ticket->id}/reject", [], $token)
            ->assertStatus(403)
            ->assertJson(['message' => 'Unit not accessible.']);

        $this->assertSame('created', $ticket->fresh()->status);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'rejected',
        ]);
    }

    public function test_forward_locked_row_out_of_scope_returns_403_and_keeps_ticket(): void
    {
        ['user' => $user, 'unit' => $unit, 'token' => $token] = $this->actor();
        $otherUnit = Unit::factory()->create();
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);
        $ticket = $this->makeTicket($user, $unit);

        $this->fakeLockedTicketRow($this->lockedRow($ticket, $otherUnit->id, 'forwarded', null));

        $this->apiPost("/api/tickets/{$ticket->id}/forward", ['unit_id' => $target->id], $token)
            ->assertStatus(403)
            ->assertJson(['message' => 'Unit not accessible.']);

        $fresh = $ticket->fresh();
        $this->assertSame($unit->id, $fresh->unit_id);
        $this->assertSame('created', $fresh->status);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_accept_locked_row_out_of_scope_returns_403_even_for_assignee(): void
    {
        ['user' => $user, 'unit' => $unit, 'token' => $token] = $this->actor();
        $otherUnit = Unit::factory()->create();
        $ticket = $this->makeTicket($user, $unit, 'created', ['current_assignee_id' => $user->id]);

        $this->fakeLockedTicketRow($this->lockedRow($ticket, $otherUnit->id, 'created', $user->id));

        $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token)
            ->assertStatus(403)
            ->assertJson(['message' => 'Unit not accessible.']);

        $fresh = $ticket->fresh();
        $this->assertSame('created', $fresh->status);
        $this->assertNull($fresh->accepted_at);
    }

    public function test_complete_locked_row_out_of_scope_returns_403_even_for_assignee(): void
    {
        ['user' => $user, 'unit' => $unit, 'token' => $token] = $this->actor();
        $otherUnit = Unit::factory()->create();
        $ticket = $this->makeTicket($user, $unit, 'accepted', [
            'current_assignee_id' => $user->id,
            'accepted_at' => now(),
        ]);

        $this->fakeLockedTicketRow($this->lockedRow($ticket, $otherUnit->id, 'accepted', $user->id));

        $this->apiPost("/api/tickets/{$ticket->id}/complete", [], $token)
            ->assertStatus(403)
            ->assertJson(['message' => 'Unit not accessible.']);

        $fresh = $ticket->fresh();
        $this->assertSame('accepted', $fresh->status);
        $this->assertNull($fresh->completed_at);
    }

    public function test_comment_store_locked_row_out_of_scope_returns_403_and_writes_nothing(): void
    {
        ['user' => $user, 'unit' => $unit, 'token' => $token] = $this->actor();
        $otherUnit = Unit::factory()->create();
        $ticket = $this->makeTicket($user, $unit);

        $this->fakeLockedTicketRow($this->lockedRow($ticket, $otherUnit->id, 'forwarded', null));

        $this->apiPost("/api/tickets/{$ticket->id}/comments", ['body' => 'Hijacked comment'], $token)
            ->assertStatus(403)
            ->assertJson(['message' => 'Ticket not accessible.']);

        $this->assertDatabaseMissing('ticket_comments', ['ticket_id' => $ticket->id]);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_comment_update_destroy_react_unreact_locked_row_out_of_scope_return_403(): void
    {
        ['user' => $user, 'unit' => $unit, 'token' => $token] = $this->actor();
        $otherUnit = Unit::factory()->create();
        $ticket = $this->makeTicket($user, $unit);
        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'Original comment',
        ]);

        $this->fakeLockedTicketRow($this->lockedRow($ticket, $otherUnit->id, 'forwarded', null));

        $this->apiPut("/api/tickets/{$ticket->id}/comments/{$comment->id}", ['body' => 'Hijacked'], $token)
            ->assertStatus(403)
            ->assertJson(['message' => 'Comment not accessible.']);

        $this->apiPost("/api/tickets/{$ticket->id}/comments/{$comment->id}/react", ['reaction' => 'heart'], $token)
            ->assertStatus(403)
            ->assertJson(['message' => 'Comment not accessible.']);

        $this->forgetGuards();
        $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])->deleteJson("/api/tickets/{$ticket->id}/comments/{$comment->id}/react", ['reaction' => 'heart'])
            ->assertStatus(403)
            ->assertJson(['message' => 'Comment not accessible.']);

        $this->apiDelete("/api/tickets/{$ticket->id}/comments/{$comment->id}", $token)
            ->assertStatus(403)
            ->assertJson(['message' => 'Comment not accessible.']);

        $this->assertSame('Original comment', $comment->fresh()->body);
        $this->assertNotSoftDeleted('ticket_comments', ['id' => $comment->id]);
    }

    public function test_attachment_upload_locked_row_out_of_scope_returns_403_and_removes_file(): void
    {
        ['user' => $user, 'unit' => $unit, 'token' => $token] = $this->actor();
        $otherUnit = Unit::factory()->create();
        $ticket = $this->makeTicket($user, $unit);
        $url = route('api.tickets.attachments.store', ['ticket' => $ticket->id]);

        $this->fakeLockedTicketRow($this->lockedRow($ticket, $otherUnit->id, 'forwarded', null));

        $this->forgetGuards();
        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->post($url, [
            'file' => UploadedFile::fake()->create('damage.jpg', 10, 'image/jpeg'),
        ]);

        $response->assertStatus(403)
            ->assertJson(['message' => 'Ticket not accessible.']);

        $this->assertDatabaseCount('attachments', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_locked_row_in_scope_but_different_unit_allows_operation(): void
    {
        ['user' => $user, 'unit' => $unit, 'token' => $token] = $this->actor();
        $childUnit = Unit::factory()->create(['parent_id' => $unit->id]);
        $ticket = $this->makeTicket($user, $unit, 'created', ['current_assignee_id' => $user->id]);

        // The locked row moved to a descendant unit — different from the bound
        // model's unit, but still inside the caller's accessible set.
        $this->fakeLockedTicketRow($this->lockedRow($ticket, $childUnit->id, 'created', $user->id));

        $this->apiPut("/api/tickets/{$ticket->id}", ['subject' => 'Allowed'], $token)
            ->assertStatus(200)
            ->assertJson(['data' => ['subject' => 'Allowed']]);

        $this->assertSame('Allowed', $ticket->fresh()->subject);
    }
}
