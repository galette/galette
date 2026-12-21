<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\Api;

use Galette\Console\Command\AbstractServiceSwitch;
use Galette\Core\ServiceSwitches;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Tell whether the REST API is enabled
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'api:status',
    description: 'Tell whether the REST API is enabled'
)]
class ApiStatus extends AbstractServiceSwitch
{
    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io->title('REST API status');

        $this->io->definitionList(
            ['Setting' => $this->switches->getStates()[ServiceSwitches::API] ? 'enabled' : 'disabled']
        );
        return Command::SUCCESS;
    }
}
