<?php

namespace Tests\Feature;

use App\Jobs\SyncZabbixJob;
use App\Models\Unit;
use App\Models\User;
use App\Support\Features;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(Features::class);

/**
 * Preview edition (#2411): Tickets and Zabbix are disabled by default. These
 * tests prove the disabled state explicitly (config set to false in setUp),
 * not merely that the enabled surface keeps working.
 */
class PreviewEditionTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Prove the disabled state explicitly rather than leaning on defaults.
        config(['features.tickets' => false, 'features.zabbix' => false]);
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    /**
     * User holding every permission the Ticket/Zabbix surfaces gate on, so a
     * route returning 404 cannot be explained by a missing permission.
     *
     * @return array{user: User, unit: Unit}
     */
    private function createAllPermissionsUser(): array
    {
        return $this->createUserWithUnit([
            'map', 'bw', 'manage_zabbix', 'manage_users', 'manage_hardware',
            'manage_personnel', 'view_hr_dashboard', 'manage_org_chart',
            'kargozini', 'organization', 'calendar', 'manage_roles',
            'manage_diseases', 'create_ticket', 'view_assigned_tickets',
            'view_all_tickets', 'manage_unit_tickets',
        ]);
    }

    public function test_web_ticket_routes_return_not_found_when_tickets_are_disabled(): void
    {
        ['user' => $user] = $this->createAllPermissionsUser();
        $this->actingAs($user);

        foreach ([
            '/tickets/new',
            '/tickets/inbox',
            '/tickets/1/attachments/1',
            '/monitoring',
            '/reports/tickets',
        ] as $url) {
            $this->get($url)->assertNotFound();
        }
    }

    public function test_web_zabbix_routes_return_not_found_when_zabbix_is_disabled(): void
    {
        ['user' => $user] = $this->createAllPermissionsUser();
        $this->actingAs($user);

        foreach ([
            '/it/networks',
            '/it/wireless',
            '/it/zabbix-devices',
        ] as $url) {
            $this->get($url)->assertNotFound();
        }
    }

    public function test_ticket_api_endpoints_return_not_found_when_tickets_are_disabled(): void
    {
        ['user' => $user] = $this->createAllPermissionsUser();
        $token = $this->createApiToken($user, [
            'tickets:read',
            'tickets:write',
            'reports:read',
            'gis:read',
        ]);

        // Reads
        $this->apiGet('/api/tickets', $token)->assertNotFound();
        $this->apiGet('/api/tickets/1', $token)->assertNotFound();
        $this->apiGet('/api/tickets/1/comments', $token)->assertNotFound();
        $this->apiGet('/api/tickets/1/attachments/1', $token)->assertNotFound();
        $this->apiGet('/api/reports/tickets', $token)->assertNotFound();
        $this->apiGet('/api/gis/tickets', $token)->assertNotFound();

        // Writes
        $this->apiPost('/api/tickets', [
            'subject' => 'Preview',
            'content' => 'Preview',
            'priority' => 'normal',
        ], $token)->assertNotFound();
        $this->apiPost('/api/tickets/1/comments', [
            'content' => 'Preview',
        ], $token)->assertNotFound();
        $this->apiPost('/api/tickets/1/attachments', [], $token)->assertNotFound();
    }

    public function test_zabbix_api_endpoints_return_not_found_when_zabbix_is_disabled(): void
    {
        ['user' => $user] = $this->createAllPermissionsUser();
        $token = $this->createApiToken($user, ['traffic:read']);

        $this->apiGet('/api/zabbix/traffic', $token)->assertNotFound();
        $this->apiGet('/api/zabbix/multi-latest', $token)->assertNotFound();
    }

    public function test_sidebar_hides_ticket_and_zabbix_links_when_disabled(): void
    {
        ['user' => $user] = $this->createAllPermissionsUser();
        $this->actingAs($user);
        Session::put('current_unit_name', 'واحد تست');

        $html = Blade::render('<x-layouts.app>محتوا</x-layouts.app>');

        foreach ([
            '/tickets/new',
            '/tickets/inbox',
            '/monitoring',
            '/reports/tickets',
            '/it/networks',
            '/it/wireless',
            '/it/zabbix-devices',
        ] as $href) {
            $this->assertStringNotContainsString(
                'href="'.$href.'"',
                $html,
                "Preview sidebar must not link to disabled module route {$href}."
            );
        }

        $this->assertStringNotContainsString('مدیریت تیکت‌ها', $html);
        $this->assertStringNotContainsString('راهنما و پشتیبانی', $html);

        // Unrelated navigation remains intact.
        foreach (['/dashboard', '/todo', '/map', '/hardware'] as $href) {
            $this->assertStringContainsString('href="'.$href.'"', $html);
        }
    }

    public function test_dashboard_hides_ticket_and_zabbix_widgets_when_disabled(): void
    {
        ['user' => $user] = $this->createAllPermissionsUser();
        $this->actingAs($user);

        Livewire::test('dashboard')
            ->assertStatus(200)
            ->assertSet('totalTickets', 0)
            ->assertSet('openTickets', 0)
            ->assertSet('completedTickets', 0)
            ->assertSet('todayTickets', 0)
            ->assertDontSee('کل تیکت‌ها')
            ->assertDontSee('تیکت‌های باز')
            ->assertDontSee('تیکت‌های تکمیل شده')
            ->assertDontSee('روند ایجاد تیکت‌ها')
            ->assertDontSee('وضعیت تیکت‌ها')
            ->assertDontSee('ارتباط تیکت و وظایف')
            ->assertDontSee('آمار تفصیلی تیکت‌ها')
            ->assertDontSee('sync زیبکس')
            ->assertSee('وضعیت وظایف');
    }

    public function test_sync_zabbix_job_is_not_registered_in_the_scheduler_when_zabbix_is_disabled(): void
    {
        Artisan::call('schedule:list');

        $events = $this->app->make(Schedule::class)->events();

        $this->assertNotEmpty($events, 'the schedule must still register its other events');

        $descriptions = array_map(fn ($event) => $event->description ?? '', $events);
        $this->assertNotContains(SyncZabbixJob::class, $descriptions);

        $commands = [];
        foreach ($events as $event) {
            $parts = preg_split('/\s+/', trim((string) $event->command)) ?: [];
            $parts = array_map(fn ($part) => trim($part, "'\""), $parts);
            $artisanIndex = array_search('artisan', $parts, true);
            $commands[] = $artisanIndex !== false
                ? ($parts[$artisanIndex + 1] ?? '')
                : ($parts[0] ?? '');
        }

        // The rest of the schedule is unaffected.
        $this->assertContains('reports:generate-daily', $commands);
    }

    public function test_help_sections_for_disabled_features_are_filtered_out(): void
    {
        $this->assertSame(
            ['tickets', 'networks', 'wireless', 'zabbix-devices'],
            Features::disabledHelpSections()
        );

        foreach (['tickets', 'networks', 'wireless', 'zabbix-devices'] as $section) {
            $this->assertFalse(Features::helpSectionEnabled($section));
        }
        $this->assertTrue(Features::helpSectionEnabled('dashboard'));

        $html = Blade::render('<x-help:modal section="dashboard" />');
        $matched = preg_match('/data-sections="([^"]*)"/', $html, $matches);
        $this->assertSame(1, $matched, 'help modal must expose its filtered section list');

        $sections = explode(',', $matches[1] ?? '');
        $this->assertContains('dashboard', $sections);
        $this->assertNotContains('tickets', $sections);
        $this->assertNotContains('networks', $sections);
        $this->assertNotContains('wireless', $sections);
        $this->assertNotContains('zabbix-devices', $sections);
    }

    public function test_preview_edition_config_defaults_disable_tickets_and_zabbix(): void
    {
        $defaults = require config_path('features.php');

        $this->assertIsArray($defaults);
        $this->assertFalse($defaults['tickets']);
        $this->assertFalse($defaults['zabbix']);
    }

    public function test_main_routes_remain_healthy_when_features_are_disabled(): void
    {
        ['user' => $user] = $this->createAllPermissionsUser();
        $this->actingAs($user);

        $this->get('/dashboard')->assertOk();
        $this->get('/todo')->assertOk();
        $this->get('/map')->assertOk();
        $this->get('/hardware')->assertOk();

        $token = $this->createApiToken($user, ['gis:read', 'hardware:read']);
        $this->apiGet('/api/gis/units', $token)->assertOk();
        $this->apiGet('/api/hardware', $token)->assertOk();
    }
}
