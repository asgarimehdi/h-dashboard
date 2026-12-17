<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Issue #2276 — readiness is separate from `/up` liveness.
 *
 * `/up` answers whether PHP booted; this probe proves the dependencies the
 * app actually needs at runtime: PostgreSQL, Redis, and the configured queue
 * connection. A failing dependency answers 503 so a load balancer removes the
 * node without restarting the process (liveness stays 200).
 *
 * The body carries booleans only: exception messages, SQLSTATEs, hostnames,
 * credentials, DSNs and stack traces must never reach an unauthenticated
 * caller, even when APP_DEBUG=true.
 */
class ReadinessController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => $this->probe(fn (): bool => $this->databaseReady()),
            'redis' => $this->probe(fn (): bool => $this->redisReady()),
            'queue' => $this->probe(fn (): bool => $this->queueReady()),
        ];

        $ready = ! in_array(false, $checks, true);

        return response()
            ->json([
                'status' => $ready ? 'ok' : 'unavailable',
                'checks' => $checks,
            ], $ready ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Run one dependency check and reduce any failure to a boolean.
     *
     * @param  callable(): bool  $probe
     */
    private function probe(callable $probe): bool
    {
        try {
            return (bool) $probe();
        } catch (Throwable) {
            return false;
        }
    }

    protected function databaseReady(): bool
    {
        DB::connection()->select('SELECT 1');

        return true;
    }

    protected function redisReady(): bool
    {
        return (bool) Redis::connection()->ping();
    }

    protected function queueReady(): bool
    {
        Queue::connection()->size();

        return true;
    }
}
