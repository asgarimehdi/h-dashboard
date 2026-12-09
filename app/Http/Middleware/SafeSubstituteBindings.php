<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

/**
 * #2187: turn an invalid route-model-binding identifier into a 404.
 *
 * Implicit binding passes the raw path segment to `where($key, $value)`. When
 * the column is a bigint or a uuid and the segment is not a valid value for it,
 * PostgreSQL rejects the comparison with SQLSTATE 22P02 (invalid text
 * representation) or 22003 (numeric value out of range) and Eloquent wraps that
 * in a `QueryException` — which nothing handled, so the API answered 500.
 *
 * Converting it to `ModelNotFoundException` here (the same exception a missing
 * row raises) gets the existing `bootstrap/app.php` 404 render for free and
 * stays out of Sentry: `ModelNotFoundException` is in the framework's
 * `$internalDontReport` list, while a bare `QueryException` is not.
 *
 * Only `substituteImplicitBindings()` is wrapped: a 22P02 raised anywhere else
 * (a body/query value, an explicit binding callback, a real schema bug) must
 * keep its 500. The api group replaces the framework middleware with this one
 * in `bootstrap/app.php`.
 */
class SafeSubstituteBindings extends SubstituteBindings
{
    /**
     * PostgreSQL SQLSTATEs raised when a value cannot be cast to the column
     * type the implicit binding compares against.
     *
     * @var list<string>
     */
    private const INVALID_IDENTIFIER_SQLSTATES = ['22P02', '22003'];

    /**
     * Handle an incoming request.
     *
     * @param  Request  $request
     * @return mixed
     *
     * @throws ModelNotFoundException
     */
    public function handle($request, Closure $next)
    {
        $route = $request->route();

        // Explicit bindings are app-defined callbacks, not raw path segments:
        // let their exceptions through unchanged.
        try {
            $this->router->substituteBindings($route);
        } catch (ModelNotFoundException $exception) {
            return $this->handleMissingBinding($request, $exception);
        }

        try {
            $this->router->substituteImplicitBindings($route);
        } catch (ModelNotFoundException $exception) {
            return $this->handleMissingBinding($request, $exception);
        } catch (QueryException $exception) {
            if (! $this->isInvalidIdentifier($exception)) {
                throw $exception;
            }

            return $this->handleMissingBinding($request, new ModelNotFoundException);
        }

        return $next($request);
    }

    /**
     * Run the route's missing-model callback, or rethrow the exception.
     *
     * @param  Request  $request
     * @param  ModelNotFoundException<Model>  $exception
     * @return mixed
     *
     * @throws ModelNotFoundException
     */
    private function handleMissingBinding($request, ModelNotFoundException $exception)
    {
        if ($missing = $request->route()->getMissing()) {
            return $missing($request, $exception);
        }

        throw $exception;
    }

    /**
     * Whether the query failed because the bound value cannot be cast to the
     * column type (PostgreSQL 22P02/22003).
     */
    private function isInvalidIdentifier(QueryException $exception): bool
    {
        return in_array((string) $exception->getCode(), self::INVALID_IDENTIFIER_SQLSTATES, true);
    }
}
