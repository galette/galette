<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command\Plugins;

use Galette\Core\Plugins;
use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function Safe\preg_replace;

/**
 * Plugins activation console command tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PluginEnable extends GaletteTestCase
{
    /**
     * Get plugins: one per state the command has to handle
     */
    private function getPlugins(): Plugins&MockObject
    {
        $causes = [
            'plugin-off' => Plugins::DISABLED_EXPLICIT,
            'plugin-old' => Plugins::DISABLED_COMPAT
        ];

        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getActiveModules')->willReturn(['plugin-on' => ['name' => 'On']]);
        $plugins->method('getDisabledModules')->willReturn([
            'plugin-off' => ['name' => 'Off'],
            'plugin-old' => ['name' => 'Old']
        ]);
        $plugins->method('isDisabled')->willReturnCallback(fn(string $id): bool => isset($causes[$id]));
        $plugins->method('getDisabledCause')->willReturnCallback(fn(string $id): int => $causes[$id]);
        return $plugins;
    }

    /**
     * Get command output on a single line, as messages are wrapped
     */
    private function getOutput(CommandTester $tester): string
    {
        return preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    /**
     * Run command
     *
     * @param array<string, mixed> $input Command input
     */
    private function runCommand(Plugins $plugins, array $input): CommandTester
    {
        $tester = new CommandTester(
            new \Galette\Console\Command\Plugins\PluginEnable(GALETTE_ROOT, $plugins)
        );
        $tester->execute($input);
        return $tester;
    }

    /**
     * Test an incompatible plugin is refused, while the others are enabled
     */
    public function testIncompatiblePluginIsRefused(): void
    {
        $plugins = $this->getPlugins();
        $plugins->expects($this->once())->method('activateModule')->with('plugin-off');

        $tester = $this->runCommand($plugins, ['plugins' => ['plugin-old', 'plugin-off']]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString(
            'Plugin "plugin-old" cannot be enabled: Incompatible with current version',
            $this->getOutput($tester)
        );
        $this->assertStringNotContainsString('"plugin-old" enabled', $this->getOutput($tester));
        $this->assertStringContainsString('Plugin "plugin-off" enabled', $this->getOutput($tester));
    }

    /**
     * Test enabling a plugin that is already enabled
     */
    public function testActivePluginIsLeftAsIs(): void
    {
        $plugins = $this->getPlugins();
        $plugins->expects($this->never())->method('activateModule');

        $tester = $this->runCommand($plugins, ['plugins' => ['plugin-on']]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Plugin "plugin-on" is already enabled', $this->getOutput($tester));
    }

    /**
     * Test --all only enables explicitly disabled plugins
     */
    public function testAll(): void
    {
        $plugins = $this->getPlugins();
        $plugins->expects($this->once())->method('activateModule')->with('plugin-off');

        $tester = $this->runCommand($plugins, ['--all' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringNotContainsString('plugin-old', $this->getOutput($tester));
    }
}
