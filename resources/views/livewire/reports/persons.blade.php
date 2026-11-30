<?php

use App\Traits\ClampsPageSize;
use Livewire\Component;
use Livewire\WithPagination;
use App\Models\Person;
use App\Services\AccessService;
use App\Support\JalaliDateFormatter;
use Carbon\Carbon;

return new class extends Component
{
    use ClampsPageSize;
    use WithPagination;

    public bool $showHelpModal = false;

    /** Issue #1024 — the roster is paginated instead of hydrated whole. */
    public int $perPage = 25;

    public string $dateFrom = '';
    public string $dateTo = '';
    public ?int $selectedUnitId = null;
    public ?string $selectedTahsilId = null;
    public ?string $selectedSematId = null;
    public ?string $selectedEstekhdamId = null;
    public $tahsils = [];
    public $semats = [];
    public $estekhdams = [];

    /**
     * Issue #819: an empty scope now renders zero rows instead of every unit's
     * rows, so the page has to say why it is empty — same treatment as the
     * dashboard's `emptyScope` banner.
     */
    public bool $emptyScope = false;

    // Issue #1632: the route gate (`role_or_permission:manage_personnel`) runs only
    // on the full page load, never on `/livewire/update`, so it is re-checked here.
    public function boot(): void
    {
        $this->authorize('manage_personnel');
    }

    public function mount(): void
    {
        $this->dateFrom = JalaliDateFormatter::format(Carbon::now()->subYears(1));
        $this->dateTo = JalaliDateFormatter::format(Carbon::now());
        $this->tahsils = \App\Models\Tahsil::all();
        $this->semats = \App\Models\Semat::all();
        $this->estekhdams = \App\Models\Estekhdam::all();

        $this->emptyScope = app(AccessService::class)->accessibleUnitIds() === [];
    }

    /**
     * Issue #1024: a filter change starts a new result set, so the roster goes
     * back to page 1 — otherwise the user can be stranded on a page that no
     * longer exists in the filtered set.
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['selectedUnitId', 'selectedTahsilId', 'selectedSematId', 'selectedEstekhdamId'], true)) {
            $this->resetPage();
        }
    }

    public function chartPayload(): array
    {
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        // Issue #858, like reports/todos (#819): the scope predicate goes
        // inside a closure so the chain stays an Eloquent builder — a
        // top-level whereIn() degrades it to Query\Builder, on which `with()`
        // below is undefined. Still unconditional, still fail-closed (`[]`
        // compiles to `0 = 1`).
        $baseQuery = Person::query()
            ->where(fn ($q) => $q->whereIn('u_id', $accessibleIds))
            ->when($this->selectedUnitId, fn($q) => $q->where('u_id', $this->selectedUnitId))
            ->when($this->selectedTahsilId, fn($q) => $q->where('t_id', $this->selectedTahsilId))
            ->when($this->selectedSematId, fn($q) => $q->where('s_id', $this->selectedSematId))
            ->when($this->selectedEstekhdamId, fn($q) => $q->where('e_id', $this->selectedEstekhdamId));

        $aggregates = $this->aggregatePayload($accessibleIds, $baseQuery);

        // Eager loads first, exactly like reports/units (#819): `with()` must
        // precede any degrading call in the chain.
        // Issue #1024: only the row list is paginated — every aggregate above
        // is computed from its own unpaginated query, so it still describes the
        // whole filtered set rather than the current page.
        $personsPage = (clone $baseQuery)
            ->with(['unit:id,name', 'tahsil:id,name', 'semat:id,name', 'estekhdam:id,name'])
            ->orderBy('n_code')
            ->paginate($this->pageSize());

        $persons = $personsPage->getCollection()
            ->map(fn($p) => [
                'id' => $p->id,
                'n_code' => $p->n_code,
                'name' => $p->name ?? '—',
                'unit' => $p->unit?->name ?? '—',
                'tahsil' => $p->tahsil?->name ?? '—',
                'semat' => $p->semat?->name ?? '—',
                'estekhdam' => $p->estekhdam?->name ?? '—',
            ])
            ->all();

        return [
            ...$aggregates,
            // `persons` stays a plain array (the fail-closed security tests and
            // the `empty()` check in the view both treat it as one); the
            // paginator rides alongside for `->hasPages()`/`->links()`.
            'persons' => $persons,
            'personsPaginator' => $personsPage,
        ];
    }

    /**
     * Issue #1821 — the aggregates are the expensive half of the payload and do
     * not depend on the page, so they are cached for 10 minutes like the
     * advanced report (#1282). The paginator and its rows stay live in
     * chartPayload(); only this slice is frozen.
     *
     * The key carries every filter that shapes the aggregates plus the
     * `unit_hierarchy` generation: `byUnit` joins `units.name`, and a Unit write
     * bumps only `report_units`, never `report_persons` (#1821). `site` is
     * mandatory — an empty extras array hashes to `'none'`, which is the key
     * `ReportController::units()` uses for a different payload shape.
     *
     * @param  array<int>  $accessibleIds
     * @param  \Illuminate\Database\Eloquent\Builder<Person>  $baseQuery
     * @return array{total: int, byTahsil: array<string, int>, bySemat: array<string, int>, byEstekhdam: array<string, int>, byUnit: array<string, int>}
     */
    private function aggregatePayload(array $accessibleIds, $baseQuery): array
    {
        $cache = app(\App\Services\CacheInvalidationServiceInterface::class);

        /** @var array{total: int, byTahsil: array<string, int>, bySemat: array<string, int>, byEstekhdam: array<string, int>, byUnit: array<string, int>} $data */
        $data = $cache->remember(
            'report_persons',
            \App\Support\ScopeCacheKey::hash($accessibleIds),
            function () use ($accessibleIds, $baseQuery): array {
                $total = (clone $baseQuery)->count();

                $byTahsil = Person::selectRaw('COALESCE(tahsils.name, ?) as tahsil_name, COUNT(*) as count', ['نامشخص'])
                    ->leftJoin('tahsils', 'persons.t_id', '=', 'tahsils.id')
                    ->whereIn('persons.u_id', $accessibleIds)
                    ->when($this->selectedUnitId, fn($q) => $q->where('persons.u_id', $this->selectedUnitId))
                    ->when($this->selectedSematId, fn($q) => $q->where('persons.s_id', $this->selectedSematId))
                    ->when($this->selectedEstekhdamId, fn($q) => $q->where('persons.e_id', $this->selectedEstekhdamId))
                    ->groupBy('tahsil_name')
                    ->pluck('count', 'tahsil_name')
                    ->toArray();

                $bySemat = Person::selectRaw('COALESCE(semats.name, ?) as semat_name, COUNT(*) as count', ['نامشخص'])
                    ->leftJoin('semats', 'persons.s_id', '=', 'semats.id')
                    ->whereIn('persons.u_id', $accessibleIds)
                    ->when($this->selectedUnitId, fn($q) => $q->where('persons.u_id', $this->selectedUnitId))
                    ->when($this->selectedTahsilId, fn($q) => $q->where('persons.t_id', $this->selectedTahsilId))
                    ->when($this->selectedEstekhdamId, fn($q) => $q->where('persons.e_id', $this->selectedEstekhdamId))
                    ->groupBy('semat_name')
                    ->pluck('count', 'semat_name')
                    ->toArray();

                $byEstekhdam = Person::selectRaw('COALESCE(estekhdams.name, ?) as estekhdam_name, COUNT(*) as count', ['نامشخص'])
                    ->leftJoin('estekhdams', 'persons.e_id', '=', 'estekhdams.id')
                    ->whereIn('persons.u_id', $accessibleIds)
                    ->when($this->selectedUnitId, fn($q) => $q->where('persons.u_id', $this->selectedUnitId))
                    ->when($this->selectedTahsilId, fn($q) => $q->where('persons.t_id', $this->selectedTahsilId))
                    ->when($this->selectedSematId, fn($q) => $q->where('persons.s_id', $this->selectedSematId))
                    ->groupBy('estekhdam_name')
                    ->pluck('count', 'estekhdam_name')
                    ->toArray();

                $byUnit = Person::selectRaw("COALESCE(units.name || ' (' || units.id::text || ')', ?) as unit_label, COUNT(*) as count", ['نامشخص'])
                    ->leftJoin('units', 'persons.u_id', '=', 'units.id')
                    ->whereIn('persons.u_id', $accessibleIds)
                    ->when($this->selectedTahsilId, fn($q) => $q->where('persons.t_id', $this->selectedTahsilId))
                    ->when($this->selectedSematId, fn($q) => $q->where('persons.s_id', $this->selectedSematId))
                    ->when($this->selectedEstekhdamId, fn($q) => $q->where('persons.e_id', $this->selectedEstekhdamId))
                    // #1922 — the unit id keeps same-named units in separate
                    // buckets; group by the alias (Postgres cannot infer the
                    // functional dependency through the join).
                    ->groupBy('unit_label')
                    ->pluck('count', 'unit_label')
                    ->toArray();

                return [
                    'total' => $total,
                    'byTahsil' => $byTahsil,
                    'bySemat' => $bySemat,
                    'byEstekhdam' => $byEstekhdam,
                    'byUnit' => $byUnit,
                ];
            },
            10,
            [
                'site' => 'reports_persons_payload',
                'unit' => $this->selectedUnitId,
                'tahsil' => $this->selectedTahsilId,
                'semat' => $this->selectedSematId,
                'estekhdam' => $this->selectedEstekhdamId,
                'hierarchy' => $cache->getVersion('unit_hierarchy'),
                // #1922 — `byUnit` is keyed by "name (id)" now, not the bare
                // name; nothing bumps the version on deploy, so the key changes
                // to keep a pre-fix payload out of the 10-minute TTL.
                'by_unit_key' => 'name-id',
            ],
        );

        return $data;
    }

    public function getAccessibleUnitsProperty()
    {
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();
        // Issue #1024: a `<select>` needs nothing but id/name.
        return \App\Models\Unit::whereIn('id', $accessibleIds)->get(['id', 'name']);
    }
}; ?>

<div class="p-6" dir="rtl">
    @php $chart = $this->chartPayload(); @endphp
    <x-header title="گزارش پرسنل" separator progress-indicator>
        <x-slot:actions>
            <x-help:button section="reports" wireModel="showHelpModal" />
            <x-theme-selector/>
        </x-slot:actions>
    </x-header>

    @if($emptyScope)
        <div class="alert alert-info mb-6" role="alert">
            <x-icon name="o-information-circle" class="w-5 h-5" />
            <span>واحدی برای نمایش انتخاب نشده</span>
        </div>
    @endif

    {{-- فیلترها --}}
    <x-card shadow class="mb-6">
        <div class="flex gap-3 flex-wrap items-end">
            <div>
                <label class="font-bold text-xs">واحد</label>
                <select class="select select-bordered select-sm" wire:model.live="selectedUnitId">
                    <option value="">همه واحدها</option>
                    @foreach($this->accessibleUnits as $u)
                        <option value="{{ $u->id }}">{{ $u->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="font-bold text-xs">تحصیلات</label>
                <select class="select select-bordered select-sm" wire:model.live="selectedTahsilId">
                    <option value="">همه</option>
                    @foreach($tahsils as $t)
                        <option value="{{ $t->id }}">{{ $t->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="font-bold text-xs">سمت</label>
                <select class="select select-bordered select-sm" wire:model.live="selectedSematId">
                    <option value="">همه</option>
                    @foreach($semats as $s)
                        <option value="{{ $s->id }}">{{ $s->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="font-bold text-xs">نوع استخدام</label>
                <select class="select select-bordered select-sm" wire:model.live="selectedEstekhdamId">
                    <option value="">همه</option>
                    @foreach($estekhdams as $e)
                        <option value="{{ $e->id }}">{{ $e->name }}</option>
                    @endforeach
                </select>
            </div>
        </div>
    </x-card>

    {{-- آمار کلی --}}
    <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-6">
        <div class="stat bg-base-100 rounded-xl shadow-sm border border-base-200 p-4">
            <div class="stat-title text-xs">کل پرسنل</div>
            <div class="stat-value text-lg text-primary">{{ $chart['total'] }}</div>
        </div>
        <div class="stat bg-base-100 rounded-xl shadow-sm border border-base-200 p-4">
            <div class="stat-title text-xs">تحصیلات</div>
            <div class="stat-value text-lg text-info">{{ count($chart['byTahsil']) }}</div>
        </div>
        <div class="stat bg-base-100 rounded-xl shadow-sm border border-base-200 p-4">
            <div class="stat-title text-xs">سمت</div>
            <div class="stat-value text-lg text-success">{{ count($chart['bySemat']) }}</div>
        </div>
        <div class="stat bg-base-100 rounded-xl shadow-sm border border-base-200 p-4">
            <div class="stat-title text-xs">نوع استخدام</div>
            <div class="stat-value text-lg text-warning">{{ count($chart['byEstekhdam']) }}</div>
        </div>
    </div>

    {{-- نمودارها --}}
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-6">
        <x-card shadow>
            <h3 class="font-bold mb-4">بر اساس تحصیلات</h3>
            <div id="tahsilChart" wire:ignore class="h-[250px]"></div>
        </x-card>
        <x-card shadow>
            <h3 class="font-bold mb-4">بر اساس سمت</h3>
            <div id="sematChart" wire:ignore class="h-[250px]"></div>
        </x-card>
        <x-card shadow>
            <h3 class="font-bold mb-4">بر اساس استخدام</h3>
            <div id="estekhdamChart" wire:ignore class="h-[250px]"></div>
        </x-card>
    </div>

    {{-- جدول --}}
    <x-card shadow>
        <h3 class="font-bold mb-4">لیست پرسنل</h3>
        {{-- Issue #858: server-rendered chart aggregates. resources/js/report-charts.js reads this (morphed on every render) instead of firing a second
            method request per filter change. --}}
        <div id="personsChartData" class="hidden" data-chart='@json(['byTahsil' => $chart['byTahsil'], 'bySemat' => $chart['bySemat'], 'byEstekhdam' => $chart['byEstekhdam']])'></div>
        <div class="overflow-x-auto">
            <table class="table table-sm">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>کد ملی</th>
                        <th>نام</th>
                        <th>واحد</th>
                        <th>تحصیلات</th>
                        <th>سمت</th>
                        <th>استخدام</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($chart['persons'] as $p)
                    <tr>
                        <td>{{ $p['id'] }}</td>
                        <td>{{ $p['n_code'] }}</td>
                        <td>{{ $p['name'] }}</td>
                        <td>{{ $p['unit'] }}</td>
                        <td>{{ $p['tahsil'] }}</td>
                        <td>{{ $p['semat'] }}</td>
                        <td>{{ $p['estekhdam'] }}</td>
                    </tr>
                    @endforeach
                    @if(empty($chart['persons']))
                    <tr>
                        <td colspan="7" class="text-center text-base-content/40">موردی یافت نشد</td>
                    </tr>
                    @endif
                </tbody>
            </table>
        </div>

        {{-- Issue #1024: the hand-rolled table has no `with-pagination`, so the
            paginator rides alongside the payload. `->links()` renders Livewire's
            Tailwind view, which `lang/fa.json` already translates. --}}
        @if ($chart['personsPaginator']->hasPages())
            {{-- `mary-table-pagination` is the app's own pagination style hook
                (`resources/css/app.css`); the hand-rolled table cannot pass it
                through `x-table`, so it is applied by hand. --}}
            <div class="mt-4 mary-table-pagination">
                {{ $chart['personsPaginator']->links() }}
            </div>
        @endif
    </x-card>

    <x-help:modal wireModel="showHelpModal" section="reports" />
</div>

@assets
<script src="{{ asset('js/chart/highcharts.js') }}"></script>
@endassets

