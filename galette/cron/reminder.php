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
use Galette\Repository\Reminders;

$cron_needs_url = true;
/** @ignore */
require_once __DIR__ . '/../includes/cron.inc.php';

/** @var \Psr\Container\ContainerInterface $container */

$preferences = $container->get(Preferences::class);
$factory = $container->get(ObjectFactory::class);
$reminders = $factory->make(Reminders::class);
$list_reminders = $reminders->getList(nomail: false);

//queue the due reminders, then drain the queue respecting the configured
//throttling (delay, hourly/daily quota shared with mass mailings)
$queue = $factory->make(MailingQueue::class, ['preferences' => $preferences]);
$queue->enqueueReminders($list_reminders);

$result = $queue->drain(only_mailing_id: null, kind: MailingQueue::KIND_REMINDER);

//called from a cron: successes and warnings have been stored into history and
//logged. Stay completely silent unless something failed, otherwise cron would
//notify the administrator on every (successful) run. A reached rate limit is
//not an error: the remaining messages are sent on the next runs.
if ($result['failed'] > 0) {
    echo str_replace(
        ['%sent', '%failed'],
        [(string)$result['sent'], (string)$result['failed']],
        _T("Reminders processed: %sent sent, %failed failed.")
    ) . "\n";
    exit(1);
}

exit(0);
