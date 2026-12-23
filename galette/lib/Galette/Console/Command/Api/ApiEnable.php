<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\Api;

use Galette\Console\Command\AbstractServiceSwitch;
use Galette\Core\Galette;
use Galette\Core\ServiceSwitches;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Enable the REST API
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'api:enable',
    description: 'Enable the REST API'
)]
class ApiEnable extends AbstractServiceSwitch
{
    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (Galette::isDemo()) {
            $this->io->error('The REST API cannot be enabled in demo mode.');
            return Command::FAILURE;
        }

        $this->io->title('Enable the REST API');

        return $this->change(ServiceSwitches::API, enabled: true);
    }
}
