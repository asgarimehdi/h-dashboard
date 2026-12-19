import { execFileSync } from 'child_process';
import { randomBytes } from 'crypto';
import type { Page } from '@playwright/test';
import { test, expect, login, waitForLivewire, TEST_USER, runId } from '../shared/fixtures';

/**
 * Issue #2386 — F-1 of audit #2383: real multi-unit context selection and
 * organization boundary isolation, end to end.
 *
 * Every test creates its own uniquely-named fixture via
 * tests/e2e/context-fixture.php:
 *   - two sibling units A/B + an unrelated unit C, each with a child unit
 *     and one hardware row
 *   - one user (either a member of A+B or a memberless account whose HR
 *     person row still points at A)
 *
 * Assertions are against server responses and rendered data, not hidden links
 * or toast-only feedback. There is no dependency on seeded users/units or on
 * test execution order.
 */

interface UnitRef {
  id: number;
  name: string;
}

interface ContextFixture {
  mode: 'multi' | 'memberless';
  token: string;
  nCode: string;
  userId: number;
  units: Record<'a' | 'b' | 'c', UnitRef>;
  children: Record<'a' | 'b' | 'c', UnitRef>;
  hardware: Record<'a' | 'b' | 'c', string>;
}

const FIXTURE_SCRIPT = `${process.cwd()}/tests/e2e/context-fixture.php`;

function runFixture<T>(args: string[]): T {
  const out = execFileSync('php', [FIXTURE_SCRIPT, ...args], {
    cwd: process.cwd(),
    env: process.env,
    encoding: 'utf-8',
  });
  const line = out.split(/\r?\n/).find((entry) => entry.startsWith('FIXTURE_JSON:'));
  if (!line) {
    throw new Error(`context fixture produced no JSON: ${out}`);
  }
  return JSON.parse(line.slice('FIXTURE_JSON:'.length)) as T;
}

function uniqueToken(): string {
  return `${runId}-${randomBytes(4).toString('hex')}`;
}

function createFixture(mode: 'multi' | 'memberless'): ContextFixture {
  return runFixture<ContextFixture>([
    'create',
    mode,
    uniqueToken(),
    TEST_USER.password,
  ]);
}

function revokeMembership(fixture: ContextFixture, unitId: number): number {
  const result = runFixture<{ removed: number }>([
    'revoke',
    String(fixture.userId),
    String(unitId),
  ]);
  return result.removed;
}

function deleteFixture(fixture: ContextFixture): void {
  runFixture<{ deleted: boolean }>(['delete', fixture.token, fixture.nCode]);
}

let fixture: ContextFixture | null = null;

test.afterEach(() => {
  const current = fixture;
  fixture = null;
  if (current) {
    deleteFixture(current);
  }
});

async function loginAndOpenPicker(page: Page, current: ContextFixture): Promise<void> {
  await login(page, current.nCode, TEST_USER.password);
  const response = await page.goto('/select-context');
  expect(response?.status()).toBe(200);
  await expect(page).toHaveURL(/\/select-context$/);
}

async function selectUnitInPicker(page: Page, unit: UnitRef): Promise<void> {
  const radio = page.locator(`input[name="unit"][value="${unit.id}"]`);
  await expect(radio).toBeVisible();

  const selection = waitForLivewire(page);
  await radio.check();
  await selection;

  const submit = page.getByRole('button', { name: 'ورود' });
  await expect(submit).toBeEnabled();
  await submit.click();
  await page.waitForURL((url) => url.pathname === '/dashboard', { timeout: 15000 });
}

async function searchUnits(page: Page, term: string) {
  const input = page.locator('input[placeholder^="جستجو"]').first();
  const update = waitForLivewire(page);
  await input.fill(term);
  return update;
}

async function searchHardware(page: Page, term: string) {
  const input = page.locator('input[placeholder^="جستجو در تمام فیلدها"]').first();
  const update = waitForLivewire(page);
  await input.fill(term);
  return update;
}

async function selectContextComponentId(page: Page): Promise<string> {
  return page.evaluate(() => {
    const form = Array.from(document.querySelectorAll('form')).find(
      (candidate) => candidate.getAttribute('wire:submit') === 'selectContext',
    );
    if (!form) return '';
    let node: Element | null = form;
    while (node && !node.hasAttribute('wire:id')) {
      node = node.parentElement;
    }
    return node?.getAttribute('wire:id') ?? '';
  });
}

test.describe('multi-unit context selection and organization boundary (#2386)', () => {
  test('multi-unit user is shown only held units and selecting one scopes server data', async ({ page }) => {
    fixture = createFixture('multi');
    await loginAndOpenPicker(page, fixture);

    // Picker lists exactly the two memberships — never the unheld unit.
    await expect(page.locator('form[wire\\:submit="selectContext"]')).toBeVisible();
    await expect(page.locator('body')).toContainText(fixture.units.a.name);
    await expect(page.locator('body')).toContainText(fixture.units.b.name);
    await expect(page.locator('body')).not.toContainText(fixture.units.c.name);
    await expect(page.locator('body')).not.toContainText(fixture.children.a.name);

    // Before selecting, the server still treats the session as context-less.
    const before = await page.request.get('/dashboard', { maxRedirects: 0 });
    expect(before.status()).toBe(302);
    expect(before.headers()['location'] ?? '').toContain('/select-context');

    await selectUnitInPicker(page, fixture.units.a);

    // The selected unit is persisted as the request context for the next load.
    const dashboardResponse = await page.goto('/dashboard');
    expect(dashboardResponse?.status()).toBe(200);
    await expect(page.locator('body')).toContainText(fixture.units.a.name);
    await expect(page.locator('body')).not.toContainText(fixture.units.b.name);

    // Unit list is scoped to A's subtree: B/C and their children are absent.
    const unitsResponse = await page.goto('/units');
    expect(unitsResponse?.status()).toBe(200);
    const unitsUpdate = await searchUnits(page, fixture.token);
    expect(unitsUpdate.status()).toBe(200);
    const unitsBody = await unitsUpdate.text();
    expect(unitsBody).toContain(fixture.children.a.name);
    expect(unitsBody).not.toContain(fixture.children.b.name);
    expect(unitsBody).not.toContain(fixture.children.c.name);
    expect(unitsBody).not.toContain(fixture.units.b.name);
    expect(unitsBody).not.toContain(fixture.units.c.name);

    // Hardware list is scoped to A's subtree too.
    const hardwareResponse = await page.goto('/hardware');
    expect(hardwareResponse?.status()).toBe(200);
    const hardwareUpdate = await searchHardware(page, fixture.token);
    expect(hardwareUpdate.status()).toBe(200);
    const hardwareBody = await hardwareUpdate.text();
    expect(hardwareBody).toContain(fixture.hardware.a);
    expect(hardwareBody).not.toContain(fixture.hardware.b);
    expect(hardwareBody).not.toContain(fixture.hardware.c);
    await expect(page.locator('body')).toContainText(fixture.hardware.a);
    await expect(page.locator('body')).not.toContainText(fixture.hardware.b);
    await expect(page.locator('body')).not.toContainText(fixture.hardware.c);

    // Switching to sibling B swaps the server scope; A/C data disappear.
    await page.goto('/select-context');
    await selectUnitInPicker(page, fixture.units.b);
    const switchedResponse = await page.goto('/hardware');
    expect(switchedResponse?.status()).toBe(200);
    const switchedUpdate = await searchHardware(page, fixture.token);
    expect(switchedUpdate.status()).toBe(200);
    const switchedBody = await switchedUpdate.text();
    expect(switchedBody).toContain(fixture.hardware.b);
    expect(switchedBody).not.toContain(fixture.hardware.a);
    expect(switchedBody).not.toContain(fixture.hardware.c);
    await expect(page.locator('body')).toContainText(fixture.units.b.name);
    await expect(page.locator('body')).not.toContainText(fixture.units.a.name);
  });

  test('selecting a unit without valid membership is rejected by the server', async ({ page }) => {
    fixture = createFixture('multi');
    await loginAndOpenPicker(page, fixture);

    const componentId = await selectContextComponentId(page);
    expect(componentId).not.toBe('');

    // Tamper with the public Livewire property through the real component and
    // call the real selectContext action with the unheld unit id.
    const updatePromise = waitForLivewire(page);
    await page.evaluate(
      async ({ id, foreignId }) => {
        const windowWithLivewire = window as unknown as {
          Livewire: {
            find: (componentId: string) => {
              set: (property: string, value: unknown) => void;
              call: (method: string) => Promise<unknown>;
            };
          };
        };
        const wire = windowWithLivewire.Livewire.find(id);
        wire.set('selectedUnitId', foreignId);
        await wire.call('selectContext');
      },
      { id: componentId, foreignId: fixture.units.c.id },
    );
    const update = await updatePromise;
    expect(update.status()).toBe(200);
    const payload = await update.json();
    expect(payload?.effects?.redirect).toBeUndefined();

    await expect(page).toHaveURL(/\/select-context$/);
    await expect(page.locator('body')).not.toContainText(fixture.units.c.name);

    // Server still holds no context: every unit-scoped page redirects back.
    for (const path of ['/dashboard', '/hardware', '/units']) {
      const response = await page.request.get(path, { maxRedirects: 0 });
      expect(response.status(), path).toBe(302);
      expect(response.headers()['location'] ?? '', path).toContain('/select-context');
    }
  });

  test('sibling and unrelated unit data are absent and direct map access leaks nothing', async ({ page }) => {
    fixture = createFixture('multi');
    await loginAndOpenPicker(page, fixture);
    await selectUnitInPicker(page, fixture.units.a);

    // /units search only ever sees A's child.
    const unitsResponse = await page.goto('/units');
    expect(unitsResponse?.status()).toBe(200);
    const unitsUpdate = await searchUnits(page, fixture.token);
    expect(unitsUpdate.status()).toBe(200);
    const unitsBody = await unitsUpdate.text();
    expect(unitsBody).toContain(fixture.children.a.name);
    expect(unitsBody).not.toContain(fixture.children.b.name);
    expect(unitsBody).not.toContain(fixture.children.c.name);
    expect(unitsBody).not.toContain(fixture.units.b.name);
    expect(unitsBody).not.toContain(fixture.units.c.name);

    // /hardware search only ever sees A's hardware.
    const hardwareResponse = await page.goto('/hardware');
    expect(hardwareResponse?.status()).toBe(200);
    const hardwareUpdate = await searchHardware(page, fixture.token);
    expect(hardwareUpdate.status()).toBe(200);
    const hardwareBody = await hardwareUpdate.text();
    expect(hardwareBody).toContain(fixture.hardware.a);
    expect(hardwareBody).not.toContain(fixture.hardware.b);
    expect(hardwareBody).not.toContain(fixture.hardware.c);

    // Directly requesting a foreign unit's map page returns no unit payload.
    for (const foreign of [fixture.children.b, fixture.children.c]) {
      const response = await page.goto(`/units/${foreign.id}/map`, {
        waitUntil: 'domcontentloaded',
      });
      expect(response?.status()).toBe(200);
      const body = await page.locator('body').innerText();
      expect(body).not.toContain(foreign.name);
      const mapData = await page.locator('#unit-map-data').textContent();
      expect(mapData).toBeTruthy();
      const parsed = JSON.parse(mapData ?? '{}') as { geojson?: string | null };
      expect(parsed.geojson).toBeNull();
    }
  });

  test('memberless user gets no context and cannot enter unit-scoped pages', async ({ page }) => {
    fixture = createFixture('memberless');
    await login(page, fixture.nCode, TEST_USER.password);

    const pickerResponse = await page.goto('/select-context');
    expect(pickerResponse?.status()).toBe(200);
    await expect(page).toHaveURL(/\/select-context$/);
    await expect(page.locator('body')).toContainText('حساب شما به هیچ واحد سازمانی');
    await expect(page.locator('body')).not.toContainText(fixture.units.a.name);
    await expect(page.locator('body')).not.toContainText(fixture.units.b.name);
    await expect(page.locator('body')).not.toContainText(fixture.units.c.name);
    await expect(page.locator('input[name="unit"]')).toHaveCount(0);

    // The person HR unit A must not resurrect a context: gated pages redirect
    // every time, with no redirect loop into a selected context.
    for (const path of ['/dashboard', '/hardware', '/units']) {
      const response = await page.request.get(path, { maxRedirects: 0 });
      expect(response.status(), path).toBe(302);
      expect(response.headers()['location'] ?? '', path).toContain('/select-context');
    }

    const dashboardResponse = await page.goto('/dashboard');
    expect(dashboardResponse?.status()).toBe(200);
    await expect(page).toHaveURL(/\/select-context$/);
    await expect(page.locator('body')).toContainText('حساب شما به هیچ واحد سازمانی');
  });

  test('revoked current membership is enforced on the existing session and next request', async ({ page }) => {
    fixture = createFixture('multi');
    await loginAndOpenPicker(page, fixture);
    await selectUnitInPicker(page, fixture.units.a);

    const hardwareResponse = await page.goto('/hardware');
    expect(hardwareResponse?.status()).toBe(200);
    const beforeUpdate = await searchHardware(page, fixture.token);
    expect(beforeUpdate.status()).toBe(200);
    const beforeBody = await beforeUpdate.text();
    expect(beforeBody).toContain(fixture.hardware.a);
    expect(beforeBody).not.toContain(fixture.hardware.b);

    // Revoke A while the browser tab is still open (no page reload).
    expect(revokeMembership(fixture, fixture.units.a.id)).toBe(1);

    // Existing Livewire session: the next action must drop A's revoked scope
    // and fall back to the live membership B without needing a page reload.
    const searchInput = page.locator('input[placeholder^="جستجو در تمام فیلدها"]').first();
    const afterUpdatePromise = waitForLivewire(page);
    await searchInput.fill(fixture.token.slice(0, -1));
    const afterUpdate = await afterUpdatePromise;
    expect(afterUpdate.status()).toBe(200);
    const afterBody = await afterUpdate.text();
    expect(afterBody).not.toContain(fixture.hardware.a);
    expect(afterBody).toContain(fixture.hardware.b);
    expect(afterBody).not.toContain(fixture.hardware.c);
    await expect(page.locator('body')).not.toContainText(fixture.hardware.a);
    await expect(page.locator('body')).toContainText(fixture.hardware.b);

    // Next full request: revoked A cannot be resurrected from the old session;
    // B is the only remaining membership and becomes the context.
    const dashboardResponse = await page.goto('/dashboard');
    expect(dashboardResponse?.status()).toBe(200);
    await expect(page).toHaveURL(/\/dashboard$/);
    await expect(page.locator('body')).toContainText(fixture.units.b.name);
    await expect(page.locator('body')).not.toContainText(fixture.units.a.name);

    // Revoking the last membership sends the next request back to the picker.
    expect(revokeMembership(fixture, fixture.units.b.id)).toBe(1);
    const lastResponse = await page.request.get('/dashboard', { maxRedirects: 0 });
    expect(lastResponse.status()).toBe(302);
    expect(lastResponse.headers()['location'] ?? '').toContain('/select-context');

    await page.goto('/select-context');
    await expect(page.locator('body')).toContainText('حساب شما به هیچ واحد سازمانی');
    await expect(page.locator('body')).not.toContainText(fixture.units.a.name);
    await expect(page.locator('body')).not.toContainText(fixture.units.b.name);
  });
});
