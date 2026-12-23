<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\Db\Schema\CoreSchema;
use Galette\Core\Install;
use Galette\Tests\BaseGaletteTestCase;

use function Safe\file_get_contents;
use function Safe\preg_replace;

/**
 * PHP schema tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CoreSchemaTest extends BaseGaletteTestCase
{
    private const string SCRIPT_PREFIX = 'schemasql_';
    private const string PHP_PREFIX = 'schemaphp_';

    protected string $app_mode = 'INSTALL';
    //creating tables implicitly commits transactions on MySQL
    protected bool $db_transactions = false;

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->dropTables();
        parent::tearDown();
    }

    /**
     * The PHP schema gives the same database as the installation script
     */
    public function testSameAsInstallScript(): void
    {
        $this->dropTables();

        $errors = [];
        $install = new Install();
        $install->setDbType(TYPE_DB, $errors);
        $install->setTablesPrefix(self::SCRIPT_PREFIX);
        $install->reinitReport();
        $this->assertTrue(
            $install->executeSql(
                $this->zdb,
                file_get_contents(GALETTE_ROOT . 'install/scripts/' . TYPE_DB . '.sql')
            ),
            print_r(array_filter($install->getDbInstallReport(), static fn(array $row): bool => !$row['res']), return: true)
        );

        $schema = new CoreSchema(self::PHP_PREFIX, $this->zdb->dbal->getDatabasePlatform());
        foreach ($schema->getCreateQueries() as $query) {
            $this->zdb->dbal->executeStatement($query);
        }

        $expected = $this->describe(self::SCRIPT_PREFIX);
        $actual = $this->describe(self::PHP_PREFIX);

        //MySQL ignored foreign keys declared along with their column, up to version 9
        $parent_key = 'galette_pdfmodels.model_parent';
        if (!$this->zdb->isPostgres() && !isset($expected['foreign keys'][$parent_key])) {
            $this->assertArrayHasKey($parent_key, $actual['foreign keys']);
            unset($actual['foreign keys'][$parent_key], $actual['indexes']['galette_pdfmodels.model_parent.1']);
        }

        foreach ($expected as $kind => $description) {
            $this->assertNotEmpty($description, $kind);
            $this->assertSame($description, $actual[$kind], $kind);
        }
    }

    /**
     * Describe the tables that have a prefix
     *
     * @param string $prefix Tables prefix, replaced with galette_ in the description
     *
     * @return array<string, array<string, string>>
     */
    private function describe(string $prefix): array
    {
        $description = [];
        $queries = $this->zdb->isPostgres() ? $this->getPostgresQueries() : $this->getMysqlQueries();
        foreach ($queries as $kind => $query) {
            $description[$kind] = [];
            foreach ($this->zdb->dbal->fetchAllNumeric($query, ['prefix' => $prefix . '%']) as $row) {
                $row = str_replace($prefix, 'galette_', array_map(strval(...), $row));
                $description[$kind][$row[0]] = implode(' | ', array_slice($row, 1));
            }
            ksort($description[$kind]);
        }

        //since version 12.1, MariaDB names foreign keys after their position only
        foreach ($description['foreign keys'] as $key => $foreign_key) {
            $description['foreign keys'][$key] = preg_replace('/^(\d+) \|/', explode('.', $key)[0] . '_ibfk_$1 |', $foreign_key);
        }
        return $description;
    }

    /**
     * Get queries to describe tables on MySQL; the first column is a key
     *
     * @return array<string, string>
     */
    private function getMysqlQueries(): array
    {
        return [
            'tables' => 'SELECT table_name, engine, table_collation FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name LIKE :prefix',
            //display width of integers has no effect, and is no longer kept by MySQL
            'columns' => "SELECT CONCAT(table_name, '.', column_name), REPLACE(REPLACE(column_type, '(1)', ''), 'tinyint(4)', 'tinyint'),
                    is_nullable, COALESCE(column_default, 'none'), extra, collation_name
                FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name LIKE :prefix",
            'indexes' => "SELECT CONCAT(table_name, '.', index_name, '.', seq_in_index), column_name, non_unique, sub_part
                FROM information_schema.statistics
                WHERE table_schema = DATABASE() AND table_name LIKE :prefix",
            'foreign keys' => "SELECT CONCAT(k.table_name, '.', k.column_name), k.constraint_name,
                    k.referenced_table_name, k.referenced_column_name, r.update_rule, r.delete_rule
                FROM information_schema.key_column_usage k
                INNER JOIN information_schema.referential_constraints r
                    ON r.constraint_schema = k.constraint_schema AND r.table_name = k.table_name
                    AND r.constraint_name = k.constraint_name
                WHERE k.table_schema = DATABASE() AND k.table_name LIKE :prefix"
        ];
    }

    /**
     * Get queries to describe tables on PostgreSQL; the first column is a key
     *
     * @return array<string, string>
     */
    private function getPostgresQueries(): array
    {
        $tables = "FROM pg_class t
            INNER JOIN pg_namespace n ON n.oid = t.relnamespace AND n.nspname = current_schema()";
        return [
            'tables' => "SELECT t.relname, t.relkind $tables WHERE t.relkind = 'r' AND t.relname LIKE :prefix",
            //a null default value may be explicit or not
            'columns' => "SELECT t.relname || '.' || a.attname, format_type(a.atttypid, a.atttypmod), a.attnotnull::text,
                    COALESCE(NULLIF(pg_get_expr(d.adbin, d.adrelid), 'NULL::character varying'), 'none'), a.attidentity
                $tables
                INNER JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum > 0 AND NOT a.attisdropped
                LEFT JOIN pg_attrdef d ON d.adrelid = t.oid AND d.adnum = a.attnum
                WHERE t.relkind = 'r' AND t.relname LIKE :prefix",
            'indexes' => 'SELECT indexname, indexdef FROM pg_indexes
                WHERE schemaname = current_schema() AND tablename LIKE :prefix',
            //not null constraints, that have a name since PostgreSQL 18, are described with columns
            'foreign keys' => "SELECT t.relname || '.' || c.conname, pg_get_constraintdef(c.oid)
                $tables
                INNER JOIN pg_constraint c ON c.conrelid = t.oid AND c.contype <> 'n'
                WHERE t.relname LIKE :prefix"
        ];
    }

    /**
     * Drop tables created for tests
     */
    private function dropTables(): void
    {
        $schema_name = $this->zdb->isPostgres() ? 'current_schema()' : 'DATABASE()';
        $tables = [];
        foreach ([self::SCRIPT_PREFIX, self::PHP_PREFIX] as $prefix) {
            array_push($tables, ...$this->zdb->dbal->fetchFirstColumn(
                'SELECT table_name FROM information_schema.tables
                WHERE table_schema = ' . $schema_name . ' AND table_name LIKE :prefix',
                ['prefix' => $prefix . '%']
            ));
        }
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
