<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\ScheduledTasks;

use Galette\Webhooks\Dispatcher;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Send pending webhooks deliveries, and retry failed ones that are due
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class WebhooksTask implements ScheduledTaskInterface
{
    /**
     * Constructor
     *
     * @param Dispatcher $dispatcher Webhooks dispatcher
     */
    public function __construct(private Dispatcher $dispatcher)
    {
    }

    /**
     * Name
     */
    public function getName(): string
    {
        return 'webhooks';
    }

    /**
     * Description
     */
    public function getDescription(): string
    {
        return 'Send pending webhooks deliveries, and retry failed ones that are due';
    }

    /**
     * Run the task
     *
     * @param OutputInterface $output Output
     */
    public function run(OutputInterface $output): int
    {
        if (!$this->dispatcher->isEnabled()) {
            $output->writeln('Webhooks are disabled.', OutputInterface::VERBOSITY_VERBOSE);
            return Command::SUCCESS;
        }

        $report = $this->dispatcher->process();
        $message = sprintf(
            'Webhooks processed: %1$d delivered, %2$d to be retried, %3$d failed.',
            $report->getDelivered(),
            $report->getRetried(),
            $report->getFailed()
        );
        //fails when a delivery has been given up on
        if ($report->getFailed() > 0) {
            $output->writeln($message);
            return Command::FAILURE;
        }
        $output->writeln($message, OutputInterface::VERBOSITY_VERBOSE);
        return Command::SUCCESS;
    }
}
