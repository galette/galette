<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command\Api;

use Galette\Entity\ApiToken;
use Safe\DateTimeImmutable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Create an API personal access token for a member
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:api:token:create',
    description: 'Create an API token for a member'
)]
class ApiTokenCreate extends AbstractApiToken
{
    /**
     * Configure command
     */
    protected function configure(): void
    {
        $this
            ->addArgument(
                name: 'login',
                mode: InputArgument::REQUIRED,
                description: 'Login of the member the token acts for'
            )
            ->addOption(
                name: 'name',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Name of the token, to recognize it (what uses it, for example)'
            )
            ->addOption(
                name: 'expires',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Expiration date, like 2027-06-30 or "+90 days"; never expires when omitted'
            )
            ->addOption(
                name: 'scope',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                description: 'Scope granted to the token (' . implode(', ', ApiToken::SCOPES) . ')',
                default: [ApiToken::SCOPE_READ]
            )
            ->addOption(
                name: 'allow-ip',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                description: 'IP address or range the token can be used from, like 192.0.2.10 or 2001:db8::/32; '
                    . 'anywhere when omitted'
            );
    }

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io->title('Create an API token');

        if (!$this->preferences->pref_api_enabled) {
            $this->io->error('The REST API is disabled. Enable it with galette:api:enable first.');
            return Command::FAILURE;
        }

        $member_login = (string)$input->getArgument('login');
        $id_adh = $this->findMemberId($member_login);
        if ($id_adh === null) {
            $this->io->error(sprintf('No member with login "%s".', $member_login));
            return Command::FAILURE;
        }

        $expiration = null;
        $expires = $input->getOption('expires');
        if ($expires !== null) {
            try {
                //a day that does not exist, such as February 30th, is only a warning
                $expiration = date_parse((string)$expires)['warning_count'] === 0
                    ? new DateTimeImmutable((string)$expires)
                    : null;
            } catch (Throwable) {
                // no log: the error is reported to the person running the command
                $expiration = null;
            }
            if ($expiration === null) {
                $this->io->error(sprintf('Invalid expiration date "%s".', $expires));
                return Command::FAILURE;
            }
        }

        /** @var array<string> $scopes */
        $scopes = $input->getOption('scope');
        /** @var array<string> $addresses */
        $addresses = $input->getOption('allow-ip');
        $token = (new ApiToken($this->zdb))
            ->setMemberId($id_adh)
            ->setName((string)$input->getOption('name'))
            ->setScopes($scopes)
            ->setAllowedAddresses(implode(' ', $addresses))
            ->setExpirationDate($expiration);

        $errors = $token->validate();
        if ($errors !== []) {
            $this->io->error($errors);
            return Command::FAILURE;
        }

        if (!$token->save()) {
            $this->io->error('Token cannot be stored, see logs.');
            return Command::FAILURE;
        }

        $this->addHistory(
            _T('API token created'),
            sprintf('#%d "%s", %s', $token->getId(), $token->getName(), $member_login)
        );

        $this->io->success(sprintf('Token #%d created for "%s".', $token->getId(), $member_login));
        $this->io->text([
            'Copy it now, it will not be shown again:',
            '',
            '    ' . $token->getToken(),
            ''
        ]);
        return Command::SUCCESS;
    }
}
