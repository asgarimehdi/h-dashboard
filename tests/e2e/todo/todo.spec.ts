import type { Page } from '@playwright/test';
import { test, expect, login, waitForLivewire, waitForToast } from '../shared/fixtures';

/**
 * E2E tests for the Todo (تسک) calendar page.
 * Covers: page load, create, toggle, delete via Livewire modal.
 */

test.describe('todo calendar', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
    await page.goto('/todo');
    await page.waitForLoadState('networkidle');
  });

  /**
   * #2081: FullCalendar v7 renders every event as `role="button"` (with the
   * event title as its accessible name). A title that happens to contain a
   * label like «ذخیره» therefore collides with
   * `getByRole('button', { name: 'ذخیره' })`, whose string match is
   * substring-based: the seeded «تنظیم نرخ ذخیره‌سازی لاگ‌ها» event made two of
   * these tests fail non-deterministically. Scope modal controls to the open
   * `<dialog>` — the events live outside it.
   */
  const openModal = (page: Page) =>
    page
      .locator('dialog[open]')
      .filter({ has: page.locator('input[wire\\:model="title"]') });

  test('todo page loads with calendar', async ({ page }) => {
    // Page header should show the title
    await expect(page.locator('text=تقویم سازمانی')).toBeVisible();
    // Calendar container should be present
    await expect(page.locator('#calendar')).toBeVisible();
    // "تسک جدید" button should be visible
    await expect(page.getByRole('button', { name: 'تسک جدید' })).toBeVisible();
  });

  /**
   * #2081: this page used to load the vendored 6.x `.global.min.js`; v7 is an
   * npm dependency rendered as a dynamic Vite chunk. A visible `#calendar`
   * proves only that the container exists — these assertions prove the v7
   * calendar actually mounted, in Persian, with an RTL month grid.
   */
  test('renders the v7 month grid in Persian', async ({ page }) => {
    await page.waitForFunction(
      () => !!(window as unknown as Record<string, unknown>).calendarInstance,
    );

    const calendar = page.locator('#calendar');
    const table = calendar.getByRole('table');
    await expect(table).toBeVisible();

    // v7's `dayGridMonth` is `fixedWeekCount: true` → six rows of seven cells.
    await expect(table.getByRole('cell')).toHaveCount(42);

    // The `fa` locale drives the weekday headers, and `direction: 'rtl'` the
    // document direction.
    await expect(table.getByRole('columnheader').first()).toContainText('شنبه');
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');

    // v7's toolbar view switchers are tabs; the page's own labels survive as
    // the `monthText`/`weekTextLong`/`dayText` overrides.
    await expect(calendar.getByRole('tab', { name: /ماهانه/ })).toBeVisible();
    await expect(calendar.getByRole('tab', { name: /هفتگی/ })).toBeVisible();
    await expect(calendar.getByRole('tab', { name: /روزانه/ })).toBeVisible();

    // Week/day views share the same instance and grid machinery.
    await calendar.getByRole('tab', { name: /هفتگی/ }).click();
    await expect
      .poll(() =>
        page.evaluate(
          () =>
            (window as unknown as Record<string, { view: { type: string } }>)
              .calendarInstance?.view.type,
        ),
      )
      .toBe('timeGridWeek');
  });

  /**
   * #2081: the whole point of the dynamic `import()` is that the ~313 KB v7
   * chunk (plus its 17 KB CSS) never rides the eager bundle. A fresh browser
   * context (empty HTTP cache) guarantees the chunk request has to hit the
   * network, so the assertion cannot pass because of a cached response.
   */
  test('loads the v7 chunk on /todo only', async ({ browser }) => {
    const context = await browser.newContext();
    const fresh = await context.newPage();
    const chunkRequests: string[] = [];
    fresh.on('request', (request) => {
      if (request.url().includes('todo-calendar-fullcalendar')) {
        chunkRequests.push(request.url());
      }
    });

    try {
      await login(fresh);
      expect(chunkRequests).toHaveLength(0);

      await fresh.goto('/dashboard');
      await fresh.waitForLoadState('networkidle');
      expect(chunkRequests).toHaveLength(0);

      await fresh.goto('/todo');
      await fresh.waitForFunction(
        () => !!(window as unknown as Record<string, unknown>).calendarInstance,
      );
      expect(chunkRequests.some((url) => url.endsWith('.js'))).toBe(true);
    } finally {
      await context.close();
    }
  });

  test('can open create modal', async ({ page }) => {
    await page.getByRole('button', { name: 'تسک جدید' }).click();
    const modal = openModal(page);
    // Modal should appear with title input
    await expect(modal.locator('input[wire\\:model="title"]')).toBeVisible();
    // Save button should be visible
    await expect(modal.getByRole('button', { name: 'ذخیره', exact: true })).toBeVisible();
    // Cancel button should be visible
    await expect(modal.getByRole('button', { name: 'لغو', exact: true })).toBeVisible();
  });

  test('can create a todo via modal', async ({ page }) => {
    await page.getByRole('button', { name: 'تسک جدید' }).click();
    await page.waitForTimeout(500);

    // Fill title
    await page.locator('input[wire\\:model="title"]').fill('تست E2E تسک');

    // Fill start date — input is readonly (Jalali date picker), so set value via JS
    // and trigger Livewire's wire:model.live binding
    const startDateInput = page.locator('input[data-jdp]').first();
    const dateUpdate = waitForLivewire(page);
    await startDateInput.evaluate((el) => {
      const input = el as HTMLInputElement;
      // Set the native value
      const nativeInputValueSetter = Object.getOwnPropertyDescriptor(
        window.HTMLInputElement.prototype, 'value'
      )!.set!;
      nativeInputValueSetter.call(input, '1405/07/01');
      // Dispatch events that wire:model.live / Alpine.js listens to
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await dateUpdate;

    // Fill start time
    const startTimeInput = page.locator('input[type="time"]').first();
    await startTimeInput.fill('09:00');

    // Submit
    const save = waitForLivewire(page);
    await openModal(page).getByRole('button', { name: 'ذخیره', exact: true }).click();

    // Wait for Livewire to complete and toast to appear
    await save;
    await waitForToast(page, 'با موفقیت ذخیره شد');
  });

  test('can open and close modal', async ({ page }) => {
    await page.getByRole('button', { name: 'تسک جدید' }).click();
    const modal = openModal(page);
    await expect(modal.locator('input[wire\\:model="title"]')).toBeVisible();

    // Close via cancel button
    await modal.getByRole('button', { name: 'لغو', exact: true }).click();
    await page.waitForTimeout(500);

    // Modal should be hidden
    await expect(page.locator('input[wire\\:model="title"]')).not.toBeVisible();
  });

  /**
   * Issue #891 (behavioural half): the calendar used to return
   * `{ html: ... }` from `eventContent`, which FullCalendar assigns through
   * `dangerouslySetInnerHTML`, so a user-controlled title was executed as
   * markup in every viewer's browser.
   *
   * The Feature test can only assert the raw-HTML path is absent from the
   * source; this runs the real `eventContent` in Chromium and checks what the
   * browser actually did with a hostile title — it must become text, never a
   * node. `window.calendarInstance` is exposed by the component, so the hook
   * is invoked directly with a synthetic event.
   */
  test('a hostile todo title renders as text, never as markup', async ({ page }) => {
    await page.waitForFunction(() => !!(window as unknown as Record<string, unknown>).calendarInstance);

    const result = await page.evaluate(() => {
      const payload = '<img src=x onerror="window.__xssFired=1">';
      const calendar = (window as unknown as Record<string, unknown>).calendarInstance as {
        getOption: (name: string) => (arg: unknown) => { domNodes: HTMLElement[] };
      };
      const hook = calendar.getOption('eventContent');

      type Probe = {
        injectedElements: number;
        rawTagsInDom: boolean;
        textPreserved: boolean;
      };
      const out: Record<string, Probe> = {};

      for (const type of ['todo', 'ticket']) {
        const nodes = hook({
          event: {
            id: type === 'todo' ? 'todo-42' : 'ticket-42',
            title: type === 'todo' ? payload : '🎫 ' + payload,
            extendedProps: { type, is_completed: false, status: payload },
          },
          timeText: payload,
        }).domNodes;

        const wrapper = document.createElement('div');
        nodes.forEach((n: HTMLElement) => wrapper.appendChild(n));
        document.body.appendChild(wrapper);

        out[type] = {
          // Anything that became an ELEMENT is the bug; text is the goal.
          injectedElements: wrapper.querySelectorAll('img, script, iframe, svg image').length,
          rawTagsInDom: wrapper.innerHTML.includes('<img') || wrapper.innerHTML.includes('<script'),
          textPreserved: wrapper.textContent.includes(payload),
        };
        wrapper.remove();
      }
      return out;
    });

    expect(result.todo.injectedElements).toBe(0);
    expect(result.todo.rawTagsInDom).toBe(false);
    expect(result.todo.textPreserved).toBe(true);

    expect(result.ticket.injectedElements).toBe(0);
    expect(result.ticket.rawTagsInDom).toBe(false);
    expect(result.ticket.textPreserved).toBe(true);

    // And nothing executed while we were building it.
    const fired = await page.evaluate(
      () => (window as unknown as Record<string, unknown>).__xssFired ?? 0
    );
    expect(fired).toBe(0);
  });
});
