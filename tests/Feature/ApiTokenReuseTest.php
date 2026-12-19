<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2176 — Sanctum token lineage (family per login), soft-revocation on
 * rotation, and refresh-token reuse detection. A replayed rotated token
 * revokes every still-active token in ITS family, answers the same generic
 * 401 as any other invalid token, and emits exactly one structured warning
 * that never contains the raw token, its hash or the Authorization header.
 *
 * Ordinary logout, password change, revoke-all and token expiration must not
 * be mistaken for refresh-token reuse.
 */
#[CoversNothing]
class ApiTokenReuseTest extends TestCase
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
     * Mint a production-shape token and back-date it to `$ageMinutes` into
     * the fixed 1440-minute life, so refresh accepts it.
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

        return ['plain' => $new->plainTextToken, 'id' => (int) $new->accessToken->id];
    }

    private function row(int $id): object
    {
        $row = DB::table('personal_access_tokens')->where('id', $id)->first();

        $this->assertNotNull($row, "Token row {$id} should still exist.");

        return $row;
    }

    private function familyOf(int $id): string
    {
        return (string) $this->row($id)->family_id;
    }

    private function activeCount(User $user): int
    {
        return DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->id)
            ->whereNull('revoked_at')
            ->count();
    }

    private function activeCountInFamily(string $family): int
    {
        return DB::table('personal_access_tokens')
            ->where('family_id', $family)
            ->whereNull('revoked_at')
            ->count();
    }

    public function test_each_login_mints_an_independent_unpredictable_family(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ])->assertOk();

        $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ])->assertOk();

        $tokens = $user->tokens()->orderBy('id')->get();

        $this->assertCount(2, $tokens);

        foreach ($tokens as $token) {
            $this->assertNotNull($token->family_id);
            $this->assertTrue(Str::isUuid($token->family_id));
        }

        $this->assertNotSame($tokens[0]->family_id, $tokens[1]->family_id);
    }

    public function test_refresh_inherits_the_family_and_keeps_the_rotated_row(): void
    {
        $this->freezeTime();

        ['user' => $user] = $this->createUserWithUnit();
        ['plain' => $old, 'id' => $oldId] = $this->agedToken($user, 1380);
        $family = $this->familyOf($oldId);

        $new = $this->apiPost('/api/token/refresh', [], $old)->assertOk()->json('token');
        $newId = (int) explode('|', $new, 2)[0];

        $oldRow = $this->row($oldId);

        $this->assertNotNull($oldRow->rotated_at);
        $this->assertNotNull($oldRow->revoked_at);
        $this->assertSame($family, $oldRow->family_id);
        $this->assertSame($family, $this->familyOf($newId));

        $this->assertSame(1, $this->activeCount($user));
        $this->assertSame(2, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
    }

    public function test_replaying_a_rotated_token_revokes_its_family_and_returns_a_generic_401(): void
    {
        $this->freezeTime();

        ['user' => $user] = $this->createUserWithUnit();
        ['plain' => $old, 'id' => $oldId] = $this->agedToken($user, 1380);
        $family = $this->familyOf($oldId);

        $new = $this->apiPost('/api/token/refresh', [], $old)->assertOk()->json('token');

        // A different login session for the same user: same user, other family.
        $otherLogin = $user->createToken('flutter-app', ['notifications:read'], now()->addMinutes(1440));
        $otherFamily = $this->familyOf((int) $otherLogin->accessToken->id);

        $this->assertNotSame($family, $otherFamily);

        Log::spy();

        $attack = $this->apiGet('/api/user', $old);

        $attack->assertUnauthorized()->assertJson(['message' => 'Unauthenticated.']);

        Log::shouldHaveReceived('warning')
            ->withArgs(function ($message, $context) use ($oldId, $user, $family): bool {
                return $message === 'api.token.reuse_detected'
                    && ($context['token_id'] ?? null) === $oldId
                    && ($context['user_id'] ?? null) === $user->id
                    && ($context['family_id'] ?? null) === $family
                    && isset($context['timestamp'])
                    && ! array_key_exists('token', $context)
                    && ! array_key_exists('token_hash', $context)
                    && ! array_key_exists('authorization', $context)
                    && ! array_key_exists('bearer', $context);
            })
            ->once();

        // The whole family is dead; the other login session is untouched.
        $this->assertSame(0, $this->activeCountInFamily($family));
        $this->apiGet('/api/user', $new)->assertUnauthorized();
        $this->apiGet('/api/user', $otherLogin->plainTextToken)->assertOk();

        // No rotated row was hard-deleted: lineage survives for later replays
        // and is removed by Sanctum's standard prune, not by us.
        $this->row($oldId);
    }

    public function test_an_expired_rotated_token_is_rejected_without_revoking_its_family(): void
    {
        $this->freezeTime();

        ['user' => $user] = $this->createUserWithUnit();
        ['plain' => $old, 'id' => $oldId] = $this->agedToken($user, 1380);
        $family = $this->familyOf($oldId);

        $new = $this->apiPost('/api/token/refresh', [], $old)->assertOk()->json('token');
        $newId = (int) explode('|', $new, 2)[0];

        // Age the retained rotated row past the guard's hard expiry. It is
        // still rotated, but Sanctum now considers it invalid; that is plain
        // expiration, never a reuse event (#2176).
        DB::table('personal_access_tokens')->where('id', $oldId)->update([
            'created_at' => now()->subMinutes(1441),
            'expires_at' => now()->subMinute(),
        ]);

        Log::spy();

        $this->apiGet('/api/user', $old)
            ->assertUnauthorized()
            ->assertJson(['message' => 'Unauthenticated.']);

        Log::shouldNotHaveReceived('warning', fn ($message): bool => $message === 'api.token.reuse_detected');

        // The replacement in the same family stays valid: an expired rotated
        // row must be rejected as expired without a family-wide revocation.
        $this->apiGet('/api/user', $new)->assertOk();
        $this->assertSame(1, $this->activeCountInFamily($family));
        $this->assertNull($this->row($newId)->revoked_at);
    }

    public function test_reuse_revocation_never_touches_another_users_session(): void
    {
        $this->freezeTime();

        ['user' => $victim] = $this->createUserWithUnit();
        ['user' => $bystander] = $this->createUserWithUnit();

        ['plain' => $old] = $this->agedToken($victim, 1380);
        $this->apiPost('/api/token/refresh', [], $old)->assertOk();

        $bystanderToken = $bystander->createToken('flutter-app', ['notifications:read'], now()->addMinutes(1440));

        $this->apiGet('/api/user', $old)->assertUnauthorized();

        $this->apiGet('/api/user', $bystanderToken->plainTextToken)->assertOk();
    }

    public function test_replaying_the_same_rotated_token_twice_warns_only_once(): void
    {
        $this->freezeTime();

        ['user' => $user] = $this->createUserWithUnit();
        ['plain' => $old] = $this->agedToken($user, 1380);

        $this->apiPost('/api/token/refresh', [], $old)->assertOk();

        Log::spy();

        $this->apiGet('/api/user', $old)->assertUnauthorized();
        $this->apiGet('/api/user', $old)->assertUnauthorized();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message): bool => $message === 'api.token.reuse_detected')
            ->once();
    }

    public function test_logout_is_not_refresh_token_reuse(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $first = $user->createToken('flutter-app', ['notifications:read'], now()->addMinutes(1440));
        $second = $user->createToken('flutter-app', ['notifications:read'], now()->addMinutes(1440));

        Log::spy();

        $this->apiPost('/api/logout', [], $first->plainTextToken)->assertNoContent();

        // Logout soft-revokes the row without marking it rotated (#2398), so a
        // replay is a revoked token — never rotation reuse.
        $row = $this->row((int) $first->accessToken->id);
        $this->assertNotNull($row->revoked_at);
        $this->assertNull($row->rotated_at);
        $this->apiGet('/api/user', $first->plainTextToken)->assertUnauthorized();

        Log::shouldNotHaveReceived('warning', fn ($message): bool => $message === 'api.token.reuse_detected');

        // The other login session stays valid.
        $this->apiGet('/api/user', $second->plainTextToken)->assertOk();
    }

    public function test_the_active_token_cap_ignores_revoked_history(): void
    {
        $this->freezeTime();
        config(['sanctum.max_tokens_per_user' => 2]);

        ['user' => $user] = $this->createUserWithUnit();

        // One token rotates: the account now has one active token plus one
        // revoked historical row.
        ['plain' => $aged] = $this->agedToken($user, 1380);
        $rotatedNew = $this->apiPost('/api/token/refresh', [], $aged)->assertOk()->json('token');

        // A second independent active token fills the cap.
        $second = $user->createToken('flutter-app', ['notifications:read'], now()->addMinutes(1440));

        $this->assertSame(2, $this->activeCount($user));
        $this->assertSame(3, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());

        // The next login must prune only the oldest ACTIVE row, never the
        // revoked historical one.
        $this->postJson('/api/login', [
            'n_code' => $user->n_code,
            'password' => 'password',
        ])->assertOk();

        $this->assertSame(2, $this->activeCount($user));
        // The login minted one row and pruned one ACTIVE row: the revoked
        // historical row survives, so the total is still three.
        $this->assertSame(3, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
        $this->assertSame(1, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->whereNotNull('revoked_at')->count());

        // The oldest ACTIVE token was pruned; the newer one and the login
        // remain valid.
        $this->apiGet('/api/user', $rotatedNew)->assertUnauthorized();
        $this->apiGet('/api/user', $second->plainTextToken)->assertOk();
    }

    public function test_an_expired_unknown_or_session_token_is_not_reuse(): void
    {
        $this->freezeTime();

        ['user' => $user] = $this->createUserWithUnit();

        $expired = $user->createToken('flutter-app', ['notifications:read']);
        DB::table('personal_access_tokens')->where('id', $expired->accessToken->id)->update([
            'created_at' => now()->subHours(25),
            'expires_at' => now()->subHour(),
        ]);

        Log::spy();

        $this->apiGet('/api/user', $expired->plainTextToken)->assertUnauthorized();
        $this->apiGet('/api/user', '999999|not-a-real-token')->assertUnauthorized();
        $this->actingAs($user)->getJson('/api/user')->assertOk();

        Log::shouldNotHaveReceived('warning', fn ($message): bool => $message === 'api.token.reuse_detected');
    }
}
