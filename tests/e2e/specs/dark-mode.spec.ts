/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Dark mode tests
 */

import { readFileSync } from 'node:fs';
import { expect } from '@playwright/test';
import { test } from '../fixtures/auth.fixture';

test.describe('Dark mode', () => {

  for (const scheme of ['light', 'dark'] as const) {
    test(`Dark mode - Follows a device switching to ${scheme}`, async ({ page, context }) => {
      await page.emulateMedia({ colorScheme: scheme === 'dark' ? 'light' : 'dark' });
      await page.goto('/login');

      await Promise.all([
        page.waitForEvent('load'),
        page.emulateMedia({ colorScheme: scheme }),
      ]);

      const cookie = (await context.cookies()).find(({ name }) => name === 'galette_dark_mode');
      expect(cookie?.value).toBe(scheme === 'dark' ? '1' : '0');
      await expect(page.locator('#darkcss')).toHaveCount(scheme === 'dark' ? 1 : 0);
    });
  }

  test('Dark mode - Members never generate it', async ({ loggedInAs }) => {
    const page = await loggedInAs('member');
    await page.context().addCookies([
      { name: 'galette_dark_mode', value: '1', url: new URL(page.url()).origin },
    ]);
    await page.goto('/dashboard');

    await expect(page.locator('script[src*="darkreader"], style.darkreader')).toHaveCount(0);
    await expect(page.locator('body')).toHaveCSS('background-color', 'rgb(36, 37, 37)');
    await page.context().close();
  });

  test('Dark mode - Shipped stylesheet is up to date', async ({ page }) => {
    // an ES module, that Playwright cannot load with a static import
    const { generateDarkCSS, OUTPUT } = await import('../../../bin/build-dark-css.mjs');
    const generated = await generateDarkCSS(page);

    // not toBe(): the diff would be huge
    expect(
      generated === readFileSync(OUTPUT, 'utf8'),
      'ui/css/dark.css is outdated, run "npm run build && npm run build:dark"'
    ).toBe(true);
  });
});
