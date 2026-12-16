<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Plugins;

use Galette\Console\Command\AbstractCommand;

/**
 * Console commands provider interface
 *
 * A plugin implementing it on its main class adds its commands to
 * bin/console, so they can be run from a cron job.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
interface ConsoleCommandsProviderInterface
{
    /**
     * Get commands classes
     *
     * Commands are built from the container. Their names must start with the
     * plugin route and a colon, as "myplugin:reminders"; others are ignored.
     *
     * @return list<class-string<AbstractCommand>>
     */
    public function getConsoleCommands(): array;
}
