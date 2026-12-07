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

    private function userInUnit(Unit $unit, string $firstName = 'Ali', string $lastName = 'Rezaei'): User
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
