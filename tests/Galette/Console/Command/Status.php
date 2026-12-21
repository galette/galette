<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command;

use Galette\Console\Command\Status as StatusCommand;
use Galette\Core\Preferences\Storage;
use Galette\Tests\GaletteTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Status command tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Status extends GaletteTestCase
{
    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->preferences->updateApiEnabled(enabled: false);
        $this->preferences->pref_2fa_suspended_until = 0;
        $this->preferences->store();
        $this->storeSmtpPassword('');
        parent::tearDown();
    }

    /**
     * Store the SMTP password as it is, without encrypting it
     *
     * @param string $value Value
     */
    private function storeSmtpPassword(string $value): void
    {
        $update = $this->zdb->update(Storage::TABLE);
        $update->set(['val_pref' => $value])->where(['nom_pref' => 'pref_mail_smtp_password']);
        $this->zdb->execute($update);
    }

    /**
     * Run the command
     */
    private function runCommand(): CommandTester
    {
        $tester = new CommandTester($this->container->make(StatusCommand::class, ['basepath' => GALETTE_ROOT]));
        $tester->execute([]);
        return $tester;
    }

    /**
     * Tells what is enabled
     */
    public function testStates(): void
    {
        $tester = $this->runCommand();
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $display = $tester->getDisplay();
        $this->assertMatchesRegularExpression('/REST API\s+disabled/', $display);
        $this->assertMatchesRegularExpression('/Webhooks\s+disabled/', $display);
        $this->assertMatchesRegularExpression('/Two-factor authentication\s+asked for/', $display);
        $this->assertMatchesRegularExpression('/Secrets\s+encrypted with the current key/', $display);
        $this->assertMatchesRegularExpression('/Plugins\s+\d+ active out of \d+/', $display);

        $this->assertTrue($this->preferences->updateApiEnabled(enabled: true));
        $this->preferences->pref_2fa_suspended_until = time() + 3600;
        $this->assertTrue($this->preferences->store());

        $tester = $this->runCommand();
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $display = $tester->getDisplay();
        $this->assertMatchesRegularExpression('/REST API\s+enabled/', $display);
        $this->assertMatchesRegularExpression('/Two-factor authentication\s+suspended until/', $display);
        $this->assertStringContainsString('--resume', $display);
    }

    /**
     * Fails when secrets need attention, as secrets:status does
     */
    public function testSecretsInClear(): void
    {
        $this->storeSmtpPassword('sekret');

        $tester = $this->runCommand();
        $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        $display = $tester->getDisplay();
        $this->assertMatchesRegularExpression('/Secrets\s+need attention/', $display);
        $this->assertStringContainsString('secrets:encrypt', $display);
    }
}
