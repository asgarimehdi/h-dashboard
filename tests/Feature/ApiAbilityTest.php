<?php

namespace Tests\Feature;

use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Notification;
use App\Models\Person;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(User::class);

class ApiAbilityTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    /**
     * Create a user with a real Sanctum token bearing specific abilities.
     * Optionally assign Spatie permissions so role_or_permission middleware passes,
     * and/or a Spatie role (issue #1864: root writes need the `admin` role).
     */
    private function createTokenWithAbilities(array $abilities, array $permissions = [], ?string $role = null): string
    {
        $args = [];
        if ($permissions) {
            $args['permissions'] = $permissions;
        }
        if ($role) {
            $args['role'] = $role;
        }
        ['user' => $user] = $this->createUserWithUnit(...$args);

        return $user->createToken('test-token', $abilities)->plainTextToken;
    }

    private function apiGet(string $url, string $token): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->getJson($url);
    }

    private function apiPost(string $url, array $data, string $token): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])->postJson($url, $data);
    }

    private function apiPut(string $url, array $data, string $token): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])->putJson($url, $data);
    }

    private function apiDelete(string $url, string $token): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->deleteJson($url);
    }

    private function flutterAbilities(): array
    {
        return [
            'units:read',
            'hardware:read', 'hardware:write',
            'tickets:read', 'tickets:write',
            'persons:read', 'persons:write',
            'todos:read', 'todos:write',
            'hr:read',
            'notifications:read',
            'gis:read',
            'reports:read',
            'traffic:read',
        ];
    }

    private function createHardwareForUnit(int $unitId, array $data = []): Hardware
    {
        $person = Person::factory()->create(['u_id' => $unitId]);
        $data['n_code'] = $person->n_code;

        return Hardware::factory()->create($data);
    }

    // ──────────────────────────────────────────────
    // Units
    // ──────────────────────────────────────────────

    public function test_units_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['hardware:read']);
        $this->apiGet('/api/units', $token)->assertForbidden();
    }

    public function test_units_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['units:read'], ['organization']);
        $this->apiGet('/api/units', $token)->assertOk();
    }

    public function test_units_write_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['units:read'], ['organization']);
        $this->apiPost('/api/units', ['name' => 'Test'], $token)->assertForbidden();
    }

    public function test_units_write_allowed_with_ability(): void
    {
        // Issue #1864: creating a root is admin-only.
        $this->seed(RoleSeeder::class);

        // Issue #1649: non-root units need an allowed parent, so pin the root
        // type id instead of relying on the sequence.
        DB::table('unit_types')->insert([
            'id' => UnitType::ROOT_ID,
            'name' => 'Test Type',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->resyncSequence('unit_types');
        $token = $this->createTokenWithAbilities(['units:read', 'units:write'], ['organization'], 'admin');
        $this->apiPost('/api/units', [
            'name' => 'Test Unit',
            'unit_type_id' => UnitType::ROOT_ID,
        ], $token)->assertCreated();
    }

    // ──────────────────────────────────────────────
    // Hardware
    // ──────────────────────────────────────────────

    public function test_hardware_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['units:read']);
        $this->apiGet('/api/hardware', $token)->assertForbidden();
    }

    public function test_hardware_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['hardware:read'], ['manage_hardware']);
        $this->apiGet('/api/hardware', $token)->assertOk();
    }

    public function test_hardware_write_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['hardware:read'], ['manage_hardware']);
        $this->apiPost('/api/hardware', ['n_code' => '123', 'pc_name' => 'test'], $token)->assertForbidden();
    }

    public function test_hardware_audit_rollback_denied_with_read_only_token(): void
    {
        ['user' => $user] = $this->createUserWithUnit(permissions: ['manage_hardware']);
        $hardware = $this->createHardwareForUnit($user->units->first()->id);
        $hardware->update(['cpu' => 'Intel i7']);
        $audit = HardwareAudit::where('hardware_id', $hardware->id)
            ->where('action', 'updated')
            ->first();

        $token = $user->createToken('test-token', ['hardware:read'])->plainTextToken;
        $this->apiPost("/api/hardware/{$hardware->id}/audits/{$audit->id}/rollback", ['field' => 'cpu'], $token)->assertForbidden();
    }

    public function test_hardware_audit_rollback_allowed_with_write_ability(): void
    {
        ['user' => $user] = $this->createUserWithUnit(permissions: ['manage_hardware']);
        $hardware = $this->createHardwareForUnit($user->units->first()->id);
        $hardware->update(['cpu' => 'Intel i7']);
        $audit = HardwareAudit::where('hardware_id', $hardware->id)
            ->where('action', 'updated')
            ->first();

        $token = $user->createToken('test-token', ['hardware:read', 'hardware:write'])->plainTextToken;
        $response = $this->apiPost("/api/hardware/{$hardware->id}/audits/{$audit->id}/rollback", ['field' => 'cpu'], $token);
        $this->assertNotEquals(403, $response->getStatusCode());
    }

    public function test_hardware_audit_restore_record_denied_with_read_only_token(): void
    {
        ['user' => $user] = $this->createUserWithUnit(permissions: ['manage_hardware']);
        $hardware = $this->createHardwareForUnit($user->units->first()->id);
        $createdAudit = HardwareAudit::where('hardware_id', $hardware->id)
            ->where('action', 'created')
            ->first();
        $hardware->forceDelete();

        $token = $user->createToken('test-token', ['hardware:read'])->plainTextToken;
        $this->apiPost("/api/hardware/audits/{$createdAudit->id}/restore-record", [], $token)->assertForbidden();
    }

    public function test_hardware_audit_restore_record_allowed_with_write_ability(): void
    {
        ['user' => $user] = $this->createUserWithUnit(permissions: ['manage_hardware']);
        $hardware = $this->createHardwareForUnit($user->units->first()->id);
        $createdAudit = HardwareAudit::where('hardware_id', $hardware->id)
            ->where('action', 'created')
            ->first();
        $hardware->forceDelete();

        $token = $user->createToken('test-token', ['hardware:read', 'hardware:write'])->plainTextToken;
        $response = $this->apiPost("/api/hardware/audits/{$createdAudit->id}/restore-record", [], $token);
        $this->assertNotEquals(403, $response->getStatusCode());
    }

    // ──────────────────────────────────────────────
    // Tickets
    // ──────────────────────────────────────────────

    public function test_tickets_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['hardware:read'], ['view_all_tickets']);
        $this->apiGet('/api/tickets', $token)->assertForbidden();
    }

    public function test_tickets_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['tickets:read'], ['view_all_tickets']);
        $this->apiGet('/api/tickets', $token)->assertOk();
    }

    public function test_tickets_read_denied_without_permission(): void
    {
        $token = $this->createTokenWithAbilities(['tickets:read']);
        $this->apiGet('/api/tickets', $token)->assertForbidden();
    }

    public function test_tickets_write_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['tickets:read'], ['create_ticket']);
        $this->apiPost('/api/tickets', ['title' => 'Test'], $token)->assertForbidden();
    }

    // ──────────────────────────────────────────────
    // Ticket writes do not require tickets:read (issue #895)
    // ──────────────────────────────────────────────

    /**
     * Issue #895: the six ticket write routes and the five comment write routes
     * used to sit INSIDE the outer `ability:tickets:read` group, and nested
     * middleware is AND. The `user` role holds `create_ticket` only, so
     * `getApiTokenAbilities()` minted `tickets:write` WITHOUT `tickets:read`
     * and every write 403'd with "Invalid ability provided." — while the same
     * account worked on the web UI, which gates `tickets/new` on `create_ticket`
     * alone. The writes now have their own group; only the redundant read
     * ability came off, the `permission:*` gates are untouched.
     *
     * This is the exact token shape `POST /api/login` produces, and the suite
     * has never made this assertion.
     */
    public function test_user_role_token_can_create_ticket(): void
    {
        $this->seed(RoleSeeder::class);
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit([], 'user');

        // #1523: the destination must be active and receiving.
        $unit->update(['is_active' => true, 'can_receive_tickets' => true]);
        // #2139: the caller's own unit is rejected; use a different eligible
        // unit — exactly the case a `user`-role token could not discover
        // before `GET /api/tickets/target-units` existed.
        $target = Unit::factory()->create();
        $target->update(['is_active' => true, 'can_receive_tickets' => true]);

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        // Sanity: this role holds create_ticket and nothing that grants tickets:read.
        $this->assertNotContains('tickets:read', $this->getTokenAbilities($token));

        $this->apiPost('/api/tickets', [
            'subject' => 'Created by a user-role token',
            'content' => 'Body',
            'priority' => 'normal',
            'unit_id' => $target->id,
        ], $token)->assertCreated();
    }

    public function test_ticket_read_still_denied_without_tickets_read_ability(): void
    {
        $this->seed(RoleSeeder::class);
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit([], 'user');
        // A real row, so route-model binding resolves and the ability gate —
        // not a 404 from the implicit binding — is what answers.
        $ticket = Ticket::create([
            'ticket_code' => 'T-895-READ',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'Readable only with tickets:read',
            'content' => 'Body',
            'priority' => 'normal',
            'status' => 'created',
        ]);

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        // Lifting the read ability off the write group must not open the read routes.
        $this->apiGet('/api/tickets', $token)->assertForbidden();
        $this->apiGet("/api/tickets/{$ticket->id}", $token)->assertForbidden();
        $this->apiGet("/api/tickets/{$ticket->id}/comments", $token)->assertForbidden();
    }

    /**
     * Lifting `ability:tickets:read` off the write group makes five ticket
     * handlers and one comment handler reachable by a token that previously
     * could not reach them at all. Each of `assign`/`accept`/`complete` and
     * comment-store is `UnitScopedRequest`-based and re-checks the unit
     * itself, so a foreign `unit_id`/ticket must still be rejected — this
     * block pins that, because a request shape that was previously
     * impossible is exactly where a fail-open scope check would hide.
     *
     * `store` is the deliberate exception (#2139): it no longer scope-checks
     * the destination, because ticket forwarding is cross-unit by design
     * (#818) and `target-units` must agree with it. That contract is pinned
     * by `test_ticket_store_allows_foreign_eligible_unit_with_write_only_ability`.
     *
     * The token is minted from `getApiTokenAbilities()` (what login issues) and
     * carries only `tickets:write` — never `tickets:read`.
     *
     * `assign` and `complete` are gated on `manage_unit_tickets`, so the actor
     * is granted it ON PURPOSE: otherwise the permission gate, not the unit
     * scope, would be what answers 403 and the assertion would prove nothing
     * (same reasoning as the #849 block in tests/Feature/UsersManagementTest.php).
     */
    private function createTicketWriterInOwnUnit(array $extraPermissions = []): array
    {
        $this->seed(RoleSeeder::class);
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(
            array_merge(['create_ticket'], $extraPermissions),
            'user'
        );

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $this->assertNotContains('tickets:read', $this->getTokenAbilities($token));

        return ['user' => $user, 'unit' => $unit, 'token' => $token];
    }

    private function createTicketInUnit(int $unitId, array $overrides = []): Ticket
    {
        return Ticket::create(array_merge([
            'ticket_code' => 'T-'.Str::upper(Str::random(8)),
            'user_id' => null,
            'unit_id' => $unitId,
            'subject' => 'Scope probe',
            'content' => 'Body',
            'priority' => 'normal',
            'status' => 'created',
        ], $overrides));
    }

    public function test_ticket_store_allows_foreign_eligible_unit_with_write_only_ability(): void
    {
        ['user' => $user, 'token' => $token] = $this->createTicketWriterInOwnUnit();
        $foreignUnit = Unit::factory()->create();
        // #1523: the foreign unit must be a valid destination.
        $foreignUnit->update(['is_active' => true, 'can_receive_tickets' => true]);

        // #2139: cross-unit referral is intentional (#818); a write-only token
        // that reaches the handler may target any eligible unit. It must still
        // be the eligibility rule — not the ability gate — that decides.
        $this->apiPost('/api/tickets', [
            'subject' => 'Foreign unit',
            'content' => 'Body',
            'priority' => 'normal',
            'unit_id' => $foreignUnit->id,
        ], $token)
            ->assertCreated()
            ->assertJsonPath('data.unit.id', $foreignUnit->id);

        $this->assertDatabaseHas('tickets', ['subject' => 'Foreign unit', 'unit_id' => $foreignUnit->id]);
        $this->assertSame(1, Ticket::count());
        $this->assertNotNull($user->id);
    }

    public function test_ticket_assign_rejects_foreign_unit_with_write_only_ability(): void
    {
        ['token' => $token] = $this->createTicketWriterInOwnUnit(['manage_unit_tickets']);
        $foreignUnit = Unit::factory()->create();
        $ticket = $this->createTicketInUnit($foreignUnit->id);
        ['user' => $assignee] = $this->createUserWithUnit();

        $this->apiPost("/api/tickets/{$ticket->id}/assign", [
            'assignee_id' => $assignee->id,
        ], $token)
            ->assertForbidden()
            ->assertJson(['message' => 'Unit not accessible.']);

        $this->assertNull($ticket->fresh()->current_assignee_id);
    }

    public function test_ticket_accept_rejects_foreign_unit_with_write_only_ability(): void
    {
        ['user' => $user, 'token' => $token] = $this->createTicketWriterInOwnUnit();
        $foreignUnit = Unit::factory()->create();
        $ticket = $this->createTicketInUnit($foreignUnit->id, ['user_id' => $user->id]);

        $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token)
            ->assertForbidden()
            ->assertJson(['message' => 'Unit not accessible.']);

        $this->assertSame('created', $ticket->fresh()->status);
    }

    public function test_ticket_complete_rejects_foreign_unit_with_write_only_ability(): void
    {
        ['user' => $user, 'token' => $token] = $this->createTicketWriterInOwnUnit(['manage_unit_tickets']);
        $foreignUnit = Unit::factory()->create();
        $ticket = $this->createTicketInUnit($foreignUnit->id, [
            'user_id' => $user->id,
            'status' => 'accepted',
            'accepted_at' => now(),
        ]);

        $this->apiPost("/api/tickets/{$ticket->id}/complete", [], $token)
            ->assertForbidden()
            ->assertJson(['message' => 'Unit not accessible.']);

        $this->assertSame('accepted', $ticket->fresh()->status);
    }

    public function test_ticket_reject_rejects_foreign_unit_with_write_only_ability(): void
    {
        ['token' => $token] = $this->createTicketWriterInOwnUnit(['manage_unit_tickets']);
        $foreignUnit = Unit::factory()->create();
        $ticket = $this->createTicketInUnit($foreignUnit->id);

        $this->apiPost("/api/tickets/{$ticket->id}/reject", [], $token)
            ->assertForbidden()
            ->assertJson(['message' => 'Unit not accessible.']);

        $this->assertSame('created', $ticket->fresh()->status);
    }

    public function test_ticket_forward_rejects_foreign_unit_with_write_only_ability(): void
    {
        ['token' => $token] = $this->createTicketWriterInOwnUnit(['manage_unit_tickets']);
        $foreignUnit = Unit::factory()->create();
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);
        $ticket = $this->createTicketInUnit($foreignUnit->id);

        $this->apiPost("/api/tickets/{$ticket->id}/forward", [
            'unit_id' => $target->id,
        ], $token)
            ->assertForbidden()
            ->assertJson(['message' => 'Unit not accessible.']);

        $this->assertSame($foreignUnit->id, $ticket->fresh()->unit_id);
    }

    public function test_ticket_reject_and_forward_denied_without_write_ability(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_unit_tickets'], 'admin');
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);
        $ticket = $this->createTicketInUnit($unit->id);

        $token = $user->createToken('read-only', ['tickets:read'])->plainTextToken;

        $this->apiPost("/api/tickets/{$ticket->id}/reject", [], $token)->assertForbidden();
        $this->apiPost("/api/tickets/{$ticket->id}/forward", ['unit_id' => $target->id], $token)->assertForbidden();

        $fresh = $ticket->fresh();
        $this->assertSame('created', $fresh->status);
        $this->assertSame($unit->id, $fresh->unit_id);
    }

    public function test_ticket_comment_store_rejects_foreign_unit_with_write_only_ability(): void
    {
        ['user' => $user, 'token' => $token] = $this->createTicketWriterInOwnUnit();
        $foreignUnit = Unit::factory()->create();
        $ticket = $this->createTicketInUnit($foreignUnit->id, ['user_id' => $user->id]);

        $this->apiPost("/api/tickets/{$ticket->id}/comments", [
            'body' => 'Should never land',
        ], $token)
            ->assertForbidden()
            ->assertJson(['message' => 'Ticket not accessible.']);

        $this->assertSame(0, TicketComment::count());
    }

    // ──────────────────────────────────────────────
    // Persons
    // ──────────────────────────────────────────────

    public function test_persons_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['hardware:read']);
        $this->apiGet('/api/persons', $token)->assertForbidden();
    }

    public function test_persons_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['persons:read'], ['kargozini']);
        $this->apiGet('/api/persons', $token)->assertOk();
    }

    public function test_persons_write_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['persons:read'], ['manage_personnel']);
        $this->apiPost('/api/persons', ['n_code' => '123'], $token)->assertForbidden();
    }

    // ──────────────────────────────────────────────
    // Todos
    // ──────────────────────────────────────────────

    public function test_todos_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['hardware:read'], ['calendar']);
        $this->apiGet('/api/todos', $token)->assertForbidden();
    }

    public function test_todos_read_allowed_with_todos_read(): void
    {
        $token = $this->createTokenWithAbilities(['todos:read'], ['calendar']);
        $this->apiGet('/api/todos', $token)->assertOk();
    }

    public function test_todos_read_allowed_with_todos_write(): void
    {
        $token = $this->createTokenWithAbilities(['todos:write'], ['calendar']);
        $this->apiGet('/api/todos', $token)->assertOk();
    }

    public function test_todos_read_denied_without_permission(): void
    {
        $token = $this->createTokenWithAbilities(['todos:read']);
        $this->apiGet('/api/todos', $token)->assertForbidden();
    }

    // ──────────────────────────────────────────────
    // Todos writes (Plan 48, issue #837)
    // ──────────────────────────────────────────────

    private function createTodoInOwnUnit(): array
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(permissions: ['calendar']);
        $todo = Todo::factory()->create(['unit_id' => $unit->id]);

        return ['user' => $user, 'unit' => $unit, 'todo' => $todo];
    }

    private function todoPayload(int $unitId): array
    {
        return [
            'title' => 'Ability gated todo',
            'start_at' => '2026-07-15 10:00:00',
            'unit_id' => $unitId,
        ];
    }

    public function test_todos_store_denied_with_read_only_ability(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createTodoInOwnUnit();
        $token = $user->createToken('test-token', ['todos:read'])->plainTextToken;
        $this->apiPost('/api/todos', $this->todoPayload($unit->id), $token)->assertForbidden();
    }

    public function test_todos_update_denied_with_read_only_ability(): void
    {
        ['user' => $user, 'todo' => $todo] = $this->createTodoInOwnUnit();
        $token = $user->createToken('test-token', ['todos:read'])->plainTextToken;
        $this->apiPut("/api/todos/{$todo->id}", ['title' => 'Blocked rename'], $token)->assertForbidden();
    }

    public function test_todos_destroy_denied_with_read_only_ability(): void
    {
        ['user' => $user, 'todo' => $todo] = $this->createTodoInOwnUnit();
        $token = $user->createToken('test-token', ['todos:read'])->plainTextToken;
        $this->apiDelete("/api/todos/{$todo->id}", $token)->assertForbidden();
    }

    public function test_todos_toggle_complete_denied_with_read_only_ability(): void
    {
        ['user' => $user, 'todo' => $todo] = $this->createTodoInOwnUnit();
        $token = $user->createToken('test-token', ['todos:read'])->plainTextToken;
        $this->apiPost("/api/todos/{$todo->id}/toggle-complete", [], $token)->assertForbidden();
    }

    public function test_todos_writes_allowed_with_write_only_ability(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createTodoInOwnUnit();
        $writeToken = $user->createToken('test-token', ['todos:write'])->plainTextToken;

        $store = $this->apiPost('/api/todos', $this->todoPayload($unit->id), $writeToken);
        $store->assertCreated();
        $todoId = $store->json('data.id');
        $this->assertNotNull($todoId);

        $this->apiPut("/api/todos/{$todoId}", ['title' => 'Renamed by writer'], $writeToken)->assertOk();
        $this->apiPost("/api/todos/{$todoId}/toggle-complete", [], $writeToken)->assertOk();
        $this->apiDelete("/api/todos/{$todoId}", $writeToken)->assertOk();
    }

    // ──────────────────────────────────────────────
    // HR
    // ──────────────────────────────────────────────

    public function test_hr_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['hardware:read'], ['view_hr_dashboard']);
        $this->apiGet('/api/hr/stats', $token)->assertForbidden();
    }

    public function test_hr_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['hr:read'], ['view_hr_dashboard']);
        $this->apiGet('/api/hr/stats', $token)->assertOk();
    }

    public function test_hr_read_denied_without_permission(): void
    {
        $token = $this->createTokenWithAbilities(['hr:read']);
        $this->apiGet('/api/hr/stats', $token)->assertForbidden();
    }

    // ──────────────────────────────────────────────
    // Reports
    // ──────────────────────────────────────────────

    public function test_reports_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['hardware:read']);
        $this->apiGet('/api/reports/units', $token)->assertForbidden();
    }

    public function test_reports_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['reports:read'], ['manage_personnel']);
        $this->apiGet('/api/reports/units', $token)->assertOk();
    }

    // ──────────────────────────────────────────────
    // Notifications
    // ──────────────────────────────────────────────

    public function test_notifications_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['hardware:read']);
        $this->apiGet('/api/notifications', $token)->assertForbidden();
    }

    public function test_notifications_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['notifications:read']);
        $this->apiGet('/api/notifications', $token)->assertOk();
    }

    /**
     * Issue #1002: mutations are gated behind their own `notifications:write`
     * ability, so a read-only token keeps its 200s on the two GETs and gets
     * a 403 on both POSTs — the endpoint group stays bifurcated like tickets
     * and persons already are.
     */
    public function test_notifications_read_only_token_denied_on_writes(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'Test',
            'body' => 'Body',
            'is_read' => false,
        ]);

        $token = $user->createToken('test-token', ['notifications:read'])->plainTextToken;

        $this->apiGet('/api/notifications', $token)->assertOk();
        $this->apiGet('/api/notifications/unread-count', $token)->assertOk();
        $this->apiPost("/api/notifications/{$notification->id}/read", [], $token)->assertForbidden();
        $this->apiPost('/api/notifications/read-all', [], $token)->assertForbidden();

        // The security claim is data-shaped: a read-only token must not be able
        // to flip unread-state, so the row stays unread in the database.
        $notification->refresh();
        $this->assertFalse($notification->is_read);
        $this->assertDatabaseHas('notifications', ['id' => $notification->id, 'is_read' => false]);
    }

    public function test_notifications_write_ability_grants_full_access(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'Test',
            'body' => 'Body',
            'is_read' => false,
        ]);

        $token = $user->createToken('test-token', ['notifications:read', 'notifications:write'])->plainTextToken;

        $this->apiGet('/api/notifications', $token)->assertOk();
        $this->apiGet('/api/notifications/unread-count', $token)->assertOk();
        $this->apiPost("/api/notifications/{$notification->id}/read", [], $token)->assertOk();
        $this->apiPost('/api/notifications/read-all', [], $token)->assertOk();
    }

    /**
     * Issue #1002: the mint path must carry both notification abilities for
     * every user so the new POST gate cannot silently 403 standard clients.
     */
    public function test_login_token_mints_notifications_read_and_write(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $abilities = $this->getTokenAbilities($token);

        $this->assertContains('notifications:read', $abilities);
        $this->assertContains('notifications:write', $abilities);
    }

    // ──────────────────────────────────────────────
    // GIS
    // ──────────────────────────────────────────────

    public function test_gis_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['hardware:read'], ['map']);
        $this->apiGet('/api/gis/stats', $token)->assertForbidden();
    }

    public function test_gis_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['gis:read'], ['map']);
        $this->apiGet('/api/gis/stats', $token)->assertOk();
    }

    public function test_gis_read_denied_without_permission(): void
    {
        $token = $this->createTokenWithAbilities(['gis:read']);
        $this->apiGet('/api/gis/stats', $token)->assertForbidden();
    }

    /**
     * Issue #895: `getApiTokenAbilities()` grants `gis:read` on `map|bw`, but the
     * route group asked for `role_or_permission:map` alone, so a `bw`-only
     * holder received an ability no route would accept. The gate now matches the
     * grant — the same `map|bw` the traffic group at routes/api.php:70 already
     * uses and the `AGENTS.md` web-route precedent.
     */
    public function test_bw_permission_can_access_gis_read(): void
    {
        ['user' => $user] = $this->createUserWithUnit(permissions: ['bw']);
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->apiGet('/api/gis/stats', $token)
            ->assertOk()
            ->assertJsonStructure(['units', 'hardware', 'open_tickets'])
            ->assertJsonPath('hardware', null)
            ->assertJsonPath('open_tickets', null);
    }

    /**
     * #1743 / #2469: a `bw`-only account keeps unit geography, loses the data.
     *
     * The GIS group used to be one uniform gate, so `map|bw` alone exposed the
     * hardware inventory and the ticket subjects. The two data routes now
     * require the same permission the app enforces for that data elsewhere
     * (`/api/hardware`, `/api/tickets`), and `/stats` returns null for the two
     * data counts when the caller lacks their permission (#2469). The unit
     * aggregate and the disease layer stay untouched.
     */
    public function test_bw_only_holder_is_forbidden_from_gis_data_endpoints(): void
    {
        ['user' => $user] = $this->createUserWithUnit(permissions: ['bw']);
        $abilities = $user->getApiTokenAbilities();
        $this->assertContains('gis:read', $abilities); // grant unchanged (#895)
        $token = $user->createToken('flutter-app', $abilities)->plainTextToken;

        $this->apiGet('/api/gis/hardware', $token)->assertForbidden();
        $this->apiGet('/api/gis/tickets', $token)->assertForbidden();

        foreach (['units', 'clusters'] as $endpoint) {
            $this->apiGet("/api/gis/{$endpoint}", $token)->assertOk();
        }

        $this->apiGet('/api/gis/stats', $token)
            ->assertOk()
            ->assertJsonStructure(['units', 'hardware', 'open_tickets'])
            ->assertJsonPath('hardware', null)
            ->assertJsonPath('open_tickets', null);

        $this->apiGet('/api/gis/diseases', $token)->assertOk(); // disease routes untouched
    }

    /** #1743 / #2469: a `map`-only account loses the data layers and stats counts too. */
    public function test_map_only_holder_is_forbidden_from_gis_data_endpoints(): void
    {
        $token = $this->createTokenWithAbilities(['gis:read'], ['map']);

        $this->apiGet('/api/gis/hardware', $token)->assertForbidden();
        $this->apiGet('/api/gis/tickets', $token)->assertForbidden();
        $this->apiGet('/api/gis/units', $token)->assertOk();
        $this->apiGet('/api/gis/stats', $token)
            ->assertOk()
            ->assertJsonStructure(['units', 'hardware', 'open_tickets'])
            ->assertJsonPath('hardware', null)
            ->assertJsonPath('open_tickets', null);
    }

    /** #1743: nested middleware is AND — a data permission without `map|bw` is not enough. */
    public function test_manage_hardware_alone_is_not_enough_without_the_gis_gate(): void
    {
        $token = $this->createTokenWithAbilities(['gis:read'], ['manage_hardware']);

        $this->apiGet('/api/gis/hardware', $token)->assertForbidden();
    }

    /**
     * #1743 verdict pin: `/gis/tickets` mirrors `/api/tickets` exactly — the
     * `view_assigned_tickets|view_all_tickets` union, with no extra
     * assignment filter invented for GIS.
     */
    public function test_view_assigned_tickets_holder_may_read_gis_tickets(): void
    {
        $token = $this->createTokenWithAbilities(['gis:read'], ['map', 'view_assigned_tickets']);

        $this->apiGet('/api/gis/tickets', $token)->assertOk();
    }

    // ──────────────────────────────────────────────
    // Traffic
    // ──────────────────────────────────────────────

    public function test_traffic_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['hardware:read']);
        $this->apiGet('/api/zabbix/multi-latest', $token)->assertForbidden();
    }

    public function test_traffic_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['traffic:read'], ['map']);
        // Multi-latest requires item_ids — 422 means ability check passed, validation ran next
        $response = $this->apiGet('/api/zabbix/multi-latest', $token);
        $this->assertContains($response->getStatusCode(), [200, 422]);
    }

    // ──────────────────────────────────────────────
    // Legacy wildcard token
    // ──────────────────────────────────────────────

    public function test_legacy_wildcard_token_has_full_access(): void
    {
        ['user' => $user] = $this->createUserWithUnit(
            permissions: [
                'view_all_tickets', 'create_ticket', 'manage_unit_tickets',
                'calendar', 'view_hr_dashboard', 'map',
                'organization', 'manage_hardware', 'manage_personnel',
            ]
        );
        $token = $user->createToken('legacy', ['*'])->plainTextToken;

        $this->apiGet('/api/units', $token)->assertOk();
        $this->apiGet('/api/hardware', $token)->assertOk();
        $this->apiGet('/api/tickets', $token)->assertOk();
        $this->apiGet('/api/persons', $token)->assertOk();
        $this->apiGet('/api/todos', $token)->assertOk();
        $this->apiGet('/api/hr/stats', $token)->assertOk();
        $this->apiGet('/api/reports/units', $token)->assertOk();
        $this->apiGet('/api/notifications', $token)->assertOk();
        $this->apiGet('/api/gis/stats', $token)->assertOk();
        // Multi-latest requires item_ids — 422 means ability check passed
        $response = $this->apiGet('/api/zabbix/multi-latest', $token);
        $this->assertContains($response->getStatusCode(), [200, 422]);
    }

    // ──────────────────────────────────────────────
    // Full Flutter token smoke pass
    // ──────────────────────────────────────────────

    public function test_flutter_token_full_smoke_pass(): void
    {
        ['user' => $user] = $this->createUserWithUnit(
            permissions: [
                'view_all_tickets', 'create_ticket', 'manage_unit_tickets',
                'calendar', 'view_hr_dashboard', 'map',
                'organization', 'manage_hardware', 'manage_personnel',
            ]
        );
        $token = $user->createToken('flutter', $this->flutterAbilities())->plainTextToken;

        $this->apiGet('/api/units', $token)->assertOk();
        $this->apiGet('/api/hardware', $token)->assertOk();
        $this->apiGet('/api/hardware/stats', $token)->assertOk();
        $this->apiGet('/api/tickets', $token)->assertOk();
        $this->apiGet('/api/persons', $token)->assertOk();
        $this->apiGet('/api/todos', $token)->assertOk();
        $this->apiGet('/api/hr/stats', $token)->assertOk();
        $this->apiGet('/api/hr/org-chart', $token)->assertOk();
        $this->apiGet('/api/reports/units', $token)->assertOk();
        $this->apiGet('/api/notifications', $token)->assertOk();
        $this->apiGet('/api/gis/stats', $token)->assertOk();
        // Multi-latest requires item_ids — 422 means ability check passed
        $response = $this->apiGet('/api/zabbix/multi-latest', $token);
        $this->assertContains($response->getStatusCode(), [200, 422]);
    }

    // ──────────────────────────────────────────────
    // Unauthenticated
    // ──────────────────────────────────────────────

    public function test_unauthenticated_request_returns_401(): void
    {
        $this->getJson('/api/units')->assertUnauthorized();
    }

    // ──────────────────────────────────────────────
    // Token abilities derived from user permissions (Plan 003)
    // ──────────────────────────────────────────────

    /**
     * Get the raw abilities array from a user's login token by hitting /api/login.
     * Returns the token string; decode it to inspect abilities if needed.
     */
    private function loginAndGetToken(string $nCode, string $password = 'password'): string
    {
        $response = $this->postJson('/api/login', [
            'n_code' => $nCode,
            'password' => $password,
        ]);
        $response->assertOk();

        return $response->json('token');
    }

    /**
     * Decode a Sanctum token's abilities by looking up the PersonalAccessToken.
     * This avoids JWT parsing and uses Laravel's token storage directly.
     */
    private function getTokenAbilities(string $token): array
    {
        $plain = PersonalAccessToken::findToken($token);

        return $plain?->abilities ?? [];
    }

    public function test_user_role_token_carries_only_its_own_abilities(): void
    {
        // user role has only 'create_ticket' permission
        ['user' => $user] = $this->createUserWithUnit(permissions: ['create_ticket']);

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $abilities = $this->getTokenAbilities($token);

        $this->assertContains('notifications:read', $abilities);
        $this->assertContains('tickets:write', $abilities); // from create_ticket
        $this->assertNotContains('hardware:read', $abilities);
        $this->assertNotContains('reports:read', $abilities);
        $this->assertNotContains('persons:read', $abilities);
        $this->assertNotContains('units:read', $abilities);
        $this->assertNotContains('todos:read', $abilities);
        $this->assertNotContains('hr:read', $abilities);
        $this->assertNotContains('gis:read', $abilities);
        $this->assertNotContains('traffic:read', $abilities);
    }

    public function test_expert_role_token_includes_tickets_read(): void
    {
        // expert role has create_ticket + view_assigned_tickets
        ['user' => $user] = $this->createUserWithUnit(permissions: ['create_ticket', 'view_assigned_tickets']);

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $abilities = $this->getTokenAbilities($token);

        $this->assertContains('tickets:read', $abilities); // from view_assigned_tickets
        $this->assertContains('tickets:write', $abilities); // from create_ticket
        $this->assertNotContains('hardware:read', $abilities);
        $this->assertNotContains('reports:read', $abilities);
    }

    public function test_unit_manager_role_token_includes_reports_and_units(): void
    {
        // unit_manager has: create_ticket, manage_unit_tickets, view_assigned_tickets, organization, manage_personnel
        ['user' => $user] = $this->createUserWithUnit(
            permissions: ['create_ticket', 'manage_unit_tickets', 'view_assigned_tickets', 'organization', 'manage_personnel']
        );

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $abilities = $this->getTokenAbilities($token);

        $this->assertContains('units:read', $abilities);
        $this->assertContains('units:write', $abilities);
        $this->assertContains('tickets:read', $abilities);
        $this->assertContains('tickets:write', $abilities);
        $this->assertContains('persons:read', $abilities); // from manage_personnel
        $this->assertContains('persons:write', $abilities); // from manage_personnel
        $this->assertContains('reports:read', $abilities); // from manage_personnel
        $this->assertNotContains('hardware:read', $abilities);
        $this->assertNotContains('hr:read', $abilities);
        $this->assertNotContains('gis:read', $abilities);
        $this->assertNotContains('traffic:read', $abilities);
    }

    public function test_admin_role_token_includes_all_abilities(): void
    {
        // admin gets all permissions via RoleSeeder::syncPermissions(Permission::all())
        ['user' => $user] = $this->createUserWithUnit(permissions: [
            'view_all_tickets', 'create_ticket', 'manage_unit_tickets',
            'calendar', 'view_hr_dashboard', 'map',
            'organization', 'manage_hardware', 'manage_personnel',
        ]);

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $abilities = $this->getTokenAbilities($token);

        $expected = [
            'units:read', 'units:write',
            'hardware:read', 'hardware:write',
            'tickets:read', 'tickets:write',
            'persons:read', 'persons:write',
            'todos:read', 'todos:write',
            'hr:read',
            'notifications:read',
            'gis:read',
            'reports:read',
            'traffic:read',
        ];

        foreach ($expected as $ability) {
            $this->assertContains($ability, $abilities, "Missing ability: $ability");
        }
    }

    public function test_kargozini_permission_token_includes_persons_read(): void
    {
        // kargozini permission alone grants persons:read (not write, not reports)
        ['user' => $user] = $this->createUserWithUnit(permissions: ['kargozini']);

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $abilities = $this->getTokenAbilities($token);

        $this->assertContains('persons:read', $abilities);
        $this->assertNotContains('persons:write', $abilities);
        $this->assertNotContains('reports:read', $abilities);
    }

    // ──────────────────────────────────────────────
    // tickets:write is minted from manage_unit_tickets too (#1867)
    // ──────────────────────────────────────────────

    public function test_manage_unit_tickets_only_token_can_update_and_complete(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_unit_tickets']);

        $ticket = $this->createTicketInUnit($unit->id, [
            'current_assignee_id' => $user->id,
            'status' => 'accepted',
            'accepted_at' => now(),
        ]);

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $abilities = $this->getTokenAbilities($token);

        $this->assertContains('tickets:write', $abilities);
        $this->assertNotContains('tickets:read', $abilities);

        // Both routes are gated on permission:manage_unit_tickets.
        $this->apiPut("/api/tickets/{$ticket->id}", [
            'subject' => 'Edited by a unit manager',
        ], $token)
            ->assertOk()
            ->assertJson(['data' => ['subject' => 'Edited by a unit manager']]);

        $this->apiPost("/api/tickets/{$ticket->id}/complete", [], $token)
            ->assertOk()
            ->assertJson(['data' => ['status' => 'completed']]);

        $this->assertSame('completed', $ticket->fresh()->status);
    }

    public function test_token_without_create_or_manage_unit_tickets_still_cannot_complete(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit();

        $ticket = $this->createTicketInUnit($unit->id, [
            'current_assignee_id' => $user->id,
            'status' => 'accepted',
            'accepted_at' => now(),
        ]);

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->assertNotContains('tickets:write', $this->getTokenAbilities($token));

        $this->apiPost("/api/tickets/{$ticket->id}/complete", [], $token)
            ->assertForbidden()
            // Sanctum's CheckAbilities message — proves the ability gate,
            // not some later 403, is what answered.
            ->assertJson(['message' => 'Invalid ability provided.']);

        $this->assertSame('accepted', $ticket->fresh()->status);
    }

    public function test_manage_unit_tickets_only_token_does_not_open_create_or_accept(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_unit_tickets']);
        $unit->update(['is_active' => true, 'can_receive_tickets' => true]);

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $this->assertContains('tickets:write', $this->getTokenAbilities($token));

        // The ability now passes, so this 403 is the permission:create_ticket gate.
        $this->apiPost('/api/tickets', [
            'subject' => 'Must not be created',
            'content' => 'Body',
            'priority' => 'normal',
            'unit_id' => $unit->id,
        ], $token)->assertForbidden();

        $this->assertDatabaseMissing('tickets', ['subject' => 'Must not be created']);

        // accept also stays behind permission:create_ticket.
        $ticket = $this->createTicketInUnit($unit->id, [
            'user_id' => $user->id,
            'current_assignee_id' => $user->id,
            'status' => 'forwarded',
        ]);

        $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token)->assertForbidden();
        $this->assertSame('forwarded', $ticket->fresh()->status);
    }

    // ──────────────────────────────────────────────
    // New Spatie gates on read groups (Plan 003)
    // ──────────────────────────────────────────────

    public function test_user_role_cannot_access_reports_read(): void
    {
        // user role has only create_ticket → no manage_personnel → 403 on /api/reports/*
        ['user' => $user] = $this->createUserWithUnit(permissions: ['create_ticket']);
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->apiGet('/api/reports/units', $token)->assertForbidden();
        $this->apiGet('/api/reports/todos', $token)->assertForbidden();
        $this->apiGet('/api/reports/tickets', $token)->assertForbidden();
    }

    public function test_user_role_cannot_access_hardware_read(): void
    {
        // user role has only create_ticket → no manage_hardware → 403 on /api/hardware
        ['user' => $user] = $this->createUserWithUnit(permissions: ['create_ticket']);
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->apiGet('/api/hardware', $token)->assertForbidden();
        $this->apiGet('/api/hardware/stats', $token)->assertForbidden();
    }

    public function test_user_role_cannot_access_units_read(): void
    {
        // user role has only create_ticket → no organization → 403 on /api/units
        ['user' => $user] = $this->createUserWithUnit(permissions: ['create_ticket']);
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->apiGet('/api/units', $token)->assertForbidden();
    }

    public function test_user_role_cannot_access_zabbix_read(): void
    {
        // user role has only create_ticket → no map|bw → 403 on /api/zabbix/*
        ['user' => $user] = $this->createUserWithUnit(permissions: ['create_ticket']);
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        // Multi-latest requires item_ids — 422 means gate passed, validation ran next
        $response = $this->apiGet('/api/zabbix/multi-latest', $token);
        $this->assertEquals(403, $response->getStatusCode());

        $this->apiGet('/api/zabbix/traffic', $token)->assertForbidden();
    }

    public function test_user_role_cannot_access_persons_read(): void
    {
        // user role has only create_ticket → no kargozini|manage_personnel → 403 on /api/persons
        ['user' => $user] = $this->createUserWithUnit(permissions: ['create_ticket']);
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->apiGet('/api/persons', $token)->assertForbidden();
    }

    public function test_kargozini_permission_can_access_persons_read(): void
    {
        // kargozini permission grants persons:read + the Spatie gate kargozini|manage_personnel
        ['user' => $user] = $this->createUserWithUnit(permissions: ['kargozini']);
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->apiGet('/api/persons', $token)->assertOk();
    }

    public function test_map_permission_can_access_zabbix_read(): void
    {
        // map permission grants traffic:read + gis:read + the Spatie gate map|bw
        ['user' => $user] = $this->createUserWithUnit(permissions: ['map']);
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        // Multi-latest requires item_ids — 422 means gate passed, validation ran next
        $response = $this->apiGet('/api/zabbix/multi-latest', $token);
        $this->assertContains($response->getStatusCode(), [200, 422]);

        // Traffic endpoint also requires item_ids — 422 means gate passed
        $response = $this->apiGet('/api/zabbix/traffic', $token);
        $this->assertContains($response->getStatusCode(), [200, 422]);
        $this->apiGet('/api/gis/stats', $token)->assertOk();
    }

    public function test_bw_permission_can_access_zabbix_read(): void
    {
        // bw permission also grants map|bw gate
        ['user' => $user] = $this->createUserWithUnit(permissions: ['bw']);
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $response = $this->apiGet('/api/zabbix/multi-latest', $token);
        $this->assertContains($response->getStatusCode(), [200, 422]);

        $response = $this->apiGet('/api/zabbix/traffic', $token);
        $this->assertContains($response->getStatusCode(), [200, 422]);
    }
}
