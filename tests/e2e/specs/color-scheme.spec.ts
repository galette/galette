/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Color scheme tests
 *
 * Pages follow the device until light or dark is chosen. The choice is a
 * cookie: each test has a context of its own, without any session.
 */

import { Page, test, expect } from '@playwright/test';

const INK = { light: 'rgb(61, 61, 63)', dark: 'rgb(221, 220, 216)' };

async function expectScheme(page: Page, scheme: 'light' | 'dark'): Promise<void> {
  await expect(page.locator('body')).toHaveCSS('color', INK[scheme]);
}

async function choose(page: Page, scheme: 'auto' | 'light' | 'dark'): Promise<void> {
  await page.locator('.darkmode:visible').click();
  await Promise.all([
    page.waitForEvent('load'),
    page.locator(`.item[data-color-scheme="${scheme}"]:visible`).click(),
  ]);
}

test.describe('Color scheme', () => {
  test.use({ storageState: { cookies: [], origins: [] }, colorScheme: 'dark' });

  test('Color scheme - The device is followed until a choice is made', async ({ page }) => {
    await page.goto('/login');
    await expectScheme(page, 'dark');

    // the device changes while the page is open: nothing is stored
    await page.emulateMedia({ colorScheme: 'light' });
    await expectScheme(page, 'light');
    expect((await page.context().cookies()).map(cookie => cookie.name)).not.toContain('galette_dark_mode');

    await choose(page, 'dark');
    await expectScheme(page, 'dark');

    await page.emulateMedia({ colorScheme: 'dark' });
    await choose(page, 'light');
    await expectScheme(page, 'light');

    await choose(page, 'auto');
    await expectScheme(page, 'dark');
  });

  test('Color scheme - The menu tells the current choice, and works with the keyboard', async ({ page }) => {
    await page.goto('/login');
    const button = page.locator('.darkmode:visible');
    await button.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('.item[data-color-scheme="auto"]:visible')).toBeFocused();
    await expect(page.locator('.item[data-color-scheme="auto"]:visible')).toHaveAttribute('aria-checked', 'true');
    await page.keyboard.press('ArrowDown');
    await expect(page.locator('.item[data-color-scheme="light"]:visible')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(button).toBeFocused();
    await expect(button).toHaveAttribute('aria-expanded', 'false');
  });
});
