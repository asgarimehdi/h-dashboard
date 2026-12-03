<?php

namespace App\Http\Middleware;

use App\Support\CacheHeaders;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * #2074 — an authenticated `web` response may carry PII in server-rendered
 * HTML (owner names, national codes, patient data), so it must not be stored
 * by the browser or by an intermediary proxy.
 *
 * Scope is deliberately the authenticated web group only:
 *
 *  - guests keep Symfony's default `no-cache, private` — `/login` and the
 *    public error pages hold nothing worth a dedicated directive;
 *  - `/api/*` is a separate group and #2046 owns its header.
 *
 * This is defence-in-depth, not the whole control: Chrome's bfcache and
 * Livewire's in-memory `wire:navigate` snapshots ignore `Cache-Control`. The
 * client-side guard in `resources/js/scope-guard.js` handles those, and logout
 * sends `Clear-Site-Data: "cache"`.
 */
class NoStoreAuthenticatedResponses
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Read the user AFTER the pipe: a logout action clears the guard, and
        // a request that ends unauthenticated must not claim PII protection.
        if ($request->user() !== null) {
            CacheHeaders::applyNoStore($response);
        }

        return $response;
    }
}
