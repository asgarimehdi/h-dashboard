<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Issue #2046: every `/api/*` response carries PII (names, national codes,
 * phones, dates, full ticket content). Nothing may keep a copy after the
 * holder's unit scope is revoked or the session ends, so mark the whole api
 * stack no-store — the same directive set the attachment/backup downloads
 * already use, for the same reason.
 *
 * This deliberately sets only `Cache-Control`: the six `SecurityHeaders`
 * headers stay web-only (#1567), and this middleware never touches them.
 *
 * Responses the exception handler renders (a 401 from `auth:sanctum`, a 403
 * from an `Authorize` middleware) never reach this middleware's after-code —
 * `bootstrap/app.php`'s `$exceptions->respond` api branch adds the same
 * header for those.
 */
class NoStoreApiResponses
{
    public const CACHE_CONTROL = 'private, no-store, max-age=0';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('Cache-Control', self::CACHE_CONTROL);

        return $response;
    }
}
