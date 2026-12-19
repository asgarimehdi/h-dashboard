import { test, expect, login, waitForLivewire } from '../shared/fixtures';

/**
 * Plan 008 — Hardware audit trail (history modal)
 * Probed DOM facts:
 * - Desktop table rows: "تاریخچه" icon button (wire:click=loadHistory(id)) — icon-only
 *   on the desktop table, but a labelled "تاریخچه" button on mobile cards (md:hidden).
 * - Modal title "تاریخچه تغییرات" with filter chips (همه/ایجاد/ویرایش/حذف/علامت گروهی/حذف گروهی/بازگردانی)
 * - Empty state: "تاریخچه‌ای ثبت نشده است."
 *
 * NOTE: rollback/restore mutations are covered by the self-contained
 * `audit-rollback-restore.spec.ts` (issue #2388) using records created inside
 * each test, so no seeded id or execution order is assumed here.
 */

test.describe('hardware audit trail', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
    await page.goto('/hardware');
    await page.waitForLoadState('networkidle');
  });

  test('history modal opens with title and content', async ({ page }) => {
    // Scope to the DESKTOP table (mobile cards are md:hidden and not clickable).
    const historyBtn = page.locator('div.hidden.md\\:block button[wire\\:click*="loadHistory"]').first();
    const history = waitForLivewire(page);
    await historyBtn.click();
    await history;

    await expect(page.locator('body')).toContainText('تاریخچه تغییرات');
    await expect(page.locator('body')).toContainText(/تاریخچه‌ای ثبت نشده است|ایجاد|ویرایش|حذف/);
  });

  test('history modal × closes and persists the closed state', async ({ page }) => {
    const historyBtn = page.locator('div.hidden.md\\:block button[wire\\:click*="loadHistory"]').first();
    const opened = waitForLivewire(page);
    await historyBtn.click();
    await opened;

    // /hardware also renders an always-present (closed) help dialog from
    // _toolbar.blade.php, so scope by title instead of a bare `dialog.modal`.
    const modal = page.locator('dialog.modal', { hasText: 'تاریخچه تغییرات' });
    await expect(modal).toHaveClass(/modal-open/);

    const closed = waitForLivewire(page);
    await modal.locator('.modal-box > form[method="dialog"] button').click();
    await closed;
    await expect(page.locator('dialog.modal.modal-open')).toHaveCount(0);

    // Reopening proves showHistoryModal really became false (audit-modal.blade.php
    // renders under @if), not just that the dialog lost its class.
    const reopened = waitForLivewire(page);
    await historyBtn.click();
    await reopened;
    await expect(page.locator('dialog.modal', { hasText: 'تاریخچه تغییرات' })).toHaveClass(/modal-open/);
  });

  test('history modal shows action filter chips', async ({ page }) => {
    const history = waitForLivewire(page);
    await page.locator('div.hidden.md\\:block button[wire\\:click*="loadHistory"]').first().click();
    await history;
    for (const chip of ['همه', 'ایجاد', 'ویرایش', 'حذف', 'بازگردانی']) {
      await expect(page.locator('body')).toContainText(chip);
    }
  });
});
