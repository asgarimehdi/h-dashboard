<?php

namespace Tests\Feature;

use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\TestCase;

/**
 * Route-wide API authorization regression guard.
 *
 * This file pins the *middleware contract* of every route registered under the
 * `api/` prefix, independently of route registration order. It is the
 * route-level backstop for the behavioural API suites (`ApiAbilityTest`,
 * `ApiRateLimitTest`, `ApiLoginTest`, ...): a new route that forgets
 * `auth:sanctum`, `throttle:api-user`, its Sanctum ability, or its Spatie
 * permission gate fails here even when no controller test happens to exercise
 * it.
 *
 * The matrix is intentionally explicit. Every route is listed by
 * `METHOD uri`; GET routes are registered by Laravel as `GET|HEAD`, and `HEAD`
 * is stripped so the signature matches how the route is declared. Adding or
 * removing an API route without updating the matrix is a failure, not a silent
 * skip.
 */
#[CoversNothing]
class ApiRouteAuthorizationTest extends TestCase
{
    /**
     * The only public API route. It is also the endpoint that mints the bearer
     * token every other route uses (see docs/agents/api-auth.md).
     *
     * @var array<string, string>
     */
    private const PUBLIC_ROUTES = [
        'POST api/login' => 'throttle:api-login',
    ];

    /**
     * Self-scoped routes that deliberately carry no Sanctum ability: each acts
     * on the caller, never on a resource. This is the complete allowlist, keyed
     * by route name so the names are part of the contract too. Any other
     * ability-less authenticated route fails the test.
     *
     * @var array<string, string>
     */
    private const SELF_SCOPED_ROUTES = [
        'api.user' => 'GET api/user',
        'api.me' => 'GET api/me',
        'api.logout' => 'POST api/logout',
        'api.token.refresh' => 'POST api/token/refresh',
    ];

    /**
     * The four notification endpoints are the audited exception to "every
     * ability-gated route also has a Spatie permission gate": they are scoped
     * to the authenticated user in the controller instead of on a coarse
     * permission. Do not extend this list without the same audit.
     *
     * @var list<string>
     */
    private const NOTIFICATION_ABILITY_ONLY_ROUTES = [
        'GET api/notifications',
        'GET api/notifications/unread-count',
        'POST api/notifications/{id}/read',
        'POST api/notifications/read-all',
    ];

    /**
     * Explicit contract for every route served under `api/`.
     *
     * signature => [explicit route name (null when unnamed), ability middleware,
     *               Spatie permission middleware]
     *
     * Ability middleware is `ability:` (ANY) or `abilities:` (ALL), exactly as
     * registered. `generated::*` names are normalised to null: they are random
     * and frozen only by the route cache, so they are not a contract.
     *
     * @var array<string, array{0: string|null, 1: list<string>, 2: list<string>}>
     */
    private const EXPECTED_ROUTES = [
        'GET api/gis/clusters' => ['api.gis.clusters', ['ability:gis:read'], ['role_or_permission:map|bw']],
        'GET api/gis/disease-map' => ['api.gis.disease-map', ['ability:gis:read'], ['role_or_permission:map|bw']],
        'GET api/gis/disease-stats' => ['api.gis.disease-stats', ['ability:gis:read'], ['role_or_permission:map|bw']],
        'GET api/gis/diseases' => ['api.gis.diseases', ['ability:gis:read'], ['role_or_permission:map|bw']],
        'GET api/gis/hardware' => ['api.gis.hardware', ['ability:gis:read'], ['role_or_permission:map|bw', 'role_or_permission:manage_hardware']],
        'GET api/gis/stats' => ['api.gis.stats', ['ability:gis:read'], ['role_or_permission:map|bw']],
        'GET api/gis/tickets' => ['api.gis.tickets', ['ability:gis:read'], ['role_or_permission:map|bw', 'role_or_permission:view_assigned_tickets|view_all_tickets']],
        'GET api/gis/units' => ['api.gis.units', ['ability:gis:read'], ['role_or_permission:map|bw']],
        'POST api/hardware/audits/{audit}/restore-record' => [null, ['ability:hardware:read', 'abilities:hardware:write'], ['role_or_permission:manage_hardware']],
        'POST api/hardware/bulk-delete' => [null, ['ability:hardware:read', 'abilities:hardware:write'], ['role_or_permission:manage_hardware']],
        'POST api/hardware/bulk-mark' => [null, ['ability:hardware:read', 'abilities:hardware:write'], ['role_or_permission:manage_hardware']],
        'GET api/hardware/stats' => [null, ['ability:hardware:read'], ['role_or_permission:manage_hardware']],
        'GET api/hardware/{hardware}/audits/export' => [null, ['ability:hardware:read'], ['role_or_permission:manage_hardware']],
        'POST api/hardware/{hardware}/audits/{audit}/rollback' => [null, ['ability:hardware:read', 'abilities:hardware:write'], ['role_or_permission:manage_hardware']],
        'GET api/hardware/{hardware}/audits/{audit}' => [null, ['ability:hardware:read'], ['role_or_permission:manage_hardware']],
        'GET api/hardware/{hardware}/audits' => [null, ['ability:hardware:read'], ['role_or_permission:manage_hardware']],
        'DELETE api/hardware/{hardware}' => [null, ['ability:hardware:read', 'abilities:hardware:write'], ['role_or_permission:manage_hardware']],
        'GET api/hardware/{hardware}' => [null, ['ability:hardware:read'], ['role_or_permission:manage_hardware']],
        'PUT|PATCH api/hardware/{hardware}' => [null, ['ability:hardware:read', 'abilities:hardware:write'], ['role_or_permission:manage_hardware']],
        'GET api/hardware' => [null, ['ability:hardware:read'], ['role_or_permission:manage_hardware']],
        'POST api/hardware' => [null, ['ability:hardware:read', 'abilities:hardware:write'], ['role_or_permission:manage_hardware']],
        'GET api/hr/analytics/headcount-trend' => [null, ['ability:hr:read'], ['role_or_permission:view_hr_dashboard']],
        'GET api/hr/analytics/staffing-ratio' => [null, ['ability:hr:read'], ['role_or_permission:view_hr_dashboard']],
        'GET api/hr/analytics/vacancy-trend' => [null, ['ability:hr:read'], ['role_or_permission:view_hr_dashboard']],
        'GET api/hr/org-chart/expandable' => [null, ['ability:hr:read'], ['role_or_permission:manage_org_chart|view_hr_dashboard']],
        'GET api/hr/org-chart/subtree/{unitId}' => [null, ['ability:hr:read'], ['role_or_permission:manage_org_chart|view_hr_dashboard']],
        'GET api/hr/org-chart' => [null, ['ability:hr:read'], ['role_or_permission:manage_org_chart|view_hr_dashboard']],
        'GET api/hr/personnel/{n_code}' => [null, ['ability:hr:read'], ['role_or_permission:view_hr_dashboard']],
        'GET api/hr/personnel' => [null, ['ability:hr:read'], ['role_or_permission:view_hr_dashboard']],
        'GET api/hr/stats' => [null, ['ability:hr:read'], ['role_or_permission:view_hr_dashboard']],
        'GET api/hr/vacancies' => [null, ['ability:hr:read'], ['role_or_permission:view_hr_dashboard']],
        'POST api/login' => ['api.login', [], []],
        'POST api/logout' => ['api.logout', [], []],
        'GET api/me' => ['api.me', [], []],
        'POST api/notifications/read-all' => [null, ['abilities:notifications:write'], []],
        'GET api/notifications/unread-count' => [null, ['ability:notifications:read'], []],
        'POST api/notifications/{id}/read' => [null, ['abilities:notifications:write'], []],
        'GET api/notifications' => [null, ['ability:notifications:read'], []],
        'DELETE api/persons/{person}' => [null, ['ability:persons:read', 'abilities:persons:write'], ['role_or_permission:kargozini|manage_personnel', 'role_or_permission:manage_personnel']],
        'GET api/persons/{person}' => [null, ['ability:persons:read'], ['role_or_permission:kargozini|manage_personnel']],
        'PUT api/persons/{person}' => [null, ['ability:persons:read', 'abilities:persons:write'], ['role_or_permission:kargozini|manage_personnel', 'role_or_permission:manage_personnel']],
        'GET api/persons' => [null, ['ability:persons:read'], ['role_or_permission:kargozini|manage_personnel']],
        'POST api/persons' => [null, ['ability:persons:read', 'abilities:persons:write'], ['role_or_permission:kargozini|manage_personnel', 'role_or_permission:manage_personnel']],
        'GET api/reports/tickets' => [null, ['ability:reports:read'], ['role_or_permission:manage_personnel']],
        'GET api/reports/todos' => [null, ['ability:reports:read'], ['role_or_permission:manage_personnel']],
        'GET api/reports/units' => [null, ['ability:reports:read'], ['role_or_permission:manage_personnel']],
        'GET api/tickets/meta' => [null, ['abilities:tickets:write'], ['permission:create_ticket']],
        'GET api/tickets/target-units' => [null, ['abilities:tickets:write'], ['permission:create_ticket']],
        'POST api/tickets/{ticket}/accept' => [null, ['abilities:tickets:write'], ['permission:create_ticket']],
        'GET api/tickets/{ticket}/assignees' => [null, ['abilities:tickets:write'], ['permission:manage_unit_tickets']],
        'POST api/tickets/{ticket}/assign' => [null, ['abilities:tickets:write'], ['permission:manage_unit_tickets']],
        'GET api/tickets/{ticket}/attachments/{attachment}' => ['api.tickets.attachments.download', ['ability:tickets:read'], ['role_or_permission:view_assigned_tickets|view_all_tickets']],
        'POST api/tickets/{ticket}/attachments' => ['api.tickets.attachments.store', ['abilities:tickets:write'], ['permission:manage_unit_tickets']],
        'GET api/tickets/{ticket}/comments/{comment}/reactions' => [null, ['ability:tickets:read'], ['role_or_permission:view_assigned_tickets|view_all_tickets']],
        'DELETE api/tickets/{ticket}/comments/{comment}/react' => [null, ['abilities:tickets:write'], ['permission:create_ticket']],
        'POST api/tickets/{ticket}/comments/{comment}/react' => [null, ['abilities:tickets:write'], ['permission:create_ticket']],
        'DELETE api/tickets/{ticket}/comments/{comment}' => [null, ['abilities:tickets:write'], ['role_or_permission:create_ticket|manage_unit_tickets']],
        'GET api/tickets/{ticket}/comments/{comment}' => [null, ['ability:tickets:read'], ['role_or_permission:view_assigned_tickets|view_all_tickets']],
        'PUT|PATCH api/tickets/{ticket}/comments/{comment}' => [null, ['abilities:tickets:write'], ['role_or_permission:create_ticket|manage_unit_tickets']],
        'GET api/tickets/{ticket}/comments' => [null, ['ability:tickets:read'], ['role_or_permission:view_assigned_tickets|view_all_tickets']],
        'POST api/tickets/{ticket}/comments' => [null, ['abilities:tickets:write'], ['permission:create_ticket']],
        'POST api/tickets/{ticket}/complete' => [null, ['abilities:tickets:write'], ['role_or_permission:create_ticket|manage_unit_tickets']],
        'POST api/tickets/{ticket}/forward' => [null, ['abilities:tickets:write'], ['permission:manage_unit_tickets']],
        'POST api/tickets/{ticket}/reject' => [null, ['abilities:tickets:write'], ['permission:manage_unit_tickets']],
        'DELETE api/tickets/{ticket}' => [null, ['abilities:tickets:write'], ['permission:manage_unit_tickets']],
        'GET api/tickets/{ticket}' => [null, ['ability:tickets:read'], ['role_or_permission:view_assigned_tickets|view_all_tickets']],
        'PUT api/tickets/{ticket}' => [null, ['abilities:tickets:write'], ['permission:manage_unit_tickets']],
        'GET api/tickets' => [null, ['ability:tickets:read'], ['role_or_permission:view_assigned_tickets|view_all_tickets']],
        'POST api/tickets' => [null, ['abilities:tickets:write'], ['permission:create_ticket']],
        'POST api/todos/{todo}/toggle-complete' => [null, ['ability:todos:read,todos:write', 'abilities:todos:write'], ['role_or_permission:calendar']],
        'DELETE api/todos/{todo}' => [null, ['ability:todos:read,todos:write', 'abilities:todos:write'], ['role_or_permission:calendar']],
        'GET api/todos/{todo}' => [null, ['ability:todos:read,todos:write'], ['role_or_permission:calendar']],
        'PUT api/todos/{todo}' => [null, ['ability:todos:read,todos:write', 'abilities:todos:write'], ['role_or_permission:calendar']],
        'GET api/todos' => [null, ['ability:todos:read,todos:write'], ['role_or_permission:calendar']],
        'POST api/todos' => [null, ['ability:todos:read,todos:write', 'abilities:todos:write'], ['role_or_permission:calendar']],
        'POST api/token/refresh' => ['api.token.refresh', [], []],
        'DELETE api/units/{unit}' => [null, ['ability:units:read', 'abilities:units:write'], ['role_or_permission:organization']],
        'GET api/units/{unit}' => [null, ['ability:units:read'], ['role_or_permission:organization']],
        'PUT api/units/{unit}' => [null, ['ability:units:read', 'abilities:units:write'], ['role_or_permission:organization']],
        'GET api/units' => [null, ['ability:units:read'], ['role_or_permission:organization']],
        'POST api/units' => [null, ['ability:units:read', 'abilities:units:write'], ['role_or_permission:organization']],
        'GET api/user' => ['api.user', [], []],
        'GET api/zabbix/multi-latest' => [null, ['ability:traffic:read'], ['role_or_permission:map|bw']],
        'GET api/zabbix/traffic' => [null, ['ability:traffic:read'], ['role_or_permission:map|bw']],
    ];

    public function test_api_routes_require_sanctum_except_the_public_login_endpoint(): void
    {
        $public = [];

        foreach ($this->apiRoutes() as $signature => $route) {
            if ($this->requiresAuth($route)) {
                continue;
            }

            $throttles = $this->middlewareWithPrefixes($route, ['throttle:']);
            $this->assertCount(1, $throttles, "{$signature} must have exactly one throttle middleware.");

            $public[$signature] = $throttles[0] ?? null;
        }

        $this->assertSame(
            self::PUBLIC_ROUTES,
            $public,
            'Only POST api/login may be public; every other API route must require auth:sanctum.'
        );
    }

    public function test_authenticated_api_routes_use_the_api_user_throttle(): void
    {
        foreach ($this->apiRoutes() as $signature => $route) {
            if (! $this->requiresAuth($route)) {
                continue;
            }

            $this->assertSame(
                ['throttle:api-user'],
                $this->middlewareWithPrefixes($route, ['throttle:']),
                "{$signature} must be throttled by the authenticated api-user limiter."
            );
        }
    }

    public function test_self_scoped_routes_are_the_only_ability_less_authenticated_routes(): void
    {
        $routes = $this->apiRoutes();
        $abilityLess = [];

        foreach ($routes as $signature => $route) {
            if (! $this->requiresAuth($route)) {
                continue;
            }

            if ($this->abilityMiddleware($route) === []) {
                $abilityLess[] = $signature;
            }
        }

        sort($abilityLess);
        $expected = array_values(self::SELF_SCOPED_ROUTES);
        sort($expected);

        $this->assertSame(
            $expected,
            $abilityLess,
            'Only the self-scoped allowlist may omit a Sanctum ability.'
        );

        foreach (self::SELF_SCOPED_ROUTES as $name => $signature) {
            $route = $this->requireRoute($routes, $signature);

            $this->assertSame(
                $name,
                $this->explicitName($route),
                "{$signature} must remain named {$name}."
            );
        }
    }

    public function test_every_route_has_the_expected_sanctum_ability(): void
    {
        $routes = $this->apiRoutes();

        foreach (self::EXPECTED_ROUTES as $signature => [$name, $abilities]) {
            $route = $this->requireRoute($routes, $signature);

            $this->assertSame(
                $abilities,
                $this->abilityMiddleware($route),
                "{$signature} has the wrong Sanctum ability middleware."
            );
        }
    }

    public function test_every_ability_gated_route_has_the_expected_spatie_permission_gate(): void
    {
        $routes = $this->apiRoutes();

        foreach (self::EXPECTED_ROUTES as $signature => [$name, $abilities, $permissions]) {
            $route = $this->requireRoute($routes, $signature);

            $this->assertSame(
                $permissions,
                $this->permissionMiddleware($route),
                "{$signature} has the wrong Spatie permission middleware."
            );
        }
    }

    public function test_notification_routes_are_the_only_ability_gated_routes_without_a_permission_gate(): void
    {
        $withoutPermission = [];

        foreach ($this->apiRoutes() as $signature => $route) {
            if ($this->abilityMiddleware($route) === []) {
                continue;
            }

            if ($this->permissionMiddleware($route) === []) {
                $withoutPermission[] = $signature;
            }
        }

        sort($withoutPermission);
        $expected = self::NOTIFICATION_ABILITY_ONLY_ROUTES;
        sort($expected);

        $this->assertSame(
            $expected,
            $withoutPermission,
            'Only the four audited notification routes may carry an ability without a Spatie permission gate.'
        );
    }

    public function test_route_names_are_explicit_or_intentionally_generated(): void
    {
        $routes = $this->apiRoutes();

        foreach (self::EXPECTED_ROUTES as $signature => [$name]) {
            $route = $this->requireRoute($routes, $signature);

            $this->assertSame(
                $name,
                $this->explicitName($route),
                $name === null
                    ? "{$signature} must stay unnamed; generated::* names are not part of the contract."
                    : "{$signature} must be named {$name}."
            );
        }
    }

    public function test_registered_api_routes_match_the_expected_matrix(): void
    {
        $actual = array_keys($this->apiRoutes());
        $expected = array_keys(self::EXPECTED_ROUTES);

        sort($actual);
        sort($expected);

        $missing = array_diff($expected, $actual);
        $unexpected = array_diff($actual, $expected);

        $this->assertSame(
            $expected,
            $actual,
            'The API route surface changed. '
            .'Missing: ['.implode(', ', $missing).'] '
            .'Unexpected: ['.implode(', ', $unexpected).']. '
            .'Update EXPECTED_ROUTES with an explicit authorization contract.'
        );
    }

    /**
     * All routes registered under the `api/` prefix, keyed by their stable
     * signature. Keying (rather than relying on collection order) is what makes
     * the assertions resilient to route ordering.
     *
     * @return array<string, Route>
     */
    private function apiRoutes(): array
    {
        $routes = [];

        foreach (app('router')->getRoutes() as $route) {
            if (! $route instanceof Route || ! str_starts_with($route->uri(), 'api/')) {
                continue;
            }

            $signature = $this->signature($route);

            $this->assertArrayNotHasKey(
                $signature,
                $routes,
                "Two API routes share the signature {$signature}; the matrix cannot represent both."
            );

            $routes[$signature] = $route;
        }

        return $routes;
    }

    /**
     * `METHOD uri` with Laravel's implicit HEAD removed, so a `Route::get()`
     * signature is `GET api/...` and a `Route::match(['put', 'patch'])` is
     * `PUT|PATCH api/...`.
     */
    private function signature(Route $route): string
    {
        $methods = array_values(array_filter(
            $route->methods(),
            static fn (string $method): bool => $method !== 'HEAD',
        ));

        return implode('|', $methods).' '.$route->uri();
    }

    /**
     * @param  array<string, Route>  $routes
     */
    private function requireRoute(array $routes, string $signature): Route
    {
        if (! isset($routes[$signature])) {
            $this->fail("Expected API route {$signature} is not registered.");
        }

        return $routes[$signature];
    }

    private function requiresAuth(Route $route): bool
    {
        return in_array('auth:sanctum', $this->stringMiddleware($route), true);
    }

    /**
     * @return list<string>
     */
    private function abilityMiddleware(Route $route): array
    {
        return $this->middlewareWithPrefixes($route, ['ability:', 'abilities:']);
    }

    /**
     * @return list<string>
     */
    private function permissionMiddleware(Route $route): array
    {
        return $this->middlewareWithPrefixes($route, ['permission:', 'role_or_permission:']);
    }

    /**
     * @param  list<string>  $prefixes
     * @return list<string>
     */
    private function middlewareWithPrefixes(Route $route, array $prefixes): array
    {
        $matched = [];

        foreach ($this->stringMiddleware($route) as $middleware) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($middleware, $prefix)) {
                    $matched[] = $middleware;

                    continue 2;
                }
            }
        }

        return $matched;
    }

    /**
     * @return list<string>
     */
    private function stringMiddleware(Route $route): array
    {
        return array_map(
            static fn ($middleware): string => (string) $middleware,
            $route->gatherMiddleware(),
        );
    }

    /**
     * Laravel assigns `generated::<random>` names to unnamed routes. They are
     * random (frozen only by the route cache), so treat them as "unnamed".
     */
    private function explicitName(Route $route): ?string
    {
        $name = $route->getName();

        return $name !== null && str_starts_with($name, 'generated::') ? null : $name;
    }
}
