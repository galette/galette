/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

import { type APIRequestContext, type Page, expect, request } from '@playwright/test';
import { test } from '../fixtures/auth.fixture';
import { MemberFormPage } from '../pages/MemberFormPage';
import { MemberListPage } from '../pages/MemberListPage';
import { axeBuilder, formatViolations } from '../fixtures/a11y.fixture';

const MAILPIT_URL = process.env.E2E_MAILPIT_URL ?? 'http://127.0.0.1:8025';

//pages are read from their markup, whatever their language
const CODE_FORM = 'form[action$="/email"]';
const CONFIRM_FORM = 'form[action$="/email/send"]';

/*
 * This spec really sends mail, and needs the global mail preferences: it runs
 * in the 'mail-queue' Playwright project.
 */
test.describe.serial('Email addresses confirmation', () => {
  let mailpit: APIRequestContext | null = null;
  let mailpitAvailable = false;
  let createdMember: string | null = null;
  let galetteUrl: string | null = null;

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

  test.afterEach(async ({ page, loggedInAs }) => {
    if (createdMember !== null) {
      const admin = await loggedInAs('superadmin');
      await admin.goto(`/member/remove/${createdMember}`);
      await admin.locator('input#delete').click();
      await admin.waitForURL(/\/members/);
      createdMember = null;
    }
    if (galetteUrl !== null) {
      await page.request.post('/test/preferences', {
        data: { action: 'set_values', values: { pref_galette_url: galetteUrl } },
      });
      galetteUrl = null;
    }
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

  /**
   * Wait for a mail an address did not have before, and read it
   */
  async function newMail(address: string, known: string[]): Promise<string> {
    let found: string[] = [];
    await expect.poll(async () => {
      found = (await mailsTo(address)).filter(id => !known.includes(id));
      return found.length;
    }, { timeout: 15000 }).toBe(1);
    const response = await (mailpit as APIRequestContext).get(`/api/v1/message/${found[0]}`);
    return String((await response.json()).Text);
  }

  /**
   * Change the address from the member form, and get to the code page
   */
  async function changeAddress(page: Page, address: string): Promise<void> {
    await page.goto('/member/me');
    await page.goto(`${new URL(await page.locator('a[href*="/member/edit/"]').first().getAttribute('href') as string, page.url())}`);
    await page.locator('input#email_adh').fill(address);
    await Promise.all([
      page.waitForURL(/\/member\/\d+\/email$/),
      page.locator('form#form button[type="submit"]').first().click(),
    ]);
  }

  /**
   * Enter a code
   */
  async function enterCode(page: Page, code: string): Promise<void> {
    await page.locator(`${CODE_FORM} input#code`).fill(code);
    await Promise.all([
      page.waitForEvent('load'),
      page.locator(`${CODE_FORM} button[type="submit"]`).click(),
    ]);
  }

  test('Email check - A new address is used once confirmed', async ({ browser, loggedInAs }) => {
    const id = `e2e.mail.${Date.now()}`;
    const former = `${id}@example.com`;
    const address = `${id}.new@example.com`;
    const password = 'E2E-T3st!pwd';

    const admin = await loggedInAs('superadmin');
    const form = new MemberFormPage(admin);
    await form.goto();
    await form.fill({
      lastName: 'E2EMail',
      firstName: 'User',
      address: 'Test address',
      zipcode: '1234',
      city: 'New-New-York',
      login: id,
      password,
      email: former,
    });
    await form.submit();
    await admin.waitForURL(/id_adh=\d+/);
    createdMember = new URL(admin.url()).searchParams.get('id_adh');

    const page = await (await browser.newContext()).newPage();
    await page.goto('/login');
    await page.locator('input#login').fill(id);
    await page.locator('input#password').fill(password);
    await page.locator('input[type="submit"]').click();
    await page.waitForURL('/dashboard');

    await changeAddress(page, address);
    await expect(page.locator('#email_check_help')).toContainText(address);
    //without the success message of the form, which is still fading in
    await page.reload();
    const results = await axeBuilder(page).exclude('*[autocomplete="fomantic-search"]').analyze();
    expect(results.violations, formatViolations(results.violations)).toEqual([]);
    const code = (await newMail(address, [])).match(/\b\d{6}\b/)?.[0] as string;

    //not used yet
    await page.goto('/member/me');
    await expect(page.locator(`a[href="mailto:${former}"]`).first()).toBeVisible();
    await page.locator('.ui.info.message a[href$="/email"]').click();

    await enterCode(page, code === '000000' ? '000001' : '000000');
    await expect(page).toHaveURL(/\/email$/);

    const known = await mailsTo(former);
    await enterCode(page, code);
    await expect(page).toHaveURL(/\/member\/\d+$/);
    await expect(page.locator(`a[href="mailto:${address}"]`).first()).toBeVisible();
    await expect(page.locator('.green.check.circle.icon')).toBeVisible();
    await expect(page.locator(CONFIRM_FORM)).toHaveCount(0);

    //the former address is told, without the new one
    expect(await newMail(former, known)).not.toContain(address);
    await page.context().close();
  });

  /**
   * Answer the arithmetic question of the registration page, displayed in English
   */
  async function answerCaptcha(page: Page): Promise<void> {
    const numbers = [
      'zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve',
    ];
    const question = (await page.locator('label[for="gaptcha"] + p').innerText()).toLowerCase();
    const [first, second] = (question.match(/[a-z]+/g) ?? [])
      .map(word => numbers.indexOf(word))
      .filter(value => value >= 0);
    let answer = first - second;
    if (/ plus | added | more/.test(question)) {
      answer = first + second;
    } else if (question.includes('retired to')) {
      answer = second - first;
    }
    await page.locator('input#gaptcha').fill(String(answer));
  }

  test('Email check - Visitors confirm their address before they register', async ({ page, loggedInAs }) => {
    const id = `e2e.register.${Date.now()}`;
    const address = `${id}@example.com`;

    //links are only sent to visitors when the address of the instance is set
    const values = await page.request.post('/test/preferences', {
      data: { action: 'get_values', names: ['pref_galette_url'] },
    });
    galetteUrl = String((await values.json()).values.pref_galette_url ?? '');
    await page.goto('/login');
    await page.request.post('/test/preferences', {
      data: { action: 'set_values', values: { pref_galette_url: new URL(page.url()).origin } },
    });

    await page.goto('/subscribe?ui_pref_lang=en_US');
    await expect(page.locator('input#nom_adh')).toHaveCount(0);
    for (const step of ['address', 'code', 'form']) {
      if (step === 'code') {
        await page.locator('input#email').fill(address);
        await answerCaptcha(page);
        await page.locator('form[action$="/subscribe/email"] button[type="submit"]').click();
        await expect(page.locator('#email_check_help')).toContainText(address);
      } else if (step === 'form') {
        const code = (await newMail(address, [])).match(/\b\d{6}\b/)?.[0] as string;
        await page.locator('input#code').fill(code);
        await page.locator('form[action$="/subscribe/code"] button[type="submit"]').click();
        await expect(page.locator('input#email_adh')).toHaveValue(address);
      }
      const results = await axeBuilder(page).exclude('*[autocomplete="fomantic-search"]').analyze();
      expect(results.violations, `${step}: ${formatViolations(results.violations)}`).toEqual([]);
    }
    await expect(page.locator('input#email_adh')).not.toBeEditable();
    await expect(page.locator('input#gaptcha')).toHaveCount(0);

    await page.locator('input#nom_adh').fill(id);
    await page.locator('input#prenom_adh').fill('Visitor');
    await page.locator('input#login_adh').fill(id);
    await page.locator('#adresse_adh').fill('Test address');
    await page.locator('input#cp_adh').fill('1234');
    await page.locator('input#ville_adh').fill('New-New-York');
    const known = await mailsTo(address);
    await Promise.all([
      page.waitForURL(/\/login$/),
      page.locator('form#form button[name="valid"]').click(),
    ]);
    expect(await newMail(address, known)).toContain(id);

    const admin = await loggedInAs('superadmin');
    const list = new MemberListPage(admin);
    await list.goto();
    await list.filterByName(id);
    const link = await admin.locator('a[href*="/member/edit/"]').first().getAttribute('href');
    createdMember = link?.match(/(\d+)$/)?.[1] ?? null;
    expect(createdMember).not.toBeNull();
    await admin.goto(`/member/${createdMember}`);
    await expect(admin.locator(`a[href="mailto:${address}"]`).first()).toBeVisible();
    await expect(admin.locator('.green.check.circle.icon')).toBeVisible();
  });
});
