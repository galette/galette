/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Dark mode tests
 */

import { expect } from '@playwright/test';
import { test } from '../fixtures/auth.fixture';

test.describe('Dark mode', () => {

  for (const scheme of ['light', 'dark'] as const) {
    test(`Dark mode - Follows a device switching to ${scheme}`, async ({ page, context }) => {
      await page.emulateMedia({ colorScheme: scheme === 'dark' ? 'light' : 'dark' });
      await page.goto('/login');

      await Promise.all([
        page.waitForEvent('load'),
        page.emulateMedia({ colorScheme: scheme }),
      ]);

      const cookie = (await context.cookies()).find(({ name }) => name === 'galette_dark_mode');
      expect(cookie?.value).toBe(scheme === 'dark' ? '1' : '0');
    });
  }
});
