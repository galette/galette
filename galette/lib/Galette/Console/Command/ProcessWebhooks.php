<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use DI\Attribute\Inject;
use Galette\Webhooks\Dispatcher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Send pending webhooks deliveries
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:webhooks:process',
    description: 'Send pending webhooks deliveries, and retry failed ones that are due'
)]
class ProcessWebhooks extends AbstractCommand
{
    #[Inject]
    protected Dispatcher $dispatcher;

    /**
     * Configure command options
     */
    protected function configure(): void
    {
        $this
            ->addOption(
                name: 'limit',
                shortcut: 'l',
                mode: InputOption::VALUE_REQUIRED,
                description: 'Maximum number of deliveries to send',
                default: Dispatcher::BATCH_SIZE
            );
    }

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = (int)$input->getOption('limit');
        if ($limit < 1) {
            $this->io->error('Limit must be a positive number.');
            return Command::INVALID;
        }

        if ($this->dispatcher->isSuspended()) {
            $this->io->warning('Webhooks are suspended, nothing has been sent.');
            return Command::SUCCESS;
        }

        $report = $this->dispatcher->process($limit);
        $message = sprintf(
            'Webhooks processed: %1$d delivered, %2$d to be retried, %3$d failed.',
            $report->getDelivered(),
            $report->getRetried(),
            $report->getFailed()
        );

        //fails when a delivery has been given up on, as the cron script does
        if ($report->getFailed() > 0) {
            $this->io->warning($message);
            return Command::FAILURE;
        }

        $this->io->success($message);
        return Command::SUCCESS;
    }
}
