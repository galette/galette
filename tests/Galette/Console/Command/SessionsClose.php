<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command;

use Galette\Console\Command\SessionsClose as Close;
use Galette\Core\History;
use Galette\Core\Preferences;
use Galette\Tests\GaletteTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Command closing every session tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class SessionsClose extends GaletteTestCase
{
    protected int $seed = 20261221160000;

    /**
     * Get a tester for the command
     */
    private function getTester(): CommandTester
    {
        return new CommandTester($this->container->make(Close::class, ['basepath' => GALETTE_ROOT]));
    }

    /**
     * Every session is closed, and it is recorded
     */
    public function testClose(): void
    {
        $before = time();
        $tester = $this->getTester();
        $tester->execute([], ['interactive' => false]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('Every session is closed at its next request.', $tester->getDisplay());

        $this->assertGreaterThanOrEqual($before, (new Preferences($this->zdb))->pref_sessions_valid_from);
        $row = self::notNull(
            $this->zdb->dbal->fetchAssociative(
                'SELECT adh_log, action_log FROM ' . PREFIX_DB . History::TABLE . ' ORDER BY id_log DESC'
            ) ?: null
        );
        $this->assertSame(
            ['adh_log' => $this->preferences->pref_admin_login, 'action_log' => 'All sessions closed'],
            $row
        );
        $this->expectLogEntry(\Analog\Analog::INFO, 'All sessions closed from command line');
    }

    /**
     * Nothing is done unless confirmed
     */
    public function testNotConfirmed(): void
    {
        $tester = $this->getTester();
        $tester->setInputs(['no']);
        $tester->execute([]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Nothing has been changed.', $tester->getDisplay());
        $this->assertSame(0, (new Preferences($this->zdb))->pref_sessions_valid_from);
    }
}
