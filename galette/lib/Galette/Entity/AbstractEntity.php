<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Entity;

use Analog\Analog;
use Galette\Core\Logs;
use ArrayObject;
use Galette\Core\Db;
use Galette\Entity\Attributes\Column;
use Galette\Entity\DTO\ColumnMapping;
use Galette\Exception\EntityException;
use Galette\Helpers\ChecksHelper;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;
use Throwable;

/**
 * Abstract entity class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
abstract class AbstractEntity
{
    use ChecksHelper;

    /**
     * Database table name
     * MUST be overridden in child classes
     */
    public const string TABLE = '';

    /**
     * Primary key field name
     * MUST be overridden in child classes
     */
    public const string PK = '';

    //must be declared in child class with the appropriate Column attribute
    protected int $id;

    /** @var array<string> */
    protected array $errors = [];

    /**
     * Constructor
     *
     * @param Db $zdb Database instance
     */
    public function __construct(protected readonly Db $zdb)
    {
    }

    /**
     * Get id
     */
    public function getId(): int
    {
        return $this->id;
    }

    /**
     * Get Entity table name.
     * Must be defined in child class as TABLE constant.
     *
     * @return non-empty-string
     */
    public function getTableName(): string
    {
        if (static::TABLE === '') {
            throw new EntityException(
                sprintf('Constant TABLE must be defined in %s', static::class)
            );
        }
        return static::TABLE;
    }

    /**
     * Save entity (insert or update)
     */
    public function save(): bool
    {
        if (isset($this->id) && $this->id > 0) {
            return $this->update();
        }
        return $this->insert();
    }

    /**
     * Instructions to be processed before insert
     */
    protected function preInsert(): bool
    {
        //to be overridden in child class if needed
        return true;
    }

    /**
     * Insert in database
     */
    private function insert(): bool
    {
        $zdb = $this->zdb;
        $data = [];
        try {
            $zdb->beginTransaction();

            if (!$this->preInsert()) {
                $zdb->rollBack();
                Analog::log('preInsert failed!', Analog::ERROR);
                return false;
            }

            //collected once preInsert() had a chance to change values
            $data = $this->toColumnData(ColumnMapping::SCOPE_INSERT);
            unset($data['id'], $data[static::PK]);

            $added = $zdb->dbal->insert(PREFIX_DB . static::TABLE, $this->quoteColumns($data));
            if ($added < 1) {
                $zdb->rollBack();
                Analog::log('Insert failed', Analog::ERROR);
                return false;
            }
            $this->id = $zdb->getLastGeneratedValue($this);

            if (!$this->postInsert()) {
                $zdb->rollBack();
                Analog::log('postInsert failed!', Analog::ERROR);
                return false;
            }

            $zdb->commit();
            return true;
        } catch (Throwable $e) {
            $zdb->rollBack();
            //column names only: values may hold passwords, tokens or personal data
            $msg = sprintf(
                'An error occurred inserting %s, columns: %s',
                static::class,
                implode(', ', array_keys($data))
            );
            Logs::exception($e, $msg);
            throw new EntityException($msg, $e->getCode(), $e);
        }
    }

    /**
     * Instructions to be processed after insert
     */
    protected function postInsert(): bool
    {
        //to be overridden in child class if needed
        return true;
    }

    /**
     * Load an entity from its PK
     */
    public function load(int $id): static
    {
        $zdb = $this->zdb;
        try {
            $query = $zdb->qb()
                ->select('*')
                ->from(PREFIX_DB . static::TABLE)
                ->where(static::PK . ' = :id')
                ->setParameter('id', $id);

            $results = $zdb->rows($query);
            $res = $results->current()
                ?? throw new RuntimeException(sprintf('%s #%s does not exist', static::class, $id));

            $this->loadFromRS($res);
        } catch (Throwable $e) {
            $msg = sprintf(
                "An error occurred loading %s #%s Message:\n%s",
                static::class,
                $id,
                $e->getMessage()
            );
            Logs::exception($e, sprintf('An error occurred loading %s #%s', static::class, $id));
            throw new EntityException($msg, $e->getCode(), $e);
        }

        return $this;
    }

    /**
     * Load entity from a db ResultSet
     *
     * @param ArrayObject<string, int|string> $rs ResultSet
     */
    public function loadFromRS(ArrayObject $rs): static
    {
        $reflection = new ReflectionClass($this);
        $data = $this->getColumnMapping(ColumnMapping::SCOPE_NONE);

        $this->id = (int)$rs->{static::PK};
        if (property_exists($this, static::PK)) {
            $this->{static::PK} = $this->id;
        }
        unset($data['id'], $data[static::PK]);
        foreach ($data as $property => $column) {
            $prop = $reflection->getProperty($property);
            /** @var ReflectionNamedType $type */
            $type = $prop->getType();
            $prop->setValue($this, $this->fromDbValue($rs->{$column->columnName}, $type));
        }

        return $this;
    }

    /**
     * Instructions to be processed before update
     */
    protected function preUpdate(): bool
    {
        //to be overridden in child class if needed
        return true;
    }

    /**
     * Update in database
     */
    private function update(): bool
    {
        $zdb = $this->zdb;
        $data = [];
        try {
            $zdb->beginTransaction();
            if (!$this->preUpdate()) {
                Analog::log('preUpdate failed!', Analog::ERROR);
                $zdb->rollBack();
                return false;
            }
            //collected once preUpdate() had a chance to change values
            $data = $this->toColumnData(ColumnMapping::SCOPE_UPDATE);
            unset($data['id'], $data[static::PK]);

            $zdb->dbal->update(
                PREFIX_DB . static::TABLE,
                $this->quoteColumns($data),
                [static::PK => $this->id ?? $this->{static::PK}]
            );

            if (!$this->postUpdate()) {
                Analog::log('postUpdate failed!', Analog::ERROR);
                $zdb->rollBack();
                return false;
            }

            $zdb->commit();
            return true;
        } catch (Throwable $e) {
            $zdb->rollBack();
            //column names only: values may hold passwords, tokens or personal data
            $msg = sprintf(
                'An error occurred updating %s, columns: %s',
                static::class,
                implode(', ', array_keys($data))
            );
            Logs::exception($e, $msg);
            throw new EntityException($msg, $e->getCode(), $e);
        }
    }

    /**
     * Instructions to be processed after update
     */
    protected function postUpdate(): bool
    {
        //to be overridden in child class if needed
        return true;
    }

    /**
     * Instructions to be processed before delete
     */
    protected function preDelete(): bool
    {
        //to be overridden in child class if needed
        return true;
    }

    /**
     * Update in database
     */
    public function delete(): bool
    {
        $zdb = $this->zdb;
        $id = $this->id ?? $this->{static::PK};
        try {
            $zdb->beginTransaction();

            if (!$this->preDelete()) {
                $zdb->rollBack();
                Analog::log('preDelete failed!', Analog::ERROR);
                return false;
            }

            $zdb->dbal->delete(PREFIX_DB . static::TABLE, [static::PK => $id]);

            if (!$this->postDelete()) {
                $zdb->rollBack();
                Analog::log('postDelete failed!', Analog::ERROR);
                return false;
            }

            $zdb->commit();
            return true;
        } catch (Throwable $e) {
            $zdb->rollBack();
            $msg = sprintf(
                'Unable to delete %s #%s',
                static::class,
                $id
            );
            Logs::exception($e, $msg);
            throw new EntityException($msg, $e->getCode(), $e);
        }
    }

    /**
     * Instructions to be processed after delete
     */
    protected function postDelete(): bool
    {
        //to be overridden in child class if needed
        return true;
    }

    /**
     * Get mapped columns information from entity properties using #[Column] attribute.
     *
     * @param int $scope ColumnMapping::SCOPE_*
     * @return array<string, ColumnMapping> Array of ColumnMapping objects indexed by property name
     */
    private function getColumnMapping(int $scope): array
    {
        $reflection = new ReflectionClass($this);
        $data = [];

        foreach ($reflection->getProperties() as $prop) {
            if ($prop->isStatic()) {
                continue;
            }

            // Check if property has #[Column] attribute
            $attributes = $prop->getAttributes(Column::class);
            if (empty($attributes)) {
                continue;
            }

            /** @var Column $column */
            $column = $attributes[0]->newInstance();

            if (!$this->shouldIncludeColumn($column, $scope)) {
                continue;
            }

            /** @var ReflectionNamedType $php_type */
            $php_type = $prop->getType();
            $type = $this->getColumnType($column, $php_type->getName());

            $data[$prop->getName()] = new ColumnMapping(
                propertyName: $prop->getName(),
                columnName: $column->getColumnName($prop->getName()),
                value: $prop->isInitialized($this) ? $prop->getValue($this) : null,
                type: $type
            );
        }

        return $data;
    }

    /**
     * Check if column should be included based on scope
     */
    private function shouldIncludeColumn(Column $column, int $scope): bool
    {
        return match ($scope) {
            ColumnMapping::SCOPE_INSERT => $column->insertable,
            ColumnMapping::SCOPE_UPDATE => $column->updatable,
            ColumnMapping::SCOPE_ALL => $column->insertable || $column->updatable,
            default => true
        };
    }

    /**
     * Get column type, validating that it matches property type
     *
     * @return Column::TYPE_*
     *
     * @throws EntityException when types do not match, or are not a column type
     */
    private function getColumnType(Column $column, string $type): string
    {
        $column_type = $column->getType() ?? $type;
        if ($column_type !== $type) {
            throw new EntityException(
                sprintf(
                    'Property type %s does not match type on Column %s',
                    $type,
                    $column->getType()
                )
            );
        }

        return match ($type) {
            Column::TYPE_STRING,
            Column::TYPE_INT,
            Column::TYPE_BOOL,
            Column::TYPE_DATE,
            Column::TYPE_DATETIME,
            Column::TYPE_TIMESTAMP,
            Column::TYPE_FLOAT,
            Column::TYPE_JSON => $type,
            default => throw new EntityException(sprintf('Property type %s is not a column type', $type)),
        };
    }

    /**
     * Get property values mapped to their database column names.
     * Used for INSERT/UPDATE/DELETE operations.
     *
     * @param int $scope ColumnMapping::SCOPE_*
     * @return array<string, mixed> Array of column_name => value (e.g., ['nom_colonne' => 'valeur'])
     */
    private function toColumnData(int $scope): array
    {
        $mappings = $this->getColumnMapping($scope);
        $data = [];
        foreach ($mappings as $mapping) {
            $data[$mapping->columnName] = $this->toDbValue($mapping->value);
        }
        return $data;
    }

    /**
     * Quote column names, they may be reserved words
     *
     * @param array<string, mixed> $data Values, by column name
     *
     * @return array<string, mixed>
     */
    private function quoteColumns(array $data): array
    {
        $quoted = [];
        foreach ($data as $column => $value) {
            $quoted[$this->zdb->dbal->quoteSingleIdentifier($column)] = $value;
        }
        return $quoted;
    }

    /**
     * Convert a database value to the type of the property it is loaded in.
     *
     * Drivers return booleans and numbers in various forms (native types,
     * strings when fetches are stringified, 't'/'f' from PostgreSQL),
     * while properties are strictly typed.
     *
     * @param mixed               $value Raw database value
     * @param ReflectionNamedType $type  Property type
     */
    private function fromDbValue(mixed $value, ReflectionNamedType $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type->getName()) {
            'bool' => in_array($value, [true, 1, '1', 't', 'true'], strict: true),
            'int' => (int)$value,
            'float' => (float)$value,
            default => $value
        };
    }

    /**
     * Convert a property value to a value both database engines accept.
     *
     * A false boolean would be sent as an empty string, which neither
     * MySQL integer columns nor PostgreSQL boolean ones accept.
     *
     * @param mixed $value Property value
     */
    private function toDbValue(mixed $value): mixed
    {
        if (!is_bool($value)) {
            return $value;
        }
        return $this->zdb->boolValue($value);
    }
}
