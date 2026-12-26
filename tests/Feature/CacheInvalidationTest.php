<?php

namespace Tests\Feature;

use App\Models\Hardware;
use App\Models\User;
use App\Services\CacheInvalidationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(CacheInvalidationService::class);

uses(InteractsWithTestSetup::class);
uses(TestCase::class, RefreshDatabase::class);

it('increments cache version on hardware create', function () {
    $this->assertCacheInvalidated('hardware_stats');
    $this->createHardware(['pc_name' => 'Test']);
});

it('invalidates GIS cache on hardware import', function () {
    Cache::set('gis_version', 1);
    Hardware::flushStatsCache();
    expect(Cache::get('gis_version'))->toBeGreaterThan(1);
});

it('detects N+1 queries in hardware list', function () {
    // Build the user outside the measured closure: factory setup issues its
    // own queries (unit/lookup seeds, person, user) which must not count toward
    // the N+1 assertion for the hardware list endpoint itself.
    $user = User::factory()->create();

    // Expected: 1) accessible-units lookup, 2) hardware list (paginated count +
    // data), 3) eager-loaded person/unit. No per-row query => no N+1.
    $this->assertNoNPlusOne(function () use ($user) {
        $this->actingAs($user)->getJson('/api/hardware');
    }, 4);
});

it('increments exactly once outside an explicit transaction', function () {
    $service = app(CacheInvalidationService::class);
    $before = $service->getVersion('gis');

    $next = $service->increment('gis');

    expect($next)->toBe($before + 1)
        ->and($service->getVersion('gis'))->toBe($before + 1);
});

it('schedules a second bump after an explicit transaction commits', function () {
    $service = app(CacheInvalidationService::class);
    Cache::set('gis_version', 10);

    DB::transaction(function () use ($service) {
        expect($service->increment('gis'))->toBe(11)
            ->and($service->getVersion('gis'))->toBe(11);
    });

    expect($service->getVersion('gis'))->toBe(12);
});

it('does not serve a stale value pinned under the new version before commit', function () {
    $service = app(CacheInvalidationService::class);
    Cache::set('gis_version', 10);

    DB::transaction(function () use ($service) {
        $service->increment('gis');

        $stale = $service->remember('gis', 'scope-a', fn () => 'stale-value', 60);
        expect($stale)->toBe('stale-value');
    });

    $fresh = $service->remember('gis', 'scope-a', fn () => 'fresh-value', 60);

    expect($fresh)->toBe('fresh-value');
});

it('does not bump again when the transaction rolls back', function () {
    $service = app(CacheInvalidationService::class);
    Cache::set('gis_version', 10);

    expect(fn () => DB::transaction(function () use ($service) {
        expect($service->increment('gis'))->toBe(11);
        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class);

    expect($service->getVersion('gis'))->toBe(11);
});

it('defers the second bump until the outermost explicit transaction commits', function () {
    $service = app(CacheInvalidationService::class);
    Cache::set('gis_version', 10);

    DB::transaction(function () use ($service) {
        DB::transaction(function () use ($service) {
            expect($service->increment('gis'))->toBe(11);
        });

        expect($service->getVersion('gis'))->toBe(11);
    });

    expect($service->getVersion('gis'))->toBe(12);
});

it('does not double bump when DB::afterCommit executes synchronously', function () {
    $service = app(CacheInvalidationService::class);
    Cache::set('notifications_version', 10);

    DB::afterCommit(function () use ($service) {
        $service->increment('notifications');
    });

    expect($service->getVersion('notifications'))->toBe(11);
});

it('does not double bump when a DB::afterCommit callback increments the service', function () {
    $service = app(CacheInvalidationService::class);
    Cache::set('notifications_version', 10);

    DB::transaction(function () use ($service) {
        DB::afterCommit(function () use ($service) {
            $service->increment('notifications');
        });

        expect($service->getVersion('notifications'))->toBe(10);
    });

    expect($service->getVersion('notifications'))->toBe(11);
});

it('flushes a repeated batch increment once immediately and once after commit', function () {
    $service = app(CacheInvalidationService::class);
    Cache::set('report_tickets_version', 10);
    Cache::set('gis_version', 10);

    DB::transaction(function () use ($service) {
        $service->batch(function () use ($service) {
            $service->increment('report_tickets');
            $service->increment('report_tickets');
            $service->increment('gis');
        });

        expect($service->getVersion('report_tickets'))->toBe(11)
            ->and($service->getVersion('gis'))->toBe(11);
    });

    expect($service->getVersion('report_tickets'))->toBe(12)
        ->and($service->getVersion('gis'))->toBe(12);
});
