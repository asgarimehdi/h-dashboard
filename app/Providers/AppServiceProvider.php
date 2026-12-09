<?php

namespace App\Providers;

use App\Models\ActivityLog;
use App\Models\Boundary;
use App\Models\Disease;
use App\Models\DiseaseCase;
use App\Models\DiseaseFieldDef;
use App\Models\Hardware;
use App\Models\Patient;
use App\Models\Person;
use App\Models\PersonalAccessToken;
use App\Models\Region;
use App\Models\Ticket;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\UnitPopulation;
use App\Models\User;
use App\Observers\HardwareAuditObserver;
use App\Services\AccessService;
use App\Services\CacheInvalidationService;
use App\Services\CacheInvalidationServiceInterface;
use App\Services\Zabbix\ServiceZabbixClient;
use App\Services\Zabbix\ZabbixClient;
use App\Services\ZabbixService;
use App\Support\TokenReuseDetector;
use App\Support\UnitsImportPrivilege;
use App\Support\VendorRouteGuard;
use App\View\Components\AccessibleMenuItem;
use App\View\Components\CspChoicesOffline;
use App\View\Components\CspFile;
use App\View\Components\CspMain;
use App\View\Components\CspMenuSub;
use App\View\Components\CspModal;
use App\View\Components\CspTable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // #2176: lineage lives on the token model, so every Sanctum resolution
        // (`findToken`, `User::tokens()`, prune) must use our model, not the
        // vendor one. Registered here so it is in place before any guard runs.
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        $this->app->singleton(
            CacheInvalidationServiceInterface::class,
            CacheInvalidationService::class
        );

        // AccessService is stateless, so binding it is NOT the #984 fix — the fix
        // is the request-level memo inside it, and that memo is only useful if
        // the container hands out ONE instance per request. `scoped()` gives
        // exactly that lifecycle: shared for the request/job, reset between them
        // (so a long-running worker or Octane never carries a stale access array
        // into the next request).
        $this->app->scoped(AccessService::class);

        // Zabbix transport behind a typed interface (#741). Resolved per call
        // so tests that bind a `ZabbixService` instance still get their mock
        // wrapped — see ServiceZabbixClient's docblock.
        $this->app->bind(
            ZabbixClient::class,
            fn ($app) => new ServiceZabbixClient($app->make(ZabbixService::class))
        );
    }

    public function boot(): void
    {
        // #2176: central reuse detection. The callback sees the token row
        // before the guard rejects it, which the route closure never can — a
        // rotated tombstone must revoke its whole family, not just 401.
        Sanctum::authenticateAccessTokensUsing([TokenReuseDetector::class, 'handle']);

        // #2055: the units import is a whole-tree write, not a scoped edit.
        // One ability stands in for the owner decision "ministry/admin, not
        // `organization` alone"; the route (`can:import-units`), the wizard
        // component and the queued job all ask this same Gate, so the check
        // cannot drift between them. It is a Gate, not a Spatie permission:
        // a permission missing from a deployment's DB answers `false` and
        // would silently lock every non-admin out (see UnitsImportPrivilege).
        Gate::define('import-units', function (?User $user): bool {
            return $user !== null
                && $user->getAllPermissions()->contains('name', 'organization')
                && UnitsImportPrivilege::allows($user);
        });

        // #1729: Livewire funnels every server-side action (import previews,
        // global search, GIS, bulk ticket/hardware actions) through one update
        // endpoint. Its default route carries only the `web` group, so a single
        // client can loop expensive actions with no budget — guests included,
        // because /login is itself a Livewire component. This is an
        // endpoint-wide last line, not a replacement for per-action budgets.
        //
        // 120/min, not the 60 of `api-user`: the import pages poll every 3s
        // (20/min per page, 40/min with two tabs) and `wire:model.live`
        // debounces at 150ms, so typing a search emits roughly one call per
        // key. 120 is still a ~2 req/s ceiling.
        // `optional()` (not `?->`) is the repo's null-safe spelling here: the
        // limiter must survive a guest (the /login page is Livewire) and
        // PHPStan rejects `?->` on a non-nullable `user()` signature.
        RateLimiter::for('livewire-update', function ($request) {
            return Limit::perMinute(120)->by(
                optional($request->user())->id ?? $request->ip()
            );
        });

        // #1729: re-register the update route with that limiter. `web` must be
        // listed first: StartSession/Auth must run before the limiter so
        // `$request->user()` sees the session user (guests fall back to IP).
        // Livewire appends RequireLivewireHeaders itself; the separate upload
        // route keeps its own throttle:60,1.
        Livewire::setUpdateRoute(function ($handle, $path) {
            return Route::post($path, $handle)->middleware(['web', 'throttle:livewire-update']);
        });

        // Per-user API rate limiter (replaces IP-based throttle)
        RateLimiter::for('api-user', function ($request) {
            return Limit::perMinute(60)->by(
                $request->user()->id ?? $request->ip()
            );
        });

        // #1712: the web download routes (three exports + the two backup zips)
        // each build a whole table — or the whole database — before the
        // response starts. One shared budget per user across all five, so
        // hammering any of them is capped. `?->` is deliberate: on every route
        // carrying this limiter `auth` runs first, but a null user must not
        // turn into an ErrorException here.
        RateLimiter::for('web-downloads', function ($request) {
            return Limit::perMinute(10)->by(
                optional($request->user())->id ?? $request->ip()
            );
        });

        // #1666: login budget for /api/login. Two independent limits:
        //  - per-account: keyed by the SUBMITTED n_code only, so rotating
        //    source IPs cannot reset it (the actual fix);
        //  - per-IP: keeps the old throttle:5,1 budget and stops one host
        //    spraying many accounts.
        // Keys are prefixed so the two limits never share a counter. The
        // middleware hashes them (md5(limiterName.key)), so raw n_code never
        // reaches the cache.
        RateLimiter::for('api-login', function ($request) {
            $nCode = $request->input('n_code');

            // Throttle runs BEFORE validation, so work from the raw input: a
            // missing or non-scalar n_code gets the IP limit only, and the
            // limiter never 500s on a hostile body.
            $account = is_string($nCode) || is_int($nCode) ? (string) $nCode : '';

            // Bound pre-validation work: the route caps n_code at max:10, but
            // this limiter runs BEFORE validation. Character-based (matches
            // max:10) and suffix-free — Str::limit would append '...' and is
            // width-based.
            $account = Str::substr($account, 0, 10);

            $limits = [
                Limit::perMinute(5)->by('ip:'.$request->ip()),
            ];

            if ($account !== '') {
                $limits[] = Limit::perMinute(5)->by(
                    'account:'.Str::transliterate(Str::lower($account))
                );
            }

            return $limits;
        });

        // Register anonymous help components with colon syntax for Blade
        Blade::component('components.help.button', 'help:button');
        Blade::component('components.help.modal', 'help:modal');

        // #957 (step 2): maryUI's sortable `<th>` carries no `aria-sort` and no
        // `tabindex`, and it is built inside the vendor component's own render()
        // heredoc — no call-site attribute can reach it. Re-registering the
        // alias is the only faithful fix; `<x-table>` keeps working unchanged
        // because CspTable extends Mary's Table through AccessibleTable.
        //
        // #957 (step 2, second half): the sidebar marks the current page with a
        // CSS class only, so a screen reader reports no location at all.
        // `mary-active-menu` must survive — Mary's MenuSub greps the rendered
        // child markup for it to decide that a submenu is open.
        //
        // Both must run AFTER MaryServiceProvider::boot(), which registers the
        // same aliases. It does: package providers boot before
        // bootstrap/providers.php.
        //
        // Deploys must run `view:clear` before `view:cache` — Blade keys a
        // compiled view on the source file's mtime, not on the alias table, so
        // a cache carried over from before this change keeps Mary's markup.
        Blade::component('table', CspTable::class);
        Blade::component('menu-item', AccessibleMenuItem::class);

        // CSP-compat overrides (#1352): app-owned MaryUI components whose
        // x-data literals the CSP-safe Alpine build cannot evaluate.
        // CspTable replaces the AccessibleTable alias and inherits its
        // ariaSort() — see each class docblock for the exact diff.
        Blade::component('main', CspMain::class);
        Blade::component('menu-sub', CspMenuSub::class);
        Blade::component('modal', CspModal::class);
        Blade::component('choices-offline', CspChoicesOffline::class);
        Blade::component('file', CspFile::class);

        // Help sections live in `config/help.php` and are included directly by
        // `components/help/modal.blade.php`; no `help-content:` alias is
        // registered here (#1535 — one registry, not four).

        // Register Hardware Audit observer for field-level change tracking
        // (single unified audit source — replaces the old HardwareHistory observer)
        Hardware::observe(HardwareAuditObserver::class);

        // Invalidate report caches on Todo/Ticket changes (Issue #320)
        $invalidate = function (array $namespaces) {
            $cache = app(CacheInvalidationServiceInterface::class);
            $cache->batch(function () use ($namespaces, $cache) {
                foreach ($namespaces as $ns) {
                    $cache->increment($ns);
                }
            });
        };

        // `calendar` belongs here too: the todo calendar caches its event
        // payload per scope + window, so a Todo write that misses this bump
        // leaves the calendar page serving the pre-write list for the full
        // 60-minute TTL — a created todo absent, an edited one stale, a
        // deleted one still on the grid (#2050 surfaced it as an
        // order-dependent TodoLivewireTest failure).
        $todoNamespaces = ['report_todos', 'dashboard', 'calendar'];
        Todo::created(fn () => $invalidate($todoNamespaces));
        Todo::updated(fn () => $invalidate($todoNamespaces));
        Todo::deleted(fn () => $invalidate($todoNamespaces));

        $ticketNamespaces = ['report_tickets', 'gis', 'calendar', 'dashboard', 'tools_stats'];
        Ticket::created(fn () => $invalidate($ticketNamespaces));
        Ticket::updated(fn () => $invalidate($ticketNamespaces));
        Ticket::deleted(fn () => $invalidate($ticketNamespaces));

        // Invalidate units report + hierarchy + GIS + HR caches on Unit changes (Issues #340, #372, #391)
        // `disease_maps` belongs here too: `region_id`, `parent_id` and
        // `is_active` change both the scope and the case attribution (#1245).
        $unitNamespaces = ['report_units', 'unit_hierarchy', 'gis', 'hr_stats', 'disease_maps'];
        Unit::created(fn () => $invalidate($unitNamespaces));
        Unit::updated(fn () => $invalidate($unitNamespaces));
        Unit::deleted(fn () => $invalidate($unitNamespaces));

        // Issue #1348: the activity-log page caches its accessible-user list
        // and type counts under `activity_log`, and the tools page caches its
        // counts under `tools_stats`. User creation/deletion, a Person moving
        // units (or being created/deleted), and any ActivityLog write must
        // bump them. This wiring lives here — beside the Ticket/Unit wiring —
        // so Person.php stays untouched for #1347. Known gap, accepted with
        // the 5-minute TTL bound: user↔unit pivot syncs in Blade
        // (users/index, kargozini/person) fire no model event.
        User::created(fn () => $invalidate(['activity_log']));
        User::deleted(fn () => $invalidate(['activity_log']));
        Person::saved(function (Person $model) use ($invalidate): void {
            if ($model->wasChanged('u_id') || $model->wasRecentlyCreated) {
                $invalidate(['activity_log']);
            }
        });
        Person::deleted(fn () => $invalidate(['activity_log']));
        ActivityLog::created(fn () => $invalidate(['activity_log', 'tools_stats']));

        // Issue #1245: every disease-domain write invalidates the map layer.
        // Bulk `DB::table()` updates fire no model event — documented in
        // references/api-endpoints.md as the known limit of this hook.
        $diseaseNamespaces = ['disease_maps'];

        /** @var list<class-string<Model>> $diseaseModels */
        $diseaseModels = [
            Disease::class,
            DiseaseCase::class,
            DiseaseFieldDef::class,
            Patient::class,
            UnitPopulation::class,
            Region::class,
            Boundary::class,
        ];

        foreach ($diseaseModels as $model) {
            $model::created(fn () => $invalidate($diseaseNamespaces));
            $model::updated(fn () => $invalidate($diseaseNamespaces));
            $model::deleted(fn () => $invalidate($diseaseNamespaces));
        }

        // #1761: the disease catalogue is view data for the filter and the new-case
        // picker. Kept out of `$diseaseNamespaces`: case/patient writes must not
        // invalidate it.
        $diseaseCatalogNamespaces = ['disease_catalog'];
        Disease::created(fn () => $invalidate($diseaseCatalogNamespaces));
        Disease::updated(fn () => $invalidate($diseaseCatalogNamespaces));
        Disease::deleted(fn () => $invalidate($diseaseCatalogNamespaces));

        // Issue #951: the vendored maryUI upload endpoint is not mounted. See
        // App\Support\VendorRouteGuard for why the route has to be stripped
        // from the router rather than left unregistered-and-guessed-at.
        //
        // The hook is registered from INSIDE a booted callback on purpose.
        // Routes are populated by booted callbacks too — AppRouteServiceProvider
        // loads routes/web.php in one, and with `route:cache` the cached file is
        // `require`d in a further one — so a hook registered directly from
        // boot() can run BEFORE the vendor route exists and strip nothing.
        // Application::fireAppCallbacks() re-checks the callback count on every
        // pass, so registering again from inside a booted callback is what
        // places this after them in both the cached and uncached paths.
        $this->app->booted(function () {
            $this->app->booted(fn () => VendorRouteGuard::strip(
                $this->app->make(Router::class),
                'mary.upload'
            ));
        });
    }
}
