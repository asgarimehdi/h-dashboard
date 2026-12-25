import { test, expect, login } from '../shared/fixtures';

/**
 * #1263 — the help button must open a populated modal.
 *
 * The modal body is server-gated (#1166), so the button has to commit
 * `showHelpModal = true` through Livewire (`$set`) instead of assigning
 * `$wire.showHelpModal = true`, which never sends a request and leaves the
 * dialog empty forever.
 */

const HELP_BUTTON = 'button[title="راهنما"]';
const MODAL = 'dialog.modal';
// Two .space-y-6 nodes live inside the dialog (the wrapper + the content
// file's own root); pin the wrapper so the locator stays unambiguous.
const MODAL_BODY = 'dialog.modal .space-y-6.text-right';
const CLOSE_ICON = 'dialog.modal .modal-box > form[method="dialog"] button';

test.describe('help modal', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
  });

  test('opens with the dashboard body and reopens after closing', async ({ page }) => {
    await page.goto('/dashboard');

    // #1166: the body is not shipped while the modal is closed.
    await expect(page.locator(MODAL_BODY)).toHaveCount(0);

    await page.locator(HELP_BUTTON).first().click();
    await expect(page.locator(MODAL)).toHaveClass(/modal-open/);
    await expect(page.locator(MODAL_BODY)).toBeVisible();
    await expect(page.locator(MODAL_BODY)).toContainText('داشبورد مدیریت اطلاعات سلامت');

    // ✕ closes client-side; the dialog must actually close.
    await page.locator(CLOSE_ICON).first().click();
    await expect(page.locator(MODAL)).not.toHaveClass(/modal-open/);

    // Reopening must bring the body back through a fresh server round-trip.
    await page.locator(HELP_BUTTON).first().click();
    await expect(page.locator(MODAL)).toHaveClass(/modal-open/);
    await expect(page.locator(MODAL_BODY)).toBeVisible();
    await expect(page.locator(MODAL_BODY)).toContainText('داشبورد مدیریت اطلاعات سلامت');
  });

  test('Escape closes the help modal', async ({ page }) => {
    await page.goto('/dashboard');
    await page.locator(HELP_BUTTON).first().click();
    await expect(page.locator(MODAL)).toHaveClass(/modal-open/);
    await expect(page.locator(MODAL_BODY)).toBeVisible();

    await page.keyboard.press('Escape');

    // Required: the dialog's own state must change.
    await expect(page.locator(MODAL)).not.toHaveClass(/modal-open/);
    // Recommended: the body is server-gated (#1166); a client-only close that
    // never reaches the server would leave it in the DOM.
    await expect(page.locator(MODAL_BODY)).toHaveCount(0);
  });

  test('shows the fallback for a section without a content file', async ({ page }) => {
    await page.goto('/dashboard');
    await page.locator(HELP_BUTTON).first().click();
    await expect(page.locator(MODAL_BODY)).toBeVisible();

    // The help-open listener lives on `document`, so dispatch there.
    // `__unknown__` is a synthetic value that is never registered in
    // `config/help.sections` — Phase 2 makes `disease` a real section.
    await page.evaluate(() => {
      document.dispatchEvent(new CustomEvent('help-open', { detail: { section: '__unknown__' } }));
    });

    await expect(page.getByText('راهنمای این بخش در دسترس نیست')).toBeVisible();
  });

  test('/map opens a populated help modal from the shared header', async ({ page }) => {
    // #2452: the help button lives in the shared page header, above the
    // `wire:ignore` map subtree. #1535: the help modal must stay outside that
    // subtree, or the server-gated body is never inserted and the dialog opens
    // empty — which is exactly what this pins.
    await page.goto('/map');

    await page.locator(HELP_BUTTON).first().click();

    // This page also renders the "جزئیات واحد" dialog, so `dialog.modal` is not
    // unique here; the help dialog is the one titled «راهنما».
    const dialog = page.locator('dialog.modal').filter({ hasText: 'راهنما' });
    await expect(dialog).toHaveClass(/modal-open/);

    const body = dialog.locator('.space-y-6.text-right');
    await expect(body).toBeVisible();

    // The heading is the section assertion: every content body ships in the
    // open response, but only the active one is rendered by its `x-if`
    // template, so a fallback (unknown section) or a wrong `data-section` both
    // fail right here. Don't assert the fallback text is absent — it lives in an
    // `x-show` node and is therefore always in the DOM.
    await expect(body).toContainText('نقشه‌های تعاملی و تحلیل مکانی');
  });

  test('opens the maintenance section on /maintenance, not the dashboard body', async ({ page }) => {
    await page.goto('/maintenance');

    await page.locator(HELP_BUTTON).first().click();
    await expect(page.locator(MODAL)).toHaveClass(/modal-open/);
    await expect(page.locator(MODAL_BODY)).toBeVisible();
    await expect(page.locator(MODAL_BODY)).toContainText('سررسید و تیکت خودکار');
    await expect(page.locator(MODAL_BODY)).not.toContainText('داشبورد مدیریت اطلاعات سلامت');
  });

  test('follows wire:navigate and opens the target page section', async ({ page }) => {
    await page.goto('/dashboard');

    // "جستجوی کلی" is a top-level sidebar link, so it is visible without
    // expanding a submenu; it still exercises the wire:navigate swap.
    // `hasText` skips the two mobile-only /search links in the header.
    await page.locator('a[href="/search"][wire\\:navigate]', { hasText: 'جستجوی کلی' }).click();
    await page.waitForURL('**/search');

    await page.locator(HELP_BUTTON).first().click();
    await expect(page.locator(MODAL_BODY)).toBeVisible();
    await expect(page.locator(MODAL_BODY)).toContainText('جستجوی کلی');
  });
});
