<?php

use App\Models\Notification;
use App\Services\CacheInvalidationServiceInterface;
use Livewire\Component;

return new class extends Component
{
    public $notifications = [];

    public int $unreadCount = 0;

    public bool $showDropdown = false;

    public function mount(): void
    {
        $this->loadNotifications();
    }

    public function loadNotifications(): void
    {
        $userId = auth()->id();

        // Issue #1348: versioned read — 60 seconds is 1 minute. The scope
        // hash is the user id: the payload is fully determined by it.
        $cached = app(CacheInvalidationServiceInterface::class)->remember('notifications', (string) $userId, function () use ($userId) {
            $notifications = Notification::where('user_id', $userId)
                ->select('id', 'type', 'title', 'body', 'icon', 'color', 'url', 'is_read', 'created_at')
                ->latest()
                ->take(15)
                ->get();

            $unreadCount = Notification::where('user_id', $userId)
                ->where('is_read', false)
                ->count();

            return ['notifications' => $notifications, 'unreadCount' => $unreadCount];
        }, 1);

        $this->notifications = $cached['notifications'];
        $this->unreadCount = $cached['unreadCount'];
    }

    public function toggleDropdown(): void
    {
        $this->showDropdown = ! $this->showDropdown;
    }

    /**
     * Issue #2340: only same-origin relative paths may be navigated to.
     * Absolute URLs, protocol-relative `//host`, backslash tricks and
     * scheme URLs (javascript:, data:, …) are rejected so a stored url can
     * never turn the bell into an open redirect.
     */
    public function safeNotificationUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $url = trim($url);

        if ($url === '' || ! str_starts_with($url, '/')) {
            return null;
        }

        if (str_starts_with($url, '//') || str_contains($url, '\\')) {
            return null;
        }

        // Control characters can smuggle a second location past the parser.
        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return null;
        }

        return $url;
    }

    /**
     * Issue #2340: a click on a notification must both mark it read and take
     * the user to its stored target. Without a safe url it degrades to the
     * previous mark-as-read-only behaviour.
     */
    public function openNotification(int|string $id): void
    {
        $url = Notification::where('id', $id)
            ->where('user_id', auth()->id())
            ->value('url');

        $this->markAsRead($id);

        $safeUrl = $this->safeNotificationUrl(is_string($url) ? $url : null);

        if ($safeUrl !== null) {
            $this->redirect($safeUrl, navigate: false);
        }
    }

    public function markAsRead($id): void
    {
        Notification::where('id', $id)
            ->where('user_id', auth()->id())
            ->update(['is_read' => true, 'read_at' => now()]);
        // Query-builder update fires no model event — bump explicitly
        // (issue #1348).
        app(CacheInvalidationServiceInterface::class)->increment('notifications');
        $this->loadNotifications();
    }

    public function markAllAsRead(): void
    {
        Notification::where('user_id', auth()->id())
            ->where('is_read', false)
            ->update(['is_read' => true, 'read_at' => now()]);
        // Query-builder update fires no model event — bump explicitly
        // (issue #1348).
        app(CacheInvalidationServiceInterface::class)->increment('notifications');
        $this->loadNotifications();
    }
}; ?>

<div class="relative" wire:click.away="$set('showDropdown', false)">
    <button wire:click="toggleDropdown" class="btn-ghost btn-sm btn-circle relative hover:text-primary hover:bg-primary/10 transition-colors"
            aria-label="{{ $unreadCount > 0 ? 'اعلان‌ها، '.$unreadCount.' خوانده‌نشده' : 'اعلان‌ها' }}">
        <x-icon name="o-bell" class="w-5 h-5" />
        @if($unreadCount > 0)
        <span aria-hidden="true" class="absolute -top-1 -right-1 bg-error text-white text-[10px] font-bold rounded-full w-5 h-5 flex items-center justify-center">{{ $unreadCount > 99 ? '99+' : $unreadCount }}</span>
        @endif
    </button>

    @if($showDropdown)
    <div class="absolute left-0 mt-2 w-80 bg-base-100 rounded-xl shadow-xl border border-base-200 z-50 max-h-96 overflow-hidden" dir="rtl">
        <div class="flex items-center justify-between p-3 border-b border-base-200">
            <h3 class="font-bold text-sm">اعلان‌ها</h3>
            @if($unreadCount > 0)
            <button wire:click="markAllAsRead" class="text-xs text-primary hover:underline">خواندن همه</button>
            @endif
        </div>
        <div class="overflow-y-auto max-h-72">
            @forelse($notifications as $notif)
            @php($itemUrl = $this->safeNotificationUrl($notif['url'] ?? null))
            <a @if($itemUrl) href="{{ $itemUrl }}" @endif
                wire:click.prevent="openNotification('{{ $notif['id'] }}')"
                @if(! $itemUrl) role="button" tabindex="0" @endif
                class="flex items-start gap-3 p-3 hover:bg-base-200 transition cursor-pointer border-b border-base-100 {{ !$notif['is_read'] ? 'bg-primary/5' : '' }}">
                <x-icon name="{{ $notif['icon'] }}" class="w-5 h-5 {{ $notif['color'] }} mt-0.5" />
                <div class="flex-1 min-w-0">
                    <p class="text-sm font-bold {{ !$notif['is_read'] ? 'text-primary' : '' }}">{{ $notif['title'] }}</p>
                    @if($notif['body'])
                    <p class="text-xs text-base-content/60 line-clamp-2">{{ $notif['body'] }}</p>
                    @endif
                    <p class="text-[10px] text-base-content/40 mt-1">{{ \Carbon\Carbon::parse($notif['created_at'])->diffForHumans() }}</p>
                </div>
                @if(!$notif['is_read'])
                <span class="w-2 h-2 bg-primary rounded-full mt-2 shrink-0"></span>
                @endif
            </a>
            @empty
            <div class="text-center py-8 text-base-content/30">
                <x-icon name="o-bell-slash" class="w-10 h-10 mx-auto mb-2" />
                <p class="text-sm">اعلانی وجود ندارد</p>
            </div>
            @endforelse
        </div>
        @if(count($notifications) > 0)
        <div class="p-2 border-t border-base-200 text-center">
            <span class="text-xs text-base-content/40">آخرین {{ count($notifications) }} اعلان</span>
        </div>
        @endif
    </div>
    @endif
</div>
