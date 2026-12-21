/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

import { type Page, type Locator } from '@playwright/test';

/**
 * Page Object for Group Form Page (Add/Edit)
 */
export class GroupFormPage {
  readonly page: Page;
  readonly groupNameInput: Locator;
  readonly saveButton: Locator;
  readonly cancelButton: Locator;
  readonly addMemberButton: Locator;

  constructor(page: Page) {
    this.page = page;
    this.groupNameInput = page.locator('input[name="group_name"]');
    this.saveButton = page.locator('button[type="submit"][name="valid"]');
    this.cancelButton = page.locator('a:has-text("Cancel"), a:has-text("Annuler")').first();
    this.addMemberButton = page.locator('#person_add_btn');
  }

  /**
   * Navigate to group edit page
   */
  async goto(groupId: number): Promise<void> {
    await this.page.goto(`/group/edit/${groupId}`);
    await this.page.waitForLoadState('networkidle');
  }

  /**
   * Get the current group name
   */
  async getGroupName(): Promise<string> {
    return await this.groupNameInput.inputValue();
  }

  /**
   * Set the group name
   */
  async setGroupName(name: string): Promise<void> {
    await this.groupNameInput.clear();
    await this.groupNameInput.fill(name);
  }

  /**
   * Save the form
   */
  async save(): Promise<void> {
    await this.saveButton.click();
    await this.page.waitForLoadState('networkidle');
  }

  /**
   * Cancel and go back to groups list
   */
  async cancel(): Promise<void> {
    await this.cancelButton.click();
    await this.page.waitForURL(/\/groups/);
  }

  /**
   * Search for a person to add, and check it
   */
  async checkPerson(search: string): Promise<void> {
    await this.page.locator('#person_add_search').fill(search);
    await this.page.locator('#person_add_results label').filter({ hasText: search }).first().click();
  }

  /**
   * Add persons to the group, all with the same role
   */
  async addPersons(searches: string[], role: 'member' | 'manager' | 'both' = 'member'): Promise<void> {
    for (const search of searches) {
      await this.checkPerson(search);
    }
    await this.page.locator(`label[for="person_add_role_${role}"]`).click();
    await this.addMemberButton.click();
    for (const search of searches) {
      await this.page.locator('#group_persons_list tr[data-linked="0"]').filter({ hasText: search }).waitFor({ state: 'visible' });
    }
  }

  /**
   * Add a member to the group
   */
  async addMember(search: string): Promise<void> {
    await this.addPersons([search]);
  }

  /**
   * Row of a person in the group, by its displayed name
   */
  getPersonRow(name: string): Locator {
    return this.page.locator('#group_persons_list tbody tr[data-person]').filter({ hasText: name });
  }

  /**
   * Get the list of current members in the group
   */
  getMembersList(): Locator {
    return this.page.locator('#group_persons_list tbody tr[data-person]').filter({
      has: this.page.locator('.person-role input:checked:not([value="manager"])'),
    });
  }

  /**
   * Get the list of current managers in the group
   */
  getManagersList(): Locator {
    return this.page.locator('#group_persons_list tbody tr[data-person]').filter({
      has: this.page.locator('.person-role input:checked:not([value="member"])'),
    });
  }

  /**
   * Check if a member is in the group
   */
  async hasMember(memberName: string): Promise<boolean> {
    const members = this.getMembersList();
    const count = await members.filter({ hasText: memberName }).count();
    return count > 0;
  }
}

