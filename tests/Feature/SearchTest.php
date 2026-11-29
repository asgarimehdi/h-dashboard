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
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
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
    $this->user->givePermissionTo(['view_all_tickets', 'manage_users']);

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
    $this->user->givePermissionTo(['view_all_tickets', 'manage_users']);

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
