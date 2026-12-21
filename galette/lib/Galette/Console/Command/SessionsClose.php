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
use Galette\Core\EmergencyActions;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Close every session, for when the interface is out of reach
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:sessions:close',
    description: 'Sign everybody out: every session is closed at its next request'
)]
class SessionsClose extends AbstractCommand
{
    #[Inject]
    protected Preferences $preferences;
    #[Inject]
    protected Login $login;
    #[Inject]
    protected EmergencyActions $emergency;

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (
            $input->isInteractive()
            && !$this->io->confirm(
                'Every member and administrator will have to sign in again. Continue?',
                default: false
            )
        ) {
            $this->io->text('Nothing has been changed.');
            return Command::FAILURE;
        }

        //history records who did it; access to the server stands for the
        //super administrator
        $this->login->logAdmin($this->preferences->pref_admin_login, $this->preferences, challenge: false);
        if (!$this->emergency->closeSessions()) {
            $this->io->error('Sessions could not be closed, see logs.');
            return Command::FAILURE;
        }

        Analog::log('All sessions closed from command line', Analog::INFO);
        $this->io->success('Every session is closed at its next request.');
        return Command::SUCCESS;
    }
}
