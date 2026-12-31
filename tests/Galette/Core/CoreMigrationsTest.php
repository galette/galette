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
use Galette\Entity\Adherent;
use Galette\Entity\PaymentType;
use Galette\Migrations\Version202612281030;
use Galette\Migrations\Version202612281060;
use Galette\Migrations\Version202612291000;
use Galette\Tests\BaseGaletteTestCase;
use Galette\Tests\MigrationHelper;

use function Safe\preg_match_all;
use function Safe\preg_replace;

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
        $this->zdb->dbal->delete(PREFIX_DB . Migrator::TABLE, ['version' => Version202612281030::class]);
        $this->assertSame([Version202612281030::class], $this->migrations->getMissing());
        $this->assertFalse($this->zdb->isUpToDate());
        $this->expectLogEntry(Analog::WARNING, 'Database has to be updated, missing: ' . Version202612281030::class);

        $install = $this->getInstall();
        $this->assertTrue($install->executeScripts($this->zdb));
        $this->assertSame(['API and webhooks'], array_column($install->getDbInstallReport(), 'message'));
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
        $this->assertNull($install->getRefusal($this->zdb));

        $this->zdb->dbal->insert(PREFIX_DB . Migrator::TABLE, ['version' => $this->getUnknownVersion()]);
        $this->zdb->dbal->delete(PREFIX_DB . Migrator::TABLE, ['version' => Version202612281030::class]);
        $refusal = $install->getRefusal($this->zdb);
        $this->assertStringContainsString('comes from a newer version of Galette', (string)$refusal);
        $this->assertFalse($install->executeScripts($this->zdb));
        $this->assertSame(
            [['message' => $refusal, 'res' => false]],
            $install->getDbInstallReport()
        );
        $this->assertSame([Version202612281030::class], $this->migrations->getMissing());
        $this->expectLogEntry(Analog::ERROR, 'Database is not updated: The database comes from a newer');
        $this->migrations->markAsNew();

        //no migration tells it, but the version does
        try {
            $install->updateDbVersion($this->zdb, '9.000');
            $this->assertFalse($install->executeScripts($this->zdb));
            $this->assertSame('9.000', $this->zdb->getDbVersion());
        } finally {
            $install->updateDbVersion($this->zdb, GALETTE_DB_VERSION);
        }
        $this->expectLogEntry(Analog::ERROR, 'Database is not updated: The database comes from a newer');
    }

    /**
     * Versions that did not store theirs are too old to be updated: the database is left as it is
     */
    public function testTooOldIsNotUpdated(): void
    {
        $install = $this->getInstall();
        $table = PREFIX_DB . 'database';
        $this->zdb->dbal->executeStatement('ALTER TABLE ' . $table . ' RENAME TO ' . PREFIX_DB . 'renamed');
        try {
            $refusal = (string)$install->getRefusal($this->zdb);
            $this->assertStringContainsString('older than ' . Install::OLDEST_VERSION, $refusal);
            $this->assertStringContainsString('"' . PREFIX_DB . '"', $refusal);
            $this->assertFalse($install->executeScripts($this->zdb));
            $this->assertSame([['message' => $refusal, 'res' => false]], $install->getDbInstallReport());
        } finally {
            $this->zdb->dbal->executeStatement('ALTER TABLE ' . PREFIX_DB . 'renamed RENAME TO ' . $table);
        }
        $this->expectLogEntry(Analog::ERROR, 'Database is not updated: No version of Galette has been found');

        $install->updateDbVersion($this->zdb, '0.700');
        try {
            $this->zdb->dbal->executeStatement('DROP TABLE ' . PREFIX_DB . Migrator::TABLE);
            $this->assertNull($install->getRefusal($this->zdb));
        } finally {
            $install->updateDbVersion($this->zdb, GALETTE_DB_VERSION);
        }
    }

    /**
     * A version that cannot be read is not guessed: the database is left as it is
     */
    public function testUnreadableVersionIsNotUpdated(): void
    {
        $install = $this->getInstall();
        $zdb = $this->getMockBuilder(\Galette\Core\Db::class)
            ->onlyMethods(['getDbVersion'])
            ->getMock();
        $zdb->expects($this->atLeastOnce())->method('getDbVersion')->willThrowException(new \LogicException('Cannot check database version'));

        $refusal = (string)$install->getRefusal($zdb);
        $this->assertStringContainsString('cannot be read', $refusal);
        $this->assertFalse($install->executeScripts($zdb));
        $this->assertSame([['message' => $refusal, 'res' => false]], $install->getDbInstallReport());
        $this->expectLogEntry(Analog::ERROR, 'Database is not updated: The version of the database cannot be read');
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
        $this->assertSame([], $this->migrate(Version202612281060::class)->getEntries());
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
                array_column($this->migrate(Version202612281060::class)->getEntries(), 'message')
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

            $this->migrate(Version202612281060::class, 'linkPdfModels');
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
            $this->migrate(Version202612281060::class, 'linkPdfModels');
            $this->assertSame($before, (int)$this->zdb->dbal->fetchOne($rules, [$name]));
        } finally {
            foreach ([10000, 9999, 9998] as $id) {
                $this->zdb->dbal->delete($table, ['model_id' => $id]);
            }
        }
    }

    /**
     * The parent of a member becomes the first of its parents
     */
    public function testMembersParents(): void
    {
        $members = PREFIX_DB . Adherent::TABLE;
        $links = PREFIX_DB . Adherent::PARENTS_TABLE;
        $has_column = fn(): bool => (int)$this->zdb->dbal->fetchOne(
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = '
            . ($this->zdb->isPostgres() ? 'current_schema()' : 'DATABASE()') . ' AND table_name = ? AND column_name = ?',
            [$members, 'parent_id']
        ) === 1;
        $get_links = fn(): array => array_map(
            static fn(array $link): array => array_map(intval(...), $link),
            $this->zdb->dbal->fetchAllNumeric(
                'SELECT id_adh, id_parent FROM ' . $links . ' WHERE id_adh >= 99990 ORDER BY id_adh, id_parent'
            )
        );
        $this->assertFalse($has_column());

        //as it was: same type as the identifier it refers to
        $this->zdb->dbal->executeStatement(
            'ALTER TABLE ' . $members . ' ADD parent_id ' . ($this->zdb->isPostgres() ? 'INT' : 'INT UNSIGNED') . ' DEFAULT NULL'
        );
        $this->zdb->dbal->executeStatement(
            'ALTER TABLE ' . $members . ' ADD CONSTRAINT ' . $members . '_parent_test FOREIGN KEY (parent_id)'
            . ' REFERENCES ' . $members . ' (id_adh)'
        );
        try {
            //a parent, its child, a member attached to that child, another one to itself, and a second child
            $parents = [99990 => null, 99991 => 99990, 99992 => 99991, 99993 => 99993, 99994 => 99990];
            foreach (array_keys($parents) as $id) {
                $this->zdb->dbal->insert(
                    $members,
                    [
                        Adherent::PK => $id,
                        'id_statut' => 9,
                        'nom_adh' => 'Migrated',
                        'login_adh' => 'migrated.' . $id,
                        'sexe_adh' => 0,
                        'adresse_adh' => '',
                        'date_crea_adh' => '2026-12-29',
                        'date_modif_adh' => '2026-12-29'
                    ]
                );
            }
            foreach (array_filter($parents) as $id => $parent) {
                $this->zdb->dbal->update($members, ['parent_id' => $parent], [Adherent::PK => $id]);
            }
            //an interrupted migration has left a link
            $this->zdb->dbal->insert(
                $links,
                [Adherent::PK => 99994, 'id_parent' => 99990, 'creation_date' => '2026-12-29 00:00:00']
            );

            $this->migrate(Version202612291000::class);
            $this->assertFalse($has_column());
            $expected = [[99991, 99990], [99992, 99991], [99994, 99990]];
            $this->assertSame($expected, $get_links());
            //parents could change their children, they still can
            $this->assertSame(
                3,
                (int)$this->zdb->dbal->fetchOne(
                    'SELECT COUNT(*) FROM ' . $links . ' WHERE id_adh >= 99990 AND can_edit = '
                    . $this->zdb->dbal->getDatabasePlatform()->convertBooleans(item: true)
                )
            );

            //nothing more to do
            $this->migrate(Version202612291000::class);
            $this->assertSame($expected, $get_links());

            //links follow members
            $this->zdb->dbal->delete($members, [Adherent::PK => 99990]);
            $this->assertSame([[99992, 99991]], $get_links());
        } finally {
            $this->migrate(Version202612291000::class, 'dropColumn', 'adherents', 'parent_id');
            $this->zdb->dbal->executeStatement('DELETE FROM ' . $members . ' WHERE ' . Adherent::PK . ' >= 99990');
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
     * Versions without migrations have everything to run
     */
    public function testFormerVersion(): void
    {
        $this->zdb->dbal->executeStatement('DROP TABLE ' . PREFIX_DB . Migrator::TABLE);
        try {
            $this->migrations->prepare('1.300');
            $this->assertCount(9, $this->migrations->getMissing());
            $this->assertSame(CoreMigrations::STARTED_VERSION, $this->zdb->getDbVersion());
        } finally {
            $this->getInstall()->updateDbVersion($this->zdb, GALETTE_DB_VERSION);
        }
    }

    /**
     * A backup restored over a more recent database leaves tables: it is left as it is
     */
    public function testRestoredBackup(): void
    {
        $install = $this->getInstall();
        $done = 'SELECT COUNT(*) FROM ' . PREFIX_DB . Migrator::TABLE;
        $recorded = $this->zdb->dbal->fetchOne($done);
        try {
            $install->updateDbVersion($this->zdb, '1.300');
            $install->setInstalledVersion('1.300');
            $refusal = (string)$install->getRefusal($this->zdb);
            $this->assertStringContainsString('A backup has been restored over a more recent database', $refusal);
            $this->assertStringContainsString('"' . PREFIX_DB . '"', $refusal);

            $this->assertFalse($install->executeScripts($this->zdb));
            $this->assertSame([['message' => $refusal, 'res' => false]], $install->getDbInstallReport());
            $this->assertSame('1.300', $this->zdb->getDbVersion());
            $this->assertSame($recorded, $this->zdb->dbal->fetchOne($done));
            $this->expectLogEntry(Analog::ERROR, 'Database is not updated: A backup has been restored');

            //an interrupted update also has the table, but can be started again
            $install->updateDbVersion($this->zdb, CoreMigrations::STARTED_VERSION);
            $this->assertNull($install->getRefusal($this->zdb));
            $this->assertSame('1.300', $install->getCurrentVersion($this->zdb));
        } finally {
            $install->updateDbVersion($this->zdb, GALETTE_DB_VERSION);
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
