<?php

namespace App\Console\Commands;

use App\Jobs\SyncZabbixJob;
use App\Models\ZabbixSyncLog;
use App\Services\Zabbix\ZabbixClient;
use App\Support\Features;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SyncZabbix extends Command
{
    protected $signature = 'zabbix:sync';

    protected $description = 'Manually sync metrics from Zabbix (scheduled sync uses SyncZabbixJob)';

    public function handle(ZabbixClient $zabbix): int
    {
        // #2411: the preview edition disables Zabbix. Exit before touching the
        // Zabbix API, cache or sync log; re-enable with FEATURE_ZABBIX=true.
        if (! Features::zabbixEnabled()) {
            $this->warn('Zabbix feature is disabled (FEATURE_ZABBIX=false). Skipping sync.');

            return 0;
        }

        $this->info('Syncing Zabbix metrics...');

        $outItemId = config('services.zabbix.out_item_id');
        $inItemId = config('services.zabbix.in_item_id');

        if (empty($outItemId) || empty($inItemId)) {
            $this->warn('Zabbix item IDs not configured (ZABBIX_OUT_ITEM_ID / ZABBIX_IN_ITEM_ID). Skipping sync.');
            ZabbixSyncLog::recordFailure('Zabbix item IDs not configured');

            return 1;
        }

        $out = $zabbix->traffic($outItemId);
        if ($out->failed()) {
            $this->warn("Zabbix sync failed (out {$out->failure()}): {$out->message()}");
            ZabbixSyncLog::recordFailure(sprintf(
                'Zabbix %s traffic fetch failed (%s): %s',
                'out',
                $out->failure() ?? 'error',
                $out->message() ?? 'unknown error',
            ));

            return 1;
        }

        $in = $zabbix->traffic($inItemId);
        if ($in->failed()) {
            $this->warn("Zabbix sync failed (in {$in->failure()}): {$in->message()}");
            ZabbixSyncLog::recordFailure(sprintf(
                'Zabbix %s traffic fetch failed (%s): %s',
                'in',
                $in->failure() ?? 'error',
                $in->message() ?? 'unknown error',
            ));

            return 1;
        }

        $traffic = array_merge((array) $out->data(), (array) $in->data());

        // Same cache entry and TTL as SyncZabbixJob, so a manual run leaves
        // the dashboard in exactly the state a scheduled run would (#1935).
        Cache::put(SyncZabbixJob::CACHE_KEY, $traffic, now()->addMinutes(SyncZabbixJob::CACHE_TTL_MINUTES));
        ZabbixSyncLog::recordSuccess();

        $this->line('  Fetched '.count($traffic).' traffic records.');

        $this->info('Zabbix sync complete.');

        return 0;
    }
}
