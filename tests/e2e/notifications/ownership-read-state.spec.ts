import { execFileSync } from 'child_process';
import type { Page } from '@playwright/test';
import { test, expect, login, waitForLivewire, TEST_USER } from '../shared/fixtures';

/**
 * Issue #2389 — notification ownership and read-state workflows (audit #2383 F-4).
 *
 * Every scenario uses two throwaway accounts created inside this rule, each on
 * its own unit, with notifications created through the real
 * `NotificationService` inside the test (never from a fixed seed):
 *
 * - the bell marks a notification read through the real UI, and both the
 *   database and the next API/UI requests observe it;
 * - `markAllAsRead` updates only the owner's rows;
 * - another user cannot read or mutate a notification through the API endpoint
 *   or the Livewire action;
 * - cursor and page pagination stay inside the caller's ownership boundary;
 * - a real ticket-forward flow notifies the destination user and its bell
 *   action navigates to `/tickets/inbox` with read state persisted.
 *
 * Cleanup is unnecessary for dedicated throwaway users in the fresh E2E
 * database; each test clears the two users' notification histories first so
 * retries and serial re-runs observe the same starting state.
 */

interface FixtureNotification {
  id: string;
  user_id: number;
  type: string;
  title: string;
  body: string | null;
  url: string | null;
  is_read: boolean;
  read_at: string | null;
  created_at: string;
  seq: number;
}

interface FixtureState {
  user_id: number;
  notifications: FixtureNotification[];
}

interface ApiNotification {
  id: string;
  type: string;
  title: string;
  body: string | null;
  url: string | null;
  is_read: boolean;
  read_at: string | null;
}

interface ApiMeta {
  current_page?: number;
  per_page?: number;
  total?: number;
  page?: number;
  has_more?: boolean;
  next_cursor?: number;
  resync?: boolean;
}

interface ApiListBody {
  data: ApiNotification[];
  meta?: ApiMeta;
  links?: {
    next?: string | null;
  };
}

interface LivewireHandle {
  call?: (method: string, ...params: unknown[]) => Promise<unknown>;
}

interface LivewireGlobal {
  find: (componentId: string) => LivewireHandle | undefined;
}

const password = TEST_USER.password;
const baseForLinks = process.env.BASE_URL ?? 'http://localhost:8001';

let nCodeA = '';
let nCodeB = '';
let tokenA = '';
let tokenB = '';
let unitAId = 0;
let unitBId = 0;

function runPhp(args: string[]): string {
  return execFileSync('php', args, {
    cwd: process.cwd(),
    encoding: 'utf-8',
  }).trim();
}

function fixture(args: string[]): string {
  return runPhp(['tests/e2e/notification-fixture.php', ...args]);
}

function clearNotifications(...nCodes: string[]): void {
  fixture(['clear-notifications', ...nCodes]);
}

function stateOf(nCode: string): FixtureState {
  return JSON.parse(fixture(['state', nCode])) as FixtureState;
}

function createNotifications(
  nCode: string,
  count: number,
  titlePrefix: string,
  url?: string,
): FixtureNotification[] {
  const args = ['create-notifications', nCode, String(count), titlePrefix];
  if (url !== undefined) {
    args.push(url);
  }
  const output = JSON.parse(fixture(args)) as {
    user_id: number;
    notifications: FixtureNotification[];
  };
  return output.notifications;
}

function enableTicketReceiving(nCode: string): { user_id: number; unit_id: number } {
  return JSON.parse(fixture(['enable-ticket-receiving', nCode])) as {
    user_id: number;
    unit_id: number;
  };
}

function authHeader(token: string): Record<string, string> {
  return {
    Authorization: `Bearer ${token}`,
    Accept: 'application/json',
  };
}

function idsOf(rows: FixtureNotification[]): string[] {
  return rows.map((row) => row.id).sort();
}

function rowById(state: FixtureState, id: string): FixtureNotification | undefined {
  return state.notifications.find((row) => row.id === id);
}

async function openBell(page: Page) {
  const bell = page.locator('button[aria-label^="اعلان"]').first();
  await expect(bell).toBeVisible({ timeout: 15000 });
  await bell.click();
  await expect(page.locator('h3', { hasText: 'اعلان‌ها' }).first()).toBeVisible({ timeout: 15000 });
  return bell;
}

async function bellRootId(bell: ReturnType<Page['locator']>): Promise<string> {
  const wireId = await bell.evaluate((element) => {
    let node: Element | null = element;
    while (node) {
      const id = node.getAttribute('wire:id');
      if (id) return id;
      node = node.parentElement;
    }
    return null;
  });
  expect(wireId).not.toBeNull();
  return wireId as string;
}

test.describe('notification ownership and read state (#2389)', () => {
  test.beforeAll(() => {
    // Unique per worker/process so fullyParallel runs never share accounts,
    // while both codes remain 10 numeric chars for the persons n_code column.
    const digits = `${Date.now().toString().slice(-7)}${String(process.pid % 100).padStart(2, '0')}`;
    nCodeA = `7${digits}`;
    nCodeB = `6${digits}`;
    const runTag = `${digits}-${process.pid}`;

    runPhp([
      'tests/e2e/create-pwd-user.php',
      nCodeA,
      password,
      `E2E-notif-A-${runTag}`,
    ]);
    runPhp([
      'tests/e2e/create-pwd-user.php',
      nCodeB,
      password,
      `E2E-notif-B-${runTag}`,
    ]);

    const abilities = 'tickets:write,notifications:read,notifications:write';
    tokenA = runPhp(['tests/e2e/create-token.php', nCodeA, abilities]);
    tokenB = runPhp(['tests/e2e/create-token.php', nCodeB, abilities]);
  });

  test('opening a notification in the bell marks it read and persists in DB and the next requests', async ({ page, request }) => {
    clearNotifications(nCodeA, nCodeB);
    const prefix = `n-open-${nCodeA}`;
    const aRows = createNotifications(nCodeA, 2, `${prefix}-a`, '/tickets/inbox');
    const [bRow] = createNotifications(nCodeB, 1, `${prefix}-b`, '/tickets/inbox');

    await login(page, nCodeA, password);
    await page.goto('/dashboard');

    const bell = page.locator('button[aria-label^="اعلان"]').first();
    await expect(bell).toHaveAttribute('aria-label', /2 خوانده‌نشده/);
    await openBell(page);

    await expect(page.getByText(aRows[0].title, { exact: true })).toBeVisible();
    await expect(page.getByText(aRows[1].title, { exact: true })).toBeVisible();
    await expect(page.getByText(bRow.title, { exact: true })).toHaveCount(0);

    const update = waitForLivewire(page);
    const navigated = page.waitForURL('**/tickets/inbox', { timeout: 15000 });
    await page.getByText(aRows[0].title, { exact: true }).click();
    await update;
    await navigated;

    const dbA = stateOf(nCodeA);
    const opened = rowById(dbA, aRows[0].id);
    expect(opened?.is_read).toBe(true);
    expect(opened?.read_at).not.toBeNull();
    const stillUnread = rowById(dbA, aRows[1].id);
    expect(stillUnread?.is_read).toBe(false);
    expect(stillUnread?.read_at).toBeNull();

    const dbB = stateOf(nCodeB);
    const other = rowById(dbB, bRow.id);
    expect(other?.is_read).toBe(false);
    expect(other?.read_at).toBeNull();

    const aCountRes = await request.get('/api/notifications/unread-count', {
      headers: authHeader(tokenA),
    });
    expect(aCountRes.status()).toBe(200);
    expect(await aCountRes.json()).toEqual({ count: 1 });

    const aListRes = await request.get('/api/notifications?per_page=10', {
      headers: authHeader(tokenA),
    });
    expect(aListRes.status()).toBe(200);
    const aList = (await aListRes.json()) as ApiListBody;
    const aById = new Map(aList.data.map((notification) => [notification.id, notification]));
    expect(aById.get(aRows[0].id)?.is_read).toBe(true);
    expect(aById.get(aRows[0].id)?.read_at).not.toBeNull();
    expect(aById.get(aRows[1].id)?.is_read).toBe(false);
    expect(aById.has(bRow.id)).toBe(false);

    const bCountRes = await request.get('/api/notifications/unread-count', {
      headers: authHeader(tokenB),
    });
    expect(bCountRes.status()).toBe(200);
    expect(await bCountRes.json()).toEqual({ count: 1 });

    // The next UI request also reflects the persisted read state.
    await page.goto('/dashboard');
    const bellAfter = page.locator('button[aria-label^="اعلان"]').first();
    await expect(bellAfter).toHaveAttribute('aria-label', /1 خوانده‌نشده/);
    await openBell(page);
    await expect(page.getByText(aRows[0].title, { exact: true })).toBeVisible();
    await expect(page.getByText(aRows[1].title, { exact: true })).toBeVisible();
    await expect(page.getByText(bRow.title, { exact: true })).toHaveCount(0);
  });

  test('mark all as read in the bell changes only the owner notifications', async ({ page, request }) => {
    clearNotifications(nCodeA, nCodeB);
    const prefix = `n-all-${nCodeA}`;
    const aRows = createNotifications(nCodeA, 2, `${prefix}-a`);
    const bRows = createNotifications(nCodeB, 2, `${prefix}-b`);

    await login(page, nCodeA, password);
    await page.goto('/dashboard');

    const bell = page.locator('button[aria-label^="اعلان"]').first();
    await expect(bell).toHaveAttribute('aria-label', /2 خوانده‌نشده/);
    await openBell(page);

    for (const row of aRows) {
      await expect(page.getByText(row.title, { exact: true })).toBeVisible();
    }
    for (const row of bRows) {
      await expect(page.getByText(row.title, { exact: true })).toHaveCount(0);
    }

    const update = waitForLivewire(page);
    await page.getByRole('button', { name: 'خواندن همه' }).click();
    await update;

    await expect(page.locator('button[aria-label^="اعلان"]').first()).toHaveAttribute(
      'aria-label',
      'اعلان‌ها',
    );
    await expect(page.getByRole('button', { name: 'خواندن همه' })).toHaveCount(0);

    const dbA = stateOf(nCodeA);
    for (const row of aRows) {
      const updated = rowById(dbA, row.id);
      expect(updated?.is_read).toBe(true);
      expect(updated?.read_at).not.toBeNull();
    }

    const dbB = stateOf(nCodeB);
    for (const row of bRows) {
      const untouched = rowById(dbB, row.id);
      expect(untouched?.is_read).toBe(false);
      expect(untouched?.read_at).toBeNull();
    }

    const aCountRes = await request.get('/api/notifications/unread-count', {
      headers: authHeader(tokenA),
    });
    expect(await aCountRes.json()).toEqual({ count: 0 });
    const aListRes = await request.get('/api/notifications', {
      headers: authHeader(tokenA),
    });
    const aList = (await aListRes.json()) as ApiListBody;
    expect(aList.data.map((row) => row.id).sort()).toEqual(idsOf(aRows));
    expect(aList.data.every((row) => row.is_read)).toBe(true);

    const bCountRes = await request.get('/api/notifications/unread-count', {
      headers: authHeader(tokenB),
    });
    expect(await bCountRes.json()).toEqual({ count: 2 });
    const bListRes = await request.get('/api/notifications', {
      headers: authHeader(tokenB),
    });
    const bList = (await bListRes.json()) as ApiListBody;
    expect(bList.data.map((row) => row.id).sort()).toEqual(idsOf(bRows));
    expect(bList.data.every((row) => row.is_read)).toBe(false);
  });

  test('another user cannot read or mutate a notification through the API or Livewire action', async ({ page, request }) => {
    clearNotifications(nCodeA, nCodeB);
    const prefix = `n-owner-${nCodeA}`;
    const [aRow] = createNotifications(nCodeA, 1, `${prefix}-a`);
    const [bRow] = createNotifications(nCodeB, 1, `${prefix}-b`);

    // Real API endpoint: the foreign notification is not found, not mutated.
    const forbiddenRead = await request.post(`/api/notifications/${bRow.id}/read`, {
      headers: authHeader(tokenA),
      data: {},
    });
    expect(forbiddenRead.status()).toBe(404);

    const afterApi = stateOf(nCodeB);
    const bAfterApi = rowById(afterApi, bRow.id);
    expect(bAfterApi?.is_read).toBe(false);
    expect(bAfterApi?.read_at).toBeNull();
    const aAfterApi = rowById(stateOf(nCodeA), aRow.id);
    expect(aAfterApi?.is_read).toBe(false);

    const aListRes = await request.get('/api/notifications', {
      headers: authHeader(tokenA),
    });
    const aList = (await aListRes.json()) as ApiListBody;
    expect(aList.data.map((row) => row.id)).toEqual([aRow.id]);

    const bListRes = await request.get('/api/notifications', {
      headers: authHeader(tokenB),
    });
    const bList = (await bListRes.json()) as ApiListBody;
    expect(bList.data.map((row) => row.id)).toEqual([bRow.id]);

    // Real UI: A's bell never renders B's notification, and invoking the
    // component's openNotification action with B's id is a no-op that neither
    // redirects nor changes B's row.
    await login(page, nCodeA, password);
    await page.goto('/dashboard');
    const bell = await openBell(page);
    await expect(page.getByText(aRow.title, { exact: true })).toBeVisible();
    await expect(page.getByText(bRow.title, { exact: true })).toHaveCount(0);

    const wireId = await bellRootId(bell);
    const update = waitForLivewire(page);
    await page.evaluate(
      ({ id, notificationId }) => {
        const livewire = (window as unknown as { Livewire?: LivewireGlobal }).Livewire;
        const component = livewire?.find(id);
        if (!component || typeof component.call !== 'function') {
          throw new Error(`Livewire component ${id} not found or missing call()`);
        }
        return component.call('openNotification', notificationId);
      },
      { id: wireId, notificationId: bRow.id },
    );
    await update;

    expect(new URL(page.url()).pathname).toBe('/dashboard');
    const bAfterUi = rowById(stateOf(nCodeB), bRow.id);
    expect(bAfterUi?.is_read).toBe(false);
    expect(bAfterUi?.read_at).toBeNull();
    expect(rowById(stateOf(nCodeA), aRow.id)?.is_read).toBe(false);

    // API mark-all is also owner-scoped: A's row turns read, B's stays unread.
    const markAllRes = await request.post('/api/notifications/read-all', {
      headers: authHeader(tokenA),
      data: {},
    });
    expect(markAllRes.status()).toBe(200);
    expect(await markAllRes.json()).toEqual({ success: true });

    const aFinal = rowById(stateOf(nCodeA), aRow.id);
    expect(aFinal?.is_read).toBe(true);
    expect(aFinal?.read_at).not.toBeNull();
    const bFinal = rowById(stateOf(nCodeB), bRow.id);
    expect(bFinal?.is_read).toBe(false);
    expect(bFinal?.read_at).toBeNull();

    const bCountRes = await request.get('/api/notifications/unread-count', {
      headers: authHeader(tokenB),
    });
    expect(await bCountRes.json()).toEqual({ count: 1 });
  });

  test('pagination and cursor APIs stay inside the caller ownership boundary', async ({ request }) => {
    clearNotifications(nCodeA, nCodeB);
    const aRows = createNotifications(nCodeA, 3, `n-page-${nCodeA}-a`);
    const bRows = createNotifications(nCodeB, 3, `n-page-${nCodeB}-b`);
    const aIds = idsOf(aRows);
    const bIds = idsOf(bRows);

    // Standard newest-first pagination exposes only the caller's rows on both pages.
    const first = await request.get('/api/notifications?per_page=2', {
      headers: authHeader(tokenA),
    });
    expect(first.status()).toBe(200);
    const firstBody = (await first.json()) as ApiListBody;
    expect(firstBody.data).toHaveLength(2);
    const firstIds = firstBody.data.map((row) => row.id);
    expect(firstIds.every((id) => aIds.includes(id))).toBe(true);
    expect(firstIds.some((id) => bIds.includes(id))).toBe(false);
    expect(firstBody.meta?.total).toBe(3);
    expect(firstBody.meta?.per_page).toBe(2);
    expect(firstBody.links?.next).toBeTruthy();

    const nextUrl = new URL(firstBody.links?.next as string, baseForLinks);
    const second = await request.get(`${nextUrl.pathname}${nextUrl.search}`, {
      headers: authHeader(tokenA),
    });
    expect(second.status()).toBe(200);
    const secondBody = (await second.json()) as ApiListBody;
    expect(secondBody.data).toHaveLength(1);
    expect(secondBody.meta?.current_page).toBe(2);
    expect(aIds).toContain(secondBody.data[0].id);
    expect(bIds).not.toContain(secondBody.data[0].id);
    expect([...firstIds, secondBody.data[0].id].sort()).toEqual(aIds);

    // Cursor walk: the initial `since` page and the following `cursor` page
    // both stay on A's rows even though B's rows were created interleaved in seq.
    const since = new Date(new Date(aRows[0].created_at).getTime() - 1000).toISOString();
    const sinceRes = await request.get(
      `/api/notifications?since=${encodeURIComponent(since)}&per_page=2`,
      { headers: authHeader(tokenA) },
    );
    expect(sinceRes.status()).toBe(200);
    const sinceBody = (await sinceRes.json()) as ApiListBody;
    expect(sinceBody.data).toHaveLength(2);
    const sinceIds = sinceBody.data.map((row) => row.id);
    expect(sinceIds.every((id) => aIds.includes(id))).toBe(true);
    expect(sinceIds.some((id) => bIds.includes(id))).toBe(false);
    expect(sinceBody.meta?.has_more).toBe(true);
    expect(typeof sinceBody.meta?.next_cursor).toBe('number');
    const aCursor = sinceBody.meta?.next_cursor as number;

    const cursorRes = await request.get(`/api/notifications?cursor=${aCursor}&per_page=2`, {
      headers: authHeader(tokenA),
    });
    expect(cursorRes.status()).toBe(200);
    const cursorBody = (await cursorRes.json()) as ApiListBody;
    expect(cursorBody.data).toHaveLength(1);
    expect(aIds).toContain(cursorBody.data[0].id);
    expect(bIds).not.toContain(cursorBody.data[0].id);
    expect(cursorBody.meta?.has_more).toBe(false);
    expect([...sinceIds, cursorBody.data[0].id].sort()).toEqual(aIds);

    // A cursor minted for B does not exist in A's ownership set, so A gets a
    // full resync of A's rows only — never B's rows and no mutation anywhere.
    const bSinceRes = await request.get(
      `/api/notifications?since=${encodeURIComponent(since)}&per_page=1`,
      { headers: authHeader(tokenB) },
    );
    expect(bSinceRes.status()).toBe(200);
    const bSinceBody = (await bSinceRes.json()) as ApiListBody;
    const bCursor = bSinceBody.meta?.next_cursor as number;
    expect(typeof bCursor).toBe('number');

    const crossCursorRes = await request.get(`/api/notifications?cursor=${bCursor}`, {
      headers: authHeader(tokenA),
    });
    expect(crossCursorRes.status()).toBe(200);
    const crossCursorBody = (await crossCursorRes.json()) as ApiListBody;
    expect(crossCursorBody.meta?.resync).toBe(true);
    const crossIds = crossCursorBody.data.map((row) => row.id);
    expect(crossIds.sort()).toEqual(aIds);
    expect(crossIds.some((id) => bIds.includes(id))).toBe(false);

    const aStateAfter = stateOf(nCodeA);
    const bStateAfter = stateOf(nCodeB);
    expect(idsOf(aStateAfter.notifications)).toEqual(aIds);
    expect(idsOf(bStateAfter.notifications)).toEqual(bIds);
    expect(aStateAfter.notifications.every((row) => !row.is_read && row.read_at === null)).toBe(true);
    expect(bStateAfter.notifications.every((row) => !row.is_read && row.read_at === null)).toBe(true);
  });

  test('ticket forward notifies the destination user and its bell action opens the inbox', async ({ page, request }) => {
    clearNotifications(nCodeA, nCodeB);
    unitAId = enableTicketReceiving(nCodeA).unit_id;
    unitBId = enableTicketReceiving(nCodeB).unit_id;

    const subject = `E2E-forward-${nCodeA}`;

    // A opens a ticket on B's (eligible) unit, then B forwards it to A's unit.
    const createRes = await request.post('/api/tickets', {
      headers: authHeader(tokenA),
      data: {
        subject,
        content: 'E2E ticket created for the forward notification workflow.',
        priority: 'normal',
        unit_id: unitBId,
      },
    });
    expect(createRes.status()).toBe(201);
    const createdBody = (await createRes.json()) as {
      data: { id: number; ticket_code: string; unit_id: number };
    };
    const ticket = createdBody.data;
    expect(ticket.unit_id).toBe(unitBId);

    const forwardRes = await request.post(`/api/tickets/${ticket.id}/forward`, {
      headers: authHeader(tokenB),
      data: { unit_id: unitAId, note: 'E2E forward note' },
    });
    expect(forwardRes.status()).toBe(200);
    const forwardedBody = (await forwardRes.json()) as {
      data: { status: string; unit_id: number };
    };
    expect(forwardedBody.data.unit_id).toBe(unitAId);
    expect(forwardedBody.data.status).toBe('forwarded');

    const aState = stateOf(nCodeA);
    const forwarded = aState.notifications.filter((row) => row.type === 'ticket_forwarded');
    expect(forwarded).toHaveLength(1);
    const notification = forwarded[0];
    expect(notification.title).toBe('تیکت ارجاع شد');
    expect(notification.body).toContain(`#${ticket.ticket_code}`);
    expect(notification.body).toContain(subject);
    expect(notification.url).toBe('/tickets/inbox');
    expect(notification.is_read).toBe(false);

    const bState = stateOf(nCodeB);
    expect(bState.notifications.some((row) => row.type === 'ticket_forwarded')).toBe(false);
    expect(bState.notifications.some((row) => row.type === 'ticket_created')).toBe(true);

    await login(page, nCodeA, password);
    await page.goto('/dashboard');
    await openBell(page);

    await expect(page.getByText('تیکت ارجاع شد', { exact: true })).toBeVisible();
    await expect(
      page.getByText(
        `تیکت #${ticket.ticket_code} به واحد شما ارجاع شد - موضوع: ${subject}`,
        { exact: true },
      ),
    ).toBeVisible();

    const update = waitForLivewire(page);
    const navigated = page.waitForURL('**/tickets/inbox', { timeout: 15000 });
    await page.getByText('تیکت ارجاع شد', { exact: true }).click();
    await update;
    await navigated;

    const persisted = rowById(stateOf(nCodeA), notification.id);
    expect(persisted?.is_read).toBe(true);
    expect(persisted?.read_at).not.toBeNull();

    const bUnread = stateOf(nCodeB).notifications.find((row) => row.type === 'ticket_created');
    expect(bUnread?.is_read).toBe(false);
    expect(bUnread?.read_at).toBeNull();

    const aCountRes = await request.get('/api/notifications/unread-count', {
      headers: authHeader(tokenA),
    });
    expect(await aCountRes.json()).toEqual({ count: 0 });
    const bCountRes = await request.get('/api/notifications/unread-count', {
      headers: authHeader(tokenB),
    });
    expect(await bCountRes.json()).toEqual({ count: 1 });

    // The redirected inbox lists the forwarded ticket (search narrows the
    // seeded table deterministically).
    await expect(page.locator('table').first()).toBeVisible({ timeout: 15000 });
    const searchInput = page.getByPlaceholder('جستجوی کد یا موضوع...');
    await searchInput.fill(ticket.ticket_code);
    await expect(
      page.locator('table').getByText(ticket.ticket_code, { exact: false }).first(),
    ).toBeVisible({ timeout: 15000 });
  });
});
