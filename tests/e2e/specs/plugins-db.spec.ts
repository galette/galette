/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Plugins database installation and update, from plugins management page
 *
 * The instance has to be served with test plugins that have a database, the
 * same ones PHPUnit uses, gathered in a single directory:
 *
 *   mkdir -p tests/tests-data/plugins-db
 *   cp -r tests/plugins-installdb/* tests/plugins-installdb-broken/* tests/tests-data/plugins-db/
 *   GALETTE_PLUGINS_PATH=$PWD/tests/tests-data/plugins-db php -S ... tests/router_e2e.php
 *
 * Plugins tables and menus change for the whole instance: those specs get a
 * project of their own, which CI runs as its own job.
 */

import { type APIRequestContext, type Locator, type Page } from '@playwright/test';
import { test, expect } from '../fixtures/auth.fixture';
import { RowActionsHelper } from '../helpers/row-actions';

const INSTALL_ID = 'plugin-db-install';
const UPGRADE_ID = 'plugin-db-upgrade';
const BROKEN_ID = 'plugin-db-broken';

/**
 * Change test instance state
 */
async function testApi(request: APIRequestContext, data: Record<string, unknown>): Promise<void> {
  const response = await request.post('/test/preferences', { data });
  expect(response.ok(), JSON.stringify(data)).toBeTruthy();
}

/**
 * Store a database version for a plugin, or none at all
 */
async function setDbVersion(request: APIRequestContext, plugin: string, version: string | null): Promise<void> {
  await testApi(request, { action: 'set_plugin_db_version', plugin, version });
}

/**
 * Back to test plugins never installed
 */
async function resetPlugins(request: APIRequestContext): Promise<void> {
  await testApi(request, {
    action: 'reset_plugins_db',
    plugins: [INSTALL_ID, UPGRADE_ID, BROKEN_ID],
    tables: [
      'plugin_db_install_test',
      'plugin_db_upgrade_test',
      'plugin_db_upgrade_detail_test',
      'plugin_db_broken_test',
    ],
  });
}

/**
 * Database initialization modal, once its content is loaded
 */
async function initDbModal(page: Page): Promise<Locator> {
  const modal = page.locator('.initdb-modal.visible');
  await expect(modal.locator('#plugins_initdb_form')).toBeVisible();
  return modal;
}

/**
 * Confirm what the modal proposes, and wait for its report
 */
async function approve(modal: Locator): Promise<void> {
  await modal.locator('.approve').click();
  //report replaces the confirmation: nothing left to approve
  await expect(modal.locator('.approve')).toHaveCount(0);
}

/**
 * Close the modal, which reloads plugins page
 */
async function closeModal(page: Page, modal: Locator): Promise<void> {
  await Promise.all([
    page.waitForEvent('load'),
    modal.locator('.cancel').click(),
  ]);
}

/**
 * Plugin is listed as active
 */
async function expectActive(page: Page, plugin: string): Promise<void> {
  await expect(page.locator('a.info-plugin', { hasText: `(${plugin})` })).toBeVisible();
  await expect(page.locator(`#initdb_${plugin}`)).toHaveCount(0);
}

async function toggleActivation(page: Page, action: 'activate' | 'deactivate'): Promise<void> {
  const entry = `button.toggleActivation[formaction$="/${action}/${INSTALL_ID}"]`;
  await RowActionsHelper.click(RowActionsHelper.rowWith(page.locator('table tbody tr'), entry), entry);
}

test.describe('Plugins database', () => {
  test.describe.configure({ mode: 'serial' });

  test.beforeAll(async ({ request }) => {
    await resetPlugins(request);
  });

  test.afterAll(async ({ request }) => {
    await resetPlugins(request);
  });

  test('Plugins database - not installed plugin is installed from its button', async ({ loggedInPage: page }) => {
    await page.goto('/plugins');

    const button = page.locator(`#initdb_${INSTALL_ID}`);
    await expect(button).toBeVisible();
    await expect(button).toHaveClass(/button/);
    //nothing to update yet: plugins are not installed
    await expect(page.locator('#pending_db_updates')).toHaveCount(0);

    await button.click();
    const modal = await initDbModal(page);
    await expect(modal).toContainText('Galette Db Install Plugin');
    await approve(modal);

    await expect(modal.locator('.ui.green.message')).toBeVisible();
    await expect(modal.locator('.ui.red.message')).toHaveCount(0);

    await closeModal(page, modal);
    await expectActive(page, INSTALL_ID);
  });

  test('Plugins database - failing installation shows its report', async ({ loggedInPage: page }) => {
    await page.goto('/plugins');
    await page.locator(`#initdb_${BROKEN_ID}`).click();

    const modal = await initDbModal(page);
    await approve(modal);

    await expect(modal.locator('.ui.red.message')).toBeVisible();
    await expect(modal.locator('.ui.green.message')).toHaveCount(0);
    //report of a failure is opened, the failing query is shown
    const details = modal.locator('.ui.accordion .content.active');
    await expect(details).toBeVisible();
    await expect(details).toContainText('plugin_db_broken_test');

    await closeModal(page, modal);
    //still to be installed
    await expect(page.locator(`#initdb_${BROKEN_ID}`)).toBeVisible();
  });

  test('Plugins database - outdated plugins are all updated at once', async ({ loggedInPage: page, request }) => {
    await setDbVersion(request, INSTALL_ID, '0.05');
    await setDbVersion(request, UPGRADE_ID, '0.1');
    await page.goto('/plugins');

    const banner = page.locator('#pending_db_updates');
    await expect(banner).toBeVisible();
    await expect(banner).toContainText('2');
    //installations are not part of it, they are chosen one by one
    await expect(page.locator(`#initdb_${BROKEN_ID}`)).toBeVisible();

    await banner.locator('#initdb_all').click();
    const modal = await initDbModal(page);
    await expect(modal.locator('#plugins_initdb_form .list > li')).toHaveCount(2);
    await expect(modal).toContainText('Galette Db Install Plugin');
    await expect(modal).toContainText('Galette Db Upgrade Plugin');
    await approve(modal);

    await expect(modal.locator('.ui.green.message')).toHaveCount(2);
    await expect(modal.locator('.ui.red.message')).toHaveCount(0);

    await closeModal(page, modal);
    await expect(page.locator('#pending_db_updates')).toHaveCount(0);
    await expectActive(page, INSTALL_ID);
    await expectActive(page, UPGRADE_ID);
  });

  test('Plugins database - activation opens database update', async ({ loggedInPage: page, request }) => {
    await page.goto('/plugins');
    await toggleActivation(page, 'deactivate');
    //entries are in the actions menu, not shown until it is opened
    await expect(page.locator(`button.toggleActivation[formaction$="/activate/${INSTALL_ID}"]`)).toHaveCount(1);

    //database got outdated while the plugin was disabled
    await setDbVersion(request, INSTALL_ID, '0.05');
    await page.goto('/plugins');
    await toggleActivation(page, 'activate');

    //update is proposed right away, without looking for the plugin button
    const modal = await initDbModal(page);
    await expect(modal).toContainText('Galette Db Install Plugin');
    //modal reloads the page once closed: it must not open again then
    await expect(page).not.toHaveURL(/initdb=/);
    await approve(modal);
    await expect(modal.locator('.ui.green.message')).toBeVisible();

    await closeModal(page, modal);
    await expect(page.locator('.initdb-modal.visible')).toHaveCount(0);
    await expectActive(page, INSTALL_ID);
  });
});
