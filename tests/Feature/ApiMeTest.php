<?php

namespace Tests\Feature;

use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2137: the Flutter client cannot tell which modules a user may open,
 * because the token is opaque and `/api/user` carries no abilities. The new
 * self-scoped `GET /api/me` returns the token's abilities plus the caller's
 * units, and `POST /api/login` returns the same abilities additively.
 *
 * The token path must echo `currentAccessToken()->abilities`; the stateful
 * (`TransientToken`) path must rebuild them from `getApiTokenAbilities()`
 * instead of touching the missing `abilities` property.
 */
#[CoversNothing]
class ApiMeTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);
        $this->seedLookupTables();
    }

    private function apiGet(string $url, string $token): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->getJson($url);
    }

    private function loginAs(User $user): TestResponse
    {
        return $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ]);
    }

    public function test_me_returns_the_users_abilities_and_masks_n_code(): void
    {
        ['user' => $user] = $this->createUserWithUnit(role: 'user');

        $response = $this->apiGet('/api/me', $this->loginAs($user)->json('token'));

        $response->assertOk();

        // `user` holds only `create_ticket`; notifications are unconditional
        // (#1002) and `tickets:write` is minted from `create_ticket` (#1867).
        $this->assertEqualsCanonicalizing(
            ['notifications:read', 'notifications:write', 'tickets:write'],
            $response->json('abilities')
        );

        // Owner decision: only abilities are exposed — no raw roles/permissions.
        $this->assertArrayNotHasKey('roles', $response->json());
        $this->assertArrayNotHasKey('permissions', $response->json());

        // Sensitive fields stay hidden and the national code is masked.
        $this->assertArrayNotHasKey('password', $response->json());
        $this->assertArrayNotHasKey('settings', $response->json());
        $this->assertArrayNotHasKey('session_epoch', $response->json());
        $this->assertMatchesRegularExpression('/^\d{3}\*{5}\d{2}$/', $response->json('n_code'));
        $this->assertNotSame($user->n_code, $response->json('n_code'));
    }

    public function test_me_returns_unit_manager_abilities(): void
    {
        ['user' => $user] = $this->createUserWithUnit(role: 'unit_manager');

        $response = $this->apiGet('/api/me', $this->loginAs($user)->json('token'));

        $response->assertOk();

        $this->assertEqualsCanonicalizing([
            'notifications:read',
            'notifications:write',
            'units:read',
            'units:write',
            'tickets:read',
            'tickets:write',
            'persons:read',
            'persons:write',
            'reports:read',
        ], $response->json('abilities'));
    }

    public function test_me_returns_admin_abilities(): void
    {
        ['user' => $user] = $this->createUserWithUnit(role: 'admin');

        $response = $this->apiGet('/api/me', $this->loginAs($user)->json('token'));

        $response->assertOk();

        $this->assertEqualsCanonicalizing([
            'notifications:read',
            'notifications:write',
            'units:read',
            'units:write',
            'hardware:read',
            'hardware:write',
            'tickets:read',
            'tickets:write',
            'persons:read',
            'persons:write',
            'todos:read',
            'todos:write',
            'hr:read',
            'traffic:read',
            'gis:read',
            'reports:read',
        ], $response->json('abilities'));
    }

    public function test_me_needs_no_token_ability(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $token = $user->createToken('test-token', [])->plainTextToken;

        $response = $this->apiGet('/api/me', $token);

        $response->assertOk();
        $this->assertSame([], $response->json('abilities'));
    }

    public function test_me_lists_every_unit_with_role_and_primary_flag(): void
    {
        ['user' => $user, 'unit' => $primary] = $this->createUserWithUnit();
        $secondary = Unit::factory()->create();
        $user->units()->attach($secondary->id, ['role' => 'responsible', 'is_primary' => false]);

        $response = $this->apiGet('/api/me', $this->loginAs($user)->json('token'));

        $response->assertOk();

        $this->assertEqualsCanonicalizing([
            [
                'id' => $primary->id,
                'name' => $primary->name,
                'role' => 'staff',
                'is_primary' => true,
            ],
            [
                'id' => $secondary->id,
                'name' => $secondary->name,
                'role' => 'responsible',
                'is_primary' => false,
            ],
        ], $response->json('units'));
    }

    /**
     * `statefulApi()` hands a session-cookie request a `TransientToken` with no
     * `abilities` property; the endpoint must rebuild them from the user's
     * permissions instead of reading it (the #1071 logout lesson).
     */
    public function test_me_via_session_cookie_rebuilds_abilities_without_500(): void
    {
        ['user' => $user] = $this->createUserWithUnit(role: 'unit_manager');

        $response = $this->actingAs($user)->getJson('/api/me');

        $response->assertOk();

        $this->assertEqualsCanonicalizing(
            $user->getApiTokenAbilities(),
            $response->json('abilities')
        );
    }

    public function test_me_route_is_self_scoped_with_no_ability(): void
    {
        $route = app('router')->getRoutes()->match(
            Request::create('/api/me', 'GET')
        );

        $this->assertNotNull($route);

        $middleware = collect($route->gatherMiddleware())->map(fn ($m) => (string) $m);

        $this->assertTrue(
            $middleware->contains(fn ($m) => str_contains($m, 'auth:sanctum')),
            'GET /api/me must require auth:sanctum'
        );
        $this->assertTrue(
            $middleware->contains(fn ($m) => str_contains($m, 'throttle:api-user')),
            'GET /api/me must sit inside the throttle:api-user group'
        );
        $this->assertFalse(
            $middleware->contains(fn ($m) => str_starts_with($m, 'ability:') || str_starts_with($m, 'abilities:')),
            'GET /api/me is self-scoped and must carry no token ability'
        );
    }

    public function test_me_without_a_token_returns_401(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_login_adds_abilities_additively(): void
    {
        ['user' => $user] = $this->createUserWithUnit(role: 'user');

        $response = $this->loginAs($user);

        $response->assertOk();
        $this->assertNotEmpty($response->json('token'));
        $this->assertEqualsCanonicalizing(
            ['notifications:read', 'notifications:write', 'tickets:write'],
            $response->json('abilities')
        );
    }

    /**
     * API audit: `/api/user` must not expose the raw national code. It now
     * masks with the same helper as `/api/me`, so both self-scoped payloads
     * agree and neither leaks the identifier.
     */
    public function test_user_endpoint_masks_the_national_code_like_me(): void
    {
        ['user' => $user] = $this->createUserWithUnit(role: 'user');

        $token = $this->loginAs($user)->json('token');

        $userResponse = $this->apiGet('/api/user', $token)->assertOk();
        $meResponse = $this->apiGet('/api/me', $token)->assertOk();

        $this->assertNotSame($user->n_code, $userResponse->json('n_code'));
        $this->assertMatchesRegularExpression('/^\d{3}\*{5}\d{2}$/', $userResponse->json('n_code'));
        $this->assertSame($userResponse->json('n_code'), $meResponse->json('n_code'));
    }
}
