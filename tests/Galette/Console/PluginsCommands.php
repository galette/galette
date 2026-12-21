<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console;

use Galette\Console\GaletteApplication;
use Galette\Core\GalettePlugin;
use Galette\Core\Plugins;
use Galette\Core\Plugins\ConsoleCommandsProviderInterface;
use Galette\Tests\Fixtures\FakeDuplicateCommand;
use Galette\Tests\Fixtures\FakePluginCommand;
use Galette\Tests\Fixtures\FakeUnprefixedCommand;
use Galette\Tests\GaletteTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Plugins console commands tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PluginsCommands extends GaletteTestCase
{
    /**
     * Test commands of plugins are added, unless they would hijack a name
     */
    public function testAddPluginsCommands(): void
    {
        $plugin = new class extends GalettePlugin implements ConsoleCommandsProviderInterface {
            /**
             * Is the plugin installed?
             */
            public function isInstalled(): bool
            {
                return true;
            }

            /**
             * Get commands classes
             *
             * @return list<class-string<\Galette\Console\Command\AbstractCommand>>
             */
            public function getConsoleCommands(): array
            {
                return [
                    FakePluginCommand::class,
                    FakeUnprefixedCommand::class,
                    FakeDuplicateCommand::class
                ];
            }
        };
        $other = new class extends GalettePlugin {
            /**
             * Is the plugin installed?
             */
            public function isInstalled(): bool
            {
                return true;
            }
        };

        $plugins = $this->createStub(Plugins::class);
        $plugins->method('getActiveModules')->willReturn([
            'fake' => ['route' => 'fake'],
            'other' => ['route' => 'other'],
            //a group of Galette commands
            'clash' => ['route' => 'api']
        ]);
        $plugins->method('getPlugin')->willReturnCallback(
            fn(string $id): GalettePlugin => $id === 'other' ? $other : $plugin
        );

        $application = new GaletteApplication(GALETTE_ROOT);
        $application->addPluginsCommands($this->container, $plugins);

        $this->assertTrue($application->has('fake:hello'));
        $this->assertFalse($application->has('hello'));

        $command = $application->find('fake:hello');
        $this->assertInstanceOf(FakePluginCommand::class, $command);
        $tester = new CommandTester($command);
        $this->assertSame(0, $tester->execute([]));
        $this->assertStringContainsString('FakePluginCommand', $tester->getDisplay());

        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Commands of plugin "clash" are ignored: "api" is a group of commands of Galette.'
        );
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Command "hello" of plugin "fake" is ignored: its name must start with "fake:"'
        );
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Command "fake:hello" of plugin "fake" is ignored'
        );
    }
}
