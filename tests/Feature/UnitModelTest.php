<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(Unit::class);

class UnitModelTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    // --- Relationships ---

    public function test_unit_has_many_children(): void
    {
        $parent = Unit::create(['name' => 'والد']);
        $child1 = Unit::create(['name' => 'فرزند ۱', 'parent_id' => $parent->id]);
        $child2 = Unit::create(['name' => 'فرزند ۲', 'parent_id' => $parent->id]);

        $this->assertCount(2, $parent->children);
    }

    public function test_unit_belongs_to_parent(): void
    {
        $parent = Unit::create(['name' => 'والد']);
        $child = Unit::create(['name' => 'فرزند', 'parent_id' => $parent->id]);

        $this->assertNotNull($child->parent);
        $this->assertEquals($parent->id, $child->parent->id);
    }

    public function test_unit_has_many_persons(): void
    {
        $unit = Unit::create(['name' => 'واحد تست']);

        $this->seedLookupTables();

        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode, 'f_name' => 'تست', 'l_name' => 'کاربر',
            't_id' => 1, 'e_id' => 1, 's_id' => 1, 'r_id' => 1, 'u_id' => $unit->id,
        ]);

        $this->assertCount(1, $unit->person);
    }

    public function test_unit_belongs_to_many_users(): void
    {
        $unit = Unit::create(['name' => 'واحد تست']);

        $this->seedLookupTables();

        $nCode = (string) fake()->unique()->numerify('##########');
        Person::create([
            'n_code' => $nCode, 'f_name' => 'تست', 'l_name' => 'کاربر',
            't_id' => 1, 'e_id' => 1, 's_id' => 1, 'r_id' => 1, 'u_id' => $unit->id,
        ]);
        $user = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        $this->assertCount(1, $unit->assignedUsers);
    }

    // --- ancestorIds ---

    public function test_ancestor_ids_returns_parent_ids(): void
    {
        $grandparent = Unit::create(['name' => 'پدربزرگ']);
        $parent = Unit::create(['name' => 'والد', 'parent_id' => $grandparent->id]);
        $child = Unit::create(['name' => 'فرزند', 'parent_id' => $parent->id]);

        // ancestorIds is a single JOIN — returns only direct parents
        $ancestors = Unit::ancestorIds([$child->id]);

        $this->assertContains($parent->id, $ancestors);
        $this->assertNotContains($grandparent->id, $ancestors);
        $this->assertNotContains($child->id, $ancestors);
    }

    public function test_ancestor_ids_returns_multiple_parents_for_multiple_children(): void
    {
        $parent1 = Unit::create(['name' => 'والد ۱']);
        $parent2 = Unit::create(['name' => 'والد ۲']);
        $child1 = Unit::create(['name' => 'فرزند ۱', 'parent_id' => $parent1->id]);
        $child2 = Unit::create(['name' => 'فرزند ۲', 'parent_id' => $parent2->id]);

        $ancestors = Unit::ancestorIds([$child1->id, $child2->id]);

        $this->assertContains($parent1->id, $ancestors);
        $this->assertContains($parent2->id, $ancestors);
    }

    public function test_ancestor_ids_returns_empty_for_empty_input(): void
    {
        $result = Unit::ancestorIds([]);
        $this->assertTrue($result->isEmpty());
    }

    public function test_ancestor_ids_returns_empty_for_root_unit(): void
    {
        $root = Unit::create(['name' => 'ریشه']);

        $ancestors = Unit::ancestorIds([$root->id]);

        $this->assertTrue($ancestors->isEmpty());
    }

    public function test_ancestor_ids_caches_results(): void
    {
        $unit = Unit::create(['name' => 'واحد']);
        $parent = Unit::create(['name' => 'والد', 'parent_id' => $unit->id]);

        Cache::put('unit_hierarchy_version', 0);

        $result1 = Unit::ancestorIds([$parent->id]);
        $result2 = Unit::ancestorIds([$parent->id]);

        $this->assertEquals($result1->toArray(), $result2->toArray());
    }

    public function test_ancestor_ids_cache_key_independent_of_input_order(): void
    {
        $unit = Unit::create(['name' => 'واحد']);
        $parent = Unit::create(['name' => 'والد', 'parent_id' => $unit->id]);
        $child = Unit::create(['name' => 'فرزند', 'parent_id' => $parent->id]);
        $grandchild = Unit::create(['name' => 'نوه', 'parent_id' => $child->id]);

        Cache::put('unit_hierarchy_version', 0);

        // Use three IDs where sort order differs from both input orders
        $ids1 = [$grandchild->id, $parent->id, $child->id];
        $ids2 = [$child->id, $grandchild->id, $parent->id];

        // First call with one order - populates cache (runs CTE query)
        $result1 = Unit::ancestorIds($ids1);

        // Second call with different order - should hit cache, no new CTE query
        DB::enableQueryLog();
        $result2 = Unit::ancestorIds($ids2);
        $queries = DB::getQueryLog();

        // Results should be identical
        $this->assertEqualsCanonicalizing($result1->toArray(), $result2->toArray());

        // Filter to only CTE queries (ancestor JOIN query)
        $cteQueries = array_filter($queries, fn ($q) => str_contains($q['query'] ?? '', 'INNER JOIN units parent'));
        $this->assertCount(0, $cteQueries, 'No new CTE query should run for different input order');
    }

    // --- ancestorChainIds ---

    public function test_ancestor_chain_ids_returns_all_levels(): void
    {
        $root = Unit::create(['name' => 'ریشه']);
        $a = Unit::create(['name' => 'سطح ۱', 'parent_id' => $root->id]);
        $b = Unit::create(['name' => 'سطح ۲', 'parent_id' => $a->id]);
        $c = Unit::create(['name' => 'سطح ۳', 'parent_id' => $b->id]);

        $ancestors = Unit::ancestorChainIds([$c->id]);

        $this->assertEqualsCanonicalizing([$root->id, $a->id, $b->id], $ancestors->all());
        $this->assertNotContains($c->id, $ancestors);
    }

    public function test_ancestor_chain_ids_keeps_input_that_is_ancestor_of_another_input(): void
    {
        $root = Unit::create(['name' => 'ریشه']);
        $a = Unit::create(['name' => 'والد', 'parent_id' => $root->id]);
        $b = Unit::create(['name' => 'فرزند', 'parent_id' => $a->id]);

        // a خودش match است و جدِ b هم — باید در نتیجه بماند (رفتار امروز expandParents)
        $ancestors = Unit::ancestorChainIds([$a->id, $b->id]);

        $this->assertEqualsCanonicalizing([$root->id, $a->id], $ancestors->all());
    }

    public function test_ancestor_chain_ids_returns_empty_for_empty_input(): void
    {
        $this->assertTrue(Unit::ancestorChainIds([])->isEmpty());
    }

    public function test_ancestor_chain_ids_terminates_on_a_parent_id_cycle(): void
    {
        $this->withStatementTimeout(10000, function () {
            $a = Unit::create(['name' => 'الف', 'is_active' => true]);
            $b = Unit::create(['name' => 'ب', 'is_active' => true, 'parent_id' => $a->id]);
            $a->update(['parent_id' => $b->id]);

            $ancestors = Unit::ancestorChainIds([$b->id]);

            $this->assertEqualsCanonicalizing([$a->id, $b->id], $ancestors->unique()->values()->all());
        });
    }

    // --- baseUnitIdsCovering (inverse of descendantIds' is_active scope) ---

    public function test_base_unit_ids_covering_returns_the_target_unit(): void
    {
        $unit = Unit::create(['name' => 'هدف']);

        $this->assertSame([$unit->id], Unit::baseUnitIdsCovering($unit->id)->all());
    }

    public function test_base_unit_ids_covering_walks_active_ancestors_to_the_root(): void
    {
        $root = Unit::create(['name' => 'ریشه']);
        $parent = Unit::create(['name' => 'والد', 'parent_id' => $root->id]);
        $target = Unit::create(['name' => 'هدف', 'parent_id' => $parent->id]);

        $this->assertEqualsCanonicalizing(
            [$target->id, $parent->id, $root->id],
            Unit::baseUnitIdsCovering($target->id)->all(),
        );
    }

    public function test_base_unit_ids_covering_includes_the_inactive_intermediate_but_not_the_ancestor_above_it(): void
    {
        $root = Unit::create(['name' => 'ریشه']);
        $inactive = Unit::create(['name' => 'غیرفعال', 'parent_id' => $root->id]);
        $target = Unit::create(['name' => 'هدف', 'parent_id' => $inactive->id]);
        $inactive->update(['is_active' => false]);

        // A member of $inactive can act on $target (seed exemption) and a
        // member of $target too; a member of $root cannot — $inactive blocks
        // the upward path exactly like descendantIds()' recursive step.
        $this->assertEqualsCanonicalizing(
            [$target->id, $inactive->id],
            Unit::baseUnitIdsCovering($target->id)->all(),
        );
    }

    public function test_base_unit_ids_covering_an_inactive_target_excludes_its_parent(): void
    {
        $parent = Unit::create(['name' => 'والد']);
        $target = Unit::create(['name' => 'هدف', 'parent_id' => $parent->id]);
        $target->update(['is_active' => false]);

        // descendantIds() never adds an inactive descendant, so an active
        // parent's scope does not reach this unit; only its own members do.
        $this->assertSame([$target->id], Unit::baseUnitIdsCovering($target->id)->all());
    }

    public function test_base_unit_ids_covering_terminates_on_a_parent_id_cycle(): void
    {
        $this->withStatementTimeout(10000, function () {
            $a = Unit::create(['name' => 'الف']);
            $b = Unit::create(['name' => 'ب', 'parent_id' => $a->id]);
            $a->update(['parent_id' => $b->id]);

            $this->assertEqualsCanonicalizing(
                [$a->id, $b->id],
                Unit::baseUnitIdsCovering($b->id)->all(),
            );
        });
    }

    // --- descendantIds ---

    public function test_descendant_ids_returns_all_descendants(): void
    {
        $parent = Unit::create(['name' => 'والد']);
        $child1 = Unit::create(['name' => 'فرزند ۱', 'parent_id' => $parent->id]);
        $child2 = Unit::create(['name' => 'فرزند ۲', 'parent_id' => $parent->id]);
        $grandchild = Unit::create(['name' => 'نوه', 'parent_id' => $child1->id]);

        $descendants = Unit::descendantIds([$parent->id]);

        $this->assertContains($parent->id, $descendants);
        $this->assertContains($child1->id, $descendants);
        $this->assertContains($child2->id, $descendants);
        $this->assertContains($grandchild->id, $descendants);
    }

    public function test_descendant_ids_with_single_id(): void
    {
        $unit = Unit::create(['name' => 'واحد']);
        $child = Unit::create(['name' => 'فرزند', 'parent_id' => $unit->id]);

        $descendants = Unit::descendantIds($unit->id);

        $this->assertContains($unit->id, $descendants);
        $this->assertContains($child->id, $descendants);
    }

    public function test_descendant_ids_returns_empty_for_empty_input(): void
    {
        $result = Unit::descendantIds([]);
        $this->assertTrue($result->isEmpty());
    }

    public function test_descendant_ids_terminates_on_a_parent_id_cycle(): void
    {
        // The units_parent_fk foreign key blocks dangling references, not
        // cycles, so a cycle is possible via direct writes, seeders, or a
        // bad type-relationship edit. The recursive CTE must dedupe (UNION,
        // forever and takes the connection with it.
        $this->withStatementTimeout(10000, function () {
            $a = Unit::create(['name' => 'الف', 'is_active' => true]);
            $b = Unit::create(['name' => 'ب', 'is_active' => true, 'parent_id' => $a->id]);
            $a->update(['parent_id' => $b->id]);

            $descendants = Unit::descendantIds($a->id);

            // Terminated, and did not loop: each unit appears exactly once.
            $this->assertCount(2, $descendants);
            $this->assertEqualsCanonicalizing(
                [$a->id, $b->id],
                $descendants->unique()->values()->all()
            );
        });
    }

    public function test_descendant_ids_terminates_on_a_longer_cycle(): void
    {
        $this->withStatementTimeout(10000, function () {
            $a = Unit::create(['name' => 'الف', 'is_active' => true]);
            $b = Unit::create(['name' => 'ب', 'is_active' => true, 'parent_id' => $a->id]);
            $c = Unit::create(['name' => 'ج', 'is_active' => true, 'parent_id' => $b->id]);
            $d = Unit::create(['name' => 'د', 'is_active' => true, 'parent_id' => $c->id]);
            $a->update(['parent_id' => $d->id]);

            $this->assertCount(4, Unit::descendantIds($a->id));
        });
    }

    public function test_descendant_ids_still_terminates_on_an_inactive_node_in_a_cycle(): void
    {
        // The recursive step filters is_active = true, so an inactive unit is
        // never traversed: a cycle through one already terminated even with
        // UNION ALL. Pinned here so the UNION change cannot silently alter it —
        // the inactive unit is EXCLUDED from the result, not included.
        $this->withStatementTimeout(10000, function () {
            $a = Unit::create(['name' => 'الف', 'is_active' => true]);
            $b = Unit::create(['name' => 'ب', 'is_active' => false, 'parent_id' => $a->id]);
            $a->update(['parent_id' => $b->id]);

            $descendants = Unit::descendantIds($a->id);

            $this->assertCount(1, $descendants);
            $this->assertSame($a->id, $descendants->first());
        });
    }

    // ==================== #1737: structural descendant set for the cycle guard ====================

    public function test_structural_descendant_ids_includes_inactive_descendants(): void
    {
        // #1737: the parent-cycle guard must see an inactive descendant. Its
        // set is built from the CTE's recursive step, so an active-only filter
        // there makes a deactivated child (and its subtree) invisible — and
        // re-parenting the ancestor under it then passes validation.
        $a = Unit::create(['name' => 'الف', 'is_active' => true]);
        $b = Unit::create(['name' => 'ب', 'is_active' => false, 'parent_id' => $a->id]);
        $c = Unit::create(['name' => 'ج', 'is_active' => true, 'parent_id' => $b->id]);

        $structural = Unit::structuralDescendantIds($a->id);

        $this->assertEqualsCanonicalizing(
            [$a->id, $b->id, $c->id],
            $structural->unique()->values()->all()
        );

        // The active-only default is unchanged: the traversal stops AT the
        // inactive node, so only the seed row itself comes back.
        $this->assertSame([$a->id], Unit::descendantIds($a->id)->all());
    }

    public function test_structural_descendant_ids_includes_an_inactive_seed(): void
    {
        // The seed row was never filtered, and the structural variant must not
        // start filtering it: a user can hold an inactive unit directly.
        $a = Unit::create(['name' => 'الف', 'is_active' => true]);
        $b = Unit::create(['name' => 'ب', 'is_active' => false, 'parent_id' => $a->id]);

        $this->assertSame([$b->id], Unit::structuralDescendantIds([$b->id])->all());
    }

    public function test_structural_descendant_ids_terminates_on_a_cycle_through_an_inactive_node(): void
    {
        // #1737 risk: dropping the is_active filter means the traversal walks
        // THROUGH inactive nodes, so a pre-existing cycle that passes through
        // one is now reachable. UNION (not UNION ALL) is the only thing that
        // terminates it — this test is the guard against "optimising" it back.
        $this->withStatementTimeout(10000, function () {
            $a = Unit::create(['name' => 'الف', 'is_active' => true]);
            $b = Unit::create(['name' => 'ب', 'is_active' => false, 'parent_id' => $a->id]);
            $a->update(['parent_id' => $b->id]);

            $descendants = Unit::structuralDescendantIds($a->id);

            // Terminated, and did not loop: each unit appears exactly once.
            $this->assertEqualsCanonicalizing(
                [$a->id, $b->id],
                $descendants->unique()->values()->all()
            );
        });
    }

    /**
     * Run a callback under a Postgres statement_timeout, so a non-terminating
     * recursive query fails fast instead of hanging the whole suite.
     *
     * The budget is deliberately generous (10s) relative to the ~2ms query it
     * guards. The point is to catch a UNION ALL regression — which on a cycle
     * is infinite, so any seconds-long deadline stops it — NOT to measure
     * speed. A tight deadline turned a loaded machine (PHPStan and Pest on the
     * same cores) into flaky failures that looked like flakiness, not a budget
     * problem, and re-running always went green (issue #739).
     *
     * The timeout is NOT reset afterwards: a timed-out statement aborts the
     * test's transaction, so any reset would raise a second, misleading error.
     * RefreshDatabase rolls the connection back between tests.
     */
    protected function withStatementTimeout(int $milliseconds, callable $callback): void
    {
        DB::statement("SET statement_timeout = {$milliseconds}");

        $callback();
    }

    public function test_descendant_ids_caches_results(): void
    {
        $parent = Unit::create(['name' => 'والد']);
        $child = Unit::create(['name' => 'فرزند', 'parent_id' => $parent->id]);

        Cache::put('unit_hierarchy_version', 0);

        $result1 = Unit::descendantIds([$parent->id]);
        $result2 = Unit::descendantIds([$parent->id]);

        $this->assertEquals($result1->toArray(), $result2->toArray());
    }

    public function test_descendant_ids_cache_key_independent_of_input_order(): void
    {
        $parent = Unit::create(['name' => 'والد']);
        $child1 = Unit::create(['name' => 'فرزند ۱', 'parent_id' => $parent->id]);
        $child2 = Unit::create(['name' => 'فرزند ۲', 'parent_id' => $parent->id]);

        Cache::put('unit_hierarchy_version', 0);

        // Use three IDs where sort order differs from both input orders
        $ids1 = [$child1->id, $child2->id, $parent->id];
        $ids2 = [$parent->id, $child2->id, $child1->id];

        // First call with one order - populates cache (runs CTE query)
        $result1 = Unit::descendantIds($ids1);

        // Second call with different order - should hit cache, no new CTE query
        DB::enableQueryLog();
        $result2 = Unit::descendantIds($ids2);
        $queries = DB::getQueryLog();

        // Results should be identical
        $this->assertEqualsCanonicalizing($result1->toArray(), $result2->toArray());

        // Filter to only CTE queries (descendant recursive CTE query)
        $cteQueries = array_filter($queries, fn ($q) => str_contains($q['query'] ?? '', 'WITH RECURSIVE unit_tree'));
        $this->assertCount(0, $cteQueries, 'No new CTE query should run for different input order');
    }

    // --- withinBounds scope ---

    public function test_within_bounds_returns_units_in_bounding_box(): void
    {
        $inBounds = Unit::create(['name' => 'داخل', 'lat' => 35.5, 'lng' => 51.5]);
        $outOfBounds = Unit::create(['name' => 'خارج', 'lat' => 40.0, 'lng' => 60.0]);

        $results = Unit::withinBounds(35.0, 36.0, 51.0, 52.0)->get();

        $this->assertContains($inBounds->id, $results->pluck('id')->toArray());
        $this->assertNotContains($outOfBounds->id, $results->pluck('id')->toArray());
    }

    // --- nearby scope ---

    public function test_nearby_returns_units_within_radius(): void
    {
        $nearby = Unit::create(['name' => 'نزدیک', 'lat' => 35.5, 'lng' => 51.5]);
        $far = Unit::create(['name' => 'دور', 'lat' => 39.0, 'lng' => 60.0]);

        $results = Unit::nearby(35.5, 51.5, 10)->get();

        $this->assertContains($nearby->id, $results->pluck('id')->toArray());
        $this->assertNotContains($far->id, $results->pluck('id')->toArray());
    }

    // --- Fillable ---

    public function test_unit_allows_mass_assignment(): void
    {
        $unit = Unit::create([
            'name' => 'واحد تست',
            'description' => 'توضیحات',
            'lat' => 35.5,
            'lng' => 51.5,
        ]);

        $this->assertEquals('واحد تست', $unit->name);
        $this->assertEquals('توضیحات', $unit->description);
        $this->assertEquals(35.5, $unit->lat);
        $this->assertEquals(51.5, $unit->lng);
    }

    // --- buildTree ---

    public function test_build_tree_returns_nested_hierarchy(): void
    {
        $parent = Unit::create(['name' => 'والد']);
        $child = Unit::create(['name' => 'فرزند', 'parent_id' => $parent->id]);
        $grandchild = Unit::create(['name' => 'نوه', 'parent_id' => $child->id]);

        $roots = Unit::buildTree([$parent->id]);

        $this->assertCount(1, $roots);
        $this->assertEquals($parent->id, $roots->first()->id);
        $this->assertCount(1, $roots->first()->childrenRecursive);
        $this->assertEquals($child->id, $roots->first()->childrenRecursive->first()->id);
        $this->assertCount(1, $roots->first()->childrenRecursive->first()->childrenRecursive);
        $this->assertEquals($grandchild->id, $roots->first()->childrenRecursive->first()->childrenRecursive->first()->id);
    }

    public function test_build_tree_respects_accessible_ids_scope(): void
    {
        $parent1 = Unit::create(['name' => 'والد ۱']);
        $child1 = Unit::create(['name' => 'فرزند ۱', 'parent_id' => $parent1->id]);
        $parent2 = Unit::create(['name' => 'والد ۲']);
        $child2 = Unit::create(['name' => 'فرزند ۲', 'parent_id' => $parent2->id]);

        // Only parent2's subtree is accessible
        $roots = Unit::buildTree([$parent1->id, $parent2->id], [$parent2->id, $child2->id]);

        $this->assertCount(1, $roots);
        $this->assertEquals($parent2->id, $roots->first()->id);
        $this->assertCount(1, $roots->first()->childrenRecursive);
    }

    public function test_build_tree_with_empty_root_ids_returns_empty(): void
    {
        $roots = Unit::buildTree([]);
        $this->assertCount(0, $roots);
    }

    public function test_build_tree_leaf_nodes_have_empty_children_recursive(): void
    {
        $parent = Unit::create(['name' => 'والد']);
        $child = Unit::create(['name' => 'فرزند', 'parent_id' => $parent->id]);

        $roots = Unit::buildTree([$parent->id]);

        $this->assertCount(1, $roots->first()->childrenRecursive);
        $this->assertCount(0, $roots->first()->childrenRecursive->first()->childrenRecursive);
    }

    public function test_build_tree_preserves_unit_type(): void
    {
        $unitType = UnitType::create(['name' => 'نوع تست']);
        $parent = Unit::create(['name' => 'والد', 'unit_type_id' => $unitType->id]);

        $roots = Unit::buildTree([$parent->id]);

        $this->assertNotNull($roots->first()->unitType);
        $this->assertEquals($unitType->id, $roots->first()->unitType->id);
    }

    public function test_build_tree_terminates_when_a_root_is_in_a_cycle(): void
    {
        // #1350: the root itself is in an A<->B cycle. $attachChildren
        // recursed forever. The guard seeds the root as visited: the root
        // attaches, the back edge does not, and B keeps no children.
        $a = Unit::create(['name' => 'الف']);
        $b = Unit::create(['name' => 'ب', 'parent_id' => $a->id]);
        $a->update(['parent_id' => $b->id]);

        $roots = Unit::buildTree([$a->id]);

        $this->assertCount(1, $roots);
        $this->assertEquals($a->id, $roots->first()->id);
        $this->assertCount(1, $roots->first()->childrenRecursive);
        $this->assertEquals($b->id, $roots->first()->childrenRecursive->first()->id);
        $this->assertCount(0, $roots->first()->childrenRecursive->first()->childrenRecursive);
    }

    public function test_build_tree_terminates_on_a_self_parent_root(): void
    {
        // #1350: a unit whose parent is itself is its own child. The guard
        // seeds the root as visited, so it attaches with no children.
        $s = Unit::create(['name' => 'خودارجاع']);
        $s->update(['parent_id' => $s->id]);

        $roots = Unit::buildTree([$s->id]);

        $this->assertCount(1, $roots);
        $this->assertEquals($s->id, $roots->first()->id);
        $this->assertCount(0, $roots->first()->childrenRecursive);
    }

    public function test_build_tree_leaves_acyclic_payload_unchanged(): void
    {
        // #1350 golden gate: the guard must not change acyclic payloads.
        // This shape is pinned byte-for-byte (nesting order included) and was
        // green before the guard existed.
        $parent = Unit::create(['name' => 'والد']);
        $child1 = Unit::create(['name' => 'فرزند ۱', 'parent_id' => $parent->id]);
        $grandchild = Unit::create(['name' => 'نوه', 'parent_id' => $child1->id]);
        $child2 = Unit::create(['name' => 'فرزند ۲', 'parent_id' => $parent->id]);

        $roots = Unit::buildTree([$parent->id]);

        $this->assertCount(1, $roots);

        $flatten = function ($nodes) use (&$flatten): array {
            $ids = [];
            foreach ($nodes as $node) {
                $ids[] = $node->id;
                $ids = array_merge($ids, $flatten($node->childrenRecursive));
            }

            return $ids;
        };

        $this->assertSame(
            [$parent->id, $child1->id, $grandchild->id, $child2->id],
            $flatten($roots)
        );
    }
}
