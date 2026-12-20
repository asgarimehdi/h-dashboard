<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithAtomicToggles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(TicketComment::class);

class TicketCommentsLivewireTest extends TestCase
{
    use InteractsWithAtomicToggles;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected $unit;

    protected $user;

    protected $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        // #2411: legacy suite exercises the Tickets-enabled surface.
        config(['features.tickets' => true]);
        $this->seedLookupTables();
        // #1662: `addComment`/`addReply` now re-check the `create_ticket`
        // permission the API route already requires, so the fixture user
        // needs it (it held none before).
        $this->seed(PermissionSeeder::class);
        Session::flush();

        $tId = DB::table('tahsils')->first()->id;
        $eId = DB::table('estekhdams')->first()->id;
        $sId = DB::table('semats')->first()->id;
        $rId = DB::table('radifs')->first()->id;

        $this->unit = Unit::create(['name' => 'Test Unit']);
        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode, 'f_name' => 'علی', 'l_name' => 'محمدی',
            't_id' => $tId, 'e_id' => $eId, 's_id' => $sId, 'r_id' => $rId,
            'u_id' => $this->unit->id,
        ]);
        $this->user = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
        $this->user->givePermissionTo(['create_ticket', 'view_assigned_tickets']);
        Session::put('current_unit_id', $this->unit->id);
        $this->actingAs($this->user);

        $this->ticket = Ticket::create([
            'ticket_code' => 'TC-'.fake()->unique()->numerify('#####'),
            'subject' => 'Test Subject',
            'content' => 'Desc',
            'unit_id' => $this->unit->id,
            'user_id' => $this->user->id,
        ]);
    }

    public function test_component_renders(): void
    {
        Livewire::test('tickets.ticket-comments')
            ->assertOk();
    }

    public function test_modal_header_localizes_ticket_status(): void
    {
        $this->ticket->update(['status' => 'accepted']);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->assertSee('در حال پیگیری')
            ->assertDontSeeText('accepted');
    }

    public function test_can_add_comment_via_livewire(): void
    {
        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->assertSet('showModal', true)
            ->set('body', 'کامنت از وب')
            ->call('addComment')
            ->assertSet('body', '');

        $this->assertDatabaseHas('ticket_comments', [
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->user->id,
            'body' => 'کامنت از وب',
        ]);
    }

    // #1176: `refreshComments()` MUST survive the conversion of `$ticket` to
    // a computed — deleting it (as the plan's step 3 once said) pushes every
    // freshly written comment behind the next request. The new body is
    // `unset($this->ticket)`, and THIS is the rendered proof it still works:
    // the brand new comment is in the modal's HTML in the same round-trip.
    public function test_add_comment_shows_the_new_comment_in_the_html_immediately(): void
    {
        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->set('body', 'کامنت تازه بی‌درنگ')
            ->call('addComment')
            ->assertSee('کامنت تازه بی‌درنگ');
    }

    public function test_can_reply_via_livewire(): void
    {
        $parent = TicketComment::create([
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->user->id,
            'body' => 'والد',
        ]);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->call('startReply', $parent->id)
            ->assertSet('replyToId', $parent->id)
            ->set('replyBody', 'پاسخ از وب')
            ->call('addReply', $parent->id)
            ->assertSet('replyToId', null);

        $this->assertDatabaseHas('ticket_comments', [
            'ticket_id' => $this->ticket->id,
            'parent_id' => $parent->id,
            'body' => 'پاسخ از وب',
        ]);
    }

    public function test_author_can_edit_comment(): void
    {
        $comment = TicketComment::create([
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->user->id,
            'body' => 'قبل',
        ]);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->call('startEdit', $comment->id)
            ->assertSet('editing', true)
            ->set('editBody', 'بعد')
            ->call('saveEdit')
            ->assertSet('editing', false);

        $this->assertDatabaseHas('ticket_comments', [
            'id' => $comment->id,
            'body' => 'بعد',
        ]);
    }

    public function test_author_can_delete_comment(): void
    {
        $comment = TicketComment::create([
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->user->id,
            'body' => 'حذف',
        ]);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->call('deleteComment', $comment->id);

        $this->assertSoftDeleted('ticket_comments', ['id' => $comment->id]);
    }

    /**
     * #1895: the web delete path must sweep the subtree too, otherwise the
     * replies stay live but unreachable (roots are queried with
     * `whereNull('parent_id')` and the soft-delete scope hides the parent).
     */
    public function test_deleting_parent_removes_subtree_from_render(): void
    {
        $root = $this->makeComment('ریشه-حذف-زیردرخت');
        $child = $this->makeComment('فرزند-حذف-زیردرخت', $root->id);
        $grandchild = $this->makeComment('نوه-حذف-زیردرخت', $child->id);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->assertSee('فرزند-حذف-زیردرخت')
            ->call('deleteComment', $root->id)
            ->assertDontSee('ریشه-حذف-زیردرخت')
            ->assertDontSee('فرزند-حذف-زیردرخت')
            ->assertDontSee('نوه-حذف-زیردرخت');

        $this->assertSoftDeleted('ticket_comments', ['id' => $root->id]);
        $this->assertSoftDeleted('ticket_comments', ['id' => $child->id]);
        $this->assertSoftDeleted('ticket_comments', ['id' => $grandchild->id]);
    }

    // ─── #1521: the render must not trust the stored `body_html` column ──────

    /**
     * The backup restore (RestoreService) writes `ticket_comments` rows
     * verbatim from an uploaded archive, so a stored `body_html` can carry
     * anything. The thread must render `body` — the single source of truth —
     * and never the column.
     */
    public function test_render_does_not_trust_stored_body_html(): void
    {
        $payload = '<script>alert(1)</script>';
        $comment = $this->makeComment($payload);
        $this->poisonBodyHtml($comment, $payload);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->assertDontSee($payload, false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_render_does_not_trust_stored_body_html_in_replies(): void
    {
        $payload = '<script>alert(1)</script>';
        $parent = $this->makeComment('والد');
        $reply = $this->makeComment($payload, $parent->id);
        $this->poisonBodyHtml($reply, $payload);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->assertDontSee($payload, false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    /**
     * Every shape of markup a restore (or any future writer that forgets to
     * escape) could deposit in the column, none of it reaches the page.
     */
    #[DataProvider('poisonedBodyHtmlProvider')]
    public function test_render_emits_none_of_the_stored_body_html_markup(string $payload): void
    {
        $comment = $this->makeComment('متن کامنت');
        $this->poisonBodyHtml($comment, $payload);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->assertDontSee($payload, false)
            ->assertSee('متن کامنت');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function poisonedBodyHtmlProvider(): array
    {
        return [
            'script tag' => ['<script>alert(1)</script>'],
            'event handler' => ['<img src=x onerror="alert(1)">'],
            'javascript scheme' => ['<a href="javascript:alert(1)">x</a>'],
            'data scheme' => ['<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>'],
            'vbscript scheme' => ['<a href="vbscript:msgbox(1)">x</a>'],
            'file scheme' => ['<a href="file:///etc/passwd">x</a>'],
            'about scheme' => ['<a href="about:blank">x</a>'],
            'attribute breakout' => ['<a href="https://e.com" onmouseover="alert(1)">x</a>'],
        ];
    }

    // ─── #1521: the live writers keep `body` as the single source of truth ───

    public function test_add_comment_escapes_html_in_the_rendered_thread(): void
    {
        $payload = '<script>alert(1)</script>';

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->set('body', $payload)
            ->call('addComment')
            ->assertDontSee($payload, false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);

        $this->assertDatabaseHas('ticket_comments', [
            'ticket_id' => $this->ticket->id,
            'body' => $payload,
        ]);
    }

    public function test_add_reply_escapes_html_in_the_rendered_thread(): void
    {
        $payload = '<script>alert(1)</script>';
        $parent = $this->makeComment('والد');

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->call('startReply', $parent->id)
            ->set('replyBody', $payload)
            ->call('addReply', $parent->id)
            ->assertDontSee($payload, false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);

        $this->assertDatabaseHas('ticket_comments', [
            'ticket_id' => $this->ticket->id,
            'parent_id' => $parent->id,
            'body' => $payload,
        ]);
    }

    public function test_save_edit_escapes_html_in_the_rendered_thread(): void
    {
        $payload = '<script>alert(1)</script>';
        $comment = $this->makeComment('قبل');

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->call('startEdit', $comment->id)
            ->set('editBody', $payload)
            ->call('saveEdit')
            ->assertDontSee($payload, false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);

        $this->assertDatabaseHas('ticket_comments', [
            'id' => $comment->id,
            'body' => $payload,
        ]);
    }

    /**
     * `body_html` left `$fillable` (#1521): no writer mass-assigns the column
     * any more, so it stays NULL for new rows and nothing can poison it
     * through the model.
     */
    public function test_livewire_writers_do_not_populate_body_html(): void
    {
        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->set('body', 'کامنت تازه')
            ->call('addComment');

        $comment = TicketComment::where('ticket_id', $this->ticket->id)->firstOrFail();

        $this->assertNull($comment->body_html);
    }

    // ─── #1662: `create_ticket` gate + reply-depth cap ───────────────────────

    public function test_comment_is_refused_without_create_ticket(): void
    {
        $this->actingAs($this->makeUserInUnit(['view_assigned_tickets']));

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->set('body', 'کامنت بدون مجوز')
            ->call('addComment')
            ->assertForbidden();

        $this->assertDatabaseMissing('ticket_comments', ['body' => 'کامنت بدون مجوز']);
    }

    public function test_reply_is_refused_without_create_ticket(): void
    {
        $parent = $this->makeComment('والد');
        $this->actingAs($this->makeUserInUnit(['view_assigned_tickets']));

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->set('replyBody', 'پاسخ بدون مجوز')
            ->call('addReply', $parent->id)
            ->assertForbidden();

        $this->assertDatabaseMissing('ticket_comments', ['body' => 'پاسخ بدون مجوز']);
    }

    // ─── #2347 (F-6): affordances match who can actually submit ──────────────

    public function test_comment_form_and_reply_actions_are_hidden_without_create_ticket(): void
    {
        $parent = $this->makeComment('والد-بدون-مجوز');
        $this->actingAs($this->makeUserInUnit(['view_assigned_tickets']));

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->assertSee('شما مجوز ثبت کامنت و پاسخ را ندارید.')
            ->assertDontSee('نظر خود را بنویسید...')
            ->assertDontSee('wire:click="addComment', false)
            ->assertDontSee('wire:click="startReply', false)
            ->assertSee('والد-بدون-مجوز');
    }

    public function test_comment_form_and_reply_actions_render_for_create_ticket_holder_on_open_ticket(): void
    {
        $parent = $this->makeComment('والد-مجاز');

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->assertSee('نظر خود را بنویسید...')
            ->assertSee('wire:click="addComment', false)
            ->assertSee('wire:click="startReply('.$parent->id.')"', false)
            ->assertDontSee('شما مجوز ثبت کامنت و پاسخ را ندارید.');
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function closedTicketStatesProvider(): array
    {
        return [
            'completed' => ['completed', false],
            'rejected' => ['rejected', false],
            'archived with open status' => ['accepted', true],
        ];
    }

    #[DataProvider('closedTicketStatesProvider')]
    public function test_comment_form_and_reply_actions_are_hidden_on_closed_ticket(string $status, bool $archived): void
    {
        $parent = $this->makeComment('والد-تیکت-بسته');
        $this->ticket->update([
            'status' => $status,
            'accepted_at' => $status === 'accepted' ? now() : null,
            'archived_at' => $archived ? now() : null,
        ]);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->assertSee('این تیکت بسته است و امکان ثبت کامنت وجود ندارد.')
            ->assertDontSee('نظر خود را بنویسید...')
            ->assertDontSee('wire:click="addComment', false)
            ->assertDontSee('wire:click="startReply', false)
            ->assertSee('والد-تیکت-بسته');
    }

    // #1662/#1632: the modal is already open and the permission is taken away;
    // POST /livewire/update never passes the route middleware again.
    public function test_comment_is_refused_after_create_ticket_is_revoked(): void
    {
        $component = Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->assertOk();

        $this->user->revokePermissionTo('create_ticket');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertFalse($this->user->fresh()->can('create_ticket'));

        $component->set('body', 'کامنت پس از سلب')->call('addComment')->assertForbidden();

        $this->assertDatabaseMissing('ticket_comments', ['body' => 'کامنت پس از سلب']);
    }

    public function test_reply_is_refused_after_create_ticket_is_revoked(): void
    {
        $parent = $this->makeComment('والد');

        $component = Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->assertOk();

        $this->user->revokePermissionTo('create_ticket');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertFalse($this->user->fresh()->can('create_ticket'));

        $component->set('replyBody', 'پاسخ پس از سلب')->call('addReply', $parent->id)->assertForbidden();

        $this->assertDatabaseMissing('ticket_comments', ['body' => 'پاسخ پس از سلب']);
    }

    // Boundary (root = 0): a reply to a depth-2 parent lands at depth 3 and is
    // allowed; a reply to a depth-3 parent is refused — same line as the API.
    public function test_reply_to_depth_two_parent_is_allowed(): void
    {
        $root = $this->makeComment('ریشه');
        $d1 = $this->makeComment('سطح ۱', $root->id);
        $d2 = $this->makeComment('سطح ۲', $d1->id);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->set('replyBody', 'پاسخ به عمق ۲')
            ->call('addReply', $d2->id)
            ->assertHasNoErrors();

        $this->assertDatabaseHas('ticket_comments', [
            'parent_id' => $d2->id,
            'body' => 'پاسخ به عمق ۲',
        ]);
    }

    public function test_reply_to_depth_three_parent_is_refused(): void
    {
        $root = $this->makeComment('ریشه');
        $d1 = $this->makeComment('سطح ۱', $root->id);
        $d2 = $this->makeComment('سطح ۲', $d1->id);
        $d3 = $this->makeComment('سطح ۳', $d2->id);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->set('replyBody', 'پاسخ به عمق ۳')
            ->call('addReply', $d3->id)
            ->assertHasErrors(['replyBody']);

        $this->assertDatabaseMissing('ticket_comments', ['body' => 'پاسخ به عمق ۳']);
    }

    // Pins the `withTrashed()` parity with the API's raw CTE: a soft-deleted
    // ancestor still counts, so a depth-3 parent stays depth 3 here.
    public function test_soft_deleted_ancestor_still_counts_towards_depth(): void
    {
        $root = $this->makeComment('ریشه');
        $d1 = $this->makeComment('سطح ۱', $root->id);
        $d2 = $this->makeComment('سطح ۲', $d1->id);
        $d3 = $this->makeComment('سطح ۳', $d2->id);

        $root->delete();

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->set('replyBody', 'پاسخ با جد حذف‌شده')
            ->call('addReply', $d3->id)
            ->assertHasErrors(['replyBody']);

        $this->assertDatabaseMissing('ticket_comments', ['body' => 'پاسخ با جد حذف‌شده']);
    }

    // ─── #1705: every reply renders once; reply/edit work on replies ────────

    public function test_reply_is_rendered_exactly_once(): void
    {
        $root = $this->makeComment('ریشه-یکتا');
        $this->makeComment('پاسخ-یکتا', $root->id);

        $html = Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->html();

        $this->assertSame(1, substr_count($html, 'ریشه-یکتا'));
        $this->assertSame(1, substr_count($html, 'پاسخ-یکتا'));
    }

    // Guards the correction to the body's plan: roots-only without recursive
    // rendering hides depth 2/3, and a one-level test would stay vacuously
    // green while those comments vanished from the UI.
    public function test_every_comment_in_a_four_level_thread_renders_exactly_once(): void
    {
        $d0 = $this->makeComment('سطح-۰-یکتا');
        $d1 = $this->makeComment('سطح-۱-یکتا', $d0->id);
        $d2 = $this->makeComment('سطح-۲-یکتا', $d1->id);
        $this->makeComment('سطح-۳-یکتا', $d2->id);

        $html = Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->html();

        foreach (['سطح-۰-یکتا', 'سطح-۱-یکتا', 'سطح-۲-یکتا', 'سطح-۳-یکتا'] as $needle) {
            $this->assertSame(1, substr_count($html, $needle), "«{$needle}» باید دقیقاً یک بار رندر شود.");
        }
    }

    public function test_start_reply_on_a_reply_opens_the_form_and_replies_to_it(): void
    {
        $root = $this->makeComment('ریشه');
        $reply = $this->makeComment('پاسخ', $root->id);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->call('startReply', $reply->id)
            ->assertSet('replyToId', $reply->id)
            ->assertSee('پاسخ شما...')
            ->set('replyBody', 'پاسخ به پاسخ')
            ->call('addReply', $reply->id)
            ->assertHasNoErrors();

        $this->assertDatabaseHas('ticket_comments', [
            'parent_id' => $reply->id,
            'body' => 'پاسخ به پاسخ',
        ]);
    }

    public function test_start_edit_on_a_reply_opens_the_form_and_saves(): void
    {
        $root = $this->makeComment('ریشه');
        $reply = $this->makeComment('بدنه-قبلی', $root->id);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->call('startEdit', $reply->id)
            ->assertSet('editing', true)
            ->assertSet('editCommentId', $reply->id)
            ->assertSet('editBody', 'بدنه-قبلی')
            ->assertSeeHtml('wire:model="editBody"')
            ->set('editBody', 'بدنه-بعدی')
            ->call('saveEdit')
            ->assertSet('editing', false);

        $this->assertDatabaseHas('ticket_comments', ['id' => $reply->id, 'body' => 'بدنه-بعدی']);
    }

    // ─── #2072: bounded thread (roots paginated, replies capped, no body_html) ─

    public function test_root_comments_are_paginated_twenty_per_page(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->makeComment(sprintf('ریشه-%03d', $i));
        }

        $component = Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id);

        $paginator = $component->get('comments');
        $this->assertSame(20, $paginator->count());
        $this->assertSame(25, $paginator->total());
        $this->assertSame(2, $paginator->lastPage());
        $this->assertSame(1, $paginator->currentPage());

        $component->assertSee('ریشه-025')
            ->assertSee('ریشه-006')
            ->assertDontSee('ریشه-005')
            ->assertSee('نمایش بیشتر')
            ->assertSee('25 کامنت');

        $component->call('nextPage', 'commentsPage');

        $paginator = $component->get('comments');
        $this->assertSame(5, $paginator->count());
        $this->assertSame(2, $paginator->currentPage());

        $component->assertSee('ریشه-005')
            ->assertSee('ریشه-001')
            ->assertDontSee('ریشه-006')
            ->assertSee('کامنت‌های جدیدتر');
    }

    // #1687 regression shape: a global limit would show 10 replies total and
    // starve the second root. The cap must be per parent.
    public function test_children_cap_is_per_parent_not_global(): void
    {
        $busyRoot = $this->makeComment('ریشه-پرمشغله');
        for ($i = 1; $i <= 12; $i++) {
            $this->makeComment(sprintf('پاسخ-پرمشغله-%02d', $i), $busyRoot->id);
        }

        $quietRoot = $this->makeComment('ریشه-آرام');
        for ($i = 1; $i <= 3; $i++) {
            $this->makeComment(sprintf('پاسخ-آرام-%02d', $i), $quietRoot->id);
        }

        $component = Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id);

        // Busy parent: exactly 10 of 12 replies rendered, with an affordance.
        $component->assertSee('پاسخ-پرمشغله-10')
            ->assertDontSee('پاسخ-پرمشغله-11')
            ->assertSee('نمایش پاسخ‌های بیشتر')
            // The quiet parent keeps all three of its replies.
            ->assertSee('پاسخ-آرام-01')
            ->assertSee('پاسخ-آرام-02')
            ->assertSee('پاسخ-آرام-03');

        $component->call('loadMoreReplies')
            ->assertSee('پاسخ-پرمشغله-11')
            ->assertSee('پاسخ-پرمشغله-12')
            ->assertDontSee('نمایش پاسخ‌های بیشتر');
    }

    // #2107: a reply posted to a parent already at the cap must be visible in
    // the same round-trip. The parent has MORE than replyLimit + REPLY_CAP
    // replies (25 + 1), so only widening the window to the parent's full
    // children_count can reveal the new reply — `replyLimit += REPLY_CAP`
    // would stop at 20 and leave reply #26 hidden.
    public function test_reply_posted_to_a_parent_at_the_cap_is_visible_immediately(): void
    {
        $parent = $this->makeComment('والد-پرسابقه');
        for ($i = 1; $i <= 25; $i++) {
            $this->makeComment(sprintf('پاسخ-قبلی-%02d', $i), $parent->id);
        }

        $component = Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->assertSee('پاسخ-قبلی-10')
            ->assertDontSee('پاسخ-قبلی-11');

        $component->call('startReply', $parent->id)
            ->set('replyBody', 'پاسخ-تازه-در-سقف')
            ->call('addReply', $parent->id);

        $this->assertDatabaseHas('ticket_comments', [
            'ticket_id' => $this->ticket->id,
            'parent_id' => $parent->id,
            'body' => 'پاسخ-تازه-در-سقف',
        ]);

        $component->assertSee('پاسخ-تازه-در-سقف')
            ->assertDontSee('نمایش پاسخ‌های بیشتر');
        $this->assertSame(26, $component->get('replyLimit'));
    }

    // #2107 edge: replying to a parent below the cap must not shrink the
    // window the viewer already has open.
    public function test_replying_below_the_cap_keeps_the_existing_reply_window(): void
    {
        $parent = $this->makeComment('والد-کم‌پاسخ');
        $this->makeComment('پاسخ-تنها', $parent->id);

        $component = Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id);

        $this->assertSame(10, $component->get('replyLimit'));

        $component->call('startReply', $parent->id)
            ->set('replyBody', 'پاسخ-تازه-کم‌پاسخ')
            ->call('addReply', $parent->id)
            ->assertSee('پاسخ-تازه-کم‌پاسخ');

        $this->assertSame(10, $component->get('replyLimit'));
    }

    // #2107: the owner asked for a cheap success toast in the same PR so the
    // author gets confirmation even before reading the thread.
    public function test_adding_a_reply_shows_a_success_toast(): void
    {
        $parent = $this->makeComment('والد-توست');

        $component = Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->call('startReply', $parent->id)
            ->set('replyBody', 'پاسخ-با-توست')
            ->call('addReply', $parent->id);

        $this->assertSame('success', $this->toastType($component));
        $this->assertSame('پاسخ با موفقیت ثبت شد', $this->toastTitle($component));
    }

    public function test_body_html_is_never_hydrated(): void
    {
        $root = $this->makeComment('ریشه-هایدریت');
        $this->poisonBodyHtml($root, str_repeat('HAZARD', 2000));

        $reply = $this->makeComment('پاسخ-هایدریت', $root->id);
        $this->poisonBodyHtml($reply, str_repeat('HAZARD-REPLY', 2000));

        $component = Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id);

        $root = $component->get('comments')->getCollection()->first();
        $this->assertNotNull($root);
        $this->assertArrayNotHasKey('body_html', $root->getAttributes());

        $reply = $root->children->first();
        $this->assertNotNull($reply);
        $this->assertArrayNotHasKey('body_html', $reply->getAttributes());

        $component->assertDontSee('HAZARD');
    }

    public function test_deleting_last_root_on_the_final_page_clamps_to_previous_page(): void
    {
        $roots = [];
        for ($i = 1; $i <= 21; $i++) {
            $roots[] = $this->makeComment(sprintf('ریشه-حذف-%02d', $i));
        }

        $component = Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->call('nextPage', 'commentsPage');

        $this->assertSame(2, $component->get('comments')->currentPage());
        $this->assertSame(1, $component->get('comments')->count());

        // The oldest root is alone on page 2.
        $component->call('deleteComment', $roots[0]->id);

        $paginator = $component->get('comments');
        $this->assertSame(1, $paginator->currentPage());
        $this->assertSame(20, $paginator->count());
        $this->assertSame(1, $paginator->lastPage());

        $component->assertSee('ریشه-حذف-02')
            ->assertDontSee('هنوز کامنتی ثبت نشده است.');
    }

    public function test_adding_a_comment_returns_to_the_first_page(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->makeComment(sprintf('ریشه-قدیمی-%02d', $i));
        }

        $component = Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->call('nextPage', 'commentsPage')
            ->set('body', 'کامنت-تازه-صفحه-اول')
            ->call('addComment');

        $this->assertSame(1, $component->get('comments')->currentPage());
        $component->assertSee('کامنت-تازه-صفحه-اول');
    }

    // ─── #2284: closed tickets are immutable for the web comment thread ─────

    public function test_add_comment_is_refused_on_a_closed_ticket(): void
    {
        $this->ticket->update(['status' => 'completed', 'completed_at' => now()]);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->set('body', 'کامنت روی تیکت بسته')
            ->call('addComment')
            ->assertHasErrors(['body']);

        $this->assertDatabaseMissing('ticket_comments', [
            'ticket_id' => $this->ticket->id,
            'body' => 'کامنت روی تیکت بسته',
        ]);
    }

    public function test_add_reply_is_refused_on_a_closed_ticket(): void
    {
        $parent = $this->makeComment('والد');
        $this->ticket->update(['status' => 'completed', 'completed_at' => now()]);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->call('startReply', $parent->id)
            ->set('replyBody', 'پاسخ روی تیکت بسته')
            ->call('addReply', $parent->id)
            ->assertHasErrors(['replyBody']);

        $this->assertDatabaseMissing('ticket_comments', [
            'ticket_id' => $this->ticket->id,
            'parent_id' => $parent->id,
            'body' => 'پاسخ روی تیکت بسته',
        ]);
    }

    public function test_save_edit_is_refused_on_a_closed_ticket(): void
    {
        $comment = $this->makeComment('قبل از بستن');
        $this->ticket->update(['status' => 'completed', 'completed_at' => now()]);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->call('startEdit', $comment->id)
            ->set('editBody', 'بعد از بستن')
            ->call('saveEdit')
            ->assertHasErrors(['editBody']);

        $this->assertDatabaseHas('ticket_comments', [
            'id' => $comment->id,
            'body' => 'قبل از بستن',
        ]);
    }

    public function test_delete_comment_is_refused_on_a_closed_ticket(): void
    {
        $comment = $this->makeComment('حذف روی تیکت بسته');
        $this->ticket->update(['status' => 'completed', 'completed_at' => now()]);

        Livewire::test('tickets.ticket-comments')
            ->call('openForTicket', $this->ticket->id)
            ->call('deleteComment', $comment->id)
            ->assertHasErrors(['body']);

        $this->assertNotSoftDeleted('ticket_comments', ['id' => $comment->id]);
    }

    /**
     * A second user in the SAME unit holding only the given permissions — the
     * "expert after an individual revocation" shape (no seeded role matches it).
     *
     * @param  array<int, string>  $permissions
     */
    private function makeUserInUnit(array $permissions = []): User
    {
        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode, 'f_name' => 'کاربر', 'l_name' => 'محدود',
            't_id' => DB::table('tahsils')->first()->id,
            'e_id' => DB::table('estekhdams')->first()->id,
            's_id' => DB::table('semats')->first()->id,
            'r_id' => DB::table('radifs')->first()->id,
            'u_id' => $this->unit->id,
        ]);
        $user = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

        if ($permissions) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    private function makeComment(string $body, ?int $parentId = null): TicketComment
    {
        return TicketComment::create([
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->user->id,
            'parent_id' => $parentId,
            'body' => $body,
        ]);
    }

    /**
     * Write the column directly, the way a backup restore does — bypassing
     * every Eloquent writer and the `$fillable` fence.
     */
    private function poisonBodyHtml(TicketComment $comment, string $bodyHtml): void
    {
        DB::table('ticket_comments')->where('id', $comment->id)->update(['body_html' => $bodyHtml]);
    }
}
