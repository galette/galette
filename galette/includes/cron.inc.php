<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Bootstrap of cron scripts
 *
 * Starts Galette in cron mode, and stops unless it runs from cron.
 * Scripts that build links to the instance set $cron_needs_url to true before
 * including this file: they stop when the instance URL is not configured.
 * Then $app and $container are available.
 */

declare(strict_types=1);

use Galette\Core\Galette;
use Galette\Core\Login;
use Galette\Core\Plugins;
use Galette\Core\Preferences;
use Galette\Core\SlimApp;

use function Safe\define;
use function Safe\session_start;

/** @ignore */
require_once __DIR__ . '/galette.inc.php';

/** @var Plugins $plugins */

session_start();
$gapp = new SlimApp(
    plugins: $plugins,
    mode: SlimApp::MODE_CRON,
    zdb: $zdb ?? null,
    preferences: $preferences ?? null
);
$app = $gapp->getApp();

if (isset($needs_update) && $needs_update === true) {
    echo _T("Your Galette database is not present, or not up to date.");
    die(1);
}

$container = $app->getContainer();

Galette::loadRoutes(app: $app, cron: true);
$cron = (PHP_SAPI === 'cli');
if ($cron) {
    $container->get(Login::class)->logCron(
        basename((string)$_SERVER['argv'][0], '.php'),
        $container->get(Preferences::class)
    );
    define('GALETTE_CRON', value: true);
}

if (!$container->get(Login::class)->isCron()) {
    die(1);
}

//a cron run has no incoming request to guess the instance URL from: it has to
//be configured, either as a preference or as the legacy constant
if (
    ($cron_needs_url ?? false) === true
    && $cron
    && empty($container->get(Preferences::class)->getConfigValue('pref_galette_url'))
) {
    echo _T('Please set your instance URL from the advanced configuration, or define the "GALETTE_URI" constant.') . "\n";
    die(1);
}
