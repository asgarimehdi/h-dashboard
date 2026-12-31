<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TicketCommentController;
use App\Models\Notification;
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
 * Comprehensive API coverage for the Ticket Comments system (issue #222).
 * Covers every controller endpoint + edge cases the base tests miss:
 * scope enforcement, validation, thread depth, markdown, notifications,
 * reactions listing/idempotency, admin delete, 15-min edit window.
 */
covers(TicketCommentController::class);

class TicketCommentApiComprehensiveTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected $unit;

    protected $user;

    protected $ticket;

    protected $otherUnit;

    protected $otherUser;

    protected $authToken;

    /**
     * Lookup-table ids, kept so a test can build extra persons without
     * re-inserting (and without colliding on) the seeded rows.
     */
    protected array $lookupIds = [];

    protected function setUp(): void
    {
        parent::setUp();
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

        $this->lookupIds = compact('tId', 'eId', 'sId', 'rId');

        $this->unit = Unit::create(['name' => 'Unit A']);
        $this->otherUnit = Unit::create(['name' => 'Unit B']);

        // User A in unit A
        $nCodeA = (string) fake()->unique()->numerify('##########');
        Person::create(['n_code' => $nCodeA, 'f_name' => 'علی', 'l_name' => 'محمدی', 't_id' => $tId, 'e_id' => $eId, 's_id' => $sId, 'r_id' => $rId, 'u_id' => $this->unit->id]);
        $this->user = User::create(['n_code' => $nCodeA, 'password' => Hash::make('password')]);
        $this->user->assignRole('admin');
        $this->user->givePermissionTo(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

        // User B in unit B (out of scope)
        $nCodeB = (string) fake()->unique()->numerify('##########');
        Person::create(['n_code' => $nCodeB, 'f_name' => 'رضا', 'l_name' => 'احمدی', 't_id' => $tId, 'e_id' => $eId, 's_id' => $sId, 'r_id' => $rId, 'u_id' => $this->otherUnit->id]);
        $this->otherUser = User::create(['n_code' => $nCodeB, 'password' => Hash::make('password')]);
        $this->otherUser->assignRole('admin');
        $this->otherUser->givePermissionTo(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->otherUser->units()->attach($this->otherUnit->id, ['role' => 'staff', 'is_primary' => true]);

        Session::put('current_unit_id', $this->unit->id);

        $this->ticket = Ticket::create([
            'ticket_code' => 'TC-'.fake()->unique()->numerify('#####'),
            'subject' => 'Test', 'content' => 'Desc',
            'unit_id' => $this->unit->id, 'user_id' => $this->user->id,
        ]);
    }

    protected function authAsUserA(): void
    {
        $this->authToken = $this->createApiToken($this->user, ['tickets:read', 'tickets:write']);
        Session::put('current_unit_id', $this->unit->id);
    }

    protected function authAsUserB(): void
    {
        $this->authToken = $this->createApiToken($this->otherUser, ['tickets:read', 'tickets:write']);
        Session::put('current_unit_id', $this->otherUnit->id);
    }

    protected function makeComment(array $attrs = []): TicketComment
    {
        // #1521: `body_html` is no longer fillable — the row's `body` is the
        // single source of truth and the thread renders it escaped. A poisoned
        // column is written straight through the query builder in the sink
        // tests instead (tests/Feature/TicketCommentsLivewireTest.php).
        return TicketComment::create(array_merge([
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->user->id,
            'body' => 'بدنه کامنت',
        ], $attrs));
    }

    /**
     * Create a user whose person lives in `$unitId`, with the permissions the
     * comment routes need. Issue #863 tests need a controllable number of
     * in-scope recipients, so this is factored out instead of hand-inserting
     * persons 30 times.
     */
    protected function makeScopedUser(int $unitId): User
    {
        $nCode = (string) fake()->unique()->numerify('##########');

        Person::create([
            'n_code' => $nCode,
            'f_name' => 'کاربر',
            'l_name' => 'آزمایشی',
            't_id' => $this->lookupIds['tId'],
            'e_id' => $this->lookupIds['eId'],
            's_id' => $this->lookupIds['sId'],
            'r_id' => $this->lookupIds['rId'],
            'u_id' => $unitId,
        ]);

        $user = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $user->assignRole('admin');
        $user->givePermissionTo(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $user->units()->attach($unitId, ['role' => 'staff', 'is_primary' => true]);

        return $user;
    }

    /**
     * #2481: a notification recipient fixture with exactly the given direct
     * permissions and optional role, attached to $unitId.
     *
     * @param  list<string>  $permissions
     */
    protected function makeNotificationTarget(int $unitId, array $permissions = [], ?string $role = null): User
    {
        $nCode = (string) fake()->unique()->numerify('##########');

        Person::create([
            'n_code' => $nCode,
            'f_name' => 'کاربر',
            'l_name' => 'اعلان',
            't_id' => $this->lookupIds['tId'],
            'e_id' => $this->lookupIds['eId'],
            's_id' => $this->lookupIds['sId'],
            'r_id' => $this->lookupIds['rId'],
            'u_id' => $unitId,
        ]);

        $user = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);

        if ($role !== null) {
            $user->assignRole($role);
        }

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $user->units()->attach($unitId, ['role' => 'staff', 'is_primary' => true]);

        return $user;
    }

    /**
     * #2481: a role holding only `view_all_tickets` (no direct permission).
     */
    protected function makeViewAllTicketsRole(): Role
    {
        $role = Role::firstOrCreate(['name' => 'ticket_view_all', 'guard_name' => 'web']);
        $role->syncPermissions(['view_all_tickets']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        return $role;
    }

    /**
     * #2246: build a comment actor in the ticket's unit WITHOUT the admin role
     * or any permission beyond the ones asked for. The old route gate
     * (`permission:manage_unit_tickets`) was only ever exercised through the
     * admin-role users above, which is how the gap stayed hidden.
     *
     * @param  list<string>  $permissions
     * @return array{user: User, token: string}
     */
    protected function makeCommentActor(array $permissions): array
    {
        $nCode = (string) fake()->unique()->numerify('##########');

        Person::create([
            'n_code' => $nCode,
            'f_name' => 'کاربر',
            'l_name' => 'کامنت',
            't_id' => $this->lookupIds['tId'],
            'e_id' => $this->lookupIds['eId'],
            's_id' => $this->lookupIds['sId'],
            'r_id' => $this->lookupIds['rId'],
            'u_id' => $this->unit->id,
        ]);

        $user = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $user->givePermissionTo($permissions);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

        return ['user' => $user, 'token' => $this->createApiToken($user, ['tickets:write'])];
    }

    // ─── Index ───────────────────────────────────────────────────────────

    public function test_index_lists_only_root_comments(): void
    {
        $this->authAsUserA();
        $root = $this->makeComment(['body' => 'ریشه']);
        $this->makeComment(['body' => 'ریشه ۲']);
        $this->makeComment(['body' => 'پاسخ', 'parent_id' => $root->id]);

        $response = $this->apiGet("/api/tickets/{$this->ticket->id}/comments", $this->authToken);
        $response->assertStatus(200);
        $this->assertEquals(2, $response->json('meta.total')); // only roots
    }

    /**
     * #2293: the list response carries the T4 envelope (`data` + `links` +
     * `meta`), and its links preserve the caller's filters and window.
     */
    public function test_index_includes_links_preserving_threaded_and_window(): void
    {
        $this->authAsUserA();
        $this->makeComment(['body' => 'ریشه ۱']);
        $this->makeComment(['body' => 'ریشه ۲']);

        $base = "/api/tickets/{$this->ticket->id}/comments";

        $first = $this->apiGet("{$base}?threaded=true&per_page=1&page=1", $this->authToken);
        $first->assertStatus(200)
            ->assertJsonStructure([
                'data',
                'links' => ['first', 'last', 'prev', 'next'],
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            ]);

        $this->assertCount(1, $first->json('data'));
        $this->assertSame(1, $first->json('meta.current_page'));
        $this->assertSame(2, $first->json('meta.last_page'));
        $this->assertSame(1, $first->json('meta.per_page'));
        $this->assertSame(2, $first->json('meta.total'));

        $links = $first->json('links');
        $this->assertNull($links['prev']);
        $this->assertSame(1, (int) $this->queryValue($links['first'], 'page'));
        $this->assertSame(2, (int) $this->queryValue($links['next'], 'page'));
        $this->assertSame(2, (int) $this->queryValue($links['last'], 'page'));
        $this->assertSame('1', $this->queryValue($links['next'], 'per_page'));
        $this->assertSame('true', $this->queryValue($links['next'], 'threaded'));

        $last = $this->apiGet("{$base}?threaded=true&per_page=1&page=2", $this->authToken);
        $last->assertStatus(200)->assertJsonPath('meta.current_page', 2);
        $this->assertNull($last->json('links.next'));
        $this->assertSame(1, (int) $this->queryValue($last->json('links.prev'), 'page'));
    }

    public function test_index_threaded_includes_children(): void
    {
        $this->authAsUserA();
        $root = $this->makeComment(['body' => 'ریشه']);
        $this->makeComment(['body' => 'پاسخ', 'parent_id' => $root->id]);

        $response = $this->apiGet("/api/tickets/{$this->ticket->id}/comments?threaded=true", $this->authToken);
        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertCount(1, $data[0]['children']);
    }

    /**
     * #1177: the reply cap is per PARENT (the tree is only one level deep),
     * and it must not touch the pagination meta — `meta.total` still counts
     * root comments only.
     */
    public function test_index_threaded_caps_children_per_parent(): void
    {
        $this->authAsUserA();

        $rootA = $this->makeComment(['body' => 'ریشه ۱']);
        $rootB = $this->makeComment(['body' => 'ریشه ۲']);

        foreach (range(1, 50) as $i) {
            $this->makeComment(['body' => "پاسخ الف {$i}", 'parent_id' => $rootA->id]);
        }

        foreach (range(1, 12) as $i) {
            $this->makeComment(['body' => "پاسخ ب {$i}", 'parent_id' => $rootB->id]);
        }

        $response = $this->apiGet("/api/tickets/{$this->ticket->id}/comments?threaded=true", $this->authToken);
        $response->assertStatus(200);

        $data = $response->json('data');

        $this->assertCount(2, $data);
        $this->assertCount(10, $data[0]['children'], 'A parent with 50 replies must be capped at 10.');
        $this->assertCount(10, $data[1]['children'], 'The cap applies per parent, not once per page.');
        $this->assertSame(2, $response->json('meta.total'), 'The reply cap must not change the root-comment total.');
    }

    /**
     * #1177: index selects explicit columns, so the public shape of each item
     * is pinned. `deleted_at` is internal bookkeeping and must not leak; every
     * field the API exposed before must still be present.
     *
     * #1189: `body_html` is no longer part of the API contract — `body` is the
     * single source of truth.
     */
    public function test_index_comment_items_expose_only_public_columns(): void
    {
        $this->authAsUserA();
        $this->makeComment(['body' => 'بدنه کامنت']);

        $response = $this->apiGet("/api/tickets/{$this->ticket->id}/comments", $this->authToken);
        $response->assertStatus(200);

        $item = $response->json('data.0');
        $keys = array_keys($item);
        sort($keys);

        $expected = [
            'body',
            'created_at',
            'id',
            'is_system',
            'parent_id',
            'reactions',
            'system_event',
            'ticket_id',
            'updated_at',
            'user',
            'user_id',
        ];
        sort($expected);

        $this->assertSame($expected, $keys);
        $this->assertSame('بدنه کامنت', $item['body']);
        $this->assertArrayNotHasKey('body_html', $item);
    }

    public function test_index_threaded_children_expose_only_public_columns(): void
    {
        $this->authAsUserA();
        $root = $this->makeComment(['body' => 'ریشه']);
        $this->makeComment(['body' => 'پاسخ', 'parent_id' => $root->id]);

        $response = $this->apiGet("/api/tickets/{$this->ticket->id}/comments?threaded=true", $this->authToken);
        $response->assertStatus(200);

        $child = $response->json('data.0.children.0');
        $keys = array_keys($child);
        sort($keys);

        $expected = [
            'body',
            'created_at',
            'id',
            'is_system',
            'parent_id',
            'reactions',
            'system_event',
            'ticket_id',
            'updated_at',
            'user',
            'user_id',
        ];
        sort($expected);

        $this->assertSame($expected, $keys);

        // #1189: threaded children follow the same body-only contract.
        $this->assertArrayNotHasKey('body_html', $child);

        // #2144: the author object is the same flat actor shape as every other
        // ticket/comment payload — a display name, not a nested Person (#1689).
        $this->assertFlatActor($child['user'], $this->user->n_code, 'علی محمدی');
    }

    /**
     * #2144: the root author and every reply author share ONE flat actor shape
     * (`id`, `n_code`, `name`, `is_active`). The #1689 PII constraint still
     * holds: no nested Person record reaches the client.
     */
    public function test_comment_authors_expose_a_flat_display_name_in_list_and_detail(): void
    {
        $replyAuthor = $this->makeScopedUser($this->unit->id);
        $replyAuthor->person->update([
            'phone' => '09120000001',
            'birth_date' => '1990-01-01',
            'hire_date' => '2015-01-01',
        ]);

        $root = $this->makeComment(['body' => 'ریشه']);
        $this->makeComment([
            'body' => 'پاسخ',
            'parent_id' => $root->id,
            'user_id' => $replyAuthor->id,
        ]);

        $token = $this->makeLowPrivilegeReaderToken($this->unit->id);

        // `Person` normalizes Persian characters on write, so read the stored
        // names back instead of hardcoding the pre-normalized literals.
        $rootName = trim($this->user->person->f_name.' '.$this->user->person->l_name);
        $replyName = trim($replyAuthor->person->f_name.' '.$replyAuthor->person->l_name);

        $list = $this->apiGet("/api/tickets/{$this->ticket->id}/comments?threaded=true", $token);
        $list->assertStatus(200);

        $this->assertFlatActor($list->json('data.0.user'), $this->user->n_code, $rootName);
        $this->assertFlatActor($list->json('data.0.children.0.user'), $replyAuthor->n_code, $replyName);

        $detail = $this->apiGet("/api/tickets/{$this->ticket->id}/comments/{$root->id}", $token);
        $detail->assertStatus(200);
        $this->assertFlatActor($detail->json('data.user'), $this->user->n_code, $rootName);
        $this->assertFlatActor($detail->json('data.children.0.user'), $replyAuthor->n_code, $replyName);
    }

    /** Lowest read privilege: `tickets:read` + `view_all_tickets`, no admin/write. */
    protected function makeLowPrivilegeReaderToken(int $unitId): string
    {
        $nCode = (string) fake()->unique()->numerify('##########');

        Person::create([
            'n_code' => $nCode,
            'f_name' => 'خواننده',
            'l_name' => 'تست',
            't_id' => $this->lookupIds['tId'],
            'e_id' => $this->lookupIds['eId'],
            's_id' => $this->lookupIds['sId'],
            'r_id' => $this->lookupIds['rId'],
            'u_id' => $unitId,
        ]);

        $reader = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $reader->givePermissionTo('view_all_tickets');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $reader->units()->attach($unitId, ['role' => 'staff', 'is_primary' => true]);

        return $this->createApiToken($reader, ['tickets:read']);
    }

    /**
     * Exact flat actor contract for #2144, plus the #1689 guarantee that the
     * nested Person record (phone, birth_date, `*_folded`, …) never leaks.
     *
     * @param  array<string, mixed>|null  $actor
     */
    protected function assertFlatActor(?array $actor, string $nCode, string $name): void
    {
        $this->assertNotNull($actor);

        $keys = array_keys($actor);
        sort($keys);
        $this->assertSame(['id', 'is_active', 'n_code', 'name'], $keys);

        $this->assertSame($nCode, $actor['n_code']);
        $this->assertSame($name, $actor['name']);
        $this->assertTrue($actor['is_active']);
    }

    /**
     * #1177: `threaded=0` keeps its exact previous shape — no `children` key.
     */
    public function test_index_not_threaded_has_no_children_key(): void
    {
        $this->authAsUserA();
        $root = $this->makeComment(['body' => 'ریشه']);
        $this->makeComment(['body' => 'پاسخ', 'parent_id' => $root->id]);

        $response = $this->apiGet("/api/tickets/{$this->ticket->id}/comments", $this->authToken);
        $response->assertStatus(200);

        $this->assertArrayNotHasKey('children', $response->json('data.0'));
    }

    public function test_index_out_of_scope_404(): void
    {
        $this->authAsUserB();
        // API audit: out-of-scope reads answer 404, not 403.
        $this->apiGet("/api/tickets/{$this->ticket->id}/comments", $this->authToken)
            ->assertStatus(404);
    }

    // ─── Store ───────────────────────────────────────────────────────────

    public function test_store_requires_body(): void
    {
        $this->authAsUserA();
        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [], $this->authToken)
            ->assertStatus(422);
    }

    /**
     * #2192: `parent_id` is a bigint FK. Without `integer` the raw value
     * reached the existence verifier and PostgreSQL raised `22P02`/`22003`,
     * answered as a 500 instead of a 422.
     *
     * @return array<string, array{string}>
     */
    public static function malformedParentIdProvider(): array
    {
        return [
            'non-numeric string' => ['abc'],
            'overflowing integer' => ['9999999999999999999'],
        ];
    }

    #[DataProvider('malformedParentIdProvider')]
    public function test_store_rejects_non_integer_parent_id(string $value): void
    {
        $this->authAsUserA();

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'پاسخ با شناسه غیرعددی',
            'parent_id' => $value,
        ], $this->authToken)->assertStatus(422)
            ->assertJsonValidationErrors('parent_id');

        $this->assertSame(0, TicketComment::query()
            ->where('body', 'پاسخ با شناسه غیرعددی')
            ->count());
    }

    /**
     * #2218: `integer` accepts a JSON `true` (`filter_var(true) === 1`), so
     * `parent_id: true` resolved to comment 1 and created the reply there.
     */
    public function test_store_rejects_a_boolean_parent_id_with_422(): void
    {
        $this->makeComment(['body' => 'ریشه بولی']);
        DB::table('ticket_comments')->where('body', 'ریشه بولی')->update(['id' => 1]);
        $this->resyncSequence('ticket_comments');

        $this->authAsUserA();

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'پاسخ با شناسه بولی',
            'parent_id' => true,
        ], $this->authToken)->assertStatus(422)
            ->assertJsonValidationErrors('parent_id');

        $this->assertSame(0, TicketComment::query()
            ->where('body', 'پاسخ با شناسه بولی')
            ->count());
    }

    public function test_store_rejects_parent_from_other_ticket(): void
    {
        $this->authAsUserA();
        $otherTicket = Ticket::create([
            'ticket_code' => 'TC-X'.fake()->unique()->numerify('####'),
            'subject' => 'Other', 'content' => 'X',
            'unit_id' => $this->unit->id, 'user_id' => $this->user->id,
        ]);
        $foreignComment = $this->makeComment(['ticket_id' => $otherTicket->id]);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'پاسخ به غریبه',
            'parent_id' => $foreignComment->id,
        ], $this->authToken)->assertStatus(422);
    }

    public function test_store_enforces_max_thread_depth_3(): void
    {
        $this->authAsUserA();
        $c1 = $this->makeComment(['body' => 'سطح ۱']);
        $c2 = $this->makeComment(['body' => 'سطح ۲', 'parent_id' => $c1->id]);
        $c3 = $this->makeComment(['body' => 'سطح ۳', 'parent_id' => $c2->id]);
        $c4 = $this->makeComment(['body' => 'سطح ۴', 'parent_id' => $c3->id]);

        // Depth of c4 = 3 parents (c3→c2→c1); replying to c4 must fail
        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'سطح ۵ ممنوع',
            'parent_id' => $c4->id,
        ], $this->authToken)->assertStatus(422);

        // Replying to c3 (depth 2) is still allowed
        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'سطح ۴ مجاز',
            'parent_id' => $c3->id,
        ], $this->authToken)->assertStatus(201);
    }

    /**
     * #1521: the web thread renders `body` (escaped) and never the stored
     * `body_html`, so the column carries no authority. Removing it from
     * `$fillable` means no writer populates it any more: `body` round-trips
     * verbatim (markdown is no longer rendered on the web path — the accepted
     * behaviour change of option A) and the column stays NULL.
     */
    public function test_store_persists_body_and_leaves_body_html_empty(): void
    {
        $this->authAsUserA();
        $body = '**bold** و `code` و [لینک](https://example.com)';
        $response = $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => $body,
        ], $this->authToken);

        // #1189: the API returns `body` only; `body_html` stays internal.
        $response->assertStatus(201)
            ->assertJsonPath('data.body', $body)
            ->assertJsonMissingPath('data.body_html');

        $comment = TicketComment::findOrFail($response->json('data.id'));
        $this->assertSame($body, $comment->body);
        $this->assertNull($comment->body_html);
    }

    /**
     * #1521 guard: the raw payload is stored verbatim in `body` (that is the
     * single source of truth) and the inert `body_html` column stays empty.
     * Escaping happens at the render sink, which the Livewire suite pins
     * directly.
     */
    public function test_store_keeps_an_html_payload_verbatim_in_body_and_leaves_body_html_empty(): void
    {
        $this->authAsUserA();
        $payload = '<script>alert(1)</script>';

        $response = $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => $payload,
        ], $this->authToken)->assertStatus(201)
            ->assertJsonPath('data.body', $payload)
            ->assertJsonMissingPath('data.body_html');

        $comment = TicketComment::findOrFail($response->json('data.id'));
        $this->assertSame($payload, $comment->body);
        $this->assertNull($comment->body_html);
    }

    public function test_store_out_of_scope_403(): void
    {
        $this->authAsUserB();
        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", ['body' => 'x'], $this->authToken)
            ->assertStatus(403);
    }

    // ─── Show ────────────────────────────────────────────────────────────

    public function test_comment_serializes_null_system_event_and_integer_user_id(): void
    {
        $this->authAsUserA();
        $comment = $this->makeComment(['body' => 'سیستمی']);

        $response = $this->apiGet("/api/tickets/{$this->ticket->id}/comments/{$comment->id}", $this->authToken);
        $response->assertStatus(200);

        $this->assertArrayHasKey('system_event', $response->json('data'));
        $this->assertNull($response->json('data.system_event'));
        $this->assertIsInt($response->json('data.user_id'));
        $this->assertSame($this->user->id, $response->json('data.user_id'));
    }

    public function test_show_returns_comment(): void
    {
        $this->authAsUserA();
        $comment = $this->makeComment(['body' => 'بدنه کامنت']);
        $this->makeComment(['body' => 'پاسخ', 'parent_id' => $comment->id]);

        $response = $this->apiGet("/api/tickets/{$this->ticket->id}/comments/{$comment->id}", $this->authToken);

        $response->assertStatus(200)
            ->assertJsonPath('data.id', $comment->id)
            ->assertJsonPath('data.body', 'بدنه کامنت')
            ->assertJsonMissingPath('data.body_html')
            // #1189: nested replies obey the same body-only contract.
            ->assertJsonPath('data.children.0.body', 'پاسخ')
            ->assertJsonMissingPath('data.children.0.body_html');
    }

    /**
     * #2144: the raw-model comment responses (store/update) expose the same
     * flat author name as the list/detail responses.
     */
    public function test_store_and_update_comment_expose_the_author_name(): void
    {
        $this->authAsUserA();

        $created = $this->apiPost("/api/tickets/{$this->ticket->id}/comments", ['body' => 'تازه'], $this->authToken);
        $created->assertStatus(201)
            ->assertJsonPath('data.user.name', 'علی محمدی')
            ->assertJsonPath('data.user.n_code', $this->user->n_code)
            ->assertJsonPath('data.user.is_active', true);

        $commentId = $created->json('data.id');

        $this->apiPut("/api/tickets/{$this->ticket->id}/comments/{$commentId}", ['body' => 'ویرایش'], $this->authToken)
            ->assertStatus(200)
            ->assertJsonPath('data.user.name', 'علی محمدی');
    }

    /**
     * #2186: invalid `{ticket}`/`{comment}` segments must 404 at the route
     * constraint, not 500 from PostgreSQL rejecting the bigint comparison.
     */
    public function test_invalid_comment_id_returns_404(): void
    {
        $this->authAsUserA();
        $base = "/api/tickets/{$this->ticket->id}/comments";

        $this->apiGet("{$base}/abc", $this->authToken)->assertNotFound();
        $this->apiGet("{$base}/9999999999999999999", $this->authToken)->assertNotFound();
        // Numeric but missing: normal 404 from implicit binding.
        $this->apiGet("{$base}/999999", $this->authToken)->assertNotFound();

        $this->apiPut("{$base}/abc", ['body' => 'x'], $this->authToken)->assertNotFound();
        $this->apiDelete("{$base}/9999999999999999999", $this->authToken)->assertNotFound();
        $this->apiGet('/api/tickets/abc/comments', $this->authToken)->assertNotFound();
    }

    public function test_show_comment_from_other_ticket_404(): void
    {
        $this->authAsUserA();
        $otherTicket = Ticket::create([
            'ticket_code' => 'TC-Y'.fake()->unique()->numerify('####'),
            'subject' => 'Other', 'content' => 'Y',
            'unit_id' => $this->unit->id, 'user_id' => $this->user->id,
        ]);
        $foreign = $this->makeComment(['ticket_id' => $otherTicket->id]);

        // API audit: an unaddressable read answers 404, not 403.
        $this->apiGet("/api/tickets/{$this->ticket->id}/comments/{$foreign->id}", $this->authToken)
            ->assertStatus(404);
    }

    // ─── Update ──────────────────────────────────────────────────────────

    public function test_update_after_15min_403(): void
    {
        $this->authAsUserA();
        $comment = $this->makeComment();
        // Simulate 16 minutes passed
        TicketComment::where('id', $comment->id)->update([
            'created_at' => now()->subMinutes(16),
        ]);

        $this->apiPut("/api/tickets/{$this->ticket->id}/comments/{$comment->id}", [
            'body' => 'ویرایش دیرهنگام',
        ], $this->authToken)->assertStatus(403);
    }

    public function test_update_by_other_user_403(): void
    {
        $this->authAsUserA();
        $comment = $this->makeComment();

        $this->authAsUserB();
        $this->apiPut("/api/tickets/{$this->ticket->id}/comments/{$comment->id}", [
            'body' => 'دزدی',
        ], $this->authToken)->assertStatus(403);
    }

    public function test_update_by_author_within_15min_ok(): void
    {
        $this->authAsUserA();
        $comment = $this->makeComment();

        $this->apiPut("/api/tickets/{$this->ticket->id}/comments/{$comment->id}", [
            'body' => 'ویرایش درست',
        ], $this->authToken)->assertStatus(200)
            ->assertJsonPath('data.body', 'ویرایش درست')
            ->assertJsonMissingPath('data.body_html');
    }

    /**
     * #2246: the route gate must be no narrower than the author rule the
     * controller enforces (`canBeEditedBy`/`canBeDeletedBy`). An author with
     * only `create_ticket` — no `manage_unit_tickets`, no admin role — reaches
     * the controller and edits then deletes their own comment.
     */
    public function test_author_without_manage_can_edit_and_delete_own_comment(): void
    {
        $author = $this->makeCommentActor(['create_ticket']);
        $comment = $this->makeComment(['user_id' => $author['user']->id]);
        $base = "/api/tickets/{$this->ticket->id}/comments/{$comment->id}";

        $this->apiPut($base, ['body' => 'ویرایش نویسنده'], $author['token'])
            ->assertStatus(200)
            ->assertJsonPath('data.body', 'ویرایش نویسنده');

        $this->apiDelete($base, $author['token'])->assertStatus(200);

        $this->assertSoftDeleted('ticket_comments', ['id' => $comment->id]);
    }

    /**
     * #2246 negative control: a same-unit, in-scope `create_ticket` holder who
     * is NOT the author passes the route gate and dies on the controller's
     * author rule — the 403 message proves `canBeEditedBy`/`canBeDeletedBy`
     * (not the unit-scope check) made the ruling.
     */
    public function test_non_author_with_create_ticket_gets_the_author_rule_403(): void
    {
        $other = $this->makeCommentActor(['create_ticket']);
        $comment = $this->makeComment(['body' => 'بدنه اصلی']);
        $base = "/api/tickets/{$this->ticket->id}/comments/{$comment->id}";

        $this->apiPut($base, ['body' => 'دزدی'], $other['token'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Cannot edit this comment.');

        $this->apiDelete($base, $other['token'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Cannot delete this comment.');

        $this->assertSame('بدنه اصلی', $comment->fresh()->body);
        $this->assertNotSoftDeleted('ticket_comments', ['id' => $comment->id]);
    }

    /**
     * #2246: the OR is not a widening past the old contract — a manage-only
     * holder (the #1867 scenario, no `create_ticket`) still deletes another
     * user's comment, and can edit a comment they authored themselves.
     */
    public function test_manage_only_holder_keeps_its_delete_and_author_edit_access(): void
    {
        $manager = $this->makeCommentActor(['manage_unit_tickets']);

        $theirs = $this->makeComment();
        $this->apiDelete("/api/tickets/{$this->ticket->id}/comments/{$theirs->id}", $manager['token'])
            ->assertStatus(200);
        $this->assertSoftDeleted('ticket_comments', ['id' => $theirs->id]);

        $own = $this->makeComment(['user_id' => $manager['user']->id]);
        $this->apiPut("/api/tickets/{$this->ticket->id}/comments/{$own->id}", ['body' => 'ویرایش مدیر'], $manager['token'])
            ->assertStatus(200)
            ->assertJsonPath('data.body', 'ویرایش مدیر');
    }

    /**
     * #2246: opening the route gate must not widen the edit window. An author
     * with only `create_ticket` still gets the controller's 15-minute 403.
     */
    public function test_author_without_manage_after_15min_still_403(): void
    {
        $author = $this->makeCommentActor(['create_ticket']);
        $comment = $this->makeComment(['user_id' => $author['user']->id]);
        TicketComment::where('id', $comment->id)->update([
            'created_at' => now()->subMinutes(16),
        ]);

        $this->apiPut("/api/tickets/{$this->ticket->id}/comments/{$comment->id}", [
            'body' => 'ویرایش دیرهنگام',
        ], $author['token'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Cannot edit this comment.');

        $this->assertSame('بدنه کامنت', $comment->fresh()->body);
    }

    /**
     * #1521 guard: the update path follows `store` — the raw payload lands in
     * `body` and the inert `body_html` column is not populated.
     */
    public function test_update_keeps_an_html_payload_verbatim_in_body_and_leaves_body_html_empty(): void
    {
        $this->authAsUserA();
        $comment = $this->makeComment();
        $payload = '<script>alert(1)</script>';

        $response = $this->apiPut("/api/tickets/{$this->ticket->id}/comments/{$comment->id}", [
            'body' => $payload,
        ], $this->authToken)->assertStatus(200)
            ->assertJsonPath('data.body', $payload)
            ->assertJsonMissingPath('data.body_html');

        $row = TicketComment::findOrFail($comment->id);
        $this->assertSame($payload, $row->body);
        $this->assertNull($row->body_html);
    }

    // ─── Destroy ─────────────────────────────────────────────────────────

    public function test_destroy_by_admin_ok(): void
    {
        $this->authAsUserA();
        // Ensure the admin role exists (needed for canBeDeletedBy hasRole('admin'))
        if (! Role::where('name', 'admin')->exists()) {
            Role::firstOrCreate(['name' => 'admin']);
        }
        $this->user->assignRole('admin');
        $comment = $this->makeComment();

        $this->apiDelete("/api/tickets/{$this->ticket->id}/comments/{$comment->id}", $this->authToken)
            ->assertStatus(200);

        $this->assertSoftDeleted('ticket_comments', ['id' => $comment->id]);
    }

    public function test_destroy_by_other_user_403(): void
    {
        $this->authAsUserA();
        $comment = $this->makeComment();

        $this->authAsUserB();
        $this->apiDelete("/api/tickets/{$this->ticket->id}/comments/{$comment->id}", $this->authToken)
            ->assertStatus(403);
    }

    /**
     * #1895: deleting a parent must not orphan its replies. The whole subtree
     * is soft-deleted, the threaded list loses the child, and the child's own
     * endpoint 404s (the trashed root no longer hides a live descendant).
     * The API only loads one level of children, so grandchildren are asserted
     * in the database, never in the payload.
     */
    public function test_destroy_parent_soft_deletes_subtree_and_hides_it_from_threaded_list(): void
    {
        $this->authAsUserA();

        $root = $this->makeComment(['body' => 'ریشه']);
        $child = $this->makeComment(['body' => 'پاسخ', 'parent_id' => $root->id]);
        $grandchild = $this->makeComment(['body' => 'پاسخ به پاسخ', 'parent_id' => $child->id]);

        TicketCommentReaction::create([
            'comment_id' => $child->id,
            'user_id' => $this->user->id,
            'reaction' => 'heart',
        ]);

        $this->apiDelete("/api/tickets/{$this->ticket->id}/comments/{$root->id}", $this->authToken)
            ->assertStatus(200);

        $this->assertSoftDeleted('ticket_comments', ['id' => $root->id]);
        $this->assertSoftDeleted('ticket_comments', ['id' => $child->id]);
        $this->assertSoftDeleted('ticket_comments', ['id' => $grandchild->id]);

        $this->apiGet("/api/tickets/{$this->ticket->id}/comments?threaded=true", $this->authToken)
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        $this->apiGet("/api/tickets/{$this->ticket->id}/comments/{$child->id}", $this->authToken)
            ->assertStatus(404);

        // #1895 owner decision: reaction rows survive the soft delete.
        $this->assertDatabaseHas('ticket_comment_reactions', [
            'comment_id' => $child->id,
            'user_id' => $this->user->id,
            'reaction' => 'heart',
        ]);
    }

    // ─── Reactions ───────────────────────────────────────────────────────

    public function test_react_is_idempotent(): void
    {
        $this->authAsUserA();
        $comment = $this->makeComment();

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", ['reaction' => 'heart'], $this->authToken)
            ->assertStatus(200);
        $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", ['reaction' => 'heart'], $this->authToken)
            ->assertStatus(200);

        $this->assertEquals(1, TicketCommentReaction::where('comment_id', $comment->id)->count());
    }

    public function test_react_invalid_reaction_422(): void
    {
        $this->authAsUserA();
        $comment = $this->makeComment();

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", ['reaction' => '🤔'], $this->authToken)
            ->assertStatus(422);
    }

    public function test_unreact_removes_reaction(): void
    {
        $this->authAsUserA();
        $comment = $this->makeComment();
        TicketCommentReaction::create([
            'comment_id' => $comment->id,
            'user_id' => $this->user->id,
            'reaction' => 'rocket',
        ]);

        $this->forgetGuards();
        $this->withHeaders([
            'Authorization' => 'Bearer '.$this->authToken,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])->deleteJson("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", ['reaction' => 'rocket'])
            ->assertStatus(200);

        $this->assertEquals(0, TicketCommentReaction::where('comment_id', $comment->id)->count());
    }

    public function test_reactions_lists_counts_and_users(): void
    {
        $this->authAsUserA();
        $comment = $this->makeComment();
        TicketCommentReaction::create(['comment_id' => $comment->id, 'user_id' => $this->user->id, 'reaction' => '+1']);
        TicketCommentReaction::create(['comment_id' => $comment->id, 'user_id' => $this->otherUser->id, 'reaction' => '+1']);
        TicketCommentReaction::create(['comment_id' => $comment->id, 'user_id' => $this->user->id, 'reaction' => 'eyes']);

        $response = $this->apiGet("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/reactions", $this->authToken);
        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertEquals(2, $data['+1']['count']);
        $this->assertEquals(1, $data['eyes']['count']);
        $this->assertCount(2, $data['+1']['users']);

        // #2144: reaction users carry the same flat display name as every
        // other actor payload (and still expose the unmasked n_code).
        $users = collect($data['+1']['users'])->keyBy('n_code');
        $this->assertFlatActor($users[$this->user->n_code], $this->user->n_code, trim($this->user->person->f_name.' '.$this->user->person->l_name));
        $this->assertFlatActor($users[$this->otherUser->n_code], $this->otherUser->n_code, trim($this->otherUser->person->f_name.' '.$this->otherUser->person->l_name));
    }

    public function test_react_out_of_scope_403(): void
    {
        $this->authAsUserA();
        $comment = $this->makeComment();

        $this->authAsUserB();
        $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", ['reaction' => 'heart'], $this->authToken)
            ->assertStatus(403);
    }

    // ─── Notifications ───────────────────────────────────────────────────

    public function test_reply_notifies_parent_author(): void
    {
        $this->authAsUserA();
        $parent = $this->makeComment(['body' => 'والد']);

        // Other user replies to A's comment (from a ticket in B's scope? No —
        // same ticket, but user B can't access it. Use a second user in unit A.)
        $nCodeC = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCodeC, 'f_name' => 'سارا', 'l_name' => 'کریمی',
            't_id' => DB::table('tahsils')->first()->id,
            'e_id' => DB::table('estekhdams')->first()->id,
            's_id' => DB::table('semats')->first()->id,
            'r_id' => DB::table('radifs')->first()->id,
            'u_id' => $this->unit->id,
        ]);
        $userC = User::create(['n_code' => $nCodeC, 'password' => Hash::make('password')]);
        $userC->assignRole('admin');
        $userC->givePermissionTo(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $userC->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

        $tokenC = $this->createApiToken($userC, ['tickets:read', 'tickets:write']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'پاسخ به علی',
            'parent_id' => $parent->id,
        ], $tokenC)->assertStatus(201);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->user->id,
        ]);
    }

    public function test_mention_creates_notification(): void
    {
        $this->authAsUserA();

        // #2321: a mention target must be a member of a unit covering the
        // ticket's unit. This user is a direct member of unit A.
        $inScopeUser = $this->makeScopedUser($this->unit->id);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'سلام @'.$inScopeUser->n_code.' لطفا ببین',
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $inScopeUser->id,
        ]);
    }

    public function test_mention_of_author_scope_hr_user_without_membership_creates_no_notification(): void
    {
        $this->authAsUserA();

        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode,
            'f_name' => 'بدون',
            'l_name' => 'عضویت',
            't_id' => $this->lookupIds['tId'],
            'e_id' => $this->lookupIds['eId'],
            's_id' => $this->lookupIds['sId'],
            'r_id' => $this->lookupIds['rId'],
            'u_id' => $this->unit->id,
        ]);
        $hrOnlyUser = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $this->assertDatabaseMissing('user_units', ['user_id' => $hrOnlyUser->id]);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'سلام @'.$hrOnlyUser->n_code,
        ], $this->authToken)->assertStatus(201);

        $this->assertSame(
            0,
            Notification::query()->where('type', 'mention')->count(),
            'A user whose HR unit is in the author scope but has no membership must not be notified.',
        );
    }

    public function test_mention_of_ticket_unit_member_with_out_of_scope_hr_unit_notifies(): void
    {
        $this->authAsUserA();

        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode,
            'f_name' => 'عضو',
            'l_name' => 'واحد تیکت',
            't_id' => $this->lookupIds['tId'],
            'e_id' => $this->lookupIds['eId'],
            's_id' => $this->lookupIds['sId'],
            'r_id' => $this->lookupIds['rId'],
            'u_id' => $this->otherUnit->id,
        ]);
        $member = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $member->givePermissionTo('view_assigned_tickets');
        $member->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'سلام @'.$member->n_code,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $member->id,
            'type' => 'mention',
        ]);
    }

    public function test_mention_of_covering_parent_unit_member_notifies(): void
    {
        $this->authAsUserA();

        $parent = Unit::create(['name' => 'Parent Unit']);
        $parent->update(['is_active' => true]);
        $this->unit->update(['parent_id' => $parent->id, 'is_active' => true]);

        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode,
            'f_name' => 'عضو',
            'l_name' => 'واحد والد',
            't_id' => $this->lookupIds['tId'],
            'e_id' => $this->lookupIds['eId'],
            's_id' => $this->lookupIds['sId'],
            'r_id' => $this->lookupIds['rId'],
            'u_id' => $this->otherUnit->id,
        ]);
        $parentMember = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $parentMember->givePermissionTo('view_assigned_tickets');
        $parentMember->units()->attach($parent->id, ['role' => 'staff', 'is_primary' => true]);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'سلام @'.$parentMember->n_code,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $parentMember->id,
            'type' => 'mention',
        ]);
    }

    // ─── Mention cap and unit filter (issue #863) ─────────────────────────

    /**
     * A body packed with distinct, real, IN-SCOPE handles must not notify
     * more than `MAX_MENTIONS` recipients.
     *
     * Before the fix there was no cap at all: `array_unique` keeps every
     * distinct handle, so the `whereIn('n_code', …)` carried all of them and
     * `notifyMentions()` dispatched one job per match. The handle count is
     * deliberately far above the ceiling of a max-length body (a max:10000
     * body fits ~909 `@nnnnnnnnnn` handles) so the test also pins that the
     * bound holds for any number of handles, not just a realistic one.
     */
    public function test_mention_flood_does_not_exceed_the_cap(): void
    {
        $this->authAsUserA();

        $recipients = collect(range(1, 30))
            ->map(fn (): User => $this->makeScopedUser($this->unit->id));

        $body = 'لطفا بررسی کنید: '.implode(' ', $recipients->map(fn (User $u): string => '@'.$u->n_code)->all());

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => $body,
        ], $this->authToken)->assertStatus(201);

        $this->assertSame(
            TicketCommentController::MAX_MENTIONS,
            Notification::query()->where('type', 'mention')->count(),
            'A mention flood must be capped, not one notification per handle.',
        );
    }

    /**
     * A handle belonging to a user whose membership does not cover the ticket's
     * unit must not produce a notification — even though the same n_code
     * resolves to a real account and even though that account holds
     * `create_ticket`.
     */
    public function test_mention_of_out_of_scope_user_creates_no_notification(): void
    {
        $this->authAsUserA();

        // `$this->otherUser` is a real account in unit B with the full
        // ticket permission set, and the ticket is in unit A.
        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'سلام @'.$this->otherUser->n_code.' لطفا ببین',
        ], $this->authToken)->assertStatus(201);

        $this->assertSame(
            0,
            Notification::query()->where('type', 'mention')->count(),
            'An out-of-unit mention must not notify anyone.',
        );
    }

    /**
     * A mention whose handle resolves to a real account whose person has NO
     * unit (`persons.u_id IS NULL`) must not notify either.
     *
     * This is the fail-closed half of the unit filter: `whereIn('u_id', …)`
     * does not match a NULL unit, so a unit-less person is "in scope of
     * nothing" rather than "in scope of everything". Before the fix this row
     * matched `User::whereIn('n_code', …)` and was notified.
     *
     * Note the actor's scope is NOT empty here (it holds unit A), so this
     * test is not satisfied by the pre-existing ticket-scope 403 — it
     * exercises the mention predicate itself.
     */
    public function test_mention_of_unit_less_user_creates_no_notification(): void
    {
        $this->authAsUserA();

        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode,
            'f_name' => 'بدون',
            'l_name' => 'واحد',
            't_id' => $this->lookupIds['tId'],
            'e_id' => $this->lookupIds['eId'],
            's_id' => $this->lookupIds['sId'],
            'r_id' => $this->lookupIds['rId'],
            'u_id' => null,
        ]);
        $unitLessUser = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'سلام @'.$unitLessUser->n_code,
        ], $this->authToken)->assertStatus(201);

        $this->assertSame(
            0,
            Notification::query()->where('type', 'mention')->count(),
            'A unit-less mention target must not be notified.',
        );
    }

    public function test_reaction_notifies_comment_author(): void
    {
        $this->authAsUserA();
        $comment = $this->makeComment(['body' => 'کامنت علی']);

        // User B can't access; use user C in unit A
        $nCodeC = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCodeC, 'f_name' => 'سارا', 'l_name' => 'کریمی',
            't_id' => DB::table('tahsils')->first()->id,
            'e_id' => DB::table('estekhdams')->first()->id,
            's_id' => DB::table('semats')->first()->id,
            'r_id' => DB::table('radifs')->first()->id,
            'u_id' => $this->unit->id,
        ]);
        $userC = User::create(['n_code' => $nCodeC, 'password' => Hash::make('password')]);
        $userC->assignRole('admin');
        $userC->givePermissionTo(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $userC->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

        $tokenC = $this->createApiToken($userC, ['tickets:read', 'tickets:write']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", ['reaction' => 'heart'], $tokenC)
            ->assertStatus(200);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->user->id,
        ]);
    }

    public function test_react_twice_notifies_once(): void
    {
        // Issue #1346: reacting twice with the same reaction is the same
        // event — one notification row, keyed by comment + reactor + reaction.
        $this->authAsUserA();
        $comment = $this->makeComment(['body' => 'کامنت علی']);
        $tokenC = $this->makeScopedReactor();

        $url = "/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react";
        $this->apiPost($url, ['reaction' => 'heart'], $tokenC)->assertStatus(200);
        $this->apiPost($url, ['reaction' => 'heart'], $tokenC)->assertStatus(200);

        $rows = Notification::query()
            ->where('user_id', $this->user->id)
            ->where('type', 'reaction')
            ->get();

        $this->assertCount(1, $rows);

        $reactorId = TicketCommentReaction::query()
            ->where('comment_id', $comment->id)
            ->firstOrFail()
            ->user_id;

        $this->assertSame(
            'reaction:'.$comment->id.':'.$reactorId.':heart',
            $rows->first()->dedupe_key
        );
    }

    public function test_unreact_and_react_follows_decision_a(): void
    {
        // Issue #1346, decision (الف): removing and re-adding the same
        // reaction does NOT notify again while the first row is retained
        // (7-day retention horizon) — one row, not two.
        $this->authAsUserA();
        $comment = $this->makeComment(['body' => 'کامنت علی']);
        $tokenC = $this->makeScopedReactor();

        $url = "/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react";
        $this->apiPost($url, ['reaction' => 'heart'], $tokenC)->assertStatus(200);
        $this->apiDelete($url.'?reaction=heart', $tokenC)->assertStatus(200);
        $this->apiPost($url, ['reaction' => 'heart'], $tokenC)->assertStatus(200);

        $this->assertSame(
            1,
            Notification::query()
                ->where('user_id', $this->user->id)
                ->where('type', 'reaction')
                ->count(),
            'Re-adding the same reaction must not notify again while the first row is retained.'
        );
    }

    /**
     * #2462: a reply must not notify a parent author who commented while in
     * scope but has since lost membership. The actor is in scope, so the
     * assertion cannot be satisfied by a 403 on the actor.
     */
    public function test_reply_to_out_of_scope_parent_author_creates_no_notification(): void
    {
        $formerAuthor = $this->makeScopedUser($this->unit->id);
        $parent = $this->makeComment(['user_id' => $formerAuthor->id, 'body' => 'والد']);

        $formerAuthor->units()->detach($this->unit->id);

        $this->authAsUserA();
        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'پاسخ به والد',
            'parent_id' => $parent->id,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseHas('ticket_comments', [
            'ticket_id' => $this->ticket->id,
            'parent_id' => $parent->id,
            'user_id' => $this->user->id,
        ]);

        $this->assertSame(
            0,
            Notification::query()->where('type', 'reply')->count(),
            'A parent author outside the ticket scope must not be notified of a reply.',
        );

        $formerToken = $this->createApiToken($formerAuthor, ['tickets:read', 'tickets:write']);
        $this->apiGet("/api/tickets/{$this->ticket->id}", $formerToken)->assertStatus(404);
    }

    /**
     * #2462: a reaction must not notify a comment author who lost scope when
     * the ticket was forwarded to another unit. The reactor is in scope of
     * the ticket's new unit.
     */
    public function test_reaction_on_author_out_of_scope_after_forward_creates_no_notification(): void
    {
        $formerAuthor = $this->makeScopedUser($this->unit->id);
        $comment = $this->makeComment(['user_id' => $formerAuthor->id, 'body' => 'کامنت نویسنده']);

        $this->ticket->update(['unit_id' => $this->otherUnit->id]);

        $this->authAsUserB();
        $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", ['reaction' => 'heart'], $this->authToken)
            ->assertStatus(200);

        $this->assertDatabaseHas('ticket_comment_reactions', [
            'comment_id' => $comment->id,
            'user_id' => $this->otherUser->id,
            'reaction' => 'heart',
        ]);

        $this->assertSame(
            0,
            Notification::query()->where('type', 'reaction')->count(),
            'A comment author outside the forwarded ticket scope must not be notified of a reaction.',
        );

        $formerToken = $this->createApiToken($formerAuthor, ['tickets:read', 'tickets:write']);
        $this->apiGet("/api/tickets/{$this->ticket->id}", $formerToken)->assertStatus(404);
    }

    public function test_reply_notifies_covering_parent_unit_member(): void
    {
        $parent = Unit::create(['name' => 'Parent Unit']);
        $parent->update(['is_active' => true]);
        $this->unit->update(['parent_id' => $parent->id, 'is_active' => true]);

        $parentAuthor = $this->makeScopedUser($parent->id);
        $comment = $this->makeComment(['user_id' => $parentAuthor->id, 'body' => 'والد']);

        $this->authAsUserA();
        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'پاسخ',
            'parent_id' => $comment->id,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $parentAuthor->id,
            'type' => 'reply',
        ]);
    }

    public function test_reaction_notifies_covering_parent_unit_member(): void
    {
        $parent = Unit::create(['name' => 'Parent Unit']);
        $parent->update(['is_active' => true]);
        $this->unit->update(['parent_id' => $parent->id, 'is_active' => true]);

        $parentAuthor = $this->makeScopedUser($parent->id);
        $comment = $this->makeComment(['user_id' => $parentAuthor->id, 'body' => 'کامنت']);

        $this->authAsUserA();
        $reactorToken = $this->makeScopedReactor();
        $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", ['reaction' => 'heart'], $reactorToken)
            ->assertStatus(200);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $parentAuthor->id,
            'type' => 'reaction',
        ]);
    }

    public function test_reply_to_author_without_membership_creates_no_notification(): void
    {
        $this->authAsUserA();

        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode,
            'f_name' => 'بدون',
            'l_name' => 'عضویت',
            't_id' => $this->lookupIds['tId'],
            'e_id' => $this->lookupIds['eId'],
            's_id' => $this->lookupIds['sId'],
            'r_id' => $this->lookupIds['rId'],
            'u_id' => $this->unit->id,
        ]);
        $unitLessAuthor = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $this->assertDatabaseMissing('user_units', ['user_id' => $unitLessAuthor->id]);

        $parent = $this->makeComment(['user_id' => $unitLessAuthor->id, 'body' => 'والد']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'پاسخ',
            'parent_id' => $parent->id,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseHas('ticket_comments', [
            'ticket_id' => $this->ticket->id,
            'parent_id' => $parent->id,
            'user_id' => $this->user->id,
        ]);

        $this->assertSame(
            0,
            Notification::query()->where('type', 'reply')->count(),
            'A reply recipient with no user_units row must not be notified.',
        );
    }

    public function test_reaction_on_author_without_membership_creates_no_notification(): void
    {
        $this->authAsUserA();

        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode,
            'f_name' => 'بدون',
            'l_name' => 'عضویت',
            't_id' => $this->lookupIds['tId'],
            'e_id' => $this->lookupIds['eId'],
            's_id' => $this->lookupIds['sId'],
            'r_id' => $this->lookupIds['rId'],
            'u_id' => $this->unit->id,
        ]);
        $unitLessAuthor = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $this->assertDatabaseMissing('user_units', ['user_id' => $unitLessAuthor->id]);

        $comment = $this->makeComment(['user_id' => $unitLessAuthor->id, 'body' => 'کامنت']);
        $reactorToken = $this->makeScopedReactor();

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", ['reaction' => 'heart'], $reactorToken)
            ->assertStatus(200);

        $this->assertDatabaseHas('ticket_comment_reactions', [
            'comment_id' => $comment->id,
            'reaction' => 'heart',
        ]);

        $this->assertSame(
            0,
            Notification::query()->where('type', 'reaction')->count(),
            'A reaction recipient with no user_units row must not be notified.',
        );
    }

    // ─── #2481: ticket-notification recipients need the view-permission half ───

    public function test_mention_notifies_direct_only_view_permission_holder(): void
    {
        $this->authAsUserA();
        $target = $this->makeNotificationTarget($this->unit->id, ['view_assigned_tickets']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'سلام @'.$target->n_code,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $target->id,
            'type' => 'mention',
        ]);
    }

    public function test_mention_notifies_role_only_view_permission_holder(): void
    {
        $this->authAsUserA();
        $this->makeViewAllTicketsRole();
        $target = $this->makeNotificationTarget($this->unit->id, [], 'ticket_view_all');

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'سلام @'.$target->n_code,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $target->id,
            'type' => 'mention',
        ]);
    }

    public function test_mention_skips_member_who_never_had_view_permission(): void
    {
        $this->authAsUserA();
        $target = $this->makeNotificationTarget($this->unit->id, ['create_ticket']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'سلام @'.$target->n_code,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseMissing('notifications', ['user_id' => $target->id, 'type' => 'mention']);
    }

    public function test_mention_skips_member_who_lost_view_permission(): void
    {
        $this->authAsUserA();
        $target = $this->makeNotificationTarget($this->unit->id, ['view_assigned_tickets']);
        $target->revokePermissionTo('view_assigned_tickets');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'سلام @'.$target->n_code,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseMissing('notifications', ['user_id' => $target->id, 'type' => 'mention']);
    }

    public function test_mention_skips_manage_unit_tickets_only_holder(): void
    {
        $this->authAsUserA();
        $target = $this->makeNotificationTarget($this->unit->id, ['manage_unit_tickets']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'سلام @'.$target->n_code,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseMissing('notifications', ['user_id' => $target->id, 'type' => 'mention']);
    }

    public function test_reply_notifies_direct_only_view_permission_holder(): void
    {
        $this->authAsUserA();
        $target = $this->makeNotificationTarget($this->unit->id, ['view_assigned_tickets']);
        $parent = $this->makeComment(['user_id' => $target->id, 'body' => 'والد']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'پاسخ',
            'parent_id' => $parent->id,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseHas('notifications', ['user_id' => $target->id, 'type' => 'reply']);
    }

    public function test_reply_notifies_role_only_view_permission_holder(): void
    {
        $this->authAsUserA();
        $this->makeViewAllTicketsRole();
        $target = $this->makeNotificationTarget($this->unit->id, [], 'ticket_view_all');
        $parent = $this->makeComment(['user_id' => $target->id, 'body' => 'والد']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'پاسخ',
            'parent_id' => $parent->id,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseHas('notifications', ['user_id' => $target->id, 'type' => 'reply']);
    }

    public function test_reply_skips_author_who_never_had_view_permission(): void
    {
        $this->authAsUserA();
        $target = $this->makeNotificationTarget($this->unit->id, ['create_ticket']);
        $parent = $this->makeComment(['user_id' => $target->id, 'body' => 'والد']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'پاسخ',
            'parent_id' => $parent->id,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseMissing('notifications', ['user_id' => $target->id, 'type' => 'reply']);
    }

    public function test_reply_skips_author_who_lost_view_permission(): void
    {
        $this->authAsUserA();
        $target = $this->makeNotificationTarget($this->unit->id, ['view_assigned_tickets']);
        $target->revokePermissionTo('view_assigned_tickets');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $parent = $this->makeComment(['user_id' => $target->id, 'body' => 'والد']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'پاسخ',
            'parent_id' => $parent->id,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseMissing('notifications', ['user_id' => $target->id, 'type' => 'reply']);
    }

    public function test_reply_skips_manage_unit_tickets_only_author(): void
    {
        $this->authAsUserA();
        $target = $this->makeNotificationTarget($this->unit->id, ['manage_unit_tickets']);
        $parent = $this->makeComment(['user_id' => $target->id, 'body' => 'والد']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments", [
            'body' => 'پاسخ',
            'parent_id' => $parent->id,
        ], $this->authToken)->assertStatus(201);

        $this->assertDatabaseMissing('notifications', ['user_id' => $target->id, 'type' => 'reply']);
    }

    public function test_reaction_notifies_direct_only_view_permission_holder(): void
    {
        $this->authAsUserA();
        $target = $this->makeNotificationTarget($this->unit->id, ['view_assigned_tickets']);
        $comment = $this->makeComment(['user_id' => $target->id, 'body' => 'کامنت']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", ['reaction' => 'heart'], $this->authToken)
            ->assertStatus(200);

        $this->assertDatabaseHas('notifications', ['user_id' => $target->id, 'type' => 'reaction']);
    }

    public function test_reaction_notifies_role_only_view_permission_holder(): void
    {
        $this->authAsUserA();
        $this->makeViewAllTicketsRole();
        $target = $this->makeNotificationTarget($this->unit->id, [], 'ticket_view_all');
        $comment = $this->makeComment(['user_id' => $target->id, 'body' => 'کامنت']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", ['reaction' => 'heart'], $this->authToken)
            ->assertStatus(200);

        $this->assertDatabaseHas('notifications', ['user_id' => $target->id, 'type' => 'reaction']);
    }

    public function test_reaction_skips_author_who_never_had_view_permission(): void
    {
        $this->authAsUserA();
        $target = $this->makeNotificationTarget($this->unit->id, ['create_ticket']);
        $comment = $this->makeComment(['user_id' => $target->id, 'body' => 'کامنت']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", ['reaction' => 'heart'], $this->authToken)
            ->assertStatus(200);

        $this->assertDatabaseMissing('notifications', ['user_id' => $target->id, 'type' => 'reaction']);
    }

    public function test_reaction_skips_author_who_lost_view_permission(): void
    {
        $this->authAsUserA();
        $target = $this->makeNotificationTarget($this->unit->id, ['view_assigned_tickets']);
        $target->revokePermissionTo('view_assigned_tickets');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $comment = $this->makeComment(['user_id' => $target->id, 'body' => 'کامنت']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", ['reaction' => 'heart'], $this->authToken)
            ->assertStatus(200);

        $this->assertDatabaseMissing('notifications', ['user_id' => $target->id, 'type' => 'reaction']);
    }

    public function test_reaction_skips_manage_unit_tickets_only_author(): void
    {
        $this->authAsUserA();
        $target = $this->makeNotificationTarget($this->unit->id, ['manage_unit_tickets']);
        $comment = $this->makeComment(['user_id' => $target->id, 'body' => 'کامنت']);

        $this->apiPost("/api/tickets/{$this->ticket->id}/comments/{$comment->id}/react", ['reaction' => 'heart'], $this->authToken)
            ->assertStatus(200);

        $this->assertDatabaseMissing('notifications', ['user_id' => $target->id, 'type' => 'reaction']);
    }

    /**
     * A second user in the same unit, with a token, for the reaction tests.
     */
    private function makeScopedReactor(): string
    {
        $nCodeC = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCodeC, 'f_name' => 'سارا', 'l_name' => 'کریمی',
            't_id' => DB::table('tahsils')->first()->id,
            'e_id' => DB::table('estekhdams')->first()->id,
            's_id' => DB::table('semats')->first()->id,
            'r_id' => DB::table('radifs')->first()->id,
            'u_id' => $this->unit->id,
        ]);
        $userC = User::create(['n_code' => $nCodeC, 'password' => Hash::make('password')]);
        $userC->assignRole('admin');
        $userC->givePermissionTo(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $userC->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

        return $this->createApiToken($userC, ['tickets:read', 'tickets:write']);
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
}
