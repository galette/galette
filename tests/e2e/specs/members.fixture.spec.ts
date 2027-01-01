/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * E2E Tests for Galette Member Fixtures
 * Tests the dev:seed-fixtures command by verifying fixture data
 */
import { test } from '../fixtures/auth.fixture';
import { expect } from '@playwright/test';

test.describe('Member Fixtures', () => {

  test('Fixtures - Display members list', async ({ loggedInPage: page }) => {
    await page.goto('/members');
    await expect(page).toHaveURL(/\/members/);

    await expect(page.locator('h1')).toContainText(/Adhérents|Members/i);
    await expect(page.locator('table.listing')).toBeVisible({ timeout: 10000 });
  });

  test('Fixtures - Find members from multiple franchises', async ({ loggedInPage: page }) => {
    await page.goto('/members');
    const searchInput = page.getByRole('textbox', { name: 'Search:' });
    const searchBtn = page.locator('button[type="submit"]').first();

    const testMembers = [
      { name: 'luke', expected: 'SKYWALKER Luke' },
      { name: 'hermione', expected: 'GRANGER Hermione' },
      { name: 'arthur', expected: 'PENDRAGON Arthur' },
    ];

    for (const { name, expected } of testMembers) {
      await searchInput.clear();
      await searchInput.fill(name);
      await searchBtn.click();
      await page.waitForTimeout(300);

      await expect(page.getByRole('link', { name: expected, exact: true })).toBeVisible({ timeout: 10000 });
    }
  });

  test('Fixtures - Display member details', async ({ loggedInPage: page }) => {
    await page.goto('/members');

    const searchInput = page.getByRole('textbox', { name: 'Search:' });
    await searchInput.fill('luke');
    await page.locator('button[type="submit"]').first().click({ timeout: 5000 });
    await page.waitForTimeout(500);

    const memberLink = page.locator('a:has-text("Skywalker")').first();
    await memberLink.click({ timeout: 5000 });

    await expect(page).toHaveURL(/\/member/);
    await expect(page.locator('#member_card')).toContainText('SKYWALKER Luke');
  });

  test('Fixtures - Display member photo at full size', async ({ loggedInPage: page }) => {
    await page.goto('/members');

    const searchInput = page.getByRole('textbox', { name: 'Search:' });
    await searchInput.fill('luke');
    await page.locator('button[type="submit"]').first().click({ timeout: 5000 });
    await page.waitForTimeout(500);

    await page.locator('a:has-text("Skywalker")').first().click({ timeout: 5000 });
    await expect(page.locator('#member_card')).toContainText('SKYWALKER Luke');
    const memberUrl = page.url();

    const link = page.locator('#member_card a.fullimage');
    await expect(link).toHaveAttribute('href', /\/photo\/\d+\/full$/);
    await link.click();

    // displayed over the page, not in place of it
    const photo = page.locator('.ui.modal.fullimage.visible img');
    await expect(photo).toBeVisible();
    await expect(photo).toHaveAttribute('src', /\/photo\/\d+\/full$/);
    await expect(page).toHaveURL(memberUrl);

    // a dialog, with a close button the keyboard reaches
    const modal = page.locator('.ui.modal.fullimage');
    await expect(modal).toHaveAttribute('role', 'dialog');
    await expect(modal).toHaveAttribute('aria-label', /\S/);
    await expect(modal.locator('.close.icon')).toHaveAttribute('tabindex', '0');

    // a picture taller than the window stays inside it
    const viewport = page.viewportSize();
    expect(viewport).not.toBeNull();
    await expect(async () => {
      const shown = await photo.evaluate((img: HTMLImageElement) => {
        const rect = img.getBoundingClientRect();
        return { top: rect.top, bottom: rect.bottom, natural: img.naturalHeight };
      });
      expect(shown.natural).toBeGreaterThan(viewport!.height);
      expect(shown.top).toBeGreaterThanOrEqual(0);
      expect(shown.bottom).toBeLessThanOrEqual(viewport!.height);
    }).toPass({ timeout: 5000 });

    await page.keyboard.press('Escape');
    await expect(page.locator('.ui.modal.fullimage')).toHaveCount(0);
  });

  test('Fixtures - Verify search functionality', async ({ loggedInPage: page }) => {
    await page.goto('/members');

    const searchInput = page.getByRole('textbox', { name: 'Search:' });
    await expect(searchInput).toBeVisible({ timeout: 10000 });

    await searchInput.fill('test_search_value');
    await expect(searchInput).toHaveValue('test_search_value');
  });

});
