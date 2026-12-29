<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Analog\Analog;
use Galette\Core\Db\Schema\CoreSchema;
use Galette\Core\Db\Schema\SchemaInstaller;
use Galette\Tests\BaseGaletteTestCase;

/**
 * Creation of the database of new instances tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class SchemaInstallerTest extends BaseGaletteTestCase
{
    private const string PREFIX = 'newinstance_';

    protected string $app_mode = 'INSTALL';
    //creating tables implicitly commits transactions on MySQL
    protected bool $db_transactions = false;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->dropTables();
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->dropTables();
        parent::tearDown();
    }

    /**
     * Tables and first rows are created, and replace those of a former instance
     */
    public function testRun(): void
    {
        $installer = new SchemaInstaller($this->zdb, self::PREFIX);
        $this->assertTrue($installer->run());

        $tables = array_keys($this->getSchema()->getTablesQueries());
        $this->assertContains(self::PREFIX . 'adherents', $tables);
        $report = $installer->getReport();
        $this->assertSame([true], array_unique(array_column($report, 'res')));
        $this->assertSame(
            [
                'Removal of former tables',
                ...array_map(static fn(string $table): string => 'Table ' . $table, $tables),
                'Links between tables',
                'Default data'
            ],
            array_column($report, 'message')
        );

        sort($tables);
        $this->assertSame($tables, $this->getTables());
        $this->checkRows();
        $this->assertSame(
            count($this->getSchema()->getForeignKeysQueries()),
            $this->countForeignKeys()
        );

        //a plugin of the former instance references its tables
        $this->zdb->dbal->executeStatement(
            'CREATE TABLE ' . self::PREFIX . 'plugin (id_adh ' . ($this->zdb->isPostgres() ? 'integer' : 'int unsigned')
            . ' NOT NULL, FOREIGN KEY (id_adh) REFERENCES ' . self::PREFIX . 'adherents (id_adh))'
        );
        $this->zdb->dbal->insert(self::PREFIX . 'statuts', ['libelle_statut' => 'Former']);
        $this->assertTrue((new SchemaInstaller($this->zdb, self::PREFIX))->run());
        $this->checkRows();
        $this->assertSame(0, $this->countRows('statuts'));
        $this->assertContains(self::PREFIX . 'plugin', $this->getTables());
        if (!$this->zdb->isPostgres()) {
            $this->assertSame(1, (int)$this->zdb->dbal->fetchOne('SELECT @@SESSION.foreign_key_checks'));
        }
    }

    /**
     * A failure is reported, and what comes next is not run
     */
    public function testFailure(): void
    {
        $this->assertTrue((new SchemaInstaller($this->zdb, self::PREFIX))->run());
        $this->zdb->dbal->insert(self::PREFIX . 'statuts', ['libelle_statut' => 'Former']);

        //a view cannot be dropped as a table, nor have the same name as one
        $this->zdb->dbal->executeStatement('DROP TABLE ' . self::PREFIX . 'known_permissions');
        $this->zdb->dbal->executeStatement('CREATE VIEW ' . self::PREFIX . 'known_permissions AS SELECT 1 AS permission');

        $installer = new SchemaInstaller($this->zdb, self::PREFIX);
        $this->assertFalse($installer->run());
        $report = $installer->getReport();
        $failure = array_pop($report);
        $this->assertNotNull($failure);
        $this->assertFalse($failure['res']);
        $this->assertStringContainsString('known_permissions', $failure['debug'] ?? '');
        $this->assertNotContains(false, array_column($report, 'res'));
        $this->assertFalse($this->zdb->inTransaction());
        $this->expectLogEntry(Analog::ERROR, 'Query error');
        $this->expectLogEntry(Analog::ERROR, 'Unable to create database');

        if ($this->zdb->isPostgres()) {
            //former instance is still there
            $this->assertSame(1, $this->countRows('statuts'));
        } else {
            //not taken for a database to update
            $this->assertSame(0, $this->countRows('database'));
            $this->assertSame(1, (int)$this->zdb->dbal->fetchOne('SELECT @@SESSION.foreign_key_checks'));
        }
    }

    /**
     * Check rows a new instance starts with
     */
    private function checkRows(): void
    {
        $this->assertSame(
            GALETTE_DB_VERSION,
            (string)$this->zdb->dbal->fetchOne('SELECT version FROM ' . self::PREFIX . 'database')
        );
        $clients = $this->zdb->dbal->fetchAllAssociative('SELECT * FROM ' . self::PREFIX . 'oauth_clients');
        $this->assertCount(1, $clients);
        $this->assertSame('galette-mobile', $clients[0]['client_id']);
        $this->assertTrue((bool)$clients[0]['active']);
        $this->assertFalse((bool)$clients[0]['trusted']);
        $this->assertNull($clients[0]['secret_hash']);
    }

    /**
     * Count rows of a table
     *
     * @param string $table Table name, without prefix
     */
    private function countRows(string $table): int
    {
        return (int)$this->zdb->dbal->fetchOne('SELECT COUNT(*) FROM ' . self::PREFIX . $table);
    }

    /**
     * Count foreign keys of the new instance
     */
    private function countForeignKeys(): int
    {
        return (int)$this->zdb->dbal->fetchOne(
            "SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_type = 'FOREIGN KEY'
            AND table_schema = " . $this->getDatabase() . ' AND table_name LIKE ?',
            [self::PREFIX . '%']
        );
    }

    /**
     * Get tables of the new instance
     *
     * @return list<string>
     */
    private function getTables(): array
    {
        $tables = array_map(strval(...), $this->zdb->dbal->fetchFirstColumn(
            'SELECT table_name FROM information_schema.tables WHERE table_schema = ' . $this->getDatabase() . ' AND table_name LIKE ?',
            [self::PREFIX . '%']
        ));
        sort($tables);
        return $tables;
    }

    /**
     * Get the current database in SQL
     */
    private function getDatabase(): string
    {
        return $this->zdb->isPostgres() ? 'current_schema()' : 'DATABASE()';
    }

    /**
     * Get tables description
     */
    private function getSchema(): CoreSchema
    {
        return new CoreSchema(self::PREFIX, $this->zdb->dbal->getDatabasePlatform());
    }

    /**
     * Drop tables created for tests
     */
    private function dropTables(): void
    {
        $view = $this->zdb->dbal->fetchOne(
            'SELECT table_name FROM information_schema.views WHERE table_schema = ' . $this->getDatabase() . ' AND table_name = ?',
            [self::PREFIX . 'known_permissions']
        );
        if ($view !== false) {
            $this->zdb->dbal->executeStatement('DROP VIEW ' . self::PREFIX . 'known_permissions');
        }
        $tables = $this->getTables();
        if ($tables === []) {
            return;
        }
        if ($this->zdb->isPostgres()) {
            $this->zdb->dbal->executeStatement('DROP TABLE ' . implode(', ', $tables) . ' CASCADE');
        } else {
            $this->zdb->dbal->executeStatement('SET FOREIGN_KEY_CHECKS=0');
            $this->zdb->dbal->executeStatement('DROP TABLE ' . implode(', ', $tables));
            $this->zdb->dbal->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        }
    }
}
