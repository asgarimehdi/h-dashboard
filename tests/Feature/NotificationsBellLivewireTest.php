<?php

namespace Tests\Feature;

use App\Models\Notification;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

class NotificationsBellLivewireTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();

        Cache::flush();
    }

    // ==================== Rendering ====================

    public function test_bell_renders_for_authenticated_user(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $this->actingAs($user);

        Livewire::test('notifications.bell')
            ->assertStatus(200);
    }

    // ==================== Mount / empty state ====================

    public function test_bell_mounts_with_empty_notifications(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $this->actingAs($user);

        Livewire::test('notifications.bell')
            ->assertSet('unreadCount', 0)
            ->assertSet('showDropdown', false)
            ->assertViewHas('notifications', fn ($notifications) => $notifications->isEmpty());
    }

    // ==================== Mark as read ====================

    public function test_mark_as_read_updates_notification(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $this->actingAs($user);

        $notif = Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'تست خواندن',
            'body' => 'متن تست',
            'icon' => 'o-bell',
            'color' => 'text-info',
            'is_read' => false,
        ]);

        Livewire::test('notifications.bell')
            ->assertSet('unreadCount', 1)
            ->call('markAsRead', $notif->id)
            ->assertSet('unreadCount', 0);

        $this->assertDatabaseHas('notifications', [
            'id' => $notif->id,
            'is_read' => true,
        ]);
    }

    // ==================== Issue #2340: follow stored url ====================

    public function test_bell_renders_stored_url_as_link_href(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $this->actingAs($user);

        Notification::create([
            'user_id' => $user->id,
            'type' => 'ticket_created',
            'title' => 'تیکت جدید',
            'url' => '/tickets/inbox',
            'is_read' => false,
        ]);

        Livewire::test('notifications.bell')
            ->call('toggleDropdown')
            ->assertSeeHtml('href="/tickets/inbox"')
            ->assertSeeHtml('openNotification');
    }

    public function test_bell_does_not_render_unsafe_url_as_href(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $this->actingAs($user);

        $unsafeUrls = [
            'https://evil.example/phish',
            'http://evil.example/phish',
            '//evil.example/phish',
            '/\\evil.example/phish',
            'javascript:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            'tickets/inbox',
        ];

        foreach ($unsafeUrls as $index => $unsafeUrl) {
            Notification::create([
                'user_id' => $user->id,
                'type' => 'test',
                'title' => 'نشانی ناامن '.$index,
                'url' => $unsafeUrl,
                'is_read' => false,
            ]);
        }

        $component = Livewire::test('notifications.bell')->call('toggleDropdown');

        foreach ($unsafeUrls as $unsafeUrl) {
            $component->assertDontSeeHtml('href="'.e($unsafeUrl).'"');
        }

        // Still rendered as a mark-as-read only item.
        $component->assertSeeHtml('openNotification')
            ->assertDontSeeHtml('href=');
    }

    public function test_opening_notification_marks_read_and_redirects_to_stored_url(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $this->actingAs($user);

        $notif = Notification::create([
            'user_id' => $user->id,
            'type' => 'ticket_created',
            'title' => 'تیکت جدید',
            'url' => '/tickets/inbox',
            'is_read' => false,
        ]);

        Livewire::test('notifications.bell')
            ->assertSet('unreadCount', 1)
            ->call('openNotification', $notif->id)
            ->assertRedirect('/tickets/inbox')
            ->assertSet('unreadCount', 0);

        $this->assertDatabaseHas('notifications', [
            'id' => $notif->id,
            'is_read' => true,
        ]);
    }

    public function test_opening_notification_without_safe_url_only_marks_read(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $this->actingAs($user);

        $notif = Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'بدون نشانی',
            'url' => 'https://evil.example/phish',
            'is_read' => false,
        ]);

        Livewire::test('notifications.bell')
            ->call('openNotification', $notif->id)
            ->assertNoRedirect();

        $this->assertDatabaseHas('notifications', [
            'id' => $notif->id,
            'is_read' => true,
        ]);
    }

    public function test_cannot_open_another_users_notification(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        ['user' => $otherUser] = $this->createUserWithUnit();
        $this->actingAs($user);

        $notif = Notification::create([
            'user_id' => $otherUser->id,
            'type' => 'ticket_created',
            'title' => 'تیکت کاربر دیگر',
            'url' => '/tickets/inbox',
            'is_read' => false,
        ]);

        Livewire::test('notifications.bell')
            ->call('openNotification', $notif->id)
            ->assertNoRedirect();

        $this->assertDatabaseHas('notifications', [
            'id' => $notif->id,
            'is_read' => false,
        ]);
    }

    // ==================== Mark all as read ====================

    public function test_mark_all_as_read_updates_all_notifications(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $this->actingAs($user);

        Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'اعلان اول',
            'is_read' => false,
        ]);
        Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'اعلان دوم',
            'is_read' => false,
        ]);

        Livewire::test('notifications.bell')
            ->assertSet('unreadCount', 2)
            ->call('markAllAsRead')
            ->assertSet('unreadCount', 0);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'title' => 'اعلان اول',
            'is_read' => true,
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'title' => 'اعلان دوم',
            'is_read' => true,
        ]);
    }
}
