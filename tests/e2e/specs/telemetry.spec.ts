/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Telemetry Tests - sent on its own, it can be turned off; it is then asked for again once
 */

import type { Page } from '@playwright/test';
import { expect } from '@playwright/test';
import { test } from '../fixtures/auth.fixture';

/**
 * Have telemetry refused for a year, or back as it is on a new instance
 */
async function setReminder(page: Page, due: boolean): Promise<void> {
  const response = await page.request.post('/test/preferences', {
    data: { action: 'set_telemetry_reminder', due },
  });
  expect(response.ok()).toBeTruthy();
}

test.describe('Telemetry', () => {
  //the second test turns telemetry off for real: the first one must not meet it
  test.describe.configure({ mode: 'serial' });

  //answers are faked: nothing is stored, nor sent to the telemetry server
  test('Preferences - Telemetry can be reviewed, turned off, then sent again', async ({ loggedInPage: page }) => {
    let success = false;
    let sent = 0;
    await page.route('**/ajax/telemetry/refuse', async (route) => {
      await route.fulfill({ json: { success, message: success ? 'Telemetry refused' : 'Not stored' } });
    });
    await page.route('**/ajax/telemetry/send', async (route) => {
      sent++;
      await route.fulfill({ json: { success: true, message: 'Telemetry thanks', date: '2026-12-30 10:00:00' } });
    });

    await page.goto('/preferences');
    const state = page.locator('#telemetry_date');
    const turnOff = page.locator('#refuse_telemetry');
    const dialog = page.locator('dialog#telemetry_infos');
    //the confirmation has a button to approve, what is told afterwards has none
    const confirmation = page.locator('.modal-form:has(.approve)');
    const notice = page.locator('.modal-form:not(:has(.approve))').last();
    const initial = await state.innerText();

    //what is sent can be read, raw data are only asked for once unfolded
    await expect(dialog).toBeHidden();
    await page.locator('#show_telemetry').click();
    await expect(dialog.locator('li')).toHaveCount(4);
    await expect(dialog.locator('p.telemetry-on')).toBeVisible();
    await expect(dialog.locator('p.telemetry-off')).toBeHidden();
    const raw = dialog.locator('details pre');
    await expect(raw).toBeHidden();
    await dialog.locator('summary').click();
    await expect(raw).toContainText('"default_language"');
    await dialog.locator('#close_telemetry').click();
    await expect(dialog).toBeHidden();
    expect(sent).toBe(0);

    //turning it off is asked to be confirmed: nothing is done otherwise
    let refused = 0;
    page.on('request', (request) => {
      if (request.url().includes('/ajax/telemetry/refuse')) {
        refused++;
      }
    });
    await turnOff.click();
    await expect(confirmation).toBeVisible();
    await confirmation.locator('.cancel').click();
    await expect(confirmation).toHaveCount(0);
    await expect(state).toHaveText(initial);
    await expect(turnOff).toBeVisible();
    expect(refused).toBe(0);

    //a refusal that cannot be stored is told, telemetry would still be sent
    await turnOff.click();
    await confirmation.locator('.approve').click();
    await expect(notice).toBeVisible();
    await notice.locator('.actions .button').click();
    await expect(state).toHaveText(initial);
    await expect(turnOff).toBeVisible();

    //turned off next to the date, once confirmed
    success = true;
    await turnOff.click();
    await confirmation.locator('.approve').click();
    await expect(notice).toContainText('Telemetry refused');
    //what has been answered comes with the drawing of telemetry
    await expect(notice.locator('.telemetry-panel img')).toBeVisible();
    expect(refused).toBe(2);
    await notice.locator('.actions .button').click();
    await expect(state).not.toHaveText(initial);
    await expect(turnOff).toBeHidden();

    //the dialog tells it, and sending turns it back on
    await page.locator('#show_telemetry').click();
    await expect(dialog.locator('p.telemetry-off')).toBeVisible();
    await expect(dialog.locator('p.telemetry-on')).toBeHidden();
    await dialog.locator('#send_telemetry').click();
    await expect(notice).toContainText('Telemetry thanks');
    await expect(notice.locator('.telemetry-panel img')).toBeVisible();
    await notice.locator('.actions .button').click();
    await expect(state).toHaveText('2026-12-30 10:00:00');
    await expect(turnOff).toBeVisible();
    expect(sent).toBe(1);
  });

  test('Dashboard - Telemetry is asked for again once, a year after it has been refused', async ({ loggedInPage: page }) => {
    await setReminder(page, true);
    try {
      await page.goto('/dashboard');
      const panel = page.locator('#telemetry_block');
      const dialog = page.locator('dialog#telemetry_infos');
      const notice = page.locator('.modal-form').last();
      await expect(panel).toBeVisible();

      //sending from the dialog would turn it back on
      await panel.locator('#show_telemetry').click();
      await expect(dialog.locator('p.telemetry-off')).toBeVisible();
      await expect(dialog.locator('#send_telemetry')).toBeVisible();
      await dialog.locator('#close_telemetry').click();
      await expect(dialog).toBeHidden();

      //refused again: the panel goes away, and never comes back
      await panel.locator('#refuse_telemetry').click();
      await expect(notice).toBeVisible();
      await notice.locator('.actions .button').click();
      await expect(panel).toHaveCount(0);

      await page.goto('/dashboard');
      await expect(page.locator('.main-content, #dashboard-main').first()).toBeVisible();
      await expect(panel).toHaveCount(0);
    } finally {
      await setReminder(page, false);
    }
  });

});
