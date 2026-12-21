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
use Galette\Core\Plugins;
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
     */
    private function runCommand(string $command, string $display): bool
    {
        $tester = new CommandTester($this->container->make($command, ['basepath' => GALETTE_ROOT]));
        $tester->execute([]);
        $output = preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $output);
        $this->assertStringContainsString($display, $output);
        return (new Preferences($this->zdb))->pref_openid_enabled;
    }

    /**
     * Disabled until it is enabled
     */
    public function testEnableAndDisable(): void
    {
        $this->assertFalse($this->runCommand(OpenIdDisable::class, 'already disabled'));
        $this->assertTrue($this->runCommand(OpenIdEnable::class, 'is enabled'));
        $this->assertTrue($this->runCommand(OpenIdEnable::class, 'already enabled'));
        $this->assertFalse($this->runCommand(OpenIdDisable::class, 'is disabled'));

        foreach (['Sign in on other sites enabled', 'Sign in on other sites disabled'] as $action) {
            $select = $this->zdb->select(History::TABLE);
            $select->where(['action_log' => $action]);
            $this->assertCount(1, $this->zdb->execute($select), $action);
        }
    }

    /**
     * Signing in stays enabled while the OAuth2 plugin is active: its former addresses rely on it
     */
    public function testKeptByPlugin(): void
    {
        $plugins = $this->createStub(Plugins::class);
        $plugins->method('getActiveModules')->willReturn([
            'plugin-oauth2' => ['name' => 'Galette OAuth2', 'route' => OpenIdProvider::PLUGIN_ROUTE] + $this->plugins->getModule('plugin-test2')
        ]);
        $provider = new OpenIdProvider($this->preferences, $plugins);
        $this->container->set(OpenIdProvider::class, $provider);

        $this->assertFalse($this->preferences->pref_openid_enabled);
        $this->assertTrue($provider->isEnabled());
        $this->assertSame('Galette OAuth2', $provider->getKeepingPlugin());

        $tester = new CommandTester($this->container->make(OpenIdDisable::class, ['basepath' => GALETTE_ROOT]));
        $tester->execute([]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('"Galette OAuth2" plugin is active', preg_replace('/\s+/', ' ', $tester->getDisplay()));

        //any other plugin does not
        $this->assertFalse((new OpenIdProvider($this->preferences, $this->plugins))->isEnabled());
    }
}
