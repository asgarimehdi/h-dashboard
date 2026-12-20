<?php

namespace App\Http\Middleware;

use App\Support\Features;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Presentation edition gate (#2411).
 *
 * Aliased as `feature` in bootstrap/app.php. Route-level middleware keeps the
 * route table and OpenAPI contract stable while making a disabled module
 * unreachable at request time. Unknown feature names fail closed.
 */
class EnsureFeatureEnabled
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        $enabled = match ($feature) {
            'tickets' => Features::ticketsEnabled(),
            'zabbix' => Features::zabbixEnabled(),
            default => false,
        };

        abort_unless($enabled, 404);

        return $next($request);
    }
}
