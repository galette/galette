/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Dashboard Tests
 */

import type { Response } from '@playwright/test';
import { test, expect } from '../fixtures/auth.fixture';

test.describe('Dashboard', () => {

  test('Dashboard - News are loaded from an ajax call', async ({ loggedInPage: page }) => {
    // The served page reserves the column, but carries no post: feeds reach the
    // network, and the dashboard must not wait for them.
    const served = await page.request.get('/dashboard');
    expect(served.ok()).toBeTruthy();
    const html = await served.text();
    expect(html).toContain('id="dashboard-news"');
    expect(html).not.toContain('Galette 1.0.0rc1');

    const news = page.waitForResponse(
      (response: Response) => response.url().includes('/ajax/news') && response.status() === 200
    );
    await page.goto('/dashboard');

    const column = page.locator('#dashboard-news');
    await expect(column).toBeVisible();

    // ... and the ajax call fills it (tests/feed.xml, see News::getFeedURL())
    await news;
    await expect(column).toContainText('Galette news');
    await expect(column.locator('.ui.bulleted.list .item').first()).toBeVisible();
    await expect(column).toHaveAttribute('aria-busy', 'false');
  });

  //answers are faked: nothing is ever sent to the telemetry server
  test('Dashboard - Telemetry can be reviewed, then sent from its dialog', async ({ loggedInPage: page }) => {
    let sent = 0;
    await page.route('**/ajax/telemetry/send', async (route) => {
      sent++;
      await route.fulfill({ json: { success: true, message: 'Telemetry thanks' } });
    });

    const panel = page.locator('#telemetry_share');
    const dialog = page.locator('dialog#telemetry_infos');
    await expect(dialog).toBeHidden();
    await panel.locator('#show_telemetry').click();
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('li')).toHaveCount(4);

    //raw data are folded, and only asked for once unfolded
    const raw = dialog.locator('details pre');
    await expect(raw).toBeHidden();
    await dialog.locator('summary').click();
    await expect(raw).toContainText('"default_language"');

    //closed without sending anything
    await dialog.locator('#close_telemetry').click();
    await expect(dialog).toBeHidden();
    await expect(panel.locator('#show_telemetry')).toBeFocused();
    expect(sent).toBe(0);

    await panel.locator('#show_telemetry').click();
    await dialog.locator('#send_telemetry').click();
    await expect(dialog).toBeHidden();
    await expect(panel.locator('h2')).toHaveText('Telemetry thanks');
    await expect(panel.locator('h2')).toBeFocused();
    expect(sent).toBe(1);

    //only registration remains
    await expect(panel.locator('#telemetry, #show_telemetry')).toHaveCount(0);
    await expect(panel.locator('#register')).toBeVisible();
  });

  test('Dashboard - Telemetry that cannot be sent may be sent again', async ({ loggedInPage: page }) => {
    let success = false;
    await page.route('**/ajax/telemetry/send', async (route) => {
      await route.fulfill({ json: { success, message: success ? 'Telemetry thanks' : 'Unreachable' } });
    });

    const panel = page.locator('#telemetry_share');
    await panel.locator('#telemetry').click();
    await expect(panel.getByRole('alert')).toBeVisible();

    success = true;
    await panel.locator('#telemetry').click();
    await expect(panel.locator('h2')).toHaveText('Telemetry thanks');
    await expect(panel.getByRole('alert')).toHaveCount(0);
  });

});
