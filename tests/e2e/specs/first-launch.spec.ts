/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * First launch assistant
 *
 * The instance is put back in its first launch state: the assistant opens by
 * itself on the dashboard of administrators. That is why this spec runs in a
 * project of its own, with a single worker.
 */

import type { APIRequestContext, Locator, Page } from '@playwright/test';
import { test, expect } from '../fixtures/auth.fixture';
import { FlashMessageHelper } from '../helpers/flash';

const IDENTITY = ['pref_nom', 'pref_ville', 'pref_galette_url', 'pref_theme'];

let original: Record<string, unknown> = {};

/**
 * Call the preferences test API
 */
async function preferences(request: APIRequestContext, data: Record<string, unknown>): Promise<Record<string, unknown>> {
  const response = await request.post('/test/preferences', { data });
  expect(response.ok()).toBeTruthy();
  return await response.json();
}

/**
 * Log the super administrator in: the assistant opens on the dashboard
 */
async function logInToAssistant(page: Page): Promise<Locator> {
  await page.goto('/login');
  await page.locator('input#login').fill(process.env.E2E_ADMIN_USER ?? 'admin');
  await page.locator('input#password').fill(process.env.E2E_ADMIN_PASS ?? 'admin');
  await page.locator('input[type="submit"]').click();
  await page.waitForURL('/dashboard');
  const modal = page.locator('#first_launch_modal');
  await expect(modal).toBeVisible();
  //toasts of the login may stand over the modal actions
  await page.evaluate(() => {
    const jq = (window as unknown as { $: (selector: string) => { toast: (behavior: string) => void } }).$;
    jq('.toast-container .toast').toast('close');
  });
  return modal;
}

/**
 * Wait for a step of the assistant to be the current one
 */
async function expectStep(modal: Locator, step: string): Promise<void> {
  await expect(modal.locator('#first_launch_steps [aria-current="step"]')).toHaveAttribute('href', `/first-launch/${step}`);
}

/**
 * Mark the page: the mark is gone once it has been reloaded
 */
async function markPage(page: Page): Promise<void> {
  await page.evaluate(() => {
    (window as unknown as { galetteE2eMark?: boolean }).galetteE2eMark = true;
  });
}

/**
 * Whether the page still is the marked one
 */
async function isMarked(page: Page): Promise<boolean> {
  return await page.evaluate(() => (window as unknown as { galetteE2eMark?: boolean }).galetteE2eMark === true);
}

test.describe.configure({ mode: 'serial' });

test.describe('First launch assistant', () => {

  test.beforeAll(async ({ request }) => {
    const res = await preferences(request, { action: 'get_values', names: IDENTITY });
    original = res.values as Record<string, unknown>;
  });

  test.beforeEach(async ({ request }) => {
    await preferences(request, { action: 'set_values', values: { pref_galette_url: '' } });
    await preferences(request, { action: 'set_first_launch', state: 'pending' });
  });

  test.afterAll(async ({ request }) => {
    await preferences(request, { action: 'set_values', values: original });
    await preferences(request, { action: 'set_first_launch', state: 'done' });
  });

  test('First launch - set up step by step, then finish', async ({ page }) => {
    const modal = await logInToAssistant(page);
    await expect(page.locator('#first_launch_open')).toContainText('0/6');

    // Welcome screen, without the steps
    await expect(modal.locator('#first_launch_welcome')).toBeVisible();
    await expect(modal.locator('#first_launch_steps')).toHaveCount(0);
    await modal.locator('a[href="/first-launch/identity"]').click();

    // Association: refused without a valid instance URL, then saved with the detected one
    await expectStep(modal, 'identity');
    await modal.locator('input#pref_nom').fill('Les amis de Galette');
    await modal.locator('input#pref_ville').fill('Avignon');
    const url = modal.locator('input#pref_galette_url');
    const detected = new URL(page.url()).origin;
    await expect(url).toHaveValue(detected);
    await url.fill('ftp://galette.example.org');
    await modal.locator('button[value="save"]').click();
    await expect(modal.locator('#first_launch_errors')).toBeVisible();
    await expectStep(modal, 'identity');
    await url.fill(detected);
    await modal.locator('button[value="save"]').click();

    // Emails: skipped, the association is marked done
    await expectStep(modal, 'mail');
    await expect(modal.locator('#first_launch_steps a[href="/first-launch/identity"]')).toHaveClass(/completed/);
    await expect(page.locator('#first_launch_open')).toContainText('1/6');
    await expect(modal.locator('#btnmail')).toBeVisible();
    await modal.locator('button[value="skip"]').click();

    // Memberships: refused, then skipped
    await expectStep(modal, 'membership');
    await modal.locator('input#pref_beg_membership').fill('01/09');
    await modal.locator('button[value="save"]').click();
    await expect(modal.locator('#first_launch_errors')).toBeVisible();
    await expectStep(modal, 'membership');
    await modal.locator('button[value="skip"]').click();

    // Membership fees: donations left out, skipped
    await expectStep(modal, 'fees');
    await expect(modal.locator('input[name="ctypes[1][amount]"]')).toBeVisible();
    await expect(modal.locator('input[name="ctypes[4][amount]"]')).toHaveCount(0);
    await modal.locator('button[value="skip"]').click();

    // Public pages: skipped
    await expectStep(modal, 'publicpages');
    await expect(modal.locator('input#pref_noindex')).toBeAttached();
    await modal.locator('button[value="skip"]').click();

    // Appearance: skipped
    await expectStep(modal, 'appearance');
    await modal.locator('button[value="skip"]').click();

    // Summary, and the way out
    await expectStep(modal, 'summary');
    await expect(modal.locator('#first_launch_summary')).toBeVisible();
    await expect(modal.locator('#first_launch_summary .green.check.icon')).toHaveCount(1);
    await expect(modal.locator('#first_launch_summary a.button[data-first-launch-load]')).toHaveCount(5);
    // a step has been saved: the page is reloaded, the header displays it
    await markPage(page);
    const reloaded = page.waitForEvent('load');
    await modal.locator('button[value="finish"]').click();
    await reloaded;
    expect(await isMarked(page)).toBe(false);
    await expect(page).toHaveURL('/dashboard');
    await FlashMessageHelper.expectSuccess(page);
    await expect(page.locator('#first_launch_modal')).toHaveCount(0);
    await expect(page.locator('#first_launch_open')).toHaveCount(0);

    // What has been saved is in the settings
    await page.goto('/preferences');
    await expect(page.locator('input#pref_nom')).toHaveValue('Les amis de Galette');
    await expect(page.locator('input#pref_ville')).toHaveValue('Avignon');
    await expect(page.locator('input#pref_galette_url')).toHaveValue(detected);

    // Still available as a page of its own, not offered anymore
    await page.goto('/first-launch');
    await expect(page.locator('button[value="later"]')).toHaveCount(0);
    await page.goto('/dashboard');
    await expect(page.locator('#first_launch_modal')).toHaveCount(0);
  });

  test('First launch - left for later, then dismissed', async ({ page }) => {
    const modal = await logInToAssistant(page);

    await modal.locator('button.first-launch-later').click();
    await expect(modal).toBeHidden();

    // not opened by itself again during the session; the header button opens it
    await page.goto('/dashboard');
    await expect(page.locator('#first_launch_open')).toBeVisible();
    await expect(page.locator('#first_launch_modal')).toHaveCount(0);

    await page.locator('#first_launch_open').click();
    await expect(page.locator('#first_launch_modal #first_launch_welcome')).toBeVisible();
    // nothing has been saved: the page is not reloaded
    await markPage(page);
    await page.locator('#first_launch_modal button[value="dismiss"]').click();
    await expect(page.locator('#first_launch_modal')).toBeHidden();
    await FlashMessageHelper.expectSuccess(page);
    await expect(page.locator('#first_launch_open')).toHaveCount(0);
    expect(await isMarked(page)).toBe(true);
    await expect(page).toHaveURL('/dashboard');

    // not offered anymore
    await page.goto('/dashboard');
    await expect(page.locator('#first_launch_open')).toHaveCount(0);
    await expect(page.locator('#first_launch_modal')).toHaveCount(0);
  });

  test('First launch - preview a theme, then keep it', async ({ page, request }) => {
    await preferences(request, { action: 'set_values', values: { pref_theme: 'biscuit' } });
    const modal = await logInToAssistant(page);
    const stylesheet = page.locator('head link[href*="/ui/semantic.min.css"]');
    await expect(stylesheet).toHaveAttribute('href', /themes\/biscuit\//);
    await modal.locator('a[href="/first-launch/identity"]').click();
    await modal.locator('#first_launch_steps a[href="/first-launch/appearance"]').click();
    await expect(modal.locator('input#pref_theme_biscuit')).toBeChecked();

    // the page is reloaded with the other theme, the assistant opens again on the same step
    await modal.locator('button[name="preview_theme"][value="classic"]').click();
    await expect(stylesheet).toHaveAttribute('href', /themes\/classic\//);
    await expectStep(modal, 'appearance');
    await expect(modal.locator('input#pref_theme_classic')).toBeChecked();
    let stored = await preferences(request, { action: 'get_values', names: ['pref_theme'] });
    expect(stored.values).toEqual({ pref_theme: 'biscuit' });

    // it stays while browsing, until it is given up
    await modal.locator('button.first-launch-later').click();
    await page.goto('/members');
    await expect(stylesheet).toHaveAttribute('href', /themes\/classic\//);
    await page.locator('#theme_preview button[value="cancel"]').click();
    await expect(stylesheet).toHaveAttribute('href', /themes\/biscuit\//);
    await expect(page).toHaveURL('/members');
    await expect(page.locator('#theme_preview')).toHaveCount(0);

    // from the settings: what is not saved yet is still there; then kept
    await page.goto('/preferences?tab=appearance');
    await page.locator('input#pref_cc_primary').fill('#123456');
    await page.locator('button[name="preview_theme"][value="classic"]').click();
    await expect(stylesheet).toHaveAttribute('href', /themes\/classic\//);
    await expect(page.locator('input#pref_cc_primary')).toHaveValue('#123456');
    await page.locator('#theme_preview button[value="keep"]').click();
    await expect(page.locator('#theme_preview')).toHaveCount(0);
    await expect(stylesheet).toHaveAttribute('href', /themes\/classic\//);
    stored = await preferences(request, { action: 'get_values', names: ['pref_theme'] });
    expect(stored.values).toEqual({ pref_theme: 'classic' });
  });

  test('First launch - staff members are not offered it', async ({ loggedInAs }) => {
    // the login helper waits for the dashboard
    const page = await loggedInAs('staff');
    await expect(page).toHaveURL('/dashboard');
    await expect(page.locator('#first_launch_open')).toHaveCount(0);
    await expect(page.locator('#first_launch_modal')).toHaveCount(0);
  });

});
