<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\HrAnalyticsController;
use App\Http\Controllers\Api\HrStatsController;
use App\Http\Controllers\Api\OrgChartController;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(OrgChartController::class, HrStatsController::class, HrAnalyticsController::class);

class HrApiTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected $unit;

    protected $user;

    protected function setUp(): void
    {
        parent::setUp();
        Session::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();

        $this->unit = Unit::create(['name' => 'مرکز بهداشت']);
        $childUnit = Unit::create(['name' => 'خانه بهداشت', 'parent_id' => $this->unit->id]);

        $nCode = (string) fake()->unique()->numerify('##########');
        Person::factory()->create([
            'n_code' => $nCode,
            'u_id' => $this->unit->id,
            'status' => 'active',
        ]);

        $this->user = User::create(['n_code' => $nCode, 'password' => Hash::make('password')]);
        $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
        Session::put('current_unit_id', $this->unit->id);
        $this->user->givePermissionTo('view_hr_dashboard');
    }

    public function test_org_chart_returns_tree_with_counts(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/org-chart', $token);

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => [['id', 'name', 'personnel_count', 'children']]]);
        $this->assertEquals(1, $response->json('data.0.personnel_count'));
    }

    public function test_org_chart_emits_each_unit_once_with_exact_children(): void
    {
        // #933: the full-tree endpoint duplicated every subtree because it wrote
        // to `$unit->children`, which is the real hasMany relation (there is no
        // `children` column), lazy-loading each parent's children and appending on
        // top. A parent with N children returned > N, compounding with depth.
        $second = Unit::create(['name' => 'خانه بهداشت ۲', 'parent_id' => $this->unit->id]);
        Unit::create(['name' => 'خانه بهداشت ۳', 'parent_id' => $this->unit->id]);
        Unit::create(['name' => 'پایگاه', 'parent_id' => $second->id]);

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/org-chart', $token);

        $response->assertStatus(200);

        $tree = $response->json('data');

        // One root (the accessible unit), with exactly three direct children.
        $this->assertCount(1, $tree);
        $this->assertSame($this->unit->id, $tree[0]['id']);
        $this->assertCount(3, $tree[0]['children']);

        // The nested child carries exactly one child — the duplication compounded
        // multiplicatively with depth, so this is the assertion the bug escaped.
        $secondNode = collect($tree[0]['children'])->firstWhere('id', $second->id);
        $this->assertNotNull($secondNode);
        $this->assertCount(1, $secondNode['children']);

        // Total emitted nodes equals the number of units in scope (5): the root,
        // its three direct children, and the grandchild.
        $flatten = function (array $nodes) use (&$flatten): array {
            $ids = [];
            foreach ($nodes as $node) {
                $ids[] = $node['id'];
                $ids = array_merge($ids, $flatten($node['children']));
            }

            return $ids;
        };

        $ids = $flatten($tree);
        $this->assertSame(Unit::count(), count($ids));
        $this->assertSame(count($ids), count(array_unique($ids)));
    }

    public function test_org_chart_terminates_on_a_reachable_cycle(): void
    {
        // #1350: a cycle hanging off the root's subtree. Closing a cycle
        // severs the entry link (a unit has one parent_id), so the cycle
        // members fall out of the root's descendant scope and can never be
        // entered by $format — the root rule admits only units with no
        // in-scope parent, and every cycle member's parent is another cycle
        // member. The guard on $format is therefore defense-in-depth; what
        // this test pins is the observable contract: the endpoint terminates
        // with the acyclic tree intact and the cycle members absent.
        $x = Unit::create(['name' => 'ورودی', 'parent_id' => $this->unit->id]);
        $a = Unit::create(['name' => 'الف', 'parent_id' => $x->id]);
        $b = Unit::create(['name' => 'ب', 'parent_id' => $a->id]);
        $a->update(['parent_id' => $b->id]);

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/org-chart', $token);

        $response->assertStatus(200);

        $tree = $response->json('data');

        $flatten = function (array $nodes) use (&$flatten): array {
            $ids = [];
            foreach ($nodes as $node) {
                $ids[] = $node['id'];
                $ids = array_merge($ids, $flatten($node['children']));
            }

            return $ids;
        };

        $ids = $flatten($tree);
        $this->assertCount(1, $tree);
        $this->assertSame($this->unit->id, $tree[0]['id']);
        $this->assertCount(3, $ids);
        $this->assertSame(count($ids), count(array_unique($ids)));
        $this->assertNotContains($a->id, $ids);
        $this->assertNotContains($b->id, $ids);

        $xNode = collect($tree[0]['children'])->firstWhere('id', $x->id);
        $this->assertNotNull($xNode);
        $this->assertSame([], $xNode['children']);
    }

    public function test_org_chart_returns_empty_tree_for_a_pure_in_scope_cycle(): void
    {
        // #1350, decision (b): a scope holding only a cycle returns [] —
        // fail-closed, the corrupt data shows nothing. The session unit is a
        // cycle member, so the cycle is fully in scope (its descendantIds
        // CTE terminates), yet neither member can be a root.
        $a = Unit::create(['name' => 'الف']);
        $b = Unit::create(['name' => 'ب', 'parent_id' => $a->id]);
        $a->update(['parent_id' => $b->id]);

        $this->user->units()->attach($a->id, ['role' => 'staff', 'is_primary' => false]);
        Session::put('current_unit_id', $a->id);

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/org-chart', $token);

        $response->assertStatus(200);
        $this->assertSame([], $response->json('data'));
    }

    public function test_stats_returns_aggregations(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/stats', $token);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'total_personnel',
                    'by_unit',
                    'by_semat',
                    'by_tahsil',
                    'by_estekhdam',
                    'by_radif',
                ],
            ]);
        $this->assertEquals(1, $response->json('data.total_personnel'));
    }

    public function test_vacancies_lists_empty_units(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/vacancies', $token);

        $response->assertStatus(200);
        // The child unit (خانه بهداشت) has no personnel
        $names = collect($response->json('data'))->pluck('name');
        $this->assertTrue($names->contains('خانه بهداشت'));
    }

    // === Issue #1888: vacancies are capped, narrowed and ordered ===

    public function test_vacancies_are_capped_at_100_and_meta_total_is_full_count(): void
    {
        Cache::flush();

        for ($i = 1; $i <= 120; $i++) {
            Unit::create(['name' => sprintf('Empty %03d', $i), 'parent_id' => $this->unit->id]);
        }

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/vacancies', $token);

        $response->assertStatus(200);
        // setUp: 'خانه بهداشت' خالی است و 'مرکز بهداشت' یک person دارد.
        // ۱ خالی + ۱۲۰ تازه = ۱۲۱ خالی در اسکوپ، ولی data حداکثر ۱۰۰.
        $this->assertCount(100, $response->json('data'));
        $this->assertSame(121, $response->json('meta.total'));
        $this->assertSame(['total'], array_keys($response->json('meta')));
    }

    public function test_vacancies_payload_rows_have_exactly_id_name_parent_id(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/vacancies', $token);

        $response->assertStatus(200);
        $rows = $response->json('data');
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertSame(['id', 'name', 'parent_id'], array_keys($row));
        }
    }

    public function test_vacancies_exclude_units_with_personnel_and_out_of_scope_units(): void
    {
        Cache::flush();
        Unit::create(['name' => 'Out Of Scope']); // top-level، فرزند واحد کاربر نیست

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/vacancies', $token);

        $names = collect($response->json('data'))->pluck('name');
        $this->assertTrue($names->contains('خانه بهداشت'));
        $this->assertFalse($names->contains('مرکز بهداشت'));   // person دارد
        $this->assertFalse($names->contains('Out Of Scope'));  // خارج از اسکوپ
    }

    public function test_vacancies_are_ordered_by_name_then_id(): void
    {
        Cache::flush();
        Unit::create(['name' => 'ZZZ', 'parent_id' => $this->unit->id]);
        $firstDup = Unit::create(['name' => 'DUP', 'parent_id' => $this->unit->id]);
        Unit::create(['name' => 'AAA', 'parent_id' => $this->unit->id]);
        $secondDup = Unit::create(['name' => 'DUP', 'parent_id' => $this->unit->id]);

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/vacancies', $token);

        $rows = collect($response->json('data'))
            ->filter(fn (array $row): bool => in_array($row['name'], ['AAA', 'DUP', 'ZZZ'], true))
            ->values();

        $this->assertSame(['AAA', 'DUP', 'DUP', 'ZZZ'], $rows->pluck('name')->all());
        $this->assertSame(
            [$firstDup->id, $secondDup->id],
            $rows->where('name', 'DUP')->pluck('id')->values()->all()
        );
    }

    public function test_vacancies_query_is_narrow_ordered_and_bounded(): void
    {
        Cache::flush();
        for ($i = 1; $i <= 5; $i++) {
            Unit::create(['name' => sprintf('Empty %02d', $i), 'parent_id' => $this->unit->id]);
        }

        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });

        $token = $this->createApiToken($this->user, ['hr:read']);
        $this->apiGet('/api/hr/vacancies', $token);

        $vacancySql = collect($sql)->first(
            fn (string $q): bool => str_contains($q, 'from "units"')
                && str_contains($q, 'not exists')
                && str_contains($q, 'limit 100')
        );

        $this->assertNotNull($vacancySql, 'Vacancies select must be capped in SQL.');
        // SQL واقعی (تولیدشده با همین کد روی beta):
        // select "id", "name", "parent_id" from "units" where "id" in (?, ?)
        //   and not exists (select * from "persons" where "units"."id" = "persons"."u_id")
        //   order by "name" asc, "id" asc limit 100
        $this->assertStringStartsWith('select "id", "name", "parent_id" from "units"', $vacancySql);
        $this->assertStringContainsString('order by "name" asc, "id" asc', $vacancySql);
    }

    public function test_personnel_list_with_filters(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/personnel?status=active', $token);

        $response->assertStatus(200)
            ->assertJsonStructure(['data', 'meta' => ['total']]);
        $this->assertEquals(1, $response->json('meta.total'));
    }

    /**
     * #2293: the personnel list carries the T4 envelope (`data` + `links` +
     * `meta`), and its links preserve the caller's filters and window.
     */
    public function test_personnel_list_includes_links_preserving_filters_and_window(): void
    {
        Person::factory()->count(2)->create([
            'u_id' => $this->unit->id,
            'status' => 'active',
        ]);

        $token = $this->createApiToken($this->user, ['hr:read']);
        $base = '/api/hr/personnel?status=active&per_page=1';

        $first = $this->apiGet($base.'&page=1', $token);
        $first->assertStatus(200)
            ->assertJsonStructure([
                'data',
                'links' => ['first', 'last', 'prev', 'next'],
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            ]);

        $this->assertCount(1, $first->json('data'));
        $this->assertSame(1, $first->json('meta.current_page'));
        $this->assertSame(3, $first->json('meta.last_page'));
        $this->assertSame(1, $first->json('meta.per_page'));
        $this->assertSame(3, $first->json('meta.total'));

        $links = $first->json('links');
        $this->assertNull($links['prev']);
        $this->assertSame(1, (int) $this->queryValue($links['first'], 'page'));
        $this->assertSame(2, (int) $this->queryValue($links['next'], 'page'));
        $this->assertSame(3, (int) $this->queryValue($links['last'], 'page'));
        $this->assertSame('1', $this->queryValue($links['next'], 'per_page'));
        $this->assertSame('active', $this->queryValue($links['next'], 'status'));

        $last = $this->apiGet($base.'&page=3', $token);
        $last->assertStatus(200)->assertJsonPath('meta.current_page', 3);
        $this->assertNull($last->json('links.next'));
        $this->assertSame(2, (int) $this->queryValue($last->json('links.prev'), 'page'));
    }

    // === Issue #1811: malformed list/filter params are 422, not 500 ===

    public function test_personnel_list_rejects_array_search(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/personnel?search[]=x', $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('search');
    }

    public function test_personnel_list_rejects_non_integer_unit_id(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/personnel?unit_id=abc', $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('unit_id');
    }

    public function test_personnel_list_rejects_unknown_status(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/personnel?status=foo', $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_personnel_list_accepts_valid_search_and_unit_filter(): void
    {
        $person = Person::first();
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet("/api/hr/personnel?search={$person->n_code}&unit_id={$this->unit->id}", $token);

        $response->assertStatus(200)
            ->assertJsonStructure(['data', 'meta' => ['total']]);
        $this->assertEquals(1, $response->json('meta.total'));
        $this->assertSame($person->n_code, $response->json('data.0.n_code'));
    }

    public function test_personnel_detail_returns_profile(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $person = Person::first();
        $response = $this->apiGet("/api/hr/personnel/{$person->n_code}", $token);

        $response->assertStatus(200)
            ->assertJsonPath('data.n_code', $person->n_code)
            ->assertJsonPath('data.status', 'active');
    }

    public function test_personnel_detail_scoped_to_org(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $otherUnit = Unit::create(['name' => 'Out of scope']);
        $other = Person::factory()->create(['u_id' => $otherUnit->id]);

        $response = $this->apiGet("/api/hr/personnel/{$other->n_code}", $token);
        // API audit: out-of-scope reads answer 404, not 403.
        $response->assertNotFound();
    }

    public function test_unauthenticated_gets_401(): void
    {
        $response = $this->getJson('/api/hr/stats');
        $response->assertStatus(401);
    }

    // === Issue #1802: personnel PII allowlist ===

    /**
     * The factory sets no PII columns, so a test that relies on setUp's row
     * would pass on the pre-fix code and pin nothing.
     */
    private function setPersonPii(): Person
    {
        $person = Person::first();
        $person->update([
            'phone' => '09123456789',
            'birth_date' => '1990-01-01',
            'hire_date' => '2015-04-01',
        ]);

        return $person->refresh();
    }

    public function test_personnel_list_strips_pii_for_dashboard_only_viewer(): void
    {
        $person = $this->setPersonPii();

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/personnel?status=active', $token);

        $response->assertStatus(200)
            ->assertJsonMissingPath('data.0.phone')
            ->assertJsonMissingPath('data.0.birth_date')
            ->assertJsonMissingPath('data.0.hire_date')
            ->assertJsonMissingPath('data.0.f_name_folded')
            ->assertJsonMissingPath('data.0.full_name_folded')
            ->assertJsonPath('data.0.n_code', $person->n_code)
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.unit.name', 'مرکز بهداشت');
    }

    public function test_personnel_detail_strips_pii_for_dashboard_only_viewer(): void
    {
        $person = $this->setPersonPii();

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet("/api/hr/personnel/{$person->n_code}", $token);

        $response->assertStatus(200)
            ->assertJsonMissingPath('data.phone')
            ->assertJsonMissingPath('data.birth_date')
            ->assertJsonMissingPath('data.hire_date')
            ->assertJsonMissingPath('data.f_name_folded')
            ->assertJsonMissingPath('data.full_name_folded')
            ->assertJsonPath('data.n_code', $person->n_code)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.unit.name', 'مرکز بهداشت');
    }

    public function test_personnel_list_returns_pii_for_personnel_manager(): void
    {
        $person = $this->setPersonPii();
        $this->user->givePermissionTo('kargozini');

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/personnel?status=active', $token);

        $response->assertStatus(200)
            ->assertJsonPath('data.0.phone', '09123456789');

        $this->assertSame($person->birth_date->toJSON(), $response->json('data.0.birth_date'));
        $this->assertSame($person->hire_date->toJSON(), $response->json('data.0.hire_date'));
        $this->assertSame($person->n_code, $response->json('data.0.n_code'));
    }

    public function test_personnel_detail_returns_pii_for_personnel_manager(): void
    {
        $person = $this->setPersonPii();
        $this->user->givePermissionTo('kargozini');

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet("/api/hr/personnel/{$person->n_code}", $token);

        $response->assertStatus(200)
            ->assertJsonPath('data.phone', '09123456789');

        $this->assertSame($person->birth_date->toJSON(), $response->json('data.birth_date'));
        $this->assertSame($person->hire_date->toJSON(), $response->json('data.hire_date'));
    }

    public function test_personnel_list_and_detail_share_one_shape(): void
    {
        $person = $this->setPersonPii();

        $token = $this->createApiToken($this->user, ['hr:read']);
        $list = $this->apiGet('/api/hr/personnel?status=active', $token);
        $detail = $this->apiGet("/api/hr/personnel/{$person->n_code}", $token);

        $listKeys = array_keys($list->json('data.0'));
        $detailKeys = array_keys($detail->json('data'));
        sort($listKeys);
        sort($detailKeys);

        $this->assertSame($detailKeys, $listKeys);
    }

    // === Issue #444: Expandable Org Chart ===

    public function test_org_chart_expandable_returns_root_units(): void
    {
        // #1793: the endpoint listed every accessible unit as a top-level root
        // instead of applying the scope-roots predicate. setUp's scope is
        // `[unit, child]`, so exactly one row must come back — the parent — and
        // the in-scope child must not be promoted to a root.
        $child = Unit::firstWhere('parent_id', $this->unit->id);

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/org-chart/expandable', $token);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [['id', 'name', 'parent_id', 'personnel_count', 'has_children', 'level']],
                'meta' => ['initial_limit'],
            ]);

        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertCount(1, $response->json('data'));
        $this->assertContains($this->unit->id, $ids);
        $this->assertNotContains($child->id, $ids);

        foreach ($response->json('data') as $row) {
            $this->assertSame(1, $row['level']);
            $this->assertTrue(
                $row['parent_id'] === null || ! in_array($row['parent_id'], [$this->unit->id, $child->id], true),
                'Every expandable row must be a scope-root.'
            );
        }
    }

    public function test_org_chart_expandable_keeps_a_root_whose_parent_is_out_of_scope(): void
    {
        // #1793: the scope-roots predicate has two clauses. A bare
        // `whereNull('parent_id')` would drop this legitimate root, whose parent
        // simply sits outside the caller's scope.
        $outsideParent = Unit::create(['name' => 'والد خارج از دسترس']);
        $child = Unit::create(['name' => 'فرزند در دسترس', 'parent_id' => $outsideParent->id]);
        // An in-scope descendant: pre-fix every accessible unit was a root, so
        // this row exposed the bug; a naive whereNull-only fix would drop the
        // child itself. Only the two-clause predicate emits exactly the child.
        Unit::create(['name' => 'نوه در دسترس', 'parent_id' => $child->id]);

        // scope = subtree(child) → parent is out of scope, child must be a root.
        $this->user->units()->attach($child->id, ['role' => 'staff', 'is_primary' => false]);
        Session::put('current_unit_id', $child->id);

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/org-chart/expandable', $token);

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $row = collect($response->json('data'))->firstWhere('id', $child->id);
        $this->assertNotNull($row, 'A child whose parent is out of scope must still be a root.');
        $this->assertSame($outsideParent->id, $row['parent_id']);
        $this->assertSame(1, $row['level']);
    }

    public function test_org_chart_expandable_initial_limit_counts_roots(): void
    {
        // #1793: `initial_limit` must count roots, not every accessible unit.
        // With current_unit_id set the scope is one subtree with exactly one
        // root, so base units must come from user_units to get several roots.
        $rootIds = [$this->unit->id];
        foreach (['ریشه ۱', 'ریشه ۲', 'ریشه ۳'] as $name) {
            $extra = Unit::create(['name' => $name]);
            $this->user->units()->attach($extra->id, ['role' => 'staff', 'is_primary' => false]);
            $rootIds[] = $extra->id;
        }
        Session::forget('current_unit_id');

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/org-chart/expandable?initial_limit=2', $token);

        $response->assertStatus(200);
        $this->assertCount(2, $response->json('data'));
        $this->assertSame(2, $response->json('meta.initial_limit'));
        foreach ($response->json('data') as $row) {
            $this->assertContains($row['id'], $rootIds);
            $this->assertNull($row['parent_id']);
        }
    }

    public function test_org_chart_expandable_respects_initial_limit(): void
    {
        // #1793: the extra units must be reachable (attached to the user) or
        // they fall outside the scope and never compete for the limit. With
        // current_unit_id set the scope has one root, so forget it to expose
        // every attached unit as a base.
        foreach (['واحد ۲', 'واحد ۳', 'واحد ۴'] as $name) {
            $extra = Unit::create(['name' => $name]);
            $this->user->units()->attach($extra->id, ['role' => 'staff', 'is_primary' => false]);
        }
        Session::forget('current_unit_id');

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/org-chart/expandable?initial_limit=2', $token);

        $response->assertStatus(200);
        $this->assertCount(2, $response->json('data'));
        $this->assertEquals(2, $response->json('meta.initial_limit'));
    }

    public function test_org_chart_expandable_returns_has_children_flag(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/org-chart/expandable', $token);

        $response->assertStatus(200);
        // The parent unit should have has_children = true
        $parentUnit = collect($response->json('data'))->firstWhere('id', $this->unit->id);
        $this->assertTrue($parentUnit['has_children']);
    }

    public function test_org_chart_subtree_returns_children(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet("/api/hr/org-chart/subtree/{$this->unit->id}", $token);

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => [['id', 'name', 'children']]]);
        // Should have one child
        $this->assertCount(1, $response->json('data'));
    }

    /**
     * #2186: `{unitId}` was unconstrained, so `abc` died with a TypeError and
     * `12.5` / `1e3` were silently coerced to 12 / 1000 and served the wrong
     * unit. The route constraint now rejects all of them with a clean 404.
     */
    public function test_org_chart_subtree_rejects_invalid_unit_ids_with_404(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);

        $this->apiGet('/api/hr/org-chart/subtree/abc', $token)->assertNotFound();
        $this->apiGet('/api/hr/org-chart/subtree/9999999999999999999', $token)->assertNotFound();
        // API audit: an out-of-scope read now also answers 404 instead of 403,
        // so a caller cannot distinguish "exists but forbidden" from "missing".
        // The route constraint still answers the non-numeric cases itself.
        $this->apiGet('/api/hr/org-chart/subtree/999999', $token)->assertNotFound();
        $this->apiGet('/api/hr/org-chart/subtree/12.5', $token)->assertNotFound();
        $this->apiGet('/api/hr/org-chart/subtree/1e3', $token)->assertNotFound();
    }

    public function test_org_chart_subtree_scoped_to_org(): void
    {
        $otherUnit = Unit::create(['name' => 'Out of scope']);

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet("/api/hr/org-chart/subtree/{$otherUnit->id}", $token);

        // API audit: out-of-scope reads answer 404, not 403.
        $response->assertNotFound();
    }

    // === Issue #1022: loadSubtree() builds children in a single pass ===

    public function test_org_chart_subtree_emits_each_unit_once_with_exact_children(): void
    {
        // #1022: `loadSubtree()` re-filtered the whole collection once per visited
        // node (O(n^2)); it now accumulates a `childrenByParent` map in one pass,
        // like `orgChart()` 80 lines above. Emit-once is the invariant that breaks
        // *silently* if a rewrite ever writes to `$unit->children` — that is the
        // real hasMany relation, and #933 duplicated every subtree multiplicatively.
        $child = Unit::firstWhere('parent_id', $this->unit->id);
        Unit::create(['name' => 'خانه بهداشت ۲', 'parent_id' => $this->unit->id]);
        Unit::create(['name' => 'خانه بهداشت ۳', 'parent_id' => $this->unit->id]);
        Unit::create(['name' => 'پایگاه', 'parent_id' => $child->id]);

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet("/api/hr/org-chart/subtree/{$this->unit->id}", $token);

        $response->assertStatus(200);
        $nodes = $response->json('data');

        // Exactly three direct children; the nested one carries one grandchild.
        $this->assertCount(3, $nodes);
        $this->assertCount(3, collect($nodes)->pluck('id')->all());
        $nested = collect($nodes)->firstWhere('id', $child->id);
        $this->assertCount(1, $nested['children']);

        $flatten = function (array $nodes) use (&$flatten): array {
            $ids = [];
            foreach ($nodes as $node) {
                $ids[] = $node['id'];
                $ids = array_merge($ids, $flatten($node['children']));
            }

            return $ids;
        };

        $ids = $flatten($nodes);

        // The payload is the root's descendants (the root itself is excluded),
        // each emitted exactly once.
        $this->assertSame(Unit::count() - 1, count($ids));
        $this->assertSame(count($ids), count(array_unique($ids)));
    }

    public function test_org_chart_subtree_response_shape_is_preserved(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet("/api/hr/org-chart/subtree/{$this->unit->id}", $token);

        $response->assertStatus(200);

        // A key dropped by this refactor breaks the HR UI silently.
        $this->assertSame(
            ['id', 'name', 'parent_id', 'unit_type', 'personnel_count', 'has_children', 'children'],
            array_keys($response->json('data.0'))
        );
    }

    public function test_org_chart_subtree_marks_leaf_children(): void
    {
        $leaf = Unit::create(['name' => 'خانه بهداشت برگ', 'parent_id' => $this->unit->id]);

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet("/api/hr/org-chart/subtree/{$this->unit->id}", $token);

        $response->assertStatus(200);

        $leafNode = collect($response->json('data'))->firstWhere('id', $leaf->id);

        $this->assertNotNull($leafNode);
        $this->assertFalse($leafNode['has_children']);
        $this->assertSame([], $leafNode['children']);
    }

    public function test_org_chart_subtree_terminates_on_a_two_node_cycle(): void
    {
        // #1350: the requested unit sits in an A<->B cycle. The subtree starts
        // from A's children, so B formats, then A would format again forever.
        // The guard seeds the requested unit as visited: B is emitted once,
        // with the back edge cut, so it has no children left.
        $a = Unit::create(['name' => 'الف', 'parent_id' => $this->unit->id]);
        $b = Unit::create(['name' => 'ب', 'parent_id' => $a->id]);
        $a->update(['parent_id' => $b->id]);

        // The requested unit must be in scope: closing the cycle severs the
        // root link, so the session unit becomes A itself.
        $this->user->units()->attach($a->id, ['role' => 'staff', 'is_primary' => false]);
        Session::put('current_unit_id', $a->id);

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet("/api/hr/org-chart/subtree/{$a->id}", $token);

        $response->assertStatus(200);

        $nodes = $response->json('data');
        $this->assertCount(1, $nodes);
        $this->assertSame($b->id, $nodes[0]['id']);
        $this->assertFalse($nodes[0]['has_children']);
        $this->assertSame([], $nodes[0]['children']);
    }

    public function test_org_chart_subtree_terminates_on_a_self_parent(): void
    {
        // #1350: a unit whose parent is itself is its own child. The subtree
        // CTE returns it (the seed row is unfiltered), and $format would call
        // itself forever. The requested unit is seeded as visited, so the
        // result is empty.
        $s = Unit::create(['name' => 'خودارجاع']);
        $s->update(['parent_id' => $s->id]);

        $this->user->units()->attach($s->id, ['role' => 'staff', 'is_primary' => false]);
        Session::put('current_unit_id', $s->id);

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet("/api/hr/org-chart/subtree/{$s->id}", $token);

        $response->assertStatus(200);
        $this->assertSame([], $response->json('data'));
    }

    public function test_org_chart_subtree_terminates_on_a_reachable_cycle(): void
    {
        // #1350: the requested unit sits in a three-node cycle (A -> B -> C
        // -> A), so the guard is exercised through two levels of depth: B
        // formats, C formats, and the back edge to A is cut at C, which
        // keeps no children and reports has_children false — the field's
        // meaning is computed from the final children list.
        $a = Unit::create(['name' => 'الف']);
        $b = Unit::create(['name' => 'ب', 'parent_id' => $a->id]);
        $c = Unit::create(['name' => 'ج', 'parent_id' => $b->id]);
        $a->update(['parent_id' => $c->id]);

        $this->user->units()->attach($a->id, ['role' => 'staff', 'is_primary' => false]);
        Session::put('current_unit_id', $a->id);

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet("/api/hr/org-chart/subtree/{$a->id}", $token);

        $response->assertStatus(200);

        $nodes = $response->json('data');

        $flatten = function (array $nodes) use (&$flatten): array {
            $ids = [];
            foreach ($nodes as $node) {
                $ids[] = $node['id'];
                $ids = array_merge($ids, $flatten($node['children']));
            }

            return $ids;
        };

        $ids = $flatten($nodes);
        $this->assertSame([$b->id, $c->id], $ids);

        $bNode = collect($nodes)->firstWhere('id', $b->id);
        $this->assertNotNull($bNode);
        $cNode = collect($bNode['children'])->firstWhere('id', $c->id);
        $this->assertNotNull($cNode);
        $this->assertFalse($cNode['has_children']);
        $this->assertSame([], $cNode['children']);
    }

    public function test_org_chart_subtree_child_of_out_of_scope_parent_is_not_a_key(): void
    {
        // #1022: the `$byId->has($unit->parent_id)` guard keeps a subtree root
        // whose parent sits OUTSIDE `accessibleIds` from becoming a key — while
        // its own subtree still comes back. The session unit IS the subtree root
        // here, so its out-of-scope parent is exactly what the guard rejects.
        $outOfScopeParent = Unit::create(['name' => 'والد خارج از دامنه']);
        $root = Unit::create(['name' => 'ریشهٔ در دسترس', 'parent_id' => $outOfScopeParent->id]);
        $child = Unit::create(['name' => 'فرزند ریشه', 'parent_id' => $root->id]);

        $this->user->units()->attach($root->id, ['role' => 'staff', 'is_primary' => false]);
        Session::put('current_unit_id', $root->id);

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet("/api/hr/org-chart/subtree/{$root->id}", $token);

        $response->assertStatus(200);

        $ids = collect($response->json('data'))->pluck('id')->all();

        // The root's own subtree survives (it is not dropped) ...
        $this->assertSame([$child->id], $ids);
        // ... but the root is not emitted as a child of its out-of-scope parent.
        $this->assertNotContains($root->id, $ids);
    }

    public function test_org_chart_subtree_fails_closed_without_units(): void
    {
        // #1022: an empty accessible set must never fall through to the whole
        // tree. `loadSubtree()` rejects the request before the cache closure runs.
        Session::forget('current_unit_id');

        // `users.n_code` has an FK to `persons`; the person carries no unit, so
        // the account resolves to an empty scope (no session unit, no user unit).
        $nCode = (string) fake()->unique()->numerify('##########');
        Person::factory()->create([
            'n_code' => $nCode,
            'u_id' => null,
            'status' => 'active',
        ]);

        $outsider = User::create([
            'n_code' => $nCode,
            'password' => Hash::make('password'),
        ]);
        $outsider->givePermissionTo('view_hr_dashboard');

        $token = $this->createApiToken($outsider, ['hr:read']);
        $response = $this->apiGet("/api/hr/org-chart/subtree/{$this->unit->id}", $token);

        // API audit: out-of-scope reads answer 404, not 403; #2287: generic body.
        $response->assertStatus(404)
            ->assertExactJson(['message' => 'Not Found']);
    }

    // === Issue #444: HR Analytics ===

    public function test_headcount_trend_returns_monthly_data(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/analytics/headcount-trend', $token);

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => [['month', 'count']]]);
    }

    public function test_vacancy_trend_returns_monthly_data(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/analytics/vacancy-trend', $token);

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => [['month', 'count']]]);
    }

    public function test_staffing_ratio_returns_aggregations(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/analytics/staffing-ratio', $token);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => ['by_unit_type', 'by_semat'],
            ]);
    }

    public function test_analytics_unauthenticated_gets_401(): void
    {
        $response = $this->getJson('/api/hr/analytics/headcount-trend');
        $response->assertStatus(401);
    }

    // === Issue #952: trends are cumulative stocks over a materialised window ===

    /**
     * Back-date the seeded person so the hire sits two months in the past.
     *
     * `created_at` is not fillable, so a plain `create()`/`update()` would
     * silently drop it — `forceFill()` is the only way to place the hire.
     */
    private function backdateHireToTwoMonthsAgo(): void
    {
        Person::firstOrFail()->forceFill([
            'created_at' => now()->startOfMonth()->subMonths(2),
        ])->saveQuietly();
    }

    /**
     * Seed an extra in-scope person whose hire sits two months in the past.
     */
    private function createHireTwoMonthsAgo(): Person
    {
        $person = Person::factory()->create([
            'u_id' => $this->unit->id,
            'status' => 'active',
        ]);
        $person->forceFill([
            'created_at' => now()->startOfMonth()->subMonths(2),
        ])->saveQuietly();

        return $person;
    }

    /**
     * Expected `YYYY-MM` labels for a window of $months buckets ending with
     * the current month, oldest first.
     *
     * @return array<int, string>
     */
    private function expectedMonthLabels(int $months): array
    {
        $labels = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $labels[] = now()->startOfMonth()->subMonths($i)->format('Y-m');
        }

        return $labels;
    }

    public function test_headcount_trend_is_a_cumulative_stock_over_a_full_window(): void
    {
        $this->backdateHireToTwoMonthsAgo();
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/analytics/headcount-trend', $token);

        $response->assertStatus(200);
        $data = $response->json('data');

        // months=12 yields exactly 12 buckets — the old GROUP BY returned only
        // the months that contained a hire (here: a single bucket).
        $this->assertCount(12, $data);
        $this->assertSame($this->expectedMonthLabels(12), array_column($data, 'month'));

        // Hired two months ago: nine empty months, then the hire month and the
        // two months after it all report the headcount as 1.
        $this->assertSame(
            [0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 1],
            array_column($data, 'count')
        );
    }

    public function test_headcount_trend_months_param_sets_exact_bucket_count(): void
    {
        $this->backdateHireToTwoMonthsAgo();
        $token = $this->createApiToken($this->user, ['hr:read']);

        $response = $this->apiGet('/api/hr/analytics/headcount-trend?months=3', $token);

        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertCount(3, $data);
        $this->assertSame($this->expectedMonthLabels(3), array_column($data, 'month'));
        $this->assertSame([1, 1, 1], array_column($data, 'count'));

        $single = $this->apiGet('/api/hr/analytics/headcount-trend?months=1', $token);
        $single->assertStatus(200);
        $this->assertCount(1, $single->json('data'));
        $this->assertSame($this->expectedMonthLabels(1), array_column($single->json('data'), 'month'));

        // #1180: the hire sits two months back, i.e. outside the one-month
        // window, so it can only be counted through the pre-window baseline.
        // The old assertion stopped at the bucket count and could not see it.
        $this->assertSame([1], array_column($single->json('data'), 'count'));
    }

    public function test_headcount_trend_includes_hires_older_than_the_window(): void
    {
        // Expert proof for #1180: one hire 24 months back and two 2 months
        // back. A window-only cumulative sum starts at zero and drops the
        // 24-months-ago hire from every bucket.
        Person::firstOrFail()->forceFill([
            'created_at' => now()->startOfMonth()->subMonths(24),
        ])->saveQuietly();

        $this->createHireTwoMonthsAgo();
        $this->createHireTwoMonthsAgo();

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/analytics/headcount-trend', $token);

        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertCount(12, $data);
        $this->assertSame($this->expectedMonthLabels(12), array_column($data, 'month'));
        $this->assertSame(
            [1, 1, 1, 1, 1, 1, 1, 1, 1, 3, 3, 3],
            array_column($data, 'count')
        );

        $single = $this->apiGet('/api/hr/analytics/headcount-trend?months=1', $token);
        $single->assertStatus(200);
        $this->assertSame([3], array_column($single->json('data'), 'count'));
    }

    public function test_headcount_trend_ignores_null_created_at(): void
    {
        // `created_at` is nullable; a person without it can never be placed in
        // a bucket, so it must stay out of every count.
        Person::firstOrFail()->forceFill(['created_at' => null])->saveQuietly();
        $this->createHireTwoMonthsAgo();

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/analytics/headcount-trend', $token);

        $response->assertStatus(200);
        $this->assertSame(
            [0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 1],
            array_column($response->json('data'), 'count')
        );
    }

    public function test_headcount_trend_counts_a_hire_in_the_current_month(): void
    {
        Person::firstOrFail()->forceFill([
            'created_at' => now()->startOfMonth(),
        ])->saveQuietly();

        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/analytics/headcount-trend', $token);

        $response->assertStatus(200);
        // The current month is inclusive: first counted in its own bucket, not
        // the one after it.
        $this->assertSame(
            [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 1],
            array_column($response->json('data'), 'count')
        );

        $single = $this->apiGet('/api/hr/analytics/headcount-trend?months=1', $token);
        $this->assertSame([1], array_column($single->json('data'), 'count'));
    }

    public function test_headcount_trend_rejects_out_of_range_months(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);

        $this->apiGet('/api/hr/analytics/headcount-trend?months=0', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['months']);

        $this->apiGet('/api/hr/analytics/headcount-trend?months=-6', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['months']);

        $this->apiGet('/api/hr/analytics/headcount-trend?months=25', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['months']);
    }

    public function test_vacancy_trend_counts_staffed_units_as_a_stock(): void
    {
        $this->backdateHireToTwoMonthsAgo();
        $token = $this->createApiToken($this->user, ['hr:read']);
        $response = $this->apiGet('/api/hr/analytics/vacancy-trend', $token);

        $response->assertStatus(200);
        $data = $response->json('data');

        $this->assertCount(12, $data);
        $this->assertSame($this->expectedMonthLabels(12), array_column($data, 'month'));

        // Two units in scope, one staffed two months ago: vacant is 2 before
        // the hire month and 1 from the hire month on. The old query joined
        // hires on month equality, so every month after the hire reported the
        // whole organisation (2) as vacant.
        $this->assertSame(
            [2, 2, 2, 2, 2, 2, 2, 2, 2, 1, 1, 1],
            array_column($data, 'count')
        );
    }

    public function test_vacancy_trend_rejects_out_of_range_months(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);

        $this->apiGet('/api/hr/analytics/vacancy-trend?months=0', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['months']);

        $this->apiGet('/api/hr/analytics/vacancy-trend?months=-6', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['months']);
    }

    public function test_non_numeric_months_falls_back_to_the_default_window(): void
    {
        $token = $this->createApiToken($this->user, ['hr:read']);

        $response = $this->apiGet('/api/hr/analytics/headcount-trend?months=abc', $token);

        // Junk input renders the default window, exactly like `?days=abc`
        // does under `ReportDays` — it must not error and must not collapse
        // to a single bucket.
        $response->assertStatus(200);
        $this->assertCount(12, $response->json('data'));
    }

    /**
     * Read the value of one query-string key from a pagination URL.
     */
    private function queryValue(?string $url, string $key): ?string
    {
        if ($url === null) {
            return null;
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return isset($query[$key]) ? (string) $query[$key] : null;
    }
}
