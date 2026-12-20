<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\TicketCommentReaction;
use App\Models\Unit;
use App\Models\User;
use App\Services\CacheInvalidationServiceInterface;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use RuntimeException;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2305 (audit #2266 F-11): creating a comment or a reaction and writing its
 * notifications must be one atomic unit. A failed notification fan-out used to
 * leave the domain row committed (or, in the test harness, behind) with a 500
 * and no/partial notifications.
 *
 * The failure is injected at the SQL boundary (`beforeExecuting`) so the
 * rollback under test is a real database rollback, not a PHP guard.
 */
class TicketCommentAtomicityTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    private User $actor;

    private User $recipient;

    private Unit $unit;

    private Ticket $ticket;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        // #2411: legacy suite exercises the Tickets-enabled surface.
        config(['features.tickets' => true]);
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
        Session::flush();

        ['user' => $this->actor, 'unit' => $this->unit] = $this->createUserWithUnit(
            ['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'],
            'admin',
        );

        $this->recipient = $this->createScopedUser();

        $this->ticket = Ticket::create([
            'ticket_code' => 'TC-ATOM-'.fake()->unique()->numerify('#####'),
            'subject' => 'Atomic comment',
            'content' => 'Atomic comment fixture',
            'unit_id' => $this->unit->id,
            'user_id' => $this->actor->id,
        ]);

        $this->token = $this->createApiToken($this->actor, ['tickets:write']);
        Session::put('current_unit_id', $this->unit->id);
    }

    private function createScopedUser(): User
    {
        $person = Person::factory()->create(['u_id' => $this->unit->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->assignRole('admin');
        $user->givePermissionTo(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets']);
        $user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

        return $user;
    }

    /**
     * Throw before executing the N-th INSERT into `notifications`.
     * Pass 1 to fail the first insert, or 2 to let one notification be
     * written and fail on the next one (partial-fan-out case).
     */
    private function failNotificationInsertsOn(int $failOnCall): void
    {
        $calls = 0;

        DB::connection()->beforeExecuting(function (string $query) use (&$calls, $failOnCall): void {
            if (! preg_match('/^insert\s+into\s+"?notifications"?/i', $query)) {
                return;
            }

            $calls++;

            if ($calls === $failOnCall) {
                throw new RuntimeException('forced notification failure');
            }
        });
    }

    public function test_api_comment_creation_rolls_back_comment_and_notifications_when_a_notification_insert_fails(): void
    {
        $cache = app(CacheInvalidationServiceInterface::class);
        $before = $cache->getVersion('notifications');

        // Two distinct mentions: the first notification insert succeeds, the
        // second fails — the whole comment + notification write must roll back.
        $secondRecipient = $this->createScopedUser();
        $this->failNotificationInsertsOn(2);

        $body = 'سلام @'.$this->recipient->n_code.' و @'.$secondRecipient->n_code;

        $response = $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => $body,
        ], $this->token);

        $response->assertStatus(500);

        $this->assertDatabaseMissing('ticket_comments', ['body' => $body]);
        $this->assertSame(0, DB::table('notifications')->where('type', 'mention')->count());
        $this->assertSame(
            $before,
            $cache->getVersion('notifications'),
            'A rolled-back comment must not bump the bell cache.',
        );
    }

    public function test_api_reply_and_reply_notification_roll_back_together_on_notification_failure(): void
    {
        $parent = TicketComment::create([
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->recipient->id,
            'body' => 'والد',
        ]);

        $this->failNotificationInsertsOn(1);

        $response = $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'پاسخ اتمیک',
            'parent_id' => $parent->id,
        ], $this->token);

        $response->assertStatus(500);

        $this->assertDatabaseMissing('ticket_comments', ['body' => 'پاسخ اتمیک']);
        $this->assertSame(0, DB::table('notifications')->where('type', 'reply')->count());
        $this->assertDatabaseHas('ticket_comments', ['id' => $parent->id]);
    }

    public function test_api_reaction_rolls_back_when_reaction_notification_insert_fails(): void
    {
        $comment = TicketComment::create([
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->recipient->id,
            'body' => 'کامنت',
        ]);

        $this->failNotificationInsertsOn(1);

        $response = $this->apiPost(
            "/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react",
            ['reaction' => 'heart'],
            $this->token,
        );

        $response->assertStatus(500);

        $this->assertSame(
            0,
            TicketCommentReaction::query()->where('comment_id', $comment->id)->count(),
            'A failed reaction notification must roll the reaction row back.',
        );
        $this->assertSame(0, DB::table('notifications')->where('type', 'reaction')->count());
    }
}
