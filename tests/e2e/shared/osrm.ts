import type { Page } from '@playwright/test';

/**
 * Minimal OSRM v5 response Leaflet Routing Machine can render: no step
 * instructions (`legs[0].steps` is empty) so the library falls back to the
 * route-level polyline; 1.5 km / 3 min is what the pages display.
 */
export const OSRM_ROUTE_BODY = {
  code: 'Ok',
  waypoints: [
    { location: [49.217189, 36.149617], hint: 'start' },
    { location: [49.229586, 36.146862], hint: 'end' },
  ],
  routes: [
    {
      distance: 1500,
      duration: 180,
      geometry: '_p~iF~ps|U_ulLnnqC',
      legs: [{ summary: '', steps: [] }],
    },
  ],
};

/**
 * Intercept every routing request at the maps Gateway prefix (#2190), so the
 * specs never depend on a live OSRM process. The callback receives the real
 * browser URL for path/query assertions.
 */
export async function mockOsrmRouting(
  page: Page,
  onRequest?: (url: URL) => void,
): Promise<void> {
  await page.route(/\/routing\/route\/v1\//, async (route) => {
    onRequest?.(new URL(route.request().url()));
    await route.fulfill({
      contentType: 'application/json',
      // The routing host is cross-origin from the app; fulfil a CORS-friendly
      // response so the XHR is not blocked by the browser's CORS check.
      headers: { 'access-control-allow-origin': '*' },
      body: JSON.stringify(OSRM_ROUTE_BODY),
    });
  });
}
