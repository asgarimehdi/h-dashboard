import { execSync } from 'child_process';
import type { Page } from '@playwright/test';
import { test, expect, login, TEST_USER, runId } from '../shared/fixtures';

/**
 * Issue #1920 — stored XSS via unit names in Leaflet popups.
 *
 * Leaflet parses a string passed to `bindPopup` as HTML. Both popup builders
 * interpolated the unit name raw:
 *   - resources/js/map-layers.js      → /maps/point
 *   - resources/js/map-pages.js       → /reports/map-no-boundary
 *
 * This spec creates one unit whose name carries markup, then asserts both
 * pages render the name as literal text: no `<img>`/`<script>` element is
 * created and no handler fires.
 */

const TOKEN = `XSS-${runId}`;
const PAYLOAD = `${TOKEN} <img src=x onerror="window.__xss=1"><script>window.__xss=2</script>`;

let unitId = '';

test.beforeAll(() => {
  const b64 = Buffer.from(PAYLOAD).toString('base64');
  unitId = execSync(`php tests/e2e/create-markup-unit.php ${TEST_USER.nCode} "${b64}" 36.6 48.5`, {
    cwd: process.cwd(),
    encoding: 'utf-8',
  }).trim();
});

test.afterAll(() => {
  if (!unitId) return;
  execSync(`php tests/e2e/create-markup-unit.php --delete ${unitId}`, {
    cwd: process.cwd(),
    encoding: 'utf-8',
  });
});

/**
 * Popup content is a string when bound as HTML (`bindPopup(str)`); a
 * callback-bound popup resolves later, so the string walk cannot see it.
 * `/maps/point` nests markers inside an `L.layerGroup`, so the walk recurses.
 *
 * Callback-bound popups are covered separately below (#2125): /map's
 * map-dashboard binds disease popups as callbacks, and the static PHP guard
 * resolves that builder — this spec proves the same escaping end-to-end in a
 * real Leaflet popup.
 */
function collectPopups(): string[] {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const map = (window as any).Alpine.store('map').get();
  const out: string[] = [];
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const walk = (layer: any): void => {
    const content = layer.getPopup?.()?.getContent?.();
    if (typeof content === 'string') out.push(content);
    layer.eachLayer?.(walk);
  };
  map.eachLayer(walk);

  return out;
}

async function assertEscaped(page: Page, url: string): Promise<void> {
  await login(page);
  await page.goto(url);

  await page.waitForFunction(
    (token) => {
      try {
        // eslint-disable-next-line @typescript-eslint/no-explicit-any
        const map = (window as any).Alpine.store('map').get();
        let found = false;
        // eslint-disable-next-line @typescript-eslint/no-explicit-any
        const walk = (layer: any): void => {
          const content = layer.getPopup?.()?.getContent?.();
          if (typeof content === 'string' && content.includes(token)) found = true;
          layer.eachLayer?.(walk);
        };
        map.eachLayer(walk);

        return found;
      } catch {
        return false;
      }
    },
    TOKEN,
    { timeout: 30000 },
  );

  const contents = await page.evaluate(collectPopups);
  const ours = contents.find((content) => content.includes(TOKEN));
  expect(ours).toBeTruthy();
  expect(ours).toContain('&lt;img');
  expect(ours).not.toContain('<img');
  expect(ours).not.toContain('<script');

  // Open the popup so Leaflet parses the bound string into the DOM.
  await page.evaluate((token) => {
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const map = (window as any).Alpine.store('map').get();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const walk = (layer: any): void => {
      const content = layer.getPopup?.()?.getContent?.();
      if (typeof content === 'string' && content.includes(token)) layer.openPopup();
      layer.eachLayer?.(walk);
    };
    map.eachLayer(walk);
  }, TOKEN);

  const popup = page.locator('.leaflet-popup-content').first();
  await expect(popup).toContainText(PAYLOAD);
  expect(await page.locator('.leaflet-popup-content img, .leaflet-popup-content script').count()).toBe(0);
  expect(await page.evaluate(() => (window as unknown as { __xss?: number }).__xss)).toBeUndefined();
}

const TILE_PNG = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
  'base64',
);

async function stubTiles(page: Page): Promise<void> {
  await page.route(/\/tiles\//, (route) =>
    route.fulfill({ status: 200, contentType: 'image/png', body: TILE_PNG }),
  );
}

async function waitForMap(page: Page): Promise<void> {
  await page.locator('#map').waitFor({ state: 'visible', timeout: 15000 });

  await expect
    .poll(
      () =>
        page.evaluate(() => {
          const w = window as unknown as {
            Alpine?: { store: (name: string) => { get: () => { getContainer(): HTMLElement } | null } };
          };
          const map = w.Alpine?.store('map')?.get() ?? null;
          return !!map && map.getContainer() === document.querySelector('#map');
        }),
      { timeout: 15000, message: 'the store must hand out a map bound to the live #map container' },
    )
    .toBe(true);

  await page.waitForTimeout(750);
}

/**
 * /map's map-dashboard binds disease popups as callbacks
 * (`bindPopup(() => this.diseaseUnitPopup(props))`). The disease map payload
 * is mocked so the marker is deterministic and independent of seeded
 * geography; the callback itself is the code under test.
 */
const CALLBACK_UNIT = {
  type: 'FeatureCollection',
  features: [
    {
      type: 'Feature',
      properties: {
        level: 'unit',
        unit_id: 1,
        name: PAYLOAD,
        cases: 0,
        suppressed: false,
      },
      geometry: { type: 'Point', coordinates: [48.5, 36.6] },
    },
  ],
  meta: {
    level: 'unit',
    zoom_switch: 9,
    classes: 0,
    breaks: [],
    unmapped_cases: 0,
    unmapped_suppressed: false,
  },
};

test('dashboard callback-bound popup escapes unit name', async ({ page }) => {
  await stubTiles(page);
  await login(page);
  await page.route('**/api/gis/diseases', (route) =>
    route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify([{ id: 1, name_fa: 'بیماری آزمایشی' }]),
    }),
  );
  await page.route('**/api/gis/disease-map**', (route) =>
    route.fulfill({ contentType: 'application/json', body: JSON.stringify(CALLBACK_UNIT) }),
  );
  await page.route('**/api/gis/disease-stats**', (route) =>
    route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ cases: 0, population: null, rate: null, suppressed: false }),
    }),
  );

  await page.goto('/map');
  await waitForMap(page);
  await expect(page.locator('#map svg path.disease-unit-marker')).toHaveCount(1, { timeout: 15000 });

  const content = await page.evaluate((token) => {
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const map = (window as any).Alpine.store('map').get();
    let found: string | null = null;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const walk = (layer: any): void => {
      const raw = layer.getPopup?.()?.getContent?.();
      const html = typeof raw === 'function' ? raw() : raw;
      if (typeof html === 'string' && html.includes(token)) found = html;
      layer.eachLayer?.(walk);
    };
    map.eachLayer(walk);

    return found as string | null;
  }, TOKEN);

  expect(content, 'the callback popup must build the unit name').toBeTruthy();
  expect(content).toContain('&lt;img');
  expect(content).not.toContain('<img');
  expect(content).not.toContain('<script');

  await page.evaluate((token) => {
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const map = (window as any).Alpine.store('map').get();
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const walk = (layer: any): void => {
      const raw = layer.getPopup?.()?.getContent?.();
      const html = typeof raw === 'function' ? raw() : raw;
      if (typeof html === 'string' && html.includes(token)) layer.openPopup();
      layer.eachLayer?.(walk);
    };
    map.eachLayer(walk);
  }, TOKEN);

  const popup = page.locator('.leaflet-popup-content').first();
  await expect(popup).toContainText(PAYLOAD);
  expect(await page.locator('.leaflet-popup-content img, .leaflet-popup-content script').count()).toBe(0);
  expect(await page.evaluate(() => (window as unknown as { __xss?: number }).__xss)).toBeUndefined();
});

test('point popup escapes unit name', async ({ page }) => {
  await assertEscaped(page, '/maps/point');
});

test('no-boundary popup escapes unit name', async ({ page }) => {
  await assertEscaped(page, '/reports/map-no-boundary');
});
