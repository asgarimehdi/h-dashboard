<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ZabbixDevice;
use App\Services\Zabbix\ZabbixClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

class MultiLatestValueController extends Controller
{
    /**
     * @response array<string, float|null>
     */
    public function index(Request $request, ZabbixClient $zabbix): JsonResponse
    {
        // #1019: item ids feed the cache key (`multi_latest_<sorted ids>`), so
        // they must be numeric strings — validation runs before any cache,
        // lock or upstream access. Real Zabbix item ids are numeric
        // (nonNumeric=0 across the five zabbix_devices id columns).
        //
        // #1621: every id must belong to an active registered device, and the
        // whole request is rejected if ANY id is unregistered (fail-closed, no
        // partial result). The check is inside validate() so the cache key is
        // never built for an unregistered id; `Rule::in([])` rejects all, so an
        // empty registry is fail-closed.
        $allowedItemIds = ZabbixDevice::registeredItemIds();

        $validated = $request->validate([
            'item_ids' => 'required|array|max:100',
            'item_ids.*' => ['required', 'string', 'max:64', 'regex:/^\d+$/', Rule::in($allowedItemIds)],
        ]);

        $requestedItemIds = array_values(array_unique($validated['item_ids']));
        sort($requestedItemIds);

        // #2471: the #1019 per-subset key (`multi_latest_<ids>`) let each
        // subset, order and duplicate mint a new cache entry (2^N over the
        // registry), defeating the 240s upstream protection. One canonical key
        // now covers the whole active registry — sorted explicitly before
        // hashing so ordering/duplicates cannot create aliases — and the
        // compute fetches that full set in a single batched `item.get`. The
        // response is still narrowed to the requested subset below so
        // unrequested registered items never leak. A registry change bumps the
        // key through ZabbixDevice::flushCache().
        $registeredItemIds = array_values(array_unique(ZabbixDevice::registeredItemIds()));
        sort($registeredItemIds);

        $cacheKey = 'multi_latest_all_'.sha1(implode('_', $registeredItemIds));

        try {
            // #1019: fresh window 240s inside a 300s total TTL to protect the
            // Zabbix upstream (rate limit); a request arriving during an
            // in-flight refresh is served the stale value instead of erroring.
            $allValues = Cache::flexible($cacheKey, [240, 300], function () use ($zabbix, $registeredItemIds) {
                // #741: typed transport result. A failure is NOT written to the
                // cache — remember() never cached exceptions either, so a broken
                // Zabbix must not pin its own error for the TTL. The compute
                // throws so flexible's write is skipped and the mapping below
                // keeps the same 503 body through the catch.
                $result = $zabbix->latestValues($registeredItemIds);

                if ($result->failed()) {
                    throw new RuntimeException(
                        "Zabbix API error ({$result->failure()}): {$result->message()}"
                    );
                }

                return $result->data();
            });

            $values = [];
            foreach ($requestedItemIds as $itemId) {
                $values[$itemId] = $allValues[$itemId] ?? null;
            }

            return response()->json($values);
        } catch (Throwable $e) {
            Log::error('Zabbix API error', ['exception' => $e]);

            return response()->json(['message' => 'Service temporarily unavailable'], 503);
        }
    }
}
