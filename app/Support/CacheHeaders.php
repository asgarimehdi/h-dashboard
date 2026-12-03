<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\Response;

/**
 * The one `Cache-Control` literal for responses that must never be written to
 * an HTTP cache (#2074).
 *
 * This is the shared source the follow-up API work (#2046) should reuse too —
 * adding a fourth spelling of `private, no-store, max-age=0` is how the
 * download controllers and the web middleware drift apart.
 */
final class CacheHeaders
{
    /**
     * PII-bearing responses: a cached copy must not outlive the unit scope
     * that allowed the request. `private` also keeps shared proxies/CDNs out.
     */
    public const NO_STORE = 'private, no-store, max-age=0';

    /**
     * `set()`, never `append()`: a second `Cache-Control` header is emitted as
     * a duplicate, and Symfony re-orders the directive list (the download
     * tests pin the directive SET for the same reason).
     */
    public static function applyNoStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', self::NO_STORE);

        return $response;
    }
}
