<?php

use App\Http\Controllers\Api\DiseaseMapController;
use App\Http\Controllers\Api\GisController;
use App\Http\Controllers\Api\HardwareAuditController;
use App\Http\Controllers\Api\HardwareController;
use App\Http\Controllers\Api\HrAnalyticsController;
use App\Http\Controllers\Api\HrStatsController;
use App\Http\Controllers\Api\MultiLatestValueController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OrgChartController;
use App\Http\Controllers\Api\PersonController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\TicketCommentController;
use App\Http\Controllers\Api\TicketController;
use App\Http\Controllers\Api\TodoController;
use App\Http\Controllers\Api\TrafficController;
use App\Http\Controllers\Api\UnitController;
use App\Http\Controllers\TicketAttachmentController;
use App\Models\PersonalAccessToken as FamilyToken;
use App\Models\Unit;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Support\ApiTokenFamilies;
use App\Support\TokenAbilities;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

// Login route — stricter rate limit
Route::post('/login', function (Request $request) {
    $credentials = $request->validate([
        'n_code' => 'required|string|max:10',
        'password' => 'required|string|max:255',
    ]);

    $user = User::where('n_code', $credentials['n_code'])->first();

    // Constant-time comparison with dummy hash for non-existent users
    static $dummyHash = null;
    if ($dummyHash === null) {
        $dummyHash = Hash::make(Str::random(32));
    }
    $userHash = $user ? $user->password : $dummyHash;
    $passwordMatches = Hash::check($credentials['password'], $userHash);

    if (! $user || ! $passwordMatches) {
        return response()->json(['message' => 'Credentials not match'], 401);
    }

    // #2238: the password was verified OUTSIDE the transaction. Remember the
    // exact hash that was verified so the locked re-read inside the
    // transaction can prove the credential did not change while this login
    // waited for the user-row lock.
    $userId = (int) $user->id;
    $verifiedHash = (string) $user->password;

    // #2138: write the expiry the client is told about. This is metadata —
    // the Sanctum guard still ANDs `created_at + expiration`, so a farther
    // `expires_at` cannot extend a token's life. `0` means "no guard expiry"
    // (docs/agents/api-auth.md), and `now()->addMinutes(0)` would mint a
    // token that is already dead, so it must stay NULL in that mode.
    $expiration = (int) config('sanctum.expiration');
    $expiresAt = $expiration > 0 ? now()->addMinutes($expiration) : null;

    // #1837: bound the live-token set per user. Mint first, then prune, so the
    // token being returned is never the one this transaction deletes.
    $cap = (int) config('sanctum.max_tokens_per_user', 10);
    if ($cap < 1) {
        $cap = 10; // blank/non-positive env value falls back to the default, never to "no cap"
    }

    $minted = DB::transaction(function () use ($userId, $verifiedHash, $credentials, $cap, $expiresAt) {
        // #2224: serialise mint+prune per user on the same users-row lock
        // `User::setPrimaryUnit()` takes. Without it two concurrent logins
        // prune against the same committed set and both commit, leaving more
        // than $cap live tokens — and one login's prune can delete the token
        // the other just returned. Inside the transaction, before minting:
        // a lock taken after createToken guarantees nothing.
        //
        // #2238: re-read the holder under that lock before minting. The
        // verification above is necessarily unlocked, so a password reset,
        // deactivation or ability change that committed while this login
        // waited for the lock must be seen here — otherwise the login mints a
        // fresh 24h token for a credential/status that was just revoked. A
        // fresh instance (not `refresh()`) is required: `getApiTokenAbilities()`
        // walks relations that a refresh may keep cached on the loaded model.
        // A null return is the "recheck failed" sentinel; the same generic 401
        // is built OUTSIDE the transaction.
        $fresh = User::withTrashed()->lockForUpdate()->find($userId);

        if ($fresh === null
            || $fresh->trashed()
            || ! hash_equals($verifiedHash, (string) $fresh->password)
            || $fresh->n_code !== $credentials['n_code']) {
            return null;
        }

        // #2238: one snapshot from the LOCKED row feeds both the minted token
        // and the response, so a demotion committed before the lock can never
        // ship pre-lock abilities.
        $abilities = $fresh->getApiTokenAbilities();

        $newToken = $fresh->createToken('flutter-app', $abilities, $expiresAt);

        // Keep the new token + the newest ($cap - 1) older ACTIVE ones.
        // Ordered by `id`, not `created_at`: two logins in the same second
        // share a timestamp. #2176: rotated/revoked rows are lineage kept for
        // reuse detection and MUST NOT consume the live-token budget, so the
        // cap query and the delete both filter `revoked_at IS NULL`; Sanctum's
        // own prune is what eventually removes the history. DO NOT chain
        // ->skip() into ->delete() — an offset without a limit compiles to an
        // unrestricted DELETE (see PostgresGrammar).
        $cutoffId = $fresh->tokens()
            ->where('id', '<', $newToken->accessToken->id)
            ->whereNull('revoked_at')
            ->orderByDesc('id')
            ->skip($cap - 1)
            ->value('id');

        if ($cutoffId !== null) {
            $fresh->tokens()
                ->where('id', '<=', $cutoffId)
                ->whereNull('revoked_at')
                ->delete();
        }

        return ['token' => $newToken, 'abilities' => $abilities];
    });

    if ($minted === null) {
        // #2238: fixed message, only the user id — never the token, a hash,
        // the Authorization header or the specific reason. The client gets
        // the same silent generic 401 as any other failed credential.
        Log::warning('api.login.recheck_failed', ['user_id' => $userId]);

        return response()->json(['message' => 'Credentials not match'], 401);
    }

    // #2137: additive — the mobile client no longer has to probe endpoints to
    // learn which modules it may show. `/api/me` remains the refresh path.
    // #2138: the expiry metadata the client refreshes before (both null when
    // `SANCTUM_TOKEN_EXPIRATION=0`).
    return response()->json([
        'token' => $minted['token']->plainTextToken,
        'abilities' => $minted['abilities'],
        'expires_at' => $expiresAt?->toISOString(),
        'expires_in' => $expiresAt ? $expiration * 60 : null,
    ]);
})->middleware('throttle:api-login')->name('api.login');

// Authenticated routes — global rate limit: 60 req/min
Route::middleware(['auth:sanctum', 'throttle:api-user'])->group(function () {
    Route::get('/user', function (Request $request) {
        $user = $request->user();

        // API audit: `/api/user` must not expose the raw national identifier.
        // Mask it with the same helper `/api/me` uses, so the two self-scoped
        // payloads cannot drift apart again.
        $user->n_code = $user->maskedNCode();

        return $user;
    })->name('api.user');

    // Self-scoped capabilities (#2137). No ability, like `/user` and `/logout`:
    // it describes the caller, never a resource. The Flutter client needs the
    // token's abilities (Sanctum tokens are opaque) to decide which modules to
    // show. Only `abilities` is exposed — raw roles/permissions would add
    // exposure and drift without improving the client's gating decision.
    Route::get('/me', function (Request $request) {
        $user = $request->user();
        $token = $user->currentAccessToken();

        // `statefulApi()` reaches this closure with a `TransientToken` for
        // session-cookie requests; it has no `abilities` property, so the
        // helper rebuilds the same set a freshly minted token would carry
        // (the #1071 logout lesson).
        $abilities = TokenAbilities::resolve($token, $user);

        // Mask only the middle of the national code (first 3 + last 2 visible).
        // The same helper backs `/api/user`, so neither self-scoped endpoint
        // can expose the raw code while the other masks it (API audit).
        $maskedNCode = $user->maskedNCode();

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'n_code' => $maskedNCode,
            'abilities' => $abilities,
            'units' => $user->units()->get()->map(fn (Unit $unit) => [
                'id' => $unit->id,
                'name' => $unit->name,
                'role' => $unit->pivot->getAttribute('role'),
                // PDO/pgsql may hand back 't'/'f' strings, not booleans.
                'is_primary' => filter_var($unit->pivot->getAttribute('is_primary'), FILTER_VALIDATE_BOOLEAN),
            ])->values(),
        ]);
    })->name('api.me');

    // API logout — close ONLY the caller's current session (Issue #1071;
    // family soft-revocation under the user lock added by #2398; the
    // session-cookie branch closes the web session since #2448).
    //
    // No ability, exactly like `/api/user` above: this is a self-scoped
    // action (#1071), not a resource mutation. A Bearer request reaches the
    // Sanctum guard with a `PersonalAccessToken` and soft-revokes only that
    // token's family: other devices keep their tokens, and the revoked rows
    // remain as lineage for reuse detection. A session-cookie request reaches
    // the guard through `statefulApi()` as a `TransientToken` with no token
    // row, so it runs the same web logout sequence instead — activity log,
    // display-name cache forget, web guard logout, session invalidate and
    // token regeneration — and returns `204` with `Clear-Site-Data: "cache"`
    // (#2448). Neither branch is a no-op and neither calls
    // `tokens()->delete()`: web logout (#840) and admin reset (#1030) are
    // separate decisions. Logout shares the `users → tokens` lock with
    // refresh, so a concurrent refresh that already minted a successor in
    // this family cannot escape logout (#2398/#2257). Rows are soft-revoked,
    // never hard-deleted: a second call with the same token is 401 because
    // `revoked_at` is set.
    Route::post('/logout', function (Request $request) {
        $token = $request->user()->currentAccessToken();
        $headers = [];

        if ($token instanceof PersonalAccessToken && $token instanceof FamilyToken) {
            ApiTokenFamilies::revokeSession($token);
        } elseif ($request->hasSession()) {
            $userId = Auth::guard('web')->id();

            if ($userId) {
                ActivityLogService::logout();
                $request->session()->forget("user_{$userId}_display_name");
            }

            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $headers = [
                'Clear-Site-Data' => '"cache"',
            ];
        }

        return response()->noContent(204, $headers);
    })->name('api.logout');

    // API token refresh — rotate ONLY the caller's current token (Issue #2138,
    // lineage/soft-revocation added by #2176).
    //
    // No ability, exactly like `/api/user` and `/api/logout` above: this is a
    // self-scoped action, not a resource mutation. Rotation mints a NEW row
    // and soft-revokes the old one (`rotated_at` + `revoked_at`) in a single
    // transaction — mint first so a mint failure never leaves the caller
    // tokenless. The old row is deliberately NOT deleted: it is the lineage
    // record Sanctum needs to recognise a replay as reuse (#2176). In-place
    // `expires_at` extension is not an option: the Sanctum guard ANDs
    // `created_at + expiration`, so the old token dies at 24h regardless (see
    // the corrected comment in `config/sanctum.php`).
    //
    // Refresh is allowed only in the final 60 minutes of the token's life, so
    // a client has a bounded window to renew before its 401. Outside that
    // window (too early) is 400; an expired or revoked token never reaches
    // this closure because `auth:sanctum` rejects it with 401.
    //
    // The ACTIVE token count is unchanged: one mint + one soft-revoke, so the
    // live set stays within `SANCTUM_MAX_TOKENS_PER_USER` while historical
    // rows do not consume the cap. The new row inherits the old row's
    // `family_id`, so a replay of the consumed token revokes this family only.
    //
    // Rotation takes a `SELECT … FOR UPDATE` on the caller's row and
    // re-checks it before minting, so two concurrent refreshes of the same
    // token cannot both succeed: the loser waits for the winner's commit,
    // finds the row already revoked, and gets a 401 (#2168).
    Route::post('/token/refresh', function (Request $request) {
        $currentToken = $request->user()->currentAccessToken();

        // `statefulApi()` sends a cookie-authenticated request through the
        // Sanctum guard as a `TransientToken`, which has no row to rotate (and
        // no `delete()` method). Reject it deliberately instead of 500-ing.
        if (! $currentToken instanceof PersonalAccessToken) {
            return response()->json(['message' => 'Token refresh requires a bearer token.'], 400);
        }

        $expiration = (int) config('sanctum.expiration');

        // `SANCTUM_TOKEN_EXPIRATION=0` means tokens do not expire, so there is
        // nothing to refresh and minting `now()->addMinutes(0)` would hand back
        // a dead token.
        if ($expiration <= 0) {
            return response()->json(['message' => 'Token refresh is disabled because tokens do not expire.'], 400);
        }

        // The guard's hard cap is `created_at + expiration`; that is the
        // token's real deadline, not the (metadata-only) `expires_at` column.
        $currentExpiresAt = $currentToken->created_at->copy()->addMinutes($expiration);

        if ($currentExpiresAt->greaterThan(now()->addHour())) {
            return response()->json(['message' => 'Token can only be refreshed in the last 60 minutes of its life.'], 400);
        }

        $user = $request->user();

        $newExpiresAt = now()->addMinutes($expiration);
        $tokenId = (int) $currentToken->getKey();
        $userId = (int) $user->getKey();

        // Serialise rotation on exactly the caller's row. `auth:sanctum` read
        // the token before this closure ran, but that read takes no lock: a
        // concurrent refresh can rotate the same row before this one gets
        // here. Lock + re-check is what turns that loser into a clean 401
        // instead of a second live token (#2168).
        DB::beginTransaction();

        try {
            // #2227: take the same users-row lock login takes (#2224) BEFORE
            // locking the token row, so rotation and login's mint+prune
            // serialise in the same `users → tokens` order. Without it the two
            // paths still interleave: a concurrent login can prune against the
            // pre-rotation set while this transaction mints outside its
            // `id < L` cutoff, growing the live set past the cap.
            DB::table('users')
                ->where('id', $userId)
                ->lockForUpdate()
                ->value('id');

            // #2238: rebuild abilities from the holder's CURRENT permissions
            // (#1823) on a FRESH instance now that the users row is locked —
            // never from the pre-lock model or the old token row. A demotion
            // committed while this refresh waited for the lock is therefore
            // what the rotated token carries. Reuse detection, the token-row
            // re-check and prune below are deliberately unchanged.
            //
            // #2252: parity with login (#2238) — a holder that was deactivated
            // while this request waited for the lock must not mint. The guard
            // normally rejects a trashed user's token, but a token row that
            // survived (or a request that already passed the guard) must end
            // here instead of refreshing against a trashed account.
            $freshUser = User::withTrashed()->find($userId);

            if ($freshUser === null || $freshUser->trashed()) {
                DB::rollBack();

                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            $abilities = $freshUser->getApiTokenAbilities();

            $locked = DB::table('personal_access_tokens')
                ->where('id', $tokenId)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                // Another refresh already rotated this token. Nothing has been
                // written in this transaction yet, so a plain rollback is safe.
                DB::rollBack();

                return response()->json(['message' => 'Token has already been refreshed.'], 401);
            }

            $locked = (array) $locked;

            if (($locked['revoked_at'] ?? null) !== null || ($locked['rotated_at'] ?? null) !== null) {
                // The winner kept the row but revoked it; this request is the
                // concurrency loser, not a reuse replay (reuse is rejected at
                // the guard before this closure).
                DB::rollBack();

                return response()->json(['message' => 'Token has already been refreshed.'], 401);
            }

            $familyId = (string) $locked['family_id'];

            $newToken = $freshUser->createToken('flutter-app', $abilities, $newExpiresAt);

            // Inherit the lineage of the token being rotated. `family_id` is
            // server-generated and not mass assignable, so force-fill it.
            $newToken->accessToken->forceFill(['family_id' => $familyId])->save();

            // Conditional soft-revoke of the locked row. `Model::delete()`
            // reports success even when zero rows match, so use the query
            // builder and require exactly one. Zero here means the row changed
            // despite the lock; roll the fresh mint back rather than leave two
            // live tokens or a broken lineage.
            $revoked = DB::table('personal_access_tokens')
                ->where('id', $tokenId)
                ->whereNull('revoked_at')
                ->update([
                    'rotated_at' => now(),
                    'revoked_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($revoked !== 1) {
                DB::rollBack();

                return response()->json(['message' => 'Token has already been refreshed.'], 401);
            }

            DB::commit();
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        // Audit after commit: this rotation is durable. Full reuse detection
        // and family revocation live in the central Sanctum callback
        // (`App\Support\ApiTokenFamilies`), not here.
        Log::info('api.token.rotated', [
            'token_id' => $tokenId,
            'user_id' => $userId,
        ]);

        return response()->json([
            'token' => $newToken->plainTextToken,
            'expires_at' => $newExpiresAt->toISOString(),
            'expires_in' => $expiration * 60,
        ]);
    })->name('api.token.refresh');

    // Unit API routes — ability:units:read (Issue #690)
    Route::middleware(['ability:units:read', 'role_or_permission:organization'])->group(function () {
        Route::get('/units', [UnitController::class, 'index']);
        Route::get('/units/{unit}', [UnitController::class, 'show'])
            ->where('unit', '[0-9]{1,18}');
        Route::middleware(['abilities:units:write', 'role_or_permission:organization'])->group(function () {
            Route::post('/units', [UnitController::class, 'store']);
            Route::put('/units/{unit}', [UnitController::class, 'update'])
                ->where('unit', '[0-9]{1,18}');
            Route::delete('/units/{unit}', [UnitController::class, 'destroy'])
                ->where('unit', '[0-9]{1,18}');
        });
    });

    // Zabbix / Traffic API routes — ability:traffic:read (Issue #690)
    Route::middleware(['ability:traffic:read', 'role_or_permission:map|bw'])->group(function () {
        Route::get('/zabbix/traffic', [TrafficController::class, 'index']);
        Route::get('/zabbix/multi-latest', [MultiLatestValueController::class, 'index']);
    });

    // Hardware API routes — ability:hardware:read (Issue #690)
    //
    // #2174: every `{hardware}`/`{audit}` segment is constrained to at most 18
    // digits. Without it, a non-numeric path segment (e.g. `GET /api/hardware/export`)
    // reaches implicit binding, PostgreSQL rejects the bigint comparison with
    // SQLSTATE 22P02, and the response is a 500 instead of a clean 404. `{1,18}`
    // (not `whereNumber`) also rejects 19+ digit ids, which would otherwise
    // overflow bigint (22003) and still 500.
    Route::prefix('hardware')->middleware(['ability:hardware:read', 'role_or_permission:manage_hardware'])->group(function () {
        Route::get('/', [HardwareController::class, 'index']);
        Route::get('/stats', [HardwareController::class, 'stats']);
        Route::get('/{hardware}', [HardwareController::class, 'show'])->where('hardware', '[0-9]{1,18}');

        Route::middleware(['abilities:hardware:write', 'role_or_permission:manage_hardware'])->group(function () {
            Route::post('/', [HardwareController::class, 'store']);
            Route::match(['put', 'patch'], '/{hardware}', [HardwareController::class, 'update'])->where('hardware', '[0-9]{1,18}');
            Route::delete('/{hardware}', [HardwareController::class, 'destroy'])->where('hardware', '[0-9]{1,18}');
            Route::post('/bulk-mark', [HardwareController::class, 'bulkMark']);
            Route::post('/bulk-delete', [HardwareController::class, 'bulkDelete']);
        });

        // Hardware Audit Trail
        Route::get('/{hardware}/audits', [HardwareAuditController::class, 'index'])->where('hardware', '[0-9]{1,18}');
        Route::get('/{hardware}/audits/export', [HardwareAuditController::class, 'export'])->where('hardware', '[0-9]{1,18}');
        Route::get('/{hardware}/audits/{audit}', [HardwareAuditController::class, 'show'])
            ->where('hardware', '[0-9]{1,18}')
            ->where('audit', '[0-9]{1,18}');

        Route::middleware(['abilities:hardware:write', 'role_or_permission:manage_hardware'])->group(function () {
            Route::post('/{hardware}/audits/{audit}/rollback', [HardwareAuditController::class, 'rollback'])
                ->where('hardware', '[0-9]{1,18}')
                ->where('audit', '[0-9]{1,18}');
            Route::post('/audits/{audit}/restore-record', [HardwareAuditController::class, 'restoreRecord'])
                ->where('audit', '[0-9]{1,18}');
        });
    });

    // Ticket API writes — abilities:tickets:write, no read ability required
    // (issue #895). Every `permission:*` gate is unchanged from before.
    //
    // #2139: this group is registered BEFORE the read group below on purpose.
    // `GET /tickets/target-units` and `GET /tickets/meta` would otherwise be
    // swallowed by the earlier `GET /tickets/{ticket}` wildcard — the `user`
    // role would get a 403 from the read gate and an admin a 404 from implicit
    // binding, and neither route would ever reach its handler. `assignees` has
    // an extra segment and does not collide. The write verbs on `/tickets/{ticket}`
    // are unaffected because they match different methods than the read GET.
    Route::middleware('abilities:tickets:write')->group(function () {
        Route::get('/tickets/target-units', [TicketController::class, 'targetUnits'])
            ->middleware('permission:create_ticket');
        Route::get('/tickets/meta', [TicketController::class, 'meta'])
            ->middleware('permission:create_ticket');
        Route::post('/tickets', [TicketController::class, 'store'])
            ->middleware('permission:create_ticket');
        Route::put('/tickets/{ticket}', [TicketController::class, 'update'])
            ->middleware('permission:manage_unit_tickets')
            ->where('ticket', '[0-9]{1,18}');
        Route::delete('/tickets/{ticket}', [TicketController::class, 'destroy'])
            ->middleware('permission:manage_unit_tickets')
            ->where('ticket', '[0-9]{1,18}');
        Route::get('/tickets/{ticket}/assignees', [TicketController::class, 'assignees'])
            ->middleware('permission:manage_unit_tickets')
            ->where('ticket', '[0-9]{1,18}');
        Route::post('/tickets/{ticket}/assign', [TicketController::class, 'assign'])
            ->middleware('permission:manage_unit_tickets')
            ->where('ticket', '[0-9]{1,18}');
        Route::post('/tickets/{ticket}/accept', [TicketController::class, 'accept'])
            ->middleware('permission:create_ticket')
            ->where('ticket', '[0-9]{1,18}');
        Route::post('/tickets/{ticket}/complete', [TicketController::class, 'complete'])
            ->middleware('role_or_permission:create_ticket|manage_unit_tickets')
            ->where('ticket', '[0-9]{1,18}');
        Route::post('/tickets/{ticket}/reject', [TicketController::class, 'reject'])
            ->middleware('permission:manage_unit_tickets')
            ->where('ticket', '[0-9]{1,18}');
        Route::post('/tickets/{ticket}/forward', [TicketController::class, 'forward'])
            ->middleware('permission:manage_unit_tickets')
            ->where('ticket', '[0-9]{1,18}');
        // #2140 — upload one attachment to an existing ticket. Creation-time
        // files ride on POST /tickets under `create_ticket`; this repeatable
        // path needs `manage_unit_tickets` + the caller's unit scope.
        Route::post('/tickets/{ticket}/attachments', [TicketAttachmentController::class, 'store'])
            ->middleware('permission:manage_unit_tickets')
            ->where('ticket', '[0-9]{1,18}')
            ->name('api.tickets.attachments.store');
    });

    // Ticket API routes — reads: ability:tickets:read (Issue #690)
    //
    // Issue #895: the six write routes used to sit INSIDE this group, and
    // nested middleware is AND. `getApiTokenAbilities()` grants `tickets:read`
    // only from `view_assigned_tickets|view_all_tickets`, so the `user` role —
    // which holds `create_ticket` alone — minted a token that could satisfy
    // `abilities:tickets:write` and never `ability:tickets:read`, and every
    // write 403'd with "Invalid ability provided." while the same account
    // worked on the web UI (`routes/web.php` gates `tickets/new` on
    // `create_ticket` alone). The writes have their own group above.
    //
    // Only the redundant read ability came off. Every `permission:*` gate stays
    // exactly where it was, so no write becomes newly permitted — and each
    // handler is `UnitScopedRequest`-based and re-checks the unit itself.
    Route::middleware('ability:tickets:read')->group(function () {
        Route::get('/tickets', [TicketController::class, 'index'])
            ->middleware('role_or_permission:view_assigned_tickets|view_all_tickets');
        Route::get('/tickets/{ticket}', [TicketController::class, 'show'])
            ->middleware('role_or_permission:view_assigned_tickets|view_all_tickets')
            ->where('ticket', '[0-9]{1,18}');
        // Issue #1276 — the web download route sits behind `unit_context`,
        // which redirects a token-only (sessionless) request to
        // `/select-context`, so the app gets its own authenticated route.
        Route::get('/tickets/{ticket}/attachments/{attachment}', [TicketAttachmentController::class, 'show'])
            ->middleware('role_or_permission:view_assigned_tickets|view_all_tickets')
            ->where('ticket', '[0-9]{1,18}')
            ->where('attachment', '[0-9]{1,18}')
            ->name('api.tickets.attachments.download');
    });

    // Ticket Comments — reads: ability:tickets:read (Issue #690)
    Route::middleware('ability:tickets:read')->group(function () {
        Route::get('/tickets/{ticket}/comments', [TicketCommentController::class, 'index'])
            ->middleware('role_or_permission:view_assigned_tickets|view_all_tickets')
            ->where('ticket', '[0-9]{1,18}');
        Route::get('/tickets/{ticket}/comments/{comment}', [TicketCommentController::class, 'show'])
            ->middleware('role_or_permission:view_assigned_tickets|view_all_tickets')
            ->where('ticket', '[0-9]{1,18}')
            ->where('comment', '[0-9]{1,18}');
        Route::get('/tickets/{ticket}/comments/{comment}/reactions', [TicketCommentController::class, 'reactions'])
            ->middleware('role_or_permission:view_assigned_tickets|view_all_tickets')
            ->where('ticket', '[0-9]{1,18}')
            ->where('comment', '[0-9]{1,18}');
    });

    // Ticket comment writes — abilities:tickets:write, no read ability
    // required (issue #895). Store/react stay on `create_ticket`; update and
    // destroy accept `create_ticket|manage_unit_tickets` because the author
    // rule lives in the controller (#2246) and #1867's manage-only holders
    // must keep their access.
    Route::middleware('abilities:tickets:write')->group(function () {
        Route::post('/tickets/{ticket}/comments', [TicketCommentController::class, 'store'])
            ->middleware('permission:create_ticket')
            ->where('ticket', '[0-9]{1,18}');
        Route::match(['put', 'patch'], '/tickets/{ticket}/comments/{comment}', [TicketCommentController::class, 'update'])
            ->middleware('role_or_permission:create_ticket|manage_unit_tickets')
            ->where('ticket', '[0-9]{1,18}')
            ->where('comment', '[0-9]{1,18}');
        Route::delete('/tickets/{ticket}/comments/{comment}', [TicketCommentController::class, 'destroy'])
            ->middleware('role_or_permission:create_ticket|manage_unit_tickets')
            ->where('ticket', '[0-9]{1,18}')
            ->where('comment', '[0-9]{1,18}');
        Route::post('/tickets/{ticket}/comments/{comment}/react', [TicketCommentController::class, 'react'])
            ->middleware('permission:create_ticket')
            ->where('ticket', '[0-9]{1,18}')
            ->where('comment', '[0-9]{1,18}');
        Route::delete('/tickets/{ticket}/comments/{comment}/react', [TicketCommentController::class, 'unreact'])
            ->middleware('permission:create_ticket')
            ->where('ticket', '[0-9]{1,18}')
            ->where('comment', '[0-9]{1,18}');
    });

    // Report API routes — ability:reports:read (Issue #690)
    Route::middleware(['ability:reports:read', 'role_or_permission:manage_personnel'])->group(function () {
        Route::get('/reports/units', [ReportController::class, 'units']);
        Route::get('/reports/todos', [ReportController::class, 'todos']);
        Route::get('/reports/tickets', [ReportController::class, 'tickets']);
    });

    // Person API routes — ability:persons:read (Issue #690)
    Route::prefix('persons')->middleware(['ability:persons:read', 'role_or_permission:kargozini|manage_personnel'])->group(function () {
        Route::get('/', [PersonController::class, 'index']);
        Route::get('/{person}', [PersonController::class, 'show']);

        Route::middleware(['abilities:persons:write', 'role_or_permission:manage_personnel'])->group(function () {
            Route::post('/', [PersonController::class, 'store']);
            Route::put('/{person}', [PersonController::class, 'update']);
            Route::delete('/{person}', [PersonController::class, 'destroy']);
        });
    });

    // Todo API routes — ability:todos:read|todos:write (Issue #690), writes nested under abilities:todos:write (#837)
    Route::middleware(['ability:todos:read,todos:write', 'role_or_permission:calendar'])->group(function () {
        Route::get('/todos', [TodoController::class, 'index']);
        Route::get('/todos/{todo}', [TodoController::class, 'show'])
            ->where('todo', '[0-9]{1,18}');

        Route::middleware('abilities:todos:write')->group(function () {
            Route::post('/todos', [TodoController::class, 'store']);
            Route::put('/todos/{todo}', [TodoController::class, 'update'])
                ->where('todo', '[0-9]{1,18}');
            Route::delete('/todos/{todo}', [TodoController::class, 'destroy'])
                ->where('todo', '[0-9]{1,18}');
            Route::post('/todos/{todo}/toggle-complete', [TodoController::class, 'toggleComplete'])
                ->where('todo', '[0-9]{1,18}');
        });
    });

    // HR API routes (Issue #223, #444) — ability:hr:read (Issue #690)
    //
    // API audit: the group used to require `view_hr_dashboard` for every
    // endpoint, which made `manage_org_chart` a dead permission on the API
    // even though the web org chart accepts it (#1632). The org-chart reads
    // now use the same ANY gate as the web route, while the dashboard-only
    // surfaces (stats, personnel PII, analytics) stay on `view_hr_dashboard`.
    // `hr:read` is minted for either permission (ApiAbilities::MAP), so the
    // ability gate alone never widens access to `/hr/stats`.
    Route::prefix('hr')->middleware('ability:hr:read')->group(function () {
        // Org chart — `manage_org_chart|view_hr_dashboard` (ANY).
        Route::middleware('role_or_permission:manage_org_chart|view_hr_dashboard')->group(function () {
            Route::get('/org-chart', [OrgChartController::class, 'orgChart']);
            Route::get('/org-chart/expandable', [OrgChartController::class, 'orgChartExpandable']);
            Route::get('/org-chart/subtree/{unitId}', [OrgChartController::class, 'loadSubtree'])
                ->where('unitId', '[0-9]{1,18}');
        });

        // Dashboard-only reads.
        Route::middleware('role_or_permission:view_hr_dashboard')->group(function () {
            // Stats
            Route::get('/stats', [HrStatsController::class, 'stats']);
            Route::get('/vacancies', [HrStatsController::class, 'vacancies']);
            Route::get('/personnel', [HrStatsController::class, 'personnel']);
            Route::get('/personnel/{n_code}', [HrStatsController::class, 'personDetail']);

            // Analytics
            Route::get('/analytics/headcount-trend', [HrAnalyticsController::class, 'headcountTrend']);
            Route::get('/analytics/vacancy-trend', [HrAnalyticsController::class, 'vacancyTrend']);
            Route::get('/analytics/staffing-ratio', [HrAnalyticsController::class, 'staffingRatio']);
        });
    });

    // Notification API routes — Issue #690, split read/write per Issue #1002.
    //
    // Reads stay under `ability:notifications:read`; the two mutations (mark
    // read / mark-all-read) moved to their own `abilities:notifications:write`
    // group so a read-only token can no longer destroy unread-state signal.
    // Both abilities are minted unconditionally in `getApiTokenAbilities()`.
    // New notification endpoints must pick read vs write at creation. Tokens
    // issued before this split hold only `notifications:read` and get 403 on
    // the POST routes until they re-login / re-mint — no migration code, by
    // design.
    Route::middleware('ability:notifications:read')->group(function () {
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    });

    Route::middleware('abilities:notifications:write')->group(function () {
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead'])
            ->whereUuid('id');
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    });

    // GIS / Map API routes — ability:gis:read (Issue #690)
    //
    // Issue #895: `role_or_permission:map` → `role_or_permission:map|bw`.
    // `getApiTokenAbilities()` grants `gis:read` on `map|bw`, so a `bw`-only
    // holder was handed an ability this group would never accept — the grant
    // and the gate had been edited in different places. This matches the
    // traffic group above (`routes/api.php` `map|bw`) and the `AGENTS.md`
    // web-route precedent for `/it/networks` + `/it/wireless`.
    //
    // #1743: this group is no longer a uniform gate — the two DATA endpoints
    // also require the permission that already guards the same data elsewhere.
    // #2469: `/stats` keeps its route gate for the map unit count, but its
    // `hardware` and `open_tickets` fields are gated inside the controller by
    // the same data permissions (null when the caller lacks them) — it is not
    // a harmless aggregate for `map|bw`-only callers.
    Route::prefix('gis')->middleware(['ability:gis:read', 'role_or_permission:map|bw'])->group(function () {
        Route::get('/units', [GisController::class, 'units'])->name('api.gis.units');

        // #1743: the two DATA endpoints carry the same permission the app
        // already enforces for the identical data everywhere else
        // (`/api/hardware` and `/api/tickets`). Nested middleware is AND, so
        // `gis:read` + `map|bw` still apply on top.
        Route::get('/hardware', [GisController::class, 'hardware'])
            ->middleware('role_or_permission:manage_hardware')
            ->name('api.gis.hardware');
        Route::get('/tickets', [GisController::class, 'tickets'])
            ->middleware('role_or_permission:view_assigned_tickets|view_all_tickets')
            ->name('api.gis.tickets');
        Route::get('/stats', [GisController::class, 'stats'])->name('api.gis.stats');
        Route::get('/clusters', [GisController::class, 'clusters'])->name('api.gis.clusters');

        // Disease layer (issue #1245) — same gate as the rest of the group:
        // `gis:read` + `map|bw`. Read-only aggregates, no `manage_diseases`.
        Route::get('/diseases', [DiseaseMapController::class, 'diseases'])->name('api.gis.diseases');
        Route::get('/disease-stats', [DiseaseMapController::class, 'stats'])->name('api.gis.disease-stats');
        Route::get('/disease-map', [DiseaseMapController::class, 'map'])->name('api.gis.disease-map');
    });
});
