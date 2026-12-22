#!/usr/bin/env node

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Build Fomantic UI with the Galette theme.
 *
 * Replaces the build of Fomantic itself, that compiles the whole LESS four times:
 * minified or not, left-to-right and right-to-left. Here LESS is compiled once per
 * palette, everything else is derived from the result.
 *
 * semantic.json holds the components to build, and the palettes. A palette is the
 * Galette theme, along with an optional directory of overrides laid out like the
 * theme is: {"dark": "ui/semantic/galette-dark"} is built as semantic.dark.min.css.
 * The first palette is the default one, its files are not suffixed.
 */

import { cpSync, existsSync, mkdirSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { basename, dirname, extname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { parseArgs } from 'node:util';
import autoprefixer from 'autoprefixer';
import CleanCSS from 'clean-css';
import esbuild from 'esbuild';
import less from 'less';
import postcss from 'postcss';
import rtlcss from 'rtlcss';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const FOMANTIC = join(ROOT, 'node_modules/fomantic-ui');
const THEME = join(ROOT, 'ui/semantic');
const IMAGES = join(ROOT, 'ui/images');
const EMOJIS = join(ROOT, 'node_modules/@twemoji/svg');
//LESS imports are relative: sources of Fomantic and of Galette have to be gathered
const SOURCES = join(ROOT, 'semantic/src');
const OUTPUT = join(ROOT, 'galette/webroot/themes/default/ui');

//same as the ones of Fomantic, see tasks/config/tasks.js there
const BROWSERS = [
  'last 2 Chrome versions',
  'last 2 Firefox versions',
  'last 2 Safari versions',
  'last 4 iOS major versions',
  'last 4 Android major versions',
  'last 4 ChromeAndroid versions',
  'Edge 12',
  'ie 11'
];

const EMOJI_MAP = /^@emoji-map:\s*\{([^}]*)\}/m;
const EMOJI_ENTRY = /^\s*([\w-]+)\s*:\s*([^;]+?)\s*;\s*$/;

const USAGE = `Usage: node bin/build-fomantic.mjs [options] [css] [js] [assets]

Build everything when no part is given.

  -h, --help    Display this help`;

function readJSON(path) {
  return JSON.parse(readFileSync(path, 'utf8'));
}

function getConfig() {
  const { components, palettes } = readJSON(join(ROOT, 'semantic.json'));
  return { components, palettes: Object.entries(palettes) };
}

function getBanner() {
  const { version } = readJSON(join(FOMANTIC, 'package.json'));
  return `/*
 * # Fomantic UI - ${version}
 * https://github.com/fomantic/Fomantic-UI
 * https://fomantic-ui.com/
 *
 * Released under the MIT license
 * https://opensource.org/licenses/MIT
 */
`;
}

/** Copy style sheets and variables, leaving assets out */
function copyStyles(from, to) {
  cpSync(from, to, { recursive: true, filter: (path) => basename(path) !== 'assets' });
}

/** Start again from genuine sources, so nothing removed since the last build remains */
function syncSources() {
  rmSync(SOURCES, { recursive: true, force: true });
  for (const name of ['definitions', 'themes', 'theme.less', 'overrides.less']) {
    copyStyles(join(FOMANTIC, 'src', name), join(SOURCES, name));
  }
  copyStyles(join(THEME, 'theme.config'), join(SOURCES, 'theme.config'));
  copyStyles(join(THEME, 'galette'), join(SOURCES, 'themes/galette'));
}

/** Fomantic loads its site directory after the theme: this is where a palette goes */
function syncPalette(overrides) {
  const site = join(SOURCES, 'site');
  rmSync(site, { recursive: true, force: true });
  if (overrides) {
    copyStyles(join(ROOT, overrides), site);
  }
}

/** Path of each component that has a file of this type, in the order of semantic.json */
function getComponents(root, components, extension) {
  const definitions = join(root, 'definitions');
  const groups = readdirSync(definitions);
  return components.flatMap((component) =>
    groups
      .map((group) => join(definitions, group, `${component}.${extension}`))
      .filter((path) => existsSync(path))
  );
}

/** Emojis as [file name, emoji name], from the last theme that defines them */
function getEmojis() {
  const theme = /^@emoji\s*:\s*'([^']+)'/m.exec(readFileSync(join(SOURCES, 'theme.config'), 'utf8'))[1];
  const map = ['themes/default', `themes/${theme}`, 'site']
    .map((dir) => join(SOURCES, dir, 'elements/emoji.variables'))
    .filter((path) => existsSync(path))
    .map((path) => EMOJI_MAP.exec(readFileSync(path, 'utf8')))
    .findLast((match) => match !== null);

  const lines = (map?.[1] ?? '').split('\n').filter((line) => line.trim() !== '');
  if (lines.length === 0) {
    throw new Error('No emojis found in the variables of the theme');
  }
  return lines.map((line) => {
    const entry = EMOJI_ENTRY.exec(line);
    if (entry === null) {
      throw new Error(`Unexpected line in the emojis map: ${line}`);
    }
    return [entry[1], entry[2]];
  });
}

async function compileLess(path, variables = {}) {
  try {
    const { css } = await less.render(readFileSync(path, 'utf8'), {
      filename: path,
      modifyVars: variables
    });
    return css;
  } catch (e) {
    //errors of LESS are not Error instances, and would be displayed as [object Object]
    throw new Error(`${e.filename ?? path}:${e.line}:${e.column} ${e.message}`, { cause: e });
  }
}

/**
 * LESS needs seconds to loop over thousands of emojis: have it compile a single one,
 * and repeat the rule it gives.
 */
async function compileEmojis(path) {
  const css = await compileLess(path, { 'emoji-map': '{ emoji-file: emoji-name; }' });
  const rule = /^[^\n{}]*emoji-name[^{}]*\{[^{}]*emoji-file[^{}]*\}\n/m;
  if (!rule.test(css)) {
    throw new Error('The rule of the emojis was not found in the compiled component');
  }
  return css.replace(rule, (model) =>
    getEmojis()
      .map(([file, name]) => model.replaceAll('emoji-file', file).replaceAll('emoji-name', name))
      .join('')
  );
}

async function buildPalette(palette, isDefault, components, banner) {
  const compiled = [];
  for (const path of getComponents(SOURCES, components, 'less')) {
    compiled.push(await (basename(path) === 'emoji.less' ? compileEmojis(path) : compileLess(path)));
  }
  const css = compiled.join('\n').replaceAll('../../themes', 'themes');

  const ltr = postcss([autoprefixer({ overrideBrowserslist: BROWSERS })]).process(css, { from: undefined });
  const rtl = postcss([rtlcss()]).process(ltr.root.clone(), { from: undefined });

  const suffix = isDefault ? '' : `.${palette}`;
  for (const [name, { css: source }] of [[`semantic${suffix}`, ltr], [`semantic${suffix}.rtl`, rtl]]) {
    const { styles, errors } = new CleanCSS({
      inline: false,
      rebase: false,
      level: { 1: { specialComments: false } }
    }).minify(source);
    if (errors.length > 0) {
      throw new Error(`${name}: ${errors.join(', ')}`);
    }
    writeFileSync(join(OUTPUT, `${name}.min.css`), banner + styles);
  }
}

export async function buildCSS() {
  const { components, palettes } = getConfig();
  mkdirSync(OUTPUT, { recursive: true });
  syncSources();
  for (const [index, [palette, overrides]] of palettes.entries()) {
    syncPalette(overrides);
    await buildPalette(palette, index === 0, components, getBanner());
  }
}

export async function buildJS() {
  const { components } = getConfig();
  mkdirSync(OUTPUT, { recursive: true });
  const source = getComponents(join(FOMANTIC, 'src'), components, 'js')
    .map((path) => readFileSync(path, 'utf8'))
    .join('\n');
  const { code } = await esbuild.transform(source, {
    minify: true,
    legalComments: 'none',
    target: 'es2020'
  });
  writeFileSync(join(OUTPUT, 'semantic.min.js'), getBanner() + code);
}

/** Copy the assets of the themes that are used */
export async function buildAssets() {
  const themes = join(OUTPUT, 'themes');
  const galette = join(themes, 'galette/assets');

  cpSync(join(FOMANTIC, 'src/themes/default/assets'), join(themes, 'default/assets'), { recursive: true });
  if (existsSync(join(THEME, 'galette/assets'))) {
    cpSync(join(THEME, 'galette/assets'), galette, { recursive: true });
  }
  for (const image of ['bg.png', 'bg-rtl.png']) {
    cpSync(join(IMAGES, image), join(galette, 'images', image));
  }
  cpSync(EMOJIS, join(galette, 'emojis'), {
    recursive: true,
    filter: (path) => path === EMOJIS || extname(path) === '.svg'
  });
}

export async function buildAll() {
  await Promise.all([buildCSS(), buildJS(), buildAssets()]);
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  const parts = { css: buildCSS, js: buildJS, assets: buildAssets };
  const { values, positionals } = parseArgs({
    allowPositionals: true,
    options: { help: { type: 'boolean', short: 'h' } }
  });
  const unknown = positionals.filter((part) => !(part in parts));

  if (values.help || unknown.length > 0) {
    console.log(unknown.length > 0 ? `Unknown part: ${unknown.join(', ')}\n\n${USAGE}` : USAGE);
    process.exitCode = unknown.length > 0 ? 1 : 0;
  } else if (positionals.length === 0) {
    await buildAll();
  } else {
    for (const part of positionals) {
      await parts[part]();
    }
  }
}
