<?php

namespace App\Http\Middleware;

use App\Support\CspPolicy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // #1281: per-request nonce. Generated BEFORE the response so every
        // blade tag (and the Vite-injected ones) rendered inside $next can
        // read it back through Vite::cspNonce().
        $nonce = self::freshNonce();
        Vite::useCspNonce($nonce);

        return self::apply($next($request), $nonce);
    }

    /**
     * #2006: one place that owns the six header literals.
     *
     * Called twice: by handle() for anything that passes through the web
     * group, and by the exception renderer in bootstrap/app.php
     * (`$exceptions->respond`) for responses that never get here — the guest
     * auth 302, an AuthenticateSession invalidation, a CSRF 419, a 429, a
     * router-level 404/405, and a 500 raised before this pipe or at bootstrap.
     */
    public static function apply(Response $response, string $nonce): Response
    {
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // CSP: report-only unless CSP_ENFORCING is true (config, not env — the
        // cached-config env() gotcha would otherwise flip it off in production).
        // Reporting-Endpoints stays in both modes; the destination stays the
        // same-app /csp-report endpoint (#742 / issue #1281 decision d).
        $csp = CspPolicy::for($nonce);
        if ((bool) config('csp.enforcing', false)) {
            $response->headers->set('Content-Security-Policy', $csp);
        } else {
            $response->headers->set('Content-Security-Policy-Report-Only', $csp);
        }
        $response->headers->set('Reporting-Endpoints', 'csp-endpoint="/csp-report"');

        $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');

        return $response;
    }

    /** 16 random bytes, base64 — the shape #1281 pinned. */
    public static function freshNonce(): string
    {
        return base64_encode(random_bytes(16));
    }
}
