<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use DI\Attribute\Inject;
use Galette\Core\Db;
use Galette\Core\FeatureFlagManager;
use Galette\Core\Plugins;
use Galette\Core\Preferences;
use Galette\Core\ServiceSwitches;
use Galette\Core\StoredSecrets;
use Galette\Core\TwoFactorAuth;
use Galette\OAuth\ServerFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Tell at once the state of the instance
 *
 * Every line comes from the state the matching *:status command reads, so
 * both always tell the same.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'status',
    description: 'Tell what is enabled on this instance, and what needs attention'
)]
class Status extends AbstractCommand
{
    #[Inject]
    protected Db $zdb;
    #[Inject]
    protected Preferences $preferences;
    #[Inject]
    protected ServiceSwitches $switches;
    #[Inject]
    protected Plugins $plugins;

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io->title('Galette status');

        $switches = $this->switches->getStates();
        $secrets = StoredSecrets::problems((new StoredSecrets($this->zdb))->status());

        $openid = $switches[ServiceSwitches::OPENID] ? 'enabled' : 'disabled';
        if (!ServerFactory::isAvailable()) {
            $openid = 'unavailable, the OpenSSL extension is missing';
        }

        $suspended = TwoFactorAuth::suspendedUntil($this->preferences);
        $features = (new FeatureFlagManager($this->preferences))->getEnabledFlags();
        $active = array_keys($this->plugins->getActiveModules());

        $this->io->definitionList(
            ['Version' => GALETTE_VERSION],
            ['REST API' => $switches[ServiceSwitches::API] ? 'enabled' : 'disabled'],
            ['Webhooks' => $switches[ServiceSwitches::WEBHOOKS] ? 'enabled' : 'disabled'],
            ['Sign in on other sites' => $openid],
            [
                'Two-factor authentication' => $suspended === null
                    ? 'asked for'
                    : sprintf('suspended until %s', date('Y-m-d H:i:s', $suspended))
            ],
            ['Secrets' => $secrets === [] ? 'encrypted with the current key' : 'need attention'],
            ['Experimental features' => $features === [] ? 'none' : implode(', ', $features)],
            [
                'Plugins' => sprintf(
                    '%1$d active out of %2$d%3$s',
                    count($active),
                    count($this->plugins->getModules()),
                    $active === [] ? '' : ': ' . implode(', ', $active)
                )
            ],
        );

        foreach ($secrets as $problem) {
            $this->io->warning($problem);
        }
        if ($suspended !== null) {
            $this->io->note('Members log in with their password alone; run twofactor:suspend --resume to end it.');
        }

        return $secrets === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
