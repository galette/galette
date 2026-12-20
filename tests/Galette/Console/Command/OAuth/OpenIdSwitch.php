<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command\OAuth;

use Galette\Console\Command\OAuth\OpenIdDisable;
use Galette\Console\Command\OAuth\OpenIdEnable;
use Galette\Core\History;
use Galette\Core\Preferences;
use Galette\OAuth\OpenIdProvider;
use Galette\Tests\GaletteTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function Safe\preg_replace;

/**
 * Commands turning signing in on other sites on and off tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class OpenIdSwitch extends GaletteTestCase
{
    /**
     * Run a command, check it succeeds, and get the stored setting
     *
     * @param class-string<Command> $command Command
     * @param string                $display Text expected in its output
     * @param bool                  $warned  Whether the missing feature flag is reported
     */
    private function runCommand(string $command, string $display, bool $warned = false): bool
    {
        $tester = new CommandTester($this->container->make($command, ['basepath' => GALETTE_ROOT]));
        $tester->execute([]);
        $output = preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $output);
        $this->assertStringContainsString($display, $output);
        $this->assertSame($warned, str_contains($output, 'galette:feature:enable'), $output);
        return (new Preferences($this->zdb))->pref_openid_enabled;
    }

    /**
     * Disabled until it is enabled
     */
    public function testEnableAndDisable(): void
    {
        $this->assertFalse($this->runCommand(OpenIdDisable::class, 'already disabled'));
        $this->assertTrue($this->runCommand(OpenIdEnable::class, 'is enabled', warned: true));
        $this->assertTrue($this->preferences->storeFeatureFlags([OpenIdProvider::FLAG]));
        $this->assertTrue($this->runCommand(OpenIdEnable::class, 'already enabled'));
        $this->assertFalse($this->runCommand(OpenIdDisable::class, 'is disabled'));

        foreach (['Sign in on other sites enabled', 'Sign in on other sites disabled'] as $action) {
            $select = $this->zdb->select(History::TABLE);
            $select->where(['action_log' => $action]);
            $this->assertCount(1, $this->zdb->execute($select), $action);
        }
    }
}
