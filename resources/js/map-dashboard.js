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
  DISEASE_HEAT_ALPHA_FLOOR,
  DISEASE_HEAT_ALPHA_GAMMA,
  DISEASE_HEAT_GRADIENT,
  DISEASE_HEAT_MAX_OPACITY,
  DISEASE_HEAT_ZERO_COLOR,
  DISEASE_NO_DATA_COLOR,
  DISEASE_SUPPRESSED_COLOR,
  MAP_THEME_STORAGE_KEY,
  buildRegionHeatLegendRows,
  buildRegionHeatPoints,
  buildUnitHeatLegendRows,
  buildUnitHeatPoints,
  diseaseColor,
  geometryPolygons,
  heatAlphaForRatio,
  heatBlobRadius,
  heatBlobStrength,
  heatGradientColorAt,
  heatMapThemeConfig,
  heatZoomBucket,
  heatZoomConfig,
  normalizeMapThemeMode,
  numericOrNull,
  parseMapThemeMode,
  regionHeatClass,
  resolveMapTheme,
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
    /** @type {Record<string, any>} */
    let heatSurfaces = {};
    /**
     * Last rendered payload, kept so a zoomend can repaint the smooth heat
     * surface without refetching data.
     * @type {{ level: string, features: any[], meta: Record<string, any>, payloadKey: string } | null}
     */
    let lastHeatPayload = null;
    /** @type {any} */
    let heatRedrawTimer = null;
    /** @type {Map<string, { points: any[] }>} */
    const heatGridCache = new Map();
    /** @type {MutationObserver | null} */
    let themeObserver = null;
    /** @type {MediaQueryList | null} */
    let themeMediaQuery = null;
    /** @type {((event: MediaQueryListEvent) => void) | null} */
    let themeMediaListener = null;
    /**
     * Server-provided default period for the reset action (#2446).
     * @type {{ monthFrom: string, monthTo: string } | null}
     */
    let defaultPeriod = null;

    // One definition of the region→unit boundary on the client. Mirrors
    // `DiseaseMapService::ZOOM_SWITCH`; `meta.zoom_switch` is authoritative
    // for the payload but this keeps the local branch from guessing.
    const DISEASE_ZOOM_SWITCH = 9;

    /**
     * Create the Canvas heat-surface overlay for one disease pane. It sits
     * below Leaflet's SVG renderer (created later when markers/polygons are
     * added), so basemap boundaries and clickable popup targets stay on top.
     * @param {any} leafletMap
     * @param {string} paneName
     * @param {string} level
     */
    function createHeatSurface(leafletMap, paneName, level) {
      const pane = leafletMap.getPane(paneName);
      const canvas = document.createElement('canvas');
      canvas.className = 'disease-heat-surface';
      canvas.dataset.heatLevel = level;
      canvas.dataset.heatPoints = '0';
      canvas.dataset.heatWeightTotal = '0';
      canvas.dataset.heatMaxWeight = '0';
      canvas.dataset.heatGradient = 'warm';
      canvas.dataset.heatGradientStops = DISEASE_HEAT_GRADIENT.map((stop) => stop.color).join(',');
      canvas.setAttribute('aria-hidden', 'true');
      canvas.style.position = 'absolute';
      canvas.style.left = '0';
      canvas.style.top = '0';
      canvas.style.pointerEvents = 'none';
      canvas.style.display = 'block';

      if (pane) pane.appendChild(canvas);

      const field = document.createElement('canvas');

      return { canvas, field, width: 0, height: 0 };
    }

    /**
     * Trace a GeoJSON Polygon/MultiPolygon in container pixels. Used to clip
     * a region heat blob to its own in-scope polygon.
     * @param {CanvasRenderingContext2D} ctx
     * @param {any} geometry
     * @param {any} leafletMap
     */
    function traceGeometryPath(ctx, geometry, leafletMap) {
      const polygons = geometryPolygons(geometry);

      ctx.beginPath();

      for (const rings of polygons) {
        for (const ring of rings) {
          ring.forEach(([lng, lat], index) => {
            const point = leafletMap.latLngToContainerPoint([lat, lng]);

            if (index === 0) ctx.moveTo(point.x, point.y);
            else ctx.lineTo(point.x, point.y);
          });
          ctx.closePath();
        }
      }
    }

    return {
      // #2432/#2433: `/map` is disease-only — no public GIS layers live here.
      activeLayers: ['diseases'],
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
      diseaseEmpty: false,
      // #2446: neutral unit anchors can be hidden without hiding the heat surface.
      diseaseMarkersVisible: true,
      // #2446: map-local theme override (auto follows the app theme; light/dark are manual).
      mapThemeMode: 'auto',
      mapTheme: 'light',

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
        defaultPeriod = {
          monthFrom: this.diseaseMonthFrom,
          monthTo: this.diseaseMonthTo,
        };
        this.diseasePanelOpen = window.innerWidth >= 768;
        this.diseasePeriodText = this.monthRangeText();
        this.initMapTheme();
        const container = document.getElementById('map-container');

        if (container) {
          container.setAttribute('data-markers-visible', 'true');
        }

        window.Alpine.store('map').onReady((readyMap) => {
          map = readyMap;
          map.setView(this.center, this.zoom);

          layerGroups = {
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

          // #2436: continuous heat surface painted on the existing Leaflet
          // map with plain Canvas. Appended before any marker/polygon SVG
          // layer so boundaries and popup targets stay above it.
          heatSurfaces = {
            region: createHeatSurface(map, 'diseaseRegionPane', 'region'),
            unit: createHeatSurface(map, 'diseaseUnitPane', 'unit'),
          };

          if (this.activeLayers.includes('diseases')) {
            layerGroups.diseaseRegions.addTo(map);
            if (this.diseaseMarkersVisible) layerGroups.diseaseUnits.addTo(map);
          }

          map.on('moveend', () => this.onMapMove());
          map.on('zoomend', () => this.scheduleHeatRedraw(120));
          map.on('resize', () => this.scheduleHeatRedraw(0));

          // #2432: disease-first init — fetch the catalogue and run the first
          // layer/stats pass without waiting for a delayed move timer.
          this.loadDiseases();
          this.refreshBbox();
          this.loadLayers();
        });
      },

      /**
       * Read the stored map-only theme mode and start observing app-theme
       * changes. Cleaned up in destroy() (#2446).
       */
      initMapTheme() {
        let stored = null;

        try {
          stored = localStorage.getItem(MAP_THEME_STORAGE_KEY);
        } catch {
          // Private mode / blocked storage falls back to auto.
        }

        this.mapThemeMode = parseMapThemeMode(stored);
        this.applyMapTheme();

        themeObserver = new MutationObserver(() => {
          if (this.mapThemeMode === 'auto') this.applyMapTheme();
        });
        themeObserver.observe(document.documentElement, {
          attributes: true,
          attributeFilter: ['data-theme', 'class'],
        });

        if (typeof window.matchMedia === 'function') {
          themeMediaQuery = window.matchMedia('(prefers-color-scheme: dark)');
          themeMediaListener = () => {
            if (this.mapThemeMode === 'auto') this.applyMapTheme();
          };

          if (typeof themeMediaQuery.addEventListener === 'function') {
            themeMediaQuery.addEventListener('change', themeMediaListener);
          } else if (typeof themeMediaQuery.addListener === 'function') {
            themeMediaQuery.addListener(themeMediaListener);
          }
        }
      },

      /** @returns {string} */
      currentAppTheme() {
        const root = document.documentElement;
        const attr = root.getAttribute('data-theme');

        if (attr) return attr;
        if (root.classList.contains('dark')) return 'dark';

        return '';
      },

      /** Resolve and apply the map-only theme on #map-container (never touches app storage). */
      applyMapTheme() {
        const prefersDark =
          typeof window.matchMedia === 'function' && window.matchMedia('(prefers-color-scheme: dark)').matches;
        const resolved = resolveMapTheme(this.mapThemeMode, this.currentAppTheme(), prefersDark);

        this.mapTheme = resolved;

        // `$el` inside click handlers can be the clicked button, so resolve the
        // map container by id for runtime theme switches too.
        const root = /** @type {HTMLElement | null} */ (document.getElementById('map-container') || this.$el);

        if (!root) return;

        root.setAttribute('data-map-theme', resolved);
        root.setAttribute('data-map-theme-mode', this.mapThemeMode);
      },

      /** @param {'auto' | 'light' | 'dark' | string} mode */
      setMapThemeMode(mode) {
        const normalized = normalizeMapThemeMode(mode);

        this.mapThemeMode = normalized;

        try {
          localStorage.setItem(MAP_THEME_STORAGE_KEY, JSON.stringify(normalized));
        } catch {
          // Private mode / blocked storage must not break the map.
        }

        this.applyMapTheme();
      },

      destroy() {
        clearTimeout(moveTimer);
        moveTimer = null;
        clearTimeout(heatRedrawTimer);
        heatRedrawTimer = null;

        if (themeObserver) {
          themeObserver.disconnect();
          themeObserver = null;
        }

        if (themeMediaQuery && themeMediaListener) {
          if (typeof themeMediaQuery.removeEventListener === 'function') {
            themeMediaQuery.removeEventListener('change', themeMediaListener);
          } else if (typeof themeMediaQuery.removeListener === 'function') {
            themeMediaQuery.removeListener(themeMediaListener);
          }
        }

        themeMediaQuery = null;
        themeMediaListener = null;
        heatGridCache.clear();
        lastHeatPayload = null;
      },

      refreshBbox() {
        if (!map) return;

        const bounds = map.getBounds();
        this.currentBbox = [bounds.getWest(), bounds.getSouth(), bounds.getEast(), bounds.getNorth()].join(',');
      },

      onMapMove() {
        if (!map) return;

        // #2436: repaint from the current payload shortly after the view
        // settles; zoomend also schedules this, both debounced.
        this.scheduleHeatRedraw(120);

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
        // is the only UI; panning must not fire another doomed requests.
        if (isAuthFailed()) return;

        // #2432/#2433: this page only loads the disease layer and its
        // suppression-safe summary; the public GIS layers live elsewhere.
        if (this.activeLayers.includes('diseases')) {
          this.loadDiseaseLayer();
          this.loadDiseaseStats();
        }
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

        // #2436: the server only branches on `zoom >= ZOOM_SWITCH`; sending a
        // constant region zoom removes duplicate requests on sub-threshold
        // zoom changes (e.g. 5 → 6 → 7 → 8 all map to the same query key).
        const requestZoom = level === 'region' ? DISEASE_ZOOM_SWITCH - 1 : mapZoom;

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
        this.diseaseEmpty = false;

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
          this.applyDiseaseLevel(level, data.features, data.meta || {}, requestKey);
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
       * suppression (`cases: null` + `suppressed: true` → hidden summary —
       * primary small cells or a complementary-suppressed total, #2433),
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
        if (this.diseaseLevel === 'unit') {
          return 'شدت نسبی موارد گزارش‌شده — تراکم گزارش‌شده در مرکز واحدها، نه گسترش واقعی بیماری';
        }

        return 'نرخ در هر ۱۰٬۰۰۰ نفر — تراکم گزارش‌شده در مرکز مناطق، نه گسترش واقعی بیماری';
      },

      /**
       * Read a select's current value straight from the DOM. Alpine may run a
       * `@change` handler before an `x-model` directive has flushed its update
       * (#2444), so handlers must not trust stale reactive state alone.
       * @param {string} id
       * @returns {string | null}
       */
      selectValue(id) {
        const element = document.getElementById(id);

        if (!element || !('value' in element)) return null;

        return String(/** @type {HTMLSelectElement} */ (element).value);
      },

      /**
       * Empty disease selection: remove every trace of the previous payload
       * (layer, heat surfaces, legend, extras and stats) instead of leaving a
       * stale map behind. Discards in-flight responses by bumping request ids.
       */
      clearDiseaseLayer() {
        clearTimeout(heatRedrawTimer);
        heatRedrawTimer = null;
        heatGridCache.clear();
        lastHeatPayload = null;

        this.diseaseRequestId += 1;
        this.diseaseStatsRequestId += 1;

        layerGroups.diseaseRegions?.clearLayers();
        layerGroups.diseaseUnits?.clearLayers();

        this.clearHeatSurface('region');
        this.clearHeatSurface('unit');

        this.diseaseLevel = null;
        this.diseaseLegend = [];
        this.diseaseBreaks = [];
        this.diseaseError = '';
        this.diseaseEmpty = false;
        this.diseaseLoading = false;
        this.diseaseLastKey = '';
        this.diseaseTopAreas = [];
        this.diseaseUnmappedLabel = '';
        this.diseaseStatsLoading = false;
        this.diseaseStatsError = '';
        this.diseaseStatsKey = '';
        this.diseaseStats = { cases: 0, population: null, rate: null, suppressed: false };
      },

      onDiseaseChange() {
        const value = this.selectValue('disease-select');

        if (value !== null) {
          this.disease.id = value === '' ? null : Number(value);
        }

        this.diseaseTopAreas = [];

        if (!this.disease.id) {
          this.clearDiseaseLayer();

          return;
        }

        this.loadDiseaseLayer(true);
        this.loadDiseaseStats(true);
      },

      onDiseaseViewChange() {
        this.diseaseLastKey = '';
        this.loadDiseaseLayer(true);
      },

      onDiseasePeriodChange() {
        const fromValue = this.selectValue('disease_month_from');
        const toValue = this.selectValue('disease_month_to');

        if (fromValue !== null) this.diseaseMonthFrom = fromValue;
        if (toValue !== null) this.diseaseMonthTo = toValue;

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
        const value = this.selectValue('disease-scope');

        if (value !== null) this.scopeUnitId = value;

        this.diseaseTopAreas = [];
        this.loadDiseaseLayer(true);
        this.loadDiseaseStats(true);
      },

      /** @returns {string} */
      activeDiseaseLabel() {
        const id = Number(this.disease.id);

        if (!Number.isFinite(id)) return '';

        const match = this.diseases.find((item) => Number(item?.id) === id);

        return match?.name_fa ?? '';
      },

      /** @returns {string} */
      activeScopeLabel() {
        const element = document.getElementById('disease-scope');

        if (!element || !('selectedOptions' in element)) return '';

        const select = /** @type {HTMLSelectElement} */ (element);
        const option = select.selectedOptions?.[0];

        return option ? option.textContent.trim() : '';
      },

      /** Reset every disease filter to the page defaults (#2446). */
      resetDiseaseFilters() {
        const firstDisease = this.diseases.length > 0 ? this.diseases[0].id : null;
        const defaultFrom = defaultPeriod?.monthFrom || this.diseaseMonthFrom;
        const defaultTo = defaultPeriod?.monthTo || this.diseaseMonthTo;
        const diseaseSelect = /** @type {HTMLSelectElement | null} */ (document.getElementById('disease-select'));
        const monthFromSelect = /** @type {HTMLSelectElement | null} */ (document.getElementById('disease_month_from'));
        const monthToSelect = /** @type {HTMLSelectElement | null} */ (document.getElementById('disease_month_to'));
        const scopeSelect = /** @type {HTMLSelectElement | null} */ (document.getElementById('disease-scope'));

        if (diseaseSelect) diseaseSelect.value = firstDisease === null ? '' : String(firstDisease);
        if (monthFromSelect) monthFromSelect.value = defaultFrom;
        if (monthToSelect) monthToSelect.value = defaultTo;
        if (scopeSelect) scopeSelect.value = '';

        this.disease.id = firstDisease === null ? null : Number(firstDisease);
        this.diseaseMonthFrom = defaultFrom;
        this.diseaseMonthTo = defaultTo;

        if (defaultFrom && defaultTo) {
          this.disease.from = `${defaultFrom}/01`;
          this.disease.to = `${defaultTo}/01`;
        }

        this.scopeUnitId = '';
        this.diseaseView = 'heatmap';
        this.diseaseTopAreas = [];
        this.diseaseError = '';
        this.diseaseEmpty = false;
        this.diseasePeriodText = this.monthRangeText();

        if (!this.disease.id) {
          this.clearDiseaseLayer();

          return;
        }

        this.diseaseLastKey = '';
        this.diseaseStatsKey = '';
        this.loadDiseaseLayer(true);
        this.loadDiseaseStats(true);
      },

      /** Toggle the neutral unit anchor markers without touching the heat surface (#2446). */
      toggleDiseaseMarkers() {
        this.setDiseaseMarkersVisible(!this.diseaseMarkersVisible);
      },

      /** @param {boolean} visible */
      setDiseaseMarkersVisible(visible) {
        this.diseaseMarkersVisible = visible;

        const root = document.getElementById('map-container');

        if (root) {
          root.setAttribute('data-markers-visible', visible ? 'true' : 'false');
        }

        if (!map || !layerGroups.diseaseUnits) return;

        if (visible && this.activeLayers.includes('diseases')) {
          layerGroups.diseaseUnits.addTo(map);
        } else if (!visible) {
          map.removeLayer(layerGroups.diseaseUnits);
        }
      },

      /** Retry the layer/stats request after an error (#2446). */
      retryDiseaseLayer() {
        this.diseaseError = '';
        this.diseaseEmpty = false;

        if (!this.disease.id) {
          this.loadDiseases();

          return;
        }

        this.diseaseLastKey = '';
        this.diseaseStatsKey = '';
        this.loadDiseaseLayer(true);
        this.loadDiseaseStats(true);
      },

      diseaseStatsCasesLabel() {
        if (this.diseaseStatsLoading) return '…';
        if (this.diseaseStats.suppressed === true || this.diseaseStats.cases == null) return 'پنهان شده';

        return this.fa(Number(this.diseaseStats.cases), 0);
      },

      diseaseStatsPopulationLabel() {
        if (this.diseaseStatsLoading) return '…';
        if (this.diseaseStats.population == null) return '—';

        return this.fa(Number(this.diseaseStats.population), 0);
      },

      diseaseStatsRateLabel() {
        if (this.diseaseStatsLoading) return '…';
        if (this.diseaseStats.suppressed === true) return 'پنهان شده';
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
       * @param {string} [payloadKey]
       */
      applyDiseaseLevel(level, features, meta, payloadKey = '') {
        const isUnit = level === 'unit';
        const targetGroup = isUnit ? layerGroups.diseaseUnits : layerGroups.diseaseRegions;
        const sourceGroup = isUnit ? layerGroups.diseaseRegions : layerGroups.diseaseUnits;
        const targetPaneName = isUnit ? 'diseaseUnitPane' : 'diseaseRegionPane';
        const sourcePaneName = isUnit ? 'diseaseRegionPane' : 'diseaseUnitPane';

        const levelChanged = this.diseaseLevel !== level;

        targetGroup.clearLayers();
        this.renderDiseaseFeatures(features, level, meta, payloadKey);
        this.diseaseLevel = level;
        // #2446: features can exist while every cell is suppressed/exact zero;
        // show the explicit empty state whenever no cell carries heat weight.
        this.diseaseEmpty =
          level === 'unit'
            ? !features.some((feature) => {
                const weight = unitHeatWeight(feature?.properties ?? {});

                return weight !== null && weight > 0;
              })
            : !features.some((feature) => regionHeatClass(feature?.properties ?? {}, meta) !== null);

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
       * Debounced repaint of the current heat surface after a zoom/pan. The
       * grid/point computation is cached by (payload key, zoom bucket), so
       * repeated zoom and panel toggles do not recompute it (#2436).
       * @param {number} [delay]
       */
      scheduleHeatRedraw(delay = 120) {
        clearTimeout(heatRedrawTimer);

        heatRedrawTimer = setTimeout(() => {
          heatRedrawTimer = null;

          if (!map || !lastHeatPayload) return;

          const payload = lastHeatPayload;

          if (payload.level === 'region' && this.diseaseView === 'choropleth') return;

          if (payload.features.length === 0) {
            this.clearHeatSurface(payload.level);

            return;
          }

          this.renderHeatSurface(payload.level, payload.features, payload.meta, payload.payloadKey);
        }, delay);
      },

      /** @param {string} level */
      clearHeatSurface(level) {
        const surface = heatSurfaces[level];

        if (!surface) return;

        const { canvas } = surface;
        const ctx = canvas.getContext('2d');

        if (ctx) {
          ctx.setTransform(1, 0, 0, 1, 0, 0);
          ctx.clearRect(0, 0, canvas.width, canvas.height);
        }

        canvas.dataset.heatPoints = '0';
        canvas.dataset.heatWeightTotal = '0';
        canvas.dataset.heatMaxWeight = '0';
      },

      /**
       * Paint the continuous heat surface. Region cells are clipped to their
       * own in-scope GeoJSON polygon; unit cells emit a bounded radial blob
       * around valid-weight unit centres only (no extrapolation between
       * units). Suppressed/missing/zero cells never reach this list (#2436).
       * @param {string} level
       * @param {any[]} features
       * @param {Record<string, any>} meta
       * @param {string} payloadKey
       */
      renderHeatSurface(level, features, meta, payloadKey) {
        if (!map) return;

        const surface = heatSurfaces[level];

        if (!surface) return;

        const { canvas, field } = surface;
        const size = map.getSize();
        const width = Math.max(1, Math.round(size.x));
        const height = Math.max(1, Math.round(size.y));

        if (surface.width !== width || surface.height !== height) {
          surface.width = width;
          surface.height = height;
          canvas.width = width;
          canvas.height = height;
          canvas.style.width = `${width}px`;
          canvas.style.height = `${height}px`;
          field.width = width;
          field.height = height;
        }

        L.DomUtil.setPosition(canvas, map.containerPointToLayerPoint([0, 0]));

        const zoom = map.getZoom();
        const bucket = heatZoomBucket(zoom);
        const cacheKey = `${payloadKey}|z${bucket}`;
        let grid = heatGridCache.get(cacheKey);

        if (!grid) {
          const points = level === 'unit' ? buildUnitHeatPoints(features) : buildRegionHeatPoints(features, meta);

          grid = { points };
          heatGridCache.set(cacheKey, grid);

          if (heatGridCache.size > 24) {
            const oldest = heatGridCache.keys().next().value;

            if (oldest !== undefined) heatGridCache.delete(oldest);
          }
        }

        const points = grid.points;
        const config = heatZoomConfig(zoom);
        const fieldCtx = field.getContext('2d');
        const ctx = canvas.getContext('2d');

        if (!fieldCtx || !ctx) return;

        fieldCtx.setTransform(1, 0, 0, 1, 0, 0);
        fieldCtx.globalCompositeOperation = 'source-over';
        fieldCtx.fillStyle = '#000000';
        fieldCtx.fillRect(0, 0, width, height);
        fieldCtx.globalCompositeOperation = 'lighter';

        let drawn = 0;
        let weightTotal = 0;
        let maxWeight = 0;

        for (const point of points) {
          const projected = map.latLngToContainerPoint([point.lat, point.lng]);

          if (!Number.isFinite(projected.x) || !Number.isFinite(projected.y)) continue;

          const radius = heatBlobRadius(point.ratio, zoom);

          if (!(radius > 0)) continue;

          const strength = heatBlobStrength(point.ratio, zoom);

          if (
            projected.x < -radius ||
            projected.x > width + radius ||
            projected.y < -radius ||
            projected.y > height + radius
          ) {
            continue;
          }

          const drawBlob = () => {
            const gradient = fieldCtx.createRadialGradient(
              projected.x,
              projected.y,
              0,
              projected.x,
              projected.y,
              radius,
            );
            gradient.addColorStop(0, `rgba(255, 255, 255, ${strength})`);
            gradient.addColorStop(0.25, `rgba(255, 255, 255, ${strength * 0.74})`);
            gradient.addColorStop(0.55, `rgba(255, 255, 255, ${strength * 0.38})`);
            gradient.addColorStop(0.8, `rgba(255, 255, 255, ${strength * 0.12})`);
            gradient.addColorStop(1, 'rgba(255, 255, 255, 0)');
            fieldCtx.fillStyle = gradient;
            fieldCtx.beginPath();
            fieldCtx.arc(projected.x, projected.y, radius, 0, Math.PI * 2);
            fieldCtx.fill();
          };

          if (level === 'region' && point.geometry) {
            // Never paint outside the cell's own in-scope polygon.
            fieldCtx.save();
            traceGeometryPath(fieldCtx, point.geometry, map);
            fieldCtx.clip('evenodd');
            drawBlob();
            fieldCtx.restore();
          } else {
            drawBlob();
          }

          const weight = Number.isFinite(point.weight) ? point.weight : 0;

          weightTotal += weight;
          if (weight > maxWeight) maxWeight = weight;

          drawn += 1;
        }

        fieldCtx.globalCompositeOperation = 'source-over';

        const fieldData = fieldCtx.getImageData(0, 0, width, height);
        const output = ctx.createImageData(width, height);
        const src = fieldData.data;
        const out = output.data;
        const themeConfig = heatMapThemeConfig(this.mapTheme);
        const opacityCap = Math.min(DISEASE_HEAT_MAX_OPACITY, config.opacity, themeConfig.opacityCap);
        const lut = new Uint8Array(256 * 4);

        for (let value = 0; value < 256; value++) {
          const ratio = value / 255;
          const hex = heatGradientColorAt(ratio).slice(1);
          const offset = value * 4;
          lut[offset] = parseInt(hex.slice(0, 2), 16) || 0;
          lut[offset + 1] = parseInt(hex.slice(2, 4), 16) || 0;
          lut[offset + 2] = parseInt(hex.slice(4, 6), 16) || 0;
          lut[offset + 3] = Math.round(heatAlphaForRatio(ratio, opacityCap) * 255);
        }

        for (let index = 0; index < src.length; index += 4) {
          const lookup = src[index] * 4;
          out[index] = lut[lookup];
          out[index + 1] = lut[lookup + 1];
          out[index + 2] = lut[lookup + 2];
          out[index + 3] = lut[lookup + 3];
        }

        ctx.putImageData(output, 0, 0);

        canvas.dataset.heatPoints = String(drawn);
        canvas.dataset.heatWeightTotal = String(Math.round(weightTotal * 1000) / 1000);
        canvas.dataset.heatMaxWeight = String(Math.round(maxWeight * 1000) / 1000);
        canvas.dataset.heatZoom = String(zoom);
        canvas.dataset.heatZoomBucket = String(bucket);
        canvas.dataset.heatRadius = String(Math.round(config.radius * 100) / 100);
        canvas.dataset.heatIntensity = String(Math.round(config.intensity * 1000) / 1000);
        canvas.dataset.heatOpacity = String(Math.round(config.opacity * 1000) / 1000);
        canvas.dataset.heatMaxOpacity = String(DISEASE_HEAT_MAX_OPACITY);
        canvas.dataset.heatOpacityCap = String(Math.round(opacityCap * 1000) / 1000);
        canvas.dataset.heatClip = level === 'region' ? 'polygons' : 'radial';
        canvas.dataset.heatGradient = themeConfig.gradient;
        canvas.dataset.heatGradientStops = DISEASE_HEAT_GRADIENT.map((stop) => stop.color).join(',');
        canvas.dataset.heatAlphaCurve = `gamma-${DISEASE_HEAT_ALPHA_GAMMA}-floor-${DISEASE_HEAT_ALPHA_FLOOR}`;
        canvas.dataset.heatMapTheme = themeConfig.theme;
      },

      /**
       * @param {any} level
       * @param {any[]} features
       * @param {Record<string, any>} meta
       * @param {string} payloadKey
       */
      renderDiseaseFeatures(features, level, meta, payloadKey = '') {
        this.updateDiseaseSummaryExtras(level, features, meta);

        if (features.length === 0) {
          lastHeatPayload = { level, features: [], meta, payloadKey };
          this.clearHeatSurface(level);
          this.diseaseLegend = [];
          this.diseaseBreaks = [];
          this.diseaseEmpty = true;
          this.diseaseError = 'در این بازه یا محدوده، داده‌ای ثبت نشده است.';

          return;
        }

        this.diseaseEmpty = false;

        if (level === 'unit') {
          this.diseaseBreaks = [];
          this.diseaseLegend = this.buildUnitHeatLegend(features);

          const weights = features.map((feature) => unitHeatWeight(feature?.properties ?? {}));

          features.forEach((feature, index) => {
            if (feature?.geometry?.type !== 'Point') return;

            // #1404: a malformed `coordinates` must be skipped, never coerced
            // (`Number(null) === 0`, and destructuring a string yields chars).
            const coords = Array.isArray(feature.geometry.coordinates) ? feature.geometry.coordinates : [];
            const [lng, lat] = coords;

            if (!Number.isFinite(lat) || !Number.isFinite(lng)) return;

            const props = feature.properties ?? {};
            const weight = weights[index] ?? null;
            const suppressed = props.suppressed === true || props.cases == null;

            let fillColor = DISEASE_NO_DATA_COLOR;
            let radius = 6;
            let fillOpacity = 0.6;
            let dashArray = '';
            let strokeColor = '#ffffff';
            let strokeWeight = 1;
            let markerClass = 'disease-unit-marker';

            if (suppressed) {
              // Suppressed cells get NO heat weight: neutral grey + «کمتر از ۵».
              fillColor = DISEASE_SUPPRESSED_COLOR;
              strokeColor = DISEASE_SUPPRESSED_COLOR;
              strokeWeight = 2;
              radius = 7;
              fillOpacity = 0.85;
              dashArray = '4 3';
              markerClass = 'disease-unit-marker disease-unit-suppressed';
            } else if (weight !== null && weight > 0) {
              // #2436/#2446: weighted cells are painted by the continuous heat
              // surface; keep a small neutral thin-ring anchor for popups and
              // the one-marker-per-base-unit contract (never a competing blue dot).
              fillColor = '#ffffff';
              strokeColor = '#334155';
              strokeWeight = 1.5;
              radius = 4;
              fillOpacity = 0.35;
              markerClass = 'disease-unit-marker disease-heat-anchor';
            } else if (weight === 0) {
              // Exact zero is not suppressed but carries no heat.
              fillColor = DISEASE_HEAT_ZERO_COLOR;
              strokeColor = DISEASE_SUPPRESSED_COLOR;
              radius = 4;
              fillOpacity = 0.75;
              markerClass = 'disease-unit-marker disease-unit-zero';
            }

            // Every base unit in scope gets a marker, `cases = 0`
            // included (decision 14) — an absent marker would read
            // as "unit does not exist".
            L.circleMarker([lat, lng], {
              pane: 'diseaseUnitPane',
              className: markerClass,
              radius,
              color: strokeColor,
              weight: strokeWeight,
              opacity: suppressed ? 1 : 0.9,
              dashArray: dashArray || null,
              fillColor,
              fillOpacity,
            })
              .bindPopup(() => this.diseaseUnitPopup(props))
              .addTo(layerGroups.diseaseUnits);
          });

          lastHeatPayload = { level, features, meta, payloadKey };
          this.renderHeatSurface('unit', features, meta, payloadKey);

          return;
        }

        // Server-side quantile (decision ه in #1245). The client reads
        // `class` per feature and `breaks` for the legend, so there is
        // one quantile implementation, not two.
        /** @type {number[]} */
        const breaks = [];

        if (Array.isArray(meta.breaks)) {
          for (const raw of meta.breaks) {
            const value = numericOrNull(raw);

            if (value !== null) breaks.push(value);
          }
        }

        this.diseaseBreaks = breaks;
        this.diseaseLegend = this.buildDiseaseLegend(breaks, features);
        const isChoropleth = this.diseaseView === 'choropleth';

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
                  className: suppressed
                    ? 'disease-region-shape disease-region-choropleth disease-region-suppressed'
                    : 'disease-region-shape disease-region-choropleth',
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
                  className: 'disease-region-shape disease-region-heatmap disease-region-suppressed',
                  color: DISEASE_SUPPRESSED_COLOR,
                  weight: 1,
                  opacity: 0.8,
                  fillColor: DISEASE_SUPPRESSED_COLOR,
                  fillOpacity: 0.3,
                  dashArray: '4 3',
                };
              }

              return {
                className: 'disease-region-shape disease-region-heatmap',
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
            },
          },
        );

        layerGroups.diseaseRegions.addLayer(geoLayer);

        // #2436: the old per-region circle markers are replaced by the
        // continuous clipped heat surface. Choropleth stays discrete and
        // carries no heat surface.
        lastHeatPayload = { level, features, meta, payloadKey };

        if (isChoropleth) {
          this.clearHeatSurface('region');
        } else {
          this.renderHeatSurface('region', features, meta, payloadKey);
        }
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
        const hasWeighted = features.some((feature) => {
          const weight = unitHeatWeight(feature?.properties ?? {});

          return weight !== null && weight > 0;
        });

        return buildUnitHeatLegendRows(hasWeighted);
      },

      /**
       * Build the region legend from the server's real `meta.breaks` and the
       * same gradient constants as the painted surface (#2436).
       * @param {number[]} breaks
       * @param {any[]} features
       */
      buildDiseaseLegend(breaks, features) {
        const hasRate = features.some(
          (feature) => feature?.properties?.suppressed !== true && numericOrNull(feature?.properties?.rate) !== null,
        );

        return buildRegionHeatLegendRows(
          breaks,
          hasRate,
          (/** @type {number} */ value, /** @type {number} */ digits = 0) => this.fa(value, digits),
        );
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

      /** @param {string} layer */
      toggleLayer(layer) {
        if (layer !== 'diseases') return;

        if (this.activeLayers.includes(layer)) {
          this.activeLayers = this.activeLayers.filter((l) => l !== layer);

          // Two sibling groups, cleared explicitly:
          // `LayerGroup.clearLayers()` is not recursive, and a
          // parent group would only detach its children.
          layerGroups.diseaseRegions?.clearLayers();
          layerGroups.diseaseUnits?.clearLayers();

          // #2436: drop cached heat grids and paint on the hidden layer.
          clearTimeout(heatRedrawTimer);
          heatRedrawTimer = null;
          heatGridCache.clear();
          lastHeatPayload = null;
          this.clearHeatSurface('region');
          this.clearHeatSurface('unit');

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
          this.diseaseEmpty = false;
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
          this.activeLayers.push(layer);

          if (map) {
            layerGroups.diseaseRegions.addTo(map);
            if (this.diseaseMarkersVisible) layerGroups.diseaseUnits.addTo(map);
          }

          // Catalogue is fetched once; the map/stats fetch follows it.
          this.diseaseLastKey = '';
          this.diseaseStatsKey = '';
          this.loadDiseases();
          if (this.disease.id) {
            this.loadDiseaseLayer(true);
            this.loadDiseaseStats(true);
          }

          this.loadLayers();
        }
        this.$wire.dispatch('layerToggled', /** @type {any} */ ([layer]));
      },
    };
  });
}
