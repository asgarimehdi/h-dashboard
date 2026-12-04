<?php

namespace App\Http\Middleware;

use App\Services\AccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateUnitContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        $currentUnitId = session('current_unit_id');

        if ($currentUnitId) {
            $hasAccess = AccessService::userHoldsUnit($user, (int) $currentUnitId);

            if ($hasAccess) {
                return $next($request);
            }

            session()->forget('current_unit_id');
            session()->forget('current_unit_name');
            $currentUnitId = null;
        }

        // Only load units relationship when current_unit_id is not set.
        // Membership (`user_units`) is the sole source of scope: a person's
        // `u_id` must never resurrect a revoked unit (#1830), so a user with
        // zero units falls through to the `/select-context` redirect below.
        $userUnits = $user->units;

        if ($userUnits->count() === 1) {
            $unit = $userUnits->first();
            session(['current_unit_id' => $unit->id]);
            session(['current_unit_name' => $unit->name]);

            return $next($request);
        }

        return redirect('/select-context');
    }
}
