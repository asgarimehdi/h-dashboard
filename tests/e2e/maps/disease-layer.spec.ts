import { test, expect, login } from '../shared/fixtures';
import type { Page, Route } from '@playwright/test';

/**
 * Issue #1385 — CSP-safe Livewire build rejected two Alpine directive
 * expressions on the disease layer of /map:
 *
 *   L341  @change="$nextTick(() => loadDiseaseLayer(true))"
 *         → CSP parser: `Unexpected token: PUNCTUATION ")"`
 *   L364  :style="`background:${row.color}`"`
 *         → CSP parser: `Unexpected token: OPERATOR "`"`
 *
 * The fix (Plan 009) drops `$nextTick` (loadDiseaseLayer is plain JS and sets
 * `this.diseaseLoading = true` synchronously) and switches the style binding to
 * an object literal. These two tests are the regression guard: they drive the
 * real disease layer end-to-end on both the direct-load and the wire:navigate
 * paths, so a future regression that re-introduces a template-literal or
 * $nextTick-wrapped expression is caught before it ships.
 *
 * The spec copies `navigateByMenu` and `waitForMap` locally from
 * `spa-navigation.spec.ts` (N3 — no import: those helpers are private to that
 * file's describe scope).
 */

/**
 * Wait for the map container without `networkidle`: Leaflet keeps fetching
 * tiles forever, so that wait always times out on a map page.
 */
async function waitForMap(page: import('@playwright/test').Page) {
  // The map canvas is rendered by the nested `maps.map` Livewire component,
  // not directly by this page — give its render pass a moment before asserting.
  await page.waitForLoadState('load');
  await page.waitForTimeout(2000);
  await page.locator('#map').waitFor({ state: 'visible', timeout: 15000 });
  // Give the store time to hand back a live instance and let layers attach.
  await page.waitForTimeout(1500);
}

/**
 * Navigate via the sidebar so wire:navigate runs (not a full page load).
 *
 * The maps links live inside a MaryUI <x-menu-sub>, which renders as a
 * <details> collapsed unless a child is already active. A collapsed <details>
 * still gives its children a non-empty box in Chromium, so isVisible() alone
 * is not a reliable "is it open" test — and at Playwright's 1280x720 viewport
 * the link can sit below the sidebar's scroll fold. So: open the submenu first
 * when needed, then scroll it into view before clicking.
 */
async function navigateByMenu(page: import('@playwright/test').Page, href: string) {
  const link = page.locator(`a[href="${href}"]`).first();

  // Open the submenu when it is collapsed. The toggle is the <summary> of the
  // same <details> that contains the link.
  const collapsed = await link.evaluate((el: Element) => {
    const details = el.closest('details');
    return !!details && !details.open;
  });
  if (collapsed) {
    await link.locator('xpath=ancestor::details/summary').click({ force: true });
  }

  await link.scrollIntoViewIfNeeded();
  // `waitForURL` resolves before Livewire swaps the DOM and Alpine re-initialises
  // the sidebar submenus. Wait for `livewire:navigated`: clicking a submenu
  // summary in that gap is undone when the new component syncs `show` from
  // `data-show="false"`, leaving the target link hidden.
  const navigated = page.evaluate(
    () =>
      new Promise<void>((resolve) => {
        document.addEventListener('livewire:navigated', () => resolve(), { once: true });
      }),
  );
  await link.click();
  await page.waitForURL(`**${href}`, { timeout: 15000 });
  await navigated;
  // NOTE: we no longer call waitForMap() here — some targets (e.g. /dashboard)
  // have no map. Call waitForMap() explicitly in tests when the destination
  // is a map page.
}

/**
 * Wait for the disease-first controls (#2432 — the layer is on by default)
 * and drive a disease-map request by switching diseases.
 *
 * Returns the id of the disease selected so callers can assert on it.
 */
async function activateDiseaseLayer(page: import('@playwright/test').Page): Promise<number> {
  await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });

  // The catalogue fetches lazily; wait for the selector to gain options.
  // DiseaseSeeder seeds 5 diseases + 1 placeholder = 6, but assert on
  // "more than the placeholder" rather than a fixed count so the spec
  // survives catalogue additions/removals.
  await page.waitForFunction(
    (sel) => {
      const el = document.querySelector(sel) as HTMLSelectElement | null;
      return el != null && el.options.length > 1;
    },
    '#disease-select',
    { timeout: 15000 },
  );

  // Arm the waiter BEFORE changing the disease: `page.waitForResponse` only
  // observes requests that start after it is called.
  const mapRequest = page.waitForResponse(
    (response) => /\/api\/gis\/disease-map/.test(new URL(response.url()).pathname),
    { timeout: 15000 },
  );

  // The catalogue auto-selects the first disease on load, so the default
  // already fired a request. Switch to a second disease to exercise the
  // `@change="loadDiseaseLayer(true)"` directive itself.
  await page.locator('#disease-select').selectOption({ index: 1 });
  await mapRequest;

  return Number(await page.locator('#disease-select').inputValue());
}

/**
 * Zoom out past `DiseaseMapService::ZOOM_SWITCH` (9) so the layer renders in
 * region mode, where `buildDiseaseLegend` populates `#disease-legend`.
 *
 * At the default zoom of 10 the layer is in unit mode and the legend is
 * intentionally empty (600 base-unit markers instead) — asserting on it
 * there would be a false negative.
 */
async function zoomOutToRegion(page: import('@playwright/test').Page) {
  // Zoom out past the region/unit switch so `buildDiseaseLegend` runs.
  await page.evaluate(() => {
    const map = (window as any).Alpine?.store('map')?.get();
    if (map) map.setZoom(8);
  });
  await page.waitForFunction(
    () => {
      const map = (window as any).Alpine?.store('map')?.get();
      return map != null && map.getZoom() < 9;
    },
    undefined,
    { timeout: 15000 },
  );
}

/**
 * Assert the legend swatch rendered with a non-empty background color.
 *
 * The e2e database has no disease_cases seeded, so every region renders at
 * rate=null and the legend collapses to the single no-data row
 * (`DISEASE_NO_DATA_COLOR = '#9ca3af'`). The assertion therefore checks the
 * style is present and non-empty, not a specific hue — a hue assertion would
 * couple the spec to the seeded data.
 */
async function assertLegendSwatch(page: import('@playwright/test').Page) {
  await zoomOutToRegion(page);
  // A zoom change fires `moveend` → `loadDiseaseLayer`, so give the
  // region-mode render a moment before looking for the legend.
  await page.waitForTimeout(1500);

  const swatch = page
    .locator('#disease-legend span')
    .filter({
      has: page.locator('span.inline-block'),
    })
    .first();

  await expect(swatch).toBeVisible({ timeout: 15000 });

  const style = await swatch.locator('span.inline-block').first().getAttribute('style');
  expect(style, 'legend swatch must carry a non-empty background style').toBeTruthy();
  expect(style, 'legend swatch background style must name background').toContain('background');
}

test.describe('maps — disease layer (#1385, #2432)', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
    await page.goto('/map');
    await waitForMap(page);
  });

  test('fresh page.goto(/map) renders the disease-first page with heatmap, month filter and summary', async ({
    page,
  }) => {
    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });
    await expect(page.locator('#disease-view-heatmap')).toHaveClass(/btn-primary/);
    await expect(page.locator('#disease-view-choropleth')).not.toHaveClass(/btn-primary/);
    await expect(page.locator('#disease_month_from')).toBeVisible();
    await expect(page.locator('#disease_month_to')).toBeVisible();
    await expect(page.locator('#disease-scope')).toBeVisible();
    await expect(page.locator('#disease-summary')).toBeVisible();
    await expect(page.locator('#disease-summary')).toContainText('موارد');

    const diseaseId = await activateDiseaseLayer(page);
    expect(diseaseId, 'a disease must be selected after the catalogue loads').toBeGreaterThan(0);

    await assertLegendSwatch(page);
  });

  test('choropleth view is selectable as a region alternative and heatmap returns at unit zoom', async ({ page }) => {
    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });

    // Choropleth always requests a region payload (zoom below the switch).
    const regionRequest = page.waitForResponse(
      (response) => {
        const url = new URL(response.url());
        return url.pathname === '/api/gis/disease-map' && Number(url.searchParams.get('zoom')) < 9;
      },
      { timeout: 15000 },
    );
    await page.locator('#disease-view-choropleth').click();
    await regionRequest;
    await expect(page.locator('#disease-view-choropleth')).toHaveClass(/btn-primary/);
    await expect(page.locator('.disease-region-heat-marker')).toHaveCount(0);

    // Switching back to the default heatmap restores a unit-zoom payload.
    const heatmapRequest = page.waitForResponse(
      (response) => {
        const url = new URL(response.url());
        return url.pathname === '/api/gis/disease-map' && Number(url.searchParams.get('zoom')) >= 9;
      },
      { timeout: 15000 },
    );
    await page.locator('#disease-view-heatmap').click();
    await heatmapRequest;
    await expect(page.locator('#disease-view-heatmap')).toHaveClass(/btn-primary/);
  });

  test('month and organization scope filters reach the API query', async ({ page }) => {
    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });

    // Select an earlier month; the server still snaps it to a full month.
    const monthOptions = await page
      .locator('#disease_month_from option')
      .evaluateAll((options) => options.map((option) => (option as HTMLOptionElement).value));
    const earlierMonth = monthOptions[0];

    const monthRequest = page.waitForResponse(
      (response) => {
        const url = new URL(response.url());
        return url.pathname === '/api/gis/disease-map' && url.searchParams.get('from') === `${earlierMonth}/01`;
      },
      { timeout: 15000 },
    );
    await page.locator('#disease_month_from').selectOption(earlierMonth);
    await monthRequest;

    // Choosing a scope option narrows the request with a validated `unit_id`.
    const scopeOptions = await page
      .locator('#disease-scope option')
      .evaluateAll((options) => options.map((option) => (option as HTMLOptionElement).value));
    if (scopeOptions.length > 1) {
      const chosenUnit = scopeOptions[scopeOptions.length - 1];
      const scopeRequest = page.waitForResponse(
        (response) => {
          const url = new URL(response.url());
          return url.pathname === '/api/gis/disease-map' && url.searchParams.get('unit_id') === chosenUnit;
        },
        { timeout: 15000 },
      );
      await page.locator('#disease-scope').selectOption(chosenUnit);
      await scopeRequest;
    }
  });

  test('mobile viewport keeps the map usable with a collapsible filter panel', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/map');
    await waitForMap(page);

    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });
    await expect(page.locator('#disease-summary')).toBeVisible();
    await expect(page.locator('#disease-filters')).toBeHidden();
    await expect(page.locator('#map')).toBeVisible();

    await page.locator('#disease-panel-toggle').click();
    await expect(page.locator('#disease-filters')).toBeVisible({ timeout: 15000 });
    await expect(page.locator('#disease-select')).toBeVisible();
  });

  test('wire:navigate from the sidebar renders the disease layer', async ({ page }) => {
    await activateDiseaseLayer(page);

    // Leave /map by SPA navigation, then return via the real sidebar link —
    // the path that re-runs the component's Alpine init against a fresh map.
    await navigateByMenu(page, '/dashboard');
    await navigateByMenu(page, '/map');
    await waitForMap(page);

    const diseaseId = await activateDiseaseLayer(page);
    expect(diseaseId, 'a disease must be selected after the toggle').toBeGreaterThan(0);

    await assertLegendSwatch(page);
  });
});

// ---------------------------------------------------------------------------
// Issue #2436 — continuous Canvas heat surface, zoom behaviour, legend sync,
// suppression and loading/empty/error states. Payloads are stubbed so the
// assertions do not depend on disease_cases seeded in the e2e database.
// ---------------------------------------------------------------------------

const TILE_PNG = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
  'base64',
);

const UNIT_META = {
  level: 'unit',
  zoom_switch: 9,
  classes: 0,
  breaks: [],
  unmapped_cases: 0,
  unmapped_suppressed: false,
};

function unitPayloadWithWeights(first: number, second: number) {
  return {
    type: 'FeatureCollection',
    features: [
      {
        type: 'Feature',
        properties: {
          level: 'unit',
          unit_id: 1,
          name: 'واحد الف',
          cases: first,
          suppressed: false,
        },
        geometry: { type: 'Point', coordinates: [48.47, 36.67] },
      },
      {
        type: 'Feature',
        properties: {
          level: 'unit',
          unit_id: 2,
          name: 'واحد سرکوب‌شده',
          cases: null,
          suppressed: true,
        },
        geometry: { type: 'Point', coordinates: [48.48, 36.67] },
      },
      {
        type: 'Feature',
        properties: {
          level: 'unit',
          unit_id: 3,
          name: 'واحد دوم',
          cases: second,
          suppressed: false,
        },
        geometry: { type: 'Point', coordinates: [48.49, 36.67] },
      },
    ],
    meta: UNIT_META,
  };
}

const UNIT_PAYLOAD = {
  type: 'FeatureCollection',
  features: [
    {
      type: 'Feature',
      properties: {
        level: 'unit',
        unit_id: 1,
        name: 'واحد الف',
        cases: 10,
        suppressed: false,
      },
      geometry: { type: 'Point', coordinates: [48.47, 36.67] },
    },
    {
      type: 'Feature',
      properties: {
        level: 'unit',
        unit_id: 2,
        name: 'واحد سرکوب‌شده',
        cases: null,
        suppressed: true,
      },
      geometry: { type: 'Point', coordinates: [48.48, 36.67] },
    },
    {
      type: 'Feature',
      properties: {
        level: 'unit',
        unit_id: 3,
        name: 'واحد صفر',
        cases: 0,
        suppressed: false,
      },
      geometry: { type: 'Point', coordinates: [48.49, 36.67] },
    },
  ],
  meta: UNIT_META,
};

function lPolygon(lng: number, lat: number) {
  return {
    type: 'Polygon',
    coordinates: [
      [
        [lng, lat],
        [lng + 0.2, lat],
        [lng + 0.2, lat + 0.05],
        [lng + 0.05, lat + 0.05],
        [lng + 0.05, lat + 0.2],
        [lng, lat + 0.2],
        [lng, lat],
      ],
    ],
  };
}

function regionPayload(breaks: number[], validCount: number) {
  const features = [
    {
      type: 'Feature',
      properties: {
        level: 'county',
        region_id: 1,
        name: 'منطقه معتبر',
        cases: 12,
        population: 1000,
        rate: 120,
        class: 2,
        suppressed: false,
      },
      geometry: lPolygon(48.35, 36.5),
    },
    {
      type: 'Feature',
      properties: {
        level: 'county',
        region_id: 2,
        name: 'منطقه سرکوب‌شده',
        cases: null,
        population: 1000,
        rate: null,
        class: null,
        suppressed: true,
      },
      geometry: lPolygon(48.6, 36.5),
    },
    {
      type: 'Feature',
      properties: {
        level: 'county',
        region_id: 3,
        name: 'منطقه بدون نرخ',
        cases: null,
        population: null,
        rate: null,
        class: null,
        suppressed: false,
      },
      geometry: lPolygon(48.35, 36.75),
    },
  ];

  if (validCount > 1) {
    features.push({
      type: 'Feature',
      properties: {
        level: 'county',
        region_id: 4,
        name: 'منطقه دوم',
        cases: 30,
        population: 1000,
        rate: 300,
        class: 4,
        suppressed: false,
      },
      geometry: lPolygon(48.6, 36.75),
    });
  }

  return {
    type: 'FeatureCollection',
    features,
    meta: {
      level: 'region',
      zoom_switch: 9,
      classes: 5,
      breaks,
      unmapped_cases: 0,
      unmapped_suppressed: false,
    },
  };
}

async function fulfillJson(route: Route, payload: unknown, status = 200) {
  await route.fulfill({
    status,
    contentType: 'application/json',
    body: JSON.stringify(payload),
  });
}

interface InitialTheme {
  theme: string;
  familyClass: 'light' | 'dark';
}

async function openStubbedMap(
  page: Page,
  mapHandler: (route: Route, url: URL) => Promise<void> | void,
  options: { initialTheme?: InitialTheme; retiredMapTheme?: string } = {},
) {
  await page.route(/\/tiles\//, (route) => route.fulfill({ status: 200, contentType: 'image/png', body: TILE_PNG }));
  await page.route('**/api/gis/diseases', (route) =>
    fulfillJson(route, [
      { id: 1, name_fa: 'بیماری آزمایشی' },
      { id: 2, name_fa: 'بیماری دوم' },
    ]),
  );
  await page.route('**/api/gis/disease-stats**', (route) =>
    fulfillJson(route, { cases: null, population: null, rate: null, suppressed: true }),
  );
  await page.route('**/api/gis/disease-map**', async (route) => mapHandler(route, new URL(route.request().url())));

  await login(page);
  if (options.initialTheme || options.retiredMapTheme !== undefined) {
    await page.evaluate(({ initialTheme, retiredMapTheme }) => {
      if (initialTheme) {
        localStorage.setItem('mary-theme', JSON.stringify(initialTheme.theme));
        localStorage.setItem('mary-class', JSON.stringify(initialTheme.familyClass));
      }
      if (retiredMapTheme !== undefined) {
        localStorage.setItem('disease-map-theme', retiredMapTheme);
      }
    }, options);
  }
  await page.goto('/map');
}

function readMapThemeSurface(page: Page) {
  return page.evaluate(() => {
    const container = document.querySelector('#map-container');
    const panel = document.querySelector('#disease-controls')?.closest('.map-panel');
    const legend = document.querySelector('#disease-legend');
    const layer = document.querySelector('#map-container .leaflet-layer');
    const zoom = document.querySelector('.leaflet-control-zoom-in');
    const marker = document.querySelector(
      '#map-container svg path.disease-heat-anchor, #map-container svg path.disease-unit-marker',
    );
    const heat = document.querySelector('.disease-heat-surface[data-heat-level="unit"]');
    return {
      rootTheme: document.documentElement.getAttribute('data-theme'),
      mapTheme: container?.getAttribute('data-map-theme') ?? null,
      panelBg: panel ? getComputedStyle(panel).backgroundColor : '',
      panelColor: panel ? getComputedStyle(panel).color : '',
      legendBg: legend ? getComputedStyle(legend).backgroundColor : '',
      tileFilter: layer ? getComputedStyle(layer).filter : '',
      controlBg: zoom ? getComputedStyle(zoom).backgroundColor : '',
      controlColor: zoom ? getComputedStyle(zoom).color : '',
      markerFill: marker ? getComputedStyle(marker).fill : '',
      markerStroke: marker ? getComputedStyle(marker).stroke : '',
      heatTheme: heat?.getAttribute('data-heat-map-theme') ?? null,
      heatPoints: Number(heat?.getAttribute('data-heat-points') ?? -1),
    };
  });
}

function readMapState(page: Page) {
  return page.evaluate(() => {
    const map = (window as any).Alpine?.store('map')?.get();
    const center = map.getCenter();
    const heat = document.querySelector('.disease-heat-surface[data-heat-level="unit"]');
    return {
      disease: (document.querySelector('#disease-select') as HTMLSelectElement).value,
      monthFrom: (document.querySelector('#disease_month_from') as HTMLSelectElement).value,
      monthTo: (document.querySelector('#disease_month_to') as HTMLSelectElement).value,
      scope: (document.querySelector('#disease-scope') as HTMLSelectElement).value,
      center: [center.lat, center.lng],
      zoom: map.getZoom(),
      heatPoints: Number(heat?.getAttribute('data-heat-points') ?? -1),
      heatWeightTotal: Number(heat?.getAttribute('data-heat-weight-total') ?? -1),
      heatMaxWeight: Number(heat?.getAttribute('data-heat-max-weight') ?? -1),
    };
  });
}

async function setMapZoom(page: Page, zoom: number) {
  // The maps.map component may create the live instance after the host's
  // first paint; wait for the store (and its onReady consumers) instead of
  // silently dropping setZoom() on a null map.
  await page.waitForFunction(
    (value) => {
      const map = (window as any).Alpine?.store('map')?.get();
      if (!map) return false;
      map.setZoom(value);
      return Math.abs(map.getZoom() - value) < 1e-6;
    },
    zoom,
    { timeout: 15000 },
  );
}

function heatPoints(page: Page, level: 'region' | 'unit') {
  return page.evaluate((targetLevel) => {
    const canvas = document.querySelector(`.disease-heat-surface[data-heat-level="${targetLevel}"]`);
    return Number(canvas?.getAttribute('data-heat-points') ?? -1);
  }, level);
}

function heatSignature(page: Page, level: 'region' | 'unit') {
  return page.evaluate((targetLevel) => {
    const canvas = document.querySelector(`.disease-heat-surface[data-heat-level="${targetLevel}"]`);
    return {
      points: Number(canvas?.getAttribute('data-heat-points') ?? -1),
      weightTotal: Number(canvas?.getAttribute('data-heat-weight-total') ?? -1),
      maxWeight: Number(canvas?.getAttribute('data-heat-max-weight') ?? -1),
    };
  }, level);
}

test.describe('maps — disease continuous heat surface (#2436)', () => {
  test('region heat is clipped and zoom-scaled without duplicate sub-threshold requests', async ({ page }) => {
    let mapRequests = 0;

    await openStubbedMap(page, async (route, url) => {
      mapRequests += 1;
      const zoom = Number(url.searchParams.get('zoom'));
      await fulfillJson(route, zoom < 9 ? regionPayload([1, 2, 3, 4], 1) : UNIT_PAYLOAD);
    });

    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });

    await setMapZoom(page, 8);
    await expect.poll(() => heatPoints(page, 'region'), { timeout: 15000 }).toBe(1);

    const canvas = page.locator('.disease-heat-surface[data-heat-level="region"]');
    await expect(canvas).toHaveAttribute('data-heat-clip', 'polygons');
    await expect(canvas).toHaveAttribute('data-heat-zoom', '8');
    await expect(canvas).toHaveAttribute('data-heat-max-opacity', '0.75');
    await expect(page.locator('#disease-legend')).toContainText('کمتر از ۵');
    await expect(page.locator('#disease-legend-hint')).toContainText('مرکز مناطق');
    await expect(page.locator('#disease-legend-hint')).toContainText('نه گسترش واقعی بیماری');

    await page.waitForTimeout(500);
    const requestsAtRegion = mapRequests;
    const radiusAt8 = Number(await canvas.getAttribute('data-heat-radius'));

    // Still below the region/unit switch: same payload key, no new request,
    // but the smooth zoom config enlarges the blobs.
    await setMapZoom(page, 6);
    await expect(canvas).toHaveAttribute('data-heat-zoom', '6', { timeout: 15000 });
    const radiusAt6 = Number(await canvas.getAttribute('data-heat-radius'));
    expect(radiusAt6).toBeGreaterThan(radiusAt8);

    await page.waitForTimeout(600);
    expect(mapRequests).toBe(requestsAtRegion);
  });

  test('unit heat weights only valid counts and keeps the relative legend meaning', async ({ page }) => {
    await openStubbedMap(page, async (route, url) => {
      const zoom = Number(url.searchParams.get('zoom'));
      await fulfillJson(route, zoom < 9 ? regionPayload([1, 2, 3, 4], 1) : UNIT_PAYLOAD);
    });

    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });
    await expect.poll(() => heatPoints(page, 'unit'), { timeout: 15000 }).toBe(1);

    const canvas = page.locator('.disease-heat-surface[data-heat-level="unit"]');
    await expect(canvas).toHaveAttribute('data-heat-clip', 'radial');
    await expect(page.locator('#map svg path.disease-unit-marker')).toHaveCount(3, {
      timeout: 15000,
    });
    await expect(page.locator('#disease-legend-hint')).toContainText('شدت نسبی');
    await expect(page.locator('#disease-legend-hint')).toContainText('مرکز واحدها');
    await expect(page.locator('#disease-legend-hint')).toContainText('نه گسترش واقعی بیماری');

    const legend = page.locator('#disease-legend');
    await expect(legend).toContainText('شدت نسبی موارد گزارش‌شده');
    await expect(legend).toContainText('بدون مورد');
    await expect(legend).toContainText('کمتر از ۵');

    const style = await legend.locator('span.inline-block').first().getAttribute('style');
    expect(style).toContain('linear-gradient');
  });

  test('changing a filter updates heat points and legend together', async ({ page }) => {
    await openStubbedMap(page, async (route, url) => {
      const zoom = Number(url.searchParams.get('zoom'));
      const disease = url.searchParams.get('disease');

      if (zoom >= 9) {
        await fulfillJson(route, UNIT_PAYLOAD);
        return;
      }

      await fulfillJson(route, disease === '2' ? regionPayload([10, 20, 30, 40], 2) : regionPayload([1, 2, 3, 4], 1));
    });

    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });
    await page.waitForFunction(
      () => (document.querySelector('#disease-select') as HTMLSelectElement | null)?.options.length === 3,
      undefined,
      { timeout: 15000 },
    );

    await setMapZoom(page, 8);
    await expect.poll(() => heatPoints(page, 'region'), { timeout: 15000 }).toBe(1);

    const legend = page.locator('#disease-legend');
    const before = (await legend.innerText()).trim();

    const nextRegionRequest = page.waitForResponse((response) => {
      const url = new URL(response.url());
      return (
        url.pathname === '/api/gis/disease-map' &&
        url.searchParams.get('disease') === '2' &&
        Number(url.searchParams.get('zoom')) < 9
      );
    });
    await page.locator('#disease-select').selectOption('2');
    await nextRegionRequest;

    await expect.poll(() => heatPoints(page, 'region'), { timeout: 15000 }).toBe(2);
    const after = (await legend.innerText()).trim();
    expect(after).not.toBe(before);
    expect(after).toContain('کمتر از ۵');
  });

  test('shows a loading spinner until the disease payload arrives', async ({ page }) => {
    let release = () => {};

    const gate = new Promise<void>((resolve) => {
      release = resolve;
    });

    await openStubbedMap(page, async (route) => {
      await gate;
      await fulfillJson(route, UNIT_PAYLOAD);
    });

    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });
    await expect(page.locator('#disease-loading')).toBeVisible({ timeout: 15000 });

    release();

    await expect(page.locator('#disease-loading')).toBeHidden({ timeout: 15000 });
    await expect.poll(() => heatPoints(page, 'unit'), { timeout: 15000 }).toBe(1);
  });

  test('renders an explicit empty state with no heat points', async ({ page }) => {
    await openStubbedMap(page, (route) =>
      fulfillJson(route, {
        type: 'FeatureCollection',
        features: [],
        meta: UNIT_META,
      }),
    );

    await expect(page.locator('#disease-error')).toContainText('داده‌ای ثبت نشده است', {
      timeout: 15000,
    });
    await expect(page.locator('.disease-heat-surface[data-heat-level="unit"]')).toHaveAttribute(
      'data-heat-points',
      '0',
    );
    await expect(page.locator('#disease-legend')).toBeHidden();
  });

  test('renders an error message when the disease map request fails', async ({ page }) => {
    await openStubbedMap(page, (route) => fulfillJson(route, { message: 'Server Error' }, 500));

    await expect(page.locator('#disease-error')).toContainText('بارگذاری لایه بیماری ناموفق بود.', { timeout: 15000 });
  });
});

// ---------------------------------------------------------------------------
// Issue #2444 — filter handlers must read the DOM value directly, and the
// rendered heat payload must expose a weight signature so tests can prove the
// data actually changed even when the point count stays identical.
// ---------------------------------------------------------------------------

test.describe('maps — disease filter re-render (#2444)', () => {
  test('disease, month, scope and view changes send the new parameter and change heat/legend', async ({ page }) => {
    let unitWeights: [number, number] = [10, 20];

    await openStubbedMap(page, async (route, url) => {
      const zoom = Number(url.searchParams.get('zoom'));

      if (zoom < 9) {
        await fulfillJson(route, regionPayload([10, 20, 30, 40], 2));
        return;
      }

      await fulfillJson(route, unitPayloadWithWeights(unitWeights[0], unitWeights[1]));
    });

    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });
    await page.waitForFunction(
      () => (document.querySelector('#disease-select') as HTMLSelectElement | null)?.options.length === 3,
      undefined,
      { timeout: 15000 },
    );
    await expect.poll(() => heatPoints(page, 'unit'), { timeout: 15000 }).toBe(2);

    const baseline = await heatSignature(page, 'unit');
    expect(baseline).toEqual({ points: 2, weightTotal: 30, maxWeight: 20 });

    // Disease change: same point count, new weights → new request AND signature.
    const diseaseRequest = page.waitForResponse((response) => {
      const url = new URL(response.url());
      return (
        url.pathname === '/api/gis/disease-map' &&
        url.searchParams.get('disease') === '2' &&
        Number(url.searchParams.get('zoom')) >= 9
      );
    });
    unitWeights = [30, 45];
    await page.locator('#disease-select').selectOption('2');
    await diseaseRequest;
    await expect
      .poll(() => heatSignature(page, 'unit'), { timeout: 15000 })
      .toEqual({ points: 2, weightTotal: 75, maxWeight: 45 });

    // Month-from change: request carries the new `from`; signature changes again
    // with the same two heat points.
    const monthOptions = await page
      .locator('#disease_month_from option')
      .evaluateAll((options) => options.map((option) => (option as HTMLOptionElement).value));
    const earlierMonth = monthOptions[0];

    const monthRequest = page.waitForResponse((response) => {
      const url = new URL(response.url());
      return (
        url.pathname === '/api/gis/disease-map' &&
        url.searchParams.get('from') === `${earlierMonth}/01` &&
        Number(url.searchParams.get('zoom')) >= 9
      );
    });
    unitWeights = [15, 33];
    await page.locator('#disease_month_from').selectOption(earlierMonth);
    await monthRequest;
    await expect
      .poll(() => heatSignature(page, 'unit'), { timeout: 15000 })
      .toEqual({ points: 2, weightTotal: 48, maxWeight: 33 });

    // Organization scope change: request carries the new unit_id; signature
    // changes with the same point count.
    const scopeOptions = await page
      .locator('#disease-scope option')
      .evaluateAll((options) => options.map((option) => (option as HTMLOptionElement).value));
    expect(scopeOptions.length).toBeGreaterThan(1);
    const chosenUnit = scopeOptions[scopeOptions.length - 1];

    const scopeRequest = page.waitForResponse((response) => {
      const url = new URL(response.url());
      return (
        url.pathname === '/api/gis/disease-map' &&
        url.searchParams.get('unit_id') === chosenUnit &&
        Number(url.searchParams.get('zoom')) >= 9
      );
    });
    unitWeights = [25, 40];
    await page.locator('#disease-scope').selectOption(chosenUnit);
    await scopeRequest;
    await expect
      .poll(() => heatSignature(page, 'unit'), { timeout: 15000 })
      .toEqual({ points: 2, weightTotal: 65, maxWeight: 40 });

    // View change: choropleth requests the region zoom (<9) and replaces the
    // unit heat legend with the region quantile legend.
    const legendBeforeView = (await page.locator('#disease-legend').innerText()).trim();
    const viewRequest = page.waitForResponse((response) => {
      const url = new URL(response.url());
      return (
        url.pathname === '/api/gis/disease-map' &&
        url.searchParams.get('disease') === '2' &&
        Number(url.searchParams.get('zoom')) < 9
      );
    });
    await page.locator('#disease-view-choropleth').click();
    await viewRequest;
    await expect(page.locator('#disease-view-choropleth')).toHaveClass(/btn-primary/);
    await expect.poll(() => page.locator('#disease-legend').innerText(), { timeout: 15000 }).not.toBe(legendBeforeView);
    await expect(page.locator('#disease-legend')).toContainText('≤');
  });

  test('selecting the empty disease option clears layer, heat, legend, extras and stats without error', async ({
    page,
  }) => {
    await openStubbedMap(page, (route) => fulfillJson(route, unitPayloadWithWeights(10, 20)));

    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });
    await page.waitForFunction(
      () => (document.querySelector('#disease-select') as HTMLSelectElement | null)?.options.length === 3,
      undefined,
      { timeout: 15000 },
    );
    await expect.poll(() => heatPoints(page, 'unit'), { timeout: 15000 }).toBe(2);
    await expect(page.locator('#disease-top-areas')).toBeVisible();
    await expect(page.locator('#disease-legend')).toBeVisible();
    await expect(page.locator('#disease-unmapped')).toBeVisible();
    await expect(page.locator('#map svg path.disease-unit-marker')).toHaveCount(3, { timeout: 15000 });

    await page.locator('#disease-select').selectOption('');

    await expect
      .poll(() => heatSignature(page, 'unit'), { timeout: 15000 })
      .toEqual({ points: 0, weightTotal: 0, maxWeight: 0 });
    await expect(page.locator('#disease-legend')).toBeHidden();
    await expect(page.locator('#disease-top-areas')).toBeHidden();
    await expect(page.locator('#disease-unmapped')).toBeHidden();
    await expect(page.locator('#disease-error')).toBeHidden();
    await expect(page.locator('#disease-stats-cases')).toHaveText('۰');
    await expect(page.locator('#disease-stats-population')).toHaveText('—');
    await expect(page.locator('#disease-stats-rate')).toHaveText('—');
    await expect(page.locator('#map svg path.disease-unit-marker')).toHaveCount(0, { timeout: 15000 });
  });
});

// ---------------------------------------------------------------------------
// Issue #2446/#2450 — warm continuous heat redesign, global app theme
// integration (no map-local theme control/storage), marker toggle, reset
// filters and explicit empty state.
// ---------------------------------------------------------------------------

test.describe('maps — disease heat redesign and global map theme (#2446, #2450)', () => {
  async function waitForCatalogue(page: Page) {
    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });
    await page.waitForFunction(
      () => (document.querySelector('#disease-select') as HTMLSelectElement | null)?.options.length === 3,
      undefined,
      { timeout: 15000 },
    );
  }

  test('map follows the global app theme live without a local key, refetch or state reset', async ({ page }) => {
    await openStubbedMap(
      page,
      async (route, url) => {
        const zoom = Number(url.searchParams.get('zoom'));
        await fulfillJson(route, zoom < 9 ? regionPayload([1, 2, 3, 4], 1) : UNIT_PAYLOAD);
      },
      { initialTheme: { theme: 'fantasy', familyClass: 'light' }, retiredMapTheme: '"dark"' },
    );
    await waitForCatalogue(page);
    await expect.poll(() => heatPoints(page, 'unit'), { timeout: 15000 }).toBe(1);
    // Let Leaflet's initial moveend debounce and first paint settle so a late
    // startup request is not attributed to the theme switch below.
    await page.waitForLoadState('networkidle');

    const container = page.locator('#map-container');
    await expect(container).toHaveAttribute('data-map-theme', 'light');
    expect(await container.getAttribute('data-map-theme-mode')).toBeNull();
    await expect(page.locator('#map-theme-auto, #map-theme-light, #map-theme-dark')).toHaveCount(0);
    await expect(page.locator('#disease-controls')).not.toContainText('تم نقشه');

    // #2452: /map carries the shared header control, not a map-local toggle.
    const themeToggle = page.locator('input.theme-controller');
    await expect(themeToggle).toHaveCount(1);
    await expect(page.locator('button[title="راهنما"]')).toHaveCount(1);

    // The retired map-only preference is removed on init and never recreated.
    expect(await page.evaluate(() => localStorage.getItem('disease-map-theme'))).toBeNull();
    expect(await page.evaluate(() => localStorage.getItem('mary-theme'))).toBe('"fantasy"');

    const initial = await readMapThemeSurface(page);
    expect(initial.rootTheme).toBe('fantasy');
    expect(initial.mapTheme).toBe('light');
    expect(initial.heatTheme).toBe('light');
    expect(initial.tileFilter).not.toContain('invert');
    expect(initial.panelBg).not.toBe('');
    expect(initial.legendBg).not.toBe('');
    expect(initial.controlBg).not.toBe('');
    expect(initial.markerFill).not.toBe('');

    const stateBefore = await readMapState(page);

    const requestsDuringSwitch = { map: 0, stats: 0 };
    const onRequest = (request: import('@playwright/test').Request) => {
      const path = new URL(request.url()).pathname;
      if (path === '/api/gis/disease-map') requestsDuringSwitch.map += 1;
      if (path === '/api/gis/disease-stats') requestsDuringSwitch.stats += 1;
    };
    page.on('request', onRequest);

    // Runtime global theme change through the real shared header toggle:
    // every map surface follows, the heat canvas redraws its metadata from
    // the same payload and no API request is fired.
    await themeToggle.click({ force: true });
    await expect(container).toHaveAttribute('data-map-theme', 'dark');
    await expect(page.locator('.disease-heat-surface[data-heat-level="unit"]')).toHaveAttribute(
      'data-heat-map-theme',
      'dark',
    );

    const dark = await readMapThemeSurface(page);
    expect(dark.rootTheme).toBe('dark');
    expect(dark.mapTheme).toBe('dark');
    expect(dark.heatTheme).toBe('dark');
    expect(dark.panelBg).not.toBe(initial.panelBg);
    expect(dark.panelColor).not.toBe(initial.panelColor);
    expect(dark.legendBg).not.toBe(initial.legendBg);
    expect(dark.tileFilter).toContain('invert');
    expect(dark.controlBg).not.toBe(initial.controlBg);
    expect(dark.controlColor).not.toBe(initial.controlColor);
    expect(dark.markerFill).not.toBe(initial.markerFill);
    expect(dark.markerStroke).not.toBe(initial.markerStroke);
    expect(dark.heatPoints).toBe(initial.heatPoints);
    expect(await page.evaluate(() => localStorage.getItem('disease-map-theme'))).toBeNull();
    expect(await page.evaluate(() => localStorage.getItem('mary-theme'))).toBe('"dark"');

    await page.waitForTimeout(400);
    expect(requestsDuringSwitch).toEqual({ map: 0, stats: 0 });
    expect(await readMapState(page)).toEqual(stateBefore);

    // Back to light through the same header toggle: follows again, still
    // without touching map state or refetching.
    await themeToggle.click({ force: true });
    await expect(container).toHaveAttribute('data-map-theme', 'light');
    await expect(page.locator('.disease-heat-surface[data-heat-level="unit"]')).toHaveAttribute(
      'data-heat-map-theme',
      'light',
    );

    const lightAgain = await readMapThemeSurface(page);
    expect(lightAgain.rootTheme).toBe('fantasy');
    expect(lightAgain.panelBg).toBe(initial.panelBg);
    expect(lightAgain.panelColor).toBe(initial.panelColor);
    expect(lightAgain.legendBg).toBe(initial.legendBg);
    expect(lightAgain.tileFilter).not.toContain('invert');
    expect(lightAgain.controlBg).toBe(initial.controlBg);
    expect(lightAgain.markerFill).toBe(initial.markerFill);
    expect(lightAgain.heatPoints).toBe(1);

    await page.waitForTimeout(400);
    expect(requestsDuringSwitch).toEqual({ map: 0, stats: 0 });
    expect(await readMapState(page)).toEqual(stateBefore);
    expect(await page.evaluate(() => localStorage.getItem('disease-map-theme'))).toBeNull();
    page.off('request', onRequest);
  });

  test('direct load follows a pre-existing dark global theme from the first paint without a wrong-theme flash', async ({
    page,
  }) => {
    await page.addInitScript(() => {
      const history: (string | null)[] = [];
      (window as unknown as { __mapThemeHistory: (string | null)[] }).__mapThemeHistory = history;
      const observer = new MutationObserver((mutations) => {
        for (const mutation of mutations) {
          if (mutation.type !== 'attributes' || mutation.attributeName !== 'data-map-theme') continue;
          const target = mutation.target as Element;
          if (target.id === 'map-container') {
            history.push(target.getAttribute('data-map-theme'));
          }
        }
      });
      observer.observe(document, { subtree: true, attributes: true, attributeFilter: ['data-map-theme'] });
    });

    await openStubbedMap(
      page,
      async (route, url) => {
        const zoom = Number(url.searchParams.get('zoom'));
        await fulfillJson(route, zoom < 9 ? regionPayload([1, 2, 3, 4], 1) : UNIT_PAYLOAD);
      },
      { initialTheme: { theme: 'dark', familyClass: 'dark' }, retiredMapTheme: '"light"' },
    );
    await waitForCatalogue(page);
    await expect.poll(() => heatPoints(page, 'unit'), { timeout: 15000 }).toBe(1);

    const container = page.locator('#map-container');
    await expect(container).toHaveAttribute('data-map-theme', 'dark');
    await expect(page.locator('#map-theme-auto, #map-theme-light, #map-theme-dark')).toHaveCount(0);
    expect(await container.getAttribute('data-map-theme-mode')).toBeNull();
    expect(await page.evaluate(() => localStorage.getItem('disease-map-theme'))).toBeNull();

    await expect
      .poll(() =>
        page.evaluate(() => (window as unknown as { __mapThemeHistory: (string | null)[] }).__mapThemeHistory),
      )
      .toContain('dark');
    const history = await page.evaluate(
      () => (window as unknown as { __mapThemeHistory: (string | null)[] }).__mapThemeHistory,
    );
    expect(history).not.toContain('light');
    expect(history.every((value) => value === 'dark')).toBe(true);

    const initial = await readMapThemeSurface(page);
    expect(initial.rootTheme).toBe('dark');
    expect(initial.mapTheme).toBe('dark');
    expect(initial.heatTheme).toBe('dark');
    expect(initial.tileFilter).toContain('invert');
    expect(initial.panelBg).not.toBe('rgba(255, 255, 255, 0.94)');
    expect(initial.controlBg).not.toBe('rgb(255, 255, 255)');
  });

  test('warm heat canvas dataset and legend gradient bar labels are exposed', async ({ page }) => {
    await openStubbedMap(page, async (route, url) => {
      const zoom = Number(url.searchParams.get('zoom'));
      await fulfillJson(route, zoom < 9 ? regionPayload([1, 2, 3, 4], 1) : UNIT_PAYLOAD);
    });
    await waitForCatalogue(page);
    await expect.poll(() => heatPoints(page, 'unit'), { timeout: 15000 }).toBe(1);

    const canvas = page.locator('.disease-heat-surface[data-heat-level="unit"]');
    await expect(canvas).toHaveAttribute('data-heat-gradient', 'warm');
    await expect(canvas).toHaveAttribute('data-heat-gradient-stops', '#ffffb2,#fecc5c,#fd8d3c,#f03b20,#bd0026,#6a0dad');
    await expect(canvas).toHaveAttribute('data-heat-alpha-curve', 'gamma-0.6-floor-0.12');
    await expect(canvas).toHaveAttribute('data-heat-max-opacity', '0.75');

    const legend = page.locator('#disease-legend');
    await expect(legend).toBeVisible({ timeout: 15000 });
    await expect(legend).toContainText('کم');
    await expect(legend).toContainText('متوسط');
    await expect(legend).toContainText('زیاد');
    await expect(legend).toContainText('بسیار زیاد');
    await expect(legend).toContainText('کمتر از ۵');
    await expect(legend).toContainText('بدون مورد');

    const barStyle = await legend.locator('span.inline-block').first().getAttribute('style');
    expect(barStyle).toContain('linear-gradient');
    expect(barStyle).toContain('to left');
    expect(barStyle).toContain('rgb(255, 255, 178)');
    expect(barStyle).toContain('rgb(106, 13, 173)');
  });

  test('marker toggle hides and shows unit anchors without removing heat', async ({ page }) => {
    await openStubbedMap(page, (route) => fulfillJson(route, UNIT_PAYLOAD));
    await waitForCatalogue(page);
    await expect.poll(() => heatPoints(page, 'unit'), { timeout: 15000 }).toBe(1);
    await expect(page.locator('#map svg path.disease-unit-marker')).toHaveCount(3, { timeout: 15000 });
    await expect(page.locator('#disease-markers-toggle')).toHaveAttribute('aria-pressed', 'true');

    const canvas = page.locator('.disease-heat-surface[data-heat-level="unit"]');
    await page.locator('#disease-markers-toggle').click();
    await expect(page.locator('#map svg path.disease-unit-marker')).toHaveCount(0, { timeout: 15000 });
    await expect(page.locator('#disease-markers-toggle')).toHaveAttribute('aria-pressed', 'false');
    await expect(page.locator('#map-container')).toHaveAttribute('data-markers-visible', 'false');
    await expect.poll(() => heatPoints(page, 'unit')).toBe(1);
    await expect(canvas).toBeVisible();

    await page.locator('#disease-markers-toggle').click();
    await expect(page.locator('#map svg path.disease-unit-marker')).toHaveCount(3, { timeout: 15000 });
    await expect(page.locator('#disease-markers-toggle')).toHaveAttribute('aria-pressed', 'true');
    await expect.poll(() => heatPoints(page, 'unit')).toBe(1);
  });

  test('reset clears disease, month, scope and view changes back to defaults', async ({ page }) => {
    await openStubbedMap(page, async (route, url) => {
      const zoom = Number(url.searchParams.get('zoom'));
      await fulfillJson(route, zoom < 9 ? regionPayload([10, 20, 30, 40], 2) : unitPayloadWithWeights(10, 20));
    });
    await waitForCatalogue(page);
    await expect.poll(() => heatPoints(page, 'unit'), { timeout: 15000 }).toBe(2);

    const defaults = await page.evaluate(() => ({
      disease: (document.querySelector('#disease-select') as HTMLSelectElement).value,
      monthFrom: (document.querySelector('#disease_month_from') as HTMLSelectElement).value,
      monthTo: (document.querySelector('#disease_month_to') as HTMLSelectElement).value,
      scope: (document.querySelector('#disease-scope') as HTMLSelectElement).value,
    }));
    expect(defaults.disease).toBe('1');
    expect(defaults.scope).toBe('');

    const monthOptions = await page
      .locator('#disease_month_from option')
      .evaluateAll((options) => options.map((option) => (option as HTMLOptionElement).value));
    const changedMonth = monthOptions.find((value) => value !== defaults.monthFrom) ?? monthOptions[0];

    const diseaseRequest = page.waitForResponse((response) => {
      const url = new URL(response.url());
      return url.pathname === '/api/gis/disease-map' && url.searchParams.get('disease') === '2';
    });
    await page.locator('#disease-select').selectOption('2');
    await diseaseRequest;

    const monthRequest = page.waitForResponse((response) => {
      const url = new URL(response.url());
      return url.pathname === '/api/gis/disease-map' && url.searchParams.get('from') === `${changedMonth}/01`;
    });
    await page.locator('#disease_month_from').selectOption(changedMonth);
    await monthRequest;

    const scopeOptions = await page
      .locator('#disease-scope option')
      .evaluateAll((options) => options.map((option) => (option as HTMLOptionElement).value));
    const changedScope = scopeOptions[scopeOptions.length - 1];
    const scopeRequest = page.waitForResponse((response) => {
      const url = new URL(response.url());
      return url.pathname === '/api/gis/disease-map' && url.searchParams.get('unit_id') === changedScope;
    });
    await page.locator('#disease-scope').selectOption(changedScope);
    await scopeRequest;

    const viewRequest = page.waitForResponse((response) => {
      const url = new URL(response.url());
      return url.pathname === '/api/gis/disease-map' && Number(url.searchParams.get('zoom')) < 9;
    });
    await page.locator('#disease-view-choropleth').click();
    await viewRequest;
    await expect(page.locator('#disease-view-choropleth')).toHaveClass(/btn-primary/);

    const resetRequest = page.waitForResponse((response) => {
      const url = new URL(response.url());
      return (
        url.pathname === '/api/gis/disease-map' &&
        url.searchParams.get('disease') === defaults.disease &&
        url.searchParams.get('from') === `${defaults.monthFrom}/01` &&
        !url.searchParams.has('unit_id') &&
        Number(url.searchParams.get('zoom')) >= 9
      );
    });
    await page.locator('#disease-reset-filters').click();
    await resetRequest;

    await expect(page.locator('#disease-view-heatmap')).toHaveClass(/btn-primary/);
    await expect(page.locator('#disease-select')).toHaveValue(defaults.disease);
    await expect(page.locator('#disease_month_from')).toHaveValue(defaults.monthFrom);
    await expect(page.locator('#disease_month_to')).toHaveValue(defaults.monthTo);
    await expect(page.locator('#disease-scope')).toHaveValue('');
    await expect
      .poll(() => heatSignature(page, 'unit'), { timeout: 15000 })
      .toEqual({
        points: 2,
        weightTotal: 30,
        maxWeight: 20,
      });
  });

  test('empty payload shows the explicit empty state with zero heat points', async ({ page }) => {
    await openStubbedMap(page, (route) =>
      fulfillJson(route, {
        type: 'FeatureCollection',
        features: [],
        meta: UNIT_META,
      }),
    );
    await waitForCatalogue(page);

    const empty = page.locator('#disease-empty');
    await expect(empty).toBeVisible({ timeout: 15000 });
    await expect(empty).toContainText('داده‌ای برای نمایش وجود ندارد');
    await expect(page.locator('#disease-error')).toContainText('داده‌ای ثبت نشده است');
    await expect.poll(() => heatPoints(page, 'unit')).toBe(0);
    await expect(page.locator('#disease-legend')).toBeHidden();
  });

  test('payload with only suppressed or zero cells shows the empty state without heat blobs', async ({ page }) => {
    await openStubbedMap(page, (route) =>
      fulfillJson(route, {
        type: 'FeatureCollection',
        features: [
          {
            type: 'Feature',
            properties: { level: 'unit', unit_id: 2, name: 'واحد سرکوب‌شده', cases: null, suppressed: true },
            geometry: { type: 'Point', coordinates: [48.48, 36.67] },
          },
          {
            type: 'Feature',
            properties: { level: 'unit', unit_id: 3, name: 'واحد صفر', cases: 0, suppressed: false },
            geometry: { type: 'Point', coordinates: [48.49, 36.67] },
          },
        ],
        meta: UNIT_META,
      }),
    );
    await waitForCatalogue(page);

    await expect(page.locator('#disease-empty')).toBeVisible({ timeout: 15000 });
    await expect.poll(() => heatPoints(page, 'unit')).toBe(0);
    // The neutral anchors still render, but carry no heat weight.
    await expect(page.locator('#map svg path.disease-unit-marker')).toHaveCount(2, { timeout: 15000 });
  });
});
