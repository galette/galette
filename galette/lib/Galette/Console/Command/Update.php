<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use Analog\Analog;
use Analog\Handler\File;
use Analog\Handler\LevelName;
use Galette\Core\CheckModules;
use Galette\Core\Db;
use Galette\Core\I18n;
use Galette\Core\Install as Installer;
use Galette\Core\SecretBox;
use Galette\Core\Translation;
use Galette\Core\Update as Updater;
use Galette\Updater\AbstractUpdater;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function Safe\preg_match;

/**
 * Update console command, for Galette and its plugins
 *
 * It runs as the installer does: services that read the database or preferences are only
 * taken from the container once Galette is up to date.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @phpstan-import-type Plan from Updater
 * @phpstan-import-type Report from Updater
 * @phpstan-import-type PluginResult from Updater
 */
#[AsCommand(
    name: 'update',
    description: 'Update the database of Galette and its plugins'
)]
class Update extends AbstractCommand
{
    /**
     * Constructor
     *
     * @param string             $basepath  Base path to Galette installation
     * @param ContainerInterface $container Container
     */
    public function __construct(string $basepath, private readonly ContainerInterface $container)
    {
        parent::__construct($basepath);
    }

    /**
     * Configure command
     */
    protected function configure(): void
    {
        $this
            ->addOption(
                name: 'dry-run',
                shortcut: null,
                mode: InputOption::VALUE_NONE,
                description: 'Only show what would be done, change nothing'
            )
            ->addOption(
                name: 'from',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Installed version (0.62 for example), for databases older than 0.70 that do not store it'
            )
            ->setHelp(
                "Replace Galette files with those of the new version, back up the database, then run:\n\n"
                . "  <info>%command.full_name%</info>\n\n"
                . "Use the same system user as the web server: files created meanwhile, such as the encryption key,\n"
                . "must be readable from there.\n\n"
                . "With <info>--no-interaction</info>, no confirmation is asked. Exit code is not zero if the update of Galette, or\n"
                . "of a plugin, has failed; running the command again starts from what has failed."
            )
        ;
    }

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        //database is not up to date: do not look for translations stored in it
        Translation::withoutDynamicTranslations();

        $install = $this->getInstaller();
        $zdb = $this->connect($install);
        if ($zdb === null) {
            return Command::FAILURE;
        }

        $update = new Updater($install, $zdb);
        if (!$this->setInstalledVersion($install, $update, $input->getOption('from'))) {
            return Command::FAILURE;
        }

        $plan = $update->getPlan();
        if ($plan['refusal'] !== null) {
            $this->io->error($plan['refusal']);
            return Command::FAILURE;
        }

        $this->showPlan($plan);
        if ($plan['from'] === null) {
            $this->io->error('Installed version is not known: databases older than 0.70 do not store it. Use --from to give it.');
            return Command::FAILURE;
        }
        if ($plan['up_to_date'] && $plan['plugins'] === []) {
            $this->io->success('Everything is up to date.');
            return Command::SUCCESS;
        }

        if ($input->getOption('dry-run')) {
            $this->showOperations($update, $plan['up_to_date']);
            return Command::SUCCESS;
        }

        if (!$this->confirm($input) || !$this->checkRequirements($install, $zdb)) {
            return Command::FAILURE;
        }
        $this->logToFile();

        if (!$plan['up_to_date'] && !$this->updateCore($update)) {
            return Command::FAILURE;
        }
        $done = $this->updatePlugins($update);

        //re-secure the web installer, that is of no use anymore
        if (!$install->disableInstaller()) {
            $this->io->warning('Could not remove the installer enable file (' . $install->getEnableInstallFilePath() . ').');
        }
        return $done ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Get what connects to the database
     */
    protected function getInstaller(): Installer
    {
        return new Installer();
    }

    /**
     * Connect to the database of the configuration file
     *
     * @param Installer $install Installer
     *
     * @return ?Db Null if it is not possible, the reason is displayed
     */
    private function connect(Installer $install): ?Db
    {
        $errors = [];
        if (!$install->loadExistingConfigForUpdate($errors)) {
            $this->io->error($errors);
            return null;
        }
        $install->initDbConstants();

        try {
            return new Db();
        } catch (Throwable $e) {
            // no log: already logged by Db
            $this->io->error(['Unable to connect to the database', $e->getMessage()]);
            return null;
        }
    }

    /**
     * Set installed version from command line, for databases that do not store it
     *
     * @param Installer $install Installer
     * @param Updater   $update  Update
     * @param ?string   $version Version, if given
     */
    private function setInstalledVersion(Installer $install, Updater $update, ?string $version): bool
    {
        if ($version === null) {
            return true;
        }
        if ($update->getInstalledVersion() !== null) {
            $this->io->error('Installed version is known from the database: --from cannot be used.');
            return false;
        }
        if (preg_match('/^0\.\d{2}$/', $version) !== 1 || (float)$version >= Updater::FIRST_KNOWN_VERSION) {
            $this->io->error(sprintf('Invalid installed version "%1$s": 0.62 for example is expected, older than 0.70.', $version));
            return false;
        }
        $install->setInstalledVersion($version);
        return true;
    }

    /**
     * Show what is to be updated
     *
     * @param Plan $plan What is to be updated
     */
    private function showPlan(array $plan): void
    {
        $from = $plan['from'] ?? 'unknown version';
        $list = [
            ['Galette' => $plan['up_to_date'] ? $plan['to'] . ', up to date' : $from . ' -> ' . $plan['to']]
        ];
        foreach ($plan['plugins'] as $plugin) {
            $list[] = [$plugin['name'] => sprintf('database %1$s -> %2$s', $plugin['from'], $plugin['to'])];
        }
        $this->io->definitionList(...$list);

        if ($plan['incompatible'] !== []) {
            $this->io->warning(array_merge(
                ['Plugins that are not compatible with this version, they will not be loaded:'],
                array_values($plan['incompatible'])
            ));
        }
        if ($plan['integrated'] !== []) {
            $this->io->note(array_merge(
                ['Plugins that are now part of Galette, they can be removed:'],
                array_values($plan['integrated'])
            ));
        }
    }

    /**
     * Show scripts and migrations that would be run
     *
     * @param Updater $update     Update
     * @param bool    $up_to_date Whether there is nothing to do for Galette itself
     */
    private function showOperations(Updater $update, bool $up_to_date): void
    {
        if (!$up_to_date) {
            $this->io->section('Operations');
            $this->io->listing($update->getOperations());
        }
        $this->io->note('Nothing has been changed.');
    }

    /**
     * Ask for a confirmation, unless run from a script
     *
     * @param InputInterface $input Input
     */
    private function confirm(InputInterface $input): bool
    {
        if (
            !$input->isInteractive()
            || $this->io->confirm('The update cannot be undone. Do you have a backup, and want to continue?', default: false)
        ) {
            return true;
        }
        $this->io->writeln('Aborted.');
        return false;
    }

    /**
     * Check what Galette requires to be updated
     *
     * Directories rights are not: those of the web server cannot be told from here.
     *
     * @param Installer $install Installer
     * @param Db        $zdb     Database instance
     */
    private function checkRequirements(Installer $install, Db $zdb): bool
    {
        $modules = new CheckModules(do: false);
        $modules->doCheck(translated: false);
        if (!$modules->isValid()) {
            $this->io->error(array_merge(['Missing PHP modules:'], $modules->getMissings()));
            return false;
        }

        //secrets are never stored in clear
        $secret_box = SecretBox::fromConfig();
        if (!$secret_box->isAvailable()) {
            $this->io->error(sprintf(
                'Encryption key %s cannot be created: configuration directory must be writable by the current user, and an existing key must be valid.',
                $secret_box->getKeyFile()
            ));
            return false;
        }

        $checks = $install->checkDbPermissions($zdb);
        if (!$checks['ok']) {
            $this->io->listing(Install::getReportErrors($checks['checks']));
            $this->io->error("Galette hasn't got enough permissions on the database to continue the update.");
            return false;
        }
        return true;
    }

    /**
     * Update Galette itself
     *
     * @param Updater $update Update
     */
    private function updateCore(Updater $update): bool
    {
        $this->io->writeln('Updating Galette, please wait...');
        $result = $update->runCore($this->container->get(I18n::class));
        $this->showReport($result['report']);
        if (!$result['success']) {
            $this->io->error('Galette has not been updated. Fix what has failed, then run this command again.');
            return false;
        }
        $this->io->success('Galette has been updated.');
        return true;
    }

    /**
     * Update plugins
     *
     * @param Updater $update Update
     *
     * @return bool false if at least one has failed
     */
    private function updatePlugins(Updater $update): bool
    {
        $result = $update->runPlugins($this->container);
        if ($result['error'] !== null) {
            $this->io->error([
                'Plugins cannot be loaded, their databases have not been updated.',
                $result['error']
            ]);
            return false;
        }

        $done = true;
        foreach ($result['plugins'] as $plugin) {
            $done = $this->showPluginResult($plugin) && $done;
        }
        return $done;
    }

    /**
     * Show the result of the update of a plugin
     *
     * @param PluginResult $plugin Plugin result
     */
    private function showPluginResult(array $plugin): bool
    {
        $this->showReport($plugin['report']);
        if (!$plugin['success']) {
            $this->io->error(sprintf('Plugin "%1$s" has not been updated.', $plugin['name']));
            return false;
        }
        $this->io->success(sprintf('Plugin "%1$s" has been updated.', $plugin['name']));
        return true;
    }

    /**
     * Show what has failed and what has to be checked, along with all operations in verbose mode
     *
     * @param Report $report Report entries
     */
    private function showReport(array $report): void
    {
        if ($this->io->isVerbose()) {
            $this->io->listing(array_map(
                static fn(array $entry): string => OutputFormatter::escape((string)$entry['message']),
                array_filter($report, static fn(array $entry): bool => $entry['res'])
            ));
        }

        foreach ($report as $entry) {
            if ($entry['res'] && ($entry['type'] ?? null) === AbstractUpdater::REPORT_WARNING) {
                $this->io->warning('To be checked: ' . $entry['message']);
            }
        }

        $errors = Install::getReportErrors($report);
        if ($errors !== []) {
            $this->io->listing($errors);
        }
    }

    /**
     * Write logs in the file of console commands: they are only kept in memory while installing
     */
    private function logToFile(): void
    {
        if (!defined('GALETTE_TESTS')) {
            Analog::handler(LevelName::init(File::init(GALETTE_LOGS_PATH . 'galette_cli.log')));
        }
    }
}
