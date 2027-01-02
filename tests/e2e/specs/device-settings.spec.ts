/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Settings of the device tests
 *
 * Pages follow what is set on the device, or in the browser: default text
 * size, reduced animations, forced colors. Nothing is stored.
 */

import { test, expect } from '@playwright/test';
import { logIn } from '../fixtures/auth.fixture';

test.describe('Settings of the device', () => {
  test.use({ storageState: { cookies: [], origins: [] } });

  test('Device - Text follows the default size of the browser', async ({ page, browserName }) => {
    test.skip(browserName !== 'chromium', 'The default text size is set through the DevTools protocol');

    await page.goto('/login');
    await expect(page.locator('html')).toHaveCSS('font-size', '14px');
    await expect(page.locator('body')).toHaveCSS('font-size', '14px');
    const heading = page.locator('h1').first();
    const size = parseFloat(await heading.evaluate(element => getComputedStyle(element).fontSize));

    const session = await page.context().newCDPSession(page);
    await session.send('Page.setFontSizes', { fontSizes: { standard: 20 } });
    await page.reload();

    // 87.5 % of 20px
    await expect(page.locator('html')).toHaveCSS('font-size', '17.5px');
    await expect(page.locator('body')).toHaveCSS('font-size', '17.5px');
    await expect(heading).toHaveCSS('font-size', `${size * 1.25}px`);
  });

  test('Device - Animations are reduced on demand, and components still work', async ({ page }) => {
    await page.goto('/login');
    const button = page.locator('input[type="submit"]');
    await expect(button).not.toHaveCSS('transition-duration', /^0\.001s/);
    expect(await page.evaluate('jQuery.fx.off')).toBeFalsy();

    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.reload();
    await expect(button).toHaveCSS('transition-duration', '0.001s');
    expect(await page.evaluate('jQuery.fx.off')).toBe(true);

    // a toast is closed at the end of an animation: it still lasts its display time
    await page.evaluate('jQuery("body").toast({message: "Still there", displayTime: 2000})');
    const toast = page.locator('.ui.toast', { hasText: 'Still there' });
    await expect(toast).toBeVisible();
    await page.waitForTimeout(1000);
    await expect(toast).toBeVisible();
    await expect(toast).toBeHidden();

    // menus are displayed at the end of a transition
    const menuButton = page.locator('.darkmode:visible');
    await menuButton.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('.item[data-color-scheme="auto"]:visible')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(menuButton).toBeFocused();
    await expect(page.locator('.item[data-color-scheme="auto"]:visible')).toHaveCount(0);

    // loaders keep spinning
    const loader = await page.evaluate(() => {
      const element = document.createElement('div');
      element.className = 'ui active loader';
      document.body.append(element);
      return getComputedStyle(element, '::after').animationIterationCount;
    });
    expect(loader).toBe('infinite');
  });

  test('Device - Buttons and focus are outlined when colors are forced', async ({ page }) => {
    await page.goto('/login');
    const button = page.locator('input[type="submit"]');
    const login = page.locator('#login');
    await expect(button).toHaveCSS('outline-style', 'none');

    await page.emulateMedia({ forcedColors: 'active' });
    await expect(button).toHaveCSS('outline-style', 'solid');
    await expect(button).toHaveCSS('outline-width', '1px');

    await login.focus();
    await expect(login).toHaveCSS('outline-style', 'solid');
    await expect(login).toHaveCSS('outline-width', '2px');
    await button.focus();
    await expect(button).toHaveCSS('outline-width', '2px');
  });

  test('Device - Current page and tab stand out when colors are forced', async ({ page }) => {
    await logIn(page, 'superadmin');
    await page.emulateMedia({ forcedColors: 'active' });
    await page.goto('/preferences');

    // system colors depend on the platform
    const [highlight, highlightText] = await page.evaluate(() => {
      const element = document.createElement('div');
      element.style.cssText = 'forced-color-adjust: none; background: Highlight; color: HighlightText';
      document.body.append(element);
      const style = getComputedStyle(element);
      return [style.backgroundColor, style.color];
    });

    const tabs = page.locator('.ui.tabbed.menu');
    const current = [
      tabs.locator('.item[data-tab="general"]'),
      page.locator('#sidemenu .content > a.active.item:visible'),
    ];
    for (const item of current) {
      await expect(item).toHaveCSS('background-color', highlight);
      await expect(item).toHaveCSS('color', highlightText);
    }

    const other = tabs.locator('.item[data-tab="social"]');
    await expect(other).not.toHaveCSS('background-color', highlight);
    await other.click();
    await expect(other).toHaveCSS('background-color', highlight);
    await expect(current[0]).not.toHaveCSS('background-color', highlight);
  });
});
