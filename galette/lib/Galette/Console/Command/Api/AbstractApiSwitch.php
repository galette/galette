<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\Api;

use Analog\Analog;
use DI\Attribute\Inject;
use Galette\Api\Activation;
use Galette\Api\Middleware\FeatureEnabled;
use Galette\Console\Command\AbstractCommand;
use Galette\Core\FeatureFlagManager;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Symfony\Component\Console\Command\Command;
use Throwable;

/**
 * Turn the REST API on or off from the command line
 *
 * The same as the setting, for when the interface is out of reach.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
abstract class AbstractApiSwitch extends AbstractCommand
{
    #[Inject]
    protected Preferences $preferences;
    #[Inject]
    protected Login $login;
    #[Inject]
    protected Activation $activation;

    /**
     * Is the feature flag of the API on?
     */
    protected function isFlagOn(): bool
    {
        return (new FeatureFlagManager($this->preferences))->isEnabled(FeatureEnabled::FLAG);
    }

    /**
     * Tell the API does not answer without its feature flag
     */
    protected function warnFlagOff(): void
    {
        $this->io->warning(sprintf(
            'The API does not answer yet: it is experimental, turn it on with galette:feature:enable %s.',
            FeatureEnabled::FLAG
        ));
    }

    /**
     * Store the setting, and record the change
     *
     * @param bool $enabled Whether the API is enabled
     */
    protected function change(bool $enabled): int
    {
        $state = $enabled ? 'enabled' : 'disabled';
        $previous = $this->preferences->pref_api_enabled;
        if ($previous === $enabled) {
            $this->io->text(sprintf('The REST API is already %s, nothing has been changed.', $state));
            return Command::SUCCESS;
        }

        if (!$this->preferences->updateApiEnabled($enabled)) {
            $this->io->error('The setting could not be stored, see logs.');
            return Command::FAILURE;
        }
        Analog::log(sprintf('REST API %s from command line', $state), Analog::INFO);

        try {
            //history records who did it; access to the server stands for the
            //super administrator
            $this->login->logAdmin($this->preferences->pref_admin_login, $this->preferences, challenge: false);
            $this->activation->log($previous);
        } catch (Throwable) {
            // no log: History::add() has logged it before rethrowing
            $this->io->warning('The change is in force, but could not be recorded in the history.');
        }

        $this->io->success(sprintf('The REST API is %s.', $state));
        return Command::SUCCESS;
    }
}
