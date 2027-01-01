<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\IO;

use Galette\Access\AccessControl;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\Plugins;
use Galette\Core\Plugins\ExportableTable;
use Galette\Core\Plugins\ExportableTablesProviderInterface;
use Galette\DynamicFields\DynamicField;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Entity\Document;
use Galette\Entity\DynamicFieldsHandle;
use Galette\Entity\FieldsConfig;
use Galette\Entity\Group;
use Galette\Entity\PaymentType;
use Galette\Entity\PdfModel;
use Galette\Entity\ScheduledPayment;
use Galette\Entity\Social;
use Galette\Entity\Status;
use Galette\Entity\Texts;
use Galette\Entity\Title;
use Galette\Entity\Transaction;
use Galette\Repository\DynamicFieldsSet;
use Laminas\Db\Metadata\Source\Factory;
use Laminas\Db\Sql\Select;

/**
 * Tables CSV exports
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class TablesCsv extends CsvOut
{
    /**
     * Management data tables, and the permission required on all groups to export each one, if any;
     * any other table cannot be exported, but those plugins declare
     */
    private const array TABLES = [
        Adherent::TABLE => 'member:read',
        Status::TABLE => null,
        Title::TABLE => null,
        Social::TABLE => 'member:read',
        Adherent::PARENTS_TABLE => 'member:read',
        Contribution::TABLE => 'contribution:read',
        ContributionsTypes::TABLE => null,
        Transaction::TABLE => 'transaction:read',
        ScheduledPayment::TABLE => 'contribution:read',
        PaymentType::TABLE => null,
        Group::TABLE => 'group:read',
        Group::GROUPSUSERS_TABLE => 'group:read',
        Group::GROUPSMANAGERS_TABLE => 'group:read',
        DynamicField::TABLE => null,
        DynamicFieldsHandle::TABLE => null, //depends on the form, see FORMS
        Document::TABLE => null, //depends on documents visibility
        Texts::TABLE => 'config:templates',
        PdfModel::TABLE => 'config:templates'
    ];

    /** Permission required on all groups to export dynamic fields values of each form */
    private const array FORMS = [
        'adh' => 'member:read',
        'contrib' => 'contribution:read',
        'trans' => 'transaction:read',
        'prefs' => 'config:preferences'
    ];

    /** Columns that are never exported, per table */
    private const array EXCLUDED_COLUMNS = [
        Adherent::TABLE => ['mdp_adh']
    ];

    /**
     * Default constructor
     *
     * @param Db            $zdb           Db instance
     * @param Login         $login         Login instance
     * @param FieldsConfig  $fields_config FieldsConfig instance
     * @param AccessControl $accessControl Access control service
     * @param Plugins       $plugins       Plugins instance
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly FieldsConfig $fields_config,
        private readonly AccessControl $accessControl,
        private readonly Plugins $plugins
    ) {
        parent::__construct();
    }

    /**
     * Get tables the current user can export
     *
     * @return array<string> prefixed names
     */
    public function getTables(): array
    {
        $tables = array_filter(
            self::TABLES + array_map(
                static fn(ExportableTable $table): string => $table->permission,
                $this->getPluginsTables()
            ),
            $this->isGrantedOnAll(...)
        );
        if (!$this->isMemberColumnVisible('parent_id')) {
            //links to parents follow the visibility of the field that names them
            unset($tables[Adherent::PARENTS_TABLE]);
        }
        return array_map(static fn(string $table): string => PREFIX_DB . $table, array_keys($tables));
    }

    /**
     * Get tables plugins declare
     *
     * @return array<string, ExportableTable> Tables, indexed by name without prefix
     */
    private function getPluginsTables(): array
    {
        $tables = [];
        foreach ($this->plugins->getProviders(ExportableTablesProviderInterface::class) as $plugin) {
            foreach ($plugin->getExportableTables() as $table) {
                $tables[$table->name] = $table;
            }
        }
        return array_diff_key($tables, self::TABLES);
    }

    /**
     * Is a permission granted on all groups? Tables are exported as a whole.
     *
     * @param ?string $permission Permission name; null if none is required
     */
    private function isGrantedOnAll(?string $permission): bool
    {
        return $permission === null || $this->accessControl->getGroupScope($permission) === null;
    }

    /**
     * Get name of the file a table is exported to
     *
     * @param string $table Prefixed name, one of those from getTables()
     */
    public function getTableFilename(string $table): string
    {
        return $table . '_table.csv';
    }

    /**
     * Get select on data of a table the current user can export
     *
     * @param string $table Prefixed name, one of those from getTables()
     */
    public function getSelect(string $table): Select
    {
        $name = substr($table, strlen(PREFIX_DB));
        $metadata = Factory::createSourceFromAdapter($this->zdb->db);

        $select = $this->zdb->select($name);
        $columns = [];
        foreach ($metadata->getColumns($table) as $column) {
            $columns[(int)$column->getOrdinalPosition()] = $column->getName();
        }
        //MySQL does not list columns in the table order
        ksort($columns);
        $select->columns($this->getColumns($name, $columns));

        //order on primary key: rows order is not guaranteed otherwise
        foreach ($metadata->getConstraints($table) as $constraint) {
            if ($constraint->isPrimaryKey()) {
                $select->order($constraint->getColumns());
            }
        }

        if ($name === DynamicFieldsHandle::TABLE) {
            //0 is not a valid id: no value if there are no accessible fields
            $select->where->in(DynamicField::PK, [0, ...$this->getDynamicFieldsIds()]);
        } elseif ($name === Document::TABLE) {
            $denied = $this->getDeniedVisibilities();
            if (count($denied) > 0) {
                $select->where->notIn('visible', $denied);
            }
        }

        return $select;
    }

    /**
     * Get columns of a table the current user can export
     *
     * @param string        $name    Table name, without prefix
     * @param array<string> $columns All table columns
     *
     * @return array<string>
     */
    private function getColumns(string $name, array $columns): array
    {
        $excluded = self::EXCLUDED_COLUMNS[$name] ?? $this->getPluginsTables()[$name]->excluded_columns ?? [];
        $columns = array_diff($columns, $excluded);
        if ($name === Adherent::TABLE) {
            $columns = array_filter($columns, $this->isMemberColumnVisible(...));
        }
        return array_values($columns);
    }

    /**
     * Can current user see a column of the members table? Same rules as members export.
     *
     * @param string $column Column name
     */
    private function isMemberColumnVisible(string $column): bool
    {
        $visibility = (int)($this->fields_config->getVisibilities()[$column] ?? FieldsConfig::NOBODY);
        if ($visibility === FieldsConfig::NOBODY && in_array($column, [Adherent::PK, 'parent_id'], strict: true)) {
            //links between rows are kept
            $visibility = FieldsConfig::MANAGER;
        }
        return FieldsConfig::isGranted($visibility, $this->login->getAccessLevel());
    }

    /**
     * Get ids of the dynamic fields the current user can see
     *
     * @return array<int>
     */
    private function getDynamicFieldsIds(): array
    {
        $fieldset = new DynamicFieldsSet($this->zdb, $this->login);
        $ids = [];
        foreach (array_keys(array_filter(self::FORMS, $this->isGrantedOnAll(...))) as $form_name) {
            foreach ($fieldset->getList($form_name) as $field) {
                $ids[] = (int)$field->getId();
            }
        }
        return $ids;
    }

    /**
     * Get documents visibilities the current user has no access to. Same rules as documents list:
     * administrators see documents nobody else can.
     *
     * @return array<int>
     */
    private function getDeniedVisibilities(): array
    {
        $access_level = $this->login->getAccessLevel();
        $denied = array_values(array_filter(
            [FieldsConfig::ADMIN, FieldsConfig::STAFF, FieldsConfig::MANAGER],
            static fn(int $visibility): bool => !FieldsConfig::isGranted($visibility, $access_level)
        ));
        return $denied === [] ? [] : [FieldsConfig::NOBODY, ...$denied];
    }
}
