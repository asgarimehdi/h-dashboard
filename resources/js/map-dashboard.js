// @ts-check
/**
 * Map-dashboard Alpine component moved out of its `@script` block
 * (#1352, Step 3 / R3).
 *
 * WHY THIS EXISTS
 * ---------------
 * The `@script` body registered `Alpine.data('mapDashboard', ...)`
 * itself — and no `@script` body can execute under the CSP-safe
 * Alpine build (the CSP expression parser cannot parse Livewire's
 * IIFE wrapper), so the registration never happened and
 * `x-data="mapDashboard"` resolved to nothing. The factory moves
 * here verbatim and registers on `alpine:init` like every other
 * factory, with mechanical translations only:
 *
 * - Blade interpolations (`url('/api/gis')`, center,
 *   zoom, disease from/to) become `data-*` attributes on the
 *   x-data element, read in `init()` from `this.$el.dataset`.
 * - `@this('event', ...)` becomes `this.$wire.dispatch('event', [payload])`:
 *   `@this` compiles to `window.Livewire.find(id)`, and calling
 *   the returned proxy dispatches the event; `$wire` is that same
 *   proxy. The payload is wrapped in an array because the server
 *   splats it into the handler (`SupportEvents::call`) — a bare
 *   scalar throws (`Only arrays and Traversables can be unpacked`).
 *   Listeners for `mapMoved`, `layerToggled`, `filterChanged` and
 *   `unitSelected` exist in the component at
 *   `resources/views/livewire/map/map-dashboard.blade.php:39-44`.
 *
 * Closure locals (`map`, `layerGroups`, `moveTimer`,
 * `diseasesPromise`) stay in the factory scope, one set per
 * element, exactly as the original closure had them. All methods,
 * the #1245/#1246 disease logic, the #1224 palette, the #1352
 * CSSOM diamond, and the popup escaping are byte-for-byte the
 * originals.
 */

import { ApiAuthError, apiFetch, isAuthFailed } from './api-fetch';
import {
  DISEASE_COLORS,
  DISEASE_HEAT_ZERO_COLOR,
  DISEASE_NO_DATA_COLOR,
  DISEASE_SUPPRESSED_COLOR,
  diseaseColor,
  numericOrNull,
  regionHeatClass,
  regionHeatWeight,
  unitHeatFill,
  unitHeatWeight,
} from './disease-heat';

/** @param {AlpineStatic} Alpine */
export function registerMapDashboard(Alpine) {
  // Unit-details modal (#1383). The template's directive expressions are
  // reduced to bare identifiers — and the `showUnitDetails` listener lives in
  // init() — because the CSP-safe Alpine build's expression interpreter
  // rejects multi-statement bodies, `?.`, `??`, arrow functions and template
  // literals. Null-guarding and the server round-trip live here, in plain JS,
  // where that parser never runs.
  Alpine.data('unitDetailsModal', () => ({
    unitId: null,
    /** @type {any} */
    unitDetails: null,
    loading: false,

    init() {
      // The event name is camelCase (`showUnitDetails`) and HTML
      // lowercases attribute names, so an Alpine `@showUnitDetails.window`
      // directive can never match it (it listens for `showunitdetails`).
      // A plain window listener keeps the server's event name intact and
      // stays outside the CSP expression parser entirely.
      /** @type {any} */ (this).showUnitDetailsListener = (/** @type {any} */ event) => {
        this.openUnitDetails(event.detail[0].unitId);
      };
      window.addEventListener('showUnitDetails', /** @type {any} */ (this).showUnitDetailsListener);
    },

    destroy() {
      window.removeEventListener('showUnitDetails', /** @type {any} */ (this).showUnitDetailsListener);
    },

    get unitName() {
      return this.unitDetails ? this.unitDetails.name : '';
    },

    get unitType() {
      return this.unitDetails ? this.unitDetails.type : '';
    },

    get unitLocation() {
      if (!this.unitDetails) return '';
      return (this.unitDetails.lat ?? '') + ', ' + (this.unitDetails.lng ?? '');
    },

    get unitChildrenCount() {
      return this.unitDetails ? this.unitDetails.children_count : '';
    },

    get unitError() {
      return this.unitDetails && this.unitDetails.error ? this.unitDetails.error : '';
    },

    /** @param {any} unitId */
    openUnitDetails(unitId) {
      this.unitId = unitId;
      this.loading = true;
      this.unitDetails = null;

      const dialog = this.$refs.modal;
      if (dialog && !dialog.open) {
        this.$nextTick(() => dialog.showModal());
      }

      this.loadUnitDetails();
    },

    async loadUnitDetails() {
      if (!this.unitId) return;

      try {
        this.unitDetails = await this.$wire.loadUnitDetails(this.unitId);
      } catch {
        // Client-only fallback: a rejected request is not the server's
        // 'Unit not found' contract, so it gets its own copy.
        this.unitDetails = { error: 'خطا در دریافت جزئیات واحد' };
      } finally {
        this.loading = false;
      }
    },
  }));

  Alpine.data('mapDashboard', () => {
    // The Leaflet instance and its layer groups live in closure locals,
    // never on the Alpine data object: Alpine proxies reactive data,
    // which breaks Leaflet's listener bookkeeping (issue #769). The map
    // itself is owned by the shared maps.map component
    // (Alpine.store('map')); this page only attaches its layers to it.
    /** @type {any} */
    let map = null;
    /** @type {Record<string, any>} */
    let layerGroups = {};
    /** @type {any} */
    let moveTimer = null;
    /** @type {any} */
    let diseasesPromise = null;

    // One definition of the region→unit boundary on the client. Mirrors
    // `DiseaseMapService::ZOOM_SWITCH`; `meta.zoom_switch` is authoritative
    // for the payload but this keeps the local branch from guessing.
    const DISEASE_ZOOM_SWITCH = 9;

    return {
      // #2432: disease-first page — the disease layer is on by default, the
      // pre-existing public layers remain as secondary layers.
      activeLayers: ['diseases', 'units'],
      /** @type {Record<string, string>} */
      filters: {
        hardware_type: '',
        ticket_priority: '',
        ticket_status: '',
      },
      stats: { units: 0, hardware: 0, open_tickets: 0 },
      /** @type {string | null} */
      currentBbox: null,
      apiBase: '',
      center: [0, 0],
      zoom: 8,

      // Disease layer (#1246, #2432). `diseaseLevel` is 'region' | 'unit' | null.
      /** @type {any[]} */
      diseases: [],
      /** @type {Record<string, any>} */
      disease: { id: null, from: '', to: '' },
      diseaseError: '',
      /** @type {any[]} */
      diseaseLegend: [],
      /** @type {any[]} */
      diseaseBreaks: [],
      diseaseLevel: null,
      diseaseLoading: false,
      diseaseRequestId: 0,
      diseasesLoading: null,
      // #2432 — heatmap is the default view; choropleth stays selectable.
      diseaseView: 'heatmap',
      diseaseMonthFrom: '',
      diseaseMonthTo: '',
      diseasePeriodText: '',
      scopeUnitId: '',
      diseasePanelOpen: true,
      diseaseLastKey: '',
      /** @type {Record<string, any>} */
      diseaseStats: { cases: 0, population: null, rate: null, suppressed: false },
      diseaseStatsLoading: false,
      diseaseStatsError: '',
      diseaseStatsKey: '',
      diseaseStatsRequestId: 0,
      /** @type {any[]} */
      diseaseTopAreas: [],
      diseaseUnmappedLabel: '',

      init() {
        // Server values arrive on data-* attributes of the
        // x-data element (see the template); read them before
        // the store callback uses center/zoom.
        const ds = this.$el.dataset;
        this.apiBase = ds.apiBase || '';
        const lat = parseFloat(ds.centerLat ?? '');
        const lng = parseFloat(ds.centerLng ?? '');
        const zoom = parseFloat(ds.zoom ?? '');
        if (Number.isFinite(lat) && Number.isFinite(lng)) this.center = [lat, lng];
        if (Number.isFinite(zoom)) this.zoom = zoom;
        this.disease.from = ds.diseaseFrom || '';
        this.disease.to = ds.diseaseTo || '';
        this.diseaseMonthFrom = ds.diseaseMonthFrom || (this.disease.from ? this.disease.from.slice(0, 7) : '');
        this.diseaseMonthTo = ds.diseaseMonthTo || (this.disease.to ? this.disease.to.slice(0, 7) : '');
        this.scopeUnitId = ds.scopeUnitId || '';
        this.diseasePanelOpen = window.innerWidth >= 768;
        this.diseasePeriodText = this.monthRangeText();

        window.Alpine.store('map').onReady((readyMap) => {
          map = readyMap;
          map.setView(this.center, this.zoom);

          layerGroups = {
            units: L.layerGroup().addTo(map),
            hardware: L.layerGroup(),
            tickets: L.layerGroup(),
            // #2432 disease-first: groups are added to the map in init when
            // the disease layer is active; cleared individually on toggle.
            diseaseRegions: L.layerGroup(),
            diseaseUnits: L.layerGroup(),
          };

          // Region below the marker pane (600), units above it, so a
          // unit marker is never buried under a polygon.
          map.createPane('diseaseRegionPane').style.zIndex = 410;
          map.createPane('diseaseUnitPane').style.zIndex = 620;

          ['diseaseRegionPane', 'diseaseUnitPane'].forEach((paneName) => {
            const pane = map.getPane(paneName);
            pane.style.transition = 'opacity 200ms ease';
            pane.style.opacity = '0';
            pane.style.pointerEvents = 'none';
          });

          if (this.activeLayers.includes('diseases')) {
            layerGroups.diseaseRegions.addTo(map);
            layerGroups.diseaseUnits.addTo(map);
          }

          map.on('moveend', () => this.onMapMove());

          // #2432: disease-first init — fetch the catalogue and run the first
          // layer/stats pass without waiting for a delayed move timer.
          this.loadDiseases();
          this.refreshBbox();
          this.loadLayers();
        });
      },

      refreshBbox() {
        if (!map) return;

        const bounds = map.getBounds();
        this.currentBbox = [bounds.getWest(), bounds.getSouth(), bounds.getEast(), bounds.getNorth()].join(',');
      },

      onMapMove() {
        if (!map) return;

        clearTimeout(moveTimer);

        moveTimer = setTimeout(() => {
          this.refreshBbox();
          this.loadLayers();
        }, 300);
      },

      async loadLayers() {
        if (!this.currentBbox) return;
        // #1532: a 401/403 on any cookie-authenticated call is terminal for
        // the page — retrying cannot make Sanctum trust this host. The banner
        // is the only UI; panning must not fire another six doomed requests.
        if (isAuthFailed()) return;

        const bbox = this.currentBbox;
        // Same-origin fetch: the web session cookie authenticates every
        // `/api/gis/*` call (#1399). `Accept: application/json` keeps an
        // unauthenticated response a JSON 401 envelope rather than an
        // HTML login redirect.
        const headers = {
          Accept: 'application/json',
        };

        if (this.activeLayers.includes('units')) {
          this.fetchAndRender(`${this.apiBase}/units?bbox=${bbox}`, layerGroups.units, 'unit', headers);
        }
        if (this.activeLayers.includes('hardware')) {
          let url = `${this.apiBase}/hardware?bbox=${bbox}`;
          if (this.filters.hardware_type) url += `&type=${this.filters.hardware_type}`;
          this.fetchAndRender(url, layerGroups.hardware, 'hardware', headers);
        }
        if (this.activeLayers.includes('tickets')) {
          let url = `${this.apiBase}/tickets?bbox=${bbox}`;
          if (this.filters.ticket_priority) url += `&priority=${this.filters.ticket_priority}`;
          if (this.filters.ticket_status) url += `&status=${this.filters.ticket_status}`;
          this.fetchAndRender(url, layerGroups.tickets, 'ticket', headers);
        }
        // #1246: after the point layers, before the stats refresh. The
        // disease layer decides region/unit from the current zoom.
        if (this.activeLayers.includes('diseases')) {
          this.loadDiseaseLayer();
          this.loadDiseaseStats();
        }

        // Load stats
        this.fetchStats(bbox, headers);
      },

      apiHeaders() {
        // No bearer token: the session cookie is the credential (#1399).
        return {
          Accept: 'application/json',
        };
      },

      async loadDiseases() {
        if (this.diseases.length > 0) return;
        if (isAuthFailed()) return;
        if (diseasesPromise) return diseasesPromise;

        // Promise kept in a closure local: an Alpine-reactive Promise
        // is proxied, and every `await` would walk the proxy.
        diseasesPromise = (async () => {
          try {
            const response = await apiFetch(`${this.apiBase}/diseases`, {
              headers: this.apiHeaders(),
            });
            if (!response.ok) throw new Error(`diseases ${response.status}`);

            const list = await response.json();
            this.diseases = Array.isArray(list) ? list : [];

            if (this.diseases.length === 0) {
              this.diseaseError = 'بیماری فعالی تعریف نشده است.';

              return;
            }

            this.diseaseError = '';

            // Auto-select the first catalogue row: an empty map
            // reads as "nothing to show", the selector stays as the
            // escape hatch.
            if (!this.disease.id) {
              this.disease.id = this.diseases[0].id;
              this.loadDiseaseLayer(true);
              this.loadDiseaseStats(true);
            }
          } catch (/** @type {any} */ error) {
            // #1532: the shared banner owns the auth message; no per-layer
            // copy, and no retry — `loadLayers()` is latched off too.
            if (error instanceof ApiAuthError) return;

            this.diseaseError = 'بارگذاری فهرست بیماری‌ها ناموفق بود.';
          } finally {
            diseasesPromise = null;
          }
        })();

        return diseasesPromise;
      },

      async loadDiseaseLayer(force = false) {
        if (!map || !this.activeLayers.includes('diseases')) return;
        if (!this.disease.id) return;
        if (isAuthFailed()) return;

        const mapZoom = Math.round(map.getZoom());
        const zoomLevel = mapZoom >= DISEASE_ZOOM_SWITCH ? 'unit' : 'region';
        // #2432: choropleth is region-only; selecting it forces a region
        // payload even while the map is zoomed into unit markers.
        const level = this.diseaseView === 'choropleth' ? 'region' : zoomLevel;

        const requestZoom = level === 'region' ? Math.min(mapZoom, DISEASE_ZOOM_SWITCH - 1) : mapZoom;

        const params = new URLSearchParams({
          disease: this.disease.id,
          from: this.disease.from,
          to: this.disease.to,
          zoom: String(requestZoom),
        });

        if (this.scopeUnitId) params.set('unit_id', String(this.scopeUnitId));

        // No `bbox` in region mode on purpose: the quantile must be
        // computed over every visible region, not just the viewport.
        if (level === 'unit' && this.currentBbox) params.set('bbox', this.currentBbox);

        const requestKey = `${params.toString()}|view:${this.diseaseView}`;

        // Avoid duplicate requests for the same effective query (init + the
        // first moveend pass, or a region pan that does not change data).
        if (!force && requestKey === this.diseaseLastKey) return;

        this.diseaseLastKey = requestKey;
        const requestId = ++this.diseaseRequestId;
        this.diseaseLoading = true;

        try {
          const response = await apiFetch(`${this.apiBase}/disease-map?${params}`, {
            headers: this.apiHeaders(),
          });
          if (!response.ok) throw new Error(`disease-map ${response.status}`);

          const data = await response.json();

          // A fast pan can land two responses out of order; only the
          // newest request may touch the layers.
          if (requestId !== this.diseaseRequestId) return;

          if (data.type !== 'FeatureCollection' || !Array.isArray(data.features)) {
            throw new Error('قرارداد لایه بیماری نامعتبر است.');
          }

          // #1245 ships `county`/`province` below the switch and
          // `unit` above it. Anything else means the contract moved;
          // render an error instead of mis-reading a payload.
          if (data.features.length > 0 && !this.featuresMatchLevel(data.features, level)) {
            throw new Error('قرارداد لایه بیماری نامعتبر است.');
          }

          this.diseaseError = '';
          this.applyDiseaseLevel(level, data.features, data.meta || {});
        } catch (/** @type {any} */ error) {
          if (requestId !== this.diseaseRequestId) return;

          // #1532: auth failure is the shared banner's story, not a layer
          // error — it must not also paint `diseaseError`.
          if (error instanceof ApiAuthError) return;

          this.diseaseLastKey = '';
          // Keep the previous level on screen: a failed refresh must
          // not blank the map.
          this.diseaseError = error.message.startsWith('disease-map')
            ? 'بارگذاری لایه بیماری ناموفق بود.'
            : error.message;
        } finally {
          if (requestId === this.diseaseRequestId) this.diseaseLoading = false;
        }
      },

      /**
       * Summary totals from `/api/gis/disease-stats` (#2432). Respects
       * suppression (`cases: null` + `suppressed: true` → «کمتر از ۵»),
       * never converts null to zero, and carries the same org scope filter.
       * @param {boolean} [force]
       */
      async loadDiseaseStats(force = false) {
        if (!this.activeLayers.includes('diseases')) return;
        if (!this.disease.id) return;
        if (isAuthFailed()) return;

        const params = new URLSearchParams({
          disease: this.disease.id,
          from: this.disease.from,
          to: this.disease.to,
        });

        if (this.scopeUnitId) params.set('unit_id', String(this.scopeUnitId));

        const requestKey = params.toString();

        if (!force && requestKey === this.diseaseStatsKey) return;

        this.diseaseStatsKey = requestKey;
        const requestId = ++this.diseaseStatsRequestId;
        this.diseaseStatsLoading = true;
        this.diseaseStatsError = '';

        try {
          const response = await apiFetch(`${this.apiBase}/disease-stats?${params}`, {
            headers: this.apiHeaders(),
          });
          if (!response.ok) throw new Error(`disease-stats ${response.status}`);

          const data = await response.json();

          if (requestId !== this.diseaseStatsRequestId) return;

          if (!data || typeof data !== 'object') {
            throw new Error('قرارداد خلاصه آماری بیماری نامعتبر است.');
          }

          this.diseaseStats = {
            cases: data.cases ?? null,
            population: data.population ?? null,
            rate: data.rate ?? null,
            suppressed: data.suppressed === true,
          };
        } catch (/** @type {any} */ error) {
          if (requestId !== this.diseaseStatsRequestId) return;
          if (error instanceof ApiAuthError) return;

          this.diseaseStatsKey = '';
          this.diseaseStatsError = error.message.startsWith('disease-stats')
            ? 'بارگذاری خلاصه آماری ناموفق بود.'
            : error.message;
        } finally {
          if (requestId === this.diseaseStatsRequestId) this.diseaseStatsLoading = false;
        }
      },

      monthRangeText() {
        if (!this.diseaseMonthFrom || !this.diseaseMonthTo) return '';

        return `بازه: ${this.diseaseMonthFrom} تا ${this.diseaseMonthTo} (ماه کامل جلالی)`;
      },

      toggleDiseasePanel() {
        this.diseasePanelOpen = !this.diseasePanelOpen;
      },

      /** @param {string} view */
      setDiseaseView(view) {
        if (this.diseaseView === view) return;

        this.diseaseView = view;
        this.onDiseaseViewChange();
      },

      diseaseLegendHint() {
        if (this.diseaseLevel === 'unit') return 'شدت رنگ = شدت موارد';

        return 'نرخ در هر ۱۰٬۰۰۰ نفر';
      },

      onDiseaseChange() {
        this.diseaseTopAreas = [];
        this.loadDiseaseLayer(true);
        this.loadDiseaseStats(true);
      },

      onDiseaseViewChange() {
        this.diseaseLastKey = '';
        this.loadDiseaseLayer(true);
      },

      onDiseasePeriodChange() {
        if (!this.diseaseMonthFrom || !this.diseaseMonthTo) return;

        if (this.diseaseMonthFrom > this.diseaseMonthTo) {
          this.diseaseError = 'ماه شروع نباید بعد از ماه پایان باشد.';
          return;
        }

        this.diseaseError = '';
        // The server snaps every bound to its full Jalali month (#2431);
        // day 01 is valid for every month and the response reflects the
        // whole selected months.
        this.disease.from = `${this.diseaseMonthFrom}/01`;
        this.disease.to = `${this.diseaseMonthTo}/01`;
        this.diseasePeriodText = this.monthRangeText();
        this.loadDiseaseLayer(true);
        this.loadDiseaseStats(true);
      },

      onScopeChange() {
        this.diseaseTopAreas = [];
        this.loadDiseaseLayer(true);
        this.loadDiseaseStats(true);
      },

      diseaseStatsCasesLabel() {
        if (this.diseaseStatsLoading) return '…';
        if (this.diseaseStats.suppressed === true || this.diseaseStats.cases == null) return 'کمتر از ۵';

        return this.fa(Number(this.diseaseStats.cases), 0);
      },

      diseaseStatsPopulationLabel() {
        if (this.diseaseStatsLoading) return '…';
        if (this.diseaseStats.population == null) return '—';

        return this.fa(Number(this.diseaseStats.population), 0);
      },

      diseaseStatsRateLabel() {
        if (this.diseaseStatsLoading) return '…';
        if (this.diseaseStats.suppressed === true) return 'کمتر از ۵';
        if (this.diseaseStats.rate == null) return '—';

        return this.fa(Number(this.diseaseStats.rate), 1);
      },

      /**
       * @param {any[]} features
       * @param {any} level
       */
      featuresMatchLevel(features, level) {
        return features.every((feature) => {
          const featureLevel = feature?.properties?.level;

          return level === 'unit' ? featureLevel === 'unit' : featureLevel === 'county' || featureLevel === 'province';
        });
      },

      /**
       * @param {any} level
       * @param {any[]} features
       * @param {Record<string, any>} meta
       */
      applyDiseaseLevel(level, features, meta) {
        const isUnit = level === 'unit';
        const targetGroup = isUnit ? layerGroups.diseaseUnits : layerGroups.diseaseRegions;
        const sourceGroup = isUnit ? layerGroups.diseaseRegions : layerGroups.diseaseUnits;
        const targetPaneName = isUnit ? 'diseaseUnitPane' : 'diseaseRegionPane';
        const sourcePaneName = isUnit ? 'diseaseRegionPane' : 'diseaseUnitPane';

        const levelChanged = this.diseaseLevel !== level;

        targetGroup.clearLayers();
        this.renderDiseaseFeatures(features, level, meta);
        this.diseaseLevel = level;

        if (!map) return;

        const target = map.getPane(targetPaneName);
        const source = map.getPane(sourcePaneName);

        if (!target || !source) return;

        if (!levelChanged) {
          target.style.opacity = '1';
          target.style.pointerEvents = '';

          return;
        }

        // Crossfade between the two panes; the hidden pane must not
        // swallow clicks meant for the visible one.
        const requestId = this.diseaseRequestId;
        source.style.pointerEvents = 'none';
        target.style.opacity = '0';

        requestAnimationFrame(() => {
          target.style.opacity = '1';
          target.style.pointerEvents = '';
          source.style.opacity = '0';

          setTimeout(() => {
            if (this.diseaseRequestId === requestId) sourceGroup.clearLayers();
          }, 220);
        });
      },

      /**
       * @param {any[]} features
       * @param {any} level
       * @param {Record<string, any>} meta
       */
      renderDiseaseFeatures(features, level, meta) {
        this.updateDiseaseSummaryExtras(level, features, meta);

        if (features.length === 0) {
          this.diseaseLegend = [];
          this.diseaseBreaks = [];
          this.diseaseError = 'در این بازه یا محدوده، داده‌ای ثبت نشده است.';

          return;
        }

        if (level === 'unit') {
          this.diseaseBreaks = [];
          this.diseaseLegend = this.buildUnitHeatLegend(features);

          const weights = features.map((feature) => unitHeatWeight(feature?.properties ?? {}));
          let maxWeight = 0;
          for (const weight of weights) {
            if (weight !== null && weight > maxWeight) maxWeight = weight;
          }

          features.forEach((feature, index) => {
            if (feature?.geometry?.type !== 'Point') return;

            const [lng, lat] = feature.geometry.coordinates;
            const latNumber = Number(lat);
            const lngNumber = Number(lng);

            if (!Number.isFinite(latNumber) || !Number.isFinite(lngNumber)) return;

            const props = feature.properties ?? {};
            const weight = weights[index] ?? null;
            const suppressed = props.suppressed === true || props.cases == null;

            let fillColor = DISEASE_NO_DATA_COLOR;
            let radius = 6;
            let fillOpacity = 0.6;
            let dashArray = '';
            let markerClass = 'disease-unit-marker';

            if (suppressed) {
              // Suppressed cells get NO heat weight: neutral grey + «کمتر از ۵».
              fillColor = DISEASE_SUPPRESSED_COLOR;
              radius = 7;
              fillOpacity = 0.85;
              dashArray = '4 3';
            } else if (weight !== null && weight > 0) {
              const ratio = maxWeight > 0 ? weight / maxWeight : 0;
              fillColor = unitHeatFill(weight, maxWeight) ?? DISEASE_NO_DATA_COLOR;
              radius = 8 + 22 * ratio;
              fillOpacity = 0.55 + 0.3 * ratio;
              markerClass = 'disease-unit-marker disease-heat-marker';
            } else if (weight === 0) {
              // Exact zero is not suppressed but carries no heat.
              fillColor = DISEASE_HEAT_ZERO_COLOR;
              radius = 4;
              fillOpacity = 0.7;
            }

            // Every base unit in scope gets a marker, `cases = 0`
            // included (decision 14) — an absent marker would read
            // as "unit does not exist".
            L.circleMarker([latNumber, lngNumber], {
              pane: 'diseaseUnitPane',
              className: markerClass,
              radius,
              color: suppressed ? DISEASE_SUPPRESSED_COLOR : '#ffffff',
              weight: 2,
              opacity: 1,
              dashArray: dashArray || null,
              fillColor,
              fillOpacity,
            })
              .bindPopup(() => this.diseaseUnitPopup(props))
              .addTo(layerGroups.diseaseUnits);
          });

          return;
        }

        // Server-side quantile (decision ه in #1245). The client reads
        // `class` per feature and `breaks` for the legend, so there is
        // one quantile implementation, not two.
        const breaks = Array.isArray(meta.breaks)
          ? meta.breaks
              .map((/** @type {any} */ value) => numericOrNull(value))
              .filter((/** @type {any} */ value) => value !== null)
          : [];

        this.diseaseBreaks = breaks;
        this.diseaseLegend = this.buildDiseaseLegend(breaks, features);
        const isChoropleth = this.diseaseView === 'choropleth';

        /** @type {Array<{ center: any, props: Record<string, any>, cls: number, weight: number }>} */
        const heatMarkers = [];

        const geoLayer = L.geoJSON(
          { type: 'FeatureCollection', features },
          {
            pane: 'diseaseRegionPane',
            style: (/** @type {any} */ feature) => {
              const props = feature.properties ?? {};
              const suppressed = props.suppressed === true;
              const rate = numericOrNull(props.rate);
              const cls = regionHeatClass(props, meta);

              if (isChoropleth) {
                let fillColor = DISEASE_NO_DATA_COLOR;

                if (suppressed) fillColor = DISEASE_SUPPRESSED_COLOR;
                else if (rate !== null) fillColor = diseaseColor(props.class);

                return {
                  color: '#ffffff',
                  weight: 1,
                  opacity: 0.9,
                  fillColor,
                  // Grey polygons stay visible but visibly "unknown"/suppressed.
                  fillOpacity: suppressed ? 0.45 : rate === null ? 0.35 : 0.75,
                  dashArray: suppressed ? '4 3' : null,
                };
              }

              // Heatmap base layer: suppressed/no-data polygons stay neutral;
              // weighted cells are represented by a separate heat circle.
              if (suppressed) {
                return {
                  color: DISEASE_SUPPRESSED_COLOR,
                  weight: 1,
                  opacity: 0.8,
                  fillColor: DISEASE_SUPPRESSED_COLOR,
                  fillOpacity: 0.3,
                  dashArray: '4 3',
                };
              }

              return {
                color: '#ffffff',
                weight: 1,
                opacity: cls !== null ? 0.5 : 0.35,
                fillColor: cls !== null ? DISEASE_HEAT_ZERO_COLOR : DISEASE_NO_DATA_COLOR,
                fillOpacity: cls !== null ? 0 : 0.25,
              };
            },
            onEachFeature: (/** @type {any} */ feature, /** @type {any} */ polygon) => {
              const props = feature.properties ?? {};
              polygon.bindPopup(() => this.diseaseRegionPopup(props));

              if (isChoropleth) return;

              const cls = regionHeatClass(props, meta);
              const weight = regionHeatWeight(props, meta);

              if (cls === null || weight === null) return;

              heatMarkers.push({
                center: polygon.getBounds().getCenter(),
                props,
                cls,
                weight,
              });
            },
          },
        );

        layerGroups.diseaseRegions.addLayer(geoLayer);

        heatMarkers.forEach((entry) => {
          L.circleMarker(entry.center, {
            pane: 'diseaseRegionPane',
            className: 'disease-region-heat-marker',
            radius: 12 + 24 * entry.weight,
            stroke: false,
            fillColor: diseaseColor(entry.cls),
            fillOpacity: 0.3 + 0.45 * entry.weight,
          })
            .bindPopup(() => this.diseaseRegionPopup(entry.props))
            .addTo(layerGroups.diseaseRegions);
        });
      },

      /**
       * Top-density areas (only non-suppressed cells) and unmapped-cases
       * label with `unmapped_suppressed` respected.
       * @param {any} level
       * @param {any[]} features
       * @param {Record<string, any>} meta
       */
      updateDiseaseSummaryExtras(level, features, meta) {
        if (level === 'region') {
          this.diseaseTopAreas = features
            .filter(
              (feature) =>
                feature?.properties &&
                feature.properties.suppressed !== true &&
                numericOrNull(feature.properties.rate) !== null,
            )
            .slice()
            .sort(
              (a, b) =>
                /** @type {number} */ (numericOrNull(b.properties.rate)) -
                /** @type {number} */ (numericOrNull(a.properties.rate)),
            )
            .slice(0, 3)
            .map((feature) => ({
              id: feature.id ?? String(feature.properties.region_id),
              name: feature.properties.name,
              label: `${this.fa(numericOrNull(feature.properties.rate) ?? 0, 1)} در ۱۰٬۰۰۰`,
            }));
        } else {
          this.diseaseTopAreas = features
            .filter(
              (feature) =>
                feature?.properties &&
                feature.properties.suppressed !== true &&
                (numericOrNull(feature.properties.cases) ?? 0) > 0,
            )
            .slice()
            .sort(
              (a, b) =>
                /** @type {number} */ (numericOrNull(b.properties.cases)) -
                /** @type {number} */ (numericOrNull(a.properties.cases)),
            )
            .slice(0, 3)
            .map((feature) => ({
              id: feature.id ?? String(feature.properties.unit_id),
              name: feature.properties.name,
              label: `${this.fa(numericOrNull(feature.properties.cases) ?? 0, 0)} مورد`,
            }));
        }

        if (Object.prototype.hasOwnProperty.call(meta || {}, 'unmapped_cases')) {
          if (meta.unmapped_suppressed === true) {
            this.diseaseUnmappedLabel = 'کمتر از ۵';
          } else if (meta.unmapped_cases == null) {
            this.diseaseUnmappedLabel = '—';
          } else {
            this.diseaseUnmappedLabel = this.fa(Number(meta.unmapped_cases), 0);
          }
        } else {
          this.diseaseUnmappedLabel = '';
        }
      },

      /** @param {any[]} features */
      buildUnitHeatLegend(features) {
        const rows = [];

        if (
          features.some((feature) => {
            const weight = unitHeatWeight(feature?.properties ?? {});

            return weight !== null && weight > 0;
          })
        ) {
          rows.push({
            color: DISEASE_COLORS[DISEASE_COLORS.length - 1],
            label: 'شدت موارد (رنگ پررنگ‌تر = موارد بیشتر)',
          });
        }

        rows.push({ color: DISEASE_HEAT_ZERO_COLOR, label: 'بدون مورد (۰)' });
        rows.push({ color: DISEASE_SUPPRESSED_COLOR, label: 'کمتر از ۵ (سرکوب‌شده)' });

        return rows;
      },

      /**
       * @param {any[]} breaks
       * @param {any[]} features
       */
      buildDiseaseLegend(breaks, features) {
        const rows = [];
        const hasRate = features.some(
          (feature) => feature?.properties?.suppressed !== true && numericOrNull(feature?.properties?.rate) !== null,
        );

        if (hasRate && breaks.length > 0) {
          breaks.forEach((upper, index) => {
            rows.push({
              color: DISEASE_COLORS[Math.min(index, DISEASE_COLORS.length - 1)],
              label: index === 0 ? `≤ ${this.fa(upper, 1)}` : `${this.fa(breaks[index - 1], 1)} – ${this.fa(upper, 1)}`,
            });
          });

          rows.push({
            color: DISEASE_COLORS[Math.min(rows.length, DISEASE_COLORS.length - 1)],
            label: `> ${this.fa(breaks[breaks.length - 1], 1)}`,
          });
        } else {
          rows.push({
            color: DISEASE_NO_DATA_COLOR,
            label: 'نرخ قابل محاسبه نیست (جمعیت ثبت نشده)',
          });
        }

        // #2432: explicit neutral row for suppressed cells on every surface.
        rows.push({ color: DISEASE_SUPPRESSED_COLOR, label: 'کمتر از ۵ (سرکوب‌شده)' });

        return rows.slice(0, DISEASE_COLORS.length + 1);
      },

      /** @param {any} classIndex */
      diseaseColor(classIndex) {
        return diseaseColor(classIndex);
      },

      /** @param {any} value */
      toRate(value) {
        return numericOrNull(value);
      },

      /**
       * @param {any} value
       * @param {number} [digits]
       */
      fa(value, digits = 0) {
        return Number(value).toLocaleString('fa-IR', {
          minimumFractionDigits: digits,
          maximumFractionDigits: digits,
        });
      },

      /** @param {any} value */
      escapeHtml(value) {
        const div = document.createElement('div');
        div.textContent = value ?? '';

        return div.innerHTML;
      },

      /**
       * Small-cell suppressed cells carry `cases: null` + `suppressed: true`
       * (#2430); render them as "less than 5", never as zero.
       *
       * @param {Record<string, any>} props
       */
      diseaseCasesLabel(props) {
        if (props.suppressed === true || props.cases == null) {
          return 'کمتر از ۵';
        }

        return this.fa(Number(props.cases), 0);
      },

      /** @param {Record<string, any>} props */
      diseaseRegionPopup(props) {
        const rate = numericOrNull(props.rate);
        const rateLabel =
          props.suppressed === true ? 'کمتر از ۵' : rate === null ? '—' : this.fa(rate, 1) + ' در ۱۰٬۰۰۰';

        return `
                    <div dir="rtl" class="map-popup">
                        <strong>${this.escapeHtml(props.name)}</strong><br>
                        موارد: ${this.escapeHtml(this.diseaseCasesLabel(props))}<br>
                        جمعیت: ${props.population == null ? '—' : this.fa(Number(props.population), 0)}<br>
                        نرخ: ${this.escapeHtml(rateLabel)}
                    </div>`;
      },

      /** @param {Record<string, any>} props */
      diseaseUnitPopup(props) {
        return `
                    <div dir="rtl" class="map-popup-narrow">
                        <strong>${this.escapeHtml(props.name)}</strong><br>
                        <span class="badge badge-primary badge-sm">${this.escapeHtml(this.diseaseCasesLabel(props))} مورد</span>
                    </div>`;
      },

      /**
       * @param {string} url
       * @param {any} layerGroup
       * @param {string} type
       * @param {Record<string, string>} headers
       */
      async fetchAndRender(url, layerGroup, type, headers) {
        try {
          const response = await apiFetch(url, { headers });

          // #1532: never parse a non-GIS body into `renderGeoJSON` — the
          // `{"message":"Unauthenticated."}` envelope used to clear the layer
          // and make a 401 look like an empty viewport.
          if (!response.ok) throw new Error(`${type} ${response.status}`);

          const data = await response.json();
          this.renderGeoJSON(data, layerGroup, type);
        } catch (e) {
          if (e instanceof ApiAuthError) return;

          console.error(`Failed to load ${type}:`, e);
        }
      },

      /**
       * @param {string} bbox
       * @param {Record<string, string>} headers
       */
      async fetchStats(bbox, headers) {
        try {
          const response = await apiFetch(`${this.apiBase}/stats?bbox=${bbox}`, { headers });
          if (!response.ok) throw new Error(`stats ${response.status}`);

          const data = await response.json();
          this.stats = data;
        } catch (e) {
          if (e instanceof ApiAuthError) return;

          console.error('Failed to load stats:', e);
        }
      },

      /**
       * @param {any} geojson
       * @param {any} layerGroup
       * @param {string} type
       */
      renderGeoJSON(geojson, layerGroup, type) {
        if (!layerGroup) return;
        layerGroup.clearLayers();

        if (!geojson.features || geojson.features.length === 0) return;

        geojson.features.forEach((/** @type {any} */ feature) => {
          if (!feature.geometry) return;

          const props = feature.properties;
          // #1404: a malformed `coordinates` used to reach Leaflet as
          // [undefined, undefined] / [null, null] and throw (Invalid
          // LatLng, or a null-latlng TypeError on addTo), aborting
          // every feature after it in this payload. Skip just that one.
          const coords = Array.isArray(feature.geometry.coordinates) ? feature.geometry.coordinates : [];
          const [lng, lat] = coords;

          if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
            console.warn(`[map-dashboard] skipped ${type} feature with unusable geometry.coordinates`, feature);

            return;
          }

          let marker;
          const iconColor = this.getIconColor(type, props);

          if (type === 'unit' || type === 'hardware') {
            // Perf: one lightweight SVG shape per point instead of a
            // divIcon DOM node + inner div (same look: white ring,
            // filled dot; class kept so the e2e count still works).
            marker = L.circleMarker([lat, lng], {
              className: type === 'unit' ? 'unit-marker' : 'hardware-marker',
              radius: type === 'unit' ? 8 : 6,
              color: '#ffffff',
              weight: 2,
              opacity: 1,
              fillColor: iconColor,
              fillOpacity: 1,
            });
          } else if (type === 'ticket') {
            // Issue #1352: the diamond is a real element — Leaflet
            // 1.9.4 appends an HTMLElement `html` — so its dynamic
            // background is set via CSSOM, not a `style=` string.
            const diamond = document.createElement('div');
            diamond.className = 'map-marker-diamond';
            diamond.style.background = iconColor;
            marker = L.marker([lat, lng], {
              icon: L.divIcon({
                className: 'ticket-marker',
                html: diamond,
                iconSize: [12, 12],
              }),
            });
          }

          if (marker) {
            // Lazy: popup HTML is only built when a point is opened.
            marker.bindPopup(() => this.createPopup(type, props));
            marker.on('click', () => this.onFeatureClick(type, props));
            marker.addTo(layerGroup);
          }
        });
      },

      /**
       * @param {string} type
       * @param {Record<string, any>} props
       */
      getIconColor(type, props) {
        if (type === 'unit') {
          return '#3b82f6';
        } else if (type === 'hardware') {
          return props.shutdown ? '#ef4444' : '#22c55e';
        } else if (type === 'ticket') {
          /** @type {Record<string, string>} */
          const colors = {
            urgent: '#ef4444',
            high: '#f97316',
            normal: '#eab308',
            medium: '#3b82f6',
            low: '#22c55e',
          };
          return colors[props.priority] || '#6b7280';
        }
        return '#6b7280';
      },

      /**
       * @param {string} type
       * @param {Record<string, any>} props
       */
      createPopup(type, props) {
        /** @param {any} str */
        const escapeHtml = (str) => {
          const div = document.createElement('div');
          div.textContent = str ?? '';
          return div.innerHTML;
        };

        if (type === 'unit') {
          return `
                        <div dir="rtl" class="map-popup">
                            <strong>${escapeHtml(props.name)}</strong><br>
                            نوع: ${escapeHtml(this.getUnitTypeLabel(props.unit_type_id))}<br>
                            موقعیت: ${props.lat?.toFixed(6)}, ${props.lng?.toFixed(6)}
                        </div>`;
        } else if (type === 'hardware') {
          return `
                        <div dir="rtl" class="map-popup">
                            <strong>${escapeHtml(props.pc_name)}</strong><br>
                            نوع: ${escapeHtml(props.type || '—')}<br>
                            CPU: ${escapeHtml(props.cpu || '—')}<br>
                            RAM: ${escapeHtml(props.ram || '—')}<br>
                            وضعیت: ${props.shutdown ? 'شات‌داون' : 'فعال'}<br>
                            واحد: ${escapeHtml(props.unit?.name || '—')}<br>
                            شخص: ${escapeHtml(props.person?.name || '—')}
                        </div>`;
        } else if (type === 'ticket') {
          return `
                        <div dir="rtl" class="map-popup">
                            <strong>${escapeHtml(props.title)}</strong><br>
                            کد: ${escapeHtml(props.ticket_code)}<br>
                            اولویت: ${escapeHtml(this.getPriorityLabel(props.priority))}<br>
                            وضعیت: ${escapeHtml(props.status)}<br>
                            واحد: ${escapeHtml(props.unit?.name || '—')}
                        </div>`;
        }
        return '';
      },

      /** @param {any} typeId */
      getUnitTypeLabel(typeId) {
        /** @type {Record<number, string>} */
        const types = {
          1: 'وزارت بهداشت',
          2: 'دانشگاه علوم پزشکی',
          3: 'معاونت بهداشت',
          4: 'شبکه بهداشت',
          5: 'مرکز خدمات جامع سلامت شهری',
          6: 'مرکز خدمات جامع سلامت شهری روستایی',
          7: 'مرکز خدمات جامع سلامت روستایی',
          9: 'خانه بهداشت',
          13: 'مرکز هاری',
          18: 'خانه بهداشت کارگری',
          20: 'خانه های کارگری',
        };
        return types[typeId] || 'نامشخص';
      },

      /** @param {any} priority */
      getPriorityLabel(priority) {
        /** @type {Record<string, string>} */
        const labels = {
          urgent: 'فوری',
          high: 'بالا',
          normal: 'عادی',
          medium: 'متوسط',
          low: 'پایین',
        };
        return labels[priority] || priority;
      },

      /** @param {any} priority */
      getPriorityBadge(priority) {
        /** @type {Record<string, string>} */
        const badges = {
          urgent: 'badge-error',
          high: 'badge-warning',
          normal: 'badge-info',
          medium: 'badge-primary',
          low: 'badge-success',
        };
        return badges[priority] || 'badge-ghost';
      },

      /**
       * @param {string} type
       * @param {Record<string, any>} props
       */
      onFeatureClick(type, props) {
        if (type === 'unit') {
          this.$wire.dispatch('unitSelected', /** @type {any} */ ([props.id]));
        }
      },

      /** @param {string} layer */
      toggleLayer(layer) {
        const isDisease = layer === 'diseases';

        if (this.activeLayers.includes(layer)) {
          this.activeLayers = this.activeLayers.filter((l) => l !== layer);

          if (isDisease) {
            // Two sibling groups, cleared explicitly:
            // `LayerGroup.clearLayers()` is not recursive, and a
            // parent group would only detach its children.
            layerGroups.diseaseRegions?.clearLayers();
            layerGroups.diseaseUnits?.clearLayers();

            if (map) {
              [layerGroups.diseaseRegions, layerGroups.diseaseUnits].forEach((group) => {
                if (group && map.hasLayer(group)) map.removeLayer(group);
              });

              ['diseaseRegionPane', 'diseaseUnitPane'].forEach((paneName) => {
                const pane = map.getPane(paneName);

                if (!pane) return;

                pane.style.opacity = '0';
                pane.style.pointerEvents = 'none';
              });
            }

            this.diseaseLevel = null;
            this.diseaseLegend = [];
            this.diseaseBreaks = [];
            this.diseaseError = '';
            this.diseaseLastKey = '';
            this.diseaseStatsKey = '';
            this.diseaseTopAreas = [];
            this.diseaseUnmappedLabel = '';
            this.diseaseStatsError = '';
            this.diseaseStats = { cases: 0, population: null, rate: null, suppressed: false };
            // Discard any response still in flight: re-enabling the
            // layer must not show the old period's data.
            this.diseaseRequestId += 1;
            this.diseaseStatsRequestId += 1;
          } else {
            layerGroups[layer]?.clearLayers();
            if (map && layerGroups[layer]) {
              map.removeLayer(layerGroups[layer]);
            }
          }
        } else {
          this.activeLayers.push(layer);

          if (isDisease) {
            if (map) {
              layerGroups.diseaseRegions.addTo(map);
              layerGroups.diseaseUnits.addTo(map);
            }

            // Catalogue is fetched once; the map/stats fetch follows it.
            this.diseaseLastKey = '';
            this.diseaseStatsKey = '';
            this.loadDiseases();
            if (this.disease.id) {
              this.loadDiseaseLayer(true);
              this.loadDiseaseStats(true);
            }
          } else if (map && layerGroups[layer] && !map.hasLayer(layerGroups[layer])) {
            layerGroups[layer].addTo(map);
          }

          this.loadLayers();
        }
        this.$wire.dispatch('layerToggled', /** @type {any} */ ([layer]));
      },

      /**
       * @param {string} key
       * @param {any} value
       */
      setFilter(key, value) {
        this.filters[key] = value;
        this.$wire.dispatch('filterChanged', /** @type {any} */ ([this.filters]));
        this.loadLayers();
      },
    };
  });
}
