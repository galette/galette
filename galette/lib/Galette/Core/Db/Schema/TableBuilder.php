<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Schema;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ColumnEditor;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\UniqueConstraint;
use Doctrine\DBAL\Types\Types;

/**
 * Describe a table once, for both MySQL and PostgreSQL
 *
 * Tables are named without prefix. Columns are mandatory unless told otherwise.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class TableBuilder
{
    /** Collation of MySQL columns compared byte by byte: tokens, hashes, identifiers */
    private const string BINARY_COLLATION = 'utf8mb4_bin';
    /** Length from which MySQL uses a LONGTEXT rather than a TEXT */
    private const int TEXT_LENGTH = 65535;

    /** @var array<string, ColumnEditor> */
    private array $columns = [];
    /** @var array<string, string> Types Doctrine does not know, by column */
    private array $native_types = [];
    /** @var non-empty-list<non-empty-string> */
    private array $primary_key;
    /** @var list<array{columns: non-empty-list<non-empty-string>, unique: bool, mysql: ?string, pgsql: ?string}> */
    private array $indexes = [];
    /** @var array<non-empty-string, array{table: string, column: non-empty-string, on_delete: ReferentialAction}> */
    private array $references = [];

    /**
     * Constructor
     *
     * @param string $name     Table name, without prefix
     * @param string $prefix   Tables prefix
     * @param bool   $postgres Is the schema for PostgreSQL? For MySQL otherwise
     */
    public function __construct(
        private readonly string $name,
        private readonly string $prefix,
        private readonly bool $postgres
    ) {
    }

    /**
     * Auto incremented identifier, also the primary key
     *
     * @param non-empty-string $name Column name
     */
    public function id(string $name): self
    {
        $this->addColumn($name, Types::INTEGER)->setUnsigned(!$this->postgres)->setAutoincrement(
            flag: true
        );
        return $this->primary($name);
    }

    /**
     * Foreign key
     *
     * @param non-empty-string  $name      Column name
     * @param string            $table     Referenced table, without prefix
     * @param non-empty-string  $column    Referenced column
     * @param ReferentialAction $on_delete What to do when the referenced row is removed
     * @param bool              $nullable  Can the column be null?
     */
    public function reference(
        string $name,
        string $table,
        string $column,
        ReferentialAction $on_delete = ReferentialAction::RESTRICT,
        bool $nullable = false
    ): self {
        $this->references[$name] = ['table' => $table, 'column' => $column, 'on_delete' => $on_delete];
        return $this->unsigned($name, $nullable);
    }

    /**
     * Integer
     *
     * @param non-empty-string $name     Column name
     * @param bool             $nullable Can the column be null?
     * @param ?int             $default  Default value
     */
    public function integer(string $name, bool $nullable = false, ?int $default = null): self
    {
        $this->addColumn(
            name: $name,
            type: Types::INTEGER,
            nullable: $nullable,
            default: $default
        );
        return $this;
    }

    /**
     * Integer, unsigned on MySQL
     *
     * @param non-empty-string $name     Column name
     * @param bool             $nullable Can the column be null?
     * @param ?int             $default  Default value
     */
    public function unsigned(string $name, bool $nullable = false, ?int $default = null): self
    {
        $this->addColumn(
            name: $name,
            type: Types::INTEGER,
            nullable: $nullable,
            default: $default
        )->setUnsigned(!$this->postgres);
        return $this;
    }

    /**
     * Small integer
     *
     * @param non-empty-string $name     Column name
     * @param bool             $nullable Can the column be null?
     * @param ?int             $default  Default value
     */
    public function small(string $name, bool $nullable = false, ?int $default = null): self
    {
        $this->addColumn(
            name: $name,
            type: Types::SMALLINT,
            nullable: $nullable,
            default: $default
        );
        return $this;
    }

    /**
     * Tiny integer on MySQL, small one on PostgreSQL that has no smaller type
     *
     * @param non-empty-string $name    Column name
     * @param ?int             $default Default value
     */
    public function tiny(string $name, ?int $default = null): self
    {
        $this->addColumn($name, Types::SMALLINT, default: $default);
        if (!$this->postgres) {
            $this->native_types[$name] = 'TINYINT';
        }
        return $this;
    }

    /**
     * Big integer
     *
     * @param non-empty-string $name     Column name
     * @param bool             $nullable Can the column be null?
     */
    public function big(string $name, bool $nullable = false): self
    {
        $this->addColumn($name, Types::BIGINT, $nullable);
        return $this;
    }

    /**
     * Boolean
     *
     * @param non-empty-string $name     Column name
     * @param bool             $nullable Can the column be null?
     * @param ?bool            $default  Default value
     */
    public function boolean(string $name, bool $nullable = false, ?bool $default = null): self
    {
        $this->addColumn(
            name: $name,
            type: Types::BOOLEAN,
            nullable: $nullable,
            default: $default
        );
        return $this;
    }

    /**
     * Fixed precision number
     *
     * @param non-empty-string $name      Column name
     * @param int              $precision Number of digits
     * @param int              $scale     Number of decimals
     * @param bool             $nullable  Can the column be null?
     */
    public function decimal(string $name, int $precision, int $scale, bool $nullable = false): self
    {
        $this->addColumn($name, Types::DECIMAL, $nullable)->setPrecision($precision)->setScale($scale);
        return $this;
    }

    /**
     * Version number, like 2.000
     *
     * @param non-empty-string $name     Column name
     * @param bool             $nullable Can the column be null?
     */
    public function version(string $name, bool $nullable = false): self
    {
        $this->decimal(name: $name, precision: 4, scale: 3, nullable: $nullable);
        if ($this->postgres) {
            $this->native_types[$name] = 'NUMERIC';
        }
        return $this;
    }

    /**
     * Characters string
     *
     * @param non-empty-string $name     Column name
     * @param int              $length   Maximum length
     * @param bool             $nullable Can the column be null?
     * @param ?string          $default  Default value
     * @param bool             $binary   Compare byte by byte on MySQL, as PostgreSQL does
     * @param bool             $fixed    Is the length always the same?
     */
    public function string(
        string $name,
        int $length,
        bool $nullable = false,
        ?string $default = null,
        bool $binary = false,
        bool $fixed = false
    ): self {
        $this->addColumn(
            name: $name,
            type: Types::STRING,
            nullable: $nullable,
            default: $default
        )
            ->setLength($length)
            ->setFixed($fixed)
            ->setCollation($this->getCollation($binary));
        return $this;
    }

    /**
     * Text, up to 64 KB on MySQL
     *
     * @param non-empty-string $name     Column name
     * @param bool             $nullable Can the column be null?
     * @param bool             $binary   Compare byte by byte on MySQL, as PostgreSQL does
     */
    public function text(string $name, bool $nullable = false, bool $binary = false): self
    {
        $this->addColumn($name, Types::TEXT, $nullable)
            ->setLength(self::TEXT_LENGTH)
            ->setCollation($this->getCollation($binary));
        return $this;
    }

    /**
     * Long text
     *
     * @param non-empty-string $name     Column name
     * @param bool             $nullable Can the column be null?
     */
    public function longText(string $name, bool $nullable = false): self
    {
        $this->addColumn($name, Types::TEXT, $nullable);
        return $this;
    }

    /**
     * JSON
     *
     * @param non-empty-string $name     Column name
     * @param bool             $nullable Can the column be null?
     */
    public function json(string $name, bool $nullable = false): self
    {
        $this->addColumn($name, Types::JSON, $nullable);
        return $this;
    }

    /**
     * Date
     *
     * @param non-empty-string $name     Column name
     * @param bool             $nullable Can the column be null?
     */
    public function date(string $name, bool $nullable = false): self
    {
        $this->addColumn($name, Types::DATE_IMMUTABLE, $nullable);
        return $this;
    }

    /**
     * Date and time
     *
     * @param non-empty-string $name     Column name
     * @param bool             $nullable Can the column be null?
     */
    public function datetime(string $name, bool $nullable = false): self
    {
        $this->addColumn($name, Types::DATETIME_IMMUTABLE, $nullable);
        if ($this->postgres) {
            //Doctrine would drop the fractional seconds
            $this->native_types[$name] = 'TIMESTAMP';
        }
        return $this;
    }

    /**
     * Primary key
     *
     * @param non-empty-string $column     Column name
     * @param non-empty-string ...$columns Other columns names
     */
    public function primary(string $column, string ...$columns): self
    {
        $this->primary_key = [$column, ...array_values($columns)];
        return $this;
    }

    /**
     * Unique values
     *
     * @param non-empty-list<non-empty-string> $columns Columns names
     * @param ?string                          $mysql   Index name on MySQL, defaults to the first column.
     *                                                  In both names, galette_ stands for the tables prefix.
     * @param ?string                          $pgsql   Index name on PostgreSQL, a constraint is used if missing
     */
    public function unique(array $columns, ?string $mysql = null, ?string $pgsql = null): self
    {
        $this->indexes[] = ['columns' => $columns, 'unique' => true, 'mysql' => $mysql, 'pgsql' => $pgsql];
        return $this;
    }

    /**
     * Index
     *
     * @param non-empty-list<non-empty-string> $columns Columns names
     * @param string                           $pgsql   Index name on PostgreSQL
     * @param ?string                          $mysql   Index name on MySQL, defaults to the first column.
     *                                                  In both names, galette_ stands for the tables prefix.
     */
    public function index(array $columns, string $pgsql, ?string $mysql = null): self
    {
        $this->indexes[] = ['columns' => $columns, 'unique' => false, 'mysql' => $mysql, 'pgsql' => $pgsql];
        return $this;
    }

    /**
     * Get a column, to change it
     *
     * @param string $name Column name
     */
    public function column(string $name): ColumnEditor
    {
        return $this->columns[$name];
    }

    /**
     * Change what happens when a referenced row is removed
     *
     * @param non-empty-string  $name      Column name
     * @param ReferentialAction $on_delete What to do
     */
    public function onDelete(string $name, ReferentialAction $on_delete): self
    {
        $this->references[$name]['on_delete'] = $on_delete;
        return $this;
    }

    /**
     * Get the table, without its foreign keys
     *
     * Doctrine adds an index to each foreign key of a table, even when another one already
     * covers it: foreign keys are created on their own, see getForeignKeys().
     */
    public function build(): Table
    {
        $editor = Table::editor()->setUnquotedName($this->getTableName($this->name));
        foreach (array_keys($this->columns) as $name) {
            $editor->addColumn($this->buildColumn($name));
        }
        if (isset($this->primary_key)) {
            $editor->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setUnquotedColumnNames(...$this->primary_key)->create()
            );
        }

        $editor->setIndexes(...$this->buildIndexes());
        foreach ($this->indexes as $index) {
            if ($this->isConstraint($index)) {
                $editor->addUniqueConstraint(
                    UniqueConstraint::editor()
                        ->setUnquotedName($this->getTableName($this->name) . '_' . implode('_', $index['columns']) . '_key')
                        ->setUnquotedColumnNames(...$index['columns'])
                        ->create()
                );
            }
        }

        if (!$this->postgres) {
            $editor->setOptions([
                'engine'    => 'InnoDB',
                'charset'   => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_520_ci'
            ]);
        }

        return $editor->create();
    }

    /**
     * Get the foreign keys of the table
     *
     * @return list<ForeignKeyConstraint>
     */
    public function getForeignKeys(): array
    {
        $foreign_keys = [];
        foreach (array_keys($this->references) as $position => $name) {
            $foreign_keys[] = $this->buildForeignKey($name, $position + 1);
        }
        return $foreign_keys;
    }

    /**
     * Add a column
     *
     * @param non-empty-string     $name     Column name
     * @param string               $type     One of Types constants
     * @param bool                 $nullable Can the column be null?
     * @param bool|int|string|null $default  Default value
     */
    private function addColumn(
        string $name,
        string $type,
        bool $nullable = false,
        bool|int|string|null $default = null
    ): ColumnEditor {
        return $this->columns[$name] = Column::editor()
            ->setUnquotedName($name)
            ->setTypeName($type)
            ->setNotNull(!$nullable)
            ->setDefaultValue($default);
    }

    /**
     * Get a table name, with its prefix
     *
     * @param string $name Table name, without prefix
     *
     * @return non-empty-string
     */
    private function getTableName(string $name): string
    {
        $table = $this->prefix . $name;
        if ($table === '') {
            throw new \LogicException('A table must have a name');
        }
        return $table;
    }

    /**
     * Get the collation of a column, null for the one of its table
     *
     * @param bool $binary Compare byte by byte?
     *
     * @return ?non-empty-string
     */
    private function getCollation(bool $binary): ?string
    {
        return $binary && !$this->postgres ? self::BINARY_COLLATION : null;
    }

    /**
     * Build a column
     *
     * @param string $name Column name
     */
    private function buildColumn(string $name): Column
    {
        $column = $this->columns[$name]->create();
        if (!isset($this->native_types[$name])) {
            return $column;
        }

        $definition = $this->native_types[$name];
        if ($column->getDefault() !== null) {
            $definition .= ' DEFAULT ' . (int)$column->getDefault();
        }
        return $this->columns[$name]
            ->setColumnDefinition($definition . ($column->getNotnull() ? ' NOT NULL' : ' NULL'))
            ->create();
    }

    /**
     * Is a unique index a constraint?
     *
     * @param array{unique: bool, pgsql: ?string, ...} $index Index
     */
    private function isConstraint(array $index): bool
    {
        return $this->postgres && $index['unique'] && $index['pgsql'] === null;
    }

    /**
     * Build indexes
     *
     * @return list<Index>
     */
    private function buildIndexes(): array
    {
        $indexes = [];
        $indexed = isset($this->primary_key) ? [$this->primary_key[0]] : [];
        foreach ($this->indexes as $index) {
            $indexed[] = $index['columns'][0];
            if ($this->isConstraint($index)) {
                continue;
            }
            $name = ($this->postgres ? $index['pgsql'] : $index['mysql']) ?? $index['columns'][0];
            $indexes[] = $this->buildIndex($name, $index['columns'], $index['unique']);
        }

        if (!$this->postgres) {
            //MySQL needs an index on foreign keys, and creates the missing ones; PostgreSQL does not
            foreach (array_diff(array_keys($this->references), $indexed) as $column) {
                $indexes[] = $this->buildIndex($column, [$column], unique: false);
            }
        }

        return $indexes;
    }

    /**
     * Build an index
     *
     * @param string                           $name    Index name, galette_ stands for the tables prefix
     * @param non-empty-list<non-empty-string> $columns Columns names
     * @param bool                             $unique  Is the index unique?
     */
    private function buildIndex(string $name, array $columns, bool $unique): Index
    {
        $name = str_replace('galette_', $this->prefix, $name);
        if ($name === '') {
            throw new \LogicException('An index must have a name');
        }
        return Index::editor()
            ->setUnquotedName($name)
            ->setType($unique ? IndexType::UNIQUE : IndexType::REGULAR)
            ->setUnquotedColumnNames(...$columns)
            ->create();
    }

    /**
     * Build a foreign key, with the name the database engine would give it
     *
     * @param non-empty-string $name     Column name
     * @param int              $position Position of the foreign key in the table, from 1
     */
    private function buildForeignKey(string $name, int $position): ForeignKeyConstraint
    {
        $reference = $this->references[$name];
        $table = $this->getTableName($this->name);
        return ForeignKeyConstraint::editor()
            ->setUnquotedName($this->postgres ? $table . '_' . $name . '_fkey' : $table . '_ibfk_' . $position)
            ->setUnquotedReferencingColumnNames($name)
            ->setUnquotedReferencedTableName($this->getTableName($reference['table']))
            ->setUnquotedReferencedColumnNames($reference['column'])
            ->setOnUpdateAction(ReferentialAction::CASCADE)
            ->setOnDeleteAction($reference['on_delete'])
            ->create();
    }
}
