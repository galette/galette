/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

import { type Locator } from '@playwright/test';

/**
 * Helper functions for the actions menu ("⋮") of list rows
 *
 * The entries of the menu are hidden in their row until the menu is opened;
 * then they are moved under the body, so they must be looked for in the
 * visible menu, not in the row.
 */
export class RowActionsHelper {

  /**
   * Open the actions menu of a row
   * @param row - Locator of the table row
   * @returns Locator for the opened menu
   */
  static async open(row: Locator): Promise<Locator> {
    // the row may be displayed before scripts are run: the click would be lost
    await row.page().waitForLoadState('load');
    await row.locator('.row-actions').click();
    const menu = row.page().locator('.row-actions-menu.visible');
    await menu.waitFor({ state: 'visible' });
    return menu;
  }

  /**
   * Open the actions menu of a row and click one of its entries
   * @param row - Locator of the table row
   * @param selector - Selector of the entry, inside the menu
   */
  static async click(row: Locator, selector: string): Promise<void> {
    const menu = await RowActionsHelper.open(row);
    await menu.locator(selector).click();
  }

  /**
   * Row having an entry in its actions menu, before the menu is opened
   * @param rows - Locator of the table rows
   * @param selector - Selector of the entry
   * @returns Locator for the first matching row
   */
  static rowWith(rows: Locator, selector: string): Locator {
    return rows.filter({ has: rows.page().locator(selector) }).first();
  }
}
