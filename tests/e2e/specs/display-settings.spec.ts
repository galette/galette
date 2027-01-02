/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Display settings tests
 *
 * Text size, animations and links are chosen from the menu of the color scheme.
 * They apply at once, and the server writes them in next pages from a cookie.
 */

import { Page, test, expect } from '@playwright/test';
import { axeBuilder, formatViolations } from '../fixtures/a11y.fixture';
import { logIn } from '../fixtures/auth.fixture';

const entry = (page: Page, name: string, value: string) =>
  page.locator(`.item[data-display-setting="${name}"][data-display-value="${value}"]:visible`);

async function openMenu(page: Page): Promise<void> {
  await page.locator('.darkmode:visible').first().click();
  // set once its animation is over
  await expect(page.locator('.display-settings.visible')).toBeVisible();
}

async function displayCookie(page: Page): Promise<string | undefined> {
  const cookies = await page.context().cookies();
  return cookies.find(cookie => cookie.name === 'galette_display')?.value;
}

test.describe('Display settings', () => {
  test.use({ storageState: { cookies: [], origins: [] } });

  test('Display - Choices apply at once, and are kept in next pages', async ({ page }) => {
    await page.goto('/login');
    const html = page.locator('html');
    await expect(html).toHaveCSS('font-size', '14px');
    expect(await displayCookie(page)).toBeUndefined();

    // the menu stays open, for other choices
    await openMenu(page);
    await entry(page, 'text-size', '130').click();
    await expect(html).toHaveCSS('font-size', '18.2px');
    await expect(entry(page, 'text-size', '130')).toHaveAttribute('aria-checked', 'true');
    await expect(entry(page, 'text-size', '')).toHaveAttribute('aria-checked', 'false');
    await entry(page, 'motion', 'reduce').click();
    await entry(page, 'links', 'underline').click();
    expect(await page.evaluate('jQuery.fx.off')).toBe(true);

    await page.reload();
    await expect(html).toHaveCSS('font-size', '18.2px');
    await expect(html).toHaveAttribute('data-motion', 'reduce');
    await expect(html).toHaveAttribute('data-links', 'underline');
    await expect(page.locator('input[type="submit"]')).toHaveCSS('transition-duration', '0.001s');
    expect(await page.evaluate('jQuery.fx.off')).toBe(true);

    // back to default settings: nothing is stored anymore
    await openMenu(page);
    await expect(entry(page, 'motion', 'reduce')).toHaveAttribute('aria-checked', 'true');
    await entry(page, 'text-size', '').click();
    await entry(page, 'motion', 'reduce').click();
    await entry(page, 'links', 'underline').click();
    await expect(html).toHaveCSS('font-size', '14px');
    expect(await page.evaluate('jQuery.fx.off')).toBe(false);
    expect(await displayCookie(page)).toBeUndefined();
  });

  test('Display - Settings work with the keyboard', async ({ page }) => {
    await page.goto('/login');
    await page.locator('.darkmode:visible').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('.item[data-color-scheme="auto"]:visible')).toBeFocused();
    await page.keyboard.press('End');
    const links = entry(page, 'links', 'underline');
    await expect(links).toBeFocused();
    await page.keyboard.press('Space');
    await expect(links).toHaveAttribute('aria-checked', 'true');
    await expect(links).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.locator('.darkmode:visible')).toBeFocused();
  });

  test('Display - Settings are in the side menu of small screens', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await logIn(page, 'superadmin');
    await page.goto('/dashboard');
    await page.locator('.toc.item:visible').click();
    const large = page.locator('button[data-display-setting="text-size"][data-display-value="115"]:visible');
    // folded, as languages are
    await expect(large).toHaveCount(0);
    await page.locator('#sidebarmenu [data-fold="fold-display"]').click();
    await large.click();
    await expect(large).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('html')).toHaveCSS('font-size', '16.1px');
  });

  test('Display - The menu scrolls on low screens, and keeps its arrow', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 320 });
    await page.goto('/login');
    await openMenu(page);
    // the arrow is drawn out of the menu: it must not be the one that scrolls
    await expect(page.locator('.display-settings.visible')).toHaveCSS('overflow-y', 'visible');
    const scrolls = await page.locator('.display-settings.visible .display-settings-groups')
      .evaluate(groups => groups.scrollHeight > groups.clientHeight && groups.clientHeight <= window.innerHeight);
    expect(scrolls).toBe(true);
  });

  test('Display - Dates of the filters are not cut', async ({ page }) => {
    await logIn(page, 'superadmin');
    for (const size of ['', '130']) {
      await page.context().addCookies([{
        name: 'galette_display',
        value: `text-size=${size}`,
        url: page.url(),
      }]);
      for (const url of ['/contributions', '/mailings', '/history']) {
        for (const width of [1280, 1024, 800]) {
          await page.setViewportSize({ width, height: 800 });
          await page.goto(url);
          const date = page.locator('form.filters .fields .fields .ui.calendar input').first();
          await date.fill('2027-12-28');
          const cut = await date.evaluate((input: HTMLInputElement) => input.scrollWidth - input.clientWidth);
          expect(cut, `${url} at ${width}px, text size "${size}"`).toBeLessThanOrEqual(0);
        }
      }
    }
  });

  test('Display - Pages remain accessible with the largest texts', async ({ page }) => {
    await logIn(page, 'superadmin');
    await page.context().addCookies([{
      name: 'galette_display',
      value: 'text-size=130&links=underline',
      url: page.url(),
    }]);
    for (const url of ['/dashboard', '/members', '/preferences']) {
      await page.goto(url);
      await expect(page.locator('html')).toHaveCSS('font-size', '18.2px');
      const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth
      );
      expect(overflow, `${url} is wider than the screen`).toBeLessThanOrEqual(1);
      const results = await axeBuilder(page).analyze();
      expect(results.violations, `${url}: ${formatViolations(results.violations)}`).toEqual([]);
    }

    // links of the lists are underlined, entries of the menus are not
    await page.goto('/members');
    await expect(page.locator('#main table a[href*="/member/"]:visible').first())
      .toHaveCSS('text-decoration-line', 'underline');
    await expect(page.locator('#sidemenu a.item:visible').first()).toHaveCSS('text-decoration-line', 'none');

    await openMenu(page);
    const menu = await axeBuilder(page).include('.display-settings.visible').analyze();
    expect(menu.violations, formatViolations(menu.violations)).toEqual([]);
  });
});
