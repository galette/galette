<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command;

use Galette\Console\Command\WebhooksDisable;
use Galette\Console\Command\WebhooksEnable;
use Galette\Core\History;
use Galette\Core\Preferences;
use Galette\Tests\GaletteTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Commands enabling and disabling webhooks tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class WebhooksSwitch extends GaletteTestCase
{
    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->preferences->updateWebhooksEnabled(enabled: false);
        parent::tearDown();
    }

    /**
     * Run a command, check it succeeds, and get the stored setting
     *
     * @param class-string<Command> $command Command
     * @param string                $display Text expected in its output
     */
    private function runCommand(string $command, string $display): bool
    {
        $tester = new CommandTester($this->container->make($command, ['basepath' => GALETTE_ROOT]));
        $tester->execute([]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString($display, $tester->getDisplay());
        return (new Preferences($this->zdb))->pref_webhooks_enabled;
    }

    /**
     * Webhooks are disabled until they are enabled
     */
    public function testEnableAndDisable(): void
    {
        $this->assertFalse($this->runCommand(WebhooksDisable::class, 'already disabled'));
        $this->assertTrue($this->runCommand(WebhooksEnable::class, 'galette:webhooks:process'));
        $this->assertTrue($this->runCommand(WebhooksEnable::class, 'already enabled'));
        $this->assertFalse($this->runCommand(WebhooksDisable::class, 'is disabled'));

        foreach (['Webhooks enabled', 'Webhooks disabled'] as $action) {
            $select = $this->zdb->select(History::TABLE);
            $select->where(['action_log' => $action]);
            $this->assertCount(1, $this->zdb->execute($select), $action);
        }
    }
}
