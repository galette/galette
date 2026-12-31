/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Family of a member, on the member edition form: its parents, and its children
 */

import { type Locator, type Page } from '@playwright/test';
import { test, expect } from '../fixtures/auth.fixture';
import { axeBuilder, formatViolations } from '../fixtures/a11y.fixture';
import { DropdownHelper } from '../helpers/dropdown';
import { MemberListPage } from '../pages/MemberListPage';

// Seeded by fixtures. Parents of the first child are only read, the first of them can only see it;
// the second child gets another parent, and its parent another child, that are detached before the
// end, and what its parent can do is put back: files run in parallel, no other spec reads the family
// of these members.
const TWO_PARENTS = { filter: 'SOLO', name: 'SOLO Jacen', parents: ['SOLO Han', 'ORGANA Leia'] };
const CHILD = { filter: 'SKELLINGTON', name: 'SKELLINGTON Zéro' };
const PARENT = 'SKELLINGTON Jack';
const ADDED = { search: 'KENOBI', name: 'KENOBI Obi-Wan' };
//the address of han.solo, who gets nothing: sending emails is disabled in fixtures
const INVITED = 'han.solo@faucon-millenium.net';

type Kind = 'parents' | 'children';
const DROPDOWNS: Record<Kind, string> = { parents: 'parent_add', children: 'child_add' };

/**
 * Open the edition form of a member, from the list filtered on its name
 */
async function editMember(page: Page, filter: string, name: string): Promise<void> {
  const listPage = new MemberListPage(page);
  await listPage.goto();
  await listPage.filterByName(filter);
  const href = await listPage.getMemberRowByName(name).first().locator('a[href*="/member/edit/"]').first().getAttribute('href');
  expect(href).not.toBeNull();
  await page.goto(href as string);
  await expect(page.locator('#form')).toBeVisible();
}

function links(page: Page, kind: Kind): Locator {
  return page.locator(`.family-links[data-kind="${kind}"]`);
}

/**
 * What the card of the member tells about its parents, or its children
 */
function summary(page: Page, kind: Kind): Locator {
  return page.locator(`.family-summary[data-kind="${kind}"]`);
}

/**
 * The button that opens the window: beside the list, or below when the list is empty
 */
function manage(page: Page, kind: Kind): Locator {
  return page.locator(`.family-manage-btn[data-kind="${kind}"]`).filter({ visible: true });
}

function modal(page: Page, kind: Kind): Locator {
  return page.locator(`#family_${kind}_modal`);
}

/**
 * Open the window parents, or children, are changed from
 */
async function open(page: Page, kind: Kind): Promise<void> {
  await manage(page, kind).click();
  await expect(modal(page, kind)).toBeVisible();
  await expect(modal(page, kind)).not.toHaveClass(/animating/);
}

async function close(page: Page, kind: Kind): Promise<void> {
  await modal(page, kind).locator('.approve.button').click();
  await expect(modal(page, kind)).toBeHidden();
  await expect(manage(page, kind)).toBeFocused();
}

function rows(page: Page, kind: Kind): Locator {
  return page.locator(`#member_${kind} > .item`);
}

function row(page: Page, kind: Kind, name: string): Locator {
  return rows(page, kind).filter({ hasText: name });
}

async function add(page: Page, kind: Kind, search: string, name: string): Promise<void> {
  const dropdown = DROPDOWNS[kind];
  await DropdownHelper.waitReady(page, dropdown);
  await page.locator(`#${dropdown}`).click();
  await page.locator(`#${dropdown} input.search`).fill(search);
  const item = page.locator(`#${dropdown} .menu .item`, { hasText: name });
  await item.waitFor({ state: 'visible' });
  await item.click();
  await links(page, kind).locator('.family-add-btn').click();
}

async function save(page: Page): Promise<void> {
  await Promise.all([
    page.waitForURL(/\/member\/\d+$/),
    page.locator('button[type="submit"][name="valid"]').first().click(),
  ]);
}

test.describe.serial('Family', () => {

  test('Family - A member attached to two parents lists both', async ({ loggedInPage: page }) => {
    await editMember(page, TWO_PARENTS.filter, TWO_PARENTS.name);
    //its card tells them, the one attached first comes first
    await expect(summary(page, 'parents')).toContainText(new RegExp(TWO_PARENTS.parents.join('.*, ')));
    //as well as the one who can only see the member
    await expect(summary(page, 'parents').locator('.family-readonly')).toHaveCount(1);
    await expect(page.locator('#member_family_status .message')).toBeHidden();
    //members are attached on a single level
    await expect(summary(page, 'children')).toBeHidden();
    await expect(manage(page, 'children')).toBeHidden();

    await open(page, 'parents');
    await expect(rows(page, 'parents')).toHaveCount(2);
    await expect(rows(page, 'parents').nth(0)).toContainText(TWO_PARENTS.parents[0]);
    await expect(rows(page, 'parents').nth(1)).toContainText(TWO_PARENTS.parents[1]);
    await close(page, 'parents');

    await page.goto(page.url().replace('/member/edit/', '/member/'));
    for (const parent of TWO_PARENTS.parents) {
      await expect(page.locator('#member_parents a', { hasText: parent })).toBeVisible();
    }
  });

  test('Family - Attach to another parent, then detach', async ({ loggedInPage: page }) => {
    await editMember(page, CHILD.filter, CHILD.name);
    await open(page, 'parents');
    await expect(rows(page, 'parents')).toHaveCount(1);
    await expect(row(page, 'parents', PARENT)).toHaveCount(1);

    await add(page, 'parents', ADDED.search, ADDED.name);
    const added = row(page, 'parents', ADDED.name);
    await expect(added.locator('.family-state[data-state="added"]')).toBeVisible();
    await expect(added.locator('.family-remove')).toBeFocused();

    //adding the same member again adds no row
    await add(page, 'parents', ADDED.search, ADDED.name);
    await expect(rows(page, 'parents')).toHaveCount(2);

    //the card follows what will be saved
    await close(page, 'parents');
    await expect(summary(page, 'parents')).toContainText(ADDED.name);
    await expect(page.locator('#member_family_status .message')).toBeVisible();

    await save(page);
    await expect(page.locator('#member_parents a', { hasText: ADDED.name })).toBeVisible();
    await expect(page.locator('#member_parents a', { hasText: PARENT })).toBeVisible();

    //detach, so the fixtures stay as they were
    await editMember(page, CHILD.filter, CHILD.name);
    await open(page, 'parents');
    await expect(rows(page, 'parents')).toHaveCount(2);
    await added.locator('.family-remove').click();
    await expect(added.locator('.family-state[data-state="removed"]')).toBeVisible();
    await expect(added.locator('.family-undo')).toBeFocused();
    await expect(added.locator('input[name="parents[]"]')).toBeDisabled();
    await close(page, 'parents');
    await expect(summary(page, 'parents')).not.toContainText(ADDED.name);

    await save(page);
    await expect(page.locator('#member_parents a', { hasText: ADDED.name })).toHaveCount(0);
    await expect(page.locator('#member_parents a', { hasText: PARENT })).toBeVisible();
  });

  test('Family - Cancel a removal', async ({ loggedInPage: page }) => {
    await editMember(page, CHILD.filter, CHILD.name);
    await open(page, 'parents');

    const parent = row(page, 'parents', PARENT);
    await parent.locator('.family-remove').click();
    await expect(parent.locator('input[name="parents[]"]')).toBeDisabled();
    //with no parent left, the member could get children
    await expect(summary(page, 'parents')).toBeHidden();
    await expect(manage(page, 'children')).toBeVisible();

    //not both: the parent cannot come back while a child is being attached
    await close(page, 'parents');
    await open(page, 'children');
    await add(page, 'children', ADDED.search, ADDED.name);
    await close(page, 'children');
    await open(page, 'parents');
    await expect(parent.locator('.family-undo')).toBeDisabled();
    await close(page, 'parents');
    await open(page, 'children');
    await row(page, 'children', ADDED.name).locator('.family-remove').click();
    await close(page, 'children');
    await open(page, 'parents');
    await expect(parent.locator('.family-undo')).toBeEnabled();
    await parent.locator('.family-undo').click();

    await expect(parent.locator('input[name="parents[]"]')).toBeEnabled();
    await expect(parent.locator('.family-remove')).toBeFocused();
    await expect(parent.locator('.family-state:visible')).toHaveCount(0);
    await close(page, 'parents');
    await expect(summary(page, 'parents')).toContainText(PARENT);
    await expect(page.locator('#member_family_status .message')).toBeHidden();
    await expect(manage(page, 'children')).toBeHidden();
  });

  test('Family - Attach a child from the form of its parent, then detach', async ({ loggedInPage: page }) => {
    await editMember(page, CHILD.filter, PARENT);
    //a parent cannot be attached
    await expect(manage(page, 'parents')).toBeHidden();
    await open(page, 'children');
    await expect(rows(page, 'children')).toHaveCount(1);
    await expect(row(page, 'children', CHILD.name)).toHaveCount(1);

    await add(page, 'children', ADDED.search, ADDED.name);
    const added = row(page, 'children', ADDED.name);
    await expect(added.locator('.family-state[data-state="added"]')).toBeVisible();
    await close(page, 'children');
    await expect(summary(page, 'children')).toContainText(ADDED.name);
    await expect(page.locator('#member_family_status .message')).toBeVisible();

    await save(page);
    await expect(page.locator('#member_children a', { hasText: ADDED.name })).toBeVisible();
    await expect(page.locator('#member_children a', { hasText: CHILD.name })).toBeVisible();

    //detach, so the fixtures stay as they were
    await editMember(page, CHILD.filter, PARENT);
    await open(page, 'children');
    await expect(rows(page, 'children')).toHaveCount(2);
    await added.locator('.family-remove').click();
    await expect(added.locator('input[name="children[]"]')).toBeDisabled();
    await close(page, 'children');

    await save(page);
    await expect(page.locator('#member_children a', { hasText: ADDED.name })).toHaveCount(0);
    await expect(page.locator('#member_children a', { hasText: CHILD.name })).toBeVisible();
  });

  test('Family - Choose what a parent can do', async ({ loggedInPage: page }) => {
    await editMember(page, CHILD.filter, CHILD.name);
    await open(page, 'parents');
    const right = row(page, 'parents', PARENT).locator('select[name^="parents_rights"]');
    const choose = async (value: '0' | '1'): Promise<void> => {
      const dropdown = row(page, 'parents', PARENT).locator('.family-right .ui.dropdown');
      await dropdown.click();
      await dropdown.locator(`.menu .item[data-value="${value}"]`).click();
    };
    await expect(right).toHaveValue('1');
    //children have no such right
    await expect(page.locator('#member_children select')).toHaveCount(0);

    //the card follows what will be saved
    await choose('0');
    await expect(right).toHaveValue('0');
    await close(page, 'parents');
    await expect(summary(page, 'parents').locator('.family-readonly')).toHaveCount(1);
    await expect(page.locator('#member_family_status .message')).toBeVisible();

    await save(page);
    await expect(page.locator('#member_parents .family-readonly')).toHaveCount(1);

    //put it back, so the fixtures stay as they were
    await editMember(page, CHILD.filter, CHILD.name);
    await expect(summary(page, 'parents').locator('.family-readonly')).toHaveCount(1);
    await expect(page.locator('#member_family_status .message')).toBeHidden();
    await open(page, 'parents');
    await expect(right).toHaveValue('0');
    await choose('1');
    await expect(right).toHaveValue('1');
    await close(page, 'parents');
    await expect(summary(page, 'parents').locator('.family-readonly')).toHaveCount(0);

    await save(page);
    await expect(page.locator('#member_parents a', { hasText: PARENT })).toBeVisible();
    await expect(page.locator('#member_parents .family-readonly')).toHaveCount(0);
  });

  test('Family - A parent who can only see their child does not change it', async ({ loggedInAs }) => {
    //han.solo, parent of Jacen
    const page = await loggedInAs('readOnlyParent');
    await page.goto('/member/me');
    const child = page.locator('#member_children a', { hasText: TWO_PARENTS.name });
    await expect(child).toBeVisible();
    const id = ((await child.getAttribute('href')) as string).split('/').pop();

    //told on the card of the child, for this parent only
    await child.click();
    await expect(page.locator('#member_parents a', { hasText: TWO_PARENTS.parents[0] })).toBeVisible();
    await expect(page.locator('#member_parents .family-readonly')).toHaveCount(1);
    await expect(page.locator(`a[href$="/member/edit/${id}"]`)).toHaveCount(0);

    await page.goto(`/member/edit/${id}`);
    await expect(page).toHaveURL(/\/member\/me$/);
    await expect(page.locator('#form')).toHaveCount(0);
  });

  test('Family - Parents cannot change who their child is attached to', async ({ loggedInAs }) => {
    //luke.skywalker, parent of Ben
    const page = await loggedInAs('member');
    await page.goto('/member/me');
    await page.locator('a[href*="/member/edit/"]').first().click();
    await expect(page.locator('#form')).toBeVisible();
    await expect(page.locator('input[name="children[]"]')).toHaveCount(0);
    await expect(page.locator('.family-manage-btn')).toHaveCount(0);
    const child = page.locator('#member_children a').first();
    await expect(child).toBeVisible();
    const id = ((await child.getAttribute('href')) as string).split('/').pop();

    await page.goto(`/member/edit/${id}`);
    await expect(page.locator('#form')).toBeVisible();
    await expect(page.locator('.family-links')).toHaveCount(0);
    await expect(page.locator('.family-manage-btn')).toHaveCount(0);
    await expect(page.locator('input[name="parents[]"]')).toHaveCount(0);
    await expect(page.locator('#member_parents a', { hasText: 'SKYWALKER Luke' })).toBeVisible();
  });

  test('Family - A parent invites another member, who refuses', async ({ loggedInAs }) => {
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
    const invitation = page.locator('.family-invitation');
    await expect(invitation).toHaveCount(1);
    await invitation.locator('button[formaction]').click();
    await expect(page.locator('.family-invitation')).toHaveCount(0);
    await expect(page.locator('#family_children tbody tr')).toHaveCount(1);

    page = await loggedInAs('member');
    await page.goto('/family');
    await expect(page.locator('#family_children')).toBeVisible();
    await expect(page.locator('#family_sent tbody tr', { hasText: INVITED })).toHaveCount(0);
  });

  test('Family - Accessibility', async ({ loggedInPage: page }) => {
    await editMember(page, TWO_PARENTS.filter, TWO_PARENTS.name);
    await open(page, 'parents');
    await rows(page, 'parents').nth(1).locator('.family-remove').click();

    let results = await axeBuilder(page).include('#family_parents_modal').analyze();
    expect(results.violations, formatViolations(results.violations)).toEqual([]);

    await close(page, 'parents');
    results = await axeBuilder(page).include('#member_card .family-summary').include('#member_card .family-manage').include('#member_family_status').analyze();
    expect(results.violations, formatViolations(results.violations)).toEqual([]);
  });
});
