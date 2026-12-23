<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Analog\Analog;
use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Migrations\CoreMigrations;
use Galette\Core\Db\Migrations\Migrator;
use Galette\Core\Install;
use Galette\Entity\PaymentType;
use Galette\Migrations\Version202612231130;
use Galette\Migrations\Version202612231160;
use Galette\Migrations\Version202612231170;
use Galette\Tests\BaseGaletteTestCase;
use Galette\Tests\MigrationHelper;

use function Safe\file_get_contents;
use function Safe\preg_match_all;
use function Safe\preg_replace;
use function Safe\scandir;

/**
 * Migrations of Galette itself tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CoreMigrationsTest extends BaseGaletteTestCase
{
    use MigrationHelper;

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
     * A database from a newer version is left as it is
     */
    public function testNewerIsNotUpdated(): void
    {
        $install = $this->getInstall();
        $this->assertFalse($install->isFromNewerVersion($this->zdb));

        $this->zdb->dbal->insert(PREFIX_DB . Migrator::TABLE, ['version' => $this->getUnknownVersion()]);
        $this->zdb->dbal->delete(PREFIX_DB . Migrator::TABLE, ['version' => Version202612231130::class]);
        $this->assertTrue($install->isFromNewerVersion($this->zdb));
        $this->assertFalse($install->executeScripts($this->zdb));
        $this->assertSame(
            [['message' => Install::getNewerVersionMessage(), 'res' => false]],
            $install->getDbInstallReport()
        );
        $this->assertSame([Version202612231130::class], $this->migrations->getMissing());
        $this->expectLogEntry(Analog::ERROR, 'Database comes from a newer version of Galette');
        $this->migrations->markAsNew();

        //no migration tells it, but the version does
        try {
            $install->updateDbVersion($this->zdb, '9.000');
            $this->assertFalse($install->executeScripts($this->zdb));
            $this->assertSame('9.000', $this->zdb->getDbVersion());
        } finally {
            $install->updateDbVersion($this->zdb, GALETTE_DB_VERSION);
        }
        $this->expectLogEntry(Analog::ERROR, 'Database comes from a newer version of Galette');
    }

    /**
     * A new instance forgets migrations of the former one, those of plugins aside
     */
    public function testNewInstance(): void
    {
        $plugin = 'GalettePlugin\Migrations\Version202601010000';
        foreach ([$this->getUnknownVersion(), $plugin] as $version) {
            $this->zdb->dbal->insert(PREFIX_DB . Migrator::TABLE, ['version' => $version]);
        }

        $this->migrations->markAsNew();
        $this->assertSame([], $this->migrations->getUnknown());
        $this->assertTrue($this->zdb->isUpToDate());
        $this->assertSame(1, $this->zdb->dbal->delete(PREFIX_DB . Migrator::TABLE, ['version' => $plugin]));
    }

    /**
     * Schedules get the same table as new instances, whatever former updates left
     */
    public function testSchedules(): void
    {
        if ($this->zdb->isPostgres()) {
            $this->markTestSkipped('Foreign key is only changed on MySQL');
        }
        $table = PREFIX_DB . 'payments_schedules';
        $expected = [
            'CONSTRAINT FOREIGN KEY (`id_cotis`) REFERENCES `' . PREFIX_DB . 'cotisations` (`id_cotis`) ON DELETE CASCADE ON UPDATE CASCADE',
            'CONSTRAINT FOREIGN KEY (`id_paymenttype`) REFERENCES `' . PREFIX_DB . 'paymenttypes` (`type_id`) ON UPDATE CASCADE',
            'ENGINE=InnoDB',
            'KEY `id_cotis` (`id_cotis`)',
            'KEY `id_paymenttype` (`id_paymenttype`)',
            'PRIMARY KEY (`id_schedule`)'
        ];

        //as 1.3 had it: MySQL named the index
        $this->dropSchedulesKeys();
        $this->zdb->dbal->executeStatement(
            'ALTER TABLE ' . $table . ' ADD FOREIGN KEY (id_cotis) REFERENCES ' . PREFIX_DB . 'cotisations (id_cotis)'
            . ' ON DELETE CASCADE ON UPDATE CASCADE, ADD FOREIGN KEY (id_paymenttype) REFERENCES ' . PREFIX_DB
            . 'paymenttypes (type_id) ON DELETE CASCADE ON UPDATE CASCADE'
        );
        $this->assertSame([], $this->migrate(Version202612231160::class)->getEntries());
        $this->assertSame($expected, $this->getDefinition($table));

        //an engine without foreign keys, a schedule without its contribution, and another without its payment type
        $this->dropSchedulesKeys();
        $this->zdb->dbal->executeStatement('ALTER TABLE ' . $table . ' ENGINE=MyISAM');
        $schedule = ['creation_date' => '2026-12-23', 'scheduled_date' => '2026-12-23', 'amount' => 10];
        $this->zdb->dbal->insert($table, ['id_cotis' => 999999, 'id_paymenttype' => PaymentType::CASH] + $schedule);
        $contribution = $this->addContribution();
        try {
            $this->zdb->dbal->insert($table, ['id_cotis' => $contribution, 'id_paymenttype' => 999999] + $schedule);
            $this->assertSame(
                [
                    'Table ' . $table . ' has been converted to InnoDB/utf8mb4.',
                    '1 orphaned rows (unknown id_cotis) have been removed from ' . $table . '.',
                    '1 scheduled payments had an unknown payment type, it has been replaced with "Other".'
                ],
                array_column($this->migrate(Version202612231160::class)->getEntries(), 'message')
            );
            $this->expectLogEntry(Analog::WARNING, 'Scheduled payment removed, its contribution does not exist');
            $this->expectLogEntry(Analog::WARNING, 'Payment type of a scheduled payment does not exist');
            $this->assertSame($expected, $this->getDefinition($table));
            $this->assertSame(
                [$contribution => PaymentType::OTHER],
                array_map(intval(...), $this->zdb->dbal->fetchAllKeyValue('SELECT id_cotis, id_paymenttype FROM ' . $table))
            );
        } finally {
            $this->removeContribution($contribution);
        }
    }

    /**
     * Add a contribution, and its member
     */
    private function addContribution(): int
    {
        $this->zdb->dbal->insert(PREFIX_DB . 'adherents', [
            'id_statut' => (int)$this->zdb->dbal->fetchOne('SELECT MIN(id_statut) FROM ' . PREFIX_DB . 'statuts'),
            'nom_adh' => 'Schedules',
            'sexe_adh' => 0,
            'adresse_adh' => '',
            'login_adh' => 'migration-schedules',
            'mdp_adh' => 'none',
            'date_crea_adh' => '2026-12-23',
            'date_modif_adh' => '2026-12-23'
        ]);
        $this->zdb->dbal->insert(PREFIX_DB . 'cotisations', [
            'id_adh' => (int)$this->zdb->dbal->lastInsertId(),
            'id_type_cotis' => (int)$this->zdb->dbal->fetchOne('SELECT MIN(id_type_cotis) FROM ' . PREFIX_DB . 'types_cotisation'),
            'montant_cotis' => 10,
            'type_paiement_cotis' => PaymentType::SCHEDULED,
            'date_enreg' => '2026-12-23',
            'date_debut_cotis' => '2026-12-23',
            'date_fin_cotis' => '2027-12-22'
        ]);
        return (int)$this->zdb->dbal->lastInsertId();
    }

    /**
     * Remove a contribution, its member and its schedules
     *
     * @param int $id Contribution identifier
     */
    private function removeContribution(int $id): void
    {
        $this->zdb->dbal->delete(PREFIX_DB . 'payments_schedules', ['id_cotis' => $id]);
        $this->zdb->dbal->delete(PREFIX_DB . 'cotisations', ['id_cotis' => $id]);
        $this->zdb->dbal->delete(PREFIX_DB . 'adherents', ['login_adh' => 'migration-schedules']);
    }

    /**
     * PDF models are linked to their parent, whatever MySQL ignored
     */
    public function testPdfModels(): void
    {
        $table = PREFIX_DB . 'pdfmodels';
        $rules = 'SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = '
            . ($this->zdb->isPostgres() ? 'current_schema()' : 'DATABASE()') . ' AND constraint_name = ?';
        $name = $this->zdb->isPostgres()
            ? $table . '_model_parent_fkey'
            : (string)$this->zdb->dbal->fetchOne(
                'SELECT constraint_name FROM information_schema.key_column_usage WHERE table_schema = DATABASE()'
                . ' AND table_name = ? AND referenced_table_name IS NOT NULL',
                [$table]
            );
        $this->assertNotSame('', $name);
        $before = (int)$this->zdb->dbal->fetchOne($rules, [$name]);
        $this->assertGreaterThan(0, $before);

        $this->zdb->dbal->executeStatement(
            'ALTER TABLE ' . $table . ($this->zdb->isPostgres() ? ' DROP CONSTRAINT ' . $name : ' DROP FOREIGN KEY `' . $name . '`')
        );
        $model = ['model_name' => 'Test', 'model_type' => 1];
        try {
            foreach ([[9998, null], [9999, 9998], [10000, 12345]] as [$id, $parent]) {
                $this->zdb->dbal->insert($table, ['model_id' => $id, 'model_parent' => $parent] + $model);
            }

            $this->migrate(Version202612231170::class);
            $this->assertSame($before, (int)$this->zdb->dbal->fetchOne($rules, [$name]));
            $this->assertSame(
                [9998 => null, 9999 => 9998, 10000 => null],
                array_map(
                    static fn(mixed $parent): ?int => $parent === null ? null : (int)$parent,
                    $this->zdb->dbal->fetchAllKeyValue(
                        'SELECT model_id, model_parent FROM ' . $table . ' WHERE model_id >= 9998 ORDER BY model_id'
                    )
                )
            );
            //nothing more to do
            $this->migrate(Version202612231170::class);
            $this->assertSame($before, (int)$this->zdb->dbal->fetchOne($rules, [$name]));
        } finally {
            foreach ([10000, 9999, 9998] as $id) {
                $this->zdb->dbal->delete($table, ['model_id' => $id]);
            }
        }
    }

    /**
     * Drop foreign keys of schedules, and their indexes
     */
    private function dropSchedulesKeys(): void
    {
        $table = PREFIX_DB . 'payments_schedules';
        $keys = $this->zdb->dbal->fetchFirstColumn(
            'SELECT constraint_name FROM information_schema.key_column_usage'
            . ' WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL AND table_name = ?',
            [$table]
        );
        foreach ($keys as $key) {
            $this->zdb->dbal->executeStatement('ALTER TABLE ' . $table . ' DROP FOREIGN KEY `' . $key . '`');
        }
        $indexes = $this->zdb->dbal->fetchFirstColumn(
            "SELECT DISTINCT index_name FROM information_schema.statistics"
            . " WHERE table_schema = DATABASE() AND index_name <> 'PRIMARY' AND table_name = ?",
            [$table]
        );
        foreach ($indexes as $index) {
            $this->zdb->dbal->executeStatement('ALTER TABLE ' . $table . ' DROP INDEX `' . $index . '`');
        }
    }

    /**
     * Get keys and engine of a table; names of foreign keys depend on the server and its version
     *
     * @param string $table Table name
     *
     * @return list<string>
     */
    private function getDefinition(string $table): array
    {
        $row = $this->zdb->dbal->fetchNumeric('SHOW CREATE TABLE ' . $table);
        $this->assertNotFalse($row);
        //restricting is the default, that some servers do not tell
        $definition = preg_replace(['/CONSTRAINT `[^`]+`/', '/ ON DELETE RESTRICT/'], ['CONSTRAINT', ''], (string)$row[1]);
        preg_match_all('/(?:CONSTRAINT|PRIMARY KEY|(?<=  )KEY) .+?(?=,?$)|ENGINE=\w+/m', $definition, $matches);
        $lines = $matches[0];
        sort($lines);
        return $lines;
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
        $this->assertSame(['Payment types of schedules', 'Password settings', 'Parents of PDF models'], array_column($install->getDbInstallReport(), 'message'));
        $this->assertTrue($this->zdb->isUpToDate());

        //former versions have everything to run
        $this->zdb->dbal->executeStatement('DROP TABLE ' . PREFIX_DB . Migrator::TABLE);
        try {
            $this->migrations->prepare('1.300');
            $this->assertContains(Version202612231130::class, $this->migrations->getMissing());
            $this->assertContains(Version202612231160::class, $this->migrations->getMissing());
        } finally {
            $install->updateDbVersion($this->zdb, GALETTE_DB_VERSION);
        }
    }

    /**
     * A restored backup leaves the table of migrations, that does not match the database anymore
     */
    public function testRestoredBackup(): void
    {
        $plugin = 'GalettePlugin\Migrations\Version202601010000';
        foreach ([$this->getUnknownVersion(), $plugin] as $version) {
            $this->zdb->dbal->insert(PREFIX_DB . Migrator::TABLE, ['version' => $version]);
        }
        $install = $this->getInstall();
        $webhooks = PREFIX_DB . 'webhooks';
        $webhook = [
            'name' => 'Restored',
            'url' => 'https://example.com/',
            'secret' => 'secret',
            'events' => '[]',
            'creation_date' => '2026-12-23 00:00:00',
            'modification_date' => '2026-12-23 00:00:00'
        ];
        try {
            $this->zdb->dbal->insert($webhooks, $webhook);
            $install->updateDbVersion($this->zdb, '1.300');
            $this->assertFalse($this->zdb->isUpToDate());
            $this->expectLogEntry(Analog::WARNING, 'Database version 1.300 does not match');
            //the version tells, not migrations of the former database
            $this->assertFalse($install->isFromNewerVersion($this->zdb));

            $this->migrations->prepare('1.300');
            $this->assertCount(20, $this->migrations->getMissing());
            $this->assertSame([], $this->migrations->getUnknown());
            $this->assertSame(CoreMigrations::STARTED_VERSION, $this->zdb->getDbVersion());

            //no token nor webhook of the former database is left
            foreach (CoreMigrations::ADDED_TABLES as $added) {
                $this->assertFalse($this->zdb->tableExists($added), $added);
            }
            $this->createAddedTables();
            $this->assertSame(0, (int)$this->zdb->dbal->fetchOne('SELECT COUNT(*) FROM ' . $webhooks));

            //an interrupted update goes on
            $this->zdb->dbal->insert($webhooks, $webhook);
            $this->migrations->getMigrator()->markAsDone(Version202612231130::class);
            $missing = $this->migrations->getMissing();
            $this->migrations->prepare($this->zdb->getDbVersion());
            $this->assertSame($missing, $this->migrations->getMissing());
            $this->assertSame(1, $this->zdb->dbal->delete($webhooks, ['secret' => 'secret']));
            $this->assertSame('1.300', $install->getCurrentVersion($this->zdb));
            $this->assertSame(1, $this->zdb->dbal->delete(PREFIX_DB . Migrator::TABLE, ['version' => $plugin]));
        } finally {
            $this->createAddedTables();
            $install->updateDbVersion($this->zdb, GALETTE_DB_VERSION);
        }
    }

    /**
     * All tables that migrations create are known, none would survive a restored backup
     */
    public function testAddedTables(): void
    {
        $created = [];
        foreach (scandir(CoreMigrations::PATH) as $file) {
            if (str_ends_with($file, '.php')) {
                preg_match_all('/->createTable\(\s*(?:table: )?\'(\w+)\'/', file_get_contents(CoreMigrations::PATH . '/' . $file), $matches);
                $created = array_merge($created, $matches[1]);
            }
        }
        $this->assertEqualsCanonicalizing(CoreMigrations::ADDED_TABLES, $created);
    }

    /**
     * Create again the tables that have been dropped
     */
    private function createAddedTables(): void
    {
        foreach ([1030, 1040, 1050, 1070, 1120] as $number) {
            /** @var class-string<AbstractMigration> $migration */
            $migration = CoreMigrations::CORE_NAMESPACE . '\Version20261223' . $number;
            $this->migrate($migration);
        }
    }

    /**
     * Trying again starts from the database as it is, not as it was left
     */
    public function testRestoredBeforeRetry(): void
    {
        $install = new class extends Install {
            /** @var ?list<string> Versions of scripts to run */
            public ?array $listed = null;

            /**
             * List scripts, and stop there
             *
             * @param ?string $path Path to scripts
             */
            public function getScripts(?string $path = null): array
            {
                $this->listed = array_map(strval(...), array_keys(parent::getScripts($path)));
                return $this->listed === [] ? [] : throw new \RuntimeException('Not to be run');
            }
        };
        $this->initInstall($install);
        $this->assertTrue($install->executeScripts($this->zdb));
        $this->assertSame([], $install->listed);
        $this->assertTrue($install->executeScripts($this->zdb));
        $this->assertSame([], $install->listed);

        try {
            $install->updateDbVersion($this->zdb, '1.200');
            $install->executeScripts($this->zdb);
            $this->fail('Scripts must be run again');
        } catch (\RuntimeException $e) {
            $this->assertSame('Not to be run', $e->getMessage());
        } finally {
            $install->updateDbVersion($this->zdb, GALETTE_DB_VERSION);
        }
        $this->assertSame(['1.201', '1.21', '1.30'], $install->listed);
    }

    /**
     * Get an installer, updating the current database
     */
    private function getInstall(): Install
    {
        $install = new Install();
        $this->initInstall($install);
        return $install;
    }

    /**
     * Set up an installer to update the current database
     *
     * @param Install $install Installer
     */
    private function initInstall(Install $install): void
    {
        $errors = [];
        $install->setMode(Install::UPDATE);
        $install->setDbType(TYPE_DB, $errors);
        $install->setTablesPrefix(PREFIX_DB);
        $install->setInstalledVersion((string)$install->getCurrentVersion($this->zdb));
        $this->assertSame([], $errors);
    }

    /**
     * Get a migration that does not exist
     */
    private function getUnknownVersion(): string
    {
        return CoreMigrations::CORE_NAMESPACE . '\Version999901010000';
    }
}
