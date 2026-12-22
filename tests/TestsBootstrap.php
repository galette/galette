<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/*
 * Test bootstrap
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */


require_once __DIR__ . '/test_env.inc.php';
require_once __DIR__ . '/init_test_data.php';

//TODO: maybe is there a better way to do
$logfile = 'galette_tests'; //phpcs:ignore SlevomatCodingStandard.Variables.UnusedVariable.UnusedVariable -- used in galette.inc.php
require_once GALETTE_BASE_PATH . 'includes/galette.inc.php';

//disabled news and disabled plugins
touch(GALETTE_PLUGINS_DATA_PATH . '/plugin_plugin-news_disabled');
touch(GALETTE_PLUGINS_DATA_PATH . '/plugin_plugin-disabled_disabled');

$session_name = 'galette_tests';
$session = new \RKA\SessionMiddleware([
    'name'      => $session_name,
    'lifetime'  => 0
]);
if (session_status() === PHP_SESSION_NONE) {
    $session->start();
}

if (!defined('_CURRENT_THEME_PATH')) {
    define(
        '_CURRENT_THEME_PATH',
        GALETTE_THEMES_PATH . 'classic/'
    );
}

require_once GALETTE_BASE_PATH . 'includes/main.inc.php';

//the mandatory second factor policies are behind a feature flag; the suite
//exercises them, and cannot turn debug mode on to declare the flag for real
\Galette\Core\TwoFactorAuth::forceRequiredAvailable(available: true);
//most tests send mails without going through the authentication middleware,
//which trusts requests from logged in users to build links; tests on
//anonymous requests withdraw that trust themselves
\Galette\Core\GaletteMail::trustRequest();
/** @var \Galette\Core\SlimApp $gapp - declared in main.inc.php */
/** @var \DI\Container $container */
$container = $gapp->getContainer();
$container->get(\Galette\Core\I18n::class)->changeLanguage('en_US');

/** @var string $testenv - declared in test_env.inc.php */
if (
    $testenv !== 'UPDATE'
    && $testenv !== 'FAIL'
) {
    $fc = $container->get(\Galette\Entity\FieldsConfig::class);
    $categorized_fields = $fc->getCategorizedFields();
    foreach ($categorized_fields as &$fieldset) {
        foreach ($fieldset as &$field) {
            if ($field['field_id'] == 'fingerprint') {
                $field['visible'] = \Galette\Entity\FieldsConfig::ALL; //make sure fingerprint field is visible
            }
        }
    }
    $fc->setFields($categorized_fields);

    //the database has just been installed: the first launch assistant would
    //send administrators away from the dashboard
    $container->get(\Galette\Core\Preferences::class)->updateFirstLaunch(
        \Galette\Core\Preferences::FIRST_LAUNCH_DONE
    );
}

//each test opens its own connection
$container->get(\Galette\Core\Db::class)->db->getDriver()->getConnection()->disconnect();
