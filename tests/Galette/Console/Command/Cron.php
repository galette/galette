<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command;

use Galette\Console\Command\Cron as CronCommand;
use Galette\Core\GalettePlugin;
use Galette\Core\Plugins;
use Galette\Core\Plugins\ScheduledTasksProviderInterface;
use Galette\Core\ScheduledTasks\SendingHour;
use Galette\Tests\Fixtures\FakeFailingTask;
use Galette\Tests\Fixtures\FakeTask;
use Galette\Tests\Fixtures\FakeThrowingTask;
use Galette\Tests\Fixtures\FakeUnprefixedTask;
use Galette\Tests\GaletteTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

use function Safe\fclose;
use function Safe\flock;
use function Safe\fopen;

/**
 * Cron command tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Cron extends GaletteTestCase
{
    /**
     * Build the command, with the given plugins tasks
     *
     * @param list<class-string<\Galette\Core\ScheduledTasks\ScheduledTaskInterface>> $tasks Plugin tasks
     */
    private function getCommand(array $tasks = []): CronCommand
    {
        $command = $this->container->make(CronCommand::class, ['basepath' => GALETTE_ROOT]);
        if ($tasks === []) {
            return $command;
        }

        $plugin = new class ($tasks) extends GalettePlugin implements ScheduledTasksProviderInterface {
            /**
             * Constructor
             *
             * @param list<class-string<\Galette\Core\ScheduledTasks\ScheduledTaskInterface>> $tasks Tasks
             */
            public function __construct(private readonly array $tasks)
            {
            }

            /**
             * Is the plugin installed?
             */
            public function isInstalled(): bool
            {
                return true;
            }

            /**
             * Get tasks classes
             *
             * @return list<class-string<\Galette\Core\ScheduledTasks\ScheduledTaskInterface>>
             */
            public function getScheduledTasks(): array
            {
                return $this->tasks;
            }
        };
        $plugins = $this->createStub(Plugins::class);
        $plugins->method('getActiveModules')->willReturn(['fake' => ['route' => 'fake']]);
        $plugins->method('getPlugin')->willReturn($plugin);
        (new \ReflectionProperty(CronCommand::class, 'plugins'))->setValue($command, $plugins);

        return $command;
    }

    /**
     * Run the command
     *
     * @param CronCommand          $command   Command
     * @param array<string, mixed> $arguments Arguments and options
     * @param bool                 $verbose   Verbose output
     */
    private function runCron(CronCommand $command, array $arguments = [], bool $verbose = false): CommandTester
    {
        $tester = new CommandTester($command);
        $tester->execute(
            $arguments,
            [
                'verbosity' => $verbose ? OutputInterface::VERBOSITY_VERBOSE : OutputInterface::VERBOSITY_NORMAL,
                'capture_stderr_separately' => true
            ]
        );
        return $tester;
    }

    /**
     * --now lifts the hour set in preferences for the tasks of the run
     */
    public function testNow(): void
    {
        $hour = $this->container->get(SendingHour::class);
        $this->assertFalse($hour->isReached(24));

        $tester = $this->runCron($this->getCommand([FakeTask::class]));
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getErrorOutput());
        $this->assertFalse($hour->isReached(24));

        $tester = $this->runCron($this->getCommand([FakeTask::class]), ['--now' => true]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getErrorOutput());
        $this->assertTrue($hour->isReached(24));
    }

    /**
     * Lists tasks of Galette, then of plugins
     */
    public function testList(): void
    {
        $tester = $this->runCron($this->getCommand([FakeTask::class]), ['--list' => true]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $display = $tester->getDisplay();
        $positions = array_map(
            fn(string $name): int|false => strpos($display, $name),
            ['reminders', 'mailing', 'webhooks', 'fake:task']
        );
        $this->assertNotContains(false, $positions, $display);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'Tasks are not in order');
        $this->assertStringNotContainsString('FakeTask ran', $display);
    }

    /**
     * Silent when nothing went wrong, telling each task when verbose
     */
    public function testRun(): void
    {
        $tester = $this->runCron($this->getCommand([FakeTask::class]));
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getErrorOutput());
        $this->assertSame('', $tester->getDisplay());
        $this->assertSame('', $tester->getErrorOutput());

        $tester = $this->runCron($this->getCommand([FakeTask::class]), verbose: true);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('No reminder is due.', $display);
        $this->assertStringContainsString('The mailing queue is empty.', $display);
        $this->assertStringContainsString('Webhooks are disabled.', $display);
        $this->assertStringContainsString('FakeTask ran', $display);
        $this->assertLessThan(strpos($display, 'FakeTask ran'), strpos($display, 'Webhooks are disabled.'));
    }

    /**
     * A failing task does not prevent next ones from running
     */
    public function testFailures(): void
    {
        $tester = $this->runCron(
            $this->getCommand([FakeThrowingTask::class, FakeFailingTask::class, FakeTask::class])
        );
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('FakeFailingTask failed', $tester->getDisplay());
        $this->assertStringContainsString(
            'Task "fake:throwing" failed: FakeThrowingTask broke',
            $tester->getErrorOutput()
        );

        $tester = $this->runCron(
            $this->getCommand([FakeThrowingTask::class, FakeFailingTask::class, FakeTask::class]),
            verbose: true
        );
        $this->assertStringContainsString('FakeTask ran', $tester->getDisplay());

        //both runs, matching entries are all removed at once
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'Scheduled task "fake:throwing" failed'
        );
    }

    /**
     * A plugin task cannot take a name it does not own
     */
    public function testUnprefixedTask(): void
    {
        $tester = $this->runCron($this->getCommand([FakeUnprefixedTask::class]), verbose: true);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringNotContainsString('FakeUnprefixedTask ran', $tester->getDisplay());
        $this->assertStringContainsString('Webhooks are disabled.', $tester->getDisplay());
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Task "webhooks" of plugin "fake" is ignored: its name must start with "fake:", and not be used already.'
        );
    }

    /**
     * Runs one task only
     */
    public function testOnly(): void
    {
        $tester = $this->runCron($this->getCommand([FakeTask::class]), ['--only' => 'fake:task'], verbose: true);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('FakeTask ran', $display);
        $this->assertStringNotContainsString('Webhooks are disabled.', $display);

        $tester = $this->runCron($this->getCommand(), ['--only' => 'unknown']);
        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertStringContainsString('There is no task named "unknown"', $tester->getDisplay());
    }

    /**
     * Does nothing while another run holds the lock
     */
    public function testLock(): void
    {
        $lock = fopen(CronCommand::lockFile(), 'c');
        flock($lock, LOCK_EX);
        try {
            $tester = $this->runCron($this->getCommand([FakeTask::class]), verbose: true);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('already running', $tester->getErrorOutput());
        $this->assertStringNotContainsString('FakeTask ran', $tester->getDisplay());

        //released at the end of a run
        $tester = $this->runCron($this->getCommand([FakeTask::class]));
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $tester = $this->runCron($this->getCommand([FakeTask::class]));
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    }
}
