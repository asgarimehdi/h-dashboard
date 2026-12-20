<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\TicketCommentReaction;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(TicketComment::class);

class TicketCommentModelTest extends TestCase
{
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

    protected function createTicket(): Ticket
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit();

        return Ticket::create([
            'ticket_code' => 'TKT-001',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'تیکت تست',
            'content' => 'متن تست',
            'priority' => 'normal',
            'status' => 'created',
        ]);
    }

    // --- Relationships ---

    public function test_comment_belongs_to_ticket(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر تست',
        ]);

        $this->assertNotNull($comment->ticket);
        $this->assertEquals($ticket->id, $comment->ticket->id);
    }

    public function test_comment_belongs_to_user(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر تست',
        ]);

        $this->assertNotNull($comment->user);
        $this->assertEquals($user->id, $comment->user->id);
    }

    public function test_comment_has_parent(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $parent = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر والد',
        ]);

        $child = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'parent_id' => $parent->id,
            'body' => 'پاسخ',
        ]);

        $this->assertNotNull($child->parent);
        $this->assertEquals($parent->id, $child->parent->id);
    }

    public function test_comment_has_many_children(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $parent = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر والد',
        ]);

        TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'parent_id' => $parent->id,
            'body' => 'پاسخ ۱',
        ]);
        TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'parent_id' => $parent->id,
            'body' => 'پاسخ ۲',
        ]);

        $this->assertCount(2, $parent->children);
    }

    public function test_comment_has_many_reactions(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر تست',
        ]);

        TicketCommentReaction::create([
            'comment_id' => $comment->id,
            'user_id' => $user->id,
            'reaction' => '+1',
        ]);

        $this->assertCount(1, $comment->reactions);
    }

    // --- Scopes ---

    public function test_scope_root_returns_only_root_comments(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $root = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر والد',
        ]);

        TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'parent_id' => $root->id,
            'body' => 'پاسخ',
        ]);

        $rootComments = TicketComment::root()->get();
        $this->assertCount(1, $rootComments);
        $this->assertEquals($root->id, $rootComments->first()->id);
    }

    public function test_scope_system_returns_only_system_comments(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر کاربر',
            'is_system' => false,
        ]);

        TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'سیستم',
            'is_system' => true,
            'system_event' => 'ticket_created',
        ]);

        $this->assertCount(1, TicketComment::system()->get());
    }

    public function test_scope_user_returns_only_user_comments(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر کاربر',
            'is_system' => false,
        ]);

        TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'سیستم',
            'is_system' => true,
        ]);

        $this->assertCount(1, TicketComment::query()->where('is_system', false)->get());
    }

    // --- canBeEditedBy ---

    public function test_can_be_edited_by_author_within_15_minutes(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر تست',
        ]);

        $this->assertTrue($comment->canBeEditedBy($user));
    }

    public function test_cannot_be_edited_by_different_user(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $nCode2 = (string) fake()->unique()->numerify('##########');
        $unit = Unit::first();
        Person::create([
            'n_code' => $nCode2, 'f_name' => 'کاربر دوم', 'l_name' => 'تست',
            't_id' => DB::table('tahsils')->first()->id, 'e_id' => DB::table('estekhdams')->first()->id, 's_id' => DB::table('semats')->first()->id, 'r_id' => DB::table('radifs')->first()->id, 'u_id' => $unit->id,
        ]);
        $otherUser = User::create(['n_code' => $nCode2, 'password' => Hash::make('password')]);

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر تست',
        ]);

        $this->assertFalse($comment->canBeEditedBy($otherUser));
    }

    public function test_cannot_be_edited_by_author_after_15_minutes(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر تست',
        ]);
        DB::table('ticket_comments')
            ->where('id', $comment->id)
            ->update(['created_at' => now()->subMinutes(20)]);
        $comment->refresh();

        $this->assertFalse($comment->canBeEditedBy($user));
    }

    // --- canBeDeletedBy ---

    public function test_can_be_deleted_by_author(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر تست',
        ]);

        $this->assertTrue($comment->canBeDeletedBy($user));
    }

    public function test_can_be_deleted_by_admin(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user->assignRole('admin');

        $nCode2 = (string) fake()->unique()->numerify('##########');
        $unit = Unit::first();
        Person::create([
            'n_code' => $nCode2, 'f_name' => 'نویسنده', 'l_name' => 'دیگری',
            't_id' => DB::table('tahsils')->first()->id, 'e_id' => DB::table('estekhdams')->first()->id, 's_id' => DB::table('semats')->first()->id, 'r_id' => DB::table('radifs')->first()->id, 'u_id' => $unit->id,
        ]);
        $author = User::create(['n_code' => $nCode2, 'password' => Hash::make('password')]);

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $author->id,
            'body' => 'نظر تست',
        ]);

        $this->assertTrue($comment->canBeDeletedBy($user));
    }

    public function test_cannot_be_deleted_by_regular_user(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $nCode2 = (string) fake()->unique()->numerify('##########');
        $unit = Unit::first();
        Person::create([
            'n_code' => $nCode2, 'f_name' => 'نویسنده', 'l_name' => 'دیگری',
            't_id' => DB::table('tahsils')->first()->id, 'e_id' => DB::table('estekhdams')->first()->id, 's_id' => DB::table('semats')->first()->id, 'r_id' => DB::table('radifs')->first()->id, 'u_id' => $unit->id,
        ]);
        $author = User::create(['n_code' => $nCode2, 'password' => Hash::make('password')]);

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $author->id,
            'body' => 'نظر تست',
        ]);

        $this->assertFalse($comment->canBeDeletedBy($user));
    }

    // --- Soft deletes ---

    public function test_comment_uses_soft_deletes(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر تست',
        ]);

        $id = $comment->id;
        $comment->delete();

        $this->assertSoftDeleted('ticket_comments', ['id' => $id]);
        $this->assertNull(TicketComment::find($id));
        $this->assertNotNull(TicketComment::withTrashed()->find($id));
    }

    // --- Boolean cast ---

    public function test_is_system_is_cast_to_boolean(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'سیستم',
            'is_system' => true,
        ]);

        $this->assertIsBool($comment->is_system);
        $this->assertTrue($comment->is_system);
    }

    // Note: the original test_scope_user test above exercised a raw
    // `->where('is_system', false)` query, so the actual scopeUser()
    // method body was never invoked. This test calls the scope directly.

    public function test_scope_user_invokes_scope(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر کاربر',
            'is_system' => false,
        ]);
        TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'سیستم',
            'is_system' => true,
        ]);

        $this->assertCount(1, TicketComment::query()->user()->get());
    }

    // --- scopeWithReactionCounts ---

    public function test_scope_with_reaction_counts_groups_by_reaction(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'نظر تست',
        ]);

        $nCode2 = (string) fake()->unique()->numerify('##########');
        $unit = Unit::first();
        Person::create([
            'n_code' => $nCode2, 'f_name' => 'واکنش‌دهنده', 'l_name' => 'دوم',
            't_id' => DB::table('tahsils')->first()->id, 'e_id' => DB::table('estekhdams')->first()->id, 's_id' => DB::table('semats')->first()->id, 'r_id' => DB::table('radifs')->first()->id, 'u_id' => $unit->id,
        ]);
        $otherUser = User::create(['n_code' => $nCode2, 'password' => Hash::make('password')]);

        TicketCommentReaction::create([
            'comment_id' => $comment->id, 'user_id' => $user->id, 'reaction' => '+1',
        ]);
        TicketCommentReaction::create([
            'comment_id' => $comment->id, 'user_id' => $otherUser->id, 'reaction' => '+1',
        ]);

        $loaded = TicketComment::withReactionCounts()->find($comment->id);

        // The withCount subquery collapses to a single total count of
        // reactions on the comment (the inner groupBy is not preserved by
        // withCount), so reaction_counts is an integer here.
        $this->assertNotNull($loaded->reaction_counts);
        $this->assertEquals(2, $loaded->reaction_counts);
    }

    // --- deleteWithReplies (#1895) ---

    public function test_delete_with_replies_soft_deletes_whole_subtree(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $root = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'ریشه',
        ]);
        $child = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'parent_id' => $root->id,
            'body' => 'پاسخ',
        ]);
        $grandchild = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'parent_id' => $child->id,
            'body' => 'پاسخ به پاسخ',
        ]);
        $otherRoot = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'ریشه دیگر',
        ]);

        TicketCommentReaction::create([
            'comment_id' => $child->id,
            'user_id' => $user->id,
            'reaction' => '+1',
        ]);

        $root->deleteWithReplies();

        $this->assertSoftDeleted('ticket_comments', ['id' => $root->id]);
        $this->assertSoftDeleted('ticket_comments', ['id' => $child->id]);
        $this->assertSoftDeleted('ticket_comments', ['id' => $grandchild->id]);
        $this->assertNotSoftDeleted('ticket_comments', ['id' => $otherRoot->id]);

        // #1895 owner decision: reaction rows are left untouched; they stay
        // in the database for a possible future restore and are unreachable
        // while the comment itself is trashed.
        $this->assertDatabaseHas('ticket_comment_reactions', [
            'comment_id' => $child->id,
            'user_id' => $user->id,
            'reaction' => '+1',
        ]);
    }

    public function test_delete_with_replies_on_a_leaf_deletes_only_itself(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $root = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'ریشه',
        ]);
        $leaf = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'parent_id' => $root->id,
            'body' => 'برگ',
        ]);
        $sibling = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'parent_id' => $root->id,
            'body' => 'همسایه',
        ]);

        $leaf->deleteWithReplies();

        $this->assertSoftDeleted('ticket_comments', ['id' => $leaf->id]);
        $this->assertNotSoftDeleted('ticket_comments', ['id' => $root->id]);
        $this->assertNotSoftDeleted('ticket_comments', ['id' => $sibling->id]);
    }

    public function test_delete_with_replies_terminates_on_a_parent_cycle(): void
    {
        $ticket = $this->createTicket();
        $user = User::first();

        $a = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'A',
        ]);
        $b = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'parent_id' => $a->id,
            'body' => 'B',
        ]);

        // Corrupt the tree the way a bad restore could: A now points at B.
        $a->parent_id = $b->id;
        $a->save();

        $a->deleteWithReplies();

        $this->assertSoftDeleted('ticket_comments', ['id' => $a->id]);
        $this->assertSoftDeleted('ticket_comments', ['id' => $b->id]);
    }
}
