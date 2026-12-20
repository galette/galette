<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\Api;

use Galette\Core\ServiceSwitches;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Enable the REST API
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:api:enable',
    description: 'Enable the REST API'
)]
class ApiEnable extends AbstractApiSwitch
{
    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io->title('Enable the REST API');

        $result = $this->change(ServiceSwitches::API, enabled: true);
        if (!$this->isFlagOn()) {
            $this->warnFlagOff();
        }
        return $result;
    }
}
