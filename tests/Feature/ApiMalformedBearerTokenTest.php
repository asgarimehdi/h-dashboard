<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2479 — malformed Bearer-token ids must never reach Sanctum's bigint lookup.
 *
 * The Sanctum guard already rejects non-digit ids via `ctype_digit`, but an
 * all-digit id above the PostgreSQL bigint ceiling still produced SQLSTATE
 * 22003 (500). Every malformed credential must instead return the same
 * generic, byte-identical 401 as an unknown token.
 */
#[CoversNothing]
class ApiMalformedBearerTokenTest extends TestCase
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
     * @return array<string, array{string}>
     */
    public static function malformedBearerTokenProvider(): array
    {
        return [
            'non-numeric id' => ['abc|whatever'],
            'empty id' => ['|whatever'],
            'decimal id' => ['1.5|whatever'],
            'negative id' => ['-1|whatever'],
            'plus sign id' => ['+123|whatever'],
            'leading space id' => [' 1|whatever'],
            'trailing space id' => ['1 |whatever'],
            'zero id' => ['0|whatever'],
            'unknown numeric id' => ['999999999|whatever'],
            'no pipe' => ['nopipe'],
            'empty secret' => ['1|'],
            'multiple pipes' => ['1|a|b'],
            'long leading zeros' => ['00000000000000000001|whatever'],
            'bigint overflow' => ['9223372036854775808|whatever'],
            'twenty digit id' => ['99999999999999999999|whatever'],
            'thirty digit id' => ['123456789012345678901234567890|whatever'],
            'overflow with multiple pipes' => ['99999999999999999999|a|b'],
        ];
    }

    #[DataProvider('malformedBearerTokenProvider')]
    public function test_malformed_bearer_token_ids_return_the_generic_401(string $token): void
    {
        $unknownIdResponse = $this->apiGet('/api/me', '999999999|whatever');
        $unknownIdResponse->assertUnauthorized();

        $expectedBody = (string) $unknownIdResponse->getContent();
        $this->assertSame('{"message":"Unauthenticated."}', $expectedBody);

        $response = $this->apiGet('/api/me', $token);

        $response->assertUnauthorized();
        $this->assertSame($expectedBody, (string) $response->getContent());
    }

    public function test_valid_minted_token_still_authenticates(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $token = $this->createApiToken($user);

        $this->apiGet('/api/me', $token)
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }
}
