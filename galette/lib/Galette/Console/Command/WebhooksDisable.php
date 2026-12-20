<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use Galette\Core\Galette;
use Galette\Core\ServiceSwitches;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Disable webhooks
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:webhooks:disable',
    description: 'Stop sending webhooks on the whole instance; notifications are kept'
)]
class WebhooksDisable extends AbstractServiceSwitch
{
    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (Galette::isDemo()) {
            $this->io->error('Webhooks cannot be disabled in demo mode.');
            return Command::FAILURE;
        }

        $this->io->title('Disable webhooks');

        return $this->change(ServiceSwitches::WEBHOOKS, enabled: false);
    }
}
