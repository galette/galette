<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\AbstractMigration as DoctrineMigration;
use Galette\Core\Db;
use Galette\Core\Db\Schema\TableBuilder;
use Psr\Log\LoggerInterface;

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
     * MySQL commits on each change of structure, a transaction would be of no use
     */
    final public function isTransactional(): bool
    {
        return $this->zdb->isPostgres();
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
     * @param ?string                       $using    How PostgreSQL converts values, when it cannot find out
     */
    protected function changeColumn(string $table, callable $describe, ?string $using = null): void
    {
        foreach ($this->build($table, $describe)->build()->getColumns() as $column) {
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
        }
    }

    /**
     * Drop a column
     *
     * @param string $table  Table name
     * @param string $column Column name
     */
    protected function dropColumn(string $table, string $column): void
    {
        if ($this->columnExists($table, $column)) {
            $this->execute(sprintf(
                'ALTER TABLE %1$s DROP COLUMN %2$s',
                $this->getTableName($table),
                $this->platform->quoteSingleIdentifier($column)
            ));
        }
    }

    /**
     * Add indexes, unique or not
     *
     * @param string                        $table    Table name
     * @param callable(TableBuilder): mixed $describe Describes indexes, and the columns they use
     */
    protected function addIndex(string $table, callable $describe): void
    {
        $described = $this->build($table, $describe)->build();
        $table_name = $this->getTableName($table);
        foreach ($described->getIndexes() as $index) {
            if (!$this->indexExists($table, $index->getObjectName()->toString())) {
                $this->execute($this->platform->getCreateIndexSQL($index, $table_name));
            }
        }
        foreach ($described->getUniqueConstraints() as $constraint) {
            //PostgreSQL gives the name of the constraint to its index
            if (!$this->indexExists($table, (string)$constraint->getObjectName()?->toString())) {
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
     * Does an index exist?
     *
     * @param string $table Table name
     * @param string $index Index name
     */
    private function indexExists(string $table, string $index): bool
    {
        return $this->exists(
            $this->zdb->isPostgres()
                ? 'pg_indexes WHERE schemaname = %1$s AND tablename = ? AND indexname = ?'
                : 'information_schema.statistics WHERE table_schema = %1$s AND table_name = ? AND index_name = ?',
            $this->getTableName($table),
            $index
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
        foreach ($described->getIndexes() as $index) {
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
        $constraint = $this->getForeignKeys($table)[$column];
        if (!$this->indexExists($table, $constraint)) {
            return;
        }
        foreach ($described->getIndexes() as $index) {
            if ($index->getIndexedColumns()[0]->getColumnName()->toString() === $column) {
                $this->execute(sprintf(
                    'ALTER TABLE %1$s RENAME INDEX %2$s TO %3$s',
                    $this->getTableName($table),
                    $this->platform->quoteSingleIdentifier($constraint),
                    $index->getObjectName()->toSQL($this->platform)
                ));
                return;
            }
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
        $definition = $column->toArray();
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
