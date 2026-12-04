<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Issue #2112 — reject a session whose user epoch no longer matches the live
 * `users.session_epoch`.
 *
 * A membership removal bumps that column (see `users.index::updateUser()`),
 * so every browser/device that signed in before the revocation is sent back
 * to the login page on its next request. The check lives in middleware rather
 * than in the session store because it must behave identically on every
 * driver: redis/file sessions carry no owner index and may be encrypted.
 *
 * Registered on the `web` group (pages + `/livewire/update`) and on the `api`
 * group, so a same-origin session-cookie API call cannot outlive the bump
 * either. Token requests have no session and fall straight through.
 */
class ValidateSessionEpoch
{
    public function __construct(private readonly AuthFactory $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $current = (int) $user->session_epoch;
        $stored = $request->session()->get('session_epoch');

        if ($stored === null) {
            // A session minted before this hardening shipped carries no
            // epoch. Adopt the live value only while the account has never
            // been revoked; once the epoch has moved, a session that cannot
            // name it is stale. A remember-me re-authentication is the one
            // trusted exception: it can only succeed while the remember token
            // is live, and a revocation clears that token.
            if ($current !== 0 && ! $this->loggedInViaRemember()) {
                $this->logout($request);
            }

            $request->session()->put('session_epoch', $current);

            return $next($request);
        }

        if ((int) $stored !== $current) {
            $this->logout($request);
        }

        return $next($request);
    }

    /**
     * Was this request authenticated from the remember-me cookie?
     */
    private function loggedInViaRemember(): bool
    {
        $guard = $this->auth->guard('web');

        return $guard instanceof SessionGuard && $guard->viaRemember();
    }

    /**
     * End the current device's session and fail the request, mirroring
     * Laravel's own `AuthenticateSession` invalidation (#1004).
     *
     * The guard is resolved by NAME: a stateful `/api/*` request runs under
     * Sanctum's `RequestGuard`, which has no `logout()`. The session itself is
     * the one the `web` guard wrote, so that is the guard to clear.
     */
    private function logout(Request $request): never
    {
        $guard = $this->auth->guard('web');

        if ($guard instanceof SessionGuard) {
            $guard->logoutCurrentDevice();
        }

        $request->session()->flush();

        throw new AuthenticationException(
            'Unauthenticated.',
            [$this->auth->getDefaultDriver()],
        );
    }
}
