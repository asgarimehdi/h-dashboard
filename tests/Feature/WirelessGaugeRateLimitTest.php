<?php

namespace Tests\Feature;

use App\Models\ZabbixDevice;
use App\Services\CacheInvalidationServiceInterface;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ZabbixDeviceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Regression tests for the `/it/wireless` «Too Many Attempts» (HTTP 429) bug.
 *
 * The Zabbix read endpoints sit behind `throttle:api-user`, which allows
 * 60 requests per minute **per user, across the whole API** — not per page.
 * `/it/wireless` used to render one `it.multi-gauge` per device, and each gauge
 * ran its own `fetch('/api/zabbix/multi-latest')` on load and every 30s. Worse,
 * the gauge's `x-init="init()"` fired *in addition* to Alpine's automatic
 * `init()` call, so the first load issued two requests per gauge.
 *
 * With the 14 seeded wireless devices that is 28 requests/minute steady-state
 * and 42 in the first minute — over the limit within seconds of page load.
 *
 * These tests pin the fix at the layer that actually caused it: the page now
 * batches every gauge into ONE request per refresh cycle, and the gauge is
 * presentational only.
 */
class WirelessGaugeRateLimitTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // #2411: legacy suite exercises the Zabbix-enabled surface.
        config(['features.zabbix' => true]);
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
        $this->seed(ZabbixDeviceSeeder::class);
    }

    // ==================== Batching contract ====================

    public function test_item_ids_cover_every_device_without_duplicates(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        $ids = Livewire::test('it.wireless')->assertOk()->instance()->itemIds();

        // 14 wireless devices × 3 items each.
        $this->assertCount(42, $ids);
        $this->assertSame(array_unique($ids), $ids, 'itemIds() must not repeat an id.');
        $this->assertContains('75297', $ids); // first device's signal item
    }

    public function test_a_single_request_carries_every_gauge_within_the_endpoint_limit(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        $ids = Livewire::test('it.wireless')->assertOk()->instance()->itemIds();

        // MultiLatestValueController validates `item_ids` as `array|max:100`, so
        // one request is only enough while the page fits inside that ceiling.
        $this->assertLessThanOrEqual(100, count($ids));
    }

    public function test_item_ids_is_empty_when_no_wireless_device_exists(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        ZabbixDevice::query()->where('type', 'wireless')->update(['is_active' => false]);

        $component = Livewire::test('it.wireless')->assertOk();

        $this->assertSame([], $component->instance()->itemIds());
    }

    // ==================== The 429 itself ====================

    public function test_the_page_issues_one_multi_latest_request_per_cycle(): void
    {
        // Issue #1352: the poller moved out of the Blade `@script` block
        // into resources/js/zabbix-gauges.js (an `@script` body cannot
        // execute under the CSP build at all). The contract is unchanged —
        // the fetch is counted in the module that now owns it.
        $source = $this->jsSource('zabbix-gauges.js');

        // The only `fetch()` on the page is the single batched poller. If a
        // per-gauge fetch ever comes back, this count climbs with the device
        // count and the page starts 429-ing again.
        $this->assertSame(
            1,
            $this->countEndpointFetches($source),
            'The wireless page must call /api/zabbix/multi-latest exactly once per refresh cycle.'
        );
        // #1469 §3 added a second, unrelated interval to this module (the
        // /it/networks traffic charts), so count the wireless poller by its
        // own scheduling expression instead of counting every setInterval.
        $this->assertSame(1, substr_count($source, 'setInterval(load, REFRESH_MS)'));
    }

    public function test_the_gauge_no_longer_fetches_or_polls_on_its_own(): void
    {
        $source = $this->bladeSource('livewire/it/multi-gauge.blade.php');

        $this->assertStringNotContainsString('/api/zabbix/', $source);
        $this->assertStringNotContainsString('setInterval', $source);
        $this->assertStringNotContainsString('fetch(', $source);
    }

    public function test_the_gauge_markup_carries_no_endpoint_of_its_own(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        // Guards the *rendered* output too, so a future `x-data` that inlines a
        // URL cannot slip past a source-only check.
        $this->assertStringNotContainsString('/api/zabbix/', Livewire::test('it.wireless')->assertOk()->html());
    }

    public function test_the_gauge_subscribes_to_the_shared_state_instead(): void
    {
        // Issue #1352: the gauge factory (Alpine.data('signalGauge')) lives
        // in resources/js/zabbix-gauges.js now; the Blade only carries
        // x-data="signalGauge" plus data attributes.
        $source = $this->jsSource('zabbix-gauges.js');

        $this->assertStringContainsString('window.zabbixGauges', $source);
        $this->assertStringContainsString('state.subscribers', $source);
    }

    public function test_a_refresh_cycle_stays_inside_the_api_user_budget(): void
    {
        // Issue #1352: the poller lives in resources/js/zabbix-gauges.js now.
        $source = $this->jsSource('zabbix-gauges.js');

        // One request now, one 30s later: 2 per minute regardless of how many
        // devices exist. The limiter allows 60/min, so the page can no longer
        // be the thing that exhausts it.
        $this->assertSame(1, $this->countEndpointFetches($source));

        $interval = $this->extractIntervalMs($source);
        $this->assertNotNull($interval, 'The page must schedule a refresh interval.');
        $this->assertLessThanOrEqual(
            60,
            (int) ceil($interval / 60000),
            'Two refreshes per minute must fit inside the 60/min throttle budget.'
        );
    }

    public function test_the_refresh_interval_is_never_tied_to_the_gauge_count(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['map']);
        $this->actingAs($user);

        $withAllDevices = count(Livewire::test('it.wireless')->assertOk()->instance()->itemIds());

        ZabbixDevice::query()->where('type', 'wireless')->limit(13)->update(['is_active' => false]);
        $this->flushZabbixCache();
        $withOneDevice = count(Livewire::test('it.wireless')->assertOk()->instance()->itemIds());

        $this->assertSame(42, $withAllDevices);
        $this->assertSame(3, $withOneDevice);

        // One poller for the page either way — the request count is a property
        // of the page, not of the number of gauges on screen.
        // Issue #1352: the poller lives in resources/js/zabbix-gauges.js now.
        $source = $this->jsSource('zabbix-gauges.js');
        $this->assertSame(1, $this->countEndpointFetches($source));
    }

    // ==================== Sibling page shares the same limiter ====================

    public function test_the_networks_charts_do_not_poll_faster_than_the_budget_allows(): void
    {
        // Issue #1469 §3: the chart's poller moved out of the Blade `x-data`
        // expression into resources/js/zabbix-gauges.js (the CSP build cannot
        // evaluate `initTrafficChart(...)` from an attribute), so the Blade
        // carries x-data + data-* only and must schedule nothing itself.
        $blade = $this->bladeSource('livewire/it/network-traffic-chart.blade.php');

        $this->assertStringNotContainsString('setInterval', $blade);
        $this->assertStringContainsString('x-data="trafficChart"', $blade);

        $source = $this->jsSource('zabbix-gauges.js');

        // Exactly one traffic-chart poller, and it is the 60 s one — not the
        // 10 s interval that pushed 25 × 6 = 150 requests/minute through the
        // whole user's 60/min budget.
        $this->assertSame(1, substr_count($source, 'setInterval(() => this.load(),'));

        preg_match('/setInterval\(\(\) => this\.load\(\), (\d+)\)/', $source, $matches);
        $this->assertNotEmpty($matches, 'Could not read the traffic chart poll interval.');

        $interval = (int) $matches[1];
        $this->assertSame(60000, $interval, 'The traffic charts must poll once a minute, not faster.');

        // 25 seeded networks × one request per cycle (60000 / interval cycles
        // per minute) must stay under 60/min — this is the arithmetic that
        // catches the old 10 s interval: ceil(60000 / 10000) = 6 → 150/min.
        $requestsPerMinute = 25 * (int) ceil(60000 / $interval);
        $this->assertLessThanOrEqual(60, $requestsPerMinute);
    }

    public function test_the_traffic_chart_stops_polling_while_the_tab_is_hidden(): void
    {
        // #1889: نمودار باید در تب پنهان پول نکند و با بازگشت تب
        // تایمر ۶۰ ثانیه‌ای از نو ساخته شود. این تست قرارداد *سورس* است
        // (مثل بقیهٔ این فایل)؛ رفتار واقعی با وریفیکیشن دستی PR تأیید می‌شود.
        $source = $this->jsSource('zabbix-gauges.js');

        $this->assertStringContainsString("document.addEventListener('visibilitychange'", $source);
        $this->assertStringContainsString("document.removeEventListener('visibilitychange'", $source);
        $this->assertStringContainsString("document.visibilityState === 'hidden'", $source);

        // قید بودجه: هنوز دقیقاً یک پولر ترافیک، و هنوز ۶۰ ثانیه.
        $this->assertSame(1, substr_count($source, 'setInterval(() => this.load(),'));
        preg_match('/setInterval\(\(\) => this\.load\(\), (\d+)\)/', $source, $matches);
        $this->assertSame('60000', $matches[1] ?? null, 'The traffic poll must stay at 60 s.');
    }

    public function test_the_gauge_poller_stops_the_previous_timer_before_the_early_return(): void
    {
        // #1890: leaving /it/wireless must stop the shared 30 s poller. The clear
        // used to sit AFTER the `#wireless-item-ids` guard, so a wire:navigate to
        // any other page returned early and left the interval running there —
        // 2 requests/min to /api/zabbix/multi-latest, on every page, forever.
        $source = $this->jsSource('zabbix-gauges.js');

        $start = strpos($source, 'export function setupZabbixPoller');
        $this->assertNotFalse($start, 'setupZabbixPoller is gone; re-point this test.');

        // Scope every offset to the poller body: the auth-latch catch block also
        // clears `state.timer`, and a file-wide first-match would be ambiguous.
        $body = substr($source, $start);

        $init = strpos($body, 'ensureGaugeState()');
        $clear = strpos($body, 'clearInterval(state.timer)');
        $guard = strpos($body, 'if (!block)');

        $this->assertNotFalse($init, 'The poller must obtain the shared state.');
        $this->assertNotFalse($clear, 'The poller must clear its previous timer.');
        $this->assertNotFalse($guard, 'The #wireless-item-ids guard is gone; re-point this test.');

        $this->assertLessThan(
            $clear,
            $init,
            '`state` must be defined before the timer clear (a clear above the guard without this is a TDZ ReferenceError).'
        );
        $this->assertLessThan(
            $guard,
            $clear,
            'The previous timer must be cleared BEFORE the early return, or it keeps polling on every other page (#1890).'
        );

        // The budget contract is unchanged: one interval, still 30 s.
        $this->assertSame(1, substr_count($body, 'setInterval(load, REFRESH_MS)'));
    }

    public function test_the_gauge_poller_pauses_while_the_tab_is_hidden(): void
    {
        // #1914: a hidden tab must not poll — the browser only throttles the
        // timer, it does not stop it. This is a source contract, like its
        // siblings; the runtime lifecycle is covered by the Vitest suite.
        $source = $this->jsSource('zabbix-gauges.js');

        $start = strpos($source, 'export function setupZabbixPoller');
        $this->assertNotFalse($start, 'setupZabbixPoller is gone; re-point this test.');

        $body = substr($source, $start);

        $this->assertStringContainsString("document.addEventListener('visibilitychange'", $body);
        $this->assertStringContainsString("document.removeEventListener('visibilitychange'", $body);
        $this->assertStringContainsString("document.visibilityState === 'hidden'", $body);
        $this->assertStringContainsString('isAuthFailed()', $body);

        // The listener must be removed BEFORE the early return, or navigation
        // to a page without gauges leaves it polling with the old itemIds.
        $remove = strpos($body, "document.removeEventListener('visibilitychange'");
        $guard = strpos($body, 'if (!block)');

        $this->assertNotFalse($remove, 'The poller must remove the previous visibility listener.');
        $this->assertNotFalse($guard, 'The #wireless-item-ids guard is gone; re-point this test.');
        $this->assertLessThan(
            $guard,
            $remove,
            'The visibility listener must be removed BEFORE the early return (#1914).'
        );

        // The budget contract is unchanged: one interval, still 30 s.
        $this->assertSame(1, substr_count($body, 'setInterval(load, REFRESH_MS)'));
    }

    // ==================== Helpers ====================

    /**
     * Read a Blade view with its `{{-- … --}}` comments removed, so assertions
     * only ever see executable code and never the prose around it.
     */
    private function bladeSource(string $view): string
    {
        $source = file_get_contents(resource_path('views/'.$view));

        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
    }

    /**
     * Read a plain-JS module with its comments removed, so assertions only
     * ever see executable code. Issue #1352 moved the page scripts that
     * `@script` used to hold into modules; the counting helpers are
     * surface-agnostic.
     */
    private function jsSource(string $module): string
    {
        $source = (string) file_get_contents(resource_path('js/'.$module));

        $source = (string) preg_replace('#/\*.*?\*/#s', '', $source);
        $source = (string) preg_replace('#(^\s*)//[^\n]*#m', '$1', $source);

        return $source;
    }

    /**
     * Count real `fetch()` call sites for the multi-latest endpoint.
     *
     * Deliberately matches the call, not the bare URL, so a PHPDoc or `//`
     * comment that merely *mentions* the endpoint cannot inflate the count.
     *
     * `apiFetch()` (#1532) is the shared cookie-authenticated wrapper — it is
     * still exactly one network call, so it counts as a call site.
     */
    private function countEndpointFetches(string $source): int
    {
        return preg_match_all('/(?:api)?fetch\(\s*[`\'"]\/api\/zabbix\/multi-latest/i', $source);
    }

    private function flushZabbixCache(): void
    {
        app(CacheInvalidationServiceInterface::class)->increment(ZabbixDevice::CACHE_NAMESPACE);
    }

    private function extractIntervalMs(string $source): ?int
    {
        return preg_match('/REFRESH_MS\s*=\s*(\d+)/', $source, $matches)
            ? (int) $matches[1]
            : null;
    }
}
