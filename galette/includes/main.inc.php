<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\Galette;
use Galette\Core\Plugins;
use Galette\Core\SlimApp;
use Galette\Core\Themes;
use Galette\OAuth\PostedAuthorization;
use RKA\SessionMiddleware;

use function Safe\define;
use function Safe\ini_get;
use function Safe\ini_set;

if (!defined('GLOB_BRACE')) {
    \define('GLOB_BRACE', 0); //@phpstan-ignore theCodingMachineSafe.function (dependencies not loaded yet)
}

//define galette's root directory
if (!defined('GALETTE_ROOT')) {
    \define('GALETTE_ROOT', __DIR__ . '/../'); //@phpstan-ignore theCodingMachineSafe.function (dependencies not loaded yet)
}

// define relative base path templating can use
if (!defined('GALETTE_BASE_PATH')) {
    \define('GALETTE_BASE_PATH', '../'); //@phpstan-ignore theCodingMachineSafe.function (dependencies not loaded yet)
}
/** @var bool $needs_update */
$needs_update = false;
/** @ignore */
require_once GALETTE_ROOT . 'includes/galette.inc.php';

//REST API requests: no session, answered with JSON
if (!defined('GALETTE_INSTALLER') && SlimApp::isApiRequest()) {
    require GALETTE_ROOT . 'includes/api.inc.php';
    return;
}

//applications may post their request: sent again as a link, before any session is started
$authorization_location = defined('GALETTE_INSTALLER') ? null : PostedAuthorization::getLocation($_SERVER, $_POST);
if ($authorization_location !== null) {
    header('Location: ' . $authorization_location, replace: true, response_code: 303);
    return;
}

/** @var Plugins $plugins */

//CONFIGURE AND START SESSION

//Session duration
//See https://php.net/manual/en/session.configuration.php#ini.session.cookie-lifetime
//Preferences are unavailable from the installer, from tests, and while database
//needs an update; the constant is then the only source left.
//GALETTE_TIMEOUT is deliberately not defined from the preference: doing so
//would make the setting look overridden by behavior.inc.php on the advanced
//configuration page, and log a bogus warning on every read.
$session_lifetime = 0;
if (isset($preferences)) {
    $session_lifetime = (int)$preferences->getConfigValue('pref_session_timeout');
} elseif (defined('GALETTE_TIMEOUT')) {
    $session_lifetime = (int)GALETTE_TIMEOUT;
}

$session_name = '';
//since PREFIX_DB and NAME_DB are required to properly instantiate sessions,
// we have to check here if they're assigned
/** @var bool $installer */
if ($installer || !defined('PREFIX_DB') || !defined('NAME_DB')) {
    $session_name = 'install_' . str_replace('.', '_', GALETTE_VERSION);
} else {
    $session_name = PREFIX_DB . '_' . NAME_DB . '_' . str_replace('.', '_', GALETTE_VERSION);
}
$session_name = 'galette_' . $session_name;
$session = new SessionMiddleware([
    'name'      => $session_name,
    'lifetime'  => $session_lifetime,
    //the middleware overrides the setting of PHP
    'secure'    => Galette::isHttps() || (bool)ini_get('session.cookie_secure')
]);

if (session_status() === PHP_SESSION_NONE) {
    //Do not send the session cookie along with cross site requests.
    //"Lax" rather than "Strict", so that following a link from an
    //email or from the association website does not look like a logged out
    //session.
    ini_set('session.cookie_samesite', 'Lax');
    $session->start();
}
//an administrator may preview another theme; to be set before the view is built
if (!$needs_update) {
    Themes::setPreview($_SESSION[Themes::SESSION_PREVIEW] ?? null);
}
//Galette needs database update!
if ($needs_update) {
    //preferences are not loaded
    define('GALETTE_THEME', 'themes/' . Themes::resolve(Themes::DEFAULT) . '/');
    $gapp = new SlimApp(plugins: $plugins, mode: SlimApp::MODE_NEED_UPDATE, zdb: $zdb ?? null);
} else {
    //database and preferences opened while booting are not opened again
    $gapp = new SlimApp(plugins: $plugins, zdb: $zdb ?? null, preferences: $preferences ?? null);
}
/** @var \Analog\Logger $logger */
$gapp->configure($session, $logger);
$app = $gapp->getApp();

if (!defined('GALETTE_TESTS')) {
    $app->run();
}

if (isset($profiler)) {
    $profiler->stop();
}
