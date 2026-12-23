<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Analog\Analog;
use Galette\Core\Db\Migrations\CoreMigrations;
use Galette\Core\Db\Migrations\Migrator;
use Galette\Core\Install;
use Galette\Migrations\Version202612231130;
use Galette\Migrations\Version202612231160;
use Galette\Tests\BaseGaletteTestCase;

/**
 * Migrations of Galette itself tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CoreMigrationsTest extends BaseGaletteTestCase
{
    //changing tables implicitly commits transactions on MySQL
    protected bool $db_transactions = false;

    private CoreMigrations $migrations;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->migrations = new CoreMigrations($this->zdb);
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        //also creates the table, if a test has dropped it
        $this->migrations->getMigrator()->markAsDone();
        $this->zdb->dbal->delete(PREFIX_DB . Migrator::TABLE, ['version' => $this->getUnknownVersion()]);
        parent::tearDown();
    }

    /**
     * A new instance has nothing to run
     */
    public function testUpToDate(): void
    {
        $this->assertSame([], $this->migrations->getMissing());
        $this->assertSame([], $this->migrations->getUnknown());
        $this->assertTrue($this->zdb->isUpToDate());
    }

    /**
     * A migration added without changing the database version is run
     */
    public function testMissing(): void
    {
        $this->zdb->dbal->delete(PREFIX_DB . Migrator::TABLE, ['version' => Version202612231130::class]);
        $this->assertSame([Version202612231130::class], $this->migrations->getMissing());
        $this->assertFalse($this->zdb->isUpToDate());
        $this->expectLogEntry(Analog::WARNING, 'Database has to be updated, missing: ' . Version202612231130::class);

        $install = $this->getInstall();
        $this->assertTrue($install->executeScripts($this->zdb));
        $this->assertSame(['Public mailings'], array_column($install->getDbInstallReport(), 'message'));
        $this->assertTrue($this->zdb->isUpToDate());
    }

    /**
     * The database comes from a newer version
     */
    public function testUnknown(): void
    {
        $this->zdb->dbal->insert(PREFIX_DB . Migrator::TABLE, ['version' => $this->getUnknownVersion()]);
        $this->assertSame([$this->getUnknownVersion()], $this->migrations->getUnknown());
        $this->assertFalse($this->zdb->isUpToDate());
        $this->expectLogEntry(Analog::ERROR, 'Database comes from a newer version of Galette');
    }

    /**
     * Development databases have been updated by a script: only what came next is run
     */
    public function testScripted(): void
    {
        $this->zdb->dbal->executeStatement('DROP TABLE ' . PREFIX_DB . Migrator::TABLE);
        $this->assertContains(Version202612231130::class, $this->migrations->getMissing());

        $install = $this->getInstall();
        $this->assertTrue($install->executeScripts($this->zdb));
        $this->assertSame(['Payment types of schedules'], array_column($install->getDbInstallReport(), 'message'));
        $this->assertTrue($this->zdb->isUpToDate());

        //former versions have everything to run
        $this->zdb->dbal->executeStatement('DROP TABLE ' . PREFIX_DB . Migrator::TABLE);
        $this->migrations->adoptScripted('1.300');
        $this->assertContains(Version202612231130::class, $this->migrations->getMissing());
        $this->assertContains(Version202612231160::class, $this->migrations->getMissing());
    }

    /**
     * Get an installer, updating the current database
     */
    private function getInstall(): Install
    {
        $install = new Install();
        $errors = [];
        $install->setMode(Install::UPDATE);
        $install->setDbType(TYPE_DB, $errors);
        $install->setTablesPrefix(PREFIX_DB);
        $install->setInstalledVersion((string)$install->getCurrentVersion($this->zdb));
        $this->assertSame([], $errors);
        return $install;
    }

    /**
     * Get a migration that does not exist
     */
    private function getUnknownVersion(): string
    {
        return CoreMigrations::CORE_NAMESPACE . '\Version999901010000';
    }
}
