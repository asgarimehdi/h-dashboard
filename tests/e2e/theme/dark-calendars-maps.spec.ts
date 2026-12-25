import { test, expect, login } from '../shared/fixtures';
import { installThemeHelpers, setTheme, VIEWPORT } from './theme-helpers';

/**
 * #2393 — calendars and maps must follow the app's light/dark theme, and a
 * runtime theme switch must apply without a reload.
 *
 * Covers the two root causes:
 *  - FullCalendar v7 classic palette keys off `colorScheme`/`data-color-scheme`,
 *    which todo-calendar.js never set or synced;
 *  - Leaflet/Leaflet.Draw/Routing and JalaliDatepicker style themselves with
 *    light-only colors, while the map pages relied on dead `.dark` selectors
 *    (Livewire v4 scopes component <style> under `[wire:name=…]`). The fix is
 *    centralized in app.css and reads daisyUI tokens, so it follows the theme.
 *
 * The tile server is not required: every assertion reads computed styles/DOM.
 */

test.use({ viewport: VIEWPORT });

async function storeLightTheme(page: import('@playwright/test').Page): Promise<void> {
  await page.evaluate(() => {
    localStorage.setItem('mary-theme', JSON.stringify('fantasy'));
    localStorage.setItem('mary-class', JSON.stringify('light'));
  });
  await page.reload();
  await page.waitForLoadState('networkidle');
}

async function storeDarkTheme(page: import('@playwright/test').Page): Promise<void> {
  await page.evaluate(() => {
    localStorage.setItem('mary-theme', JSON.stringify('dark'));
    localStorage.setItem('mary-class', JSON.stringify('dark'));
  });
  await page.reload();
  await page.waitForLoadState('networkidle');
}

async function computed(page: import('@playwright/test').Page, selector: string, property: string) {
  return page
    .locator(selector)
    .first()
    .evaluate((el, prop) => {
      const style = getComputedStyle(el);
      return prop.startsWith('--')
        ? style.getPropertyValue(prop).trim()
        : (style as unknown as Record<string, string>)[prop];
    }, property);
}

test.describe('calendar theme', () => {
  test('todo calendar follows dark, light, and runtime toggle', async ({ page }) => {
    await installThemeHelpers(page);
    await login(page);

    await page.goto('/todo');
    await page.waitForLoadState('networkidle');
    await storeDarkTheme(page);
    await page.waitForFunction(() => !!(window as unknown as Record<string, unknown>).calendarInstance);

    const calendar = page.locator('#calendar');
    await expect(calendar).toHaveAttribute('data-color-scheme', 'dark');

    const dark = {
      attr: await calendar.getAttribute('data-color-scheme'),
      bg: await computed(page, '#calendar', '--fc-classic-background'),
      fg: await computed(page, '#calendar', '--fc-classic-foreground'),
      buttonBg: await computed(page, '#calendar button', 'backgroundColor'),
    };
    expect(dark.bg).not.toBe('#ffffff');

    // Runtime switch: the header toggle goes dark -> light pole without reload.
    await page.locator('input.theme-controller').first().click({ force: true });
    await expect.poll(() => page.evaluate(() => document.documentElement.getAttribute('class'))).not.toContain('dark');
    await expect(calendar).toHaveAttribute('data-color-scheme', 'light');

    const light = {
      bg: await computed(page, '#calendar', '--fc-classic-background'),
      fg: await computed(page, '#calendar', '--fc-classic-foreground'),
      buttonBg: await computed(page, '#calendar button', 'backgroundColor'),
    };
    expect(light.bg).not.toBe(dark.bg);
    expect(light.fg).not.toBe(dark.fg);
    // v7 keeps its brand button palette in both schemes; the gate is the
    // neutral surface/foreground switch plus readable button text.
    expect(light.buttonBg).toBe(dark.buttonBg);

    // Toggle back to the dark pole: the live instance syncs again.
    await page.locator('input.theme-controller').first().click({ force: true });
    await expect.poll(() => page.evaluate(() => document.documentElement.getAttribute('class'))).toContain('dark');
    await expect(calendar).toHaveAttribute('data-color-scheme', 'dark');
  });

  test('jalali datepicker uses theme tokens in light and dark', async ({ page }) => {
    await installThemeHelpers(page);
    await login(page);

    await page.goto('/todo');
    await page.waitForLoadState('networkidle');
    await storeLightTheme(page);

    await page.getByRole('button', { name: 'تسک جدید' }).click();
    await page.locator('input[data-jdp]').first().click();
    await expect(page.locator('jdp-container')).toBeVisible();

    const lightBg = await computed(page, 'jdp-container', 'backgroundColor');
    const lightColor = await computed(page, 'jdp-container .jdp-day', 'color');

    // Switch the active theme while the picker is open: CSS tokens update it
    // live without reopening (same attribute mutation the app's toggle does).
    await setTheme(page, 'dark');

    const darkBg = await computed(page, 'jdp-container', 'backgroundColor');
    const darkColor = await computed(page, 'jdp-container .jdp-day', 'color');

    expect(darkBg).not.toBe(lightBg);
    expect(darkColor).not.toBe(lightColor);
    expect(darkBg).not.toBe('rgb(255, 255, 255)');
  });
});

test.describe('fresh OS-dark visit (empty storage)', () => {
  test('boots calendar dark and /map dark without a stored theme', async ({ browser }) => {
    const context = await browser.newContext({ colorScheme: 'dark', viewport: VIEWPORT });
    const page = await context.newPage();

    await login(page);

    await page.goto('/todo');
    await page.waitForLoadState('networkidle');
    await page.waitForFunction(() => !!(window as unknown as Record<string, unknown>).calendarInstance);
    await expect(page.locator('#calendar')).toHaveAttribute('data-color-scheme', 'dark');

    // /map renders the shared header theme toggle. With empty storage it still
    // boots dark from the `prefers-color-scheme: dark` fallback, and the map
    // follows that global theme with no independent selector or storage key.
    await page.goto('/map');
    await page.waitForSelector('.leaflet-container');
    await expect(page.locator('input.theme-controller')).toHaveCount(1);
    await expect(page.locator('#map-container')).toHaveAttribute('data-map-theme', 'dark');
    await expect(page.locator('#map-theme-auto')).toHaveCount(0);
    expect(await page.evaluate(() => localStorage.getItem('disease-map-theme'))).toBeNull();
    const map = await page.evaluate(() => {
      const layer = document.querySelector('.leaflet-layer');
      const zoom = document.querySelector('.leaflet-control-zoom-in');
      const container = document.querySelector('.leaflet-container');
      return {
        layerFilter: layer ? getComputedStyle(layer).filter : null,
        zoomBg: zoom ? getComputedStyle(zoom).backgroundColor : null,
        containerBg: container ? getComputedStyle(container).backgroundColor : null,
      };
    });
    expect(map.layerFilter).toContain('invert');
    expect(map.zoomBg).not.toBe('rgb(255, 255, 255)');
    expect(map.containerBg).not.toBe('rgb(255, 255, 255)');

    await context.close();
  });
});

test.describe('map theme', () => {
  test('county map controls and tiles follow light, dark, and runtime toggle', async ({ page }) => {
    await installThemeHelpers(page);
    await login(page);

    await page.goto('/maps/county');
    await page.waitForSelector('.leaflet-container');
    await storeLightTheme(page);
    await page.waitForSelector('.leaflet-container');

    const light = {
      containerBg: await computed(page, '.leaflet-container', 'backgroundColor'),
      zoomBg: await computed(page, '.leaflet-control-zoom-in', 'backgroundColor'),
      zoomColor: await computed(page, '.leaflet-control-zoom-in', 'color'),
      zoomFilter: await computed(page, '.leaflet-control-zoom-in', 'filter'),
      attribBg: await computed(page, '.leaflet-control-attribution', 'backgroundColor'),
      layerFilter: await computed(page, '.leaflet-layer', 'filter'),
    };
    expect(light.zoomFilter).toBe('none');
    expect(light.layerFilter).toBe('none');

    // Runtime switch light -> dark through the real header toggle.
    await page.locator('input.theme-controller').first().click({ force: true });
    await expect.poll(() => page.evaluate(() => document.documentElement.getAttribute('class'))).toContain('dark');

    const dark = {
      containerBg: await computed(page, '.leaflet-container', 'backgroundColor'),
      zoomBg: await computed(page, '.leaflet-control-zoom-in', 'backgroundColor'),
      zoomColor: await computed(page, '.leaflet-control-zoom-in', 'color'),
      zoomFilter: await computed(page, '.leaflet-control-zoom-in', 'filter'),
      attribBg: await computed(page, '.leaflet-control-attribution', 'backgroundColor'),
      layerFilter: await computed(page, '.leaflet-layer', 'filter'),
    };

    expect(dark.containerBg).not.toBe(light.containerBg);
    expect(dark.zoomBg).not.toBe(light.zoomBg);
    expect(dark.attribBg).not.toBe(light.attribBg);
    expect(dark.zoomColor).not.toBe(light.zoomColor);
    // Controls are token-coloured, not inverted; only the raster tiles invert.
    expect(dark.zoomFilter).toBe('none');
    expect(dark.layerFilter).toContain('invert');
  });

  test('point filter panel and popup are readable in dark', async ({ page }) => {
    await installThemeHelpers(page);
    await login(page);

    await page.goto('/maps/point');
    await page.waitForSelector('.controls-panel');
    await storeDarkTheme(page);
    await page.waitForSelector('.controls-panel');
    await page.waitForTimeout(800);

    await expect(page.locator('.controls-panel')).toBeVisible();
    expect(await computed(page, '.controls-panel', 'filter')).toBe('none');
    const panelBg = await computed(page, '.controls-panel', 'backgroundColor');
    expect(panelBg).not.toBe('rgba(255, 255, 255, 0.6)');
    expect(panelBg).not.toBe('rgb(255, 255, 255)');

    const marker = page.locator('.leaflet-interactive').first();
    if (await marker.count()) {
      await marker.click({ force: true });
      const wrapper = page.locator('.leaflet-popup-content-wrapper').first();
      if (await wrapper.count()) {
        const popupBg = await wrapper.evaluate((el) => getComputedStyle(el).backgroundColor);
        const popupColor = await wrapper.evaluate((el) => getComputedStyle(el).color);
        expect(popupBg).not.toBe('rgb(255, 255, 255)');
        expect(popupColor).not.toBe('rgb(0, 0, 0)');
      }
    }
  });
});
