<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\NotificationController;
use App\Models\Notification;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Session;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(NotificationController::class);

class NotificationApiTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Session::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    public function test_unauthenticated_user_cannot_access_notifications(): void
    {
        $response = $this->getJson('/api/notifications');
        $response->assertStatus(401);
    }

    /**
     * #2186: `notifications.id` is a uuid, so a non-uuid segment used to reach
     * `where('id', $id)` and 500 with `22P02 invalid input syntax for type uuid`.
     * The route now carries `whereUuid('id')`.
     */
    public function test_invalid_notification_uuid_returns_404(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $this->actingAs($user)->postJson('/api/notifications/abc/read')->assertNotFound();
        $this->actingAs($user)->postJson('/api/notifications/9999999999999999999/read')->assertNotFound();
        // Numeric/uuid-shaped but missing: normal 404 from the controller.
        $this->actingAs($user)->postJson('/api/notifications/00000000-0000-0000-0000-000000000000/read')->assertNotFound();
    }

    public function test_user_can_list_notifications(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'Test Notification',
            'body' => 'Test body',
            'is_read' => false,
        ]);

        $response = $this->actingAs($user)->getJson('/api/notifications');
        $response->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_user_can_get_unread_count(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'Unread',
            'body' => 'Body',
            'is_read' => false,
        ]);

        Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'Read',
            'body' => 'Body',
            'is_read' => true,
        ]);

        $response = $this->actingAs($user)->getJson('/api/notifications/unread-count');
        $response->assertOk()
            ->assertJson(['count' => 1]);
    }

    public function test_user_can_mark_notification_as_read(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'Test',
            'body' => 'Body',
            'is_read' => false,
        ]);

        $response = $this->actingAs($user)->postJson("/api/notifications/{$notification->id}/read");
        $response->assertOk()
            ->assertJson(['success' => true]);

        $notification->refresh();
        $this->assertTrue($notification->is_read);
    }

    public function test_user_cannot_mark_other_users_notification_as_read(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        // Create another user
        ['user' => $otherUser] = $this->createUserWithUnit();

        $notification = Notification::create([
            'user_id' => $otherUser->id,
            'type' => 'test',
            'title' => 'Other user notification',
            'body' => 'Body',
            'is_read' => false,
        ]);

        $response = $this->actingAs($user)->postJson("/api/notifications/{$notification->id}/read");
        $response->assertStatus(404);
    }

    public function test_user_can_mark_all_as_read(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'Notification 1',
            'body' => 'Body',
            'is_read' => false,
        ]);

        Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'Notification 2',
            'body' => 'Body',
            'is_read' => false,
        ]);

        $response = $this->actingAs($user)->postJson('/api/notifications/read-all');
        $response->assertOk()
            ->assertJson(['success' => true]);

        $unreadCount = Notification::where('user_id', $user->id)->where('is_read', false)->count();
        $this->assertEquals(0, $unreadCount);
    }

    // ── `since` cursor (issue #2141) ─────────────────────────────────────

    public function test_since_returns_only_newer_notifications_in_ascending_order(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subMinutes(10)->startOfSecond();
        $this->makeNotification($user, $base, 'old');
        $mid = $this->makeNotification($user, $base->copy()->addMinute(), 'mid');
        $new = $this->makeNotification($user, $base->copy()->addMinutes(2), 'new');

        $response = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode($mid->created_at->toISOString())
        );

        $response->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame($mid->id, $response->json('data.0.id'));
        $this->assertSame($new->id, $response->json('data.1.id'));
        $response->assertJsonPath('meta.has_more', false);
        $this->assertSame($new->created_at->toISOString(), $response->json('meta.next_since'));
    }

    public function test_since_is_inclusive_for_same_second_rows(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subMinutes(10)->startOfSecond();
        $this->makeNotification($user, $base->copy()->subSecond(), 'before');
        $first = $this->makeNotification($user, $base, 'first');
        $second = $this->makeNotification($user, $base, 'second');

        $response = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode($base->toISOString())
        );

        // Inclusive `>=`; created_at is second-precise, so the client dedupes
        // repeated rows by id instead of the server dropping same-second ones.
        $response->assertOk()->assertJsonCount(2, 'data');
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($first->id, $ids);
        $this->assertContains($second->id, $ids);
    }

    public function test_since_paginates_and_reports_has_more(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subHour()->startOfSecond();
        $notifications = [];
        for ($i = 0; $i < 25; $i++) {
            $notifications[] = $this->makeNotification($user, $base->copy()->addSeconds($i), "n{$i}");
        }

        $first = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode($base->toISOString())
        );

        $first->assertOk()->assertJsonCount(20, 'data');
        $first->assertJsonPath('meta.has_more', true);
        $expectedNext = $notifications[19]->created_at->toISOString();
        $this->assertSame($expectedNext, $first->json('meta.next_since'));

        // Walking the cursor forward repeats the boundary row (inclusive) and
        // returns the remaining rows; the client dedupes by id.
        $second = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode($expectedNext)
        );

        $second->assertOk()->assertJsonCount(6, 'data');
        $second->assertJsonPath('meta.has_more', false);
    }

    public function test_since_does_not_leak_other_users_notifications(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        ['user' => $otherUser] = $this->createUserWithUnit();

        $base = now()->subMinutes(5)->startOfSecond();
        $mine = $this->makeNotification($user, $base, 'mine');
        $this->makeNotification($otherUser, $base, 'theirs');

        $response = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode($base->toISOString())
        );

        $response->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($mine->id, $response->json('data.0.id'));
    }

    public function test_invalid_since_returns_422(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $this->actingAs($user)
            ->getJson('/api/notifications?since=not-a-date')
            ->assertStatus(422);

        $this->actingAs($user)
            ->getJson('/api/notifications?since='.urlencode(now()->addDay()->toISOString()))
            ->assertStatus(422);
    }

    public function test_since_older_than_retention_triggers_full_resync(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $this->makeNotification($user, now()->subDays(10), 'swept-soon');
        $recent = $this->makeNotification($user, now()->subMinute(), 'recent');

        $response = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode(now()->subDays(8)->toISOString())
        );

        // Full resync: newest-first page, not a since window, plus an explicit flag.
        $response->assertOk()->assertJsonCount(2, 'data');
        $response->assertJsonPath('meta.resync', true);
        $this->assertSame($recent->id, $response->json('data.0.id'));
    }

    public function test_list_without_since_keeps_newest_first_pagination(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subMinutes(5)->startOfSecond();
        $this->makeNotification($user, $base, 'older');
        $newer = $this->makeNotification($user, $base->copy()->addMinute(), 'newer');

        $response = $this->actingAs($user)->getJson('/api/notifications');

        $response->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame($newer->id, $response->json('data.0.id'));
        $response->assertJsonPath('meta.current_page', 1);
    }

    // ── unread-count ETag (issue #2141) ──────────────────────────────────

    public function test_unread_count_returns_private_etag_and_304_on_match(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $this->makeNotification($user, now()->subMinute(), 'unread');

        $response = $this->actingAs($user)->getJson('/api/notifications/unread-count');

        $response->assertOk()->assertJson(['count' => 1]);
        $etag = $response->headers->get('ETag');
        $this->assertNotEmpty($etag);
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));

        $notModified = $this->actingAs($user)
            ->getJson('/api/notifications/unread-count', ['If-None-Match' => $etag]);

        // The OpenAPI contract documents a bodyless 304; assert the runtime
        // response matches it (Symfony drops the body and keeps the validator).
        $notModified->assertStatus(304);
        $this->assertSame('', $notModified->getContent());
        $this->assertSame($etag, $notModified->headers->get('ETag'));
    }

    public function test_unread_count_etag_changes_when_a_new_notification_arrives_with_the_same_count(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $old = $this->makeNotification($user, now()->subMinutes(10), 'old');
        $firstEtag = $this->actingAs($user)
            ->getJson('/api/notifications/unread-count')
            ->headers->get('ETag');

        // Count stays at 1, but the unread set changed: reading the old row and
        // receiving a new one must still invalidate the validator.
        $old->markAsRead();
        $this->makeNotification($user, now(), 'new');

        $response = $this->actingAs($user)->getJson('/api/notifications/unread-count');

        $response->assertOk()->assertJson(['count' => 1]);
        $this->assertNotSame($firstEtag, $response->headers->get('ETag'));
    }

    public function test_unread_count_etag_changes_when_a_notification_is_read(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $this->makeNotification($user, now()->subMinute(), 'one');
        $second = $this->makeNotification($user, now(), 'two');

        $firstEtag = $this->actingAs($user)
            ->getJson('/api/notifications/unread-count')
            ->headers->get('ETag');

        $this->actingAs($user)
            ->postJson("/api/notifications/{$second->id}/read")
            ->assertOk();

        $response = $this->actingAs($user)->getJson('/api/notifications/unread-count');

        $response->assertOk()->assertJson(['count' => 1]);
        $this->assertNotSame($firstEtag, $response->headers->get('ETag'));
    }

    public function test_unread_count_etag_is_not_shared_between_users(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        ['user' => $otherUser] = $this->createUserWithUnit();

        $at = now()->subMinute()->startOfSecond();
        $this->makeNotification($user, $at, 'mine');
        $this->makeNotification($otherUser, $at, 'theirs');

        Sanctum::actingAs($user, ['notifications:read']);
        $firstEtag = $this->getJson('/api/notifications/unread-count')
            ->headers->get('ETag');

        Sanctum::actingAs($otherUser, ['notifications:read']);
        $other = $this->getJson('/api/notifications/unread-count', ['If-None-Match' => $firstEtag]);

        // Identical count and timestamp, different owner: no cross-user 304.
        $other->assertOk()->assertJson(['count' => 1]);
        $this->assertNotSame($firstEtag, $other->headers->get('ETag'));
    }

    private function makeNotification(User $user, Carbon $createdAt, string $title = 'Test'): Notification
    {
        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => $title,
            'body' => 'Body',
            'is_read' => false,
        ]);

        // created_at is not fillable; back-date after creation.
        $notification->forceFill(['created_at' => $createdAt])->saveQuietly();
        $notification->refresh();

        return $notification;
    }
}
