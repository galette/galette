<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\OAuth;

use Galette\Console\Command\AbstractServiceSwitch;
use Galette\Core\FeatureFlagManager;
use Galette\Core\ServiceSwitches;
use Galette\OAuth\OpenIdProvider;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Enable signing in on other sites with a Galette account
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:openid:enable',
    description: 'Enable signing in on other sites with OpenID Connect'
)]
class OpenIdEnable extends AbstractServiceSwitch
{
    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io->title('Enable signing in on other sites');

        $result = $this->change(ServiceSwitches::OPENID, enabled: true);
        if (!(new FeatureFlagManager($this->preferences))->isEnabled(OpenIdProvider::FLAG)) {
            $this->io->warning(sprintf(
                'Members cannot sign in on other sites yet: it is experimental, turn it on with galette:feature:enable %s.',
                OpenIdProvider::FLAG
            ));
        }
        return $result;
    }
}
