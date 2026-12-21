<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\OAuth;

use DI\Attribute\Inject;
use Galette\Console\Command\AbstractCommand;
use Galette\OAuth\SigningKeys;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Replace the key identity tokens are signed with
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:oauth:key:rotate',
    description: 'Replace the key OpenID Connect identity tokens are signed with'
)]
class KeyRotate extends AbstractCommand
{
    #[Inject]
    protected SigningKeys $keys;

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $key = $this->keys->rotate();
        $this->io->success(sprintf('Key %s is now in use.', $key['kid']));
        $this->io->note('The previous one is still published for a day: there is nothing to change on other sites.');
        return Command::SUCCESS;
    }
}
