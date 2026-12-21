<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\OAuth;

use Galette\Console\Command\AbstractServiceSwitch;
use DI\Attribute\Inject;
use Galette\Core\ServiceSwitches;
use Galette\OAuth\OpenIdProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Disable signing in on other sites with a Galette account
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:openid:disable',
    description: 'Disable signing in on other sites with OpenID Connect; applications are kept'
)]
class OpenIdDisable extends AbstractServiceSwitch
{
    #[Inject]
    protected OpenIdProvider $provider;

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io->title('Disable signing in on other sites');

        $plugin = $this->provider->getKeepingPlugin();
        if ($plugin !== null) {
            $this->io->error(sprintf('Signing in on other sites stays enabled while the "%s" plugin is active: it relies on it.', $plugin));
            return Command::FAILURE;
        }
        return $this->change(ServiceSwitches::OPENID, enabled: false);
    }
}
