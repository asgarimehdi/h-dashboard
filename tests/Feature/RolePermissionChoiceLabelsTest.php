<?php

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/*
 * Issue #2408 — selected role/permission labels in the edit forms.
 *
 * CspChoicesOffline rendered the selected-chip label with
 * `x-text="option?.{{ $optionLabel }}"`. Livewire's CSP-safe Alpine parser
 * tokenises `?.` as `?` + `.` and throws on the dangling dot, so the binding
 * never applied and the chip showed only the remove icon. The chip now calls
 * the factory's `optionLabel(option)` method (a bare CSP-parseable call).
 *
 * These tests pin the rendered contract of both /users and /roles edit forms:
 * the safe binding is emitted, the rejected expression is gone, and the
 * rendered options backing the selected IDs/names carry the visible labels.
 * The browser-level assertion of the visible chip text lives in
 * tests/e2e/rbac/choice-labels.spec.ts.
 */

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();

    $this->unit = Unit::create(['name' => 'واحد تست']);

    Person::create([
        'n_code' => '1234567890',
        'f_name' => 'مدیر',
        'l_name' => 'تست',
        'u_id' => $this->unit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);

    $this->admin = User::factory()->create([
        'n_code' => '1234567890',
        'password' => Hash::make('password'),
    ]);
    $this->admin->givePermissionTo(['manage_users', 'manage_roles']);
    $this->admin->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

    Session::put('current_unit_id', $this->unit->id);
    $this->confirmedPasswordSession();
});

function choicesOptionsPayloads(string $html): array
{
    preg_match_all(
        '/<script type="application\/json" class="choices-options-data">(.*?)<\/script>/s',
        $html,
        $matches
    );

    return array_map(
        fn (string $json): array => json_decode(html_entity_decode($json), true, 512, JSON_THROW_ON_ERROR),
        $matches[1]
    );
}

test('#2408: /users edit emits CSP-safe selected label binding with role and direct-permission labels', function () {
    $person = Person::create([
        'n_code' => '2223334445',
        'f_name' => 'کاربر',
        'l_name' => 'هدف',
        'u_id' => $this->unit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);
    $target = User::factory()->create(['n_code' => $person->n_code]);
    $target->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);

    $role = Role::create(['name' => 'labelroleusers', 'label' => 'نقش برچسب کاربر']);
    $role->syncPermissions(['calendar']);
    $target->assignRole($role);
    $target->givePermissionTo('kargozini');

    $html = Livewire::actingAs($this->admin)
        ->test('users.index')
        ->call('edit', $target->id)
        ->assertOk()
        ->assertSee('نقش‌ها')
        ->assertSee('دسترسی‌های مستقیم')
        ->assertSee('نقش برچسب کاربر')
        ->assertSee('کارگزینی')
        ->assertSeeHtml('x-text="optionLabel(option)"')
        ->assertDontSeeHtml('option?.')
        ->assertSeeHtml('@click.stop.prevent="toggle(option.id, true)"')
        ->assertSeeHtml('@click.stop.prevent="toggle(option.name, true)"')
        ->html();

    expect(substr_count($html, 'x-text="optionLabel(option)"'))->toBe(2);

    $payloads = choicesOptionsPayloads($html);
    $allOptions = array_merge(...$payloads);

    $selectedRole = collect($allOptions)->firstWhere('id', $role->id);
    $selectedPermission = collect($allOptions)->firstWhere('name', 'kargozini');

    expect($selectedRole)->not->toBeNull()
        ->and($selectedRole['label'])->toBe('نقش برچسب کاربر')
        ->and($selectedPermission)->not->toBeNull()
        ->and($selectedPermission['label'])->toBe('کارگزینی');
});

test('#2408: /roles edit emits CSP-safe selected label binding with permission labels', function () {
    $role = Role::create(['name' => 'labelrolesedit', 'label' => 'نقش برچسب دسترسی']);
    $role->syncPermissions(['calendar', 'kargozini']);

    $html = Livewire::actingAs($this->admin)
        ->test('roles.index')
        ->call('editRole', $role->id)
        ->assertOk()
        ->assertSee('تقویم کارها')
        ->assertSee('کارگزینی')
        ->assertSeeHtml('x-text="optionLabel(option)"')
        ->assertDontSeeHtml('option?.')
        ->assertSeeHtml('@click.stop.prevent="toggle(option.name, true)"')
        ->html();

    expect(substr_count($html, 'x-text="optionLabel(option)"'))->toBe(1);

    $payloads = choicesOptionsPayloads($html);
    $allOptions = array_merge(...$payloads);
    $optionsByName = collect($allOptions)->keyBy('name');

    expect($optionsByName->get('calendar')['label'] ?? null)->toBe('تقویم کارها')
        ->and($optionsByName->get('kargozini')['label'] ?? null)->toBe('کارگزینی');
});
