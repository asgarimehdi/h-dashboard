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
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_expired_since_resync_links_drop_the_stale_cursor(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subDays(10)->startOfSecond();
        for ($i = 0; $i < 5; $i++) {
            $this->makeNotification($user, $base->copy()->addMinutes($i), "n{$i}");
        }

        $response = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode(now()->subDays(8)->toISOString()).'&per_page=2'
        );

        $response->assertOk()->assertJsonCount(2, 'data');
        $response->assertJsonPath('meta.resync', true);
        $response->assertJsonPath('meta.current_page', 1);
        $response->assertJsonPath('meta.per_page', 2);
        $response->assertJsonStructure([
            'data',
            'links' => ['first', 'last', 'prev', 'next'],
            'meta' => ['current_page', 'last_page', 'per_page', 'total', 'resync'],
        ]);

        $next = $response->json('links.next');
        $this->assertNotNull($next);

        parse_str((string) parse_url($next, PHP_URL_QUERY), $nextQuery);
        $this->assertArrayNotHasKey('since', $nextQuery);
        $this->assertSame('2', (string) $nextQuery['per_page']);
        $this->assertSame('2', (string) $nextQuery['page']);

        $firstIds = collect($response->json('data'))->pluck('id')->all();

        // Following the link must leave the resync branch and advance the page.
        $nextUri = parse_url($next, PHP_URL_PATH).'?'.parse_url($next, PHP_URL_QUERY);
        $second = $this->actingAs($user)->getJson($nextUri);
        $second->assertOk()->assertJsonCount(2, 'data');
        $second->assertJsonPath('meta.current_page', 2);
        $second->assertJsonMissingPath('meta.resync');

        $secondIds = collect($second->json('data'))->pluck('id')->all();
        $this->assertNotSame($firstIds, $secondIds);
        $this->assertEmpty(array_intersect($firstIds, $secondIds));
    }

    public function test_expired_since_resync_ignores_a_stale_page_parameter(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subDays(10)->startOfSecond();
        $notifications = [];
        for ($i = 0; $i < 5; $i++) {
            $notifications[] = $this->makeNotification($user, $base->copy()->addMinutes($i), "n{$i}");
        }
        $newest = $notifications[4];

        $response = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode(now()->subDays(8)->toISOString()).'&page=3&per_page=2'
        );

        $response->assertOk()->assertJsonCount(2, 'data');
        $response->assertJsonPath('meta.resync', true);
        $response->assertJsonPath('meta.current_page', 1);
        $response->assertJsonPath('meta.per_page', 2);
        $this->assertSame($newest->id, $response->json('data.0.id'));

        $this->assertResyncLinkQuery($response->json('links.first'), '1');
        $this->assertResyncLinkQuery($response->json('links.next'), '2');
        $this->assertResyncLinkQuery($response->json('links.last'), '3');

        // A page far past the last one must still answer page 1, not empty.
        $beyond = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode(now()->subDays(8)->toISOString()).'&page=99&per_page=2'
        );

        $beyond->assertOk()->assertJsonCount(2, 'data');
        $beyond->assertJsonPath('meta.resync', true);
        $beyond->assertJsonPath('meta.current_page', 1);
        $this->assertSame($newest->id, $beyond->json('data.0.id'));
    }

    public function test_swept_cursor_resync_ignores_a_stale_page_parameter(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subMinutes(10)->startOfSecond();
        $notifications = [];
        for ($i = 0; $i < 5; $i++) {
            $notifications[] = $this->makeNotification($user, $base->copy()->addSeconds($i), "n{$i}");
        }
        $newest = $notifications[4];

        $swept = $this->makeNotification($user, $base->copy()->addSeconds(10), 'swept');
        $cursor = $swept->seq;
        Notification::where('seq', $cursor)->delete();

        $response = $this->actingAs($user)->getJson(
            '/api/notifications?cursor='.$cursor.'&page=3&per_page=2'
        );

        $response->assertOk()->assertJsonCount(2, 'data');
        $response->assertJsonPath('meta.resync', true);
        $response->assertJsonPath('meta.current_page', 1);
        $response->assertJsonPath('meta.per_page', 2);
        $this->assertSame($newest->id, $response->json('data.0.id'));

        $this->assertResyncLinkQuery($response->json('links.first'), '1');
        $this->assertResyncLinkQuery($response->json('links.next'), '2');
        $this->assertResyncLinkQuery($response->json('links.last'), '3');
    }

    private function assertResyncLinkQuery(?string $url, string $expectedPage): void
    {
        $this->assertNotNull($url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame($expectedPage, (string) ($query['page'] ?? ''));
        $this->assertSame('2', (string) ($query['per_page'] ?? ''));
        $this->assertArrayNotHasKey('since', $query);
        $this->assertArrayNotHasKey('cursor', $query);
    }

    public function test_normal_since_cursor_keeps_its_own_contract(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subMinutes(10)->startOfSecond();
        $notifications = [];
        for ($i = 0; $i < 4; $i++) {
            $notifications[] = $this->makeNotification($user, $base->copy()->addSeconds($i), "n{$i}");
        }

        $response = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode($base->toISOString()).'&per_page=2'
        );

        $response->assertOk()->assertJsonCount(2, 'data');
        $response->assertJsonPath('meta.has_more', true);
        $response->assertJsonStructure(['data', 'meta' => ['next_since', 'has_more']]);
        $response->assertJsonMissingPath('meta.resync');
        $response->assertJsonMissingPath('links');
        $this->assertSame($notifications[0]->id, $response->json('data.0.id'));
    }

    // ── cursor pagination (issue #2232) ──────────────────────────────────

    public function test_same_second_burst_beyond_one_page_walks_the_cursor_to_every_row(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        // 21 rows in one second against the default page size of 20: the
        // combination that used to pin `next_since` at the same second forever.
        $base = now()->subMinutes(10)->startOfSecond();
        $notifications = [];
        for ($i = 0; $i < 21; $i++) {
            $notifications[] = $this->makeNotification($user, $base, "n{$i}");
        }

        $first = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode($base->copy()->subSecond()->toISOString())
        )->assertOk();

        $first->assertJsonCount(20, 'data');
        $first->assertJsonPath('meta.has_more', true);
        $this->assertSame($base->toISOString(), $first->json('meta.next_since'));

        $cursor = $first->json('meta.next_cursor');
        $this->assertIsInt($cursor);
        // The cursor must be the seq of the last row handed out, not a
        // timestamp: same-second rows share created_at, so only seq advances.
        $this->assertSame($notifications[19]->seq, $cursor);

        $seen = collect($first->json('data'))->pluck('id')->all();

        $second = $this->actingAs($user)->getJson('/api/notifications?cursor='.$cursor)->assertOk();
        $second->assertJsonCount(1, 'data');
        $second->assertJsonPath('meta.has_more', false);
        $seen = array_merge($seen, collect($second->json('data'))->pluck('id')->all());

        $expected = collect($notifications)->pluck('id')->all();
        sort($expected);
        sort($seen);

        $this->assertSame($expected, $seen);
        $this->assertSame(count($expected), count(array_unique($seen)));
    }

    public function test_cursor_mode_returns_a_same_second_row_inserted_between_polls(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subMinutes(10)->startOfSecond();
        for ($i = 0; $i < 20; $i++) {
            $this->makeNotification($user, $base, "n{$i}");
        }

        $first = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode($base->copy()->subSecond()->toISOString())
        )->assertOk();
        $first->assertJsonCount(20, 'data');
        $cursor = $first->json('meta.next_cursor');

        // New row in the SAME boundary second, inserted after the client
        // polled. Its UUID is random; only the higher seq can find it.
        $late = $this->makeNotification($user, $base, 'late-insert');

        $second = $this->actingAs($user)->getJson('/api/notifications?cursor='.$cursor)->assertOk();

        $second->assertJsonCount(1, 'data');
        $second->assertJsonPath('meta.has_more', false);
        $this->assertSame($late->id, $second->json('data.0.id'));
    }

    public function test_cursor_mode_holds_back_rows_inside_the_two_second_safety_window(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $old = $this->makeNotification($user, now()->subMinutes(5), 'old');
        $cursor = $old->seq;
        $fresh = $this->makeNotification($user, now(), 'fresh');

        // The fresh row already has a seq but is younger than the safety
        // window, so returning it could let next_cursor overtake a row whose
        // transaction commits later.
        $held = $this->actingAs($user)->getJson('/api/notifications?cursor='.$cursor)->assertOk();
        $held->assertJsonCount(0, 'data');
        $held->assertJsonPath('meta.has_more', false);
        $this->assertSame($cursor, $held->json('meta.next_cursor'));

        $this->travel(3)->seconds();

        $released = $this->actingAs($user)->getJson('/api/notifications?cursor='.$cursor)->assertOk();
        $released->assertJsonCount(1, 'data');
        $this->assertSame($fresh->id, $released->json('data.0.id'));
    }

    public function test_cursor_wins_over_since_when_both_are_sent(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subMinutes(10)->startOfSecond();
        $notifications = [];
        for ($i = 0; $i < 3; $i++) {
            $notifications[] = $this->makeNotification($user, $base->copy()->addSeconds($i), "n{$i}");
        }

        $first = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode($base->toISOString()).'&per_page=2'
        )->assertOk();
        $first->assertJsonCount(2, 'data');
        $cursor = $first->json('meta.next_cursor');

        // `since` is NEWER than every stored row, so it would filter out all
        // of them; the cursor must win and still return the third row.
        $second = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode(now()->toISOString()).'&cursor='.$cursor
        )->assertOk();

        $second->assertJsonCount(1, 'data');
        $this->assertSame($notifications[2]->id, $second->json('data.0.id'));
    }

    public function test_cursor_whose_row_was_swept_triggers_resync(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subMinutes(10)->startOfSecond();
        $remaining = $this->makeNotification($user, $base, 'one');
        $kept = $this->makeNotification($user, $base->copy()->addMinute(), 'two');

        $cursor = $kept->seq;
        Notification::where('seq', $cursor)->delete();

        $response = $this->actingAs($user)
            ->getJson('/api/notifications?cursor='.$cursor)
            ->assertOk();

        $response->assertJsonPath('meta.resync', true);
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($remaining->id, $ids);
        $this->assertNotContains($kept->id, $ids);
    }

    public function test_cursor_cannot_reach_another_users_notifications(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        ['user' => $otherUser] = $this->createUserWithUnit();

        $base = now()->subMinutes(10)->startOfSecond();
        $mine = $this->makeNotification($user, $base, 'mine');
        $theirs = $this->makeNotification($otherUser, $base, 'theirs');

        // `mine.seq` does not exist for the other user, so the request falls
        // into the resync branch; the user_id predicate still owns the rows.
        $response = $this->actingAs($otherUser)
            ->getJson('/api/notifications?cursor='.$mine->seq)
            ->assertOk();

        $response->assertJsonPath('meta.resync', true);
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($theirs->id, $ids);
        $this->assertNotContains($mine->id, $ids);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidCursorProvider(): array
    {
        return [
            'boolean true' => ['true'],
            'float' => ['1.5'],
            'quoted decimal' => ['"1.5"'],
            'zero' => ['0'],
            'negative' => ['-1'],
            'malformed string' => ['abc'],
            'scientific notation' => ['1e2'],
        ];
    }

    #[DataProvider('invalidCursorProvider')]
    public function test_list_rejects_an_invalid_cursor(string $value): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $this->makeNotification($user, now()->subMinute(), 'one');

        $this->actingAs($user)
            ->getJson('/api/notifications?cursor='.urlencode($value))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cursor']);
    }

    public function test_list_rejects_an_array_cursor(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $this->makeNotification($user, now()->subMinute(), 'one');

        $this->actingAs($user)
            ->getJson('/api/notifications?cursor[]=1')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cursor']);
    }

    public function test_empty_cursor_page_keeps_the_input_cursor(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $row = $this->makeNotification($user, now()->subMinutes(5), 'only');

        $response = $this->actingAs($user)
            ->getJson('/api/notifications?cursor='.$row->seq)
            ->assertOk();

        $response->assertJsonCount(0, 'data');
        $response->assertJsonPath('meta.has_more', false);
        $this->assertSame($row->seq, $response->json('meta.next_cursor'));
    }

    public function test_consecutive_inserts_get_an_increasing_seq(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $first = $this->makeNotification($user, now()->subMinutes(5), 'first');
        $second = $this->makeNotification($user, now()->subMinutes(5), 'second');

        $this->assertGreaterThan($first->seq, $second->seq);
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

    /**
     * @return array<string, array{string}>
     */
    public static function invalidPerPageProvider(): array
    {
        return [
            'boolean true' => ['true'],
            'float' => ['1.5'],
            'quoted decimal' => ['"1.5"'],
            'zero' => ['0'],
            'negative' => ['-1'],
            'malformed string' => ['abc'],
            'scientific notation' => ['1e2'],
        ];
    }

    public function test_per_page_default_custom_and_max_are_applied(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subHour()->startOfSecond();
        for ($i = 0; $i < 25; $i++) {
            $this->makeNotification($user, $base->copy()->addSeconds($i), "n{$i}");
        }

        $default = $this->actingAs($user)->getJson('/api/notifications')->assertOk();
        $default->assertJsonStructure(['data', 'links', 'meta']);
        $this->assertCount(20, $default->json('data'));
        $this->assertSame(20, $default->json('meta.per_page'));
        $this->assertSame(25, $default->json('meta.total'));
        $this->assertSame('n24', $default->json('data.0.title'));

        $custom = $this->actingAs($user)->getJson('/api/notifications?per_page=5')->assertOk();
        $this->assertCount(5, $custom->json('data'));
        $this->assertSame(5, $custom->json('meta.per_page'));
        $this->assertSame(5, $custom->json('meta.last_page'));
        $this->assertSame(25, $custom->json('meta.total'));
        $this->assertSame(2, (int) $this->queryValue($custom->json('links.next'), 'page'));
        $this->assertSame('5', $this->queryValue($custom->json('links.next'), 'per_page'));

        $max = $this->actingAs($user)->getJson('/api/notifications?per_page=100')->assertOk();
        $this->assertSame(100, $max->json('meta.per_page'));
        $this->assertCount(25, $max->json('data'));

        $this->actingAs($user)
            ->getJson('/api/notifications?per_page=101')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);
        $this->assertSame(25, Notification::where('user_id', $user->id)->count());
    }

    #[DataProvider('invalidPerPageProvider')]
    public function test_list_rejects_invalid_per_page_without_mutating_data(string $value): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subMinutes(10)->startOfSecond();
        $this->makeNotification($user, $base, 'one');
        $this->makeNotification($user, $base->copy()->addMinute(), 'two')->markAsRead();

        $totalBefore = Notification::where('user_id', $user->id)->count();
        $unreadBefore = $this->actingAs($user)
            ->getJson('/api/notifications/unread-count')
            ->json('count');

        $this->actingAs($user)
            ->getJson('/api/notifications?per_page='.urlencode($value))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        $this->assertSame($totalBefore, Notification::where('user_id', $user->id)->count());
        $this->assertSame(
            $unreadBefore,
            $this->actingAs($user)->getJson('/api/notifications/unread-count')->json('count'),
        );
    }

    public function test_list_rejects_an_array_per_page(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $this->makeNotification($user, now()->subMinute(), 'one');

        $this->actingAs($user)
            ->getJson('/api/notifications?per_page[]=1')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);
    }

    public function test_per_page_keeps_newest_first_ordering_and_unread_state(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subMinutes(10)->startOfSecond();
        $oldest = $this->makeNotification($user, $base, 'oldest');
        $middle = $this->makeNotification($user, $base->copy()->addMinute(), 'middle');
        $newest = $this->makeNotification($user, $base->copy()->addMinutes(2), 'newest');
        $middle->markAsRead();

        $first = $this->actingAs($user)->getJson('/api/notifications?per_page=2')->assertOk();
        $this->assertSame($newest->id, $first->json('data.0.id'));
        $this->assertSame($middle->id, $first->json('data.1.id'));
        $this->assertFalse($first->json('data.0.is_read'));
        $this->assertTrue($first->json('data.1.is_read'));
        $this->assertSame(1, $first->json('meta.current_page'));

        $second = $this->actingAs($user)->getJson('/api/notifications?per_page=2&page=2')->assertOk();
        $this->assertCount(1, $second->json('data'));
        $this->assertSame($oldest->id, $second->json('data.0.id'));
        $this->assertSame(2, $second->json('meta.current_page'));
    }

    public function test_since_cursor_honours_per_page(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $base = now()->subHour()->startOfSecond();
        $notifications = [];
        for ($i = 0; $i < 7; $i++) {
            $notifications[] = $this->makeNotification($user, $base->copy()->addSeconds($i), "n{$i}");
        }

        $response = $this->actingAs($user)->getJson(
            '/api/notifications?since='.urlencode($base->toISOString()).'&per_page=3'
        );

        $response->assertOk()->assertJsonCount(3, 'data');
        $response->assertJsonPath('meta.has_more', true);
        $this->assertSame(
            $notifications[2]->created_at->toISOString(),
            $response->json('meta.next_since'),
        );
    }

    /**
     * Read the value of one query-string key from a pagination URL.
     */
    private function queryValue(?string $url, string $key): ?string
    {
        if ($url === null) {
            return null;
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return isset($query[$key]) ? (string) $query[$key] : null;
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
