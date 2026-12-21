/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Sign in on other sites with a Galette account, from the settings of the site
 * to the member logging out
 */

import { expect, type Browser, type Page } from '@playwright/test';
import { logIn, ROLE_CREDENTIALS, test, type UserRole } from '../fixtures/auth.fixture';
import { axeBuilder, formatViolations } from '../fixtures/a11y.fixture';
import { RelyingParty, type Credentials } from '../helpers/relyingparty';
import { nextTotp, totp } from '../helpers/totp';
import { TwoFactorHelper, TWO_FACTOR_MODE } from '../helpers/twofactor';

//members speak French: pages are read from their markup, not from their texts
const AUTHORIZE = 'button[name="authorize"]';
const REFUSE = 'button[name="refuse"]';
const SUBMIT = 'form.ui.form button[type="submit"].primary';
const SUFFIX = Date.now();

type Application = { name: string; trusted?: boolean; level?: string };

async function expectAccessible(page: Page): Promise<void> {
  //toasts fade in a bit after the page has loaded, and out on their own: shown at once, or gone
  await page.addStyleTag({ content: '.ui.toast-container, .ui.toast-container * { animation-duration: 0s !important; transition-duration: 0s !important; }' });
  await page.waitForFunction(() => Array.from(document.querySelectorAll('.ui.toast-container .toast-box, .ui.toast-container .ui.toast'))
    .every(element => getComputedStyle(element).opacity === '1'));
  //colors of what is fading in are not the final ones
  await page.evaluate(() => Promise.allSettled(
    document.getAnimations()
      .filter(animation => animation.effect?.getComputedTiming().endTime !== Infinity)
      .map(animation => animation.finished)
  ));
  const results = await axeBuilder(page).exclude('*[autocomplete="fomantic-search"]').analyze();
  expect(results.violations, `${page.url()}\n${formatViolations(results.violations)}`).toEqual([]);
}

/**
 * Fill in the login form the member has been sent to
 */
async function submitLogin(page: Page, role: UserRole = 'member'): Promise<void> {
  await expect(page).toHaveURL(/\/login$/);
  await page.locator('input#login').fill(ROLE_CREDENTIALS[role].login);
  await page.locator('input#password').fill(ROLE_CREDENTIALS[role].password);
  await page.locator('input[type="submit"]').click();
}

/**
 * Read the values the administrator has to copy
 */
async function readCredentials(page: Page): Promise<Credentials> {
  return {
    id: await page.locator('#client_id').inputValue(),
    secret: await page.locator('#client_secret').inputValue(),
  };
}

/*
 * Those specs set the address of the instance, and enrol an account other specs
 * log in with: they run in the 'two-factor' Playwright project, on an instance
 * of its own and with a single worker.
 */
test.describe('OpenID Connect', () => {
  test.describe.configure({ mode: 'serial' });

  let site: RelyingParty;
  let previous: Record<string, unknown> = {};

  const testApi = async (browser: Browser, data: Record<string, unknown>) => {
    const context = await browser.newContext();
    const response = await context.request.post('/test/preferences', { data });
    expect(response.ok(), JSON.stringify(data)).toBeTruthy();
    const answer = await response.json();
    await context.close();
    return answer;
  };

  /**
   * Add an application as an administrator, and have the site use it
   */
  const addApplication = async (browser: Browser, application: Application) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await logIn(page, 'superadmin');
    await page.goto('/oauth/clients/add?model=other');
    await page.locator('#name').fill(`${application.name} ${SUFFIX}`);
    await page.locator('#redirect_uris').fill(site.callback);
    await page.locator('#logout_uris').fill(site.loggedOut);
    await expect(page.locator('#confidential')).toBeChecked();
    if (application.trusted) {
      await page.locator('label[for="trusted"]').click();
    }
    if (application.level !== undefined) {
      //a Fomantic dropdown: set the value itself
      await page.locator('select#access_level').evaluate((select: HTMLSelectElement, level: string) => {
        select.value = level;
      }, application.level);
    }
    await page.locator(SUBMIT).click();
    site.credentials = await readCredentials(page);
    await context.close();
  };

  test.beforeAll(async ({ browser, baseURL }) => {
    const galette = baseURL ?? '';
    const names = ['pref_galette_url', 'pref_csp_enforce', 'pref_openid_enabled'];
    previous = (await testApi(browser, { action: 'get_values', names })).values;
    await testApi(browser, { action: 'reset_two_factor' });
    //enforced: members could otherwise be blocked on their way to the site without any test failing
    await testApi(browser, {
      action: 'set_values',
      values: { pref_galette_url: galette, pref_csp_enforce: true, pref_openid_enabled: true },
    });
    site = new RelyingParty(galette);
    await site.start();
  });

  test.afterAll(async ({ browser }) => {
    await site?.stop();
    const context = await browser.newContext();
    const page = await context.newPage();
    await testApi(browser, { action: 'reset_two_factor' });
    await logIn(page, 'superadmin');
    await page.goto('/oauth/clients');
    const links = page.locator('table.listing tbody tr').filter({ hasText: String(SUFFIX) })
      .locator('a[href*="/oauth/clients/remove/"]');
    for (const link of await links.evaluateAll(found => found.map(a => a.getAttribute('href') ?? ''))) {
      const response = await context.request.post(link, { form: { confirm: '1' } });
      expect(response.ok(), link).toBeTruthy();
    }
    await context.close();
    await testApi(browser, { action: 'set_values', values: previous });
  });

  test('OpenID Connect - An administrator adds a site', async ({ loggedInPage: page, baseURL }) => {
    await page.goto('/oauth/clients/add');
    await expectAccessible(page);
    await page.locator('a[href*="model=nextcloud"]').click();

    //only the address is missing
    await expect(page.locator('#name')).toHaveValue('Nextcloud');
    await expect(page.locator('#redirect_uris')).toHaveCount(0);
    await expect(page.locator('#scope_groups')).toBeChecked();
    await expectAccessible(page);
    const name = `Nextcloud ${SUFFIX}`;
    await page.locator('#name').fill(name);
    await page.locator('#address').fill('https://cloud.example.org');
    await page.locator(SUBMIT).click();

    const { id, secret } = await readCredentials(page);
    expect(id).toMatch(/^[0-9a-f]{32}$/);
    expect(secret).toMatch(/^gos_[\w-]{43}$/);
    await expect(page.locator('#issuer')).toHaveValue(baseURL ?? '');
    await expectAccessible(page);

    await page.goto('/oauth/clients');
    await expectAccessible(page);
    await page.locator('table.listing tbody tr').filter({ hasText: name })
      .locator('a[href*="/oauth/clients/edit/"]').first().click();
    await expect(page.locator('#client_id')).toHaveValue(id);
    await expect(page.locator('#redirect_uris')).toHaveValue(/^https:\/\/cloud\.example\.org\/apps\/user_oidc\/code$/m);
    expect(await page.content(), 'the secret is shown once').not.toContain(secret);
    await expectAccessible(page);
  });

  test('OpenID Connect - A member signs in, agrees once, then disconnects the site', async ({ browser, page, playwright }) => {
    await addApplication(browser, { name: 'Wiki' });
    //the server of the site does not share the session of the member
    const request = await playwright.request.newContext();

    await page.goto(site.authorizationUrl());
    await expect(page.locator('main, body').first()).toContainText(`Wiki ${SUFFIX}`);
    await expectAccessible(page);
    await submitLogin(page);

    await expect(page).toHaveURL(/\/oauth\/authorize\?/);
    await expect(page.locator('body')).toContainText(`Wiki ${SUFFIX}`);
    await expect(page.locator('.ui.toast'), 'nothing covers the question').toHaveCount(0);
    await expectAccessible(page);
    await page.locator(AUTHORIZE).click();

    const tokens = await site.exchange(page, request);
    const claims = await site.readIdToken(tokens.id_token, request);
    expect(claims).toMatchObject({
      nonce: 'some-nonce',
      name: 'Luke Skywalker',
      preferred_username: ROLE_CREDENTIALS.member.login,
      email_verified: false,
    });
    const userinfo = () => request.get('/oauth/userinfo', { headers: { Authorization: `Bearer ${tokens.access_token}` } });
    const user = await userinfo();
    expect(user.status()).toBe(200);
    expect(await user.json()).toMatchObject({ sub: claims.sub, name: 'Luke Skywalker' });

    //already logged in, already agreed: nothing to do
    await page.goto(site.authorizationUrl());
    expect((await site.answer(page)).get('code')).toBeTruthy();

    await page.goto('/oauth/connected');
    await expectAccessible(page);
    const row = page.locator('table.listing tbody tr').filter({ hasText: `Wiki ${SUFFIX}` });
    await Promise.all([
      page.waitForEvent('load'),
      row.locator('form[action$="/disconnect"] button').click(),
    ]);
    await expect(page).toHaveURL(/\/oauth\/connected$/);
    await expect(row).toHaveCount(0);
    expect((await userinfo()).status()).toBe(401);

    //asked again
    await page.goto(site.authorizationUrl());
    await expect(page.locator(AUTHORIZE)).toBeVisible();
    await request.dispose();
  });

  test('OpenID Connect - A member refuses', async ({ page }) => {
    await page.goto(site.authorizationUrl());
    await submitLogin(page);
    await page.locator(REFUSE).click();

    const answer = await site.answer(page);
    expect(answer.get('error')).toBe('access_denied');
    expect(answer.has('code')).toBe(false);
  });

  test('OpenID Connect - Logging out from the site', async ({ page, playwright }) => {
    const request = await playwright.request.newContext();
    await page.goto(site.authorizationUrl());
    await submitLogin(page);
    await page.locator(AUTHORIZE).click();
    const tokens = await site.exchange(page, request);

    //any page can lead there: the member is asked
    await page.goto(site.logoutUrl({ client_id: site.credentials.id }));
    await expect(page).toHaveURL(/\/oauth\/logout\?/);
    await expectAccessible(page);
    await page.goto('/oauth/connected');
    await expect(page, 'still logged in').toHaveURL(/\/oauth\/connected$/);

    //unless the site proves it signed them in
    await page.goto(site.logoutUrl({ id_token_hint: tokens.id_token }));
    await page.waitForURL(site.loggedOut);
    await page.goto('/oauth/connected');
    await expect(page, 'logged off').toHaveURL(/\/login$/);

    //same thing once they have confirmed
    await submitLogin(page);
    await expect(page, 'back to the page asked for').toHaveURL(/\/oauth\/connected$/);
    await page.goto(site.logoutUrl({ client_id: site.credentials.id }));
    await page.locator('form[action*="/oauth/logout"] button[type="submit"]').click();
    await page.waitForURL(site.loggedOut);
    await request.dispose();
  });

  test('OpenID Connect - A site of the association asks nothing', async ({ browser, page }) => {
    await addApplication(browser, { name: 'Intranet', trusted: true });

    //straight from the login form to the site: browsers check that against the policy of the login page
    await page.goto(site.authorizationUrl());
    await submitLogin(page);
    expect((await site.answer(page)).get('code')).toBeTruthy();
  });

  test('OpenID Connect - A member who cannot use the site is told why', async ({ browser, page }) => {
    await addApplication(browser, { name: 'Office', level: 'staff' });

    await page.goto(site.authorizationUrl());
    await submitLogin(page);
    await expect(page).toHaveURL(/\/oauth\/authorize\?/);
    await expect(page.locator('.ui.warning.message')).toContainText(`Office ${SUFFIX}`);
    await expect(page.locator(AUTHORIZE)).toHaveCount(0);
    await expectAccessible(page);

    await page.context().clearCookies();
    await page.goto(site.authorizationUrl());
    await submitLogin(page, 'staff');
    await expect(page.locator(AUTHORIZE)).toBeVisible();
  });

  test('OpenID Connect - The second factor is asked on the way', async ({ browser, page }) => {
    await addApplication(browser, { name: 'Vault' });
    await testApi(browser, { action: 'set_two_factor_mode', mode: TWO_FACTOR_MODE.REQUIRED_ALL });
    try {
      //none yet: the member sets it up, then goes on
      await page.goto(site.authorizationUrl());
      await submitLogin(page);
      await expect(page).toHaveURL(/\/two-factor\/enrol/);
      const secret = await page.locator('#tfa_secret').inputValue();
      await page.locator('input#code').fill(totp(secret));
      await page.locator('button[type="submit"]').click();
      await expect(page.locator('#tfa_recovery_codes')).toBeVisible();
      await page.locator('#tfa_recovery_codes ~ .tfa-actions a.ui.primary.button').click();
      await expect(page).toHaveURL(/\/oauth\/authorize\?/);
      await page.locator(AUTHORIZE).click();
      expect((await site.answer(page)).get('code')).toBeTruthy();

      //then it is asked, and leads straight to the site
      await page.context().clearCookies();
      await page.goto(site.authorizationUrl());
      await submitLogin(page);
      await expect(page).toHaveURL(/\/two-factor$/);
      await expect(page.locator('body')).toContainText(`Vault ${SUFFIX}`);
      await page.locator('input#code').fill(nextTotp(secret));
      await page.locator('input[type="submit"]').click();
      expect((await site.answer(page)).get('code')).toBeTruthy();
    } finally {
      await page.goto('/login');
      await TwoFactorHelper.reset(page);
    }
  });
});
