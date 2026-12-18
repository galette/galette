<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\Api;

use Galette\Entity\Adherent;
use Galette\Entity\ApiToken;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * List API personal access tokens
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:api:token:list',
    description: 'List API tokens'
)]
class ApiTokenList extends AbstractApiToken
{
    /**
     * Configure command
     */
    protected function configure(): void
    {
        $this->addOption(
            name: 'login',
            shortcut: null,
            mode: InputOption::VALUE_REQUIRED,
            description: 'Only list the tokens of this member'
        );
    }

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id_adh = null;
        $member_login = $input->getOption('login');
        if ($member_login !== null) {
            $id_adh = $this->findMemberId((string)$member_login);
            if ($id_adh === null) {
                $this->io->error(sprintf('No member with login "%s".', $member_login));
                return Command::FAILURE;
            }
        }

        $tokens = ApiToken::getList($this->zdb, $id_adh);
        if ($tokens === []) {
            $this->io->text('No API token.');
            return Command::SUCCESS;
        }

        $logins = $this->getLogins(array_map(fn(ApiToken $token): int => $token->getMemberId(), $tokens));
        $rows = [];
        foreach ($tokens as $token) {
            $rows[] = [
                $token->getId(),
                $logins[$token->getMemberId()] ?? '#' . $token->getMemberId(),
                $token->getName(),
                implode(' ', $token->getScopes()),
                $token->getAllowedAddresses() === [] ? 'any' : implode("\n", $token->getAllowedAddresses()),
                $token->getCreationDate(),
                $token->getLastUsedDate() ?? 'never',
                ($token->getExpirationDate() ?? 'never') . ($token->isExpired() ? ' (expired)' : '')
            ];
        }
        $this->io->table(['Id', 'Member', 'Name', 'Scopes', 'Addresses', 'Created', 'Last used', 'Expires'], $rows);
        return Command::SUCCESS;
    }

    /**
     * Get logins of members
     *
     * @param array<int> $ids Members ids
     *
     * @return array<int, string>
     */
    private function getLogins(array $ids): array
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->columns([Adherent::PK, 'login_adh'])->where->in(Adherent::PK, array_values(array_unique($ids)));
        $logins = [];
        foreach ($this->zdb->execute($select) as $row) {
            $logins[(int)$row->{Adherent::PK}] = (string)$row->login_adh;
        }
        return $logins;
    }
}
