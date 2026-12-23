import { execFileSync } from 'child_process';
import type { Locator, Page, Response } from '@playwright/test';
import { test, expect, login, TEST_USER } from '../shared/fixtures';

/**
 * Issue #2390 — disease and GIS organization-scope isolation (F-5 of #2383).
 *
 * Two independent root units, each with its own user (direct `manage_diseases`
 * + `map` permissions and exactly one `user_units` membership), patient and
 * disease case. The browser proves, with both identities:
 *
 *   - `/disease` lists only the actor's own-scope case/patient/unit;
 *   - `/disease/patients` search returns only the actor's own-scope patient;
 *   - out-of-scope Livewire `edit(id)` / `delete(id)` / `selectPatient(id)`
 *     answers 403 / 404 without revealing the other unit's data;
 *   - `/map` fetches units/stats/disease-map/disease-stats scoped to the
 *     actor's own unit only;
 *   - the unit marker and disease marker layers render only the own unit, and
 *     unit-details retrieval for the out-of-scope unit returns "Unit not found"
 *     instead of its name.
 *
 * Route interception is used ONLY for the external tile host (`/tiles/`), as
 * in `maps/unit-details-modal.spec.ts`. Every `/api/gis/*` and Livewire
 * response is the real server response.
 *
 * Fixture rows are test-only (generated names/codes, unique per run) and are
 * removed by `afterAll`.
 */

const FIXTURE_SCRIPT = 'tests/e2e/create-scope-isolation-fixture.php';
const LIVE_UPDATE_PATH = /\/livewire[^/]*\/update$/;

const TILE_PNG = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
  'base64',
);

type FixtureUnit = { id: number; name: string; lat: number; lng: number };
type FixtureUser = { id: number; nCode: string; displayName: string; unitId: number };
type FixturePatient = {
  id: number;
  kodMelli: string;
  firstName: string;
  lastName: string;
  fullName: string;
};
type ScopeFixture = {
  token: string;
  disease: { id: number; slug: string; name_fa: string };
  unitA: FixtureUnit;
  unitB: FixtureUnit;
  userA: FixtureUser;
  userB: FixtureUser;
  patientA: FixturePatient;
  patientB: FixturePatient;
  caseA: { id: number };
  caseB: { id: number };
};

type UnitsResponse = {
  type: string;
  features: Array<{
    type: string;
    properties: { id: number; name: string };
    geometry: { type: string; coordinates: number[] };
  }>;
};

type StatsResponse = { units: number; hardware: number; open_tickets: number };

type DiseaseMapResponse = {
  type: string;
  features: Array<{
    type: string;
    geometry: { type: string; coordinates: number[] };
    properties: { level: string; unit_id: number; name: string; cases: number | null; suppressed: boolean };
  }>;
  meta: { level: string; zoom_switch: number; unmapped_cases: number | null; unmapped_suppressed: boolean };
};

type DiseaseStatsResponse = {
  cases: number | null;
  population: number | null;
  rate: number | null;
  suppressed: boolean;
};

let fixture = {} as ScopeFixture;

test.describe('disease and GIS organization-scope isolation (#2390)', () => {
  test.describe.configure({ mode: 'serial' });

  test.beforeAll(() => {
    const raw = execFileSync('php', [FIXTURE_SCRIPT], {
      cwd: process.cwd(),
      env: process.env,
      encoding: 'utf-8',
    });

    fixture = JSON.parse(raw.trim()) as ScopeFixture;
  });

  test.afterAll(() => {
    if (!fixture.token) return;

    execFileSync('php', [FIXTURE_SCRIPT, '--delete'], {
      cwd: process.cwd(),
      env: process.env,
      input: JSON.stringify(fixture),
      encoding: 'utf-8',
    });
  });

  test('user A sees only unit A disease cases and patients; out-of-scope case actions are rejected', async ({
    page,
  }) => {
    test.setTimeout(90_000);

    await login(page, fixture.userA.nCode, TEST_USER.password);
    await page.goto('/disease');

    await expectBodyScope(
      page,
      [fixture.patientA.fullName, fixture.patientA.kodMelli, fixture.unitA.name],
      [fixture.patientB.fullName, fixture.patientB.kodMelli, fixture.unitB.name],
    );

    // Direct Livewire calls are the real UI update path even though no button
    // for the out-of-scope row is rendered. The server must deny (403) and the
    // error response must not echo the other unit's patient.
    const editAttempt = await callLivewire(page, 'disease.index', 'edit', fixture.caseB.id);
    expect(editAttempt.status).toBe(403);
    expect(editAttempt.body).not.toContain(fixture.patientB.fullName);
    expect(editAttempt.body).not.toContain(fixture.patientB.kodMelli);
    await expect(page.locator('body')).not.toContainText(fixture.patientB.fullName);

    const deleteAttempt = await callLivewire(page, 'disease.index', 'delete', fixture.caseB.id);
    expect(deleteAttempt.status).toBe(403);
    expect(deleteAttempt.body).not.toContain(fixture.patientB.fullName);
    await expect(page.locator('body')).not.toContainText(fixture.patientB.fullName);

    await page.goto('/disease/patients');
    const codeInput = page.locator('input[wire\\:model\\.live\\.debounce\\.500ms="searchCode"]');
    await expect(codeInput).toBeVisible();

    // Own national code finds the own-scope patient only; clicking the row
    // opens the own-scope case panel with the own unit.
    await searchPatientCode(page, codeInput, fixture.patientA.kodMelli);
    await expect(
      page.locator(`button[wire\\:click="selectPatient(${fixture.patientA.id})"]`),
    ).toBeVisible();
    await expect(page.locator('body')).not.toContainText(fixture.patientB.fullName);

    const selectOwnUpdate = waitForLivewireUpdate(page);
    await page.locator(`button[wire\\:click="selectPatient(${fixture.patientA.id})"]`).click();
    await selectOwnUpdate;

    await expect(page.locator('body')).toContainText(fixture.patientA.fullName);
    await expect(page.locator('body')).toContainText(fixture.unitA.name);
    await expect(page.locator('body')).not.toContainText(fixture.patientB.fullName);
    await expect(page.locator('body')).not.toContainText(fixture.unitB.name);

    // The other unit's national code returns the generic "not found" message
    // and no row / no selectPatient button for that patient.
    await searchPatientCode(page, codeInput, fixture.patientB.kodMelli);
    await expect(page.getByText('بیماری با این مشخصات یافت نشد.')).toBeVisible();
    await expect(
      page.locator(`button[wire\\:click="selectPatient(${fixture.patientB.id})"]`),
    ).toHaveCount(0);
    await expect(page.locator('body')).not.toContainText(fixture.patientB.fullName);

    // Direct selectPatient(id) is fail-closed with 404, matching its
    // "no existence oracle" contract, and the response carries no patient data.
    const selectAttempt = await callLivewire(
      page,
      'disease.patients',
      'selectPatient',
      fixture.patientB.id,
    );
    expect(selectAttempt.status).toBe(404);
    expect(selectAttempt.body).not.toContain(fixture.patientB.fullName);
    expect(selectAttempt.body).not.toContain(fixture.patientB.kodMelli);
    await expect(page.locator('body')).not.toContainText(fixture.patientB.fullName);
  });

  test('user B sees only unit B disease cases and patients; out-of-scope case actions are rejected', async ({
    page,
  }) => {
    test.setTimeout(90_000);

    await login(page, fixture.userB.nCode, TEST_USER.password);
    await page.goto('/disease');

    // B's case is still present after A's rejected delete attempt in test 1.
    await expectBodyScope(
      page,
      [fixture.patientB.fullName, fixture.patientB.kodMelli, fixture.unitB.name],
      [fixture.patientA.fullName, fixture.patientA.kodMelli, fixture.unitA.name],
    );

    const editAttempt = await callLivewire(page, 'disease.index', 'edit', fixture.caseA.id);
    expect(editAttempt.status).toBe(403);
    expect(editAttempt.body).not.toContain(fixture.patientA.fullName);
    expect(editAttempt.body).not.toContain(fixture.patientA.kodMelli);
    await expect(page.locator('body')).not.toContainText(fixture.patientA.fullName);

    const deleteAttempt = await callLivewire(page, 'disease.index', 'delete', fixture.caseA.id);
    expect(deleteAttempt.status).toBe(403);
    expect(deleteAttempt.body).not.toContain(fixture.patientA.fullName);
    await expect(page.locator('body')).not.toContainText(fixture.patientA.fullName);

    await page.goto('/disease/patients');
    const codeInput = page.locator('input[wire\\:model\\.live\\.debounce\\.500ms="searchCode"]');
    await expect(codeInput).toBeVisible();

    await searchPatientCode(page, codeInput, fixture.patientB.kodMelli);
    await expect(
      page.locator(`button[wire\\:click="selectPatient(${fixture.patientB.id})"]`),
    ).toBeVisible();
    await expect(page.locator('body')).not.toContainText(fixture.patientA.fullName);

    const selectOwnUpdate = waitForLivewireUpdate(page);
    await page.locator(`button[wire\\:click="selectPatient(${fixture.patientB.id})"]`).click();
    await selectOwnUpdate;

    await expect(page.locator('body')).toContainText(fixture.patientB.fullName);
    await expect(page.locator('body')).toContainText(fixture.unitB.name);
    await expect(page.locator('body')).not.toContainText(fixture.patientA.fullName);
    await expect(page.locator('body')).not.toContainText(fixture.unitA.name);

    await searchPatientCode(page, codeInput, fixture.patientA.kodMelli);
    await expect(page.getByText('بیماری با این مشخصات یافت نشد.')).toBeVisible();
    await expect(
      page.locator(`button[wire\\:click="selectPatient(${fixture.patientA.id})"]`),
    ).toHaveCount(0);
    await expect(page.locator('body')).not.toContainText(fixture.patientA.fullName);

    const selectAttempt = await callLivewire(
      page,
      'disease.patients',
      'selectPatient',
      fixture.patientA.id,
    );
    expect(selectAttempt.status).toBe(404);
    expect(selectAttempt.body).not.toContain(fixture.patientA.fullName);
    expect(selectAttempt.body).not.toContain(fixture.patientA.kodMelli);
    await expect(page.locator('body')).not.toContainText(fixture.patientA.fullName);
  });

  test('out-of-scope delete attempts did not remove unit A case', async ({ page }) => {
    test.setTimeout(60_000);

    await login(page, fixture.userA.nCode, TEST_USER.password);
    await page.goto('/disease');

    await expectBodyScope(
      page,
      [fixture.patientA.fullName, fixture.patientA.kodMelli, fixture.unitA.name],
      [fixture.patientB.fullName, fixture.patientB.kodMelli, fixture.unitB.name],
    );
  });

  test('user A map layers, markers, aggregates and details stay inside unit A scope', async ({ page }) => {
    test.setTimeout(120_000);

    await assertMapScope(page, fixture.userA, fixture.unitA, fixture.unitB);
  });

  test('user B map layers, markers, aggregates and details stay inside unit B scope', async ({ page }) => {
    test.setTimeout(120_000);

    await assertMapScope(page, fixture.userB, fixture.unitB, fixture.unitA);
  });
});

async function expectBodyScope(page: Page, present: string[], absent: string[]): Promise<void> {
  const body = page.locator('body');
  for (const text of present) {
    await expect(body).toContainText(text);
  }
  for (const text of absent) {
    await expect(body).not.toContainText(text);
  }
}

function isLivewireUpdate(response: Response): boolean {
  return LIVE_UPDATE_PATH.test(new URL(response.url()).pathname);
}

function waitForLivewireUpdate(page: Page): Promise<Response> {
  return page.waitForResponse(isLivewireUpdate, { timeout: 20000 });
}

async function searchPatientCode(page: Page, input: Locator, code: string): Promise<void> {
  const update = waitForLivewireUpdate(page);
  await input.fill(code);
  await update;
}

/**
 * Invoke a real Livewire method on the mounted page component and return the
 * server's HTTP response. The UI's own row buttons call the same methods; for
 * an out-of-scope id there is no button, so this is the only way to probe the
 * server gate through the browser's own authenticated Livewire request.
 */
async function callLivewire(
  page: Page,
  componentName: string,
  method: string,
  arg: number,
): Promise<{ status: number; body: string }> {
  const responsePromise = waitForLivewireUpdate(page);

  await page.evaluate(
    async ({
      componentName,
      method,
      arg,
    }: {
      componentName: string;
      method: string;
      arg: number;
    }) => {
      const livewire = (
        window as unknown as {
          Livewire?: {
            getByName(name: string): Array<Record<string, (...args: unknown[]) => Promise<unknown>>>;
          };
        }
      ).Livewire;

      const wire = livewire?.getByName(componentName)[0];

      if (!wire || typeof wire[method] !== 'function') {
        return { ok: false, error: 'component or method not found' };
      }

      try {
        await wire[method](arg);

        return { ok: true, error: null };
      } catch (error) {
        return { ok: false, error: String(error) };
      }
    },
    { componentName, method, arg },
  );

  const response = await responsePromise;
  const body = await response.text();

  return { status: response.status(), body };
}

async function stubTiles(page: Page): Promise<void> {
  await page.route(/\/tiles\//, (route) =>
    route.fulfill({ status: 200, contentType: 'image/png', body: TILE_PNG }),
  );
}

/**
 * Wait for the map container and for the store to be bound to it. `networkidle`
 * is unusable here: Leaflet keeps requesting tiles.
 */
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

async function waitForUnitDetailsComponent(page: Page): Promise<void> {
  await expect
    .poll(
      () =>
        page.evaluate(() => {
          const el = document.querySelector('[x-data="unitDetailsModal"]') as unknown as {
            _x_dataStack?: unknown[];
          } | null;

          return !!el && Array.isArray(el._x_dataStack) && el._x_dataStack.length > 0;
        }),
      { timeout: 15000, message: 'the unitDetailsModal Alpine component must be initialized' },
    )
    .toBe(true);
}

/** Popup HTML bound to every Leaflet layer, including callback-bound popups. */
function collectPopupTexts(page: Page): Promise<string[]> {
  return page.evaluate(() => {
    type LayerNode = {
      getPopup?: () => { getContent?: () => unknown } | null;
      eachLayer?: (cb: (layer: LayerNode) => void) => void;
    };

    const w = window as unknown as {
      Alpine?: { store: (name: string) => { get: () => unknown } };
    };
    const map = w.Alpine?.store('map')?.get() as LayerNode | null;
    const out: string[] = [];

    const walk = (layer: LayerNode): void => {
      const raw = layer.getPopup?.()?.getContent?.();
      const html = typeof raw === 'function' ? (raw as () => unknown)() : raw;

      if (typeof html === 'string') out.push(html);
      layer.eachLayer?.(walk);
    };

    map?.eachLayer?.(walk);

    return out;
  });
}

async function fetchDiseaseStats(
  page: Page,
  diseaseId: number,
): Promise<{ status: number; body: string }> {
  return page.evaluate(async (id: number) => {
    const response = await fetch(`/api/gis/disease-stats?disease=${id}`, {
      headers: { Accept: 'application/json' },
    });

    return { status: response.status, body: await response.text() };
  }, diseaseId);
}

async function assertMapScope(
  page: Page,
  ownUser: FixtureUser,
  ownUnit: FixtureUnit,
  otherUnit: FixtureUnit,
): Promise<void> {
  await login(page, ownUser.nCode, TEST_USER.password);
  await stubTiles(page);

  // Capture the real map-dashboard requests for the unit layer and the
  // aggregate stats badge before navigating.
  const unitsPromise = page.waitForResponse(
    (response) =>
      new URL(response.url()).pathname === '/api/gis/units' &&
      response.request().method() === 'GET',
    { timeout: 20000 },
  );
  const statsPromise = page.waitForResponse(
    (response) =>
      new URL(response.url()).pathname === '/api/gis/stats' &&
      response.request().method() === 'GET',
    { timeout: 20000 },
  );

  await page.goto('/map');
  await waitForMap(page);

  const unitsResponse = await unitsPromise;
  const statsResponse = await statsPromise;

  expect(unitsResponse.status()).toBe(200);
  const unitsBody = (await unitsResponse.json()) as UnitsResponse;
  expect(unitsBody.type).toBe('FeatureCollection');
  expect(unitsBody.features.map((feature) => feature.properties.id)).toEqual([ownUnit.id]);
  expect(unitsBody.features.every((feature) => feature.properties.name === ownUnit.name)).toBe(true);
  expect(JSON.stringify(unitsBody)).not.toContain(otherUnit.name);

  expect(statsResponse.status()).toBe(200);
  const statsBody = (await statsResponse.json()) as StatsResponse;
  expect(statsBody).toEqual({ units: 1, hardware: 0, open_tickets: 0 });

  // The unit marker layer renders only the in-scope unit; its popup carries
  // the own unit name and no out-of-scope unit name exists anywhere on the page.
  await expect(page.locator('#map svg path.unit-marker')).toHaveCount(1, { timeout: 15000 });
  const unitPopups = await collectPopupTexts(page);
  expect(unitPopups.some((html) => html.includes(ownUnit.name))).toBe(true);
  expect(unitPopups.some((html) => html.includes(otherUnit.name))).toBe(false);
  await expect(page.locator('body')).not.toContainText(otherUnit.name);

  // Disease layer: real `/api/gis/diseases` -> select the fixture disease ->
  // real `/api/gis/disease-map` at zoom 10 (unit mode).
  await page.locator('#disease-layer-toggle').click();
  await expect(page.locator('#disease-controls')).toBeVisible({ timeout: 15000 });
  await page.waitForFunction(
    () => {
      const select = document.querySelector('#disease-select') as HTMLSelectElement | null;

      return select != null && select.options.length > 1;
    },
    undefined,
    { timeout: 15000 },
  );

  const diseaseMapPromise = page.waitForResponse(
    (response) => {
      const url = new URL(response.url());

      return (
        url.pathname === '/api/gis/disease-map' &&
        url.searchParams.get('disease') === String(fixture.disease.id)
      );
    },
    { timeout: 20000 },
  );

  await page.locator('#disease-select').selectOption(String(fixture.disease.id));
  const diseaseMapResponse = await diseaseMapPromise;

  expect(diseaseMapResponse.status()).toBe(200);
  const diseaseMapBody = (await diseaseMapResponse.json()) as DiseaseMapResponse;
  expect(diseaseMapBody.type).toBe('FeatureCollection');
  expect(diseaseMapBody.meta.level).toBe('unit');
  expect(diseaseMapBody.features).toHaveLength(1);

  const diseaseFeature = diseaseMapBody.features[0];
  expect(diseaseFeature.geometry.type).toBe('Point');
  expect(diseaseFeature.properties).toMatchObject({
    level: 'unit',
    unit_id: ownUnit.id,
    name: ownUnit.name,
    cases: null,
    suppressed: true,
  });
  expect(JSON.stringify(diseaseMapBody)).not.toContain(otherUnit.name);

  await expect(page.locator('#map svg path.disease-unit-marker')).toHaveCount(1, {
    timeout: 15000,
  });

  const diseasePopups = await collectPopupTexts(page);
  expect(
    diseasePopups.some(
      (html) =>
        html.includes(ownUnit.name) &&
        html.includes('مورد') &&
        html.includes('کمتر از ۵'),
    ),
  ).toBe(true);
  expect(diseasePopups.some((html) => html.includes(otherUnit.name))).toBe(false);

  // Aggregate disease-stats endpoint (same scope predicate) returns only the
  // own scope's single case — suppressed below K=5, never a combined count.
  const diseaseStatsResponse = await fetchDiseaseStats(page, fixture.disease.id);
  expect(diseaseStatsResponse.status).toBe(200);
  expect(diseaseStatsResponse.body).not.toContain(otherUnit.name);

  const diseaseStats = JSON.parse(diseaseStatsResponse.body) as DiseaseStatsResponse;
  expect(diseaseStats.cases).toBeNull();
  expect(diseaseStats.suppressed).toBe(true);
  expect(diseaseStats.population).toBeNull();
  expect(diseaseStats.rate).toBeNull();

  // Unit details are unit-bound: requesting the out-of-scope unit id through
  // the same `showUnitDetails` path a marker click uses renders the generic
  // error and never the out-of-scope unit name. The own unit opens normally.
  await waitForUnitDetailsComponent(page);

  await page.evaluate((unitId: number) => {
    window.dispatchEvent(new CustomEvent('showUnitDetails', { detail: [{ unitId }] }));
  }, otherUnit.id);

  const outOfScopeDialog = page.locator('dialog[open]');
  await expect(outOfScopeDialog).toBeVisible({ timeout: 15000 });
  await expect(outOfScopeDialog.locator('.modal-box')).toContainText('Unit not found');
  await expect(outOfScopeDialog.locator('.modal-box')).not.toContainText(otherUnit.name);
  await expect(page.locator('body')).not.toContainText(otherUnit.name);

  await outOfScopeDialog.locator('.modal-box button', { hasText: 'بستن' }).click();
  await expect(page.locator('dialog[open]')).toBeHidden();

  await page.evaluate((unitId: number) => {
    window.dispatchEvent(new CustomEvent('showUnitDetails', { detail: [{ unitId }] }));
  }, ownUnit.id);

  const ownDialog = page.locator('dialog[open]');
  await expect(ownDialog).toBeVisible({ timeout: 15000 });
  await expect(ownDialog.locator('.modal-box')).toContainText(ownUnit.name);
  await expect(ownDialog.locator('.modal-box')).not.toContainText('Unit not found');
}
