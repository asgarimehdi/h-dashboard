<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TicketController;
use App\Models\Person;
use App\Models\Ticket;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(TicketController::class);

/**
 * Issue #2139 — a `user`-role token (holding only `create_ticket`) could create
 * a ticket but had no way to discover a destination unit or an assignable
 * user, and no way to learn the priority/status vocabulary. These endpoints
 * close that gap:
 *
 * - `GET /api/tickets/target-units` — eligibility only, own unit hidden.
 * - `GET /api/tickets/{ticket}/assignees` — `user_units`-only, caller scope.
 * - `GET /api/tickets/meta` — priority/status value+label.
 *
 * The compatibility test below is the decision lock: every id `target-units`
 * returns MUST be accepted by `POST /api/tickets`, otherwise the picker and
 * the write path disagree again (the bug the issue describes).
 */
class TicketApiMetaTargetsTest extends TestCase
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

    private function receivingUnit(array $attributes = []): Unit
    {
        $unit = Unit::factory()->create($attributes);
        $unit->update(['is_active' => true, 'can_receive_tickets' => true]);

        return $unit;
    }

    /**
     * The exact token shape `POST /api/login` mints for the seeded `user` role:
     * `tickets:write` from `create_ticket`, and no `tickets:read`/`units:read`.
     *
     * @return array{0: User, 1: Unit, 2: string}
     */
    private function userRoleToken(): array
    {
        $this->seed(RoleSeeder::class);
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit([], 'user');
        $unit->update(['is_active' => true, 'can_receive_tickets' => true]);

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        return [$user, $unit, $token];
    }

    /**
     * @param  list<string>  $permissions
     */
    private function userInUnit(Unit $unit, string $firstName = 'Ali', string $lastName = 'Rezaei', array $permissions = ['view_assigned_tickets', 'create_ticket']): User
    {
        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode, 'f_name' => $firstName, 'l_name' => $lastName,
            't_id' => DB::table('tahsils')->first()->id,
            'e_id' => DB::table('estekhdams')->first()->id,
            's_id' => DB::table('semats')->first()->id,
            'r_id' => DB::table('radifs')->first()->id,
            'u_id' => $unit->id,
        ]);

        $user = User::factory()->create(['n_code' => $nCode]);

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        return $user;
    }

    private function createTicketInUnit(User $user, Unit $unit, string $code = 'T-2139'): Ticket
    {
        return Ticket::create([
            'ticket_code' => $code,
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Meta targets',
            'content' => 'Body',
            'priority' => 'normal',
            'status' => 'created',
        ]);
    }

    /**
     * A ticket manager whose membership set is exactly `$memberships`.
     * `createUserWithUnit()` seeds its own random unit, so the pivot is
     * synced; a null `$sessionUnit` clears the session preference so the
     * caller's scope is the union of every membership (needed when a fixture
     * must put an inactive intermediate and its active ancestor in scope).
     *
     * @param  list<Unit>  $memberships
     */
    private function ticketManager(array $memberships, ?Unit $sessionUnit = null): User
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_unit_tickets']);

        $user->units()->sync(array_map(fn (Unit $unit): int => $unit->id, $memberships));

        if ($sessionUnit === null) {
            Session::forget('current_unit_id');
        } else {
            Session::put('current_unit_id', $sessionUnit->id);
        }

        return $user;
    }

    /**
     * @return list<int>
     */
    private function assigneeIds(Ticket $ticket, string $token): array
    {
        return collect($this->apiGet("/api/tickets/{$ticket->id}/assignees", $token)->assertOk()->json('data'))
            ->pluck('id')
            ->all();
    }

    private function assignTicket(Ticket $ticket, User $caller, User $assignee): TestResponse
    {
        return $this->apiPost(
            "/api/tickets/{$ticket->id}/assign",
            ['assignee_id' => $assignee->id],
            $this->createApiToken($caller, ['tickets:write']),
        );
    }

    public function test_user_role_can_read_target_units_and_meta_but_not_assignees_or_units(): void
    {
        [$user, $ownUnit, $token] = $this->userRoleToken();
        $this->receivingUnit(['name' => 'Another target']);
        $ticket = $this->createTicketInUnit($user, $ownUnit);

        $this->apiGet('/api/tickets/target-units', $token)
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'name']]]);

        $this->apiGet('/api/tickets/meta', $token)
            ->assertOk()
            ->assertJsonStructure(['priorities', 'statuses']);

        // `assignees` is a manager tool and this token lacks the permission.
        $this->apiGet("/api/tickets/{$ticket->id}/assignees", $token)->assertForbidden();

        // The original complaint: this is the only unit list a user-role token
        // could reach, and it requires two grants the role does not have.
        $this->apiGet('/api/units', $token)->assertForbidden();
    }

    public function test_target_units_returns_only_eligible_units_and_hides_the_callers_own(): void
    {
        [, $ownUnit, $token] = $this->userRoleToken();

        $eligible = $this->receivingUnit(['name' => 'Eligible A']);
        $notReceiving = Unit::factory()->create(['name' => 'Cannot receive']);
        $notReceiving->update(['is_active' => true, 'can_receive_tickets' => false]);
        $inactive = Unit::factory()->create(['name' => 'Inactive']);
        $inactive->update(['is_active' => false, 'can_receive_tickets' => true]);

        $response = $this->apiGet('/api/tickets/target-units', $token)->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($eligible->id, $ids);
        $this->assertNotContains($ownUnit->id, $ids);
        $this->assertNotContains($notReceiving->id, $ids);
        $this->assertNotContains($inactive->id, $ids);

        // Output is exactly {id, name} — no flags, no PII, nothing extra.
        $this->assertSame(['id', 'name'], array_keys($response->json('data.0')));
    }

    public function test_meta_returns_the_canonical_priority_and_status_labels(): void
    {
        [, , $token] = $this->userRoleToken();

        $response = $this->apiGet('/api/tickets/meta', $token)->assertOk();

        $this->assertSame(
            array_keys(Ticket::PRIORITY_LABELS),
            array_column($response->json('priorities'), 'value'),
        );
        $this->assertSame(
            array_keys(Ticket::STATUS_LABELS),
            array_column($response->json('statuses'), 'value'),
        );

        $response->assertJsonFragment(['value' => 'low', 'label' => 'کم‌اهمیت'])
            ->assertJsonFragment(['value' => 'normal', 'label' => 'عادی'])
            ->assertJsonFragment(['value' => 'urgent', 'label' => 'فوری']);
    }

    /**
     * Regression pin for correction 2 in the expert plan: `GET /tickets/meta`
     * must be matched before the `GET /tickets/{ticket}` wildcard. Reaching
     * `show()` would answer 403 (user token, no `tickets:read`) or 404
     * (admin, implicit binding) instead of the meta payload.
     */
    public function test_meta_is_not_shadowed_by_the_ticket_show_route(): void
    {
        [, , $token] = $this->userRoleToken();

        $response = $this->apiGet('/api/tickets/meta', $token)->assertOk();

        $this->assertArrayHasKey('priorities', $response->json());
        $this->assertArrayHasKey('statuses', $response->json());
        $this->assertArrayNotHasKey('data', $response->json());
    }

    public function test_assignees_returns_only_users_in_the_callers_scope(): void
    {
        ['user' => $admin, 'unit' => $adminUnit] = $this->createUserWithUnit(
            ['create_ticket', 'manage_unit_tickets'],
            'admin',
        );
        $adminUnit->update(['is_active' => true, 'can_receive_tickets' => true]);
        $ticket = $this->createTicketInUnit($admin, $adminUnit);

        $inScope = $this->userInUnit($adminUnit, 'Sara', 'Ahmadi');
        $outUnit = Unit::factory()->create();
        $outOfScope = $this->userInUnit($outUnit, 'Out', 'Side');

        $token = $this->createApiToken($admin, ['tickets:write']);
        $response = $this->apiGet("/api/tickets/{$ticket->id}/assignees", $token)->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($inScope->id, $ids);
        $this->assertNotContains($outOfScope->id, $ids);

        // Output is exactly {id, name}; the name comes from persons, not the
        // session-caching User::name accessor.
        $sara = collect($response->json('data'))->firstWhere('id', $inScope->id);
        $this->assertSame(['id', 'name'], array_keys($sara));
        $this->assertSame('Sara Ahmadi', $sara['name']);
    }

    public function test_assignees_and_assign_exclude_user_role_and_view_only_custom_role(): void
    {
        $this->seed(RoleSeeder::class);

        $unit = Unit::factory()->create(['name' => 'Role predicate unit']);
        $manager = $this->ticketManager([$unit], $unit);
        $ticket = $this->createTicketInUnit($manager, $unit, 'T-2467-ROLES');

        $userRoleMember = $this->userInUnit($unit, 'User', 'Role', []);
        $userRoleMember->assignRole('user');

        Role::create(['name' => 'ticket_viewer', 'guard_name' => 'web'])
            ->syncPermissions(['view_assigned_tickets']);
        $viewOnly = $this->userInUnit($unit, 'View', 'Only', []);
        $viewOnly->assignRole('ticket_viewer');

        $eligible = $this->userInUnit($unit, 'Eligible', 'Expert');

        $token = $this->createApiToken($manager, ['tickets:write']);
        $this->assertSame([$eligible->id], $this->assigneeIds($ticket, $token));

        foreach ([$userRoleMember, $viewOnly] as $ineligible) {
            $this->assignTicket($ticket, $manager, $ineligible)
                ->assertForbidden()
                ->assertJson(['message' => 'Assignee is not in an accessible unit.']);
        }

        $this->assertNull($ticket->fresh()->current_assignee_id);
    }

    public function test_assignees_and_assign_accept_permissions_granted_through_a_role(): void
    {
        $this->seed(RoleSeeder::class);

        $unit = Unit::factory()->create(['name' => 'Role grant unit']);
        $manager = $this->ticketManager([$unit], $unit);
        $ticket = $this->createTicketInUnit($manager, $unit, 'T-2467-ROLE-GRANT');

        $roleExpert = $this->userInUnit($unit, 'Role', 'Expert', []);
        $roleExpert->assignRole('expert');

        $this->assertCount(0, $roleExpert->permissions()->get());
        $this->assertTrue($roleExpert->hasPermissionTo('create_ticket'));
        $this->assertTrue($roleExpert->hasPermissionTo('view_assigned_tickets'));

        $managerToken = $this->createApiToken($manager, ['tickets:write']);
        $this->assertContains($roleExpert->id, $this->assigneeIds($ticket, $managerToken));
        $this->assignTicket($ticket, $manager, $roleExpert)
            ->assertOk()
            ->assertJson(['data' => ['current_assignee_id' => $roleExpert->id]]);

        $expertToken = $this->createApiToken($roleExpert, $roleExpert->getApiTokenAbilities());
        $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $expertToken)
            ->assertOk()
            ->assertJsonPath('data.status', 'accepted');
        $this->apiPost("/api/tickets/{$ticket->id}/complete", [], $expertToken)
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->assertSame('completed', $ticket->fresh()->status);
    }

    /**
     * #2240 owner decision, option A: the assign predicate is the conjunction
     * of "one membership is in the caller's scope" AND "one membership lets
     * the assignee act on the ticket unit". A member of a sibling unit inside
     * the caller's scope fails the second half and used to receive a ticket
     * they could neither see nor accept.
     */
    public function test_assign_hides_and_rejects_a_member_of_a_sibling_unit(): void
    {
        $parent = Unit::factory()->create(['name' => 'Parent']);
        $ticketUnit = Unit::factory()->create(['name' => 'Ticket unit', 'parent_id' => $parent->id]);
        $sibling = Unit::factory()->create(['name' => 'Sibling', 'parent_id' => $parent->id]);

        // The caller's scope covers BOTH children: {parent, ticketUnit, sibling}.
        $manager = $this->ticketManager([$parent], $parent);
        $ticket = $this->createTicketInUnit($manager, $ticketUnit, 'T-2240-SIBLING');
        $memberOfSibling = $this->userInUnit($sibling, 'Sibling', 'Member');

        $token = $this->createApiToken($manager, ['tickets:write']);

        $this->assertNotContains($memberOfSibling->id, $this->assigneeIds($ticket, $token));

        $this->assignTicket($ticket, $manager, $memberOfSibling)
            ->assertForbidden()
            ->assertJson(['message' => 'Assignee is not in an accessible unit.']);

        $this->assertNull($ticket->fresh()->current_assignee_id);
    }

    /**
     * The positive half of the conjunction: an ancestor member can act on the
     * ticket unit (active path), so the picker lists them and `assign()` plus
     * the recipient's own `accept()` both succeed.
     */
    public function test_assign_lists_and_accepts_a_member_of_an_eligible_ancestor(): void
    {
        $root = Unit::factory()->create(['name' => 'Root']);
        $parent = Unit::factory()->create(['name' => 'Parent', 'parent_id' => $root->id]);
        $ticketUnit = Unit::factory()->create(['name' => 'Ticket unit', 'parent_id' => $parent->id]);

        $manager = $this->ticketManager([$root], $root);
        $ticket = $this->createTicketInUnit($manager, $ticketUnit, 'T-2240-ANCESTOR');
        $memberOfParent = $this->userInUnit($parent, 'Parent', 'Member');

        $token = $this->createApiToken($manager, ['tickets:write']);
        $this->assertContains($memberOfParent->id, $this->assigneeIds($ticket, $token));

        $this->assignTicket($ticket, $manager, $memberOfParent)->assertOk();

        $this->apiPost(
            "/api/tickets/{$ticket->id}/accept",
            [],
            $this->createApiToken($memberOfParent, ['tickets:write']),
        )->assertOk()->assertJson(['data' => ['status' => 'accepted']]);
    }

    /**
     * The reverse asymmetry the expert plan called out: a member of the parent
     * can act on the ticket unit, but is outside the CALLER's scope — option A
     * keeps the #205 boundary, so they are neither listed nor accepted.
     */
    public function test_assign_rejects_a_recipient_outside_the_callers_scope_even_when_they_can_act(): void
    {
        $parent = Unit::factory()->create(['name' => 'Parent']);
        $ticketUnit = Unit::factory()->create(['name' => 'Ticket unit', 'parent_id' => $parent->id]);

        $manager = $this->ticketManager([$ticketUnit], $ticketUnit);
        $ticket = $this->createTicketInUnit($manager, $ticketUnit, 'T-2240-REVERSE');
        $memberOfParent = $this->userInUnit($parent, 'Out', 'Side');

        $token = $this->createApiToken($manager, ['tickets:write']);

        $this->assertNotContains($memberOfParent->id, $this->assigneeIds($ticket, $token));

        $this->assignTicket($ticket, $manager, $memberOfParent)
            ->assertForbidden()
            ->assertJson(['message' => 'Assignee is not in an accessible unit.']);

        $this->assertNull($ticket->fresh()->current_assignee_id);
    }

    public function test_assign_still_lists_and_accepts_a_member_of_the_ticket_unit(): void
    {
        $ticketUnit = Unit::factory()->create(['name' => 'Ticket unit']);

        $manager = $this->ticketManager([$ticketUnit], $ticketUnit);
        $ticket = $this->createTicketInUnit($manager, $ticketUnit, 'T-2240-SAME-UNIT');
        $teammate = $this->userInUnit($ticketUnit, 'Same', 'Unit');

        $token = $this->createApiToken($manager, ['tickets:write']);
        $this->assertContains($teammate->id, $this->assigneeIds($ticket, $token));

        $this->assignTicket($ticket, $manager, $teammate)
            ->assertOk()
            ->assertJson(['data' => ['current_assignee_id' => $teammate->id]]);

        $this->assertSame($teammate->id, $ticket->fresh()->current_assignee_id);
    }

    /**
     * `is_active` trap, exact descendantIds() semantics: an inactive
     * intermediate is a valid seed (its own members can act) but cuts every
     * ancestor above it. Both candidates are in the caller's scope on purpose,
     * so only the action half decides.
     */
    public function test_inactive_intermediate_unit_blocks_the_ancestor_above_it(): void
    {
        $root = Unit::factory()->create(['name' => 'Root']);
        $inactive = Unit::factory()->create(['name' => 'Inactive middle', 'parent_id' => $root->id, 'is_active' => false]);
        $ticketUnit = Unit::factory()->create(['name' => 'Ticket unit', 'parent_id' => $inactive->id]);

        $manager = $this->ticketManager([$root, $inactive]);
        $ticket = $this->createTicketInUnit($manager, $ticketUnit, 'T-2240-INACTIVE-MIDDLE');
        $memberOfInactive = $this->userInUnit($inactive, 'Inactive', 'Member');
        $memberOfRoot = $this->userInUnit($root, 'Root', 'Member');

        $token = $this->createApiToken($manager, ['tickets:write']);
        $ids = $this->assigneeIds($ticket, $token);

        $this->assertContains($memberOfInactive->id, $ids);
        $this->assertNotContains($memberOfRoot->id, $ids);

        $this->assignTicket($ticket, $manager, $memberOfInactive)->assertOk();
        $this->assertSame($memberOfInactive->id, $ticket->fresh()->current_assignee_id);

        $this->assignTicket($ticket, $manager, $memberOfRoot)
            ->assertForbidden()
            ->assertJson(['message' => 'Assignee is not in an accessible unit.']);

        $this->assertSame($memberOfInactive->id, $ticket->fresh()->current_assignee_id);
    }

    /**
     * An inactive ticket unit is reachable only by its own members: the active
     * parent does not descend into it, exactly as descendantIds() filters the
     * recursive step.
     */
    public function test_inactive_ticket_unit_only_its_own_members_are_eligible(): void
    {
        $parent = Unit::factory()->create(['name' => 'Parent']);
        $ticketUnit = Unit::factory()->create(['name' => 'Inactive ticket unit', 'parent_id' => $parent->id, 'is_active' => false]);

        $manager = $this->ticketManager([$parent, $ticketUnit]);
        $ticket = $this->createTicketInUnit($manager, $ticketUnit, 'T-2240-INACTIVE-TICKET');
        $memberOfParent = $this->userInUnit($parent, 'Parent', 'Member');
        $memberOfUnit = $this->userInUnit($ticketUnit, 'Own', 'Member');

        $token = $this->createApiToken($manager, ['tickets:write']);
        $ids = $this->assigneeIds($ticket, $token);

        $this->assertContains($memberOfUnit->id, $ids);
        $this->assertNotContains($memberOfParent->id, $ids);

        $this->assignTicket($ticket, $manager, $memberOfParent)
            ->assertForbidden()
            ->assertJson(['message' => 'Assignee is not in an accessible unit.']);

        $this->assignTicket($ticket, $manager, $memberOfUnit)->assertOk();
        $this->assertSame($memberOfUnit->id, $ticket->fresh()->current_assignee_id);
    }

    /**
     * Decision 2: the two halves are evaluated over the assignee's WHOLE
     * membership set, not one shared unit row. The recipient's sibling
     * membership satisfies the caller-scope half; a root membership (outside
     * the caller's scope) supplies the action half.
     */
    public function test_multiple_memberships_satisfy_the_two_conditions_separately(): void
    {
        $root = Unit::factory()->create(['name' => 'Root']);
        $parent = Unit::factory()->create(['name' => 'Parent', 'parent_id' => $root->id]);
        $ticketUnit = Unit::factory()->create(['name' => 'Ticket unit', 'parent_id' => $parent->id]);
        $sibling = Unit::factory()->create(['name' => 'Sibling', 'parent_id' => $parent->id]);

        $manager = $this->ticketManager([$parent], $parent);
        $ticket = $this->createTicketInUnit($manager, $ticketUnit, 'T-2240-MULTI');

        $recipient = $this->userInUnit($sibling, 'Multi', 'Member');
        $recipient->units()->attach($root->id, ['role' => 'staff', 'is_primary' => false]);

        $token = $this->createApiToken($manager, ['tickets:write']);
        $this->assertContains($recipient->id, $this->assigneeIds($ticket, $token));

        $this->assignTicket($ticket, $manager, $recipient)
            ->assertOk()
            ->assertJson(['data' => ['current_assignee_id' => $recipient->id]]);

        $this->assertSame($recipient->id, $ticket->fresh()->current_assignee_id);
    }

    /**
     * The owner-decision lock: the list and the write must agree. Every unit
     * `target-units` offers must be creatable by the SAME token.
     */
    public function test_every_target_unit_id_is_accepted_by_the_store_endpoint(): void
    {
        [, , $token] = $this->userRoleToken();

        $this->receivingUnit(['name' => 'First target']);
        $this->receivingUnit(['name' => 'Second target']);
        Unit::factory()->create(['name' => 'Not a target']);

        $ids = collect($this->apiGet('/api/tickets/target-units', $token)->assertOk()->json('data'))
            ->pluck('id');

        $this->assertNotEmpty($ids);

        foreach ($ids as $id) {
            $this->apiPost('/api/tickets', [
                'subject' => "Compatibility {$id}",
                'content' => 'Body',
                'priority' => 'normal',
                'unit_id' => $id,
            ], $token)->assertCreated();
        }

        $this->assertSame($ids->count(), Ticket::count());
    }

    public function test_all_three_endpoints_require_the_tickets_write_ability(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(
            ['create_ticket', 'manage_unit_tickets'],
        );
        $ticket = $this->createTicketInUnit($user, $unit);

        $readOnly = $this->createApiToken($user, ['tickets:read']);

        $this->apiGet('/api/tickets/meta', $readOnly)->assertForbidden();
        $this->apiGet('/api/tickets/target-units', $readOnly)->assertForbidden();
        $this->apiGet("/api/tickets/{$ticket->id}/assignees", $readOnly)->assertForbidden();
    }
}
