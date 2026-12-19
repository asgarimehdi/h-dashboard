import { execSync } from 'child_process';
import type { Locator, Page } from '@playwright/test';
import { test, expect, login, waitForLivewire, TEST_USER } from '../shared/fixtures';

/**
 * #2387 (audit #2383 finding F-2) — browser coverage for the ticket state
 * machine and cross-unit action/attachment authorization.
 *
 * Derived from App\Services\TicketTransitionService +
 * App\Traits\TicketsInboxFlow + the web inbox actions:
 *   created/forwarded -> accepted   (acceptTicket: assignee + create_ticket)
 *   accepted          -> completed  (submitAction: assignee + manage_unit_tickets)
 *   any open          -> rejected   (rejectTicket: manage_unit_tickets)
 *   any open          -> forwarded  (forward/submitAction: manage_unit_tickets,
 *                                    destination unit must be eligible)
 * Closed tickets (completed/rejected/archived) are terminal.
 *
 * Every test gets its own two independent root units (so neither manager's
 * scope can include the other's unit), a third destination unit, and tickets
 * owned by each unit. Fixtures are created by the PHP helper below and the
 * final server state is read back from the database — never from UI status
 * alone.
 */

interface TicketSummary {
  id: number;
  code: string;
  subject: string;
}

interface AttachmentInfo {
  id: number;
  fileName: string;
  marker: string;
}

interface Fixture {
  suffix: string;
  users: {
    a: { id: number; nCode: string };
    b: { id: number; nCode: string };
  };
  units: {
    a: { id: number; name: string };
    b: { id: number; name: string };
    dest: { id: number; name: string };
  };
  tickets: {
    accept: TicketSummary;
    complete: TicketSummary;
    reject: TicketSummary;
    forward: TicketSummary;
    attachment: TicketSummary & { attachment: AttachmentInfo };
    unitB: TicketSummary & {
      subjectMarker: string;
      contentMarker: string;
      attachment: AttachmentInfo;
    };
  };
}

interface TicketState {
  exists: boolean;
  status?: string;
  unit_id?: number;
  current_assignee_id?: number | null;
  accepted_at?: boolean;
  completed_at?: boolean;
  archived_at?: boolean;
  actions?: string[];
  attachment_count?: number;
}

const FIXTURE_SCRIPT = 'tests/e2e/create-ticket-transition-fixture.php';

function createFixture(): Fixture {
  const suffix = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 10)}`.toLowerCase();
  const output = execSync(`php ${FIXTURE_SCRIPT} ${suffix} "${TEST_USER.password}"`, {
    cwd: process.cwd(),
    encoding: 'utf-8',
  }).trim();

  return JSON.parse(output) as Fixture;
}

function readState(ids: number[]): Record<string, TicketState> {
  const output = execSync(`php ${FIXTURE_SCRIPT} --state ${ids.join(',')}`, {
    cwd: process.cwd(),
    encoding: 'utf-8',
  }).trim();

  return JSON.parse(output) as Record<string, TicketState>;
}

function createToken(nCode: string): string {
  return execSync(`php tests/e2e/create-token.php ${nCode} "tickets:read,tickets:write"`, {
    cwd: process.cwd(),
    encoding: 'utf-8',
  }).trim();
}

async function openInboxRow(page: Page, code: string, extraQuery = ''): Promise<Locator> {
  await page.goto(`/tickets/inbox?search=${encodeURIComponent(code)}${extraQuery}`);
  await page.waitForLoadState('networkidle');

  const row = page.locator('table tbody tr', { hasText: code }).first();
  await expect(row).toBeVisible({ timeout: 10000 });

  return row;
}

test.describe('ticket transitions and cross-unit authorization (#2387)', () => {
  let fx: Fixture;

  test.beforeEach(() => {
    // Fresh fixture per test: unit A, unit B and the destination are unique
    // root units, so parallel workers and retries never share state.
    fx = createFixture();
  });

  test('accept moves a created ticket to accepted', async ({ page }) => {
    await login(page, fx.users.a.nCode, TEST_USER.password);
    const row = await openInboxRow(page, fx.tickets.accept.code);

    const update = waitForLivewire(page);
    await row.getByRole('button', { name: 'پذیرش تیکت' }).click();
    await update;

    // Accepted is no longer in the default «در انتظار» (created/forwarded)
    // list, so the row leaves the table on the same render.
    await expect(page.locator('table tbody tr', { hasText: fx.tickets.accept.code })).toHaveCount(0);

    const state = readState([fx.tickets.accept.id])[String(fx.tickets.accept.id)];
    expect(state.exists).toBe(true);
    expect(state.status).toBe('accepted');
    expect(state.unit_id).toBe(fx.units.a.id);
    expect(state.current_assignee_id).toBe(fx.users.a.id);
    expect(state.accepted_at).toBe(true);
    expect(state.completed_at).toBe(false);
    expect(state.archived_at).toBe(false);
    expect(state.actions).toEqual(['created', 'accepted']);
  });

  test('complete moves an accepted ticket to completed', async ({ page }) => {
    await login(page, fx.users.a.nCode, TEST_USER.password);
    const row = await openInboxRow(page, fx.tickets.complete.code, '&statusFilter=all');
    const modal = page.locator('dialog.modal[data-model="isCompletionModalOpen"]');

    let update = waitForLivewire(page);
    await row.getByRole('button', { name: 'تکمیل تیکت' }).click();
    await update;
    await expect(modal).toHaveClass(/modal-open/);

    await modal.locator('textarea[wire\\:model="completionNote"]').fill('گزارش نهایی تست E2E');

    update = waitForLivewire(page);
    await modal.getByRole('button', { name: 'تکمیل و بستن', exact: true }).click();
    await update;

    await expect(modal).not.toHaveClass(/modal-open/);
    // statusFilter=all keeps the row visible; the status cell must now read
    // the completed label («پایان یافته»).
    const completedRow = page.locator('table tbody tr', { hasText: fx.tickets.complete.code });
    await expect(completedRow).toContainText('پایان یافته');

    const state = readState([fx.tickets.complete.id])[String(fx.tickets.complete.id)];
    expect(state.exists).toBe(true);
    expect(state.status).toBe('completed');
    expect(state.unit_id).toBe(fx.units.a.id);
    expect(state.current_assignee_id).toBe(fx.users.a.id);
    expect(state.accepted_at).toBe(true);
    expect(state.completed_at).toBe(true);
    expect(state.archived_at).toBe(false);
    expect(state.actions).toEqual(['created', 'accepted', 'completed']);
  });

  test('reject moves an open ticket to rejected', async ({ page }) => {
    await login(page, fx.users.a.nCode, TEST_USER.password);
    const row = await openInboxRow(page, fx.tickets.reject.code);

    page.once('dialog', (dialog) => {
      void dialog.accept();
    });

    const update = waitForLivewire(page);
    await row.getByRole('button', { name: 'رد تیکت' }).click();
    await update;

    // Rejected is also outside the default «در انتظار» list.
    await expect(page.locator('table tbody tr', { hasText: fx.tickets.reject.code })).toHaveCount(0);

    const state = readState([fx.tickets.reject.id])[String(fx.tickets.reject.id)];
    expect(state.exists).toBe(true);
    expect(state.status).toBe('rejected');
    expect(state.unit_id).toBe(fx.units.a.id);
    expect(state.accepted_at).toBe(false);
    expect(state.completed_at).toBe(false);
    expect(state.archived_at).toBe(false);
    expect(state.actions).toEqual(['created', 'rejected']);
  });

  test('forward moves an open ticket to the eligible destination unit', async ({ page }) => {
    await login(page, fx.users.a.nCode, TEST_USER.password);
    const row = await openInboxRow(page, fx.tickets.forward.code);
    const modal = page.locator('dialog.modal[data-model="isCompletionModalOpen"]');

    let update = waitForLivewire(page);
    await row.getByRole('button', { name: 'تکمیل تیکت' }).click();
    await update;
    await expect(modal).toHaveClass(/modal-open/);

    // MaryUI's Input template appends a literal space after the placeholder.
    const unitSearch = modal.locator('input[placeholder^="جستجوی نام واحد"]');
    update = waitForLivewire(page);
    await unitSearch.fill(fx.units.dest.name);
    await update;

    const destination = modal.locator('button[wire\\:click*="selectTargetUnit"]', {
      hasText: fx.units.dest.name,
    });
    await expect(destination).toBeVisible({ timeout: 10000 });

    update = waitForLivewire(page);
    await destination.click();
    await update;
    await expect(modal).toContainText(`مقصد: ${fx.units.dest.name}`);

    update = waitForLivewire(page);
    await modal.getByRole('button', { name: 'تایید و ارجاع', exact: true }).click();
    await update;

    await expect(modal).not.toHaveClass(/modal-open/);
    // The ticket moved out of this user's received inbox (unit scope).
    await expect(page.locator('table tbody tr', { hasText: fx.tickets.forward.code })).toHaveCount(0);

    const state = readState([fx.tickets.forward.id])[String(fx.tickets.forward.id)];
    expect(state.exists).toBe(true);
    expect(state.status).toBe('forwarded');
    expect(state.unit_id).toBe(fx.units.dest.id);
    expect(state.unit_id).not.toBe(fx.units.a.id);
    expect(state.current_assignee_id).toBeNull();
    expect(state.accepted_at).toBe(false);
    expect(state.completed_at).toBe(false);
    expect(state.archived_at).toBe(false);
    expect(state.actions).toEqual(['created', 'forwarded']);
  });

  test('an in-scope attachment is listed and downloadable from the detail modal', async ({ page }) => {
    await login(page, fx.users.a.nCode, TEST_USER.password);
    const ticket = fx.tickets.attachment;

    await page.goto(`/tickets/inbox?highlight=${ticket.id}`);
    await page.waitForLoadState('networkidle');

    // Two Livewire components on the page each expose a `showModal`; the
    // detail dialog is the one titled «جزئیات تیکت» (the other is comments).
    const modal = page
      .locator('dialog.modal[data-model="showModal"]')
      .filter({ hasText: 'جزئیات تیکت' });
    await expect(modal).toHaveClass(/modal-open/);

    const link = modal.locator(`a[href*="/tickets/${ticket.id}/attachments/${ticket.attachment.id}"]`);
    await expect(link).toBeVisible();
    await expect(link).toContainText(ticket.attachment.fileName);

    const href = await link.getAttribute('href');
    expect(href).toBeTruthy();

    // Use the path from the rendered link so the request shares the browser's
    // session cookie on the E2E base URL regardless of APP_URL host.
    const downloadPath = new URL(href as string, page.url()).pathname;
    const response = await page.request.get(downloadPath);
    expect(response.status()).toBe(200);
    expect(response.headers()['cache-control']).toContain('no-store');
    expect(await response.text()).toBe(ticket.attachment.marker);
  });

  test('unit A cannot view, act on, or download unit B ticket or attachment', async ({
    page,
    request,
  }) => {
    await login(page, fx.users.a.nCode, TEST_USER.password);

    const b = fx.tickets.unitB;
    const token = createToken(fx.users.a.nCode);
    const headers = { Authorization: `Bearer ${token}` };

    // API read: out of scope is 404 and must not leak identifiers or content.
    const apiView = await request.get(`/api/tickets/${b.id}`, { headers });
    expect(apiView.status()).toBe(404);
    const apiViewText = await apiView.text();
    expect(apiViewText).not.toContain(b.code);
    expect(apiViewText).not.toContain(b.subjectMarker);
    expect(apiViewText).not.toContain(b.contentMarker);

    // API list stays scoped to unit A as well.
    const apiList = await request.get('/api/tickets?per_page=100', { headers });
    expect(apiList.status()).toBe(200);
    const apiListText = await apiList.text();
    expect(apiListText).not.toContain(b.code);
    expect(apiListText).not.toContain(b.subjectMarker);

    // API writes: every transition is 403 and leaks nothing.
    const attempts: Array<{ action: string; data?: Record<string, unknown> }> = [
      { action: 'accept' },
      { action: 'complete' },
      { action: 'reject' },
      { action: 'forward', data: { unit_id: fx.units.dest.id, note: 'cross-unit attempt' } },
    ];

    for (const attempt of attempts) {
      const response = await request.post(`/api/tickets/${b.id}/${attempt.action}`, {
        headers,
        data: attempt.data ?? {},
      });

      expect(response.status(), `${attempt.action} must be refused across units`).toBe(403);
      const body = await response.text();
      expect(body).toContain('Unit not accessible.');
      expect(body).not.toContain(b.code);
      expect(body).not.toContain(b.subjectMarker);
      expect(body).not.toContain(b.contentMarker);
      expect(body).not.toContain(b.attachment.marker);
    }

    // API attachment download: out of scope is 404 with no file bytes.
    const apiAttachment = await request.get(
      `/api/tickets/${b.id}/attachments/${b.attachment.id}`,
      { headers },
    );
    expect(apiAttachment.status()).toBe(404);
    const apiAttachmentText = await apiAttachment.text();
    expect(apiAttachmentText).not.toContain(b.attachment.marker);
    expect(apiAttachmentText).not.toContain(b.subjectMarker);
    expect(apiAttachmentText).not.toContain(b.contentMarker);

    // Browser read attempt via the real highlight/deep-link path: the modal
    // never opens and no unit-B content is rendered.
    await page.goto(`/tickets/inbox?highlight=${b.id}`);
    await page.waitForLoadState('networkidle');
    const detailModal = page
      .locator('dialog.modal[data-model="showModal"]')
      .filter({ hasText: 'جزئیات تیکت' });
    await expect(detailModal).not.toHaveClass(/modal-open/);
    const inboxText = await page.locator('body').innerText();
    expect(inboxText).not.toContain(b.code);
    expect(inboxText).not.toContain(b.subjectMarker);
    expect(inboxText).not.toContain(b.contentMarker);

    // Browser attachment download attempt: 403 and no file bytes.
    const downloadResponse = await page.goto(`/tickets/${b.id}/attachments/${b.attachment.id}`);
    expect(downloadResponse?.status()).toBe(403);
    const downloadText = await page.locator('body').innerText();
    expect(downloadText).not.toContain(b.attachment.marker);
    expect(downloadText).not.toContain(b.subjectMarker);
    expect(downloadText).not.toContain(b.contentMarker);

    // The refused attempts left unit B's ticket untouched.
    const state = readState([b.id])[String(b.id)];
    expect(state.exists).toBe(true);
    expect(state.status).toBe('created');
    expect(state.unit_id).toBe(fx.units.b.id);
    expect(state.current_assignee_id).toBe(fx.users.b.id);
    expect(state.accepted_at).toBe(false);
    expect(state.completed_at).toBe(false);
    expect(state.archived_at).toBe(false);
    expect(state.actions).toEqual(['created']);
    expect(state.attachment_count).toBe(1);
  });
});
