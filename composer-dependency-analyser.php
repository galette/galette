<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

$config = new Configuration();

// Optional, functions checked before use; only reported where loaded,
// and an unused ignore is an error
if (extension_loaded('Zend OPcache')) {
    $config->ignoreErrorsOnExtension('ext-zend-opcache', [ErrorType::SHADOW_DEPENDENCY]);
}
if (extension_loaded('exif')) {
    $config->ignoreErrorsOnExtension('ext-exif', [ErrorType::SHADOW_DEPENDENCY]);
}

// Optional, checked before use: OAuth 2 applications and signing in on other
// sites only exist with it
if (extension_loaded('openssl')) {
    $config->ignoreErrorsOnExtension('ext-openssl', [ErrorType::SHADOW_DEPENDENCY]);
}

// Optional, paragonie/sodium_compat provides it where it is missing
if (extension_loaded('sodium')) {
    $config->ignoreErrorsOnExtension('ext-sodium', [ErrorType::SHADOW_DEPENDENCY]);
    $config->ignoreErrorsOnPackage('paragonie/sodium_compat', [ErrorType::UNUSED_DEPENDENCY]);
}

return $config
    ->addPathsToScan([
        'galette/cron',
        'galette/includes',
        'galette/install',
        'galette/webroot',
        'stubs',
        // 'galette/lib' Loaded from the autoloader
    ], isDev: false)

    ->ignoreUnknownClasses(['GalettePaypal\Paypal', 'XHProfRuns_Default'])

    // Only loaded in a conditional block that checks if the environment is dev
    ->ignoreErrorsOnPackages([
        'alisqi/twigqi',
        'php-debugbar/php-debugbar',
    ], [ErrorType::DEV_DEPENDENCY_IN_PROD])

    ->ignoreErrorsOnPackages([
        'symfony/polyfill-php80', //Required by some Slim packages
        'laminas/laminas-stdlib', // Required by... Laminas...
        'laminas/laminas-servicemanager', // Required by... Laminas...
        'paragonie/sodium_compat_ext_sodium', // lcobucci/jwt, from league/oauth2-server, requires ext-sodium
    ], [ErrorType::UNUSED_DEPENDENCY])
;
