<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Analog\Analog;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Galette\Core\Db\Migrations\Migrator;
use Galette\Core\Db\Schema\TableBuilder;
use Galette\Tests\BaseGaletteTestCase;
use Galette\Tests\Migrations\Version202601010000;
use Galette\Tests\Migrations\Version202601020000;
use Galette\Tests\Migrations\Version202601030000;
use Galette\Updater\AbstractUpdater;

/**
 * Migrations tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MigratorTest extends BaseGaletteTestCase
{
    private const array TABLES = ['migrtest_children', 'migrtest_parents', 'migrtest_dropped', Migrator::TABLE];
    /** A table of another application, with a type Doctrine does not know */
    private const string OTHER_TABLE = 'migrtest_not_galette';

    //changing tables implicitly commits transactions on MySQL
    protected bool $db_transactions = false;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->dropTables();
        $this->zdb->dbal->executeStatement('CREATE TABLE ' . self::OTHER_TABLE . ' (place point)');
        $this->zdb->dbal->executeStatement('CREATE TABLE ' . PREFIX_DB . 'migrtest_dropped (id integer)');
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        if (class_exists(Version202601020000::class, autoload: false)) {
            Version202601020000::$fail = false;
        }
        $this->dropTables();
        parent::tearDown();
    }

    /**
     * Migrations run once
     */
    public function testRun(): void
    {
        $migrator = $this->getMigrator();
        $this->assertSame(
            [
                Version202601010000::class => 'Create tables',
                Version202601020000::class => 'Change tables',
                Version202601030000::class => 'Drop a table'
            ],
            $migrator->getPending()
        );
        $this->assertNotContains(PREFIX_DB . Migrator::TABLE, $this->zdb->getTables(PREFIX_DB . Migrator::TABLE));

        $this->assertTrue($migrator->run(), print_r($migrator->getReport(), return: true));
        $this->assertSame(
            [
                ['message' => 'Create tables', 'res' => true, 'type' => AbstractUpdater::REPORT_SUCCESS],
                ['message' => 'Something to check', 'res' => true, 'type' => AbstractUpdater::REPORT_WARNING],
                ['message' => 'Change tables', 'res' => true, 'type' => AbstractUpdater::REPORT_SUCCESS],
                ['message' => 'Drop a table', 'res' => true, 'type' => AbstractUpdater::REPORT_SUCCESS]
            ],
            $migrator->getReport()
        );
        $this->assertMigrated();

        $migrator = $this->getMigrator();
        $this->assertSame([], $migrator->getPending());
        $this->assertTrue($migrator->run());
        $this->assertSame([], $migrator->getReport());
    }

    /**
     * An interrupted update can be run again
     */
    public function testInterrupted(): void
    {
        $migrator = $this->getMigrator();
        $migrator->getPending();
        Version202601020000::$fail = true;

        $this->assertFalse($migrator->run());
        $this->expectLogEntry(Analog::ERROR, 'Unable to run migration ' . Version202601020000::class);
        $report = $migrator->getReport();
        $this->assertSame(
            ['message' => 'Change tables', 'res' => false, 'type' => AbstractUpdater::REPORT_ERROR, 'debug' => 'Interrupted'],
            end($report)
        );
        $this->assertSame(0, $this->zdb->dbal->getTransactionNestingLevel());
        $this->assertSame(
            [Version202601020000::class, Version202601030000::class],
            array_keys($this->getMigrator()->getPending())
        );
        //PostgreSQL has rolled everything back, MySQL cannot
        $columns = array_keys($this->zdb->dbal->fetchAssociative($this->getSelect()) ?: []);
        $this->assertSame($this->zdb->isPostgres(), in_array('old', $columns, strict: true));

        Version202601020000::$fail = false;
        $migrator = $this->getMigrator();
        $this->assertTrue($migrator->run(), print_r($migrator->getReport(), return: true));
        $this->assertMigrated();
    }

    /**
     * Migrations are recorded without being run on an up to date database
     */
    public function testMarkAsDone(): void
    {
        $this->getMigrator()->markAsDone();
        $this->assertSame([], $this->getMigrator()->getPending());
        $this->assertSame([], $this->zdb->getTables(PREFIX_DB . 'migrtest_children'));
    }

    /**
     * Check the database once migrated: rows are kept, and tables are the same as if created at once
     */
    private function assertMigrated(): void
    {
        $row = $this->zdb->dbal->fetchAssociative($this->getSelect());
        $this->assertIsArray($row);
        $this->assertSame('child', $row['label']);
        $this->assertNull($row['since']);
        $this->assertSame([], $this->zdb->getTables(PREFIX_DB . 'migrtest_dropped'));

        $migrated = $this->describe();
        $this->zdb->dbal->executeStatement('DROP TABLE ' . PREFIX_DB . 'migrtest_children');
        $builder = (new TableBuilder('migrtest_children', PREFIX_DB, $this->zdb->isPostgres()))
            ->id('id_child')
            ->reference(
                name: 'id_other',
                table: 'migrtest_parents',
                column: 'id_parent',
                nullable: true
            )
            ->reference('id_parent', 'migrtest_parents', 'id_parent')
            ->string(
                name: 'label',
                length: 100,
                nullable: true,
                default: 'b'
            )
            ->datetime('since', nullable: true)
            ->boolean('active', default: true)
            ->reference(
                name: 'id_third',
                table: 'migrtest_parents',
                column: 'id_parent',
                on_delete: ReferentialAction::SET_NULL,
                nullable: true
            )
            ->index(['active'], 'galette_migrtest_children_active', 'galette_migrtest_children_active')
            ->unique(['label']);
        $platform = $this->zdb->dbal->getDatabasePlatform();
        foreach ($platform->getCreateTableSQL($builder->build()) as $query) {
            $this->zdb->dbal->executeStatement($query);
        }
        foreach ($builder->getForeignKeys() as $foreign_key) {
            $this->zdb->dbal->executeStatement(
                $platform->getCreateForeignKeySQL($foreign_key, PREFIX_DB . 'migrtest_children')
            );
        }
        $this->assertSame($this->describe(), $migrated);
    }

    /**
     * Describe columns, indexes and foreign keys of the changed table
     *
     * @return array<string, list<string>>
     */
    private function describe(): array
    {
        $queries = $this->zdb->isPostgres()
            ? [
                'columns' => 'SELECT column_name, data_type, character_maximum_length, datetime_precision, is_nullable,
                        column_default FROM information_schema.columns WHERE table_name = ?',
                'indexes' => 'SELECT indexdef FROM pg_indexes WHERE tablename = ?',
                'keys'    => "SELECT conname, pg_get_constraintdef(oid) FROM pg_constraint
                        WHERE contype <> 'n' AND conrelid = ?::regclass"
            ]
            : [
                'columns' => 'SELECT column_name, column_type, is_nullable, column_default, collation_name
                        FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?',
                'indexes' => 'SELECT index_name, column_name, non_unique
                        FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ?',
                //names depend on the order keys have been created
                'keys'    => 'SELECT k.column_name, k.referenced_table_name, r.delete_rule, r.update_rule
                        FROM information_schema.key_column_usage k
                        INNER JOIN information_schema.referential_constraints r
                            ON r.constraint_schema = k.constraint_schema AND r.table_name = k.table_name
                            AND r.constraint_name = k.constraint_name
                        WHERE k.table_schema = DATABASE() AND k.table_name = ?'
            ];
        $description = [];
        foreach ($queries as $kind => $query) {
            $rows = array_map(
                static fn(array $row): string => implode(' | ', $row),
                $this->zdb->dbal->fetchAllNumeric($query, [PREFIX_DB . 'migrtest_children'])
            );
            sort($rows);
            $this->assertNotEmpty($rows, $kind);
            $description[$kind] = $rows;
        }
        return $description;
    }

    /**
     * Get the query that reads the changed table
     */
    private function getSelect(): string
    {
        return 'SELECT * FROM ' . PREFIX_DB . 'migrtest_children';
    }

    /**
     * Get a migrator, as a new request would
     */
    private function getMigrator(): Migrator
    {
        return new Migrator($this->zdb, 'Galette\Tests\Migrations', GALETTE_ROOT . '../tests/fixtures/migrations');
    }

    /**
     * Drop tables created for tests
     */
    private function dropTables(): void
    {
        foreach ([self::OTHER_TABLE, ...array_map(static fn(string $table): string => PREFIX_DB . $table, self::TABLES)] as $table) {
            $this->zdb->dbal->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }
    }
}
