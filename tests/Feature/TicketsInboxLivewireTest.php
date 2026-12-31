<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Attachment;
use App\Models\Person;
use App\Models\TaskActivity;
use App\Models\Ticket;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use App\Rules\TicketTargetUnit;
use App\Services\CacheInvalidationServiceInterface;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Morilog\Jalali\Jalalian;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

class TicketsInboxLivewireTest extends TestCase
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
     * Create a destination unit capable of receiving tickets.
     */
    protected function createTargetUnit(string $name = 'واحد مقصد'): Unit
    {
        return Unit::create([
            'name' => $name,
            'is_active' => true,
            'can_receive_tickets' => true,
        ]);
    }

    /**
     * A plain user attached to $unit — `createUserWithUnit()` creates its own
     * unit, so a recipient on a *specific* unit needs this.
     */
    protected function createUserOnUnit(Unit $unit): User
    {
        $person = Person::factory()->create(['u_id' => $unit->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->givePermissionTo('view_assigned_tickets');
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        return $user;
    }

    /**
     * The ticket factory used by the whole file.
     *
     * The defaults are the acting user's own unit and the acting user. They used
     * to come from `first()` — a `LIMIT 1` with no `ORDER BY` — so Postgres could
     * answer with any row: the ticket then landed outside the caller's scope, the
     * inbox's scope gate refused it and the modal/forward silently no-op'd (the
     * random-order flake behind #1882).
     *
     * `RefreshDatabase` rolls back but does not truncate, so anchoring on the
     * acting user's unit is the only deterministic choice; the id-ordered
     * lookups below are the fallback for tests that do not act as a user.
     */
    protected function createTicket(array $overrides = []): Ticket
    {
        // Never default to `Unit::first()`: `RefreshDatabase` rolls back but
        // does not truncate, so PostgreSQL is free to return any row in
        // physical order. A ticket could then land in the *target* unit a test
        // just created, outside the acting user's scope — the random-order
        // flake behind `test_forward_ignores_client_supplied_target_unit_name`
        // and `test_bulk_complete_ignores_bulk_target_unit`. Anchor the
        // fixture on the acting user's own unit unless the test names one.
        $user = $overrides['user'] ?? auth()->user() ?? User::query()->orderBy('id')->first();
        $unitId = ($overrides['unit'] ?? null)?->id
            ?? $user?->units()->orderBy('units.id')->value('units.id')
            ?? $user?->person?->u_id
            ?? Unit::query()->orderBy('id')->value('id');

        return Ticket::create(array_merge([
            'ticket_code' => 'T'.fake()->unique()->numerify('######'),
            'user_id' => $user->id,
            'unit_id' => $unitId,
            'subject' => 'تیکت تست',
            'content' => 'محتوای تست',
            'priority' => 'normal',
            'status' => 'created',
        ], $overrides));
    }

    /**
     * Make acceptTicket()'s `FOR UPDATE` probe observe a stale snapshot.
     *
     * `DB::spy()` / `DB::partialMock()` cannot express this (#1564 review §4):
     * both swap the container `db` binding, so Eloquent resolves the mock too,
     * the transaction callback never runs and the stubbed select is never
     * called. A constructed DatabaseManager subclass avoids that — but it MUST
     * delegate `connection()` to the real manager, because a fresh manager
     * opens a second PDO outside RefreshDatabase's open transaction and sees
     * no rows at all (which silently turns the test into a no-op).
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
     * The factory must anchor its default unit on the acting user's own unit,
     * never on whatever row `Unit::first()` happens to return. A ticket outside
     * the caller's scope is refused by the inbox's gate (the modal stays closed,
     * the forward no-ops) — the random-order flake behind #1882.
     */
    public function test_the_ticket_factory_defaults_to_the_acting_users_unit(): void
    {
        $decoy = Unit::create(['name' => 'واحد اول']);
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'created']);

        $this->assertNotSame($decoy->id, $ticket->unit_id);
        $this->assertSame($unit->id, $ticket->unit_id);
        $this->assertSame($user->id, $ticket->user_id);
    }

    // =====================================================================
    // Auth / page load
    // =====================================================================

    public function test_guest_302(): void
    {
        $this->get('/tickets/inbox')->assertRedirect('/login');
    }

    public function test_unauthorized_403(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $this->actingAs($user);

        $this->get('/tickets/inbox')->assertStatus(403);
    }

    public function test_authorized_loads_200(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        Livewire::test('tickets.inbox')
            ->assertStatus(200)
            ->assertSee('صندوق تیکت‌های پشتیبانی');
    }

    // =====================================================================
    // S1 — empty / header / view modes
    // =====================================================================

    public function test_view_modes(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        // Empty state when no tickets
        Livewire::test('tickets.inbox')
            ->assertStatus(200)
            ->assertSee('صندوق تیکت‌های پشتیبانی');

        // Sent mode via updateFilter
        Livewire::test('tickets.inbox')
            ->call('updateFilter', 'sent', 'pending')
            ->assertSet('viewMode', 'sent')
            ->assertSet('statusFilter', 'pending');

        // Received mode via updateFilter
        Livewire::test('tickets.inbox')
            ->call('updateFilter', 'received', 'pending')
            ->assertSet('viewMode', 'received')
            ->assertSet('statusFilter', 'pending');

        // switchView resets statusFilter to pending
        Livewire::test('tickets.inbox')
            ->set('statusFilter', 'completed')
            ->call('switchView', 'sent')
            ->assertSet('viewMode', 'sent')
            ->assertSet('statusFilter', 'pending');
    }

    // =====================================================================
    // S2 — received vs sent scope
    // =====================================================================

    public function test_received_scope_filters_by_accessible_units(): void
    {
        $result = $this->createUserWithUnit(['view_assigned_tickets']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($user);

        // Accessible ticket in user's unit
        $inScope = $this->createTicket([
            'unit' => $unit,
            'user' => $user,
            'subject' => 'تیکت در دسترس',
        ]);

        // Out-of-scope ticket in a brand new unit
        $otherUnit = Unit::create(['name' => 'واحد دیگر']);
        $otherTicket = $this->createTicket([
            'unit' => $otherUnit,
            'user' => $user,
            'subject' => 'تیکت خارج از دسترس',
        ]);

        Livewire::test('tickets.inbox')
            ->assertSee('تیکت در دسترس')
            ->assertDontSee('تیکت خارج از دسترس');
    }

    public function test_sent_scope_shows_user_own_tickets(): void
    {
        $result = $this->createUserWithUnit(['view_assigned_tickets']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($user);

        $ownTicket = $this->createTicket([
            'unit' => $unit,
            'user' => $user,
            'subject' => 'تیکت خودم',
        ]);

        // Another user creating a ticket in the same unit
        ['user' => $user2] = $this->createUserWithUnit(['view_assigned_tickets']);
        $otherTicket = $this->createTicket([
            'unit' => $unit,
            'user' => $user2,
            'subject' => 'تیکت دیگران',
        ]);

        Livewire::test('tickets.inbox')
            ->call('updateFilter', 'sent', 'all')
            ->assertSee('تیکت خودم')
            ->assertDontSee('تیکت دیگران');
    }

    // =====================================================================
    // S3 — status filters
    // =====================================================================

    public function test_status_filters(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $created = $this->createTicket(['subject' => 'تیکت ایجاد شده', 'status' => 'created']);
        $accepted = $this->createTicket(['subject' => 'تیکت پذیرفته', 'status' => 'accepted']);
        $completed = $this->createTicket(['subject' => 'تیکت تکمیل', 'status' => 'completed']);
        $forwarded = $this->createTicket(['subject' => 'تیکت ارجاع', 'status' => 'forwarded']);
        $rejected = $this->createTicket(['subject' => 'تیکت رد', 'status' => 'rejected']);

        // pending = created + forwarded
        Livewire::test('tickets.inbox')
            ->set('statusFilter', 'pending')
            ->assertSee('تیکت ایجاد شده')
            ->assertSee('تیکت ارجاع')
            ->assertDontSee('تیکت پذیرفته')
            ->assertDontSee('تیکت تکمیل')
            ->assertDontSee('تیکت رد');

        // all
        Livewire::test('tickets.inbox')
            ->set('statusFilter', 'all')
            ->assertSee('تیکت ایجاد شده')
            ->assertSee('تیکت پذیرفته')
            ->assertSee('تیکت تکمیل')
            ->assertSee('تیکت ارجاع')
            ->assertSee('تیکت رد');

        // completed
        Livewire::test('tickets.inbox')
            ->set('statusFilter', 'completed')
            ->assertSee('تیکت تکمیل')
            ->assertDontSee('تیکت ایجاد شده');
    }

    // =====================================================================
    // S4 — search filter
    // =====================================================================

    public function test_search(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $this->createTicket(['subject' => 'مشکل شبکه', 'content' => 'توضیح شبکه']);
        $this->createTicket(['subject' => 'مشکل چاپگر', 'content' => 'پرینتر خراب']);
        $this->createTicket(['ticket_code' => 'T-ABC-001', 'subject' => 'کد خاص', 'content' => 'body']);

        Livewire::test('tickets.inbox')
            ->set('search', 'شبکه')
            ->assertSee('مشکل شبکه')
            ->assertDontSee('مشکل چاپگر');

        Livewire::test('tickets.inbox')
            ->set('search', 'T-ABC')
            ->assertSee('کد خاص')
            ->assertDontSee('مشکل شبکه');
    }

    /**
     * #1165 pins the folded-expression indexes; this pins that the extra index
     * did not change what search finds. A subject stored with a ZWNJ must still
     * be reachable by a hyphen/space-separated query.
     */
    public function test_search_folds_zwnj_in_subject(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $stored = "حرفه\u{200C}ای شبکه";

        $this->createTicket(['subject' => $stored]);
        $this->createTicket(['subject' => 'مشکل چاپگر']);

        // The stored spelling carries a ZWNJ; the operator types a space.
        Livewire::test('tickets.inbox')
            ->set('search', 'حرفه ای')
            ->assertSee($stored)
            ->assertDontSee('مشکل چاپگر');
    }

    /**
     * Persian digits stored in `content` must be found by Latin digits. The
     * ticket code is digit-free so only the folded `content` column can match.
     */
    public function test_search_folds_persian_digits_in_content(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $this->createTicket(['ticket_code' => 'TKT-7777', 'subject' => 'موضوع الف', 'content' => 'کد پیگیری ۴۵ است']);
        $this->createTicket(['ticket_code' => 'TKT-8888', 'subject' => 'موضوع ب', 'content' => 'محتوا بدون عدد']);

        Livewire::test('tickets.inbox')
            ->set('search', '45')
            ->assertSee('TKT-7777')
            ->assertDontSee('TKT-8888');
    }

    // =====================================================================
    // S5 — Jalali date filter
    // =====================================================================

    public function test_jalali_dates(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        // created_at in past
        $old = $this->createTicket(['subject' => 'تیکت قدیمی تست داتا']);
        $old->forceFill(['created_at' => now()->subDays(40)])->save();

        $new = $this->createTicket(['subject' => 'تیکت جدید تست داتا']);
        $new->forceFill(['created_at' => now()])->save();

        $from = Jalalian::fromCarbon(now()->subDays(15))->format('Y/m/d');
        $to = Jalalian::fromCarbon(now()->addDay())->format('Y/m/d');

        Livewire::test('tickets.inbox')
            ->set('dateFrom', $from)
            ->set('dateTo', $to)
            ->assertSee('تیکت جدید تست داتا')
            ->assertDontSee('تیکت قدیمی تست داتا');
    }

    // =====================================================================
    // S6 — updateFilter / switchView reset page
    // =====================================================================

    public function test_update_filter_resets_state(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        Livewire::test('tickets.inbox')
            ->set('statusFilter', 'completed')
            ->set('viewMode', 'sent')
            ->call('updateFilter', 'received', 'pending')
            ->assertSet('viewMode', 'received')
            ->assertSet('statusFilter', 'pending');

        Livewire::test('tickets.inbox')
            ->set('viewMode', 'sent')
            ->call('switchView', 'received')
            ->assertSet('viewMode', 'received')
            ->assertSet('statusFilter', 'pending');
    }

    // =====================================================================
    // S7 — showTicket scope
    // =====================================================================

    public function test_show_ticket_scope(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['subject' => 'تیکت من']);

        // #1176: the model itself left public hydrated state — the id is the
        // only surviving prop, and the HTML is what proves the modal rendered.
        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->assertSet('showModal', true)
            ->assertSet('showingTicketId', $ticket->id)
            ->assertSee('تیکت من')
            ->call('closeDetail')
            ->assertSet('showModal', false)
            ->assertSet('showingTicketId', null);
    }

    public function test_show_ticket_out_of_scope_404(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $otherUnit = Unit::create(['name' => 'واحد دیگر']);
        $other = $this->createTicket(['unit' => $otherUnit, 'subject' => 'خارج از دسترس']);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $other->id)
            ->assertSet('showModal', false);
    }

    // =====================================================================
    // #847 — the ticket was scoped, its `task` relation was not
    //
    // A ticket linked to an out-of-scope todo leaked that todo's title,
    // dates and status into this modal. Legacy rows predating #847's
    // validation still exist, so the read side is gated on its own.
    // =====================================================================

    public function test_show_ticket_hides_a_task_outside_the_viewers_scope(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $victimUnit = Unit::create(['name' => 'واحد قربانی']);
        $secretTodo = Todo::create([
            'title' => 'عنوان محرمانه واحد دیگر',
            'start_at' => now(),
            'end_at' => now()->addWeek(),
            'is_completed' => false,
            'unit_id' => $victimUnit->id,
        ]);

        $ticket = $this->createTicket(['subject' => 'تیکت با وظیفه بیگانه', 'task_id' => $secretTodo->id]);

        // #847 guard, #1176 shape: the block is pinned by what the MODAL
        // renders, not by inspecting the (now computed) relation — the ticket
        // is rendered, the foreign todo's title and block label are not.
        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->assertSet('showModal', true)
            ->assertSee('تیکت با وظیفه بیگانه')
            ->assertDontSee('عنوان محرمانه واحد دیگر')
            // The block's own label, not the bare phrase: «وظیفه مرتبط»
            // also appears in a PHP comment that ships inside the rendered
            // HTML, so a plain assertDontSee would fail for the wrong reason.
            ->assertDontSee('وظیفه مرتبط:');
    }

    public function test_show_ticket_still_renders_a_task_inside_the_viewers_scope(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $myUnit = $user->units()->first();
        $todo = Todo::create([
            'title' => 'وظیفه خودم در دسترس',
            'start_at' => now(),
            'end_at' => now()->addWeek(),
            'is_completed' => false,
            'unit_id' => $myUnit->id,
        ]);

        $ticket = $this->createTicket(['subject' => 'تیکت با وظیفه مجاز', 'task_id' => $todo->id]);

        // #847 guard, #1176 shape: rendered output, not relation introspection.
        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->assertSet('showModal', true)
            ->assertSee('وظیفه خودم در دسترس')
            ->assertSee('وظیفه مرتبط:');
    }

    public function test_destination_viewer_sees_the_ticket_but_not_the_creators_task(): void
    {
        // The deliberate consequence of the #847 decision: the task block is
        // gated on the VIEWER's scope, so a recipient who cannot reach the
        // creator's todo sees the ticket with no task details. The ticket
        // itself is never hidden. Pinned so this stays a stated contract —
        // the alternative (gating on the ticket's own unit as well) was
        // considered and rejected, since it would re-expose the creator's
        // todo to the destination unit.
        ['user' => $creator, 'unit' => $creatorUnit] = $this->createUserWithUnit(['create_ticket']);

        $destination = Unit::create(['name' => 'واحد گیرنده', 'is_active' => true, 'can_receive_tickets' => true]);
        $creatorTodo = Todo::create([
            'title' => 'وظیفه سازنده',
            'start_at' => now(),
            'end_at' => now()->addWeek(),
            'is_completed' => false,
            'unit_id' => $creatorUnit->id,
        ]);

        $ticket = $this->createTicket([
            // `createTicket()` reads `unit`/`user` for its defaults but also
            // merges them into the create array, where they are NOT fillable
            // and are silently dropped. The real columns must be set, or the
            // ticket lands in `Unit::first()` (the creator's unit) and the
            // viewer cannot see it at all.
            'unit_id' => $destination->id,
            'user_id' => $creator->id,
            'subject' => 'تیکت بین دو واحد',
            'task_id' => $creatorTodo->id,
        ]);

        // The recipient needs `view_assigned_tickets` or the inbox page itself is
        // gated off and `showTicket` never runs — the assertion would then be
        // passing for the wrong reason.
        $viewer = $this->createUserOnUnit($destination);
        $viewer->givePermissionTo('view_assigned_tickets');

        $this->actingAs($viewer);

        // `accessibleUnitIds()` reads `current_unit_id` first and only falls
        // back to the pivot when the session has none. Without this the viewer
        // resolves an empty scope and `showTicket` returns early — the modal
        // would never open and the assertion below would fail for the wrong
        // reason (an unseeded context, not the task gate).
        Session::put('current_unit_id', $destination->id);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->assertSet('showModal', true)
            ->assertSet('showingTicketId', $ticket->id)
            ->assertSee('تیکت بین دو واحد')
            ->assertDontSee('وظیفه سازنده');
    }

    // =====================================================================
    // S8 — acceptTicket
    // =====================================================================

    public function test_accept_ticket(): void
    {
        // Issue #1029: accept now needs create_ticket (like the API) and the
        // caller must be the ticket's current assignee (#529).
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'create_ticket']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'created', 'current_assignee_id' => $user->id]);

        Livewire::test('tickets.inbox')
            ->set('targetUnitId', 777)
            ->set('forwardNote', 'یادداشت پیش‌نویس')
            ->call('acceptTicket', $ticket->id)
            // #1564: assert the success toast's TITLE — `assertDispatched('swal')`
            // with no payload also passes when the dispatch is dropped entirely.
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت پذیرفته شد';
            })
            ->assertSet('showModal', false)
            // closeDetail() is part of the success cut: it must still reset the
            // flow state on the winning branch.
            ->assertSet('targetUnitId', null)
            ->assertSet('forwardNote', '');

        $ticket->refresh();
        $this->assertSame('accepted', $ticket->status);
        $this->assertSame($user->id, $ticket->current_assignee_id);
        $this->assertNotNull($ticket->accepted_at);
        $this->assertDatabaseHas('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'accepted',
        ]);
    }

    public function test_accept_ticket_loses_race_when_status_changed_under_lock(): void
    {
        // #1564: the row moved from `created` to `accepted` between the
        // component's read (:350) and its FOR UPDATE probe. The loser must get
        // the warning only — never the success toast (which would replace the
        // warning before it renders) and never closeDetail().
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'create_ticket']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'created', 'current_assignee_id' => $user->id]);

        $this->fakeLockedTicketRow((object) [
            'id' => $ticket->id,
            'unit_id' => $ticket->unit_id,
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
        ]);

        Livewire::test('tickets.inbox')
            ->set('targetUnitId', 777)
            ->call('acceptTicket', $ticket->id)
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت قبلاً پذیرفته شده است';
            })
            ->assertNotDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت پذیرفته شد';
            })
            // Unchanged relative to before the call: the modal is closed and
            // closeDetail() must not have reset the flow state.
            ->assertSet('showModal', false)
            ->assertSet('targetUnitId', 777);

        $ticket->refresh();
        $this->assertSame('created', $ticket->status);
        $this->assertNull($ticket->accepted_at);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'accepted',
        ]);
    }

    public function test_accept_ticket_loses_race_when_assignee_changed_under_lock(): void
    {
        // #1564 review §2: assign() / forward() can move current_assignee_id
        // WITHOUT changing the status value, so comparing status alone would
        // let the earlier reader accept a ticket now assigned to a teammate —
        // the seizure #529 exists to prevent, one transaction deeper.
        ['user' => $expert, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'create_ticket']);

        $teammate = $this->createUserOnUnit($unit);

        $ticket = $this->createTicket([
            'unit' => $unit,
            'status' => 'forwarded',
            'current_assignee_id' => $expert->id,
        ]);

        $this->actingAs($expert);
        $this->fakeLockedTicketRow((object) [
            'id' => $ticket->id,
            'unit_id' => $ticket->unit_id,
            'status' => 'forwarded',                 // unchanged
            'current_assignee_id' => $teammate->id,  // moved under us
        ]);

        Livewire::test('tickets.inbox')
            ->set('targetUnitId', 777)
            ->call('acceptTicket', $ticket->id)
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت قبلاً پذیرفته شده است';
            })
            ->assertNotDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت پذیرفته شد';
            })
            ->assertSet('showModal', false)
            ->assertSet('targetUnitId', 777);

        $ticket->refresh();
        $this->assertSame('forwarded', $ticket->status);
        $this->assertSame($expert->id, $ticket->current_assignee_id);
        $this->assertNull($ticket->accepted_at);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'accepted',
        ]);
    }

    public function test_accept_ticket_loses_race_when_row_vanished_under_lock(): void
    {
        // #1564: a DELETE (/api/tickets/{ticket}) between :350 and the lock
        // leaves nothing to lock. That is a loss, not a 500 from $locked[0].
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'create_ticket']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'created', 'current_assignee_id' => $user->id]);

        $this->fakeLockedTicketRow(null);

        Livewire::test('tickets.inbox')
            ->set('targetUnitId', 777)
            ->call('acceptTicket', $ticket->id)
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت قبلاً پذیرفته شده است';
            })
            ->assertNotDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت پذیرفته شد';
            })
            ->assertSet('showModal', false)
            ->assertSet('targetUnitId', 777);

        $ticket->refresh();
        $this->assertSame('created', $ticket->status);
        $this->assertNull($ticket->accepted_at);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'accepted',
        ]);
    }

    public function test_accept_ticket_already_accepted_warning(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'create_ticket']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id]);

        Livewire::test('tickets.inbox')
            ->call('acceptTicket', $ticket->id)
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت قبلاً پذیرفته شده است';
            });

        $ticket->refresh();
        $this->assertSame('accepted', $ticket->status);
    }

    public function test_accept_ticket_out_of_scope_404(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'create_ticket']);
        $this->actingAs($user);

        $otherUnit = Unit::create(['name' => 'واحد دیگر']);
        $other = $this->createTicket(['unit' => $otherUnit, 'status' => 'created', 'current_assignee_id' => $user->id]);

        Livewire::test('tickets.inbox')
            ->call('acceptTicket', $other->id)
            ->assertSet('showModal', false);

        $other->refresh();
        $this->assertSame('created', $other->status);
    }

    public function test_accept_ticket_without_create_ticket_is_forbidden(): void
    {
        // Issue #1029: accept is a create_ticket mutation, mirroring the API
        // (routes/api.php:153-154). The /inbox route only requires
        // view_assigned_tickets, so a read-only inbox member must be stopped
        // inside the component.
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'created', 'current_assignee_id' => $user->id]);

        Livewire::test('tickets.inbox')
            ->call('acceptTicket', $ticket->id)
            ->assertForbidden();

        $ticket->refresh();
        $this->assertSame('created', $ticket->status);
        $this->assertSame($user->id, $ticket->current_assignee_id);
        $this->assertNull($ticket->accepted_at);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'accepted',
        ]);
    }

    public function test_accept_ticket_referred_to_another_expert_is_rejected(): void
    {
        // Issue #1029 / #529: two experts in one unit must not be able to seize
        // each other's tickets. Before the fix, any unit member could accept a
        // ticket referred to a teammate and overwrite current_assignee_id.
        ['user' => $expert, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'create_ticket']);

        $teammate = $this->createUserOnUnit($unit);
        $teammate->givePermissionTo(['view_assigned_tickets', 'create_ticket']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $ticket = $this->createTicket([
            'unit' => $unit,
            'status' => 'forwarded',
            'current_assignee_id' => $teammate->id,
        ]);

        $this->actingAs($expert);

        Livewire::test('tickets.inbox')
            ->call('acceptTicket', $ticket->id)
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'فقط کارشناس ارجاع‌شده می‌تواند این تیکت را بپذیرد.';
            });

        $ticket->refresh();
        $this->assertSame('forwarded', $ticket->status);
        $this->assertSame($teammate->id, $ticket->current_assignee_id);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'accepted',
        ]);
    }

    public function test_accept_non_assignee_is_rejected_on_web_and_api(): void
    {
        // Issue #1029: web and API must reach the same verdict for a
        // non-assignee so the two surfaces cannot drift apart again.
        ['user' => $assignee, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'create_ticket']);

        $outsider = $this->createUserOnUnit($unit);
        $outsider->givePermissionTo(['view_assigned_tickets', 'create_ticket']);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $ticket = $this->createTicket([
            'unit' => $unit,
            'status' => 'forwarded',
            'current_assignee_id' => $assignee->id,
        ]);

        $token = $this->createApiToken($outsider, ['tickets:read', 'tickets:write']);
        $this->apiPost("/api/tickets/{$ticket->id}/accept", [], $token)
            ->assertStatus(403)
            ->assertJson(['message' => 'Only the assigned user can accept this ticket.']);

        $this->actingAs($outsider);
        Livewire::test('tickets.inbox')->call('acceptTicket', $ticket->id);

        $ticket->refresh();
        $this->assertSame('forwarded', $ticket->status);
        $this->assertSame($assignee->id, $ticket->current_assignee_id);
    }

    // =====================================================================
    // S9 — rejectTicket
    // =====================================================================

    public function test_reject_ticket(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'created']);

        Livewire::test('tickets.inbox')
            ->call('rejectTicket', $ticket->id)
            ->assertDispatched('swal');

        $ticket->refresh();
        $this->assertSame('rejected', $ticket->status);
        $this->assertDatabaseHas('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'rejected',
        ]);
    }

    public function test_reject_last_open_ticket_completes_the_parent_task(): void
    {
        // #1990: rejecting the last open ticket is deterministic, not a race —
        // the parent ends with zero open tickets and the same locked decision
        // that completion uses must complete it.
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $todo = Todo::create([
            'title' => 'وظیفه تست',
            'start_at' => now(),
            'is_completed' => false,
            'unit_id' => $user->units()->first()->id,
        ]);

        $ticket = $this->createTicket([
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
            'task_id' => $todo->id,
        ]);

        Livewire::test('tickets.inbox')
            ->call('rejectTicket', $ticket->id)
            ->assertDispatched('swal');

        $this->assertSame('rejected', $ticket->fresh()->status);
        $this->assertTrue($todo->fresh()->is_completed);
    }

    public function test_reject_does_not_complete_parent_task_while_another_ticket_is_open(): void
    {
        // #1990: the decision still counts open siblings — a reject must not
        // complete a parent that has work left.
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $todo = Todo::create([
            'title' => 'وظیفه تست',
            'start_at' => now(),
            'is_completed' => false,
            'unit_id' => $user->units()->first()->id,
        ]);

        $ticket = $this->createTicket([
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
            'task_id' => $todo->id,
        ]);
        $this->createTicket(['status' => 'created', 'task_id' => $todo->id]);

        Livewire::test('tickets.inbox')
            ->call('rejectTicket', $ticket->id)
            ->assertDispatched('swal');

        $this->assertSame('rejected', $ticket->fresh()->status);
        $this->assertFalse($todo->fresh()->is_completed);
    }

    // =====================================================================
    // Issue #1609 — rejectTicket() keeps terminal states terminal
    // =====================================================================

    public function test_reject_completed_ticket_is_blocked(): void
    {
        // #1609: rejectTicket() had no status predicate at all, so the inbox
        // could resurrect a closed ticket — a `completed` row went back to
        // `rejected` while completed_at stayed behind. Archiving is one-way
        // (#929), so a terminal state must be a loss, not a write.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket([
            'unit' => $unit,
            'status' => 'completed',
            'completed_at' => now(),
            'current_assignee_id' => $user->id,
        ]);

        Livewire::test('tickets.inbox')
            ->call('rejectTicket', $ticket->id)
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت قابل رد شدن نیست';
            })
            ->assertNotDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت با موفقیت رد شد';
            });

        $ticket->refresh();
        $this->assertSame('completed', $ticket->status);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'rejected',
        ]);
    }

    public function test_reject_archived_ticket_is_blocked(): void
    {
        // #1609 / #929: archive is `completed` + archived_at, stamped one-way.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket([
            'unit' => $unit,
            'status' => 'completed',
            'completed_at' => now(),
            'archived_at' => now(),
        ]);

        Livewire::test('tickets.inbox')
            ->call('rejectTicket', $ticket->id)
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت قابل رد شدن نیست';
            });

        $ticket->refresh();
        $this->assertSame('completed', $ticket->status);
        $this->assertNotNull($ticket->archived_at);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'rejected',
        ]);
    }

    public function test_reject_already_rejected_ticket_is_noop(): void
    {
        // #1609: `rejected` is terminal too — a second reject must not rewrite
        // the row or append a duplicate activity.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['unit' => $unit, 'status' => 'rejected']);
        $rejectedAt = $ticket->updated_at;

        Livewire::test('tickets.inbox')
            ->call('rejectTicket', $ticket->id)
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت قابل رد شدن نیست';
            });

        $ticket->refresh();
        $this->assertSame('rejected', $ticket->status);
        $this->assertEquals($rejectedAt, $ticket->updated_at);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'rejected',
        ]);
    }

    public function test_reject_open_ticket_still_works_for_every_live_status(): void
    {
        // #1609: the guard must not narrow the happy path — `created`,
        // `forwarded` and `accepted` all remain rejectable.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        foreach (['created', 'forwarded', 'accepted'] as $status) {
            $ticket = $this->createTicket(['unit' => $unit, 'status' => $status]);

            Livewire::test('tickets.inbox')
                ->call('rejectTicket', $ticket->id)
                ->assertDispatched('swal', function ($name, $params) {
                    return ($params[0]['title'] ?? '') === 'تیکت با موفقیت رد شد';
                });

            $ticket->refresh();
            $this->assertSame('rejected', $ticket->status, "reject from {$status} must still work");
            $this->assertDatabaseHas('task_activities', [
                'ticket_id' => $ticket->id,
                'action' => 'rejected',
            ]);
        }
    }

    public function test_reject_does_not_overwrite_current_assignee(): void
    {
        // #1609: the rejecter was written into current_assignee_id, erasing the
        // assignment. The activity row's user_id is the rejecter record.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $assignee = $this->createUserOnUnit($unit);

        $ticket = $this->createTicket([
            'unit' => $unit,
            'status' => 'accepted',
            'current_assignee_id' => $assignee->id,
        ]);

        Livewire::test('tickets.inbox')->call('rejectTicket', $ticket->id);

        $ticket->refresh();
        $this->assertSame('rejected', $ticket->status);
        $this->assertSame($assignee->id, $ticket->current_assignee_id);
    }

    // =====================================================================
    // S10 — forward validates targetUnitId
    // =====================================================================

    public function test_forward_validates_target_unit_id(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'created']);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->call('forward')
            ->assertHasErrors(['targetUnitId' => 'required']);
    }

    public function test_forward_updates_unit_and_creates_activity(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $ticket = $this->createTicket(['status' => 'created']);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('targetUnitName', $target->name)
            ->set('forwardNote', 'لطفا بررسی شود')
            ->call('forward')
            ->assertDispatched('swal');

        $ticket->refresh();
        $this->assertSame('forwarded', $ticket->status);
        $this->assertSame($target->id, $ticket->unit_id);
        $this->assertNull($ticket->current_assignee_id);
        $this->assertDatabaseHas('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    public function test_forward_failure_is_reported_and_shows_generic_toast(): void
    {
        // #1980: the catch used to swallow the exception with no report/log.
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $ticket = $this->createTicket(['status' => 'created']);
        $originalUnitId = $ticket->unit_id;

        // Failure seam of TicketsInboxAttachmentAtomicityTest: a model event,
        // never a raw SQL error (RefreshDatabase → SAVEPOINT).
        TaskActivity::creating(function (): void {
            throw new \RuntimeException('boom-forward');
        });

        Exceptions::fake();
        Log::spy();

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('targetUnitName', $target->name)
            ->set('forwardNote', 'یادداشت تست')
            ->call('forward')
            ->assertDispatched('swal', fn ($name, $params) => ($params[0]['title'] ?? '') === 'خطا در انجام عملیات');

        Exceptions::assertReported(\RuntimeException::class);
        Exceptions::assertReportedCount(1);

        Log::shouldHaveReceived('error')
            ->once()
            ->with('TicketsInboxFlow::forward failed', \Mockery::on(function (array $context) use ($ticket): bool {
                return $context['ticket_id'] === $ticket->id
                    && $context['action'] === 'forward'
                    && $context['exception'] instanceof \RuntimeException;
            }));

        $ticket->refresh();
        $this->assertSame('created', $ticket->status);
        $this->assertSame($originalUnitId, $ticket->unit_id);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $ticket->id]);
    }

    // =====================================================================
    // Issue #818 — forward/submitAction gated on manage_unit_tickets
    // =====================================================================

    public function test_forward_without_permission_is_forbidden(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $ticket = $this->createTicket(['status' => 'created']);
        $originalUnitId = $ticket->unit_id;

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->call('forward')
            ->assertForbidden();

        $ticket->refresh();
        $this->assertSame($originalUnitId, $ticket->unit_id);
        $this->assertSame('created', $ticket->status);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    public function test_submit_action_forward_without_permission_is_forbidden(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $ticket = $this->createTicket(['status' => 'accepted']);
        $originalUnitId = $ticket->unit_id;

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('completionNote', 'ارسال به مقصد')
            ->call('submitAction')
            ->assertForbidden();

        $ticket->refresh();
        $this->assertSame($originalUnitId, $ticket->unit_id);
        $this->assertSame('accepted', $ticket->status);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    public function test_submit_action_completes_without_permission_is_forbidden(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'accepted']);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('completionNote', 'گزارش نهایی تست')
            ->call('submitAction')
            ->assertForbidden();

        $ticket->refresh();
        $this->assertSame('accepted', $ticket->status);
        $this->assertNull($ticket->completed_at);
    }

    public function test_reject_ticket_without_permission_is_forbidden(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'created']);

        Livewire::test('tickets.inbox')
            ->call('rejectTicket', $ticket->id)
            ->assertForbidden();

        $ticket->refresh();
        $this->assertSame('created', $ticket->status);
    }

    /**
     * #2344 F9: the bulk candidate query locks multiple ticket rows with
     * FOR UPDATE and had no ORDER BY, unlike every other multi-row lock in the
     * codebase. Two overlapping bulks could acquire the same rows in opposite
     * planner order and deadlock.
     */
    public function test_bulk_action_locks_ticket_candidates_in_id_order(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket([
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
        ]);

        /** @var list<string> $queries */
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$ticket->id])
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction');

        $lock = collect($queries)->first(
            fn (string $sql): bool => str_starts_with(ltrim($sql), 'select')
                && str_contains($sql, 'from "tickets"')
                && str_contains($sql, 'for update')
        );

        $this->assertNotNull($lock, 'the bulk action must lock ticket candidates FOR UPDATE');
        $this->assertStringContainsString(
            'order by "id"',
            $lock,
            'the bulk ticket lock must order rows by id to avoid planner-order deadlocks: '.$lock
        );
    }

    public function test_bulk_complete_without_permission_is_forbidden(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'accepted']);

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$ticket->id])
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertForbidden();

        $ticket->refresh();
        $this->assertSame('accepted', $ticket->status);
    }

    /**
     * #1624: the bulk `forward` branch unassigns tickets in bulk — the same
     * state change the single-ticket `forward()` gates on
     * `manage_unit_tickets`. An expert (view-only inbox) must not be able to
     * reach it through the Livewire mutator.
     */
    public function test_bulk_forward_without_permission_is_forbidden(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets']);
        $this->actingAs($user);

        $this->assertFalse($user->can('manage_unit_tickets'));

        $ticket = $this->createTicket([
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
        ]);

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$ticket->id])
            ->set('bulkAction', 'forward')
            ->call('executeBulkAction')
            ->assertForbidden();

        $ticket->refresh();
        $this->assertSame('accepted', $ticket->status);
        $this->assertSame($user->id, $ticket->current_assignee_id);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    /**
     * #1624: the select-all expansion is the same mutator, so the gate must
     * close that path too — no ticket in scope may be forwarded.
     */
    public function test_bulk_forward_via_select_all_without_permission_is_forbidden(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets']);
        $this->actingAs($user);

        $this->assertFalse($user->can('manage_unit_tickets'));

        $ticket = $this->createTicket(['status' => 'created']);

        Livewire::test('tickets.inbox')
            ->call('toggleSelectAll')
            ->assertSet('selectAll', true)
            ->set('bulkAction', 'forward')
            ->call('executeBulkAction')
            ->assertForbidden();

        $ticket->refresh();
        $this->assertSame('created', $ticket->status);
        $this->assertNull($ticket->current_assignee_id);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    public function test_expert_can_accept_and_complete_single_and_bulk_without_manage_unit_tickets(): void
    {
        ['user' => $expert] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets']);
        $this->actingAs($expert);

        $this->assertFalse($expert->can('manage_unit_tickets'));

        $single = $this->createTicket(['status' => 'forwarded', 'current_assignee_id' => $expert->id]);

        Livewire::test('tickets.inbox')
            ->call('acceptTicket', $single->id)
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت پذیرفته شد';
            });

        $single->refresh();
        $this->assertSame('accepted', $single->status);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $single->id)
            ->set('completionNote', 'گزارش تکمیل تکی کارشناس')
            ->call('submitAction')
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'عملیات موفق';
            });

        $single->refresh();
        $this->assertSame('completed', $single->status);
        $this->assertNotNull($single->completed_at);

        $bulk = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $expert->id]);

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$bulk->id])
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertDispatched('swal');

        $bulk->refresh();
        $this->assertSame('completed', $bulk->status);
        $this->assertNotNull($bulk->completed_at);
    }

    public function test_expert_without_manage_unit_tickets_still_cannot_forward_or_reject_single_or_bulk(): void
    {
        ['user' => $expert] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets']);
        $this->actingAs($expert);

        $this->assertFalse($expert->can('manage_unit_tickets'));

        $target = $this->createTargetUnit();
        $ticket = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $expert->id]);
        $originalUnitId = $ticket->unit_id;

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->call('forward')
            ->assertForbidden();

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('completionNote', 'تلاش ارجاع تکی کارشناس')
            ->call('submitAction')
            ->assertForbidden();

        Livewire::test('tickets.inbox')
            ->call('rejectTicket', $ticket->id)
            ->assertForbidden();

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$ticket->id])
            ->set('bulkAction', 'forward')
            ->set('bulkTargetUnitId', $target->id)
            ->call('executeBulkAction')
            ->assertForbidden();

        $ticket->refresh();
        $this->assertSame('accepted', $ticket->status);
        $this->assertSame($originalUnitId, $ticket->unit_id);
        $this->assertSame($expert->id, $ticket->current_assignee_id);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    public function test_forward_to_unit_that_cannot_receive_tickets_is_rejected(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد غیرقابل دریافت',
            'is_active' => true,
            'can_receive_tickets' => false,
        ]);
        $ticket = $this->createTicket(['status' => 'created']);
        $originalUnitId = $ticket->unit_id;

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->call('forward')
            ->assertHasErrors(['targetUnitId']);

        $ticket->refresh();
        $this->assertSame($originalUnitId, $ticket->unit_id);
    }

    public function test_submit_action_forward_to_unit_that_cannot_receive_tickets_is_rejected(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد غیرقابل دریافت دو',
            'is_active' => true,
            'can_receive_tickets' => false,
        ]);
        $ticket = $this->createTicket(['status' => 'accepted']);
        $originalUnitId = $ticket->unit_id;

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('completionNote', 'ارسال به مقصد')
            ->call('submitAction')
            ->assertHasErrors(['targetUnitId']);

        $ticket->refresh();
        $this->assertSame($originalUnitId, $ticket->unit_id);
        $this->assertSame('accepted', $ticket->status);
    }

    public function test_forward_to_inactive_unit_is_rejected(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد غیرفعال',
            'is_active' => false,
            'can_receive_tickets' => true,
        ]);
        $ticket = $this->createTicket(['status' => 'created']);
        $originalUnitId = $ticket->unit_id;

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->call('forward')
            ->assertHasErrors(['targetUnitId']);

        $ticket->refresh();
        $this->assertSame($originalUnitId, $ticket->unit_id);
    }

    /**
     * #2307 (audit #2266 F-12): the adapter validates the destination before
     * the transition transaction. Flip the unit off on the ticket lock the
     * service takes first — the exact window between validation and the
     * destination lock — and the forward must be refused with the shared
     * destination message instead of moving the ticket.
     */
    private function flipTargetOnNextTicketLock(Unit $target, bool &$flipped): void
    {
        DB::listen(function ($query) use ($target, &$flipped): void {
            if ($flipped) {
                return;
            }

            $sql = strtolower($query->sql);

            if (! str_contains($sql, 'for update')) {
                return;
            }

            if (! str_contains($sql, 'from "tickets"') && ! str_contains($sql, 'from tickets')) {
                return;
            }

            $flipped = true;
            DB::table('units')->where('id', $target->id)->update(['can_receive_tickets' => false]);
        });
    }

    public function test_forward_refuses_a_destination_toggled_off_before_the_lock(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit('واحد مقصد مسابقه');
        $ticket = $this->createTicket(['status' => 'created']);
        $originalUnitId = $ticket->unit_id;

        $flipped = false;
        $this->flipTargetOnNextTicketLock($target, $flipped);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('forwardNote', 'یادداشت')
            ->call('forward')
            ->assertDispatched('swal', fn ($name, $params) => ($params[0]['title'] ?? '') === TicketTargetUnit::INELIGIBLE_REFUSAL);

        $this->assertTrue($flipped);

        $ticket->refresh();
        $this->assertSame($originalUnitId, $ticket->unit_id);
        $this->assertSame('created', $ticket->status);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
        $this->assertSame(0, DB::table('notifications')->where('type', 'ticket_forwarded')->count());
    }

    public function test_submit_action_forward_refuses_a_destination_toggled_off_before_the_lock(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit('واحد مقصد مسابقه دو');
        $ticket = $this->createTicket(['status' => 'accepted']);
        $originalUnitId = $ticket->unit_id;

        $flipped = false;
        $this->flipTargetOnNextTicketLock($target, $flipped);

        $component = Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('completionNote', 'ارسال به مقصد')
            ->call('submitAction')
            ->assertHasErrors(['completionNote']);

        $this->assertTrue($flipped);
        $this->assertSame(
            TicketTargetUnit::INELIGIBLE_REFUSAL,
            $component->errors()->first('completionNote'),
        );

        $ticket->refresh();
        $this->assertSame($originalUnitId, $ticket->unit_id);
        $this->assertSame('accepted', $ticket->status);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    public function test_bulk_forward_refuses_a_destination_toggled_off_before_the_lock(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit('واحد مقصد مسابقه سه');
        $recipient = $this->createUserOnUnit($target);
        $ticket = $this->createTicket(['status' => 'created', 'current_assignee_id' => $user->id]);
        $originalUnitId = $ticket->unit_id;

        $flipped = false;
        $this->flipTargetOnNextTicketLock($target, $flipped);

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$ticket->id])
            ->set('bulkAction', 'forward')
            ->set('bulkTargetUnitId', $target->id)
            ->call('executeBulkAction')
            ->assertDispatched('swal', fn ($name, $params) => ($params[0]['title'] ?? '') === TicketTargetUnit::INELIGIBLE_REFUSAL);

        $this->assertTrue($flipped);

        $ticket->refresh();
        $this->assertSame($originalUnitId, $ticket->unit_id);
        $this->assertSame('created', $ticket->status);
        $this->assertSame($user->id, $ticket->current_assignee_id);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
        $this->assertSame(0, DB::table('notifications')
            ->where('user_id', $recipient->id)
            ->where('type', 'ticket_forwarded')
            ->count());
    }

    public function test_forward_records_target_unit_in_activity(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit('واحد ثبت فعالیت');
        $ticket = $this->createTicket(['status' => 'created']);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('forwardNote', 'لطفا بررسی شود')
            ->call('forward');

        $this->assertDatabaseHas('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
            'to_unit_id' => $target->id,
        ]);
    }

    public function test_forward_ignores_client_supplied_target_unit_name(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit('واحد واقعی');
        $ticket = $this->createTicket(['status' => 'created']);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('targetUnitName', 'واحد جعلی مهاجم')
            ->call('forward');

        $activity = TaskActivity::where('ticket_id', $ticket->id)
            ->where('action', 'forwarded')
            ->firstOrFail();

        $this->assertStringContainsString($target->name, $activity->description);
        $this->assertStringNotContainsString('جعلی', $activity->description);
    }

    public function test_select_target_unit_resolves_name_server_side(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit('واحد معتبر مقصد');

        Livewire::test('tickets.inbox')
            ->call('selectTargetUnit', $target->id, 'نام جعلی که کلاینت فرستاد')
            ->assertSet('targetUnitId', $target->id)
            ->assertSet('targetUnitName', 'واحد معتبر مقصد');
    }

    /**
     * #818 (correction 4) / #1055 step 2: the destination unit is display state
     * the picker writes through `selectTargetUnit()`, never URL state. A crafted
     * `?targetUnitId=` link once pre-selected a unit the caller never picked, and
     * `targetUnitName` travelled into the audit trail verbatim. Those properties
     * now live in `TicketsInboxFlow`, so this pins that they did not carry a
     * `#[Url]` binding with them.
     */
    public function test_target_unit_is_not_settable_from_the_query_string(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();

        Livewire::withQueryParams([
            'targetUnitId' => $target->id,
            'targetUnitName' => 'واحد جعلی',
        ])->test('tickets.inbox')
            ->assertSet('targetUnitId', null)
            ->assertSet('targetUnitName', '');

        // Control: the `#[Url]` filter state *does* read the query string, so the
        // assertions above are about the flow properties, not about
        // withQueryParams() being a no-op.
        Livewire::withQueryParams(['statusFilter' => 'completed'])
            ->test('tickets.inbox')
            ->assertSet('statusFilter', 'completed');
    }

    public function test_submit_action_target_unit_id_is_validated(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'accepted']);
        $originalUnitId = $ticket->unit_id;

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('targetUnitId', 99999)
            ->set('completionNote', 'ارسال به واحد نامعتبر')
            ->call('submitAction')
            ->assertHasErrors(['targetUnitId']);

        $ticket->refresh();
        $this->assertSame($originalUnitId, $ticket->unit_id);
        $this->assertSame('accepted', $ticket->status);
    }

    public function test_accept_ticket_still_allowed_for_expert_without_manage_unit_tickets(): void
    {
        // #1029: the expert role holds create_ticket (not manage_unit_tickets)
        // and may accept a ticket referred to it — the gate must stay
        // create_ticket, or the role loses accept entirely.
        ['user' => $user] = $this->createUserWithUnit(['create_ticket', 'view_assigned_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'forwarded', 'current_assignee_id' => $user->id]);

        Livewire::test('tickets.inbox')
            ->call('acceptTicket', $ticket->id)
            ->assertDispatched('swal');

        $ticket->refresh();
        $this->assertSame('accepted', $ticket->status);
        $this->assertSame($user->id, $ticket->current_assignee_id);
    }

    public function test_forward_notifies_target_unit_like_submit_action_does(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit('واحد اعلان تست');
        $recipient = $this->createUserOnUnit($target);

        $ticket = $this->createTicket(['status' => 'created']);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('forwardNote', 'لطفا بررسی شود')
            ->call('forward');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $recipient->id,
            'type' => 'ticket_forwarded',
            'title' => 'تیکت ارجاع شد',
        ]);
    }

    public function test_forward_controls_hidden_without_manage_unit_tickets(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'accepted']);

        // The completion modal itself is always in the DOM (x-modal hides it with
        // CSS), so the contract to assert is the bulk bar and the row button that
        // OPEN it — submitAction() is what actually refuses, server-side.
        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$ticket->id])
            ->assertDontSee('تکمیل دسته‌ای')
            ->assertDontSee('ارجاع دسته‌ای')
            ->assertSee('لغو انتخاب');

        Livewire::test('tickets.inbox')
            ->assertDontSee('تکمیل دسته‌ای');

        $ticket->refresh();
        $this->assertSame('accepted', $ticket->status);
    }

    public function test_forward_controls_visible_with_manage_unit_tickets(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'accepted']);

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$ticket->id])
            ->assertSee('تکمیل دسته‌ای')
            ->assertSee('ارجاع دسته‌ای');

        $ticket->refresh();
        $this->assertSame('accepted', $ticket->status);
    }

    // =====================================================================
    // S11 — bulk actions
    // =====================================================================

    public function test_bulk_actions(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        // #1686: bulk `complete` only closes accepted, self-assigned tickets.
        $t1 = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id, 'subject' => 'تیکت یک']);
        $t2 = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id, 'subject' => 'تیکت دو']);
        $t3 = $this->createTicket(['status' => 'accepted', 'subject' => 'تیکت سه']);

        // toggleTicketSelection
        Livewire::test('tickets.inbox')
            ->call('toggleTicketSelection', $t1->id)
            ->call('toggleTicketSelection', $t2->id)
            ->assertSet('selectedTickets', [$t1->id, $t2->id])
            ->call('toggleTicketSelection', $t1->id)
            ->assertSet('selectedTickets', [$t2->id]);

        // openBulkModal with no selection => warning
        Livewire::test('tickets.inbox')
            ->call('openBulkModal', 'complete')
            ->assertSet('showBulkModal', false)
            ->assertDispatched('swal');

        // executeBulkAction: complete
        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$t1->id, $t2->id])
            ->set('bulkAction', 'complete')
            ->set('bulkNote', 'پایان دسته‌ای')
            ->call('executeBulkAction')
            ->assertDispatched('swal');

        $t1->refresh();
        $t2->refresh();
        $this->assertSame('completed', $t1->status);
        $this->assertSame('completed', $t2->status);
        $this->assertNotNull($t1->completed_at);
        $this->assertNotNull($t2->completed_at);

        $this->assertDatabaseHas('task_activities', [
            'ticket_id' => $t1->id,
            'action' => 'completed',
        ]);
        $this->assertDatabaseHas('task_activities', [
            'ticket_id' => $t2->id,
            'action' => 'completed',
        ]);

        // toggleSelectAll (#1040: the flag is the whole state — the ledger
        // `selectedTickets` must stay empty, the old code loaded EVERY open
        // ticket id into the public array and shipped it each roundtrip).
        Livewire::test('tickets.inbox')
            ->call('toggleSelectAll')
            ->assertSet('selectAll', true)
            ->assertSet('selectedTickets', [])
            ->call('toggleSelectAll')
            ->assertSet('selectAll', false)
            ->assertSet('selectedTickets', []);

        // bulk forward (#1690: a destination is mandatory and the ticket moves)
        $t4 = $this->createTicket(['status' => 'created', 'subject' => 'تیکت چهار']);
        $forwardTarget = $this->createTargetUnit();

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$t4->id])
            ->set('bulkAction', 'forward')
            ->set('bulkTargetUnitId', $forwardTarget->id)
            ->call('executeBulkAction')
            ->assertDispatched('swal');

        $t4->refresh();
        $this->assertSame('forwarded', $t4->status);
        $this->assertSame($forwardTarget->id, $t4->unit_id);
        $this->assertDatabaseHas('task_activities', [
            'ticket_id' => $t4->id,
            'action' => 'forwarded',
            'to_unit_id' => $forwardTarget->id,
        ]);
    }

    // =====================================================================
    // #1040 — «انتخاب همه» is server-expanded against the page's ACTIVE
    // filter/search, and the snapshot ledger stays empty the whole time
    // =====================================================================

    /**
     * The core of the #1040 approved semantics: after `toggleSelectAll()` the
     * ledger is empty, `executeBulkAction` expands «همه» ON THE SERVER against
     * the active tab (pending = created|forwarded) and the active search, and
     * the effect is asserted on the DATABASE (rows changed, task activity
     * written) — not on component state (#936). A ticket hidden by the search
     * and a ticket outside the active tab must both stay untouched; the
     * pre-#1040 behaviour selected every reachable created/forwarded/accepted
     * ticket regardless of what the operator had filtered.
     */
    public function test_select_all_expands_on_the_server_against_the_active_filter(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        // In the active search AND in the active tab (#1686: completion only
        // applies to accepted, self-assigned tickets, so the tab is `accepted`).
        $inScope = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id, 'subject' => 'دارای مارکر']);
        // In the tab but hidden by the active search — «انتخاب همه» must respect it.
        $hiddenBySearch = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id, 'subject' => 'بدون عبارت خاص']);
        // Found by the search but outside the active tab (accepted).
        $outsideTab = $this->createTicket(['status' => 'created', 'subject' => 'دارای مارکر']);

        Livewire::test('tickets.inbox')
            ->set('statusFilter', 'accepted')
            ->set('search', 'دارای مارکر')
            ->call('toggleSelectAll')
            ->assertSet('selectAll', true)
            ->assertSet('selectedTickets', [])
            // The server-side count respects the SAME filter/search.
            ->assertSee('1 تیکت انتخاب شده')
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction');

        $this->assertSame('completed', $inScope->fresh()->status);
        $this->assertSame('accepted', $hiddenBySearch->fresh()->status);
        $this->assertSame('created', $outsideTab->fresh()->status);

        $this->assertDatabaseHas('task_activities', ['ticket_id' => $inScope->id, 'action' => 'completed']);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $hiddenBySearch->id, 'action' => 'completed']);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $outsideTab->id, 'action' => 'completed']);
    }

    /**
     * The conflict order the expert plan pinned: a MANUAL pick → «انتخاب همه»
     * → un-picking one row. Select-all clears the manual ledger (the manual
     * picks are subsumed by «همه»), the subsequent un-pick becomes an
     * EXCLUSION, and the bulk action completes everything except that
     * excluded row — asserted on the database, not on component state (#936).
     */
    public function test_select_all_then_manually_unpicked_row_is_excluded(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        // #1686: completion only applies to accepted, self-assigned tickets,
        // so the active tab is `accepted` — otherwise select-all resolves zero.
        $t1 = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id, 'subject' => 'تیکت یک']);
        $t2 = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id, 'subject' => 'تیکت دو']);
        $t3 = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id, 'subject' => 'تیکت سه']);

        Livewire::test('tickets.inbox')
            ->set('statusFilter', 'accepted')
            // ۱. a manual pick (ledger = inclusions)
            ->call('toggleTicketSelection', $t1->id)
            ->assertSet('selectedTickets', [$t1->id])
            // ۲. «انتخاب همه»: ledger cleared, the flag carries the rest
            ->call('toggleSelectAll')
            ->assertSet('selectAll', true)
            ->assertSet('selectedTickets', [])
            // ۳. un-pick ONE row on the checked table: the property is again
            // non-empty, but it now holds exceptions, not picks
            ->call('toggleTicketSelection', $t2->id)
            ->assertSet('selectedTickets', [$t2->id])
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            // the response closes the flow on a reset selection
            ->assertSet('selectedTickets', []);

        $this->assertSame('completed', $t1->fresh()->status);
        $this->assertSame('accepted', $t2->fresh()->status);
        $this->assertSame('completed', $t3->fresh()->status);

        $this->assertDatabaseHas('task_activities', ['ticket_id' => $t1->id, 'action' => 'completed']);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $t2->id, 'action' => 'completed']);
        $this->assertDatabaseHas('task_activities', ['ticket_id' => $t3->id, 'action' => 'completed']);
    }

    /**
     * #1040: the «لغو انتخاب» button was a client-only `$set()` that left a
     * `selectAll=true` flag standing behind an empty ledger. The method must
     * reset BOTH, and the bulk bar (driven by the server-side count) must go
     * away with it.
     */
    public function test_clear_selection_resets_both_the_ledger_and_select_all(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $this->createTicket(['status' => 'created', 'subject' => 'تیکت بماند']);
        $this->createTicket(['status' => 'forwarded', 'subject' => 'تیکت بماند دوم']);

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [99999])
            ->call('toggleSelectAll')
            ->assertSet('selectAll', true)
            ->assertSet('selectedTickets', [])
            ->assertSee('تیکت انتخاب شده')
            ->call('clearSelection')
            ->assertSet('selectAll', false)
            ->assertSet('selectedTickets', [])
            ->assertDontSee('تیکت انتخاب شده');

        // After the reset a stray executeBulkAction() call must be a no-op on
        // phantom «selection» — assert on the DATABASE, not on state (#936).
        Livewire::test('tickets.inbox')
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction');

        $this->assertSame('created', Ticket::where('subject', 'تیکت بماند')->firstOrFail()->status);
        $this->assertSame('forwarded', Ticket::where('subject', 'تیکت بماند دوم')->firstOrFail()->status);
        $this->assertDatabaseMissing('task_activities', ['action' => 'completed']);
    }

    public function test_execute_bulk_action_only_completed_warning(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $t = $this->createTicket(['status' => 'completed']);
        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$t->id])
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'هیچ تیکت قابل پردازشی یافت نشد';
            });

        $t->refresh();
        $this->assertSame('completed', $t->status);
    }

    public function test_bulk_complete_toast_reports_processed_not_selected_count(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        // #1686: only accepted, self-assigned tickets are completable.
        $created = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id]);
        $forwarded = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id]);
        $alreadyDone = $this->createTicket(['status' => 'completed']);
        $outOfScope = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id, 'unit' => Unit::factory()->create()]);

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$created->id, $forwarded->id, $alreadyDone->id, $outOfScope->id])
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertDispatched('swal', function ($name, $params) {
                $title = (string) ($params[0]['title'] ?? '');

                return str_contains($title, '2 تیکت') && ! str_contains($title, '4 تیکت');
            });

        // Only the two in-scope, not-already-completed tickets were processed.
        $this->assertSame('completed', $created->fresh()->status);
        $this->assertSame('completed', $forwarded->fresh()->status);
        $this->assertSame('completed', $alreadyDone->fresh()->status);
        // #1686: unchanged because it is outside the accessible scope.
        $this->assertSame('accepted', $outOfScope->fresh()->status);

        $this->assertDatabaseHas('task_activities', ['ticket_id' => $created->id, 'action' => 'completed']);
        $this->assertDatabaseHas('task_activities', ['ticket_id' => $forwarded->id, 'action' => 'completed']);
        // Skipped selections must not be counted as processed.
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $alreadyDone->id, 'action' => 'completed']);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $outOfScope->id, 'action' => 'completed']);
    }

    public function test_bulk_forward_toast_reports_processed_not_selected_count(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $forwardable = $this->createTicket(['status' => 'created']);
        $outOfScope = $this->createTicket(['status' => 'created', 'unit' => Unit::factory()->create()]);
        $target = $this->createTargetUnit();

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$forwardable->id, $outOfScope->id])
            ->set('bulkAction', 'forward')
            ->set('bulkTargetUnitId', $target->id)
            ->call('executeBulkAction')
            ->assertDispatched('swal', function ($name, $params) {
                $title = (string) ($params[0]['title'] ?? '');

                return str_contains($title, '1 تیکت') && ! str_contains($title, '2 تیکت');
            });

        $this->assertSame('forwarded', $forwardable->fresh()->status);
        $this->assertSame('created', $outOfScope->fresh()->status);

        $this->assertDatabaseHas('task_activities', ['ticket_id' => $forwardable->id, 'action' => 'forwarded']);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $outOfScope->id, 'action' => 'forwarded']);
    }

    // =====================================================================
    // #1620 — bulk inbox actions must not resurrect a REJECTED ticket:
    // `rejected` is terminal for every other path (`isClosedTicketRow()`), so
    // the bulk id-resolution filter must mirror that definition.
    // =====================================================================

    public function test_bulk_complete_skips_rejected_ticket(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $open = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id, 'subject' => 'تیکت باز']);
        $rejected = $this->createTicket(['status' => 'rejected', 'subject' => 'تیکت ردشده']);

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$open->id, $rejected->id])
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertDispatched('swal', function ($name, $params) {
                $title = (string) ($params[0]['title'] ?? '');

                return str_contains($title, '1 تیکت') && ! str_contains($title, '2 تیکت');
            });

        $this->assertSame('completed', $open->fresh()->status);
        $this->assertDatabaseHas('task_activities', ['ticket_id' => $open->id, 'action' => 'completed']);

        $rejected->refresh();
        $this->assertSame('rejected', $rejected->status);
        $this->assertNull($rejected->completed_at);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $rejected->id, 'action' => 'completed']);
    }

    public function test_bulk_forward_skips_rejected_ticket_and_preserves_assignee(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $open = $this->createTicket(['status' => 'created', 'subject' => 'تیکت باز']);
        $rejected = $this->createTicket([
            'status' => 'rejected',
            'subject' => 'تیکت ردشده',
            'current_assignee_id' => $user->id,
        ]);
        $target = $this->createTargetUnit();

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$open->id, $rejected->id])
            ->set('bulkAction', 'forward')
            ->set('bulkTargetUnitId', $target->id)
            ->call('executeBulkAction')
            ->assertDispatched('swal', function ($name, $params) {
                $title = (string) ($params[0]['title'] ?? '');

                return str_contains($title, '1 تیکت') && ! str_contains($title, '2 تیکت');
            });

        $this->assertSame('forwarded', $open->fresh()->status);
        $this->assertSame($target->id, $open->fresh()->unit_id);

        $rejected->refresh();
        $this->assertSame('rejected', $rejected->status);
        $this->assertSame($user->id, $rejected->current_assignee_id);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $rejected->id, 'action' => 'forwarded']);
    }

    public function test_select_all_with_all_filter_skips_rejected_and_archived_tickets(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $open = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id, 'subject' => 'تیکت باز']);
        $rejected = $this->createTicket(['status' => 'rejected', 'subject' => 'تیکت ردشده']);
        // The terminal-state definition (`isClosedTicketRow()`) also treats a
        // non-null `archived_at` as closed; the bulk filter mirrors it.
        $archived = $this->createTicket([
            'status' => 'created',
            'subject' => 'تیکت آرشیوشده',
            'archived_at' => now(),
        ]);

        Livewire::test('tickets.inbox')
            ->set('statusFilter', 'all')
            ->call('toggleSelectAll')
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertDispatched('swal', function ($name, $params) {
                $title = (string) ($params[0]['title'] ?? '');

                return str_contains($title, '1 تیکت') && ! str_contains($title, '3 تیکت');
            });

        $this->assertSame('completed', $open->fresh()->status);
        $this->assertSame('rejected', $rejected->fresh()->status);
        $this->assertSame('created', $archived->fresh()->status);

        $this->assertDatabaseHas('task_activities', ['ticket_id' => $open->id, 'action' => 'completed']);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $rejected->id, 'action' => 'completed']);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $archived->id, 'action' => 'completed']);
    }

    /**
     * #1408: count the `count(*) as "aggregate" from "tickets"` queries a
     * callback runs. The paginator emits exactly one per render, so the delta
     * isolates the bulk-bar badge count.
     */
    private function ticketAggregateCounts(\Closure $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $callback();

        $counts = collect(DB::getQueryLog())
            ->filter(fn (array $q) => str_contains($q['query'], 'count(*) as "aggregate" from "tickets"'))
            ->count();

        DB::disableQueryLog();

        return $counts;
    }

    public function test_selected_count_runs_the_filter_once_per_filter_state(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $this->createTicket(['status' => 'created']);
        $this->createTicket(['status' => 'created']);

        $component = Livewire::test('tickets.inbox');

        // Badge miss + the paginator's own aggregate.
        $this->assertSame(2, $this->ticketAggregateCounts(fn () => $component->call('toggleSelectAll')));
        $component->assertSee('2 تیکت انتخاب شده');

        // Same filter state: the badge is a cache hit, only the paginator counts.
        $this->assertSame(1, $this->ticketAggregateCounts(fn () => $component->call('$refresh')));
        $component->assertSee('2 تیکت انتخاب شده');
    }

    public function test_selected_count_recomputes_when_a_filter_changes(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $this->createTicket(['status' => 'created', 'subject' => 'alpha request']);
        $this->createTicket(['status' => 'created', 'subject' => 'beta request']);

        $component = Livewire::test('tickets.inbox');
        $this->assertSame(2, $this->ticketAggregateCounts(fn () => $component->call('toggleSelectAll')));

        // A filter the pipeline reads changes the key: recompute + paginator.
        $this->assertSame(2, $this->ticketAggregateCounts(fn () => $component->set('search', 'alpha')));
        $component->assertSee('1 تیکت انتخاب شده');

        $this->assertSame(2, $this->ticketAggregateCounts(fn () => $component->set('statusFilter', 'all')));

        // `unitSearch` only feeds the destination-unit picker, not the count key.
        $this->assertSame(1, $this->ticketAggregateCounts(fn () => $component->set('unitSearch', 'x')));
    }

    public function test_selected_count_invalidates_when_a_ticket_changes_mid_session(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $this->createTicket(['status' => 'created']);
        $this->createTicket(['status' => 'created']);

        $component = Livewire::test('tickets.inbox');
        $this->assertSame(2, $this->ticketAggregateCounts(fn () => $component->call('toggleSelectAll')));
        $component->assertSee('2 تیکت انتخاب شده');

        // Another session's create fires the model hooks, which bump
        // `report_tickets` — the next render must not serve the old number.
        $third = $this->createTicket(['status' => 'created']);

        $this->assertSame(2, $this->ticketAggregateCounts(fn () => $component->call('$refresh')));
        $component->assertSee('3 تیکت انتخاب شده');

        $third->update(['status' => 'completed']);

        $this->assertSame(2, $this->ticketAggregateCounts(fn () => $component->call('$refresh')));
        $component->assertSee('2 تیکت انتخاب شده');
    }

    public function test_selected_count_is_scoped_per_user(): void
    {
        ['user' => $userA, 'unit' => $unitA] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->createTicket(['status' => 'created', 'unit' => $unitA, 'user' => $userA]);

        ['user' => $userB, 'unit' => $unitB] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->createTicket(['status' => 'created', 'unit' => $unitB, 'user' => $userB]);

        // No ticket writes between the two renders: a shared cache entry would
        // show up as a hit (one aggregate instead of two).
        $this->actingAs($userA);
        Session::put('current_unit_id', $unitA->id);
        $componentA = Livewire::test('tickets.inbox');
        $this->assertSame(2, $this->ticketAggregateCounts(fn () => $componentA->call('toggleSelectAll')));
        $componentA->assertSee('1 تیکت انتخاب شده');

        $this->actingAs($userB);
        Session::put('current_unit_id', $unitB->id);
        $componentB = Livewire::test('tickets.inbox');
        $this->assertSame(2, $this->ticketAggregateCounts(fn () => $componentB->call('toggleSelectAll')));
        $componentB->assertSee('1 تیکت انتخاب شده');
    }

    // =====================================================================
    // #1409 — bulk activity-log batch INSERT
    // =====================================================================

    public function test_bulk_complete_activity_log_batch_insert(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        // 5 tickets in varying pre-complete states
        $tickets = collect(range(1, 5))->map(fn () => $this->createTicket([
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
        ]))->all();

        $beforeCount = ActivityLog::count();

        DB::enableQueryLog();

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', collect($tickets)->pluck('id')->toArray())
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertDispatched('swal');

        // 1. Exactly N new activity_log rows (N = tickets actually processed)
        $afterCount = ActivityLog::count();
        $this->assertSame($beforeCount + 5, $afterCount);

        // 2. Each row has the correct shape (compare to per-ticket reference).
        // Key by subject_id — ordering of `latest()` is not guaranteed to match
        // $tickets, and all five rows share near-identical created_at (#1409 G4).
        $logs = ActivityLog::latest()->take(5)->get()->keyBy('subject_id');
        foreach ($tickets as $ticket) {
            $log = $logs->get($ticket->id);
            $this->assertNotNull($log, "Missing activity log for ticket {$ticket->id}");
            $this->assertSame($user->id, $log->user_id);
            $this->assertSame('updated', $log->type);
            $this->assertSame('App\Models\Ticket', $log->subject_type);
            $this->assertSame($ticket->id, $log->subject_id);
            $this->assertSame('تکمیل دسته‌ای تیکت '.$ticket->ticket_code, $log->description);
            $this->assertEquals(['status' => $ticket->status], $log->old_values); // pre-update status
            $this->assertEquals(['status' => 'completed'], $log->new_values);
            $this->assertNotNull($log->ip_address);
            $this->assertNotNull($log->user_agent);
        }

        // 3. Only ONE INSERT statement reached activity_logs (the batch).
        $inserts = collect(DB::getQueryLog())
            ->filter(fn (array $q) => str_starts_with(strtolower($q['query']), 'insert into')
                && str_contains($q['query'], 'activity_logs'))
            ->count();
        $this->assertSame(1, $inserts, 'Expected exactly one batched INSERT into activity_logs');
    }

    // =====================================================================
    // #1686 — bulk `complete` must mirror the single-ticket completion rules:
    // only an `accepted` ticket whose `current_assignee_id` is the actor may
    // be closed (`TicketsInboxFlow::submitAction()` :655-672 / #1609, parity
    // with `Api\TicketController::complete()`). `forward` is NOT restricted.
    // =====================================================================

    public function test_bulk_complete_skips_unaccepted_and_foreign_assigned_tickets(): void
    {
        // `createUserWithUnit()` pins `session('current_unit_id')` to the unit
        // it just created, so the actor is made LAST: the session (and thus the
        // accessible scope) must point at the actor's unit while another
        // expert's unit exists alongside it.
        ['user' => $other] = $this->createUserWithUnit();
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);
        $unitId = $user->units()->first()->id;

        $unaccepted = $this->createTicket([
            'unit_id' => $unitId,
            'status' => 'created',
            'subject' => 'تیکت تأییدنشده',
            'current_assignee_id' => $user->id,
        ]);
        $foreign = $this->createTicket([
            'unit_id' => $unitId,
            'status' => 'accepted',
            'subject' => 'تیکت کارشناس دیگر',
            'current_assignee_id' => $other->id,
        ]);
        $own = $this->createTicket([
            'unit_id' => $unitId,
            'status' => 'accepted',
            'subject' => 'تیکت خودم',
            'current_assignee_id' => $user->id,
        ]);

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$unaccepted->id, $foreign->id, $own->id])
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertDispatched('swal', function ($name, $params) {
                $title = (string) ($params[0]['title'] ?? '');

                return str_contains($title, '1 تیکت با موفقیت پردازش شد')
                    && str_contains($title, '2 تیکت رد شد');
            });

        $unaccepted->refresh();
        $this->assertSame('created', $unaccepted->status);
        $this->assertNull($unaccepted->completed_at);

        $foreign->refresh();
        $this->assertSame('accepted', $foreign->status);
        $this->assertSame($other->id, $foreign->current_assignee_id);
        $this->assertNull($foreign->completed_at);

        $own->refresh();
        $this->assertSame('completed', $own->status);
        $this->assertNotNull($own->completed_at);

        $this->assertDatabaseHas('task_activities', ['ticket_id' => $own->id, 'action' => 'completed']);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $unaccepted->id, 'action' => 'completed']);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $foreign->id, 'action' => 'completed']);

        $this->assertDatabaseHas('activity_logs', [
            'subject_id' => $own->id,
            'subject_type' => 'App\\Models\\Ticket',
        ]);
        $this->assertDatabaseMissing('activity_logs', [
            'subject_id' => $unaccepted->id,
            'subject_type' => 'App\\Models\\Ticket',
        ]);
        $this->assertDatabaseMissing('activity_logs', [
            'subject_id' => $foreign->id,
            'subject_type' => 'App\\Models\\Ticket',
        ]);
    }

    public function test_bulk_complete_zero_processed_reports_skipped_count(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket([
            'status' => 'created',
            'current_assignee_id' => $user->id,
        ]);

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$ticket->id])
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertDispatched('swal', function ($name, $params) {
                $title = (string) ($params[0]['title'] ?? '');

                return ($params[0]['icon'] ?? '') === 'warning'
                    && str_contains($title, '1 تیکت رد شد')
                    && ! str_contains($title, 'با موفقیت پردازش شد');
            });

        $ticket->refresh();
        $this->assertSame('created', $ticket->status);
        $this->assertNull($ticket->completed_at);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $ticket->id, 'action' => 'completed']);
        $this->assertDatabaseMissing('activity_logs', [
            'subject_id' => $ticket->id,
            'subject_type' => 'App\\Models\\Ticket',
        ]);
    }

    public function test_bulk_complete_does_not_auto_complete_parent_task_when_sibling_is_skipped(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $todo = Todo::create([
            'title' => 'وظیفه تست',
            'start_at' => now(),
            'is_completed' => false,
            'unit_id' => $user->units()->first()->id,
        ]);

        $own = $this->createTicket([
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
            'task_id' => $todo->id,
        ]);
        $skipped = $this->createTicket([
            'status' => 'created',
            'current_assignee_id' => $user->id,
            'task_id' => $todo->id,
        ]);

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$own->id, $skipped->id])
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertDispatched('swal');

        $this->assertSame('completed', $own->fresh()->status);
        $this->assertSame('created', $skipped->fresh()->status);
        $this->assertFalse($todo->fresh()->is_completed);
    }

    public function test_bulk_complete_auto_completes_parent_task_when_all_children_completed(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $todo = Todo::create([
            'title' => 'وظیفه تست',
            'start_at' => now(),
            'is_completed' => false,
            'unit_id' => $user->units()->first()->id,
        ]);

        $t1 = $this->createTicket([
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
            'task_id' => $todo->id,
        ]);
        $t2 = $this->createTicket([
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
            'task_id' => $todo->id,
        ]);

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$t1->id, $t2->id])
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertDispatched('swal');

        $this->assertSame('completed', $t1->fresh()->status);
        $this->assertSame('completed', $t2->fresh()->status);
        $this->assertTrue($todo->fresh()->is_completed);
    }

    public function test_bulk_complete_auto_completes_parent_task_when_the_only_sibling_is_rejected(): void
    {
        // #1728: `rejected` is terminal, so it is closed. A rejected sibling
        // must not keep the parent task open forever.
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $todo = Todo::create([
            'title' => 'وظیفه تست',
            'start_at' => now(),
            'is_completed' => false,
            'unit_id' => $user->units()->first()->id,
        ]);

        $t1 = $this->createTicket([
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
            'task_id' => $todo->id,
        ]);
        $rejected = $this->createTicket([
            'status' => 'rejected',
            'task_id' => $todo->id,
        ]);

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$t1->id])
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertDispatched('swal');

        $this->assertSame('completed', $t1->fresh()->status);
        $this->assertSame('rejected', $rejected->fresh()->status);
        $this->assertTrue($todo->fresh()->is_completed);
    }

    public function test_bulk_complete_batches_parent_task_check_across_multiple_todos(): void
    {
        // #1831: the parent-task tail is one grouped count + one mass update,
        // not one count + one update per linked todo. This is the only bulk
        // case with MULTIPLE todos in one batch, so it is what actually
        // exercises the grouped query.
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);
        $unitId = $user->units()->first()->id;

        $todo = fn (string $title) => Todo::create([
            'title' => $title,
            'start_at' => now(),
            'is_completed' => false,
            'unit_id' => $unitId,
        ]);

        // A) every linked ticket completes in this batch → done.
        $allDone = $todo('همه کامل');
        // B) keeps an unselected OPEN ticket → must stay incomplete.
        $partial = $todo('نیمه‌کاره');
        // C) already closed apart from the one ticket completed right now →
        //    this is the "no group row means zero open" invariant.
        $alreadyClosed = $todo('از قبل بسته');

        $mk = fn (Todo $task, string $status = 'accepted') => $this->createTicket([
            'status' => $status,
            'current_assignee_id' => $user->id,
            'task_id' => $task->id,
        ]);

        $a1 = $mk($allDone);
        $a2 = $mk($allDone);
        $b1 = $mk($partial);
        $b2 = $mk($partial, 'created'); // not selected: stays open
        $cDone = $mk($alreadyClosed, 'completed');
        $cNow = $mk($alreadyClosed);

        $component = Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$a1->id, $a2->id, $b1->id, $cNow->id])
            ->set('bulkAction', 'complete');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $component->call('executeBulkAction')->assertDispatched('swal');

        $log = collect(DB::getQueryLog());
        DB::disableQueryLog();

        // Assert on the database, not the component status.
        $this->assertTrue($allDone->fresh()->is_completed);
        $this->assertFalse($partial->fresh()->is_completed);
        $this->assertTrue($alreadyClosed->fresh()->is_completed);
        $this->assertSame('completed', $cNow->fresh()->status);
        $this->assertSame('created', $b2->fresh()->status);

        // Shape of the fix: ONE grouped count for every linked todo and ONE
        // mass update, however many todos the batch spans.
        $this->assertSame(1, $log->filter(
            fn (array $q) => str_starts_with($q['query'], 'select task_id, count(*) as open_count')
        )->count(), 'Expected exactly one grouped open-ticket count');
        $this->assertSame(1, $log->filter(
            fn (array $q) => str_starts_with($q['query'], 'update "todos"')
        )->count(), 'Expected exactly one mass update of todos');

        // #1990: the parent rows are locked exactly once, and BEFORE the count.
        // A lock taken after the count cannot serialise the two completions.
        $parentLock = fn (array $q) => str_contains($q['query'], 'from "todos"')
            && str_contains($q['query'], 'for update');

        $this->assertSame(1, $log->filter($parentLock)->count(), 'Expected exactly one parent-task lock');

        $lockIndex = $log->search($parentLock);
        $countIndex = $log->search(
            fn (array $q) => str_starts_with($q['query'], 'select task_id, count(*) as open_count')
        );

        $this->assertIsInt($lockIndex);
        $this->assertIsInt($countIndex);
        $this->assertLessThan($countIndex, $lockIndex, 'The parent-task lock must be taken BEFORE the open-ticket count');
    }

    public function test_bulk_complete_auto_completed_parent_task_invalidates_todos_report_cache(): void
    {
        // #1934: the auto-complete of a parent task is a query-builder mass
        // update, so `Todo::updated` never fires. `report_todos` must be
        // bumped manually or the todos report stays stale for its 10-min TTL.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit([
            'view_assigned_tickets',
            'manage_unit_tickets',
        ]);
        $this->actingAs($user);

        $todo = Todo::create([
            'title' => 'وظیفه تست',
            'start_at' => now(),
            'is_completed' => false,
            'unit_id' => $unit->id,
        ]);

        $ticket = $this->createTicket([
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
            'task_id' => $todo->id,
            'unit' => $unit,
            'user' => $user,
        ]);

        $cache = app(CacheInvalidationServiceInterface::class);
        $versionBefore = $cache->getVersion('report_todos');

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$ticket->id])
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertDispatched('swal');

        $this->assertSame('completed', $ticket->fresh()->status);
        $this->assertTrue($todo->fresh()->is_completed);
        $this->assertGreaterThan(
            $versionBefore,
            $cache->getVersion('report_todos'),
            'Todo mass-update in bulk-complete bypasses Todo::updated; report_todos must be bumped manually.'
        );
    }

    public function test_bulk_complete_that_leaves_the_parent_task_open_does_not_bump_todos_report_cache(): void
    {
        // #1934: the bump is conditional — a bulk-complete that leaves a
        // sibling ticket open does not complete the parent task, so it must
        // not invalidate the todos report.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit([
            'view_assigned_tickets',
            'manage_unit_tickets',
        ]);
        $this->actingAs($user);

        $todo = Todo::create([
            'title' => 'وظیفه نیمه‌کاره',
            'start_at' => now(),
            'is_completed' => false,
            'unit_id' => $unit->id,
        ]);

        $own = $this->createTicket([
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
            'task_id' => $todo->id,
            'unit' => $unit,
            'user' => $user,
        ]);
        $this->createTicket([
            'status' => 'created',
            'task_id' => $todo->id,
            'unit' => $unit,
            'user' => $user,
        ]);

        $cache = app(CacheInvalidationServiceInterface::class);
        $versionBefore = $cache->getVersion('report_todos');

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$own->id])
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertDispatched('swal');

        $this->assertFalse($todo->fresh()->is_completed);
        $this->assertSame($versionBefore, $cache->getVersion('report_todos'));
    }

    public function test_select_all_then_complete_on_pending_tab_processes_nothing(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $t1 = $this->createTicket(['status' => 'created', 'current_assignee_id' => $user->id]);
        $t2 = $this->createTicket(['status' => 'forwarded', 'current_assignee_id' => $user->id]);

        Livewire::test('tickets.inbox')
            ->call('toggleSelectAll')
            ->assertSet('selectAll', true)
            ->set('bulkAction', 'complete')
            ->call('executeBulkAction')
            ->assertDispatched('swal', function ($name, $params) {
                $title = (string) ($params[0]['title'] ?? '');

                return ($params[0]['icon'] ?? '') === 'warning'
                    && str_contains($title, '2 تیکت رد شد');
            });

        $this->assertSame('created', $t1->fresh()->status);
        $this->assertSame('forwarded', $t2->fresh()->status);
        $this->assertDatabaseMissing('task_activities', ['action' => 'completed']);
        $this->assertDatabaseMissing('activity_logs', ['subject_type' => 'App\\Models\\Ticket']);
    }

    // =====================================================================
    // S12 — submitAction
    // =====================================================================

    public function test_submit_action_completes_ticket(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        // #1609: completion now mirrors the API (#530) — only the ticket's
        // current assignee may close it, so the fixture has to carry one.
        $ticket = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id]);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->assertSet('isCompletionModalOpen', true)
            ->set('completionNote', 'گزارش نهایی تست')
            ->call('submitAction')
            ->assertDispatched('swal');

        $ticket->refresh();
        $this->assertSame('completed', $ticket->status);
        $this->assertNotNull($ticket->completed_at);
        $this->assertDatabaseHas('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'completed',
        ]);
    }

    public function test_submit_action_completion_failure_is_reported_and_shows_generic_message(): void
    {
        // #1980: no report/log, and the raw exception message was shown to the user.
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket([
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
        ]);

        TaskActivity::creating(function (): void {
            throw new \RuntimeException('boom-complete');
        });

        Exceptions::fake();
        Log::spy();

        $component = Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('completionNote', 'گزارش نهایی تست')
            ->call('submitAction');

        $component->assertHasErrors('completionNote');

        Exceptions::assertReported(\RuntimeException::class);
        Exceptions::assertReportedCount(1);

        Log::shouldHaveReceived('error')
            ->once()
            ->with('TicketsInboxFlow::submitAction failed', \Mockery::on(function (array $context) use ($ticket): bool {
                return $context['ticket_id'] === $ticket->id
                    && $context['action'] === 'completed'
                    && $context['committed'] === false;
            }));

        $message = (string) $component->errors()->first('completionNote');
        $this->assertSame('خطایی در ثبت عملیات رخ داد. لطفاً دوباره تلاش کنید.', $message);
        $this->assertStringNotContainsString('boom-complete', $message);

        $ticket->refresh();
        $this->assertSame('accepted', $ticket->status);
        $this->assertNull($ticket->completed_at);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $ticket->id]);
    }

    public function test_submit_action_validates_completion_note(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'accepted']);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('completionNote', 'a') // too short
            ->call('submitAction')
            ->assertHasErrors(['completionNote']);

        $ticket->refresh();
        $this->assertSame('accepted', $ticket->status);
    }

    public function test_submit_action_forward_with_target_unit(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $ticket = $this->createTicket(['status' => 'accepted']);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('targetUnitName', $target->name)
            ->set('completionNote', 'ارسال به مقصد')
            ->call('submitAction')
            ->assertDispatched('swal');

        $ticket->refresh();
        $this->assertSame('forwarded', $ticket->status);
        $this->assertSame($target->id, $ticket->unit_id);
        $this->assertNull($ticket->current_assignee_id);
        $this->assertDatabaseHas('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    public function test_submit_action_rejects_non_accepted_without_target(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'created']);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('completionNote', 'توضیح کافی برای رد شدن')
            ->call('submitAction')
            ->assertHasErrors(['completionNote']);

        $ticket->refresh();
        $this->assertSame('created', $ticket->status);
    }

    public function test_submit_action_completes_todo_when_all_tickets_done(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $todo = Todo::create([
            'title' => 'وظیفه تست',
            'start_at' => now(),
            'is_completed' => false,
            // #847: the detail modal now gates `task` on the viewer's scope,
            // so this todo needs a unit the viewer can actually reach. It was
            // built with no `unit_id` at all, which put it in the ownerless
            // bucket — readable only under the blanket null-unit rule this
            // issue removes.
            'unit_id' => $user->units()->first()->id,
        ]);

        $t1 = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id, 'task_id' => $todo->id]);
        $t2 = $this->createTicket(['status' => 'completed', 'task_id' => $todo->id]);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $t1->id)
            ->set('completionNote', 'پایان کار')
            ->call('submitAction');

        $todo->refresh();
        $this->assertTrue($todo->is_completed);
    }

    public function test_submit_action_completes_todo_when_the_only_sibling_is_rejected(): void
    {
        // #1728: same contract on the single path — a rejected sibling is
        // closed, so completing the last open ticket completes the task.
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $todo = Todo::create([
            'title' => 'وظیفه تست',
            'start_at' => now(),
            'is_completed' => false,
            'unit_id' => $user->units()->first()->id,
        ]);

        $t1 = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id, 'task_id' => $todo->id]);
        $rejected = $this->createTicket(['status' => 'rejected', 'task_id' => $todo->id]);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $t1->id)
            ->set('completionNote', 'پایان کار')
            ->call('submitAction');

        $this->assertSame('completed', $t1->fresh()->status);
        $this->assertSame('rejected', $rejected->fresh()->status);
        $this->assertTrue($todo->fresh()->is_completed);
    }

    public function test_submit_action_does_not_complete_todo_while_another_ticket_is_still_open(): void
    {
        // #1990: the locked decision still counts open siblings; it only
        // serialises them.
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $todo = Todo::create([
            'title' => 'وظیفه تست',
            'start_at' => now(),
            'is_completed' => false,
            'unit_id' => $user->units()->first()->id,
        ]);

        $t1 = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id, 'task_id' => $todo->id]);
        $this->createTicket(['status' => 'created', 'task_id' => $todo->id]);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $t1->id)
            ->set('completionNote', 'پایان کار')
            ->call('submitAction');

        $this->assertSame('completed', $t1->fresh()->status);
        $this->assertFalse($todo->fresh()->is_completed);
    }

    // =====================================================================
    // Issue #1609 — submitAction() completion/forward guards
    // =====================================================================

    public function test_submit_action_complete_loses_race_when_status_changed_under_lock(): void
    {
        // #1609: the status check at :507 reads a row that may have moved by
        // the time the completion update runs. The locked re-read is
        // authoritative: a ticket that became `forwarded` after the modal
        // opened must not be closed.
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id]);

        $this->fakeLockedTicketRow((object) [
            'id' => $ticket->id,
            'unit_id' => $ticket->unit_id,
            'status' => 'forwarded',
            'current_assignee_id' => $user->id,
            'archived_at' => null,
        ]);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('completionNote', 'گزارش نهایی تست')
            ->call('submitAction')
            ->assertHasErrors(['completionNote'])
            ->assertNotDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'عملیات موفق';
            });

        $ticket->refresh();
        $this->assertSame('accepted', $ticket->status);
        $this->assertNull($ticket->completed_at);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'completed',
        ]);
    }

    public function test_submit_action_complete_requires_the_assignee(): void
    {
        // #1609 gate correction 1: web completion mirrors
        // Api\TicketController::complete() (#530) — only the current assignee
        // may close the ticket, even though the caller holds
        // manage_unit_tickets.
        ['user' => $manager, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($manager);

        $assignee = $this->createUserOnUnit($unit);

        $ticket = $this->createTicket([
            'unit' => $unit,
            'status' => 'accepted',
            'current_assignee_id' => $assignee->id,
        ]);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('completionNote', 'گزارش نهایی تست')
            ->call('submitAction')
            ->assertHasErrors(['completionNote'])
            ->assertNotDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'عملیات موفق';
            });

        $ticket->refresh();
        $this->assertSame('accepted', $ticket->status);
        $this->assertSame($assignee->id, $ticket->current_assignee_id);
        $this->assertNull($ticket->completed_at);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'completed',
        ]);
    }

    public function test_submit_action_forward_blocked_for_completed_ticket(): void
    {
        // #1609: with targetUnitId set the old pre-check was skipped entirely,
        // so the forwarded branch ran for ANY status — a closed ticket could be
        // moved to another unit and reopened as `forwarded`.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $ticket = $this->createTicket(['unit' => $unit, 'status' => 'completed', 'completed_at' => now()]);
        $originalUnitId = $ticket->unit_id;

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('completionNote', 'ارسال به مقصد')
            ->call('submitAction')
            ->assertHasErrors(['completionNote']);

        $ticket->refresh();
        $this->assertSame('completed', $ticket->status);
        $this->assertSame($originalUnitId, $ticket->unit_id);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    public function test_submit_action_forward_blocked_for_archived_ticket(): void
    {
        // #1609 / #929: archived rows are terminal for the forwarded branch too.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $ticket = $this->createTicket([
            'unit' => $unit,
            'status' => 'completed',
            'completed_at' => now(),
            'archived_at' => now(),
        ]);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->call('submitAction')
            ->assertHasErrors(['completionNote']);

        $ticket->refresh();
        $this->assertSame('completed', $ticket->status);
        $this->assertNotNull($ticket->archived_at);
        $this->assertSame($unit->id, $ticket->unit_id);
    }

    public function test_submit_action_task_completion_preserved_after_locked_recheck(): void
    {
        // #1609 / #1990: the sibling-ticket scan runs after the locked re-check
        // and under the parent task's own row lock — completing the last open
        // ticket must still mark its task complete.
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $todo = Todo::create([
            'title' => 'وظیفه تست',
            'start_at' => now(),
            'is_completed' => false,
            'unit_id' => $user->units()->first()->id,
        ]);

        $ticket = $this->createTicket([
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
            'task_id' => $todo->id,
        ]);
        $this->createTicket(['status' => 'completed', 'task_id' => $todo->id]);

        $this->fakeLockedTicketRow((object) [
            'id' => $ticket->id,
            'unit_id' => $ticket->unit_id,
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
            'archived_at' => null,
        ]);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('completionNote', 'پایان کار')
            ->call('submitAction');

        $ticket->refresh();
        $this->assertSame('completed', $ticket->status);

        $todo->refresh();
        $this->assertTrue($todo->is_completed);
    }

    // =====================================================================
    // E1 — invalid Jalali -> error
    // =====================================================================

    public function test_invalid_jalali_date_filter_handled(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $this->createTicket(['subject' => 'تیکت معمولی']);

        // Issue #1054: invalid date strings are silently ignored — the
        // deliberate contract — so the component renders and no date bound is
        // applied (the ticket stays visible).
        Livewire::test('tickets.inbox')
            ->set('dateFrom', 'not-a-date')
            ->set('dateTo', 'also-not-a-date')
            ->assertStatus(200)
            ->assertSee('تیکت معمولی');
    }

    // =====================================================================
    // E3 — executeBulkAction unknown action ignored
    // =====================================================================

    public function test_execute_bulk_action_unknown_action(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $t = $this->createTicket(['status' => 'created']);

        // #1690: an unknown action is refused BEFORE the permission gate and
        // never reports success. The old code dispatched a success toast.
        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$t->id])
            ->set('bulkAction', 'unknown_action')
            ->call('executeBulkAction')
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'عملیات دسته‌ای نامعتبر است'
                    && ($params[0]['icon'] ?? '') === 'warning';
            });

        $t->refresh();
        $this->assertSame('created', $t->status);
        $this->assertDatabaseMissing('task_activities', ['ticket_id' => $t->id]);
    }

    // =====================================================================
    // #1690 — bulk modal is wired, and bulk forward actually moves tickets
    // =====================================================================

    public function test_bulk_modal_opens_for_both_actions_and_exposes_confirm(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id]);

        $component = Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$ticket->id])
            ->call('openBulkModal', 'forward')
            ->assertSet('showBulkModal', true)
            ->assertSet('bulkAction', 'forward')
            // CspModal renders `data-model` for the plain-boolean open state;
            // the confirm button is the only UI caller of executeBulkAction().
            ->assertSeeHtml('data-model="showBulkModal"')
            ->assertSeeHtml('wire:click="executeBulkAction"');

        // Cancelling closes only the modal — the operator keeps the selection.
        $component->call('closeBulkModal')
            ->assertSet('showBulkModal', false)
            ->assertSet('bulkAction', '')
            ->assertSet('selectedTickets', [$ticket->id]);

        $component->call('openBulkModal', 'complete')
            ->assertSet('showBulkModal', true)
            ->assertSet('bulkAction', 'complete');
    }

    public function test_bulk_forward_moves_tickets_to_target_unit_and_notifies_once(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit('واحد مقصد نهایی');
        $recipient = $this->createUserOnUnit($target);

        $open = $this->createTicket(['status' => 'created', 'current_assignee_id' => $user->id]);
        $previouslyForwarded = $this->createTicket(['status' => 'forwarded']);

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$open->id, $previouslyForwarded->id])
            ->set('bulkAction', 'forward')
            ->set('bulkTargetUnitId', $target->id)
            ->set('bulkNote', 'لطفا بررسی شود')
            ->call('executeBulkAction')
            ->assertHasNoErrors()
            ->assertDispatched('swal');

        foreach ([$open, $previouslyForwarded] as $ticket) {
            $ticket->refresh();
            $this->assertSame('forwarded', $ticket->status);
            $this->assertSame($target->id, $ticket->unit_id);
            $this->assertNull($ticket->current_assignee_id);

            $activity = TaskActivity::query()
                ->where('ticket_id', $ticket->id)
                ->where('action', 'forwarded')
                ->firstOrFail();
            $this->assertSame($target->id, $activity->to_unit_id);
            $this->assertStringContainsString('واحد مقصد نهایی', (string) $activity->description);
            $this->assertStringContainsString('لطفا بررسی شود', (string) $activity->description);
        }

        // One notification per destination unit — not one per ticket.
        $this->assertSame(1, DB::table('notifications')
            ->where('user_id', $recipient->id)
            ->where('type', 'ticket_forwarded')
            ->count());
    }

    public function test_bulk_forward_without_target_unit_moves_nothing(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'created', 'current_assignee_id' => $user->id]);
        $originUnitId = $ticket->unit_id;

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$ticket->id])
            ->set('bulkAction', 'forward')
            ->call('executeBulkAction')
            ->assertHasErrors(['bulkTargetUnitId']);

        $ticket->refresh();
        $this->assertSame('created', $ticket->status);
        $this->assertSame($originUnitId, $ticket->unit_id);
        $this->assertSame($user->id, $ticket->current_assignee_id);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
        $this->assertSame(0, DB::table('notifications')->where('type', 'ticket_forwarded')->count());
    }

    public function test_bulk_forward_rejects_ineligible_target_unit(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد غیرقابل دریافت',
            'is_active' => true,
            'can_receive_tickets' => false,
        ]);

        $ticket = $this->createTicket(['status' => 'created']);
        $originUnitId = $ticket->unit_id;

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$ticket->id])
            ->set('bulkAction', 'forward')
            ->set('bulkTargetUnitId', $target->id)
            ->call('executeBulkAction')
            ->assertHasErrors(['bulkTargetUnitId']);

        $ticket->refresh();
        $this->assertSame('created', $ticket->status);
        $this->assertSame($originUnitId, $ticket->unit_id);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    public function test_bulk_complete_ignores_bulk_target_unit(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit('واحد مقصد تکمیل');
        $ticket = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id]);
        $originUnitId = $ticket->unit_id;

        Livewire::test('tickets.inbox')
            ->set('selectedTickets', [$ticket->id])
            ->set('bulkAction', 'complete')
            ->set('bulkTargetUnitId', $target->id)
            ->call('executeBulkAction')
            ->assertHasNoErrors();

        $ticket->refresh();
        $this->assertSame('completed', $ticket->status);
        $this->assertSame($originUnitId, $ticket->unit_id);
    }

    // =====================================================================
    // E4 — forward without targetUnitId -> validation error
    // =====================================================================

    public function test_forward_without_target_unit_id_validation_error(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'created']);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('forwardNote', 'یادداشت')
            ->call('forward')
            ->assertHasErrors(['targetUnitId']);
    }

    // =====================================================================
    // E5 — updated* lifecycle hooks reset pagination
    // =====================================================================

    public function test_updated_search_resets_state(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $this->createTicket(['subject' => 'تیکت الف']);
        $this->createTicket(['subject' => 'تیکت ب']);

        Livewire::test('tickets.inbox')
            ->set('search', 'الف')
            ->assertSee('تیکت الف')
            ->assertDontSee('تیکت ب');
    }

    public function test_updated_status_filter_resets_page(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $this->createTicket(['status' => 'completed', 'subject' => 'تکمیل شده']);
        $this->createTicket(['status' => 'created', 'subject' => 'ایجاد شده']);

        Livewire::test('tickets.inbox')
            ->set('statusFilter', 'completed')
            ->assertSee('تکمیل شده')
            ->assertDontSee('ایجاد شده');
    }

    public function test_updated_view_mode_resets_state(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $this->createTicket(['status' => 'created', 'subject' => 'معمولی']);

        Livewire::test('tickets.inbox')
            ->set('viewMode', 'sent')
            ->assertSet('viewMode', 'sent');
    }

    public function test_updated_unit_search_loads_units(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        Livewire::test('tickets.inbox')
            ->set('unitSearch', 'مقصد')
            ->assertSet('unitSearch', 'مقصد');
    }

    public function test_updated_date_filters_resets_state(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $this->createTicket(['subject' => 'تیکت تاریخ']);

        Livewire::test('tickets.inbox')
            ->set('dateFrom', Jalalian::fromCarbon(now()->subDays(7))->format('Y/m/d'))
            ->set('dateTo', Jalalian::fromCarbon(now()->addDay())->format('Y/m/d'))
            ->assertSee('تیکت تاریخ');
    }

    public function test_set_tab_resets_page(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        Livewire::test('tickets.inbox')
            ->call('setTab', 'completed')
            ->assertSet('currentTab', 'completed');
    }

    public function test_select_target_unit(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();

        Livewire::test('tickets.inbox')
            ->call('selectTargetUnit', $target->id, $target->name)
            ->assertSet('targetUnitId', $target->id)
            ->assertSet('targetUnitName', $target->name)
            ->assertSet('unitSearch', '');
    }

    public function test_close_all_modals(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        Livewire::test('tickets.inbox')
            ->set('isCompletionModalOpen', true)
            ->set('completionNote', 'something')
            ->set('selectedTickets', [1, 2])
            ->call('closeAllModals')
            ->assertSet('isCompletionModalOpen', false)
            ->assertSet('completionNote', '')
            ->assertSet('selectedTickets', []);
    }

    public function test_open_comments_for_dispatches(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $t = $this->createTicket();

        Livewire::test('tickets.inbox')
            ->call('openCommentsFor', $t->id)
            ->assertDispatched('openComments', ticketId: (int) $t->id);
    }

    // =====================================================================
    // E6 — file upload via submitAction with Storage::fake
    // =====================================================================

    public function test_file_uploads(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id]);

        $file = UploadedFile::fake()->create('report.pdf', 100, 'application/pdf');

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('completionNote', 'گزارش تستی')
            ->set('completionFiles', [$file])
            ->call('submitAction')
            ->assertDispatched('swal');

        $ticket->refresh();
        $this->assertSame('completed', $ticket->status);
        $this->assertGreaterThan(0, Attachment::where('ticket_id', $ticket->id)->count());

        // Issue #1276 — the completion/refer note attachment also goes to the
        // private disk; nothing is written to `public`.
        $attachment = Attachment::where('ticket_id', $ticket->id)->firstOrFail();
        Storage::disk('local')->assertExists($attachment->file_path);
        $this->assertSame([], Storage::disk('public')->allFiles('attachments'));
    }

    /**
     * #2200: the web completion path is the third write point. A long Persian
     * name must still complete the ticket and be stored capped, not fail the
     * whole transition on the varchar(255) INSERT.
     */
    public function test_file_uploads_cap_a_long_file_name(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id]);

        $file = UploadedFile::fake()->create(str_repeat('ن', 300).'.pdf', 100, 'application/pdf');

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('completionNote', 'گزارش تستی با نام بلند')
            ->set('completionFiles', [$file])
            ->call('submitAction')
            ->assertHasNoErrors()
            ->assertDispatched('swal');

        $ticket->refresh();
        $this->assertSame('completed', $ticket->status);

        $attachment = Attachment::where('ticket_id', $ticket->id)->firstOrFail();
        $expected = str_repeat('ن', 251).'.pdf';

        $this->assertSame($expected, $attachment->file_name);
        $this->assertLessThanOrEqual(Attachment::FILE_NAME_MAX_LENGTH, mb_strlen($attachment->file_name));
        Storage::disk('local')->assertExists($attachment->file_path);
    }

    // =====================================================================
    // #906 — creator column is null-safe
    //
    // `maintenance:generate-due` writes a ticket with `user_id = null`, and a
    // soft-deleted creator resolves `$ticket->user` to null too. Both reached
    // `$ticket->user->person?->f_name`, and Laravel promotes that warning to an
    // exception, so one such row 500s the whole list.
    //
    // The poison ticket must live in the VIEWER'S OWN unit: parked in
    // `Unit::first()` while the viewer sits elsewhere, the row is out of scope
    // and the test passes without proving anything.
    //
    // Labels are asserted against the exact span the cell renders, with
    // `escape: false`. A bare `assertSee('سیستم')` is vacuous — the help modal on
    // every page already contains that word 18 times, and `کاربر غیرفعال` once.
    // =====================================================================

    /**
     * A ticket exactly as `maintenance:generate-due` writes it: no `user_id`
     * at all. The shared `createTicket()` helper cannot express this — it falls
     * back to `User::first()` whenever the `user` override is null.
     */
    protected function makeOwnerlessTicket(Unit $unit, string $code, string $subject): Ticket
    {
        return Ticket::create([
            'ticket_code' => $code,
            'user_id' => null,
            'unit_id' => $unit->id,
            'subject' => $subject,
            'content' => 'محتوای تست',
            'priority' => 'normal',
            'status' => 'created',
        ]);
    }

    public function test_ownerless_ticket_renders_the_system_label(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $this->makeOwnerlessTicket($unit, 'T906-NULL', 'تیکت بدون سازنده');

        Livewire::test('tickets.inbox')
            ->assertStatus(200)
            ->assertSee('#T906-NULL')
            ->assertSee('<span class="font-bold text-sm">سیستم</span>', escape: false);
    }

    public function test_ticket_of_a_soft_deleted_creator_renders_the_inactive_user_label(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $creator = Person::factory()->create(['u_id' => $unit->id]);
        $creatorUser = User::factory()->create(['n_code' => $creator->n_code]);
        $creatorUser->delete();

        $this->createTicket([
            'unit' => $unit,
            'user' => $creatorUser,
            'ticket_code' => 'T906-SOFT',
            'subject' => 'تیکت با سازنده غیرفعال',
        ]);

        Livewire::test('tickets.inbox')
            ->assertStatus(200)
            ->assertSee('#T906-SOFT')
            ->assertSee('<span class="font-bold text-sm">کاربر غیرفعال</span>', escape: false);
    }

    public function test_remove_file(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $file1 = UploadedFile::fake()->create('a.pdf', 50);
        $file2 = UploadedFile::fake()->create('b.pdf', 50);

        Livewire::test('tickets.inbox')
            ->set('completionFiles', [$file1, $file2])
            ->assertCount('completionFiles', 2)
            ->call('removeFile', 0)
            ->assertCount('completionFiles', 1);
    }

    // =====================================================================
    // #1056 — inbox search must fold Persian characters like every other
    // list (hardware/users/kargozini). The raw `LIKE` compared the stored
    // spelling byte-for-byte against the typed one, so a user whose keyboard
    // emits the ARABIC kaf/yeh (U+0643/U+064A) could not find a ticket stored
    // with the PERSIAN kaf/yeh (U+06A9/U+06CC) — the same input worked in the
    // hardware list, which folds both the term and the column.
    // =====================================================================

    public function test_search_folds_arabic_variants_in_subject(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        // «کد یکتا» with PERSIAN letters — the shape the app stores.
        $persian = "\u{06A9}\u{062F} \u{06CC}\u{06A9}\u{062A}\u{0627}";
        // The same phrase typed with ARABIC letters — the shape a foreign
        // keyboard produces and the shape folding must reconcile.
        $arabic = "\u{0643}\u{062F} \u{064A}\u{0643}\u{062A}\u{0627}";

        $this->createTicket(['subject' => $persian]);
        $this->createTicket(['subject' => 'تیکت کنترل']);

        Livewire::test('tickets.inbox')
            ->set('search', $arabic)
            ->assertSee($persian)
            ->assertDontSee('تیکت کنترل');
    }

    public function test_search_folds_arabic_variants_in_content(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $persian = "\u{06A9}\u{062F} \u{06CC}\u{06A9}\u{062A}\u{0627}";
        $arabic = "\u{0643}\u{062F} \u{064A}\u{0643}\u{062A}\u{0627}";

        // The match lives only in `content`, so the row is found iff the
        // content column is folded too — the subject here is unrelated.
        $this->createTicket(['ticket_code' => 'T-FLD-01', 'subject' => 'موضوع بی‌ربط', 'content' => $persian]);
        $this->createTicket(['ticket_code' => 'T-FLD-02', 'subject' => 'موضوع دیگر', 'content' => 'محتوای دیگر']);

        Livewire::test('tickets.inbox')
            ->set('search', $arabic)
            ->assertSee('T-FLD-01')
            ->assertDontSee('T-FLD-02');
    }

    public function test_search_folds_persian_digits_in_ticket_code(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $this->createTicket(['ticket_code' => 'T-4500', 'subject' => 'کد لاتین']);
        $this->createTicket(['ticket_code' => 'T-9999', 'subject' => 'کد دیگر']);

        // Persian digits ۴۵۰۰ fold to Latin 4500 on the term side and on the
        // folded `ticket_code` column, so a Persian-keyboard entry matches a
        // Latin code.
        Livewire::test('tickets.inbox')
            ->set('search', "T-\u{06F4}\u{06F5}\u{06F0}\u{06F0}")
            ->assertSee('T-4500')
            ->assertDontSee('T-9999');
    }

    // =====================================================================
    // #1176 — the activity history is bounded to the newest 50
    //
    // The eager load is capped with `latest('id')->limit(50)`, so a
    // long-lived ticket pays for the newest slice only, and what escapes
    // the cap is exactly what a user leaving the page open would have
    // missed anyway was the old activity. Newest first stays the display
    // order (`sortByDesc('created_at')` in the modal).
    // =====================================================================

    public function test_ticket_modal_caps_activities_at_the_newest_50(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['subject' => 'تیکت پررونق']);
        $this->seedTicketActivities($ticket->id, $user->id, 120);

        $html = Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->html();

        // Each activity carries a unique「فعالیت تست شماره N」 description and
        // the modal renders it inside its own <p>, so searching for the
        // description WITH the closing tag counts exactly one row each
        // (a bare needle would match "شماره 1" inside "شماره 12").
        $needle = fn (int $i): string => 'فعالیت تست شماره '.$i.'</p>';

        $rendered = collect(range(1, 120))
            ->filter(fn (int $i): bool => str_contains($html, $needle($i)))
            ->values();

        // At most the cap, and exactly the newest 50 (ids 71..120 —
        // oldest descriptions never reach the modal).
        $this->assertCount(50, $rendered);
        $this->assertSame(range(71, 120), $rendered->all());

        // Newest first: the modal's top row is the newest activity and every
        // strictly newer one has rendered before it.
        $cursor = -1;
        foreach (range(120, 71) as $i) {
            $pos = mb_strpos($html, $needle($i));
            $this->assertNotFalse($pos, "Activity #$i is inside the cap but did not render.");
            $this->assertGreaterThan($cursor, $pos, "Activity #$i did not render after the newer activity below it in age order.");
            $cursor = $pos;
        }
    }

    // =====================================================================
    // #1176 — no N+1 after a post-open update
    //
    // Public model props lose their relations on hydration, so the very
    // next (any) wire call before this change lazy-loaded activities,
    // their attachments and their actor per row. As a `#[Computed]`, the
    // modal's data is re-derived per request with the full eager load, so
    // the query count must stay flat as the activity count grows.
    // =====================================================================

    public function test_modal_query_count_does_not_grow_with_activity_count(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $small = $this->createTicket();
        $this->seedTicketActivities($small->id, $user->id, 5);

        $big = $this->createTicket();
        $this->seedTicketActivities($big->id, $user->id, 30);

        // The window is open modal → one unrelated update; the second wire
        // call is where hydration used to strip the relations.
        $smallRun = $this->modalFlowQueryCount($small->id);
        $bigRun = $this->modalFlowQueryCount($big->id);

        $this->assertLessThanOrEqual(
            5,
            $bigRun - $smallRun,
            "Query count grew from {$smallRun} to {$bigRun} as activities grew from 5 to 30 — hydration N+1 is back."
        );
    }

    // =====================================================================
    // #1407 — no N+1 on the ACTIVITY ATTACHMENT axis
    //
    // The guard above holds the activity count fixed at 5→30 but seeds no
    // attachment rows, so it cannot see a per-attachment-row load: the modal
    // walks `$activity->attachments` (and would walk a nested actor on each
    // file), and that cost is proportional to attachment rows, not to
    // activities. Two fixtures with the SAME activity count and different
    // attachment counts must therefore cost the same number of queries.
    // =====================================================================

    public function test_modal_query_count_does_not_grow_with_activity_attachments(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $bare = $this->createTicket();
        $this->seedTicketActivities($bare->id, $user->id, 5);

        $attached = $this->createTicket();
        $this->seedTicketActivities($attached->id, $user->id, 5, attachmentsEach: 3);

        // The FIRST mount in a process pays one-time cache fills the second
        // never repeats — 6 queries on 7e19cc3c: the bell's list + unread
        // count, the unit_tree CTE, the actor's person, and Spatie's
        // permissions/roles. Warm them up outside the measured window, or the
        // strict equality below measures process state, not the fixture.
        $this->modalFlowQueryCount($bare->id);

        // Open modal → one unrelated update; the update is where hydration used
        // to strip the relations. Equal counts on both means no per-row load.
        $this->assertSame(
            $this->modalFlowQueryCount($bare->id),
            $this->modalFlowQueryCount($attached->id),
            'Attachments per activity reintroduced a lazy-load N+1 in the detail modal.'
        );

        // A query count alone cannot prove the section still renders — a bad
        // eager load fails by rendering nothing, which costs 0 queries and
        // would pass an equality check. Pin the heading AND a per-activity
        // attachment link on the rendered HTML.
        $attachment = Attachment::query()
            ->where('ticket_id', $attached->id)
            ->whereNotNull('activity_id')
            ->firstOrFail();

        Livewire::test('tickets.inbox')
            ->call('showTicket', $attached->id)
            ->assertSee('گردش فعالیت‌ها')
            ->assertSee(route('tickets.attachments.download', ['ticket' => $attached->id, 'attachment' => $attachment->id]));
    }

    /**
     * Insert `$count` activities with strictly decreasing timestamps so the
     * display order (`sortByDesc('created_at')`) is determined, not just the
     * `latest('id')` fetch order — a row-level tie would make newest-first
     * unfalsifiable.
     *
     * `$attachmentsEach` (#1407) additionally hangs that many attachment rows
     * off every activity — the columns the modal's eager loads select.
     */
    protected function seedTicketActivities(int $ticketId, int $userId, int $count, int $attachmentsEach = 0): void
    {
        $rows = collect(range(1, $count))
            ->map(fn (int $i): array => [
                'ticket_id' => $ticketId,
                'user_id' => $userId,
                'action' => 'created',
                'description' => 'فعالیت تست شماره '.$i,
                'is_internal' => false,
                'created_at' => now()->subMinutes($count + 1 - $i),
                'updated_at' => now()->subMinutes($count + 1 - $i),
            ])
            ->all();

        DB::table('task_activities')->insert($rows);

        if ($attachmentsEach < 1) {
            return;
        }

        DB::table('task_activities')->where('ticket_id', $ticketId)->pluck('id')
            ->each(function (int $activityId) use ($ticketId, $userId, $attachmentsEach): void {
                foreach (range(1, $attachmentsEach) as $i) {
                    // `user_id` is NOT NULL (2026_01_02_000001) even though the
                    // modal never selects it — an insert without it fails.
                    Attachment::create([
                        'user_id' => $userId,
                        'ticket_id' => $ticketId,
                        'activity_id' => $activityId,
                        'file_path' => "attachments/activity-{$activityId}-{$i}.pdf",
                        'file_name' => "پیوست فعالیت {$activityId}-{$i}.pdf",
                        'file_size' => 1024,
                    ]);
                }
            });
    }

    /**
     * Query count of one whole wire round-trip sequence: open the modal, then
     * fire an update that re-renders it. Mirrors `assertQueryCount()`'s
     * transaction filter but returns the number so two fixture sizes can be
     * compared against each other.
     */
    protected function modalFlowQueryCount(int $ticketId): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticketId)
            // An unrelated change re-renders the open modal — the exact shape
            // that lazy-loaded relations row-by-row before #1176.
            ->set('search', 'هیچ‌وقت مطابق نیست');

        DB::disableQueryLog();

        return collect(DB::getQueryLog())
            ->reject(fn (array $query): bool => Str::startsWith($query['query'], ['BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT']))
            ->count();
    }

    // =====================================================================
    // #1608 — closed tickets cannot be forwarded back open
    // =====================================================================

    public function test_forward_rejects_completed_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $ticket = $this->createTicket(['unit' => $unit, 'status' => 'completed', 'completed_at' => now()]);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('targetUnitName', $target->name)
            ->set('forwardNote', 'بررسی مجدد')
            ->call('forward')
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت بسته قابل ارجاع مجدد نیست.';
            })
            ->assertNotDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت با موفقیت ارجاع شد';
            });

        $ticket->refresh();
        $this->assertSame('completed', $ticket->status);
        $this->assertSame($unit->id, $ticket->unit_id);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    public function test_forward_rejects_rejected_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $ticket = $this->createTicket(['unit' => $unit, 'status' => 'rejected']);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('targetUnitName', $target->name)
            ->set('forwardNote', 'بررسی مجدد')
            ->call('forward')
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت بسته قابل ارجاع مجدد نیست.';
            });

        $ticket->refresh();
        $this->assertSame('rejected', $ticket->status);
        $this->assertSame($unit->id, $ticket->unit_id);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    public function test_forward_rejects_archived_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $archivedAt = now()->subDay()->startOfSecond();
        $ticket = $this->createTicket([
            'unit' => $unit,
            'status' => 'completed',
            'completed_at' => $archivedAt,
            'archived_at' => $archivedAt,
        ]);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('targetUnitName', $target->name)
            ->set('forwardNote', 'بررسی مجدد')
            ->call('forward')
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت بسته قابل ارجاع مجدد نیست.';
            });

        $ticket->refresh();
        $this->assertSame('completed', $ticket->status);
        $this->assertSame($unit->id, $ticket->unit_id);
        $this->assertSame($archivedAt->toDateTimeString(), $ticket->archived_at->toDateTimeString());
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    public function test_forward_rejects_ticket_closed_under_lock(): void
    {
        // The bound model still says `created`; a concurrent complete() landed
        // before the lock. The guard must read the locked row, not the model.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $ticket = $this->createTicket(['unit' => $unit, 'status' => 'created']);

        $this->fakeLockedTicketRow((object) [
            'id' => $ticket->id,
            'unit_id' => $ticket->unit_id,
            'status' => 'completed',
            'current_assignee_id' => null,
            'archived_at' => null,
        ]);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('targetUnitName', $target->name)
            ->set('forwardNote', 'بررسی مجدد')
            ->call('forward')
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['title'] ?? '') === 'تیکت بسته قابل ارجاع مجدد نیست.';
            });

        $ticket->refresh();
        $this->assertSame('created', $ticket->status);
        $this->assertSame($unit->id, $ticket->unit_id);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    public function test_submit_action_forward_rejects_completed_ticket(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $ticket = $this->createTicket(['unit' => $unit, 'status' => 'completed', 'completed_at' => now()]);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('targetUnitName', $target->name)
            ->set('completionNote', 'بررسی مجدد')
            ->call('submitAction')
            ->assertHasErrors(['completionNote']);

        $ticket->refresh();
        $this->assertSame('completed', $ticket->status);
        $this->assertSame($unit->id, $ticket->unit_id);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    public function test_submit_action_forward_rejects_ticket_closed_under_lock(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $ticket = $this->createTicket(['unit' => $unit, 'status' => 'created']);

        $this->fakeLockedTicketRow((object) [
            'id' => $ticket->id,
            'unit_id' => $ticket->unit_id,
            'status' => 'rejected',
            'current_assignee_id' => null,
            'archived_at' => null,
        ]);

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('targetUnitId', $target->id)
            ->set('targetUnitName', $target->name)
            ->set('completionNote', 'بررسی مجدد')
            ->call('submitAction')
            ->assertHasErrors(['completionNote']);

        $ticket->refresh();
        $this->assertSame('created', $ticket->status);
        $this->assertSame($unit->id, $ticket->unit_id);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'forwarded',
        ]);
    }

    // =====================================================================
    // #1768 — completion-modal state
    // =====================================================================

    public function test_cancelling_completion_modal_clears_note_files_and_target(): void
    {
        Storage::fake('local');

        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $a = $this->createTicket(['unit' => $unit, 'user' => $user, 'status' => 'accepted', 'current_assignee_id' => $user->id]);
        $b = $this->createTicket(['unit' => $unit, 'user' => $user, 'status' => 'accepted', 'current_assignee_id' => $user->id]);
        $file = UploadedFile::fake()->create('a.pdf', 10, 'application/pdf');

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $a->id)
            // The modal's markup is always rendered, so `assertSeeHtml` says
            // nothing about the open. Assert the state too: a ticket outside
            // the caller's scope is refused by the gate and the modal stays
            // closed — the failure must point at the FIRST open, not at the
            // last assertion of the chain.
            ->assertSet('isCompletionModalOpen', true)
            ->assertSeeHtml('wire:click="closeCompletionModal"')
            ->set('completionNote', 'یادداشت تیکت الف')
            ->set('completionFiles', [$file])
            ->set('targetUnitId', $target->id)
            ->set('targetUnitName', $target->name)
            ->set('unitSearch', 'مقصد')
            ->call('closeCompletionModal')
            ->assertSet('isCompletionModalOpen', false)
            ->assertSet('completionNote', '')
            ->assertSet('completionFiles', [])
            ->assertSet('targetUnitId', null)
            ->assertSet('targetUnitName', '')
            ->assertSet('unitSearch', '')
            ->call('openCompletionModal', $b->id)
            ->assertSet('isCompletionModalOpen', true)
            ->assertSet('showingTicketId', $b->id)
            ->assertSet('completionNote', '')
            ->assertSet('completionFiles', [])
            ->assertSet('targetUnitId', null);
    }

    public function test_client_side_completion_modal_close_resets_its_state(): void
    {
        Storage::fake('local');

        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $target = $this->createTargetUnit();
        $ticket = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id]);
        $file = UploadedFile::fake()->create('a.pdf', 10, 'application/pdf');

        Livewire::test('tickets.inbox')
            ->call('openCompletionModal', $ticket->id)
            ->set('completionNote', 'پیش‌نویس')
            ->set('completionFiles', [$file])
            ->set('targetUnitId', $target->id)
            // CspModal's ✕/backdrop/Escape do exactly this (`$wire.set(...)`).
            ->set('isCompletionModalOpen', false)
            ->assertSet('completionNote', '')
            ->assertSet('completionFiles', [])
            ->assertSet('targetUnitId', null)
            ->assertSet('targetUnitName', '')
            ->assertSet('unitSearch', '');
    }

    public function test_close_detail_closes_completion_modal_and_submit_without_ticket_toasts(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket(['status' => 'accepted', 'current_assignee_id' => $user->id]);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->call('openCompletionModal', $ticket->id)
            ->set('completionNote', 'گزارش نهایی')
            ->call('closeDetail')
            ->assertSet('showModal', false)
            ->assertSet('showingTicketId', null)
            ->assertSet('isCompletionModalOpen', false)
            ->assertSet('completionNote', '')
            // Stale-form submit: must toast, not findOrFail(null) → 404.
            ->call('submitAction')
            ->assertDispatched('swal', function ($name, $params) {
                return ($params[0]['icon'] ?? null) === 'warning';
            })
            ->assertSet('isCompletionModalOpen', false);

        $this->assertSame('accepted', $ticket->fresh()->status);
        $this->assertDatabaseMissing('task_activities', [
            'ticket_id' => $ticket->id,
            'action' => 'completed',
        ]);
    }

    public function test_cancelling_completion_modal_keeps_an_open_detail_modal_on_its_ticket(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_assigned_tickets', 'manage_unit_tickets']);
        $this->actingAs($user);

        $ticket = $this->createTicket([
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
            'content' => 'محتوای یکتای تیکت الف',
        ]);

        Livewire::test('tickets.inbox')
            ->call('showTicket', $ticket->id)
            ->call('openCompletionModal', $ticket->id)
            ->set('completionNote', 'پیش‌نویس')
            ->call('closeCompletionModal')
            ->assertSet('showModal', true)
            ->assertSet('showingTicketId', $ticket->id)
            ->assertSet('isCompletionModalOpen', false)
            ->assertSee('محتوای یکتای تیکت الف');
    }

    /**
     * #1843: the inbox list must select only the columns the table renders and
     * must never pull the TEXT `content` column. Mirrors #1751's API test
     * (TicketApiTest::test_index_page_query_selects_the_allowlist_without_content).
     * The exact-allowlist assertion is load-bearing: `select *` contains no
     * literal "content", so an absence-only assertion would pass vacuously.
     */
    public function test_inbox_page_query_selects_the_allowlist_without_content(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['view_assigned_tickets']);
        $this->actingAs($user);

        $this->createTicket([
            'unit' => $unit,
            'user' => $user,
            'content' => str_repeat('م', 20000),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test('tickets.inbox')->assertStatus(200);
        $log = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $pageQueries = $log->filter(fn (string $sql): bool => str_starts_with($sql, 'select ')
            && str_contains($sql, ' from "tickets"')
            && ! str_contains($sql, 'count(*)'));

        $this->assertCount(1, $pageQueries, 'exactly one tickets page query expected');

        $sql = (string) $pageQueries->first();

        $this->assertStringNotContainsString('"content"', $sql);
        $this->assertSame(1, preg_match('/^select (.+?) from "tickets"/s', $sql, $m));

        $columns = array_map(fn (string $c): string => trim($c, ' "'), explode(',', $m[1]));
        sort($columns);

        $expected = ['id', 'ticket_code', 'subject', 'priority', 'status', 'user_id', 'unit_id'];
        sort($expected);

        $this->assertSame($expected, $columns, 'the list query must select exactly the allowlist.');
    }
}
