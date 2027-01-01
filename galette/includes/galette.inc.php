<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use function Safe\define;
use function Safe\ini_set;

//define galette's root directory
if (!defined('GALETTE_ROOT')) {
    //@phpstan-ignore theCodingMachineSafe.function (dependencies not loaded yet)
    \define('GALETTE_ROOT', __DIR__ . '/../');
}

require_once GALETTE_ROOT . '/includes/sys_config/versions.inc.php';
require_once GALETTE_ROOT . '/includes/sys_config/paths.inc.php';

// check required PHP version...
if (version_compare(PHP_VERSION, GALETTE_PHP_MIN, '<')) {
    echo 'Galette is NOT compliant with your current PHP version. '
        . 'Galette requires PHP ' . GALETTE_PHP_MIN
        . ' minimum and current version is ' . phpversion();
    die(1);
}

// define relative base path templating can use
if (!defined('GALETTE_BASE_PATH')) {
    //@phpstan-ignore theCodingMachineSafe.function (dependencies not loaded yet)
    \define('GALETTE_BASE_PATH', './');
}

//we'll only include relevant parts if we work from installer
$installer = defined('GALETTE_INSTALLER');
// test if galette is already installed or if we're form installer
// and redirect to install page if not
$installed = file_exists(GALETTE_CONFIG_PATH . 'config.inc.php');
if (!$installed && !$installer && (!defined('GALETTE_ENV') || GALETTE_ENV != 'CLI')) {
    header('location: ./installer.php');
    die();
}

if (
    file_exists(GALETTE_CONFIG_PATH . 'behavior.inc.php')
    && !defined('GALETTE_TESTS')
) {
    include_once GALETTE_CONFIG_PATH . 'behavior.inc.php';
}

if ($installer !== true) {
    //If we're not working from installer
    include_once GALETTE_CONFIG_PATH . 'config.inc.php';
}

use Analog\Analog;
use Analog\Handler;
use Analog\Handler\LevelName;
use Galette\Core;

require GALETTE_ROOT . '/vendor/autoload.php';

//start profiling
if (
    defined('GALETTE_XHPROF_PATH')
    && function_exists('xhprof_enable')
) {
    include_once __DIR__ . '/../lib/Galette/Common/XHProf.php';
    $profiler = new Galette\Common\XHProf();
    $profiler->start();
}

if (!defined('GALETTE_MODE')) {
    define('GALETTE_MODE', \Galette\Core\Galette::MODE_PROD);
}
if (!defined('GALETTE_DEBUG')) {
    define('GALETTE_DEBUG', value: false);
}

//debug bar must start before database connection and logger
if (!$installer) {
    \Galette\Debug\DebugBar::boot();
}

//a web interface preference: API clients get no cookie
if (!isset($_COOKIE['show_galette_dashboard']) && !\Galette\Core\SlimApp::isApiRequest()) {
    setcookie(
        'show_galette_dashboard',
        '1',
        [
            'expires'   => time() + 31536000, //valid for a year
            'path'      => '/'
        ]
    );
}

ini_set('display_errors', (defined('GALETTE_TESTS') ? '1' : '0'));

/*------------------------------------------------------------------------------
Logger stuff
------------------------------------------------------------------------------*/

error_reporting(E_ALL);
set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (error_reporting() & $severity) {
        throw new \ErrorException(message: $message, code: 0, severity: $severity, filename: $file, line: $line);
    }
    return true;
});

//change default format so the 3rd param is a string for level name
Analog::$format = "%s - %s - %s - %s\n";
$galette_run_log = null;

if (!defined('GALETTE_LOG_LVL')) {
    if (\Galette\Core\Galette::isDebugEnabled()) {
        define('GALETTE_LOG_LVL', Analog::DEBUG);
    } elseif (defined('GALETTE_TESTS')) {
        define('GALETTE_LOG_LVL', Analog::NOTICE);
    } else {
        define('GALETTE_LOG_LVL', Analog::WARNING);
    }
}

if (defined('GALETTE_TESTS')) {
    $log_path = GALETTE_LOGS_PATH . 'tests.log';
    $galette_log_var = null;
    $galette_run_log = LevelName::init(Handler\Variable::init($galette_log_var));
} else {
    $galette_log_var = null;

    if (!$installer || defined('GALETTE_LOGGER_CHECKED')) {
        $logfile ??= 'galette';
        $log_path = GALETTE_LOGS_PATH . $logfile . '.log';
        $galette_run_log = LevelName::init(Handler\File::init($log_path));
        if (!$installer) {
            //level is not applied to the installer, to keep all details of a failed installation
            $galette_run_log = Handler\Threshold::init([$galette_run_log, 'log'], GALETTE_LOG_LVL);
        }
    } else {
        $galette_run_log = LevelName::init(Handler\Variable::init($galette_log_var));
    }
    if (!$installer) {
        Core\Logs::cleanup();
    }
}

$handler = Analog::handler(\Galette\Debug\DebugBar::wrapLogHandler($galette_run_log));
$logger = new \Analog\Logger();
$logger->handler($handler);

if (!$installer && !defined('GALETTE_TESTS')) {
    //If we're not working from installer nor from tests
    include_once GALETTE_CONFIG_PATH . 'config.inc.php';

    /**
     * Database instantiation
     */
    $zdb = new Core\Db();

    if ($zdb->checkDbVersion()) {

        /**
         * Load preferences
         */
        $preferences = new Core\Preferences($zdb);

        /**
         * Set the path to the current theme; an unknown one, or one that has
         * been removed, gives way to the base theme
         */
        $theme = Core\Themes::resolve((string)$preferences->pref_theme);
        if (!defined('_CURRENT_THEME_PATH')) {
            define(
                '_CURRENT_THEME_PATH',
                GALETTE_THEMES_PATH . $theme . '/'
            );
        }

        if (!defined('GALETTE_THEME')) {
            define(
                'GALETTE_THEME',
                'themes/' . $theme . '/'
            );
        }
    } else {
        $needs_update = true; //phpcs:ignore SlevomatCodingStandard.Variables.UnusedVariable.UnusedVariable -- used in cron and main.inc.php
    }
}

$plugins = new Galette\Core\Plugins();
//make sure plugins autoload is called before session start
$plugins->autoload(GALETTE_PLUGINS_PATH);
