<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\Api;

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
    name: 'galette:api:status',
    description: 'Tell whether the REST API is enabled'
)]
class ApiStatus extends AbstractApiSwitch
{
    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io->title('REST API status');

        $enabled = $this->preferences->pref_api_enabled;
        $flag = $this->isFlagOn();
        $this->io->definitionList(
            ['Setting' => $enabled ? 'enabled' : 'disabled'],
            ['Feature flag' => $flag ? 'on' : 'off'],
            ['Requests are answered' => $enabled && $flag ? 'yes' : 'no']
        );
        if ($enabled && !$flag) {
            $this->warnFlagOff();
        }
        return Command::SUCCESS;
    }
}
