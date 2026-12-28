<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\MultiLatestValueController;
use App\Models\User;
use App\Models\ZabbixDevice;
use App\Services\ZabbixService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(MultiLatestValueController::class);

class MultiLatestValueControllerTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        // #1621: item ids are only accepted from the active-device allowlist.
        // These rows cover every id the tests below request.
        ZabbixDevice::factory()->create(['out_item_id' => '123', 'in_item_id' => null]);
        ZabbixDevice::factory()->create(['out_item_id' => '12', 'in_item_id' => '34']);
        ZabbixDevice::factory()->create(['out_item_id' => '20', 'in_item_id' => '30']);
    }

    private function authUser(): string
    {
        $user = User::factory()->create(['password' => Hash::make('password')]);
        $user->givePermissionTo('map');

        return $user->createToken('test-token', $user->getApiTokenAbilities())->plainTextToken;
    }

    /** @return array<int, string> */
    private function registryIds(): array
    {
        $ids = array_values(array_unique(ZabbixDevice::registeredItemIds()));
        sort($ids);

        return $ids;
    }

    /** @param  array<int, string>|null  $ids */
    private function canonicalKey(?array $ids = null): string
    {
        $ids ??= $this->registryIds();
        $ids = array_values(array_unique($ids));
        sort($ids);

        return 'multi_latest_all_'.sha1(implode('_', $ids));
    }

    public function test_returns_latest_values_for_given_item_ids(): void
    {
        $this->mock(ZabbixService::class, function ($mock) {
            $mock->shouldReceive('getLatestValues')
                ->once()
                ->with(['12', '20', '30', '34', '123'])
                ->andReturn([
                    '12' => 12.5,
                    '20' => 20.5,
                    '30' => 30.5,
                    '34' => 8.0,
                    '123' => 123.5,
                ]);
        });

        $response = $this->apiGet(
            '/api/zabbix/multi-latest?item_ids[]=12&item_ids[]=34',
            $this->authUser()
        );

        $response->assertStatus(200)
            ->assertExactJson(['12' => 12.5, '34' => 8.0])
            ->assertJsonMissingPath('20')
            ->assertJsonMissingPath('123');
    }

    public function test_validates_item_ids_is_required_array(): void
    {
        $response = $this->apiGet('/api/zabbix/multi-latest', $this->authUser());

        $response->assertStatus(422);
    }

    public function test_validates_item_ids_entries_are_strings(): void
    {
        // Passing a non-array value for item_ids should fail the 'array' rule.
        $response = $this->apiGet(
            '/api/zabbix/multi-latest?item_ids=not-an-array',
            $this->authUser()
        );

        $response->assertStatus(422);
    }

    public function test_rejects_a_non_numeric_item_id_before_touching_the_upstream(): void
    {
        // #1019 decision 1: item ids feed the canonical registry cache key,
        // so they must be numeric strings — validation runs BEFORE any
        // cache/lock/upstream access.
        $this->mock(ZabbixService::class, function ($mock) {
            $mock->shouldReceive('getLatestValues')->never();
        });

        $response = $this->apiGet(
            '/api/zabbix/multi-latest?item_ids[]=abc',
            $this->authUser()
        );

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['item_ids.0']);
    }

    public function test_rejects_item_ids_exceeding_max_limit(): void
    {
        $itemIds = array_map('strval', range(1, 101));

        $response = $this->apiGet(
            '/api/zabbix/multi-latest?'.http_build_query(['item_ids' => $itemIds]),
            $this->authUser()
        );

        $response->assertStatus(422);
    }

    public function test_rejects_item_id_exceeding_max_length(): void
    {
        // A numeric 65-character string passes the digits regex, so only the
        // max:64 rule rejects it — this is the length boundary, not a shape one.
        $longId = str_repeat('1', 65);

        $response = $this->apiGet(
            "/api/zabbix/multi-latest?item_ids[]={$longId}",
            $this->authUser()
        );

        $response->assertStatus(422);
    }

    public function test_accepts_exactly_100_item_ids(): void
    {
        // #1621: all 100 ids must be registered, so seed 50 devices covering
        // 1..100 before making the boundary request.
        $itemIds = array_map('strval', range(1, 100));
        foreach (array_chunk($itemIds, 2) as [$out, $in]) {
            ZabbixDevice::factory()->create(['out_item_id' => $out, 'in_item_id' => $in]);
        }

        $this->mock(ZabbixService::class, function ($mock) {
            $mock->shouldReceive('getLatestValues')
                ->once()
                ->andReturn([]);
        });

        $response = $this->apiGet(
            '/api/zabbix/multi-latest?'.http_build_query(['item_ids' => $itemIds]),
            $this->authUser()
        );

        $response->assertStatus(200);
    }

    public function test_rejects_a_list_containing_an_unregistered_item_id(): void
    {
        // #1621: fail-closed on the whole request — one unregistered id among
        // registered ones rejects everything, never a partial result.
        $this->mock(ZabbixService::class, function ($mock) {
            $mock->shouldReceive('getLatestValues')->never();
        });

        $response = $this->apiGet(
            '/api/zabbix/multi-latest?item_ids[]=12&item_ids[]=34&item_ids[]=999',
            $this->authUser()
        );

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['item_ids.2']);
    }

    public function test_rejects_a_list_of_only_unregistered_item_ids(): void
    {
        $this->mock(ZabbixService::class, function ($mock) {
            $mock->shouldReceive('getLatestValues')->never();
        });

        $response = $this->apiGet(
            '/api/zabbix/multi-latest?item_ids[]=900&item_ids[]=901',
            $this->authUser()
        );

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['item_ids.0', 'item_ids.1']);
    }

    public function test_accepts_a_registered_only_list_and_calls_the_upstream_once(): void
    {
        // #2471: one batched call over the whole sorted active registry, with
        // the response narrowed to the requested subset.
        $this->mock(ZabbixService::class, function ($mock) {
            $mock->shouldReceive('getLatestValues')
                ->once()
                ->with(['12', '20', '30', '34', '123'])
                ->andReturn([
                    '12' => 12.5,
                    '20' => 20.5,
                    '30' => 30.5,
                    '34' => 8.0,
                    '123' => 123.5,
                ]);
        });

        $this->apiGet(
            '/api/zabbix/multi-latest?item_ids[]=12&item_ids[]=34',
            $this->authUser()
        )
            ->assertStatus(200)
            ->assertExactJson(['12' => 12.5, '34' => 8.0]);
    }

    public function test_rejects_every_item_id_when_the_registry_is_empty(): void
    {
        // `Rule::in([])` always fails: an empty registry is fail-closed, never
        // "no allowlist configured, accept anything".
        ZabbixDevice::query()->delete();

        $this->mock(ZabbixService::class, function ($mock) {
            $mock->shouldReceive('getLatestValues')->never();
        });

        $response = $this->apiGet(
            '/api/zabbix/multi-latest?item_ids[]=12',
            $this->authUser()
        );

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['item_ids.0']);
    }

    public function test_returns_503_when_zabbix_fails(): void
    {
        $this->mock(ZabbixService::class, function ($mock) {
            $mock->shouldReceive('getLatestValues')
                ->once()
                ->andThrow(new \Exception('Zabbix connection failed'));
        });

        $response = $this->apiGet(
            '/api/zabbix/multi-latest?item_ids[]=123',
            $this->authUser()
        );

        $response->assertStatus(503)
            ->assertExactJson(['message' => 'Service temporarily unavailable'])
            ->assertJsonMissingPath('error');
    }

    public function test_a_malformed_upstream_reply_maps_to_503_and_is_not_cached(): void
    {
        // #1845: no mock — the real Http → ZabbixService → ServiceZabbixClient
        // chain must turn the malformed envelope into the 503 contract, and
        // the failed compute must not write anything to the cache.
        config(['services.zabbix.url' => 'http://zabbix.local/api_json_rpc.php', 'services.zabbix.token' => 'test-token']);
        Http::fake(['http://zabbix.local/api_json_rpc.php' => Http::response(['jsonrpc' => '2.0', 'id' => 1], 200)]);

        $response = $this->apiGet('/api/zabbix/multi-latest?item_ids[]=123', $this->authUser());

        $response->assertStatus(503)
            ->assertExactJson(['message' => 'Service temporarily unavailable'])
            ->assertJsonMissingPath('error');
        $this->assertNull(Cache::get($this->canonicalKey()));
    }

    // -----------------------------------------------------------
    //  رفتار کش (#741)
    // -----------------------------------------------------------

    public function test_a_second_request_is_served_from_the_cache(): void
    {
        // The cache-hit branch returns before the client is called at all —
        // the mock allows exactly one call across both requests. #2471's
        // canonical registry key (`multi_latest_all_<sha1>`) is the cache
        // entry; the response still contains only the requested item.
        $fullMap = [
            '12' => 12.5,
            '20' => 20.5,
            '30' => 30.5,
            '34' => 8.0,
            '123' => 123.5,
        ];

        $this->mock(ZabbixService::class, function ($mock) use ($fullMap) {
            $mock->shouldReceive('getLatestValues')
                ->once()
                ->with(['12', '20', '30', '34', '123'])
                ->andReturn($fullMap);
        });

        $url = '/api/zabbix/multi-latest?item_ids[]=123';
        $token = $this->authUser();

        $this->apiGet($url, $token)->assertStatus(200);

        $this->assertSame(
            $fullMap,
            Cache::get($this->canonicalKey()),
            'A successful fetch must be cached under the canonical registry key.'
        );

        $this->apiGet($url, $token)
            ->assertStatus(200)
            ->assertExactJson(['123' => 123.5])
            ->assertJsonMissingPath('12');
    }

    public function test_the_cache_key_is_order_independent(): void
    {
        // #2471: the key hashes the sorted active registry, so any subset,
        // order or duplicate request hits the same entry and Zabbix is called
        // once.
        $this->mock(ZabbixService::class, function ($mock) {
            $mock->shouldReceive('getLatestValues')
                ->once()
                ->with(['12', '20', '30', '34', '123'])
                ->andReturn([
                    '12' => 12.5,
                    '20' => 1.0,
                    '30' => 2.0,
                    '34' => 8.0,
                    '123' => 123.5,
                ]);
        });

        $token = $this->authUser();

        $this->apiGet('/api/zabbix/multi-latest?item_ids[]=30&item_ids[]=20', $token)
            ->assertStatus(200)
            ->assertExactJson(['20' => 1.0, '30' => 2.0]);

        $this->apiGet('/api/zabbix/multi-latest?item_ids[]=20&item_ids[]=30', $token)
            ->assertStatus(200)
            ->assertExactJson(['20' => 1.0, '30' => 2.0]);

        $this->assertNotNull(Cache::get($this->canonicalKey()));
    }

    public function test_registry_save_produces_a_fresh_cache_key(): void
    {
        // #2471: adding an active device changes the canonical registry hash,
        // so the next request misses and fetches the new batched set.
        $this->mock(ZabbixService::class, function ($mock) {
            $mock->shouldReceive('getLatestValues')
                ->once()
                ->with(['12', '20', '30', '34', '123'])
                ->andReturn(['123' => 1.5, '12' => 12.5, '20' => 20.5, '30' => 30.5, '34' => 8.0]);
        });

        $url = '/api/zabbix/multi-latest?item_ids[]=123';
        $token = $this->authUser();

        $oldKey = $this->canonicalKey();
        $this->apiGet($url, $token)->assertExactJson(['123' => 1.5]);

        ZabbixDevice::factory()->create(['out_item_id' => '500', 'in_item_id' => null]);
        $newRegistry = $this->registryIds();
        $this->assertContains('500', $newRegistry);
        $newKey = $this->canonicalKey($newRegistry);
        $this->assertNotSame($oldKey, $newKey);

        $this->app->instance(ZabbixService::class, Mockery::mock(ZabbixService::class, function ($mock) use ($newRegistry) {
            $mock->shouldReceive('getLatestValues')
                ->once()
                ->with($newRegistry)
                ->andReturn(array_fill_keys($newRegistry, 2.5));
        }));

        $this->apiGet($url, $token)
            ->assertStatus(200)
            ->assertExactJson(['123' => 2.5])
            ->assertJsonMissingPath('500');
        $this->assertNotNull(Cache::get($newKey));
    }

    public function test_registry_delete_produces_a_fresh_cache_key(): void
    {
        // #2471: removing an active device changes the canonical hash too.
        $extra = ZabbixDevice::factory()->create(['out_item_id' => '500', 'in_item_id' => null]);

        $withExtra = $this->registryIds();
        $this->mock(ZabbixService::class, function ($mock) use ($withExtra) {
            $mock->shouldReceive('getLatestValues')
                ->once()
                ->with($withExtra)
                ->andReturn(array_fill_keys($withExtra, 1.5));
        });

        $url = '/api/zabbix/multi-latest?item_ids[]=123';
        $token = $this->authUser();

        $oldKey = $this->canonicalKey($withExtra);
        $this->apiGet($url, $token)->assertExactJson(['123' => 1.5]);

        $extra->delete();
        $withoutExtra = $this->registryIds();
        $this->assertNotContains('500', $withoutExtra);
        $newKey = $this->canonicalKey($withoutExtra);
        $this->assertNotSame($oldKey, $newKey);

        $this->app->instance(ZabbixService::class, Mockery::mock(ZabbixService::class, function ($mock) use ($withoutExtra) {
            $mock->shouldReceive('getLatestValues')
                ->once()
                ->with($withoutExtra)
                ->andReturn(array_fill_keys($withoutExtra, 3.5));
        }));

        $this->apiGet($url, $token)
            ->assertStatus(200)
            ->assertExactJson(['123' => 3.5]);
        $this->assertNotNull(Cache::get($newKey));
    }

    public function test_registry_with_more_than_100_items_is_fetched_in_one_batch(): void
    {
        // #2471: the request cap (100) bounds `item_ids`, but the canonical
        // compute must fetch the whole >100-item registry in a single batched
        // `item.get` and still narrow the response to the requested ids.
        for ($i = 0; $i < 25; $i++) {
            ZabbixDevice::factory()->create([
                'out_item_id' => (string) (1000 + $i),
                'in_item_id' => (string) (2000 + $i),
                'signal_item_id' => (string) (3000 + $i),
                'frequency_item_id' => (string) (4000 + $i),
                'response_item_id' => (string) (5000 + $i),
            ]);
        }

        $registry = $this->registryIds();
        $this->assertGreaterThan(100, count($registry));

        $fullMap = array_fill_keys($registry, 1.5);
        $this->mock(ZabbixService::class, function ($mock) use ($registry, $fullMap) {
            $mock->shouldReceive('getLatestValues')
                ->once()
                ->with($registry)
                ->andReturn($fullMap);
        });

        $response = $this->apiGet(
            '/api/zabbix/multi-latest?item_ids[]=12&item_ids[]=1000',
            $this->authUser()
        );

        $response->assertStatus(200)
            ->assertExactJson(['12' => 1.5, '1000' => 1.5])
            ->assertJsonMissingPath('2000');
    }

    public function test_a_failure_is_never_written_to_the_cache(): void
    {
        // The whole reason remember() was split into get/put: a broken Zabbix
        // must not pin its own 503 for the TTL. Assert the behaviour a user
        // sees — the next request retries — not the cache key.
        $this->mock(ZabbixService::class, function ($mock) {
            $mock->shouldReceive('getLatestValues')
                ->once()
                ->andThrow(new \Exception('Zabbix connection failed'));
        });

        $url = '/api/zabbix/multi-latest?item_ids[]=123';
        $token = $this->authUser();

        $this->apiGet($url, $token)->assertStatus(503);

        $this->assertNull(
            Cache::get($this->canonicalKey()),
            'A failed fetch must not be cached.'
        );
    }

    public function test_a_recovered_zabbix_is_served_on_the_next_request(): void
    {
        // The user-visible consequence of the rule above: after Zabbix comes
        // back, the very next request returns data — no waiting out a TTL.
        $this->mock(ZabbixService::class, function ($mock) {
            $mock->shouldReceive('getLatestValues')
                ->once()
                ->andThrow(new \Exception('Zabbix connection failed'));
        });

        $url = '/api/zabbix/multi-latest?item_ids[]=123';
        $token = $this->authUser();

        $this->apiGet($url, $token)->assertStatus(503);

        // Zabbix is healthy again for the retry.
        $this->app->instance(ZabbixService::class, $recovered = new class extends ZabbixService
        {
            public function __construct() {}

            public function getInterfaceTraffic($itemId, $duration = 3600)
            {
                return [];
            }

            public function getLatestValues(array $itemIds): array
            {
                return ['123' => 7.5];
            }
        });

        $this->apiGet($url, $token)
            ->assertStatus(200)
            ->assertJson(['123' => 7.5]);
    }
}
