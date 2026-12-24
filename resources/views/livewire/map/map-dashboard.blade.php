<?php
use Livewire\Attributes\Url;
use Livewire\Component;

return new class extends Component
{
    #[Url(as: 'bbox')]
    public $bbox = null;

    #[Url(as: 'layers')]
    public $layers = 'diseases';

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
        // #2432/#2433: this page is disease-only; the other GIS layers are
        // served by their own pages and are no longer toggled here.
        if ($layer !== 'diseases') {
            return;
        }

        $layers = array_values(array_filter(explode(',', $this->layers)));
        if (in_array($layer, $layers)) {
            $layers = array_diff($layers, [$layer]);
        } else {
            $layers[] = $layer;
        }
        $this->layers = implode(',', $layers);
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
    <!-- Map Toolbar — disease-first page (#2432), compacted for #2446 -->
    <div class="map-panel absolute top-2 left-2 right-2 md:top-3 md:left-3 md:right-3 z-10 flex flex-col gap-1.5 p-2 rounded-box shadow-lg max-h-[55vh] overflow-y-auto">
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
            <div class="flex items-center gap-1.5">
                <button type="button" id="disease-layer-toggle"
                        class="btn btn-xs btn-ghost gap-1"
                        :class="{ 'btn-primary': activeLayers.includes('diseases') }"
                        @click="toggleLayer('diseases')">
                    <i class="fa fa-virus"></i> بیماری‌ها
                </button>
                <x-help:button section="maps" wireModel="showHelpModal" />
            </div>
        </div>

        {{-- #2432: disease controls. Panel is collapsible on small screens and
             open by default on desktop; all filter state is Alpine and the
             server re-enforces the organization scope on every API call. --}}
        <div id="disease-controls"
             x-show="activeLayers.includes('diseases')"
             x-cloak
             class="flex flex-col gap-1.5 map-divider pt-1.5">
            <div id="disease-filters"
                 x-show="diseasePanelOpen"
                 class="flex flex-col gap-1.5">
                <div class="flex flex-wrap items-end gap-1.5">
                    <label class="flex flex-col gap-0.5 text-[11px]">
                        <span class="map-muted">بیماری</span>
                        <select id="disease-select"
                                x-model.number="disease.id"
                                @change="onDiseaseChange()"
                                class="select select-sm w-44">
                            <option value="">انتخاب بیماری</option>
                            <template x-for="d in diseases" :key="d.id">
                                <option :value="d.id" x-text="d.name_fa"></option>
                            </template>
                        </select>
                    </label>

                    <label class="flex flex-col gap-0.5 text-[11px]">
                        <span class="map-muted">از ماه</span>
                        <select id="disease_month_from"
                                x-model="diseaseMonthFrom"
                                @change="onDiseasePeriodChange()"
                                class="select select-sm w-32">
                            @foreach ($this->diseaseMonthOptions() as $option)
                                <option value="{{ $option['value'] }}">{{ $option['label'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="flex flex-col gap-0.5 text-[11px]">
                        <span class="map-muted">تا ماه</span>
                        <select id="disease_month_to"
                                x-model="diseaseMonthTo"
                                @change="onDiseasePeriodChange()"
                                class="select select-sm w-32">
                            @foreach ($this->diseaseMonthOptions() as $option)
                                <option value="{{ $option['value'] }}">{{ $option['label'] }}</option>
                            @endforeach
                        </select>
                    </label>

                    <label class="flex flex-col gap-0.5 text-[11px]">
                        <span class="map-muted">محدوده سازمانی</span>
                        <select id="disease-scope"
                                x-model="scopeUnitId"
                                @change="onScopeChange()"
                                class="select select-sm w-48">
                            @foreach ($this->diseaseScopeOptions() as $option)
                                <option value="{{ $option['value'] }}">{{ $option['label'] }}</option>
                            @endforeach
                        </select>
                    </label>

                    <div class="flex flex-col gap-0.5 text-[11px]">
                        <span class="map-muted">نمایش</span>
                        <div class="join" role="group" aria-label="نوع نمایش نقشه">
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

                    <div class="flex flex-col gap-0.5 text-[11px]">
                        <span class="map-muted">تم نقشه</span>
                        <div class="join" role="group" aria-label="تم نقشه">
                            <button type="button" id="map-theme-auto"
                                    class="btn btn-sm join-item"
                                    :class="{ 'btn-primary': mapThemeMode === 'auto' }"
                                    :aria-pressed="mapThemeMode === 'auto' ? 'true' : 'false'"
                                    @click="setMapThemeMode('auto')">
                                خودکار
                            </button>
                            <button type="button" id="map-theme-light"
                                    class="btn btn-sm join-item"
                                    :class="{ 'btn-primary': mapThemeMode === 'light' }"
                                    :aria-pressed="mapThemeMode === 'light' ? 'true' : 'false'"
                                    @click="setMapThemeMode('light')">
                                روشن
                            </button>
                            <button type="button" id="map-theme-dark"
                                    class="btn btn-sm join-item"
                                    :class="{ 'btn-primary': mapThemeMode === 'dark' }"
                                    :aria-pressed="mapThemeMode === 'dark' ? 'true' : 'false'"
                                    @click="setMapThemeMode('dark')">
                                تاریک
                            </button>
                        </div>
                    </div>

                    <button type="button" id="disease-markers-toggle"
                            class="btn btn-sm gap-1"
                            :class="{ 'btn-primary': diseaseMarkersVisible }"
                            :aria-pressed="diseaseMarkersVisible ? 'true' : 'false'"
                            title="نمایش یا پنهان‌کردن نشانگر واحدها"
                            @click="toggleDiseaseMarkers()">
                        <i class="fa fa-map-marker-alt"></i>
                        <span>نشانگر واحدها</span>
                    </button>
                </div>

                <div id="disease-active-filters" class="flex flex-wrap items-center gap-1 text-[11px]">
                    <span class="map-muted">فیلترهای فعال:</span>
                    <span class="map-chip" x-show="disease.id" x-text="activeDiseaseLabel()"></span>
                    <span class="map-chip" x-show="diseaseMonthFrom && diseaseMonthTo" x-text="diseasePeriodText"></span>
                    <span class="map-chip" x-show="scopeUnitId" x-text="activeScopeLabel()"></span>
                    <span class="map-chip" x-show="diseaseView === 'choropleth'">نمای منطقه‌ای</span>
                    <button type="button" id="disease-reset-filters"
                            class="btn btn-xs btn-ghost gap-1"
                            @click="resetDiseaseFilters()">
                        <i class="fa fa-undo"></i>
                        <span>بازنشانی</span>
                    </button>
                </div>
            </div>

            {{-- #2432: summary from `/api/gis/disease-stats` (suppression-safe)
                 and safe top-density + unmapped extras; compact inline chips (#2446). --}}
            <div id="disease-summary" class="flex flex-wrap gap-1 items-center text-[11px]">
                <span class="map-chip">
                    <span class="map-muted">موارد</span>
                    <strong id="disease-stats-cases" x-text="diseaseStatsCasesLabel()"></strong>
                </span>
                <span class="map-chip">
                    <span class="map-muted">جمعیت</span>
                    <strong id="disease-stats-population" x-text="diseaseStatsPopulationLabel()"></strong>
                </span>
                <span class="map-chip">
                    <span class="map-muted">نرخ در ۱۰٬۰۰۰ نفر</span>
                    <strong id="disease-stats-rate" x-text="diseaseStatsRateLabel()"></strong>
                </span>
                <span class="map-chip" x-show="diseaseUnmappedLabel">
                    <span class="map-muted">موارد بدون منطقه</span>
                    <strong id="disease-unmapped" x-text="diseaseUnmappedLabel"></strong>
                </span>
                <details class="map-chip" x-show="diseaseTopAreas.length" open>
                    <summary class="cursor-pointer map-muted">مناطق با تراکم بالاتر</summary>
                    <ul id="disease-top-areas" class="mt-1 space-y-0.5 min-w-44">
                        <template x-for="area in diseaseTopAreas" :key="area.id">
                            <li class="flex justify-between gap-2">
                                <span x-text="area.name"></span>
                                <span class="map-muted" x-text="area.label"></span>
                            </li>
                        </template>
                    </ul>
                </details>
                <span x-show="diseaseStatsLoading" class="loading loading-spinner loading-xs self-center"></span>
                <span id="disease-stats-error" x-show="diseaseStatsError"
                      class="text-error self-center" x-text="diseaseStatsError"></span>
            </div>

            <div id="disease-error" x-show="diseaseError"
                 class="flex flex-wrap items-center gap-1.5 text-error text-xs" role="alert">
                <span x-text="diseaseError"></span>
                <button type="button" id="disease-retry"
                        class="btn btn-xs btn-ghost"
                        @click="retryDiseaseLayer()">
                    تلاش دوباره
                </button>
            </div>
        </div>
    </div>

    {{-- #2446: loading and empty states over the map area (never fake blobs). --}}
    <div id="disease-loading"
         x-show="diseaseLoading"
         x-cloak
         class="map-state-card absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 z-20 flex items-center gap-2 px-4 py-2 rounded-box shadow-lg text-sm pointer-events-none">
        <span class="loading loading-spinner loading-sm"></span>
        <span>در حال بارگذاری داده‌های نقشه…</span>
    </div>
    <div id="disease-empty"
         x-show="diseaseEmpty"
         x-cloak
         class="map-state-card absolute top-1/3 left-1/2 -translate-x-1/2 -translate-y-1/2 z-20 flex flex-col items-center gap-1 px-4 py-3 rounded-box shadow-lg text-center text-xs max-w-xs">
        <i class="fa fa-map"></i>
        <strong>داده‌ای برای نمایش وجود ندارد</strong>
        <span class="map-muted">در بازه یا محدوده انتخاب‌شده داده‌ای برای این بیماری ثبت نشده است.</span>
    </div>

    {{-- #2446: compact RTL legend card at the bottom-left (away from Leaflet attribution). --}}
    <div id="disease-legend"
         x-show="diseaseLegend.length"
         x-cloak
         dir="rtl"
         class="map-legend-card absolute bottom-3 left-3 md:bottom-4 md:left-4 z-10 w-64 max-w-[calc(100%-1.5rem)] rounded-box shadow-lg p-2 text-[11px] space-y-1">
        <template x-for="row in diseaseLegend" :key="row.label">
            <div>
                <div class="flex flex-col gap-0.5 w-full" x-show="row.gradient">
                    <span class="inline-block w-full h-2.5 rounded-full border border-[color:var(--map-border)]"
                          :style="{ background: row.background }"></span>
                    <span class="flex justify-between text-[10px] map-muted">
                        <span>کم</span>
                        <span>متوسط</span>
                        <span>زیاد</span>
                        <span>بسیار زیاد</span>
                    </span>
                    <span class="map-muted" x-text="row.label"></span>
                </div>
                <span class="flex items-center gap-1" x-show="row.swatch">
                    <span class="inline-block w-3 h-3 rounded border border-[color:var(--map-border)]"
                          :style="{ background: row.background }"></span>
                    <span x-text="row.label"></span>
                </span>
            </div>
        </template>
        <div id="disease-legend-hint"
             class="map-divider pt-1 text-[10px] map-muted"
             x-text="diseaseLegendHint()"></div>
        <div class="text-[10px] map-muted" x-show="diseasePeriodText" x-text="diseasePeriodText"></div>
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
    /* #2446: tile filters and overlay/control theming live in the scoped
       #map-container[data-map-theme] rules in resources/css/app.css so the
       map-only light/dark override never fights the app-level dark inversion. */
    .disease-heat-surface { pointer-events: none; }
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

