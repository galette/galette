/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Invitation of another parent, from the family page
 */

import { type APIRequestContext, expect, request } from '@playwright/test';
import { test } from '../fixtures/auth.fixture';
import { axeBuilder, formatViolations } from '../fixtures/a11y.fixture';

const MAILPIT_URL = process.env.E2E_MAILPIT_URL ?? 'http://127.0.0.1:8025';

//the address of han.solo, seeded by fixtures
const INVITED = 'han.solo@faucon-millenium.net';

/*
 * Parents only invite when emails are sent: this spec really sends mail, and
 * needs the global mail preferences. It runs in the 'mail-queue' Playwright
 * project.
 */
test.describe.serial('Family - Invitations', () => {
  let mailpit: APIRequestContext | null = null;
  let mailpitAvailable = false;

  test.beforeAll(async () => {
    try {
      mailpit = await request.newContext({ baseURL: MAILPIT_URL });
      mailpitAvailable = (await mailpit.get('/readyz', { timeout: 3000 })).ok();
    } catch {
      mailpitAvailable = false;
    }
  });

  test.afterAll(async () => {
    await mailpit?.dispose();
  });

  test.beforeEach(async ({ page }) => {
    test.skip(!mailpitAvailable, 'Mailpit is not reachable');
    const response = await page.request.post('/test/preferences', {
      data: { action: 'configure_mail', host: '127.0.0.1', port: 1025, batch_size: 50, daily_limit: 1000 },
    });
    expect(response.ok()).toBeTruthy();
  });

  test.afterEach(async ({ page }) => {
    if (mailpitAvailable) {
      await page.request.post('/test/preferences', { data: { action: 'reset_mail' } });
    }
  });

  /**
   * Identifiers of the mails an address received
   */
  async function mailsTo(address: string): Promise<string[]> {
    const response = await (mailpit as APIRequestContext).get('/api/v1/search', {
      params: { query: `to:"${address}"` },
    });
    const body = await response.json();
    return (body.messages ?? []).map((message: { ID: string }) => message.ID);
  }

  test('Family - A parent invites another member, then cancels', async ({ loggedInAs }) => {
    const known = await mailsTo(INVITED);
    //luke.skywalker, parent of Ben, invites han.solo; nothing is left once it is refused
    let page = await loggedInAs('member');
    await page.goto('/member/me');
    await page.locator('#member_children a').first().click();
    await page.locator('#member_parents a.button').click();
    await expect(page).toHaveURL(/\/family\?child=\d+#family_invite$/);
    await page.locator('#invite_email').fill(INVITED);
    await page.locator('#family_invite button[type="submit"]').click();
    await expect(page.locator('#family_sent tbody tr', { hasText: INVITED })).toHaveCount(1);

    const results = await axeBuilder(page).include('#family_children').include('#family_invite').include('#family_sent').analyze();
    expect(results.violations, formatViolations(results.violations)).toEqual([]);

    //told by email
    await expect.poll(async () => (await mailsTo(INVITED)).filter(id => !known.includes(id)).length, { timeout: 15000 }).toBe(1);

    //announced on every page, until it is hidden: the family page still has it
    page = await loggedInAs('readOnlyParent');
    await page.goto('/dashboard');
    await expect(page.locator('.family-invitation')).toHaveCount(1);
    const announced = await axeBuilder(page).include('.family-invitation').analyze();
    expect(announced.violations, formatViolations(announced.violations)).toEqual([]);
    await page.locator('.family-invitation-hide').click();
    await expect(page.locator('.family-invitation')).toHaveCount(0);
    await page.reload();
    await expect(page.locator('.family-invitation')).toHaveCount(0);

    await page.goto('/family');
    await expect(page.locator('.family-invitation')).toHaveCount(1);
    await expect(page.locator('.family-invitation button[formaction]')).toBeVisible();

    //cancelled, not refused: who has refused is not invited again, and this test would not run twice
    page = await loggedInAs('member');
    await page.goto('/family');
    await page.locator('#family_sent tbody tr', { hasText: INVITED }).locator('form[action$="/cancel"] button').click();
    await expect(page.locator('#family_children')).toBeVisible();
    await expect(page.locator('#family_sent tbody tr', { hasText: INVITED })).toHaveCount(0);

    page = await loggedInAs('readOnlyParent');
    await page.goto('/family');
    await expect(page.locator('.family-invitation')).toHaveCount(0);
    await expect(page.locator('#family_children tbody tr')).toHaveCount(1);
  });
});
