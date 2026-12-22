/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Top bar of the public pages
 *
 * Its width depends on the language and on the entries plugins add: these are
 * added from the test, on the login page.
 */

import { Page, test, expect } from '@playwright/test';

async function addEntries(page: Page, count: number): Promise<void> {
  await page.evaluate((entries) => {
    const nav = document.querySelector('#top-navbar > nav')!;
    for (let i = 1; i <= entries; i++) {
      const link = document.createElement('a');
      link.href = '#';
      link.className = 'item plugin-entry';
      link.dataset.label = `Plugin entry ${i}`;
      link.innerHTML = `<i class="calendar icon" aria-hidden="true"></i> <span class="text">Plugin entry ${i}</span>`;
      nav.prepend(link);
    }
    window.dispatchEvent(new Event('resize'));
  }, count);
}

test.describe('Public top bar', () => {
  test.use({ storageState: { cookies: [], origins: [] }, viewport: { width: 1100, height: 700 } });

  test('Public top bar - Entries that do not fit keep their icon only', async ({ page }) => {
    await page.goto('/login');
    const language = page.locator('#top-navbar div.language');
    await expect(page.locator('body')).not.toHaveClass(/topbar-/);

    await addEntries(page, 6);
    await expect(page.locator('body')).toHaveClass(/topbar-icons/);
    await expect(page.locator('body')).not.toHaveClass(/topbar-folded/);
    await expect(language).toBeInViewport({ ratio: 1 });
    // the name is still there for screen readers, and as a tooltip
    const entry = page.getByRole('link', { name: 'Plugin entry 1', exact: true });
    await expect(entry).toHaveAttribute('data-tooltip', 'Plugin entry 1');

    // names come back with the room
    await page.setViewportSize({ width: 1900, height: 700 });
    await expect(page.locator('body')).not.toHaveClass(/topbar-/);
    await expect(entry).not.toHaveAttribute('data-tooltip');
  });

  test('Public top bar - The side menu replaces it when icons do not fit either', async ({ page }) => {
    await page.goto('/login');
    await addEntries(page, 25);
    await expect(page.locator('#top-navbar > nav')).toBeHidden();

    await page.locator('#top-navbar .toc.item').click();
    // really shown, not behind the page
    await page.locator('#sidebarmenu div.language button').click();
    await expect(page.locator('#sidebarmenu div.language .content')).toBeVisible();
  });
});
