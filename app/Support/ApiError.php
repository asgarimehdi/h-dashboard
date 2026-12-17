<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;

/**
 * The single API 404 body (#2287).
 *
 * Every `/api/*` 404 — a missing record, an out-of-scope read, or an
 * unaddressable sub-resource — must carry this exact body so a caller cannot
 * tell "exists but outside my scope" from "does not exist". Never put a
 * resource-specific message on a 404 response; `abort(404)` is normalised by
 * the exception renderers in `bootstrap/app.php`.
 */
final class ApiError
{
    public const NOT_FOUND_MESSAGE = 'Not Found';

    public static function notFound(): JsonResponse
    {
        return response()->json(['message' => self::NOT_FOUND_MESSAGE], 404);
    }
}
