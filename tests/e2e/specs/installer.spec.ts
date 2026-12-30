/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Installer Tests - web installer gate and step navigation
 *
 * The instance under test is already installed and up to date, so the
 * installer runs in update mode and has nothing to do: everything exercised
 * here is read only.
 */

import { test, expect, type Page } from '@playwright/test';
import { InstallerHelper } from '../helpers';

// Screens are identified by their form controls rather than by their labels,
// the installer is displayed in the browser language.
const DISABLED_RELOAD = 'a[href="installer.php"].primary';
const CODE_FIELD = '#install_code';
const UPDATE_PAGE = '.installer-card.single';
const START_UPDATE = 'input[name="update_ok"]';
const HOMEPAGE = '.installer-card.single a.primary';
const INSTALL_CONTROLS = 'input[name^="install_"], select[name^="install_"], input[name="previous_version"]';

/**
 * Start a fresh installer session on the update page
 */
async function gotoUpdatePage(page: Page): Promise<void> {
  InstallerHelper.enable();
  await page.goto('/installer.php?raz');
  await InstallerHelper.unlock(page);
  await expect(page.locator(UPDATE_PAGE)).toBeVisible();
}

/**
 * Submit the step holding the given control
 */
async function submitStep(page: Page, control: string): Promise<void> {
  await page.locator(`form:has(${control}) button[type="submit"]`).first().click();
}

test.describe('Installer', () => {
  // All these tests create and remove galette/data/ENABLE_INSTALL, which is
  // global server state, shared with the installer audits of the a11y project.
  test.describe.configure({ mode: 'serial' });

  test.beforeEach(async () => {
    await InstallerHelper.acquire();
  });

  test.afterEach(() => {
    InstallerHelper.disable();
    InstallerHelper.release();
  });

  test('Installer - disabled without the enable file', async ({ page }) => {
    InstallerHelper.disable();

    await page.goto('/installer.php?raz');

    // Only a reload link, no way to start anything
    await expect(page.locator(DISABLED_RELOAD)).toBeVisible();
    await expect(page.locator(UPDATE_PAGE)).toHaveCount(0);

    // Anyone can read that page: it names the file, never a server path. Which
    // form it takes depends on where the data directory sits - inside Galette
    // directory or, as under the e2e router, outside of it.
    const named = await page.locator('code').innerText();
    expect(named).toContain('ENABLE_INSTALL');
    expect(named.startsWith('/'), `server path disclosed: ${named}`).toBe(false);
  });

  test('Installer - up to date instance has nothing to update', async ({ page }) => {
    await gotoUpdatePage(page);

    // Everything fits in one page: no steps, and nothing of a new installation
    await expect(page.locator('.installer-steps')).toHaveCount(0);
    await expect(page.locator(INSTALL_CONTROLS)).toHaveCount(0);

    // Nothing is played again, there is only a way out
    await expect(page.locator(`${UPDATE_PAGE} .ui.green.message`)).toBeVisible();
    await expect(page.locator(START_UPDATE)).toHaveCount(0);
    await expect(page.locator(HOMEPAGE)).toBeVisible();
  });

  test('Installer - nothing is available without the code', async ({ page }) => {
    InstallerHelper.enable();
    await page.goto('/installer.php?raz');
    await expect(page.locator(CODE_FIELD)).toBeVisible();
    await expect(page.locator(UPDATE_PAGE)).toHaveCount(0);

    // A wrong code does not open anything
    await page.locator(CODE_FIELD).fill('not the right code');
    await submitStep(page, CODE_FIELD);
    await expect(page.locator('#errorbox')).toBeVisible();
    await expect(page.locator(CODE_FIELD)).toBeVisible();

    // Neither does submitting a step directly
    const response = await page.request.post('/installer.php', { form: { update_ok: '1' } });
    const body = await response.text();
    expect(body).toContain('id="install_code"');
    expect(body).not.toContain('installer-card single');
  });

  test('Installer - steps cannot be skipped', async ({ page }) => {
    await gotoUpdatePage(page);

    for (const form of [
      { update_ok: '1' },
      { update_retry: '1' },
      { update_plugins: '1' },
      { update_telemetry: '1' },
      { stepback_btn: '1' },
      { install_permsok: '1' },
      { install_dbtype: 'mysql', install_dbhost: 'example.org', install_dbport: '3306', install_dbuser: 'u',
        install_dbpass: 'p', install_dbname: 'n', install_dbprefix: 'galette_' },
      { install_dbperms_ok: '1' },
      { previous_version: '0' },
      { install_dbwrite_ok: '1' },
      { install_telemetry_ok: '1' },
      { install_prefs_ok: '1' },
    ]) {
      const response = await page.request.post('/installer.php', { form });
      const body = await response.text();
      expect(body, Object.keys(form)[0]).toContain('installer-card single');
      expect(body, Object.keys(form)[0]).toContain('ui green message');
      expect(body, Object.keys(form)[0]).not.toContain('update-outcome');
    }
  });

  test('Installer - removing the enable file closes a running installer', async ({ page }) => {
    await gotoUpdatePage(page);
    InstallerHelper.disable();
    await page.goto('/installer.php');

    // Code had been entered, the session must not survive the removal
    await expect(page.locator(DISABLED_RELOAD)).toBeVisible();
    await expect(page.locator(UPDATE_PAGE)).toHaveCount(0);
  });
});
