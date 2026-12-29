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
use Doctrine\Migrations\Exception\SkipMigration;
use Galette\Core\Db;
use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Migrations\Migrator;
use Galette\Core\Db\Migrations\Report;
use Galette\Core\Db\Schema\TableBuilder;
use Galette\Tests\BaseGaletteTestCase;
use Galette\Tests\Migrations\Single\Version202601010000 as SingleMigration;
use Galette\Tests\Migrations\Version202601010000;
use Galette\Tests\Migrations\Version202601020000;
use Galette\Tests\Migrations\Version202601030000;
use Galette\Updater\AbstractUpdater;
use Psr\Log\NullLogger;

use function Safe\preg_grep;

/**
 * Migrations tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MigratorTest extends BaseGaletteTestCase
{
    private const array TABLES = ['migrtest_children', 'migrtest_parents', 'migrtest_dropped'];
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
     * What waits for the end of the transaction knows how it ended
     */
    public function testAfterCommit(): void
    {
        $calls = new \ArrayObject();
        $register = static function (Db $zdb) use ($calls): void {
            $zdb->afterCommit(static function () use ($calls): void {
                $calls->append('done');
            });
        };

        $migrator = $this->getSingleMigrator(static function (Db $zdb) use ($register): void {
            $register($zdb);
            throw new \RuntimeException('Interrupted');
        });
        $this->assertFalse($migrator->run());
        $this->expectLogEntry(Analog::ERROR, 'Unable to run migration ' . SingleMigration::class);
        $this->zdb->beginTransaction();
        $this->zdb->commit();
        //there is no transaction on MySQL: changes are already there
        $this->assertCount($this->zdb->isPostgres() ? 0 : 1, $calls);

        $calls->exchangeArray([]);
        $this->assertTrue($this->getSingleMigrator($register)->run());
        $this->assertCount(1, $calls);
        $this->assertSame(0, $this->zdb->dbal->getTransactionNestingLevel());
    }

    /**
     * A skipped migration would remain to be run forever
     */
    public function testSkipped(): void
    {
        $migrator = $this->getSingleMigrator(static function (): void {
            throw new SkipMigration('Nothing to do');
        });
        $this->assertFalse($migrator->run());
        $this->expectLogEntry(Analog::ERROR, 'A migration cannot be skipped');
        $this->assertSame([SingleMigration::class => 'Single change'], $migrator->getPending());
        $this->assertSame(0, $this->zdb->dbal->getTransactionNestingLevel());
    }

    /**
     * An index is not mistaken for another one that has the same name
     */
    public function testAddIndex(): void
    {
        $this->createSample();
        $describe = static fn(TableBuilder $table) => $table
            ->id('id_child')
            ->unsigned('id_parent')
            ->string('label', 20)
            ->index(['id_parent', 'label'], 'galette_migrtest_sample', 'galette_migrtest_sample');
        $this->change('addIndex', 'migrtest_children', $describe);
        $this->change('addIndex', 'migrtest_children', $describe);
        $this->assertCount(1, preg_grep('/sample.* label|sample.*label/', $this->describe()['indexes']));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('already has another index named galette_migrtest_sample');
        $this->change('addIndex', 'migrtest_children', static fn(TableBuilder $table) => $table
            ->string('label', 20)
            ->index(['label'], 'galette_migrtest_sample', 'galette_migrtest_sample'));
    }

    /**
     * On MySQL, the index of a foreign key has the default name of those that start with its column
     */
    public function testAddIndexNamedAsForeignKey(): void
    {
        $this->createSample();
        $describe = static fn(TableBuilder $table) => $table
            ->unsigned('id_parent')
            ->string('label', 20)
            ->unique(['id_parent', 'label']);
        if (!$this->zdb->isPostgres()) {
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('already has another index named id_parent');
        }
        $this->change('addIndex', 'migrtest_children', $describe);
        $this->assertNotEmpty(preg_grep('/UNIQUE.*id_parent, label/', $this->describe()['indexes']));
    }

    /**
     * A numbered column can be changed, and still numbers rows
     */
    public function testChangeNumberedColumn(): void
    {
        $this->createSample();
        $before = $this->describe();
        $this->change('changeColumn', 'migrtest_children', static fn(TableBuilder $table) => $table->id('id_child'));
        $this->assertSame($before, $this->describe());
        foreach (['a', 'b'] as $label) {
            $this->zdb->dbal->insert(PREFIX_DB . 'migrtest_children', ['id_parent' => 1, 'label' => $label]);
        }
        $this->assertSame(
            ['1', '2'],
            array_map(strval(...), $this->zdb->dbal->fetchFirstColumn($this->getSelect() . ' ORDER BY id_child'))
        );
    }

    /**
     * A conversion is for one column
     */
    public function testChangeColumnsUsing(): void
    {
        $this->createSample();
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('one by one');
        $this->change(
            'changeColumn',
            'migrtest_children',
            static fn(TableBuilder $table) => $table->text('label')->text('other'),
            'label::text'
        );
    }

    /**
     * Foreign key and indexes of a column are dropped with it, whatever the engine
     */
    public function testDropColumn(): void
    {
        $this->createSample();
        $this->change('addIndex', 'migrtest_children', static fn(TableBuilder $table) => $table
            ->unsigned('id_parent')
            ->string('label', 20)
            ->unique(['label', 'id_parent'], 'galette_migrtest_unique'));
        $this->change('dropColumn', 'migrtest_children', 'id_parent');
        $this->change('dropColumn', 'migrtest_children', 'id_parent');

        $columns = $this->zdb->dbal->fetchFirstColumn(
            'SELECT column_name FROM information_schema.columns WHERE table_schema = '
            . ($this->zdb->isPostgres() ? 'current_schema()' : 'DATABASE()') . ' AND table_name = ?',
            [PREFIX_DB . 'migrtest_children']
        );
        sort($columns);
        $this->assertSame(['id_child', 'label', 'other'], $columns);
        //only the primary key remains: the same label can be used twice
        $this->assertCount(1, $this->describe(['indexes'])['indexes']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('is part of the primary key');
        $this->change('dropColumn', 'migrtest_children', 'id_child');
    }

    /**
     * On MySQL, a foreign key may rely on the index of several columns that goes with a column
     */
    public function testDropColumnSharingIndex(): void
    {
        $describe = static fn(TableBuilder $table) => $table
            ->id('id_child')
            ->reference('id_parent', 'migrtest_parents', 'id_parent')
            ->string('label', 20)
            ->unique(['id_parent', 'label']);
        $this->change('createTable', 'migrtest_parents', static fn(TableBuilder $table) => $table->id('id_parent'));
        $this->change('createTable', 'migrtest_children', $describe);
        $this->change('dropColumn', 'migrtest_children', 'label');

        $description = $this->describe();
        $this->assertCount(2, $description['columns']);
        $this->assertCount($this->zdb->isPostgres() ? 1 : 2, $description['indexes']);
        $this->assertNotEmpty(preg_grep('/migrtest_parents/', $description['keys']));
    }

    /**
     * A column can start to number rows, after those that are already there
     */
    public function testNumberColumn(): void
    {
        $this->zdb->dbal->executeStatement(
            'CREATE TABLE ' . PREFIX_DB . 'migrtest_children (id_child integer NOT NULL DEFAULT 0, label varchar(20), PRIMARY KEY (id_child))'
        );
        $this->zdb->dbal->insert(PREFIX_DB . 'migrtest_children', ['id_child' => 7, 'label' => 'a']);
        for ($i = 0; $i < 2; ++$i) {
            $this->change('changeColumn', 'migrtest_children', static fn(TableBuilder $table) => $table->id('id_child'));
        }
        $this->zdb->dbal->insert(PREFIX_DB . 'migrtest_children', ['label' => 'b']);
        $this->assertSame(
            ['7', '8'],
            array_map(strval(...), $this->zdb->dbal->fetchFirstColumn($this->getSelect() . ' ORDER BY id_child'))
        );
    }

    /**
     * On MySQL, the index of a foreign key does not take the name of another one
     */
    public function testForeignKeyIndexName(): void
    {
        $this->createSample();
        $describe = static fn(TableBuilder $table) => $table
            ->reference('id_parent', 'migrtest_parents', 'id_parent')
            ->string('label', 20)
            ->unique(['id_parent', 'label'], 'galette_migrtest_unique');
        if (!$this->zdb->isPostgres()) {
            //as former updates did: MySQL names the index
            $this->change('dropForeignKey', 'migrtest_children', 'id_parent');
            $this->zdb->dbal->executeStatement('ALTER TABLE ' . PREFIX_DB . 'migrtest_children DROP INDEX id_parent');
            $this->zdb->dbal->executeStatement(
                'ALTER TABLE ' . PREFIX_DB . 'migrtest_children ADD FOREIGN KEY (id_parent) REFERENCES '
                . PREFIX_DB . 'migrtest_parents (id_parent)'
            );
        }
        $this->change('dropForeignKey', 'migrtest_children', 'id_parent');
        $this->change('addForeignKey', 'migrtest_children', $describe);
        $this->change('addIndex', 'migrtest_children', $describe);
        $indexes = $this->describe()['indexes'];
        $this->assertNotEmpty(preg_grep(
            $this->zdb->isPostgres() ? '/UNIQUE.*id_parent, label/' : '/galette_migrtest_unique \| label \| 0/',
            $indexes
        ));
    }

    /**
     * On MySQL, a constraint may have the name of an index a former one left
     */
    public function testForeignKeyNamedAsIndex(): void
    {
        $this->createSample();
        $this->change('dropForeignKey', 'migrtest_children', 'id_parent');
        $this->change('addIndex', 'migrtest_children', static fn(TableBuilder $table) => $table
            ->unsigned('id_parent')
            ->index(['id_parent'], 'galette_migrtest_left', 'galette_migrtest_children_ibfk_1'));

        $describe = static fn(TableBuilder $table) => $table->reference(
            name: 'id_other',
            table: 'migrtest_parents',
            column: 'id_parent',
            nullable: true
        );
        $this->change('addColumn', 'migrtest_children', $describe);
        $this->change('addForeignKey', 'migrtest_children', $describe);
        $description = $this->describe();
        $this->assertNotEmpty(preg_grep('/id_other/', $description['keys']));
        if (!$this->zdb->isPostgres()) {
            $this->assertNotEmpty(preg_grep('/^galette_migrtest_children_ibfk_1 \| id_parent/', $description['indexes']));
            $this->assertNotEmpty(preg_grep('/^id_other \| id_other/', $description['indexes']));
        }
    }

    /**
     * What follows the transaction may fail, once the migration is recorded
     */
    public function testAfterCommitFails(): void
    {
        $migrator = $this->getSingleMigrator(static function (Db $zdb): void {
            $zdb->afterCommit(static function (): void {
                throw new \RuntimeException('Cannot write file');
            });
        });
        $this->assertFalse($migrator->run());
        $this->expectLogEntry(Analog::ERROR, 'Unable to run migration ' . SingleMigration::class);
        $this->assertSame(['Cannot write file'], array_column($migrator->getReport(), 'debug'));
        $this->assertSame(0, $this->zdb->dbal->getTransactionNestingLevel());
    }

    /**
     * PostgreSQL may refuse to commit
     */
    public function testCommitRefused(): void
    {
        if (!$this->zdb->isPostgres()) {
            $this->markTestSkipped('There is no transaction on MySQL');
        }
        $this->createSample();
        $calls = new \ArrayObject();
        $migrator = $this->getSingleMigrator(static function (Db $zdb) use ($calls): void {
            $zdb->afterCommit(static function () use ($calls): void {
                $calls->append('done');
            });
            $zdb->dbal->executeStatement(
                'ALTER TABLE ' . PREFIX_DB . 'migrtest_children ADD parent integer DEFAULT 99 REFERENCES '
                . PREFIX_DB . 'migrtest_parents (id_parent) DEFERRABLE INITIALLY DEFERRED'
            );
            $zdb->dbal->insert(PREFIX_DB . 'migrtest_children', ['id_parent' => 1, 'label' => 'orphan']);
        });
        $this->assertFalse($migrator->run());
        $this->expectLogEntry(Analog::ERROR, 'Unable to run migration ' . SingleMigration::class);
        $this->assertSame([SingleMigration::class => 'Single change'], $this->getSingleMigrator(static fn() => null)->getPending());
        $this->zdb->beginTransaction();
        $this->zdb->commit();
        $this->assertCount(0, $calls);
        $this->assertSame(0, $this->zdb->dbal->getTransactionNestingLevel());
    }

    /**
     * Create tables to change
     */
    private function createSample(): void
    {
        $this->change('createTable', 'migrtest_parents', static fn(TableBuilder $table) => $table->id('id_parent'));
        $this->zdb->dbal->executeStatement('INSERT INTO ' . PREFIX_DB . 'migrtest_parents (id_parent) VALUES (1)');
        $this->change('createTable', 'migrtest_children', static fn(TableBuilder $table) => $table
            ->id('id_child')
            ->reference('id_parent', 'migrtest_parents', 'id_parent')
            ->string('label', 20)
            ->string('other', 20, nullable: true));
    }

    /**
     * Call what migrations use to change the database
     *
     * @param string $method    Method name
     * @param mixed  ...$params Parameters
     */
    private function change(string $method, mixed ...$params): void
    {
        $migration = new class ($this->zdb, new Report(), new NullLogger()) extends AbstractMigration {
            /**
             * What the migration does
             */
            protected function getTitle(): string
            {
                return 'Test';
            }

            /**
             * Change the database
             */
            protected function migrate(): void
            {
            }
        };
        (new \ReflectionMethod(AbstractMigration::class, $method))->invoke($migration, ...$params);
    }

    /**
     * Get a migrator with a single migration
     *
     * @param \Closure(Db): void $change What the migration does
     */
    private function getSingleMigrator(\Closure $change): Migrator
    {
        $migrator = new Migrator(
            $this->zdb,
            'Galette\Tests\Migrations\Single',
            GALETTE_ROOT . '../tests/fixtures/migrations/single'
        );
        $migrator->getPending();
        SingleMigration::$change = $change;
        return $migrator;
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
     * @param list<string> $kinds What to describe
     *
     * @return array<string, list<string>>
     */
    private function describe(array $kinds = ['columns', 'indexes', 'keys']): array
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
        foreach (array_intersect_key($queries, array_flip($kinds)) as $kind => $query) {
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
        //last one always exists: MySQL does not complain about it
        foreach ([...array_map(static fn(string $table): string => PREFIX_DB . $table, self::TABLES), self::OTHER_TABLE] as $table) {
            $this->zdb->dbal->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }
        //migrations of Galette are recorded in the same table
        $this->zdb->dbal->executeStatement(
            'DELETE FROM ' . PREFIX_DB . Migrator::TABLE . " WHERE version LIKE '%Tests%'"
        );
    }
}
