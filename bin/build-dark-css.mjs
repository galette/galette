#!/usr/bin/env node

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Generate the dark mode stylesheet shipped with Galette, ui/css/dark.css.
 *
 * DarkReader needs the CSS engine of a browser: this is not part of the build, that
 * has none. The result is versioned, and has to be generated again each time the
 * Galette theme, Fomantic UI, DarkReader or Playwright change; e2e tests check it is
 * up to date. The browser is always the one of Playwright: another version may write
 * the same styles in a different way.
 */

import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { parseArgs } from 'node:util';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const STYLESHEET = join(ROOT, 'galette/webroot/themes/default/ui/semantic.min.css');
const DARKREADER = join(ROOT, 'node_modules/darkreader/darkreader.js');

export const OUTPUT = join(ROOT, 'ui/css/dark.css');

//same as in galette/templates/default/elements/scripts.html.twig
const THEME = { brightness: 100, contrast: 90, sepia: 10 };

const HEADER = `/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

`;

const USAGE = `Usage: node bin/build-dark-css.mjs [options]

Generate ui/css/dark.css from the built theme: run "npm run build" and
"npx playwright install chromium" first.

  -h, --help        Display this help`;

/**
 * Generate the stylesheet from an empty Playwright page
 */
export async function generateDarkCSS(page) {
  await page.setContent('<!DOCTYPE html><html><head></head><body></body></html>');
  await page.addStyleTag({ content: readFileSync(STYLESHEET, 'utf8') });
  await page.addScriptTag({ path: DARKREADER });
  const css = await page.evaluate((theme) => {
    window.DarkReader.enable(theme);
    return window.DarkReader.exportGeneratedCSS();
  }, THEME);

  //those variables are only set while DarkReader is running: keep their fallback
  return HEADER + css
    .replace(/var\(--darkreader-(?:background|text|border)-[0-9a-f]+, (#[0-9a-f]+|rgba?\([^()]*\))\)/g, '$1')
    .replace(/^\/\*\s[\s\S]*?\*\/\s*/, '')
    .trimEnd() + '\n';
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  const { values } = parseArgs({
    options: { help: { type: 'boolean', short: 'h' } }
  });

  if (values.help) {
    console.log(USAGE);
  } else {
    const { chromium } = await import('@playwright/test');
    const browser = await chromium.launch();
    try {
      const css = await generateDarkCSS(await browser.newPage());
      mkdirSync(dirname(OUTPUT), { recursive: true });
      writeFileSync(OUTPUT, css);
    } finally {
      await browser.close();
    }
  }
}
