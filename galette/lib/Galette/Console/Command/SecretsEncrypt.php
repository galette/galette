<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use DI\Attribute\Inject;
use Galette\Core\StoredSecrets;
use Galette\Core\Db;
use Galette\Core\Logs;
use Galette\Core\SecretBox;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Encrypt the secrets still stored in clear
 *
 * The upgrade does it already; this is for instances whose configuration
 * directory was not writable then, the encryption key could not be created.
 * Running it again changes nothing.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:secrets:encrypt',
    description: 'Encrypt the secrets still stored in clear, such as the SMTP password'
)]
class SecretsEncrypt extends AbstractCommand
{
    #[Inject]
    protected Db $zdb;

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io->title('Encrypt stored secrets');

        try {
            $encrypted = (new StoredSecrets($this->zdb))->encrypt();
        } catch (Throwable $e) {
            Logs::exception($e, 'Secrets could not be encrypted');
            $this->io->error(sprintf('Secrets could not be encrypted: %s', $e->getMessage()));
            return Command::FAILURE;
        }

        if ($encrypted === null) {
            $this->io->error(sprintf(
                'Encryption key %s cannot be created: make its directory writable, and check the openssl extension is loaded.',
                GALETTE_CONFIG_PATH . SecretBox::KEY_FILE
            ));
            return Command::FAILURE;
        }

        if (array_sum($encrypted) === 0) {
            $this->io->success('No secret is stored in clear, nothing has been changed.');
            return Command::SUCCESS;
        }

        $this->io->table(
            ['Secrets', 'Encrypted'],
            [
                ['Preferences', $encrypted['preferences']],
                ['Members second factors', $encrypted['twofactor']],
                ['Webhooks', $encrypted['webhooks']],
            ]
        );
        $this->io->success(sprintf(
            'Stored secrets have been encrypted. Back up %s along with the database: they cannot be read without it.',
            GALETTE_CONFIG_PATH . SecretBox::KEY_FILE
        ));
        return Command::SUCCESS;
    }
}
