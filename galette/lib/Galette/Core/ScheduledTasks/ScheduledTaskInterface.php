<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\ScheduledTasks;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * A task the cron command runs on every call
 *
 * Runs are frequent, every few minutes up to once an hour: a task decides
 * itself whether something is due, and does nothing otherwise.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
interface ScheduledTaskInterface
{
    /**
     * Name, given to cron --only
     *
     * Names of plugins tasks must start with the plugin route and a colon, as
     * "myplugin:reminders"; others are ignored.
     */
    public function getName(): string;

    /**
     * What the task does, shown by cron --list
     */
    public function getDescription(): string;

    /**
     * Run the task
     *
     * Stays silent when everything went fine, so cron does not mail the
     * administrator on every run: write what was done with
     * OutputInterface::VERBOSITY_VERBOSE only.
     *
     * @param OutputInterface $output Output
     *
     * @return int One of Command::SUCCESS, Command::FAILURE
     */
    public function run(OutputInterface $output): int;
}
