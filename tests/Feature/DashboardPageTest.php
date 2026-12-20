<?php

use App\Models\ActivityLog;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Services\CacheInvalidationServiceInterface;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    // #2411: legacy suite exercises the Tickets-enabled surface.
    config(['features.tickets' => true]);
    $this->seed(PermissionSeeder::class);

    $this->seedLookupTables();

    $this->unit = Unit::create(['name' => 'واحد تست']);
    $this->person = Person::create([
        'n_code' => '1234567890',
        'f_name' => 'تست',
        'l_name' => 'کاربر',
        'u_id' => $this->unit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);

    $this->user = User::factory()->create([
        'n_code' => '1234567890',
        'password' => Hash::make('password'),
    ]);

    // Membership (`user_units`) is the sole source of scope (#1830, owner
    // decision D1=B). The fixture must hold it explicitly instead of leaning
    // on the person's HR `u_id`, which is no longer an access grant.
    $this->user->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => true]);
});

test('guest is redirected from dashboard', function () {
    $this->get('/dashboard')->assertRedirect('/login');
});

test('authenticated user can load dashboard', function () {
    $this->actingAs($this->user);
    $this->get('/dashboard')->assertStatus(200);
});

test('user without accessible unit is sent to the picker, not a 500', function () {
    $orphan = User::factory()->create([
        'n_code' => '0000000000',
        'password' => Hash::make('password'),
    ]);
    Person::where('n_code', '0000000000')->update(['u_id' => null]);

    $this->actingAs($orphan);

    // The dashboard sits behind `unit_context`: a memberless account has no
    // scope at all, so it is bounced to the picker rather than served a page
    // (#1830, owner decision D1=B). The component's own empty-scope
    // behaviour is pinned by the Livewire test below.
    $this->get('/dashboard')->assertRedirect('/select-context');
});

test('dashboard shows empty-scope message when no unit is accessible', function () {
    $orphan = User::factory()->create([
        'n_code' => '0000000000',
        'password' => Hash::make('password'),
    ]);
    Person::where('n_code', '0000000000')->update(['u_id' => null]);

    $this->actingAs($orphan);

    // #2053: the org-wide user/role totals used to ignore the scope entirely.
    // An empty scope means "in scope of nothing" — the cards must read zero.
    Livewire::test('dashboard')
        ->assertStatus(200)
        ->assertSee('واحدی برای نمایش انتخاب نشده')
        ->assertSet('totalPersons', 0)
        ->assertSet('totalTickets', 0)
        ->assertSet('totalUsers', 0)
        ->assertSet('totalRoles', 0);
});

test('dashboard user total counts only users in scope', function () {
    // A user whose HR person sits in a foreign unit and who holds no
    // membership must not be counted (#2053).
    $foreignUnit = Unit::create(['name' => 'واحد بیرونی']);
    Person::create([
        'n_code' => '4444444444',
        'f_name' => 'بیرونی',
        'l_name' => 'کاربر',
        'u_id' => $foreignUnit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);
    User::factory()->create(['n_code' => '4444444444']);

    // A member of the in-scope unit counts even without an HR unit (#849
    // pattern: `person.u_id OR user_units`).
    $member = User::factory()->create(['n_code' => '5555555555']);
    Person::where('n_code', '5555555555')->update(['u_id' => null]);
    $member->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => false]);

    $this->actingAs($this->user);

    Livewire::test('dashboard')->assertSet('totalUsers', 2);
});

test('dashboard user total excludes soft-deleted users', function () {
    $nCode = '6666666666';
    Person::create([
        'n_code' => $nCode,
        'f_name' => 'حذف',
        'l_name' => 'شده',
        'u_id' => $this->unit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);
    User::factory()->create(['n_code' => $nCode])->delete();

    // An active in-scope account keeps the assertion from passing on the old
    // unscoped count by accident: total must be 1 (me) + 1 (active) = 2.
    $active = User::factory()->create(['n_code' => '7777777777']);
    Person::where('n_code', '7777777777')->update(['u_id' => $this->unit->id]);
    $active->units()->attach($this->unit->id, ['role' => 'staff', 'is_primary' => false]);

    $this->actingAs($this->user);

    // #2053: the display count is not the audit list — trashed accounts are
    // excluded so the card matches `User::count()` and `/users`.
    Livewire::test('dashboard')->assertSet('totalUsers', 2);
});

test('dashboard role card is only visible to a manage_roles holder', function () {
    $this->actingAs($this->user);

    Livewire::test('dashboard')
        ->assertSet('totalRoles', 0)
        ->assertDontSee('تعداد نقش‌های تعریف‌شده');

    $this->user->givePermissionTo('manage_roles');

    // #2053: roles cannot be unit-scoped, so the card is permission-gated.
    Livewire::test('dashboard')
        ->assertSet('totalRoles', 1)
        ->assertSee('تعداد نقش‌های تعریف‌شده');
});

test('dashboard activity feed and link are gated on manage_users', function () {
    ActivityLog::create([
        'user_id' => $this->user->id,
        'type' => 'login',
        'description' => 'فعالیت محرمانه واحد',
    ]);

    $this->actingAs($this->user);

    // #2339: /activity-log requires manage_users, so the dashboard must not
    // surface the same feed or a link into a 403 to non-holders.
    $this->get('/activity-log')->assertForbidden();

    $component = Livewire::test('dashboard')
        ->assertDontSee('فعالیت محرمانه واحد')
        ->assertDontSee('/activity-log')
        ->assertDontSee('مشاهده همه');
    expect($component->instance()->recentActivities)->toHaveCount(0);

    $this->user->givePermissionTo('manage_users');

    $this->get('/activity-log')->assertOk();

    $holder = Livewire::test('dashboard')
        ->assertSee('فعالیت محرمانه واحد')
        ->assertSee('/activity-log')
        ->assertSee('مشاهده همه');
    expect($holder->instance()->recentActivities)->toHaveCount(1);
});

test('dashboard renders expected sections', function () {
    $this->actingAs($this->user);

    Livewire::test('dashboard')
        ->assertSee('داشبورد مدیریت اطلاعات سلامت')
        ->assertSee('روند ایجاد تیکت‌ها')
        ->assertSee('وضعیت وظایف');
});

test('dashboard ships the Highcharts core and accessibility modules', function () {
    $response = $this->actingAs($this->user)->get('/dashboard');

    // accessibility.js is load-bearing: Highcharts v12 ships a11y separately
    // and its core warns at runtime when the module is absent (#957).
    $response->assertSee('js/chart/highcharts.js');
    $response->assertSee('js/chart/accessibility.js');
});

test('dashboard does not ship the unused treemap, treegraph and exporting modules', function () {
    $response = $this->actingAs($this->user)->get('/dashboard');

    $response->assertDontSee('js/chart/treemap.js');
    $response->assertDontSee('js/chart/treegraph.js');
    $response->assertDontSee('js/chart/exporting.js');
});

test('dashboard with an active interval does not call $wire.mount()', function () {
    $this->user->settings = ['dashboard_refresh' => 60];
    $this->user->save();
    $this->actingAs($this->user);

    // #1164: `mount` is a protected Livewire lifecycle method; the refresh
    // timer must target refreshStats, never mount. Issue #1352: the timer
    // lives in the dashboardRefresh Alpine.data factory
    // (resources/js/app-components.js) now — the template only wires
    // x-data plus the interval, so the target is pinned in the module.
    Livewire::test('dashboard')
        ->assertStatus(200)
        ->assertDontSee('$wire.mount()')
        ->assertSeeHtml('x-data="dashboardRefresh"')
        ->assertSeeHtml('data-interval="60000"');

    $factory = (string) file_get_contents(resource_path('js/app-components.js'));
    $this->assertStringContainsString('this.$wire.refreshStats()', $factory);
    $this->assertStringNotContainsString('$wire.mount()', $factory);

    // #1914: a hidden tab must not poll; the factory owns the listener.
    $this->assertStringContainsString("document.addEventListener('visibilitychange'", $factory);
    $this->assertStringContainsString("document.removeEventListener('visibilitychange'", $factory);
    $this->assertStringContainsString("document.visibilityState === 'hidden'", $factory);
});

test('refreshStats re-runs the aggregation after invalidation', function () {
    $this->actingAs($this->user);

    $component = Livewire::test('dashboard')->assertSet('totalPersons', 1);

    // A new record in scope plus a version bump: the operation count is now
    // stale in the cache, and refreshStats() must re-run the aggregation
    // (a bare $refresh would re-render without re-querying).
    Person::create([
        'n_code' => '1122334455',
        'f_name' => 'دوم',
        'l_name' => 'کاربر',
        'u_id' => $this->unit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);
    app(CacheInvalidationServiceInterface::class)->increment('dashboard');

    $component->call('refreshStats')->assertSet('totalPersons', 2);
});

test('recent activities keep an in-scope trashed user and label them as inactive', function () {
    $nCode = '2222222222';
    Person::create([
        'n_code' => $nCode,
        'f_name' => 'غیرفعال',
        'l_name' => 'کاربر',
        'u_id' => $this->unit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);
    $trashed = User::factory()->create(['n_code' => $nCode]);
    $trashed->delete();

    ActivityLog::create([
        'user_id' => $trashed->id,
        'type' => 'login',
        'description' => 'ورود کاربر حذف‌شده درون‌محدوده',
    ]);

    // #2339: the feed is manage_users-gated; this test pins its unit scope.
    $this->user->givePermissionTo('manage_users');
    $this->actingAs($this->user);

    // #1057: the access list is a permission list, not a display list — a
    // soft-deleted account in scope must not erase its own audit trail.
    Livewire::test('dashboard')
        ->assertSee('ورود کاربر حذف‌شده درون‌محدوده')
        ->assertSee('کاربر غیرفعال');
});

test('recent activities hide a trashed user from an out-of-scope unit', function () {
    $foreignUnit = Unit::create(['name' => 'واحد بیرونی']);
    $nCode = '3333333333';
    Person::create([
        'n_code' => $nCode,
        'f_name' => 'بیرونی',
        'l_name' => 'کاربر',
        'u_id' => $foreignUnit->id,
        's_id' => 1,
        't_id' => 1,
        'e_id' => 1,
        'r_id' => 1,
    ]);
    $trashed = User::factory()->create(['n_code' => $nCode]);
    $trashed->delete();

    ActivityLog::create([
        'user_id' => $trashed->id,
        'type' => 'login',
        'description' => 'ورود کاربر حذف‌شده بیرون از محدوده',
    ]);

    // #2339: the feed is manage_users-gated; this test pins its unit scope.
    $this->user->givePermissionTo('manage_users');
    $this->actingAs($this->user);

    // The deletion-state widening must not widen the unit scope (#1057).
    Livewire::test('dashboard')
        ->assertDontSee('ورود کاربر حذف‌شده بیرون از محدوده')
        ->assertDontSee('کاربر غیرفعال');
});

test('dashboard_refresh = 0 renders no timer', function () {
    $this->user->settings = ['dashboard_refresh' => 0];
    $this->user->save();
    $this->actingAs($this->user);

    Livewire::test('dashboard')
        ->assertStatus(200)
        ->assertSet('refreshInterval', 0)
        ->assertDontSee('setInterval');
});
