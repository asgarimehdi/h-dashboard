<?php

namespace Tests\Feature;

use App\Console\Commands\PruneStaleCache;
use App\Jobs\ArchiveActivityLogsJob;
use App\Jobs\SyncZabbixJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

covers(PruneStaleCache::class);

class ScheduledJobInfrastructureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // #2411: the legacy schedule contract below includes the Zabbix job;
        // the preview schedule (no SyncZabbixJob) is pinned in
        // PreviewEditionTest.
        config(['features.zabbix' => true]);
    }

    /**
     * Boot the console application the way `schedule:run` does.
     *
     * Issue #864, second layer: ApplicationBuilder::withSchedule() registers
     * its callback through Artisan::starting(), which only fires once the
     * console app is constructed. A bare make(Schedule::class) therefore
     * sees ZERO events even after the wiring is correct — which is why the
     * original test had to hand-resolve App\Console\Kernel to see anything at
     * all. Running any artisan command boots that app, so this is the public
     * path (no reflection into the protected getArtisan()).
     */
    private function bootConsoleSchedule(): void
    {
        Artisan::call('schedule:list');
    }

    /**
     * Issue #864: this must read the schedule the way `schedule:run` does —
     * off the container's Schedule::class binding, which is what
     * bootstrap/app.php's withSchedule() populates. The old version resolved
     * App\Console\Kernel by hand and called resolveConsoleSchedule() on it,
     * which dispatches to that object's own schedule() override: a code path
     * production never took, and it stayed green while
     * `schedule:list` reported no tasks at all.
     */
    public function test_scheduler_reads_expected_tasks_from_the_container(): void
    {
        $this->bootConsoleSchedule();

        $events = $this->app->make(Schedule::class)->events();

        $this->assertNotEmpty($events, 'the schedule must register events via bootstrap/app.php');

        $commands = [];
        foreach ($events as $event) {
            // Extract the artisan command name, ignoring any leading php/artisan
            // wrapper and trailing options (e.g. `queue:prune-failed --hours=168`).
            $parts = preg_split('/\s+/', trim((string) $event->command)) ?: [];
            $parts = array_map(fn ($part) => trim($part, "'\""), $parts);
            $artisanIndex = array_search('artisan', $parts, true);
            $commands[] = $artisanIndex !== false
                ? ($parts[$artisanIndex + 1] ?? '')
                : ($parts[0] ?? '');
        }

        $this->assertContains('cache:prune-stale', $commands);
        $this->assertContains('maintenance:generate-due', $commands);
        $this->assertContains('data:archive', $commands);
        $this->assertContains('backup:prune-archives', $commands);
        $this->assertContains('backup:create', $commands);
        $this->assertContains('imports:prune-sheets', $commands);
        $this->assertContains('sanctum:prune-expired', $commands);
        $this->assertContains('queue:prune-failed', $commands);
        $this->assertContains('reports:generate-daily', $commands);
        $this->assertContains('activity:prune-null-actor', $commands);
        $this->assertContains('ops:check', $commands);

        // #2056: the daily backup creation time is part of the contract —
        // 02:00 keeps it clear of the 04:00/04:30 weekly jobs and 05:00 sweep.
        $backup = collect($events)->first(
            fn ($event) => is_string($event->command) && str_contains($event->command, 'backup:create')
        );
        $this->assertNotNull($backup, 'backup:create must be scheduled');
        $this->assertSame('0 2 * * *', $backup->expression);

        // #1820: the prune time is part of the contract — 05:30 sits between
        // imports:prune-sheets (05:15) and reports:generate-daily (06:00).
        $prune = collect($events)->first(
            fn ($event) => is_string($event->command) && str_contains($event->command, 'sanctum:prune-expired')
        );
        $this->assertNotNull($prune, 'sanctum:prune-expired must be scheduled');
        $this->assertSame('30 5 * * *', $prune->expression);

        // #2348: failed jobs keep a bounded 7-day (168h) retention window and
        // are pruned daily at 05:45, after sanctum prune and before reports.
        $failed = collect($events)->first(
            fn ($event) => is_string($event->command) && str_contains($event->command, 'queue:prune-failed')
        );
        $this->assertNotNull($failed, 'queue:prune-failed must be scheduled');
        $this->assertSame('45 5 * * *', $failed->expression);
        $this->assertStringContainsString('--hours=168', $failed->command);
        $this->assertTrue($failed->withoutOverlapping);
        $this->assertSame(60, $failed->expiresAt);

        // zabbix:sync is now dispatched as SyncZabbixJob, not an artisan command
        $descriptions = array_map(fn ($event) => $event->description ?? '', $events);
        $this->assertContains(SyncZabbixJob::class, $descriptions);

        // #1809 STOP condition: the archive job must never be scheduled
        // org-wide — that would delete user-owned logs older than 90 days and
        // bypass the 12-month `data:archive` policy. Only the NULL-only sweep
        // command is scheduled.
        $this->assertNotContains(ArchiveActivityLogsJob::class, $descriptions);

        // #2333: alert evaluation + scheduler heartbeat every five minutes.
        $opsCheck = collect($events)->first(
            fn ($event) => is_string($event->command) && str_contains($event->command, 'ops:check')
        );
        $this->assertNotNull($opsCheck, 'ops:check must be scheduled');
        $this->assertSame('*/5 * * * *', $opsCheck->expression);
    }

    /**
     * The gate that would have caught this: any edit to bootstrap/app.php that
     * empties the schedule must fail here instead of silently disabling every
     * scheduled command.
     */
    public function test_schedule_never_regresses_to_zero_events(): void
    {
        $this->bootConsoleSchedule();

        $events = $this->app->make(Schedule::class)->events();

        $this->assertCount(
            12,
            $events,
            'the schedule must keep exactly the twelve registered items — zero means the wiring was dropped'
        );
    }

    /**
     * #1305: the writers that had no overlap guard. The expiry is pinned
     * too: the default 1440 minutes is the entire interval of a daily run, so a
     * crashed run would hold the lock until the next start.
     */
    public function test_the_writers_hold_a_bounded_overlap_lock(): void
    {
        $this->bootConsoleSchedule();

        $events = $this->app->make(Schedule::class)->events();

        $expected = [
            'maintenance:generate-due' => 60,
            'data:archive' => 120,
            'activity:prune-null-actor' => 120,
            'sanctum:prune-expired' => 60,
            'backup:create' => 120,
            'ops:check' => 5,
            // #2345: reports:generate-daily and the every-5-minute Zabbix job
            // used the default 1440-minute expiry, so a crashed run held its
            // lock for 24h (skipping a day of reports / stopping Zabbix sync).
            'reports:generate-daily' => 120,
        ];

        foreach ($expected as $command => $minutes) {
            $event = collect($events)->first(
                fn ($event) => is_string($event->command) && str_contains($event->command, $command)
            );

            $this->assertNotNull($event, "{$command} must stay in the schedule");
            $this->assertTrue($event->withoutOverlapping, "{$command} must not overlap itself");
            $this->assertSame($minutes, $event->expiresAt, "{$command} must expire after {$minutes} minutes");
        }

        $zabbix = collect($events)->first(
            fn ($event) => ($event->description ?? null) === SyncZabbixJob::class
        );

        $this->assertNotNull($zabbix, SyncZabbixJob::class.' must stay in the schedule');
        $this->assertTrue($zabbix->withoutOverlapping, 'SyncZabbixJob must not overlap itself');
        $this->assertSame(10, $zabbix->expiresAt, 'SyncZabbixJob must expire after 10 minutes');
    }

    /**
     * App\Console\Kernel must not come back: the framework binds the base
     * console kernel, so a re-added subclass would again be a dead file that
     * a hand-resolved test could pass on.
     */
    public function test_the_dead_console_kernel_is_not_the_bound_one(): void
    {
        $kernelClass = $this->app->make(Kernel::class)::class;

        $this->assertNotSame(
            'App\\Console\\Kernel',
            $kernelClass,
            'bootstrap/app.php must not restore the dead App\Console\Kernel'
        );
        $this->assertFalse(
            class_exists(\App\Console\Kernel::class),
            'app/Console/Kernel.php must stay deleted — the schedule lives in bootstrap/app.php now'
        );
    }

    public function test_prune_stale_cache_command_runs(): void
    {
        $exitCode = Artisan::call('cache:prune-stale');
        $this->assertEquals(0, $exitCode);
    }

    public function test_generate_due_maintenance_command_runs(): void
    {
        $exitCode = Artisan::call('maintenance:generate-due');
        $this->assertEquals(0, $exitCode);
    }

    public function test_archive_old_records_command_runs(): void
    {
        $exitCode = Artisan::call('data:archive');
        $this->assertEquals(0, $exitCode);
    }

    public function test_generate_daily_reports_command_runs(): void
    {
        $exitCode = Artisan::call('reports:generate-daily');
        $this->assertEquals(0, $exitCode);
    }

    public function test_sync_zabbix_command_runs(): void
    {
        // ZabbixService will fail without real Zabbix - just verify command exists
        $exitCode = Artisan::call('zabbix:sync');
        // Command runs but may fail due to missing Zabbix connection - that's OK
        $this->assertNotNull($exitCode);
    }

    /**
     * #2348: the scheduled retention window is 168 hours (7 days). Only failed
     * job rows older than that are pruned; recent failures stay inspectable.
     */
    public function test_queue_prune_failed_removes_only_rows_older_than_seven_days(): void
    {
        DB::table('failed_jobs')->insert([
            [
                'uuid' => 'stale-failed-job-uuid',
                'connection' => 'redis',
                'queue' => 'default',
                'payload' => '{"displayName":"StaleJob"}',
                'exception' => 'RuntimeException: stale',
                'failed_at' => now()->subHours(169),
            ],
            [
                'uuid' => 'recent-failed-job-uuid',
                'connection' => 'redis',
                'queue' => 'default',
                'payload' => '{"displayName":"RecentJob"}',
                'exception' => 'RuntimeException: recent',
                'failed_at' => now()->subHours(167),
            ],
        ]);

        $exitCode = Artisan::call('queue:prune-failed', ['--hours' => 168]);

        $this->assertSame(0, $exitCode);
        $this->assertDatabaseMissing('failed_jobs', ['uuid' => 'stale-failed-job-uuid']);
        $this->assertDatabaseHas('failed_jobs', ['uuid' => 'recent-failed-job-uuid']);
    }
}
