<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2176 — refresh-token reuse detection with per-chain families.
 *
 * Rotation keeps the old row as a tombstone (`revoked_at` + `rotated_at`)
 * inside a `family_id` chain. Replaying a rotated token after the 60-second
 * grace window revokes every active token in that family — and nothing else.
 * The client only ever sees the generic 401.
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
     * Mint a real token and back-date it into the final hour of its life.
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

    private function activeTokenCount(User $user, ?int $familyId = null): int
    {
        $query = $user->tokens()->whereNull('revoked_at');

        if ($familyId !== null) {
            $query->where('family_id', $familyId);
        }

        return $query->count();
    }

    public function test_login_mints_an_independent_family_per_chain(): void
    {
        ['user' => $user] = $this->createUserWithUnit();

        $this->postJson('/api/login', ['n_code' => $user->n_code, 'password' => 'password'])->assertOk();
        $this->postJson('/api/login', ['n_code' => $user->n_code, 'password' => 'password'])->assertOk();

        $rows = DB::table('personal_access_tokens')
            ->where('tokenable_id', $user->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $rows);

        foreach ($rows as $row) {
            // No token may be minted without lineage; the first token of a
            // chain is its own family.
            $this->assertNotNull($row->family_id);
            $this->assertSame((int) $row->id, (int) $row->family_id);
        }

        $this->assertNotSame((int) $rows[0]->family_id, (int) $rows[1]->family_id);
    }

    public function test_grace_replay_returns_the_same_replacement_token(): void
    {
        $this->freezeTime();

        ['user' => $user] = $this->createUserWithUnit();
        ['plain' => $old, 'id' => $oldId] = $this->agedToken($user, 1380);

        $first = $this->apiPost('/api/token/refresh', [], $old)->assertOk();
        $replacement = $first->json('token');

        $this->travel(30)->seconds();

        $replay = $this->apiPost('/api/token/refresh', [], $old)->assertOk();

        // Idempotent retry inside the 60-second window: same token, same
        // expiry metadata, and the family is untouched.
        $this->assertSame($replacement, $replay->json('token'));
        $this->assertSame($first->json('expires_at'), $replay->json('expires_at'));
        $this->assertSame(1, $this->activeTokenCount($user, $oldId));
    }

    public function test_replay_after_grace_revokes_the_family_and_warns_once(): void
    {
        $this->freezeTime();
        Log::spy();

        ['user' => $user] = $this->createUserWithUnit();
        ['plain' => $old] = $this->agedToken($user, 1380);

        $replacement = $this->apiPost('/api/token/refresh', [], $old)->assertOk()->json('token');
        $replacementId = (int) DB::table('personal_access_tokens')
            ->where('tokenable_id', $user->id)
            ->whereNull('revoked_at')
            ->value('id');

        $this->travel(61)->seconds();

        // Two replays: the revoke is idempotent, the warning is emitted once.
        $this->apiPost('/api/token/refresh', [], $old)->assertUnauthorized();
        $this->apiPost('/api/token/refresh', [], $old)->assertUnauthorized();

        // Every still-active family token is dead, including the replacement.
        $this->assertNotNull(
            DB::table('personal_access_tokens')->where('id', $replacementId)->value('revoked_at')
        );
        $this->assertSame(0, $this->activeTokenCount($user));
        $this->apiGet('/api/user', $replacement)->assertUnauthorized();

        Log::shouldHaveReceived('warning')
            ->withArgs(function ($message, $context): bool {
                return $message === 'api.token.reuse_detected'
                    && isset($context['token_id'], $context['user_id'], $context['family_id'], $context['detected_at']);
            })
            ->once();
    }

    public function test_reuse_revokes_only_its_own_family_and_logs_no_secrets(): void
    {
        $this->freezeTime();
        Log::spy();

        ['user' => $user] = $this->createUserWithUnit();
        ['plain' => $rotated, 'id' => $familyId] = $this->agedToken($user, 1380);

        // Second device / second login — a different chain for the same user.
        $otherFamily = $user->createToken('flutter-app', ['notifications:read']);
        // And a token of an entirely different account.
        ['user' => $stranger] = $this->createUserWithUnit();
        $strangerToken = $stranger->createToken('flutter-app', ['notifications:read']);

        $replacement = $this->apiPost('/api/token/refresh', [], $rotated)->assertOk()->json('token');

        $this->travel(61)->seconds();

        $this->apiPost('/api/token/refresh', [], $rotated)->assertUnauthorized();

        // Own family is dead…
        $this->assertSame(0, $this->activeTokenCount($user, $familyId));
        $this->apiGet('/api/user', $replacement)->assertUnauthorized();

        // …every other family and account is untouched.
        $this->assertSame(1, $this->activeTokenCount($user));
        $this->apiGet('/api/user', $otherFamily->plainTextToken)->assertOk();
        $this->apiGet('/api/user', $strangerToken->plainTextToken)->assertOk();

        Log::shouldHaveReceived('warning')
            ->withArgs(function ($message, $context) use ($rotated, $replacement): bool {
                $serialized = json_encode($context);

                return $message === 'api.token.reuse_detected'
                    && $serialized !== false
                    && ! str_contains($serialized, $rotated)
                    && ! str_contains($serialized, $replacement);
            })
            ->once();
    }

    public function test_logout_of_one_token_does_not_revoke_the_family(): void
    {
        Log::spy();

        ['user' => $user] = $this->createUserWithUnit();

        $loggedOut = $user->createToken('flutter-app', ['notifications:read']);
        $survivor = $user->createToken('flutter-app', ['notifications:read']);

        $this->apiPost('/api/logout', [], $loggedOut->plainTextToken)->assertNoContent();

        // Logout still hard-deletes only the caller's row (existing contract),
        // so there is no rotation tombstone to interpret as reuse.
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $loggedOut->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $survivor->accessToken->id]);

        // Replaying the logged-out token is a plain 401, not a family revoke.
        $this->apiPost('/api/token/refresh', [], $loggedOut->plainTextToken)->assertUnauthorized();
        $this->apiGet('/api/user', $survivor->plainTextToken)->assertOk();

        Log::shouldNotHaveReceived('warning');
    }

    public function test_revoked_tombstones_do_not_consume_the_login_cap(): void
    {
        config(['sanctum.max_tokens_per_user' => 3]);

        ['user' => $user] = $this->createUserWithUnit();

        // One live token (the oldest id) plus ten revoked tombstones newer
        // than it. Counting every row would evict the only live token.
        $live = $user->createToken('flutter-app', ['notifications:read']);

        for ($i = 0; $i < 10; $i++) {
            $tombstone = $user->createToken('flutter-app', ['notifications:read']);
            DB::table('personal_access_tokens')
                ->where('id', $tombstone->accessToken->id)
                ->update(['revoked_at' => now()]);
        }

        $this->postJson('/api/login', ['n_code' => $user->n_code, 'password' => 'password'])->assertOk();

        // 1 live before + 1 from login, both under the cap.
        $this->assertSame(2, $this->activeTokenCount($user));
        $this->apiGet('/api/user', $live->plainTextToken)->assertOk();
    }

    public function test_expired_and_unknown_tokens_do_not_trigger_a_family_revoke(): void
    {
        $this->freezeTime();
        Log::spy();

        ['user' => $user] = $this->createUserWithUnit();

        $live = $user->createToken('flutter-app', ['notifications:read']);

        $expired = $user->createToken('flutter-app', ['notifications:read']);
        DB::table('personal_access_tokens')->where('id', $expired->accessToken->id)->update([
            'created_at' => now()->subHours(25),
            'expires_at' => now()->subHour(),
        ]);

        $this->apiPost('/api/token/refresh', [], $expired->plainTextToken)->assertUnauthorized();
        $this->apiPost('/api/token/refresh', [], 'garbage-token')->assertUnauthorized();

        // A naturally expired row was never rotated: it must not revoke the
        // account's live family.
        $this->assertNull(
            DB::table('personal_access_tokens')->where('id', $live->accessToken->id)->value('revoked_at')
        );
        $this->apiGet('/api/user', $live->plainTextToken)->assertOk();
        Log::shouldNotHaveReceived('warning');
    }
}
