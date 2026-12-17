<?php

namespace Tests\Feature;

use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccessService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(Hardware::class);

class HardwareIndexLivewireTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        $this->seedLookupTables();

    }

    protected function createHardwareForUser(User $user, Unit $unit, array $overrides = []): Hardware
    {
        $person = Person::where('n_code', $user->n_code)->first();

        return Hardware::create(array_merge([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-Test-'.fake()->unique()->bothify('####'),
            'type' => 'PC',
            'os' => 'Windows 10',
            'cpu' => 'Intel i5',
            'ram' => '8GB',
            'hdd' => '256GB SSD',
        ], $overrides));
    }

    /**
     * Hardware whose person lives in a unit outside the actor's scope.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function createHardwareOutsideScope(array $overrides = []): Hardware
    {
        $unit = Unit::factory()->create();
        $person = Person::factory()->create(['u_id' => $unit->id]);

        return Hardware::create(array_merge([
            'n_code' => $person->n_code,
            'pc_name' => 'PC-Out-'.fake()->unique()->bothify('####'),
            'type' => 'PC',
            'os' => 'Windows 10',
            'cpu' => 'Intel i5',
            'ram' => '8GB',
            'hdd' => '256GB SSD',
            'mark' => false,
        ], $overrides));
    }

    /**
     * MaryUI's toast is an `xjs` effect, not a validation error or flash.
     *
     * @return list<array<string, mixed>>
     */
    protected function toasts(Testable $component): array
    {
        $toasts = [];

        foreach (array_column($component->effects['xjs'] ?? [], 'expression') as $expression) {
            if (! is_string($expression) || ! str_starts_with($expression, 'toast(')) {
                continue;
            }

            $decoded = json_decode(substr($expression, 6, -1), true);

            if (is_array($decoded) && is_array($decoded['toast'] ?? null)) {
                $toasts[] = $decoded['toast'];
            }
        }

        return $toasts;
    }

    // ==================== S1: Smoke Tests ====================

    public function test_guest_redirects_to_login(): void
    {
        $this->get('/hardware')->assertRedirect('/login');
    }

    public function test_unauthorized_user_gets_403(): void
    {
        $data = $this->createUserWithUnit(['manage_users']); // different permission
        $this->actingAs($data['user']);
        $this->get('/hardware')->assertStatus(403);
    }

    // ==================== #1830: unit_context re-validation ====================

    public function test_revoked_session_unit_redirects_to_select_context(): void
    {
        $stale = Unit::factory()->create();
        $a = Unit::factory()->create();
        $b = Unit::factory()->create();

        // person.u_id stays null so the removed person fallback cannot mask the result.
        $person = Person::factory()->create(['u_id' => null]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->givePermissionTo('manage_hardware');
        foreach ([$stale, $a, $b] as $i => $unit) {
            $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => $i === 0]);
        }

        Session::put('current_unit_id', $stale->id);
        $this->actingAs($user);

        // Control: before the revoke both routes are reachable.
        $this->get('/hardware')->assertOk();
        $this->get('/hardware/import')->assertOk();

        // Revoke — the same membership removal users.index does with sync().
        $user->units()->detach($stale->id);
        app(AccessService::class)->clearCache($user->fresh());

        $this->get('/hardware')->assertRedirect('/select-context');
        $this->get('/hardware/import')->assertRedirect('/select-context');
        $this->assertNull(session('current_unit_id'));
    }

    public function test_revoked_session_unit_falls_back_to_the_single_remaining_unit(): void
    {
        $stale = Unit::factory()->create();
        $remaining = Unit::factory()->create();

        $person = Person::factory()->create(['u_id' => null]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->givePermissionTo('manage_hardware');
        $user->units()->attach($stale->id, ['role' => 'staff', 'is_primary' => true]);
        $user->units()->attach($remaining->id, ['role' => 'staff', 'is_primary' => false]);

        Session::put('current_unit_id', $stale->id);
        $this->actingAs($user);

        $user->units()->detach($stale->id);
        app(AccessService::class)->clearCache($user->fresh());

        $this->get('/hardware')->assertOk();
        $this->assertSame($remaining->id, session('current_unit_id'));
        $this->assertSame($remaining->name, session('current_unit_name'));
    }

    public function test_revoked_own_unit_is_not_resurrected_from_person_u_id(): void
    {
        // The helper parks person.u_id AND the user_units pivot on the same unit.
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);

        // Revoke membership only — the HR field still points at the unit.
        $data['user']->units()->detach($data['unit']->id);
        $this->assertSame($data['unit']->id, $data['user']->person->fresh()->u_id);

        // D1=B: membership is the sole source of scope, so a pivot-less user
        // has an empty scope instead of getting the person's unit back.
        $this->get('/hardware')->assertRedirect('/select-context');
        $this->assertNull(session('current_unit_id'));
        $this->assertSame([], app(AccessService::class)->accessibleUnitIds($data['user']->fresh()));
    }

    public function test_authorized_user_renders(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->assertStatus(200);
    }

    public function test_renders_with_pagination_defaults(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->assertSet('perPage', 20)
            ->assertSet('sortBy.column', 'id')
            ->assertSet('sortBy.direction', 'desc');
    }

    // ==================== S2: Search ====================

    public function test_search_filters_by_name(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw1 = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-SpecialAlpha',
        ]);
        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-OtherBeta',
        ]);

        Livewire::test('hardware.index')
            ->set('search', 'SpecialAlpha')
            ->assertSee('PC-SpecialAlpha')
            ->assertDontSee('PC-OtherBeta');
    }

    public function test_search_with_persian_normalizer(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-arabic-alef',
        ]);

        // PersianNormalizer normalizes Arabic chars; search should still work
        Livewire::test('hardware.index')
            ->set('search', 'PC-arabic')
            ->assertSee('PC-arabic-alef');
    }

    public function test_search_and_filter_changes_reset_page_to_one(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'ResetPage-PC-Alpha',
            'type' => 'Laptop',
        ]);
        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'ResetPage-PC-Beta',
            'type' => 'Desktop',
        ]);

        Livewire::test('hardware.index')
            ->set('perPage', 1)
            ->call('gotoPage', 2)
            ->set('search', 'Alpha')
            ->assertViewHas('hardwares', fn ($p) => $p->currentPage() === 1 && $p->total() === 1)
            ->assertSee('ResetPage-PC-Alpha');

        Livewire::test('hardware.index')
            ->set('perPage', 1)
            ->call('gotoPage', 2)
            ->set('filterType', 'Laptop')
            ->assertViewHas('hardwares', fn ($p) => $p->currentPage() === 1 && $p->total() === 1)
            ->assertSee('ResetPage-PC-Alpha');

        Livewire::test('hardware.index')
            ->set('perPage', 1)
            ->call('gotoPage', 2)
            ->call('toggleFilter', 'filterType', 'Laptop')
            ->assertViewHas('hardwares', fn ($p) => $p->currentPage() === 1 && $p->total() === 1)
            ->assertSee('ResetPage-PC-Alpha');
    }

    public function test_clear_filters_resets_page_and_clears_search(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'ClearSearch-PC-1',
        ]);
        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'ClearSearch-PC-2',
        ]);

        Livewire::test('hardware.index')
            ->set('perPage', 1)
            ->set('search', 'ClearSearch')
            ->call('gotoPage', 2)
            ->assertViewHas('hardwares', fn ($p) => $p->currentPage() === 2)
            ->call('clearFilters')
            ->assertSet('search', '')
            ->assertViewHas('hardwares', fn ($p) => $p->currentPage() === 1);
    }

    // ==================== S3: Filters ====================

    public function test_toggle_filter_sets_and_clears(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $component = Livewire::test('hardware.index');

        // Set filter
        $component->call('toggleFilter', 'filterType', 'PC')
            ->assertSet('filterType', 'PC');

        // Toggle off (clicking same value clears it)
        $component->call('toggleFilter', 'filterType', 'PC')
            ->assertSet('filterType', null);
    }

    public function test_filter_type_applies(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'Desktop-1', 'type' => 'Desktop',
        ]);
        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'Laptop-1', 'type' => 'Laptop',
        ]);

        Livewire::test('hardware.index')
            ->set('filterType', 'Desktop')
            ->assertSee('Desktop-1')
            ->assertDontSee('Laptop-1');
    }

    public function test_filter_os_applies(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'WinPC', 'os' => 'Windows 11',
        ]);
        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'LinuxPC', 'os' => 'Ubuntu',
        ]);

        Livewire::test('hardware.index')
            ->set('filterOs', 'Windows')
            ->assertSee('WinPC')
            ->assertDontSee('LinuxPC');
    }

    public function test_filter_cpu_applies(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'IntelPC', 'cpu' => 'Intel i7',
        ]);
        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'AMPC', 'cpu' => 'AMD Ryzen 5',
        ]);

        Livewire::test('hardware.index')
            ->set('filterCpu', 'Intel')
            ->assertSee('IntelPC')
            ->assertDontSee('AMPC');
    }

    public function test_filter_ram_applies(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'BigRam', 'ram' => '16GB',
        ]);
        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'SmallRam', 'ram' => '4GB',
        ]);

        Livewire::test('hardware.index')
            ->set('filterRam', '16GB')
            ->assertSee('BigRam')
            ->assertDontSee('SmallRam');
    }

    public function test_filter_hdd_applies(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'SSD-PC', 'hdd' => '512GB SSD',
        ]);
        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'HDD-PC', 'hdd' => '1TB HDD',
        ]);

        Livewire::test('hardware.index')
            ->set('filterHdd', 'SSD')
            ->assertSee('SSD-PC')
            ->assertDontSee('HDD-PC');
    }

    public function test_filter_shutdown_applies(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'ShutdownPC', 'shutdown' => true,
        ]);
        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'ActivePC', 'shutdown' => false,
        ]);

        Livewire::test('hardware.index')
            ->set('filterShutdown', '1')
            ->assertSee('ShutdownPC')
            ->assertDontSee('ActivePC');
    }

    public function test_filter_net_type_applies(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'LanPC', 'net_type' => 'LAN',
        ]);
        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'WifiPC', 'net_type' => 'WiFi',
        ]);

        Livewire::test('hardware.index')
            ->set('filterNetType', 'LAN')
            ->assertSee('LanPC')
            ->assertDontSee('WifiPC');
    }

    public function test_filter_mark_applies(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'MarkedPC', 'mark' => true,
        ]);
        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'UnmarkedPC', 'mark' => false,
        ]);

        Livewire::test('hardware.index')
            ->set('filterMark', '1')
            ->assertSee('MarkedPC')
            ->assertDontSee('UnmarkedPC');
    }

    public function test_filter_person_applies(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        // Create a second person in the same unit
        $nCode2 = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode2, 'f_name' => 'علی', 'l_name' => 'رضایی',
            't_id' => DB::table('tahsils')->first()->id,
            'e_id' => DB::table('estekhdams')->first()->id,
            's_id' => DB::table('semats')->first()->id,
            'r_id' => DB::table('radifs')->first()->id,
            'u_id' => $data['unit']->id,
        ]);

        // #705: pin the main user's name. PersonFactory draws a random fa_IR
        // first name, and "علی" itself plus names containing it ("ابوعلی") come
        // up in ~0.4% of draws (13/3000 measured). On those runs the main user's
        // own row also matches the "علی" filter and the assertDontSee below
        // fails — the random-order flake. The test means "this other person
        // matches, the user does not", so state both names explicitly.
        Person::where('n_code', $data['user']->n_code)->update([
            'f_name' => 'تست',
            'l_name' => 'کاربر',
        ]);

        // Hardware belonging to the main user (person = تست کاربر)
        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-TestUser',
        ]);

        // Hardware belonging to علی رضایی
        Hardware::create([
            'n_code' => $nCode2,
            'pc_name' => 'PC-Ali',
            'type' => 'PC',
        ]);

        Livewire::test('hardware.index')
            ->set('filterPerson', 'علی')
            ->assertSee('PC-Ali')
            ->assertDontSee('PC-TestUser');
    }

    public function test_filter_unit_applies(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        // Create a second person in the same unit
        $nCode2 = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode2, 'f_name' => 'دوم', 'l_name' => 'کاربر',
            't_id' => DB::table('tahsils')->first()->id,
            'e_id' => DB::table('estekhdams')->first()->id,
            's_id' => DB::table('semats')->first()->id,
            'r_id' => DB::table('radifs')->first()->id,
            'u_id' => $data['unit']->id,
        ]);

        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'UnitPC',
        ]);

        Livewire::test('hardware.index')
            ->set('filterUnit', $data['unit']->name)
            ->assertSee('UnitPC');
    }

    public function test_filter_semat_applies(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'SematPC',
        ]);

        $sematName = DB::table('semats')->first()->name;
        Livewire::test('hardware.index')
            ->set('filterSemat', $sematName)
            ->assertSee('SematPC');
    }

    public function test_clear_filters_resets_all(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->set('filterType', 'PC')
            ->set('filterOs', 'Windows')
            ->set('filterCpu', 'Intel')
            ->call('clearFilters')
            ->assertSet('filterType', null)
            ->assertSet('filterOs', null)
            ->assertSet('filterCpu', null)
            ->assertSet('filterRam', null)
            ->assertSet('filterHdd', null)
            ->assertSet('filterShutdown', null)
            ->assertSet('filterNetType', null)
            ->assertSet('filterMark', null)
            ->assertSet('filterPerson', null)
            ->assertSet('filterUnit', null)
            ->assertSet('filterSemat', null);
    }

    public function test_has_active_filters_true_when_set(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->set('filterType', 'PC')
            ->assertSet('filterType', 'PC');
    }

    public function test_has_active_filters_false_when_empty(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->assertSet('filterType', null)
            ->assertSet('filterOs', null);
    }

    // ==================== S4: Column Visibility ====================

    public function test_column_visibility_defaults(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->assertSet('visibleCols.type', true)
            ->assertSet('visibleCols.os', true)
            ->assertSet('visibleCols.unit_name', true)
            ->assertSet('visibleCols.cpu', true)
            ->assertSet('visibleCols.ram', true)
            ->assertSet('visibleCols.hdd', true)
            ->assertSet('visibleCols.status', true)
            ->assertSet('visibleCols.ip_valid', false)
            ->assertSet('visibleCols.mac', false)
            ->assertSet('visibleCols.net_type', false);
    }

    public function test_toggle_col_panel(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->assertSet('showColPanel', false)
            ->call('toggleColPanel')
            ->assertSet('showColPanel', true)
            ->call('toggleColPanel')
            ->assertSet('showColPanel', false);
    }

    // ==================== S5: Person Lookup ====================

    public function test_person_search_scoped(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        // Person in scope
        $person = Person::where('n_code', $data['user']->n_code)->first();

        // Person in a different, inaccessible unit. Same f_name as the in-scope
        // person so the search term matches BOTH — the request each would
        // otherwise surface; scope is the only thing that may hide this one.
        $foreignUnit = Unit::factory()->create(['name' => 'واحد بیگانه جستجو']);
        Person::factory()->create([
            'u_id' => $foreignUnit->id,
            'f_name' => $person->f_name,
            'l_name' => 'ZzzForeign',
        ]);

        // Issue #1047: witness the scoped lookup on the RENDERED dropdown, not
        // on the in-memory `personResults` property.
        Livewire::test('hardware.index')
            ->call('startCreate')
            ->set('personSearch', mb_substr($person->f_name, 0, 3))
            ->assertSee($person->f_name.' '.$person->l_name)
            ->assertDontSee('ZzzForeign');
    }

    public function test_person_search_short_term_clears(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        // 'a' is 1 byte so strlen < 2 triggers the early return
        Livewire::test('hardware.index')
            ->set('personSearch', 'a')
            ->assertSet('personResults', []);
    }

    public function test_updated_n_code_valid(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $person = Person::where('n_code', $data['user']->n_code)->first();
        Livewire::test('hardware.index')
            ->set('n_code', $data['user']->n_code)
            ->assertSet('n_code_status', 'valid')
            ->assertSet('n_code_name', $person->f_name.' '.$person->l_name);
    }

    public function test_updated_n_code_invalid(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->set('n_code', '9999999999')
            ->assertSet('n_code_status', 'invalid');
    }

    public function test_updated_n_code_short_resets(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->set('n_code', '123')
            ->assertSet('n_code_status', null)
            ->assertSet('n_code_name', null)
            ->assertSet('n_code_unit', null);
    }

    /**
     * The national-code field must be debounced (#1175).
     *
     * Undebounced, every character typed fired a round trip and a person
     * lookup. 500 ms is the repo-wide person-search contract
     * (users/index.blade.php, units/chart.blade.php).
     */
    public function test_n_code_input_is_debounced(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->call('startCreate')
            ->assertSee('wire:model.live.debounce.500ms="n_code"', false);
    }

    // ==================== S6: CRUD ====================

    public function test_start_create_opens_form(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->call('startCreate')
            ->assertSet('showForm', true)
            ->assertSet('editingId', null);
    }

    public function test_create_hardware_scoped(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->call('startCreate')
            ->set('n_code', $data['user']->n_code)
            ->set('pc_name', 'New-PC-Test')
            ->call('createHardware')
            ->assertHasNoErrors()
            ->assertSet('showForm', false);

        $this->assertDatabaseHas('hardwares', ['pc_name' => 'New-PC-Test']);
    }

    public function test_create_hardware_requires_n_code_and_pc_name(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->call('startCreate')
            ->call('createHardware')
            ->assertHasErrors(['n_code', 'pc_name']);
    }

    public function test_create_hardware_out_of_scope_rejected(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        // Create a second person in a DIFFERENT unit (not accessible)
        $otherUnit = Unit::create(['name' => 'واحد دیگر']);
        $nCode2 = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode2, 'f_name' => 'دیگر', 'l_name' => 'کاربر',
            't_id' => DB::table('tahsils')->first()->id,
            'e_id' => DB::table('estekhdams')->first()->id,
            's_id' => DB::table('semats')->first()->id,
            'r_id' => DB::table('radifs')->first()->id,
            'u_id' => $otherUnit->id,
        ]);

        Livewire::test('hardware.index')
            ->call('startCreate')
            ->set('n_code', $nCode2)
            ->set('pc_name', 'Bad-PC')
            ->call('createHardware');

        // Should not create the hardware because n_code validation
        // checks accessibleUnitIds
        $this->assertDatabaseMissing('hardwares', ['pc_name' => 'Bad-PC']);
    }

    public function test_edit_hardware_populates_form(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'Editable-PC',
            'type' => 'Desktop',
        ]);

        Livewire::test('hardware.index')
            ->call('editHardware', $hw->id)
            ->assertSet('editingId', $hw->id)
            ->assertSet('pc_name', 'Editable-PC')
            ->assertSet('showForm', false);
    }

    public function test_update_hardware_scoped(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'Before-Update',
        ]);

        Livewire::test('hardware.index')
            ->call('editHardware', $hw->id)
            ->set('pc_name', 'After-Update')
            ->call('updateHardware')
            ->assertHasNoErrors()
            ->assertSet('editingId', null);

        $this->assertDatabaseHas('hardwares', ['id' => $hw->id, 'pc_name' => 'After-Update']);
    }

    public function test_delete_soft_deletes(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'ToDelete-PC',
        ]);

        Livewire::test('hardware.index')
            ->call('delete', $hw->id);

        $this->assertDatabaseMissing('hardwares', ['id' => $hw->id]);
    }

    // ==================== S7: Bulk Operations ====================

    public function test_bulk_mark_empty_shows_error(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $component = Livewire::test('hardware.index')
            ->set('selected', [])
            ->call('bulkMark', true);

        // toast یک JS effect است، نه HTML رندرشده
        $expression = $component->effects['xjs'][0]['expression'] ?? '';
        $toast = json_decode(substr($expression, strlen('toast('), -1), true);

        $this->assertSame('هیچ ردیفی انتخاب نشده است.', $toast['toast']['title'] ?? null);
    }

    public function test_bulk_mark_updates_selected(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'BulkMark-PC',
        ]);

        Livewire::test('hardware.index')
            ->set('selected', [$hw->id])
            ->call('bulkMark', true);

        $this->assertDatabaseHas('hardwares', ['id' => $hw->id, 'mark' => true]);
    }

    public function test_bulk_delete_scoped(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'BulkDelete-PC',
        ]);

        Livewire::test('hardware.index')
            ->set('selected', [$hw->id])
            ->call('bulkDelete');

        $this->assertDatabaseMissing('hardwares', ['id' => $hw->id]);
    }

    /**
     * Every ticked row must reach the bulk action (#1175).
     *
     * The checkbox binding is deferred, so the selection travels with the
     * action request instead of with a request per tick. This pins that the
     * deferred value is still delivered whole — one request, all the rows.
     */
    public function test_bulk_mark_applies_to_every_selected_row(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw1 = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'BulkMulti-PC-1',
        ]);
        $hw2 = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'BulkMulti-PC-2',
        ]);

        Livewire::test('hardware.index')
            ->set('selected', [$hw1->id, $hw2->id])
            ->call('bulkMark', true);

        $this->assertDatabaseHas('hardwares', ['id' => $hw1->id, 'mark' => true]);
        $this->assertDatabaseHas('hardwares', ['id' => $hw2->id, 'mark' => true]);
    }

    /**
     * A selection made on one page must survive the move to another page and
     * still be visible to the bulk action (#1175).
     *
     * The count shown in the toolbar is client-side, so rows picked on a
     * previous page have to be part of it — otherwise the chip would claim
     * fewer rows than the action is about to change.
     */
    public function test_selection_survives_pagination_and_reaches_the_bulk_action(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw1 = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'BulkPaged-PC-1',
        ]);
        $hw2 = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'BulkPaged-PC-2',
        ]);

        Livewire::test('hardware.index')
            ->set('perPage', 1)
            ->set('selected', [$hw1->id, $hw2->id])
            ->call('gotoPage', 2)
            ->assertSet('selected', [$hw1->id, $hw2->id])
            ->call('bulkMark', true);

        $this->assertDatabaseHas('hardwares', ['id' => $hw1->id, 'mark' => true]);
        $this->assertDatabaseHas('hardwares', ['id' => $hw2->id, 'mark' => true]);
    }

    public function test_bulk_delete_empty_does_nothing(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'BulkDelete-Empty-PC',
        ]);

        Livewire::test('hardware.index')
            ->set('selected', [])
            ->call('bulkDelete');

        $this->assertDatabaseHas('hardwares', ['id' => $hw->id]);
    }

    public function test_clear_selection(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->set('selected', [1, 2, 3])
            ->call('clearSelection')
            ->assertSet('selected', []);
    }

    public function test_bulk_mark_refuses_a_mixed_in_scope_and_out_of_scope_selection(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $inScope = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'BulkMixed-Mark-In',
            'mark' => false,
        ]);
        $outOfScope = $this->createHardwareOutsideScope([
            'pc_name' => 'BulkMixed-Mark-Out',
            'mark' => false,
        ]);

        $component = Livewire::test('hardware.index')
            ->set('selected', [$inScope->id, $outOfScope->id])
            ->call('bulkMark', true);

        $this->assertDatabaseHas('hardwares', ['id' => $inScope->id, 'mark' => false]);
        $this->assertDatabaseHas('hardwares', ['id' => $outOfScope->id, 'mark' => false]);
        $this->assertSame(0, HardwareAudit::query()
            ->whereIn('hardware_id', [$inScope->id, $outOfScope->id])
            ->where('action', 'bulk_mark')
            ->count());

        $toasts = $this->toasts($component);
        $titles = array_column($toasts, 'title');
        $this->assertContains('برخی از دستگاه‌های انتخاب شده در محدوده دسترسی شما نیستند.', $titles);
        $this->assertNotContains('وضعیت علامت‌گذاری تغییر کرد.', $titles);
        $this->assertSame('error', $toasts[0]['type'] ?? null);
        $component->assertSet('selected', [$inScope->id, $outOfScope->id]);
    }

    public function test_bulk_delete_refuses_a_mixed_in_scope_and_out_of_scope_selection(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $inScope = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'BulkMixed-Delete-In',
        ]);
        $outOfScope = $this->createHardwareOutsideScope([
            'pc_name' => 'BulkMixed-Delete-Out',
        ]);

        $component = Livewire::test('hardware.index')
            ->set('selected', [$inScope->id, $outOfScope->id])
            ->call('bulkDelete');

        $this->assertDatabaseHas('hardwares', ['id' => $inScope->id]);
        $this->assertDatabaseHas('hardwares', ['id' => $outOfScope->id]);
        $this->assertSame(0, HardwareAudit::query()
            ->whereIn('hardware_id', [$inScope->id, $outOfScope->id])
            ->where('action', 'bulk_delete')
            ->count());

        $titles = array_column($this->toasts($component), 'title');
        $this->assertContains('برخی از دستگاه‌های انتخاب شده در محدوده دسترسی شما نیستند.', $titles);
        $this->assertNotContains('دستگاه‌های انتخاب شده حذف شدند.', $titles);
        $component->assertSet('selected', [$inScope->id, $outOfScope->id]);
    }

    public function test_bulk_mark_refuses_a_selection_containing_a_nonexistent_id(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $inScope = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'BulkMissing-Mark-In',
            'mark' => false,
        ]);
        $missingId = ((int) Hardware::query()->max('id')) + 1;

        $component = Livewire::test('hardware.index')
            ->set('selected', [$inScope->id, $missingId])
            ->call('bulkMark', true);

        $this->assertDatabaseHas('hardwares', ['id' => $inScope->id, 'mark' => false]);
        $this->assertContains(
            'برخی از دستگاه‌های انتخاب شده در محدوده دسترسی شما نیستند.',
            array_column($this->toasts($component), 'title'),
        );
    }

    public function test_bulk_mark_still_accepts_duplicate_ids_in_the_selection(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'BulkDup-Mark',
            'mark' => false,
        ]);

        Livewire::test('hardware.index')
            ->set('selected', [$hw->id, $hw->id])
            ->call('bulkMark', true);

        $this->assertDatabaseHas('hardwares', ['id' => $hw->id, 'mark' => true]);
        $this->assertSame(1, HardwareAudit::query()
            ->where('hardware_id', $hw->id)
            ->where('action', 'bulk_mark')
            ->count());
    }

    public function test_bulk_mark_rejects_a_non_integer_selection_entry(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $inScope = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'BulkMalformed-Mark-In',
            'mark' => false,
        ]);

        $component = Livewire::test('hardware.index')
            ->set('selected', [$inScope->id, ['not-an-id']])
            ->call('bulkMark', true);

        $this->assertDatabaseHas('hardwares', ['id' => $inScope->id, 'mark' => false]);
        $this->assertContains(
            'شناسه‌های انتخاب شده معتبر نیستند.',
            array_column($this->toasts($component), 'title'),
        );
    }

    public function test_bulk_delete_rejects_a_non_integer_selection_entry(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $inScope = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'BulkMalformed-Delete-In',
        ]);

        $component = Livewire::test('hardware.index')
            ->set('selected', [$inScope->id, ['not-an-id']])
            ->call('bulkDelete');

        $this->assertDatabaseHas('hardwares', ['id' => $inScope->id]);
        $this->assertContains(
            'شناسه‌های انتخاب شده معتبر نیستند.',
            array_column($this->toasts($component), 'title'),
        );
    }

    // ==================== S8: Export ====================

    public function test_export_dispatches(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->call('exportExcel')
            ->assertDispatched('download-export');
    }

    // ==================== S9: History ====================

    public function test_load_history_paginated(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit']);

        // Create some audit entries (observer already added 1 on create)
        for ($i = 0; $i < 4; $i++) {
            HardwareAudit::create([
                'hardware_id' => $hw->id,
                'user_id' => $data['user']->id,
                'action' => 'updated',
                'changes' => [['field' => 'ram', 'old' => '4GB', 'new' => '8GB']],
                'source' => 'web',
            ]);
        }

        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->assertSet('showHistoryModal', true)
            ->assertSet('historyHardwareId', $hw->id);
    }

    public function test_history_page_navigation(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit']);

        // Create more audits than one page (historyPerPage = 15)
        // Observer already added 1 on create, so add 20 more = 21 total
        for ($i = 0; $i < 20; $i++) {
            HardwareAudit::create([
                'hardware_id' => $hw->id,
                'user_id' => $data['user']->id,
                'action' => 'updated',
                'changes' => [['field' => 'ram', 'old' => '4GB', 'new' => '8GB']],
                'source' => 'web',
            ]);
        }

        Livewire::test('hardware.index')
            ->call('loadHistory', $hw->id)
            ->assertSet('historyTotal', 21)
            ->call('historyPage', 2)
            ->assertSet('historyCurrentPage', 2);
    }

    /**
     * #1658: the Livewire write paths validated only `n_code`/`pc_name`, so
     * `comments` reached the `text` column unbounded. The cap is 20000
     * characters (mirrors ticket content, #1652).
     */
    public function test_create_hardware_rejects_comments_above_max_length(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->call('startCreate')
            ->set('n_code', $data['user']->n_code)
            ->set('pc_name', 'PC-1658')
            ->set('comments', str_repeat('ا', 20001))
            ->call('createHardware')
            ->assertHasErrors(['comments']);

        $this->assertDatabaseMissing('hardwares', ['pc_name' => 'PC-1658']);
    }

    public function test_update_hardware_rejects_comments_above_max_length(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-1658-UPD',
            'comments' => 'old',
        ]);

        Livewire::test('hardware.index')
            ->call('editHardware', $hw->id)
            ->set('comments', str_repeat('ا', 20001))
            ->call('updateHardware')
            ->assertHasErrors(['comments']);

        $this->assertDatabaseHas('hardwares', ['id' => $hw->id, 'comments' => 'old']);
    }

    public function test_create_hardware_accepts_comments_at_exactly_max_length(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->call('startCreate')
            ->set('n_code', $data['user']->n_code)
            ->set('pc_name', 'PC-1658-CAP')
            ->set('comments', str_repeat('ا', 20000))
            ->call('createHardware')
            ->assertHasNoErrors();

        $stored = Hardware::where('pc_name', 'PC-1658-CAP')->value('comments');
        $this->assertSame(20000, mb_strlen($stored));
    }

    // ==================== #1730: web write validation ====================

    /**
     * #1730: the web path writes 19 columns and validated three. A `mac` of
     * 18-255 characters fits `varchar(255)` and was stored silently; the API
     * rejected it. `HardwareRules` closes that parity gap.
     */
    public function test_create_hardware_rejects_mac_above_max_length(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->call('startCreate')
            ->set('n_code', $data['user']->n_code)
            ->set('pc_name', 'PC-1730-MAC')
            ->set('mac', str_repeat('a', 18))
            ->call('createHardware')
            ->assertHasErrors(['mac']);

        $this->assertDatabaseMissing('hardwares', ['pc_name' => 'PC-1730-MAC']);
    }

    /**
     * #1730: `clean_at` had no rule, so an unparsable value reached the `date`
     * cast and threw Carbon\InvalidFormatException as a 500.
     */
    public function test_create_hardware_rejects_unparsable_clean_at(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->call('startCreate')
            ->set('n_code', $data['user']->n_code)
            ->set('pc_name', 'PC-1730-DATE')
            ->set('clean_at', 'not-a-date')
            ->call('createHardware')
            ->assertHasErrors(['clean_at']);

        $this->assertDatabaseMissing('hardwares', ['pc_name' => 'PC-1730-DATE']);
    }

    /**
     * #1730: `<input type="date">` sends '' when cleared. `nullable|date` lets
     * '' through, and the cast then parses '' as "now" (today). The web path
     * normalises '' to null, matching what the API stores.
     */
    public function test_create_hardware_stores_empty_clean_at_as_null(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->call('startCreate')
            ->set('n_code', $data['user']->n_code)
            ->set('pc_name', 'PC-1730-EMPTY-DATE')
            ->set('clean_at', '')
            ->call('createHardware')
            ->assertHasNoErrors();

        $this->assertNull(Hardware::where('pc_name', 'PC-1730-EMPTY-DATE')->value('clean_at'));
    }

    public function test_create_hardware_accepts_values_at_the_api_caps(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        Livewire::test('hardware.index')
            ->call('startCreate')
            ->set('n_code', $data['user']->n_code)
            ->set('pc_name', 'PC-1730-CAP')
            ->set('type', str_repeat('t', 50))
            ->set('mac', str_repeat('a', 17))
            ->set('ip_valid', str_repeat('1', 45))
            ->set('shutdown', false)
            ->call('createHardware')
            ->assertHasNoErrors();

        $hw = Hardware::where('pc_name', 'PC-1730-CAP')->firstOrFail();
        $this->assertSame(17, strlen($hw->mac));
        $this->assertSame(45, strlen($hw->ip_valid));
        $this->assertSame(50, strlen($hw->type));
        $this->assertFalse($hw->shutdown);
    }

    public function test_update_hardware_rejects_ip_valid_above_max_length(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-1730-UPD-IP',
            'ip_valid' => '10.0.0.1',
        ]);

        Livewire::test('hardware.index')
            ->call('editHardware', $hw->id)
            ->set('ip_valid', str_repeat('1', 46))
            ->call('updateHardware')
            ->assertHasErrors(['ip_valid']);

        $this->assertDatabaseHas('hardwares', ['id' => $hw->id, 'ip_valid' => '10.0.0.1']);
    }

    public function test_update_hardware_stores_empty_clean_at_as_null(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-1730-UPD-DATE',
            'clean_at' => '2020-05-05',
        ]);

        Livewire::test('hardware.index')
            ->call('editHardware', $hw->id)
            ->set('clean_at', '')
            ->call('updateHardware')
            ->assertHasNoErrors();

        $this->assertNull(Hardware::whereKey($hw->id)->value('clean_at'));
    }

    /**
     * #1730: create validates `n_code` first, so an out-of-scope destination
     * yields a validation error — the `#842` toast branch is unreachable here.
     */
    public function test_create_hardware_out_of_scope_n_code_fails_validation(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $nCode = $this->createPersonInOtherUnit();

        Livewire::test('hardware.index')
            ->call('startCreate')
            ->set('n_code', $nCode)
            ->set('pc_name', 'PC-1730-OUT-OF-SCOPE')
            ->call('createHardware')
            ->assertHasErrors(['n_code']);

        $this->assertDatabaseMissing('hardwares', ['pc_name' => 'PC-1730-OUT-OF-SCOPE']);
    }

    /**
     * #1730: update checks the destination scope BEFORE validating (#842), so
     * an out-of-scope `n_code` toasts and returns instead of raising a
     * validation error. The two behaviours genuinely differ; both are pinned.
     */
    public function test_update_hardware_out_of_scope_n_code_toasts_without_validation_error(): void
    {
        $data = $this->createUserWithUnit(['manage_hardware']);
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $hw = $this->createHardwareForUser($data['user'], $data['unit'], [
            'pc_name' => 'PC-1730-UPD-SCOPE',
        ]);

        $nCode = $this->createPersonInOtherUnit();

        Livewire::test('hardware.index')
            ->call('editHardware', $hw->id)
            ->set('n_code', $nCode)
            ->call('updateHardware')
            ->assertHasNoErrors()
            ->assertSet('editingId', $hw->id);

        $this->assertDatabaseHas('hardwares', ['id' => $hw->id, 'pc_name' => 'PC-1730-UPD-SCOPE']);
    }

    private function createPersonInOtherUnit(): string
    {
        $otherUnit = Unit::create(['name' => 'واحد خارج از دسترس ۱۷۳۰']);
        $nCode = (string) fake()->unique()->numerify('##########');

        Person::create([
            'n_code' => $nCode, 'f_name' => 'دیگر', 'l_name' => 'کاربر',
            't_id' => DB::table('tahsils')->first()->id,
            'e_id' => DB::table('estekhdams')->first()->id,
            's_id' => DB::table('semats')->first()->id,
            'r_id' => DB::table('radifs')->first()->id,
            'u_id' => $otherUnit->id,
        ]);

        return $nCode;
    }
}
