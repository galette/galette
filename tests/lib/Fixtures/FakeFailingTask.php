<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Fixtures;

use Galette\Core\ScheduledTasks\ScheduledTaskInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Task of a plugin that fails
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class FakeFailingTask implements ScheduledTaskInterface
{
    /**
     * Name
     */
    public function getName(): string
    {
        return 'fake:failing';
    }

    /**
     * Description
     */
    public function getDescription(): string
    {
        return 'Task of a plugin that fails';
    }

    /**
     * Run the task
     *
     * @param OutputInterface $output Output
     */
    public function run(OutputInterface $output): int
    {
        $output->writeln('FakeFailingTask failed');
        return Command::FAILURE;
    }
}
