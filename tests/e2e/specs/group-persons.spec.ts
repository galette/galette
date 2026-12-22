/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Members and managers table on the group edition form
 */

import { type Page } from '@playwright/test';
import { test, expect } from '../fixtures/auth.fixture';
import { axeBuilder, formatViolations } from '../fixtures/a11y.fixture';
import { GroupListPage } from '../pages/GroupListPage';
import { RowActionsHelper } from '../helpers/row-actions';

/**
 * Open the edition form of the first group of the list
 */
async function editFirstGroup(page: Page): Promise<void> {
  const listPage = new GroupListPage(page);
  await listPage.goto();
  await RowActionsHelper.click(listPage.getGroupRows().first(), 'a[href*="/group/edit/"]');
  await expect(page).toHaveURL(/\/group\/edit\/\d+/);
  await expect(page.locator('#group_persons_list')).toBeVisible();
}

test.describe('Group persons', () => {

  test('Group persons - Change a role, cancel a removal', async ({ loggedInPage: page }) => {
    await editFirstGroup(page);

    const row = page.locator('#group_persons_list tbody tr[data-person]').first();
    const current = row.getByRole('radio', { checked: true });
    const role = await current.inputValue();

    await row.locator(`input:not([value="${role}"]) + label`).first().click();
    await expect(current).not.toHaveValue(role);
    await expect(row.locator('.person-state[data-state="changed"]')).toBeVisible();
    await expect(page.locator('#group_persons_status .message')).toBeVisible();

    await row.locator('.person-remove').click();
    await expect(row.locator('.person-state[data-state="removed"]')).toBeVisible();
    await expect(row.locator('input:enabled')).toHaveCount(0);
    await expect(row.locator('.person-undo')).toBeFocused();

    //cancelling the removal also restores the initial state
    await row.locator('.person-undo').click();
    await expect(current).toHaveValue(role);
    await expect(current).toBeEnabled();
    await expect(row.locator('.person-remove')).toBeFocused();
    await expect(row.locator('.person-state:visible')).toHaveCount(0);
    await expect(page.locator('#group_persons_status .message')).toBeHidden();
  });

  test('Group persons - Role of the persons to add is explained', async ({ loggedInPage: page }) => {
    await editFirstGroup(page);

    const help = page.locator('#person_add_role_help span:visible');
    for (const role of ['member', 'manager', 'both']) {
      await page.locator(`label[for="person_add_role_${role}"]`).click();
      await expect(help).toHaveCount(1);
      await expect(help).toHaveAttribute('data-role', role);
    }

    await page.locator('#group_persons_list th .question.icon').hover();
    await expect(page.locator('.ui.popup.visible strong')).toHaveCount(3);
  });

  test('Group persons - Group managers cannot change persons', async ({ loggedInAs }) => {
    const page = await loggedInAs('groupManager');
    await editFirstGroup(page);

    await expect(page.locator('#group_persons_list tr[data-person]')).not.toHaveCount(0);
    await expect(page.locator('#group_persons_list input')).toHaveCount(0);
    await expect(page.locator('#person_add')).toHaveCount(0);
    await expect(page.locator('.person-remove')).toHaveCount(0);
  });

  test('Group persons - Accessibility', async ({ loggedInPage: page }) => {
    await editFirstGroup(page);
    await page.locator('#person_add_search').focus();
    await expect(page.locator('#person_add_results input')).not.toHaveCount(0);

    const results = await axeBuilder(page)
      .include('#group_persons')
      .analyze();
    expect(results.violations, formatViolations(results.violations)).toEqual([]);
  });
});
