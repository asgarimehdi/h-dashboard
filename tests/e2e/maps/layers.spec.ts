import { test, expect, login } from '../shared/fixtures';

/**
 * Plan 010 — GIS Maps
 * Probed DOM facts (Leaflet):
 * - /map (disease-only dashboard, #2432): #map canvas renders
 *   `.leaflet-container`; the disease layer is active by default →
 *   `.disease-unit-marker` circle markers and #disease-controls are visible.
 *   The retired units/hardware/tickets layer toggles and general stats are gone.
 * - /maps/unit, /maps/route, /maps/route2, /maps/county render SVG geometry (polygons/polylines)
 * - /maps/point: `.leaflet-marker-icon` markers (783)
 * - Known gotcha: map must not be half-width — leaflet-container clientWidth > 0 and equal
 *   to #map width (relative container, no Bootstrap `container` wrapper).
 */

test.describe('maps — gis dashboard', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
    await page.goto('/map');
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(2500);
  });

  test('map canvas renders', async ({ page }) => {
    await expect(page.locator('#map')).toBeVisible();
    await expect(page.locator('.leaflet-container').first()).toBeVisible();
  });

  test('disease layer renders markers by default', async ({ page }) => {
    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });
    await expect(page.locator('#disease-layer-toggle')).toHaveClass(/btn-primary/);
    const markers = page.locator('#map svg path.disease-unit-marker');
    await expect(markers.first()).toBeVisible({ timeout: 15000 });
    expect(await markers.count()).toBeGreaterThan(10);
  });

  test('disease layer toggle hides and restores its controls', async ({ page }) => {
    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });
    await expect(
      page.locator('#map-container').getByRole('button', { name: /واحدها|سخت‌افزار|تیکت‌ها/ }),
    ).toHaveCount(0);

    await page.locator('#disease-layer-toggle').click();
    await expect(page.locator('#disease-controls')).toBeHidden();
    await expect(page.locator('#disease-layer-toggle')).not.toHaveClass(/btn-primary/);
    await expect(page.locator('.leaflet-container').first()).toBeVisible();

    await page.locator('#disease-layer-toggle').click();
    await expect(page.locator('#disease-controls')).toBeVisible();
    await expect(page.locator('#disease-layer-toggle')).toHaveClass(/btn-primary/);
    await expect(page.locator('#disease-summary')).toContainText('موارد');
    await expect(page.locator('.leaflet-container').first()).toBeVisible();
  });

  test('map is not half-width', async ({ page }) => {
    const widths = await page.locator('.leaflet-container').evaluateAll((els) =>
      els.map((e) => e.clientWidth),
    );
    for (const w of widths) {
      expect(w).toBeGreaterThan(400);
    }
  });
});

test.describe('maps — ancillary pages', () => {
  const pages = ['/maps/unit', '/maps/route', '/maps/route2', '/maps/county', '/maps/point'];

  for (const path of pages) {
    test(`${path} renders a Leaflet map`, async ({ page }) => {
      await login(page);
      await page.goto(path);
      await page.waitForLoadState('networkidle');
      await page.waitForTimeout(2000);
      await expect(page.locator('.leaflet-container').first()).toBeVisible({ timeout: 10000 });
    });
  }

  test('/maps/point plots many point markers', async ({ page }) => {
    await login(page);
    await page.goto('/maps/point');
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(2500);
    expect(await page.locator('.leaflet-marker-icon').count()).toBeGreaterThan(100);
  });
});

test.describe('maps — issue #769 marker zoom after filter toggle', () => {
  /**
   * The map store must hand out the raw Leaflet instance, never an Alpine
   * reactive proxy. A proxied map breaks Leaflet's strict-identity (===)
   * listener removal in Marker.onRemove, so every clearLayers() leaked the
   * removed markers' zoomanim handlers; on the next zoom they threw
   * (reading '_latLngToNewLayerPoint' of null) and aborted the zoom
   * animation, freezing every marker in place.
   */
  test('filter toggle leaks no zoomanim listeners and markers follow zoom', async ({
    page,
  }) => {
    const errors: string[] = [];
    page.on('pageerror', (e) => errors.push(e.message));

    await login(page);
    await page.goto('/maps/point');
    await page.waitForFunction(
      () => document.querySelectorAll('#map .leaflet-marker-icon').length > 100,
      { timeout: 30000 },
    );

    const isRaw = await page.evaluate(() => {
      const m = (window as any).Alpine.store('map').get();
      return (window as any).Alpine.raw(m) === m;
    });
    expect(isRaw).toBe(true);

    const before = await page.evaluate(() => ({
      markers: document.querySelectorAll('#map .leaflet-marker-icon').length,
      zoomanim: ((window as any).Alpine.store('map').get()._events?.zoomanim || []).length,
    }));

    // #776/#1481: filtering is client-side from the published block, so a
    // toggle must not round-trip. A `POST /livewire/update` here means the
    // marker set went back through the Livewire snapshot.
    const livewireUpdates: string[] = [];
    page.on('request', (req) => {
      if (req.method() === 'POST' && new URL(req.url()).pathname.includes('/livewire/update')) {
        livewireUpdates.push(req.url());
      }
    });

    await page.locator('.controls-panel input[type="checkbox"]').first().check();
    await page.waitForFunction(
      (n) => document.querySelectorAll('#map .leaflet-marker-icon').length !== n,
      before.markers,
      { timeout: 30000 },
    );
    await page.waitForTimeout(1000);

    expect(livewireUpdates, '#776: a filter toggle must re-render locally, never round-trip').toHaveLength(0);

    const after = await page.evaluate(() => {
      const map = (window as any).Alpine.store('map').get();
      const zs: any[] = map._events?.zoomanim || [];
      let zombies = 0;
      for (const h of zs) {
        if (h.ctx && h.ctx._latlng && h.ctx._map === null) zombies++;
      }
      return {
        markers: document.querySelectorAll('#map .leaflet-marker-icon').length,
        zoomanim: zs.length,
        zombies,
      };
    });

    // No orphaned listeners: the count must track the live markers, not grow.
    expect(after.zombies).toBe(0);
    expect(after.zoomanim - after.markers).toBeLessThanOrEqual(
      before.zoomanim - before.markers,
    );

    // Animated zoom must move the markers instead of freezing them. Note:
    // { animate: false } would take the _resetView path which never fires
    // 'zoomanim', so it cannot exercise the orphaned-listener bug — click the
    // real zoom control like a user would.
    const beforeZoom = await page.evaluate(() => {
      const w = window as any;
      const map = w.Alpine.store('map').get();
      const xs = new Map<number, number>();
      map.eachLayer((l: any) => {
        if (l._latlng && l._icon) xs.set(w.L.stamp(l), l._icon.getBoundingClientRect().x);
      });
      return { zoom: map.getZoom(), xs: [...xs.entries()] };
    });

    await page.locator('.leaflet-control-zoom-in').click();
    await page.waitForFunction(
      (z) => (window as any).Alpine.store('map').get().getZoom() !== z,
      beforeZoom.zoom,
      { timeout: 10000 },
    );
    await page.waitForTimeout(1000); // let the CSS zoom transition settle

    const moved = await page.evaluate((entries: [number, number][]) => {
      const w = window as any;
      const map = w.Alpine.store('map').get();
      const prev = new Map<number, number>(entries);
      let movedCount = 0;
      map.eachLayer((l: any) => {
        if (l._latlng && l._icon) {
          const x0 = prev.get(w.L.stamp(l));
          if (x0 !== undefined && Math.abs(x0 - l._icon.getBoundingClientRect().x) > 2) {
            movedCount++;
          }
        }
      });
      return { total: prev.size, movedCount };
    }, beforeZoom.xs);

    expect(moved.total).toBeGreaterThan(50);
    expect(moved.movedCount).toBeGreaterThan(moved.total * 0.9);
    expect(errors.filter((m) => m.includes('_latLngToNewLayerPoint'))).toHaveLength(0);
  });
});

test.describe('maps — issue #1386 layer/filter dispatch + SPA carry', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
    await page.goto('/map');
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(2500);
  });

  test('toggling the disease layer updates the layers query param', async ({ page }) => {
    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });

    await page.locator('#disease-layer-toggle').click();
    await page.waitForFunction(
      () => new URL(window.location.href).searchParams.get('layers') === '',
      { timeout: 10000 },
    );
    expect(new URL(page.url()).searchParams.get('layers')).toBe('');
    await expect(page.locator('#disease-controls')).toBeHidden();

    await page.locator('#disease-layer-toggle').click();
    await page.waitForFunction(
      () => new URL(window.location.href).searchParams.get('layers') === null,
      { timeout: 10000 },
    );
    expect(new URL(page.url()).searchParams.get('layers')).toBeNull();
    await expect(page.locator('#disease-controls')).toBeVisible();
  });

  test('retired public-layer and filter controls are absent on /map', async ({ page }) => {
    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });
    await expect(
      page.locator('#map-container').getByRole('button', { name: /واحدها|سخت‌افزار|تیکت‌ها/ }),
    ).toHaveCount(0);
    await expect(
      page.locator(
        'select[x-model="filters.hardware_type"], select[x-model="filters.ticket_priority"], select[x-model="filters.ticket_status"]',
      ),
    ).toHaveCount(0);
  });

  test('wire:navigate away and back carries the query string', async ({ page }) => {
    await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });
    await page.locator('#disease-layer-toggle').click();
    await page.waitForFunction(
      () => new URL(window.location.href).searchParams.get('layers') === '',
      { timeout: 10000 },
    );
    const toggled = new URL(page.url()).searchParams.get('layers') ?? '';
    expect(toggled).toBe('');

    // The ticket menu is a collapsed <details>; its links are clipped out of
    // the layout tree until the group is open, so click the summary first.
    await page.locator('details > summary:has-text("مدیریت تیکت‌ها")').first().click();
    await page.waitForTimeout(500);
    await page.locator('a:has-text("تیکت جدید")').first().click();
    await page.waitForURL('**/tickets/new**', { timeout: 15000 });

    await page.goto(`/map?layers=${toggled}`);
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(2500);

    expect(new URL(page.url()).searchParams.get('layers')).toBe(toggled);
  });
});