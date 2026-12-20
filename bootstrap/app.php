<?php

use App\Http\Controllers\ReadinessController;
use App\Http\Middleware\NoStoreApiResponses;
use App\Http\Middleware\NoStoreAuthenticatedResponses;
use App\Http\Middleware\RequestId;
use App\Http\Middleware\SafeSubstituteBindings;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\ValidateSessionEpoch;
use App\Http\Middleware\ValidateUnitContext;
use App\Jobs\SyncZabbixJob;
use App\Support\ApiError;
use App\Support\CacheHeaders;
use App\Support\Features;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Sentry\Laravel\Integration;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Issue #2276: readiness is deliberately outside the `web`
            // middleware group — a probe must not depend on session/cookie
            // storage to report that Redis is down.
            Route::get('/ready', ReadinessController::class)->name('health.ready');
        },
    )
    ->withSchedule(function (Schedule $schedule) {
        // Issue #864: the schedule used to live in App\Console\Kernel, which
        // nothing ever bound — withKernels() binds the base console kernel, so
        // `schedule:list` reported no tasks and `schedule:run` exited 0 having
        // done nothing. In the Laravel 11+ skeleton the schedule belongs here.
        // These definitions are moved verbatim from Kernel::schedule(); do not
        // retype a frequency or a timezone.
        //
        // Cache maintenance — hourly
        $schedule->command('cache:prune-stale')->hourly();

        // Issue #1305: every writer below carries an explicit lock expiry. The
        // default 1440 minutes *is* the whole interval of one daily run, so a
        // crashed run would hold the lock right up to the next scheduled start.
        // 60 minutes leaves the dailies ~23 hours to recover; 120 fits the
        // weekly archive. `data:archive` also locks inside the command, which
        // is what stops a manual run racing the scheduled one.
        // Maintenance tasks — daily at 03:00 Tehran time
        $schedule->command('maintenance:generate-due')->dailyAt('03:00')->withoutOverlapping(60);

        // Data archival — weekly Monday 04:00 Tehran time
        $schedule->command('data:archive')->weeklyOn(1, '04:00')->withoutOverlapping(120);

        // #1809: system (null-actor) activity rows are written by queue/scheduler
        // paths and ON DELETE SET NULL; whereIn('user_id', …) can never match them,
        // so the archive job's 90-day window silently skips them. Deliberately NOT
        // ->job(new ArchiveActivityLogsJob(90)): an org-wide run would also delete
        // user-owned logs older than 90 days and bypass the 12-month data:archive
        // policy. Inline so withoutOverlapping() is a real execution lock; Tuesday
        // 04:00 keeps it a day off data:archive.
        $schedule->command('activity:prune-null-actor')->weeklyOn(2, '04:00')->withoutOverlapping(120);

        // Issue #1692: the download removes its archive once it is sent, so any
        // archive still here is a leftover from a killed worker. 05:00 clears
        // them daily, between archival and report generation.
        $schedule->command('backup:prune-archives')->dailyAt('05:00')->withoutOverlapping(60);

        // #2056: creation used to be manual-only while pruning was already
        // scheduled. 02:00 keeps it clear of the 04:00/04:30 weekly jobs and
        // the 05:00 sweep; it writes into backup/scheduled, which the sweep
        // cannot reach (non-recursive glob). 120 minutes matches the other
        // dailies and exceeds a full 32-table export.
        $schedule->command('backup:create')->dailyAt('02:00')->withoutOverlapping(120);

        // #1759: a failed import now keeps its sheet for diagnosis; this bounds
        // how long it lives. 05:15 sits between archival cleanup and report
        // generation.
        $schedule->command('imports:prune-sheets')->dailyAt('05:15')->withoutOverlapping(60);

        // #1820: /api/login mints a token on every call and no prior token is
        // revoked, so guard-expired rows accumulated in personal_access_tokens.
        // 05:30 sits between imports:prune-sheets (05:15) and
        // reports:generate-daily (06:00). Sanctum keeps its default 24h grace,
        // so a row is removed once created_at passes expiration+24h (48h with
        // the default 1440-minute token lifetime).
        $schedule->command('sanctum:prune-expired')->dailyAt('05:30')->withoutOverlapping(60);

        // #2348: failed_jobs stores the full serialized payload plus exception
        // text (which may contain personal data), so it cannot grow forever.
        // Keep a 7-day (168h) window for inspection and prune daily at 05:45,
        // between the 05:30 Sanctum prune and 06:00 report generation.
        $schedule->command('queue:prune-failed', ['--hours' => 168])
            ->dailyAt('05:45')
            ->withoutOverlapping(60);

        // Report generation — daily at 06:00 Tehran time
        // Issue #1021: withoutOverlapping() so a slow run cannot stack on the
        // next one, matching the Zabbix entry below. This stays a command rather
        // than `->job(new GenerateDailyReportsJob)`: the job's queue connection
        // is already pinned (#1010), but `redis-reports` is consumed only by the
        // documented reports worker (install-guid.md §11), so a deployment with
        // just the default worker would never run it.
        $schedule->command('reports:generate-daily')
            ->dailyAt('06:00')
            ->withoutOverlapping(120);

        // Zabbix sync — every 5 minutes (dispatched as queued job).
        // #2411: the preview edition disables Zabbix; do not register the
        // polling job there. Re-enable with FEATURE_ZABBIX=true.
        if (Features::zabbixEnabled()) {
            $schedule->job(new SyncZabbixJob)
                ->everyFiveMinutes()
                ->withoutOverlapping(10);
        }

        // Issue #2333: evaluate config/monitoring.php thresholds and write the
        // scheduler heartbeat row. Every five minutes keeps the stale-heartbeat
        // alert (default 15 minutes) able to fire after two missed runs.
        $schedule->command('ops:check')
            ->everyFiveMinutes()
            ->withoutOverlapping(5);
    })
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->statefulApi();
        // Browser-submitted CSP reports arrive without a CSRF token (#742).
        $middleware->validateCsrfTokens(except: ['csp-report']);
        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'unit_context' => ValidateUnitContext::class,
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'feature' => EnsureFeatureEnabled::class,
        ]);
        $middleware->web(append: [
            // #1004: the mechanism behind Auth::logoutOtherDevices(). It keeps
            // the account's password hash in the session and ends the session
            // once that hash no longer matches — which is what makes other
            // devices' cookies die after a password change. Without it the
            // call in changePassword() is a no-op.
            AuthenticateSession::class,
            // #2112: a membership removal bumps the user's session epoch, so
            // this rejects every session that signed in before it — on pages
            // and on `/livewire/update`, which shares this group.
            ValidateSessionEpoch::class,
            SecurityHeaders::class,
            RequestId::class,
            // #2074: authenticated web responses may carry PII in their HTML,
            // so they must never be stored by the browser or a proxy. The
            // exception path repeats this for authenticated requests — see
            // `$exceptions->respond()` below.
            NoStoreAuthenticatedResponses::class,
        ]);

        // Issue #1068: the api stack is a separate group, so it needs its own
        // append. `/api/*` routes write the same application logs (and the
        // 401/403 envelopes should be quotable too), so the correlation id
        // belongs here as well.
        $middleware->api(append: [
            // #2112: a same-origin session-cookie API request runs
            // `EnsureFrontendRequestsAreStateful` (StartSession +
            // AuthenticateSession) before this, so the epoch check covers the
            // stateful path too. Bearer requests have no session and pass.
            ValidateSessionEpoch::class,
            RequestId::class,
            // #2046: every API payload is PII-bearing, so no client or shared
            // workstation may keep a copy past the scope that allowed it.
            NoStoreApiResponses::class,
        ], replace: [
            // #2187: an invalid bigint/uuid path segment reaches implicit
            // binding as a raw string, PostgreSQL rejects it with SQLSTATE
            // 22P02/22003, and the raw QueryException used to 500. The
            // replacement maps only that binding-origin pair to a 404; every
            // other database error still surfaces as a 500.
            SubstituteBindings::class => SafeSubstituteBindings::class,
        ]);

        // Trust proxies for HTTPS detection behind Cloudflare/load balancer.
        //
        // Issue #855: this defaulted to '*', which TrustProxies expands to
        // setTrustedProxies(['0.0.0.0/0', '::/0'], …) — every address on the
        // internet became a trusted proxy, so a client-supplied
        // X-Forwarded-Host/-Proto/-Port/-Prefix became the root of every
        // generated absolute URL (notification rows, paginator `links`,
        // asset(), and the guest redirect all inherit it).
        //
        // The default is now null — trust nothing — which is correct for the
        // documented direct nginx+FPM deployment. A deployment that DOES sit
        // behind a proxy must pin its ranges explicitly in TRUSTED_PROXIES,
        // then run `config:clear` / `optimize`: a cached config freezes the
        // value read here at boot (LoadEnvironmentVariables returns early when
        // config is cached), so editing .env alone would not take effect.
        //
        // X-Forwarded-For is deliberately NOT in the bitmask (#321): with an
        // unbounded trust list a client could forge its own IP, poisoning both
        // the throttle key and the audit-log IP column. That decision only
        // holds once the proxy list is pinned — reconciled in PR #878's
        // sibling (#855) body.
        $trustedProxies = env('TRUSTED_PROXIES');
        $middleware->trustProxies(
            at: $trustedProxies,
            headers: Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PREFIX
        );

        // Backstop that makes a wrong TRUSTED_PROXIES fail closed: with a host
        // allowlist, Request::getHost() throws on a host outside it instead of
        // silently adopting the client's value. Left empty, the allowlist
        // falls back to APP_URL — so a real deployment must set APP_URL (or
        // TRUSTED_HOSTS) to the hostname it actually serves.
        $middleware->trustHosts(at: array_filter(explode(',', (string) env('TRUSTED_HOSTS', ''))));
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(function ($request) {
            return $request->is('api/*') || $request->expectsJson();
        });

        // #2006: a response the exception handler renders never reaches
        // SecurityHeaders (the guest auth 302, a router-level 404/405, a CSRF
        // 419, a 429, a 500 raised before the web group or at bootstrap).
        // Re-apply the same six headers here. The nonce is always fresh: these
        // pages carry no nonce-bearing tag (Laravel's default error page inlines
        // two <style> blocks with no nonce, so an enforcing CSP only costs the
        // error page its styling — report-only, the default, is unaffected).
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            if ($request->is('api/*')) {
                // #1567: the api group deliberately has none of the six
                // security headers. #2046: it must still never be cached —
                // this response was rendered outside the api middleware
                // pipeline (an `auth:sanctum` 401 or an `Authorize` 403), so
                // the group's NoStoreApiResponses never saw it.
                return CacheHeaders::applyNoStore($response);
            }

            // #2074: a rendered early response (403/404/419/429/500) bypasses
            // the web group's NoStoreAuthenticatedResponses, so re-apply the
            // same directive for an authenticated caller. Guests keep the
            // framework default; an AuthenticateSession invalidation has
            // already cleared the guard and is therefore a guest response.
            if ($request->user() !== null) {
                CacheHeaders::applyNoStore($response);
            }

            return SecurityHeaders::apply($response, SecurityHeaders::freshNonce());
        });

        // Custom handling for NotFoundHttpException to return clean 404 responses
        $exceptions->render(function (NotFoundHttpException $e, $request) {
            if ($request->is('api/*')) {
                // #2287: every API 404 carries the same body so an out-of-scope
                // read cannot be told apart from a missing record — never leak
                // the exception message or class here, not even in debug.
                return ApiError::notFound();
            }

            if ($request->expectsJson()) {
                // In debug mode, return the full exception details
                if (config('app.debug')) {
                    return response()->json([
                        'message' => $e->getMessage(),
                        'exception' => get_class($e),
                    ], 404);
                }

                // In production, return a clean 404 message
                return response()->json([
                    'message' => 'Not Found',
                ], 404);
            }
        });

        // Custom handling for ModelNotFoundException (route model binding 404s)
        $exceptions->render(function (ModelNotFoundException $e, $request) {
            if ($request->is('api/*')) {
                // #2287: same generic body as NotFoundHttpException above.
                return ApiError::notFound();
            }

            if ($request->expectsJson()) {
                // In debug mode, return the full exception details
                if (config('app.debug')) {
                    return response()->json([
                        'message' => $e->getMessage(),
                        'exception' => get_class($e),
                    ], 404);
                }

                // In production, return a clean 404 message
                return response()->json([
                    'message' => 'Not Found',
                ], 404);
            }
        });

        // Register Sentry exception handler — captures unhandled exceptions and sends them to Sentry
        Integration::handles($exceptions);
    })->create();
