<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use Galette\Core\ProvidedSecret;
use Galette\Core\SecretBox;
use Galette\Core\Themes;
use Galette\Core\Translation;
use Galette\Util\Password;
use Throwable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function Safe\define;

/**
 * Install console command
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'install',
    description: 'Install Galette'
)]
class Install extends AbstractCommand
{
    /**
     * Database types
     *
     * @var array<string>
     */
    private array $db_types = ['mysql', 'pgsql'];

    /**
     * Configure command
     */
    protected function configure(): void
    {
        $this
            ->addoption(
                name: 'dbtype',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Database type (' . implode(', ', $this->db_types) . ')'
            )
            ->addOption(
                name: 'dbhost',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Database hostname or IP address'
            )
            ->addOption(
                name: 'dbport',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Database port'
            )
            ->addOption(
                name: 'dbname',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Database schema name'
            )
            ->addOption(
                name: 'dbprefix',
                shortcut: null,
                mode: InputOption::VALUE_OPTIONAL,
                description: 'Database table prefix'
            )
            ->addOption(
                name: 'dbuser',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Database user'
            )
            ->addOption(
                name: 'dbpass',
                shortcut: null,
                mode: InputOption::VALUE_OPTIONAL,
                description: 'Database password'
            )
            ->addOption(
                name: 'admin',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Administrator username'
            )
            ->addOption(
                name: 'password',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Administrator password'
            )
            ->addOption(
                name: 'theme',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Theme of the new instance (directory name in webroot/themes)'
            )
            ->addOption(
                name: 'ignore-config',
                shortcut: null,
                mode: InputOption::VALUE_NONE,
                description: 'Ignore existing configuration file'
            )
            ->addOption(
                name: 'write-config',
                shortcut: 'w',
                mode: InputOption::VALUE_NONE,
                description: 'Write configuration file (incompatible with --ignore-config)'
            )
        ;
    }

    /**
     * Check database tables prefix is not empty
     *
     * @param mixed $db_prefix Database tables prefix
     */
    private function checkDbPrefix(mixed $db_prefix): void
    {
        if ($db_prefix === '') {
            throw new \RuntimeException('Database table prefix cannot be empty.');
        }
    }

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln([
            '<info>Welcome to <href=https://galette.eu>Galette</> installer!</info>',
            '<info>=============================</info>',
            ''
        ]);

        //database is not there yet: do not look for translations stored in it
        Translation::withoutDynamicTranslations();

        $io = new SymfonyStyle($input, $output);

        $errors = [];
        $install = new \Galette\Core\Install();

        $use_config = !$input->getOption('ignore-config');
        $config_exists = file_exists($this->basepath . 'config/config.inc.php');
        if ($use_config && $config_exists) {
            $install->loadExistingConfig([], $errors);
        }

        //check before touching the database, the config file could not be written afterwards
        if (!$this->checkOptions($input, $io, $install)) {
            return Command::FAILURE;
        }

        $db_type = $this->getDbOption(
            input: $input,
            io: $io,
            option: 'dbtype',
            use_config: $use_config,
            existing: $install->getDbType(),
            label: 'type',
            ask: fn() => (string)$io->choice(
                'Database type',
                $this->db_types
            )
        );

        //non-interactive choice without default gives an empty type
        if (!in_array($db_type, $this->db_types, strict: true)) {
            $io->error(sprintf(
                'Unknown database type "%1$s", expected one of: %2$s.',
                $db_type,
                implode(', ', $this->db_types)
            ));
            return Command::FAILURE;
        }

        $db_name = $this->getDbOption(
            input: $input,
            io: $io,
            option: 'dbname',
            use_config: $use_config,
            existing: $install->getDbName(),
            label: 'name',
            ask: fn() => (string)$io->ask('Database name', 'galette')
        );
        $db_prefix = $this->getDbOption(
            input: $input,
            io: $io,
            option: 'dbprefix',
            use_config: $use_config,
            existing: $install->getTablesPrefix(),
            label: 'prefix',
            ask: fn() => (string)$io->ask('Database prefix', 'galette_')
        );

        $this->checkDbPrefix($db_prefix);

        $db_host = $this->getDbOption(
            input: $input,
            io: $io,
            option: 'dbhost',
            use_config: $use_config,
            existing: $install->getDbHost(),
            label: 'host',
            ask: fn() => (string)$io->ask('Database host', 'localhost')
        );
        $db_port = $this->getDbOption(
            input: $input,
            io: $io,
            option: 'dbport',
            use_config: $use_config,
            existing: $install->getDbPort(),
            label: 'port',
            ask: fn() => (string)$io->ask('Database port', $db_type === 'mysql' ? '3306' : '5432')
        );
        $db_user = $this->getDbOption(
            input: $input,
            io: $io,
            option: 'dbuser',
            use_config: $use_config,
            existing: $install->getDbUser(),
            label: 'user',
            ask: fn() => (string)$io->ask('Database user', 'galette')
        );

        $db_pass = $this->getDbPassword(input: $input, io: $io, install: $install, use_existing: $use_config && $config_exists);

        $displayed_db_pass = 'None';
        if ($db_pass !== null) {
            $displayed_db_pass = str_pad('', mb_strlen($db_pass), '*');
        }

        $galette_sa = $input->getOption('admin');
        $galette_sa ??= $io->ask('Superadmin name', 'admin');

        $galette_sa_pass = $this->getSuperAdminPassword($input, $io);

        $displayed_sa_pass = str_pad('', mb_strlen($galette_sa_pass), '*');

        $io->definitionList(
            'Database information',
            ['Type' => $db_type],
            ['Name' => $db_name],
            ['Prefix' => $db_prefix],
            ['Host' => $db_host],
            ['Port' => $db_port],
            ['User' => $db_user],
            ['Password' => $displayed_db_pass],
            new TableSeparator(),
            'Superadmin information',
            ['Name' => $galette_sa],
            ['Password' => $displayed_sa_pass]
        );

        if (
            $config_exists
            && $install->getDbType() == $db_type
            && $install->getDbHost() == $db_host
            && $install->getDbPort() == $db_port
            && !$input->getOption('no-interaction')
            && !$this->confirmOverwrite($io)
        ) {
            return Command::FAILURE;
        }

        $install
            ->setMode(\Galette\Core\Install::INSTALL)
            ->setDbType($db_type, $errors)
            ->setDsn(
                host: $db_host,
                port: $db_port,
                name: $db_name,
                user: $db_user,
                pass: $db_pass
            )
            ->setTablesPrefix($db_prefix)
        ;

        if (!$install->testDbConnexion()) {
            throw new \RuntimeException('Database connection failed');
        }

        $zdb = new \Galette\Core\Db(
            [
                'TYPE_DB' => $db_type,
                'HOST_DB' => $db_host,
                'PORT_DB' => $db_port,
                'USER_DB' => $db_user,
                'PWD_DB' => $db_pass,
                'NAME_DB' => $db_name,
                'PREFIX_DB' => $db_prefix
            ]
        );

        $this->warnWeakPassword($io, $install->getAdminPasswordChecker($zdb, $galette_sa), $galette_sa_pass);

        //migrations rely on the tables prefix
        $install->initDbConstants();

        if (!$this->installDatabase(io: $io, install: $install, zdb: $zdb)) {
            return Command::FAILURE;
        }

        $config_file_ok = !$input->getOption('write-config') || $this->writeConfig($io, $install);

        $install->setAdminInfos($galette_sa, $galette_sa_pass);

        $init_ok = $this->initData(io: $io, install: $install, zdb: $zdb);

        if (!$config_file_ok || !$init_ok) {
            $io->error('Galette installation is incomplete.');
            return Command::FAILURE;
        }

        $io->success('Galette installation is complete!');
        //the web installer tells it on its last page
        $io->note('A few anonymous figures are sent every week. Telemetry can be disabled from the preferences.');
        return Command::SUCCESS;
    }

    /**
     * Check what can be before the database is touched
     *
     * @param InputInterface        $input   Input
     * @param SymfonyStyle          $io      IO
     * @param \Galette\Core\Install $install Installer
     */
    private function checkOptions(InputInterface $input, SymfonyStyle $io, \Galette\Core\Install $install): bool
    {
        return $this->checkConfigWritable($input, $io) && $this->chooseTheme($input, $io, $install);
    }

    /**
     * Set theme from command line, if any
     *
     * @param InputInterface        $input   Input
     * @param SymfonyStyle          $io      IO
     * @param \Galette\Core\Install $install Installer
     */
    private function chooseTheme(InputInterface $input, SymfonyStyle $io, \Galette\Core\Install $install): bool
    {
        $theme = $input->getOption('theme');
        if ($theme === null) {
            return true;
        }

        if (!Themes::exists($theme)) {
            $io->error(sprintf(
                'Unknown theme "%1$s", expected one of: %2$s.',
                $theme,
                implode(', ', array_keys(Themes::getList()))
            ));
            return false;
        }

        $install->setTheme($theme);
        return true;
    }

    /**
     * Get a database option: from command line, from existing configuration, or asked
     *
     * @param InputInterface    $input      Input
     * @param SymfonyStyle      $io         IO
     * @param string            $option     Option name
     * @param bool              $use_config Use existing configuration
     * @param ?string           $existing   Value from existing configuration
     * @param string            $label      Option label
     * @param callable():string $ask        Ask the value
     */
    private function getDbOption(
        InputInterface $input,
        SymfonyStyle $io,
        string $option,
        bool $use_config,
        ?string $existing,
        string $label,
        callable $ask
    ): mixed {
        $value = $input->getOption($option);
        if ($value !== null) {
            return $value;
        }

        if ($use_config && $existing !== null) {
            $io->writeln(
                '<comment>Using existing configuration for database ' . $label . '</comment>',
                OutputInterface::VERBOSITY_VERBOSE
            );
            return $existing;
        }

        return $ask();
    }

    /**
     * Check configuration directory is writable when configuration is to be written,
     * and the encryption key is there or can be created
     *
     * @param InputInterface $input Input
     * @param SymfonyStyle   $io    IO
     */
    private function checkConfigWritable(InputInterface $input, SymfonyStyle $io): bool
    {
        if (
            $input->getOption('write-config')
            && !file_exists(GALETTE_CONFIG_PATH . 'config.inc.php')
            && !is_writable(GALETTE_CONFIG_PATH)
        ) {
            $io->error(sprintf(
                'Configuration directory %s is not writable by the current user.',
                GALETTE_CONFIG_PATH
            ));
            return false;
        }

        //secrets are never stored in clear
        $secret_box = SecretBox::fromConfig();
        if (!$secret_box->isAvailable()) {
            $io->error(sprintf(
                'Encryption key %s cannot be created: configuration directory must be writable by the current user, and an existing key must be valid.',
                $secret_box->getKeyFile()
            ));
            return false;
        }
        return true;
    }

    /**
     * Get database password: from environment, from command line, from existing configuration, or asked
     *
     * The environment comes first, as Galette uses it whatever is configured.
     *
     * @param InputInterface        $input        Input
     * @param SymfonyStyle          $io           IO
     * @param \Galette\Core\Install $install      Installer
     * @param bool                  $use_existing Use existing configuration
     */
    private function getDbPassword(
        InputInterface $input,
        SymfonyStyle $io,
        \Galette\Core\Install $install,
        bool $use_existing
    ): mixed {
        $provided = ProvidedSecret::get(ProvidedSecret::DATABASE_PASSWORD);
        if ($provided !== null) {
            $io->writeln('<comment>Using database password provided by the environment</comment>');
            return $provided;
        }

        $db_pass = $input->getOption('dbpass');
        if ($db_pass === null && $use_existing) {
            $db_pass = $install->getExistingDbPass();
            if ($db_pass !== null) {
                $io->writeln(
                    '<comment>Using existing configuration for database password</comment>',
                    OutputInterface::VERBOSITY_VERBOSE
                );
            }
        }
        return $db_pass ?? $io->askHidden('Database password');
    }

    /**
     * Warn about a superadmin password that does not follow the default rules;
     * only a warning: automated installs (CI, demo, tests) rely on weak passwords
     *
     * @param SymfonyStyle $io       IO
     * @param Password     $checker  Password checker
     * @param string       $password Superadmin password
     */
    private function warnWeakPassword(SymfonyStyle $io, Password $checker, string $password): void
    {
        if (!$checker->isValid($password)) {
            $io->warning(array_merge(
                ['Superadmin password is too weak; web installer would have refused it.'],
                $checker->getErrors()
            ));
        }
    }

    /**
     * Initialize data, then disable web installer
     *
     * @param SymfonyStyle          $io      IO
     * @param \Galette\Core\Install $install Installer
     * @param \Galette\Core\Db      $zdb     Database instance
     */
    private function initData(SymfonyStyle $io, \Galette\Core\Install $install, \Galette\Core\Db $zdb): bool
    {
        $io->info('Initializing data, please wait...');
        if (!defined('GALETTE_INSTALLER')) {
            define('GALETTE_INSTALLER', value: true);
        }
        $i18n = new \Galette\Core\I18n();
        $init_ok = $install->initObjects(
            $i18n,
            $zdb,
            new \Galette\Core\Login($zdb, $i18n)
        );
        if (!$init_ok) {
            $io->warning('Data initialization has failed :(');
        }

        //re-secure the web installer by removing the enable file if present
        //(no-op if absent). CLI access already implies filesystem access.
        if ($init_ok && !$install->disableInstaller()) {
            $io->warning('Could not remove the installer enable file (' . $install->getEnableInstallFilePath() . ').');
        }
        return $init_ok;
    }

    /**
     * Get superadmin password, from command line or asked
     *
     * @param InputInterface $input Input
     * @param SymfonyStyle   $io    IO
     */
    private function getSuperAdminPassword(InputInterface $input, SymfonyStyle $io): mixed
    {
        $galette_sa_pass = $input->getOption('password');
        if ($galette_sa_pass !== null) {
            return $galette_sa_pass;
        }

        if ($input->getOption('no-interaction')) {
            throw new \RuntimeException('Superadmin password is required.');
        }
        return $io->askHidden(
            'Superadmin password',
            function (?string $password) {
                if ($password === null) {
                    throw new \RuntimeException('Galette super user password cannot be empty.');
                }
                return $password;
            }
        );
    }

    /**
     * Confirm existing data can be lost
     *
     * @param SymfonyStyle $io IO
     */
    private function confirmOverwrite(SymfonyStyle $io): bool
    {
        $io->warning("Configuration file already exists and matches the provided database information.\nAll existing data will be lost if you continue.");
        if (!$io->confirm('Do you want to continue?', default: false)) {
            $io->writeln('Aborted.');
            return false;
        }
        return true;
    }

    /**
     * Check SQL operations, then install database
     *
     * @param SymfonyStyle          $io      IO
     * @param \Galette\Core\Install $install Installer
     * @param \Galette\Core\Db      $zdb     Database instance
     */
    private function installDatabase(SymfonyStyle $io, \Galette\Core\Install $install, \Galette\Core\Db $zdb): bool
    {
        if (!$zdb->isEngineSUpported()) {
            $io->error($zdb->getUnsupportedMessage());
            return false;
        }

        /** When tables already exists and DROP not allowed at this time
         * the showed error is about CREATE, whenever CREATE is allowed */
        //We delete the table if exists, no error at this time
        $zdb->dropTestTable();

        //the command only installs
        $results = $zdb->grantCheck(\Galette\Core\Install::INSTALL);
        [$sql_messages, $sql_error] = $this->getGrantsMessages($results);

        $io->listing($sql_messages);

        if ($sql_error) {
            $io->error('SQL operations check failed :/');
            return false;
        }

        $io->info('Installing database, please wait...');
        $installed = $install->executeScripts($zdb);
        if (!$installed) {
            $io->listing(self::getReportErrors($install->getDbInstallReport()));
            $io->error('Database has not been installed');
            return false;
        }
        return true;
    }

    /**
     * Get SQL operations check messages
     *
     * @param array<string, mixed> $results SQL operations check results
     *
     * @return array{0: array<string>, 1: bool} Messages, and whether an operation is not allowed
     */
    private function getGrantsMessages(array $results): array
    {
        $sql_messages = [];
        $sql_error = false;

        foreach (\Galette\Core\Install::getGrantsResults($results) as $operation => $grant) {
            if ($grant instanceof Throwable) {
                $sql_messages[] = '<error>❌ ' . strtoupper($operation) . ' operation not allowed</error>';
                $sql_error = true;
            } else {
                $sql_messages[] = '<info>✔️ ' . strtoupper($operation) . ' operation allowed</info>';
            }
        }

        return [$sql_messages, $sql_error];
    }

    /**
     * Write configuration file
     *
     * @param SymfonyStyle          $io      IO
     * @param \Galette\Core\Install $install Installer
     */
    private function writeConfig(SymfonyStyle $io, \Galette\Core\Install $install): bool
    {
        $io->info('Writing configuration, please wait...');
        $config_file_ok = $install->writeConfFile();
        if (!$config_file_ok) {
            $io->warning('Configuration file could not be written :(');
            $io->info('Please copy the following content to config/config.inc.php:');
            $io->block($install->getConfigFileContents());
        }
        return $config_file_ok;
    }

    /**
     * Get error messages from database installation report
     *
     * @param array<string|int, mixed> $report Database installation report
     *
     * @return array<int, string>
     */
    public static function getReportErrors(array $report): array
    {
        $messages = [];
        foreach ($report as $entry) {
            if ($entry['res'] !== true) {
                //only failing queries come with a debug message
                $message = isset($entry['debug'])
                    ? $entry['debug'] . ' (' . $entry['message'] . ')'
                    : $entry['message'];
                $messages[] = '<error>❌ ' . $message . '</error>';
            }
        }
        return $messages;
    }
}
