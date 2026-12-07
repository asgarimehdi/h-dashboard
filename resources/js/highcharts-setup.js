// @ts-check
/**
 * CSP-safe Highcharts 13 palette (#2151).
 *
 * Highcharts 13 moved every chart colour to CSS custom properties
 * (`--highcharts-color-*`, `--highcharts-neutral-color-*`, …). By default the
 * library injects those properties into a `<style>` element at chart init,
 * with a hard-coded `nonce="highcharts"` that never matches the per-request
 * nonce from `CspPolicy`. Under `CSP_ENFORCING=true` the browser blocks that
 * element (`style-src-elem`), so every default fill resolves to black and the
 * CSP e2e gate fails on /dashboard and /hr-dashboard.
 *
 * The documented workaround is `palette.injectCSS: false` plus the palette
 * variables shipped as a regular stylesheet. `resources/css/app.css` imports
 * `highcharts/css/highcharts-palette.css`, so the variables are already
 * present (and allowed by `style-src 'self'`).
 *
 * `colorScheme: 'inherit'` makes `light-dark()` follow the daisyUI theme on
 * `<html>` (the same signal `chartPalette()` reads) instead of the OS
 * preference, so a dark theme keeps dark chart chrome on a light OS.
 */

let configured = false;

/**
 * Idempotently apply the CSP-safe palette options. Safe to call before
 * Highcharts has loaded — it simply does nothing until a later call sees it.
 *
 * @param {typeof Highcharts | undefined | null} highcharts
 */
export function configureHighcharts(highcharts) {
  if (configured || !highcharts || typeof highcharts.setOptions !== 'function') {
    return;
  }
  highcharts.setOptions({
    palette: { injectCSS: false, colorScheme: 'inherit' },
  });
  configured = true;
}
