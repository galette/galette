<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Webhooks\Dispatcher;

/** @ignore */
require_once __DIR__ . '/../includes/cron.inc.php';

/** @var \Psr\Container\ContainerInterface $container */

$report = $container->get(Dispatcher::class)->process();

//stay silent on success so cron does not notify the administrator on every run;
//only report (and fail) when a delivery has been given up on
if ($report->getFailed() > 0) {
    echo sprintf(
        //TRANS: %1$d is the number of delivered webhooks, %2$d the number of failed ones
        _T('Webhooks processed: %1$d delivered, %2$d failed.'),
        $report->getDelivered(),
        $report->getFailed()
    ) . "\n";
    exit(1);
}

exit(0);
