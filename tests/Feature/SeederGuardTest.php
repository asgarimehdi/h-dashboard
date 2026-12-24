<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\ActivityLogSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoDiseaseDataSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PersonUserFromDeviceSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TicketSeeder;
use Database\Seeders\TodoSeeder;
use Database\Seeders\UsersTableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers([
    ActivityLogSeeder::class,
    DatabaseSeeder::class,
    DemoDiseaseDataSeeder::class,
    PersonUserFromDeviceSeeder::class,
    RoleSeeder::class,
    TicketSeeder::class,
    TodoSeeder::class,
    UsersTableSeeder::class,
]);

/**
 * #1036 — UsersTableSeeder ships three demo accounts sharing one trivial
 * literal password. The approved fix (option الف) is a production guard on
 * that seeder only, with the seeder detached from DatabaseSeeder's
 * reference-data batch so a production `migrate --seed` is never locked.
 *
 * #2322 — the same fail-closed rule now covers every seeder that creates
 * staff accounts or demo operational rows (PersonUserFromDeviceSeeder,
 * TicketSeeder, TodoSeeder, ActivityLogSeeder, DemoDiseaseDataSeeder), and
 * RoleSeeder no longer promotes user ids 1..3 in production. A production
 * seed is reference data only, on the first run and on every re-seed.
 */
class SeederGuardTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    /**
     * The demo accounts UsersTableSeeder inserts, and that RoleSeeder grants
     * `admin` to through `User::whereIn('id', [1, 2, 3])`.
     */
    private const DEMO_N_CODES = ['4411015056', '4400176134', '4400176143'];

    /**
     * The three demo accounts only get ids 1..3 (and therefore their `admin`
     * role) when the users sequence starts at 1. Postgres sequences are not
     * transactional, so RefreshDatabase's rollback does not restart them.
     *
     * Resets every public sequence, because which fixtures a randomly ordered
     * suite has already advanced is unknowable. Both tests that call this run
     * DatabaseSeeder to the end, whose resetPostgresSequences() puts every
     * sequence back at MAX(id) + 1.
     */
    private function restartSequences(): void
    {
        $sequences = DB::select(<<<'SQL'
            SELECT c.relname AS name
            FROM pg_class c
            WHERE c.relkind = 'S'
              AND c.relnamespace = (SELECT oid FROM pg_namespace WHERE nspname = 'public')
        SQL);

        foreach ($sequences as $sequence) {
            DB::statement("SELECT setval('\"{$sequence->name}\"', 1, false)");
        }
    }

    private function fakeProduction(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
    }

    public function test_users_table_seeder_refuses_to_run_in_production(): void
    {
        $this->fakeProduction();

        try {
            $this->artisan('db:seed', [
                '--class' => UsersTableSeeder::class,
                '--force' => true,
            ])->run();

            $this->fail('UsersTableSeeder باید در محیط production اجرا را رد کند.');
        } catch (RuntimeException $e) {
            // PHPUnit's own AssertionFailedError also extends RuntimeException,
            // so pin the class first: otherwise the fail() above would be caught
            // here too and reported as a confusing message mismatch.
            $this->assertSame(RuntimeException::class, $e::class);

            // A DB failure (e.g. the users.n_code FK) is a RuntimeException too;
            // assert the guard's own wording so this cannot pass on one.
            $this->assertStringContainsString(
                'UsersTableSeeder is disabled in production',
                $e->getMessage(),
                'پیام گارد باید صریح باشد'
            );
        }

        // در production هیچ حساب دمویی نباید ساخته شود.
        $this->assertDatabaseCount('users', 0);
    }

    public function test_demo_seeders_refuse_to_run_in_production(): void
    {
        $this->fakeProduction();

        $seeders = [
            PersonUserFromDeviceSeeder::class,
            TodoSeeder::class,
            ActivityLogSeeder::class,
            TicketSeeder::class,
            DemoDiseaseDataSeeder::class,
        ];

        foreach ($seeders as $seeder) {
            try {
                $this->artisan('db:seed', [
                    '--class' => $seeder,
                    '--force' => true,
                ])->run();

                $this->fail("{$seeder} باید در محیط production اجرا را رد کند.");
            } catch (RuntimeException $e) {
                // See the note in test_users_table_seeder_refuses_to_run_in_production:
                // PHPUnit's AssertionFailedError is a RuntimeException too, so pin
                // the class and the guard's own wording before trusting the catch.
                $this->assertSame(RuntimeException::class, $e::class);
                $this->assertStringContainsString(
                    class_basename($seeder).' is disabled in production',
                    $e->getMessage(),
                    'پیام گارد باید صریح باشد'
                );
            }
        }

        // #2322: even a direct `db:seed --class` must create nothing — no
        // staff accounts, no persons, no demo operational rows.
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('persons', 0);
        $this->assertDatabaseCount('todos', 0);
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertDatabaseCount('patients', 0);
        $this->assertDatabaseCount('disease_cases', 0);
    }

    public function test_role_seeder_does_not_promote_user_ids_in_production(): void
    {
        $this->fakeProduction();
        $this->restartSequences();

        $this->artisan('db:seed', [
            '--class' => PermissionSeeder::class,
            '--force' => true,
        ])->run();

        $users = User::factory()->count(3)->create();

        $this->assertSame([1, 2, 3], $users->pluck('id')->all());

        $this->artisan('db:seed', [
            '--class' => RoleSeeder::class,
            '--force' => true,
        ])->run();

        $adminRoleId = DB::table('roles')->where('name', 'admin')->value('id');
        $this->assertNotNull($adminRoleId, 'RoleSeeder باید نقش admin را در production بسازد.');

        // A production re-seed must not hand `admin` to whichever accounts
        // happen to hold ids 1..3; the first administrator is provisioned out
        // of band by the install guide.
        $this->assertSame(
            0,
            DB::table('model_has_roles')->where('role_id', $adminRoleId)->count(),
            'RoleSeeder نباید در production به شناسه‌های ۱ تا ۳ نقش admin بدهد.'
        );
    }

    public function test_database_seeder_keeps_the_admin_role_contract_outside_production(): void
    {
        $this->restartSequences();

        $this->seed(DatabaseSeeder::class);

        $demoIds = DB::table('users')
            ->whereIn('n_code', self::DEMO_N_CODES)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // RoleSeeder grants `admin` by id (1..3). Detaching UsersTableSeeder
        // must not break that contract — the call has to stay *before*
        // RoleSeeder in DatabaseSeeder.
        $this->assertSame([1, 2, 3], $demoIds, 'حساب‌های دموی seeder باید شناسه‌های ۱ تا ۳ را بگیرند.');

        $adminRoleId = DB::table('roles')->where('name', 'admin')->value('id');
        $this->assertNotNull($adminRoleId, 'RoleSeeder باید نقش admin را بسازد.');

        foreach ($demoIds as $userId) {
            $this->assertDatabaseHas('model_has_roles', [
                'role_id' => $adminRoleId,
                'model_type' => 'App\Models\User',
                'model_id' => $userId,
            ]);
        }

        // #2322 preserves the non-production demo experience: staff accounts
        // and demo operational rows are still seeded outside production.
        $this->assertGreaterThan(0, DB::table('users')->count(), 'حساب‌های دموی seeder باید در غیر production ساخته شوند.');
        $this->assertGreaterThan(0, DB::table('tickets')->count(), 'تیکت‌های دموی seeder باید در غیر production ساخته شوند.');
        $this->assertGreaterThan(0, DB::table('todos')->count(), 'کارهای دموی seeder باید در غیر production ساخته شوند.');
        $this->assertGreaterThan(0, DB::table('activity_logs')->count(), 'لاگ‌های دموی seeder باید در غیر production ساخته شوند.');
        $patientCount = DB::table('patients')->count();
        $this->assertGreaterThan(0, $patientCount, 'بیماران نمونه باید در غیر production ساخته شوند.');
        $this->assertSame(
            $patientCount * DB::table('diseases')->where('is_active', true)->count(),
            DB::table('disease_cases')->count(),
            'پرونده‌های بیماری نمونه باید برای هر بیمار و بیماری فعال ساخته شوند.'
        );
    }

    public function test_database_seeder_does_not_lock_reference_data_in_production(): void
    {
        $this->fakeProduction();
        $this->restartSequences();

        $this->artisan('db:seed', ['--force' => true])->run();

        // UsersTableSeeder is detached from the reference-data batch, so its
        // production refusal must not abort the batch: seeders placed after it
        // (RoleSeeder, UnitSeeder, ...) still run.
        $this->assertGreaterThan(0, DB::table('roles')->count(), 'RoleSeeder بعد از جایگاه seeder دمویی باید اجرا شود.');
        $this->assertGreaterThan(0, DB::table('units')->count(), 'دادهٔ مرجع واحدها باید در production seed شود.');

        foreach (self::DEMO_N_CODES as $nCode) {
            $this->assertDatabaseMissing('users', ['n_code' => $nCode]);
        }

        // #2322: the production seed is reference data only.
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('user_units', 0);
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('task_activities', 0);
        $this->assertDatabaseCount('todos', 0);
        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertDatabaseCount('patients', 0);
        $this->assertDatabaseCount('disease_cases', 0);
    }

    public function test_production_reseed_adds_no_staff_or_demo_operational_rows(): void
    {
        $this->fakeProduction();
        $this->restartSequences();

        $this->artisan('db:seed', ['--force' => true])->run();

        $roles = DB::table('roles')->count();
        $permissions = DB::table('permissions')->count();

        // RoleSeeder is legal in production (it defines roles/permissions, not
        // demo accounts) and must stay idempotent on a re-run.
        $this->artisan('db:seed', ['--class' => RoleSeeder::class, '--force' => true])->run();

        $this->assertSame($roles, DB::table('roles')->count(), 'اجرای دوبارهٔ RoleSeeder نباید نقش تکراری بسازد.');
        $this->assertSame($permissions, DB::table('permissions')->count(), 'اجرای دوبارهٔ RoleSeeder نباید مجوز تکراری بسازد.');

        // Re-running any guarded demo seeder must still refuse and add nothing.
        // (A full second `db:seed` run is not feasible in production: the
        // pre-existing reference seeders such as UnitTypeSeeder insert by
        // unique name and are not idempotent — unchanged by #2322.)
        foreach ([
            PersonUserFromDeviceSeeder::class,
            TodoSeeder::class,
            ActivityLogSeeder::class,
            TicketSeeder::class,
            DemoDiseaseDataSeeder::class,
        ] as $seeder) {
            try {
                $this->artisan('db:seed', [
                    '--class' => $seeder,
                    '--force' => true,
                ])->run();

                $this->fail("{$seeder} باید در اجرای دوبارهٔ production هم رد کند.");
            } catch (RuntimeException $e) {
                $this->assertSame(RuntimeException::class, $e::class);
                $this->assertStringContainsString(
                    class_basename($seeder).' is disabled in production',
                    $e->getMessage()
                );
            }
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('user_units', 0);
        $this->assertDatabaseCount('tickets', 0);
        $this->assertDatabaseCount('task_activities', 0);
        $this->assertDatabaseCount('todos', 0);
        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertDatabaseCount('patients', 0);
        $this->assertDatabaseCount('disease_cases', 0);
        $this->assertSame(0, DB::table('model_has_roles')->count());
    }
}
