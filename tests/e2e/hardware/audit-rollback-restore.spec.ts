import { execSync } from 'child_process';
import type { Page, Response } from '@playwright/test';
import { test, expect, login, waitForLivewire, TEST_USER } from '../shared/fixtures';

/**
 * Issue #2388 — hardware audit rollback/restore and cross-unit isolation.
 *
 * Every record used here is created inside the test (a fresh unit, person,
 * user and hardware row) through `tests/e2e/hardware-audit-fixture.php`, so
 * no seeded id or execution order is assumed. Assertions read the database
 * back through the fixture to prove the actual restored value and the exact
 * rollback audit row, not just a toast or an opened modal.
 */

interface HardwareFixture {
  nCode: string;
  userId: number;
  unitId: number;
  nCodeB: string;
  userIdB: number;
  unitIdB: number;
  roleName: string;
  outOfScope: {
    unitId: number;
    personNCode: string;
    liveHardwareId: number;
    livePcName: string;
    updatedAuditId: number;
    deletedHardwareId: number;
    deletedPcName: string;
    deletedCreatedAuditId: number;
  };
}

interface AuditChange {
  field: string;
  old: unknown;
  new: unknown;
}

interface AuditRow {
  id: number;
  hardware_id: number;
  user_id: number | null;
  action: string;
  changes: AuditChange[] | null;
  source: string;
}

interface InspectResult {
  hardware: {
    id: number;
    n_code: string;
    pc_name: string;
    type: string | null;
    cpu: string | null;
    os: string | null;
  } | null;
  audits: AuditRow[];
}

function createFixture(): HardwareFixture {
  const output = execSync(
    `php tests/e2e/hardware-audit-fixture.php create ${JSON.stringify(TEST_USER.password)}`,
    { cwd: process.cwd(), encoding: 'utf-8' },
  );
  return JSON.parse(output.trim()) as HardwareFixture;
}

function inspectHardware(key: string | number): InspectResult {
  const output = execSync(`php tests/e2e/hardware-audit-fixture.php inspect ${key}`, {
    cwd: process.cwd(),
    encoding: 'utf-8',
  });
  return JSON.parse(output.trim()) as InspectResult;
}

async function createHardwareThroughUi(page: Page, nCode: string, pcName: string): Promise<void> {
  await page.getByRole('button', { name: 'افزودن سخت‌افزار' }).click();

  const nCodeInput = page.locator('input[placeholder^="جستجو..."]');
  await expect(nCodeInput).toBeVisible();
  await nCodeInput.fill(nCode);
  await expect(page.locator('div.text-xs.text-success').first()).toBeVisible({ timeout: 10000 });
  await page.locator('input[placeholder^="PC-NAME"]').fill(pcName);

  const saved = waitForLivewire(page);
  await page.getByRole('button', { name: 'ذخیره', exact: true }).click();
  await saved;
  await expect(page.locator('.toast', { hasText: 'ایجاد شد' }).first()).toBeVisible({
    timeout: 10000,
  });
}

async function searchHardware(page: Page, term: string): Promise<void> {
  const searched = waitForLivewire(page);
  await page.locator('input[placeholder*="جستجو در تمام"]').first().fill(term);
  await searched;
}

async function callLivewire(page: Page, method: string, args: unknown[]): Promise<Response> {
  const response = waitForLivewire(page);
  await page.evaluate(
    ({ method, args }) => {
      const lw = (window as unknown as { Livewire?: any }).Livewire;
      if (!lw) throw new Error('Livewire global is missing');
      const anchor = document.querySelector('input[placeholder*="جستجو در تمام"]');
      const root = anchor?.closest('[wire\\:id]');
      const id = root?.getAttribute('wire:id');
      if (!id) throw new Error('Livewire component root is missing');
      const component = lw.find(id);
      if (!component) throw new Error('Livewire component not found');
      component.call(method, ...args);
    },
    { method, args },
  );
  return response;
}

test.describe('hardware audit rollback/restore workflows', () => {
  test('field rollback restores the previous value and records the exact rollback audit row', async ({ page }) => {
    const fixture = createFixture();
    const pcName = `E2E-RB-${Date.now()}`;
    const updatedPcName = `${pcName}-UPDATED`;

    await login(page, fixture.nCode, TEST_USER.password);
    await page.goto('/hardware');
    await page.waitForLoadState('networkidle');

    await createHardwareThroughUi(page, fixture.nCode, pcName);
    const afterCreate = inspectHardware(pcName);
    expect(afterCreate.hardware).not.toBeNull();
    const hardwareId = afterCreate.hardware!.id;
    expect(afterCreate.audits.map((a) => a.action)).toEqual(['created']);

    // Isolate the row, then change pc_name through the inline edit panel.
    await searchHardware(page, pcName);
    await expect(page.locator('table tbody tr')).toHaveCount(1);

    const editOpened = waitForLivewire(page);
    await page.locator('div.hidden.md\\:block button[aria-label="ویرایش سخت‌افزار"]').first().click();
    await editOpened;
    await expect(page.locator('#hardware-edit-panel')).toBeVisible();
    await page.locator('#hardware-edit-panel [wire\\:model="pc_name"]').fill(updatedPcName);

    const editSaved = waitForLivewire(page);
    await page.getByRole('button', { name: 'ذخیره', exact: true }).click();
    await editSaved;
    await expect(page.locator('.toast', { hasText: 'بروزرسانی شد' }).first()).toBeVisible({
      timeout: 10000,
    });

    const afterEdit = inspectHardware(hardwareId);
    expect(afterEdit.hardware!.pc_name).toBe(updatedPcName);
    const updatedAudit = afterEdit.audits.find((a) => a.action === 'updated');
    expect(updatedAudit).toBeDefined();
    expect(updatedAudit!.changes).toEqual(
      expect.arrayContaining([{ field: 'pc_name', old: pcName, new: updatedPcName }]),
    );

    // Open history on the updated row and roll the pc_name change back.
    await searchHardware(page, updatedPcName);
    await expect(page.locator('table tbody tr')).toHaveCount(1);

    const historyOpened = waitForLivewire(page);
    await page.locator('div.hidden.md\\:block button[wire\\:click*="loadHistory"]').first().click();
    await historyOpened;
    await expect(page.locator('body')).toContainText('تاریخچه تغییرات');

    const rollbackBtn = page.locator('button[wire\\:click*="rollbackHistoryField"]').first();
    await expect(rollbackBtn).toBeVisible();
    expect(await rollbackBtn.getAttribute('wire:click')).toContain(
      `rollbackHistoryField(${updatedAudit!.id}, 'pc_name')`,
    );

    page.once('dialog', (dialog) => dialog.accept());
    const rolledBack = waitForLivewire(page);
    await rollbackBtn.click();
    await rolledBack;
    await expect(page.locator('.toast', { hasText: 'بازگردانده شد' }).first()).toBeVisible({
      timeout: 10000,
    });

    // Exact data effect + exact audit row, read back from the database.
    const afterRollback = inspectHardware(hardwareId);
    expect(afterRollback.hardware!.pc_name).toBe(pcName);

    const rollbackAudit = afterRollback.audits[afterRollback.audits.length - 1];
    expect(rollbackAudit.action).toBe('rollback');
    expect(rollbackAudit.hardware_id).toBe(hardwareId);
    expect(rollbackAudit.user_id).toBe(fixture.userId);
    expect(rollbackAudit.source).toBe('web');
    expect(rollbackAudit.changes).toEqual([
      { field: 'pc_name', old: updatedPcName, new: pcName },
    ]);
  });

  test('deleted-record restore recreates the exact row and records the rollback audit row', async ({ page }) => {
    const fixture = createFixture();
    const pcName = `E2E-RS-${Date.now()}`;

    await login(page, fixture.nCode, TEST_USER.password);
    await page.goto('/hardware');
    await page.waitForLoadState('networkidle');

    await createHardwareThroughUi(page, fixture.nCode, pcName);
    const afterCreate = inspectHardware(pcName);
    const hardwareId = afterCreate.hardware!.id;
    const createdAudit = afterCreate.audits.find((a) => a.action === 'created');
    expect(createdAudit).toBeDefined();

    // Delete the row through the UI, then prove it is gone from hardwares.
    await searchHardware(page, pcName);
    await expect(page.locator('table tbody tr')).toHaveCount(1);

    page.once('dialog', (dialog) => dialog.accept());
    const deleted = waitForLivewire(page);
    await page.locator('div.hidden.md\\:block button[aria-label="حذف سخت‌افزار"]').first().click();
    await deleted;
    await expect(page.locator('.toast', { hasText: 'حذف شد' }).first()).toBeVisible({
      timeout: 10000,
    });

    const afterDelete = inspectHardware(hardwareId);
    expect(afterDelete.hardware).toBeNull();
    expect(afterDelete.audits[afterDelete.audits.length - 1].action).toBe('deleted');

    // Restore from the trash modal.
    const trashOpened = waitForLivewire(page);
    await page.locator('button[wire\\:click*="loadDeletedHardware"]').first().click();
    await trashOpened;

    const trashModal = page.locator('dialog.modal', { hasText: 'سخت‌افزارهای حذف شده' });
    await expect(trashModal).toHaveClass(/modal-open/);
    const trashRow = trashModal.locator('tr', { hasText: pcName });
    await expect(trashRow).toHaveCount(1);

    const restoreBtn = trashRow.locator('button[wire\\:click*="restoreRecord"]').first();
    await expect(restoreBtn).toBeVisible();
    expect(await restoreBtn.getAttribute('wire:click')).toContain(
      `restoreRecord(${createdAudit!.id})`,
    );

    const restored = waitForLivewire(page);
    await restoreBtn.click();
    await restored;
    await expect(page.locator('.toast', { hasText: 'با موفقیت بازگردانده شد' }).first()).toBeVisible({
      timeout: 10000,
    });

    // The restored row reuses the original id and field values, and the
    // restore logs a rollback audit entry with the deleted sentinel.
    const afterRestore = inspectHardware(hardwareId);
    expect(afterRestore.hardware).not.toBeNull();
    expect(afterRestore.hardware!.id).toBe(hardwareId);
    expect(afterRestore.hardware!.pc_name).toBe(pcName);
    expect(afterRestore.hardware!.n_code).toBe(fixture.nCode);

    const restoreAudit = afterRestore.audits[afterRestore.audits.length - 1];
    expect(restoreAudit.action).toBe('rollback');
    expect(restoreAudit.hardware_id).toBe(hardwareId);
    expect(restoreAudit.user_id).toBe(fixture.userId);
    expect(restoreAudit.source).toBe('web');
    expect(restoreAudit.changes).toEqual(
      expect.arrayContaining([
        { field: 'pc_name', old: 'حذف شده', new: pcName },
        { field: 'n_code', old: 'حذف شده', new: fixture.nCode },
      ]),
    );
  });

  test('a user without scope cannot audit or restore another unit’s record', async ({ page, browser }) => {
    const fixture = createFixture();
    const other = fixture.outOfScope;

    await login(page, fixture.nCode, TEST_USER.password);
    await page.goto('/hardware');
    await page.waitForLoadState('networkidle');

    // The other unit's live record is not in this user's list.
    await searchHardware(page, other.livePcName);
    await expect(page.locator('body')).not.toContainText(other.livePcName);
    await expect(page.locator('table tbody tr')).toHaveCount(0);

    const before = inspectHardware(other.liveHardwareId);
    expect(before.hardware!.cpu).toBe('B-CHANGED');
    const auditCountBefore = before.audits.length;

    // Direct rollback of the foreign audit must be refused server-side.
    const rollbackResponse = await callLivewire(page, 'rollbackHistoryField', [
      other.updatedAuditId,
      'cpu',
    ]);
    expect(rollbackResponse.status()).toBe(200);
    await expect(
      page.locator('.toast', { hasText: 'رکورد تاریخچه یافت نشد' }).first(),
    ).toBeVisible({ timeout: 10000 });

    const afterRollbackAttempt = inspectHardware(other.liveHardwareId);
    expect(afterRollbackAttempt.hardware!.cpu).toBe('B-CHANGED');
    expect(afterRollbackAttempt.audits).toHaveLength(auditCountBefore);

    // The other unit's deleted record is neither listed in trash nor restorable.
    const trashOpened = waitForLivewire(page);
    await page.locator('button[wire\\:click*="loadDeletedHardware"]').first().click();
    await trashOpened;
    await expect(page.locator('body')).not.toContainText(other.deletedPcName);

    const deletedBefore = inspectHardware(other.deletedHardwareId);
    expect(deletedBefore.hardware).toBeNull();
    const deletedAuditCountBefore = deletedBefore.audits.length;

    const restoreResponse = await callLivewire(page, 'restoreRecord', [
      other.deletedCreatedAuditId,
    ]);
    expect(restoreResponse.status()).toBe(200);
    await expect(
      page.locator('.toast', { hasText: 'رکورد تاریخچه یافت نشد' }).first(),
    ).toBeVisible({ timeout: 10000 });

    const afterRestoreAttempt = inspectHardware(other.deletedHardwareId);
    expect(afterRestoreAttempt.hardware).toBeNull();
    expect(afterRestoreAttempt.audits).toHaveLength(deletedAuditCountBefore);

    // Positive control: the unit-B user with the matching scope does see it.
    const contextB = await browser.newContext();
    try {
      const pageB = await contextB.newPage();
      await login(pageB, fixture.nCodeB, TEST_USER.password);
      const response = await pageB.goto('/hardware');
      expect(response!.status()).toBe(200);
      await pageB.waitForLoadState('networkidle');
      await searchHardware(pageB, other.livePcName);
      await expect(pageB.locator('table tbody tr')).toHaveCount(1);
      await expect(pageB.locator('table tbody')).toContainText(other.livePcName);
    } finally {
      await contextB.close();
    }
  });
});
