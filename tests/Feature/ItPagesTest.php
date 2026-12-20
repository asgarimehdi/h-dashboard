<?php

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    // #2411: legacy suite exercises the Zabbix-enabled surface.
    config(['features.zabbix' => true]);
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
});

test('guest is redirected from IT pages', function () {
    foreach (['/it/networks', '/it/wireless'] as $url) {
        $this->get($url)->assertRedirect('/login');
    }
});

test('authenticated user can load IT pages', function () {
    // /it/networks and /it/wireless are gated by `role_or_permission:map|bw`
    // (routes/web.php); the components re-check that gate on every update (#1632).
    $this->user->givePermissionTo('map');
    $this->actingAs($this->user);

    Livewire::test('it/networks')->assertStatus(200);
    Livewire::test('it/wireless')->assertStatus(200);
});
