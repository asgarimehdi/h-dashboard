<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2138 — POST /api/token/refresh rotates the caller's current token inside
 * the last 60 minutes of its 24-hour life. Mint first, delete the old row
 * second, both in one transaction; abilities are rebuilt from the holder's
 * current permissions (#1823). The route is self-scoped (no ability) but must
 * reject a session `TransientToken` instead of 500-ing.
 */
#[CoversNothing]
class ApiTokenRefreshTest extends TestCase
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

    /**
     * Mint a real token and back-date it so it sits `$ageMinutes` into the
     * fixed 1440-minute life. `expires_at` mirrors what production writes.
     *
     * @param  array<int, string>  $abilities
     * @return array{plain: string, id: int}
     */
    private function agedToken(User $user, int $ageMinutes, array $abilities = ['notifications:read']): array
    {
        $new = $user->createToken('flutter-app', $abilities, now()->addMinutes(1440));

        DB::table('personal_access_tokens')->where('id', $new->accessToken->id)->update([
            'created_at' => now()->subMinutes($ageMinutes),
            'expires_at' => now()->addMinutes(1440 - $ageMinutes),
        ]);

        return ['plain' => $new->plainTextToken, 'id' => $new->accessToken->id];
    }

    /**
     * Count only rows the guard would still accept (#2176): rotated
     * tombstones stay in the table but no longer count as live tokens.
     */
    private function activeTokenCount(User $user): int
    {
        return $user->tokens()->whereNull('revoked_at')->count();
    }

    public function test_refresh_rotates_the_token_in_the_final_hour(): void
    {
        $this->freezeTime();

        ['user' => $user] = $this->createUserWithUnit();
        ['plain' => $old, 'id' => $oldId] = $this->agedToken($user, 1380);

        $response = $this->apiPost('/api/token/refresh', [], $old)->assertOk();

        $response->assertJsonStructure(['token', 'expires_at', 'expires_in'])
            ->assertJsonPath('expires_at', now()->addMinutes(1440)->toIso8601ZuluString())
            ->assertJsonPath('expires_in', 86400);

        $new = $response->json('token');

        $this->assertNotSame($old, $new);

        // #2176: the old row stays behind as a rotated tombstone in the same
        // family, and exactly one active token remains.
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $oldId]);
        $oldRow = DB::table('personal_access_tokens')->where('id', $oldId)->first();
        $this->assertNotNull($oldRow->revoked_at);
        $this->assertNotNull($oldRow->rotated_at);
        $this->assertSame(1, $this->activeTokenCount($user));

        // The replacement inherits the old chain's family (first token id).
        $newRow = $user->tokens()->whereNull('revoked_at')->firstOrFail();
        $this->assertSame($oldId, $newRow->family_id);
        $this->assertSame($oldRow->family_id, $newRow->family_id);

        // Rotation, not in-place extension: the new token works. Checking it
        // BEFORE replaying the old one matters — replaying a rotated token is
        // reuse and revokes the family by design (#2176).
        $this->apiGet('/api/user', $new)->assertOk();
        $this->apiGet('/api/user', $old)->assertUnauthorized();
    }

    public function test_refresh_audits_the_rotated_token_before_revoking_it(): void
    {
        $this->freezeTime();
        Log::spy();

        ['user' => $user] = $this->createUserWithUnit();
        ['plain' => $old, 'id' => $oldId] = $this->agedToken($user, 1380);

        $this->apiPost('/api/token/refresh', [], $old)->assertOk();

        // #2168/#2176: the old row is kept as a tombstone, but the audit still
        // records the rotation with the chain it belonged to.
        Log::shouldHaveReceived('info')
            ->withArgs(fn ($message, $context): bool => $message === 'api.token.rotated'
                && ($context['token_id'] ?? null) === $oldId
                && ($context['user_id'] ?? null) === $user->id
                && ($context['family_id'] ?? null) === $oldId)
            ->once();

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $oldId]);
        $this->assertNotNull(
            DB::table('personal_access_tokens')->where('id', $oldId)->value('rotated_at')
        );
    }

    public function test_refresh_rebuilds_abilities_from_current_permissions(): void
    {
        $this->freezeTime();

        ['user' => $user] = $this->createUserWithUnit(['manage_hardware']);

        // Deliberately stale abilities on the old row — never copied forward.
        ['plain' => $old] = $this->agedToken($user, 1380, ['notifications:read']);

        $this->apiPost('/api/token/refresh', [], $old)->assertOk();

        $token = $user->tokens()->latest('id')->first();

        $this->assertNotNull($token);
        $this->assertSame($user->getApiTokenAbilities(), $token->abilities);
        $this->assertContains('hardware:read', $token->abilities);
        $this->assertContains('hardware:write', $token->abilities);
    }

    public function test_refresh_outside_the_final_hour_is_rejected(): void
    {
        $this->freezeTime();

        ['user' => $user] = $this->createUserWithUnit();
        ['plain' => $old, 'id' => $oldId] = $this->agedToken($user, 60);

        $this->apiPost('/api/token/refresh', [], $old)->assertStatus(400);

        // Nothing was rotated; the token is still usable.
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $oldId]);
        $this->assertSame(1, $user->tokens()->count());
        $this->apiGet('/api/user', $old)->assertOk();
    }

    public function test_refresh_is_rejected_when_tokens_do_not_expire(): void
    {
        $this->freezeTime();
        config(['sanctum.expiration' => 0]);

        ['user' => $user] = $this->createUserWithUnit();

        $new = $user->createToken('flutter-app', ['notifications:read']);
        DB::table('personal_access_tokens')->where('id', $new->accessToken->id)->update([
            'created_at' => now()->subHours(2),
            'expires_at' => null,
        ]);

        $this->apiPost('/api/token/refresh', [], $new->plainTextToken)->assertStatus(400);

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $new->accessToken->id]);
    }

    public function test_refresh_rejects_an_expired_token(): void
    {
        $this->freezeTime();

        ['user' => $user] = $this->createUserWithUnit();

        $new = $user->createToken('flutter-app', ['notifications:read']);
        DB::table('personal_access_tokens')->where('id', $new->accessToken->id)->update([
            'created_at' => now()->subHours(25),
            'expires_at' => now()->subHour(),
        ]);

        $this->apiPost('/api/token/refresh', [], $new->plainTextToken)->assertUnauthorized();
    }

    public function test_refresh_rejects_a_revoked_token(): void
    {
        $this->freezeTime();

        ['user' => $user] = $this->createUserWithUnit();
        ['plain' => $token, 'id' => $tokenId] = $this->agedToken($user, 1380);

        DB::table('personal_access_tokens')->where('id', $tokenId)->delete();

        $this->apiPost('/api/token/refresh', [], $token)->assertUnauthorized();
    }

    /**
     * With `statefulApi()` enabled, a session-cookie request reaches the
     * Sanctum guard as a `TransientToken`, which has no row to rotate and no
     * `delete()` method. The handler must reject it, not 500.
     */
    public function test_refresh_via_session_cookie_is_rejected_without_500(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $this->actingAs($user)
            ->postJson('/api/token/refresh')
            ->assertStatus(400)
            ->assertJsonPath('message', 'Token refresh requires a bearer token.');
    }

    public function test_refresh_keeps_the_live_token_count_fixed_at_the_cap(): void
    {
        $this->freezeTime();
        config(['sanctum.max_tokens_per_user' => 3]);

        ['user' => $user] = $this->createUserWithUnit();

        ['plain' => $old, 'id' => $oldId] = $this->agedToken($user, 1380);

        // Two more live tokens, so the account sits exactly on the cap.
        $user->createToken('flutter-app', ['notifications:read'], now()->addMinutes(1440));
        $user->createToken('flutter-app', ['notifications:read'], now()->addMinutes(1440));

        $this->assertSame(3, $this->activeTokenCount($user));

        $this->apiPost('/api/token/refresh', [], $old)->assertOk();

        // One mint + one soft-revoke: the live set is still 3, never cap + 1.
        // The rotated tombstone remains for reuse detection.
        $this->assertSame(3, $this->activeTokenCount($user));
        $this->assertSame(4, $user->tokens()->count());
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $oldId]);
        $this->assertNotNull(
            DB::table('personal_access_tokens')->where('id', $oldId)->value('rotated_at')
        );
    }

    public function test_refresh_without_token_returns_401(): void
    {
        $this->forgetGuards();

        $this->postJson('/api/token/refresh')->assertUnauthorized();
    }

    public function test_refresh_route_is_throttled_and_has_no_ability(): void
    {
        $route = app('router')->getRoutes()->match(
            Request::create('/api/token/refresh', 'POST')
        );

        $this->assertNotNull($route);

        $middleware = collect($route->gatherMiddleware())->map(fn ($m) => (string) $m);

        $this->assertTrue(
            $middleware->contains(fn ($m) => str_contains($m, 'auth:sanctum')),
            'POST /api/token/refresh must require auth:sanctum'
        );
        $this->assertTrue(
            $middleware->contains(fn ($m) => str_contains($m, 'throttle:api-user')),
            'POST /api/token/refresh must sit inside the throttle:api-user group'
        );
        $this->assertFalse(
            $middleware->contains(fn ($m) => str_contains($m, 'Ability')),
            'POST /api/token/refresh is self-scoped and must not require a token ability'
        );
    }
}
