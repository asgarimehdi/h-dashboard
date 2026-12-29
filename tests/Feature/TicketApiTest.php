<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TicketController;
use App\Models\Attachment;
use App\Models\Person;
use App\Models\TaskActivity;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use App\Rules\TicketTargetUnit;
use Database\Seeders\PermissionSeeder;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(TicketController::class);

class TicketApiTest extends TestCase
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
     * Create a second user in the SAME unit as the given unit.
     * Returns the user with the 'admin' role and all ticket permissions.
     */
    protected function createSecondUserInUnit(Unit $unit): User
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
     * #2467: the seeded expert capability set — create_ticket +
     * view_assigned_tickets only, no manage_unit_tickets/view_all_tickets —
     * with a Person profile and membership in the given unit.
     */
    protected function createExpertInUnit(Unit $unit): User
    {
        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode, 'f_name' => 'Expert', 'l_name' => 'Member',
            't_id' => DB::table('tahsils')->first()->id,
            'e_id' => DB::table('estekhdams')->first()->id,
            's_id' => DB::table('semats')->first()->id,
            'r_id' => DB::table('radifs')->first()->id,
            'u_id' => $unit->id,
        ]);
        $user = User::factory()->create(['n_code' => $nCode]);
        $user->givePermissionTo(['create_ticket', 'view_assigned_tickets']);
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        return $user;
    }

    /**
     * #1523: a ticket target must be both receiving and active. `UnitFactory`
     * sets neither flag, so the migration defaults apply (`is_active = true`,
     * `can_receive_tickets = false`) and a bare factory unit is NOT a valid
     * destination. Opt in explicitly wherever the ticket must be created.
     *
     * @param  array<string>  $permissions
     * @return array{user: User, unit: Unit}
     */
    protected function createUserWithReceivingUnit(array $permissions = [], ?string $role = null): array
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit($permissions, $role);
        $unit->update(['is_active' => true, 'can_receive_tickets' => true]);

        return ['user' => $user, 'unit' => $unit];
    }

    /**
     * #2139: a destination that is NOT the caller's own unit (the web picker
     * and `store()` both reject that) but is a valid ticket target.
     */
    protected function createReceivingUnit(): Unit
    {
        $unit = Unit::factory()->create();
        $unit->update(['is_active' => true, 'can_receive_tickets' => true]);

        return $unit;
    }

    public function test_unauthenticated_user_cannot_access_tickets(): void
    {
        $response = $this->getJson('/api/tickets');
        $response->assertStatus(401);
    }

    public function test_authenticated_user_can_list_tickets(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        Ticket::create(['ticket_code' => 'T-001', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Test', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created']);

        $token = $this->createApiToken($user, ['tickets:read']);
        $response = $this->apiGet('/api/tickets', $token);

        $response->assertStatus(200)
            ->assertJsonStructure(['data', 'meta']);
    }

    /**
     * #1189: the list payload is the pre-decision shape MINUS `content`; every
     * other field (and every `whenLoaded` block) stays exactly as it was.
     */
    public function test_index_does_not_expose_ticket_content(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        Ticket::create(['ticket_code' => 'T-LIST-1', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'First', 'content' => 'First body', 'priority' => 'normal', 'status' => 'created']);
        Ticket::create(['ticket_code' => 'T-LIST-2', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Second', 'content' => 'Second body', 'priority' => 'urgent', 'status' => 'created']);

        $token = $this->createApiToken($user, ['tickets:read']);
        $response = $this->apiGet('/api/tickets', $token);

        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertCount(2, $data);

        foreach ($data as $item) {
            $this->assertArrayNotHasKey('content', $item);
            $this->assertArrayHasKey('subject', $item);
        }

        $keys = array_keys($data[0]);
        sort($keys);
        $expected = [
            'accepted_at', 'assignee', 'completed_at', 'created_at', 'current_assignee_id',
            'deadline', 'id', 'priority', 'status', 'status_name', 'subject', 'ticket_code',
            'unit', 'unit_id', 'updated_at', 'user', 'user_id',
        ];
        sort($expected);
        $this->assertSame($expected, $keys, 'The list shape must stay unchanged apart from dropping content.');
    }

    /**
     * #1751: the page query must select exactly the allowlist and must never
     * pull the TEXT `content` column. The anti-vacuous `assertCount(1, …)` is
     * load-bearing: without it the test would pass on an empty query log.
     */
    public function test_index_page_query_selects_the_allowlist_without_content(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        Ticket::create([
            'ticket_code' => 'T-HEAVY', 'user_id' => $user->id, 'unit_id' => $unit->id,
            'subject' => 'Heavy', 'content' => str_repeat('م', 20000),
            'priority' => 'normal', 'status' => 'created',
        ]);

        $token = $this->createApiToken($user, ['tickets:read']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->apiGet('/api/tickets', $token)->assertStatus(200);
        $log = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $pageQueries = $log->filter(fn (string $sql): bool => str_starts_with($sql, 'select ')
            && str_contains($sql, ' from "tickets"')
            && ! str_contains($sql, 'count(*)'));

        $this->assertCount(1, $pageQueries, 'exactly one tickets page query expected');

        $sql = (string) $pageQueries->first();

        $this->assertStringNotContainsString('"content"', $sql);

        preg_match('/^select (.+?) from "tickets"/s', $sql, $m);
        $columns = array_map(fn (string $c): string => trim($c, ' "'), explode(',', $m[1]));
        sort($columns);

        $expected = [
            'id', 'ticket_code', 'subject', 'priority', 'status', 'user_id', 'unit_id',
            'current_assignee_id', 'deadline', 'accepted_at', 'completed_at', 'created_at', 'updated_at',
        ];
        sort($expected);
        $this->assertSame($expected, $columns, 'the list query must select exactly the allowlist.');
    }

    /**
     * #1751: an FK column dropped from the allowlist nulls its relation
     * silently, so assert the relation VALUES, not just their keys.
     */
    public function test_index_relations_still_resolve_after_explicit_select(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $assignee = $this->createSecondUserInUnit($unit);

        $ticket = Ticket::create([
            'ticket_code' => 'T-REL', 'user_id' => $user->id, 'unit_id' => $unit->id,
            'subject' => 'Relations', 'content' => '', 'priority' => 'normal', 'status' => 'created',
        ]);
        $ticket->update(['current_assignee_id' => $assignee->id]);

        $token = $this->createApiToken($user, ['tickets:read']);
        $this->apiGet('/api/tickets', $token)
            ->assertStatus(200)
            ->assertJsonPath('data.0.unit.id', $unit->id)
            ->assertJsonPath('data.0.user.n_code', $user->n_code)
            ->assertJsonPath('data.0.assignee.n_code', $assignee->n_code);
    }

    /**
     * #2144: every ticket actor payload carries a flat display `name` resolved
     * without a session, and `n_code` stays unmasked (the #863 mention syntax
     * keys on it). Both the list and the detail shape are pinned here.
     */
    public function test_index_and_show_expose_actor_names_and_keep_n_code(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $assignee = $this->createSecondUserInUnit($unit);

        $ticket = Ticket::create([
            'ticket_code' => 'T-NAMES', 'user_id' => $user->id, 'unit_id' => $unit->id,
            'subject' => 'Names', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created',
            'current_assignee_id' => $assignee->id,
        ]);

        $creatorName = trim($user->person->f_name.' '.$user->person->l_name);

        $token = $this->createApiToken($user, ['tickets:read']);

        $this->apiGet('/api/tickets', $token)
            ->assertStatus(200)
            ->assertJsonPath('data.0.user.name', $creatorName)
            ->assertJsonPath('data.0.user.n_code', $user->n_code)
            ->assertJsonPath('data.0.user.is_active', true)
            ->assertJsonPath('data.0.assignee.name', 'A B')
            ->assertJsonPath('data.0.assignee.n_code', $assignee->n_code)
            ->assertJsonPath('data.0.assignee.is_active', true)
            ->assertJsonMissingPath('data.0.user.person')
            ->assertJsonMissingPath('data.0.assignee.person');

        $this->apiGet("/api/tickets/{$ticket->id}", $token)
            ->assertStatus(200)
            ->assertJsonPath('data.user.name', $creatorName)
            ->assertJsonPath('data.user.n_code', $user->n_code)
            ->assertJsonPath('data.assignee.name', 'A B')
            ->assertJsonPath('data.assignee.n_code', $assignee->n_code)
            ->assertJsonMissingPath('data.user.person')
            ->assertJsonMissingPath('data.assignee.person');
    }

    /**
     * #2144: `activities[].user` is one of the actor payloads that used to only
     * expose `id, n_code`; it must now carry the same flat display name.
     */
    public function test_show_activity_actor_exposes_a_flat_name(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-ACT-NAME', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Activity', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created']);

        TaskActivity::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'action' => 'created',
            'description' => 'x',
        ]);

        $creatorName = trim($user->person->f_name.' '.$user->person->l_name);
        $token = $this->createApiToken($user, ['tickets:read']);

        $response = $this->apiGet("/api/tickets/{$ticket->id}", $token);

        $response->assertStatus(200)
            ->assertJsonPath('data.activities.0.user.name', $creatorName)
            ->assertJsonPath('data.activities.0.user.n_code', $user->n_code)
            ->assertJsonPath('data.activities.0.user.is_active', true);

        $this->assertArrayNotHasKey('person', $response->json('data.activities.0.user'));
    }

    /**
     * #2144: store/update/assign/accept/complete return the detail resource, so
     * each of them must eager-load the actor relations — otherwise `name` is
     * silently absent from five of the six ticket write responses.
     */
    public function test_ticket_write_responses_expose_actor_names(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithReceivingUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        // #2139: the caller's own unit is no longer a valid destination (the
        // store endpoint rejects it, matching the web picker). Target a child
        // of the caller's unit: still inside both the creator's and the
        // assignee's accessible scope (descendants are included), so the
        // update/assign/accept/complete writes this test exercises stay valid.
        $target = Unit::create(['name' => 'Actor Target', 'parent_id' => $unit->id]);
        $target->update(['is_active' => true, 'can_receive_tickets' => true]);
        $assignee = $this->createSecondUserInUnit($unit);

        $creatorName = trim($user->person->f_name.' '.$user->person->l_name);
        $creatorToken = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $assigneeToken = $this->createApiToken($assignee, ['tickets:read', 'tickets:write']);

        $created = $this->apiPost('/api/tickets', [
            'subject' => 'Names', 'content' => 'Body', 'priority' => 'normal', 'unit_id' => $target->id,
        ], $creatorToken);
        $created->assertStatus(201)
            ->assertJsonPath('data.user.name', $creatorName)
            ->assertJsonPath('data.user.n_code', $user->n_code);

        $ticketId = (int) $created->json('data.id');

        $this->apiPut("/api/tickets/{$ticketId}", ['subject' => 'Renamed'], $creatorToken)
            ->assertStatus(200)
            ->assertJsonPath('data.user.name', $creatorName);

        $this->apiPost("/api/tickets/{$ticketId}/assign", ['assignee_id' => $assignee->id], $creatorToken)
            ->assertStatus(200)
            ->assertJsonPath('data.user.name', $creatorName)
            ->assertJsonPath('data.assignee.name', 'A B')
            ->assertJsonPath('data.assignee.n_code', $assignee->n_code);

        $this->apiPost("/api/tickets/{$ticketId}/accept", [], $assigneeToken)
            ->assertStatus(200)
            ->assertJsonPath('data.assignee.name', 'A B')
            ->assertJsonPath('data.assignee.is_active', true);

        $this->apiPost("/api/tickets/{$ticketId}/complete", [], $assigneeToken)
            ->assertStatus(200)
            ->assertJsonPath('data.assignee.name', 'A B')
            ->assertJsonPath('data.assignee.is_active', true);
    }

    /**
     * #2144 owner decision: a soft-deleted actor is returned through
     * `ActorLabel::eagerLoadActor` with the real name and `is_active: false`,
     * instead of disappearing from the payload.
     */
    public function test_soft_deleted_creator_keeps_the_real_name_and_reports_inactive(): void
    {
        ['user' => $creator, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $viewer = $this->createSecondUserInUnit($unit);

        $ticket = Ticket::create(['ticket_code' => 'T-DEL-ACTOR', 'user_id' => $creator->id, 'unit_id' => $unit->id, 'subject' => 'Deleted actor', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created']);
        $creatorName = trim($creator->person->f_name.' '.$creator->person->l_name);

        $creator->delete();

        $token = $this->createApiToken($viewer, ['tickets:read']);

        $this->apiGet("/api/tickets/{$ticket->id}", $token)
            ->assertStatus(200)
            ->assertJsonPath('data.user.name', $creatorName)
            ->assertJsonPath('data.user.n_code', $creator->n_code)
            ->assertJsonPath('data.user.is_active', false);
    }

    /**
     * #2144 acceptance: the query count for the list must not grow with the
     * number of rows. A per-row `person` lookup (the shape a regression would
     * take) shows up here as +19 queries.
     */
    public function test_index_query_count_is_constant_as_rows_grow(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');

        $create = function (int $i) use ($user, $unit): void {
            Ticket::create([
                'ticket_code' => 'T-N+1-'.$i, 'user_id' => $user->id, 'unit_id' => $unit->id,
                'subject' => "Row {$i}", 'content' => 'Body', 'priority' => 'normal', 'status' => 'created',
            ]);
        };

        $token = $this->createApiToken($user, ['tickets:read']);

        // Sanctum stamps `personal_access_tokens.last_used_at` (second
        // precision) on every authenticated request whose stored value differs
        // from `now()`. With a live clock and CI's coverage overhead, the
        // first measured request can cross a second boundary and pick up that
        // UPDATE while the second does not, so the two counts differ by an
        // auth write that has nothing to do with the row count (the 9-vs-8
        // flake). A frozen clock makes the warm-up stamp the token once and
        // keeps both measurements clean.
        $this->freezeTime();

        $create(1);
        // Warm the route/permission caches so both measured requests share the
        // same fixed overhead.
        $this->apiGet('/api/tickets', $token)->assertStatus(200);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->apiGet('/api/tickets', $token)->assertStatus(200);
        $oneRow = count(DB::getQueryLog());
        DB::disableQueryLog();

        foreach (range(2, 20) as $i) {
            $create($i);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->apiGet('/api/tickets', $token)->assertStatus(200);
        $twentyRows = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($oneRow, $twentyRows, "The list query count grew from {$oneRow} to {$twentyRows} with 20 rows.");
        $this->assertLessThanOrEqual(10, $twentyRows, "The list does more fixed queries than expected: {$twentyRows}.");
    }

    /**
     * #2145: a helper for the list-search tests — the field defaults keep each
     * test focused on the predicate under test.
     */
    private function makeTicket(User $user, Unit $unit, array $attributes = []): Ticket
    {
        return Ticket::create([
            'ticket_code' => 'T-'.fake()->unique()->bothify('???###'),
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Subject',
            'content' => 'Body',
            'priority' => 'normal',
            'status' => 'created',
            ...$attributes,
        ]);
    }

    /**
     * #2145: `search` matches the full code and any part of it. The web
     * `applyTicketSearch()` contract is `contains`, not prefix.
     */
    public function test_index_search_matches_full_and_partial_ticket_code(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'view_all_tickets'], 'admin');
        $target = $this->makeTicket($user, $unit, ['ticket_code' => 'T-AB12CD34']);
        $this->makeTicket($user, $unit, ['ticket_code' => 'T-ZZ99YY88']);

        $token = $this->createApiToken($user, ['tickets:read']);

        $full = $this->apiGet('/api/tickets?'.http_build_query(['search' => 'T-AB12CD34']), $token);
        $full->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertSame($target->id, $full->json('data.0.id'));

        $partial = $this->apiGet('/api/tickets?'.http_build_query(['search' => 'B12C']), $token);
        $partial->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertSame($target->id, $partial->json('data.0.id'));

        // Case stays byte-sensitive, exactly like the web search: a lowercase
        // code finds nothing (documented in references/api-endpoints.md).
        $lower = $this->apiGet('/api/tickets?'.http_build_query(['search' => 't-ab12cd34']), $token);
        $lower->assertStatus(200)->assertJsonCount(0, 'data');
    }

    /**
     * #2145: the folded arms — the subject is STORED with an Arabic yeh, an
     * Arabic kaf and a ZWNJ, and searched with the Persian spellings and a
     * space. A raw LIKE on `subject` fails this; `applyTicketSearch()` does not.
     */
    public function test_index_search_folds_persian_subject_variants(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'view_all_tickets'], 'admin');
        $stored = $this->makeTicket($user, $unit, [
            'ticket_code' => 'T-FOLD',
            'subject' => "پشتيباني\u{200C}شبكه",
        ]);
        $this->makeTicket($user, $unit, ['ticket_code' => 'T-OTHER', 'subject' => 'موضوع نامرتبط']);

        $token = $this->createApiToken($user, ['tickets:read']);

        // Persian yeh (ی) and kaf (ک) plus a plain space instead of the ZWNJ.
        $response = $this->apiGet('/api/tickets?'.http_build_query(['search' => 'پشتیبانی شبکه']), $token);

        $response->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertSame($stored->id, $response->json('data.0.id'));

        // A partial subject is enough (contains, not exact).
        $partial = $this->apiGet('/api/tickets?'.http_build_query(['search' => 'شبکه']), $token);
        $partial->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertSame($stored->id, $partial->json('data.0.id'));
    }

    /**
     * #2145: `%`, `_` and `\` are literals in the term, and `%%` matches only a
     * literal "%%" — it must never fall back to "return everything".
     */
    public function test_index_search_escapes_like_wildcards(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'view_all_tickets'], 'admin');
        $percent = $this->makeTicket($user, $unit, ['subject' => 'پورت 100% خراب']);
        $percentDecoy = $this->makeTicket($user, $unit, ['subject' => 'پورت 100X خراب']);
        $underscore = $this->makeTicket($user, $unit, ['subject' => 'پورت a_b']);
        $underscoreDecoy = $this->makeTicket($user, $unit, ['subject' => 'پورت axb']);
        $backslash = $this->makeTicket($user, $unit, ['subject' => 'مسیر back\\slash']);
        $backslashDecoy = $this->makeTicket($user, $unit, ['subject' => 'مسیر backslash']);

        $token = $this->createApiToken($user, ['tickets:read']);

        $percentResponse = $this->apiGet('/api/tickets?'.http_build_query(['search' => '100%']), $token);
        $percentResponse->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertSame($percent->id, $percentResponse->json('data.0.id'));
        $this->assertNotSame($percentDecoy->id, $percentResponse->json('data.0.id'));

        $underscoreResponse = $this->apiGet('/api/tickets?'.http_build_query(['search' => 'a_b']), $token);
        $underscoreResponse->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertSame($underscore->id, $underscoreResponse->json('data.0.id'));
        $this->assertNotSame($underscoreDecoy->id, $underscoreResponse->json('data.0.id'));

        $backslashResponse = $this->apiGet('/api/tickets?'.http_build_query(['search' => 'back\\slash']), $token);
        $backslashResponse->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertSame($backslash->id, $backslashResponse->json('data.0.id'));
        $this->assertNotSame($backslashDecoy->id, $backslashResponse->json('data.0.id'));

        // All six rows exist and the user can list them unfiltered.
        $this->apiGet('/api/tickets', $token)->assertStatus(200)->assertJsonCount(6, 'data');

        $this->apiGet('/api/tickets?'.http_build_query(['search' => '%%']), $token)
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    /**
     * #2145: an out-of-scope `unit_id` is a raw filter on the fail-closed
     * scope — an empty page, never a leak and never a 403. The base
     * `whereIn('unit_id', accessibleIds())` is not bypassed by the filter.
     */
    public function test_index_search_and_unit_id_never_leak_out_of_scope_tickets(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'view_all_tickets'], 'admin');
        $otherUnit = Unit::factory()->create();

        $mine = $this->makeTicket($user, $unit, ['subject' => 'اشتراک شبکه']);
        $theirs = $this->makeTicket($user, $otherUnit, ['subject' => 'خارج از دسترس']);

        $token = $this->createApiToken($user, ['tickets:read']);

        $scoped = $this->apiGet('/api/tickets?'.http_build_query(['search' => 'اشتراک شبکه']), $token);
        $scoped->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertSame($mine->id, $scoped->json('data.0.id'));

        $outOfScopeSearch = $this->apiGet('/api/tickets?'.http_build_query(['search' => 'خارج از دسترس']), $token);
        $outOfScopeSearch->assertStatus(200)->assertJsonCount(0, 'data');

        $outOfScopeUnit = $this->apiGet('/api/tickets?'.http_build_query(['unit_id' => $otherUnit->id]), $token);
        $outOfScopeUnit->assertStatus(200)->assertJsonCount(0, 'data');

        // And both together still return nothing, with no 403 for the id.
        $combined = $this->apiGet('/api/tickets?'.http_build_query([
            'search' => 'خارج از دسترس',
            'unit_id' => $otherUnit->id,
        ]), $token);
        $combined->assertStatus(200)->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('tickets', ['id' => $theirs->id]);
    }

    /**
     * #2145: a list is a 422, never the 500 a string helper would raise
     * (#1777 pattern). The same applies to a non-integer unit_id.
     */
    public function test_index_rejects_malformed_search_and_unit_id(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'view_all_tickets'], 'admin');
        $token = $this->createApiToken($user, ['tickets:read']);

        $this->apiGet('/api/tickets?search%5B%5D=x', $token)->assertStatus(422);
        $this->apiGet('/api/tickets?'.http_build_query(['search' => str_repeat('x', 101)]), $token)->assertStatus(422);
        $this->apiGet('/api/tickets?'.http_build_query(['unit_id' => 'abc']), $token)->assertStatus(422);
    }

    /**
     * #2145: filters are ANDed. `search` narrows, it does not widen.
     */
    public function test_index_search_ands_with_status_and_priority(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'view_all_tickets'], 'admin');
        $created = $this->makeTicket($user, $unit, ['subject' => 'هشدار شبکه', 'status' => 'created', 'priority' => 'urgent']);
        $this->makeTicket($user, $unit, ['subject' => 'هشدار شبکه', 'status' => 'completed', 'priority' => 'urgent']);
        $this->makeTicket($user, $unit, ['subject' => 'هشدار شبکه', 'status' => 'created', 'priority' => 'low']);

        $token = $this->createApiToken($user, ['tickets:read']);

        $response = $this->apiGet('/api/tickets?'.http_build_query([
            'search' => 'هشدار شبکه',
            'status' => 'created',
            'priority' => 'urgent',
        ]), $token);

        $response->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertSame($created->id, $response->json('data.0.id'));
    }

    /**
     * #2145: `assigned_to_me` is a validated boolean. `0` must mean "off" —
     * the old filled() check treated the string "0" as present and silently
     * enabled "only mine".
     */
    public function test_index_assigned_to_me_zero_does_not_filter(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'view_all_tickets'], 'admin');
        $assigned = $this->makeTicket($user, $unit, ['subject' => 'به من ارجاع شده']);
        $assigned->update(['current_assignee_id' => $user->id]);
        $this->makeTicket($user, $unit, ['subject' => 'بدون ارجاع']);

        $token = $this->createApiToken($user, ['tickets:read']);

        $this->apiGet('/api/tickets?assigned_to_me=0', $token)
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');

        $this->apiGet('/api/tickets?assigned_to_me=1', $token)
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $assigned->id);

        $this->apiGet('/api/tickets?assigned_to_me=2', $token)->assertStatus(422);
    }

    public function test_user_can_show_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-002', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Show Me', 'content' => 'Body', 'priority' => 'urgent', 'status' => 'created']);

        $token = $this->createApiToken($user, ['tickets:read']);
        $response = $this->apiGet("/api/tickets/{$ticket->id}", $token);

        // #1189: detail responses keep `content` with its real value.
        $response->assertStatus(200)
            ->assertJson(['data' => ['subject' => 'Show Me', 'content' => 'Body']]);
    }

    /**
     * #2186: a non-numeric or overflow `{ticket}` segment is rejected by the
     * route constraint (404), never passed to implicit binding where PostgreSQL
     * fails the bigint comparison with 22P02/22003 and answers 500.
     */
    public function test_invalid_ticket_id_returns_404_on_read_and_write_routes(): void
    {
        ['user' => $user] = $this->createUserWithUnit(
            ['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'],
            'admin',
        );
        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);

        $this->apiGet('/api/tickets/abc', $token)->assertNotFound();
        $this->apiGet('/api/tickets/9999999999999999999', $token)->assertNotFound();
        // Numeric but missing: normal 404 from implicit binding.
        $this->apiGet('/api/tickets/999999', $token)->assertNotFound();

        $this->apiPost('/api/tickets/abc/accept', [], $token)->assertNotFound();
        $this->apiPost('/api/tickets/9999999999999999999/accept', [], $token)->assertNotFound();
    }

    public function test_show_caps_activities_at_the_newest_50_by_id(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(
            ['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'],
            'admin'
        );

        $ticket = Ticket::create([
            'ticket_code' => 'T-1965',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Long history',
            'content' => 'Body',
            'priority' => 'normal',
            'status' => 'created',
        ]);

        // #1965: 60 activities. created_at DESCENDS as id ASCENDS on purpose:
        // the fix must select the newest 50 by id (the web modal's
        // `latest('id')`), not by created_at. A `latest()` regression returns
        // the other 50 rows here.
        $rows = collect(range(1, 60))->map(fn (int $i): array => [
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'action' => 'created',
            'description' => "activity {$i}",
            'is_internal' => false,
            'created_at' => now()->subMinutes($i),
            'updated_at' => now()->subMinutes($i),
        ])->all();

        DB::table('task_activities')->insert($rows);

        // The Postgres sequence is not reset between tests, so read the ids
        // back instead of assuming they start at 1.
        $ids = DB::table('task_activities')
            ->where('ticket_id', $ticket->id)
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $token = $this->createApiToken($user, ['tickets:read']);
        $response = $this->apiGet("/api/tickets/{$ticket->id}", $token);

        $response->assertStatus(200)->assertJsonCount(50, 'data.activities');

        $expected = array_map('intval', array_reverse(array_slice($ids, -50)));
        $returned = array_map('intval', collect($response->json('data.activities'))->pluck('id')->all());

        $this->assertSame($expected, $returned);
    }

    /**
     * #1925: `activities` is `TaskActivity`, not `ActivityLog`. Pin the exact
     * serialized key set so a future column added to `task_activities` (an
     * operator IP/user-agent, for example) cannot leak through this endpoint
     * unnoticed. A "no ip_address key" assertion alone would pass today and
     * prove nothing.
     */
    public function test_show_activities_expose_only_task_activity_fields(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-ACT', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Activities', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created']);

        TaskActivity::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'action' => 'created',
            'description' => 'x',
        ]);

        $token = $this->createApiToken($user, ['tickets:read']);
        $response = $this->apiGet("/api/tickets/{$ticket->id}", $token);

        $response->assertStatus(200);
        $keys = array_keys($response->json('data.activities.0'));

        $this->assertEqualsCanonicalizing(
            ['id', 'ticket_id', 'user_id', 'action', 'description', 'to_unit_id', 'to_user_id', 'is_internal', 'created_at', 'updated_at', 'user'],
            $keys,
        );
    }

    public function test_user_can_create_ticket(): void
    {
        ['user' => $user] = $this->createUserWithReceivingUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        // #2139: the caller's own unit is rejected (same as the web picker);
        // a different receiving unit is the valid destination.
        $target = $this->createReceivingUnit();

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'New Ticket',
            'content' => 'Description',
            'priority' => 'normal',
            'unit_id' => $target->id,
        ], $token);

        // #1189: the created ticket is a detail response, so `content` is present.
        $response->assertStatus(201)
            ->assertJson(['success' => true])
            ->assertJsonPath('data.content', 'Description');

        $this->assertDatabaseHas('tickets', ['subject' => 'New Ticket']);
    }

    /**
     * #2242: the API create path is the silent one — it must mirror the web
     * form's side effects inside the transaction: a `created` task activity,
     * an `activity_logs` row and a `ticket_created` notification for the
     * destination unit, even when no file is attached.
     */
    public function test_create_ticket_notifies_the_destination_unit_and_records_created_activity(): void
    {
        ['user' => $user] = $this->createUserWithReceivingUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $target = $this->createReceivingUnit();
        $recipient = $this->createSecondUserInUnit($target);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'New Ticket',
            'content' => 'Description',
            'priority' => 'normal',
            'unit_id' => $target->id,
        ], $token);

        $response->assertStatus(201);

        $ticket = Ticket::where('subject', 'New Ticket')->firstOrFail();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $recipient->id,
            'type' => 'ticket_created',
            'title' => 'تیکت جدید دریافت شد',
            'url' => '/tickets/inbox',
        ]);

        $this->assertDatabaseHas('task_activities', [
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'action' => 'created',
            'to_unit_id' => $target->id,
        ]);

        $this->assertDatabaseHas('activity_logs', [
            'type' => 'created',
            'subject_type' => Ticket::class,
            'subject_id' => $ticket->id,
            'user_id' => $user->id,
        ]);
    }

    /**
     * #2242: the file branch must not duplicate the side effects it now shares
     * with the no-file branch — exactly one `created` activity, with the
     * attachment riding on that same `activity_id` (#2140).
     */
    public function test_create_ticket_with_files_sends_one_notification_and_one_created_activity(): void
    {
        Storage::fake('local');

        ['user' => $user] = $this->createUserWithReceivingUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $target = $this->createReceivingUnit();
        $recipient = $this->createSecondUserInUnit($target);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $this->forgetGuards();
        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->post('/api/tickets', [
            'subject' => 'New Ticket With File',
            'content' => 'Description',
            'priority' => 'normal',
            'unit_id' => $target->id,
            'files' => [UploadedFile::fake()->create('report.pdf', 10, 'application/pdf')],
        ]);

        $response->assertStatus(201);

        $ticket = Ticket::where('subject', 'New Ticket With File')->firstOrFail();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $recipient->id,
            'type' => 'ticket_created',
        ]);
        $this->assertSame(1, DB::table('notifications')->where('user_id', $recipient->id)->count());

        $createdActivities = DB::table('task_activities')
            ->where('ticket_id', $ticket->id)
            ->where('action', 'created')
            ->get();

        $this->assertCount(1, $createdActivities);
        $this->assertSame(1, $ticket->attachments()->count());
        $this->assertDatabaseHas('attachments', [
            'ticket_id' => $ticket->id,
            'activity_id' => $createdActivities->first()->id,
        ]);
    }

    /**
     * #2242: validation runs before the transaction, so a rejected create
     * leaves no notification, task activity or audit row behind.
     */
    public function test_failed_ticket_creation_creates_no_notification_or_activity(): void
    {
        ['user' => $user] = $this->createUserWithReceivingUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'Invalid',
            'content' => 'Description',
            'priority' => 'normal',
            'unit_id' => 999999,
        ], $token);

        $response->assertStatus(422);

        $this->assertSame(0, DB::table('notifications')->count());
        $this->assertSame(0, DB::table('task_activities')->count());
        $this->assertSame(0, DB::table('activity_logs')->count());
    }

    /**
     * #2242 decision 1: the web path notifies every member of the destination
     * unit, including a creator who belongs to it through `user_units` while
     * their `person.u_id` points elsewhere. The API mirrors that — no exclude.
     */
    public function test_multi_unit_creator_also_receives_the_notification_like_the_web_path(): void
    {
        ['user' => $user] = $this->createUserWithReceivingUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $target = $this->createReceivingUnit();
        $user->units()->attach($target->id, ['role' => 'staff', 'is_primary' => false]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'New Ticket From Multi Unit User',
            'content' => 'Description',
            'priority' => 'normal',
            'unit_id' => $target->id,
        ], $token);

        $response->assertStatus(201);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'type' => 'ticket_created',
        ]);
    }

    public function test_user_can_create_ticket_with_medium_priority(): void
    {
        ['user' => $user] = $this->createUserWithReceivingUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $target = $this->createReceivingUnit();

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'Urgent Priority',
            'content' => 'Description',
            'priority' => 'urgent',
            'unit_id' => $target->id,
        ], $token);

        $response->assertStatus(201)
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('tickets', ['subject' => 'Urgent Priority', 'priority' => 'urgent']);
    }

    /**
     * #1523: `POST /api/tickets` only ran `exists:units,id`, so a ticket could
     * be created in a unit that cannot receive tickets. The destination must
     * now pass `App\Rules\TicketTargetUnit` like the three web paths do.
     */
    public function test_cannot_create_ticket_for_a_unit_that_cannot_receive_tickets(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $unit->update(['is_active' => true, 'can_receive_tickets' => false]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'Blocked',
            'content' => 'Description',
            'priority' => 'normal',
            'unit_id' => $unit->id,
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('unit_id')
            ->assertJsonPath('errors.unit_id.0', 'این واحد امکان دریافت تیکت ندارد.');

        $this->assertDatabaseMissing('tickets', ['subject' => 'Blocked']);
    }

    /**
     * #1523: the narrow half — an inactive unit is reachable through the
     * caller's own root/`user_units` seed, so the scope never filters it out.
     */
    public function test_cannot_create_ticket_for_an_inactive_root_unit(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $unit->update(['is_active' => false, 'can_receive_tickets' => true]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'Blocked',
            'content' => 'Description',
            'priority' => 'normal',
            'unit_id' => $unit->id,
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('unit_id')
            ->assertJsonPath('errors.unit_id.0', 'این واحد غیرفعال است.');

        $this->assertDatabaseMissing('tickets', ['subject' => 'Blocked']);
    }

    /**
     * #1523: pins the rule-before-scope order. An inactive child of an active
     * parent is filtered OUT of the scope, so scope-first would answer 403.
     * The eligibility rule runs in `validate()` and answers 422 instead.
     */
    public function test_cannot_create_ticket_for_an_inactive_child_of_an_active_unit(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithReceivingUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $child = Unit::create(['name' => 'Inactive Child', 'parent_id' => $unit->id]);
        $child->update(['is_active' => false, 'can_receive_tickets' => true]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'Blocked',
            'content' => 'Description',
            'priority' => 'normal',
            'unit_id' => $child->id,
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('unit_id')
            ->assertJsonPath('errors.unit_id.0', 'این واحد غیرفعال است.');

        $this->assertDatabaseMissing('tickets', ['subject' => 'Blocked']);
    }

    /**
     * #2139 (owner decision): `store()` no longer calls
     * `assertAccessibleUnit()` for `unit_id`. Eligibility is the only gate, so
     * an eligible destination outside the caller's scope is accepted — this is
     * the same cross-unit referral the web picker has always allowed (#818),
     * and it is what makes `GET /api/tickets/target-units` a usable picker for
     * a `user`-role token that cannot call `GET /api/units`.
     */
    public function test_can_create_ticket_for_an_eligible_unit_outside_the_scope(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $otherUnit = Unit::create(['name' => 'Elsewhere']);
        $otherUnit->update(['is_active' => true, 'can_receive_tickets' => true]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'Out of Scope',
            'content' => 'Description',
            'priority' => 'normal',
            'unit_id' => $otherUnit->id,
        ], $token);

        $response->assertStatus(201)
            ->assertJsonPath('data.unit.id', $otherUnit->id);

        $this->assertDatabaseHas('tickets', ['subject' => 'Out of Scope', 'unit_id' => $otherUnit->id]);
    }

    /**
     * #2139: the caller's own unit is rejected, matching the web picker
     * (`tickets.create`). A caller with no HR unit (`person.u_id = null`) is
     * unaffected — this test's user always has one.
     */
    public function test_cannot_create_ticket_for_the_callers_own_unit(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithReceivingUnit(['create_ticket']);

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'Own Unit',
            'content' => 'Description',
            'priority' => 'normal',
            'unit_id' => $unit->id,
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('unit_id')
            ->assertJsonPath('errors.unit_id.0', 'شما نمی‌توانید به واحد خودتان تیکت ارسال کنید.');

        $this->assertDatabaseMissing('tickets', ['subject' => 'Own Unit']);
    }

    /**
     * #1523: `exists:units,id` was dropped because the rule already reports a
     * missing unit. Keeping both would return two errors — one English and
     * one Persian — for the same input.
     */
    public function test_create_ticket_with_a_missing_unit_reports_only_the_persian_message(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'Missing Unit',
            'content' => 'Description',
            'priority' => 'normal',
            'unit_id' => 999999,
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('unit_id')
            ->assertJsonPath('errors.unit_id.0', 'واحد انتخابی معتبر نیست.');

        $this->assertCount(1, $response->json('errors.unit_id'));
        $this->assertDatabaseMissing('tickets', ['subject' => 'Missing Unit']);
    }

    /**
     * #1523: without `integer`, `unit_id[]` slipped past `exists` and hit the
     * typed `assertAccessibleUnit(int)` — a TypeError/500. It is a 422.
     */
    public function test_create_ticket_with_an_array_unit_id_is_a_validation_error(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithReceivingUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'Array Unit',
            'content' => 'Description',
            'priority' => 'normal',
            'unit_id' => [$unit->id],
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('unit_id');

        $this->assertDatabaseMissing('tickets', ['subject' => 'Array Unit']);
    }

    /**
     * #2173: the raw `unit_id` reached `TicketTargetUnit::validate()` and
     * `whereKey()`. PostgreSQL raised `22P02` for a non-numeric string and
     * `Illegal operator and value combination` for an array, so the API
     * answered 500 instead of 422. `integer` + `bail` in `store()` make each
     * case a single-message 422 and no ticket is created.
     *
     * @return array<string, array{mixed}>
     */
    public static function malformedUnitIdProvider(): array
    {
        return [
            'non-numeric string' => ['abc'],
            // `is_numeric()` accepts both; PostgreSQL's bigint cast does not.
            'decimal string' => ['12.5'],
            'scientific notation' => ['1e3'],
            // PG16 accepts `0x1A` in a bigint cast; the strict guard rejects
            // it deliberately (behaviour change pinned here).
            'hex literal' => ['0x1A'],
        ];
    }

    #[DataProvider('malformedUnitIdProvider')]
    public function test_create_ticket_with_a_malformed_unit_id_is_a_422_with_one_message(mixed $unitId): void
    {
        ['user' => $user] = $this->createUserWithReceivingUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'Malformed Unit',
            'content' => 'Description',
            'priority' => 'normal',
            'unit_id' => $unitId,
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('unit_id');

        // `bail` stops at `integer`, so the custom rule adds no second message.
        $this->assertCount(1, $response->json('errors.unit_id'));
        $this->assertDatabaseMissing('tickets', ['subject' => 'Malformed Unit']);
    }

    /**
     * #1523: `update()` never listed `unit_id` in its rules, and `validate()`
     * returns only ruled keys — so retargeting is impossible. Pin it.
     */
    public function test_update_cannot_retarget_the_ticket_unit(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithReceivingUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-RETARGET', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Original', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created']);
        $otherUnit = Unit::create(['name' => 'Other Unit']);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'Updated',
            'unit_id' => $otherUnit->id,
        ], $token);

        $response->assertStatus(200);
        $this->assertDatabaseHas('tickets', [
            'id' => $ticket->id,
            'subject' => 'Updated',
            'unit_id' => $unit->id,
        ]);
    }

    public function test_user_can_update_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-003', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Old', 'content' => 'Body', 'priority' => 'low', 'status' => 'created']);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'Updated',
        ], $token);

        // #1189: update is a detail response, so `content` is present.
        $response->assertStatus(200)
            ->assertJson(['data' => ['subject' => 'Updated', 'content' => 'Body']]);
    }

    /**
     * #1633: a completed ticket is immutable — its subject/content/priority/
     * deadline cannot be rewritten after the work is done and audited.
     */
    public function test_update_completed_ticket_returns_422(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $completedAt = now()->subDay()->startOfSecond();
        $ticket = $this->createAssignedTicket($user, $unit, 'completed', ['completed_at' => $completedAt]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'Rewritten',
            'content' => 'Rewritten body',
            'priority' => 'urgent',
            'deadline' => now()->addWeek()->toDateString(),
        ], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be edited.']);

        $fresh = $ticket->fresh();
        $this->assertSame('Race', $fresh->subject);
        $this->assertSame('Body', $fresh->content);
        $this->assertSame('normal', $fresh->priority);
        $this->assertNull($fresh->deadline);
        $this->assertSame('completed', $fresh->status);
        $this->assertSame($completedAt->toDateTimeString(), $fresh->completed_at->toDateTimeString());
    }

    public function test_update_rejected_ticket_returns_422(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->createAssignedTicket($user, $unit, 'rejected');

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'Rewritten',
            'content' => 'Rewritten body',
            'priority' => 'urgent',
            'deadline' => now()->addWeek()->toDateString(),
        ], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be edited.']);

        $fresh = $ticket->fresh();
        $this->assertSame('Race', $fresh->subject);
        $this->assertSame('normal', $fresh->priority);
        $this->assertSame('rejected', $fresh->status);
        $this->assertNull($fresh->completed_at);
    }

    public function test_update_archived_ticket_returns_422(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $at = now()->subDay()->startOfSecond();
        $ticket = $this->createAssignedTicket($user, $unit, 'completed', [
            'completed_at' => $at,
            'archived_at' => $at,
        ]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'Rewritten',
        ], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be edited.']);

        $fresh = $ticket->fresh();
        $this->assertSame('Race', $fresh->subject);
        $this->assertSame('completed', $fresh->status);
        $this->assertSame($at->toDateTimeString(), $fresh->completed_at->toDateTimeString());
        $this->assertSame($at->toDateTimeString(), $fresh->archived_at->toDateTimeString());
    }

    public function test_update_open_tickets_remains_editable(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $acceptedAt = now()->subDay()->startOfSecond();

        foreach (['created', 'forwarded', 'accepted'] as $status) {
            $ticket = $this->createAssignedTicket($user, $unit, $status, [
                'accepted_at' => $status === 'accepted' ? $acceptedAt : null,
            ]);

            $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
            $response = $this->apiPut("/api/tickets/{$ticket->id}", [
                'subject' => "Updated {$status}",
            ], $token);

            $response->assertStatus(200)
                ->assertJson(['data' => ['subject' => "Updated {$status}", 'status' => $status]]);

            $this->assertDatabaseHas('tickets', [
                'id' => $ticket->id,
                'subject' => "Updated {$status}",
                'status' => $status,
            ]);
        }
    }

    public function test_update_loses_race_when_ticket_closed_under_lock(): void
    {
        // A concurrent complete() lands between the controller's read and the
        // write. A pre-transaction status check would miss it; the guard must
        // run on the locked row.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $this->fakeLockedTicketRow($this->lockedTicketRow($ticket, [
            'status' => 'completed',
            'current_assignee_id' => $user->id,
        ]));

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'Hijacked',
        ], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be edited.']);

        $fresh = $ticket->fresh();
        $this->assertSame('Race', $fresh->subject);
        $this->assertSame('created', $fresh->status);
    }

    public function test_update_loses_race_when_row_vanished_under_lock(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $this->fakeLockedTicketRow(null);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'Hijacked',
        ], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Ticket no longer exists.']);

        $fresh = $ticket->fresh();
        $this->assertSame('Race', $fresh->subject);
        $this->assertSame('created', $fresh->status);
    }

    // =====================================================================
    // #2453 — API update records an Activity and notifies creator/assignee
    // =====================================================================

    /**
     * #2453: a real edit records exactly one `updated` Activity and notifies
     * the creator and current assignee. The description names the changed
     * fields and carries priority/deadline before/after, never raw
     * subject/content.
     */
    public function test_update_records_updated_activity_and_notifies_creator_and_assignee(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');
        $creator = $this->createSecondUserInUnit($unit);
        $assignee = $this->createSecondUserInUnit($unit);

        $ticket = Ticket::create([
            'ticket_code' => 'T-UPD-AUDIT',
            'user_id' => $creator->id,
            'unit_id' => $unit->id,
            'subject' => 'Old subject',
            'content' => 'Secret body',
            'priority' => 'low',
            'deadline' => '2026-01-01',
            'status' => 'created',
            'current_assignee_id' => $assignee->id,
        ]);

        $token = $this->createApiToken($actor, ['tickets:read', 'tickets:write']);
        $response = $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'New subject',
            'priority' => 'urgent',
            'deadline' => '2026-12-31',
        ], $token);

        $response->assertStatus(200)
            ->assertJsonPath('data.subject', 'New subject')
            ->assertJsonPath('data.priority', 'urgent');

        $fresh = $ticket->fresh();
        $this->assertSame('New subject', $fresh->subject);
        $this->assertSame('Secret body', $fresh->content);
        $this->assertSame('urgent', $fresh->priority);
        $this->assertSame('2026-12-31', $fresh->deadline->toDateString());

        $activity = TaskActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('action', 'updated')
            ->firstOrFail();

        $this->assertSame(1, TaskActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('action', 'updated')
            ->count());
        $this->assertSame($actor->id, (int) $activity->user_id);

        $description = (string) $activity->description;
        $this->assertStringContainsString('موضوع', $description);
        $this->assertStringContainsString('اولویت', $description);
        $this->assertStringContainsString('مهلت', $description);
        $this->assertStringContainsString(Ticket::PRIORITY_LABELS['low'], $description);
        $this->assertStringContainsString(Ticket::PRIORITY_LABELS['urgent'], $description);
        $this->assertStringContainsString('2026-01-01', $description);
        $this->assertStringContainsString('2026-12-31', $description);
        $this->assertStringNotContainsString('Old subject', $description);
        $this->assertStringNotContainsString('New subject', $description);
        $this->assertStringNotContainsString('Secret body', $description);

        // #2453 decision 5: TaskActivity only, no ActivityLog row.
        $this->assertSame(0, DB::table('activity_logs')->count());

        $notifications = DB::table('notifications')->where('type', 'ticket_updated')->get();
        $this->assertCount(2, $notifications);
        $this->assertEqualsCanonicalizing(
            [$creator->id, $assignee->id],
            $notifications->pluck('user_id')->map(fn ($id): int => (int) $id)->all(),
        );
        $this->assertSame(0, DB::table('notifications')->where('user_id', $actor->id)->count());

        foreach ($notifications as $notification) {
            $this->assertSame("ticket_updated:{$ticket->id}:{$activity->id}", $notification->dedupe_key);
            $this->assertStringContainsString('T-UPD-AUDIT', (string) $notification->body);
            $this->assertStringContainsString('موضوع', (string) $notification->body);
            $this->assertStringContainsString('اولویت', (string) $notification->body);
            $this->assertStringContainsString('مهلت', (string) $notification->body);
            $this->assertStringNotContainsString('Old subject', (string) $notification->body);
            $this->assertStringNotContainsString('New subject', (string) $notification->body);
            $this->assertStringNotContainsString('Secret body', (string) $notification->body);
        }
    }

    public function test_update_content_only_records_activity_without_copying_the_body(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');
        $ticket = Ticket::create([
            'ticket_code' => 'T-UPD-CONTENT',
            'user_id' => $actor->id,
            'unit_id' => $unit->id,
            'subject' => 'Subject stays',
            'content' => 'Old secret body',
            'priority' => 'normal',
            'status' => 'created',
        ]);

        $token = $this->createApiToken($actor, ['tickets:read', 'tickets:write']);
        $this->apiPut("/api/tickets/{$ticket->id}", [
            'content' => 'New secret body',
        ], $token)->assertStatus(200);

        $activity = TaskActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('action', 'updated')
            ->firstOrFail();

        $description = (string) $activity->description;
        $this->assertStringContainsString('محتوا', $description);
        $this->assertStringNotContainsString('Old secret body', $description);
        $this->assertStringNotContainsString('New secret body', $description);
        $this->assertStringNotContainsString('Subject stays', $description);
    }

    public function test_update_with_unchanged_values_is_a_true_noop_without_bumping_updated_at(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');
        $ticket = Ticket::create([
            'ticket_code' => 'T-UPD-NOOP',
            'user_id' => $actor->id,
            'unit_id' => $unit->id,
            'subject' => 'Same',
            'content' => 'Same body',
            'priority' => 'normal',
            'deadline' => '2026-06-01',
            'status' => 'created',
            'current_assignee_id' => $actor->id,
        ]);

        $at = now()->subHour()->startOfSecond();
        DB::table('tickets')->where('id', $ticket->id)->update(['updated_at' => $at]);

        $token = $this->createApiToken($actor, ['tickets:read', 'tickets:write']);

        // Same values; `2026-06-01` must equal the stored datetime after
        // normalizing both sides.
        $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'Same',
            'content' => 'Same body',
            'priority' => 'normal',
            'deadline' => '2026-06-01',
        ], $token)->assertStatus(200);

        $this->assertSame(0, TaskActivity::query()->where('ticket_id', $ticket->id)->where('action', 'updated')->count());
        $this->assertSame(0, DB::table('notifications')->where('type', 'ticket_updated')->count());
        $this->assertSame($at->toDateTimeString(), $ticket->fresh()->updated_at->toDateTimeString());

        // An empty validated payload is also a no-op.
        $this->apiPut("/api/tickets/{$ticket->id}", [], $token)->assertStatus(200);

        $this->assertSame(0, TaskActivity::query()->where('ticket_id', $ticket->id)->where('action', 'updated')->count());
        $this->assertSame(0, DB::table('notifications')->where('type', 'ticket_updated')->count());
        $this->assertSame($at->toDateTimeString(), $ticket->fresh()->updated_at->toDateTimeString());
    }

    public function test_update_deadline_null_clears_existing_deadline_and_records_updated_activity(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');
        $ticket = Ticket::create([
            'ticket_code' => 'T-UPD-CLEAR-DEADLINE',
            'user_id' => $actor->id,
            'unit_id' => $unit->id,
            'subject' => 'Deadline',
            'content' => 'Body',
            'priority' => 'normal',
            'deadline' => '2026-06-01',
            'status' => 'created',
        ]);

        $token = $this->createApiToken($actor, ['tickets:read', 'tickets:write']);
        $this->apiPut("/api/tickets/{$ticket->id}", [
            'deadline' => null,
        ], $token)->assertStatus(200);

        $this->assertNull($ticket->fresh()->deadline);

        $activity = TaskActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('action', 'updated')
            ->firstOrFail();

        $description = (string) $activity->description;
        $this->assertStringContainsString('مهلت', $description);
        $this->assertStringContainsString('2026-06-01', $description);
        $this->assertStringContainsString('بدون مهلت', $description);
    }

    public function test_update_deadline_null_on_ticket_without_deadline_is_noop(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');
        $ticket = $this->createAssignedTicket($actor, $unit, 'created');

        $token = $this->createApiToken($actor, ['tickets:read', 'tickets:write']);
        $this->apiPut("/api/tickets/{$ticket->id}", [
            'deadline' => null,
        ], $token)->assertStatus(200);

        $this->assertSame(0, TaskActivity::query()->where('ticket_id', $ticket->id)->where('action', 'updated')->count());
        $this->assertSame(0, DB::table('notifications')->where('type', 'ticket_updated')->count());
    }

    public function test_update_without_deadline_key_leaves_deadline_untouched(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');
        $ticket = Ticket::create([
            'ticket_code' => 'T-UPD-KEEP-DEADLINE',
            'user_id' => $actor->id,
            'unit_id' => $unit->id,
            'subject' => 'Before',
            'content' => 'Body',
            'priority' => 'normal',
            'deadline' => '2026-06-01',
            'status' => 'created',
        ]);

        $token = $this->createApiToken($actor, ['tickets:read', 'tickets:write']);
        $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'After',
        ], $token)->assertStatus(200);

        $this->assertSame('2026-06-01', $ticket->fresh()->deadline->toDateString());
    }

    public function test_update_notifies_creator_who_is_also_assignee_only_once(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');
        $recipient = $this->createSecondUserInUnit($unit);
        $ticket = Ticket::create([
            'ticket_code' => 'T-UPD-DEDUPE',
            'user_id' => $recipient->id,
            'unit_id' => $unit->id,
            'subject' => 'Before',
            'content' => 'Body',
            'priority' => 'normal',
            'status' => 'created',
            'current_assignee_id' => $recipient->id,
        ]);

        $token = $this->createApiToken($actor, ['tickets:read', 'tickets:write']);
        $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'After',
        ], $token)->assertStatus(200);

        $this->assertSame(1, DB::table('notifications')
            ->where('user_id', $recipient->id)
            ->where('type', 'ticket_updated')
            ->count());
    }

    public function test_update_skips_null_recipients_and_the_actor(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');
        $recipient = $this->createSecondUserInUnit($unit);

        $assignedToOther = Ticket::create([
            'ticket_code' => 'T-UPD-NULL-CREATOR',
            'user_id' => null,
            'unit_id' => $unit->id,
            'subject' => 'Before',
            'content' => 'Body',
            'priority' => 'normal',
            'status' => 'created',
            'current_assignee_id' => $recipient->id,
        ]);

        $token = $this->createApiToken($actor, ['tickets:read', 'tickets:write']);
        $this->apiPut("/api/tickets/{$assignedToOther->id}", [
            'subject' => 'After',
        ], $token)->assertStatus(200);

        $this->assertSame(1, DB::table('notifications')
            ->where('user_id', $recipient->id)
            ->where('type', 'ticket_updated')
            ->count());

        $actorOnly = Ticket::create([
            'ticket_code' => 'T-UPD-ACTOR-ONLY',
            'user_id' => null,
            'unit_id' => $unit->id,
            'subject' => 'Before',
            'content' => 'Body',
            'priority' => 'normal',
            'status' => 'created',
            'current_assignee_id' => $actor->id,
        ]);

        $this->apiPut("/api/tickets/{$actorOnly->id}", [
            'subject' => 'After',
        ], $token)->assertStatus(200);

        $this->assertSame(1, TaskActivity::query()
            ->where('ticket_id', $actorOnly->id)
            ->where('action', 'updated')
            ->count());
        $this->assertSame(1, DB::table('notifications')->where('type', 'ticket_updated')->count());
    }

    public function test_update_survives_notification_dispatch_failure(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');
        $creator = $this->createSecondUserInUnit($unit);
        $ticket = Ticket::create([
            'ticket_code' => 'T-UPD-DISPATCH-FAIL',
            'user_id' => $creator->id,
            'unit_id' => $unit->id,
            'subject' => 'Before',
            'content' => 'Body',
            'priority' => 'normal',
            'status' => 'created',
        ]);

        $this->mock(Dispatcher::class, function ($mock): void {
            $mock->shouldReceive('dispatch')->andThrow(new \RuntimeException('queue unavailable'));
        });
        Log::spy();

        $token = $this->createApiToken($actor, ['tickets:read', 'tickets:write']);
        $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'After',
        ], $token)
            ->assertStatus(200)
            ->assertJsonPath('data.subject', 'After');

        $fresh = $ticket->fresh();
        $this->assertSame('After', $fresh->subject);
        $this->assertSame(1, TaskActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('action', 'updated')
            ->count());
        $this->assertSame(0, DB::table('notifications')->where('type', 'ticket_updated')->count());
        Log::shouldHaveReceived('error')
            ->with(
                'Ticket update notification dispatch failed',
                \Mockery::on(fn ($context): bool => ($context['ticket_id'] ?? null) === $ticket->id
                    && ($context['recipient_id'] ?? null) === $creator->id),
            )
            ->once();
    }

    public function test_update_noop_is_decided_from_the_locked_row_not_the_bound_model(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');
        $ticket = $this->createAssignedTicket($actor, $unit, 'created');
        $this->assertSame('Race', $ticket->subject);

        $this->fakeLockedTicketRow($this->lockedTicketRow($ticket, ['subject' => 'Same as request']));

        $token = $this->createApiToken($actor, ['tickets:read', 'tickets:write']);
        $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'Same as request',
        ], $token)->assertStatus(200);

        // The bound model still reads "Race", so a bound-model diff would have
        // recorded an Activity; the locked row says no-op, so nothing is written.
        $this->assertSame('Race', $ticket->fresh()->subject);
        $this->assertSame(0, TaskActivity::query()->where('ticket_id', $ticket->id)->where('action', 'updated')->count());
        $this->assertSame(0, DB::table('notifications')->where('type', 'ticket_updated')->count());
    }

    public function test_update_notification_recipients_come_from_the_locked_row(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');
        $creator = $this->createSecondUserInUnit($unit);
        $lockedCreator = $this->createSecondUserInUnit($unit);
        $ticket = Ticket::create([
            'ticket_code' => 'T-UPD-LOCKED-RECIPIENT',
            'user_id' => $creator->id,
            'unit_id' => $unit->id,
            'subject' => 'Before',
            'content' => 'Body',
            'priority' => 'normal',
            'status' => 'created',
        ]);

        $this->fakeLockedTicketRow($this->lockedTicketRow($ticket, ['user_id' => $lockedCreator->id]));

        $token = $this->createApiToken($actor, ['tickets:read', 'tickets:write']);
        $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'After',
        ], $token)->assertStatus(200);

        $this->assertSame(1, DB::table('notifications')
            ->where('user_id', $lockedCreator->id)
            ->where('type', 'ticket_updated')
            ->count());
        $this->assertSame(0, DB::table('notifications')
            ->where('user_id', $creator->id)
            ->count());
    }

    public function test_update_closed_ticket_records_no_activity_or_notification(): void
    {
        ['user' => $actor, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');
        $creator = $this->createSecondUserInUnit($unit);
        $ticket = $this->createAssignedTicket($creator, $unit, 'completed', [
            'completed_at' => now()->subDay(),
        ]);

        $token = $this->createApiToken($actor, ['tickets:read', 'tickets:write']);
        $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'Hijacked',
        ], $token)
            ->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be edited.']);

        $this->assertSame(0, TaskActivity::query()->where('ticket_id', $ticket->id)->where('action', 'updated')->count());
        $this->assertSame(0, DB::table('notifications')->where('type', 'ticket_updated')->count());
    }

    public function test_update_out_of_scope_ticket_records_no_activity_or_notification(): void
    {
        ['user' => $actor] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');
        $foreignUnit = Unit::factory()->create();
        $ticket = $this->createTicketInForeignUnit($foreignUnit, 'created');

        $token = $this->createApiToken($actor, ['tickets:read', 'tickets:write']);
        $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'Hijacked',
        ], $token)
            ->assertStatus(403)
            ->assertJson(['message' => 'Unit not accessible.']);

        $this->assertSame(0, TaskActivity::query()->where('ticket_id', $ticket->id)->where('action', 'updated')->count());
        $this->assertSame(0, DB::table('notifications')->where('type', 'ticket_updated')->count());
    }

    public function test_user_can_delete_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-004', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Delete Me', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created']);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiDelete("/api/tickets/{$ticket->id}", $token);

        $response->assertStatus(200);
        $this->assertDatabaseMissing('tickets', ['id' => $ticket->id]);

        // #1683: an allowed delete leaves an audit row behind. activity_logs
        // has no FK to subject_id, so the row outlives the ticket (and its
        // cascaded comments/attachments/task_activities).
        $log = DB::table('activity_logs')
            ->where('type', 'deleted')
            ->where('subject_type', Ticket::class)
            ->where('subject_id', $ticket->id)
            ->first();

        $this->assertNotNull($log);
        $this->assertSame($user->id, (int) $log->user_id);

        $old = json_decode((string) $log->old_values, true);
        $this->assertSame('created', $old['status']);
        $this->assertSame($unit->id, $old['unit_id']);
    }

    // =====================================================================
    // #1683 — a closed/archived ticket is not deletable (terminal-state guard)
    // =====================================================================

    public function test_delete_completed_ticket_returns_422(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create([
            'ticket_code' => 'T-DEL-COMPLETED',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Done',
            'content' => 'Body',
            'priority' => 'normal',
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'History that must survive.',
        ]);

        $attachment = Attachment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'file_path' => 'attachments/report.pdf',
            'file_name' => 'report.pdf',
            'file_size' => 9,
        ]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiDelete("/api/tickets/{$ticket->id}", $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be deleted.']);

        $this->assertDatabaseHas('tickets', ['id' => $ticket->id]);
        $this->assertDatabaseHas('ticket_comments', ['id' => $comment->id]);
        $this->assertDatabaseHas('attachments', ['id' => $attachment->id]);
        $this->assertDatabaseMissing('activity_logs', ['type' => 'deleted', 'subject_id' => $ticket->id]);
    }

    public function test_delete_rejected_ticket_returns_422(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->createAssignedTicket($user, $unit, 'rejected');

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiDelete("/api/tickets/{$ticket->id}", $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be deleted.']);

        $this->assertDatabaseHas('tickets', ['id' => $ticket->id]);
    }

    public function test_delete_archived_ticket_returns_422(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        // #929: archiving is one-way. The status may still read `created`
        // while `archived_at` is stamped — the archived branch alone must block.
        $ticket = $this->createAssignedTicket($user, $unit, 'created', ['archived_at' => now()]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiDelete("/api/tickets/{$ticket->id}", $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be deleted.']);

        $this->assertDatabaseHas('tickets', ['id' => $ticket->id]);
    }

    public function test_delete_loses_race_when_ticket_closed_under_lock(): void
    {
        // A concurrent complete() lands between the controller's read and the
        // delete. A pre-transaction status check would miss it; the guard must
        // run on the locked row.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $this->fakeLockedTicketRow($this->lockedTicketRow($ticket, [
            'status' => 'completed',
        ]));

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiDelete("/api/tickets/{$ticket->id}", $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be deleted.']);

        $this->assertDatabaseHas('tickets', ['id' => $ticket->id]);
    }

    public function test_delete_loses_race_when_row_vanished_under_lock(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $this->fakeLockedTicketRow(null);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiDelete("/api/tickets/{$ticket->id}", $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Ticket no longer exists.']);

        $this->assertDatabaseHas('tickets', ['id' => $ticket->id]);
    }

    public function test_delete_without_manage_unit_tickets_is_forbidden(): void
    {
        // #1683 regression pin: the route gate stays `permission:manage_unit_tickets`.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket']);
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiDelete("/api/tickets/{$ticket->id}", $token);

        $response->assertStatus(403);

        $this->assertDatabaseHas('tickets', ['id' => $ticket->id]);
    }

    public function test_delete_ticket_outside_unit_scope_is_forbidden(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $otherUnit = Unit::create(['name' => 'Other']);
        $ticket = Ticket::create(['ticket_code' => 'T-DEL-SCOPE', 'user_id' => $user->id, 'unit_id' => $otherUnit->id, 'subject' => 'Hidden', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created']);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiDelete("/api/tickets/{$ticket->id}", $token);

        $response->assertStatus(403)
            ->assertJson(['message' => 'Unit not accessible.']);

        $this->assertDatabaseHas('tickets', ['id' => $ticket->id]);
    }

    public function test_user_can_assign_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-005', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Assign', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created']);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/assign", [
            'assignee_id' => $user->id,
        ], $token);

        $response->assertStatus(200)
            ->assertJson(['data' => ['status' => 'forwarded', 'current_assignee_id' => $user->id]]);
    }

    public function test_user_can_accept_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-006', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Accept', 'content' => 'Body', 'priority' => 'normal', 'status' => 'forwarded', 'current_assignee_id' => $user->id]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token);

        $response->assertStatus(200)
            ->assertJson(['data' => ['status' => 'accepted']]);
    }

    public function test_non_assignee_cannot_accept_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $user2 = $this->createSecondUserInUnit($unit);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $ticket = Ticket::create(['ticket_code' => 'T-0529', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Not Yours', 'content' => 'Body', 'priority' => 'normal', 'status' => 'forwarded', 'current_assignee_id' => $user->id]);

        $token2 = $this->createApiToken($user2, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token2);

        $response->assertStatus(403)
            ->assertJson(['message' => 'Only the assigned user can accept this ticket.']);

        $this->assertEquals('forwarded', $ticket->fresh()->status);
    }

    public function test_user_can_complete_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-007', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Complete', 'content' => 'Body', 'priority' => 'normal', 'status' => 'accepted', 'current_assignee_id' => $user->id]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/complete", [], $token);

        $response->assertStatus(200)
            ->assertJson(['data' => ['status' => 'completed']]);
        $this->assertNotNull($ticket->fresh()->completed_at);
    }

    public function test_assigned_expert_with_exact_expert_permissions_can_assign_accept_and_complete(): void
    {
        ['user' => $manager, 'unit' => $unit] = $this->createUserWithUnit(
            ['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'],
            'admin',
        );
        $unit->update(['is_active' => true, 'can_receive_tickets' => true]);
        $expert = $this->createExpertInUnit($unit);

        $this->assertTrue($expert->hasPermissionTo('create_ticket'));
        $this->assertTrue($expert->hasPermissionTo('view_assigned_tickets'));
        $this->assertFalse($expert->hasPermissionTo('manage_unit_tickets'));
        $this->assertFalse($expert->hasPermissionTo('view_all_tickets'));

        $ticket = Ticket::create([
            'ticket_code' => 'T-2467-EXPERT', 'user_id' => $manager->id, 'unit_id' => $unit->id,
            'subject' => 'Expert cycle', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created',
        ]);

        $managerToken = $this->createApiToken($manager, ['tickets:read', 'tickets:write']);
        $expertToken = $this->createApiToken($expert, $expert->getApiTokenAbilities());

        $this->apiPost("/api/tickets/{$ticket->id}/assign", ['assignee_id' => $expert->id], $managerToken)
            ->assertOk()
            ->assertJsonPath('data.current_assignee_id', $expert->id);

        $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $expertToken)
            ->assertOk()
            ->assertJsonPath('data.status', 'accepted');

        $this->apiPost("/api/tickets/{$ticket->id}/complete", [], $expertToken)
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $fresh = $ticket->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertNotNull($fresh->completed_at);
    }

    public function test_non_assignee_expert_cannot_complete_ticket(): void
    {
        ['user' => $manager, 'unit' => $unit] = $this->createUserWithUnit(
            ['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'],
            'admin',
        );
        $assignee = $this->createExpertInUnit($unit);
        $nonAssignee = $this->createExpertInUnit($unit);

        $ticket = Ticket::create([
            'ticket_code' => 'T-2467-NONASSIGNEE', 'user_id' => $manager->id, 'unit_id' => $unit->id,
            'subject' => 'Not yours', 'content' => 'Body', 'priority' => 'normal',
            'status' => 'accepted', 'current_assignee_id' => $assignee->id,
        ]);

        $token = $this->createApiToken($nonAssignee, $nonAssignee->getApiTokenAbilities());
        $this->apiPost("/api/tickets/{$ticket->id}/complete", [], $token)
            ->assertForbidden()
            ->assertJson(['message' => 'Only the assigned user can complete this ticket.']);

        $this->assertSame('accepted', $ticket->fresh()->status);
    }

    public function test_expert_cannot_forward_or_reject_ticket(): void
    {
        ['user' => $manager, 'unit' => $unit] = $this->createUserWithUnit(
            ['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'],
            'admin',
        );
        $expert = $this->createExpertInUnit($unit);
        $target = $this->createReceivingUnit();

        $ticket = Ticket::create([
            'ticket_code' => 'T-2467-MANAGE-ONLY', 'user_id' => $manager->id, 'unit_id' => $unit->id,
            'subject' => 'Manage only', 'content' => 'Body', 'priority' => 'normal',
            'status' => 'accepted', 'current_assignee_id' => $expert->id,
        ]);

        $token = $this->createApiToken($expert, $expert->getApiTokenAbilities());

        $this->apiPost("/api/tickets/{$ticket->id}/forward", ['unit_id' => $target->id], $token)
            ->assertForbidden();
        $this->apiPost("/api/tickets/{$ticket->id}/reject", ['reason' => 'no'], $token)
            ->assertForbidden();

        $fresh = $ticket->fresh();
        $this->assertSame('accepted', $fresh->status);
        $this->assertSame($unit->id, $fresh->unit_id);
        $this->assertSame($expert->id, $fresh->current_assignee_id);
    }

    public function test_non_assignee_cannot_complete_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $user2 = $this->createSecondUserInUnit($unit);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $ticket = Ticket::create(['ticket_code' => 'T-0530', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Not Yours', 'content' => 'Body', 'priority' => 'normal', 'status' => 'accepted', 'current_assignee_id' => $user->id]);

        $token2 = $this->createApiToken($user2, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/complete", [], $token2);

        $response->assertStatus(403)
            ->assertJson(['message' => 'Only the assigned user can complete this ticket.']);

        $this->assertEquals('accepted', $ticket->fresh()->status);
    }

    public function test_cannot_complete_non_accepted_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-008', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Not Ready', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created', 'current_assignee_id' => $user->id]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/complete", [], $token);

        $response->assertStatus(422);
    }

    public function test_user_cannot_access_inaccessible_ticket(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $otherUnit = Unit::create(['name' => 'Other']);
        $ticket = Ticket::create(['ticket_code' => 'T-009', 'user_id' => $user->id, 'unit_id' => $otherUnit->id, 'subject' => 'Hidden', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created']);

        $token = $this->createApiToken($user, ['tickets:read']);
        $response = $this->apiGet("/api/tickets/{$ticket->id}", $token);

        // API audit: out-of-scope reads answer 404, not 403.
        $response->assertNotFound();
    }

    public function test_cannot_assign_ticket_to_user_outside_scope(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-010', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Scoped', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created']);

        ['user' => $otherUser] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/assign", [
            'assignee_id' => $otherUser->id,
        ], $token);

        // The other user is in a different unit — rejected with 403
        $response->assertStatus(403);

        $this->assertNull($ticket->fresh()->current_assignee_id);
    }

    public function test_can_assign_ticket_to_user_in_same_unit(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-011', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Scoped', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created']);

        $user2 = $this->createSecondUserInUnit($unit);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/assign", [
            'assignee_id' => $user2->id,
        ], $token);

        $response->assertStatus(200)
            ->assertJson(['data' => ['status' => 'forwarded', 'current_assignee_id' => $user2->id]]);
    }

    /**
     * #2281: a JSON `true` passed the loose `integer` rule on `assign()`, so
     * `assignee_id: true` resolved to user 1 and assigned the ticket to them.
     * `StrictInteger` rejects the boolean before `exists`.
     */
    public function test_assign_rejects_a_boolean_assignee_id_with_422(): void
    {
        ['user' => $user, 'unit' => $callerUnit] = $this->createUserWithUnit(
            ['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'],
            'admin'
        );
        $this->assertNotSame(1, $user->id);

        // User 1 is the row a boolean `true` would resolve to; they are an
        // eligible same-unit assignee, so only StrictInteger rejects `true`.
        $assignee = User::factory()->create(['id' => 1]);
        $assignee->units()->attach($callerUnit->id, ['role' => 'staff', 'is_primary' => true]);

        $ticket = Ticket::create([
            'ticket_code' => 'T-2281', 'user_id' => $user->id, 'unit_id' => $callerUnit->id,
            'subject' => 'Assign boolean', 'content' => 'Body',
            'priority' => 'normal', 'status' => 'created',
        ]);

        $token = $this->createApiToken($user, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/assign", [
            'assignee_id' => true,
        ], $token)->assertStatus(422)
            ->assertJsonValidationErrors('assignee_id');

        $fresh = $ticket->fresh();
        $this->assertSame('created', $fresh->status);
        $this->assertNull($fresh->current_assignee_id);
    }

    /**
     * #2192: `assignee_id` is a bigint FK. Without `integer` the raw value
     * reached the `Rule::exists('users', 'id')` verifier and PostgreSQL raised
     * `22P02`/`22003`, which this app answers as a 500 rather than a 422.
     *
     * @return array<string, array{string}>
     */
    public static function malformedAssigneeIdProvider(): array
    {
        return [
            'non-numeric string' => ['abc'],
            'overflowing integer' => ['9999999999999999999'],
        ];
    }

    #[DataProvider('malformedAssigneeIdProvider')]
    public function test_assign_rejects_non_integer_assignee_id(string $value): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(
            ['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'],
            'admin'
        );
        $ticket = Ticket::create([
            'ticket_code' => 'T-2192', 'user_id' => $user->id, 'unit_id' => $unit->id,
            'subject' => 'Assign malformed', 'content' => 'Body',
            'priority' => 'normal', 'status' => 'created',
        ]);

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/assign", [
            'assignee_id' => $value,
        ], $token);

        $response->assertStatus(422)->assertJsonValidationErrors('assignee_id');

        $fresh = $ticket->fresh();
        $this->assertSame('created', $fresh->status);
        $this->assertNull($fresh->current_assignee_id);
    }

    public function test_cannot_assign_ticket_to_soft_deleted_user(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(
            ['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'],
            'admin'
        );
        $ticket = Ticket::create([
            'ticket_code' => 'T-1857', 'user_id' => $user->id, 'unit_id' => $unit->id,
            'subject' => 'Assign to deactivated', 'content' => 'Body',
            'priority' => 'normal', 'status' => 'created',
        ]);

        // Same unit on purpose: the ONLY reason to reject is the soft delete,
        // not the #205 scope check.
        $deactivated = $this->createSecondUserInUnit($unit);
        $deactivated->delete();
        $this->assertSoftDeleted('users', ['id' => $deactivated->id]);

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/assign", [
            'assignee_id' => $deactivated->id,
        ], $token);

        $response->assertStatus(422)->assertJsonValidationErrors('assignee_id');

        $fresh = $ticket->fresh();
        $this->assertSame('created', $fresh->status);
        $this->assertNull($fresh->current_assignee_id);
    }

    public function test_index_rejects_invalid_status_filter(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');

        $token = $this->createApiToken($user, ['tickets:read']);
        $response = $this->apiGet('/api/tickets?status=nonexistent', $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_index_rejects_invalid_priority_filter(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');

        $token = $this->createApiToken($user, ['tickets:read']);
        $response = $this->apiGet('/api/tickets?priority=critical', $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('priority');
    }

    public function test_index_accepts_valid_status_values(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        Ticket::create(['ticket_code' => 'T-VAL', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'V', 'content' => 'C', 'priority' => 'normal', 'status' => 'created']);

        $token = $this->createApiToken($user, ['tickets:read']);
        foreach (['created', 'forwarded', 'accepted', 'completed', 'rejected'] as $status) {
            $response = $this->apiGet("/api/tickets?status={$status}", $token);
            $response->assertStatus(200);
        }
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
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $this->createListTickets($unit, $user, 25);
        $token = $this->createApiToken($user, ['tickets:read']);

        $default = $this->apiGet('/api/tickets', $token)->assertOk();
        $default->assertJsonStructure(['data', 'links', 'meta']);
        $this->assertCount(20, $default->json('data'));
        $this->assertSame(20, $default->json('meta.per_page'));
        $this->assertSame(25, $default->json('meta.total'));

        $custom = $this->apiGet('/api/tickets?per_page=5', $token)->assertOk();
        $this->assertCount(5, $custom->json('data'));
        $this->assertSame(5, $custom->json('meta.per_page'));
        $this->assertSame(5, $custom->json('meta.last_page'));
        $this->assertSame(25, $custom->json('meta.total'));
        $this->assertSame(2, (int) $this->queryValue($custom->json('links.next'), 'page'));
        $this->assertSame('5', $this->queryValue($custom->json('links.next'), 'per_page'));

        $max = $this->apiGet('/api/tickets?per_page=100', $token)->assertOk();
        $this->assertSame(100, $max->json('meta.per_page'));
        $this->assertCount(25, $max->json('data'));

        $this->apiGet('/api/tickets?per_page=101', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);
        $this->assertSame(25, Ticket::count());
    }

    #[DataProvider('invalidPerPageProvider')]
    public function test_index_rejects_invalid_per_page_without_mutating_data(string $value): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $this->createListTickets($unit, $user, 2);
        $token = $this->createApiToken($user, ['tickets:read']);
        $countBefore = Ticket::count();

        $this->apiGet('/api/tickets?per_page='.urlencode($value), $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        $this->assertSame($countBefore, Ticket::count());
    }

    public function test_index_rejects_an_array_per_page(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $this->createListTickets($unit, $user, 1);
        $token = $this->createApiToken($user, ['tickets:read']);

        $this->apiGet('/api/tickets?per_page[]=1', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);
    }

    public function test_per_page_keeps_filters_authorization_and_scope(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');

        $accessibleIds = [];
        for ($i = 0; $i < 3; $i++) {
            $accessibleIds[] = Ticket::create([
                'ticket_code' => "T-PAGE-CREATED-{$i}",
                'user_id' => $user->id,
                'unit_id' => $unit->id,
                'subject' => "Created {$i}",
                'content' => 'Body',
                'priority' => 'normal',
                'status' => 'created',
            ])->id;
        }

        for ($i = 0; $i < 2; $i++) {
            Ticket::create([
                'ticket_code' => "T-PAGE-FORWARDED-{$i}",
                'user_id' => $user->id,
                'unit_id' => $unit->id,
                'subject' => "Forwarded {$i}",
                'content' => 'Body',
                'priority' => 'normal',
                'status' => 'forwarded',
            ]);
        }

        $otherUnit = Unit::factory()->create();
        for ($i = 0; $i < 4; $i++) {
            Ticket::create([
                'ticket_code' => "T-PAGE-HIDDEN-{$i}",
                'user_id' => $user->id,
                'unit_id' => $otherUnit->id,
                'subject' => "Hidden {$i}",
                'content' => 'Body',
                'priority' => 'normal',
                'status' => 'created',
            ]);
        }

        $token = $this->createApiToken($user, ['tickets:read']);

        $page = $this->apiGet('/api/tickets?status=created&per_page=2&page=1', $token)->assertOk();
        $this->assertCount(2, $page->json('data'));
        $this->assertSame(3, $page->json('meta.total'));
        $this->assertSame(2, (int) $this->queryValue($page->json('links.next'), 'page'));
        $this->assertSame('2', $this->queryValue($page->json('links.next'), 'per_page'));

        foreach ($page->json('data') as $ticket) {
            $this->assertSame('created', $ticket['status']);
            $this->assertContains($ticket['id'], $accessibleIds);
        }

        $withoutAbility = $this->createApiToken($user, ['tickets:write']);
        $this->apiGet('/api/tickets?per_page=2&page=1', $withoutAbility)->assertForbidden();
    }

    /**
     * @return list<Ticket>
     */
    private function createListTickets(Unit $unit, User $user, int $count): array
    {
        $tickets = [];

        for ($i = 0; $i < $count; $i++) {
            $tickets[] = Ticket::create([
                'ticket_code' => "T-LIST-PAGE-{$i}",
                'user_id' => $user->id,
                'unit_id' => $unit->id,
                'subject' => "Page {$i}",
                'content' => 'Body',
                'priority' => 'normal',
                'status' => 'created',
            ]);
        }

        return $tickets;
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

    public function test_ticket_resource_exposes_expected_fields(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-RES', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Resource Test', 'content' => 'Body', 'priority' => 'urgent', 'status' => 'created']);

        $token = $this->createApiToken($user, ['tickets:read']);
        $response = $this->apiGet("/api/tickets/{$ticket->id}", $token);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'id', 'ticket_code', 'subject', 'content', 'priority', 'status', 'status_name',
                    'user_id', 'unit_id', 'current_assignee_id', 'deadline', 'accepted_at', 'completed_at',
                    'created_at', 'updated_at', 'unit', 'user',
                ],
            ]);

        $data = $response->json('data');
        $this->assertArrayNotHasKey('deleted_at', $data);
    }

    /**
     * Issue #1276 — attachments left the public disk, so the app can no longer
     * build `baseUrl + '/storage/' + file_path`. The detail payload carries an
     * absolute API download URL instead.
     *
     * Issue #1953 — `file_path` is no longer part of the payload; the key set
     * is an explicit allowlist and the private-disk layout must not leak.
     */
    public function test_api_detail_exposes_the_attachment_download_url(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-ATT', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Attachment', 'content' => 'Body', 'priority' => 'normal', 'status' => 'created']);

        $attachment = Attachment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'file_path' => 'attachments/report.pdf',
            'file_name' => 'report.pdf',
            'file_size' => 9,
        ]);

        $token = $this->createApiToken($user, ['tickets:read']);
        $response = $this->apiGet("/api/tickets/{$ticket->id}", $token);

        $url = route('api.tickets.attachments.download', [
            'ticket' => $ticket->id,
            'attachment' => $attachment->id,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.attachments.0.id', $attachment->id)
            ->assertJsonPath('data.attachments.0.url', $url)
            ->assertJsonPath('data.attachments.0.file_name', 'report.pdf')
            ->assertJsonMissingPath('data.attachments.0.file_path');

        $this->assertEqualsCanonicalizing(
            [
                'id', 'ticket_id', 'user_id', 'file_name', 'file_size',
                'activity_id', 'created_at', 'updated_at', 'url',
            ],
            array_keys($response->json('data.attachments.0')),
        );

        // The app's URL must be the token-authenticated API route, never the
        // web route (which `unit_context` redirects for a sessionless token).
        $this->assertStringContainsString('/api/tickets/', $url);
    }

    public function test_cannot_accept_completed_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $acceptedAt = now()->subDay()->startOfSecond();
        $ticket = Ticket::create(['ticket_code' => 'T-ACC-COMPLETED', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Done', 'content' => 'Body', 'priority' => 'normal', 'status' => 'completed', 'current_assignee_id' => $user->id, 'accepted_at' => $acceptedAt, 'completed_at' => now()]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Only created or forwarded tickets can be accepted.']);

        $fresh = $ticket->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertSame($acceptedAt->toDateTimeString(), $fresh->accepted_at->toDateTimeString());
    }

    public function test_cannot_accept_rejected_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-ACC-REJECTED', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Rejected', 'content' => 'Body', 'priority' => 'normal', 'status' => 'rejected', 'current_assignee_id' => $user->id, 'accepted_at' => null]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Only created or forwarded tickets can be accepted.']);

        $fresh = $ticket->fresh();
        $this->assertSame('rejected', $fresh->status);
        $this->assertNull($fresh->accepted_at);
    }

    public function test_cannot_reaccept_already_accepted_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $acceptedAt = now()->subDay()->startOfSecond();
        $ticket = Ticket::create(['ticket_code' => 'T-ACC-TWICE', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Already Accepted', 'content' => 'Body', 'priority' => 'normal', 'status' => 'accepted', 'current_assignee_id' => $user->id, 'accepted_at' => $acceptedAt]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Only created or forwarded tickets can be accepted.']);

        $fresh = $ticket->fresh();
        $this->assertSame('accepted', $fresh->status);
        // The reported harm of the bug: re-accepting silently re-stamps accepted_at.
        $this->assertSame($acceptedAt->toDateTimeString(), $fresh->accepted_at->toDateTimeString());
    }

    public function test_non_assignee_cannot_accept_completed_ticket_even_though_status_is_invalid(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $user2 = $this->createSecondUserInUnit($unit);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $ticket = Ticket::create(['ticket_code' => 'T-ACC-ORDER', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Order', 'content' => 'Body', 'priority' => 'normal', 'status' => 'completed', 'current_assignee_id' => $user->id, 'accepted_at' => now(), 'completed_at' => now()]);

        $token2 = $this->createApiToken($user2, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token2);

        // The assignee check must win over the status guard: 403, not 422.
        $response->assertStatus(403)
            ->assertJson(['message' => 'Only the assigned user can accept this ticket.']);

        $this->assertSame('completed', $ticket->fresh()->status);
    }

    // =====================================================================
    // #1608 — transitions are atomic; closed tickets stay closed
    // =====================================================================

    /**
     * Create a ticket already assigned to $user.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function createAssignedTicket(User $user, Unit $unit, string $status = 'created', array $overrides = []): Ticket
    {
        return Ticket::create(array_merge([
            'ticket_code' => 'T-'.fake()->unique()->numerify('######'),
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Race',
            'content' => 'Body',
            'priority' => 'normal',
            'status' => $status,
            'current_assignee_id' => $user->id,
        ], $overrides));
    }

    /**
     * Make the controller's `FOR UPDATE` probe observe a stale snapshot.
     *
     * Same mechanism as TicketsInboxLivewireTest (#1564 review §4): `DB::spy()`
     * swaps the container `db` binding, so Eloquent resolves the mock too and
     * the transaction callback never runs. A DatabaseManager subclass that
     * delegates `connection()` to the real manager avoids that — a fresh
     * manager would open a second PDO outside RefreshDatabase's transaction
     * and see no rows at all.
     *
     * @param  object|null  $row  the row the lock reports, or null for "gone"
     */
    protected function fakeLockedTicketRow(?object $row): void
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

    /**
     * A complete locked-row snapshot for `fakeLockedTicketRow()`, including the
     * columns #2453 added to `lockTicket()`.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function lockedTicketRow(Ticket $ticket, array $overrides = []): object
    {
        return (object) array_merge([
            'id' => $ticket->id,
            'unit_id' => $ticket->unit_id,
            'status' => $ticket->status,
            'current_assignee_id' => $ticket->current_assignee_id,
            'archived_at' => $ticket->archived_at?->toDateTimeString(),
            'subject' => $ticket->subject,
            'content' => $ticket->content,
            'priority' => $ticket->priority,
            'deadline' => $ticket->deadline?->toDateTimeString(),
            'user_id' => $ticket->user_id,
        ], $overrides);
    }

    public function test_accept_loses_race_when_status_changed_under_lock(): void
    {
        // The row moved from `created` to `accepted` between the controller's
        // read and its FOR UPDATE probe. The loser must not re-stamp accepted_at.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $this->fakeLockedTicketRow($this->lockedTicketRow($ticket, [
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
        ]));

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Only created or forwarded tickets can be accepted.']);

        $fresh = $ticket->fresh();
        $this->assertSame('created', $fresh->status);
        $this->assertNull($fresh->accepted_at);
    }

    public function test_accept_loses_race_when_assignee_changed_under_lock(): void
    {
        // assign()/forward() move current_assignee_id without changing status,
        // so comparing status alone would let the earlier reader seize a ticket
        // now assigned to a teammate (#529, one transaction deeper).
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $teammate = $this->createSecondUserInUnit($unit);
        $ticket = $this->createAssignedTicket($user, $unit, 'forwarded');

        $this->fakeLockedTicketRow($this->lockedTicketRow($ticket, [
            'status' => 'forwarded',
            'current_assignee_id' => $teammate->id,
        ]));

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token);

        $response->assertStatus(403)
            ->assertJson(['message' => 'Only the assigned user can accept this ticket.']);

        $fresh = $ticket->fresh();
        $this->assertSame('forwarded', $fresh->status);
        $this->assertSame($user->id, $fresh->current_assignee_id);
        $this->assertNull($fresh->accepted_at);
    }

    public function test_accept_loses_race_when_row_vanished_under_lock(): void
    {
        // A DELETE between route-model binding and the lock leaves nothing to
        // lock. That is a loss (422), never a 500 or a success.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $this->fakeLockedTicketRow(null);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Only created or forwarded tickets can be accepted.']);

        $fresh = $ticket->fresh();
        $this->assertSame('created', $fresh->status);
        $this->assertNull($fresh->accepted_at);
    }

    public function test_complete_loses_race_when_status_changed_under_lock(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->createAssignedTicket($user, $unit, 'accepted', ['accepted_at' => now()]);

        $this->fakeLockedTicketRow($this->lockedTicketRow($ticket, [
            'status' => 'forwarded',
            'current_assignee_id' => $user->id,
        ]));

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/complete", [], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Ticket must be accepted before completing.']);

        $fresh = $ticket->fresh();
        $this->assertSame('accepted', $fresh->status);
        $this->assertNull($fresh->completed_at);
    }

    public function test_complete_loses_race_when_assignee_changed_under_lock(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $teammate = $this->createSecondUserInUnit($unit);
        $ticket = $this->createAssignedTicket($user, $unit, 'accepted', ['accepted_at' => now()]);

        $this->fakeLockedTicketRow($this->lockedTicketRow($ticket, [
            'status' => 'accepted',
            'current_assignee_id' => $teammate->id,
        ]));

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/complete", [], $token);

        $response->assertStatus(403)
            ->assertJson(['message' => 'Only the assigned user can complete this ticket.']);

        $fresh = $ticket->fresh();
        $this->assertSame('accepted', $fresh->status);
        $this->assertSame($user->id, $fresh->current_assignee_id);
        $this->assertNull($fresh->completed_at);
    }

    public function test_assign_completed_ticket_returns_422(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $teammate = $this->createSecondUserInUnit($unit);
        $completedAt = now()->subDay()->startOfSecond();
        $ticket = $this->createAssignedTicket($user, $unit, 'completed', ['completed_at' => $completedAt]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/assign", [
            'assignee_id' => $teammate->id,
        ], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be reassigned.']);

        $fresh = $ticket->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertSame($user->id, $fresh->current_assignee_id);
        $this->assertSame($completedAt->toDateTimeString(), $fresh->completed_at->toDateTimeString());
    }

    public function test_assign_rejected_ticket_returns_422(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $teammate = $this->createSecondUserInUnit($unit);
        $ticket = $this->createAssignedTicket($user, $unit, 'rejected');

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/assign", [
            'assignee_id' => $teammate->id,
        ], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be reassigned.']);

        $fresh = $ticket->fresh();
        $this->assertSame('rejected', $fresh->status);
        $this->assertSame($user->id, $fresh->current_assignee_id);
    }

    public function test_assign_archived_ticket_returns_422(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $teammate = $this->createSecondUserInUnit($unit);
        $archivedAt = now()->subDay()->startOfSecond();
        $ticket = $this->createAssignedTicket($user, $unit, 'completed', [
            'completed_at' => $archivedAt,
            'archived_at' => $archivedAt,
        ]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/assign", [
            'assignee_id' => $teammate->id,
        ], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be reassigned.']);

        $fresh = $ticket->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertSame($user->id, $fresh->current_assignee_id);
        $this->assertSame($archivedAt->toDateTimeString(), $fresh->archived_at->toDateTimeString());
    }

    public function test_assign_rejects_ticket_closed_under_lock(): void
    {
        // A concurrent complete() lands between the controller's read and the
        // update. A pre-transaction status check would miss it; the guard must
        // run on the locked row.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $teammate = $this->createSecondUserInUnit($unit);
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $this->fakeLockedTicketRow($this->lockedTicketRow($ticket, [
            'status' => 'completed',
            'current_assignee_id' => $user->id,
        ]));

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/assign", [
            'assignee_id' => $teammate->id,
        ], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be reassigned.']);

        $fresh = $ticket->fresh();
        $this->assertSame('created', $fresh->status);
        $this->assertSame($user->id, $fresh->current_assignee_id);
    }

    public function test_assign_loses_race_when_row_vanished_under_lock(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $teammate = $this->createSecondUserInUnit($unit);
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $this->fakeLockedTicketRow(null);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/assign", [
            'assignee_id' => $teammate->id,
        ], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Ticket no longer exists.']);

        $fresh = $ticket->fresh();
        $this->assertSame('created', $fresh->status);
        $this->assertSame($user->id, $fresh->current_assignee_id);
    }

    public function test_accept_from_created_status_still_works(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token);

        $response->assertStatus(200)
            ->assertJson(['data' => ['status' => 'accepted']]);

        $fresh = $ticket->fresh();
        $this->assertSame('accepted', $fresh->status);
        $this->assertSame($user->id, $fresh->current_assignee_id);
        $this->assertNotNull($fresh->accepted_at);
    }

    public function test_assign_is_allowed_from_forwarded_and_accepted_statuses(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $teammate = $this->createSecondUserInUnit($unit);
        $acceptedAt = now()->subDay()->startOfSecond();

        foreach (['forwarded', 'accepted'] as $status) {
            $ticket = $this->createAssignedTicket($user, $unit, $status, [
                'ticket_code' => 'T-ASSIGN-'.strtoupper($status),
                'accepted_at' => $status === 'accepted' ? $acceptedAt : null,
            ]);

            $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
            $response = $this->apiPost("/api/tickets/{$ticket->id}/assign", [
                'assignee_id' => $teammate->id,
            ], $token);

            $response->assertStatus(200)
                ->assertJson(['data' => ['status' => 'forwarded', 'current_assignee_id' => $teammate->id]]);

            $fresh = $ticket->fresh();
            $this->assertSame('forwarded', $fresh->status);
            $this->assertSame($teammate->id, $fresh->current_assignee_id);
            // #2434: returning to `forwarded` clears the previous acceptance
            // stamp; only the accepted branch seeded one.
            $this->assertNull($fresh->accepted_at);
        }
    }

    /**
     * #1652: `content` had no upper bound on either API write path, so the
     * lowest role could store multi-MB bodies. The cap is 20000 characters —
     * Laravel counts characters (`mb_strlen`), not bytes.
     */
    public function test_store_rejects_content_above_max_length(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithReceivingUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'Too Long',
            'content' => str_repeat('ا', 20001),
            'priority' => 'normal',
            'unit_id' => $unit->id,
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('content');

        $this->assertDatabaseMissing('tickets', ['subject' => 'Too Long']);
    }

    public function test_update_rejects_content_above_max_length_and_keeps_old_body(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = Ticket::create(['ticket_code' => 'T-1652', 'user_id' => $user->id, 'unit_id' => $unit->id, 'subject' => 'Old', 'content' => 'Body', 'priority' => 'low', 'status' => 'created']);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPut("/api/tickets/{$ticket->id}", [
            'content' => str_repeat('ا', 20001),
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('content');

        $this->assertDatabaseHas('tickets', ['id' => $ticket->id, 'content' => 'Body']);
    }

    public function test_store_accepts_content_at_exactly_max_length(): void
    {
        ['user' => $user] = $this->createUserWithReceivingUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $target = $this->createReceivingUnit();
        $content = str_repeat('ا', 20000);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);
        $response = $this->apiPost('/api/tickets', [
            'subject' => 'Boundary',
            'content' => $content,
            'priority' => 'normal',
            'unit_id' => $target->id,
        ], $token);

        // Proves `max` counts characters, not bytes: 20000 Persian letters
        // are ~40KB in UTF-8.
        $response->assertStatus(201)
            ->assertJsonPath('data.content', $content);

        $this->assertDatabaseHas('tickets', ['subject' => 'Boundary']);
    }

    // =====================================================================
    // #2143 — reject and forward are shared with the web inbox
    // =====================================================================

    public function test_reject_returns_200_records_reason_and_completes_last_task(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $assignee = $this->createSecondUserInUnit($unit);

        $todo = Todo::create([
            'title' => 'Reject parity todo',
            'start_at' => now(),
            'is_completed' => false,
            'unit_id' => $unit->id,
        ]);

        $ticket = $this->createAssignedTicket($user, $unit, 'accepted', [
            'task_id' => $todo->id,
            'current_assignee_id' => $assignee->id,
        ]);

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/reject", [
            'reason' => 'اطلاعات ناقص است',
        ], $token);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected');

        $fresh = $ticket->fresh();
        $this->assertSame('rejected', $fresh->status);
        // #1609: the rejecter never overwrites the recorded assignee.
        $this->assertSame($assignee->id, $fresh->current_assignee_id);

        $activity = TaskActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('action', 'rejected')
            ->firstOrFail();
        $this->assertStringContainsString('اطلاعات ناقص است', (string) $activity->description);

        // #1990: the last open ticket completes its parent task.
        $this->assertTrue($todo->fresh()->is_completed);

        // Reject sends no notification and writes no audit row.
        $this->assertSame(0, DB::table('notifications')->count());
        $this->assertSame(0, DB::table('activity_logs')->count());
    }

    public function test_reject_closed_ticket_returns_422(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->createAssignedTicket($user, $unit, 'completed', [
            'accepted_at' => now(),
            'completed_at' => now(),
        ]);

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/reject", [], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Only open tickets can be rejected.']);

        $this->assertSame('completed', $ticket->fresh()->status);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'rejected',
        ]);
    }

    public function test_reject_returns_422_when_row_vanished_under_lock(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $this->fakeLockedTicketRow(null);

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/reject", [], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Ticket no longer exists.']);

        $this->assertSame('created', $ticket->fresh()->status);
    }

    public function test_reject_ticket_in_foreign_unit_returns_403(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $foreignUnit = Unit::factory()->create();
        $ticket = $this->createTicketInForeignUnit($foreignUnit, 'created');

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/reject", [], $token);

        $response->assertStatus(403)
            ->assertJson(['message' => 'Unit not accessible.']);

        $this->assertSame('created', $ticket->fresh()->status);
    }

    public function test_reject_without_permission_is_forbidden(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets']);
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/reject", [], $token);

        $response->assertStatus(403);

        $this->assertSame('created', $ticket->fresh()->status);
    }

    public function test_forward_returns_200_moves_ticket_and_notifies_destination(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);
        $recipient = $this->createSecondUserInUnit($target);

        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
            'note' => 'لطفاً بررسی شود',
        ], $token);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'forwarded')
            ->assertJsonPath('data.unit_id', $target->id);

        $fresh = $ticket->fresh();
        $this->assertSame('forwarded', $fresh->status);
        $this->assertSame($target->id, $fresh->unit_id);
        $this->assertNull($fresh->current_assignee_id);

        $activity = TaskActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('action', 'forwarded')
            ->firstOrFail();
        $this->assertSame($target->id, $activity->to_unit_id);
        $this->assertStringContainsString('لطفاً بررسی شود', (string) $activity->description);

        // Only the destination is notified; no creator notification, no audit.
        $this->assertSame(1, DB::table('notifications')
            ->where('user_id', $recipient->id)
            ->where('type', 'ticket_forwarded')
            ->count());
        $this->assertSame(0, DB::table('activity_logs')->count());
    }

    /**
     * #2442: a repeated forward to the unit the ticket already sits in while
     * it is `forwarded` is a retry, not a new transition. It must not add a
     * second `forwarded` Activity or notify the unit again.
     */
    public function test_forward_repeat_to_current_unit_without_note_is_a_noop(): void
    {
        ['user' => $user, 'target' => $target, 'recipient' => $recipient, 'ticket' => $ticket, 'token' => $token] = $this->sameUnitForwardRetryFixture();

        $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
        ], $token)
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'forwarded')
            ->assertJsonPath('data.unit_id', $target->id);

        $activitiesAfterFirst = TaskActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('action', 'forwarded')
            ->count();
        $notificationsAfterFirst = DB::table('notifications')
            ->where('type', 'ticket_forwarded')
            ->count();

        $this->assertSame(1, $activitiesAfterFirst);
        $this->assertSame(1, DB::table('notifications')
            ->where('user_id', $recipient->id)
            ->where('type', 'ticket_forwarded')
            ->count());

        // The ticket now lives in the target, so the retrying caller's scope
        // is the target unit.
        Session::put('current_unit_id', $target->id);

        $response = $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
        ], $token);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'forwarded')
            ->assertJsonPath('data.unit_id', $target->id)
            ->assertJsonPath('data.current_assignee_id', null);

        $fresh = $ticket->fresh();
        $this->assertSame('forwarded', $fresh->status);
        $this->assertSame($target->id, $fresh->unit_id);
        $this->assertNull($fresh->current_assignee_id);
        $this->assertNull($fresh->accepted_at);
        $this->assertSame($activitiesAfterFirst, TaskActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('action', 'forwarded')
            ->count());
        $this->assertSame($notificationsAfterFirst, DB::table('notifications')
            ->where('type', 'ticket_forwarded')
            ->count());
        $this->assertSame(1, DB::table('notifications')
            ->where('user_id', $recipient->id)
            ->where('type', 'ticket_forwarded')
            ->count());
    }

    /**
     * #2442: a late retry after the ticket was assigned to a user in the
     * destination unit must not silently unassign it or clear `accepted_at`,
     * and must not write another Activity or notification.
     */
    public function test_forward_repeat_to_current_unit_after_assign_preserves_assignee_and_accepted_at(): void
    {
        ['target' => $target, 'ticket' => $ticket, 'token' => $token] = $this->sameUnitForwardRetryFixture();
        $teammate = $this->createSecondUserInUnit($target);

        $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
        ], $token)->assertStatus(200);

        Session::put('current_unit_id', $target->id);

        $this->apiPost("/api/tickets/{$ticket->id}/assign", [
            'assignee_id' => $teammate->id,
        ], $token)->assertStatus(200)
            ->assertJsonPath('data.current_assignee_id', $teammate->id);

        $acceptedAt = now()->subHour()->startOfSecond();
        $ticket->fresh()->update(['accepted_at' => $acceptedAt]);

        $activityCountBefore = TaskActivity::query()->where('ticket_id', $ticket->id)->count();
        $notificationCountBefore = DB::table('notifications')->count();

        $response = $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
        ], $token);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'forwarded')
            ->assertJsonPath('data.unit_id', $target->id)
            ->assertJsonPath('data.current_assignee_id', $teammate->id);

        $fresh = $ticket->fresh();
        $this->assertSame('forwarded', $fresh->status);
        $this->assertSame($target->id, $fresh->unit_id);
        $this->assertSame($teammate->id, $fresh->current_assignee_id);
        $this->assertNotNull($fresh->accepted_at);
        $this->assertTrue($fresh->accepted_at->equalTo($acceptedAt));
        $this->assertSame($activityCountBefore, TaskActivity::query()->where('ticket_id', $ticket->id)->count());
        $this->assertSame($notificationCountBefore, DB::table('notifications')->count());
    }

    /**
     * #2442 negative control: the repeat guard only applies to the current
     * unit. Forwarding to a DIFFERENT unit still performs the full transition:
     * move, unassign, clear `accepted_at`, record the Activity and notify.
     */
    public function test_forward_to_a_different_unit_still_moves_and_notifies(): void
    {
        ['source' => $source, 'target' => $target, 'recipient' => $recipient, 'ticket' => $ticket, 'token' => $token] = $this->sameUnitForwardRetryFixture();
        $assignee = $this->createSecondUserInUnit($source);
        $acceptedAt = now()->subHour()->startOfSecond();

        $ticket->update([
            'status' => 'forwarded',
            'current_assignee_id' => $assignee->id,
            'accepted_at' => $acceptedAt,
        ]);

        $response = $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
        ], $token);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'forwarded')
            ->assertJsonPath('data.unit_id', $target->id)
            ->assertJsonPath('data.current_assignee_id', null);

        $fresh = $ticket->fresh();
        $this->assertSame('forwarded', $fresh->status);
        $this->assertSame($target->id, $fresh->unit_id);
        $this->assertNull($fresh->current_assignee_id);
        $this->assertNull($fresh->accepted_at);

        $activity = TaskActivity::query()
            ->where('ticket_id', $ticket->id)
            ->where('action', 'forwarded')
            ->firstOrFail();
        $this->assertSame($target->id, $activity->to_unit_id);
        $this->assertSame(1, DB::table('notifications')
            ->where('user_id', $recipient->id)
            ->where('type', 'ticket_forwarded')
            ->count());
    }

    /**
     * #2442 decision 2: a repeated forward with a non-empty note records only
     * the note Activity; it leaves status/assignee/accepted_at untouched and
     * does not notify the unit again.
     */
    public function test_forward_repeat_to_current_unit_with_note_records_only_the_note_activity(): void
    {
        ['target' => $target, 'ticket' => $ticket, 'token' => $token] = $this->sameUnitForwardRetryFixture();
        $teammate = $this->createSecondUserInUnit($target);

        $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
        ], $token)->assertStatus(200);

        Session::put('current_unit_id', $target->id);

        $this->apiPost("/api/tickets/{$ticket->id}/assign", [
            'assignee_id' => $teammate->id,
        ], $token)->assertStatus(200);

        $acceptedAt = now()->subHour()->startOfSecond();
        $ticket->fresh()->update(['accepted_at' => $acceptedAt]);

        $activityCountBefore = TaskActivity::query()->where('ticket_id', $ticket->id)->count();
        $notificationCountBefore = DB::table('notifications')->count();

        $response = $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
            'note' => 'یادداشت تکراری',
        ], $token);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'forwarded')
            ->assertJsonPath('data.unit_id', $target->id)
            ->assertJsonPath('data.current_assignee_id', $teammate->id);

        $fresh = $ticket->fresh();
        $this->assertSame('forwarded', $fresh->status);
        $this->assertSame($target->id, $fresh->unit_id);
        $this->assertSame($teammate->id, $fresh->current_assignee_id);
        $this->assertNotNull($fresh->accepted_at);
        $this->assertTrue($fresh->accepted_at->equalTo($acceptedAt));
        $this->assertSame($activityCountBefore + 1, TaskActivity::query()->where('ticket_id', $ticket->id)->count());
        $this->assertSame($notificationCountBefore, DB::table('notifications')->count());

        $noteActivity = TaskActivity::query()
            ->where('ticket_id', $ticket->id)
            ->orderByDesc('id')
            ->firstOrFail();
        $this->assertSame('forwarded', $noteActivity->action);
        $this->assertSame($target->id, $noteActivity->to_unit_id);
        $this->assertStringContainsString('یادداشت تکراری', (string) $noteActivity->description);
        $this->assertStringContainsString($target->name, (string) $noteActivity->description);
    }

    /**
     * #2442: a forward from the caller's source unit into a receiving target,
     * with the caller also a member of the target so retries after the move
     * still pass the adapter's source-unit scope gate.
     *
     * @return array{user: User, source: Unit, target: Unit, recipient: User, ticket: Ticket, token: string}
     */
    private function sameUnitForwardRetryFixture(): array
    {
        ['user' => $user, 'unit' => $source] = $this->createUserWithUnit([
            'create_ticket',
            'view_assigned_tickets',
            'view_all_tickets',
            'manage_unit_tickets',
        ], 'admin');

        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);
        $recipient = $this->createSecondUserInUnit($target);
        $user->units()->attach($target->id, ['role' => 'staff', 'is_primary' => false]);

        $ticket = $this->createAssignedTicket($user, $source, 'created');
        $token = $this->createApiToken($user, ['tickets:write']);

        return [
            'user' => $user,
            'source' => $source,
            'target' => $target,
            'recipient' => $recipient,
            'ticket' => $ticket,
            'token' => $token,
        ];
    }

    public function test_forward_closed_ticket_returns_422(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);
        $ticket = $this->createAssignedTicket($user, $unit, 'rejected');

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
        ], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Closed tickets cannot be forwarded.']);

        $fresh = $ticket->fresh();
        $this->assertSame($unit->id, $fresh->unit_id);
        $this->assertSame('rejected', $fresh->status);
    }

    public function test_forward_returns_422_when_destination_is_ineligible(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        // UnitFactory defaults: active, but `can_receive_tickets = false`.
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => false]);
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
        ], $token);

        // The destination validation message is Persian, under errors.unit_id.
        $response->assertStatus(422)
            ->assertJsonValidationErrors('unit_id')
            ->assertJsonPath('errors.unit_id.0', 'این واحد امکان دریافت تیکت ندارد.');

        $this->assertSame($unit->id, $ticket->fresh()->unit_id);
    }

    /**
     * #2307 (audit #2266 F-12): the adapter's `TicketTargetUnit` validation runs
     * before the transition transaction. A concurrent
     * `toggleTicketCapability`/deactivation that commits in that window used to
     * be lost — the forward still moved the ticket. The service re-checks the
     * locked destination row, and the API maps that to the same 422 the
     * validator produces.
     *
     * Seam: the flip lands on the ticket lock the service takes first, i.e.
     * after validation and before the destination lock.
     */
    public function test_forward_returns_422_when_destination_stops_being_eligible_before_the_lock(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $flipped = false;
        DB::listen(function ($query) use ($target, &$flipped): void {
            if ($flipped) {
                return;
            }

            if (! str_contains($query->sql, 'FROM tickets') || ! str_contains($query->sql, 'FOR UPDATE')) {
                return;
            }

            $flipped = true;
            DB::table('units')->where('id', $target->id)->update(['can_receive_tickets' => false]);
        });

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
        ], $token);

        $this->assertTrue($flipped, 'the flip must have happened between validation and the destination lock');

        $response->assertStatus(422)
            ->assertJson(['message' => TicketTargetUnit::INELIGIBLE_REFUSAL]);

        $fresh = $ticket->fresh();
        $this->assertSame($unit->id, $fresh->unit_id);
        $this->assertSame('created', $fresh->status);
        $this->assertSame($user->id, $fresh->current_assignee_id);
        $this->assertSame(0, DB::table('task_activities')->where('ticket_id', $ticket->id)->count());
        $this->assertSame(0, DB::table('notifications')->where('type', 'ticket_forwarded')->count());
    }

    /**
     * #2281: a JSON `true` passed the loose `integer` rule on `store()`'s
     * `unit_id` FK (`integer` accepts boolean true as id=1), so a ticket could
     * target unit 1 where the caller sent `true`. `StrictInteger` rejects it.
     */
    public function test_create_ticket_rejects_a_boolean_unit_id_with_422(): void
    {
        Unit::factory()->create(['id' => 1, 'is_active' => true, 'can_receive_tickets' => true]);
        $this->resyncSequence('units');

        ['user' => $user] = $this->createUserWithReceivingUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);

        $this->apiPost('/api/tickets', [
            'subject' => 'Boolean Unit',
            'content' => 'Description',
            'priority' => 'normal',
            'unit_id' => true,
        ], $token)->assertStatus(422)
            ->assertJsonValidationErrors('unit_id');

        $this->assertDatabaseMissing('tickets', ['subject' => 'Boolean Unit']);
    }

    /**
     * #2173: `forward()` had no `integer` rule, so a malformed `unit_id` went
     * straight to the custom rule (and PostgreSQL raised a 500). The fix makes
     * every malformed value a 422 and leaves the ticket untouched.
     */
    #[DataProvider('malformedUnitIdProvider')]
    public function test_forward_with_a_malformed_unit_id_is_a_422_and_does_not_move_the_ticket(mixed $unitId): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $unitId,
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('unit_id');

        $this->assertCount(1, $response->json('errors.unit_id'));

        $fresh = $ticket->fresh();
        $this->assertSame($unit->id, $fresh->unit_id);
        $this->assertSame('created', $fresh->status);
    }

    /**
     * #2281: a JSON `true` passed the loose `integer` rule on `forward()` and
     * `TicketTargetUnit` resolved it to unit 1, moving the ticket into that
     * unit. `StrictInteger` rejects the boolean and the ticket stays put.
     */
    public function test_forward_rejects_a_boolean_unit_id_with_422_and_does_not_move_the_ticket(): void
    {
        Unit::factory()->create(['id' => 1, 'is_active' => true, 'can_receive_tickets' => true]);
        $this->resyncSequence('units');

        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $this->assertNotSame(1, $unit->id);
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $token = $this->createApiToken($user, ['tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => true,
        ], $token)->assertStatus(422)
            ->assertJsonValidationErrors('unit_id');

        $fresh = $ticket->fresh();
        $this->assertSame($unit->id, $fresh->unit_id);
        $this->assertSame('created', $fresh->status);
    }

    /**
     * #2173: an array used to coerce in `whereKey()` — `["1"]` became unit 1,
     * so a caller could silently forward to an eligibility-passing unit. It is
     * a 422 now, and the ticket must not move or change status.
     */
    public function test_forward_with_an_array_unit_id_is_a_422_and_does_not_move_the_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => [$target->id],
        ], $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('unit_id');

        $fresh = $ticket->fresh();
        $this->assertSame($unit->id, $fresh->unit_id);
        $this->assertSame('created', $fresh->status);
        $this->assertSame($user->id, $fresh->current_assignee_id);
    }

    public function test_forward_returns_422_when_row_vanished_under_lock(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $this->fakeLockedTicketRow(null);

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
        ], $token);

        $response->assertStatus(422)
            ->assertJson(['message' => 'Ticket no longer exists.']);

        $this->assertSame($unit->id, $ticket->fresh()->unit_id);
    }

    public function test_forward_ticket_in_foreign_unit_returns_403(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets'], 'admin');
        $foreignUnit = Unit::factory()->create();
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);
        $ticket = $this->createTicketInForeignUnit($foreignUnit, 'created');

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
        ], $token);

        $response->assertStatus(403)
            ->assertJson(['message' => 'Unit not accessible.']);

        $this->assertSame($foreignUnit->id, $ticket->fresh()->unit_id);
    }

    public function test_forward_without_permission_is_forbidden(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets']);
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);
        $ticket = $this->createAssignedTicket($user, $unit, 'created');

        $token = $this->createApiToken($user, ['tickets:write']);
        $response = $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
        ], $token);

        $response->assertStatus(403);

        $this->assertSame($unit->id, $ticket->fresh()->unit_id);
    }

    /**
     * A ticket in someone else's unit, for the source-scope 403 probes.
     */
    private function createTicketInForeignUnit(Unit $unit, string $status): Ticket
    {
        return Ticket::create([
            'ticket_code' => 'T-'.fake()->unique()->numerify('######'),
            'user_id' => null,
            'unit_id' => $unit->id,
            'subject' => 'Foreign scope probe',
            'content' => 'Body',
            'priority' => 'normal',
            'status' => $status,
        ]);
    }
}
