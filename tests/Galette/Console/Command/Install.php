<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command;

use Galette\Console\Command\Install as InstallCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Install command tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Install extends TestCase
{
    /**
     * Test errors are extracted from database installation report
     */
    public function testGetReportErrors(): void
    {
        $report = [
            [
                'message' => 'CREATE TABLE galette_ok',
                'res' => true
            ],
            [
                'message' => 'CREATE TABLE galette_ko',
                'res' => false,
                'debug' => 'Table already exists',
                'query' => 'CREATE TABLE galette_ko'
            ],
            //failing update script entry has no debug information
            [
                'message' => 'Unable to run 9.99 update script :(',
                'res' => false
            ]
        ];

        $this->assertSame(
            [
                '<error>❌ Table already exists (CREATE TABLE galette_ko)</error>',
                '<error>❌ Unable to run 9.99 update script :(</error>'
            ],
            InstallCommand::getReportErrors($report)
        );

        $this->assertSame([], InstallCommand::getReportErrors([]));
    }

    /**
     * Test unknown or missing database type is refused before installation
     */
    public function testRefusesUnknownDbType(): void
    {
        //command flags the installer context, which disables database translations lookups
        global $installer;
        $previous_installer = $installer;

        $command = new InstallCommand(GALETTE_ROOT);
        try {
            foreach (['oracle' => ['--dbtype' => 'oracle'], '' => []] as $type => $options) {
                $tester = new CommandTester($command);
                $tester->execute(
                    $options + ['--ignore-config' => true, '--password' => 'Str0ng!Passw0rd'],
                    ['interactive' => false]
                );

                $this->assertSame(Command::FAILURE, $tester->getStatusCode());
                $this->assertStringContainsString(
                    sprintf('Unknown database type "%1$s"', $type),
                    $tester->getDisplay()
                );
            }
        } finally {
            $installer = $previous_installer;
        }
    }

    /**
     * Test unknown theme is refused before installation
     */
    public function testRefusesUnknownTheme(): void
    {
        global $installer;
        $previous_installer = $installer;

        try {
            $tester = new CommandTester(new InstallCommand(GALETTE_ROOT));
            $tester->execute(
                ['--ignore-config' => true, '--theme' => 'default'],
                ['interactive' => false]
            );
            $this->assertSame(Command::FAILURE, $tester->getStatusCode());
            $this->assertStringContainsString('Unknown theme "default"', $tester->getDisplay());
        } finally {
            $installer = $previous_installer;
        }
    }
}
