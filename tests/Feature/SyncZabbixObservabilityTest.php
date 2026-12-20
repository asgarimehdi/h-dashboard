<?php

namespace Tests\Feature;

use App\Jobs\SyncZabbixJob;
use App\Models\ZabbixSyncLog;
use App\Services\Zabbix\ZabbixClient;
use App\Services\Zabbix\ZabbixResult;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Mockery;
use RuntimeException;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(SyncZabbixJob::class);

/**
 * #740 — the sync job's failures must be visible without reading logs:
 * a persistent row per run and a dashboard banner that tells healthy sync
 * apart from stale cache.
 */
class SyncZabbixObservabilityTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // #2411: legacy suite exercises the Zabbix-enabled surface.
        config(['features.zabbix' => true]);
        Session::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();

        // The real service casts config to string properties; give it values
        // so constructing it never TypeErrors, even where it is never used.
        config([
            'services.zabbix.url' => 'http://zabbix.test/api_jsonrpc.php',
            'services.zabbix.token' => 'test-token',
            'services.zabbix.out_item_id' => '100',
            'services.zabbix.in_item_id' => '200',
        ]);
    }

    protected function tearDown(): void
    {
        // Parent first: the RefreshDatabase rollback must not be skipped when
        // Mockery::close() reports an unmet expectation — an open test
        // transaction deadlocks the next test's database preparation.
        parent::tearDown();
        Mockery::close();
    }

    // -----------------------------------------------------------
    //  رکورد هر اجرا
    // -----------------------------------------------------------

    public function test_successful_run_records_a_success_row(): void
    {
        $zabbix = Mockery::mock(ZabbixClient::class);
        $zabbix->shouldReceive('traffic')->with('100')
            ->andReturn(ZabbixResult::success([['x' => 1, 'y' => 1.5]]))->once();
        $zabbix->shouldReceive('traffic')->with('200')
            ->andReturn(ZabbixResult::success([['x' => 1, 'y' => 0.5]]))->once();

        (new SyncZabbixJob)->handle($zabbix);

        $this->assertDatabaseHas('zabbix_sync_logs', [
            'success' => true,
        ]);
        $this->assertNotNull(ZabbixSyncLog::first()?->ran_at);

        $this->assertSame(
            [['x' => 1, 'y' => 1.5], ['x' => 1, 'y' => 0.5]],
            Cache::get('zabbix_traffic_data')
        );
    }

    public function test_failed_out_fetch_records_a_failure_row_and_caches_nothing(): void
    {
        // A transport failure is a value now, not an exception: the job must
        // branch on it or it would cache an empty array and log a success (#1411).
        $zabbix = Mockery::mock(ZabbixClient::class);
        $zabbix->shouldReceive('traffic')->with('100')
            ->andReturn(ZabbixResult::fail('connection', 'Zabbix API HTTP error: 503'))->once();
        $zabbix->shouldNotReceive('traffic')->with('200');

        (new SyncZabbixJob)->handle($zabbix);

        $this->assertSame(1, ZabbixSyncLog::count());
        $log = ZabbixSyncLog::firstOrFail();
        $this->assertFalse($log->success);
        $this->assertStringContainsString('connection', (string) $log->error);
        $this->assertStringContainsString('Zabbix API HTTP error: 503', (string) $log->error);
        $this->assertSame(0, ZabbixSyncLog::where('success', true)->count());
        $this->assertTrue(Cache::missing('zabbix_traffic_data'));
    }

    public function test_failed_in_fetch_after_a_successful_out_does_not_cache_partial_data(): void
    {
        // Proves the branch sits after EACH call, not only after the first.
        $zabbix = Mockery::mock(ZabbixClient::class);
        $zabbix->shouldReceive('traffic')->with('100')
            ->andReturn(ZabbixResult::success([['x' => 1, 'y' => 1.5]]))->once();
        $zabbix->shouldReceive('traffic')->with('200')
            ->andReturn(ZabbixResult::fail('timeout', 'timed out'))->once();

        (new SyncZabbixJob)->handle($zabbix);

        $this->assertSame(1, ZabbixSyncLog::count());
        $log = ZabbixSyncLog::firstOrFail();
        $this->assertFalse($log->success);
        $this->assertStringContainsString('timeout', (string) $log->error);
        $this->assertStringContainsString('timed out', (string) $log->error);
        $this->assertSame(0, ZabbixSyncLog::where('success', true)->count());
        $this->assertTrue(Cache::missing('zabbix_traffic_data'));
    }

    public function test_a_malformed_out_reply_records_an_invalid_response_failure_and_caches_nothing(): void
    {
        // #2062: the real Http → ZabbixService → ServiceZabbixClient chain, not
        // a hand-built ZabbixResult. A 200 envelope with neither result nor
        // error must reach the job as invalid_response — before the guard it
        // was an empty success, so this row and the missing cache are the
        // regression.
        Http::fake([
            'http://zabbix.test/api_jsonrpc.php' => Http::response(['jsonrpc' => '2.0', 'id' => 1], 200),
        ]);

        (new SyncZabbixJob)->handle(app(ZabbixClient::class));

        $this->assertSame(1, ZabbixSyncLog::count());
        $log = ZabbixSyncLog::firstOrFail();
        $this->assertFalse($log->success);
        $this->assertStringContainsString('invalid_response', (string) $log->error);
        $this->assertStringContainsString('out', (string) $log->error);
        $this->assertSame(0, ZabbixSyncLog::where('success', true)->count());
        $this->assertTrue(Cache::missing('zabbix_traffic_data'));
    }

    public function test_unconfigured_skip_records_a_failure_row(): void
    {
        // Used to be a warning nobody read — now a visible failed run (#740).
        config(['services.zabbix.out_item_id' => null]);

        (new SyncZabbixJob)->handle(Mockery::mock(ZabbixClient::class));

        $log = ZabbixSyncLog::first();
        $this->assertNotNull($log);
        $this->assertFalse($log->success);
        $this->assertStringContainsString('not configured', (string) $log->error);
    }

    public function test_terminal_failure_records_a_failure_row(): void
    {
        (new SyncZabbixJob)->failed(new RuntimeException('connection refused'));

        $log = ZabbixSyncLog::first();
        $this->assertNotNull($log);
        $this->assertFalse($log->success);
        $this->assertSame('connection refused', $log->error);
    }

    // -----------------------------------------------------------
    //  ویجت داشبورد
    // -----------------------------------------------------------

    public function test_dashboard_shows_a_healthy_sync(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['kargozini']);
        Cache::put('zabbix_traffic_data', [['x' => 1, 'y' => 1.0]], now()->addMinutes(5));

        ZabbixSyncLog::create(['success' => true, 'ran_at' => now()]);

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('sync زیبکس سالم');
    }

    public function test_dashboard_tells_a_single_failure_apart_and_flags_stale_cache(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['kargozini']);
        // The cache still serves old numbers while sync is broken — the
        // banner must say so instead of looking healthy (#740).
        Cache::put('zabbix_traffic_data', [['x' => 1, 'y' => 1.0]], now()->addMinutes(5));

        ZabbixSyncLog::create([
            'success' => false,
            'error' => 'connection refused',
            'ran_at' => now(),
        ]);

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('sync زیبکس ناموفق')
            ->assertDontSee('بار متوالی')
            ->assertSee('نمایش از کش قدیمی')
            ->assertDontSee('sync زیبکس سالم');
    }

    public function test_dashboard_flags_a_stopped_scheduler_as_stale(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['kargozini']);

        // Last run succeeded, but half an hour ago — the queue/scheduler
        // stopped running, which "success" alone would hide forever.
        ZabbixSyncLog::create([
            'success' => true,
            'ran_at' => now()->subMinutes(30),
        ]);

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('آخرین sync زیبکس قدیمی است')
            ->assertDontSee('sync زیبکس سالم');
    }

    public function test_dashboard_hides_the_banner_before_the_first_run(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['kargozini']);

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertDontSee('sync زیبکس');
    }

    public function test_the_streak_column_is_gone_and_failure_rows_carry_no_streak(): void
    {
        $this->assertFalse(Schema::hasColumn('zabbix_sync_logs', 'consecutive_failures'));

        (new SyncZabbixJob)->failed(new RuntimeException('boom'));

        $log = ZabbixSyncLog::query()->firstOrFail();

        $this->assertSame(
            ['id', 'success', 'error', 'ran_at'],
            Schema::getColumnListing('zabbix_sync_logs')
        );
        $this->assertArrayNotHasKey('consecutive_failures', $log->getAttributes());
    }
}
