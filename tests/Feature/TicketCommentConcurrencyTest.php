<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\TestCase;

/**
 * #2305 (audit #2266 F-11): ticket comment writes used to check the row and
 * then write in a separate step. A reply could slip in under a parent that was
 * soft-deleted concurrently (an orphan no list can reach), and an update or a
 * reaction could report success on a comment soft-deleted in the same window.
 *
 * The class opts out of RefreshDatabase's wrapping transaction: the competing
 * transaction is a real second database session, so it must see committed rows.
 * The deleter holds its soft-delete open until it observes the request blocked
 * on the ticket_comments row lock, which makes the interleaving deterministic.
 */
class TicketCommentConcurrencyTest extends TestCase
{
    use InteractsWithApiTokens;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    protected function setUp(): void
    {
        parent::setUp();
        // #2411: legacy suite exercises the Tickets-enabled surface.
        config(['features.tickets' => true]);
    }

    /**
     * @return array{
     *   user: User,
     *   person: Person,
     *   unit: Unit,
     *   ticket: Ticket,
     *   comment: TicketComment,
     *   token: string,
     *   permissionIds: list<int>,
     *   emptyLookupTables: list<string>
     * }
     */
    private function createFixture(): array
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $permissionIds = [];

        foreach (['create_ticket', 'manage_unit_tickets', 'view_assigned_tickets'] as $name) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);

            if ($permission->wasRecentlyCreated) {
                $permissionIds[] = (int) $permission->id;
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $unit = Unit::factory()->create();
        $person = Person::factory()->create(['u_id' => $unit->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->givePermissionTo(['create_ticket', 'manage_unit_tickets', 'view_assigned_tickets']);
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);
        Session::put('current_unit_id', $unit->id);

        $ticket = Ticket::create([
            'ticket_code' => 'TC-'.Str::upper(Str::random(10)),
            'subject' => 'Ticket comment race',
            'content' => 'Race fixture',
            'unit_id' => $unit->id,
            'user_id' => $user->id,
        ]);

        $comment = TicketComment::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'body' => 'والد',
        ]);

        $token = $this->createApiToken($user, ['tickets:write']);

        return [
            'user' => $user,
            'person' => $person,
            'unit' => $unit,
            'ticket' => $ticket,
            'comment' => $comment,
            'token' => $token,
            'permissionIds' => $permissionIds,
            'emptyLookupTables' => $emptyLookupTables,
        ];
    }

    /**
     * Open a second session that soft-deletes the comment subtree and keeps
     * the transaction open until the competing request blocks on the row lock,
     * then commits. Without a lock in the write path, the request slips past
     * its earlier read and completes after the delete commits.
     */
    private function startDeleter(int $commentId): InvokedProcess
    {
        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$id = (int) $argv[2];

Illuminate\Support\Facades\DB::transaction(function () use ($id): void {
    App\Models\TicketComment::withTrashed()->findOrFail($id)->deleteWithReplies();

    fwrite(STDOUT, "locked\n");
    fflush(STDOUT);

    $deadline = microtime(true) + 3;

    while (microtime(true) < $deadline) {
        $blocked = Illuminate\Support\Facades\DB::selectOne(
            "SELECT count(*) AS c FROM pg_stat_activity
             WHERE datname = current_database()
               AND pid <> pg_backend_pid()
               AND wait_event_type = 'Lock'
               AND query ILIKE '%ticket_comment%'"
        );

        if ((int) ($blocked->c ?? 0) > 0) {
            break;
        }

        usleep(20_000);
    }
});
PHP;

        $connection = config('database.connections.pgsql');

        $process = ProcessFacade::env([
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => $connection['database'],
            'DB_USERNAME' => $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
        ])
            ->path(base_path())
            ->timeout(30)
            ->start([PHP_BINARY, '-r', $code, base_path(), (string) $commentId]);

        $deadline = microtime(true) + 3;

        while (microtime(true) < $deadline && ! str_contains($process->output(), 'locked')) {
            if (! $process->running()) {
                break;
            }

            usleep(20_000);
        }

        $this->assertStringContainsString(
            'locked',
            $process->output(),
            'The competing deleter failed: '.$process->errorOutput(),
        );

        return $process;
    }

    public function test_api_reply_is_rejected_when_parent_is_soft_deleted_concurrently(): void
    {
        $fixture = $this->createFixture();
        $deleter = null;

        try {
            $deleter = $this->startDeleter($fixture['comment']->id);

            $response = $this->apiPost(
                "/api/tickets/{$fixture['ticket']->id}/comments",
                ['body' => 'پاسخ هم‌زمان', 'parent_id' => $fixture['comment']->id],
                $fixture['token'],
            );

            $this->assertSame(0, $deleter->wait()->exitCode(), 'The deleter failed: '.$deleter->errorOutput());

            $response->assertStatus(422);
            $this->assertDatabaseMissing('ticket_comments', ['body' => 'پاسخ هم‌زمان']);
        } finally {
            $deleter?->stop(1);
            $this->cleanUp($fixture);
        }
    }

    public function test_livewire_reply_is_rejected_when_parent_is_soft_deleted_concurrently(): void
    {
        $fixture = $this->createFixture();
        $deleter = null;

        try {
            $this->actingAs($fixture['user']);
            $deleter = $this->startDeleter($fixture['comment']->id);

            Livewire::test('tickets.ticket-comments')
                ->call('openForTicket', $fixture['ticket']->id)
                ->set('replyBody', 'پاسخ وب هم‌زمان')
                ->call('addReply', $fixture['comment']->id)
                ->assertForbidden();

            $this->assertSame(0, $deleter->wait()->exitCode(), 'The deleter failed: '.$deleter->errorOutput());
            $this->assertDatabaseMissing('ticket_comments', ['body' => 'پاسخ وب هم‌زمان']);
        } finally {
            $deleter?->stop(1);
            $this->cleanUp($fixture);
        }
    }

    public function test_api_update_is_rejected_when_comment_is_soft_deleted_concurrently(): void
    {
        $fixture = $this->createFixture();
        $deleter = null;

        try {
            $deleter = $this->startDeleter($fixture['comment']->id);

            $response = $this->apiPut(
                "/api/tickets/{$fixture['ticket']->id}/comments/{$fixture['comment']->id}",
                ['body' => 'ویرایش هم‌زمان'],
                $fixture['token'],
            );

            $this->assertSame(0, $deleter->wait()->exitCode(), 'The deleter failed: '.$deleter->errorOutput());

            $response->assertNotFound()
                ->assertExactJson(['message' => 'Not Found']);
            $this->assertDatabaseMissing('ticket_comments', ['body' => 'ویرایش هم‌زمان']);
        } finally {
            $deleter?->stop(1);
            $this->cleanUp($fixture);
        }
    }

    public function test_livewire_edit_is_rejected_when_comment_is_soft_deleted_concurrently(): void
    {
        $fixture = $this->createFixture();
        $deleter = null;

        try {
            $this->actingAs($fixture['user']);
            $component = Livewire::test('tickets.ticket-comments')
                ->call('openForTicket', $fixture['ticket']->id)
                ->call('startEdit', $fixture['comment']->id)
                ->set('editBody', 'ویرایش وب هم‌زمان');

            $deleter = $this->startDeleter($fixture['comment']->id);

            $component->call('saveEdit')->assertForbidden();

            $this->assertSame(0, $deleter->wait()->exitCode(), 'The deleter failed: '.$deleter->errorOutput());
            $this->assertDatabaseMissing('ticket_comments', ['body' => 'ویرایش وب هم‌زمان']);
        } finally {
            $deleter?->stop(1);
            $this->cleanUp($fixture);
        }
    }

    public function test_api_react_is_rejected_when_comment_is_soft_deleted_concurrently(): void
    {
        $fixture = $this->createFixture();
        $deleter = null;

        try {
            $deleter = $this->startDeleter($fixture['comment']->id);

            $response = $this->apiPost(
                "/api/tickets/{$fixture['ticket']->id}/comments/{$fixture['comment']->id}/react",
                ['reaction' => 'heart'],
                $fixture['token'],
            );

            $this->assertSame(0, $deleter->wait()->exitCode(), 'The deleter failed: '.$deleter->errorOutput());

            $response->assertNotFound()
                ->assertExactJson(['message' => 'Not Found']);
            $this->assertDatabaseMissing('ticket_comment_reactions', [
                'comment_id' => $fixture['comment']->id,
                'user_id' => $fixture['user']->id,
                'reaction' => 'heart',
            ]);
        } finally {
            $deleter?->stop(1);
            $this->cleanUp($fixture);
        }
    }

    /**
     * @param  array{
     *   user: User,
     *   person: Person,
     *   unit: Unit,
     *   ticket: Ticket,
     *   comment: TicketComment,
     *   token: string,
     *   permissionIds: list<int>,
     *   emptyLookupTables: list<string>
     * }  $fixture
     */
    private function cleanUp(array $fixture): void
    {
        $user = $fixture['user'];

        DB::table('ticket_comment_reactions')
            ->whereIn('comment_id', DB::table('ticket_comments')->where('ticket_id', $fixture['ticket']->id)->pluck('id'))
            ->delete();
        DB::table('ticket_comments')->where('ticket_id', $fixture['ticket']->id)->delete();
        DB::table('tickets')->where('id', $fixture['ticket']->id)->delete();
        DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->id)
            ->delete();
        DB::table('model_has_permissions')
            ->where('model_type', User::class)
            ->where('model_id', $user->id)
            ->delete();
        DB::table('user_units')->where('user_id', $user->id)->delete();
        DB::table('notifications')->where('user_id', $user->id)->delete();

        $user->forceDelete();
        $fixture['person']->delete();

        if (! Person::where('u_id', $fixture['unit']->id)->exists()) {
            $fixture['unit']->delete();
        }

        foreach ($fixture['permissionIds'] as $permissionId) {
            DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('model_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }

        foreach ($fixture['emptyLookupTables'] as $table) {
            DB::table($table)->delete();
        }

        Session::flush();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
