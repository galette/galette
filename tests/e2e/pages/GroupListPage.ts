/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

import { type Page, type Locator } from '@playwright/test';
import { RowActionsHelper } from '../helpers/row-actions';

/**
 * Page Object for Groups List Page
 */
export class GroupListPage {
  readonly page: Page;
  readonly groupsTable: Locator;
  readonly newGroupButton: Locator;
  readonly searchInput: Locator;
  readonly message: Locator;
  readonly dialog: Locator;

  constructor(page: Page) {
    this.page = page;
    this.groupsTable = page.locator('table.listing');
    this.newGroupButton = page.locator('#newgroup');
    this.searchInput = page.locator('#groups_search');
    this.message = page.locator('#groups_message');
    this.dialog = page.locator('#group_modal');
  }

  /**
   * Navigate to groups list page
   */
  async goto(): Promise<void> {
    await this.page.goto('/groups');
    await this.page.waitForLoadState('networkidle');
  }

  /**
   * Get all group rows in the table
   */
  getGroupRows(): Locator {
    return this.groupsTable.locator('tbody tr');
  }

  /**
   * Get a specific group row by name
   */
  getGroupRowByName(name: string): Locator {
    return this.groupsTable.locator(`tbody tr:has-text("${name}")`);
  }

  /**
   * Row of a group, by its exact name
   */
  getGroup(name: string): Locator {
    return this.page.locator(`#listed_groups tr[data-name="${name}"]`);
  }

  /**
   * Pick an entry of the actions menu of a group
   */
  async pickAction(name: string, entry: 'group-move' | 'group-add'): Promise<void> {
    await RowActionsHelper.click(this.getGroup(name), `.${entry}`);
    await this.dialog.waitFor({ state: 'visible' });
  }

  /**
   * Choose a parent in the dialog; an empty name stands for the top level
   */
  async chooseParent(name: string): Promise<void> {
    const id = name === '' ? 'none' : await this.getGroup(name).getAttribute('data-group');
    await this.dialog.locator(`label[for="group_parent_${id}"]`).click();
  }

  /**
   * Fill the creation dialog, once opened
   */
  async submitNewGroup(groupName: string): Promise<void> {
    await this.dialog.locator('#new_group_name').fill(groupName);
    await this.dialog.locator('#group_modal_submit').click();
    await this.page.waitForURL(/\/group\/edit\/\d+/);
  }

  /**
   * Create a group from the "New group" button
   */
  async createGroup(groupName: string): Promise<void> {
    await this.newGroupButton.click();
    await this.dialog.waitFor({ state: 'visible' });
    await this.submitNewGroup(groupName);
  }

  /**
   * Click edit button for a group by name
   */
  async editGroupByName(name: string): Promise<void> {
    const row = this.getGroupRowByName(name);
    await RowActionsHelper.click(row, 'a[href*="/group/edit/"]');
    await this.page.waitForURL(/\/group\/edit\/\d+/);
  }

  /**
   * Click delete button for a group by name
   */
  async deleteGroupByName(name: string): Promise<void> {
    const row = this.getGroupRowByName(name);
    await RowActionsHelper.click(row, 'a[href*="/group/remove/"]');
    await this.page.locator('.ui.modal.visible').waitFor({ state: 'visible' });
  }

  /**
   * Get the count of groups in the table
   */
  async getGroupCount(): Promise<number> {
    return await this.getGroupRows().count();
  }

  /**
   * Check if a group exists by name
   */
  async hasGroup(name: string): Promise<boolean> {
    const count = await this.getGroupRowByName(name).count();
    return count > 0;
  }

  /**
   * Export all groups as PDF
   */
  async exportAllGroupsPDF(): Promise<void> {
    const exportButton = this.page.locator('a[href*="/pdf/groups"]').first();
    await exportButton.click();
  }
}

