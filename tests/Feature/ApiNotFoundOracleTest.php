<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\HardwareAuditController;
use App\Http\Controllers\Api\HardwareController;
use App\Http\Controllers\Api\HrStatsController;
use App\Http\Controllers\Api\OrgChartController;
use App\Http\Controllers\Api\PersonController;
use App\Http\Controllers\Api\TicketCommentController;
use App\Http\Controllers\Api\TicketController;
use App\Http\Controllers\Api\TodoController;
use App\Http\Controllers\Api\UnitController;
use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Testing\TestResponse;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2287: API 404 must not be a record-existence oracle.
 *
 * An out-of-scope READ answered 404 with a resource-specific message
 * ("Unit not accessible.", "Ticket not accessible.", ...) while a missing
 * record answered 404 "Not Found", letting a caller tell the two apart.
 * Every API 404 now carries the identical generic body, in debug too.
 */
covers(
    UnitController::class,
    TicketController::class,
    TicketCommentController::class,
    PersonController::class,
    TodoController::class,
    HardwareController::class,
    HardwareAuditController::class,
    OrgChartController::class,
    HrStatsController::class,
);

class ApiNotFoundOracleTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Session::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    /**
     * @return array{0: User, 1: string}
     */
    private function caller(array $permissions, array $abilities): array
    {
        ['user' => $user] = $this->createUserWithUnit($permissions);

        return [$user, $this->createApiToken($user, $abilities)];
    }

    private function ticketIn(int $unitId, ?int $userId = null): Ticket
    {
        return Ticket::create([
            'ticket_code' => 'T-'.fake()->unique()->numerify('######'),
            'user_id' => $userId,
            'unit_id' => $unitId,
            'subject' => 'Scope probe',
            'content' => 'Body',
            'priority' => 'normal',
            'status' => 'created',
        ]);
    }

    /**
     * Pin both the status and the exact body: out-of-scope and missing must
     * be byte-for-byte the same generic 404.
     */
    private function assertSameGenericNotFound(TestResponse $outOfScope, TestResponse $missing): void
    {
        $outOfScope->assertNotFound();
        $missing->assertNotFound();

        $outOfScope->assertExactJson(['message' => 'Not Found']);
        $missing->assertExactJson(['message' => 'Not Found']);

        $this->assertSame($missing->json(), $outOfScope->json());
    }

    public function test_unit_show_out_of_scope_is_indistinguishable_from_missing(): void
    {
        [, $token] = $this->caller(['organization'], ['units:read']);
        $foreignUnit = Unit::factory()->create();

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/units/{$foreignUnit->id}", $token),
            $this->apiGet('/api/units/999999', $token),
        );
    }

    public function test_ticket_reads_out_of_scope_are_indistinguishable_from_missing(): void
    {
        [, $token] = $this->caller(
            ['view_all_tickets', 'manage_unit_tickets'],
            ['tickets:read', 'tickets:write'],
        );
        $foreignUnit = Unit::factory()->create();
        $foreignTicket = $this->ticketIn($foreignUnit->id);

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/tickets/{$foreignTicket->id}", $token),
            $this->apiGet('/api/tickets/999999', $token),
        );

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/tickets/{$foreignTicket->id}/assignees", $token),
            $this->apiGet('/api/tickets/999999/assignees', $token),
        );
    }

    public function test_ticket_comment_reads_out_of_scope_are_indistinguishable_from_missing(): void
    {
        ['user' => $user, 'unit' => $ownUnit] = $this->createUserWithUnit(['view_all_tickets']);
        $token = $this->createApiToken($user, ['tickets:read']);

        $foreignUnit = Unit::factory()->create();
        $foreignTicket = $this->ticketIn($foreignUnit->id);
        $foreignComment = TicketComment::create([
            'ticket_id' => $foreignTicket->id,
            'user_id' => $user->id,
            'body' => 'Hidden comment',
        ]);

        $ownTicket = $this->ticketIn($ownUnit->id, $user->id);

        // List on a foreign ticket vs a missing ticket.
        $this->assertSameGenericNotFound(
            $this->apiGet("/api/tickets/{$foreignTicket->id}/comments", $token),
            $this->apiGet('/api/tickets/999999/comments', $token),
        );

        // Show a foreign comment vs a missing comment id.
        $this->assertSameGenericNotFound(
            $this->apiGet("/api/tickets/{$foreignTicket->id}/comments/{$foreignComment->id}", $token),
            $this->apiGet("/api/tickets/{$foreignTicket->id}/comments/999999", $token),
        );

        // Reactions on a foreign comment vs a missing comment id.
        $this->assertSameGenericNotFound(
            $this->apiGet("/api/tickets/{$foreignTicket->id}/comments/{$foreignComment->id}/reactions", $token),
            $this->apiGet("/api/tickets/{$foreignTicket->id}/comments/999999/reactions", $token),
        );

        // A comment that belongs to a different ticket (addressable ticket,
        // unaddressable comment) follows the same generic 404.
        $this->assertSameGenericNotFound(
            $this->apiGet("/api/tickets/{$ownTicket->id}/comments/{$foreignComment->id}", $token),
            $this->apiGet("/api/tickets/{$ownTicket->id}/comments/999999", $token),
        );
    }

    public function test_person_show_out_of_scope_is_indistinguishable_from_missing(): void
    {
        [, $token] = $this->caller(['manage_personnel'], ['persons:read']);
        $foreignUnit = Unit::factory()->create();
        $foreignPerson = Person::factory()->create(['u_id' => $foreignUnit->id]);

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/persons/{$foreignPerson->n_code}", $token),
            $this->apiGet('/api/persons/9999999999', $token),
        );
    }

    public function test_todo_show_out_of_scope_is_indistinguishable_from_missing(): void
    {
        [, $token] = $this->caller(['calendar'], ['todos:read']);
        $foreignUnit = Unit::factory()->create();
        $foreignTodo = Todo::factory()->create(['unit_id' => $foreignUnit->id]);

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/todos/{$foreignTodo->id}", $token),
            $this->apiGet('/api/todos/999999', $token),
        );
    }

    public function test_hardware_reads_out_of_scope_are_indistinguishable_from_missing(): void
    {
        ['user' => $user, 'unit' => $ownUnit] = $this->createUserWithUnit(['manage_hardware']);
        $token = $this->createApiToken($user, ['hardware:read']);

        $foreignUnit = Unit::factory()->create();
        $foreignPerson = Person::factory()->create(['u_id' => $foreignUnit->id]);
        $foreignHardware = Hardware::create([
            'n_code' => $foreignPerson->n_code,
            'pc_name' => 'FOREIGN-PC',
        ]);

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/hardware/{$foreignHardware->id}", $token),
            $this->apiGet('/api/hardware/999999', $token),
        );

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/hardware/{$foreignHardware->id}/audits", $token),
            $this->apiGet('/api/hardware/999999/audits', $token),
        );

        // Audit mismatch: the hardware is in scope, the audit belongs to
        // another hardware.
        $ownPerson = Person::factory()->create(['u_id' => $ownUnit->id]);
        $ownHardware = Hardware::create([
            'n_code' => $ownPerson->n_code,
            'pc_name' => 'OWN-PC',
        ]);
        $otherHardware = Hardware::create([
            'n_code' => $ownPerson->n_code,
            'pc_name' => 'OTHER-OWN-PC',
        ]);
        $otherAudit = HardwareAudit::create([
            'hardware_id' => $otherHardware->id,
            'user_id' => $user->id,
            'action' => 'created',
            'changes' => [],
            'source' => 'web',
        ]);

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/hardware/{$ownHardware->id}/audits/{$otherAudit->id}", $token),
            $this->apiGet("/api/hardware/{$ownHardware->id}/audits/999999", $token),
        );
    }

    public function test_hr_reads_out_of_scope_are_indistinguishable_from_missing(): void
    {
        [, $token] = $this->caller(['view_hr_dashboard'], ['hr:read']);
        $foreignUnit = Unit::factory()->create();
        $foreignPerson = Person::factory()->create(['u_id' => $foreignUnit->id]);

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/hr/org-chart/subtree/{$foreignUnit->id}", $token),
            $this->apiGet('/api/hr/org-chart/subtree/999999', $token),
        );

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/hr/personnel/{$foreignPerson->n_code}", $token),
            $this->apiGet('/api/hr/personnel/9999999999', $token),
        );
    }

    /**
     * #2287 follow-up: write-path race branches that re-check the row under a
     * lock must answer the same generic 404 as a missing record. Simulate the
     * race deterministically by removing the bound row right after the route
     * model binding SELECT, before the controller's locked re-read.
     */
    public function test_comment_update_locked_missing_branch_answers_generic_404(): void
    {
        $this->assertCommentWriteRaceAnswersGeneric404(
            method: 'PUT',
            pathSuffix: '',
            payload: ['body' => 'Edited after delete'],
            deleteRow: static function (TicketComment $comment): void {
                DB::table('ticket_comments')->where('id', $comment->id)->update(['deleted_at' => now()]);
            },
        );
    }

    public function test_comment_react_locked_missing_branch_answers_generic_404(): void
    {
        $this->assertCommentWriteRaceAnswersGeneric404(
            method: 'POST',
            pathSuffix: '/react',
            payload: ['reaction' => 'heart'],
            deleteRow: static function (TicketComment $comment): void {
                DB::table('ticket_comments')->where('id', $comment->id)->update(['deleted_at' => now()]);
            },
        );
    }

    public function test_comment_unreact_locked_missing_branch_answers_generic_404(): void
    {
        $this->assertCommentWriteRaceAnswersGeneric404(
            method: 'DELETE',
            pathSuffix: '/react',
            payload: ['reaction' => 'heart'],
            deleteRow: static function (TicketComment $comment): void {
                DB::table('ticket_comments')->where('id', $comment->id)->update(['deleted_at' => now()]);
            },
        );
    }

    public function test_hardware_update_missing_after_lock_answers_generic_404(): void
    {
        ['user' => $user, 'unit' => $ownUnit] = $this->createUserWithUnit(['manage_hardware']);
        $token = $this->createApiToken($user, ['hardware:read', 'hardware:write']);
        $person = Person::factory()->create(['u_id' => $ownUnit->id]);
        $hardware = Hardware::create([
            'n_code' => $person->n_code,
            'pc_name' => 'RACE-GONE',
        ]);

        $deleted = false;
        DB::listen(function ($query) use (&$deleted, $hardware): void {
            if ($deleted) {
                return;
            }

            $sql = strtolower(ltrim($query->sql));
            if (! str_starts_with($sql, 'select') || ! str_contains($sql, 'from "hardwares"')) {
                return;
            }

            $deleted = true;
            DB::table('hardwares')->where('id', $hardware->id)->delete();
        });

        $this->apiPut("/api/hardware/{$hardware->id}", ['pc_name' => 'SHOULD-NOT-SAVE'], $token)
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not Found']);

        $this->assertTrue($deleted);
        $this->assertDatabaseMissing('hardwares', ['id' => $hardware->id]);
    }

    private function assertCommentWriteRaceAnswersGeneric404(
        string $method,
        string $pathSuffix,
        array $payload,
        \Closure $deleteRow,
    ): void {
        ['user' => $user, 'unit' => $ownUnit] = $this->createUserWithUnit([
            'create_ticket',
            'manage_unit_tickets',
            'view_all_tickets',
        ]);
        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);

        $ticket = $this->ticketIn($ownUnit->id, $user->id);
        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'Before race',
        ]);

        $deleted = false;
        DB::listen(function ($query) use (&$deleted, $comment, $deleteRow): void {
            if ($deleted) {
                return;
            }

            $sql = strtolower(ltrim($query->sql));
            if (! str_starts_with($sql, 'select') || ! str_contains($sql, 'from "ticket_comments"')) {
                return;
            }

            $deleted = true;
            $deleteRow($comment);
        });

        $url = "/api/tickets/{$ticket->id}/comments/{$comment->id}{$pathSuffix}";

        $this->forgetGuards();

        $response = match ($method) {
            'PUT' => $this->apiPut($url, $payload, $token),
            'POST' => $this->apiPost($url, $payload, $token),
            'DELETE' => $this->withHeaders([
                'Authorization' => 'Bearer '.$token,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])->deleteJson($url, $payload),
            default => $this->fail("Unsupported method {$method}."),
        };

        $response->assertNotFound()
            ->assertExactJson(['message' => 'Not Found']);

        $this->assertTrue($deleted);
        $this->assertDatabaseHas('ticket_comments', [
            'id' => $comment->id,
            'body' => 'Before race',
        ]);
    }

    /**
     * Debug mode must not re-open the oracle: previously the API 404 handler
     * returned the exception message plus class in debug, and abort(404, ...)
     * call sites passed resource-specific messages.
     */
    public function test_api_404_stays_generic_in_debug_mode(): void
    {
        config(['app.debug' => true]);

        ['user' => $user] = $this->createUserWithUnit(['organization', 'manage_hardware']);
        $unitsToken = $this->createApiToken($user, ['units:read']);
        $hardwareToken = $this->createApiToken($user, ['hardware:read']);

        $foreignUnit = Unit::factory()->create();
        $foreignPerson = Person::factory()->create(['u_id' => $foreignUnit->id]);
        $foreignHardware = Hardware::create([
            'n_code' => $foreignPerson->n_code,
            'pc_name' => 'DEBUG-FOREIGN-PC',
        ]);

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/units/{$foreignUnit->id}", $unitsToken),
            $this->apiGet('/api/units/999999', $unitsToken),
        );

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/hardware/{$foreignHardware->id}", $hardwareToken),
            $this->apiGet('/api/hardware/999999', $hardwareToken),
        );
    }
}
