<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TicketController;
use App\Http\Controllers\TicketAttachmentController;
use App\Models\Attachment;
use App\Models\TaskActivity;
use App\Models\Ticket;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2140 — the mobile app can upload ticket attachments.
 *
 * Two write paths:
 *  - `POST /api/tickets` accepts `files[]` under the existing `create_ticket`
 *    gate (the reporter's only path — the `user` role cannot add attachments
 *    after creation and cannot read them back, a known limitation of #2140).
 *  - `POST /api/tickets/{ticket}/attachments` adds one file to an existing
 *    ticket under `manage_unit_tickets` + the caller's unit scope.
 *
 * Every stored attachment is bound to a TaskActivity row, never
 * `activity_id = null`, and a ticket may hold at most five attachments.
 */
#[CoversClass(TicketAttachmentController::class)]
#[CoversClass(TicketController::class)]
class TicketAttachmentUploadTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
        Storage::fake('local');
    }

    private function makeTicket(User $user, Unit $unit, array $overrides = []): Ticket
    {
        return Ticket::create([
            'ticket_code' => 'T-2140-'.Str::upper(Str::random(6)),
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'تیکت با پیوست',
            'content' => 'متن تیکت برای پیوست',
            'priority' => 'normal',
            'status' => 'created',
            ...$overrides,
        ]);
    }

    private function uploadUrl(Ticket $ticket): string
    {
        return route('api.tickets.attachments.store', ['ticket' => $ticket->id]);
    }

    /**
     * Multipart POST — `postJson()` cannot encode an UploadedFile, so the
     * token header is applied to a plain form request.
     */
    private function apiMultipartPost(string $url, array $data, string $token): TestResponse
    {
        $this->forgetGuards();

        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->post($url, $data);
    }

    private function seedAttachments(Ticket $ticket, User $user, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            Attachment::create([
                'ticket_id' => $ticket->id,
                'user_id' => $user->id,
                'file_path' => "attachments/seed-{$ticket->id}-{$i}.pdf",
                'file_name' => "seed-{$i}.pdf",
                'file_size' => 10,
            ]);
        }
    }

    // ---------------------------------------------------------------------
    // POST /api/tickets/{ticket}/attachments — gates
    // ---------------------------------------------------------------------

    public function test_upload_requires_a_bearer_token(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_unit_tickets']);
        $ticket = $this->makeTicket($user, $unit);

        $this->postJson($this->uploadUrl($ticket), [])->assertUnauthorized();
    }

    public function test_upload_requires_the_tickets_write_ability(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_unit_tickets']);
        $ticket = $this->makeTicket($user, $unit);

        $token = $this->createApiToken($user, ['tickets:read']);

        $this->apiMultipartPost($this->uploadUrl($ticket), [
            'file' => UploadedFile::fake()->create('damage.jpg', 10, 'image/jpeg'),
        ], $token)->assertForbidden();
    }

    public function test_upload_requires_manage_unit_tickets_permission(): void
    {
        // The reporter role: it may create a ticket, not manage one afterwards.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['create_ticket']);
        $ticket = $this->makeTicket($user, $unit);

        $token = $this->createApiToken($user, ['tickets:write']);

        $this->apiMultipartPost($this->uploadUrl($ticket), [
            'file' => UploadedFile::fake()->create('damage.jpg', 10, 'image/jpeg'),
        ], $token)->assertForbidden();
    }

    public function test_upload_rejects_a_ticket_outside_the_callers_unit_scope(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_unit_tickets']);

        $foreignUnit = Unit::factory()->create();
        $ticket = $this->makeTicket($user, $foreignUnit);

        $token = $this->createApiToken($user, ['tickets:write']);

        $this->apiMultipartPost($this->uploadUrl($ticket), [
            'file' => UploadedFile::fake()->create('damage.jpg', 10, 'image/jpeg'),
        ], $token)
            ->assertForbidden()
            ->assertJson(['message' => 'Unit not accessible.']);

        $this->assertSame(0, Attachment::count());
        $this->assertSame([], Storage::disk('local')->allFiles('attachments'));
    }

    // ---------------------------------------------------------------------
    // POST /api/tickets/{ticket}/attachments — behaviour
    // ---------------------------------------------------------------------

    public function test_upload_stores_the_file_and_creates_an_attachment_added_activity(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_unit_tickets']);
        $ticket = $this->makeTicket($user, $unit);
        $token = $this->createApiToken($user, ['tickets:write']);

        $response = $this->apiMultipartPost($this->uploadUrl($ticket), [
            'file' => UploadedFile::fake()->create('damage.jpg', 10, 'image/jpeg'),
        ], $token);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.ticket_id', $ticket->id)
            ->assertJsonPath('data.file_name', 'damage.jpg')
            ->assertJsonStructure([
                'data' => ['id', 'ticket_id', 'user_id', 'file_name', 'file_size', 'activity_id', 'created_at', 'url'],
            ]);

        $attachment = Attachment::firstOrFail();

        $this->assertSame($ticket->id, $attachment->ticket_id);
        $this->assertSame($user->id, $attachment->user_id);
        $this->assertNotNull($attachment->activity_id);

        $activity = TaskActivity::findOrFail($attachment->activity_id);
        $this->assertSame($ticket->id, $activity->ticket_id);
        $this->assertSame($user->id, $activity->user_id);
        $this->assertSame('attachment_added', $activity->action);

        $this->assertNotNull($attachment->file_path);
        Storage::disk('local')->assertExists($attachment->file_path);
    }

    /**
     * #2200: `file_name` is varchar(255); the raw upload name used to be
     * stored verbatim, so a real long Persian scan name 500'd on INSERT.
     * The shared normaliser caps it by character and the download still works.
     */
    public function test_upload_caps_a_long_file_name_and_the_download_still_works(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_unit_tickets', 'view_assigned_tickets']);
        $ticket = $this->makeTicket($user, $unit);
        $token = $this->createApiToken($user, ['tickets:write', 'tickets:read']);

        $response = $this->apiMultipartPost($this->uploadUrl($ticket), [
            'file' => UploadedFile::fake()->create(str_repeat('ن', 300).'.pdf', 10, 'application/pdf'),
        ], $token);

        $expected = str_repeat('ن', 251).'.pdf';

        $response->assertCreated()
            ->assertJsonPath('data.file_name', $expected);

        $attachment = Attachment::firstOrFail();
        $this->assertSame($expected, $attachment->file_name);
        $this->assertLessThanOrEqual(Attachment::FILE_NAME_MAX_LENGTH, mb_strlen($attachment->file_name));

        // The stored value is a legal download header too — no 500.
        $this->apiGet(
            route('api.tickets.attachments.download', [
                'ticket' => $ticket->id,
                'attachment' => $attachment->id,
            ]),
            $token,
        )->assertOk();
    }

    public function test_upload_rejects_a_disallowed_file_type_and_leaves_no_file(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_unit_tickets']);
        $ticket = $this->makeTicket($user, $unit);
        $token = $this->createApiToken($user, ['tickets:write']);

        $this->apiMultipartPost($this->uploadUrl($ticket), [
            'file' => UploadedFile::fake()->create('report.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
        ], $token)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $this->assertSame(0, Attachment::count());
        $this->assertSame([], Storage::disk('local')->allFiles('attachments'));
    }

    public function test_upload_rejects_a_file_larger_than_five_megabytes(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_unit_tickets']);
        $ticket = $this->makeTicket($user, $unit);
        $token = $this->createApiToken($user, ['tickets:write']);

        $this->apiMultipartPost($this->uploadUrl($ticket), [
            'file' => UploadedFile::fake()->create('big.pdf', 6000, 'application/pdf'),
        ], $token)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $this->assertSame(0, Attachment::count());
        $this->assertSame([], Storage::disk('local')->allFiles('attachments'));
    }

    public function test_upload_to_a_closed_ticket_is_rejected_and_the_file_is_removed(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_unit_tickets']);
        $ticket = $this->makeTicket($user, $unit, ['status' => 'completed', 'completed_at' => now()]);
        $token = $this->createApiToken($user, ['tickets:write']);

        $this->apiMultipartPost($this->uploadUrl($ticket), [
            'file' => UploadedFile::fake()->create('damage.jpg', 10, 'image/jpeg'),
        ], $token)
            ->assertUnprocessable()
            ->assertJson(['message' => 'Closed tickets cannot be edited.']);

        $this->assertSame(0, Attachment::count());
        $this->assertSame(0, TaskActivity::where('ticket_id', $ticket->id)->count());
        $this->assertSame([], Storage::disk('local')->allFiles('attachments'));
    }

    public function test_upload_returns_500_without_creating_rows_when_the_disk_write_fails(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_unit_tickets']);
        $ticket = $this->makeTicket($user, $unit);
        $token = $this->createApiToken($user, ['tickets:write']);

        Log::spy();

        $realLocal = Storage::disk('local');
        Storage::set('local', new class($realLocal->getDriver(), $realLocal->getAdapter(), $realLocal->getConfig()) extends FilesystemAdapter
        {
            public function putFileAs($path, $file, $name = null, $options = [])
            {
                return false;
            }
        });

        $this->apiMultipartPost($this->uploadUrl($ticket), [
            'file' => UploadedFile::fake()->create('damage.jpg', 10, 'image/jpeg'),
        ], $token)
            ->assertStatus(500)
            ->assertJson(['message' => 'Failed to store the uploaded file.']);

        $this->assertSame(0, Attachment::count());
        $this->assertSame(0, TaskActivity::where('ticket_id', $ticket->id)->count());
        $this->assertSame([], Storage::disk('local')->allFiles('attachments'));
        Log::shouldHaveReceived('error')->once();
    }

    public function test_upload_is_rejected_once_the_ticket_has_five_attachments(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_unit_tickets']);
        $ticket = $this->makeTicket($user, $unit);
        $this->seedAttachments($ticket, $user, 5);

        $token = $this->createApiToken($user, ['tickets:write']);

        $this->apiMultipartPost($this->uploadUrl($ticket), [
            'file' => UploadedFile::fake()->create('damage.jpg', 10, 'image/jpeg'),
        ], $token)
            ->assertUnprocessable()
            ->assertJson(['message' => 'This ticket already has the maximum of 5 attachments.']);

        $this->assertSame(5, $ticket->attachments()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('attachments'));
    }

    // ---------------------------------------------------------------------
    // POST /api/tickets with files[]
    // ---------------------------------------------------------------------

    public function test_create_accepts_files_and_attaches_them_to_the_created_activity(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket']);
        // #2139: the store endpoint rejects the caller's own unit (same rule
        // as the web picker), so target a distinct eligible unit.
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);

        $token = $this->createApiToken($user, ['tickets:write']);

        $response = $this->apiMultipartPost('/api/tickets', [
            'subject' => 'خرابی دستگاه',
            'content' => 'عکس خرابی پیوست شد',
            'priority' => 'normal',
            'unit_id' => $target->id,
            'files' => [
                UploadedFile::fake()->create('damage.jpg', 10, 'image/jpeg'),
                UploadedFile::fake()->create('report.pdf', 10, 'application/pdf'),
            ],
        ], $token);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data.attachments')
            ->assertJsonStructure([
                'data' => [
                    'attachments' => [
                        ['id', 'ticket_id', 'user_id', 'file_name', 'file_size', 'activity_id', 'created_at', 'url'],
                    ],
                ],
            ]);

        $ticket = Ticket::where('subject', 'خرابی دستگاه')->firstOrFail();
        $this->assertSame(2, $ticket->attachments()->count());

        $activityIds = $ticket->attachments()->pluck('activity_id')->all();
        $this->assertNotContains(null, $activityIds);
        $this->assertCount(1, array_unique($activityIds));

        $activity = TaskActivity::findOrFail($activityIds[0]);
        $this->assertSame('created', $activity->action);

        foreach ($ticket->attachments as $attachment) {
            $this->assertNotNull($attachment->file_path);
            Storage::disk('local')->assertExists($attachment->file_path);
        }
    }

    /**
     * #2200: `POST /api/tickets` with `files[]` shares the same normaliser.
     */
    public function test_create_caps_a_long_file_name(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket']);
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);

        $token = $this->createApiToken($user, ['tickets:write']);

        $response = $this->apiMultipartPost('/api/tickets', [
            'subject' => 'تیکت با نام پیوست بلند',
            'content' => 'نام پیوست بیش از ۲۵۵ نویسه است',
            'priority' => 'normal',
            'unit_id' => $target->id,
            'files' => [
                UploadedFile::fake()->create(str_repeat('گ', 300).'.pdf', 10, 'application/pdf'),
            ],
        ], $token);

        $expected = str_repeat('گ', 251).'.pdf';

        $response->assertCreated()
            ->assertJsonPath('data.attachments.0.file_name', $expected);

        $ticket = Ticket::where('subject', 'تیکت با نام پیوست بلند')->firstOrFail();
        $attachment = $ticket->attachments()->firstOrFail();

        $this->assertSame($expected, $attachment->file_name);
        $this->assertLessThanOrEqual(Attachment::FILE_NAME_MAX_LENGTH, mb_strlen($attachment->file_name));
    }

    public function test_create_returns_500_and_deletes_stored_files_when_a_later_file_cannot_be_stored(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket']);
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);
        $token = $this->createApiToken($user, ['tickets:write']);

        Log::spy();

        $realLocal = Storage::disk('local');
        $failingLocal = new class($realLocal->getDriver(), $realLocal->getAdapter(), $realLocal->getConfig()) extends FilesystemAdapter
        {
            public int $attempts = 0;

            /** @var list<string> */
            public array $stored = [];

            public function putFileAs($path, $file, $name = null, $options = [])
            {
                $this->attempts++;

                if ($this->attempts > 1) {
                    return false;
                }

                $stored = parent::putFileAs($path, $file, $name, $options);

                if ($stored !== false) {
                    $this->stored[] = $stored;
                }

                return $stored;
            }
        };
        Storage::set('local', $failingLocal);

        $this->apiMultipartPost('/api/tickets', [
            'subject' => 'شکست ذخیره فایل دوم',
            'content' => 'فایل اول ذخیره شد',
            'priority' => 'normal',
            'unit_id' => $target->id,
            'files' => [
                UploadedFile::fake()->create('first.jpg', 10, 'image/jpeg'),
                UploadedFile::fake()->create('second.jpg', 10, 'image/jpeg'),
            ],
        ], $token)
            ->assertStatus(500)
            ->assertJson(['message' => 'Failed to store the uploaded file.']);

        $this->assertSame(2, $failingLocal->attempts);
        $this->assertCount(1, $failingLocal->stored);
        $this->assertDatabaseMissing('tickets', ['subject' => 'شکست ذخیره فایل دوم']);
        $this->assertSame(0, Ticket::count());
        $this->assertSame(0, Attachment::count());
        $this->assertSame(0, TaskActivity::count());
        $this->assertFalse($realLocal->exists($failingLocal->stored[0]));
        $this->assertSame([], Storage::disk('local')->allFiles('attachments'));
        Log::shouldHaveReceived('error')->once();
    }

    public function test_create_rejects_more_than_five_files(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket']);
        // #2139: the store endpoint rejects the caller's own unit (same rule
        // as the web picker), so target a distinct eligible unit.
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);

        $files = [];
        for ($i = 0; $i < 6; $i++) {
            $files[] = UploadedFile::fake()->create("file{$i}.pdf", 10, 'application/pdf');
        }

        $token = $this->createApiToken($user, ['tickets:write']);

        $this->apiMultipartPost('/api/tickets', [
            'subject' => 'تیکت بیش از حد پیوست',
            'content' => 'شش فایل',
            'priority' => 'normal',
            'unit_id' => $target->id,
            'files' => $files,
        ], $token)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('files');

        $this->assertDatabaseMissing('tickets', ['subject' => 'تیکت بیش از حد پیوست']);
        $this->assertSame(0, Attachment::count());
        $this->assertSame([], Storage::disk('local')->allFiles('attachments'));
    }

    public function test_create_rejects_a_disallowed_file_type(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket']);
        // #2139: the store endpoint rejects the caller's own unit (same rule
        // as the web picker), so target a distinct eligible unit.
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);

        $token = $this->createApiToken($user, ['tickets:write']);

        $this->apiMultipartPost('/api/tickets', [
            'subject' => 'فایل غیرمجاز',
            'content' => 'پیوست غیرمجاز',
            'priority' => 'normal',
            'unit_id' => $target->id,
            'files' => [
                UploadedFile::fake()->create('shell.php', 4, 'text/x-php'),
            ],
        ], $token)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('files.0');

        $this->assertDatabaseMissing('tickets', ['subject' => 'فایل غیرمجاز']);
        $this->assertSame([], Storage::disk('local')->allFiles('attachments'));
    }

    public function test_create_rejects_an_oversized_file(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket']);
        // #2139: the store endpoint rejects the caller's own unit (same rule
        // as the web picker), so target a distinct eligible unit.
        $target = Unit::factory()->create(['is_active' => true, 'can_receive_tickets' => true]);

        $token = $this->createApiToken($user, ['tickets:write']);

        $this->apiMultipartPost('/api/tickets', [
            'subject' => 'فایل بزرگ',
            'content' => 'پیوست بزرگ',
            'priority' => 'normal',
            'unit_id' => $target->id,
            'files' => [
                UploadedFile::fake()->create('big.pdf', 6000, 'application/pdf'),
            ],
        ], $token)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('files.0');

        $this->assertDatabaseMissing('tickets', ['subject' => 'فایل بزرگ']);
        $this->assertSame([], Storage::disk('local')->allFiles('attachments'));
    }
}
