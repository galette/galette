<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\Api;

use ArrayObject;
use Galette\Entity\ApiToken;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Revoke an API personal access token
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:api:token:revoke',
    description: 'Revoke an API token'
)]
class ApiTokenRevoke extends AbstractApiToken
{
    /**
     * Configure command
     */
    protected function configure(): void
    {
        $this->addArgument(
            name: 'id',
            mode: InputArgument::REQUIRED,
            description: 'Token id, as shown by galette:api:token:list'
        );
    }

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = filter_var($input->getArgument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->io->error('Token id must be a positive integer.');
            return Command::FAILURE;
        }

        $select = $this->zdb->select(ApiToken::TABLE);
        $select->where([ApiToken::PK => $id])->limit(1);
        $row = $this->zdb->execute($select)->current();
        if (!$row instanceof ArrayObject) {
            $this->io->error(sprintf('No API token #%d.', $id));
            return Command::FAILURE;
        }
        $token = new ApiToken($this->zdb, $row);

        if (!$token->delete()) {
            $this->io->error('Token cannot be revoked, see logs.');
            return Command::FAILURE;
        }

        $this->addHistory(_T('API token revoked'), sprintf('#%d "%s"', $id, $token->getName()));
        $this->io->success(sprintf('Token #%d has been revoked.', $id));
        return Command::SUCCESS;
    }
}
