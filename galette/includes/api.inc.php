<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * REST API bootstrap
 *
 * Included from main.inc.php, once galette.inc.php has loaded configuration,
 * database and preferences, and before any session is started.
 */

use Galette\Api\Problem;
use Galette\Core\Galette;
use Galette\Core\SlimApp;

/** @var bool $needs_update */
/** @var \Galette\Core\Plugins $plugins */
if ($needs_update || Galette::isUnderMaintenance()) {
    $problem = Problem::fromStatus(503, 'Galette is not available for now, retry later.');
    http_response_code($problem->status);
    header('Content-Type: ' . \Galette\Api\ErrorRenderer::CONTENT_TYPE);
    header('Retry-After: 3600');
    echo $problem->toJson();
    return;
}

$gapp = new SlimApp(
    plugins: $plugins,
    mode: SlimApp::MODE_API,
    zdb: $zdb ?? null,
    preferences: $preferences ?? null
);
/** @var \Analog\Logger $logger */
$gapp->configureApi($logger);

if (!defined('GALETTE_TESTS')) {
    $gapp->getApp()->run();
}
