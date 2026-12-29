<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\MultiLatestValueController;
use App\Models\ZabbixDevice;
use App\Services\ZabbixService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Mockery;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(MultiLatestValueController::class);

class MultiLatestValueApiTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
        Session::flush();

        // #1621: item ids are only accepted from the active-device allowlist.
        // 100/200 are used by the values test; 999 is registered so the
        // "missing item" test still reaches the upstream and can assert null.
        ZabbixDevice::factory()->create(['out_item_id' => '100', 'in_item_id' => '200']);
        ZabbixDevice::factory()->create(['out_item_id' => '999', 'in_item_id' => null]);
    }

    protected function tearDown(): void
    {
        // Parent first: the RefreshDatabase rollback must not be skipped when
        // Mockery::close() reports an unmet expectation — an open test
        // transaction deadlocks the next test's database preparation.
        parent::tearDown();
        Mockery::close();
    }

    public function test_unauthenticated_user_cannot_access_multi_latest(): void
    {
        $response = $this->getJson('/api/zabbix/multi-latest?item_ids[]=1');

        $response->assertStatus(401);
    }

    public function test_multi_latest_requires_item_ids(): void
    {
        ['user' => $user] = $this->createUserWithUnit(permissions: ['map']);
        $token = $user->createToken('test-token', $user->getApiTokenAbilities())->plainTextToken;
        $response = $this->apiGet('/api/zabbix/multi-latest', $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['item_ids']);
    }

    public function test_multi_latest_requires_item_ids_to_be_array(): void
    {
        ['user' => $user] = $this->createUserWithUnit(permissions: ['map']);
        $token = $user->createToken('test-token', $user->getApiTokenAbilities())->plainTextToken;
        $response = $this->apiGet('/api/zabbix/multi-latest?item_ids=notanarray', $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['item_ids']);
    }

    public function test_multi_latest_returns_values(): void
    {
        ['user' => $user] = $this->createUserWithUnit(permissions: ['map']);

        // #2471: the cache compute covers the whole active registry in one
        // batched call; the response is narrowed to the requested subset.
        $mock = Mockery::mock(ZabbixService::class);
        $mock->shouldReceive('getLatestValues')->once()->with(['100', '200', '999'])->andReturn([
            '100' => 1.5,
            '200' => 2.3,
            '999' => 9.9,
        ]);
        $this->app->instance(ZabbixService::class, $mock);

        $token = $user->createToken('test-token', $user->getApiTokenAbilities())->plainTextToken;
        $response = $this->apiGet('/api/zabbix/multi-latest?item_ids[]=100&item_ids[]=200', $token);

        $response->assertStatus(200)
            ->assertJson(['100' => 1.5, '200' => 2.3])
            ->assertJsonMissingPath('999');
    }

    public function test_multi_latest_returns_null_for_missing_items(): void
    {
        // #1621: the allowlist narrows what "missing" means — the id must be
        // registered (seeded as 999 in setUp) but unknown to Zabbix, which
        // still maps to null. An id on no device never reaches this path; it
        // is rejected during validation instead.
        ['user' => $user] = $this->createUserWithUnit(permissions: ['map']);

        $mock = Mockery::mock(ZabbixService::class);
        $mock->shouldReceive('getLatestValues')->once()->with(['100', '200', '999'])->andReturn([
            '100' => 1.5,
            '200' => 2.3,
            '999' => null,
        ]);
        $this->app->instance(ZabbixService::class, $mock);

        $token = $user->createToken('test-token', $user->getApiTokenAbilities())->plainTextToken;
        $response = $this->apiGet('/api/zabbix/multi-latest?item_ids[]=999', $token);

        $response->assertStatus(200)
            ->assertExactJson(['999' => null])
            ->assertJsonMissingPath('100')
            ->assertJsonMissingPath('200');
    }

    public function test_multi_latest_subsets_and_duplicates_share_one_canonical_cache_entry(): void
    {
        // #2471: `[x]`, `[x,y]` and `[x,x]` in the same 240s window must
        // resolve to one upstream `item.get`; each response contains only the
        // requested deduped keys (never the other registered items).
        ['user' => $user] = $this->createUserWithUnit(permissions: ['map']);

        $mock = Mockery::mock(ZabbixService::class);
        $mock->shouldReceive('getLatestValues')->once()->with(['100', '200', '999'])->andReturn([
            '100' => 1.5,
            '200' => 2.3,
            '999' => 9.9,
        ]);
        $this->app->instance(ZabbixService::class, $mock);

        $token = $user->createToken('test-token', $user->getApiTokenAbilities())->plainTextToken;

        $this->apiGet('/api/zabbix/multi-latest?item_ids[]=100', $token)
            ->assertStatus(200)
            ->assertExactJson(['100' => 1.5])
            ->assertJsonMissingPath('200')
            ->assertJsonMissingPath('999');

        $this->apiGet('/api/zabbix/multi-latest?item_ids[]=100&item_ids[]=200', $token)
            ->assertStatus(200)
            ->assertExactJson(['100' => 1.5, '200' => 2.3])
            ->assertJsonMissingPath('999');

        $this->apiGet('/api/zabbix/multi-latest?item_ids[]=100&item_ids[]=100', $token)
            ->assertStatus(200)
            ->assertExactJson(['100' => 1.5])
            ->assertJsonMissingPath('200')
            ->assertJsonMissingPath('999');
    }

    public function test_multi_latest_rejects_an_unregistered_item_id_before_touching_the_upstream(): void
    {
        $mock = Mockery::mock(ZabbixService::class);
        $mock->shouldReceive('getLatestValues')->never();
        $this->app->instance(ZabbixService::class, $mock);

        ['user' => $user] = $this->createUserWithUnit(permissions: ['map']);
        $token = $user->createToken('test-token', $user->getApiTokenAbilities())->plainTextToken;

        $response = $this->apiGet('/api/zabbix/multi-latest?item_ids[]=100&item_ids[]=555', $token);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['item_ids.1']);
    }
}
