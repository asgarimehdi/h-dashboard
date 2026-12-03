<?php

namespace App\Http\Middleware;

use App\Support\CacheHeaders;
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
 * The literal lives in {@see CacheHeaders::NO_STORE}; this class and the
 * exception path in `bootstrap/app.php` both consume it instead of spelling
 * the header again.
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
    public function handle(Request $request, Closure $next): Response
    {
        return CacheHeaders::applyNoStore($next($request));
    }
}
