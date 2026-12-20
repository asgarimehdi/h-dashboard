<?php

use App\Http\Controllers\Api\HardwareExportController;
use App\Http\Controllers\Api\PersonsExportController;
use App\Http\Controllers\Api\UnitsExportController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\TicketAttachmentController;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Support\ScopeFingerprint;
use Composer\InstalledVersions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;

Route::livewire('/login', 'auth.login')->name('login');

// CSP violation reports (#742) — public, unauthenticated, throttled: the
// Reporting-Endpoints header (SecurityHeaders) points browsers here. The
// Reporting API sends application/reports+json (an array of csp-violation
// envelopes); the legacy application/csp-report {"csp-report":{…}} shape is
// also accepted for compatibility. CspReportController validates shape/size
// and drops junk without logging (#1767). Same-app destination is temporary
// (#742); the final target is a separate-domain endpoint.
Route::post('/csp-report', CspReportController::class)
    ->middleware('throttle:60,1')
    ->name('csp.report');

// Hardware routes — require authentication, a valid unit context and the
// manage_hardware permission (Issue #216: guests must NOT see sensitive
// hardware data; #1830: a revoked session unit must not stay in scope).
Route::middleware(['auth', 'unit_context', 'role_or_permission:manage_hardware'])->group(function () {
    Route::livewire('/hardware', 'hardware.index');
    Route::livewire('/hardware/import', 'hardware.import-hardware.import-hardware')->name('hardware.import');
    Route::get('/hardware/export', [HardwareExportController::class, 'export'])
        ->middleware(['throttle:web-downloads', 'signed:relative'])
        ->name('hardware.export');
    Route::livewire('/maintenance', 'maintenance.index')->name('maintenance.index');
});

// #2074 — the client guard's "is my rendered page still in scope?" probe.
// Deliberately NOT behind `auth`: an expired session must answer a JSON 401
// (the guard reloads into the login page) instead of a 302 whose followed
// HTML would make the guard silently give up. Authenticated requests still
// get the web group's `private, no-store, max-age=0`.
Route::get('/scope/fingerprint', function () {
    $user = request()->user();

    if (! $user instanceof User) {
        return response()->json(['message' => 'Unauthenticated.'], 401);
    }

    return response()->json(['scope' => ScopeFingerprint::for($user)]);
})->middleware('throttle:60,1')->name('scope.fingerprint');

// Volt::route('/login', 'auth.login')->name('login');
// Route::livewire('/register', 'auth.register')->name('register');
// Define the logout
Route::post('/logout', function () {
    $userId = Auth::id();

    // ثبت فعالیت خروج
    if ($userId) {
        ActivityLogService::logout();
        Session::forget("user_{$userId}_display_name");
    }

    auth()->logout();
    request()->session()->invalidate();
    request()->session()->regenerateToken();

    // #2074: drop the browser's HTTP cache on the way out. This does NOT
    // touch Livewire's in-memory `wire:navigate` snapshots — the client
    // guard in resources/js/scope-guard.js owns those.
    return redirect('/')->withHeaders([
        'Clear-Site-Data' => '"cache"',
    ]);
})->name('logout');

// Protected routes here
Route::middleware('auth')->group(function () {
    Route::livewire('/select-context', 'select-context');

    // #2343: self-service password change is account-scoped, not unit-scoped.
    // A zero-unit account (memberships revoked or pre-assignment) can never
    // satisfy `unit_context`/`/select-context`, so keep this inside `auth` only.
    Route::livewire('/users/changepassword', 'auth.changepassword');

    Route::middleware('unit_context')->group(function () {
        Route::redirect('/', '/dashboard');
        Route::livewire('/dashboard', 'dashboard');

        Route::middleware('role_or_permission:manage_users')->group(function () {
            Route::livewire('/users', 'users.index');
        });

        Route::middleware('role_or_permission:organization')->group(function () {
            Route::livewire('/units', 'units.index');
            Route::get('/units/export', [UnitsExportController::class, 'export'])
                ->middleware(['throttle:web-downloads', 'signed:relative'])
                ->name('units.export');
            // #2055: whole-tree write, so the route carries the ministry/admin
            // ability as well as the organization permission of this group.
            // The wizard re-checks it in-component (Livewire bypasses route
            // middleware on /livewire/update) and the queued job re-validates it.
            Route::livewire('/units/import', 'units.import-units.import-units')
                ->middleware('can:import-units')
                ->name('units.import');
            Route::livewire('/units/chart', 'units.chart');
            // #2343: numeric-only path segment -> non-numeric/overflow ids 404
            // at route matching instead of reaching `mount(int $id)` and 500ing.
            Route::livewire('/units/{id}/map', 'units.map')
                ->where('id', '[0-9]{1,18}');
        });

        // ... more

        Route::middleware('role_or_permission:kargozini')->group(function () {
            Route::livewire('/kargozini/estekhdams', 'kargozini.estekhdam');
            Route::livewire('/kargozini/tahsils', 'kargozini.tahsil');
            Route::livewire('/kargozini/semats', 'kargozini.semat');
            Route::livewire('/kargozini/radifs', 'kargozini.radif');
        });

        // پرسنل — تصمیم ایشو #775: خواندن (لیست + خروجی) با unionـِ `kargozini`
        // و `manage_personnel` است (هر دو حوزه‌ی پرسنل‌اند و دارنده‌ی هرکدام
        // نباید لینک کور ببیند)، ولی نوشتن (import) فقط `manage_personnel`
        // می‌خواهد — هم‌راستا با API که برای write همین را می‌خواهد. جداول
        // lookup بالا فقط `kargozini` می‌مانند.
        Route::middleware('role_or_permission:kargozini|manage_personnel')->group(function () {
            Route::livewire('/kargozini/persons', 'kargozini.person');
            Route::get('/kargozini/persons/export', [PersonsExportController::class, 'export'])
                ->middleware(['throttle:web-downloads', 'signed:relative'])
                ->name('kargozini.persons.export');
        });

        Route::middleware('role_or_permission:manage_personnel')->group(function () {
            Route::livewire('/kargozini/persons/import', 'kargozini.import-persons.import-persons')->name('kargozini.persons.import');
        });

        // HR Dashboard (Issue #223)
        Route::middleware('role_or_permission:view_hr_dashboard')->group(function () {
            Route::livewire('/hr-dashboard', 'hr.dashboard')->name('hr.dashboard');
        });

        // چارت سازمانی — `manage_org_chart` تا امروز مجوزی مرده بود (فقط در
        // PermissionSeeder). اینجا اعمال می‌شود و `view_hr_dashboard` هم
        // پذیرفته می‌شود تا دسترسی فعلی از دست نرود.
        Route::middleware('role_or_permission:manage_org_chart|view_hr_dashboard')->group(function () {
            Route::livewire('/hr/org-chart', 'hr.org-chart')->name('hr.org-chart');
        });

        // مدیریت بیماری‌ها و فیلدهایشان (Issue #1242، فاز ۲) — ورودی منو در
        // فاز ۴ (#1246) آمد.
        Route::middleware('role_or_permission:manage_diseases')->group(function () {
            // Issue #1246، فاز ۴: دو صفحهٔ باقی‌مانده. گروه `unit_context` بیرونی
            // است (بالاتر)، پس `ValidateUnitContext` خودکار اعمال می‌شود.
            Route::livewire('/disease', 'disease.index')->name('disease.index');
            Route::livewire('/disease/create', 'disease.create')->name('disease.create');

            Route::livewire('/disease/manage', 'disease.manage')->name('disease.manage');
        });

        // پروندهٔ بیماران (Issue #1243، فاز ۲) — گروه جدا، نه تودرتو با
        // `disease.manage`/`map` (nesting = AND). پرمیژن دروازهٔ ورود است و
        // داده با `Patient::registryVisibleTo()` به واحدهای کاربر محدود می‌شود
        // (ADR 0003). ورودی منو فاز ۴.
        Route::middleware('role_or_permission:manage_diseases')->group(function () {
            Route::livewire('/disease/patients', 'disease.patients')->name('disease.patients');
        });

        Route::middleware('role_or_permission:map')->group(function () {
            Route::livewire('/maps/route', 'maps/route');
            Route::livewire('/maps/route2', 'maps/route2');
            Route::livewire('/maps/county', 'maps/county');
            Route::livewire('/maps/unit', 'maps/unit');
            Route::livewire('/maps/point', 'maps/point');

            // GIS Dashboard
            Route::livewire('/map', 'map.map-dashboard')->name('map');
        });

        // ابزارهای مدیریتی (IT) — هر مسیر با همان مجوزی که آیتم منو با آن رندر
        // می‌شود. `/it/networks` و `/it/wireless` عمداً `map` **یا** `bw` می‌پذیرند
        // (`bw` از قبل مجوز «آنالیز شبکه» بود و نگه داشته شد؛ قبلاً منو با `map`
        // و روت با `bw` گیت می‌شدند → دارنده‌ی `map` لینک را می‌دید و ۴۰۳ می‌گرفت).
        // توجه: بیرون از گروه `map` باشند، وگرنه عضو گروهِ تودرتو هم لازم می‌شود و
        // دارنده‌ی `bw` دوباره ۴۰۳ می‌گیرد.
        Route::middleware(['feature:zabbix', 'role_or_permission:map|bw'])->group(function () {
            Route::livewire('/it/wireless', 'it/wireless');
            Route::livewire('/it/networks', 'it/networks');
        });

        // مدیریت دستگاه‌های مانیتورینگ زبیکس (Issue #698) — مشاهده صفحات
        // شبکه/بی‌سیم همچنان پشت `map` است؛ مدیریت فقط برای دارندگان manage_zabbix.
        Route::middleware(['feature:zabbix', 'role_or_permission:manage_zabbix'])->group(function () {
            Route::livewire('/it/zabbix-devices', 'it/zabbix-devices')->name('it.zabbix-devices');
        });

        Route::middleware('role_or_permission:calendar')->group(function () {
            Route::livewire('/todo', 'todo.todo');
        });

        Route::middleware(['feature:tickets', 'role_or_permission:view_all_tickets'])->group(function () {
            Route::livewire('/monitoring', 'tickets.monitoring')->name('tickets.monitoring');
        });

        Route::prefix('tickets')->name('tickets.')->middleware('feature:tickets')->group(function () {
            Route::middleware('role_or_permission:create_ticket')->group(function () {
                Route::livewire('/new', 'tickets.create')->name('create');
            });
            Route::middleware('role_or_permission:view_assigned_tickets')->group(function () {
                Route::livewire('/inbox', 'tickets.inbox')->name('inbox');
            });
            // Issue #1276 — attachments moved to the private `local` disk, so the
            // only way to read one is this authenticated, unit-scoped route.
            // `auth` + `unit_context` are inherited from the enclosing groups.
            Route::get('/{ticket}/attachments/{attachment}', [TicketAttachmentController::class, 'show'])
                ->where('ticket', '[0-9]{1,18}')
                ->where('attachment', '[0-9]{1,18}')
                ->middleware('role_or_permission:view_assigned_tickets|view_all_tickets')
                ->name('attachments.download');
        });

        Route::middleware('role_or_permission:manage_users')->group(function () {
            Route::livewire('/activity-log', 'activity-log.index')->name('activity-log');
        });

        Route::middleware('role_or_permission:manage_roles')->group(function () {
            Route::livewire('/permissions', 'permissions/index')->name('permissions');
            Route::livewire('/roles', 'roles/index')->name('roles');
        });

        if (app()->isLocal()) {
            Route::middleware('role_or_permission:op-cache')->group(function () {
                // Serve the OPcache GUI from the Composer package (#2077), not a
                // vendored copy under resources/. `require_once` is required: the
                // package defines the global `Service` class, so a second include
                // in one process would fatal on a class redeclaration.
                Route::get('/op', function () {
                    $packagePath = InstalledVersions::isInstalled('amnuts/opcache-gui')
                        ? InstalledVersions::getInstallPath('amnuts/opcache-gui')
                        : null;
                    $path = $packagePath === null ? null : $packagePath.'/index.php';

                    if ($path === null || ! is_file($path)) {
                        abort(404, 'OPcache GUI not found.');
                    }

                    require_once $path;
                })->name('op');
            });
        }

        // جستجوی سراسری
        Route::livewire('/search', 'search.index')->name('search');

        // گزارش‌ها — با `manage_personnel` (هم‌راستا با API «persons:write»)،
        // نه پرمیشن جدید: ۱۸ پرمیشن موجود روی همه‌ی کاربران production تعریف
        // شده‌اند، پس افزودن پرمیشن تازه بدون seed روی دیتابیس موجود یعنی هیچ‌کس
        // (به‌جز admin که فقط در PermissionSeeder همگام می‌شود) گزارش‌ها را نبیند.
        Route::middleware(['feature:tickets', 'role_or_permission:manage_personnel'])->group(function () {
            Route::livewire('/reports/tickets', 'reports.advanced')->name('reports.tickets');
        });

        Route::middleware('role_or_permission:manage_personnel')->group(function () {
            Route::livewire('/reports/units', 'reports.units')->name('reports.units');
            Route::livewire('/reports/todos', 'reports.todos')->name('reports.todos');
            Route::livewire('/reports/persons', 'reports.persons')->name('reports.persons');
            Route::livewire('/reports/map-no-boundary', 'reports.map-no-boundary')->name('reports.map-no-boundary');
        });

        // تنظیمات کاربر
        Route::livewire('/settings', 'settings.index')->name('settings');

        // پروفایل کاربر (نیاز به لاگین)
        Route::livewire('/profile', 'profile.index')->name('profile');
        // ابزارهای مدیریتی
        Route::middleware('role_or_permission:manage_users')->group(function () {
            Route::livewire('/tools', 'tools.tools')->name('tools');
        });
    }); // unit_context
});

// Issue #1375 — بک‌آپ و بازگردانی جداول.
//
// این گروه عمداً بیرون از گروه `auth`/`unit_context` بالا و «خودش» با
// `auth` + `role:admin` بسته شده است: یک بک‌آپ کلِ یک جدول را می‌گیرد، نه
// ردیف‌های یک واحد، پس «متنِ واحد» نباید جلویش را بگیرد.
//
// دانلود یک GET ساده است: Livewire نمی‌تواند فایل برگرداند، پس دکمه‌ها
// `<a href>` هستند (نه `wire:click`) و پاسخ یک `BinaryFileResponse` است.
//
// #2049 — a bare GET is a CSRF-free trigger: any page an admin's browser
// visits can navigate to it and start a full dump. Both routes therefore also
// require a signed URL, minted by the backup page on every render with the
// shared `App\Support\SignedDownload::url()` helper (relative, so a host/proxy
// mismatch cannot 403 a legitimate admin, #855). The signature
// expires after 60 minutes. `signed:relative` is the FIRST layer; `role:admin`,
// `assertAdmin()` and `throttle:web-downloads` all stay.
//
// Known, accepted trade-off (owner decision): `throttle` runs before `signed`
// (Kernel middleware priority), so an unsigned request still spends the
// caller's own 10/min budget — a light self-DoS, never another user's.
Route::middleware(['auth', 'role:admin', 'throttle:web-downloads'])->group(function () {
    Route::get('/tools/backup/full', [BackupController::class, 'full'])
        ->middleware('signed:relative')
        ->name('backup.full');
    Route::get('/tools/backup/table/{table}', [BackupController::class, 'table'])
        ->middleware('signed:relative')
        ->name('backup.table');
});

// #1377 — the backup page (Livewire) is admin-only too, but it lives in its
// OWN group: a backup covers a WHOLE table, not the rows of one unit, so
// the `unit_context` group must not gate it. The download routes above stay
// where they are (they are plain GETs, not Livewire).
Route::middleware(['auth', 'role:admin'])->group(function () {
    Route::livewire('/tools/backup', 'backup.index')->name('backup');
});
