<?php

namespace Tests\Feature;

use App\Jobs\SyncZabbixJob;
use App\Models\DailyReport;
use App\Models\MaintenanceSchedule;
use App\Models\Ticket;
use App\Models\Unit;
use App\Models\User;
use App\Services\Zabbix\ZabbixClient;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Mockery;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Preview edition smoke audit (#2415): the disabled modules must fail closed on
 * every path the route middleware does not cover — Livewire component boots and
 * actions, scheduler commands/jobs — and the shared pages must not pay ticket
 * queries or serve stale cached counts after a flag flip.
 */
class PreviewEditionSmokeAuditTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    /** @var list<string> */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.tickets' => false, 'features.zabbix' => false]);
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Mockery::close();
    }

    /**
     * A user holding every permission the Ticket/Zabbix surfaces gate on.
     *
     * @return array{user: User, unit: Unit}
     */
    private function allPermissionsUser(): array
    {
        return $this->createUserWithUnit([
            'map', 'bw', 'manage_zabbix', 'manage_users', 'manage_hardware',
            'manage_personnel', 'view_hr_dashboard', 'manage_org_chart',
            'kargozini', 'organization', 'calendar', 'manage_roles',
            'manage_diseases', 'create_ticket', 'view_assigned_tickets',
            'view_all_tickets', 'manage_unit_tickets',
        ]);
    }

    private function createTicket(Unit $unit, array $overrides = []): Ticket
    {
        return Ticket::create(array_merge([
            'ticket_code' => 'T-'.strtoupper(substr(md5((string) mt_rand()), 0, 8)),
            'subject' => 'Preview ticket',
            'content' => 'Preview ticket body',
            'status' => 'created',
            'priority' => 'normal',
            'unit_id' => $unit->id,
        ], $overrides));
    }

    // ---------------------------------------------------------------
    //  Livewire surfaces (route middleware does not run on /livewire/update)
    // ---------------------------------------------------------------

    public function test_ticket_components_abort_when_tickets_are_disabled(): void
    {
        ['user' => $user] = $this->allPermissionsUser();
        $this->actingAs($user);

        foreach (['tickets.create', 'tickets.inbox', 'tickets.monitoring'] as $component) {
            Livewire::test($component)->assertNotFound();
        }
    }

    public function test_zabbix_components_abort_when_zabbix_is_disabled(): void
    {
        ['user' => $user] = $this->allPermissionsUser();
        $this->actingAs($user);

        foreach (['it.networks', 'it.wireless', 'it.zabbix-devices'] as $component) {
            Livewire::test($component)->assertNotFound();
        }
    }

    public function test_tools_archive_action_aborts_when_tickets_are_disabled(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->allPermissionsUser();
        $this->actingAs($user);

        $ticket = $this->createTicket($unit, [
            'status' => 'completed',
            'completed_at' => now()->subDays(60),
        ]);

        Livewire::test('tools.tools')
            ->call('archiveTickets')
            ->assertNotFound();

        $this->assertNull($ticket->fresh()->archived_at);
    }

    public function test_unit_ticket_capability_toggle_aborts_when_tickets_are_disabled(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->allPermissionsUser();
        $this->actingAs($user);

        $unit->forceFill(['can_receive_tickets' => false])->save();

        Livewire::test('units.index')
            ->call('toggleTicketCapability', $unit->id)
            ->assertNotFound();

        $this->assertFalse((bool) $unit->fresh()->can_receive_tickets);
    }

    public function test_tickets_report_type_aborts_on_livewire_update_when_disabled(): void
    {
        ['user' => $user] = $this->allPermissionsUser();
        $this->actingAs($user);

        // Even a shared report component must refuse the ticket report type on
        // an update request (the route `/reports/tickets` is already 404).
        Livewire::test('reports.advanced')
            ->assertOk()
            ->set('reportType', 'tickets')
            ->assertNotFound();
    }

    public function test_open_ticket_component_aborts_on_update_after_the_flag_is_flipped_off(): void
    {
        ['user' => $user] = $this->allPermissionsUser();
        $this->actingAs($user);
        config(['features.tickets' => true]);

        $component = Livewire::test('tickets.inbox')->assertOk();

        // Same open-tab hydration path as POST /livewire/update: boot() runs
        // again and must fail closed once the module is disabled.
        config(['features.tickets' => false]);
        $component->set('search', 'x')->assertNotFound();
    }

    public function test_open_zabbix_component_aborts_on_update_after_the_flag_is_flipped_off(): void
    {
        ['user' => $user] = $this->allPermissionsUser();
        $this->actingAs($user);
        config(['features.zabbix' => true]);

        $component = Livewire::test('it.networks')->assertOk();

        config(['features.zabbix' => false]);
        $component->set('showHelpModal', true)->assertNotFound();
    }

    public function test_search_results_exclude_tickets_when_disabled(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->allPermissionsUser();
        $this->actingAs($user);

        $this->createTicket($unit, ['subject' => 'PreviewUnicornTicket']);

        Livewire::test('search.index')
            ->set('query', 'PreviewUnicornTicket')
            ->call('search')
            ->assertSet('results.tickets', []);
    }

    // ---------------------------------------------------------------
    //  Shared pages do not query tickets when the module is off
    // ---------------------------------------------------------------

    public function test_dashboard_and_todo_do_not_query_tickets_when_disabled(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->allPermissionsUser();
        $this->actingAs($user);
        $this->createTicket($unit);

        $this->queries = [];
        DB::listen(fn ($query) => $this->queries[] = $query->sql);

        Livewire::test('dashboard')->assertOk();
        Livewire::test('todo.todo')->assertOk();

        $ticketQueries = array_values(array_filter(
            $this->queries,
            fn (string $sql): bool => str_contains($sql, '"tickets"') || str_contains($sql, 'tickets'),
        ));

        $this->assertSame([], $ticketQueries, 'shared pages must not run ticket queries while Tickets is disabled');
    }

    // ---------------------------------------------------------------
    //  Commands / jobs stay inert while disabled
    // ---------------------------------------------------------------

    public function test_zabbix_sync_command_and_job_do_nothing_when_zabbix_is_disabled(): void
    {
        config([
            'services.zabbix.out_item_id' => '100',
            'services.zabbix.in_item_id' => '200',
        ]);

        $client = Mockery::mock(ZabbixClient::class);
        $client->shouldNotReceive('traffic');
        $this->app->instance(ZabbixClient::class, $client);

        $exitCode = Artisan::call('zabbix:sync');

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('disabled', Artisan::output());
        $this->assertDatabaseCount('zabbix_sync_logs', 0);
        $this->assertTrue(Cache::missing(SyncZabbixJob::CACHE_KEY));

        (new SyncZabbixJob)->handle($client);

        $this->assertDatabaseCount('zabbix_sync_logs', 0);
        $this->assertTrue(Cache::missing(SyncZabbixJob::CACHE_KEY));
    }

    public function test_maintenance_generate_due_skips_when_tickets_are_disabled(): void
    {
        ['unit' => $unit] = $this->allPermissionsUser();
        $nextDue = now()->subDay()->startOfSecond();

        $schedule = MaintenanceSchedule::create([
            'unit_id' => $unit->id,
            'title' => 'HVAC inspection',
            'frequency' => 'monthly',
            'recurrence_interval' => 1,
            'next_due_at' => $nextDue,
        ]);

        $this->artisan('maintenance:generate-due')
            ->expectsOutputToContain('FEATURE_TICKETS=false')
            ->assertExitCode(0);

        $this->assertDatabaseCount('tickets', 0);
        $schedule->refresh();
        $this->assertNull($schedule->last_generated_at);
        $this->assertEquals($nextDue, $schedule->next_due_at);
    }

    public function test_daily_reports_skip_ticket_queries_when_tickets_are_disabled(): void
    {
        ['unit' => $unit] = $this->allPermissionsUser();
        $this->createTicket($unit);

        $this->queries = [];
        DB::listen(fn ($query) => $this->queries[] = $query->sql);

        $this->artisan('reports:generate-daily', ['--unit' => $unit->id])
            ->expectsOutputToContain('Generated 1 daily report(s)')
            ->assertExitCode(0);

        $report = DailyReport::query()->where('unit_id', $unit->id)->firstOrFail();
        $this->assertSame(0, $report->payload['open_tickets']);
        $this->assertStringNotContainsString('open tickets', $report->summary);

        $ticketQueries = array_values(array_filter(
            $this->queries,
            fn (string $sql): bool => str_starts_with(strtolower($sql), 'select') && str_contains($sql, '"tickets"'),
        ));
        $this->assertSame([], $ticketQueries);
    }

    // ---------------------------------------------------------------
    //  Cache keys are flag-aware: flipping the switch never serves stale counts
    // ---------------------------------------------------------------

    public function test_dashboard_cache_respects_a_ticket_flag_flip(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->allPermissionsUser();
        $this->actingAs($user);
        $this->createTicket($unit);

        config(['features.tickets' => true]);
        Livewire::test('dashboard')
            ->assertSet('totalTickets', 1)
            ->assertSet('openTickets', 1);

        config(['features.tickets' => false]);
        Livewire::test('dashboard')
            ->assertSet('totalTickets', 0)
            ->assertSet('openTickets', 0)
            ->assertDontSee('کل تیکت‌ها');
    }

    public function test_tools_stats_cache_respects_a_ticket_flag_flip(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->allPermissionsUser();
        $this->actingAs($user);
        $this->createTicket($unit);

        config(['features.tickets' => true]);
        Livewire::test('tools.tools')
            ->assertSet('stats.total_tickets', 1);

        config(['features.tickets' => false]);
        Livewire::test('tools.tools')
            ->assertSet('stats.total_tickets', 0);
    }

    public function test_gis_stats_cache_respects_a_ticket_flag_flip(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->allPermissionsUser();
        $unit->forceFill(['lat' => 35.7, 'lng' => 51.4])->save();
        $this->createTicket($unit);

        $token = $this->createApiToken($user, ['gis:read']);

        config(['features.tickets' => true]);
        $this->apiGet('/api/gis/stats', $token)
            ->assertOk()
            ->assertJsonPath('open_tickets', 1);

        config(['features.tickets' => false]);
        $this->apiGet('/api/gis/stats', $token)
            ->assertOk()
            ->assertJsonPath('open_tickets', 0);
    }
}
