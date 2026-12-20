<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use DI\Attribute\Inject;
use Galette\Core\Galette;
use Galette\Core\History;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Suspend webhooks for the whole instance
 *
 * Notifications are still queued, and sent once webhooks are resumed. Running
 * this command requires access to the server, which stands as the
 * authentication here.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:webhooks:suspend',
    description: 'Stop sending webhooks on the whole instance, until they are resumed'
)]
class WebhooksSuspend extends AbstractCommand
{
    #[Inject]
    protected Preferences $preferences;
    #[Inject]
    protected Login $login;
    #[Inject]
    protected History $history;

    /**
     * Configure command
     */
    protected function configure(): void
    {
        $this->addOption(
            name: 'resume',
            shortcut: null,
            mode: InputOption::VALUE_NONE,
            description: 'Send webhooks again'
        );
    }

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (Galette::isDemo()) {
            $this->io->error('Webhooks cannot be suspended in demo mode.');
            return Command::FAILURE;
        }

        $suspend = !$input->getOption('resume');
        if ($suspend === ($this->preferences->pref_webhooks_suspended_since > 0)) {
            $this->io->text(
                $suspend
                    ? 'Webhooks are already suspended, nothing has been changed.'
                    : 'Webhooks are not suspended, nothing has been changed.'
            );
            return Command::SUCCESS;
        }

        //history records who did it; access to the server stands for the
        //super administrator, second factor included
        $this->login->logAdmin($this->preferences->pref_admin_login, $this->preferences, challenge: false);

        if (!$this->preferences->updateWebhooksSuspension($suspend ? time() : 0)) {
            $this->io->error($suspend ? 'Webhooks could not be suspended.' : 'Webhooks could not be resumed.');
            return Command::FAILURE;
        }

        try {
            $this->history->add($suspend ? _T("Webhooks suspended") : _T("Webhooks resumed"));
        } catch (Throwable) {
            // no log: History::add() has logged it before rethrowing
            $this->io->warning('The change is in force, but could not be recorded in the history.');
        }

        if ($suspend) {
            $this->io->success('Webhooks are suspended: notifications are kept, none is sent.');
            $this->io->text('Run this command again with --resume to send them.');
        } else {
            $this->io->success('Webhooks are resumed: pending notifications are sent by the next processing.');
        }
        return Command::SUCCESS;
    }
}
