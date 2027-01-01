<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\MailingQueue;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences;

$cron_needs_url = true;
/** @ignore */
require_once __DIR__ . '/../includes/cron.inc.php';

/** @var \Psr\Container\ContainerInterface $container */

$preferences = $container->get(Preferences::class);
//this is the generic drainer: it may encounter reminder rows too
$queue = $container->get(ObjectFactory::class)->make(MailingQueue::class, ['preferences' => $preferences]);
$result = $queue->drain();

//stay silent on success so cron does not notify the administrator on every run;
//only report (and fail) when something actually failed
if ($result['failed'] > 0) {
    echo str_replace(
        ['%sent', '%failed'],
        [(string)$result['sent'], (string)$result['failed']],
        _T("Mailing queue processed: %sent sent, %failed failed.")
    ) . "\n";
    exit(1);
}

exit(0);
