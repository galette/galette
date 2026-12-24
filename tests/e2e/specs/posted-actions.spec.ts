/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * E2E Tests for actions that change something: they are buttons that post,
 * and must work from wherever they are displayed.
 */

import { test } from '../fixtures/auth.fixture';
import { RowActionsHelper } from '../helpers/row-actions';
import { expect } from '@playwright/test';

test.describe('Posted actions', () => {

  test('Impersonate from members list, then go back', async ({ loggedInPage: page }) => {
    const impersonate = '.row-actions-menu button[formaction*="/impersonate/"]';
    const rows = page.locator('table.listing tbody tr');
    const unimpersonate = page.locator('button[formaction$="/unimpersonate"]:visible');

    await page.goto('/members');
    await RowActionsHelper.click(RowActionsHelper.rowWith(rows, impersonate), 'button[formaction*="/impersonate/"]');
    await expect(unimpersonate.first()).toBeVisible();

    await unimpersonate.first().click();
    await expect(unimpersonate).toHaveCount(0);
    await page.goto('/members');
    await expect(rows.first().locator(impersonate)).toHaveCount(1);
  });

  test('Impersonate from member edition', async ({ loggedInPage: page }) => {
    await page.goto('/members');
    const href = await page.locator('a[href*="/member/edit/"]').first().getAttribute('href');
    await page.goto(href!);
    //this button is inside the member form, that must not be submitted
    await page.locator('button[formaction*="/impersonate/"]').click();
    await expect(page.locator('button[formaction$="/unimpersonate"]:visible').first()).toBeVisible();
  });

  test('Move a dynamic field down, then up', async ({ loggedInPage: page }) => {
    await page.goto('/fields/dynamic/configure/adh');
    const rows = page.locator('table.listing tbody tr');
    const down = page.locator('button[formaction*="/fields/dynamic/move/adh/down/"]').first();
    const field = (await down.getAttribute('formaction'))!.split('/').pop();

    await expect(rows.nth(0).locator(`button[formaction$="/down/${field}"]`)).toHaveCount(1);
    await RowActionsHelper.click(rows.nth(0), `button[formaction$="/down/${field}"]`);
    const up = rows.nth(1).locator(`button[formaction$="/up/${field}"]`);
    await expect(up).toHaveCount(1);
    await RowActionsHelper.click(rows.nth(1), `button[formaction$="/up/${field}"]`);
    await expect(rows.nth(0).locator(`button[formaction$="/down/${field}"]`)).toHaveCount(1);
  });

  test('Detach a contribution from a transaction, then attach one', async ({ loggedInPage: page }) => {
    await page.goto('/transactions');
    const links = await page.locator('a[href*="/transaction/edit/"]').evaluateAll(
      elements => elements.map(element => element.getAttribute('href')!)
    );
    const detach = page.locator('button[formaction*="/detach/"]');
    for (const link of links) {
      await page.goto(link);
      if (await detach.count() > 0) {
        break;
      }
    }
    const count = await detach.count();
    expect(count).toBeGreaterThan(0);

    await detach.first().click();
    await expect(detach).toHaveCount(count - 1);

    await page.locator('#contribslist').click();
    await page.locator('.contributions-selection .contribution_row').first().click();
    await expect(detach).toHaveCount(count);
  });

  test('Save a search', async ({ loggedInPage: page }) => {
    const title = `Search ${Date.now()}`;
    await page.goto('/members');
    await page.locator('#filter_str').fill('sky');
    await page.locator('#savesearch').click();
    await page.locator('#search_title').fill(title);
    const saved = page.waitForResponse(
      response => response.url().endsWith('/save-search') && response.request().method() === 'POST'
    );
    await page.locator('.ui.modal.visible .approve').click();
    expect((await saved).status()).toBe(200);

    await page.goto('/saved-searches');
    await expect(page.locator('table.listing tbody tr').filter({ hasText: title })).toHaveCount(1);
  });
});
