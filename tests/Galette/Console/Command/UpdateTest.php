<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command;

use Analog\Analog;
use Galette\Console\Command\Update as UpdateCommand;
use Galette\Core\Db;
use Galette\Core\Db\Migrations\CoreMigrations;
use Galette\Core\Db\Migrations\Migrator;
use Galette\Core\I18n;
use Galette\Core\Install;
use Galette\Core\Login;
use Galette\Migrations\Version202612281030;
use Galette\Tests\BaseGaletteTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Update command tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UpdateTest extends BaseGaletteTestCase
{
    //changing tables implicitly commits transactions on MySQL
    protected bool $db_transactions = false;

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        (new CoreMigrations($this->zdb))->markAsNew();
        (new Install())->updateDbVersion($this->zdb, GALETTE_DB_VERSION);
        parent::tearDown();
    }

    /**
     * Run the command
     *
     * @param array<string, string|bool> $options     Options
     * @param ?list<string>              $inputs      Answers, null when not interactive
     * @param bool                       $initializes Whether data can be initialized
     */
    private function runUpdate(array $options = [], ?array $inputs = null, bool $initializes = true): CommandTester
    {
        $install = new class extends Install {
            public bool $initializes = true;

            /**
             * What the installer really does requires its own context
             *
             * @param I18n  $i18n  I18n
             * @param Db    $zdb   Database instance
             * @param Login $login Logged in instance
             */
            public function initObjects(I18n $i18n, Db $zdb, Login $login): bool
            {
                $this->proceedReport('Initialization', $this->initializes ? true : new \RuntimeException('Not this time'));
                return $this->initializes;
            }
        };
        $install->initializes = $initializes;

        $command = new class (GALETTE_ROOT, $this->container, $install) extends UpdateCommand {
            /**
             * Constructor
             *
             * @param string                            $basepath  Base path
             * @param \Psr\Container\ContainerInterface $container Container
             * @param Install                           $installer Installer
             */
            public function __construct(
                string $basepath,
                \Psr\Container\ContainerInterface $container,
                private readonly Install $installer
            ) {
                parent::__construct($basepath, $container);
            }

            /**
             * Get what connects to the database
             */
            protected function getInstaller(): Install
            {
                return $this->installer;
            }
        };
        $command->setName('update');

        $tester = new CommandTester($command);
        if ($inputs !== null) {
            $tester->setInputs($inputs);
        }
        $tester->execute($options, ['interactive' => $inputs !== null]);
        return $tester;
    }

    /**
     * Get displayed text, whatever its layout
     *
     * @param CommandTester $tester Command tester
     */
    private function getDisplay(CommandTester $tester): string
    {
        return \Safe\preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    /**
     * Forget a migration, that can be run again
     */
    private function forgetMigration(): void
    {
        $this->zdb->dbal->delete(PREFIX_DB . Migrator::TABLE, ['version' => Version202612281030::class]);
    }

    /**
     * Have the version in database be an old one, that has no migrations
     *
     * @param string $version Version
     */
    private function setFormerVersion(string $version): void
    {
        $this->zdb->dbal->executeStatement('DROP TABLE ' . PREFIX_DB . Migrator::TABLE);
        (new Install())->updateDbVersion($this->zdb, $version);
    }

    /**
     * Nothing to do is a success
     */
    public function testUpToDate(): void
    {
        $tester = $this->runUpdate();
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Everything is up to date.', $tester->getDisplay());
    }

    /**
     * Dry run tells everything, and changes nothing
     */
    public function testDryRun(): void
    {
        $this->setFormerVersion('1.200');
        $tables = $this->zdb->getTables();
        $enable_file = (new Install())->getEnableInstallFilePath();
        \Safe\file_put_contents($enable_file, 'a code that is long enough');

        try {
            $tester = $this->runUpdate(['--dry-run' => true]);
            $this->assertFileExists($enable_file);
        } finally {
            \Safe\unlink($enable_file);
        }
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $display = $this->getDisplay($tester);
        $this->assertStringContainsString('1.2.x -> ' . ltrim(GALETTE_VERSION, 'v'), $display);
        $this->assertStringContainsString('Script 1.30', $display);
        $this->assertStringContainsString('Nothing has been changed.', $display);

        $this->assertSame($tables, $this->zdb->getTables());
        $this->assertSame('1.200', $this->zdb->getDbVersion());
        $this->expectLogEntry(Analog::WARNING, 'Database version 1.200 does not match');
    }

    /**
     * Nothing is done unless confirmed
     */
    public function testNotConfirmed(): void
    {
        $this->forgetMigration();
        foreach (['no', ''] as $answer) {
            $tester = $this->runUpdate(inputs: [$answer]);
            $this->assertSame(Command::FAILURE, $tester->getStatusCode());
            $this->assertStringContainsString('Aborted.', $tester->getDisplay());
        }
        $this->assertCount(1, (new CoreMigrations($this->zdb))->getMissing());
        $this->expectLogEntry(Analog::WARNING, 'Database has to be updated');
    }

    /**
     * A failure is told by the exit code, and can be tried again
     */
    public function testFailureThenUpdate(): void
    {
        $this->forgetMigration();
        $tester = $this->runUpdate(initializes: false);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Not this time', $tester->getDisplay());
        $this->assertStringContainsString('Galette has not been updated', $tester->getDisplay());
        $this->expectLogEntry(Analog::WARNING, 'Database has to be updated');

        //no more migrations to run, but data still have to be initialized
        $this->assertSame([], (new CoreMigrations($this->zdb))->getMissing());
        $tester = $this->runUpdate(['--dry-run' => true]);
        $this->assertStringContainsString('Data initialization', $tester->getDisplay());
        $this->expectLogEntry(Analog::WARNING, 'data have not been initialized');

        $enable_file = (new Install())->getEnableInstallFilePath();
        \Safe\file_put_contents($enable_file, 'a code that is long enough');
        $tester = $this->runUpdate(inputs: ['yes']);
        $this->assertStringContainsString('Galette has been updated.', $tester->getDisplay());
        $this->assertFileDoesNotExist($enable_file);
        $this->expectLogEntry(Analog::WARNING, 'data have not been initialized');
        $this->assertTrue($this->zdb->isUpToDate());
    }

    /**
     * A database that does not store its version is too old
     */
    public function testUnknownVersion(): void
    {
        $this->setFormerVersion('0.630');
        $tester = $this->runUpdate();
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('No version of Galette has been found in the database', $this->getDisplay($tester));
    }

    /**
     * A version that is known cannot be replaced
     */
    public function testKnownVersion(): void
    {
        $tester = $this->runUpdate(['--from' => '0.62']);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('--from cannot be used', $this->getDisplay($tester));
    }

    /**
     * A database from a newer version is refused
     */
    public function testRefused(): void
    {
        (new Install())->updateDbVersion($this->zdb, '9.000');
        $tester = $this->runUpdate();
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('comes from a newer version of Galette', $this->getDisplay($tester));
        $this->expectLogEntry(Analog::WARNING, 'Database version 9.000 does not match');
    }
}
