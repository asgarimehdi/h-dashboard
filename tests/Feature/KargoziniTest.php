<?php

namespace Tests\Feature;

use App\Models\Estekhdam;
use App\Models\Person;
use App\Models\Radif;
use App\Models\Semat;
use App\Models\Tahsil;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Tests\TestCase;

covers(Person::class);

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);

    $this->unit = Unit::create(['name' => 'واحد تست']);

    $this->semat = Semat::create(['name' => 'تکنسین']);
    $this->tahsil = Tahsil::create(['name' => 'لیسانس']);
    $this->estekhdam = Estekhdam::create(['name' => 'رسمی']);
    $this->radif = Radif::create(['name' => 'ردیف 1']);

    $this->person = Person::create([
        'n_code' => '1234567890',
        'f_name' => 'تست',
        'l_name' => 'کاربر',
        'u_id' => $this->unit->id,
        's_id' => $this->semat->id,
        't_id' => $this->tahsil->id,
        'e_id' => $this->estekhdam->id,
        'r_id' => $this->radif->id,
    ]);

    $this->user = User::factory()->create(['n_code' => $this->person->n_code]);
    $this->user->givePermissionTo('kargozini');
    $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

    Session::put('current_unit_id', $this->unit->id);
});

test('kargozini lookup pages render and allow CRUD', function ($component, $model, $field, $createMethod) {
    Livewire::actingAs($this->user)
        ->test($component)
        ->assertOk();

    // Create new record
    Livewire::actingAs($this->user)
        ->test($component)
        ->set('name', 'تست جدید')
        ->call($createMethod);

    $this->assertDatabaseHas($model, ['name' => 'تست جدید']);
})->with([
    ['kargozini.estekhdam', 'estekhdams', 'name', 'createEstekhdam'],
    ['kargozini.tahsil', 'tahsils', 'name', 'createTahsil'],
    ['kargozini.semat', 'semats', 'name', 'createSemat'],
    ['kargozini.radif', 'radifs', 'name', 'createRadif'],
]);

test('lookup search resets pagination to page one (issue #2338)', function ($component, $modelClass, $viewKey, $prefix) {
    $modelClass::create(['name' => $prefix.' الف']);
    $modelClass::create(['name' => $prefix.' ب']);

    Livewire::actingAs($this->user)
        ->test($component)
        ->set('perPage', 1)
        ->call('gotoPage', 2)
        ->set('search', $prefix.' الف')
        ->assertViewHas($viewKey, fn ($p) => $p->currentPage() === 1 && $p->total() === 1)
        ->assertSee($prefix.' الف');
})->with([
    ['kargozini.estekhdam', Estekhdam::class, 'estekhdams', 'استخدام'],
    ['kargozini.semat', Semat::class, 'semats', 'سمت'],
    ['kargozini.radif', Radif::class, 'radifs', 'ردیف'],
    ['kargozini.tahsil', Tahsil::class, 'tahsils', 'تحصیل'],
]);

test('persons page allows CRUD and respects organizational scope', function () {
    // #805: writes on this page need `manage_personnel`; the shared
    // $this->user holds only `kargozini` (the read union), so CRUD uses a
    // writer persona. The reader is asserted refused below.
    $writerPerson = Person::create([
        'n_code' => '9876500011',
        'f_name' => 'نویسنده',
        'l_name' => 'تست',
        'u_id' => $this->unit->id,
        's_id' => $this->semat->id,
        't_id' => $this->tahsil->id,
        'e_id' => $this->estekhdam->id,
        'r_id' => $this->radif->id,
    ]);
    $writer = User::factory()->create(['n_code' => $writerPerson->n_code]);
    $writer->givePermissionTo(['kargozini', 'manage_personnel']);
    $writer->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
    Session::put('current_unit_id', $this->unit->id);

    $component = Livewire::actingAs($writer)
        ->test('kargozini.person')
        ->assertOk();

    // The table renders f_name and l_name in separate cells
    $component->assertSee('تست');
    $component->assertSee('کاربر');

    // A `kargozini`-only user is refused the very same write (#805).
    Livewire::actingAs($this->user)
        ->test('kargozini.person')
        ->set('n_code', '5550001112')
        ->set('f_name', 'علی')
        ->set('l_name', 'رضایی')
        ->set('u_id', $this->unit->id)
        ->set('s_id', $this->semat->id)
        ->set('t_id', $this->tahsil->id)
        ->set('e_id', $this->estekhdam->id)
        ->set('r_id', $this->radif->id)
        ->call('savePerson')
        ->assertForbidden();
    $this->assertDatabaseMissing('persons', ['n_code' => '5550001112']);

    // Create new person
    Livewire::actingAs($writer)
        ->test('kargozini.person')
        ->set('n_code', '9876543210')
        ->set('f_name', 'علی')
        ->set('l_name', 'رضایی')
        ->set('u_id', $this->unit->id)
        ->set('s_id', $this->semat->id)
        ->set('t_id', $this->tahsil->id)
        ->set('e_id', $this->estekhdam->id)
        ->set('r_id', $this->radif->id)
        ->call('savePerson');

    $this->assertDatabaseHas('persons', ['n_code' => '9876543210']);

    // Org Scope: Create person in other unit
    $otherUnit = Unit::create(['name' => 'واحد دیگر']);
    Person::create([
        'n_code' => '1112223334',
        'f_name' => 'خارجی',
        'l_name' => 'کاربر',
        'u_id' => $otherUnit->id,
        's_id' => $this->semat->id,
        't_id' => $this->tahsil->id,
        'e_id' => $this->estekhdam->id,
        'r_id' => $this->radif->id,
    ]);

    Livewire::actingAs($this->user)
        ->test('kargozini.person')
        ->assertDontSee('خارجی کاربر');
});

test('kargozini pages are protected by RBAC', function () {
    $noPermUser = User::factory()->create();
    $noPermUser->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

    $pages = [
        '/kargozini/estekhdams',
        '/kargozini/tahsils',
        '/kargozini/semats',
        '/kargozini/radifs',
        '/kargozini/persons',
    ];

    foreach ($pages as $url) {
        $this->actingAs($noPermUser)
            ->get($url)
            ->assertStatus(403);
    }
});

test('person search normalizes Persian characters', function () {
    // Create a person with Persian characters
    $personWithArabic = Person::create([
        'n_code' => '5555555555',
        'f_name' => 'احمد',  // Persian Yeh
        'l_name' => 'محمدی',
        'u_id' => $this->unit->id,
        's_id' => $this->semat->id,
        't_id' => $this->tahsil->id,
        'e_id' => $this->estekhdam->id,
        'r_id' => $this->radif->id,
    ]);

    // Search for Arabic variant (Arabic Yeh instead of Persian Yeh)
    Livewire::actingAs($this->user)
        ->test('kargozini.person')
        ->set('search', 'أحمد') // Arabic Yeh
        ->assertSee('احمد')
        ->assertSee('محمدی');
});
