<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\TicketCommentReaction;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Functional tests for the Ticket Comments & Threaded Discussion system
 * (issue #222 / PR #268).
 *
 * Covers: create, threaded reply, list, author-only edit (15 min window),
 * authorization (403 for non-author), reactions add/remove, soft delete.
 */
covers(TicketComment::class);

class TicketCommentTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected $unit;

    protected $user;

    protected $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        // #2411: legacy suite exercises the Tickets-enabled surface.
        config(['features.tickets' => true]);
        $this->seedLookupTables();
        Session::flush();

        // Ensure permissions and roles exist for testing (Issue #323)
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Permission::firstOrCreate(['name' => 'create_ticket']);
        Permission::firstOrCreate(['name' => 'view_assigned_tickets']);
        Permission::firstOrCreate(['name' => 'view_all_tickets']);
        Permission::firstOrCreate(['name' => 'manage_unit_tickets']);
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $adminRole->syncPermissions(Permission::all());

        $tId = DB::table('tahsils')->first()->id;
        $eId = DB::table('estekhdams')->first()->id;
        $sId = DB::table('semats')->first()->id;
        $rId = DB::table('radifs')->first()->id;

        $this->unit = Unit::create(['name' => 'Test Unit']);
        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode, 'f_name' => 'علی', 'l_name' => 'محمدی',
            't_id' => $tId, 'e_id' => $eId, 's_id' => $sId, 'r_id' => $rId,
            'u_id' => $this->unit->id,
        ]);
        $this->user = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $this->user->assignRole('admin');
        $this->user->givePermissionTo(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
        Session::put('current_unit_id', $this->unit->id);

        $this->ticket = Ticket::create([
            'ticket_code' => 'TC-'.fake()->unique()->numerify('#####'),
            'subject' => 'Test Subject', 'content' => 'Desc',
            'unit_id' => $this->unit->id,
            'user_id' => $this->user->id,
        ]);
    }

    public function test_can_create_comment(): void
    {
        $token = $this->createApiToken($this->user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'اولین کامنت',
        ], $token);

        $response->assertStatus(201)
            ->assertJsonPath('data.body', 'اولین کامنت');
        $this->assertDatabaseHas('ticket_comments', [
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->user->id,
            'body' => 'اولین کامنت',
            'parent_id' => null,
        ]);
    }

    public function test_can_reply_to_comment(): void
    {
        $token = $this->createApiToken($this->user, ['tickets:read', 'tickets:write']);
        $parent = $this->apiPost("/api/tickets/{$this->ticket->id}/comments", ['body' => 'پدر'], $token)->json('data');

        $response = $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'پاسخ',
            'parent_id' => $parent['id'],
        ], $token);

        $response->assertStatus(201)
            ->assertJsonPath('data.parent_id', $parent['id']);
    }

    public function test_can_list_comments(): void
    {
        $token = $this->createApiToken($this->user, ['tickets:read', 'tickets:write']);
        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", ['body' => 'یک'], $token);
        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", ['body' => 'دو'], $token);

        $response = $this->apiGet("/api/tickets/{$this->ticket->id}/comments", $token);
        $response->assertStatus(200)
            ->assertJsonCount(2, 'data');
    }

    public function test_author_can_update_within_15min(): void
    {
        $token = $this->createApiToken($this->user, ['tickets:read', 'tickets:write']);
        $comment = $this->apiPost("/api/tickets/{$this->ticket->id}/comments", ['body' => 'قبل'], $token)->json('data');

        $response = $this->apiPut("/api/tickets/{$this->ticket->id}/comments/{$comment['id']}", [
            'body' => 'بعد',
        ], $token);
        $response->assertStatus(200)
            ->assertJsonPath('data.body', 'بعد');
    }

    public function test_other_user_cannot_update(): void
    {
        $token = $this->createApiToken($this->user, ['tickets:read', 'tickets:write']);
        $comment = $this->apiPost("/api/tickets/{$this->ticket->id}/comments", ['body' => 'قبل'], $token)->json('data');

        // Another user in same unit (needs a person row - FK constraint)
        $nCode2 = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode2, 'f_name' => 'رضا', 'l_name' => 'احمدی',
            't_id' => DB::table('tahsils')->first()->id,
            'e_id' => DB::table('estekhdams')->first()->id,
            's_id' => DB::table('semats')->first()->id,
            'r_id' => DB::table('radifs')->first()->id,
            'u_id' => $this->unit->id,
        ]);
        $other = User::create(['n_code' => $nCode2, 'password' => Hash::make('x')]);
        $other->assignRole('admin');
        $other->givePermissionTo(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $other->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

        $otherToken = $this->createApiToken($other, ['tickets:read', 'tickets:write']);
        $response = $this->apiPut("/api/tickets/{$this->ticket->id}/comments/{$comment['id']}", [
            'body' => 'دزدی',
        ], $otherToken);
        $response->assertStatus(403);
    }

    public function test_can_add_and_remove_reaction(): void
    {
        $token = $this->createApiToken($this->user, ['tickets:read', 'tickets:write']);
        $comment = $this->apiPost("/api/tickets/{$this->ticket->id}/comments", ['body' => 'ریاکشن'], $token)->json('data');

        $response = $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment['id']}/react", [
            'reaction' => '+1',
        ], $token);
        $response->assertStatus(200);
        $this->assertDatabaseHas('ticket_comment_reactions', [
            'comment_id' => $comment['id'],
            'user_id' => $this->user->id,
            'reaction' => '+1',
        ]);

        $this->forgetGuards();
        $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])->deleteJson("/api/tickets/{$this->ticket->id}/comments/{$comment['id']}/react", [
            'reaction' => '+1',
        ])->assertStatus(200);
        $this->assertDatabaseMissing('ticket_comment_reactions', [
            'comment_id' => $comment['id'],
            'user_id' => $this->user->id,
        ]);
    }

    /**
     * #1177: `children()` must not carry eager loads of its own — a `with()`
     * inside the relation definition forces every consumer to pay for it.
     * Callers that render author names opt in explicitly
     * (`children.user.person` in the Livewire thread and in the API
     * controller).
     */
    public function test_children_relation_does_not_force_eager_loads(): void
    {
        $root = TicketComment::create([
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->user->id,
            'body' => 'والد',
        ]);
        TicketComment::create([
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->user->id,
            'parent_id' => $root->id,
            'body' => 'پاسخ',
        ]);

        $child = $root->children()->firstOrFail();

        $this->assertFalse($child->relationLoaded('user'));
    }

    public function test_can_soft_delete_comment(): void
    {
        $token = $this->createApiToken($this->user, ['tickets:read', 'tickets:write']);
        $comment = $this->apiPost("/api/tickets/{$this->ticket->id}/comments", ['body' => 'حذف'], $token)->json('data');

        $this->apiDelete("/api/tickets/{$this->ticket->id}/comments/{$comment['id']}", $token)
            ->assertStatus(200);

        $this->assertSoftDeleted('ticket_comments', ['id' => $comment['id']]);
    }

    // ─── #2284: closed tickets are immutable for comments and reactions ─────

    /**
     * @return array<string, array{string, bool}>
     */
    public static function closedTicketStateProvider(): array
    {
        return [
            'completed' => ['completed', false],
            'rejected' => ['rejected', false],
            'archived' => ['created', true],
        ];
    }

    private function closeTicket(string $status, bool $archived): void
    {
        $attributes = ['status' => $status];

        if ($status === 'completed') {
            $attributes['completed_at'] = now();
        }

        if ($archived) {
            $attributes['archived_at'] = now();
        }

        $this->ticket->update($attributes);
    }

    #[DataProvider('closedTicketStateProvider')]
    public function test_comment_store_is_rejected_on_a_closed_ticket(string $status, bool $archived): void
    {
        $token = $this->createApiToken($this->user, ['tickets:read', 'tickets:write']);
        $this->closeTicket($status, $archived);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'کامنت روی تیکت بسته',
        ], $token)
            ->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be edited.']);

        $this->assertDatabaseMissing('ticket_comments', [
            'ticket_id' => $this->ticket->id,
            'body' => 'کامنت روی تیکت بسته',
        ]);
    }

    #[DataProvider('closedTicketStateProvider')]
    public function test_comment_update_is_rejected_on_a_closed_ticket(string $status, bool $archived): void
    {
        $token = $this->createApiToken($this->user, ['tickets:read', 'tickets:write']);
        $comment = TicketComment::create([
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->user->id,
            'body' => 'قبل از بستن',
        ]);

        $this->closeTicket($status, $archived);

        $this->apiPut("/api/tickets/{$this->ticket->id}/comments/{$comment->id}", [
            'body' => 'بعد از بستن',
        ], $token)
            ->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be edited.']);

        $this->assertDatabaseHas('ticket_comments', [
            'id' => $comment->id,
            'body' => 'قبل از بستن',
        ]);
    }

    #[DataProvider('closedTicketStateProvider')]
    public function test_comment_destroy_is_rejected_on_a_closed_ticket(string $status, bool $archived): void
    {
        $token = $this->createApiToken($this->user, ['tickets:read', 'tickets:write']);
        $comment = TicketComment::create([
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->user->id,
            'body' => 'حذف روی تیکت بسته',
        ]);

        $this->closeTicket($status, $archived);

        $this->apiDelete("/api/tickets/{$this->ticket->id}/comments/{$comment->id}", $token)
            ->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be edited.']);

        $this->assertNotSoftDeleted('ticket_comments', ['id' => $comment->id]);
    }

    #[DataProvider('closedTicketStateProvider')]
    public function test_comment_reaction_is_rejected_on_a_closed_ticket(string $status, bool $archived): void
    {
        $token = $this->createApiToken($this->user, ['tickets:read', 'tickets:write']);
        $comment = TicketComment::create([
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->user->id,
            'body' => 'واکنش روی تیکت بسته',
        ]);

        $this->closeTicket($status, $archived);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", [
            'reaction' => '+1',
        ], $token)
            ->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be edited.']);

        $this->assertDatabaseMissing('ticket_comment_reactions', [
            'comment_id' => $comment->id,
            'user_id' => $this->user->id,
            'reaction' => '+1',
        ]);
    }

    #[DataProvider('closedTicketStateProvider')]
    public function test_comment_reaction_removal_is_rejected_on_a_closed_ticket(string $status, bool $archived): void
    {
        $token = $this->createApiToken($this->user, ['tickets:read', 'tickets:write']);
        $comment = TicketComment::create([
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->user->id,
            'body' => 'برداشتن واکنش روی تیکت بسته',
        ]);
        TicketCommentReaction::create([
            'comment_id' => $comment->id,
            'user_id' => $this->user->id,
            'reaction' => '+1',
        ]);

        $this->closeTicket($status, $archived);

        $this->forgetGuards();
        $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])->deleteJson("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", [
            'reaction' => '+1',
        ])
            ->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be edited.']);

        $this->assertDatabaseHas('ticket_comment_reactions', [
            'comment_id' => $comment->id,
            'user_id' => $this->user->id,
            'reaction' => '+1',
        ]);
    }
}
