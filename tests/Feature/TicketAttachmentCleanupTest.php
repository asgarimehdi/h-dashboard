<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Attachment;
use App\Models\Ticket;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #880 — deleting a ticket cascaded its `attachments` ROWS but never
 * deleted the files they pointed at, so every deleted ticket left a permanent,
 * publicly-served orphan under `storage/app/public/attachments/`.
 *
 * The FK cascade happens in the database, AFTER Eloquent's model events have
 * run, so a hook on `Attachment` never fires on this path — the paths must be
 * collected in `Ticket::deleting`, while the rows are still readable.
 *
 * Issue #1421 adds the complementary model-level invariant: a DIRECT
 * `$attachment->delete()` takes its file with it.
 *
 * Issue #1970 — the disk write is deferred with `DB::afterCommit`, so a delete
 * that is rolled back (API `atomicDelete()` logs the activity row after the
 * delete) keeps both its rows and its files.
 */
#[CoversNothing]
class TicketAttachmentCleanupTest extends TestCase
{
    use InteractsWithApiTokens;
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

    /**
     * Store a real file on the `local` disk and return its `file_path`.
     */
    private function storeAttachmentFile(string $name): string
    {
        Storage::disk('local')->put($path = "attachments/{$name}", 'pdf-bytes');

        return $path;
    }

    private function createTicketWithAttachment(string $name = 'report.pdf'): array
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');

        $ticket = Ticket::create([
            'ticket_code' => 'T-880-'.$name,
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'تیکت با پیوست ۸۸۰',
            'content' => 'متن',
            'priority' => 'normal',
            'status' => 'created',
        ]);

        $path = $this->storeAttachmentFile($name);

        $attachment = Attachment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'file_path' => $path,
            'file_name' => $name,
            'file_size' => 9,
        ]);

        return [$user, $ticket, $attachment, $path];
    }

    public function test_deleting_a_ticket_deletes_its_attachment_files(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        [, $ticket, $attachment, $path] = $this->createTicketWithAttachment();

        Storage::disk('local')->assertExists($path);

        // Delete through the real API surface (`DELETE /api/tickets/{ticket}`),
        // the only ticket-delete route in the codebase.
        $user = User::find($ticket->user_id);
        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);

        $response = $this->apiDelete("/api/tickets/{$ticket->id}", $token);

        $response->assertStatus(200);

        // The file must be gone, not just its row.
        Storage::disk('local')->assertMissing($path);
        // Issue #1276 — nothing may be left on the public disk either.
        $this->assertSame([], Storage::disk('public')->allFiles('attachments'));
        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
    }

    public function test_deleting_a_ticket_removes_every_attachment_not_only_the_first(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        [, $ticket] = $this->createTicketWithAttachment('one.pdf');

        $second = $this->storeAttachmentFile('two.pdf');
        $third = $this->storeAttachmentFile('three.pdf');

        Attachment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $ticket->user_id,
            'file_path' => $second,
            'file_name' => 'two.pdf',
            'file_size' => 9,
        ]);
        Attachment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $ticket->user_id,
            'file_path' => $third,
            'file_name' => 'three.pdf',
            'file_size' => 9,
        ]);

        $user = User::find($ticket->user_id);
        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);

        $this->apiDelete("/api/tickets/{$ticket->id}", $token)->assertStatus(200);

        Storage::disk('local')->assertMissing('attachments/one.pdf');
        Storage::disk('local')->assertMissing($second);
        Storage::disk('local')->assertMissing($third);
        $this->assertDatabaseMissing('attachments', ['ticket_id' => $ticket->id]);
    }

    public function test_deleting_a_ticket_without_attachments_still_succeeds(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');

        $ticket = Ticket::create([
            'ticket_code' => 'T-880-BARE',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'بدون پیوست',
            'content' => 'متن',
            'priority' => 'normal',
            'status' => 'created',
        ]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);

        $this->apiDelete("/api/tickets/{$ticket->id}", $token)->assertStatus(200);

        $this->assertDatabaseMissing('tickets', ['id' => $ticket->id]);
    }

    public function test_a_missing_file_on_disk_does_not_block_the_delete(): void
    {
        // `config/filesystems.php` sets `throw => false` on the local disk, so
        // a row whose file was already removed by hand must still delete.
        Storage::fake('local');
        Storage::fake('public');

        [, $ticket, $attachment] = $this->createTicketWithAttachment('vanished.pdf');
        Storage::disk('local')->delete('attachments/vanished.pdf');

        $user = User::find($ticket->user_id);
        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);

        $this->apiDelete("/api/tickets/{$ticket->id}", $token)->assertStatus(200);

        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
    }

    public function test_deleting_one_ticket_leaves_another_tickets_file_alone(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        // One actor and ONE unit for both tickets: a second
        // `createUserWithUnit()` would move `current_unit_id` and the first
        // user's own ticket would fall out of their unit scope (403), which
        // tests the API gate instead of the file cleanup.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit([
            'create_ticket', 'view_assigned_tickets', 'view_all_tickets', 'manage_unit_tickets',
        ], 'admin');

        $first = Ticket::create([
            'ticket_code' => 'T-880-FIRST',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'تیکت اول',
            'content' => 'متن',
            'priority' => 'normal',
            'status' => 'created',
        ]);
        $secondTicket = Ticket::create([
            'ticket_code' => 'T-880-SECOND',
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'تیکت دوم',
            'content' => 'متن',
            'priority' => 'normal',
            'status' => 'created',
        ]);

        $firstPath = $this->storeAttachmentFile('first.pdf');
        $kept = $this->storeAttachmentFile('kept.pdf');

        Attachment::create([
            'ticket_id' => $first->id,
            'user_id' => $user->id,
            'file_path' => $firstPath,
            'file_name' => 'first.pdf',
            'file_size' => 9,
        ]);
        Attachment::create([
            'ticket_id' => $secondTicket->id,
            'user_id' => $user->id,
            'file_path' => $kept,
            'file_name' => 'kept.pdf',
            'file_size' => 9,
        ]);

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);

        $this->apiDelete("/api/tickets/{$first->id}", $token)->assertStatus(200);

        Storage::disk('local')->assertMissing($firstPath);
        Storage::disk('local')->assertExists($kept);
        $this->assertDatabaseHas('attachments', ['file_path' => $kept]);
    }

    public function test_deleting_an_attachment_row_deletes_its_file(): void
    {
        Storage::fake('local');

        [, $ticket, $attachment, $path] = $this->createTicketWithAttachment('direct.pdf');

        Storage::disk('local')->assertExists($path);

        $attachment->delete();

        Storage::disk('local')->assertMissing($path);
        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
        $this->assertDatabaseHas('tickets', ['id' => $ticket->id]);
    }

    public function test_deleting_an_attachment_row_with_a_missing_file_still_succeeds(): void
    {
        Storage::fake('local');

        [, , $attachment, $path] = $this->createTicketWithAttachment('gone.pdf');
        Storage::disk('local')->delete($path);

        $attachment->delete();

        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
    }

    public function test_a_file_path_with_traversal_segments_is_not_deleted(): void
    {
        Storage::fake('local');

        [, , $attachment] = $this->createTicketWithAttachment('report.pdf');

        // The real bytes are at attachments/report.pdf; this path normalises to
        // that file, but the guard must refuse it exactly like the download
        // controller does.
        $attachment->update(['file_path' => 'attachments/../attachments/report.pdf']);

        $attachment->delete();

        Storage::disk('local')->assertExists('attachments/report.pdf');
        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
    }

    public function test_a_ticket_delete_with_a_traversal_path_keeps_the_real_file(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        [, $ticket, $attachment] = $this->createTicketWithAttachment('report.pdf');

        $attachment->update(['file_path' => 'attachments/../attachments/report.pdf']);

        $user = User::find($ticket->user_id);
        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);

        $this->apiDelete("/api/tickets/{$ticket->id}", $token)->assertStatus(200);

        // The ticket path used to delete the raw path — which the OS resolves
        // to the real file. It now shares AttachmentFiles' guard (#1776), so a
        // `..` segment must delete nothing.
        Storage::disk('local')->assertExists('attachments/report.pdf');
        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
    }

    /**
     * Issue #1970 — the disk write must not happen before the delete commits.
     *
     * `atomicDelete()` keeps working inside its transaction after
     * `$ticket->delete()` (the activity-log row), so a failure there rolls the
     * rows back while the files would already be gone.
     */
    public function test_a_rolled_back_api_ticket_delete_keeps_the_attachment_file(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        [$user, $ticket, $attachment, $path] = $this->createTicketWithAttachment('api-rollback.pdf');

        $token = $this->createApiToken($user, ['tickets:read', 'tickets:write']);

        // Inject the failure through a model event, never a raw SQL error: the
        // harness wraps each test in a transaction, so a poisoned connection
        // would leak into later tests (see TicketsInboxAttachmentAtomicityTest).
        $event = 'eloquent.creating: '.ActivityLog::class;
        Event::listen($event, function (): void {
            throw new \RuntimeException('activity log failed');
        });

        try {
            $this->apiDelete("/api/tickets/{$ticket->id}", $token)->assertStatus(500);
        } finally {
            // `ActivityLog::flushEventListeners()` is NOT an option: it would
            // also drop AppServiceProvider's cache-invalidating `created`
            // listener for every later test.
            Event::forget($event);
        }

        $this->assertDatabaseHas('tickets', ['id' => $ticket->id]);
        $this->assertDatabaseHas('attachments', ['id' => $attachment->id]);
        $this->assertDatabaseMissing('activity_logs', ['type' => 'deleted', 'subject_id' => $ticket->id]);
        Storage::disk('local')->assertExists($path);
    }

    public function test_a_committed_ticket_delete_removes_the_file_only_after_commit(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        [, $ticket, $attachment, $path] = $this->createTicketWithAttachment('commit.pdf');

        DB::transaction(function () use ($ticket, $path): void {
            $ticket->delete();

            $this->assertDatabaseMissing('tickets', ['id' => $ticket->id]);
            // Still inside the transaction: the disk write is deferred.
            Storage::disk('local')->assertExists($path);
        });

        $this->assertDatabaseMissing('tickets', ['id' => $ticket->id]);
        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_a_rolled_back_direct_attachment_delete_keeps_the_file(): void
    {
        Storage::fake('local');

        [, , $attachment, $path] = $this->createTicketWithAttachment('direct-rollback.pdf');

        try {
            DB::transaction(function () use ($attachment, $path): void {
                $attachment->delete();

                $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
                // Still inside the transaction: the disk write is deferred.
                Storage::disk('local')->assertExists($path);

                throw new \RuntimeException('rollback');
            });

            $this->fail('The transaction should have rolled back.');
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertDatabaseHas('attachments', ['id' => $attachment->id]);
        Storage::disk('local')->assertExists($path);
    }
}
