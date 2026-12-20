<?php

use App\Models\Ticket;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccessService;
use App\Services\CacheInvalidationServiceInterface;
use App\Traits\PersianNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;

return new class extends Component
{
    use PersianNormalizer;

    public string $query = '';

    public array $results = ['tickets' => [], 'todos' => [], 'users' => [], 'units' => []];

    public bool $hasSearched = false;

    public bool $showHelpModal = false;

    /**
     * Shortest query (in CHARACTERS, not bytes) that triggers a search.
     * `strlen()` counted bytes, so one Persian letter (2 bytes) passed (#1483).
     * Measured after trim(): whitespace is not a search term.
     */
    private const MIN_SEARCH_LENGTH = 2;

    private function hasSearchableQuery(): bool
    {
        return mb_strlen(trim($this->query)) >= self::MIN_SEARCH_LENGTH;
    }

    public function updatedQuery(): void
    {
        if (! $this->hasSearchableQuery()) {
            $this->results = ['tickets' => [], 'todos' => [], 'users' => [], 'units' => []];
            $this->hasSearched = false;

            return;
        }
        $this->search();
    }

    public function search(): void
    {
        if (! $this->hasSearchableQuery()) {
            return;
        }

        /** @var User $user */
        $user = auth()->user();
        $q = $this->query;
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();
        $cache = app(CacheInvalidationServiceInterface::class);
        $accessibleJoin = implode(',', $accessibleIds);

        // Issue #2008: the in-scope user-id list is the most expensive read in
        // this method (two whereHas subqueries over the whole users table) and
        // it is only needed to scope the users branch and to build the results
        // key. Cached for the same 30s the results live, a typing burst pays it
        // once instead of once per debounced keystroke. Sharing the
        // `global_search` namespace keeps restore-time invalidation working
        // without registering a new namespace.
        /** @var array<int, int> $userIds */
        $userIds = Cache::remember(
            $cache->cacheKey('global_search', 'userids:'.md5($accessibleJoin)),
            30,
            function () use ($accessibleIds): array {
                // Issue #897: mirror users/index.blade.php:404-410 — person.u_id
                // in scope OR a user_units row in scope. whereHas('person') alone
                // drops person-less admin accounts that users.index lists.
                return User::query()
                    ->where(function (Builder $query) use ($accessibleIds) {
                        $query->whereHas('person', fn (Builder $personQuery) => $personQuery->whereIn('u_id', $accessibleIds))
                            ->orWhereHas('units', fn (Builder $unitQuery) => $unitQuery->whereIn('units.id', $accessibleIds));
                    })
                    ->pluck('id')
                    ->toArray();
            }
        );

        // Issue #897: gate INSIDE search(), before the cache — a route-level
        // role_or_permission middleware is NOT re-applied on
        // POST /livewire/update (#892), so updatedQuery()/search() stays
        // reachable from an already-serialized snapshot without this check.
        $canViewTickets = \App\Support\Features::ticketsEnabled()
            && $user->canAny(['view_assigned_tickets', 'view_all_tickets']);
        $canViewUsers = $user->can('manage_users');
        // #2337: units and todos branches must match the route gates of their
        // destination pages (`organization`, `calendar`), or non-holders see
        // results whose only action 403s.
        $canViewUnits = $user->can('organization');
        $canViewTodos = $user->can('calendar');

        // Issue #897: versioned per-user key. The old
        // global_search:md5(...) key collided across users with identical
        // scopes and bypassed CacheInvalidationService invalidation.
        // cacheKey() prefixes {namespace}:v{version}: so a namespace bump
        // invalidates; uid + gate flags in $extra isolate users from each
        // other. TTL stays 30s as before — remember() would reinterpret it
        // as minutes.
        $scopeHash = md5($q.':'.$accessibleJoin.':'.implode(',', $userIds));
        $extraHash = md5(serialize([
            'uid' => $user->id,
            'tickets' => $canViewTickets,
            'users' => $canViewUsers,
            'units' => $canViewUnits,
            'todos' => $canViewTodos,
        ]));
        $cacheKey = $cache->cacheKey('global_search', $scopeHash, $extraHash);

        $this->results = Cache::remember($cacheKey, 30, function () use ($q, $accessibleIds, $user, $userIds, $canViewTickets, $canViewUsers, $canViewUnits, $canViewTodos) {
            // Split query into words for multi-word search (e.g. "مهدی عسگری").
            // Issue #1722: "%" and "_" in a word are LIKE metacharacters, not
            // literal text. Escape ONLY — these columns have no folded copy
            // (tickets/todos), so normalizing the term here would stop a name
            // stored with an Arabic variant matching the same typed query.
            $terms = array_map(
                fn (string $term): string => self::escapeLikeWildcards($term),
                preg_split('/\s+/', trim($q), -1, PREG_SPLIT_NO_EMPTY) ?: []
            );

            return [
                // Issue #897: projections, not models — Blade reads only
                // id/subject/ticket_code/status + unit name.
                'tickets' => $canViewTickets ? Ticket::accessible()
                    ->where(function ($query) use ($terms) {
                        foreach ($terms as $term) {
                            $query->where(function ($inner) use ($term) {
                                $inner->where('subject', 'like', "%{$term}%")
                                    ->orWhere('ticket_code', 'like', "%{$term}%");
                            });
                        }
                    })
                    ->with(['unit:id,name'])
                    ->latest()
                    ->take(10)
                    ->get(['id', 'ticket_code', 'subject', 'status', 'unit_id'])
                    ->map(fn (Ticket $ticket) => [
                        'id' => $ticket->id,
                        'ticket_code' => $ticket->ticket_code,
                        'subject' => $ticket->subject,
                        'status' => $ticket->status,
                        'unit' => $ticket->unit->only(['id', 'name']),
                    ])
                    ->all() : [],

                // Issue #897: projections, not models — Blade reads only
                // title/start_at/is_completed.
                // Issue #917: null-unit contract — the grouped predicate from
                // getEvents()/AccessibleTodo, written out because PHPStan
                // cannot resolve a local scope without larastan. The owner
                // constraint lives INSIDE the group, so no leak; the search
                // cache key already carries `uid`, so the owner branch cannot
                // leak to another user through the cache.
                'todos' => $canViewTodos ? Todo::query()
                    ->where(function ($scopeQuery) use ($accessibleIds, $user) {
                        $scopeQuery->whereIn('unit_id', $accessibleIds)
                            ->orWhere(fn ($ownerQuery) => $ownerQuery->whereNull('unit_id')->where('user_id', $user->id));
                    })
                    ->where(function ($query) use ($terms) {
                        foreach ($terms as $term) {
                            $query->where('title', 'like', "%{$term}%");
                        }
                    })
                    ->latest()
                    ->take(10)
                    ->get(['id', 'title', 'start_at', 'is_completed'])
                    ->map(fn ($todo) => [
                        'id' => $todo->id,
                        'title' => $todo->title,
                        'start_at' => $todo->start_at?->toDateTimeString(),
                        'is_completed' => (bool) $todo->is_completed,
                    ])
                    ->all() : [],

                // Issue #897: behind manage_users; projection covers only the
                // person f_name/l_name + semat name Blade renders.
                'users' => $canViewUsers ? User::with(['person:id,n_code,f_name,l_name,s_id', 'person.semat:id,name'])
                    ->whereIn('id', $userIds)
                    ->whereHas('person', function ($query) use ($terms) {
                        foreach ($terms as $term) {
                            $query->where(function ($inner) use ($term) {
                                $inner->where('f_name', 'like', "%{$term}%")
                                    ->orWhere('l_name', 'like', "%{$term}%");
                            });
                        }
                    })
                    ->take(10)
                    ->get(['id', 'n_code'])
                    ->map(fn (User $found) => [
                        'id' => $found->id,
                        'person' => $found->person ? [
                            'f_name' => $found->person->f_name,
                            'l_name' => $found->person->l_name,
                            'semat' => $found->person->semat->only(['name']),
                        ] : null,
                    ])
                    ->all() : [],

                // Issue #897: projections, not models — Blade reads only name.
                'units' => $canViewUnits ? Unit::whereIn('id', $accessibleIds)
                    ->where(function ($query) use ($terms) {
                        foreach ($terms as $term) {
                            $query->where('name', 'like', "%{$term}%");
                        }
                    })
                    ->take(10)
                    ->get(['id', 'name'])
                    ->map(fn (Unit $unit) => ['id' => $unit->id, 'name' => $unit->name])
                    ->all() : [],
            ];
        });

        $this->hasSearched = true;
    }

    public function getTotalCount(): int
    {
        return count($this->results['tickets'])
            + count($this->results['todos'])
            + count($this->results['users'])
            + count($this->results['units']);
    }

    public function getTicketStatusColor(string $status): string
    {
        return match ($status) {
            'created' => 'badge-neutral',
            'forwarded' => 'badge-warning',
            'accepted' => 'badge-info',
            'completed' => 'badge-success',
            'rejected' => 'badge-error',
            default => 'badge-ghost',
        };
    }

    public function getTicketStatusLabel(string $status): string
    {
        return Ticket::STATUS_LABELS[$status] ?? 'نامشخص';
    }

    /**
     * #2337: the inbox is gated on `view_assigned_tickets`, while search also
     * admits `view_all_tickets` holders. Point each viewer at a page they can
     * open; the inbox handles `highlight`, monitoring already filters by
     * `search` (ticket code).
     *
     * @param  array<string, mixed>  $ticket
     */
    public function getTicketUrl(array $ticket): string
    {
        $user = auth()->user();

        if ($user instanceof User && $user->can('view_assigned_tickets')) {
            return '/tickets/inbox?highlight='.(int) $ticket['id'];
        }

        return '/monitoring?search='.rawurlencode((string) ($ticket['ticket_code'] ?? ''));
    }
}; ?>
@php
    $ticketsEnabled = \App\Support\Features::ticketsEnabled();
@endphp

<div dir="rtl">
    <x-header title="جستجوی کلی" separator progress-indicator>
        <x-slot:actions>
            <x-help:button section="search" wireModel="showHelpModal" />
            <x-theme-selector/>
        </x-slot:actions>
    </x-header>

    <x-help:modal wireModel="showHelpModal" section="search" />

    <x-card shadow>
        <div class="mb-6">
            <x-input
                wire:model.live.debounce.300ms="query"
                label="عبارت جستجو"
                placeholder="حداقل ۲ کاراکتر وارد کنید..."
                icon="o-magnifying-glass"
                clearable
            />
        </div>

        @if($hasSearched)
            @if($totalCount = $this->getTotalCount())
                <div class="text-sm text-base-content/60 mb-4">
                    {{ $totalCount }} نتیجه یافت شد
                </div>

                {{-- تیکت‌ها — #2411: hidden with Tickets --}}
                @if($ticketsEnabled)
                @canany(['view_assigned_tickets', 'view_all_tickets'])
                @if(count($results['tickets']))
                    <div class="mb-6">
                        <h3 class="font-bold text-lg mb-3 flex items-center gap-2">
                            <x-icon name="o-ticket" class="w-5 h-5" />
                            تیکت‌ها
                            <span class="badge badge-sm">{{ count($results['tickets']) }}</span>
                        </h3>
                        <div class="space-y-2">
                            @foreach($results['tickets'] as $ticket)
                                <a href="{{ $this->getTicketUrl($ticket) }}"
                                   wire:navigate
                                   class="flex items-center justify-between p-3 rounded-lg bg-base-200 hover:bg-base-300 transition">
                                    <div class="flex items-center gap-3">
                                        <x-icon name="o-ticket" class="w-5 h-5 text-primary" />
                                        <div>
                                            <div class="font-medium">{{ $ticket['subject'] }}</div>
                                            <div class="text-xs text-base-content/50">
                                                کد: {{ $ticket['ticket_code'] }}
                                                | واحد: {{ $ticket['unit']['name'] ?? '-' }}
                                            </div>
                                        </div>
                                    </div>
                                    <span class="badge {{ $this->getTicketStatusColor($ticket['status']) }} badge-sm">
                                        {{ $this->getTicketStatusLabel($ticket['status']) }}
                                    </span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif
                @endcanany
                @endif

                {{-- کاربران --}}
                @can('manage_users')
                @if(count($results['users']))
                    <div class="mb-6">
                        <h3 class="font-bold text-lg mb-3 flex items-center gap-2">
                            <x-icon name="o-user" class="w-5 h-5" />
                            کاربران
                            <span class="badge badge-sm">{{ count($results['users']) }}</span>
                        </h3>
                        <div class="space-y-2">
                            @foreach($results['users'] as $user)
                                <a href="/users"
                                   wire:navigate
                                   class="flex items-center gap-3 p-3 rounded-lg bg-base-200 hover:bg-base-300 transition">
                                    <x-icon name="o-user-circle" class="w-8 h-8 text-primary" />
                                    <div>
                                        <div class="font-medium">
                                            {{ $user['person']['f_name'] ?? '' }} {{ $user['person']['l_name'] ?? '' }}
                                        </div>
                                        @if(isset($user['person']['semat']['name']))
                                            <div class="text-xs text-base-content/50">
                                                {{ $user['person']['semat']['name'] }}
                                            </div>
                                        @endif
                                    </div>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif
                @endcan

                {{-- واحدها --}}
                @can('organization')
                @if(count($results['units']))
                    <div class="mb-6">
                        <h3 class="font-bold text-lg mb-3 flex items-center gap-2">
                            <x-icon name="o-building-library" class="w-5 h-5" />
                            واحدها
                            <span class="badge badge-sm">{{ count($results['units']) }}</span>
                        </h3>
                        <div class="space-y-2">
                            @foreach($results['units'] as $unit)
                                <a href="/units"
                                   wire:navigate
                                   class="flex items-center gap-3 p-3 rounded-lg bg-base-200 hover:bg-base-300 transition">
                                    <x-icon name="o-building-office-2" class="w-8 h-8 text-primary" />
                                    <div class="font-medium">{{ $unit['name'] }}</div>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif
                @endcan

                {{-- کارهای روزانه --}}
                @can('calendar')
                @if(count($results['todos']))
                    <div class="mb-6">
                        <h3 class="font-bold text-lg mb-3 flex items-center gap-2">
                            <x-icon name="o-check-circle" class="w-5 h-5" />
                            کارهای روزانه
                            <span class="badge badge-sm">{{ count($results['todos']) }}</span>
                        </h3>
                        <div class="space-y-2">
                            @foreach($results['todos'] as $todo)
                                <a href="/todo"
                                   wire:navigate
                                   class="flex items-center gap-3 p-3 rounded-lg bg-base-200 hover:bg-base-300 transition">
                                    <x-icon name="o-calendar" class="w-5 h-5 text-primary" />
                                    <div class="flex-1">
                                        <div class="font-medium">{{ $todo['title'] }}</div>
                                        <div class="text-xs text-base-content/50">
                                            شروع: {{ jdate($todo['start_at'])->format('Y/m/d') }}
                                        </div>
                                    </div>
                                    @if($todo['is_completed'])
                                        <x-icon name="o-check-badge" class="w-5 h-5 text-success" />
                                    @endif
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif
                @endcan
            @else
                <div class="text-center py-12">
                    <x-icon name="o-magnifying-glass" class="w-16 h-16 mx-auto text-base-content/20 mb-4" />
                    <p class="text-lg text-base-content/50">نتیجه‌ای یافت نشد</p>
                    <p class="text-sm text-base-content/30 mt-2">عبارت دیگری جستجو کنید</p>
                </div>
            @endif
        @else
            <div class="text-center py-12">
                <x-icon name="o-magnifying-glass-circle" class="w-16 h-16 mx-auto text-base-content/20 mb-4" />
                <p class="text-lg text-base-content/50">{{ $ticketsEnabled ? 'جستجو در تیکت‌ها، کاربران، واحدها و کارهای روزانه' : 'جستجو در کاربران، واحدها و کارهای روزانه' }}</p>
                <p class="text-sm text-base-content/30 mt-2">حداقل ۲ کاراکتر تایپ کنید</p>
            </div>
        @endif
    </x-card>
</div>
