<?php

use App\Models\ActivityLog;
use App\Models\Person;
use App\Models\Ticket;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccessService;
use App\Services\DailySeries;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Spatie\Permission\Models\Role;

return new class extends Component
{
    /** Days covered by the ticket trend chart — one definition shared with /api/reports (#736). */
    private const TICKET_CHART_DAYS = 30;

    public int $totalUsers = 0;

    public int $totalPersons = 0;

    public int $totalUnits = 0;

    public int $totalTickets = 0;

    public int $openTickets = 0;

    public int $completedTickets = 0;

    public int $totalTodos = 0;

    public int $pendingTodos = 0;

    public int $completedTodos = 0;

    public int $linkedTodos = 0;

    public int $totalRoles = 0;

    // آمار امروز
    public int $todayTickets = 0;

    public int $todayTodos = 0;

    public int $todayActivities = 0;

    // آمار تفصیلی تیکت‌ها
    public int $urgentTickets = 0;

    public int $normalTickets = 0;

    public int $lowTickets = 0;

    public int $overdueTickets = 0;

    public float $avgResolutionDays = 0;

    public bool $showHelpModal = false;

    public int $refreshInterval = 0;

    public bool $emptyScope = false;

    public function mount(): void
    {
        $settings = auth()->user()->settings ?? [];
        $this->refreshInterval = $settings['dashboard_refresh'] ?? 0;

        $this->loadStats();
    }

    public function loadStats(): void
    {
        $ticketsEnabled = \App\Support\Features::ticketsEnabled();
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();
        $this->emptyScope = $accessibleIds === [];
        $scopeKey = \App\Support\ScopeCacheKey::hash($accessibleIds);
        $userId = auth()->id();
        // Issue #1872: `[]` must compile to `0 = 1`, never to `IN ()`
        // (invalid SQL) and never to a dropped predicate (fail-open, #819).
        $idList = implode(',', array_fill(0, count($accessibleIds), '?'));
        $unitIn = fn (string $column): string => $accessibleIds === []
            ? '0 = 1'
            : "{$column} IN ({$idList})";
        // Issue #1290: version lookup and key shape are the service's job.
        $cache = app(\App\Services\CacheInvalidationServiceInterface::class);

        // Scoped stats — consolidated with PostgreSQL FILTER
        // #1872: the empty-scope early return is gone. Persons/units/tickets
        // already fail closed via `0 = 1`; only the todo counters are
        // user-dependent (a null-unit todo belongs to its creator, #838).
        $stats = $cache->remember('dashboard', $scopeKey, function () use ($accessibleIds, $unitIn, $userId, $ticketsEnabled) {
            // Persons + Units + Users in one shot.
            // #2053: the user total is scoped by the same predicate the
            // dashboard already uses for "users I can see" (#849 pattern):
            // the HR person's unit OR an explicit `user_units` membership.
            // Soft-deleted accounts are excluded — this is a display count,
            // not the access/audit list of the recent-activities block below.
            $row = DB::selectOne("
                SELECT
                    (SELECT COUNT(*) FROM persons WHERE {$unitIn('u_id')}) AS total_persons,
                    (SELECT COUNT(*) FROM units WHERE {$unitIn('id')}) AS total_units,
                    (SELECT COUNT(*) FROM users u
                        WHERE u.deleted_at IS NULL
                          AND (
                              EXISTS (SELECT 1 FROM persons p
                                      WHERE p.n_code = u.n_code AND {$unitIn('p.u_id')})
                              OR EXISTS (SELECT 1 FROM user_units uu
                                         WHERE uu.user_id = u.id AND {$unitIn('uu.unit_id')})
                          )) AS total_users
            ", array_merge($accessibleIds, $accessibleIds, $accessibleIds, $accessibleIds));

            // Tickets: total, open, completed — #2411: bypass in the preview
            // edition (no Ticket query, zeroed fields).
            $ticketRow = null;
            if ($ticketsEnabled) {
                // #1728: OPEN comes from Ticket::openSql() — the single definition.
                $openExpr = Ticket::openSql();
                $ticketRow = DB::selectOne("
                    SELECT
                        COUNT(*) AS total_tickets,
                        COUNT(*) FILTER (WHERE {$openExpr}) AS open_tickets,
                        COUNT(*) FILTER (WHERE status = 'completed') AS completed_tickets
                    FROM tickets WHERE {$unitIn('unit_id')}
                ", $accessibleIds);
            }

            // Todos: total, pending, completed
            // #1872 — same null-unit contract as Todo::accessibleTo(): a
            // unit-less todo belongs to its creator. `user_id = NULL` is never
            // true in Postgres, so a null actor stays fail-closed.
            $todoRow = DB::selectOne("
                SELECT
                    COUNT(*) AS total_todos,
                    COUNT(*) FILTER (WHERE is_completed = false) AS pending_todos,
                    COUNT(*) FILTER (WHERE is_completed = true) AS completed_todos
                FROM todos WHERE ({$unitIn('unit_id')} OR (unit_id IS NULL AND user_id = ?))
            ", array_merge($accessibleIds, [$userId]));

            // Linked todos (tickets.task_id -> todos.id) — ticket-specific
            // contribution, bypassed when Tickets is disabled (#2411).
            $linkedTodos = $ticketsEnabled
                ? DB::selectOne("
                    SELECT COUNT(DISTINCT t.id) AS cnt
                    FROM todos t
                    WHERE ({$unitIn('t.unit_id')} OR (t.unit_id IS NULL AND t.user_id = ?))
                      AND EXISTS (SELECT 1 FROM tickets WHERE task_id = t.id)
                ", array_merge($accessibleIds, [$userId]))
                : null;

            return [
                'totalPersons' => (int) ($row->total_persons ?? 0),
                'totalUnits' => (int) ($row->total_units ?? 0),
                'totalUsers' => (int) ($row->total_users ?? 0),
                'totalTickets' => (int) ($ticketRow->total_tickets ?? 0),
                'openTickets' => (int) ($ticketRow->open_tickets ?? 0),
                'completedTickets' => (int) ($ticketRow->completed_tickets ?? 0),
                'totalTodos' => (int) ($todoRow->total_todos ?? 0),
                'pendingTodos' => (int) ($todoRow->pending_todos ?? 0),
                'completedTodos' => (int) ($todoRow->completed_todos ?? 0),
                'linkedTodos' => (int) ($linkedTodos->cnt ?? 0),
            ];
        }, 5, ['segment' => 'stats', 'uid' => $userId, 'tickets' => $ticketsEnabled]);

        $this->totalUsers = $stats['totalUsers'];

        // #2053: the `roles` table has no unit column and Spatie teams are
        // off, so roles cannot be scoped. The card is permission-gated
        // instead — and the value stays 0 for everyone else, because public
        // Livewire properties ship in the browser payload even when Blade
        // hides the card.
        $this->totalRoles = auth()->user()?->can('manage_roles') ? Role::count() : 0;

        // Today stats — 1 consolidated query
        // #1872: no empty-scope early return — only todo counts are
        // user-dependent, and todayTickets/todayActivities fail closed on
        // their own (`whereIn` on `[]` compiles to `0 = 1`).
        $todayStats = $cache->remember('dashboard', $scopeKey, function () use ($accessibleIds, $userId, $ticketsEnabled) {
            $today = now()->startOfDay()->toDateTimeString();
            // #1057: this is an ACCESS list, not a display list. Soft-deleted
            // users inside the unit scope keep their audit rows; widening only
            // the deletion state (never the unit scope) is what keeps the
            // report complete. Declared `withoutGlobalScope()` — the
            // `withTrashed()` macro is invisible to PHPStan.
            $userIds = User::query()
                ->withoutGlobalScope(\Illuminate\Database\Eloquent\SoftDeletingScope::class)
                ->whereHas('person', fn ($q) => $q->whereIn('u_id', $accessibleIds))
                ->orWhereHas('units', fn ($q) => $q->whereIn('units.id', $accessibleIds))
                ->pluck('id')->toArray();
            $userIdStr = $userIds ? implode(',', $userIds) : '0';

            return [
                'todayTickets' => $ticketsEnabled
                    ? Ticket::whereIn('unit_id', $accessibleIds)
                        ->where('created_at', '>=', $today)->count()
                    : 0,
                'todayTodos' => Todo::accessibleTo($accessibleIds, $userId)
                    ->where('created_at', '>=', $today)->count(),
                'todayActivities' => ActivityLog::whereIn('user_id', $userIds)
                    ->where('created_at', '>=', $today)->count(),
            ];
        }, 2, ['segment' => 'today', 'uid' => $userId, 'tickets' => $ticketsEnabled]);

        // Ticket details — 1 consolidated query
        $details = $cache->remember('dashboard', $scopeKey, function () use ($accessibleIds, $ticketsEnabled) {
            if (! $ticketsEnabled || $accessibleIds === []) {
                return [
                    'urgentTickets' => 0,
                    'normalTickets' => 0,
                    'lowTickets' => 0,
                    'overdueTickets' => 0,
                    'avgResolutionDays' => 0.0,
                ];
            }

            $idList = implode(',', array_fill(0, count($accessibleIds), '?'));
            $diffExpr = match (DB::getDriverName()) {
                'pgsql' => 'EXTRACT(EPOCH FROM (completed_at - created_at)) / 86400',
                'sqlite' => 'julianday(completed_at) - julianday(created_at)',
                default => 'DATEDIFF(completed_at, created_at)',
            };

            // #1728: OPEN comes from Ticket::openSql() — the single definition.
            $openExpr = Ticket::openSql();
            $row = DB::selectOne("
                SELECT
                    COUNT(*) FILTER (WHERE priority = 'urgent' AND {$openExpr}) AS urgent,
                    COUNT(*) FILTER (WHERE priority = 'normal' AND {$openExpr}) AS normal,
                    COUNT(*) FILTER (WHERE priority = 'low' AND {$openExpr}) AS low,
                    COUNT(*) FILTER (WHERE {$openExpr} AND deadline < NOW()) AS overdue,
                    AVG(CASE WHEN status = 'completed' AND completed_at IS NOT NULL THEN {$diffExpr} END) AS avg_days
                FROM tickets WHERE unit_id IN ({$idList})
            ", $accessibleIds);

            return [
                'urgentTickets' => (int) ($row->urgent ?? 0),
                'normalTickets' => (int) ($row->normal ?? 0),
                'lowTickets' => (int) ($row->low ?? 0),
                'overdueTickets' => (int) ($row->overdue ?? 0),
                'avgResolutionDays' => (float) ($row->avg_days ?? 0),
            ];
        }, 3, ['segment' => 'ticket_details', 'tickets' => $ticketsEnabled]);

        $this->totalPersons = $stats['totalPersons'];
        $this->totalUnits = $stats['totalUnits'];
        $this->totalTickets = $stats['totalTickets'];
        $this->openTickets = $stats['openTickets'];
        $this->completedTickets = $stats['completedTickets'];
        $this->totalTodos = $stats['totalTodos'];
        $this->pendingTodos = $stats['pendingTodos'];
        $this->completedTodos = $stats['completedTodos'];
        $this->linkedTodos = $stats['linkedTodos'];

        $this->todayTickets = $todayStats['todayTickets'];
        $this->todayTodos = $todayStats['todayTodos'];
        $this->todayActivities = $todayStats['todayActivities'];

        $this->urgentTickets = $details['urgentTickets'];
        $this->normalTickets = $details['normalTickets'];
        $this->lowTickets = $details['lowTickets'];
        $this->overdueTickets = $details['overdueTickets'];
        $this->avgResolutionDays = $details['avgResolutionDays'];
    }

    /**
     * Auto-refresh entry point (#1164). `mount()` is a protected
     * Livewire lifecycle method and cannot be called from the client, so the
     * dashboard's refresh interval targets this action instead.
     *
     * Values stay cache-backed: after invalidation (`dashboard_version`
     * bump) or TTL expiry, the next call re-queries — this is not a
     * cache bypass.
     */
    public function refreshStats(): void
    {
        $this->loadStats();
    }

    // داده‌های نمودار تیکت‌ها — TTL 5 دقیقه
    public function getTicketChartDataProperty(): array
    {
        if (! \App\Support\Features::ticketsEnabled()) {
            return ['categories' => [], 'series' => []];
        }

        $scopeKey = \App\Support\ScopeCacheKey::hash(app(AccessService::class)->accessibleUnitIds());

        return app(\App\Services\CacheInvalidationServiceInterface::class)
            ->remember('dashboard', $scopeKey, function () {
                $accessibleIds = app(AccessService::class)->accessibleUnitIds();

                // Issue #736: the window is 30 days ending today, with every day
                // present (zeros included). The previous `ORDER BY day` +
                // `LIMIT 30` returned the *oldest* 30 days, so recent days were
                // missing from the chart entirely.
                $days = DailySeries::lastDays(self::TICKET_CHART_DAYS)
                    ->counts(Ticket::query()->whereIn('unit_id', $accessibleIds), 'created_at');

                return [
                    'categories' => array_map(
                        fn (array $row) => \App\Support\JalaliDateFormatter::format(\Carbon\Carbon::parse($row['day']), 'm/d'),
                        $days
                    ),
                    'series' => array_column($days, 'count'),
                ];
            }, 5, ['segment' => 'ticket_chart']);
    }

    // داده‌های نمودار وضعیت تیکت‌ها — TTL 5 دقیقه
    public function getTicketStatusDataProperty(): array
    {
        if (! \App\Support\Features::ticketsEnabled()) {
            return [];
        }

        $scopeKey = \App\Support\ScopeCacheKey::hash(app(AccessService::class)->accessibleUnitIds());

        return app(\App\Services\CacheInvalidationServiceInterface::class)
            ->remember('dashboard', $scopeKey, function () {
                $accessibleIds = app(AccessService::class)->accessibleUnitIds();

                return Ticket::whereIn('unit_id', $accessibleIds)
                    ->selectRaw('status, count(*) as count')
                    ->groupBy('status')
                    ->pluck('count', 'status')
                    ->toArray();
            }, 5, ['segment' => 'ticket_status']);
    }

    // آخرین فعالیت‌ها — TTL 2 دقیقه
    public function getRecentActivitiesProperty(): \Illuminate\Database\Eloquent\Collection
    {
        // #2339: /activity-log requires `manage_users`, so the dashboard feed
        // is gated the same way. Return an empty collection for non-holders
        // so computed data never ships in the payload (same doctrine as
        // `totalRoles` above).
        if (! auth()->user()?->can('manage_users')) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        $scopeKey = \App\Support\ScopeCacheKey::hash(app(AccessService::class)->accessibleUnitIds());

        return app(\App\Services\CacheInvalidationServiceInterface::class)->remember('dashboard', $scopeKey, function () {
            $accessibleIds = app(AccessService::class)->accessibleUnitIds();
            // #1057: include soft-deleted users in scope so their activity
            // stays in the audit trail; the unit predicate is unchanged.
            $userIds = User::query()
                ->withoutGlobalScope(\Illuminate\Database\Eloquent\SoftDeletingScope::class)
                ->whereHas('person', fn ($q) => $q->whereIn('u_id', $accessibleIds))
                ->orWhereHas('units', fn ($q) => $q->whereIn('units.id', $accessibleIds))
                ->pluck('id')->toArray();

            return ActivityLog::with(['user' => fn ($q) => \App\Support\ActorLabel::eagerLoadActor($q)])
                ->whereIn('user_id', $userIds)
                ->latest()->take(10)->get();
        }, 2, ['segment' => 'recent_activities']);
    }

    /**
     * Zabbix sync state for the status banner (#740).
     *
     * The traffic charts can only be showing fresh numbers when the LAST
     * run succeeded inside the 5-minute cache TTL — this separates "sync
     * سالم" from "reading stale cache" (and from a job that stopped running
     * entirely), which the cache alone could never tell apart.
     *
     * Reads the row through the DB facade so the import block (and with it
     * the anonymous class line the PHPStan baseline is keyed on) stays
     * untouched.
     *
     * @return array{state: string, time: string, cache: bool}
     */
    public function getZabbixSyncStatusProperty(): array
    {
        if (! \App\Support\Features::zabbixEnabled()) {
            return ['state' => 'unknown', 'time' => '', 'cache' => false];
        }

        $latest = DB::table('zabbix_sync_logs')->orderByDesc('id')->first();

        if ($latest === null) {
            return ['state' => 'unknown', 'time' => '', 'cache' => false];
        }

        $ranAt = strtotime((string) $latest->ran_at);
        $time = $ranAt !== false ? date('H:i', $ranAt) : '';
        $cache = Cache::has('zabbix_traffic_data');

        if ($latest->success) {
            return [
                // Fresh = last success inside the 5-minute cache TTL.
                'state' => ($ranAt !== false && $ranAt > time() - 300) ? 'ok' : 'stale',
                'time' => $time,
                'cache' => $cache,
            ];
        }

        return [
            'state' => 'failing',
            'time' => $time,
            'cache' => $cache,
        ];
    }

    /**
     * Aggregated HR summary for the main dashboard (#2417).
     *
     * Fail-closed: a user without `view_hr_dashboard` gets `[]` — no query
     * runs, and because the value is a computed property (never a public
     * Livewire property) nothing can ride the component snapshot. The Blade
     * section and the chart JSON are gated on the same permission.
     *
     * Scope: every query is filtered by `accessibleUnitIds()`; `whereIn([])`
     * compiles to `0 = 1`, so an empty scope yields zeros, never an
     * unrestricted count (#1872).
     *
     * Cache: the `hr_stats` namespace (bumped by Person/Unit/UnitType
     * writes), keyed by the accessible-unit SET, with a `segment` that keeps
     * it disjoint from /hr-dashboard's own entry. Aggregates only — no
     * names, national codes or other PII.
     *
     * @return array<string, mixed>
     */
    public function getHrSummaryProperty(): array
    {
        if (! auth()->user()?->can('view_hr_dashboard')) {
            return [];
        }

        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        /** @var array<string, mixed> $summary */
        $summary = app(\App\Services\CacheInvalidationServiceInterface::class)->remember(
            'hr_stats',
            \App\Support\ScopeCacheKey::hash($accessibleIds),
            function () use ($accessibleIds): array {
                $statusLabels = ['active' => 'فعال', 'inactive' => 'غیرفعال', 'retired' => 'بازنشسته'];

                $byStatus = [];
                $statusCounts = [];
                $total = 0;
                $statusRows = DB::table('persons')
                    ->whereIn('u_id', $accessibleIds)
                    ->selectRaw('status, COUNT(*) AS total')
                    ->groupBy('status')
                    ->get();
                foreach ($statusRows as $row) {
                    $key = (string) $row->status;
                    $count = (int) $row->total;
                    $total += $count;
                    $statusCounts[$key] = $count;
                    $byStatus[] = ['key' => $key, 'name' => $statusLabels[$key] ?? $key, 'total' => $count];
                }

                // Employment type — nullable FK, so its null bucket is real data.
                $byEstekhdam = DB::table('persons')
                    ->leftJoin('estekhdams', 'estekhdams.id', '=', 'persons.e_id')
                    ->whereIn('persons.u_id', $accessibleIds)
                    ->selectRaw('estekhdams.name AS name, COUNT(*) AS total')
                    ->groupBy('estekhdams.name')
                    ->orderByDesc('total')
                    ->get()
                    ->map(fn ($row): array => [
                        'name' => $row->name !== null && $row->name !== '' ? (string) $row->name : 'نامشخص',
                        'total' => (int) $row->total,
                    ])->all();

                // Per-unit headcount. Grouped by id so two units sharing a name
                // stay separate; the view caps the categories, the remainder is
                // rolled into one «سایر واحدها» bucket (never dropped).
                $byUnitRows = DB::table('persons')
                    ->join('units', 'units.id', '=', 'persons.u_id')
                    ->whereIn('persons.u_id', $accessibleIds)
                    ->selectRaw('units.id AS id, units.name AS name, COUNT(*) AS total')
                    ->groupBy('units.id', 'units.name')
                    ->orderByDesc('total')
                    ->get()
                    ->map(fn ($row): array => ['name' => (string) $row->name, 'total' => (int) $row->total])
                    ->all();

                // Position — nullable FK, same null-bucket contract.
                $bySematRows = DB::table('persons')
                    ->leftJoin('semats', 'semats.id', '=', 'persons.s_id')
                    ->whereIn('persons.u_id', $accessibleIds)
                    ->selectRaw('semats.name AS name, COUNT(*) AS total')
                    ->groupBy('semats.name')
                    ->orderByDesc('total')
                    ->get()
                    ->map(fn ($row): array => [
                        'name' => $row->name !== null && $row->name !== '' ? (string) $row->name : 'بدون سمت',
                        'total' => (int) $row->total,
                    ])->all();

                // Coverage: accessible units that hold at least one person.
                $totalUnits = DB::table('units')->whereIn('id', $accessibleIds)->count();
                $unitsWithPersonnel = DB::table('persons')
                    ->whereIn('u_id', $accessibleIds)
                    ->distinct()
                    ->count('u_id');
                $unitsWithoutPersonnel = max(0, $totalUnits - $unitsWithPersonnel);

                $unitOtherRows = array_slice($byUnitRows, 10);
                $sematOtherRows = array_slice($bySematRows, 8);

                return [
                    'total' => $total,
                    'active' => $statusCounts['active'] ?? 0,
                    'retired' => $statusCounts['retired'] ?? 0,
                    'byStatus' => $byStatus,
                    'byEstekhdam' => $byEstekhdam,
                    'byUnit' => array_slice($byUnitRows, 0, 10),
                    'unitOther' => [
                        'units' => count($unitOtherRows),
                        'total' => array_sum(array_column($unitOtherRows, 'total')),
                    ],
                    'bySemat' => array_slice($bySematRows, 0, 8),
                    'sematOther' => [
                        'groups' => count($sematOtherRows),
                        'total' => array_sum(array_column($sematOtherRows, 'total')),
                    ],
                    'unitsWithPersonnel' => $unitsWithPersonnel,
                    'unitsWithoutPersonnel' => $unitsWithoutPersonnel,
                    'coveragePercent' => $totalUnits > 0
                        ? (int) round($unitsWithPersonnel / $totalUnits * 100)
                        : 0,
                ];
            },
            5,
            ['segment' => 'main_dashboard_hr'],
        );

        return $summary;
    }

    /**
     * Organization structure for the main dashboard (#2417).
     *
     * Unit counts only — never personnel data — so every authenticated user
     * may see it, and it is scoped to `accessibleUnitIds()` exactly like the
     * other dashboard aggregates. `unit_type_id` is the real FK; an untyped
     * unit falls into a «بدون نوع» bucket instead of an invented level.
     * Cached under `unit_hierarchy` (bumped by Unit/UnitType writes).
     *
     * @return array<string, mixed>
     */
    public function getOrgStructureProperty(): array
    {
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        /** @var array<string, mixed> $structure */
        $structure = app(\App\Services\CacheInvalidationServiceInterface::class)->remember(
            'unit_hierarchy',
            \App\Support\ScopeCacheKey::hash($accessibleIds),
            function () use ($accessibleIds): array {
                if ($accessibleIds === []) {
                    return ['total' => 0, 'active' => 0, 'inactive' => 0, 'byType' => []];
                }

                $byType = DB::table('units')
                    ->leftJoin('unit_types', 'unit_types.id', '=', 'units.unit_type_id')
                    ->whereIn('units.id', $accessibleIds)
                    ->selectRaw('unit_types.name AS name, COUNT(*) AS total')
                    ->groupBy('unit_types.name')
                    ->orderByDesc('total')
                    ->get()
                    ->map(fn ($row): array => [
                        'name' => $row->name !== null && $row->name !== '' ? (string) $row->name : 'بدون نوع',
                        'total' => (int) $row->total,
                    ])->all();

                $total = DB::table('units')->whereIn('id', $accessibleIds)->count();
                $active = DB::table('units')->whereIn('id', $accessibleIds)->where('is_active', true)->count();

                return [
                    'total' => $total,
                    'active' => $active,
                    'inactive' => max(0, $total - $active),
                    'byType' => $byType,
                ];
            },
            5,
            ['segment' => 'main_dashboard_org'],
        );

        return $structure;
    }
}; ?>
@php
    $ticketsEnabled = \App\Support\Features::ticketsEnabled();
    $zabbixEnabled = \App\Support\Features::zabbixEnabled();
@endphp
<div
    @if($refreshInterval > 0)
        x-data="dashboardRefresh"
        data-interval="{{ $refreshInterval * 1000 }}"
    @endif
>
    <x-header title="داشبورد مدیریت اطلاعات سلامت" separator progress-indicator>
        <x-slot:actions>
            <x-help:button section="dashboard" wireModel="showHelpModal" />
            <x-theme-selector/>
        </x-slot:actions>
    </x-header>

    <x-help:modal wireModel="showHelpModal" section="dashboard" />

    @if($emptyScope)
        <div class="alert alert-info mb-6" role="alert">
            <x-icon name="o-information-circle" class="w-5 h-5" />
            <span>واحدی برای نمایش انتخاب نشده</span>
        </div>
    @endif

    {{-- وضعیت sync زیبکس — سالم / کش قدیمی / ناموفق (#740) — #2411: hidden with Zabbix --}}
    @if($zabbixEnabled)
    @if(($zabbixSync = $this->zabbixSyncStatus)['state'] !== 'unknown')
        <div class="mb-6 alert {{ ['ok' => 'alert-success', 'stale' => 'alert-warning', 'failing' => 'alert-error'][$zabbixSync['state']] }} shadow-sm" role="alert">
            <x-icon name="o-server-stack" class="w-5 h-5" />
            <span>
                @if($zabbixSync['state'] === 'ok')
                    sync زیبکس سالم — آخرین: {{ $zabbixSync['time'] }}
                @elseif($zabbixSync['state'] === 'failing')
                    sync زیبکس ناموفق
                    — {{ $zabbixSync['cache'] ? 'نمایش از کش قدیمی' : 'داده ترافیک در دسترس نیست' }}
                @else
                    آخرین sync زیبکس قدیمی است — {{ $zabbixSync['time'] }}
                @endif
            </span>
        </div>
    @endif
    @endif

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
        <x-stat
            title="کاربران"
            value="{{ number_format($totalUsers) }}"
            icon="o-users"
            color="text-primary"
            description="تعداد کاربران در محدوده دسترسی"
        />
        <x-stat
            title="پرسنل"
            value="{{ number_format($totalPersons) }}"
            icon="o-user-group"
            color="text-secondary"
            description="تعداد کل پرسنل ثبت‌شده"
        />
        <x-stat
            title="واحدها"
            value="{{ number_format($totalUnits) }}"
            icon="o-building-office-2"
            color="text-accent"
            description="تعداد کل واحدهای سازمانی"
        />
        {{-- #2053: roles cannot be unit-scoped, so this card is gated by the
             existing `manage_roles` permission (never a new one). --}}
        @can('manage_roles')
            <x-stat
                title="نقش‌ها"
                value="{{ number_format($totalRoles) }}"
                icon="o-key"
                color="text-neutral"
                description="تعداد نقش‌های تعریف‌شده"
            />
        @endcan
    </div>

    @if($ticketsEnabled)
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
        <x-stat
            title="کل تیکت‌ها"
            value="{{ number_format($totalTickets) }}"
            icon="o-ticket"
            color="text-info"
            description="تعداد کل تیکت‌های ثبت‌شده"
        />
        <x-stat
            title="تیکت‌های باز"
            value="{{ number_format($openTickets) }}"
            icon="o-arrow-path"
            color="text-warning"
            description="تیکت‌های در انتظار بررسی"
        />
        <x-stat
            title="تیکت‌های تکمیل شده"
            value="{{ number_format($completedTickets) }}"
            icon="o-check-circle"
            color="text-success"
            description="تعداد تیکت‌های بسته شده"
        />
    </div>
    @endif

    @if($ticketsEnabled)
    {{-- Inert data for the ticket charts in dashboard-charts.js.
         Must sit INSIDE the root element: Livewire drops trailing
         content after the root close tag (chunk-5 lesson). --}}
    <script type="application/json" nonce="{{ Vite::cspNonce() }}" id="dashboard-chart-data">@json(['trend' => $this->ticketChartData, 'status' => $this->ticketStatusData])</script>

    {{-- نمودارهای تعاملی --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-6">
        {{-- نمودار روند تیکت‌ها --}}
        <x-card shadow>
            <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                <x-icon name="o-chart-bar" class="w-5 h-5 text-info" />
                روند ایجاد تیکت‌ها (۳۰ روز اخیر)
            </h3>
            <div id="ticketTrendChart" wire:ignore class="h-[250px]"></div>
        </x-card>

        {{-- نمودار وضعیت تیکت‌ها --}}
        <x-card shadow>
            <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                <x-icon name="o-chart-pie" class="w-5 h-5 text-warning" />
                وضعیت تیکت‌ها
            </h3>
            <div id="ticketStatusChart" wire:ignore class="h-[250px]"></div>
        </x-card>
    </div>
    @endif

    {{-- نمودار پیشرفت وظایف --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-6">
        {{-- کارت آمار وظایف --}}
        <x-card shadow>
            <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                <x-icon name="o-calendar-days" class="w-5 h-5 text-primary" />
                وضعیت وظایف
            </h3>
            <div class="space-y-4">
                @php
                    $todoPercent = $totalTodos > 0 ? round(($completedTodos / $totalTodos) * 100) : 0;
                @endphp
                <div>
                    <div class="flex justify-between text-xs mb-1">
                        <span>انجام شده</span>
                        <span class="font-bold">{{ $completedTodos }} / {{ $totalTodos }} ({{ $todoPercent }}%)</span>
                    </div>
                    <div class="w-full bg-base-200 rounded-full h-3">
                        <div id="todo-progress-fill" :style="{ width: '{{ $todoPercent }}%' }" class="bg-success h-3 rounded-full transition-all duration-500"></div>
                    </div>
                </div>

                <div class="grid grid-cols-3 gap-4 pt-4 border-t border-base-200">
                    <div class="text-center">
                        <div class="text-2xl font-bold text-info">{{ $totalTodos }}</div>
                        <div class="text-xs text-base-content/50">کل وظایف</div>
                    </div>
                    <div class="text-center">
                        <div class="text-2xl font-bold text-warning">{{ $pendingTodos }}</div>
                        <div class="text-xs text-base-content/50">در انتظار</div>
                    </div>
                    <div class="text-center">
                        <div class="text-2xl font-bold text-success">{{ $completedTodos }}</div>
                        <div class="text-xs text-base-content/50">انجام شده</div>
                    </div>
                </div>
            </div>
        </x-card>

        {{-- کارت ارتباط تیکت و وظایف — #2411: ticket contribution, hidden with Tickets --}}
        @if($ticketsEnabled)
        <x-card shadow>
            <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
                <x-icon name="o-link" class="w-5 h-5 text-secondary" />
                ارتباط تیکت و وظایف
            </h3>
            <div class="space-y-4">
                @php
                    $linkedPercent = $totalTodos > 0 ? round(($linkedTodos / $totalTodos) * 100) : 0;
                    $unlinkedTodos = $totalTodos - $linkedTodos;
                @endphp
                <div>
                    <div class="flex justify-between text-xs mb-1">
                        <span>وظایف با تیکت مرتبط</span>
                        <span class="font-bold">{{ $linkedTodos }} / {{ $totalTodos }} ({{ $linkedPercent }}%)</span>
                    </div>
                    <div class="w-full bg-base-200 rounded-full h-3">
                        <div id="linked-progress-fill" :style="{ width: '{{ $linkedPercent }}%' }" class="bg-secondary h-3 rounded-full transition-all duration-500"></div>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-4 pt-4 border-t border-base-200">
                    <div class="text-center">
                        <div class="text-2xl font-bold text-secondary">{{ $linkedTodos }}</div>
                        <div class="text-xs text-base-content/50">با تیکت</div>
                    </div>
                    <div class="text-center">
                        <div class="text-2xl font-bold text-base-content/30">{{ $unlinkedTodos }}</div>
                        <div class="text-xs text-base-content/50">بدون تیکت</div>
                    </div>
                </div>

                <div class="pt-4 border-t border-base-200">
                    <div class="flex items-center gap-2 text-xs text-base-content/50">
                        <x-icon name="o-information-circle" class="w-4 h-4" />
                        <span>وظایفی که حداقل یک تیکت به آنها مرتبط شده است</span>
                    </div>
                </div>
            </div>
        </x-card>
        @endif
    </div>

    {{-- خلاصه امروز --}}
    <x-card shadow>
        <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
            <x-icon name="o-sun" class="w-5 h-5 text-warning" />
            خلاصه امروز
        </h3>
        <div class="grid {{ $ticketsEnabled ? 'grid-cols-3' : 'grid-cols-2' }} gap-4">
            @if($ticketsEnabled)
            <div class="text-center p-3 bg-info/10 rounded-xl">
                <div class="text-2xl font-bold text-info">{{ $todayTickets }}</div>
                <div class="text-xs text-base-content/50">تیکت جدید</div>
            </div>
            @endif
            <div class="text-center p-3 bg-success/10 rounded-xl">
                <div class="text-2xl font-bold text-success">{{ $todayTodos }}</div>
                <div class="text-xs text-base-content/50">وظیفه جدید</div>
            </div>
            <div class="text-center p-3 bg-warning/10 rounded-xl">
                <div class="text-2xl font-bold text-warning">{{ $todayActivities }}</div>
                <div class="text-xs text-base-content/50">فعالیت کل</div>
            </div>
        </div>
    </x-card>

    {{-- آمار تفصیلی تیکت‌ها — #2411: hidden with Tickets --}}
    @if($ticketsEnabled)
    <x-card shadow>
        <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
            <x-icon name="o-chart-bar" class="w-5 h-5 text-primary" />
            آمار تفصیلی تیکت‌ها
        </h3>
        <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
            <div class="stat bg-error/10 rounded-xl p-4">
                <div class="stat-title text-xs text-error">فوری</div>
                <div class="stat-value text-lg font-bold text-error">{{ $urgentTickets }}</div>
            </div>
            <div class="stat bg-warning/10 rounded-xl p-4">
                <div class="stat-title text-xs text-warning">عادی</div>
                <div class="stat-value text-lg font-bold text-warning">{{ $normalTickets }}</div>
            </div>
            <div class="stat bg-success/10 rounded-xl p-4">
                <div class="stat-title text-xs text-success">کم‌اهمیت</div>
                <div class="stat-value text-lg font-bold text-success">{{ $lowTickets }}</div>
            </div>
            <div class="stat bg-error/10 rounded-xl p-4">
                <div class="stat-title text-xs text-error">سررسید گذشته</div>
                <div class="stat-value text-lg font-bold text-error">{{ $overdueTickets }}</div>
            </div>
            <div class="stat bg-info/10 rounded-xl p-4">
                <div class="stat-title text-xs text-info">میانگین حل (روز)</div>
                <div class="stat-value text-lg font-bold text-info">{{ number_format($avgResolutionDays, 1) }}</div>
            </div>
        </div>
    </x-card>
    @endif

    {{-- #2417: dashboard analytics. `hr` exists in the payload ONLY for a
         `view_hr_dashboard` holder — a user without it receives no HR value,
         no HR query and no HR JSON at all (the computed property returns []).
         Organization data is unit-level only and scoped like every other
         dashboard aggregate. --}}
    @php
        $canViewHr = auth()->user()?->can('view_hr_dashboard') ?? false;
        $hrSummary = $canViewHr ? $this->hrSummary : [];
        $orgStructure = $this->orgStructure;
        $analyticsPayload = ['org' => $orgStructure];
        if ($canViewHr) {
            $analyticsPayload['hr'] = $hrSummary;
        }
    @endphp

    <script type="application/json" nonce="{{ Vite::cspNonce() }}" id="dashboard-analytics-data">@json($analyticsPayload)</script>

    {{-- منابع انسانی — #2417: فقط برای دارنده‌ی view_hr_dashboard --}}
    @if($canViewHr)
    <section class="mb-6" aria-labelledby="dashboard-hr-heading">
        <h2 id="dashboard-hr-heading" class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-user-group" class="w-5 h-5 text-secondary" />
            منابع انسانی
        </h2>

        @if(($hrSummary['total'] ?? 0) === 0)
            <x-card shadow>
                <div class="text-center py-8 text-base-content/40">
                    <x-icon name="o-user-group" class="w-10 h-10 mx-auto mb-2" />
                    <p class="text-sm">در محدوده دسترسی شما پرسنلی ثبت نشده است</p>
                </div>
            </x-card>
        @else
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-4">
                <x-stat
                    title="پرسنل فعال"
                    value="{{ number_format((int) ($hrSummary['active'] ?? 0)) }}"
                    icon="o-user-circle"
                    color="text-success"
                    description="پرسنل با وضعیت فعال"
                />
                <x-stat
                    title="بازنشسته"
                    value="{{ number_format((int) ($hrSummary['retired'] ?? 0)) }}"
                    icon="o-user-minus"
                    color="text-warning"
                    description="پرسنل بازنشسته"
                />
                <x-stat
                    title="پوشش نیروی انسانی"
                    value="{{ (int) ($hrSummary['coveragePercent'] ?? 0) }}٪"
                    icon="o-building-office-2"
                    color="text-info"
                    description="{{ number_format((int) ($hrSummary['unitsWithoutPersonnel'] ?? 0)) }} واحد بدون پرسنل"
                />
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <x-card shadow>
                    <h3 class="font-bold text-sm mb-4">وضعیت پرسنل</h3>
                    <div id="dashboardHrStatusChart" wire:ignore class="h-[240px]"></div>
                </x-card>

                <x-card shadow>
                    <h3 class="font-bold text-sm mb-4">نوع استخدام</h3>
                    @if(count($hrSummary['byEstekhdam'] ?? []) > 0)
                        <div id="dashboardHrEmploymentChart" wire:ignore class="h-[240px]"></div>
                    @else
                        <p class="text-sm text-base-content/50 py-8 text-center">داده‌ای برای نمایش نیست</p>
                    @endif
                </x-card>

                <x-card shadow>
                    <h3 class="font-bold text-sm mb-4">پرسنل به تفکیک واحد</h3>
                    @if(count($hrSummary['byUnit'] ?? []) > 0)
                        <div id="dashboardHrUnitChart" wire:ignore class="h-[240px]"></div>
                    @else
                        <p class="text-sm text-base-content/50 py-8 text-center">داده‌ای برای نمایش نیست</p>
                    @endif
                </x-card>

                <x-card shadow>
                    <h3 class="font-bold text-sm mb-4">پرسنل به تفکیک سمت</h3>
                    @if(count($hrSummary['bySemat'] ?? []) > 0)
                        <div id="dashboardHrSematChart" wire:ignore class="h-[240px]"></div>
                    @else
                        <p class="text-sm text-base-content/50 py-8 text-center">داده‌ای برای نمایش نیست</p>
                    @endif
                </x-card>
            </div>
        @endif
    </section>
    @endif

    {{-- ساختار سازمانی — #2417: آمار واحدهای قابل دسترس، بدون داده پرسنلی --}}
    <section class="mb-6" aria-labelledby="dashboard-org-heading">
        <h2 id="dashboard-org-heading" class="font-bold text-base mb-3 flex items-center gap-2">
            <x-icon name="o-building-office-2" class="w-5 h-5 text-accent" />
            ساختار سازمانی
        </h2>

        @if(($orgStructure['total'] ?? 0) === 0)
            <x-card shadow>
                <div class="text-center py-8 text-base-content/40">
                    <x-icon name="o-building-office-2" class="w-10 h-10 mx-auto mb-2" />
                    <p class="text-sm">واحدی در محدوده دسترسی شما ثبت نشده است</p>
                </div>
            </x-card>
        @else
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <x-card shadow>
                    <h3 class="font-bold text-sm mb-4">تعداد واحدها به تفکیک نوع</h3>
                    <div id="dashboardOrgTypeChart" wire:ignore class="h-[240px]"></div>
                </x-card>

                <x-card shadow>
                    @if($canViewHr)
                        <h3 class="font-bold text-sm mb-4">پوشش پرسنلی واحدها</h3>
                        <div id="dashboardOrgCoverageChart" wire:ignore class="h-[240px]"></div>
                    @else
                        <h3 class="font-bold text-sm mb-4">وضعیت فعال بودن واحدها</h3>
                        <div id="dashboardOrgActiveChart" wire:ignore class="h-[240px]"></div>
                    @endif
                </x-card>
            </div>
        @endif
    </section>

    {{-- آخرین فعالیت‌ها — #2339: هم‌گیت با صفحه‌ی activity-log (manage_users) --}}
    @can('manage_users')
    <x-card shadow>
        <h3 class="font-bold text-sm mb-4 flex items-center gap-2">
            <x-icon name="o-clock" class="w-5 h-5 text-primary" />
            آخرین فعالیت‌ها
            <a href="/activity-log" class="text-xs text-primary hover:underline mr-auto" wire:navigate>مشاهده همه →</a>
        </h3>
        <div class="space-y-2">
            @forelse($this->recentActivities as $activity)
            @php
                $icon = match($activity->type) {
                    'created' => ['o-plus-circle', 'text-success'],
                    'updated' => ['o-pencil-square', 'text-info'],
                    'deleted' => ['o-trash', 'text-error'],
                    'login' => ['o-arrow-right-on-rectangle', 'text-primary'],
                    'logout' => ['o-arrow-left-on-rectangle', 'text-warning'],
                    default => ['o-document-text', 'text-base-content'],
                };
            @endphp
            <div class="flex items-center gap-3 p-2 rounded-lg hover:bg-base-200 transition">
                <x-icon name="{{ $icon[0] }}" class="w-5 h-5 {{ $icon[1] }}" />
                <div class="flex-1 min-w-0">
                    <p class="text-sm truncate">{{ $activity->description }}</p>
                    <p class="text-[10px] text-base-content/50">{{ \App\Support\ActorLabel::for($activity->user) }}</p>
                </div>
                <span class="text-[10px] text-base-content/40 whitespace-nowrap">{{ \Carbon\Carbon::parse($activity->created_at)->diffForHumans() }}</span>
            </div>
            @empty
            <div class="text-center py-8 text-base-content/30">
                <x-icon name="o-clock" class="w-10 h-10 mx-auto mb-2" />
                <p class="text-sm">هنوز فعالیتی ثبت نشده</p>
            </div>
            @endforelse
        </div>
    </x-card>
    @endcan

    @assets
    <script src="{{ asset('js/chart/highcharts.js') }}"></script>
    <script src="{{ asset('js/chart/accessibility.js') }}"></script>
    @endassets

    {{-- Issue #1352 / #1496: the progress-fill widths are data-driven. They are
         set via object `:style` (CSSOM, CSP-exempt — same precedent as
         map-dashboard) instead of a nonce'd `<style>` block: the nonce does
         not survive wire:navigate (the head-merge parses the new page with
         DOMParser, which strips it), so the block violated `style-src-elem`
         with a per-run hash. Do not move the widths back into `<style>`. --}}

</div>