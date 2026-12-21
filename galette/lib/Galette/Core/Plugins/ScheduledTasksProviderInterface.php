<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Plugins;

use Galette\Core\ScheduledTasks\ScheduledTaskInterface;

/**
 * Scheduled tasks provider interface
 *
 * A plugin implementing it on its main class adds its tasks to the cron
 * command, so a single cron job runs those of Galette and of every plugin.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
interface ScheduledTasksProviderInterface
{
    /**
     * Get tasks classes
     *
     * Tasks are built from the container.
     *
     * @return list<class-string<ScheduledTaskInterface>>
     */
    public function getScheduledTasks(): array;
}
