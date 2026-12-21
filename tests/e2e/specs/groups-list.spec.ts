/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Groups list: search, folding, moves and subgroups, on fixture groups:
 * Bureau > Le Conseil > Comité des fêtes
 */

import { test, expect } from '../fixtures/auth.fixture';
import { axeBuilder, formatViolations } from '../fixtures/a11y.fixture';
import { RowActionsHelper } from '../helpers/row-actions';
import { GroupListPage } from '../pages/GroupListPage';

test.describe('Groups list', () => {

  test('Groups list - Members count and managers', async ({ loggedInPage: page }) => {
    const list = new GroupListPage(page);
    await list.goto();

    await expect(list.getGroup('Le Conseil').locator('td').nth(1)).toHaveText('4');
    await expect(list.getGroup('Le Conseil').locator('td').nth(2)).toContainText('TARGARYEN');
    await expect(list.getGroup('Comité des fêtes').locator('td').nth(2).locator('.label')).toBeVisible();
  });

  test('Groups list - Search', async ({ loggedInPage: page }) => {
    const list = new GroupListPage(page);
    await list.goto();

    //without accents; parents are kept to locate the group
    await list.searchInput.fill('comite des fetes');
    for (const name of ['Bureau', 'Le Conseil', 'Comité des fêtes']) {
      await expect(list.getGroup(name)).toBeVisible();
    }
    await expect(list.getGroup('Skywalker Family')).toBeHidden();

    //by manager
    await list.searchInput.fill('dore');
    await expect(list.getGroup('Les Explorateurs Solaires')).toBeVisible();
    await expect(list.getGroup('Bureau')).toBeHidden();

    await list.searchInput.fill('nothing like that');
    await expect(list.message.locator('.message')).toBeVisible();
    await list.searchInput.fill('');
    await expect(list.message.locator('.message')).toHaveCount(0);
    await expect(list.getGroup('Skywalker Family')).toBeVisible();
  });

  test('Groups list - Fold and unfold', async ({ loggedInPage: page }) => {
    const list = new GroupListPage(page);
    await list.goto();

    const fold = list.getGroup('Bureau').locator('.group-fold');
    await fold.click();
    await expect(fold).toHaveAttribute('aria-expanded', 'false');
    await expect(list.getGroup('Le Conseil')).toBeHidden();
    await expect(list.getGroup('Comité des fêtes')).toBeHidden();

    //kept for the next visit, but does not hide search results
    await list.goto();
    await expect(list.getGroup('Le Conseil')).toBeHidden();
    await list.searchInput.fill('comite');
    await expect(list.getGroup('Comité des fêtes')).toBeVisible();
    await list.searchInput.fill('');

    await page.locator('#groups_fold').click();
    await expect(list.getGroup('Comité des fêtes')).toBeVisible();
    await page.locator('#groups_fold').click();
    await expect(list.getGroup('Le Conseil')).toBeHidden();
  });

  test('Groups list - Phone', async ({ loggedInPage: page }) => {
    await page.setViewportSize({ width: 390, height: 800 });
    const list = new GroupListPage(page);
    await list.goto();
    await expect(list.getGroup('Le Conseil')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
  });

  test('Groups list - Group managers', async ({ loggedInAs }) => {
    const page = await loggedInAs('groupManager');
    const list = new GroupListPage(page);
    await list.goto();
    await expect(list.getGroup('Skywalker Family')).toBeVisible();
    await expect(page.locator('#newgroup, .group-move, .group-add, #group_modal')).toHaveCount(0);
  });

  test('Groups list - Accessibility of the dialog', async ({ loggedInPage: page }) => {
    const list = new GroupListPage(page);
    await list.goto();
    await list.pickAction('Le Conseil', 'group-move');
    await expect(list.dialog.locator('input:checked')).toBeFocused();

    const results = await axeBuilder(page).include('#group_modal').analyze();
    expect(results.violations, formatViolations(results.violations)).toEqual([]);

    //focus goes back to the menu button
    await list.dialog.locator('.deny').click();
    await expect(list.getGroup('Le Conseil').locator('.row-actions')).toBeFocused();
  });

  test.describe('Moves', () => {
    test.describe.configure({ mode: 'serial' });
    const parent = `E2E parent ${Date.now()}`;
    const child = `E2E child ${Date.now()}`;

    test('Groups list - Add a subgroup', async ({ loggedInPage: page }) => {
      const list = new GroupListPage(page);
      await list.goto();
      await list.createGroup(parent);
      await list.goto();

      const id = await list.getGroup(parent).getAttribute('data-group');
      await list.pickAction(parent, 'group-add');
      await expect(list.dialog.locator('input:checked')).toHaveValue(id as string);
      await list.submitNewGroup(child);

      await list.goto();
      await expect(list.getGroup(child)).toHaveAttribute('data-parent', id as string);
    });

    test('Groups list - Move a group, then undo', async ({ loggedInPage: page }) => {
      const list = new GroupListPage(page);
      await list.goto();
      const id = await list.getGroup(parent).getAttribute('data-group') as string;
      const childId = await list.getGroup(child).getAttribute('data-group');

      //neither itself nor its subgroups are proposed
      await list.pickAction(parent, 'group-move');
      await expect(list.dialog.locator(`#group_parent_${id}, #group_parent_${childId}`)).toHaveCount(0);
      await list.dialog.locator('.deny').click();
      await expect(list.dialog).toBeHidden();

      await list.pickAction(child, 'group-move');
      await list.chooseParent('');
      await list.dialog.locator('#group_modal_submit').click();
      await expect(list.dialog).toBeHidden();
      await expect(list.getGroup(child)).toHaveAttribute('data-parent', '');
      await expect(list.message).toContainText(child);
      await expect(list.getGroup(child).locator('.row-actions')).toBeFocused();

      await list.message.getByRole('button').click();
      await expect(list.getGroup(child)).toHaveAttribute('data-parent', id);
      await expect(list.message.getByRole('button')).toHaveCount(0);

      //rows loaded again have working menus, removal included
      await list.goto();
      await expect(list.getGroup(child)).toHaveAttribute('data-parent', id);
    });

    test('Groups list - A refused move is explained in the dialog', async ({ loggedInPage: page }) => {
      const list = new GroupListPage(page);
      await list.goto();
      await list.newGroupButton.click();
      await list.dialog.waitFor({ state: 'visible' });
      await list.dialog.locator('#new_group_name').fill(parent);
      await list.dialog.locator('#group_modal_submit').click();
      await expect(list.dialog.locator('#group_modal_error')).toBeVisible();
      await expect(list.dialog).toBeVisible();
    });

    test('Groups list - Remove, from rows loaded again', async ({ loggedInPage: page }) => {
      const list = new GroupListPage(page);
      await list.goto();
      await list.pickAction(child, 'group-move');
      await list.chooseParent('');
      await list.dialog.locator('#group_modal_submit').click();
      await expect(list.dialog).toBeHidden();

      for (const name of [child, parent]) {
        await RowActionsHelper.click(list.getGroup(name), '.delete');
        await page.locator('#confirm_removal').waitFor({ state: 'visible' });
        await page.locator('.ui.modal.visible .red.button').click();
        await expect(list.getGroup(name)).toHaveCount(0);
      }
    });
  });
});
