import { execSync } from 'child_process';
import type { Locator, Page } from '@playwright/test';
import { test, expect, login, waitForLivewire, TEST_USER } from '../shared/fixtures';

/**
 * Issue #2408 — selected role/permission labels in the edit forms.
 *
 * CspChoicesOffline bound the selected-chip label with
 * `x-text="option?.{{ $optionLabel }}"`. Livewire's CSP-safe Alpine parser
 * tokenises `?.` as `?` + `.` and rejects the dangling dot, so the label
 * binding failed silently and only the remove icon rendered. The chip now
 * calls the CSP-safe `optionLabel(option)` factory method.
 *
 * These browser tests assert the visible chip text (not just model state) on:
 * - /roles edit: selected permissions
 * - /users edit: selected roles and direct permissions
 * plus newly selected labels, single-chip removal preserving siblings, option
 * search filtering, and role-edit persistence through the real save path.
 */

interface LabelFixture {
  roleName: string;
  roleLabel: string;
  roleId: number;
  adminNCode: string;
  nCode: string;
  userId: number;
  alpha: { name: string; label: string };
  beta: { name: string; label: string };
  gamma: { name: string; label: string };
}

interface RoleInspect {
  role: string;
  label: string | null;
  permissions: string[];
}

function createFixture(): LabelFixture {
  const output = execSync(
    `php tests/e2e/create-choice-labels-fixture.php create ${JSON.stringify(TEST_USER.password)}`,
    { cwd: process.cwd(), encoding: 'utf-8' },
  );
  return JSON.parse(output.trim()) as LabelFixture;
}

function inspectRole(roleName: string): RoleInspect {
  const output = execSync(`php tests/e2e/create-choice-labels-fixture.php inspect ${roleName}`, {
    cwd: process.cwd(),
    encoding: 'utf-8',
  });
  return JSON.parse(output.trim()) as RoleInspect;
}

function choicesRoot(scope: Locator, model: string): Locator {
  return scope.locator(`[data-model="${model}"]`).first();
}

async function chipLabels(root: Locator): Promise<string[]> {
  return root
    .locator('.mary-choices-element')
    .evaluateAll((els) => els.map((el) => (el.textContent || '').replace(/\s+/g, ' ').trim()));
}

async function expectChipLabels(root: Locator, expected: string[]): Promise<void> {
  const want = [...expected].sort().join('|');
  await expect
    .poll(async () => (await chipLabels(root)).sort().join('|'), {
      message: `selected chip labels should be ${JSON.stringify(expected)}`,
    })
    .toBe(want);
}

async function pickOption(page: Page, root: Locator, label: string): Promise<void> {
  await root.locator('label[x-ref="container"]').first().click();
  const input = root.locator('input[x-ref="searchInput"]').first();
  await input.fill('');
  await input.pressSequentially(label);

  const option = root.locator(`[search-value="${label}"]`).first();
  await expect(option).toBeVisible();

  const changed = waitForLivewire(page);
  await option.click();
  await changed;

  await expect(root.locator('.mary-choices-element', { hasText: label })).toBeVisible();
}

async function removeChip(page: Page, root: Locator, label: string): Promise<void> {
  const chip = root.locator('.mary-choices-element', { hasText: label });
  await expect(chip).toHaveCount(1);

  const changed = waitForLivewire(page);
  await chip.locator('svg').click();
  await changed;

  await expect(root.locator('.mary-choices-element', { hasText: label })).toHaveCount(0);
}

async function openRoleEditor(page: Page, roleLabel: string): Promise<Locator> {
  await page.goto('/roles');
  await page.waitForLoadState('networkidle');

  const row = page.locator('tbody tr', { hasText: roleLabel });
  if ((await row.count()) === 0) {
    const searched = waitForLivewire(page);
    await page.locator('.breadcrumbs input').first().fill(roleLabel);
    await searched;
  }
  await expect(row).toHaveCount(1);

  const opened = waitForLivewire(page);
  await row.locator('button[wire\\:click*="editRole"]').first().click();
  await opened;

  const modal = page.locator('dialog.modal', {
    has: page.locator('input[wire\\:model="name"]'),
  });
  await expect(modal).toHaveClass(/modal-open/);
  return modal;
}

async function openUserEditor(page: Page, nCode: string): Promise<Locator> {
  await page.goto('/users');
  await page.waitForLoadState('networkidle');

  const row = page.locator('tbody tr', { hasText: nCode });
  if ((await row.count()) === 0) {
    const searched = waitForLivewire(page);
    await page.locator('input[wire\\:model\\.live\\.debounce="search"]').fill(nCode);
    await searched;
  }
  await expect(row).toHaveCount(1);

  const opened = waitForLivewire(page);
  await row.locator('button[wire\\:click^="edit("]').first().click();
  await opened;

  await expect(page.locator('body')).toContainText('ویرایش کاربر');
  return page.locator('body');
}

test.describe('RBAC — selected role/permission labels (#2408)', () => {
  test('/roles edit renders selected permission labels, keeps them after add/remove, and persists', async ({
    page,
  }) => {
    const fixture = createFixture();
    await login(page, fixture.adminNCode, TEST_USER.password);

    const modal = await openRoleEditor(page, fixture.roleLabel);
    const permissions = choicesRoot(modal, 'permissions');

    await expectChipLabels(permissions, [fixture.alpha.label, fixture.beta.label]);

    // Search still filters options by label, then a newly selected option
    // renders its own visible label after the Livewire round-trip.
    await pickOption(page, permissions, fixture.gamma.label);
    await expectChipLabels(permissions, [fixture.alpha.label, fixture.beta.label, fixture.gamma.label]);

    await modal.locator('input[wire\\:model="name"]').click();
    await removeChip(page, permissions, fixture.alpha.label);
    await expectChipLabels(permissions, [fixture.beta.label, fixture.gamma.label]);

    // Persist the change: the removal of alpha and addition of gamma both save,
    // beta is untouched.
    const saved = waitForLivewire(page);
    await modal.locator('button[type="submit"]').click();
    await saved;

    const passwordModal = page.locator('dialog.modal', {
      has: page.locator('input[wire\\:model="confirmPassword"]'),
    });
    await expect(passwordModal).toHaveClass(/modal-open/);
    await passwordModal.locator('input[wire\\:model="confirmPassword"]').fill(TEST_USER.password);

    const confirmed = waitForLivewire(page);
    await passwordModal.getByRole('button', { name: 'تأیید و ذخیره', exact: true }).click();
    await confirmed;

    expect(inspectRole(fixture.roleName).permissions.sort()).toEqual([fixture.beta.name, fixture.gamma.name].sort());
  });

  test('/users edit renders selected role and direct-permission labels and keeps siblings on remove', async ({
    page,
  }) => {
    const fixture = createFixture();
    await login(page, fixture.adminNCode, TEST_USER.password);

    const form = await openUserEditor(page, fixture.nCode);
    const roles = choicesRoot(form, 'role_ids');
    const permissions = choicesRoot(form, 'user_permissions');
    // The body is the scope because both choices roots live in the edit form.

    await expectChipLabels(roles, [fixture.roleLabel]);
    await expectChipLabels(permissions, [fixture.gamma.label]);

    // Newly selected direct permission shows its label after re-render.
    await pickOption(page, permissions, fixture.alpha.label);
    await expectChipLabels(permissions, [fixture.alpha.label, fixture.gamma.label]);

    // Closing the dropdown keeps clicks on the selected chips unobstructed.
    await page.locator('h3', { hasText: 'ویرایش کاربر' }).click();
    await removeChip(page, permissions, fixture.gamma.label);

    await expectChipLabels(permissions, [fixture.alpha.label]);
    await expectChipLabels(roles, [fixture.roleLabel]);
  });
});
