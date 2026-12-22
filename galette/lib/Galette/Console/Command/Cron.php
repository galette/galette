<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use Analog\Analog;
use DI\Attribute\Inject;
use Galette\Core\Login;
use Galette\Core\Logs;
use Galette\Core\ObjectFactory;
use Galette\Core\Plugins;
use Galette\Core\Plugins\ScheduledTasksProviderInterface;
use Galette\Core\Preferences;
use Galette\Core\ScheduledTasks\MailingTask;
use Galette\Core\ScheduledTasks\RemindersTask;
use Galette\Core\ScheduledTasks\ScheduledTaskInterface;
use Galette\Core\ScheduledTasks\SendingHour;
use Galette\Core\ScheduledTasks\WebhooksTask;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Safe\Exceptions\FilesystemException;
use Throwable;

use function Safe\fclose;
use function Safe\flock;
use function Safe\fopen;

/**
 * Run the scheduled tasks of Galette and of its plugins
 *
 * One cron job is enough for all of them. Silent unless something failed,
 * so cron does not mail the administrator on every run.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'cron',
    description: 'Run the scheduled tasks: reminders, mailings, webhooks, and those of plugins'
)]
class Cron extends AbstractCommand
{
    /** Core tasks, in the order they run */
    public const array CORE_TASKS = [
        RemindersTask::class,
        MailingTask::class,
        WebhooksTask::class,
    ];

    #[Inject]
    protected ObjectFactory $factory;
    #[Inject]
    protected Plugins $plugins;
    #[Inject]
    protected Login $login;
    #[Inject]
    protected Preferences $preferences;
    #[Inject]
    protected SendingHour $sendingHour;

    /** @var ?resource Lock file, while tasks run */
    private $lock = null;

    /**
     * Configure command
     */
    protected function configure(): void
    {
        $this
            ->addOption(
                name: 'only',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: 'Run this task only'
            )
            ->addOption(
                name: 'list',
                shortcut: null,
                mode: InputOption::VALUE_NONE,
                description: 'List the tasks, without running them'
            )
            ->addOption(
                name: 'now',
                shortcut: null,
                mode: InputOption::VALUE_NONE,
                description: 'Send what is due without waiting for the hour set in preferences'
            );
    }

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tasks = $this->getTasks();

        if ($input->getOption('list')) {
            $this->io->table(
                ['Task', 'Description'],
                array_map(
                    fn(ScheduledTaskInterface $task): array => [$task->getName(), $task->getDescription()],
                    array_values($tasks)
                )
            );
            return Command::SUCCESS;
        }

        $only = $input->getOption('only');
        if ($only !== null) {
            if (!isset($tasks[$only])) {
                $this->io->error(sprintf('There is no task named "%s"; cron --list tells which exist.', $only));
                return Command::INVALID;
            }
            $tasks = [$only => $tasks[$only]];
        }

        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        //one run at a time: a run may outlast the interval between two of them
        if (!$this->lock()) {
            $errors->writeln('Scheduled tasks are already running, nothing has been done.');
            return Command::FAILURE;
        }

        if ($input->getOption('now')) {
            $this->sendingHour->ignore();
        }

        //what the cron scripts did: members lists and messages need it
        $this->login->logCron('cron', $this->preferences);

        $status = Command::SUCCESS;
        try {
            foreach ($tasks as $name => $task) {
                $output->writeln(sprintf('<info>%s</info>', $name), OutputInterface::VERBOSITY_VERBOSE);
                try {
                    $result = $task->run($output);
                } catch (Throwable $e) {
                    Logs::exception($e, sprintf('Scheduled task "%s" failed', $name));
                    $errors->writeln(sprintf('Task "%1$s" failed: %2$s', $name, $e->getMessage()));
                    $result = Command::FAILURE;
                }
                //next tasks run anyway
                if ($result !== Command::SUCCESS) {
                    $status = Command::FAILURE;
                }
            }
        } finally {
            $this->unlock();
        }

        return $status;
    }

    /**
     * Tasks of Galette, then of active and installed plugins
     *
     * A plugin task is ignored if its name does not start with the plugin
     * route and a colon, or if it is already used.
     *
     * @return array<string, ScheduledTaskInterface> Tasks by name
     */
    private function getTasks(): array
    {
        $tasks = [];
        foreach (self::CORE_TASKS as $class) {
            $task = $this->factory->make($class);
            $tasks[$task->getName()] = $task;
        }

        foreach ($this->plugins->getActiveModules() as $id => $module) {
            $plugin = $this->plugins->getPlugin($id);
            if (!$plugin instanceof ScheduledTasksProviderInterface || !$plugin->isInstalled()) {
                continue;
            }

            $prefix = $module['route'] . ':';
            foreach ($plugin->getScheduledTasks() as $class) {
                $task = $this->factory->make($class);
                $name = $task->getName();
                if (!str_starts_with($name, $prefix) || isset($tasks[$name])) {
                    Analog::log(
                        sprintf(
                            'Task "%1$s" of plugin "%2$s" is ignored: its name must start with "%3$s", and not be used already.',
                            $name,
                            $id,
                            $prefix
                        ),
                        Analog::WARNING
                    );
                    continue;
                }
                $tasks[$name] = $task;
            }
        }

        return $tasks;
    }

    /**
     * Take the lock
     *
     * Released by the system if the process dies.
     *
     * @return bool False if another run holds it
     */
    private function lock(): bool
    {
        try {
            $file = fopen(self::lockFile(), 'c');
        } catch (FilesystemException $e) {
            //no lock is no reason to skip the tasks
            Logs::exception($e, 'Lock file of scheduled tasks cannot be opened', Analog::WARNING);
            return true;
        }

        try {
            flock($file, LOCK_EX | LOCK_NB);
        } catch (FilesystemException) {
            // no log: another run holds the lock, the caller tells it
            fclose($file);
            return false;
        }

        $this->lock = $file;
        return true;
    }

    /**
     * Release the lock
     */
    private function unlock(): void
    {
        if ($this->lock !== null) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }
    }

    /**
     * Path of the lock file
     */
    public static function lockFile(): string
    {
        return GALETTE_DATA_PATH . 'cache/cron.lock';
    }
}
