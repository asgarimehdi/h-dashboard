<?php

namespace Tests\Feature;

use App\Support\ApiAbilities;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * API audit: the permission → Sanctum ability contract is centralized in
 * App\Support\ApiAbilities, and OrgChart access is granted by
 * `manage_org_chart` without widening `/hr/stats`.
 */
class ApiAbilitiesTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    public function test_every_seeded_permission_is_mapped_or_explicitly_exempt(): void
    {
        $permissions = Permission::query()->pluck('name');

        $this->assertNotEmpty($permissions);

        foreach ($permissions as $permission) {
            $this->assertTrue(
                ApiAbilities::isClassified($permission),
                "Permission [{$permission}] has neither an ability mapping nor a documented exemption."
            );
        }
    }

    public function test_every_ability_required_by_a_route_is_issued_by_some_permission(): void
    {
        $routeAbilities = [];

        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (! is_string($middleware) || ! preg_match('/^abilit(?:y|ies):(.+)$/', $middleware, $matches)) {
                    continue;
                }

                foreach (explode(',', $matches[1]) as $ability) {
                    $routeAbilities[$ability] = true;
                }
            }
        }

        $issued = ApiAbilities::ALWAYS;

        foreach (ApiAbilities::MAP as $abilities) {
            $issued = array_merge($issued, $abilities);
        }

        $this->assertNotEmpty($routeAbilities);
        $this->assertSame(
            [],
            array_values(array_diff(array_keys($routeAbilities), array_unique($issued))),
            'An /api route requires an ability that no permission mapping issues.'
        );
    }

    public function test_manage_org_chart_issues_hr_read(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_org_chart']);

        $this->assertContains('hr:read', $user->getApiTokenAbilities());
    }

    public function test_view_hr_dashboard_issues_hr_read(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_hr_dashboard']);

        $this->assertContains('hr:read', $user->getApiTokenAbilities());
    }

    public function test_exempt_permissions_issue_only_the_unconditional_abilities(): void
    {
        foreach (array_keys(ApiAbilities::EXEMPTIONS) as $permission) {
            ['user' => $user] = $this->createUserWithUnit([$permission]);

            $this->assertEqualsCanonicalizing(
                ApiAbilities::ALWAYS,
                $user->getApiTokenAbilities(),
                "Exempt permission [{$permission}] unexpectedly issued an API ability."
            );
        }
    }

    public function test_manage_org_chart_alone_reaches_org_chart_but_not_the_hr_dashboard(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_org_chart']);
        $token = $this->createApiToken($user, $user->getApiTokenAbilities());

        $this->apiGet('/api/hr/org-chart', $token)->assertOk();
        $this->apiGet('/api/hr/org-chart/expandable', $token)->assertOk();
        $this->apiGet("/api/hr/org-chart/subtree/{$unit->id}", $token)->assertOk();

        // The dashboard surfaces stay behind `view_hr_dashboard`, even though
        // the token carries hr:read.
        $this->apiGet('/api/hr/stats', $token)->assertForbidden();
        $this->apiGet('/api/hr/vacancies', $token)->assertForbidden();
        $this->apiGet('/api/hr/personnel', $token)->assertForbidden();
        $this->apiGet('/api/hr/analytics/headcount-trend', $token)->assertForbidden();
        $this->apiGet('/api/hr/analytics/vacancy-trend', $token)->assertForbidden();
        $this->apiGet('/api/hr/analytics/staffing-ratio', $token)->assertForbidden();
    }

    public function test_view_hr_dashboard_still_reaches_org_chart_and_dashboard(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_hr_dashboard']);
        $token = $this->createApiToken($user, $user->getApiTokenAbilities());

        $this->apiGet('/api/hr/org-chart', $token)->assertOk();
        $this->apiGet('/api/hr/stats', $token)->assertOk();
    }

    public function test_both_hr_permissions_keep_org_chart_and_dashboard_access(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_org_chart', 'view_hr_dashboard']);
        $token = $this->createApiToken($user, $user->getApiTokenAbilities());

        $this->assertContains('hr:read', $user->getApiTokenAbilities());

        $this->apiGet('/api/hr/org-chart', $token)->assertOk();
        $this->apiGet('/api/hr/stats', $token)->assertOk();
    }

    public function test_org_chart_still_requires_the_hr_read_ability(): void
    {
        // Permission grant alone is not enough: the route also requires the
        // token ability, so a token minted without hr:read is rejected.
        ['user' => $user] = $this->createUserWithUnit(['manage_org_chart']);
        $token = $this->createApiToken($user, ApiAbilities::ALWAYS);

        $this->apiGet('/api/hr/org-chart', $token)->assertForbidden();
    }

    public function test_user_without_hr_permissions_gets_no_hr_ability(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $token = $this->createApiToken($user, $user->getApiTokenAbilities());

        $this->assertNotContains('hr:read', $user->getApiTokenAbilities());
        $this->apiGet('/api/hr/org-chart', $token)->assertForbidden();
        $this->apiGet('/api/hr/stats', $token)->assertForbidden();
    }

    public function test_hr_read_is_issued_only_once_even_with_both_permissions(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_org_chart', 'view_hr_dashboard']);

        $abilities = $user->getApiTokenAbilities();

        $this->assertSame(1, count(array_keys($abilities, 'hr:read', true)));
        $this->assertSame(count($abilities), count(array_unique($abilities)));
    }

    public function test_mapped_permission_set_matches_the_seeded_permissions(): void
    {
        $classified = array_merge(ApiAbilities::mappedPermissions(), ApiAbilities::exemptPermissions());
        $seeded = Permission::query()->pluck('name')->all();

        sort($classified);
        sort($seeded);

        $this->assertSame($seeded, $classified, 'ApiAbilities must classify every seeded permission exactly once.');
    }
}
