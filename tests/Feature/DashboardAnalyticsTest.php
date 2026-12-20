<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2417 — the main /dashboard gains two analytics sections:
 *
 * - «منابع انسانی», strictly for `view_hr_dashboard` holders. The gate is not
 *   cosmetic: a non-holder gets no HR query, no HR value in the Livewire
 *   snapshot and no `hr` key in the chart JSON at all.
 * - «ساختار سازمانی», unit-level counts only, scoped like every other
 *   dashboard aggregate.
 *
 * Both read `AccessService::accessibleUnitIds()`. The two-scope test proves the
 * cache entry is keyed by the scope SET, not the user or the request order.
 */
class DashboardAnalyticsTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // #2411: the presentation edition is the target surface — prove the
        // disabled state explicitly instead of leaning on config defaults.
        config(['features.tickets' => false, 'features.zabbix' => false]);

        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    /**
     * Parse the inert analytics payload the Blade section renders for
     * dashboard-charts.js.
     *
     * @return array<string, mixed>
     */
    private function analyticsPayload(string $html): array
    {
        $this->assertSame(1, preg_match(
            '/id="dashboard-analytics-data"[^>]*>(.*?)<\/script>/s',
            $html,
            $matches,
        ), 'the analytics JSON block must be rendered inside the component root');

        $decoded = json_decode($matches[1], true);

        $this->assertIsArray($decoded, 'the analytics block must hold valid JSON');

        return $decoded;
    }

    private function unitType(string $name): int
    {
        return (int) DB::table('unit_types')->insertGetId([
            'name' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * A user whose only membership is `$unit`. The account's backing Person is
     * parked in a throwaway unit outside every scope, so a test's in-scope
     * headcount is exactly what it built.
     *
     * @param  array<string>  $permissions
     */
    private function memberOf(Unit $unit, array $permissions = []): User
    {
        $dump = Unit::query()->where('name', '__out_of_scope__')->first()
            ?? Unit::factory()->create(['name' => '__out_of_scope__']);

        $person = Person::factory()->create(['u_id' => $dump->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        return $user;
    }

    public function test_hr_holder_sees_scoped_hr_and_organization_aggregates(): void
    {
        $hospital = $this->unitType('بیمارستان');
        $healthCenter = $this->unitType('مرکز بهداشت');

        $root = Unit::factory()->create(['name' => 'ستاد', 'unit_type_id' => $hospital]);
        $child = Unit::factory()->create([
            'name' => 'مرکز الف',
            'unit_type_id' => $healthCenter,
            'parent_id' => $root->id,
        ]);

        $user = $this->memberOf($root, ['view_hr_dashboard']);

        $estekhdam = (int) DB::table('estekhdams')->insertGetId([
            'name' => 'پیمانی', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $semat = (int) DB::table('semats')->insertGetId([
            'name' => 'کارشناس', 'created_at' => now(), 'updated_at' => now(),
        ]);

        Person::factory()->create([
            'u_id' => $root->id, 'status' => 'retired', 'e_id' => $estekhdam, 's_id' => $semat,
        ]);
        Person::factory()->create([
            'u_id' => $child->id, 'status' => 'active', 'e_id' => $estekhdam, 's_id' => $semat,
        ]);
        Person::factory()->create(['u_id' => $child->id, 'status' => 'inactive']);

        $this->actingAs($user);
        Session::put('current_unit_id', $root->id);

        $html = Livewire::test('dashboard')->assertOk()->html();

        $this->assertStringContainsString('منابع انسانی', $html);
        $this->assertStringContainsString('ساختار سازمانی', $html);

        $payload = $this->analyticsPayload($html);
        $this->assertArrayHasKey('hr', $payload);

        $hr = $payload['hr'];
        // Three in-scope persons: the retired one plus two in the child unit.
        // The account's own Person is parked outside the scope by memberOf().
        $this->assertSame(3, $hr['total']);
        $this->assertSame(1, $hr['active']);
        $this->assertSame(1, $hr['retired']);

        $statuses = collect($hr['byStatus'])->keyBy('key');
        $this->assertSame(1, $statuses['active']['total']);
        $this->assertSame(1, $statuses['inactive']['total']);
        $this->assertSame(1, $statuses['retired']['total']);

        $byUnit = collect($hr['byUnit'])->keyBy('name');
        $this->assertSame(1, $byUnit['ستاد']['total']);
        $this->assertSame(2, $byUnit['مرکز الف']['total']);

        $bySemat = collect($hr['bySemat'])->keyBy('name');
        $this->assertSame(2, $bySemat['کارشناس']['total']);

        $byEstekhdam = collect($hr['byEstekhdam'])->keyBy('name');
        $this->assertSame(2, $byEstekhdam['پیمانی']['total']);

        // Both units in scope hold personnel.
        $this->assertSame(2, $hr['unitsWithPersonnel']);
        $this->assertSame(0, $hr['unitsWithoutPersonnel']);
        $this->assertSame(100, $hr['coveragePercent']);

        // Real UnitType names from the relation — no invented hierarchy.
        $org = $payload['org'];
        $this->assertSame(2, $org['total']);
        $byType = collect($org['byType'])->keyBy('name');
        $this->assertSame(1, $byType['بیمارستان']['total']);
        $this->assertSame(1, $byType['مرکز بهداشت']['total']);
    }

    public function test_user_without_hr_permission_receives_no_hr_payload_at_all(): void
    {
        $unit = Unit::factory()->create(['name' => 'ستاد']);
        // Same scope, two permission levels: warm the HR cache as a holder
        // first, so a permission-blind cache would hand the aggregates to the
        // non-holder below.
        $hrHolder = $this->memberOf($unit, ['view_hr_dashboard']);
        $user = $this->memberOf($unit);

        $this->actingAs($hrHolder);
        Session::put('current_unit_id', $unit->id);
        Livewire::test('dashboard')->assertOk();

        $this->actingAs($user);
        Session::put('current_unit_id', $unit->id);

        $component = Livewire::test('dashboard')->assertOk();
        $html = $component->html();

        // DOM absence is not the contract — the payload must be absent too.
        $this->assertStringNotContainsString('منابع انسانی', $html);
        $this->assertStringNotContainsString('dashboardHrStatusChart', $html);
        $this->assertStringNotContainsString('"byStatus"', $html);

        $payload = $this->analyticsPayload($html);
        $this->assertArrayNotHasKey('hr', $payload);

        // The computed property itself is fail-closed (no query, empty array).
        $this->assertSame([], $component->instance()->getHrSummaryProperty());

        // Organization data stays available — unit level only.
        $this->assertSame(1, $payload['org']['total']);
        $this->assertSame('بدون نوع', $payload['org']['byType'][0]['name']);
        $this->assertSame(1, $payload['org']['byType'][0]['total']);
    }

    public function test_aggregates_are_computed_from_the_callers_scope_only(): void
    {
        $rootA = Unit::factory()->create(['name' => 'استان الف']);
        $rootB = Unit::factory()->create(['name' => 'استان ب']);

        $userA = $this->memberOf($rootA, ['view_hr_dashboard']);
        $userB = $this->memberOf($rootB, ['view_hr_dashboard']);

        Person::factory()->count(2)->create(['u_id' => $rootA->id]);
        Person::factory()->create(['u_id' => $rootB->id]);

        // Warm the cache for scope A first, then read scope B in the same
        // process: a scope-blind key would hand B the counts of A.
        $this->actingAs($userA);
        Session::put('current_unit_id', $rootA->id);
        $payloadA = $this->analyticsPayload(Livewire::test('dashboard')->html());

        $this->assertSame(2, $payloadA['hr']['total']);
        $this->assertSame(1, $payloadA['org']['total']);
        $this->assertSame(['استان الف'], array_column($payloadA['hr']['byUnit'], 'name'));

        $this->actingAs($userB);
        Session::put('current_unit_id', $rootB->id);
        $payloadB = $this->analyticsPayload(Livewire::test('dashboard')->html());

        $this->assertSame(1, $payloadB['hr']['total']);
        $this->assertSame(1, $payloadB['org']['total']);
        $this->assertSame(['استان ب'], array_column($payloadB['hr']['byUnit'], 'name'));
        $this->assertNotContains('استان الف', array_column($payloadB['hr']['byUnit'], 'name'));
    }

    public function test_unit_counts_follow_the_real_unit_type_relation(): void
    {
        $hospital = $this->unitType('بیمارستان');
        $network = $this->unitType('شبکه بهداشت');

        $root = Unit::factory()->create(['name' => 'ستاد', 'unit_type_id' => $hospital]);
        Unit::factory()->create(['name' => 'شبکه الف', 'unit_type_id' => $network, 'parent_id' => $root->id]);
        Unit::factory()->create(['name' => 'شبکه ب', 'unit_type_id' => $network, 'parent_id' => $root->id]);
        Unit::factory()->create(['name' => 'واحد بی‌نوع', 'unit_type_id' => null, 'parent_id' => $root->id]);

        $user = $this->memberOf($root);
        $this->actingAs($user);
        Session::put('current_unit_id', $root->id);

        $payload = $this->analyticsPayload(Livewire::test('dashboard')->html());

        $byType = collect($payload['org']['byType'])->keyBy('name');

        $this->assertSame(4, $payload['org']['total']);
        $this->assertSame(1, $byType['بیمارستان']['total']);
        $this->assertSame(2, $byType['شبکه بهداشت']['total']);
        // A null FK is a real state, bucketed — not an invented level.
        $this->assertSame(1, $byType['بدون نوع']['total']);
        $this->assertSame(4, $payload['org']['active']);
        $this->assertSame(0, $payload['org']['inactive']);
    }

    public function test_empty_scope_and_zero_personnel_render_clear_empty_states(): void
    {
        // A unit exists (the user factory needs one) but the account holds no
        // membership: `accessibleUnitIds()` is [] — in scope of nothing.
        Unit::factory()->create(['name' => 'خارج از دسترسی']);
        $outsider = User::factory()->create();

        $this->actingAs($outsider);

        $html = Livewire::test('dashboard')->assertOk()->html();
        $payload = $this->analyticsPayload($html);

        $this->assertSame(0, $payload['org']['total']);
        $this->assertSame([], $payload['org']['byType']);
        $this->assertStringContainsString('واحدی در محدوده دسترسی شما ثبت نشده است', $html);
        $this->assertStringNotContainsString('dashboardOrgTypeChart', $html);
        // No HR permission either — nothing HR-shaped may be shipped.
        $this->assertArrayNotHasKey('hr', $payload);
        $this->assertStringNotContainsString('منابع انسانی', $html);
    }

    public function test_hr_holder_with_an_empty_hr_scope_gets_a_message_not_empty_charts(): void
    {
        $unit = Unit::factory()->create(['name' => 'ستاد']);
        $user = $this->memberOf($unit, ['view_hr_dashboard']);
        // The user factory's person sits in the throwaway unit, so the
        // in-scope unit really has zero personnel.

        $this->actingAs($user);
        Session::put('current_unit_id', $unit->id);

        $html = Livewire::test('dashboard')->assertOk()->html();
        $payload = $this->analyticsPayload($html);

        $this->assertSame(0, $payload['hr']['total']);
        $this->assertSame(1, $payload['org']['total']);
        $this->assertSame(1, $payload['hr']['unitsWithoutPersonnel']);
        $this->assertSame(0, $payload['hr']['coveragePercent']);

        $this->assertStringContainsString('در محدوده دسترسی شما پرسنلی ثبت نشده است', $html);
        $this->assertStringNotContainsString('dashboardHrStatusChart', $html);
        $this->assertStringContainsString('dashboardOrgTypeChart', $html);
    }

    public function test_chart_payload_carries_no_person_identifiers(): void
    {
        $unit = Unit::factory()->create(['name' => 'ستاد']);
        $user = $this->memberOf($unit, ['view_hr_dashboard']);

        Person::factory()->create([
            'n_code' => '9988776655',
            'f_name' => 'نام‌یکتا',
            'l_name' => 'خانوادگی',
            'u_id' => $unit->id,
        ]);

        $this->actingAs($user);
        Session::put('current_unit_id', $unit->id);

        $html = Livewire::test('dashboard')->assertOk()->html();
        $json = json_encode($this->analyticsPayload($html), JSON_UNESCAPED_UNICODE);

        foreach (['9988776655', 'نام‌یکتا', 'خانوادگی'] as $identifier) {
            $this->assertStringNotContainsString($identifier, (string) $json);
            $this->assertStringNotContainsString($identifier, $html);
        }
    }

    public function test_analytics_add_no_ticket_or_zabbix_query(): void
    {
        $unit = Unit::factory()->create(['name' => 'ستاد']);
        $user = $this->memberOf($unit, ['view_hr_dashboard']);

        $this->actingAs($user);
        Session::put('current_unit_id', $unit->id);

        /** @var array<int, string> $queries */
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        Livewire::test('dashboard')->assertOk();

        $this->assertNotEmpty($queries, 'the analytics sections must actually query');

        foreach ($queries as $sql) {
            $this->assertStringNotContainsString('tickets', $sql);
            $this->assertStringNotContainsString('zabbix', $sql);
        }
    }
}
