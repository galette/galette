<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use Analog\Analog;
use DI\Attribute\Inject;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\Core\ServiceSwitches;
use Symfony\Component\Console\Command\Command;
use Throwable;

/**
 * Turn the REST API, signing in on other sites or webhooks on or off from the command line
 *
 * The same as the setting, for when the interface is out of reach.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
abstract class AbstractServiceSwitch extends AbstractCommand
{
    #[Inject]
    protected Preferences $preferences;
    #[Inject]
    protected Login $login;
    #[Inject]
    protected ServiceSwitches $switches;

    /**
     * Store the setting, and record the change
     *
     * @param string $name    Preference name, one of ServiceSwitches constants
     * @param bool   $enabled Whether the service is enabled
     */
    protected function change(string $name, bool $enabled): int
    {
        $service = match ($name) {
            ServiceSwitches::API => 'REST API',
            ServiceSwitches::OPENID => 'sign in on other sites',
            default => 'webhooks service'
        };
        $state = $enabled ? 'enabled' : 'disabled';
        $previous = $this->switches->getStates();
        if ($previous[$name] === $enabled) {
            $this->io->text(sprintf('The %1$s is already %2$s, nothing has been changed.', $service, $state));
            return Command::SUCCESS;
        }

        $stored = match ($name) {
            ServiceSwitches::API => $this->preferences->updateApiEnabled($enabled),
            ServiceSwitches::OPENID => $this->preferences->updateOpenIdEnabled($enabled),
            default => $this->preferences->updateWebhooksEnabled($enabled)
        };
        if (!$stored) {
            $this->io->error('The setting could not be stored, see logs.');
            return Command::FAILURE;
        }
        Analog::log(sprintf('%1$s %2$s from command line', $service, $state), Analog::INFO);

        try {
            //history records who did it; access to the server stands for the
            //super administrator
            $this->login->logAdmin($this->preferences->pref_admin_login, $this->preferences, challenge: false);
            $this->switches->applyChanges($previous);
        } catch (Throwable) {
            // no log: History::add() has logged it before rethrowing
            $this->io->warning('The change is in force, but could not be recorded in the history.');
        }

        $this->io->success(sprintf('The %1$s is %2$s.', $service, $state));
        return Command::SUCCESS;
    }
}
