<?php
use App\Models\Ticket;
use Livewire\Attributes\Url;
use Livewire\Component;

return new class extends Component
{
    #[Url(as: 'bbox')]
    public $bbox = null;

    #[Url(as: 'layers')]
    public $layers = 'diseases,units';

    #[Url(as: 'filter_hardware')]
    public $filterHardware = '';

    #[Url(as: 'filter_priority')]
    public $filterPriority = '';

    #[Url(as: 'filter_status')]
    public $filterStatus = '';

    public $mapCenterLat = 36.669343;

    public $mapCenterLng = 48.47163;

    public $mapZoom = 10;

    public bool $showHelpModal = false;

    /**
     * Disease layer period (#1246). Jalali `Y/m/d`, both ends inclusive.
     *
     * Defaults to the current Persian year (1 Farvardin → today), computed in
     * `mount()` with the calendar, never hard-coded. The server re-parses and
     * validates these; they are display defaults, not an authorization input.
     */
    public string $diseaseFrom = '';

    public string $diseaseTo = '';

    /**
     * Month-based period UI (#2432). Values are Jalali `Y/m`; the API still
     * receives `Y/m/01` and snaps both ends to full Jalali months (#2431).
     */
    public string $diseaseMonthFrom = '';

    public string $diseaseMonthTo = '';

    protected $listeners = [
        'mapMoved' => 'onMapMoved',
        'layerToggled' => 'onLayerToggled',
        'filterChanged' => 'onFilterChanged',
        'unitSelected' => 'onUnitSelected',
    ];

    // Issue #1632: the route gate (`role_or_permission:map`) runs only
    // on the full page load, never on `/livewire/update`, so it is re-checked here.
    public function boot(): void
    {
        $this->authorize('map');
    }

    public function mount()
    {
        $now = \Morilog\Jalali\Jalalian::now();
        $year = $now->getYear();
        $this->diseaseFrom = $year.'/01/01';
        $this->diseaseTo = \App\Support\JalaliDateFormatter::format(now());
        $this->diseaseMonthFrom = $year.'/01';
        $this->diseaseMonthTo = sprintf('%04d/%02d', $year, $now->getMonth());
    }

    /**
     * Persian month options for the month-based period filter (#2432): the
     * previous and current Persian years up to the current month.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function diseaseMonthOptions(): array
    {
        /** @var array<int, string> $names */
        $names = [
            1 => 'فروردین', 2 => 'اردیبهشت', 3 => 'خرداد', 4 => 'تیر',
            5 => 'مرداد', 6 => 'شهریور', 7 => 'مهر', 8 => 'آبان',
            9 => 'آذر', 10 => 'دی', 11 => 'بهمن', 12 => 'اسفند',
        ];

        $now = \Morilog\Jalali\Jalalian::now();
        $currentYear = $now->getYear();
        $currentMonth = $now->getMonth();
        $options = [];

        for ($year = $currentYear - 1; $year <= $currentYear; $year++) {
            for ($month = 1; $month <= 12; $month++) {
                if ($year === $currentYear && $month > $currentMonth) {
                    break;
                }

                $options[] = [
                    'value' => sprintf('%04d/%02d', $year, $month),
                    'label' => sprintf('%s %d', $names[$month], $year),
                ];
            }
        }

        return $options;
    }

    /**
     * Hierarchical organization-scope options, limited to the caller's
     * accessible units (#2432). Labels are indented by tree depth so
     * province / county / center levels read as one hierarchy; the server
     * still enforces `unit_id` against the same accessible scope.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function diseaseScopeOptions(): array
    {
        $accessibleIds = array_map(
            'intval',
            app(\App\Services\AccessService::class)->accessibleUnitIds()
        );

        $units = \App\Models\Unit::query()
            ->whereIn('id', $accessibleIds)
            ->orderBy('name')
            ->get(['id', 'name', 'parent_id']);

        /** @var array<int, array<int, \App\Models\Unit>> $children */
        $children = [];
        $byId = [];
        foreach ($units as $unit) {
            $byId[$unit->id] = $unit;
        }
        $roots = [];
        foreach ($units as $unit) {
            $parentId = $unit->parent_id;
            if ($parentId !== null && isset($byId[$parentId]) && $parentId !== $unit->id) {
                $children[$parentId][] = $unit;
            } else {
                $roots[] = $unit;
            }
        }

        $options = [['value' => '', 'label' => 'همه محدوده‌های مجاز']];
        $visited = [];
        $walk = function (\App\Models\Unit $unit, int $depth) use (&$walk, &$options, &$visited, $children): void {
            if (isset($visited[$unit->id])) {
                return;
            }
            $visited[$unit->id] = true;
            $options[] = [
                'value' => (string) $unit->id,
                'label' => str_repeat('— ', $depth).$unit->name,
            ];
            foreach ($children[$unit->id] ?? [] as $child) {
                $walk($child, $depth + 1);
            }
        };
        foreach ($roots as $root) {
            $walk($root, 0);
        }

        return $options;
    }

    /**
     * Options for the ticket-priority filter (#954).
     *
     * Built from `Ticket::PRIORITIES` — the canonical app vocabulary — so the
     * filter can never offer a value (e.g. the DB-only `medium`/`high`) that
     * no report bucket reads. The "all" option (empty value) must stay first.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function priorityOptions(): array
    {
        // Partial by design: a value added to Ticket::PRIORITIES without a
        // Persian label falls back to the raw identifier below.
        /** @var array<string, string> $labels */
        $labels = ['low' => 'پایین', 'normal' => 'عادی', 'urgent' => 'فوری'];

        return [
            ['value' => '', 'label' => 'همه اولویت‌ها'],
            ...array_map(
                fn (string $priority): array => [
                    'value' => $priority,
                    'label' => $labels[$priority] ?? $priority,
                ],
                Ticket::PRIORITIES,
            ),
        ];
    }

    public function onMapMoved($data)
    {
        $this->mapCenterLat = $data['center'][0] ?? $this->mapCenterLat;
        $this->mapCenterLng = $data['center'][1] ?? $this->mapCenterLng;
        $this->mapZoom = $data['zoom'] ?? $this->mapZoom;
        $this->bbox = $data['bbox'] ?? $this->bbox;
        $this->dispatch('mapViewportChanged', [
            'bbox' => $this->bbox,
            'zoom' => $this->mapZoom,
        ]);
    }

    public function onLayerToggled($layer)
    {
        $layers = explode(',', $this->layers);
        if (in_array($layer, $layers)) {
            $layers = array_diff($layers, [$layer]);
        } else {
            $layers[] = $layer;
        }
        $this->layers = implode(',', $layers);
    }

    /** @var array<string, string> Explicit allowlist of client keys → component properties. */
    private const FILTER_PROPERTY_MAP = [
        'hardware_type' => 'filterHardware',
        'ticket_priority' => 'filterPriority',
        'ticket_status' => 'filterStatus',
    ];

    public function onFilterChanged($filters)
    {
        foreach ($filters as $key => $value) {
            $property = self::FILTER_PROPERTY_MAP[$key] ?? null;
            if ($property !== null) {
                $this->$property = $value;
            }
        }
    }

    public function onUnitSelected($unitId)
    {
        $this->dispatch('showUnitDetails', ['unitId' => $unitId]);
    }

    public function loadUnitDetails($unitId)
    {
        $accessibleIds = app(\App\Services\AccessService::class)->accessibleUnitIds();

        if (! in_array($unitId, $accessibleIds)) {
            return ['error' => 'Unit not found'];
        }

        $unit = \App\Models\Unit::with(['children', 'unitType'])->withCount('children')->find($unitId);
        if (! $unit) {
            return ['error' => 'Unit not found'];
        }

        return [
            'id' => $unit->id,
            'name' => $unit->name,
            'type' => $unit->unitType?->name,
            'lat' => $unit->lat,
            'lng' => $unit->lng,
            'children_count' => $unit->children_count,
        ];
    }
};
?>

<div>
    {{-- #1535: the root below is `wire:ignore`, so the server-gated help body
         could never be morphed into it. The modal therefore lives OUTSIDE the
         ignored subtree and this plain wrapper keeps the component at a single
         Livewire root (two roots throw MultipleRootElementsDetectedException).
         The button stays inside the ignored toolbar: `wire:click` is bound at
         component init, and `help-modal.spec.ts` pins that it still opens. --}}
    <x-help:modal wireModel="showHelpModal" section="maps" />

    <div
        wire:ignore
        id="map-container"
        class="w-full relative"
        x-data="mapDashboard"
        data-api-base="{{ url('/api/gis') }}"
        data-center-lat="{{ $mapCenterLat }}"
        data-center-lng="{{ $mapCenterLng }}"
        data-zoom="{{ $mapZoom }}"
        data-disease-from="{{ $diseaseFrom }}"
        data-disease-to="{{ $diseaseTo }}"
        data-disease-month-from="{{ $diseaseMonthFrom }}"
        data-disease-month-to="{{ $diseaseMonthTo }}"
    >
    <!-- Map Toolbar — disease-first page (#2432) -->
    <div class="absolute top-2 left-2 right-2 md:top-4 md:left-4 md:right-4 z-10 flex flex-col gap-2 p-2 bg-base-100/90 backdrop-blur rounded-box shadow-lg max-h-[70vh] overflow-y-auto">
        <div class="flex flex-wrap gap-2 justify-between items-center">
            <div class="flex items-center gap-2 min-w-0">
                <h1 class="text-sm font-bold whitespace-nowrap">نقشه بیماری‌ها</h1>
                <button type="button" id="disease-panel-toggle"
                        class="btn btn-xs btn-ghost gap-1 md:hidden"
                        @click="toggleDiseasePanel()">
                    <i class="fa fa-sliders-h"></i>
                    <span>فیلترها</span>
                </button>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" id="disease-layer-toggle"
                        class="btn btn-xs btn-ghost gap-1"
                        :class="{ 'btn-primary': activeLayers.includes('diseases') }"
                        @click="toggleLayer('diseases')">
                    <i class="fa fa-virus"></i> بیماری‌ها
                </button>
                <button type="button"
                        class="btn btn-xs btn-ghost gap-1"
                        :class="{ 'btn-primary': activeLayers.includes('units') }"
                        @click="toggleLayer('units')">
                    <i class="fa fa-map-marker-alt"></i> واحدها
                </button>
                {{-- #1743: this layer's endpoint requires `manage_hardware`; a
                     `map`-only viewer would get a 403, and `apiFetch()`'s 403
                     latch (#1532) is page-terminal — the whole map would stop
                     loading. So the button is not rendered at all. --}}
                @can('manage_hardware')
                <button type="button"
                        class="btn btn-xs btn-ghost gap-1"
                        :class="{ 'btn-primary': activeLayers.includes('hardware') }"
                        @click="toggleLayer('hardware')">
                    <i class="fa fa-desktop"></i> سخت‌افزار
                </button>
                @endcan
                {{-- #1743: same reasoning — `/api/gis/tickets` now mirrors the
                     `/api/tickets` gate. --}}
                @canany(['view_assigned_tickets', 'view_all_tickets'])
                <button type="button"
                        class="btn btn-xs btn-ghost gap-1"
                        :class="{ 'btn-primary': activeLayers.includes('tickets') }"
                        @click="toggleLayer('tickets')">
                    <i class="fa fa-ticket"></i> تیکت‌ها
                </button>
                @endcanany
                <x-help:button section="maps" wireModel="showHelpModal" />
            </div>
        </div>

        {{-- #2432: disease controls. Panel is collapsible on small screens and
             open by default on desktop; all filter state is Alpine and the
             server re-enforces the organization scope on every API call. --}}
        <div id="disease-controls"
             x-show="activeLayers.includes('diseases')"
             x-cloak
             class="flex flex-col gap-2 border-t border-base-300 pt-2">
            <div id="disease-filters"
                 x-show="diseasePanelOpen"
                 class="flex flex-wrap items-end gap-2">
                <label class="flex flex-col gap-1 text-xs">
                    <span class="text-base-content/70">بیماری</span>
                    <select id="disease-select"
                            x-model.number="disease.id"
                            @change="onDiseaseChange()"
                            class="select select-sm w-48">
                        <option value="">انتخاب بیماری</option>
                        <template x-for="d in diseases" :key="d.id">
                            <option :value="d.id" x-text="d.name_fa"></option>
                        </template>
                    </select>
                </label>

                <label class="flex flex-col gap-1 text-xs">
                    <span class="text-base-content/70">از ماه</span>
                    <select id="disease_month_from"
                            x-model="diseaseMonthFrom"
                            @change="onDiseasePeriodChange()"
                            class="select select-sm w-36">
                        @foreach ($this->diseaseMonthOptions() as $option)
                            <option value="{{ $option['value'] }}">{{ $option['label'] }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="flex flex-col gap-1 text-xs">
                    <span class="text-base-content/70">تا ماه</span>
                    <select id="disease_month_to"
                            x-model="diseaseMonthTo"
                            @change="onDiseasePeriodChange()"
                            class="select select-sm w-36">
                        @foreach ($this->diseaseMonthOptions() as $option)
                            <option value="{{ $option['value'] }}">{{ $option['label'] }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="flex flex-col gap-1 text-xs">
                    <span class="text-base-content/70">محدوده سازمانی</span>
                    <select id="disease-scope"
                            x-model="scopeUnitId"
                            @change="onScopeChange()"
                            class="select select-sm w-56">
                        @foreach ($this->diseaseScopeOptions() as $option)
                            <option value="{{ $option['value'] }}">{{ $option['label'] }}</option>
                        @endforeach
                    </select>
                </label>

                <div class="flex flex-col gap-1 text-xs">
                    <span class="text-base-content/70">نمایش</span>
                    <div class="join">
                        <button type="button" id="disease-view-heatmap"
                                class="btn btn-sm join-item"
                                :class="{ 'btn-primary': diseaseView === 'heatmap' }"
                                @click="setDiseaseView('heatmap')">
                            نقشه حرارتی
                        </button>
                        <button type="button" id="disease-view-choropleth"
                                class="btn btn-sm join-item"
                                :class="{ 'btn-primary': diseaseView === 'choropleth' }"
                                @click="setDiseaseView('choropleth')">
                            نقشه منطقه‌ای
                        </button>
                    </div>
                </div>

                <span x-show="diseaseLoading" class="loading loading-spinner loading-xs"></span>
                <span id="disease-error" x-show="diseaseError" class="text-error text-xs"
                      x-text="diseaseError"></span>
            </div>

            {{-- #2432: summary from `/api/gis/disease-stats` (suppression-safe)
                 and safe top-density + unmapped extras. --}}
            <div id="disease-summary" class="flex flex-wrap gap-2 items-stretch text-xs">
                <div class="rounded-box bg-base-200/70 px-3 py-1.5">
                    <span class="text-base-content/60 block">موارد</span>
                    <strong id="disease-stats-cases" x-text="diseaseStatsCasesLabel()"></strong>
                </div>
                <div class="rounded-box bg-base-200/70 px-3 py-1.5">
                    <span class="text-base-content/60 block">جمعیت</span>
                    <strong id="disease-stats-population" x-text="diseaseStatsPopulationLabel()"></strong>
                </div>
                <div class="rounded-box bg-base-200/70 px-3 py-1.5">
                    <span class="text-base-content/60 block">نرخ در ۱۰٬۰۰۰ نفر</span>
                    <strong id="disease-stats-rate" x-text="diseaseStatsRateLabel()"></strong>
                </div>
                <div class="rounded-box bg-base-200/70 px-3 py-1.5"
                     x-show="diseaseUnmappedLabel">
                    <span class="text-base-content/60 block">موارد بدون منطقه</span>
                    <strong id="disease-unmapped" x-text="diseaseUnmappedLabel"></strong>
                </div>
                <div class="rounded-box bg-base-200/70 px-3 py-1.5 flex-1 min-w-40"
                     x-show="diseaseTopAreas.length">
                    <span class="text-base-content/60 block">مناطق با تراکم بالاتر</span>
                    <ul id="disease-top-areas" class="space-y-0.5">
                        <template x-for="area in diseaseTopAreas" :key="area.id">
                            <li class="flex justify-between gap-2">
                                <span x-text="area.name"></span>
                                <span class="text-base-content/60" x-text="area.label"></span>
                            </li>
                        </template>
                    </ul>
                </div>
                <span x-show="diseaseStatsLoading" class="loading loading-spinner loading-xs self-center"></span>
                <span id="disease-stats-error" x-show="diseaseStatsError"
                      class="text-error self-center" x-text="diseaseStatsError"></span>
            </div>

            <div id="disease-legend"
                 x-show="diseaseLegend.length"
                 class="flex flex-wrap items-center gap-2 text-xs">
                <template x-for="row in diseaseLegend" :key="row.label">
                    <span class="flex items-center gap-1">
                        <span class="inline-block w-3 h-3 rounded"
                              :style="{ background: row.color }"></span>
                        <span x-text="row.label"></span>
                    </span>
                </template>
                <span class="text-base-content/60" x-text="diseaseLegendHint()"></span>
                <span class="text-base-content/60" x-text="diseasePeriodText"></span>
            </div>
        </div>

        {{-- Secondary public-layer filters. Hidden unless their layer is on. --}}
        <div class="flex flex-wrap items-center gap-2">
            <select x-model="filters.hardware_type" @change="setFilter('hardware_type', $event.target.value)"
                    class="select select-sm w-32" x-show="activeLayers.includes('hardware')">
                <option value="">همه انواع</option>
                <option value="laptop">لپ‌تاپ</option>
                <option value="pc">دسکتاپ</option>
                <option value="server">سرور</option>
                <option value="printer">پرینتر</option>
            </select>

            <select x-model="filters.ticket_priority" @change="setFilter('ticket_priority', $event.target.value)"
                    class="select select-sm w-28" x-show="activeLayers.includes('tickets')">
                @foreach ($this->priorityOptions() as $option)
                    <option value="{{ $option['value'] }}">{{ $option['label'] }}</option>
                @endforeach
            </select>

            <select x-model="filters.ticket_status" @change="setFilter('ticket_status', $event.target.value)"
                    class="select select-sm w-28" x-show="activeLayers.includes('tickets')">
                <option value="">همه وضعیت‌ها</option>
                <option value="created">ایجاد شده</option>
                <option value="forwarded">ارجاع شده</option>
                <option value="accepted">پذیرفته شده</option>
                <option value="completed">تکمیل شده</option>
            </select>

            <div class="flex items-center gap-3 text-xs ml-auto">
                <div class="badge badge-primary gap-1">
                    <i class="fa fa-map-marker-alt"></i>
                    <span>واحدها: <span x-text="stats.units"></span></span>
                </div>
                <div class="badge badge-secondary gap-1">
                    <i class="fa fa-desktop"></i>
                    <span>سخت‌افزار: <span x-text="stats.hardware"></span></span>
                </div>
                <div class="badge badge-warning gap-1">
                    <i class="fa fa-ticket"></i>
                    <span>تیکت باز: <span x-text="stats.open_tickets"></span></span>
                </div>
            </div>
        </div>
    </div>

    {{-- #1532: one banner for the whole page when `/api/gis/*` answers 401 —
         never one per layer. The map itself stays interactive. --}}
    <x-api-auth-banner
        message="دسترسی به داده‌های نقشه برقرار نشد؛ دوباره وارد شوید."
        class="absolute top-20 left-1/2 -translate-x-1/2 z-20 w-auto max-w-lg" />

    <!-- Map Element: the shared maps.map component owns the Leaflet instance
         (Alpine.store('map')); this page only attaches its layers via onReady. -->
    <livewire:maps.map wire:key="map-dashboard-page-map" />

    <!-- Unit Details Modal -->
    <div x-data="unitDetailsModal">
        <dialog x-ref="modal" class="modal modal-bottom sm:modal-middle">
            <div class="modal-box">
                <h3 class="font-bold text-lg mb-4">جزئیات واحد</h3>
                <div x-show="loading" class="loading loading-spinner loading-lg"></div>
                <div x-show="!loading && unitDetails" class="space-y-2">
                    <div><strong>نام:</strong> <span x-text="unitName"></span></div>
                    <div><strong>نوع:</strong> <span x-text="unitType"></span></div>
                    <div><strong>موقعیت:</strong> <span x-text="unitLocation"></span></div>
                    <div><strong>زیرمجموعه‌ها:</strong> <span x-text="unitChildrenCount"></span></div>
                </div>
                <div x-show="!loading && unitDetails && unitDetails.error" class="text-error" x-text="unitError"></div>
                <div class="modal-action mt-4">
                    <form method="dialog"><button class="btn">بستن</button></form>
                </div>
            </div>
        </dialog>
    </div>

{{-- Issue #1352: popup/marker geometry + the `x-cloak` hide rule live in this
     nonce'd block instead of `style=` attributes (popup strings, the ticket
     marker, and the initially-hidden disease panel). The `:style` legend
     binding below is a CSSOM assignment, not a style attribute, and stays. --}}
<style nonce="{{ Vite::cspNonce() }}">
    [x-cloak] { display: none !important; }
    .map-popup { min-width: 200px; font-family: inherit; }
    .map-popup-narrow { min-width: 160px; font-family: inherit; }
    .map-marker-diamond { width: 12px; height: 12px; transform: rotate(45deg); border: 2px solid white; box-shadow: 0 2px 4px rgba(0, 0, 0, 0.3); }
</style>

    </div>
</div>

@assets
    {{-- Issue #1182: Leaflet core is page-specific now and ships on the HOST page
         — never inside `maps/map.blade.php`, whose own asset would arrive with the
         child component, after this page's Alpine `init()` had already asked the
         store for a map. `@assets`, not `@push('scripts')`: a pushed tag lands at
         the end of the body, and on `wire:navigate` Livewire morphs the body and
         runs Alpine BEFORE evaluating those scripts — measured `L is not defined`
         and a blank map (#028). Livewire injects `@assets` into <head> and
         evaluates new head assets before the navigation completes. --}}
    <script src="{{ asset('js/leaflet/leaflet.js') }}"></script>
@endassets

