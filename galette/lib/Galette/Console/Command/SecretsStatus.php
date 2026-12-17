<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use DI\Attribute\Inject;
use Galette\Core\Db;
use Galette\Core\StoredSecrets;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Tell how secrets are stored
 *
 * Fails when something has to be done: no valid key, secrets still in clear, or
 * encrypted with another key; it can be run by a monitoring tool.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:secrets:status',
    description: 'Tell how secrets such as the SMTP password are stored'
)]
class SecretsStatus extends AbstractCommand
{
    #[Inject]
    protected Db $zdb;

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io->title('Stored secrets');

        $status = (new StoredSecrets($this->zdb))->status();

        if ($status['key_id'] !== null) {
            $key = sprintf('%s (%s)', $status['key_file'], $status['key_id']);
        } else {
            $key = sprintf('%s (%s)', $status['key_file'], $status['key_exists'] ? 'INVALID' : 'missing');
        }
        $this->io->definitionList(
            ['Encryption key' => $key],
            ['Sodium' => $status['native'] ? 'extension' : 'polyfill, slower'],
            ['Provided by environment' => $status['provided'] === [] ? 'none' : implode(', ', $status['provided'])],
        );

        $labels = [
            StoredSecrets::PREFERENCES => 'Preferences',
            StoredSecrets::TWOFACTOR => 'Members second factors',
            StoredSecrets::WEBHOOKS => 'Webhooks',
        ];
        $rows = [];
        foreach ($labels as $kind => $label) {
            $rows[] = [$label, $status['clear'][$kind], $status['unreadable'][$kind]];
        }
        $this->io->table(['Secrets', 'In clear', 'Unreadable'], $rows);

        if ($status['key_id'] === null) {
            $this->io->error(
                'There is no valid encryption key: secrets cannot be stored. Restore the key from a backup, '
                . 'or make the configuration directory writable for a new one to be created.'
            );
        }
        if (array_sum($status['clear']) > 0) {
            $this->io->warning('Some secrets are stored in clear: run galette:secrets:encrypt.');
        }
        if (array_sum($status['unreadable']) > 0) {
            $this->io->warning(
                'Some secrets were encrypted with another key: restore that key, or enter them again.'
            );
        }

        if ($status['exposed'] !== []) {
            //not a failure: usual on many hosts, where it cannot always be changed
            $this->io->warning(
                'Any user of the server can read files holding secrets: ' . implode(', ', $status['exposed'])
            );
        }

        if (!StoredSecrets::isSound($status)) {
            return Command::FAILURE;
        }

        $this->io->success('Every secret is encrypted with the current key.');
        return Command::SUCCESS;
    }
}
