/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Password strength gauge and "show password" button, on the member form
 *
 * Assertions rely on markup rather than on texts, which are translated.
 */

import { expect, type Page } from '@playwright/test';
import { test } from '../fixtures/auth.fixture';

/**
 * Type a password, and wait for the server to have checked it
 */
async function typePassword(page: Page, password: string): Promise<void> {
  const checked = page.waitForResponse(
    response => response.url().includes('/ajax/password/strength') && response.request().method() === 'POST'
  );
  await page.locator('#mdp_adh').fill(password);
  await checked;
}

test.describe('Password strength', () => {

  test.beforeEach(async ({ loggedInPage: page }) => {
    await page.goto('/member/add');
  });

  test('Gauge tells why a password is weak', async ({ loggedInPage: page }) => {
    const gauge = page.locator('#mdp_adh_field .password-strength');
    await expect(gauge).toBeHidden();

    // all kinds of characters, but a sequence anyone would try
    await typePassword(page, 'abcdeFGH1!');
    await expect(gauge).toBeVisible();
    await expect(gauge.locator('.password-strength-bar')).toHaveClass(/fair/);
    await expect(gauge.locator('.password-strength-bar span.filled')).toHaveCount(2);
    await expect(gauge.locator('.password-strength-level')).toHaveClass(/fair/);
    await expect(gauge).not.toHaveClass(/accepted/);
    // the refusal comes with advice
    await expect(gauge.locator('.password-strength-advice')).toHaveText(/.+/);

    // anyone would try it
    await typePassword(page, 'Password123');
    await expect(gauge.locator('.password-strength-bar')).toHaveClass(/bad/);
    await expect(gauge.locator('.password-strength-bar span.filled')).toHaveCount(0);
  });

  test('Gauge accepts a passphrase without numbers or special characters', async ({ loggedInPage: page }) => {
    const gauge = page.locator('#mdp_adh_field .password-strength');

    await typePassword(page, 'trois petits biscuits');
    await expect(gauge.locator('.password-strength-bar')).toHaveClass(/good/);
    await expect(gauge.locator('.password-strength-bar span.filled')).toHaveCount(4);
    await expect(gauge).toHaveClass(/accepted/);
  });

  test('Gauge knows what has been entered in the form', async ({ loggedInPage: page }) => {
    const gauge = page.locator('#mdp_adh_field .password-strength');

    await typePassword(page, 'Durand-en-2026');
    await expect(gauge.locator('.password-strength-bar')).toHaveClass(/good/);

    // the same password, once it is built on the name of the member
    await page.locator('#nom_adh').fill('Durand');
    await page.locator('#mdp_adh').fill('');
    await typePassword(page, 'Durand-en-2026');
    await expect(gauge.locator('.password-strength-bar')).not.toHaveClass(/good/);
    await expect(gauge).not.toHaveClass(/accepted/);
  });

  test('Gauge refuses what is built on the birth date', async ({ loggedInPage: page }) => {
    const gauge = page.locator('#mdp_adh_field .password-strength');

    await page.locator('#ddn_adh').fill('1980-05-01');
    const request = page.waitForRequest(sent => sent.url().includes('/ajax/password/strength'));
    await typePassword(page, '01051980-ab');
    expect(new URLSearchParams((await request).postData() ?? '').get('member[birthdate]')).toBe('1980-05-01');
    await expect(gauge).toBeVisible();
    await expect(gauge).not.toHaveClass(/accepted/);
  });

  test('Gauge knows the information the form does not display', async ({ loggedInAs }) => {
    const page = await loggedInAs('member');
    await page.goto('/member/me');
    const id = /\/member\/(?:edit\/)?(\d+)/.exec(
      await page.locator('a[href*="/member/edit/"]').first().getAttribute('href') ?? ''
    )?.[1];
    await page.goto(`/member/edit/${id}`);
    const gauge = page.locator('#mdp_adh_field .password-strength');
    const birthdate = await page.locator('#ddn_adh').inputValue();
    expect(birthdate).not.toBe('');

    // as when the field is hidden by the fields configuration
    await page.locator('#ddn_adh').evaluate(field => { field.remove(); });
    const request = page.waitForRequest(sent => sent.url().includes('/ajax/password/strength'));
    await typePassword(page, `${birthdate}-ab`);
    const sent = new URLSearchParams((await request).postData() ?? '');
    expect(sent.get('id_adh')).toBe(id);
    expect(sent.has('member[birthdate]')).toBe(false);
    await expect(gauge).toBeVisible();
    await expect(gauge).not.toHaveClass(/accepted/);
    await page.context().close();
  });

  test('Button shows and hides the password and its confirmation', async ({ loggedInPage: page }) => {
    const password = page.locator('#mdp_adh');
    const confirmation = page.locator('#mdp_adh2');
    const toggle = page.locator('#mdp_adh_field button.password-toggle');

    await password.fill('trois petits biscuits');
    await confirmation.fill('trois petits biscuits');
    await expect(toggle).toHaveAttribute('aria-pressed', 'false');
    await expect(toggle).toHaveAttribute('aria-label', /.+/);

    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-pressed', 'true');
    await expect(password).toHaveAttribute('type', 'text');
    await expect(confirmation).toHaveAttribute('type', 'text');
    await expect(password).toBeFocused();

    // keyboard works as well
    await toggle.focus();
    await page.keyboard.press('Enter');
    await expect(toggle).toHaveAttribute('aria-pressed', 'false');
    await expect(password).toHaveAttribute('type', 'password');
    await expect(confirmation).toHaveAttribute('type', 'password');
  });
});
