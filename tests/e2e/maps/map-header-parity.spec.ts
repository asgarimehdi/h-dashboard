import { test, expect, login } from '../shared/fixtures';
import type { Page } from '@playwright/test';

/**
 * #2452 — `/map` must render the SAME shared application page header as the
 * other authenticated pages: same position, style, spacing, responsive
 * behaviour and actions (help, notifications bell and the global light/dark
 * theme toggle). The map must stay below that header and its toolbar/filters
 * must remain usable, with no map-local theme selector or storage key.
 */

const HELP_BUTTON = 'button[title="راهنما"]';
const THEME_TOGGLE = 'input.theme-controller';
const BELL_BUTTON = 'button[aria-label^="اعلان‌ها"]';

interface HeaderFacts {
  rootClasses: string;
  rootMarginBottom: string;
  topOffset: number | null;
  left: number;
  width: number;
  actionsClasses: string | null;
  actionsGap: string | null;
  hasSeparator: boolean;
  hasProgress: boolean;
  titleText: string;
  titleFontSize: string | null;
  titleFontWeight: string | null;
  helpButtons: number;
  themeToggles: number;
  bellButtons: number;
  toggleInHeader: boolean;
  bellInHeader: boolean;
  bottom: number;
}

async function readHeaderFacts(page: Page): Promise<HeaderFacts | null> {
  return page.evaluate(
    ({ helpSelector, toggleSelector, bellSelector }) => {
      const help = document.querySelector<HTMLElement>(helpSelector);
      const root = help?.closest<HTMLElement>('.mb-10') ?? null;
      if (!help || !root) return null;

      const content = document.querySelector<HTMLElement>('#main-content');
      const actions = help.parentElement;
      const rootRect = root.getBoundingClientRect();
      const contentRect = content?.getBoundingClientRect();
      const rootStyle = getComputedStyle(root);
      const actionsStyle = actions ? getComputedStyle(actions) : null;
      const title = root.querySelector<HTMLElement>('.text-2xl span') ?? root.querySelector<HTMLElement>('.text-2xl');
      const titleStyle = title ? getComputedStyle(title) : null;
      const toggleLabel = root.querySelector(toggleSelector)?.closest('label');
      const bell = root.querySelector<HTMLElement>(bellSelector);
      const toggleRect = toggleLabel?.getBoundingClientRect();
      const bellRect = bell?.getBoundingClientRect();

      return {
        rootClasses: root.className,
        rootMarginBottom: rootStyle.marginBottom,
        topOffset: contentRect ? Math.round(rootRect.top - contentRect.top) : null,
        left: Math.round(rootRect.left),
        width: Math.round(rootRect.width),
        actionsClasses: actions?.className ?? null,
        actionsGap: actionsStyle?.gap ?? null,
        hasSeparator: root.querySelector('hr') !== null,
        hasProgress: root.querySelector('progress.progress') !== null,
        titleText: title?.textContent?.trim() ?? '',
        titleFontSize: titleStyle?.fontSize ?? null,
        titleFontWeight: titleStyle?.fontWeight ?? null,
        helpButtons: document.querySelectorAll(helpSelector).length,
        themeToggles: document.querySelectorAll(toggleSelector).length,
        bellButtons: document.querySelectorAll(bellSelector).length,
        toggleInHeader:
          root.querySelectorAll(toggleSelector).length === 1 &&
          toggleRect !== undefined &&
          toggleRect.width > 0 &&
          toggleRect.height > 0,
        bellInHeader: bell !== null && bellRect !== undefined && bellRect.width > 0 && bellRect.height > 0,
        bottom: Math.round(rootRect.bottom),
      };
    },
    { helpSelector: HELP_BUTTON, toggleSelector: THEME_TOGGLE, bellSelector: BELL_BUTTON },
  );
}

function readThemeState(page: Page) {
  return page.evaluate(() => ({
    theme: document.documentElement.getAttribute('data-theme'),
    familyClass: document.documentElement.getAttribute('class'),
    mapTheme: document.querySelector('#map-container')?.getAttribute('data-map-theme') ?? null,
  }));
}

async function expectHeaderOnMap(page: Page) {
  await page.locator('#map').waitFor({ state: 'visible', timeout: 15000 });
  await page.locator(HELP_BUTTON).first().waitFor({ state: 'visible', timeout: 15000 });

  await expect
    .poll(() =>
      page.evaluate(
        () =>
          !!document.documentElement.getAttribute('data-theme') &&
          !!document.querySelector('#map-container')?.getAttribute('data-map-theme'),
      ),
    )
    .toBe(true);
}

const VIEWPORTS = [
  { name: 'desktop', size: { width: 1440, height: 960 } },
  { name: 'mobile', size: { width: 390, height: 844 } },
] as const;

test.describe('maps — /map shared application header (#2452)', () => {
  for (const viewport of VIEWPORTS) {
    test(`${viewport.name}: header, actions and theme control match /dashboard and switch themes`, async ({
      page,
    }) => {
      await page.setViewportSize(viewport.size);
      await login(page);

      await page.goto('/dashboard');
      await page.locator(HELP_BUTTON).first().waitFor({ state: 'visible', timeout: 15000 });
      const dashboard = await readHeaderFacts(page);
      expect(dashboard, 'dashboard must render the shared page header').not.toBeNull();
      expect(dashboard!.helpButtons).toBe(1);
      expect(dashboard!.themeToggles).toBe(1);
      expect(dashboard!.bellButtons).toBe(1);
      expect(dashboard!.hasSeparator).toBe(true);
      expect(dashboard!.hasProgress).toBe(true);

      await page.goto('/map');
      await expectHeaderOnMap(page);

      const map = await readHeaderFacts(page);
      expect(map, '/map must render the same shared page header').not.toBeNull();
      expect(map!.titleText).toBe('نقشه بیماری‌ها');
      expect(map!.helpButtons).toBe(1);
      expect(map!.themeToggles).toBe(1);
      expect(map!.bellButtons).toBe(1);
      expect(map!.toggleInHeader).toBe(true);
      expect(map!.bellInHeader).toBe(true);

      // Same shared component geometry, spacing, typography and action markup
      // as a comparable authenticated page at this viewport.
      const compareShape = ({ titleText: _t, bottom: _b, ...shape }: HeaderFacts) => shape;
      expect(compareShape(map!)).toEqual(compareShape(dashboard!));

      // No duplicate shared header/controls, and no map-local theme control.
      await expect(page.locator('#map-theme-auto, #map-theme-light, #map-theme-dark')).toHaveCount(0);
      expect(await page.evaluate(() => localStorage.getItem('disease-map-theme'))).toBeNull();

      // The toolbar starts below the shared header, inside the visible map, and
      // the layer/filter controls stay reachable at this viewport.
      const mapHeader = await readHeaderFacts(page);
      const mapBox = await page.locator('#map').boundingBox();
      const panelBox = await page.locator('#map-container .map-panel').boundingBox();
      expect(mapBox).not.toBeNull();
      expect(panelBox).not.toBeNull();
      expect(panelBox!.y).toBeGreaterThan(mapHeader!.bottom);
      expect(panelBox!.y).toBeGreaterThanOrEqual(mapBox!.y);
      expect(panelBox!.x).toBeGreaterThanOrEqual(0);
      expect(panelBox!.x + panelBox!.width).toBeLessThanOrEqual(viewport.size.width + 1);

      await expect(page.locator('#map-container')).toBeVisible();
      await expect(page.locator('#disease-layer-toggle')).toBeVisible();
      await expect(page.locator('#disease-controls')).toBeVisible();
      if (viewport.name === 'mobile') {
        await expect(page.locator('#disease-panel-toggle')).toBeVisible();
      }

      // Clicking the real global header toggle changes the app theme and the
      // map theme together, and toggles back without a reload or map-only key.
      const before = await readThemeState(page);
      expect(before.theme).toBeTruthy();
      expect(before.mapTheme).toMatch(/^(light|dark)$/);

      await page.locator(THEME_TOGGLE).click({ force: true });
      await expect.poll(async () => (await readThemeState(page)).theme).not.toBe(before.theme);
      const after = await readThemeState(page);
      expect(after.familyClass).not.toBe(before.familyClass);
      expect(after.mapTheme).not.toBe(before.mapTheme);
      expect(await page.evaluate(() => localStorage.getItem('disease-map-theme'))).toBeNull();

      await page.locator(THEME_TOGGLE).click({ force: true });
      await expect.poll(async () => (await readThemeState(page)).theme).toBe(before.theme);
      const restored = await readThemeState(page);
      expect(restored.familyClass).toBe(before.familyClass);
      expect(restored.mapTheme).toBe(before.mapTheme);
    });
  }
});
