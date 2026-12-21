<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\Api;

use Analog\Analog;
use ArrayObject;
use DI\Attribute\Inject;
use Galette\Core\EmergencyActions;
use Galette\Core\Logs;
use Galette\Entity\ApiToken;
use Galette\OAuth\Consents;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Revoke an API personal access token, or every API access
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:api:token:revoke',
    description: 'Revoke an API token'
)]
class ApiTokenRevoke extends AbstractApiToken
{
    #[Inject]
    protected EmergencyActions $emergency;

    /**
     * Configure command
     */
    protected function configure(): void
    {
        $this->addArgument(
            name: 'id',
            mode: InputArgument::OPTIONAL,
            description: 'Token id, as shown by galette:api:token:list'
        );
        $this->addOption(
            name: 'all',
            mode: InputOption::VALUE_NONE,
            description: 'Revoke every API access: personal tokens, and accesses given to applications'
        );
    }

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('all') === true) {
            if ($input->getArgument('id') !== null) {
                $this->io->error('Give a token id, or --all, not both.');
                return Command::FAILURE;
            }
            return $this->revokeAll($input);
        }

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

        $application = $token->getApplicationId();
        if ($application !== null) {
            //the application would silently get another one
            (new Consents($this->zdb))->revoke($application, $token->getMemberId());
        } elseif (!$token->delete()) {
            $this->io->error('Token cannot be revoked, see logs.');
            return Command::FAILURE;
        }

        $this->addHistory(_T('API token revoked'), sprintf('#%d "%s"', $id, $token->getName()));
        $this->io->success(sprintf('Token #%d has been revoked.', $id));
        return Command::SUCCESS;
    }

    /**
     * Revoke every API access
     */
    private function revokeAll(InputInterface $input): int
    {
        $count = $this->emergency->countApiAccesses();
        if ($count === 0) {
            $this->io->text('There is no API access to revoke.');
            return Command::SUCCESS;
        }

        if (
            $input->isInteractive()
            && !$this->io->confirm(
                sprintf('%d API accesses will be revoked; applications stay declared. Continue?', $count),
                default: false
            )
        ) {
            $this->io->text('Nothing has been revoked.');
            return Command::FAILURE;
        }

        //history records who did it; access to the server stands for the
        //super administrator
        $this->login->logAdmin($this->preferences->pref_admin_login, $this->preferences, challenge: false);
        try {
            $count = $this->emergency->revokeApiAccesses();
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to revoke all API accesses', Analog::ERROR);
            $this->io->error('Nothing has been revoked, see logs.');
            return Command::FAILURE;
        }

        $this->io->success(sprintf('%d API accesses have been revoked.', $count));
        return Command::SUCCESS;
    }
}
