<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexedColumn;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\AbstractMigration as DoctrineMigration;
use Galette\Core\Db;
use Galette\Core\Db\Schema\TableBuilder;
use LogicException;
use Psr\Log\LoggerInterface;
use RuntimeException;

use function Safe\preg_match;
use function Safe\preg_replace;

/**
 * Change the database, written once for both MySQL and PostgreSQL
 *
 * Queries run at once, and nothing that is already there is done again: MySQL cannot roll
 * back a change of structure, an interrupted migration must be able to run again. Changes
 * of data have to follow the same rule.
 *
 * A migration describes tables as they are when it is written. It must not rely on the
 * schema of new instances, which will change after it.
 *
 * Tables are named without prefix.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
abstract class AbstractMigration extends DoctrineMigration
{
    /**
     * Constructor
     *
     * @param Db              $zdb    Database instance
     * @param Report          $report Report to write to
     * @param LoggerInterface $logger Logger
     */
    final public function __construct(
        protected readonly Db $zdb,
        protected readonly Report $report,
        LoggerInterface $logger
    ) {
        parent::__construct($zdb->dbal, $logger);
    }

    /**
     * What the migration does, shown to the administrator
     */
    abstract protected function getTitle(): string;

    /**
     * Change the database
     */
    abstract protected function migrate(): void;

    /**
     * What the migration does, as Doctrine names it
     */
    final public function getDescription(): string
    {
        return $this->getTitle();
    }

    /**
     * Run the migration
     *
     * The schema is not given to migrations: using it makes Doctrine read the whole
     * database, where other applications may have tables too.
     *
     * @param Schema $schema Database schema
     */
    final public function up(Schema $schema): void
    {
        $this->migrate();
    }

    /**
     * Transactions are up to the migrator: Doctrine would not tell Galette how they end
     */
    final public function isTransactional(): bool
    {
        return false;
    }

    /**
     * Create a table, and its foreign keys
     *
     * @param string                        $table    Table name
     * @param callable(TableBuilder): mixed $describe Describes the table
     */
    protected function createTable(string $table, callable $describe): void
    {
        if (!$this->tableExists($table)) {
            $this->execute(...$this->platform->getCreateTableSQL($this->build($table, $describe)->build()));
        }
        $this->addForeignKey($table, $describe);
    }

    /**
     * Drop a table
     *
     * @param string $table Table name
     */
    protected function dropTable(string $table): void
    {
        $this->execute('DROP TABLE IF EXISTS ' . $this->getTableName($table));
    }

    /**
     * Add columns; their indexes and foreign keys are to be added apart
     *
     * @param string                        $table    Table name
     * @param callable(TableBuilder): mixed $describe Describes the columns to add
     */
    protected function addColumn(string $table, callable $describe): void
    {
        foreach ($this->build($table, $describe)->build()->getColumns() as $column) {
            if ($this->columnExists($table, $column->getObjectName()->toString())) {
                continue;
            }
            $this->execute(sprintf(
                'ALTER TABLE %1$s ADD %2$s',
                $this->getTableName($table),
                $this->platform->getColumnDeclarationSQL(
                    $column->getObjectName()->toSQL($this->platform),
                    $column->toArray()
                )
            ));
        }
    }

    /**
     * Change columns
     *
     * Columns are fully declared again. Doctrine could tell what differs from the current
     * ones, but it finds differences where there are none, and fails on some types.
     *
     * @param string                        $table    Table name
     * @param callable(TableBuilder): mixed $describe Describes the columns, as they must be
     * @param ?string                       $using    How PostgreSQL converts values, when it cannot find out;
     *                                                for one column only
     */
    protected function changeColumn(string $table, callable $describe, ?string $using = null): void
    {
        $columns = $this->build($table, $describe)->build()->getColumns();
        if ($using !== null && count($columns) > 1) {
            throw new LogicException('Columns that need a conversion have to be changed one by one.');
        }
        foreach ($columns as $column) {
            $this->execute(sprintf(
                'ALTER TABLE %1$s %2$s',
                $this->getTableName($table),
                $this->zdb->isPostgres()
                    ? $this->getPostgresChange($column, $using)
                    : 'MODIFY ' . $this->platform->getColumnDeclarationSQL(
                        $column->getObjectName()->toSQL($this->platform),
                        $column->toArray()
                    )
            ));
            if ($this->zdb->isPostgres() && $column->getAutoincrement()) {
                $this->addNumbering($table, $column->getObjectName()->toString());
            }
        }
    }

    /**
     * Drop a column, along with its foreign key and all indexes that use it
     *
     * PostgreSQL drops them on its own. MySQL would refuse, or keep indexes on the remaining
     * columns: a unique one would then refuse valid rows.
     *
     * @param string $table  Table name
     * @param string $column Column name
     */
    protected function dropColumn(string $table, string $column): void
    {
        if ($this->columnExists($table, $column)) {
            $indexes = array_filter(
                $this->getIndexes($table),
                static fn(array $index): bool => in_array($column, $index['columns'], strict: true)
            );
            if (in_array(needle: true, haystack: array_column($indexes, 'primary'), strict: true)) {
                throw new LogicException(sprintf(
                    'Column %1$s.%2$s is part of the primary key, it cannot be dropped.',
                    $this->getTableName($table),
                    $column
                ));
            }
            $changes = [];
            if (!$this->zdb->isPostgres()) {
                $this->dropForeignKey($table, $column);
                $changes = $this->getIndexesChanges($table, array_keys($indexes));
            }
            $changes[] = 'DROP COLUMN ' . $this->platform->quoteSingleIdentifier($column);
            $this->execute(sprintf('ALTER TABLE %1$s %2$s', $this->getTableName($table), implode(', ', $changes)));
        }
    }

    /**
     * Add indexes, unique or not
     *
     * On MySQL, an index is named after its first column by default, as the one of a foreign
     * key: another name has to be given when both start with the same column.
     *
     * @param string                        $table    Table name
     * @param callable(TableBuilder): mixed $describe Describes indexes, and the columns they use
     */
    protected function addIndex(string $table, callable $describe): void
    {
        $described = $this->build($table, $describe)->build();
        $table_name = $this->getTableName($table);
        foreach ($this->getDescribedIndexes($described) as $index) {
            $columns = array_map(
                static fn(IndexedColumn $column): string => $column->getColumnName()->toString(),
                $index->getIndexedColumns()
            );
            $unique = $index->getType() === IndexType::UNIQUE;
            $name = $index->getObjectName()->toString();
            if (!$this->hasIndex(table: $table, name: $name, columns: $columns, unique: $unique)) {
                $this->execute($this->platform->getCreateIndexSQL($index, $table_name));
            }
        }
        foreach ($described->getUniqueConstraints() as $constraint) {
            $columns = array_map(
                static fn(UnqualifiedName $column): string => $column->toString(),
                $constraint->getColumnNames()
            );
            //PostgreSQL gives the name of the constraint to its index
            $name = (string)$constraint->getObjectName()?->toString();
            if (!$this->hasIndex(table: $table, name: $name, columns: $columns, unique: true)) {
                $this->execute($this->platform->getCreateUniqueConstraintSQL($constraint, $table_name));
            }
        }
    }

    /**
     * Add foreign keys, to columns that have none; use dropForeignKey() before to change one
     *
     * @param string                        $table    Table name
     * @param callable(TableBuilder): mixed $describe Describes columns with TableBuilder::reference()
     */
    protected function addForeignKey(string $table, callable $describe): void
    {
        $builder = $this->build($table, $describe);
        foreach ($builder->getForeignKeys() as $foreign_key) {
            $names = $this->getForeignKeys($table);
            $column = $foreign_key->getReferencingColumnNames()[0]->toString();
            if (isset($names[$column])) {
                continue;
            }
            if (!$this->zdb->isPostgres()) {
                $this->addForeignKeyIndex($table, $column, $builder->build());
                //numbered by position, as MySQL does: others may already be there
                $position = 0;
                foreach ($names as $name) {
                    if (preg_match('/(?:_ibfk_|^)(\d+)$/', $name, $matches)) {
                        $position = max($position, (int)$matches[1]);
                    }
                }
                $foreign_key = $foreign_key->edit()
                    ->setUnquotedName($this->getTableName($table) . '_ibfk_' . ($position + 1))
                    ->create();
            }
            $this->execute($this->platform->getCreateForeignKeySQL($foreign_key, $this->getTableName($table)));
            if (!$this->zdb->isPostgres()) {
                $this->renameForeignKeyIndex($table, $column, $builder->build());
            }
        }
    }

    /**
     * Drop the foreign key of a column, whatever its name is
     *
     * @param string $table  Table name
     * @param string $column Column name
     */
    protected function dropForeignKey(string $table, string $column): void
    {
        $name = $this->getForeignKeys($table)[$column] ?? null;
        if ($name !== null) {
            $this->execute($this->platform->getDropForeignKeySQL(
                $this->platform->quoteSingleIdentifier($name),
                $this->getTableName($table)
            ));
        }
    }

    /**
     * Does a table exist?
     *
     * @param string $table Table name
     */
    protected function tableExists(string $table): bool
    {
        return $this->exists(
            'information_schema.tables WHERE table_schema = %1$s AND table_name = ?',
            $this->getTableName($table)
        );
    }

    /**
     * Does a column exist?
     *
     * @param string $table  Table name
     * @param string $column Column name
     */
    protected function columnExists(string $table, string $column): bool
    {
        return $this->exists(
            'information_schema.columns WHERE table_schema = %1$s AND table_name = ? AND column_name = ?',
            $this->getTableName($table),
            $column
        );
    }

    /**
     * Get a table name, with its prefix
     *
     * @param string $table Table name
     *
     * @return non-empty-string
     */
    protected function getTableName(string $table): string
    {
        return PREFIX_DB . $table;
    }

    /**
     * Run queries
     *
     * @param string ...$queries Queries
     */
    protected function execute(string ...$queries): void
    {
        foreach ($queries as $query) {
            $this->connection->executeStatement($query);
        }
    }

    /**
     * Is an index already there?
     *
     * @param string       $table   Table name
     * @param string       $name    Index name
     * @param list<string> $columns Columns it must have
     * @param bool         $unique  Whether it must be unique
     *
     * @throws LogicException When its name is the one of another index
     */
    private function hasIndex(string $table, string $name, array $columns, bool $unique): bool
    {
        $index = $this->getIndexes($table)[$name] ?? null;
        if ($index === null) {
            return false;
        }
        if ($index['columns'] !== $columns || $index['unique'] !== $unique) {
            throw new LogicException(sprintf(
                'Table %1$s already has another index named %2$s: give another name to the one on %3$s.',
                $this->getTableName($table),
                $name,
                implode(', ', $columns)
            ));
        }
        return true;
    }

    /**
     * Get the indexes of a table, including the one of its primary key
     *
     * @param string $table Table name
     *
     * @return array<string, array{columns: list<string>, unique: bool, primary: bool}> Indexes, by name
     */
    private function getIndexes(string $table): array
    {
        $query = $this->zdb->isPostgres()
            ? 'SELECT ic.relname, a.attname, CASE WHEN i.indisunique THEN 1 ELSE 0 END,
                CASE WHEN i.indisprimary THEN 1 ELSE 0 END
                FROM pg_index i
                INNER JOIN pg_class ic ON ic.oid = i.indexrelid
                INNER JOIN pg_class t ON t.oid = i.indrelid
                INNER JOIN pg_namespace n ON n.oid = t.relnamespace AND n.nspname = current_schema()
                CROSS JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k(attnum, position)
                INNER JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = k.attnum
                WHERE t.relname = ? ORDER BY ic.relname, k.position'
            : "SELECT index_name, column_name, 1 - non_unique, CASE WHEN index_name = 'PRIMARY' THEN 1 ELSE 0 END
                FROM information_schema.statistics
                WHERE table_schema = DATABASE() AND table_name = ? ORDER BY index_name, seq_in_index";
        $indexes = [];
        foreach ($this->connection->fetchAllNumeric($query, [$this->getTableName($table)]) as [$name, $column, $unique, $primary]) {
            $indexes[(string)$name] ??= ['columns' => [], 'unique' => (bool)(int)$unique, 'primary' => (bool)(int)$primary];
            $indexes[(string)$name]['columns'][] = (string)$column;
        }
        return $indexes;
    }

    /**
     * Get the changes that drop indexes on MySQL
     *
     * A foreign key needs an index that starts with its column: it gets its own one if it relied
     * on one of those that are dropped. This has to be done at once, MySQL refuses otherwise.
     *
     * @param string       $table   Table name
     * @param list<string> $dropped Names of indexes to drop
     *
     * @return list<string>
     */
    private function getIndexesChanges(string $table, array $dropped): array
    {
        $changes = array_map(
            fn(string $name): string => 'DROP INDEX ' . $this->platform->quoteSingleIdentifier($name),
            $dropped
        );
        $remaining = array_diff_key($this->getIndexes($table), array_flip($dropped));
        $covered = array_map(static fn(array $index): string => $index['columns'][0], $remaining);
        foreach (array_diff(array_keys($this->getForeignKeys($table)), $covered) as $column) {
            $changes[] = sprintf('ADD INDEX %1$s (%1$s)', $this->platform->quoteSingleIdentifier($column));
        }
        return $changes;
    }

    /**
     * Number rows from a column on PostgreSQL, unless it already does
     *
     * @param string $table  Table name
     * @param string $column Column name
     */
    private function addNumbering(string $table, string $column): void
    {
        $name = $this->getTableName($table);
        if (
            $this->exists(
                "information_schema.columns WHERE table_schema = %1\$s AND table_name = ? AND column_name = ?"
                . " AND (is_identity = 'YES' OR column_default LIKE 'nextval(%%')",
                $name,
                $column
            )
        ) {
            return;
        }
        $quoted = $this->platform->quoteSingleIdentifier($column);
        $next = (int)$this->connection->fetchOne(sprintf('SELECT COALESCE(MAX(%1$s), 0) + 1 FROM %2$s', $quoted, $name));
        $this->execute(
            sprintf('ALTER TABLE %1$s ALTER %2$s DROP DEFAULT', $name, $quoted),
            sprintf(
                'ALTER TABLE %1$s ALTER %2$s ADD GENERATED BY DEFAULT AS IDENTITY (START WITH %3$d)',
                $name,
                $quoted,
                max(1, $next)
            )
        );
    }

    /**
     * Get the indexes that have been described, primary key aside: it is created with the table
     *
     * @param Table $described Described table
     *
     * @return array<Index>
     */
    private function getDescribedIndexes(Table $described): array
    {
        return array_filter(
            $described->getIndexes(),
            static fn(Index $index): bool => strtolower($index->getObjectName()->toString()) !== 'primary'
        );
    }

    /**
     * Add the index a foreign key needs on MySQL, which would name it after the constraint
     *
     * @param string $table     Table name
     * @param string $column    Column name
     * @param Table  $described Described table
     */
    private function addForeignKeyIndex(string $table, string $column, Table $described): void
    {
        if (
            $this->exists(
                'information_schema.statistics WHERE table_schema = %1$s AND table_name = ?'
                . ' AND column_name = ? AND seq_in_index = 1',
                $this->getTableName($table),
                $column
            )
        ) {
            return;
        }
        foreach ($this->getDescribedIndexes($described) as $index) {
            if ($index->getIndexedColumns()[0]->getColumnName()->toString() === $column) {
                $this->execute($this->platform->getCreateIndexSQL($index, $this->getTableName($table)));
                return;
            }
        }
    }

    /**
     * Give its name back to the index of a foreign key
     *
     * MySQL replaces an index it had created on its own for a former foreign key, and names
     * the new one after the constraint.
     *
     * @param string $table     Table name
     * @param string $column    Column name
     * @param Table  $described Described table
     */
    private function renameForeignKeyIndex(string $table, string $column, Table $described): void
    {
        $constraint = $this->getForeignKeys($table)[$column] ?? throw new RuntimeException(sprintf(
            'Foreign key on %1$s.%2$s has not been created: the engine of the table may not support it.',
            $this->getTableName($table),
            $column
        ));
        $indexes = $this->getIndexes($table);
        //another index may have that name, from a former foreign key
        if (($indexes[$constraint]['columns'] ?? null) !== [$column]) {
            return;
        }
        $name = $column;
        foreach ($this->getDescribedIndexes($described) as $index) {
            $columns = $index->getIndexedColumns();
            if (
                count($columns) === 1
                && $columns[0]->getColumnName()->toString() === $column
                && $index->getType() !== IndexType::UNIQUE
            ) {
                $name = $index->getObjectName()->toString();
            }
        }
        if (!isset($indexes[$name])) {
            $this->execute(sprintf(
                'ALTER TABLE %1$s RENAME INDEX %2$s TO %3$s',
                $this->getTableName($table),
                $this->platform->quoteSingleIdentifier($constraint),
                $this->platform->quoteSingleIdentifier($name)
            ));
        }
    }

    /**
     * Is there something in the current database?
     *
     * @param string $from      Table and conditions, %1$s stands for the current schema
     * @param string ...$params Parameters
     */
    private function exists(string $from, string ...$params): bool
    {
        $schema = $this->zdb->isPostgres() ? 'current_schema()' : 'DATABASE()';
        return (int)$this->connection->fetchOne(
            'SELECT COUNT(*) FROM ' . sprintf($from, $schema),
            array_values($params)
        ) > 0;
    }

    /**
     * Get the foreign keys of a table; their names depend on the engine and its version
     *
     * @param string $table Table name
     *
     * @return array<string, string> Constraints names, by column
     */
    private function getForeignKeys(string $table): array
    {
        $query = $this->zdb->isPostgres()
            ? "SELECT a.attname, c.conname FROM pg_constraint c
                INNER JOIN pg_class t ON t.oid = c.conrelid
                INNER JOIN pg_namespace n ON n.oid = t.relnamespace AND n.nspname = current_schema()
                INNER JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
                WHERE c.contype = 'f' AND t.relname = ?"
            : 'SELECT column_name, constraint_name FROM information_schema.key_column_usage
                WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL AND table_name = ?';
        return array_map(strval(...), $this->connection->fetchAllKeyValue($query, [$this->getTableName($table)]));
    }

    /**
     * Describe a table
     *
     * @param string                        $table    Table name
     * @param callable(TableBuilder): mixed $describe Describes the table
     */
    private function build(string $table, callable $describe): TableBuilder
    {
        $builder = new TableBuilder($table, PREFIX_DB, $this->zdb->isPostgres());
        $describe($builder);
        return $builder;
    }

    /**
     * Get the changes that give a column its new definition on PostgreSQL
     *
     * @param Column  $column Column, as it must be
     * @param ?string $using  How to convert values
     */
    private function getPostgresChange(Column $column, ?string $using): string
    {
        $alter = 'ALTER ' . $column->getObjectName()->toSQL($this->platform);
        //a column keeps numbering its rows, but PostgreSQL does not want to be told with the type
        $definition = ['autoincrement' => false] + $column->toArray();
        //types Doctrine does not know come along with the default value
        $type = $column->getColumnDefinition() !== null
            ? preg_replace('/( DEFAULT .+)? (NOT )?NULL$/', '', $column->getColumnDefinition())
            : $this->connection->getConfiguration()->getTypeProvider()
                ->get($column->getTypeName())
                ->getSQLDeclaration($definition, $this->platform);

        $changes = [];
        if (!$column->getAutoincrement()) {
            //the former default value may not suit the new type
            $changes[] = $alter . ' DROP DEFAULT';
        }
        $changes[] = $alter . ' TYPE ' . $type . ($using !== null ? ' USING ' . $using : '');
        if ($column->getDefault() !== null) {
            $changes[] = $alter . ' SET' . $this->platform->getDefaultValueDeclarationSQL($definition);
        }
        $changes[] = $alter . ($column->getNotnull() ? ' SET' : ' DROP') . ' NOT NULL';
        return implode(', ', $changes);
    }
}
