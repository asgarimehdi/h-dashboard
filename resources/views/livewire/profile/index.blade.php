<?php

use App\Models\ActivityLog;
use App\Models\Ticket;
use App\Models\Todo;
use App\Models\User;
use App\Services\AccessService;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

return new class extends Component
{
    use WithPagination;

    public $user;

    public int $totalTickets = 0;

    public int $completedTickets = 0;

    public int $pendingTickets = 0;

    public int $totalTodos = 0;

    public int $completedTodos = 0;

    public bool $showHelpModal = false;

    public function mount(): void
    {
        $this->user = auth()->user()->load(['person', 'units']);
        $userId = auth()->id();
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        // #2411: ticket stats are absent in the preview edition — skip the
        // Ticket queries and keep the public counters at zero.
        if (\App\Support\Features::ticketsEnabled()) {
            $this->totalTickets = Ticket::where('user_id', $userId)->accessible()->count();
            $this->completedTickets = Ticket::where('user_id', $userId)->accessible()->where('status', 'completed')->count();
            // Issue #2347 (F-5): canonical open definition — created/forwarded/accepted
            // and not archived. Rejected and archived tickets are closed, not pending.
            $this->pendingTickets = Ticket::where('user_id', $userId)->accessible()->open()->count();
        }

        // Issue #893: these two counts used to be `Todo::accessible()` alone, so
        // the profile page reported every todo in the unit as the viewer's own —
        // on a route with no permission gate at all. Mirroring the ticket stats
        // above is the whole fix: `accessible()` is a unit predicate only
        // (HasOrganizationalScope compiles it to a single `whereIn('unit_id')`),
        // so it can never express ownership. The owner predicate is
        // unconditional, so an empty unit scope still compiles to `0 = 1`.
        // Issue #917: null-unit contract — a unit-less todo belongs to its
        // creator, so "mine" also matches the viewer's own null-unit rows.
        // The predicate rides on the owner filter above: a bare `orWhereNull`
        // at the top level would re-open the #893 leak, but inside this group
        // the `user_id` constraint stays in force on both branches.
        $this->totalTodos = Todo::where('user_id', $userId)
            ->where(fn ($q) => $q->whereIn('unit_id', $accessibleIds)->orWhereNull('unit_id'))
            ->count();
        $this->completedTodos = Todo::where('user_id', $userId)
            ->where(fn ($q) => $q->whereIn('unit_id', $accessibleIds)->orWhereNull('unit_id'))
            ->where('is_completed', true)->count();
    }

    public function getUserTicketsProperty()
    {
        if (! \App\Support\Features::ticketsEnabled()) {
            return new \Illuminate\Pagination\LengthAwarePaginator([], 0, 10, 1, ['pageName' => 'tickets_page']);
        }

        return Ticket::where('user_id', auth()->id())
            ->accessible()
            ->with('unit')
            ->latest()
            ->paginate(10, pageName: 'tickets_page');
    }

    public function getUserTodosProperty()
    {
        // Issue #893: the tab body had the same missing owner predicate as the
        // stats above. `where('user_id', auth()->id())` leads the chain so it
        // stays independent of the unit scope.
        // Issue #917: null-unit contract — under #838 a unit-less todo belongs
        // to its creator, so "mine" also matches the viewer's own null-unit
        // rows. The unit predicate rides on the owner filter: `orWhereNull`
        // inside this group cannot leak foreign rows the way a top-level
        // `orWhereNull` would (that disjunct would re-open the leak).
        return Todo::where('user_id', auth()->id())
            ->where(fn ($q) => $q->whereIn('unit_id', app(AccessService::class)->accessibleUnitIds())->orWhereNull('unit_id'))
            ->latest()
            ->paginate(10, pageName: 'todos_page');
    }

    public function getUserActivitiesProperty()
    {
        return ActivityLog::where('user_id', auth()->id())
            ->latest()
            ->paginate(15, pageName: 'activities_page');
    }
}; ?>
@php
    $ticketsEnabled = \App\Support\Features::ticketsEnabled();
@endphp

<div dir="rtl">
    {{-- Header --}}
    <x-header title="پروفایل من" separator progress-indicator>
        <x-slot:actions>
            <x-help:button section="profile" wireModel="showHelpModal" />
            <x-theme-selector />
        </x-slot:actions>
    </x-header>

    <x-help:modal wireModel="showHelpModal" section="profile" />

    {{-- User Info Card --}}
    <x-card shadow class="mb-6">
        <div class="flex items-center gap-6">
            {{-- Avatar --}}
            <div class="avatar placeholder flex-shrink-0">
                <div class="bg-primary text-primary-content rounded-full w-20 h-20">
                    <span class="text-3xl font-bold">{{ mb_substr($user->name, 0, 1) }}</span>
                </div>
            </div>

            {{-- User Details --}}
            <div class="flex-1 min-w-0">
                <h2 class="text-xl font-bold">{{ $user->name }}</h2>
                <div class="flex flex-wrap gap-3 mt-2 text-sm text-base-content/60">
                    <span class="flex items-center gap-1">
                        <x-icon name="o-identification" class="w-4 h-4" />
                        کد ملی: {{ $user->n_code ?? '-' }}
                    </span>
                    <span class="flex items-center gap-1">
                        <x-icon name="o-building-office" class="w-4 h-4" />
                        {{ $user->person?->unit?->name ?? '-' }}
                    </span>
                    @if($user->units && $user->units->count())
                        <span class="flex items-center gap-1">
                            <x-icon name="o-user-group" class="w-4 h-4" />
                            {{ $user->units->pluck('name')->join('، ') }}
                        </span>
                    @endif
                </div>
            </div>

            {{-- Quick Actions --}}
            <div class="flex gap-2 flex-shrink-0">
                <x-button icon="o-key" label="تغییر رمز عبور" class="btn-outline btn-sm" link="/users/changepassword" />
            </div>
        </div>
    </x-card>

    {{-- Stats Cards --}}
    <div class="grid {{ $ticketsEnabled ? 'grid-cols-2 sm:grid-cols-4' : 'grid-cols-1 sm:grid-cols-2' }} gap-4 mb-6">
        @if($ticketsEnabled)
        <x-stat
            title="کل تیکت‌ها"
            value="{{ number_format($totalTickets) }}"
            icon="o-ticket"
            color="text-info"
            description="تعداد کل تیکت‌های ثبت‌شده"
        />
        <x-stat
            title="تکمیل شده"
            value="{{ number_format($completedTickets) }}"
            icon="o-check-circle"
            color="text-success"
            description="تیکت‌های پایان‌یافته"
        />
        <x-stat
            title="در انتظار"
            value="{{ number_format($pendingTickets) }}"
            icon="o-arrow-path"
            color="text-warning"
            description="تیکت‌های فعال"
        />
        @endif
        <x-stat
            title="وظایف"
            value="{{ $completedTodos }}/{{ $totalTodos }}"
            icon="o-calendar-days"
            color="text-primary"
            description="انجام شده از کل"
        />
    </div>

    {{-- Tabs Section --}}
    <div x-data="{ activeTab: '{{ $ticketsEnabled ? 'tickets' : 'todos' }}' }">
        {{-- Tab Navigation --}}
        <div class="tabs tabs-boxed mb-4 bg-base-200 p-1 rounded-lg">
            @if($ticketsEnabled)
            <a class="tab flex-1 gap-2 transition-all"
               :class="{ 'tab-active bg-base-100 shadow-sm font-bold': activeTab === 'tickets' }"
               @click="activeTab = 'tickets'">
                <x-icon name="o-ticket" class="w-4 h-4" />
                تیکت‌ها
                <x-badge :value="$totalTickets" class="badge-sm badge-info" />
            </a>
            @endif
            <a class="tab flex-1 gap-2 transition-all"
               :class="{ 'tab-active bg-base-100 shadow-sm font-bold': activeTab === 'todos' }"
               @click="activeTab = 'todos'">
                <x-icon name="o-calendar-days" class="w-4 h-4" />
                وظایف
                <x-badge :value="$totalTodos" class="badge-sm badge-primary" />
            </a>
            <a class="tab flex-1 gap-2 transition-all"
               :class="{ 'tab-active bg-base-100 shadow-sm font-bold': activeTab === 'activities' }"
               @click="activeTab = 'activities'">
                <x-icon name="o-clock" class="w-4 h-4" />
                فعالیت‌ها
            </a>
        </div>

        {{-- Tickets Tab — #2411: hidden with Tickets --}}
        @if($ticketsEnabled)
        <div x-show="activeTab === 'tickets'" x-transition>
            <x-card shadow>
                <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                    <x-icon name="o-ticket" class="w-5 h-5 text-info" />
                    تیکت‌های من
                </h3>

                @forelse($this->userTickets as $ticket)
                    <div class="flex items-center gap-3 p-3 rounded-lg hover:bg-base-200 transition border-b border-base-200 last:border-0">
                        {{-- Priority Indicator --}}
                        @php
                            $priorityClass = match($ticket->priority) {
                                'urgent' => 'bg-error',
                                'normal' => 'bg-info',
                                'low' => 'bg-base-content/20',
                                default => 'bg-base-content/20',
                            };
                        @endphp
                        <div class="w-1.5 h-10 rounded-full {{ $priorityClass }} flex-shrink-0"></div>

                        {{-- Ticket Info --}}
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center gap-2">
                                <p class="font-bold text-sm truncate">{{ $ticket->subject }}</p>
                                @if($ticket->ticket_code)
                                    <span class="text-[10px] text-base-content/40 font-mono">#{{ $ticket->ticket_code }}</span>
                                @endif
                            </div>
                            <p class="text-xs text-base-content/50 mt-0.5">
                                {{ $ticket->unit?->name ?? 'بدون واحد' }}
                            </p>
                        </div>

                        {{-- Status Badge --}}
                        @php
                            $statusClass = match($ticket->status) {
                                'created' => 'badge-info',
                                'accepted' => 'badge-warning',
                                'completed' => 'badge-success',
                                'forwarded' => 'badge-secondary',
                                'rejected' => 'badge-error',
                                default => 'badge-ghost',
                            };
                        @endphp
                        <x-badge :value="$ticket->status_name" class="{{ $statusClass }}" rounded />

                        {{-- Time --}}
                        <span class="text-[10px] text-base-content/40 whitespace-nowrap">
                            {{ $ticket->created_at?->diffForHumans() ?? '' }}
                        </span>
                    </div>
                @empty
                    <div class="text-center py-12 text-base-content/30">
                        <x-icon name="o-ticket" class="w-12 h-12 mx-auto mb-3" />
                        <p class="text-sm">هنوز تیکتی ثبت نشده</p>
                    </div>
                @endforelse

                @if($this->userTickets->hasPages())
                    <div class="mt-4 pt-4 border-t border-base-200">
                        {{ $this->userTickets->links() }}
                    </div>
                @endif
            </x-card>
        </div>
        @endif

        {{-- Todos Tab --}}
        <div x-show="activeTab === 'todos'" x-transition>
            <x-card shadow>
                <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                    <x-icon name="o-calendar-days" class="w-5 h-5 text-primary" />
                    وظایف من
                </h3>

                @forelse($this->userTodos as $todo)
                    <div class="flex items-center gap-3 p-3 rounded-lg hover:bg-base-200 transition border-b border-base-200 last:border-0">
                        {{-- Completion Status --}}
                        @if($todo->is_completed)
                            <x-icon name="o-check-circle" class="w-5 h-5 text-success flex-shrink-0" />
                        @else
                            <x-icon name="o-clock" class="w-5 h-5 text-warning flex-shrink-0" />
                        @endif

                        {{-- Todo Info --}}
                        <div class="flex-1 min-w-0">
                            <p class="font-bold text-sm {{ $todo->is_completed ? 'line-through text-base-content/50' : '' }}">
                                {{ $todo->title }}
                            </p>
                            <div class="flex items-center gap-3 text-[10px] text-base-content/40 mt-0.5">
                                @if($todo->start_at)
                                    <span>شروع: {{ \App\Support\JalaliDateFormatter::format(\Carbon\Carbon::parse($todo->start_at)) }}</span>
                                @endif
                                @if($todo->end_at)
                                    <span>پایان: {{ \App\Support\JalaliDateFormatter::format(\Carbon\Carbon::parse($todo->end_at)) }}</span>
                                @endif
                            </div>
                        </div>

                        {{-- Status Badge --}}
                        @if($todo->is_completed)
                            <x-badge value="انجام شده" class="badge-success" rounded />
                        @else
                            <x-badge value="در انتظار" class="badge-warning" rounded />
                        @endif
                    </div>
                @empty
                    <div class="text-center py-12 text-base-content/30">
                        <x-icon name="o-calendar-days" class="w-12 h-12 mx-auto mb-3" />
                        <p class="text-sm">هنوز وظیفه‌ای ثبت نشده</p>
                    </div>
                @endforelse

                @if($this->userTodos->hasPages())
                    <div class="mt-4 pt-4 border-t border-base-200">
                        {{ $this->userTodos->links() }}
                    </div>
                @endif
            </x-card>
        </div>

        {{-- Activities Tab --}}
        <div x-show="activeTab === 'activities'" x-transition>
            <x-card shadow>
                <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                    <x-icon name="o-clock" class="w-5 h-5 text-secondary" />
                    آخرین فعالیت‌ها
                </h3>

                @forelse($this->userActivities as $activity)
                    @php
                        $icon = match($activity->type) {
                            'created' => ['o-plus-circle', 'text-success'],
                            'updated' => ['o-pencil-square', 'text-info'],
                            'deleted' => ['o-trash', 'text-error'],
                            'login' => ['o-arrow-right-on-rectangle', 'text-primary'],
                            'logout' => ['o-arrow-left-on-rectangle', 'text-warning'],
                            default => ['o-document-text', 'text-base-content'],
                        };
                        $typeLabel = match($activity->type) {
                            'created' => 'ایجاد',
                            'updated' => 'ویرایش',
                            'deleted' => 'حذف',
                            'login' => 'ورود',
                            'logout' => 'خروج',
                            default => $activity->type,
                        };
                    @endphp
                    <div class="flex items-center gap-3 p-3 rounded-lg hover:bg-base-200 transition border-b border-base-200 last:border-0">
                        <x-icon name="{{ $icon[0] }}" class="w-5 h-5 {{ $icon[1] }} flex-shrink-0" />

                        <div class="flex-1 min-w-0">
                            <p class="text-sm truncate">{{ $activity->description }}</p>
                            <span class="text-[10px] text-base-content/40">{{ $typeLabel }}</span>
                        </div>

                        <span class="text-[10px] text-base-content/40 whitespace-nowrap">
                            {{ $activity->created_at?->diffForHumans() ?? '' }}
                        </span>
                    </div>
                @empty
                    <div class="text-center py-12 text-base-content/30">
                        <x-icon name="o-clock" class="w-12 h-12 mx-auto mb-3" />
                        <p class="text-sm">هنوز فعالیتی ثبت نشده</p>
                    </div>
                @endforelse

                @if($this->userActivities->hasPages())
                    <div class="mt-4 pt-4 border-t border-base-200">
                        {{ $this->userActivities->links() }}
                    </div>
                @endif
            </x-card>
        </div>
    </div>
</div>
