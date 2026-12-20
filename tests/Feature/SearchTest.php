<?php

use App\Models\Person;
use App\Models\Ticket;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportLifecycleHooks\DirectlyCallingLifecycleHooksNotAllowedException;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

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

    // Membership (`user_units`) is the sole source of scope (#1830, owner
    // decision D1=B). The fixture must hold it explicitly instead of leaning
    // on the person's HR `u_id`, which is no longer an access grant.
    $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
});

test('guest is redirected from search page', function () {
    $this->get('/search')->assertRedirect('/login');
});

test('authenticated user can load search page', function () {
    $this->actingAs($this->user);
    $this->get('/search')->assertStatus(200);
});

test('search page starts with empty state', function () {
    $this->actingAs($this->user);

    Livewire::test('search.index')
        ->assertSet('query', '')
        ->assertSet('hasSearched', false)
        ->assertSet('results.tickets', [])
        ->assertSet('results.todos', [])
        ->assertSet('results.users', [])
        ->assertSet('results.units', []);
});

/**
 * #2048 behavioural ratchet. search.index is read-only at the Livewire surface
 * (it returns projections and writes no rows/dispatches no events), so the
 * server-side outcome it owns is `mount()` — the lifecycle hook must not be
 * callable as a remote action on an open tab. Mirrors maps.map / maps.route.
 */
test('search mount cannot be called as a client action', function () {
    $this->actingAs($this->user);

    $component = Livewire::test('search.index')
        ->assertSet('query', '');

    $this->expectException(DirectlyCallingLifecycleHooksNotAllowedException::class);

    $component->call('mount');
});

test('single persian letter does not search, and the public method stays guarded', function () {
    $this->actingAs($this->user);

    $component = Livewire::test('search.index')
        ->set('query', 'ا')             // 1 character / 2 bytes
        ->assertSet('hasSearched', false)
        ->assertSet('results', ['tickets' => [], 'todos' => [], 'users' => [], 'units' => []]);

    // Snapshot-reachable public method: the second guard must not run the search either.
    $component->call('search')
        ->assertSet('hasSearched', false)
        ->assertSet('results.units', []);
});

test('two persian letters still search', function () {
    $this->actingAs($this->user);
    $this->user->givePermissionTo('organization');

    $component = Livewire::test('search.index')->set('query', 'تس');

    expect($component->get('hasSearched'))->toBeTrue()
        ->and($component->get('results.units.0.name'))->toBe('واحد تست');
});

test('single ascii letter still does not search', function () {
    $this->actingAs($this->user);

    Livewire::test('search.index')
        ->set('query', 'a')
        ->assertSet('hasSearched', false)
        ->assertSet('results.units', []);
});

test('whitespace-only query does not search', function () {
    $this->actingAs($this->user);

    Livewire::test('search.index')
        ->set('query', '  ')
        ->assertSet('hasSearched', false)
        ->assertSet('results.units', []);
});

test('percent wildcards do not match every row', function () {
    $this->actingAs($this->user);
    $this->user->givePermissionTo(['view_all_tickets', 'manage_users', 'organization', 'calendar']);

    Ticket::create([
        'user_id' => $this->user->id,
        'unit_id' => $this->unit->id,
        'ticket_code' => 'TKT-'.uniqid(),
        'subject' => 'QwxAlpha',
        'content' => 'x',
        'status' => 'created',
        'priority' => 'urgent',
    ]);

    Todo::create([
        'title' => 'QwxAlpha',
        'start_at' => now(),
        'unit_id' => $this->unit->id,
        'user_id' => $this->user->id,
    ]);

    $component = Livewire::test('search.index')->set('query', '%%')->call('search');

    expect($component->get('hasSearched'))->toBeTrue()
        ->and($component->get('results'))->toBe([
            'tickets' => [], 'todos' => [], 'users' => [], 'units' => [],
        ]);
});

test('underscore matches only a literal underscore', function () {
    $this->actingAs($this->user);
    $this->user->givePermissionTo('view_all_tickets');

    foreach (['Qwx_One', 'QwxXOne'] as $subject) {
        Ticket::create([
            'user_id' => $this->user->id,
            'unit_id' => $this->unit->id,
            'ticket_code' => 'TKT-'.uniqid(),
            'subject' => $subject,
            'content' => 'x',
            'status' => 'created',
            'priority' => 'urgent',
        ]);
    }

    $tickets = Livewire::test('search.index')
        ->set('query', 'Qwx_O')
        ->call('search')
        ->get('results.tickets');

    expect(array_column($tickets, 'subject'))->toBe(['Qwx_One']);
});

test('escaping does not fold persian variants', function () {
    $this->actingAs($this->user);
    $this->user->givePermissionTo('organization');

    $zwnj = 'حرفه'."\u{200C}".'ای';   // U+200C inside the word
    $arabicYeh = 'عل'."\u{064A}";     // U+064A (Arabic yeh)

    Unit::create(['name' => $zwnj, 'parent_id' => $this->unit->id]);
    Unit::create(['name' => $arabicYeh, 'parent_id' => $this->unit->id]);

    foreach ([$zwnj, $arabicYeh] as $q) {
        $names = array_column(
            Livewire::test('search.index')->set('query', $q)->call('search')->get('results.units'),
            'name'
        );

        expect($names)->toContain($q);
    }
});

test('search page filters tickets by query', function () {
    $this->actingAs($this->user);
    $this->user->givePermissionTo('view_all_tickets');

    Ticket::create([
        'user_id' => $this->user->id,
        'unit_id' => $this->unit->id,
        'ticket_code' => 'TKT-'.uniqid(),
        'subject' => 'تست جستجو',
        'content' => 'محتوا',
        'status' => 'created',
        'priority' => 'urgent',
    ]);

    Livewire::test('search.index')
        ->set('query', 'جستجو')
        ->call('search')
        ->assertSee('تست جستجو');
});

test('create_ticket-only account sees no tickets or users in search', function () {
    $this->actingAs($this->user);
    $this->user->givePermissionTo('create_ticket');

    Ticket::create([
        'user_id' => $this->user->id,
        'unit_id' => $this->unit->id,
        'ticket_code' => 'TKT-'.uniqid(),
        'subject' => 'گزارش محرمانه',
        'content' => 'SECRET-BODY-897',
        'status' => 'created',
        'priority' => 'urgent',
    ]);

    $results = Livewire::test('search.index')
        ->set('query', 'محرمانه')
        ->call('search')
        ->get('results');

    expect($results['tickets'])->toBe([])
        ->and($results['users'])->toBe([])
        ->and(json_encode($results))->not->toContain('SECRET-BODY-897');
});

test('manage_users holder still sees users branch', function () {
    $this->actingAs($this->user);
    $this->user->givePermissionTo('manage_users');

    $colleague = Person::create([
        'n_code' => '9988776655',
        'f_name' => 'QwxKmgmt',
        'l_name' => 'Testi',
        'u_id' => $this->unit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);
    User::factory()->create(['n_code' => $colleague->n_code]);

    Livewire::test('search.index')
        ->set('query', 'QwxKmgmt')
        ->call('search')
        ->assertSee('QwxKmgmt');
});

test('search payload exposes only projected keys', function () {
    $this->actingAs($this->user);
    $this->user->givePermissionTo(['view_all_tickets', 'manage_users', 'organization', 'calendar']);

    Ticket::create([
        'user_id' => $this->user->id,
        'unit_id' => $this->unit->id,
        'ticket_code' => 'TKT-'.uniqid(),
        'subject' => 'Ticket QwxProj',
        'content' => 'SECRET-CONTENT-897',
        'status' => 'created',
        'priority' => 'urgent',
    ]);

    $colleague = Person::create([
        'n_code' => '1122334455',
        'f_name' => 'QwxColleague',
        'l_name' => 'QwxProj',
        'phone' => '09120000000',
        'birth_date' => '1990-01-01',
        'u_id' => $this->unit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);
    User::factory()->create(['n_code' => $colleague->n_code]);

    Todo::create([
        'title' => 'Todo QwxProj',
        'start_at' => now(),
        'unit_id' => $this->unit->id,
        'user_id' => $this->user->id,
    ]);

    $results = Livewire::test('search.index')
        ->set('query', 'QwxProj')
        ->call('search')
        ->get('results');

    $ticket = $results['tickets'][0];
    expect($ticket)->toHaveKeys(['id', 'ticket_code', 'subject', 'status', 'unit'])
        ->and($ticket)->toHaveCount(5)
        ->and($ticket)->not->toHaveKey('content')
        ->and($ticket['unit'])->toHaveKeys(['id', 'name'])
        ->and($ticket['unit'])->toHaveCount(2);

    $foundUser = collect($results['users'])->firstWhere('id', '<>', $this->user->id)
        ?? $results['users'][0];
    expect($foundUser)->toHaveKeys(['id', 'person'])
        ->and($foundUser)->toHaveCount(2)
        ->and($foundUser['person'])->toHaveKeys(['f_name', 'l_name', 'semat'])
        ->and($foundUser['person'])->toHaveCount(3);

    $todo = $results['todos'][0];
    expect($todo)->toHaveKeys(['id', 'title', 'start_at', 'is_completed'])
        ->and($todo)->toHaveCount(4)
        ->and($todo)->not->toHaveKey('user_id');

    $payload = json_encode($results);
    expect($payload)->not->toContain('SECRET-CONTENT-897')
        ->and($payload)->not->toContain('09120000000')
        ->and($payload)->not->toContain('1122334455')
        ->and($payload)->not->toContain('1990-01-01');

    $unitResults = Livewire::test('search.index')
        ->set('query', 'تست')
        ->call('search')
        ->get('results');

    expect($unitResults['units'][0])->toHaveKeys(['id', 'name'])
        ->and($unitResults['units'][0])->toHaveCount(2);
});

test('global search plucks the in-scope user ids once per scope window', function () {
    $this->actingAs($this->user);

    // Exact signature of the in-scope user-id pluck (#2008): a bare `id`
    // projection over users with the two whereHas subqueries. The users
    // branch itself projects `id`, `n_code`, so it does not match.
    $plucks = fn (): array => collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $sql): bool => str_starts_with($sql, 'select "id" from "users"')
            && str_contains($sql, '"user_units"'))
        ->values()
        ->all();

    $component = Livewire::test('search.index');

    DB::enableQueryLog();

    $component->set('query', 'تس');          // keystroke 1 — opens the scope window
    expect($plucks())->toHaveCount(1);

    DB::flushQueryLog();
    $component->set('query', 'تست');         // keystroke 2 — different term, same scope
    expect($plucks())->toHaveCount(0);

    DB::flushQueryLog();
    $component->call('search');              // same term, results cache hit
    expect($plucks())->toHaveCount(0);
});

test('search cache keys keep two different scopes apart', function () {
    $otherUnit = Unit::create(['name' => 'واحد دوم']);

    $personA = Person::create([
        'n_code' => '7000000001', 'f_name' => 'QwxScoped', 'l_name' => 'Alpha',
        'u_id' => $this->unit->id, 's_id' => 1, 't_id' => 1, 'e_id' => 1, 'r_id' => 1,
    ]);
    $userA = User::factory()->create(['n_code' => $personA->n_code]);
    $userA->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

    $personB = Person::create([
        'n_code' => '7000000002', 'f_name' => 'QwxScoped', 'l_name' => 'Beta',
        'u_id' => $otherUnit->id, 's_id' => 1, 't_id' => 1, 'e_id' => 1, 'r_id' => 1,
    ]);
    $userB = User::factory()->create(['n_code' => $personB->n_code]);
    $userB->units()->attach($otherUnit->id, ['role' => 'staff', 'is_primary' => true]);

    $userA->givePermissionTo('manage_users');
    $userB->givePermissionTo('manage_users');

    $idsFor = function (User $viewer): array {
        $this->actingAs($viewer);

        return array_column(
            Livewire::test('search.index')->set('query', 'QwxScoped')->call('search')->get('results.users'),
            'id'
        );
    };

    expect($idsFor($userA))->toBe([$userA->id])
        ->and($idsFor($userB))->toBe([$userB->id]);
});

test('search cache keys keep two users with the same scope apart', function () {
    $other = User::factory()->create(['n_code' => '7000000003']);
    $other->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
    $this->user->givePermissionTo('calendar');
    $other->givePermissionTo('calendar');

    $mine = Todo::create(['title' => 'QwxOwner', 'start_at' => now(), 'unit_id' => null, 'user_id' => $this->user->id]);
    $theirs = Todo::create(['title' => 'QwxOwner', 'start_at' => now(), 'unit_id' => null, 'user_id' => $other->id]);

    $idsFor = function (User $viewer): array {
        $this->actingAs($viewer);

        return array_column(
            Livewire::test('search.index')->set('query', 'QwxOwner')->call('search')->get('results.todos'),
            'id'
        );
    };

    expect($idsFor($this->user))->toBe([$mine->id])
        ->and($idsFor($other))->toBe([$theirs->id]);
});

test('search result links point to openable destinations and ticket status is localized', function () {
    $this->actingAs($this->user);
    $this->user->givePermissionTo(['view_assigned_tickets', 'manage_users', 'organization', 'calendar']);
    $this->unit->update(['name' => 'واحد QwxLink']);

    $colleague = Person::create([
        'n_code' => '7000000101', 'f_name' => 'همکار', 'l_name' => 'QwxLink',
        'u_id' => $this->unit->id, 's_id' => 1, 't_id' => 1, 'e_id' => 1, 'r_id' => 1,
    ]);
    User::factory()->create(['n_code' => $colleague->n_code]);

    $ticket = Ticket::create([
        'user_id' => $this->user->id,
        'unit_id' => $this->unit->id,
        'ticket_code' => 'TKT-QWX-LINK',
        'subject' => 'تیکت QwxLink',
        'content' => 'محتوا',
        'status' => 'created',
        'priority' => 'urgent',
    ]);

    Todo::create([
        'title' => 'کار QwxLink',
        'start_at' => now(),
        'unit_id' => $this->unit->id,
        'user_id' => $this->user->id,
    ]);

    Livewire::test('search.index')
        ->set('query', 'QwxLink')
        ->call('search')
        ->assertSeeHtml('href="/tickets/inbox?highlight='.$ticket->id.'"')
        ->assertSeeHtml('href="/users"')
        ->assertSeeHtml('href="/units"')
        ->assertSeeHtml('href="/todo"')
        ->assertDontSeeHtml('/profile?id=')
        ->assertSee('جدید')
        ->assertDontSeeText('created');
});

test('ticket search destination opens the highlighted ticket in inbox', function () {
    $this->actingAs($this->user);
    $this->user->givePermissionTo('view_assigned_tickets');

    $ticket = Ticket::create([
        'user_id' => $this->user->id,
        'unit_id' => $this->unit->id,
        'ticket_code' => 'TKT-QWX-HL',
        'subject' => 'تیکت برجسته QwxHighlight',
        'content' => 'محتوا',
        'status' => 'forwarded',
        'priority' => 'urgent',
    ]);

    Livewire::withQueryParams(['highlight' => $ticket->id])
        ->test('tickets.inbox')
        ->assertSet('showModal', true)
        ->assertSet('showingTicketId', $ticket->id)
        ->assertSet('statusFilter', 'all')
        ->assertSee('تیکت برجسته QwxHighlight')
        ->assertSee('ارجاع شده');
});

test('inbox ignores a highlight outside the viewers scope and keeps default filters', function () {
    $this->actingAs($this->user);
    $this->user->givePermissionTo('view_assigned_tickets');

    $otherUnit = Unit::create(['name' => 'واحد دیگر']);
    $other = Ticket::create([
        'user_id' => $this->user->id,
        'unit_id' => $otherUnit->id,
        'ticket_code' => 'TKT-QWX-OUT',
        'subject' => 'تیکت خارج از دسترس',
        'content' => 'محتوا',
        'status' => 'created',
        'priority' => 'urgent',
    ]);

    Livewire::withQueryParams(['highlight' => $other->id])
        ->test('tickets.inbox')
        ->assertSet('showModal', false)
        ->assertSet('showingTicketId', null)
        ->assertSet('statusFilter', 'pending');
});

test('view_all_tickets-only result links to monitoring search instead of the inbox route', function () {
    $this->actingAs($this->user);
    $this->user->givePermissionTo('view_all_tickets');

    Ticket::create([
        'user_id' => $this->user->id,
        'unit_id' => $this->unit->id,
        'ticket_code' => 'TKT-QWX-VIEWALL',
        'subject' => 'تیکت QwxViewAll',
        'content' => 'محتوا',
        'status' => 'created',
        'priority' => 'urgent',
    ]);

    Livewire::test('search.index')
        ->set('query', 'QwxViewAll')
        ->call('search')
        ->assertSeeHtml('href="/monitoring?search=TKT-QWX-VIEWALL"')
        ->assertDontSeeHtml('/tickets/inbox');

    Livewire::withQueryParams(['search' => 'TKT-QWX-VIEWALL'])
        ->test('tickets.monitoring')
        ->assertSee('تیکت QwxViewAll');
});

test('search branches are gated by their destination permissions', function (
    array $permissions,
    ?string $visibleKey,
    string $seenLink,
) {
    $this->actingAs($this->user);

    if ($permissions !== []) {
        $this->user->givePermissionTo($permissions);
    }

    $this->unit->update(['name' => 'واحد QwxGate']);

    $colleague = Person::create([
        'n_code' => '7000000102', 'f_name' => 'همکار', 'l_name' => 'QwxGate',
        'u_id' => $this->unit->id, 's_id' => 1, 't_id' => 1, 'e_id' => 1, 'r_id' => 1,
    ]);
    User::factory()->create(['n_code' => $colleague->n_code]);

    Ticket::create([
        'user_id' => $this->user->id,
        'unit_id' => $this->unit->id,
        'ticket_code' => 'TKT-QWX-GATE',
        'subject' => 'تیکت QwxGate',
        'content' => 'محتوا',
        'status' => 'created',
        'priority' => 'urgent',
    ]);

    Todo::create([
        'title' => 'کار QwxGate',
        'start_at' => now(),
        'unit_id' => $this->unit->id,
        'user_id' => $this->user->id,
    ]);

    $component = Livewire::test('search.index')
        ->set('query', 'QwxGate')
        ->call('search');

    $results = $component->get('results');

    foreach (['tickets', 'todos', 'users', 'units'] as $key) {
        if ($key === $visibleKey) {
            expect($results[$key])->not->toBe([]);
        } else {
            expect($results[$key])->toBe([]);
        }
    }

    $allLinks = [
        'ticket-inbox' => 'href="/tickets/inbox?highlight=',
        'ticket-monitoring' => 'href="/monitoring?search=',
        'users' => 'href="/users"',
        'profile' => '/profile?id=',
        'units' => 'href="/units"',
        'todo' => 'href="/todo"',
    ];

    foreach ($allLinks as $name => $link) {
        if ($name === $seenLink) {
            $component->assertSeeHtml($link);
        } else {
            $component->assertDontSeeHtml($link);
        }
    }

    if ($visibleKey === null) {
        $component->assertSee('نتیجه‌ای یافت نشد');
    }
})->with([
    'no permissions' => [[], null, 'none'],
    'organization only' => [['organization'], 'units', 'units'],
    'calendar only' => [['calendar'], 'todos', 'todo'],
    'manage_users only' => [['manage_users'], 'users', 'users'],
    'view_assigned_tickets only' => [['view_assigned_tickets'], 'tickets', 'ticket-inbox'],
]);

test('search ticket status uses the model label map', function (string $status, string $label) {
    $this->actingAs($this->user);
    $this->user->givePermissionTo('view_all_tickets');

    Ticket::create([
        'user_id' => $this->user->id,
        'unit_id' => $this->unit->id,
        'ticket_code' => 'TKT-QWX-STATUS',
        'subject' => 'تیکت QwxStatus',
        'content' => 'محتوا',
        'status' => $status,
        'priority' => 'urgent',
    ]);

    Livewire::test('search.index')
        ->set('query', 'QwxStatus')
        ->call('search')
        ->assertSee($label)
        ->assertDontSeeText($status);
})->with([
    'forwarded' => ['forwarded', 'ارجاع شده'],
    'accepted' => ['accepted', 'در حال پیگیری'],
    'completed' => ['completed', 'پایان یافته'],
    'rejected' => ['rejected', 'رد شده'],
]);
