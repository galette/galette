#!/usr/bin/env node

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Build the assets of the plugins checked out in galette/plugins.
 *
 * Built files are not versioned: pulling or switching branch leaves the previous
 * ones in place. A checksum of the sources is kept in the git directory of each
 * plugin once built, only plugins whose sources no longer match are built again.
 *
 * Plugins that are not git checkouts are ignored: releases are already built.
 */

import { execFileSync, spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { existsSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';

const PLUGINS = resolve(dirname(fileURLToPath(import.meta.url)), '../galette/plugins');
const SOURCES = /\.(js|mjs|cjs|ts|css|scss|less|json)$/;
const NOT_SOURCES = /^(tests|lang)\//;

const USAGE = `Usage: npm run build:plugins [-- [options] [plugin-directory...]]

  -f, --force   Build even when assets are up to date
  -h, --help    Display this help`;

/** Run git in a plugin, get the paths or values it displays */
function git(dir, ...args) {
  return execFileSync('git', ['-C', dir, ...args], { encoding: 'utf8' })
    .split(/[\0\n]/)
    .filter((line) => line !== '');
}

/** Does this directory hold a git checkout whose assets have to be built? */
function isBuildable(dir) {
  //a .git file rather than a directory is a worktree
  if (!existsSync(join(dir, '.git')) || !existsSync(join(dir, 'package.json'))) {
    return false;
  }
  return JSON.parse(readFileSync(join(dir, 'package.json'), 'utf8')).scripts?.build !== undefined;
}

/** Checksum of the files assets are built from, local changes included */
function getChecksum(dir) {
  const hash = createHash('sha256');
  //untracked files too, a source may not have been added yet
  const files = git(dir, 'ls-files', '-z', '--cached', '--others', '--exclude-standard');
  for (const file of [...new Set(files)].sort()) {
    const path = join(dir, file);
    if (SOURCES.test(file) && !NOT_SOURCES.test(file) && existsSync(path)) {
      hash.update(`${file}\0`).update(readFileSync(path)).update('\0');
    }
  }
  return hash.digest('hex');
}

/** Built files are the ignored ones of the webroot */
function hasAssets(dir) {
  return git(dir, 'ls-files', '-z', '--others', '--ignored', '--exclude-standard', '--', 'webroot').length > 0;
}

/** Are installed node modules those of the lock file? */
function hasModules(dir) {
  const installed = join(dir, 'node_modules/.package-lock.json');
  const lock = join(dir, 'package-lock.json');
  return existsSync(installed)
    && (!existsSync(lock) || statSync(installed).mtimeMs >= statSync(lock).mtimeMs);
}

function npm(dir, ...args) {
  return spawnSync('npm', args, { cwd: dir, stdio: 'inherit' }).status === 0;
}

function build(dir) {
  const install = existsSync(join(dir, 'package-lock.json')) ? 'ci' : 'install';
  return (hasModules(dir) || npm(dir, install, '--no-audit', '--no-fund')) && npm(dir, 'run', 'build');
}

const { values: options, positionals } = parseArgs({
  allowPositionals: true,
  options: {
    force: { type: 'boolean', short: 'f', default: false },
    help: { type: 'boolean', short: 'h', default: false }
  }
});

if (options.help) {
  console.log(USAGE);
  process.exit(0);
}

const buildable = readdirSync(PLUGINS).filter((name) => isBuildable(join(PLUGINS, name)));
const unknown = positionals.filter((name) => !buildable.includes(name));
if (unknown.length > 0) {
  console.error(`Nothing to build in: ${unknown.join(', ')}`);
  process.exit(1);
}

const failed = [];
for (const name of positionals.length > 0 ? positionals : buildable) {
  const dir = join(PLUGINS, name);
  const stamp = resolve(dir, git(dir, 'rev-parse', '--git-dir')[0], 'galette-assets');
  const checksum = getChecksum(dir);
  const known = existsSync(stamp) ? readFileSync(stamp, 'utf8') : null;

  if (!options.force && known === checksum && hasAssets(dir)) {
    console.log(`${name}: up to date`);
    continue;
  }

  console.log(`${name}: building`);
  //a failed build may leave broken files behind
  rmSync(stamp, { force: true });
  if (build(dir)) {
    writeFileSync(stamp, checksum);
  } else {
    failed.push(name);
  }
}

if (failed.length > 0) {
  console.error(`Build failed: ${failed.join(', ')}`);
  process.exit(1);
}
