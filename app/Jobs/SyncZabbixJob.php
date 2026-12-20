<?php

namespace App\Jobs;

use App\Models\ZabbixSyncLog;
use App\Services\Zabbix\ZabbixClient;
use App\Services\Zabbix\ZabbixResult;
use App\Support\Features;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncZabbixJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Shared with the manual `zabbix:sync` command so both paths write the
     * same cache entry for the same duration (#1935).
     */
    public const CACHE_KEY = 'zabbix_traffic_data';

    public const CACHE_TTL_MINUTES = 5;

    public int $timeout = 30;

    public int $tries = 2;

    public function handle(ZabbixClient $zabbix): void
    {
        // #2411: Zabbix is absent from the preview edition — never poll or
        // record sync rows while disabled. Re-enable with FEATURE_ZABBIX=true.
        if (! Features::zabbixEnabled()) {
            return;
        }

        $outItemId = config('services.zabbix.out_item_id');
        $inItemId = config('services.zabbix.in_item_id');

        if (empty($outItemId) || empty($inItemId)) {
            // The unconfigured-skip used to be a warning nobody read, so a
            // misconfigured deployment stayed silently broken for weeks
            // (#740). It now records a failed run like any other — the
            // dashboard shows it.
            Log::warning('SyncZabbixJob: Zabbix item IDs not configured. Skipping.');
            ZabbixSyncLog::recordFailure('Zabbix item IDs not configured');

            return;
        }

        $out = $zabbix->traffic($outItemId);
        if ($out->failed()) {
            $this->recordTransportFailure('out', $out);

            return;
        }

        $in = $zabbix->traffic($inItemId);
        if ($in->failed()) {
            $this->recordTransportFailure('in', $in);

            return;
        }

        $traffic = array_merge((array) $out->data(), (array) $in->data());

        Cache::put(self::CACHE_KEY, $traffic, now()->addMinutes(self::CACHE_TTL_MINUTES));

        Log::info('SyncZabbixJob: cached '.count($traffic).' traffic records.');

        ZabbixSyncLog::recordSuccess();
    }

    /**
     * Runs only after the queue gives up (tries exhausted), so one job
     * failure produces exactly one failure row — retries do not produce
     * extra failure rows.
     */
    public function failed(Throwable $exception): void
    {
        Log::error('SyncZabbixJob failed: '.$exception->getMessage());

        // Structured reporting alongside the log line: if the log channel
        // itself is down, the exception handler still records it (#740).
        report($exception);

        ZabbixSyncLog::recordFailure($exception->getMessage());
    }

    /**
     * A failed traffic fetch is an ordinary value, not an exception, so it is
     * recorded here rather than in failed(): one row per run and no retry —
     * the next scheduler tick (5 minutes later) is the retry.
     */
    private function recordTransportFailure(string $direction, ZabbixResult $result): void
    {
        $error = sprintf(
            'Zabbix %s traffic fetch failed (%s): %s',
            $direction,
            $result->failure() ?? 'error',
            $result->message() ?? 'unknown error',
        );

        Log::error('SyncZabbixJob: '.$error);

        ZabbixSyncLog::recordFailure($error);
    }
}
