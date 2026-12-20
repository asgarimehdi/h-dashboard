<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Ticket;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccessService;
use App\Services\CacheInvalidationServiceInterface;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\Checksum;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

/**
 * Issue #1169: the first paint is bounded to the visible month grid and
 * `TodoFactory` back-dates up to a month, so a test that only cares about
 * scoping/visibility must ask for a window wide enough to include every
 * factory row instead of relying on an unbounded `getEvents()`.
 */
function calendarEventsForWideWindow(): array
{
    $component = Livewire::test('todo.todo')->instance();
    $component->fetchEvents(
        now()->subYears(2)->startOfDay()->toIso8601String(),
        now()->addYears(2)->endOfDay()->toIso8601String(),
    );

    return $component->getEvents();
}

/**
 * Make the toggle's `FOR UPDATE` probe observe a stale snapshot (#1634).
 *
 * Same mechanism as `TicketApiTest::fakeLockedTicketRow()` (#1608): the facade
 * is swapped for a `DatabaseManager` subclass that delegates `connection()` to
 * the real manager (a fresh manager would open a second PDO outside
 * RefreshDatabase's transaction and see no rows at all) and answers only the
 * `FOR UPDATE` probe with the given row.
 *
 * @param  object|null  $row  the row the lock reports, or null for "gone"
 */
function fakeLockedTodoRow(?object $row): void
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

beforeEach(function () {
    // #2411: legacy suite exercises the Tickets-enabled surface.
    config(['features.tickets' => true]);
    $this->seed(PermissionSeeder::class);

    $this->seedLookupTables();

    $this->unit = Unit::create(['name' => 'واحد تست']);
    $this->person = Person::create([
        'n_code' => '1234567890',
        'f_name' => 'تست',
        'l_name' => 'کاربر',
        'u_id' => $this->unit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);

    $this->user = User::factory()->create([
        'n_code' => '1234567890',
        'password' => Hash::make('password'),
    ]);
    $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
    $this->user->givePermissionTo('calendar');
});

// ==================== Page Load ====================

test('guest is redirected from todo page', function () {
    $this->get('/todo')->assertRedirect('/login');
});

test('todo page loads for authorized user', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->assertStatus(200);
});

test('todo page shows calendar events', function () {
    $this->actingAs($this->user);

    // Create a todo in user's unit
    Todo::factory()->create(['unit_id' => $this->unit->id]);

    // FullCalendar renders events via JS, so we check the component mounts
    // and the events data is available in the component state
    Livewire::test('todo.todo')
        ->assertStatus(200)
        ->assertViewHas('events');
});

// ==================== Modal ====================

test('open modal resets form fields', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->set('title', 'test')
        ->call('openModal')
        ->assertSet('title', '')
        ->assertSet('editingId', null)
        ->assertSet('modal', true);
});

test('open create modal sets start and end dates', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openCreateModal', '2026-10-01', '2026-10-05')
        ->assertSet('modal', true)
        ->assertSet('start_at', '2026-10-01')
        ->assertSet('end_at', '2026-10-05');
});

// ==================== Issue #2113: no person-unit fallback ====================

test('todo form defaults to the session unit when one exists', function () {
    session()->put('current_unit_id', $this->unit->id);
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->assertSet('unit_id', $this->unit->id)
        ->call('openModal')
        ->assertSet('unit_id', $this->unit->id)
        ->call('openCreateModal', '2026-10-01', '2026-10-05')
        ->assertSet('unit_id', $this->unit->id);
});

test('todo form does not fall back to the person unit when the session unit is gone', function () {
    // #2113: the person still has an HR unit, so the removed fallback would
    // have seeded it. The session unit is the only source — a person's `u_id`
    // is not a scope grant (#1830).
    expect($this->person->u_id)->toBe($this->unit->id);
    session()->forget('current_unit_id');
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->assertSet('unit_id', null)
        ->call('openModal')
        ->assertSet('unit_id', null)
        ->call('openCreateModal', '2026-10-01', '2026-10-05')
        ->assertSet('unit_id', null);
});

test('saving from a null default unit creates a creator-owned todo', function () {
    // The null default is the creator-owned null-unit bucket (#838), not an
    // error: `save()` accepts `unit_id === null` and the row stays visible to
    // its creator.
    session()->forget('current_unit_id');
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->assertSet('unit_id', null)
        ->set('title', 'تسک بدون واحد پیش‌فرض')
        ->set('start_date_picker', '1405/07/01')
        ->call('save')
        ->assertHasNoErrors();

    $todo = Todo::where('title', 'تسک بدون واحد پیش‌فرض')->firstOrFail();

    expect($todo->unit_id)->toBeNull()
        ->and($todo->user_id)->toBe($this->user->id);
});

// ==================== Issue #1811: untrusted calendar dates ====================

test('open create modal rejects an unparseable date without storing it', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openCreateModal', 'not-a-date', null)
        ->assertDispatched('swal', function ($name, $params) {
            return ($params[0]['icon'] ?? '') === 'error';
        })
        ->assertSet('modal', false)
        ->assertSet('start_at', null)
        ->assertSet('end_at', null);
});

test('fetch events rejects unparseable dates without storing them', function () {
    $this->actingAs($this->user);

    $component = Livewire::test('todo.todo')
        ->call('fetchEvents', 'not-a-date', 'not-a-date')
        ->assertDispatched('swal', function ($name, $params) {
            return ($params[0]['icon'] ?? '') === 'error';
        });

    // If the garbage bound had been stored, getEvents() would hit a Postgres
    // invalid-timestamp error (SQLSTATE 22007) instead of returning an array.
    expect($component->instance()->getEvents())->toBeArray();

    // A well-formed call still loads events.
    $component
        ->call('fetchEvents', '2026-10-01 00:00:00', '2026-10-31 23:59:59')
        ->assertDispatched('calendar-updated');
});

test('fetch events rejects array arguments without a type error', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('fetchEvents', ['2026-10-01'], ['2026-10-31'])
        ->assertDispatched('swal', function ($name, $params) {
            return ($params[0]['icon'] ?? '') === 'error';
        });
});

test('close modal resets form', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->set('title', 'test')
        ->call('openModal')
        ->call('closeModal')
        ->assertSet('modal', false)
        ->assertSet('title', '');
});

// ==================== Create Todo ====================

test('can create a todo', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', 'وظیفه تستی')
        ->set('start_date_picker', '1405/07/01')
        ->set('start_time_picker', '09:00')
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('todos', ['title' => 'وظیفه تستی', 'user_id' => $this->user->id]);
});

test('create todo requires title', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', '')
        ->set('start_date_picker', '1405/07/01')
        ->call('save')
        ->assertHasErrors(['title']);
});

test('create todo requires start_date_picker', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', 'وظیفه تستی')
        ->set('start_date_picker', '')
        ->call('save')
        ->assertHasErrors(['start_date_picker']);
});

// Issue #1655: Livewire properties are server-trusted, so the date pickers
// must be validated strictly instead of relying on the readonly picker UI.
test('create todo rejects an impossible start date (Aban 31)', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', 'وظیفه تستی')
        ->set('start_date_picker', '1404/08/31')
        ->set('start_time_picker', '09:00')
        ->call('save')
        ->assertHasErrors(['start_date_picker']);

    $this->assertDatabaseCount('todos', 0);
});

test('create todo rejects month 13', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', 'وظیفه تستی')
        ->set('start_date_picker', '1404/13/01')
        ->set('start_time_picker', '09:00')
        ->call('save')
        ->assertHasErrors(['start_date_picker']);

    $this->assertDatabaseCount('todos', 0);
});

test('create todo rejects an impossible end date', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', 'وظیفه تستی')
        ->set('start_date_picker', '1405/07/01')
        ->set('start_time_picker', '09:00')
        ->set('end_date_picker', '1404/08/31')
        ->call('save')
        ->assertHasErrors(['end_date_picker']);

    $this->assertDatabaseCount('todos', 0);
});

test('create todo rejects an impossible time', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', 'وظیفه تستی')
        ->set('start_date_picker', '1405/07/01')
        ->set('start_time_picker', '25:99')
        ->call('save')
        ->assertHasErrors(['start_time_picker']);

    $this->assertDatabaseCount('todos', 0);
});

test('create todo stores the expected Gregorian start_at', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', 'وظیفه تستی')
        ->set('start_date_picker', '1405/07/01')
        ->set('start_time_picker', '10:30')
        ->call('save')
        ->assertHasNoErrors();

    $todo = Todo::query()->where('title', 'وظیفه تستی')->firstOrFail();

    expect($todo->start_at->format('Y-m-d H:i'))->toBe('2026-09-23 10:30');
});

test('create todo accepts the 31st of Shahrivar', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', 'وظیفه تستی')
        ->set('start_date_picker', '1404/06/31')
        ->set('start_time_picker', '10:30')
        ->call('save')
        ->assertHasNoErrors();

    $todo = Todo::query()->where('title', 'وظیفه تستی')->firstOrFail();

    expect($todo->start_at->format('Y-m-d H:i'))->toBe('2025-09-22 10:30');
});

// ==================== Edit Todo ====================

test('can edit a todo', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'عنوان اصلی',
    ]);

    Livewire::test('todo.todo')
        ->call('editEvent', $todo->id)
        ->assertSet('editingId', $todo->id)
        ->assertSet('title', 'عنوان اصلی')
        ->assertSet('modal', true);
});

test('edit saves changes', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'عنوان قبل',
    ]);

    Livewire::test('todo.todo')
        ->call('editEvent', $todo->id)
        ->set('title', 'عنوان جدید')
        ->set('start_date_picker', '1405/07/01')
        ->call('save');

    $this->assertDatabaseHas('todos', ['id' => $todo->id, 'title' => 'عنوان جدید']);
});

test('edit with an impossible date leaves the stored row unchanged', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'عنوان قبل',
        'start_at' => '2026-01-01 08:00:00',
    ]);

    Livewire::test('todo.todo')
        ->call('editEvent', $todo->id)
        ->set('start_date_picker', '1404/08/31')
        ->call('save')
        ->assertHasErrors(['start_date_picker']);

    $this->assertDatabaseHas('todos', [
        'id' => $todo->id,
        'start_at' => '2026-01-01 08:00:00',
    ]);
});

test('editing a todo preserves the original owner', function () {
    $owner = User::factory()->create(['n_code' => '0987654321']);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'عنوان قبل',
        'user_id' => $owner->id,
    ]);

    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('editEvent', $todo->id)
        ->set('title', 'عنوان جدید')
        ->set('start_date_picker', '1405/07/01')
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('todos', ['id' => $todo->id, 'user_id' => $owner->id]);
});

// ==================== #2345: no resurrection / stale completion ====================

test('saving an edit after the todo was concurrently deleted does not resurrect it', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'user_id' => $this->user->id,
        'title' => 'عنوان اصلی',
    ]);

    $component = Livewire::test('todo.todo')->call('editEvent', $todo->id);

    // Delete the row AFTER save()'s scope-check read returns it and BEFORE the
    // write. `updateOrCreate` used to insert an ownerless replacement here.
    $deleted = false;
    DB::listen(function ($query) use (&$deleted, $todo): void {
        if ($deleted) {
            return;
        }

        if (! str_contains($query->sql, 'from "todos"')
            || (int) ($query->bindings[0] ?? 0) !== $todo->id) {
            return;
        }

        $deleted = true;
        DB::table('todos')->where('id', $todo->id)->delete();
    });

    $component
        ->set('title', 'عنوان احیاشده')
        ->set('start_date_picker', '1405/07/01')
        ->call('save');

    expect($deleted)->toBeTrue();
    $this->assertDatabaseMissing('todos', ['id' => $todo->id]);
    $this->assertDatabaseMissing('todos', ['title' => 'عنوان احیاشده']);
});

test('editing a todo does not overwrite a concurrent completion toggle', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'user_id' => $this->user->id,
        'is_completed' => false,
    ]);

    $component = Livewire::test('todo.todo')->call('editEvent', $todo->id);

    // The modal still holds `is_completed = false`; a correctly locked toggle
    // commits `true` before the form is saved.
    $todo->update(['is_completed' => true]);

    $component
        ->set('title', 'عنوان ویرایش‌شده')
        ->set('is_completed', false)
        ->set('start_date_picker', '1405/07/01')
        ->call('save')
        ->assertHasNoErrors();

    expect((bool) $todo->fresh()->is_completed)->toBeTrue();
});

test('creating a todo writes user_id in the initial insert, not a second update', function () {
    $this->actingAs($this->user);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', 'تسک اتمیک')
        ->set('start_date_picker', '1405/07/01')
        ->call('save')
        ->assertHasNoErrors();

    $inserts = array_values(array_filter(
        $queries,
        fn (string $sql): bool => str_starts_with($sql, 'insert into "todos"')
    ));

    expect($inserts)->toHaveCount(1)
        ->and($inserts[0])->toContain('"user_id"')
        ->and(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'update "todos"')))
        ->toBeEmpty();
});

// ==================== Delete Todo ====================

test('can delete a todo', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'قابل حذف',
    ]);

    Livewire::test('todo.todo')
        ->call('editEvent', $todo->id)
        ->call('delete')
        ->assertSet('modal', false);

    $this->assertDatabaseMissing('todos', ['id' => $todo->id]);
});

// ==================== Toggle Complete ====================

test('can toggle todo completion', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'is_completed' => false,
    ]);

    Livewire::test('todo.todo')
        ->call('toggleComplete', $todo->id);

    $todo->refresh();
    $this->assertTrue($todo->is_completed);
});

test('toggle complete on completed todo marks incomplete', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'is_completed' => true,
    ]);

    Livewire::test('todo.todo')
        ->call('toggleComplete', $todo->id);

    $todo->refresh();
    $this->assertFalse($todo->is_completed);
});

// ==================== #1634 — atomic toggleComplete ====================

test('toggleComplete uses the locked row, not the stale model', function () {
    // The stale in-memory model says `false`, but another writer already flipped
    // the row to `true` before our lock. Deriving the new value from the stale
    // model writes `true` again and silently loses our toggle; the locked read
    // must be the source of truth.
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'is_completed' => false,
    ]);
    $this->assertFalse($todo->is_completed);

    fakeLockedTodoRow((object) array_merge(
        $todo->getAttributes(),
        ['is_completed' => true],
    ));

    Livewire::test('todo.todo')
        ->call('toggleComplete', $todo->id);

    $this->assertFalse((bool) $todo->fresh()->is_completed);
});

test('toggleComplete reports a vanished todo without writing', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'is_completed' => false,
    ]);

    fakeLockedTodoRow(null);

    Livewire::test('todo.todo')
        ->call('toggleComplete', $todo->id);

    $this->assertDatabaseHas('todos', ['id' => $todo->id, 'is_completed' => false]);
});

test('double toggleComplete returns to the starting value', function () {
    // Sanity only: two sequential flips also return to the starting value on the
    // buggy read-then-write code, so this is NOT the race guard — the
    // locked-row test above is.
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'is_completed' => false,
    ]);

    Livewire::test('todo.todo')
        ->call('toggleComplete', $todo->id);
    $this->assertTrue((bool) $todo->fresh()->is_completed);

    Livewire::test('todo.todo')
        ->call('toggleComplete', $todo->id);
    $this->assertFalse((bool) $todo->fresh()->is_completed);
});

test('toggleComplete bumps report_todos and dashboard versions', function () {
    // The write must go through the model: a query-builder mass update fires no
    // `Todo::updated`, so report_todos + dashboard would silently stop
    // invalidating (AppServiceProvider).
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'is_completed' => false,
    ]);

    $cache = app(CacheInvalidationServiceInterface::class);
    $reportVersion = $cache->getVersion('report_todos');
    $dashboardVersion = $cache->getVersion('dashboard');

    Livewire::test('todo.todo')
        ->call('toggleComplete', $todo->id);

    $this->assertGreaterThan($reportVersion, $cache->getVersion('report_todos'));
    $this->assertGreaterThan($dashboardVersion, $cache->getVersion('dashboard'));
});

// ==================== Unit Scope ====================

test('todos are scoped to accessible units', function () {
    $this->actingAs($this->user);

    // Create todo in user's unit
    Todo::factory()->create(['unit_id' => $this->unit->id, 'title' => 'تسک واحد من']);

    // Create todo in another unit (not accessible)
    $otherUnit = Unit::create(['name' => 'واحد دیگر']);
    Todo::factory()->create(['unit_id' => $otherUnit->id, 'title' => 'تسک واحد دیگر']);

    // Verify accessible unit IDs don't include the other unit
    $accessibleIds = app(AccessService::class)->accessibleUnitIds($this->user);
    $this->assertContains($this->unit->id, $accessibleIds);
    $this->assertNotContains($otherUnit->id, $accessibleIds);

    // Verify the component loads (FullCalendar renders via JS)
    Livewire::test('todo.todo')
        ->assertStatus(200);
});

test('cannot edit todo from inaccessible unit', function () {
    $this->actingAs($this->user);

    $otherUnit = Unit::create(['name' => 'واحد دیگر']);
    $todo = Todo::factory()->create([
        'unit_id' => $otherUnit->id,
        'title' => 'تسک غیرمجاز',
    ]);

    Livewire::test('todo.todo')
        ->call('editEvent', $todo->id)
        ->assertSet('modal', false);
});

test('cannot delete todo from inaccessible unit', function () {
    $this->actingAs($this->user);

    $otherUnit = Unit::create(['name' => 'واحد دیگر']);
    $todo = Todo::factory()->create([
        'unit_id' => $otherUnit->id,
        'title' => 'تسک غیرمجاز',
    ]);

    // Point editingId at the inaccessible todo (tampered-payload simulation —
    // #[Locked] rejects a plain ->set(), so the snapshot is tampered + resigned)
    tamperEditingId(Livewire::test('todo.todo'), $todo->id)
        ->call('delete');

    $this->assertDatabaseHas('todos', ['id' => $todo->id]);
});

// ==================== #838: save() scope-checks the target row ====================

/**
 * Simulate a tampered client payload pointing editingId at $todoId.
 *
 * $editingId is #[Locked], so a plain ->set() throws before reaching the
 * component — exactly as a real tampered request would. Re-signing the
 * snapshot delivers the forged id to the component, proving the server-side
 * scope-check (not just Locked) refuses the write.
 *
 * @param  Testable  $component
 */
function tamperEditingId($component, int $todoId)
{
    $snapshot = $component->snapshot;
    $snapshot['data']['editingId'] = $todoId;
    unset($snapshot['checksum']);
    $snapshot['checksum'] = Checksum::generate($snapshot);
    $component->snapshot = $snapshot;

    return $component;
}

test('cannot save over a todo from an inaccessible unit', function () {
    $this->actingAs($this->user);

    $otherUnit = Unit::create(['name' => 'واحد دیگر']);
    $todo = Todo::factory()->create([
        'unit_id' => $otherUnit->id,
        'title' => 'عنوان اصلی',
    ]);

    // Attacker points editingId at the foreign row but submits their own unit —
    // the old guard passed and updateOrCreate rewrote + relocated the row.
    tamperEditingId(Livewire::test('todo.todo'), $todo->id)
        ->set('title', 'عنوان هک‌شده')
        ->set('unit_id', $this->unit->id)
        ->set('start_date_picker', '1405/07/01')
        ->call('save');

    $this->assertDatabaseHas('todos', [
        'id' => $todo->id,
        'title' => 'عنوان اصلی',
        'unit_id' => $otherUnit->id,
    ]);
});

test('cannot relocate a todo into the null-unit bucket via save', function () {
    $this->actingAs($this->user);

    $otherUnit = Unit::create(['name' => 'واحد دیگر']);
    $todo = Todo::factory()->create([
        'unit_id' => $otherUnit->id,
        'title' => 'عنوان اصلی',
    ]);

    // unit_id = null short-circuited the old truthy-only guard.
    tamperEditingId(Livewire::test('todo.todo'), $todo->id)
        ->set('title', 'عنوان هک‌شده')
        ->set('unit_id', null)
        ->set('start_date_picker', '1405/07/01')
        ->call('save');

    $this->assertDatabaseHas('todos', [
        'id' => $todo->id,
        'title' => 'عنوان اصلی',
        'unit_id' => $otherUnit->id,
    ]);
});

// ==================== #838: null-unit contract (creator-owned) ====================

test('null-unit todo is invisible and untouchable to a non-creator', function () {
    $otherUnit = Unit::create(['name' => 'واحد دیگر']);
    $otherPerson = Person::create([
        'n_code' => '1111111111',
        'f_name' => 'تست',
        'l_name' => 'دوم',
        'u_id' => $otherUnit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);
    $otherUser = User::factory()->create(['n_code' => '1111111111']);
    $otherUser->units()->attach($otherUnit->id, ['role' => 'staff', 'is_primary' => true]);
    $otherUser->givePermissionTo('calendar');

    $todo = Todo::factory()->create([
        'unit_id' => null,
        'user_id' => $this->user->id,
        'title' => 'تسک شخصی',
    ]);

    $this->actingAs($otherUser);

    // Not listed in the other user's calendar …
    $events = Livewire::test('todo.todo')->viewData('events');
    $this->assertNotContains('todo-'.$todo->id, array_column($events, 'id'));

    // … not editable …
    Livewire::test('todo.todo')
        ->call('editEvent', $todo->id)
        ->assertSet('modal', false);

    // … not deletable …
    tamperEditingId(Livewire::test('todo.todo'), $todo->id)
        ->call('delete');
    $this->assertDatabaseHas('todos', ['id' => $todo->id]);

    // … not toggleable.
    $this->assertFalse((bool) $todo->fresh()->is_completed);
    Livewire::test('todo.todo')
        ->call('toggleComplete', $todo->id);
    $this->assertFalse((bool) $todo->fresh()->is_completed);
});

test('creator can list, edit, toggle and delete their own null-unit todo', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => null,
        'user_id' => $this->user->id,
        'title' => 'تسک شخصی',
        // #1169: the initial payload is bounded to the visible month now, and
        // the factory back-dates up to a month — pin the date inside the
        // window so this visibility assertion is not date-dependent.
        // #1871's overlap rule also hides a finished todo whose `end_at` lies
        // before the window start, and the factory's random `end_at` can land
        // there ~12% of the time (3/25 local runs). A null-unit personal todo
        // is a point event, so pin it end-less.
        'start_at' => now()->toDateTimeString(),
        'end_at' => null,
    ]);

    // Listed in the creator's own calendar …
    $events = Livewire::test('todo.todo')->viewData('events');
    $this->assertContains('todo-'.$todo->id, array_column($events, 'id'));

    // … editable …
    Livewire::test('todo.todo')
        ->call('editEvent', $todo->id)
        ->assertSet('modal', true)
        ->set('title', 'عنوان جدید')
        ->set('start_date_picker', '1405/07/01')
        ->call('save')
        ->assertHasNoErrors();
    $this->assertDatabaseHas('todos', ['id' => $todo->id, 'title' => 'عنوان جدید']);

    // … toggleable …
    Livewire::test('todo.todo')
        ->call('toggleComplete', $todo->id);
    $this->assertTrue((bool) $todo->fresh()->is_completed);

    // … deletable (editingId arrives via the legitimate editEvent path).
    Livewire::test('todo.todo')
        ->call('editEvent', $todo->id)
        ->call('delete');
    $this->assertDatabaseMissing('todos', ['id' => $todo->id]);
});

// ==================== #847 — ticket task_title scope ====================
//
// `getEvents()` built ticket events with `with('task')` and put
// `$ticket->task?->title` straight into `extendedProps.task_title`. This page
// is gated by `calendar` alone — not a ticket permission at all — so it was
// the cheapest read in the whole chain: a user with only `calendar` received
// the title of a todo in a unit they cannot reach.
// =======================================================================

test('calendar hides a ticket task title from another unit', function () {
    $this->actingAs($this->user);

    $victimUnit = Unit::create(['name' => 'واحد قربانی تقویم']);
    $secretTodo = Todo::factory()->create([
        'unit_id' => $victimUnit->id,
        'title' => 'عنوان محرمانه تقویم',
        'is_completed' => false,
    ]);

    // A ticket the viewer legitimately sees (their own unit) which points at
    // the victim's todo — the legacy shape #847's validation now prevents.
    $ticket = Ticket::create([
        'ticket_code' => 'TKT-847-CAL',
        'user_id' => $this->user->id,
        'unit_id' => $this->unit->id,
        'subject' => 'تیکت تقویم',
        'content' => 'محتوا',
        'priority' => 'normal',
        'status' => 'created',
        'task_id' => $secretTodo->id,
    ]);

    $events = calendarEventsForWideWindow();

    $event = collect($events)->firstWhere('extendedProps.ticket_code', 'TKT-847-CAL');

    expect($event)->not->toBeNull();
    expect($event['extendedProps']['task_title'])->toBeNull();
    expect($event['extendedProps']['task_id'])->toBeNull();
});

test('calendar still shows a ticket task title inside the viewer scope', function () {
    $this->actingAs($this->user);

    $myTodo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'وظیفه مجاز تقویم',
        'is_completed' => false,
    ]);

    Ticket::create([
        'ticket_code' => 'TKT-847-OK',
        'user_id' => $this->user->id,
        'unit_id' => $this->unit->id,
        'subject' => 'تیکت تقویم مجاز',
        'content' => 'محتوا',
        'priority' => 'normal',
        'status' => 'created',
        'task_id' => $myTodo->id,
    ]);

    $events = calendarEventsForWideWindow();

    $event = collect($events)->firstWhere('extendedProps.ticket_code', 'TKT-847-OK');

    expect($event)->not->toBeNull();
    expect($event['extendedProps']['task_title'])->toBe('وظیفه مجاز تقویم');
});

// ==================== #1839 — calendar event column narrowing + row cap ====================
//
// `getEvents()` hydrated full `Ticket` rows (including the 20000-char TEXT
// `content`) and full `Todo` rows, then mapped a handful of scalars. The
// unfiltered/half-open path also had no row bound at all.
// =========================================================================

test('calendar ticket events select every mapped column and never content (#1839)', function () {
    $this->actingAs($this->user);

    $task = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'وظیفه تیکت ۱۸۳۹',
    ]);

    $ticket = Ticket::create([
        'ticket_code' => 'TKT-1839-SELECT',
        'user_id' => $this->user->id,
        'unit_id' => $this->unit->id,
        'subject' => 'تیکت محتوای بلند',
        'content' => str_repeat('x', 20000),
        'priority' => 'urgent',
        'status' => 'created',
        'task_id' => $task->id,
    ]);

    DB::enableQueryLog();
    DB::flushQueryLog();

    $events = calendarEventsForWideWindow();

    $log = DB::getQueryLog();
    DB::disableQueryLog();

    $ticketSql = collect($log)->pluck('query')
        ->first(fn (string $q) => str_contains($q, 'from "tickets"'));

    expect($ticketSql)->toBeString()
        ->and($ticketSql)->toContain('"created_at"')
        ->and($ticketSql)->toContain('"subject"')
        ->and($ticketSql)->toContain('"ticket_code"')
        ->and($ticketSql)->toContain('"status"')
        ->and($ticketSql)->toContain('"priority"')
        ->and($ticketSql)->toContain('"task_id"')
        ->and($ticketSql)->not->toContain('"content"');

    $event = collect($events)->firstWhere('extendedProps.ticket_code', 'TKT-1839-SELECT');

    expect($event)->not->toBeNull()
        ->and($event['title'])->toBe('🎫 تیکت محتوای بلند')
        ->and($event['start'])->not->toBeNull()
        ->and(Carbon::parse($event['start'])->toDateTimeString())
        ->toBe($ticket->created_at->toDateTimeString())
        ->and($event['extendedProps']['status'])->toBe('جدید')
        ->and($event['extendedProps']['priority'])->toBe('فوری')
        ->and($event['extendedProps']['task_id'])->toBe($task->id)
        ->and($event['extendedProps']['task_title'])->toBe('وظیفه تیکت ۱۸۳۹');
});

test('calendar todo events select only the mapped columns (#1839)', function () {
    $this->actingAs($this->user);
    Todo::factory()->create(['unit_id' => $this->unit->id]);

    DB::enableQueryLog();
    DB::flushQueryLog();
    calendarEventsForWideWindow();
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    $todoSql = collect($log)->pluck('query')->first(
        fn (string $q) => str_contains($q, 'from "todos"')
            && ! str_contains($q, '"todos"."id" in') // eager load را رد کن
    );

    $select = explode(' from "todos"', $todoSql)[0];

    expect($select)->toContain('"title"')
        ->and($select)->toContain('"start_at"')
        ->and($select)->toContain('"end_at"')
        ->and($select)->toContain('"is_completed"')
        ->and($select)->not->toContain('"unit_id"')
        ->and($select)->not->toContain('"user_id"')
        ->and($select)->not->toContain('"created_at"');
});

test('unbounded calendar load is capped but a windowed load is not (#1839)', function () {
    $this->actingAs($this->user);

    $rows = [];
    for ($i = 1; $i <= 501; $i++) {
        $rows[] = [
            'title' => 'ردیف '.$i,
            'start_at' => '2026-10-10 10:00:00',
            'is_completed' => false,
            'unit_id' => $this->unit->id,
        ];
    }
    DB::table('todos')->insert($rows);

    $component = Livewire::test('todo.todo')->instance();

    // windowed: هیچ capی اعمال نمی‌شود
    $component->fetchEvents('2026-10-01 00:00:00', '2026-10-31 23:59:59');
    expect(collect($component->getEvents())->where('extendedProps.type', 'todo'))->toHaveCount(501);

    // unbounded: cap
    $component->fetchEvents('', '');
    expect(collect($component->getEvents())->where('extendedProps.type', 'todo'))->toHaveCount(500);

    // نیم‌باز هم capped است (شرط `||`)
    $component->fetchEvents('2026-10-01 00:00:00', '');
    expect(collect($component->getEvents())->where('extendedProps.type', 'todo'))->toHaveCount(500);
});

// ==================== Issue #891 — stored XSS in the calendar sink ====================

/**
 * Issue #891: `eventContent` returned `{ html: ... }`, which FullCalendar
 * assigns through `dangerouslySetInnerHTML`. Todo titles — and `Ticket::subject`
 * via `saveTicket()` on the ticket-create page — were concatenated straight
 * into that HTML string, so any calendar viewer executed markup a
 * `create_ticket` holder could plant. `create_ticket` alone was enough to
 * store it, because that page copies the subject into a new `Todo::title`.
 *
 * This asserts the ABSENCE of the raw-HTML path in the view. It cannot observe
 * what a browser does with a string; the behavioural assertion that no injected
 * node appears is in tests/e2e/todo/todo.spec.ts, where a real browser runs.
 * Escaping in the validation layer is deliberately NOT a control here — the
 * sink is client-side, so hardening the rule would not close it.
 */
test('calendar eventContent does not return the raw html injection path', function () {
    $view = file_get_contents(resource_path('views/livewire/todo/todo.blade.php'));

    expect($view)->not->toContain('html:');
});

test('calendar eventContent builds nodes with textContent instead of html', function () {
    // Issue #1352: the calendar init moved out of the Blade `@script` block
    // into resources/js/todo-calendar.js. The shape assertions read the
    // module verbatim; the Blade keeps the negative assertions below.
    $module = file_get_contents(resource_path('js/todo-calendar.js'));

    // domNodes + textContent is the shape that cannot resurrect the bug: there
    // is no string left to escape correctly, so the class of defect cannot recur.
    expect($module)->toContain('domNodes:');
    expect($module)->toContain('textContent');
    expect($module)->toContain('document.createElement');
});

test('calendar completion toggle does not rely on an inline onclick handler', function () {
    $view = file_get_contents(resource_path('views/livewire/todo/todo.blade.php'));
    $module = file_get_contents(resource_path('js/todo-calendar.js'));

    // The icon markup is static and carries no user data, but the inline
    // handler is exactly what the report-only CSP's 'unsafe-inline' allows.
    // Replacing it with addEventListener costs nothing while the lines are open.
    // Issue #1352: the listener lives in the calendar module now.
    expect($view)->not->toContain('onclick=');
    expect($module)->toContain('addEventListener');
});

/**
 * A todo title is stored verbatim and must reach the calendar as DATA. Nothing
 * in the component may escape or strip it — that would be the wrong layer, and
 * it would also make this test's expectation of verbatim text a lie.
 */
test('a todo title containing markup is stored verbatim and reaches the events payload', function () {
    $this->actingAs($this->user);

    $title = '<img src=x onerror=alert(1)>';
    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => $title,
        'is_completed' => false,
    ]);

    expect($todo->fresh()->title)->toBe($title);

    $events = calendarEventsForWideWindow();
    $event = collect($events)->firstWhere('id', 'todo-'.$todo->id);

    expect($event)->not->toBeNull();
    expect($event['title'])->toBe($title);
});

// ==================== Issue #982 — date-range bounded calendar events ====================

/**
 * Issue #982: The calendar's event loading was gated on a non-existent
 * `hasPubliclyVisibleDates` property, so `fetchEvents()` never ran when the
 * user navigated months. The initial unbounded load (cache key `:all::all`)
 * became the permanent payload — all todos and open tickets loaded forever.
 *
 * This test ensures:
 * 1. Events are filtered by the provided date range (both todos and ticket-tasks)
 * 2. Cache keys differ across ranges so narrow views don't collapse to `:all::all`
 */
test('calendar events are bounded by the provided date range', function () {
    $this->actingAs($this->user);

    // Create todos in different months
    $todoInRange = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'در بازه',
        'start_at' => '2026-07-15 10:00:00', // Middle of the range
        'is_completed' => false,
    ]);

    $todoBeforeRange = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'قبل از بازه',
        'start_at' => '2026-06-15 10:00:00', // Before the range
        'end_at' => null,
        'is_completed' => false,
    ]);

    $todoAfterRange = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'بعد از بازه',
        'start_at' => '2026-08-15 10:00:00', // After the range
        'is_completed' => false,
    ]);

    // Test the component instance directly with a specific date range
    $component = Livewire::test('todo.todo')->instance();

    // Use fetchEvents which sets the private calendarStart/calendarEnd
    $component->fetchEvents('2026-07-01 00:00:00', '2026-07-31 23:59:59');

    $events = $component->getEvents();

    // Only the todo in July should be present
    $eventIds = array_column($events, 'id');

    expect($eventIds)->toContain('todo-'.$todoInRange->id);
    expect($eventIds)->not->toContain('todo-'.$todoBeforeRange->id);
    expect($eventIds)->not->toContain('todo-'.$todoAfterRange->id);
});

test('calendar cache key differs across date ranges', function () {
    $this->actingAs($this->user);

    Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'تسک تست',
        'start_at' => '2026-07-15 10:00:00',
        'end_at' => null,
    ]);

    $component = Livewire::test('todo.todo')->instance();

    // Range 1: July 2026
    $component->fetchEvents('2026-07-01 00:00:00', '2026-07-31 23:59:59');
    $events1 = $component->getEvents();

    // Range 2: August 2026
    $component->fetchEvents('2026-08-01 00:00:00', '2026-08-31 23:59:59');
    $events2 = $component->getEvents();

    // The events should be different (empty for August since we only have July data)
    expect($events1)->not->toBeEmpty();
    expect($events2)->toBeEmpty();
});

// ==================== Issue #1169 — the todo calendar's first render is bounded ====================

/**
 * Issue #1169: `mount()` seeds the window the month grid actually shows, so
 * the first paint no longer queries every todo and ticket ever created. Both
 * rows below exist in the database — only the in-window one may reach the
 * payload, which is what makes the first paint bounded rather than merely
 * smaller.
 */
test('initial calendar payload only contains todos inside the seeded month window', function () {
    $this->actingAs($this->user);
    $this->travelTo(Carbon::parse('2026-10-15 12:00:00'));

    $inWindow = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'وظیفه داخل پنجره',
        'start_at' => '2026-10-10 10:00:00',
    ]);

    $outOfWindow = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'وظیفه خارج پنجره',
        'start_at' => '2026-07-10 10:00:00',
        'end_at' => null,
    ]);

    $eventIds = array_column(Livewire::test('todo.todo')->instance()->getEvents(), 'id');

    expect($eventIds)->toContain('todo-'.$inWindow->id);
    expect($eventIds)->not->toContain('todo-'.$outOfWindow->id);

    // Both rows exist: the absence above is the query window, not a missing row.
    $this->assertDatabaseHas('todos', ['id' => $inWindow->id]);
    $this->assertDatabaseHas('todos', ['id' => $outOfWindow->id]);
});

/**
 * The `:all:` fallback key was the visible symptom of the unbounded first
 * render: a null range made every request share one cache entry holding
 * every row. `KeyWritten` is observed through the cache store itself, so the
 * assertion covers the key the component really wrote.
 *
 * #1290: the service hashes `extra` into the key, so the range is no longer
 * readable in the key string. What must still hold is the property the old
 * string asserted: a different range is a different entry, the same range is
 * the same entry, and there is no range-free fallback.
 */
test('calendar cache key is range-scoped and never falls back to all', function () {
    $this->actingAs($this->user);
    $this->travelTo(Carbon::parse('2026-10-15 12:00:00'));

    $keys = [];
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$keys): void {
        if (str_starts_with($event->key, 'calendar:')) {
            $keys[] = $event->key;
        }
    });

    $component = Livewire::test('todo.todo');

    $octoberStart = '2026-10-01T00:00:00+03:30';
    $octoberEnd = '2026-10-31T00:00:00+03:30';
    $novemberStart = '2026-11-01T00:00:00+03:30';
    $novemberEnd = '2026-11-30T00:00:00+03:30';

    $component->call('fetchEvents', $octoberStart, $octoberEnd);
    $october = end($keys);

    $component->call('fetchEvents', $novemberStart, $novemberEnd);
    $november = end($keys);

    // A miss re-writes the same key for the same window (and only then — the
    // version counter is untouched, so the key is identical).
    Cache::flush();
    $component->call('fetchEvents', $octoberStart, $octoberEnd);
    $octoberAgain = end($keys);

    expect($keys)->not->toBeEmpty()
        ->and($october)->toBeString()->toStartWith('calendar:v')
        ->and($november)->not->toBe($october)
        ->and($octoberAgain)->toBe($october)
        ->and(implode("\n", $keys))->not->toContain(':all:');
});

/**
 * The refetch guard lives in the `datesSet` handler in
 * resources/js/todo-calendar.js (issue #1352 moved it out of the Blade
 * `@script` block), so it is asserted structurally here and smoke-tested
 * in a browser in the PR (no JS test harness exists in this suite). A bare
 * unconditional call is exactly what #1169 removed.
 */
test('calendar datesSet guards the refetch with the seeded window', function () {
    // Issue #1352: the handler moved out of the Blade `@script` block into
    // resources/js/todo-calendar.js (same `datesSet: function (info)` shape,
    // 4-space factory indent instead of the Blade's 12).
    $module = file_get_contents(resource_path('js/todo-calendar.js'));

    preg_match('/datesSet:\s*function\s*\(info\)\s*\{(?<body>.*?)\n\s{4}\},/s', $module, $matches);

    expect($matches)->not->toBeEmpty();

    $handler = $matches['body'];

    // Real navigation (month/week/day) still refetches …
    expect($handler)->toContain('fetchEvents');
    // … but only after comparing the incoming range with the seeded window,
    // and only for the very first callback.
    expect($handler)->toContain('firstPaint');
    expect($handler)->toContain('Date.parse');
    expect($handler)->toContain('return');
});

/**
 * #1169 correction: the seeded window must sit on the same week boundaries as
 * FullCalendar's grid (`firstDay: 6` = Saturday) — the Saturday on/before the
 * 1st through the Saturday after the last day. A `subWeek()` window misses
 * those boundaries and the redundant first refetch comes back.
 */
test('calendar window is aligned to the Saturday grid boundaries', function () {
    $this->actingAs($this->user);

    $component = Livewire::test('todo.todo')->instance();

    $cases = [
        '2026-07-15' => ['2026-06-27', '2026-08-01'],
        '2026-08-15' => ['2026-08-01', '2026-09-05'],
        '2026-10-15' => ['2026-09-26', '2026-11-07'],
        '2027-02-15' => ['2027-01-30', '2027-03-06'],
    ];

    foreach ($cases as $month => [$expectedStart, $expectedEnd]) {
        [$start, $end] = $component->calendarWindowFor(Carbon::parse($month));

        expect($start)->toBe(Carbon::parse($expectedStart)->toIso8601String());
        expect($end)->toBe(Carbon::parse($expectedEnd)->toIso8601String());
        expect(Carbon::parse($start)->dayOfWeek)->toBe(Carbon::SATURDAY);
        expect(Carbon::parse($end)->dayOfWeek)->toBe(Carbon::SATURDAY);
        expect(Carbon::parse($start)->lessThanOrEqualTo(Carbon::parse($month)->startOfMonth()))->toBeTrue();
        expect(Carbon::parse($end)->greaterThan(Carbon::parse($month)->endOfMonth()))->toBeTrue();
    }
});

/**
 * Navigation is the supported refetch path and must keep working with the
 * seeded range in place — including a cache entry per window and the original
 * window's entry surviving the neighbour's fetch.
 */
test('navigating to the next month fetches that month with its own cache entry', function () {
    $this->actingAs($this->user);
    $this->travelTo(Carbon::parse('2026-10-15 12:00:00'));

    $october = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'وظیفه مهر',
        'start_at' => '2026-10-20 10:00:00',
        'end_at' => null,
    ]);

    $november = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'وظیفه آبان',
        'start_at' => '2026-11-10 10:00:00',
        'end_at' => null,
    ]);

    $component = Livewire::test('todo.todo')->instance();

    // The seeded window is October's grid: November is outside it.
    expect(array_column($component->getEvents(), 'id'))
        ->toContain('todo-'.$october->id)
        ->not->toContain('todo-'.$november->id);

    [$novStart, $novEnd] = $component->calendarWindowFor(Carbon::parse('2026-11-15'));
    $component->fetchEvents($novStart, $novEnd);

    expect(array_column($component->getEvents(), 'id'))
        ->toContain('todo-'.$november->id)
        ->not->toContain('todo-'.$october->id);

    // A row inserted into October after the November fetch must still be
    // missing when October is requested again: November did not clobber and
    // then re-query October's cache entry.
    //
    // The insert goes through the query builder on purpose: an Eloquent write
    // bumps the `calendar` namespace (Todo write invalidates the calendar
    // cache), which would re-query the window and defeat the observation.
    // This assertion is about the KEY, not about write staleness — same shape
    // as the `tools_stats` query-builder probe in CacheVersionMigration1348Test.
    DB::table('todos')->insert(Todo::factory()->make([
        'unit_id' => $this->unit->id,
        'title' => 'وظیفه دیررس مهر',
        'start_at' => '2026-10-22 10:00:00',
        'end_at' => null,
    ])->getAttributes());

    $lateOctober = Todo::where('title', 'وظیفه دیررس مهر')->firstOrFail();

    [$octStart, $octEnd] = $component->calendarWindowFor(Carbon::parse('2026-10-15'));
    $component->fetchEvents($octStart, $octEnd);

    expect(array_column($component->getEvents(), 'id'))
        ->toContain('todo-'.$october->id)
        ->not->toContain('todo-'.$lateOctober->id);
});

test('rendered calendar receives the seeded window for its first datesSet', function () {
    $this->actingAs($this->user);
    $this->travelTo(Carbon::parse('2026-10-15 12:00:00'));

    $component = Livewire::test('todo.todo');

    [$start, $end] = $component->instance()->calendarWindowFor(Carbon::parse('2026-10-15'));

    // Without these two values in the payload the client-side guard cannot
    // recognise the first callback and #1169's redundant refetch returns.
    expect($component->html())
        ->toContain($start)
        ->toContain($end);
});

test('dead guard property hasPubliclyVisibleDates is absent from the codebase', function () {
    $view = file_get_contents(resource_path('views/livewire/todo/todo.blade.php'));

    // The property should not appear anywhere in the file
    expect($view)->not->toContain('hasPubliclyVisibleDates');
});

// ==================== Issue #1871 — a todo is visible in every window it overlaps ====================

test('a multiday todo is returned for every window it overlaps, and a point todo only for its start window', function () {
    $this->actingAs($this->user);

    $windowStart = Carbon::parse('2026-11-01 00:00:00');
    $windowEnd = Carbon::parse('2026-12-01 00:00:00');

    // starts before the window, ends inside it
    $spanning = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'چندروزه از ماه قبل',
        'start_at' => $windowStart->copy()->subDays(4),
        'end_at' => $windowStart->copy()->addDays(3),
    ]);

    // starts inside the window, ends after it
    $startsInside = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'شروع داخل، پایان بعد',
        'start_at' => $windowStart->copy()->addDays(10),
        'end_at' => $windowEnd->copy()->addDays(5),
    ]);

    // fully inside
    $inside = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'کاملاً داخل',
        'start_at' => $windowStart->copy()->addDays(15),
        'end_at' => $windowStart->copy()->addDays(18),
    ]);

    // fully before
    $fullyBefore = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'کاملاً قبل',
        'start_at' => $windowStart->copy()->subDays(40),
        'end_at' => $windowStart->copy()->subDays(30),
    ]);

    // point todo inside, and the leak guard: point todo before the window
    $pointInside = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'بدون پایان داخل',
        'start_at' => $windowStart->copy()->addDays(20),
        'end_at' => null,
    ]);
    $pointBefore = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'بدون پایان قبل',
        'start_at' => $windowStart->copy()->subDays(40),
        'end_at' => null,
    ]);

    // All fixtures exist before the first fetch: the payload is cached per window.
    $component = Livewire::test('todo.todo')->instance();
    $component->fetchEvents($windowStart->toIso8601String(), $windowEnd->toIso8601String());

    $events = $component->getEvents();
    $ids = array_column($events, 'id');

    expect($ids)->toContain('todo-'.$spanning->id)
        ->toContain('todo-'.$startsInside->id)
        ->toContain('todo-'.$inside->id)
        ->toContain('todo-'.$pointInside->id)
        ->not->toContain('todo-'.$fullyBefore->id)
        ->not->toContain('todo-'.$pointBefore->id);

    // the row is returned with its real range, not clamped to the window
    $spanningEvent = collect($events)->firstWhere('id', 'todo-'.$spanning->id);
    expect($spanningEvent['end'])->not->toBeNull();

    // the absences above are the query window, not missing rows
    $this->assertDatabaseHas('todos', ['id' => $fullyBefore->id]);
    $this->assertDatabaseHas('todos', ['id' => $pointBefore->id]);
});

// #1658: `title` had no upper bound on the Livewire write path, so an
// over-long title reached the varchar(255) column and failed with a 500
// instead of a validation error. The cap is exactly the column width.
test('create todo rejects title above max length', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', str_repeat('ا', 256))
        ->set('start_date_picker', '1405/07/01')
        ->call('save')
        ->assertHasErrors(['title']);

    $this->assertDatabaseCount('todos', 0);
});

test('create todo accepts title at exactly max length', function () {
    $this->actingAs($this->user);
    $title = str_repeat('ا', 255);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', $title)
        ->set('start_date_picker', '1405/07/01')
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('todos', ['title' => $title]);
});

// ==================== #1659: todo date range on update paths ====================

test('save rejects an end date before the start date', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', 'وظیفه تستی')
        ->set('start_date_picker', '1405/07/02')
        ->set('start_time_picker', '09:00')
        ->set('end_date_picker', '1405/07/01')
        ->set('end_time_picker', '09:00')
        ->call('save')
        ->assertHasErrors(['end_date_picker']);

    $this->assertDatabaseCount('todos', 0);
});

test('save rejects an end time before the start time on the same day', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', 'وظیفه تستی')
        ->set('start_date_picker', '1405/07/02')
        ->set('start_time_picker', '10:00')
        ->set('end_date_picker', '1405/07/02')
        ->set('end_time_picker', '08:00')
        ->call('save')
        ->assertHasErrors(['end_date_picker']);

    $this->assertDatabaseCount('todos', 0);
});

test('save accepts an end equal to the start', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', 'وظیفه تستی')
        ->set('start_date_picker', '1405/07/02')
        ->set('start_time_picker', '10:00')
        ->set('end_date_picker', '1405/07/02')
        ->set('end_time_picker', '10:00')
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseCount('todos', 1);
});

test('edit with an inverted range leaves the stored row unchanged', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'عنوان قبل',
        'start_at' => '2026-09-24 10:00:00',
        'end_at' => '2026-09-25 10:00:00',
    ]);

    Livewire::test('todo.todo')
        ->call('editEvent', $todo->id)
        ->set('end_date_picker', '1405/07/01')
        ->call('save')
        ->assertHasErrors(['end_date_picker']);

    $this->assertDatabaseHas('todos', [
        'id' => $todo->id,
        'start_at' => '2026-09-24 10:00:00',
        'end_at' => '2026-09-25 10:00:00',
    ]);
});

test('save allows an empty end date', function () {
    $this->actingAs($this->user);

    Livewire::test('todo.todo')
        ->call('openModal')
        ->set('title', 'وظیفه تستی')
        ->set('start_date_picker', '1405/07/02')
        ->set('start_time_picker', '10:00')
        ->set('end_date_picker', '')
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('todos', ['title' => 'وظیفه تستی', 'end_at' => null]);
});

test('update_todo_dates rejects an end before the start and does not write', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'درگ',
        'start_at' => '2026-09-24 10:00:00',
        'end_at' => '2026-09-25 10:00:00',
    ]);

    Livewire::test('todo.todo')
        ->call('updateTodoDates', $todo->id, '2026-09-24T10:00:00', '2026-09-23T10:00:00')
        ->assertDispatched('swal', function ($name, $params) {
            return ($params[0]['icon'] ?? '') === 'error';
        });

    $this->assertDatabaseHas('todos', [
        'id' => $todo->id,
        'start_at' => '2026-09-24 10:00:00',
        'end_at' => '2026-09-25 10:00:00',
    ]);
});

test('update_todo_dates writes a valid range', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'درگ',
        'start_at' => '2026-09-24 10:00:00',
        'end_at' => '2026-09-25 10:00:00',
    ]);

    Livewire::test('todo.todo')
        ->call('updateTodoDates', $todo->id, '2026-09-26T10:00:00', '2026-09-27T11:00:00')
        ->assertDispatched('swal', function ($name, $params) {
            return ($params[0]['icon'] ?? '') === 'success';
        });

    $this->assertDatabaseHas('todos', [
        'id' => $todo->id,
        'start_at' => '2026-09-26 10:00:00',
        'end_at' => '2026-09-27 11:00:00',
    ]);
});

test('update_todo_dates treats an empty end as no end', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'درگ',
        'start_at' => '2026-09-24 10:00:00',
        'end_at' => '2026-09-25 10:00:00',
    ]);

    Livewire::test('todo.todo')
        ->call('updateTodoDates', $todo->id, '2026-09-26T10:00:00', '');

    $fresh = $todo->fresh();

    expect($fresh->start_at->format('Y-m-d H:i'))->toBe('2026-09-26 10:00')
        ->and($fresh->end_at)->toBeNull();

    $this->assertDatabaseHas('todos', ['id' => $todo->id, 'end_at' => null]);
});

test('update_todo_dates keeps a null end null when dragging an end-less todo', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'درگ بدون پایان',
        'start_at' => '2026-09-24 10:00:00',
        'end_at' => null,
    ]);

    Livewire::test('todo.todo')
        ->call('updateTodoDates', $todo->id, '2026-09-26T10:00:00', '')
        ->assertDispatched('swal', function ($name, $params) {
            return ($params[0]['icon'] ?? '') === 'success';
        });

    $fresh = $todo->fresh();

    expect($fresh->start_at->format('Y-m-d H:i'))->toBe('2026-09-26 10:00')
        ->and($fresh->end_at)->toBeNull();

    $this->assertDatabaseHas('todos', ['id' => $todo->id, 'end_at' => null]);
});

test('update_todo_dates rejects an unparseable date without writing', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'درگ',
        'start_at' => '2026-09-24 10:00:00',
        'end_at' => '2026-09-25 10:00:00',
    ]);

    Livewire::test('todo.todo')
        ->call('updateTodoDates', $todo->id, 'not-a-date', null)
        ->assertDispatched('swal', function ($name, $params) {
            return ($params[0]['icon'] ?? '') === 'error';
        });

    $this->assertDatabaseHas('todos', [
        'id' => $todo->id,
        'start_at' => '2026-09-24 10:00:00',
        'end_at' => '2026-09-25 10:00:00',
    ]);
});

test('update_todo_dates accepts end equal to start', function () {
    $this->actingAs($this->user);

    $todo = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'درگ',
        'start_at' => '2026-09-24 10:00:00',
        'end_at' => '2026-09-25 10:00:00',
    ]);

    Livewire::test('todo.todo')
        ->call('updateTodoDates', $todo->id, '2026-09-26T10:00:00', '2026-09-26T10:00:00')
        ->assertDispatched('swal', function ($name, $params) {
            return ($params[0]['icon'] ?? '') === 'success';
        });

    $this->assertDatabaseHas('todos', [
        'id' => $todo->id,
        'start_at' => '2026-09-26 10:00:00',
        'end_at' => '2026-09-26 10:00:00',
    ]);
});

// ==================== Issue #1873 — dragging must not reset the viewed window ====================

/**
 * Issue #1873: `updateTodoDates()` called `$this->mount()`, which rebuilt the
 * calendar window from `now()` for the rest of that render. The window was
 * also `private`, so Livewire dropped it between requests and every later
 * mutator dispatched an unbounded payload. Persisting the window (`public +
 * #[Locked]`) and removing the `mount()` call together keep the viewed month
 * — the window the user navigated to — for the drag and the next mutator.
 */
test('dragging in a non-current month keeps the viewed window and dispatches it', function () {
    $this->actingAs($this->user);
    $this->travelTo(Carbon::parse('2026-10-15 12:00:00')); // current month = October

    $outside = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'مهر — بیرون پنجره آبان',
        'start_at' => '2026-10-15 10:00:00',
        // #1871 made a todo visible in every window its range overlaps, so the
        // fixture must pin its end: the factory rolls a random `end_at` (70%)
        // between the start and +1 month, and one that lands after the Aban
        // window opens makes this "outside" todo legitimately visible in it —
        // a ~35% flake that failed the whole suite at random.
        'end_at' => '2026-10-15 11:00:00',
    ]);
    $inside = Todo::factory()->create([
        'unit_id' => $this->unit->id,
        'title' => 'آبان — داخل پنجره',
        'start_at' => '2026-11-15 10:00:00',
    ]);

    $component = Livewire::test('todo.todo');

    // The window is set through the public server-side path, never `->set()`
    // (the props are `#[Locked]` after the fix).
    $novStart = '2026-10-31T00:00:00+03:30';
    $novEnd = '2026-12-05T00:00:00+03:30';
    $component->call('fetchEvents', $novStart, $novEnd);

    expect($component->get('calendarStart'))->toBe($novStart)
        ->and($component->get('calendarEnd'))->toBe($novEnd);

    $component->call('updateTodoDates', (string) $inside->id, '2026-11-20T10:00:00', '2026-11-20T11:00:00');

    // After the drag the window is still the viewed month, not the current one.
    expect($component->get('calendarStart'))->toBe($novStart)
        ->and($component->get('calendarEnd'))->toBe($novEnd)
        ->and($component->html())->toContain($novStart)->toContain($novEnd);

    $this->assertDatabaseHas('todos', [
        'id' => $inside->id,
        'start_at' => '2026-11-20 10:00:00',
        'end_at' => '2026-11-20 11:00:00',
    ]);

    $onlyViewedMonth = function (string $name, array $params) use ($inside, $outside): bool {
        $ids = array_column($params['events'] ?? [], 'id');

        return in_array('todo-'.$inside->id, $ids, true)
            && ! in_array('todo-'.$outside->id, $ids, true);
    };

    // The drag success path dispatches the events of the same window.
    $component->assertDispatched('calendar-updated', $onlyViewedMonth);

    // The next mutator must dispatch the same window, not the current month.
    $component->call('toggleComplete', $inside->id);
    $component->assertDispatched('calendar-updated', $onlyViewedMonth);
});
