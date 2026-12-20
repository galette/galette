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
use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\OAuth\OpenIdProvider;
use Galette\OAuth\PluginImport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Exception\ParseException;

/**
 * Take over the applications of the OAuth2 plugin
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'galette:oauth:import-plugin',
    description: 'Import the applications of the OAuth2 plugin'
)]
class ImportPlugin extends AbstractCommand
{
    #[Inject]
    protected PluginImport $import;
    #[Inject]
    protected OpenIdProvider $provider;
    #[Inject]
    protected Login $login;
    #[Inject]
    protected Preferences $preferences;

    /**
     * Configure command
     */
    protected function configure(): void
    {
        $this
            ->addOption(
                name: 'file',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Configuration file; the one of the installed plugin when omitted'
            )
            ->addOption(
                name: 'dry-run',
                shortcut: null,
                mode: InputOption::VALUE_NONE,
                description: 'Tell what would be imported, without storing anything'
            );
    }

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->provider->isAvailable()) {
            $this->io->error(sprintf('Turn the "%s" feature on first.', OpenIdProvider::FLAG));
            return Command::FAILURE;
        }

        $file = $input->getOption('file') ?? $this->import->findFile();
        if (!is_string($file) || !is_file($file)) {
            $this->io->error('Configuration file not found, use --file to tell where it is.');
            return Command::FAILURE;
        }
        try {
            $applications = $this->import->read($file);
        } catch (ParseException $e) {
            // no log: the error is reported to the person running the command;
            // without the snippet, that may hold a secret
            $this->io->error(sprintf('%s is not a valid YAML file, see line %d.', $file, $e->getParsedLine()));
            return Command::FAILURE;
        }

        $ready = 0;
        foreach ($applications as $application) {
            $status = match (true) {
                $application->known => 'already imported',
                $application->client === null => 'cannot be imported',
                default => 'ready'
            };
            $ready += (int)($application->client !== null);
            $this->io->section(sprintf('%s: %s', $application->identifier, $status));
            $messages = [...$application->errors, ...$application->warnings];
            if ($messages !== []) {
                $this->io->listing($messages);
            }
        }

        if ($input->getOption('dry-run') === true) {
            $this->io->note(sprintf('%d application(s) would be imported.', $ready));
            return Command::SUCCESS;
        }

        $this->login->logAdmin($this->preferences->pref_admin_login, $this->preferences, challenge: false);
        $this->io->success(sprintf('%d application(s) imported.', $this->import->import($applications)));
        return Command::SUCCESS;
    }
}
