<?php

namespace Tests\Feature;

use App\Models\DiseaseCase;
use App\Models\Hardware;
use App\Models\Person;
use App\Models\Ticket;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\UnitPopulation;
use App\Models\UnitType;
use App\Models\User;
use App\Services\AccessService;
use App\Support\RoleGuard;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

class UnitsIndexLivewireTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // #2411: legacy suite exercises the Tickets-enabled surface.
        config(['features.tickets' => true]);
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();

        DB::table('unit_types')->insert([
            ['id' => 1, 'name' => 'وزارت بهداشت', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'دانشگاه علوم پزشکی', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'name' => 'معاونت بهداشت', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 4, 'name' => 'شبکه بهداشت', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 5, 'name' => 'مرکز خدمات جامع سلامت شهری', 'created_at' => now(), 'updated_at' => now()],
            // #875: the two seeded self-referencing types. They encode real
            // intent (ستادی under ستادی, فوریت under فوریت) and stay in the
            // seeder — the walker is what has to terminate on them.
            ['id' => 17, 'name' => 'فوریت', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 22, 'name' => 'واحد ستادی', 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('unit_type_relationships')->insert([
            ['child_unit_type_id' => 2, 'allowed_parent_unit_type_id' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['child_unit_type_id' => 3, 'allowed_parent_unit_type_id' => 2, 'created_at' => now(), 'updated_at' => now()],
            ['child_unit_type_id' => 4, 'allowed_parent_unit_type_id' => 3, 'created_at' => now(), 'updated_at' => now()],
            ['child_unit_type_id' => 5, 'allowed_parent_unit_type_id' => 4, 'created_at' => now(), 'updated_at' => now()],
            // #875: the cycle that hung getAllowedUnitTypes() for every
            // account whose unit carries one of these types.
            ['child_unit_type_id' => 22, 'allowed_parent_unit_type_id' => 22, 'created_at' => now(), 'updated_at' => now()],
            ['child_unit_type_id' => 17, 'allowed_parent_unit_type_id' => 17, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('regions')->insert([
            ['id' => 1, 'name' => 'استان تست', 'type' => 'province', 'parent_id' => null, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'شهرستان الف', 'type' => 'county', 'parent_id' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'name' => 'شهرستان ب', 'type' => 'county', 'parent_id' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->resetSequence('unit_types', 'id');
        $this->resetSequence('regions', 'id');
        $this->resetSequence('unit_type_relationships', 'id');

        // The component treats unit id 1 as the ministry HQ (userUnitLevel =
        // 'ministry'). Postgres sequences are non-transactional, so whether a
        // test's first unit lands on id=1 depends on random test order.
        // Pin the sequence so created units start at id 2 and level logic
        // falls through to the region-based province/county branches.
        DB::statement("SELECT setval('units_id_seq', GREATEST(COALESCE((SELECT MAX(id) FROM units), 1), 1))");
    }

    protected function resetSequence(string $table, string $column): void
    {
        try {
            $maxId = DB::table($table)->max($column);
            if ($maxId !== null) {
                DB::statement("SELECT setval('\"{$table}_{$column}_seq\"', {$maxId}, true)");
            }
        } catch (\Exception $e) {
            // Sequence might not exist — safe to ignore
        }
    }

    // ==================== #857: empty unit scope must not list the org ====================

    public function test_index_leaks_nothing_on_an_empty_scope(): void
    {
        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode, 'f_name' => 'بدون واحد', 'l_name' => 'کاربر',
            't_id' => 1, 'e_id' => 1, 's_id' => 1, 'r_id' => 1, 'u_id' => null,
        ]);

        $user = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $user->givePermissionTo('organization');

        $foreignUnit = Unit::create(['name' => 'واحد بیرونی تست']);

        $this->actingAs($user);

        $this->assertSame([], app(AccessService::class)->accessibleUnitIds(), 'the fixture must really be an empty scope');

        Livewire::test('units.index')
            ->assertDontSee('واحد بیرونی تست');

        $component = Livewire::test('units.index');

        $this->assertSame(0, $component->instance()->units()->total(), 'the paginator must fail closed on an empty scope');
    }

    public function test_build_tree_with_empty_accessible_ids_returns_empty(): void
    {
        $parent = Unit::create(['name' => 'والد درخت']);
        $child = Unit::create(['name' => 'فرزند درخت', 'parent_id' => $parent->id]);

        // [] means "in scope of nothing" — fail closed (#857)
        $roots = Unit::buildTree([$parent->id], []);
        $this->assertCount(0, $roots);

        // null keeps the caller-wants-no-filter contract
        $roots = Unit::buildTree([$parent->id], null);
        $this->assertCount(1, $roots);
    }

    // ==================== Smoke tests ====================

    public function test_authorized_renders(): void
    {
        $result = $this->createUserWithUnit(['organization']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($user);

        Livewire::test('units.index')->assertStatus(200);
    }

    public function test_unauthorized_403(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_users']);
        $this->actingAs($user);

        $this->get('/units')->assertStatus(403);
    }

    // ==================== Search ====================

    public function test_search_by_name(): void
    {
        $result = $this->createUserWithUnit(['organization']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($user);

        Unit::create(['name' => 'بیمارستان امیرالمؤمنین', 'unit_type_id' => 5, 'parent_id' => $unit->id, 'region_id' => 2]);
        Unit::create(['name' => 'خانه بهداشت ولیعصر', 'unit_type_id' => 5, 'parent_id' => $unit->id, 'region_id' => 2]);

        Livewire::test('units.index')
            ->set('search', 'امیر')
            ->assertSee('بیمارستان امیرالمؤمنین')
            ->assertDontSee('خانه بهداشت ولیعصر');
    }

    public function test_search_resets_page_to_one(): void
    {
        $result = $this->createUserWithUnit(['organization']);
        $this->actingAs($result['user']);

        Unit::create(['name' => 'واحد جستجوی الف', 'unit_type_id' => 5, 'parent_id' => $result['unit']->id, 'region_id' => 2]);
        Unit::create(['name' => 'واحد جستجوی ب', 'unit_type_id' => 5, 'parent_id' => $result['unit']->id, 'region_id' => 2]);

        Livewire::test('units.index')
            ->set('perPage', 1)
            ->call('gotoPage', 2)
            ->set('search', 'جستجوی الف')
            ->assertViewHas('units', fn ($p) => $p->currentPage() === 1 && $p->total() === 1)
            ->assertSee('واحد جستجوی الف');
    }

    // ==================== Per-page toggle ====================

    public function test_perpage_toggle(): void
    {
        $result = $this->createUserWithUnit(['organization']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($user);

        foreach (range(1, 15) as $i) {
            Unit::create(['name' => "واحد {$i}", 'unit_type_id' => 5, 'parent_id' => $unit->id, 'region_id' => 2]);
        }

        Livewire::test('units.index')->set('perPage', 10)->assertStatus(200);
    }

    // ==================== Sorting ====================

    public function test_sorting(): void
    {
        $result = $this->createUserWithUnit(['organization']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($user);

        Unit::create(['name' => 'edelta', 'unit_type_id' => 5, 'parent_id' => $unit->id, 'region_id' => 2]);
        Unit::create(['name' => 'alpha', 'unit_type_id' => 5, 'parent_id' => $unit->id, 'region_id' => 2]);

        Livewire::test('units.index')
            ->set('sortBy', ['column' => 'name', 'direction' => 'asc'])
            ->assertStatus(200);
    }

    // ==================== Dropdown cascading ====================

    public function test_dropdown_cascading(): void
    {
        $result = $this->createUserWithUnit(['organization']);
        $user = $result['user'];
        $unit = $result['unit'];
        $unit->update(['unit_type_id' => 1]);
        $this->actingAs($user);

        Livewire::test('units.index')
            ->set('unit_type_id', 5)
            ->assertSet('province_id', null)
            ->assertSet('region_id', null)
            ->assertSet('parent_id', null);

        Livewire::test('units.index')
            ->set('province_id', 1)
            ->assertSet('region_id', null)
            ->assertSet('parent_id', null);

        Livewire::test('units.index')
            ->set('region_id', 2)
            ->assertSet('parent_id', null);
    }

    // ==================== #875: self-referencing unit types must not hang the walker ====================

    /**
     * A user in a ستادی (type 22) unit. The seeded [22,22] relationship is a
     * self-edge, so a walker with no visited set never empties its frontier.
     * The unit must also carry a county region, otherwise determineUserLevel()
     * falls through to the branch that leaves userUnitLevel null.
     */
    private function userInSelfReferencingUnit(int $unitTypeId): User
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => $unitTypeId, 'region_id' => 2]);
        $this->actingAs($user);

        return $user;
    }

    public function test_allowed_unit_types_terminate_on_self_referencing_type_22(): void
    {
        $this->userInSelfReferencingUnit(22);

        // Does not return at all without the fix.
        Livewire::test('units.index')->assertStatus(200);
    }

    public function test_allowed_unit_types_terminate_on_self_referencing_type_17(): void
    {
        $this->userInSelfReferencingUnit(17);

        Livewire::test('units.index')->assertStatus(200);
    }

    public function test_self_referencing_type_is_deduped_not_truncated(): void
    {
        $this->userInSelfReferencingUnit(22);

        $unitTypes = Livewire::test('units.index')
            ->call('openModalForCreate')
            ->instance()->unitTypes;

        // The [22,22] row encodes real intent, so a ستادی manager must still
        // be offered ستادی — the cycle is deduped, not cut away. Asserting the
        // member (rather than only "no hang") is what separates a visited-set
        // fix from a depth cap that silently truncates the dropdown.
        $this->assertCount(1, $unitTypes);
        $this->assertSame(22, $unitTypes->first()->id);
    }

    public function test_allowed_unit_types_are_unique_on_an_acyclic_chain(): void
    {
        // The fixture chain is 1 → 2 → 3 → 4 → 5, so a type-2 user reaches the
        // descendants {3, 4, 5} — not their own type. Nothing may repeat.
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 2, 'region_id' => 1]);
        $this->actingAs($user);

        $ids = Livewire::test('units.index')
            ->call('openModalForCreate')
            ->instance()->unitTypes->pluck('id')->all();

        $this->assertSame([3, 4, 5], $ids);
        $this->assertSame($ids, array_values(array_unique($ids)), 'the dropdown must not repeat a type');
    }

    public function test_allowed_unit_types_come_back_in_id_order_whatever_the_heap_layout(): void
    {
        // `whereIn` over a small table takes a Seq Scan, so PostgreSQL returns
        // the rows in *physical* heap order — not id order. The suite's
        // inserts/rollbacks leave that heap unsorted, which is how #1940's CI
        // saw [5, 3, 4] where [3, 4, 5] was expected. The three child types
        // below are inserted in a deliberately scrambled physical order so
        // the regression reproduces on demand instead of depending on the
        // ambient heap layout.
        DB::table('unit_types')->insert([
            ['id' => 300, 'name' => 'نوع والد', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 303, 'name' => 'نوع ۳۰۳', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 301, 'name' => 'نوع ۳۰۱', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 302, 'name' => 'نوع ۳۰۲', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('unit_type_relationships')->insert([
            ['child_unit_type_id' => 303, 'allowed_parent_unit_type_id' => 300, 'created_at' => now(), 'updated_at' => now()],
            ['child_unit_type_id' => 301, 'allowed_parent_unit_type_id' => 300, 'created_at' => now(), 'updated_at' => now()],
            ['child_unit_type_id' => 302, 'allowed_parent_unit_type_id' => 300, 'created_at' => now(), 'updated_at' => now()],
        ]);

        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 300, 'region_id' => 1]);
        $this->actingAs($user);

        $ids = Livewire::test('units.index')
            ->call('openModalForCreate')
            ->instance()->unitTypes->pluck('id')->all();

        $this->assertSame([301, 302, 303], $ids);
    }

    public function test_allowed_unit_types_stay_finite_on_the_dropdown_reentry_path(): void
    {
        $this->userInSelfReferencingUnit(22);

        // The unitTypes computed re-runs the same walk on every cascading
        // change of the form while the modal is open.
        Livewire::test('units.index')
            ->call('openModalForCreate')
            ->set('unit_type_id', 22)
            ->assertStatus(200);
    }

    public function test_depth_cap_truncates_rather_than_hanging_on_a_long_chain(): void
    {
        // A chain far deeper than any real hierarchy (100 → 101 → … → 139),
        // with the seeded self-edges removed so this exercises the cap alone.
        // Ids start at 100 to clear the fixture rows (1-5, 17, 22) — and the
        // matching unit_types rows must exist too, otherwise the final
        // UnitType::whereIn() would filter the answer back down and the
        // assertion would pass for the wrong reason.
        DB::table('unit_type_relationships')->delete();

        $base = 100;
        $length = 40;
        $types = [];
        $chain = [];
        for ($i = 0; $i < $length; $i++) {
            $types[] = ['id' => $base + $i, 'name' => 'نوع '.($base + $i), 'created_at' => now(), 'updated_at' => now()];
        }
        for ($i = 0; $i < $length - 1; $i++) {
            $chain[] = [
                'child_unit_type_id' => $base + $i + 1,
                'allowed_parent_unit_type_id' => $base + $i,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('unit_types')->insert($types);
        DB::table('unit_type_relationships')->insert($chain);

        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => $base, 'region_id' => 1]);
        $this->actingAs($user);

        $ids = Livewire::test('units.index')
            ->call('openModalForCreate')
            ->instance()->unitTypes->pluck('id')->all();

        // All 39 descendants are reachable, but the guard must truncate the
        // walk rather than return them: a future data error degrades into a
        // short dropdown instead of a hung request.
        $this->assertNotEmpty($ids);
        $this->assertLessThan(
            $length - 1,
            count($ids),
            'the depth cap must bound the walk rather than return every descendant'
        );
    }

    // ==================== Create unit ====================

    public function test_create_unit(): void
    {
        // Parent = type 2 (university). Allowed child = type 3 (deputy).
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2]);
        $this->actingAs($user);

        Livewire::test('units.index')
            ->set('name', 'unit_test_name')
            ->set('unit_type_id', 3) // deputy — allowed child of university (type 2)
            ->set('parent_id', $parent->id)
            ->call('saveUnit');

        $this->assertDatabaseHas('units', ['name' => 'unit_test_name', 'unit_type_id' => 3]);
    }

    /**
     * #1707: a failed create must leave the modal open with the user's input.
     *
     * The failure is induced on `eloquent.creating` — the point where a real
     * persistence error surfaces — because a genuine PG error would abort the
     * RefreshDatabase transaction (same constraint documented on
     * `test_delete_unit_with_tickets_is_refused`).
     */
    public function test_create_unit_keeps_modal_and_form_when_the_save_throws(): void
    {
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2]);
        $this->actingAs($user);

        Unit::creating(function (): void {
            throw new \RuntimeException('simulated persistence failure');
        });

        try {
            Livewire::test('units.index')
                ->call('openModalForCreate')
                ->set('name', 'واحد ذخیره‌نشده')
                ->set('unit_type_id', 3)
                ->set('parent_id', $parent->id)
                ->call('saveUnit')
                ->assertSet('modal', true)
                ->assertSet('name', 'واحد ذخیره‌نشده')
                ->assertSet('parent_id', $parent->id);
        } finally {
            Unit::getEventDispatcher()->forget('eloquent.creating: '.Unit::class);
        }

        $this->assertDatabaseMissing('units', ['name' => 'واحد ذخیره‌نشده']);
    }

    // ==================== Edit unit ====================

    public function test_edit_unit(): void
    {
        // Parent = type 2 (university). Child = type 3 (deputy).
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2]);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد قبل', 'unit_type_id' => 3,
            'region_id' => 2, 'parent_id' => $parent->id,
        ]);

        Livewire::test('units.index')
            ->call('editUnit', $target->id)
            ->assertSet('editingId', $target->id)
            ->assertSet('name', 'واحد قبل')
            ->assertSet('modal', true);

        Livewire::test('units.index')
            ->call('editUnit', $target->id)
            ->set('name', 'unit_updated_name')
            ->call('saveUnit');

        $this->assertDatabaseHas('units', ['id' => $target->id, 'name' => 'unit_updated_name']);
    }

    /**
     * #1707: a save that throws must not close the modal, wipe the form, or
     * write a population row.
     *
     * The row is deleted between `editUnit()` and `saveUnit()`, so
     * `findOrFail()` throws the way it would on a concurrent delete. The scope
     * check still passes because the accessible list was cached during
     * `editUnit()` and nothing invalidated it in between; if that ever stops
     * holding, the scope toast fires first and this test goes red on the
     * toast assertion — fix the trigger, not the assertion.
     */
    public function test_edit_unit_keeps_modal_and_form_when_the_row_vanished(): void
    {
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2]);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد حذف‌شده', 'unit_type_id' => 3,
            'region_id' => 2, 'parent_id' => $parent->id,
        ]);

        Log::spy();
        Log::shouldReceive('warning')->once();

        $component = Livewire::test('units.index')->call('editUnit', $target->id);
        $component->set('name', 'نام جدید')->set('description', 'توضیح جدید');

        DB::table('units')->where('id', $target->id)->delete();

        $component->call('saveUnit')
            ->assertSet('modal', true)
            ->assertSet('editingId', $target->id)
            ->assertSet('name', 'نام جدید')
            ->assertSet('description', 'توضیح جدید');

        $this->toastContaining($component, 'خطا');
        $this->assertDatabaseMissing('units', ['name' => 'نام جدید']);
    }

    // ==================== #1679: can_receive_tickets write authority ====================

    public function test_edit_unit_preserves_can_receive_tickets_without_manage_permission(): void
    {
        // #1679: `organization` alone may open the edit modal but must not
        // write the ticket flag. The stored value has to survive the update.
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2]);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد قبل', 'unit_type_id' => 3,
            'region_id' => 2, 'parent_id' => $parent->id,
            'can_receive_tickets' => true,
        ]);

        Livewire::test('units.index')
            ->call('editUnit', $target->id)
            ->set('name', 'unit_updated_name')
            ->call('saveUnit');

        $this->assertDatabaseHas('units', [
            'id' => $target->id,
            'name' => 'unit_updated_name',
            'can_receive_tickets' => true,
        ]);
    }

    public function test_create_unit_never_grants_can_receive_tickets_without_manage_permission(): void
    {
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2]);
        $this->actingAs($user);

        Livewire::test('units.index')
            ->call('openModalForCreate')
            ->set('name', 'unit_created_name')
            ->set('unit_type_id', 3)
            ->set('parent_id', $parent->id)
            ->set('can_receive_tickets', true)
            ->call('saveUnit');

        $this->assertDatabaseHas('units', [
            'name' => 'unit_created_name',
            'can_receive_tickets' => false,
        ]);
    }

    public function test_edit_unit_can_clear_can_receive_tickets_with_manage_permission(): void
    {
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization', 'manage_unit_tickets']);
        $parent->update(['unit_type_id' => 2]);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد قبل', 'unit_type_id' => 3,
            'region_id' => 2, 'parent_id' => $parent->id,
            'can_receive_tickets' => true,
        ]);

        Livewire::test('units.index')
            ->call('editUnit', $target->id)
            ->set('can_receive_tickets', false)
            ->call('saveUnit');

        $this->assertDatabaseHas('units', [
            'id' => $target->id,
            'can_receive_tickets' => false,
        ]);
    }

    public function test_edit_unit_can_keep_can_receive_tickets_with_manage_permission(): void
    {
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization', 'manage_unit_tickets']);
        $parent->update(['unit_type_id' => 2]);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد قبل', 'unit_type_id' => 3,
            'region_id' => 2, 'parent_id' => $parent->id,
            'can_receive_tickets' => true,
        ]);

        Livewire::test('units.index')
            ->call('editUnit', $target->id)
            ->set('name', 'unit_updated_name')
            ->call('saveUnit');

        $this->assertDatabaseHas('units', [
            'id' => $target->id,
            'can_receive_tickets' => true,
        ]);
    }

    public function test_ticket_capability_toggle_in_form_is_privileged_only(): void
    {
        // #1679: presentation only — the guard stays in saveUnit(). Assert on
        // the wire:model binding, never on the «پذیرش تیکت» text (the table
        // header carries the same label).
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        Livewire::test('units.index')
            ->call('openModalForCreate')
            ->assertDontSeeHtml('wire:model="can_receive_tickets"');

        ['user' => $privileged] = $this->createUserWithUnit(['organization', 'manage_unit_tickets']);
        $this->actingAs($privileged);

        Livewire::test('units.index')
            ->call('openModalForCreate')
            ->assertSeeHtml('wire:model="can_receive_tickets"');
    }

    // ==================== Validation errors ====================

    public function test_validation_errors(): void
    {
        $result = $this->createUserWithUnit(['organization']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($user);

        Livewire::test('units.index')
            ->call('saveUnit')
            ->assertHasErrors(['name', 'unit_type_id']);
    }

    // ==================== Delete unit ====================

    public function test_delete_unit(): void
    {
        $result = $this->createUserWithUnit(['organization']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($user);

        // #817: in-scope child of the caller's unit (the old version created
        // a rootless unit outside the subtree and asserted the delete — i.e.
        // it pinned the vulnerable behaviour).
        $target = Unit::create([
            'name' => 'واحد قابل حذف', 'unit_type_id' => 5,
            'region_id' => 2, 'parent_id' => $unit->id,
        ]);

        Livewire::test('units.index')->call('deleteUnit', $target->id);

        $this->assertDatabaseMissing('units', ['id' => $target->id]);
    }

    // ==================== #817: out-of-scope delete refused ====================

    public function test_delete_unit_denied_out_of_scope(): void
    {
        $result = $this->createUserWithUnit(['organization']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($user);

        $outsider = Unit::create([
            'name' => 'واحد خارجی', 'unit_type_id' => 5, 'region_id' => 2,
        ]);

        Livewire::test('units.index')->call('deleteUnit', $outsider->id);

        $this->assertDatabaseHas('units', ['id' => $outsider->id]);
    }

    // ==================== #817: edit refused out of scope ====================

    public function test_edit_unit_denied_out_of_scope(): void
    {
        $result = $this->createUserWithUnit(['organization']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($user);

        $outsider = Unit::create([
            'name' => 'واحد خارجی', 'unit_type_id' => 5, 'region_id' => 2,
        ]);

        Livewire::test('units.index')
            ->call('editUnit', $outsider->id)
            ->assertSet('editingId', null)
            ->assertSet('modal', false);
    }

    // ==================== #817: cross-unit parent_id refused ====================

    public function test_save_unit_denied_with_out_of_scope_parent(): void
    {
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2]);
        $this->actingAs($user);

        $outsider = Unit::create(['name' => 'والد خارجی', 'unit_type_id' => 4]);

        Livewire::test('units.index')
            ->set('name', 'واحد نباید ساخته شود')
            ->set('unit_type_id', 3)
            ->set('parent_id', $outsider->id)
            ->call('saveUnit');

        $this->assertDatabaseMissing('units', ['name' => 'واحد نباید ساخته شود']);
        $this->assertEquals($outsider->id, Unit::find($outsider->id)->id);
    }

    // ==================== #1649: incompatible parent type refused ====================

    public function test_save_unit_denied_with_incompatible_parent_type(): void
    {
        // Parent = type 2 (university); type 4 (network) may only sit under
        // type 3 (deputy). The shared rule must reject this, as the old inline
        // check did — this is the web half of the #1649 parity contract.
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2]);
        $this->actingAs($user);

        Livewire::test('units.index')
            ->set('name', 'واحد نامجاز')
            ->set('unit_type_id', 4)
            ->set('parent_id', $parent->id)
            ->call('saveUnit');

        $this->assertDatabaseMissing('units', ['name' => 'واحد نامجاز']);
    }

    // ==================== #817: self/descendant parent (cycle) refused ====================

    public function test_save_unit_denied_with_descendant_parent(): void
    {
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2]);
        $this->actingAs($user);

        $child = Unit::create([
            'name' => 'فرزند', 'unit_type_id' => 3,
            'region_id' => 2, 'parent_id' => $parent->id,
        ]);
        $grandchild = Unit::create([
            'name' => 'نوه', 'unit_type_id' => 4,
            'region_id' => 2, 'parent_id' => $child->id,
        ]);
        $originalParentId = $child->parent_id;

        Livewire::test('units.index')
            ->call('editUnit', $child->id)
            ->set('parent_id', $grandchild->id)
            ->call('saveUnit');

        // Tree unchanged: the cycle write was rejected.
        $this->assertEquals($originalParentId, $child->fresh()->parent_id);
    }

    // ==================== #1737: inactive descendant still blocks a cycle ====================

    public function test_save_unit_denied_with_inactive_descendant_parent(): void
    {
        // #1737: deactivating a descendant must not hide it from the cycle
        // guard. Type 22 (self-edge) is used so the type rule can never be the
        // refusal, and both units are attached + the session scope cleared so
        // the scope gate can never be the refusal either — the cycle toast is
        // the only remaining reason the write can be rejected.
        ['user' => $user, 'unit' => $a] = $this->createUserWithUnit(['organization']);
        $a->update(['unit_type_id' => 22]);

        $b = Unit::create([
            'name' => 'فرزند غیرفعال', 'unit_type_id' => 22,
            'parent_id' => $a->id, 'is_active' => false,
        ]);
        $user->units()->attach($b->id, ['role' => 'staff', 'is_primary' => false]);
        session()->forget('current_unit_id');
        $this->actingAs($user);

        $originalParentId = $a->parent_id;

        $component = Livewire::test('units.index')
            ->call('editUnit', $a->id)
            ->set('parent_id', $b->id)
            ->call('saveUnit');

        $this->assertEquals($originalParentId, $a->fresh()->parent_id);
        $this->toastContaining($component, 'نمی‌توان واحد را زیرمجموعه');
    }

    public function test_save_unit_allows_reparent_under_an_unrelated_active_unit(): void
    {
        // Positive control for the structural variant: an unrelated active unit
        // is a legal parent and the write must land.
        ['user' => $user, 'unit' => $a] = $this->createUserWithUnit(['organization']);
        $a->update(['unit_type_id' => 22]);

        $unrelated = Unit::create([
            'name' => 'واحد نامرتبط', 'unit_type_id' => 22, 'is_active' => true,
        ]);
        $user->units()->attach($unrelated->id, ['role' => 'staff', 'is_primary' => false]);
        session()->forget('current_unit_id');
        $this->actingAs($user);

        Livewire::test('units.index')
            ->call('editUnit', $a->id)
            ->set('parent_id', $unrelated->id)
            ->call('saveUnit');

        $this->assertSame($unrelated->id, $a->fresh()->parent_id);
    }

    // ==================== #817: toggle refused out of scope ====================

    public function test_toggle_ticket_capability_denied_out_of_scope(): void
    {
        $result = $this->createUserWithUnit(['organization']);
        $user = $result['user'];
        $unit = $result['unit'];
        $user->givePermissionTo('manage_unit_tickets');
        $this->actingAs($user);

        $outsider = Unit::create([
            'name' => 'واحد خارجی', 'unit_type_id' => 5,
            'region_id' => 2, 'can_receive_tickets' => false,
        ]);

        Livewire::test('units.index')->call('toggleTicketCapability', $outsider->id);

        $this->assertDatabaseHas('units', ['id' => $outsider->id, 'can_receive_tickets' => false]);
    }

    // ==================== #817: delete with children refused ====================

    public function test_delete_unit_with_children_denied_with_message(): void
    {
        $result = $this->createUserWithUnit(['organization']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($user);

        $parentUnit = Unit::create([
            'name' => 'والد درون محدوده', 'unit_type_id' => 4,
            'region_id' => 2, 'parent_id' => $unit->id,
        ]);
        Unit::create([
            'name' => 'فرزند درون محدوده', 'unit_type_id' => 5,
            'region_id' => 2, 'parent_id' => $parentUnit->id,
        ]);

        Livewire::test('units.index')->call('deleteUnit', $parentUnit->id);

        // Explicit children guard keeps both rows instead of relying on the
        // swallowed FK exception.
        $this->assertDatabaseHas('units', ['id' => $parentUnit->id]);
    }

    // ==================== Delete FK blocked ====================

    public function test_delete_fk_blocked(): void
    {
        $result = $this->createUserWithUnit(['organization']);
        $user = $result['user'];
        $unit = $result['unit'];
        $this->actingAs($user);

        // Create a parent with a child unit (FK constraint on parent_id)
        $parent = Unit::create(['name' => 'والد', 'unit_type_id' => 4, 'region_id' => 2]);
        Unit::create(['name' => 'فرزند', 'unit_type_id' => 5, 'region_id' => 2, 'parent_id' => $parent->id]);

        // The database still enforces `units_parent_fk`, and `deleteUnit()`
        // now refuses on children before ever reaching the delete — so this
        // asserts the constraint itself, not the component. The old comment
        // here justified that by claiming Livewire's catch-and-toast left
        // Postgres in a failed-transaction state; that stopped being true in
        // #949, which counts children up front so a RESTRICT refusal never
        // reaches the database. What remains is: keep testing the constraint
        // at the layer that owns it.
        $this->expectException(QueryException::class);
        $parent->delete();
    }

    // ==================== Level logic ====================

    public function test_level_logic(): void
    {
        // Province-level: unit has region with type=province
        ['user' => $user1, 'unit' => $provUnit] = $this->createUserWithUnit(['organization']);
        $provUnit->update(['unit_type_id' => 2, 'region_id' => 1]);
        $this->actingAs($user1);

        Livewire::test('units.index')
            ->assertSet('userUnitLevel', 'province')
            ->assertSet('userRegionId', 1);

        // County-level: unit has region with type=county
        ['user' => $user2, 'unit' => $countyUnit] = $this->createUserWithUnit(['organization']);
        $countyUnit->update(['unit_type_id' => 3, 'region_id' => 2]);
        $this->actingAs($user2);

        Livewire::test('units.index')
            ->assertSet('userUnitLevel', 'county')
            ->assertSet('fixedRegionId', 2);
    }

    // ==================== #2100: authority-scoped props are #[Locked] ====================

    /**
     * #2100: the five authority-scoped props are written only by
     * determineUserLevel() on the server. A `$wire.set` on any of them is a
     * tamper attempt and must not reach the scope filters.
     */
    public function test_authority_scoped_props_reject_client_updates(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $tamper = [
            'userUnitLevel' => 'ministry',
            'userRegionId' => 3,
            'fixedRegionId' => 3,
            'userUnitTypeId' => 2,
            'userUnitId' => 99,
        ];

        foreach ($tamper as $property => $value) {
            $component = Livewire::test('units.index');

            try {
                $component->set($property, $value);
                $this->fail("{$property} accepted a client update");
            } catch (CannotUpdateLockedPropertyException) {
                // expected — 419 in production (owner decision on #2100)
                $this->assertTrue(true, "{$property} is locked");
            }
        }
    }

    /**
     * #2100: a county-level caller keeps its own region even after a tamper
     * attempt, so a saved unit can never be misattributed to another county.
     */
    public function test_county_region_survives_a_tamper_attempt_on_save(): void
    {
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 3, 'region_id' => 2]); // county
        $this->actingAs($user);

        $component = Livewire::test('units.index')
            ->assertSet('userUnitLevel', 'county')
            ->assertSet('fixedRegionId', 2);

        try {
            $component->set('fixedRegionId', 3);
            $this->fail('fixedRegionId accepted a client update');
        } catch (CannotUpdateLockedPropertyException) {
            // expected
        }

        $component
            ->assertSet('fixedRegionId', 2)
            ->call('openModalForCreate')
            ->set('name', 'واحد منطقه دستکاری‌شده')
            ->set('unit_type_id', 4) // network — allowed child of deputy (type 3)
            ->set('region_id', 3)    // payload points at the other county
            ->set('parent_id', $parent->id)
            ->call('saveUnit');

        $this->assertDatabaseHas('units', [
            'name' => 'واحد منطقه دستکاری‌شده',
            'region_id' => 2,
        ]);
    }

    // ==================== #2111: region scope on unit write ====================

    /**
     * The shared fixture only has province 1 (and its counties 2, 3). The
     * #2111 tests need a genuinely foreign province, so it is added per-test
     * instead of in setUp() — `provinces()` is unfiltered for a ministry
     * caller, and the existing ministry dropdown test pins that list to one
     * row.
     */
    private function seedForeignProvince(): void
    {
        DB::table('regions')->insert([
            ['id' => 4, 'name' => 'استان دوم', 'type' => 'province', 'parent_id' => null, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 5, 'name' => 'شهرستان استان دوم', 'type' => 'county', 'parent_id' => 4, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->resetSequence('regions', 'id');
    }

    /**
     * #2111: a province-level caller cannot attribute a unit to a region their
     * accessible units do not cover. The payload prop is client-settable, so
     * this must be a server-side check, not a hidden dropdown option.
     */
    public function test_province_user_cannot_assign_a_region_outside_its_scope(): void
    {
        $this->seedForeignProvince();

        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2, 'region_id' => 1]);
        $this->actingAs($user);

        $component = Livewire::test('units.index')
            ->assertSet('userUnitLevel', 'province')
            ->call('openModalForCreate')
            ->set('name', 'واحد استان دیگر')
            ->set('unit_type_id', 3) // deputy — allowed child of university (type 2)
            // `updatedRegionId` clears the parent, so the parent is set last.
            ->set('region_id', 4)    // foreign province
            ->set('parent_id', $parent->id)
            ->call('saveUnit');

        $this->assertDatabaseMissing('units', ['name' => 'واحد استان دیگر']);
        $this->toastContaining($component, 'خارج از محدوده دسترسی');
    }

    /**
     * #2111 (owner decision 1): the allowed set is DATA-DERIVED — a region is
     * writable once an accessible unit already sits in it. The caller's own
     * province is always in that set; a county joins it through a real unit.
     */
    public function test_province_user_can_assign_its_province_and_a_county_holding_an_accessible_unit(): void
    {
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2, 'region_id' => 1]);
        $this->actingAs($user);

        Unit::create([
            'name' => 'واحد موجود در شهرستان الف', 'unit_type_id' => 3,
            'region_id' => 2, 'parent_id' => $parent->id,
        ]);

        Livewire::test('units.index')
            ->call('openModalForCreate')
            ->set('name', 'واحد در خود استان')
            ->set('unit_type_id', 3)
            ->set('region_id', 1)
            ->set('parent_id', $parent->id)
            ->call('saveUnit');

        $this->assertDatabaseHas('units', ['name' => 'واحد در خود استان', 'region_id' => 1]);

        Livewire::test('units.index')
            ->call('openModalForCreate')
            ->set('name', 'واحد در شهرستان الف')
            ->set('unit_type_id', 3)
            ->set('region_id', 2)
            ->set('parent_id', $parent->id)
            ->call('saveUnit');

        $this->assertDatabaseHas('units', ['name' => 'واحد در شهرستان الف', 'region_id' => 2]);
    }

    /**
     * #2111 (owner decision 3): the set is derived from the actor's units, not
     * from the edited row, so a legacy row outside the region stays editable
     * when its region is re-submitted unchanged — but not when it is moved.
     */
    public function test_update_keeps_an_unchanged_out_of_scope_region_editable_but_refuses_a_move(): void
    {
        $this->seedForeignProvince();

        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2, 'region_id' => 1]);
        $this->actingAs($user);

        $legacy = Unit::create([
            'name' => 'رکورد قدیمی', 'unit_type_id' => 3,
            'region_id' => 4, 'parent_id' => $parent->id,
        ]);

        Livewire::test('units.index')
            ->call('editUnit', $legacy->id)
            ->assertSet('region_id', 4)
            ->set('name', 'رکورد قدیمی ویرایش‌شده')
            ->call('saveUnit');

        $this->assertDatabaseHas('units', [
            'id' => $legacy->id,
            'name' => 'رکورد قدیمی ویرایش‌شده',
            'region_id' => 4,
        ]);

        // Moving it to ANOTHER out-of-scope region is an attribution change.
        $component = Livewire::test('units.index')
            ->call('editUnit', $legacy->id)
            ->set('region_id', 5)
            ->set('parent_id', $parent->id) // cleared by updatedRegionId
            ->call('saveUnit');

        $this->assertDatabaseHas('units', ['id' => $legacy->id, 'region_id' => 4]);
        $this->toastContaining($component, 'خارج از محدوده دسترسی');
    }

    /**
     * #2111 (owner decision 1): ministry/org-wide scope is exempt — the root
     * unit is inside the accessible set, so there is no "outside" region.
     */
    public function test_ministry_scope_may_attribute_any_region(): void
    {
        $this->seedForeignProvince();

        Unit::factory()->create(['id' => 1, 'unit_type_id' => UnitType::ROOT_ID, 'name' => 'وزارت']);
        $this->resyncSequence('units');

        ['user' => $user] = $this->createUserWithUnit(['organization']);
        Person::where('n_code', $user->n_code)->update(['u_id' => 1]);
        // The scope itself is `user_units`, so the HQ must really be held.
        $user->units()->syncWithoutDetaching([1 => ['role' => 'staff', 'is_primary' => false]]);
        session()->put('current_unit_id', 1);
        $this->actingAs($user->fresh());

        Livewire::test('units.index')
            ->assertSet('userUnitLevel', 'ministry')
            ->call('openModalForCreate')
            ->set('name', 'واحد وزارت در استان دوم')
            ->set('unit_type_id', 2) // university — allowed child of the root type
            ->set('province_id', 4)
            ->set('region_id', 5)
            ->set('parent_id', 1)
            ->call('saveUnit');

        $this->assertDatabaseHas('units', ['name' => 'واحد وزارت در استان دوم', 'region_id' => 5]);
    }

    /**
     * #2111 (owner decision 5): the picked province and the attributed region
     * must agree — `determineRegionId()` prefers `region_id`, so a county of a
     * different province used to be written silently.
     */
    public function test_ministry_rejects_a_region_outside_the_selected_province(): void
    {
        $this->seedForeignProvince();

        Unit::factory()->create(['id' => 1, 'unit_type_id' => UnitType::ROOT_ID, 'name' => 'وزارت']);
        $this->resyncSequence('units');

        ['user' => $user] = $this->createUserWithUnit(['organization']);
        Person::where('n_code', $user->n_code)->update(['u_id' => 1]);
        $user->units()->syncWithoutDetaching([1 => ['role' => 'staff', 'is_primary' => false]]);
        session()->put('current_unit_id', 1);
        $this->actingAs($user->fresh());

        $component = Livewire::test('units.index')
            ->assertSet('userUnitLevel', 'ministry')
            ->call('openModalForCreate')
            ->set('name', 'واحد ناهمخوان')
            ->set('unit_type_id', 2)
            ->set('province_id', 1)  // province 1
            ->set('region_id', 5)    // county of province 4
            ->set('parent_id', 1)
            ->call('saveUnit');

        $this->assertDatabaseMissing('units', ['name' => 'واحد ناهمخوان']);
        $this->toastContaining($component, 'همخوانی ندارد');
    }

    /**
     * #2111 (owner decision 5): `province_id` must resolve to a province, not
     * just to an existing region.
     */
    public function test_ministry_rejects_a_county_as_the_province(): void
    {
        Unit::factory()->create(['id' => 1, 'unit_type_id' => UnitType::ROOT_ID, 'name' => 'وزارت']);
        $this->resyncSequence('units');

        ['user' => $user] = $this->createUserWithUnit(['organization']);
        Person::where('n_code', $user->n_code)->update(['u_id' => 1]);
        $user->units()->syncWithoutDetaching([1 => ['role' => 'staff', 'is_primary' => false]]);
        session()->put('current_unit_id', 1);
        $this->actingAs($user->fresh());

        Livewire::test('units.index')
            ->assertSet('userUnitLevel', 'ministry')
            ->call('openModalForCreate')
            ->set('name', 'واحد استان نامعتبر')
            ->set('unit_type_id', 2)
            ->set('province_id', 2) // county, not province
            ->set('parent_id', 1)
            ->call('saveUnit')
            ->assertHasErrors(['province_id']);

        $this->assertDatabaseMissing('units', ['name' => 'واحد استان نامعتبر']);
    }

    // ==================== Toggle ticket capability ====================

    public function test_toggle_ticket_capability(): void
    {
        $result = $this->createUserWithUnit(['organization']);
        $user = $result['user'];
        $unit = $result['unit'];
        $user->givePermissionTo('manage_unit_tickets');
        $this->actingAs($user);

        // #817: in-scope child of the caller's unit (the old version toggled
        // a rootless unit outside the subtree and pinned the hole).
        $target = Unit::create([
            'name' => 'واحد تیکت', 'unit_type_id' => 5,
            'region_id' => 2, 'parent_id' => $unit->id, 'can_receive_tickets' => false,
        ]);

        Livewire::test('units.index')->call('toggleTicketCapability', $target->id);
        $this->assertDatabaseHas('units', ['id' => $target->id, 'can_receive_tickets' => true]);

        Livewire::test('units.index')->call('toggleTicketCapability', $target->id);
        $this->assertDatabaseHas('units', ['id' => $target->id, 'can_receive_tickets' => false]);
    }

    // ==================== #949 step 1: deactivation is the primary path ====================

    /**
     * The counter-test to `test_delete_unit_strips_personnel_when_unguarded`
     * documents what deactivation does NOT do: it does not touch a single
     * staff row. `persons.u_id` stays set, so `applyOrgScope()` keeps matching
     * and the assets behind those people stay reachable.
     */
    public function test_deactivating_unit_keeps_its_person_and_hardware(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $person = Person::factory()->create(['u_id' => $unit->id]);
        $hardware = $this->createHardware(['n_code' => $person->n_code]);

        Livewire::test('units.index')->call('setInactive', $unit->id, false);

        $this->assertDatabaseHas('units', ['id' => $unit->id, 'is_active' => false]);

        // The whole point: retiring a unit is not a delete. Nothing is nulled,
        // nothing cascades, the assets are still attached to their owner.
        $this->assertDatabaseHas('persons', ['n_code' => $person->n_code, 'u_id' => $unit->id]);
        $this->assertDatabaseHas('hardwares', ['id' => $hardware->id, 'n_code' => $person->n_code]);
    }

    /**
     * "…and in scope". An account assigned to the retired unit keeps that unit
     * in `accessibleUnitIds()`: `Unit::descendantIds()` seeds the CTE from the
     * caller's own base ids with no `is_active` filter, so only the *descendants*
     * of a retired unit drop out — the unit's own staff do not lose their
     * dashboard. This is the exact failure #949 measured after a delete
     * (155 of 318 accounts silently seeing an empty dashboard).
     */
    public function test_deactivating_unit_keeps_the_account_in_scope(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $hardware = $this->createHardware(['n_code' => $user->person->n_code]);

        Livewire::test('units.index')->call('setInactive', $unit->id, false);

        $accessible = app(AccessService::class)->accessibleUnitIds();
        $this->assertContains($unit->id, $accessible);

        // And the org scope still resolves the unit's hardware — the query
        // shape `hardware/index.blade.php::applyOrgScope()` uses.
        $visible = Hardware::query()
            ->whereHas('person', fn ($q) => $q->whereIn('u_id', $accessible))
            ->pluck('id')
            ->all();
        $this->assertContains($hardware->id, $visible);
    }

    public function test_activating_a_retired_unit_restores_it(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);
        $unit->update(['is_active' => false]);

        Livewire::test('units.index')->call('setInactive', $unit->id, true);

        $this->assertDatabaseHas('units', ['id' => $unit->id, 'is_active' => true]);
    }

    /**
     * The other half of `setInactive`, pinned deliberately.
     *
     * `Unit::recursiveDescendantQuery()` filters the recursive step with
     * `WHERE u.is_active = true`, so retiring a unit removes it — and every
     * still-active descendant under it — from the scope of operators ABOVE it,
     * even though no row anywhere was changed. Measured on P→C→D→E:
     * deactivating C moves a P-level operator's scope from {P,C,D,E} to {P}.
     *
     * Two consequences are asserted because both are invisible in the UI: the
     * retired unit is no longer in this operator's `accessibleUnitIds()`, and
     * re-activating it from above is therefore refused by
     * `assertUnitInScope`. Nothing is lost — `persons.u_id` is untouched and the
     * unit's own accounts keep their scope (the other half of this pair) — but
     * from above, the unit is gone until someone re-grants access.
     *
     * This is NOT a claim that the behaviour is correct. The filter is pinned
     * as intentional by
     * `UnitModelTest::test_descendant_ids_still_terminates_on_an_inactive_node_in_a_cycle`
     * ("the inactive unit is EXCLUDED from the result, not included"), and
     * `TicketTargetUnit`, the users picker and the ticket pickers all agree
     * with it. Whether retiring a unit should also hide it from its ancestors
     * is an open product question on #949. Until it is answered, the behaviour
     * is pinned rather than left to be discovered.
     */
    public function test_deactivating_a_unit_hides_its_subtree_from_operators_above(): void
    {
        ['user' => $user, 'unit' => $P] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $C = Unit::create(['name' => 'C', 'unit_type_id' => 5, 'region_id' => 2, 'parent_id' => $P->id]);
        $D = Unit::create(['name' => 'D', 'unit_type_id' => 5, 'region_id' => 2, 'parent_id' => $C->id]);
        $person = Person::factory()->create(['u_id' => $D->id]);

        $this->assertContains($D->id, app(AccessService::class)->accessibleUnitIds());

        Livewire::test('units.index')->call('setInactive', $C->id, false);

        $scope = app(AccessService::class)->accessibleUnitIds();
        $this->assertNotContains($C->id, $scope);
        // D was never deactivated — it is the subtree that follows C out.
        $this->assertTrue($D->fresh()->is_active);
        $this->assertNotContains($D->id, $scope);

        // …and the operator who retired it can no longer put it back.
        Livewire::test('units.index')->call('setInactive', $C->id, true);
        $this->assertFalse($C->fresh()->is_active);

        // Nothing was destroyed on the way out.
        $this->assertDatabaseHas('units', ['id' => $C->id, 'is_active' => false]);
        $this->assertDatabaseHas('persons', ['n_code' => $person->n_code, 'u_id' => $D->id]);
    }

    /**
     * #817 parity: the permission gate (`organization`) is not a scope check.
     * `setInactive` is a public Livewire method, so an out-of-scope id must be
     * refused the same way `editUnit` / `deleteUnit` are.
     */
    public function test_set_inactive_denied_out_of_scope(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $outsider = Unit::create(['name' => 'واحد خارجی', 'unit_type_id' => 5, 'region_id' => 2]);

        Livewire::test('units.index')->call('setInactive', $outsider->id, false);

        $this->assertDatabaseHas('units', ['id' => $outsider->id, 'is_active' => true]);
    }

    // ==================== #949 steps 3–4: refuse, and say what blocks ====================

    /**
     * The contract the «تأیید گیت» comment pins: with the step-3 guard,
     * "delete a unit that still has personnel" is **refused**.
     *
     * Before this, `persons.u_id` went NULL and `user_units` cascaded, which is
     * how #949 measured 155 of 318 accounts silently losing every unit they
     * could reach. `persons.u_id` staying set is the whole assertion: a
     * SET NULL would still leave the row in the table, so the column value —
     * not merely the row count — is what pins the fix.
     */
    public function test_delete_unit_with_personnel_is_refused(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد دارای پرسنل', 'unit_type_id' => 5,
            'region_id' => 2, 'parent_id' => $unit->id,
        ]);
        $person = Person::factory()->create(['u_id' => $target->id]);
        $hardware = $this->createHardware(['n_code' => $person->n_code]);

        Livewire::test('units.index')->call('deleteUnit', $target->id);

        $this->assertDatabaseHas('units', ['id' => $target->id]);
        $this->assertDatabaseHas('persons', ['n_code' => $person->n_code, 'u_id' => $target->id]);
        $this->assertDatabaseHas('hardwares', ['id' => $hardware->id]);
    }

    /**
     * Step 4: the old message said only «…زیرا در جدول دیگری استفاده شده است»,
     * which described the two RESTRICT rows and implied the other six tables
     * were protected. They were not. The refusal has to name what actually
     * blocks, with the counts.
     */
    public function test_delete_unit_refusal_names_the_blocking_counts(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد دارای پرسنل', 'unit_type_id' => 5,
            'region_id' => 2, 'parent_id' => $unit->id,
        ]);
        Person::factory()->count(3)->create(['u_id' => $target->id]);
        Todo::factory()->count(2)->create(['unit_id' => $target->id]);

        $component = Livewire::test('units.index')->call('deleteUnit', $target->id);

        $title = $this->toastContaining($component, 'پرسنل');
        $this->assertStringContainsString('3', $title);
        $this->assertStringContainsString('وظیفه', $title);
        $this->assertStringContainsString('2', $title);
    }

    public function test_delete_unit_with_todos_is_refused(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد دارای وظیفه', 'unit_type_id' => 5,
            'region_id' => 2, 'parent_id' => $unit->id,
        ]);
        Todo::factory()->create(['unit_id' => $target->id]);

        Livewire::test('units.index')->call('deleteUnit', $target->id);

        $this->assertDatabaseHas('units', ['id' => $target->id]);
        $this->assertDatabaseHas('todos', ['unit_id' => $target->id]);
    }

    /**
     * `uu_unit_fk` is CASCADE — the one table where the row is destroyed
     * outright rather than nulled, so it is the one that cannot be repaired by
     * re-running a sync afterwards.
     */
    public function test_delete_unit_with_accounts_is_refused(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد دارای حساب', 'unit_type_id' => 5,
            'region_id' => 2, 'parent_id' => $unit->id,
        ]);
        $staff = User::factory()->create();
        DB::table('user_units')->insert([
            'user_id' => $staff->id, 'unit_id' => $target->id,
            'role' => 'staff', 'is_primary' => true,
        ]);

        Livewire::test('units.index')->call('deleteUnit', $target->id);

        $this->assertDatabaseHas('units', ['id' => $target->id]);
        $this->assertDatabaseHas('user_units', ['user_id' => $staff->id, 'unit_id' => $target->id]);
    }

    /**
     * `tickets_unit_fk` is RESTRICT, so this used to reach the `catch` with a
     * live `QueryException` — inside a Livewire request that leaves the
     * transaction aborted. Counting it first means the guard reports it like
     * any other blocker and the connection stays usable.
     */
    public function test_delete_unit_with_tickets_is_refused(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد دارای تیکت', 'unit_type_id' => 5,
            'region_id' => 2, 'parent_id' => $unit->id,
        ]);
        Ticket::create([
            'ticket_code' => 'T-949', 'subject' => 's', 'content' => 'c',
            'status' => 'open', 'priority' => 'normal', 'unit_id' => $target->id,
        ]);

        $component = Livewire::test('units.index')->call('deleteUnit', $target->id);

        $this->toastContaining($component, 'تیکت');
        $this->assertDatabaseHas('units', ['id' => $target->id]);
        // The connection is still usable — a refused delete must not abort it.
        $this->assertDatabaseHas('tickets', ['ticket_code' => 'T-949']);
    }

    /**
     * #1791: `disease_cases` and `unit_populations` are plain RESTRICT FKs.
     * Before they were counted, the delete reached the database and the catch
     * blamed a concurrent change. The refusal must name both tables.
     */
    public function test_delete_unit_refusal_names_disease_cases_and_populations(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد دارای پرونده بیماری', 'unit_type_id' => 5,
            'region_id' => 2, 'parent_id' => $unit->id,
        ]);
        DiseaseCase::factory()->create(['unit_id' => $target->id]);
        UnitPopulation::create([
            'unit_id' => $target->id,
            'year' => now()->year,
            'population' => 100,
        ]);

        $component = Livewire::test('units.index')->call('deleteUnit', $target->id);

        $title = $this->toastContaining($component, 'پرونده بیماری');
        $this->assertStringContainsString('1', $title);
        $this->assertStringContainsString('ردیف جمعیت', $title);
        $this->assertDatabaseHas('units', ['id' => $target->id]);
    }

    // ==================== #1040: parentUnits is computed, the snapshot stays light ====================

    /**
     * #1040: `parentUnits` used to be a public Collection property — every
     * Fabrik-roundtrip carried one `meta` entry per parent unit through the
     * snapshot and rehydrated it back afterwards. As a computed it is never
     * serialized: with ~200 parent candidates in the dropdown the snapshot
     * keysite must neither carry a `parentUnits` key (per-unit attribute
     * leakage) nor exceed a size ceiling. The old payload shape measured ~8KB
     * for this exact fixture (one id entry per row); the ceiling is pinned
     * far below it so restoring the public property fails this test.
     */
    public function test_snapshot_stays_light_with_two_hundred_parent_candidates(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        // The factory unit carries no region/type, so determineUserLevel()
        // leaves userUnitLevel null — the parent query narrows by nothing.
        // #2044: give every row the same searchable name so the capped picker
        // really builds an option list (20 of the 200) while the modal is open;
        // the snapshot must stay light either way.
        Unit::factory()->count(200)->create(['unit_type_id' => 4, 'name' => 'والد شماره تست']);

        $component = Livewire::test('units.index')
            ->call('openModalForCreate')
            ->set('unit_type_id', 5)
            ->set('parentSearch', 'والد شماره')
            ->assertOk();

        $data = $component->snapshot['data'];
        $snapshotJson = (string) json_encode($component->snapshot);

        // No list property — computed methods are never present in the snapshot.
        $this->assertArrayNotHasKey('parentUnits', $data);

        // And nothing per-unit leaked: the two payload keys the old
        // `public $parentUnits` used to saturate (an id list per parent type)
        // have no place in the data.
        $this->assertStringNotContainsString('"parentUnits"', $snapshotJson);

        // The ceiling: the old property shipped ~200 model-key entries
        // alongside this same base; measured under the computed dropdown the
        // payload is ~1KB. 1500 gives room for env noise, not for a relapse.
        $this->assertLessThan(1500, strlen($snapshotJson), 'the snapshot payload grew — a heavy property slipped back into public state');
    }

    /**
     * #1040: a computed re-computes per request. `set('unit_type_id', …)`
     * must rebuild the parent dropdown from the NEW type — stale caching of
     * an old list is exactly the regression this test guards.
     */
    public function test_parent_unit_options_recompute_when_unit_type_changes(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        // Child type 5 allows parent type 4 (seeded in setUp); type 3 allows
        // nothing — a type-3 row must never be offered as a parent for 5.
        $allowedOne = Unit::create(['name' => 'والد مجاز الف', 'unit_type_id' => 4]);
        $allowedTwo = Unit::create(['name' => 'والد مجاز ب', 'unit_type_id' => 4]);
        $notAllowed = Unit::create(['name' => 'والد فرام مجاز', 'unit_type_id' => 3]);

        // #2044: the picker only builds options with the modal open and a
        // 2+ character term; both allowed rows share the searched word.
        $component = Livewire::test('units.index')
            ->call('openModalForCreate')
            ->set('unit_type_id', 5)
            ->set('parentSearch', 'والد')
            ->assertOk();

        // x-select renders one <option value="…"> per parent candidate. The
        // needle includes the `value="id" >` fragment MaryUI emits (note the
        // trailing space from the optional `disabled` attribute) so an id
        // alone could not fake the match.
        $component->assertSeeHtml('value="'.$allowedOne->id.'" >'.$allowedOne->name.'</option>')
            ->assertSeeHtml('value="'.$allowedTwo->id.'" >'.$allowedTwo->name.'</option>')
            ->assertDontSeeHtml('value="'.$notAllowed->id.'" >'.$notAllowed->name.'</option>');

        // Selecting type 1 clears the parent list entirely — the computed
        // re-evaluates on the second request, not in the first request's cache.
        $component->set('unit_type_id', 1)
            ->assertDontSeeHtml('value="'.$allowedOne->id.'" >'.$allowedOne->name.'</option>')
            ->assertDontSeeHtml('value="'.$allowedTwo->id.'" >'.$allowedTwo->name.'</option>');
    }

    // ==================== #2073: dropdown lists are computed and modal-gated ====================

    /**
     * #2073: `$unitTypes`, `$provinces` and `$counties` were public properties,
     * so every round-trip carried their model keys in the snapshot and lazily
     * restored them with one query per list. Computed properties are never
     * serialized, so the snapshot must not carry a key for any of the three.
     */
    public function test_snapshot_does_not_carry_the_unit_dropdown_lists(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 2, 'region_id' => 1]);
        $this->actingAs($user);

        $component = Livewire::test('units.index');
        $data = $component->snapshot['data'];
        $snapshotJson = (string) json_encode($component->snapshot);

        $this->assertArrayNotHasKey('unitTypes', $data);
        $this->assertArrayNotHasKey('provinces', $data);
        $this->assertArrayNotHasKey('counties', $data);
        $this->assertStringNotContainsString('"unitTypes"', $snapshotJson);
        $this->assertStringNotContainsString('"provinces"', $snapshotJson);
        $this->assertStringNotContainsString('"counties"', $snapshotJson);

        $this->assertLessThan(1500, strlen($snapshotJson), 'the snapshot payload grew — a dropdown list slipped back into public state');
    }

    /**
     * #2073: the lists are built only while the modal is open. With the modal
     * closed, a normal round-trip (search) must not run the unit_types/regions
     * dropdown queries; opening the modal must load them again.
     */
    public function test_dropdown_lists_are_only_queried_while_the_modal_is_open(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 2, 'region_id' => 1]);
        $this->actingAs($user);

        $component = Livewire::test('units.index');

        $dropdownQueries = [];
        DB::listen(function ($query) use (&$dropdownQueries) {
            $sql = $query->sql;

            // The units() query embeds a `regions` aggregate subquery; a
            // standalone `regions`/`unit_types` query is a dropdown one.
            if (str_contains($sql, 'from "unit_types"')
                || (str_contains($sql, 'from "regions"') && ! str_contains($sql, 'from "units"'))) {
                $dropdownQueries[] = $sql;
            }
        });

        $component->set('search', 'no-such-unit');

        $this->assertSame([], $dropdownQueries, 'a closed modal must not query the dropdown lists');
        $this->assertCount(0, $component->instance()->unitTypes);
        $this->assertCount(0, $component->instance()->provinces);
        $this->assertCount(0, $component->instance()->counties);

        $dropdownQueries = [];
        $component->call('openModalForCreate');

        $this->assertNotEmpty($dropdownQueries, 'opening the modal must query the dropdown lists');
        $this->assertNotEmpty($component->instance()->unitTypes, 'opening the modal must load the unit types');
    }

    // ==================== #1291: selector queries carry only id/name ====================

    /**
     * Reduce a model collection to sorted `[id, name]` pairs.
     *
     * The five selector queries have no ORDER BY (deliberately unchanged by
     * #1291), so option order is unspecified — compare as a set, never
     * positionally.
     *
     * @param  Collection<int, Model>  $models
     * @return array<int, array{0: int, 1: string}>
     */
    private function idNamePairs($models): array
    {
        return $models
            ->map(fn ($model) => [(int) $model->id, (string) $model->name])
            ->sortBy(fn (array $pair) => $pair[0])
            ->values()
            ->all();
    }

    /**
     * Slice one MaryUI `<select>` out of the rendered page by its wire:model.
     *
     * Needed to count options per dropdown: the modal renders several selects,
     * so a page-wide `<option>` count says nothing about the parent one.
     */
    private function selectHtml(string $html, string $wireModel): ?string
    {
        $needle = 'wire:model.live="'.$wireModel.'"';
        $attributeOffset = strpos($html, $needle);

        if ($attributeOffset === false) {
            return null;
        }

        $tagStart = strrpos(substr($html, 0, $attributeOffset), '<select');
        $tagEnd = strpos($html, '</select>', $attributeOffset);

        if ($tagStart === false || $tagEnd === false) {
            return null;
        }

        return substr($html, $tagStart, $tagEnd - $tagStart + strlen('</select>'));
    }

    /**
     * Province/county selector lists must keep every option's id and name now
     * that the queries select only `['id', 'name']` (#1291).
     */
    public function test_province_and_county_options_keep_their_ids_and_names(): void
    {
        // Province level: the caller's unit sits in region 1 (a province).
        ['user' => $provinceUser, 'unit' => $provinceUnit] = $this->createUserWithUnit(['organization']);
        $provinceUnit->update(['unit_type_id' => 2, 'region_id' => 1]);
        $this->actingAs($provinceUser);

        $provinceComponent = Livewire::test('units.index')
            ->assertSet('userUnitLevel', 'province')
            ->call('openModalForCreate');

        $this->assertSame([], $this->idNamePairs($provinceComponent->instance()->provinces));
        $this->assertSame(
            [[2, 'شهرستان الف'], [3, 'شهرستان ب']],
            $this->idNamePairs($provinceComponent->instance()->counties),
            'province-level counties must keep their ids and names'
        );

        // Ministry level: `determineUserLevel()` treats only unit id 1 as the
        // ministry. setUp pins units_id_seq so the first factory unit is id 2,
        // so the HQ has to be created explicitly and the sequence resynced
        // (AGENTS.md: explicit ids ⇒ resync).
        Unit::factory()->create(['id' => 1, 'unit_type_id' => 1, 'name' => 'وزارت']);
        $this->resyncSequence('units');

        ['user' => $ministryUser] = $this->createUserWithUnit(['organization']);
        Person::where('n_code', $ministryUser->n_code)->update(['u_id' => 1]);
        $this->actingAs($ministryUser->fresh());

        // Gate #1291 item 4: assert the fixture really reached ministry level.
        $ministryComponent = Livewire::test('units.index')
            ->assertSet('userUnitLevel', 'ministry')
            ->call('openModalForCreate');

        $this->assertSame(
            [[1, 'استان تست']],
            $this->idNamePairs($ministryComponent->instance()->provinces),
            'ministry-level provinces must keep their ids and names'
        );
        $this->assertSame([], $this->idNamePairs($ministryComponent->instance()->counties));

        // Selecting a province loads its counties.
        $ministryComponent->set('province_id', 1);

        $this->assertSame(
            [[2, 'شهرستان الف'], [3, 'شهرستان ب']],
            $this->idNamePairs($ministryComponent->instance()->counties),
            'counties must keep their ids and names after the province is picked'
        );
    }

    /**
     * Parent-unit lists must keep every option's id and name, and the
     * ministry fallback must still return exactly unit_type_id = 1.
     */
    public function test_parent_unit_options_keep_their_ids_and_names_and_the_ministry_fallback(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $networkOne = Unit::factory()->create(['unit_type_id' => 4, 'name' => 'شبکه الف']);
        $networkTwo = Unit::factory()->create(['unit_type_id' => 4, 'name' => 'شبکه ب']);
        $staffOne = Unit::factory()->create(['unit_type_id' => 22, 'name' => 'ستادی الف']);
        $staffTwo = Unit::factory()->create(['unit_type_id' => 22, 'name' => 'ستادی ب']);
        // Type 3 is not an allowed parent of type 5 — it must never leak in.
        Unit::factory()->create(['unit_type_id' => 3, 'name' => 'معاونت غیرمجاز']);

        $component = Livewire::test('units.index')
            ->call('openModalForCreate')
            ->set('unit_type_id', 5)
            ->set('parentSearch', 'شبکه');

        $this->assertSame(
            [[$networkOne->id, 'شبکه الف'], [$networkTwo->id, 'شبکه ب']],
            $this->idNamePairs($component->instance()->parentUnits()),
            'type 5 parents must keep their ids and names'
        );

        // Type 22 only allows type 22 (the seeded self-reference).
        $component->set('unit_type_id', 22)->set('parentSearch', 'ستادی');

        $this->assertSame(
            [[$staffOne->id, 'ستادی الف'], [$staffTwo->id, 'ستادی ب']],
            $this->idNamePairs($component->instance()->parentUnits()),
            'type 22 parents must keep their ids and names'
        );

        // Ministry fallback: no allowed parent exists, so the list must be
        // exactly the type-1 units — never the whole table.
        Unit::factory()->create(['id' => 1, 'unit_type_id' => 1, 'name' => 'وزارت']);
        $this->resyncSequence('units');
        Unit::where('unit_type_id', 4)->delete();

        Person::where('n_code', $user->n_code)->update(['u_id' => 1]);
        $this->actingAs($user->fresh());

        $fallback = Livewire::test('units.index')
            ->assertSet('userUnitLevel', 'ministry')
            ->call('openModalForCreate')
            ->set('unit_type_id', 5)
            ->set('parentSearch', 'وزارت');

        $this->assertSame(
            [[1, 'وزارت']],
            $this->idNamePairs($fallback->instance()->parentUnits()),
            'the ministry fallback must return exactly unit_type_id = 1'
        );
    }

    /**
     * The rendered parent options must carry the same id/name text after the
     * queries stop loading whole models — the "column dropped from the select"
     * trap (#1291).
     */
    public function test_parent_unit_options_render_the_same_option_text(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $first = Unit::factory()->create(['unit_type_id' => 4, 'name' => 'شبکه رندر الف']);
        $second = Unit::factory()->create(['unit_type_id' => 4, 'name' => 'شبکه رندر ب']);

        $component = Livewire::test('units.index')
            ->call('openModalForCreate')
            ->set('unit_type_id', 5)
            ->set('parentSearch', 'شبکه');

        foreach ([$first, $second] as $parent) {
            $component->assertSeeHtml('value="'.$parent->id.'" >'.$parent->name.'</option>');
        }

        $select = $this->selectHtml($component->html(), 'parent_id');

        $this->assertNotNull($select, 'the parent-unit <select> must be present in the modal');
        $this->assertSame(
            2 + 1,
            substr_count($select, '<option'),
            'one <option> per parent row, plus the placeholder'
        );
    }

    // ==================== #2044: the parent picker is modal-gated, searched and capped ====================

    /**
     * #2044: the modal slot renders on every request, so before the gate the
     * parent query ran on every list/search/pagination round-trip. With the
     * modal closed it must not touch `units` at all — even if a stale type and
     * search term are still in component state.
     */
    public function test_modal_closed_list_round_trip_runs_no_parent_query(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);
        Unit::factory()->create(['unit_type_id' => 4, 'name' => 'والد شماره یک']);

        $component = Livewire::test('units.index')
            ->set('unit_type_id', 5)
            ->set('parentSearch', 'والد')
            ->assertSet('modal', false);

        $parentQueries = [];
        DB::listen(function ($query) use (&$parentQueries): void {
            // `name_folded` is the parent picker's search column; the list
            // query searches plain `name`.
            if (str_contains($query->sql, 'name_folded')) {
                $parentQueries[] = $query->sql;
            }
        });

        // A real list round-trip: a search keystroke, then pagination.
        $component->set('search', 'بهداشت')->call('setPage', 2)->assertOk();

        $this->assertSame([], $parentQueries, 'the parent picker must not query units while the modal is closed');
    }

    /**
     * #2044: with the modal open the picker is still search-gated — no term
     * (or a single character) means no query and no options.
     */
    public function test_parent_picker_offers_nothing_until_a_search_term_is_typed(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $parent = Unit::factory()->create(['unit_type_id' => 4, 'name' => 'والد بدون جست‌وجو']);

        $component = Livewire::test('units.index')
            ->call('openModalForCreate')
            ->set('unit_type_id', 5)
            ->assertSet('parentSearch', '');

        $this->assertCount(0, $component->instance()->parentUnits());
        $component->assertDontSeeHtml('value="'.$parent->id.'" >'.$parent->name.'</option>');

        $parentQueries = [];
        DB::listen(function ($query) use (&$parentQueries): void {
            if (str_contains($query->sql, 'name_folded')) {
                $parentQueries[] = $query->sql;
            }
        });

        // One character is below the gate; the re-render must not query.
        $component->set('parentSearch', 'و')->assertOk();

        $this->assertCount(0, $component->instance()->parentUnits());
        $this->assertSame([], $parentQueries, 'a term below the gate must not run the parent query');
    }

    /**
     * #2044: a 2+ character term returns at most `PARENT_SEARCH_LIMIT` (20)
     * rows, and every one of them matches the term.
     */
    public function test_parent_picker_search_is_capped_at_twenty_rows(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        for ($i = 1; $i <= 25; $i++) {
            Unit::factory()->create(['unit_type_id' => 4, 'name' => 'شبکه جست‌وجو '.$i]);
        }
        // Same allowed type, different name: it must not ride along.
        Unit::factory()->create(['unit_type_id' => 4, 'name' => 'شبکه دیگر']);

        $component = Livewire::test('units.index')
            ->call('openModalForCreate')
            ->set('unit_type_id', 5)
            ->set('parentSearch', 'جست‌وجو');

        $options = $component->instance()->parentUnits();

        $this->assertCount(20, $options, 'the picker must never ship more than 20 rows');

        foreach ($options as $option) {
            $this->assertStringContainsString('جست‌وجو', $option->name, 'every offered row must match the term');
        }
    }

    /**
     * #2044: the cap and the search must not widen the caller's scope. A
     * county-level caller only sees parent candidates in their own county.
     */
    public function test_parent_picker_search_respects_county_scope(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['region_id' => 2]); // region 2 is a county
        $this->actingAs($user);

        $inScope = Unit::factory()->create(['unit_type_id' => 4, 'name' => 'شبکه محدوده', 'region_id' => 2]);
        $outOfScope = Unit::factory()->create(['unit_type_id' => 4, 'name' => 'شبکه محدوده دیگر', 'region_id' => 3]);

        $component = Livewire::test('units.index')
            ->assertSet('userUnitLevel', 'county')
            ->call('openModalForCreate')
            ->set('unit_type_id', 5)
            ->set('parentSearch', 'شبکه محدوده');

        $ids = $component->instance()->parentUnits()->pluck('id')->all();

        $this->assertContains($inScope->id, $ids);
        $this->assertNotContains($outOfScope->id, $ids, 'a county caller must not see another county\'s units');
    }

    /**
     * #2044: province-level scope keeps the province itself plus its counties,
     * and excludes every other province's units.
     */
    public function test_parent_picker_search_respects_province_scope(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['region_id' => 1]); // region 1 is a province
        $this->actingAs($user);

        DB::table('regions')->insert([
            ['id' => 4, 'name' => 'استان دیگر', 'type' => 'province', 'parent_id' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->resetSequence('regions', 'id');

        $sameProvince = Unit::factory()->create(['unit_type_id' => 4, 'name' => 'شبکه استان', 'region_id' => 1]);
        $childCounty = Unit::factory()->create(['unit_type_id' => 4, 'name' => 'شبکه استان شهرستان', 'region_id' => 2]);
        $otherProvince = Unit::factory()->create(['unit_type_id' => 4, 'name' => 'شبکه استان دیگر', 'region_id' => 4]);

        $component = Livewire::test('units.index')
            ->assertSet('userUnitLevel', 'province')
            ->call('openModalForCreate')
            ->set('unit_type_id', 5)
            ->set('parentSearch', 'شبکه استان');

        $ids = $component->instance()->parentUnits()->pluck('id')->all();

        $this->assertContains($sameProvince->id, $ids);
        $this->assertContains($childCounty->id, $ids, 'counties of the caller\'s province are in scope');
        $this->assertNotContains($otherProvince->id, $ids, 'another province\'s units are out of scope');
    }

    /**
     * #2044 owner decision: the parent is pre-filled into a REQUIRED select in
     * edit mode, so the stored parent must stay selectable before any search
     * term is typed — and must not be evicted once one is.
     */
    public function test_edit_modal_keeps_the_prefilled_parent_selectable(): void
    {
        ['user' => $user, 'unit' => $userUnit] = $this->createUserWithUnit(['organization']);
        $this->actingAs($user);

        $parent = Unit::create([
            'name' => 'والد ذخیره‌شده', 'unit_type_id' => 2, 'parent_id' => $userUnit->id,
        ]);
        $target = Unit::create([
            'name' => 'فرزند ویرایش', 'unit_type_id' => 3, 'parent_id' => $parent->id,
        ]);

        $component = Livewire::test('units.index')->call('editUnit', $target->id);

        // No term yet: the stored parent is the only option, so the required
        // select is not blank.
        $this->assertSame(
            [[$parent->id, 'والد ذخیره‌شده']],
            $this->idNamePairs($component->instance()->parentUnits()),
            'the pre-filled parent must be offered before any search'
        );
        $component->assertSeeHtml('value="'.$parent->id.'" >'.$parent->name.'</option>');

        // A term that matches ANOTHER unit but not the stored parent must keep
        // the stored parent in the list — the term cannot evict it.
        $other = Unit::create([
            'name' => 'گزینه جست‌وجو', 'unit_type_id' => 2, 'parent_id' => $userUnit->id,
        ]);
        $component->set('parentSearch', 'گزینه');

        $ids = $component->instance()->parentUnits()->pluck('id')->all();

        $this->assertContains($other->id, $ids, 'the matching unit must still be offered');
        $this->assertContains($parent->id, $ids, 'a non-matching term must not evict the stored parent');
        $component->assertSeeHtml('value="'.$parent->id.'" >'.$parent->name.'</option>');

        // A term that matches nothing must not leave the required select blank.
        $component->set('parentSearch', 'ناموجود');

        $this->assertSame(
            [[$parent->id, 'والد ذخیره‌شده']],
            $this->idNamePairs($component->instance()->parentUnits()),
            'the stored parent must survive a search miss'
        );
    }

    /**
     * The toast text never reaches the HTML: `Mary\Traits\Toast` ships it as a
     * JS effect (`effects['xjs']` holding a `toast({...})` expression), so
     * `assertSee` always fails. The expression is a JSON string inside a
     * string, so the Persian text arrives `\uXXXX`-escaped and has to be decoded
     * before comparison.
     *
     * Returns the matched title so callers can make a real assertion on it — a
     * helper that only `return`s registers none and leaves the test "risky".
     *
     * Deliberately a method, not a namespaced function: `ImportsLivewireTest.php`
     * already declares `Tests\Feature\assertToastContains()`, and a second
     * declaration of the same name is a fatal "cannot redeclare" the moment both
     * files are loaded together — which only the full suite ever does, so it
     * would have shipped green in every single-file run.
     */
    private function toastContaining(Testable $component, string $needle): string
    {
        $expressions = array_column($component->effects['xjs'] ?? [], 'expression');

        foreach ($expressions as $expression) {
            $inner = json_decode(substr($expression, strlen('toast('), -1), true);

            if (is_array($inner) && str_contains($inner['toast']['title'] ?? '', $needle)) {
                return (string) $inner['toast']['title'];
            }
        }

        $this->fail('No toast contained "'.$needle.'"; got: '.implode(' | ', $expressions));

        return '';
    }

    /**
     * #1658: `saveUnit()` had no `description` rule at all, so the Livewire
     * path wrote the `text` column unbounded. The cap is 20000 characters
     * (mirrors ticket content, #1652).
     */
    public function test_save_unit_rejects_description_above_max_length(): void
    {
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2]);
        $this->actingAs($user);

        Livewire::test('units.index')
            ->set('name', 'unit_1658_long')
            ->set('unit_type_id', 3)
            ->set('parent_id', $parent->id)
            ->set('description', str_repeat('ا', 20001))
            ->call('saveUnit')
            ->assertHasErrors(['description']);

        $this->assertDatabaseMissing('units', ['name' => 'unit_1658_long']);
    }

    public function test_edit_unit_accepts_description_at_exactly_max_length(): void
    {
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2]);
        $this->actingAs($user);

        $target = Unit::create([
            'name' => 'واحد ۱۶۵۸', 'unit_type_id' => 3,
            'region_id' => 2, 'parent_id' => $parent->id,
        ]);

        Livewire::test('units.index')
            ->call('editUnit', $target->id)
            ->set('description', str_repeat('ا', 20000))
            ->call('saveUnit')
            ->assertHasNoErrors();

        $stored = Unit::find($target->id)->description;
        $this->assertSame(20000, mb_strlen($stored));
    }

    // ==================== #1864: root creation/move is admin-only ====================

    public function test_scoped_manager_cannot_create_root_via_save_unit(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['organization']);
        $unit->update(['unit_type_id' => 2, 'region_id' => 1]); // province level, id != 1
        $this->actingAs($user);

        Livewire::test('units.index')
            ->set('name', 'ریشه جعلی')
            ->set('unit_type_id', UnitType::ROOT_ID) // forged: the dropdown never offers it
            ->set('parent_id', null)
            ->call('saveUnit');

        $this->assertDatabaseMissing('units', ['name' => 'ریشه جعلی']);
    }

    public function test_scoped_manager_cannot_move_unit_to_root(): void
    {
        ['user' => $user, 'unit' => $parent] = $this->createUserWithUnit(['organization']);
        $parent->update(['unit_type_id' => 2, 'region_id' => 1]);
        $child = Unit::create([
            'name' => 'فرزند', 'unit_type_id' => 3,
            'region_id' => 1, 'parent_id' => $parent->id,
        ]);
        $this->actingAs($user);

        Livewire::test('units.index')
            ->call('editUnit', $child->id)
            ->set('unit_type_id', UnitType::ROOT_ID)
            ->set('parent_id', null)
            ->call('saveUnit');

        $fresh = $child->fresh();
        $this->assertSame($parent->id, $fresh->parent_id);
        $this->assertSame(3, (int) $fresh->unit_type_id);
    }

    public function test_admin_can_create_root_via_save_unit(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);
        Role::firstOrCreate(['name' => RoleGuard::ADMIN, 'guard_name' => 'web']);
        $user->assignRole(RoleGuard::ADMIN);
        $this->actingAs($user->fresh());

        Livewire::test('units.index')
            ->set('name', 'ریشه مجاز')
            ->set('unit_type_id', UnitType::ROOT_ID)
            ->set('parent_id', null)
            ->call('saveUnit');

        $this->assertDatabaseHas('units', [
            'name' => 'ریشه مجاز',
            'unit_type_id' => UnitType::ROOT_ID,
            'parent_id' => null,
        ]);
    }
}
