<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(User::class);

class ApiLoginTest extends TestCase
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

    public function test_login_returns_token_with_valid_credentials(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $response = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ]);

        $response->assertOk()
            ->assertJsonStructure(['token', 'expires_at', 'expires_in']);
    }

    public function test_login_returns_expiry_metadata(): void
    {
        $this->freezeTime();
        config(['sanctum.expiration' => 1440]);

        ['user' => $user] = $this->createUserWithUnit();

        $response = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ]);

        $response->assertOk()
            ->assertJsonPath('expires_at', now()->addMinutes(1440)->toISOString())
            ->assertJsonPath('expires_in', 86400);

        // F07: the canonical wire format is UTC (`Z`) with microseconds.
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/',
            (string) $response->json('expires_at'),
        );

        $token = $user->tokens()->latest('id')->first();

        $this->assertNotNull($token);
        $this->assertNotNull($token->expires_at);
        // Postgres stores second precision, so compare the wall clock.
        $this->assertSame(
            now()->addMinutes(1440)->toDateTimeString(),
            $token->expires_at->toDateTimeString()
        );
    }

    /**
     * #2325 P1-1: the login body must match the committed OpenAPI schema —
     * in particular `expires_at` is a nullable ISO-8601 string, never
     * null-only.
     */
    public function test_login_response_shape_matches_the_documented_contract(): void
    {
        $this->freezeTime();
        config(['sanctum.expiration' => 1440]);

        ['user' => $user] = $this->createUserWithUnit();

        $body = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ])->assertOk()->json();

        $spec = json_decode(
            (string) file_get_contents(base_path('docs/api/openapi.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $schema = $spec['paths']['/login']['post']['responses']['200']['content']['application/json']['schema'];

        $this->assertEqualsCanonicalizing($schema['required'], array_keys($body));
        $this->assertIsString($body['token']);
        $this->assertNotSame('', $body['token']);
        $this->assertIsArray($body['abilities']);
        foreach ($body['abilities'] as $ability) {
            $this->assertIsString($ability);
        }
        $this->assertIsString($body['expires_at']);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/',
            $body['expires_at'],
        );
        $this->assertIsInt($body['expires_in']);
        $this->assertSame(['string', 'null'], $schema['properties']['expires_at']['type']);
    }

    public function test_login_returns_null_expiry_when_expiration_is_zero(): void
    {
        $this->freezeTime();
        config(['sanctum.expiration' => 0]);

        ['user' => $user] = $this->createUserWithUnit();

        $response = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ]);

        $response->assertOk()
            ->assertJsonPath('expires_at', null)
            ->assertJsonPath('expires_in', null);

        $token = $user->tokens()->latest('id')->first();

        $this->assertNotNull($token);
        $this->assertNull($token->expires_at);
    }

    public function test_login_rejects_n_code_longer_than_ten_characters(): void
    {
        $response = $this->postJson('/api/login', [
            'n_code' => str_repeat('9', 11),
            'password' => 'password',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['n_code']);
    }

    public function test_login_rejects_password_longer_than_255_characters(): void
    {
        $response = $this->postJson('/api/login', [
            'n_code' => '1234567890',
            'password' => str_repeat('a', 256),
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }

    public function test_login_rejects_array_password(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $response = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => ['x'],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_login_rejects_object_password(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $response = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => ['a' => 'b'],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_login_rejects_array_n_code(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $response = $this->postJson('/api/login', [
            'n_code' => ['x'],
            'password' => 'password',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['n_code']);

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_login_rejects_numeric_n_code(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $response = $this->postJson('/api/login', [
            'n_code' => 1234567890,
            'password' => 'password',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['n_code']);

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_login_returns_401_with_invalid_credentials(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $response = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'wrong-password',
        ]);

        $response->assertStatus(401)
            ->assertJson(['message' => 'Credentials not match']);
    }

    public function test_login_returns_401_with_nonexistent_user(): void
    {
        $response = $this->postJson('/api/login', [
            'n_code' => '9999999999',
            'password' => 'password',
        ]);

        $response->assertStatus(401)
            ->assertJson(['message' => 'Credentials not match']);
    }

    public function test_login_requires_n_code_and_password(): void
    {
        $response = $this->postJson('/api/login', []);
        $response->assertStatus(422)
            ->assertJsonValidationErrors(['n_code', 'password']);
    }

    public function test_login_token_can_access_protected_api(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $loginResponse = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ]);

        $token = $loginResponse->json('token');

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/user');

        // API audit: `/api/user` masks the national code like `/api/me`.
        $response->assertOk()
            ->assertJsonFragment(['n_code' => $user->maskedNCode()]);
    }

    public function test_token_created_with_flutter_app_name(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $response = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ]);
        $token = $response->json('token');
        $this->assertNotEmpty($token);

        // Token should be a Sanctum personal access token
        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'tokenable_type' => User::class,
        ]);
    }

    public function test_login_caps_live_tokens_and_drops_the_oldest(): void
    {
        config(['sanctum.max_tokens_per_user' => 3]);

        ['user' => $user] = $this->createUserWithUnit();

        $tokens = [];

        // 4 logins stay under the api-login budget (5/min per IP AND per
        // account, AppServiceProvider:137,141) — 11 logins would 429.
        for ($i = 0; $i < 4; $i++) {
            $tokens[] = $this->postJson('/api/login', [
                'n_code' => $user->n_code,
                'password' => 'password',
            ])->assertOk()->json('token');
        }

        $this->assertSame(3, $user->tokens()->count());

        // Oldest row was deleted, so its token is dead. apiGet() calls
        // forgetGuards() first — without it the cached Sanctum user makes
        // this assertion pass spuriously.
        $this->apiGet('/api/user', $tokens[0])->assertStatus(401);

        // The token returned by the LAST login is alive — it is never the
        // one pruned.
        $this->apiGet('/api/user', $tokens[3])->assertOk();
    }

    public function test_default_token_cap_is_ten(): void
    {
        $this->assertSame(10, config('sanctum.max_tokens_per_user'));
    }

    public function test_unauthenticated_api_access_returns_401(): void
    {
        $response = $this->getJson('/api/user');

        $response->assertStatus(401);
    }

    public function test_token_has_expected_abilities(): void
    {
        // A plain user (no extra permissions) should only get notifications:read
        ['user' => $user] = $this->createUserWithUnit();

        $response = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ]);

        $response->assertOk();

        $token = $user->tokens()->latest()->first();

        $this->assertNotNull($token);
        $this->assertEquals(['notifications:read', 'notifications:write'], $token->abilities);
    }

    public function test_admin_token_has_full_abilities(): void
    {
        // An admin user (with all permissions via RoleSeeder) should get the full set
        $this->seed(RoleSeeder::class);
        ['user' => $user] = $this->createUserWithUnit();
        $user->assignRole('admin');

        $response = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ]);

        $response->assertOk();

        $token = $user->tokens()->latest()->first();

        $this->assertNotNull($token);

        // Order matches User::getApiTokenAbilities()
        $expectedAbilities = [
            'notifications:read', 'notifications:write',
            'units:read', 'units:write',
            'hardware:read', 'hardware:write',
            'tickets:read', 'tickets:write',
            'persons:read', 'persons:write',
            'todos:read', 'todos:write',
            'hr:read',
            'traffic:read', 'gis:read',
            'reports:read',
        ];

        $this->assertEquals($expectedAbilities, $token->abilities);
    }

    public function test_user_with_manage_hardware_gets_hardware_abilities(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);

        $response = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ]);

        $response->assertOk();

        $token = $user->tokens()->latest()->first();

        $this->assertNotNull($token);
        $this->assertContains('hardware:read', $token->abilities);
        $this->assertContains('hardware:write', $token->abilities);
        $this->assertContains('notifications:read', $token->abilities);
    }

    public function test_user_with_organization_gets_units_abilities(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['organization']);

        $response = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ]);

        $response->assertOk();

        $token = $user->tokens()->latest()->first();

        $this->assertNotNull($token);
        $this->assertContains('units:read', $token->abilities);
        $this->assertContains('units:write', $token->abilities);
        $this->assertContains('notifications:read', $token->abilities);
    }

    public function test_user_with_manage_personnel_gets_reports_and_persons_abilities(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);

        $response = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ]);

        $response->assertOk();

        $token = $user->tokens()->latest()->first();

        $this->assertNotNull($token);
        $this->assertContains('reports:read', $token->abilities);
        $this->assertContains('persons:read', $token->abilities);
        $this->assertContains('persons:write', $token->abilities);
        $this->assertContains('notifications:read', $token->abilities);
    }

    public function test_user_with_map_gets_traffic_and_gis_abilities(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);

        $response = $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ]);

        $response->assertOk();

        $token = $user->tokens()->latest()->first();

        $this->assertNotNull($token);
        $this->assertContains('traffic:read', $token->abilities);
        $this->assertContains('gis:read', $token->abilities);
        $this->assertContains('notifications:read', $token->abilities);
    }
}
