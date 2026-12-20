<?php

namespace Tests\Feature;

use App\Console\Commands\SyncZabbix;
use App\Jobs\SyncZabbixJob;
use App\Models\ZabbixSyncLog;
use App\Services\Zabbix\ZabbixClient;
use App\Services\Zabbix\ZabbixResult;
use App\Services\ZabbixService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

covers(SyncZabbix::class);

uses(TestCase::class, RefreshDatabase::class);

// Coverage gap (#494): the existing ScheduledJobInfrastructureTest only
// smoke-runs `zabbix:sync` against a real (missing) Zabbix. These tests pin
// down all four exit paths with a mocked client: unconfigured IDs, out fetch
// failure, in fetch failure and the happy path. The command depends on the
// ZabbixClient boundary (#1411), so we replace that binding directly.
//
// #1935: the manual command must have the same effect as SyncZabbixJob — a
// success writes the shared traffic cache AND a success row; every failure
// writes a failure row and leaves the cache untouched. The old success test
// asserted only exit code and output, which pinned the bug (a "success" that
// stored nothing).

beforeEach(function () {
    // #2411: legacy suite exercises the Zabbix-enabled surface.
    config(['features.zabbix' => true]);
    $this->seed(PermissionSeeder::class);
    Cache::flush();
    config()->set('services.zabbix.out_item_id', null);
    config()->set('services.zabbix.in_item_id', null);
});

test('sync exits 1 and warns when item ids are not configured', function () {
    // Client must never be touched in this path.
    app()->instance(ZabbixClient::class, \Mockery::mock(ZabbixClient::class));

    $exitCode = Artisan::call('zabbix:sync');

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('not configured')
        ->and(Cache::missing(SyncZabbixJob::CACHE_KEY))->toBeTrue();

    $this->assertDatabaseHas('zabbix_sync_logs', [
        'success' => false,
        'error' => 'Zabbix item IDs not configured',
    ]);
});

test('sync exits 1 when zabbix fetch fails', function () {
    config()->set('services.zabbix.out_item_id', '100');
    config()->set('services.zabbix.in_item_id', '200');

    $mock = \Mockery::mock(ZabbixClient::class);
    $mock->shouldReceive('traffic')->with('100')
        ->andReturn(ZabbixResult::fail('timeout', 'timed out'));
    app()->instance(ZabbixClient::class, $mock);

    $exitCode = Artisan::call('zabbix:sync');

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('timed out')
        ->and(Cache::missing(SyncZabbixJob::CACHE_KEY))->toBeTrue();

    $this->assertDatabaseHas('zabbix_sync_logs', [
        'success' => false,
        'error' => 'Zabbix out traffic fetch failed (timeout): timed out',
    ]);
});

test('sync exits 1 when the in fetch fails after a successful out fetch', function () {
    config()->set('services.zabbix.out_item_id', '100');
    config()->set('services.zabbix.in_item_id', '200');

    $mock = \Mockery::mock(ZabbixClient::class);
    $mock->shouldReceive('traffic')->with('100')->andReturn(ZabbixResult::success([
        ['clock' => 1700000000, 'value' => '10'],
    ]));
    $mock->shouldReceive('traffic')->with('200')
        ->andReturn(ZabbixResult::fail('timeout', 'timed out'));
    app()->instance(ZabbixClient::class, $mock);

    $exitCode = Artisan::call('zabbix:sync');

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('timed out')
        // No partial write: the out data fetched before the failure is dropped.
        ->and(Cache::missing(SyncZabbixJob::CACHE_KEY))->toBeTrue();

    expect(ZabbixSyncLog::query()->count())->toBe(1);
    $this->assertDatabaseHas('zabbix_sync_logs', [
        'success' => false,
        'error' => 'Zabbix in traffic fetch failed (timeout): timed out',
    ]);
});

test('sync exits 0 and stores the merged traffic with a success row', function () {
    config()->set('services.zabbix.out_item_id', '100');
    config()->set('services.zabbix.in_item_id', '200');

    $mock = \Mockery::mock(ZabbixClient::class);
    $mock->shouldReceive('traffic')->with('100')->andReturn(ZabbixResult::success([
        ['clock' => 1700000000, 'value' => '10'],
        ['clock' => 1700000060, 'value' => '20'],
    ]));
    $mock->shouldReceive('traffic')->with('200')->andReturn(ZabbixResult::success([
        ['clock' => 1700000000, 'value' => '5'],
    ]));
    app()->instance(ZabbixClient::class, $mock);

    $exitCode = Artisan::call('zabbix:sync');
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Fetched 3 traffic records.')
        ->and($output)->toContain('Zabbix sync complete.')
        ->and(Cache::get(SyncZabbixJob::CACHE_KEY))->toBe([
            ['clock' => 1700000000, 'value' => '10'],
            ['clock' => 1700000060, 'value' => '20'],
            ['clock' => 1700000000, 'value' => '5'],
        ]);

    $this->assertDatabaseHas('zabbix_sync_logs', ['success' => true]);
    expect(ZabbixSyncLog::query()->count())->toBe(1);
});

test('sync branches on a failure wrapped from a throwing service', function () {
    // Executable proof that ServiceZabbixClient's compatibility with a bound
    // ZabbixService mock survives the re-route, and that the command no longer
    // needs its own catch (\Throwable).
    config()->set('services.zabbix.out_item_id', '100');
    config()->set('services.zabbix.in_item_id', '200');

    $service = \Mockery::mock(ZabbixService::class);
    $service->shouldReceive('getInterfaceTraffic')
        ->andThrow(new \RuntimeException('connection refused'));
    app()->instance(ZabbixService::class, $service);

    $exitCode = Artisan::call('zabbix:sync');

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('connection refused')
        ->and(Cache::missing(SyncZabbixJob::CACHE_KEY))->toBeTrue();

    $this->assertDatabaseHas('zabbix_sync_logs', [
        'success' => false,
        'error' => 'Zabbix out traffic fetch failed (connection): connection refused',
    ]);
});
