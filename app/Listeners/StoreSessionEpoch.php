<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Login;

/**
 * Issue #2112 — bind every freshly authenticated session to the account's
 * current `session_epoch`.
 *
 * Listening to `Login` (rather than writing in the login component) covers
 * both `Auth::attempt()` and the remember-me re-authentication path, which
 * fires the same event from `SessionGuard::user()`. A later membership
 * removal bumps the column and `ValidateSessionEpoch` rejects this session.
 */
class StoreSessionEpoch
{
    public function handle(Login $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        session(['session_epoch' => (int) $event->user->session_epoch]);
    }
}
