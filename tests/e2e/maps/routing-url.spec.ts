import { test, expect, login } from '../shared/fixtures';
import { mockOsrmRouting } from '../shared/osrm';

/**
 * #2190 — the routing URL must carry the maps Gateway's `/routing` prefix.
 *
 * Both pages read `config('map.routing_url')` and append `/route/v1`, so the
 * browser request is `/routing/route/v1/<profile>/<lng,lat>;<lng,lat>?...`.
 * These specs assert the real requested URL and the distance/duration display
 * against a mocked OSRM answer — no live routing server is required.
 */
test.describe('maps — routing URL', () => {
  test('/maps/route requests the gateway path and renders distance/duration', async ({ page }) => {
    await login(page);

    const requests: URL[] = [];
    await mockOsrmRouting(page, (url) => requests.push(url));

    await page.goto('/maps/route');
    await page.locator('#map').waitFor({ state: 'visible', timeout: 15000 });

    await expect.poll(() => requests.length, { timeout: 15000 }).toBeGreaterThan(0);

    const requested = requests[0];
    // #2194: both service URLs share the Gateway host/port.
    expect(requested.port).toBe('8080');
    expect(requested.pathname).toBe(
      '/routing/route/v1/driving/49.217189,36.149617;49.229586,36.146862',
    );
    // OSRM options from Leaflet Routing Machine survive intact.
    expect(requested.searchParams.get('overview')).toBe('false');
    expect(requested.searchParams.get('alternatives')).toBe('true');
    expect(requested.searchParams.get('steps')).toBe('true');

    await expect(page.locator('#distance')).toHaveText('1.50');
    await expect(page.locator('#duration')).toHaveText('3');
  });

  test('/maps/route2 requests the gateway path on "محاسبه مسیر"', async ({ page }) => {
    await login(page);

    const requests: URL[] = [];
    await mockOsrmRouting(page, (url) => requests.push(url));

    await page.goto('/maps/route2');
    await page.locator('#map').waitFor({ state: 'visible', timeout: 15000 });
    // Let the map store hand back a live instance and bind the toolbar.
    await page.waitForTimeout(1500);

    await page.fill('#start-input', '35.6892,51.3890');
    await page.fill('#end-input', '32.6546,51.6675');
    await page.getByRole('button', { name: 'محاسبه مسیر' }).click();

    await expect.poll(() => requests.length, { timeout: 15000 }).toBeGreaterThan(0);

    // Input is lat,lng; OSRM must receive longitude,latitude.
    const requested = requests[0];
    expect(requested.port).toBe('8080');
    expect(requested.pathname).toBe(
      '/routing/route/v1/driving/51.389,35.6892;51.6675,32.6546',
    );

    await expect(page.locator('#distance')).toHaveText('1.50');
    await expect(page.locator('#duration')).toHaveText('3');
  });
});
