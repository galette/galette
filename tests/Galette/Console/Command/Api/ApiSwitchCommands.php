<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command\Api;

use Galette\Console\Command\Api\ApiDisable;
use Galette\Console\Command\Api\ApiEnable;
use Galette\Console\Command\Api\ApiStatus;
use Galette\Core\History;
use Galette\Core\Preferences;
use Galette\Tests\GaletteTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function Safe\preg_replace;

/**
 * Commands turning the API on and off tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ApiSwitchCommands extends GaletteTestCase
{
    /**
     * Run a command that succeeds
     *
     * @param class-string<Command> $class Command class
     *
     * @return string What it displays, on a single line
     */
    private function runCommand(string $class): string
    {
        $tester = new CommandTester($this->container->make($class, ['basepath' => GALETTE_ROOT]));
        $tester->execute([], ['interactive' => false]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        return $display;
    }

    /**
     * Is the API enabled, as stored?
     */
    private function isEnabled(): bool
    {
        return (new Preferences($this->zdb))->pref_api_enabled;
    }

    /**
     * Count history entries
     *
     * @param string $action Action
     */
    private function countHistory(string $action): int
    {
        $select = $this->zdb->select(History::TABLE);
        $select->where(['action_log' => $action]);
        return $this->zdb->execute($select)->count();
    }

    /**
     * Enable, then disable the API
     */
    public function testLifecycle(): void
    {
        $this->assertFalse($this->isEnabled());
        $this->assertStringContainsString('Setting disabled', $this->runCommand(ApiStatus::class));

        $display = $this->runCommand(ApiEnable::class);
        $this->assertStringContainsString('The REST API is enabled.', $display);
        $this->assertTrue($this->isEnabled());
        $this->assertSame(1, $this->countHistory('REST API enabled'));
        $this->assertStringContainsString('Setting enabled', $this->runCommand(ApiStatus::class));
        $this->assertStringContainsString('already enabled', $this->runCommand(ApiEnable::class));
        $this->assertSame(1, $this->countHistory('REST API enabled'));

        $this->assertStringContainsString('The REST API is disabled.', $this->runCommand(ApiDisable::class));
        $this->assertFalse($this->isEnabled());
        $this->assertSame(1, $this->countHistory('REST API disabled'));
        $this->assertStringContainsString('already disabled', $this->runCommand(ApiDisable::class));
        $this->assertSame(1, $this->countHistory('REST API disabled'));
        $this->assertStringContainsString('Setting disabled', $this->runCommand(ApiStatus::class));
    }
}
