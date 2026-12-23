<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\OAuth;

use Galette\Console\Command\AbstractServiceSwitch;
use Galette\Core\Galette;
use Galette\Core\ServiceSwitches;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Enable signing in on other sites with a Galette account
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'openid:enable',
    description: 'Enable signing in on other sites with OpenID Connect'
)]
class OpenIdEnable extends AbstractServiceSwitch
{
    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (Galette::isDemo()) {
            $this->io->error('Signing in on other sites cannot be enabled in demo mode.');
            return Command::FAILURE;
        }

        $this->io->title('Enable signing in on other sites');

        return $this->change(ServiceSwitches::OPENID, enabled: true);
    }
}
