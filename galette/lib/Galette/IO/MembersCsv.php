<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\IO;

use Galette\Access\AccessControl;
use DI\Attribute\Inject;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Entity\Status;
use Galette\Entity\Adherent;
use Galette\Entity\Group;
use Galette\Entity\Title;
use Galette\DynamicFields\Boolean;
use Galette\DynamicFields\DynamicField;
use Galette\Repository\DynamicFieldsSet;
use Galette\Features\AccessControlled;
use Galette\Repository\Groups;
use Galette\Repository\Titles;
use Galette\Repository\Members;
use Galette\Entity\FieldsConfig;
use Galette\Filters\MembersList;

/**
 * Members CSV exports
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class MembersCsv extends CsvOut
{
    use AccessControlled;

    /**
     * Default constructor
     *
     * @param Db                  $zdb            Db instance
     * @param Login               $login          Login instance
     * @param FieldsConfig        $fields_config  FieldsConfig instance
     * @param array<string,mixed> $members_fields Members fields configuration
     * @param Status              $status         Status entity instance
     * @param ObjectFactory       $factory        Objects factory
     * @param AccessControl       $accessControl  Access control service
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly FieldsConfig $fields_config,
        #[Inject("members_fields")]
        private readonly array $members_fields,
        private readonly Status $status,
        private readonly ObjectFactory $factory,
        private readonly AccessControl $accessControl
    ) {
        parent::__construct();
        $this->setExportFileName(__('filtered_memberslist') . '.csv');
    }

    /**
     * Get access control service
     */
    protected function getAccessControl(): AccessControl
    {
        return $this->accessControl;
    }

    /**
     * Export members CSV
     *
     * @param MembersList $filters Current filters
     */
    public function exportMembers(MembersList $filters): void
    {
        $export_fields = $this->getExportFields();

        [$fields, $labels] = $this->getMembersColumns($export_fields);

        $groups_fields = $this->getGroupsFields($export_fields, $labels);

        $fieldset = new DynamicFieldsSet($this->zdb, $this->login);
        $dynamic_fields = $this->getDynamicFields($fieldset, $export_fields);

        $members = $this->factory->make(Members::class, ['login' => $this->login, 'filters' => $filters]);
        $members_list = $members->getArrayList(
            ids: $filters->selected,
            orderby: null,
            with_photos: false,
            as_members: false,
            fields: $fields,
            export: true,
            permission: 'member:export'
        );

        if (!is_array($members_list)) {
            //no valid member selected
            $members_list = [];
        }
        $ids = array_map(fn($member) => (int)$member->{Adherent::PK}, $members_list);
        $members_lists = $this->getMembersLists(
            ids: $ids,
            groups_fields: $groups_fields,
            export_fields: $export_fields,
            labels: $labels
        );
        $members_dynamics = $fieldset->getValuesFor('adh', $ids, array_keys($dynamic_fields));

        $dynamic_columns = $this->getDynamicColumns($dynamic_fields, $members_dynamics, $labels);

        $columns = [...$fields, ...array_keys($members_lists), ...array_keys($dynamic_columns)];

        $statuses = $this->status->getList();

        $t = new Titles($this->zdb);
        $titles = $t->getList();

        foreach ($members_list as &$member) {
            $this->setExportedValues(member: $member, statuses: $statuses, titles: $titles);

            foreach ($members_lists as $k => $values) {
                $member->$k = implode(CsvIn::GROUPS_SEPARATOR, $values[(int)$member->{Adherent::PK}] ?? []);
            }

            foreach ($dynamic_columns as $k => [$field, $pos]) {
                $value = $members_dynamics[(int)$field->getId()][(int)$member->{Adherent::PK}][$pos] ?? null;
                if ($value === null && $pos === 0 && $field instanceof Boolean) {
                    //unchecked booleans are not stored
                    $value = '0';
                }
                $member->$k = $value === null ? '' : DynamicFieldsSet::getTextValue($field, $value);
            }

            //only exported columns, in labels order; query may have retrieved others
            $row = [];
            foreach ($columns as $column) {
                $row[$column] = $member->$column ?? '';
            }
            $member = $row;
        }
        unset($member);

        $this->writeExport($members_list, $labels);
    }

    /**
     * Get fields to export from local configuration, if any
     */
    private function getExportFields(): mixed
    {
        $export_fields = null;
        if (file_exists(GALETTE_CONFIG_PATH . 'local_export_fields.inc.php')) {
            include GALETTE_CONFIG_PATH . 'local_export_fields.inc.php';
            //@phpstan-ignore variable.undefined
            $export_fields = $fields;
        }
        return $export_fields;
    }

    /**
     * Is a field excluded from export by local configuration?
     *
     * @param mixed  $export_fields Fields to export from local configuration
     * @param string $field         Field name
     */
    private function isNotExported(mixed $export_fields, string $field): bool
    {
        return $export_fields !== null && is_array($export_fields) && !in_array($field, $export_fields);
    }

    /**
     * Get members fields to export, and their labels
     *
     * @param mixed $export_fields Fields to export from local configuration
     *
     * @return array{0: array<string>, 1: array<string>}
     */
    private function getMembersColumns(mixed $export_fields): array
    {
        // fields visibility
        $fc = $this->fields_config;
        $visibles = $fc->getVisibilities();
        //the identifier links exported rows to others
        if ($visibles['id_adh'] == FieldsConfig::NOBODY) {
            $visibles['id_adh'] = FieldsConfig::MANAGER;
        }
        $access_level = $this->login->getAccessLevel();
        $fields = [];
        $labels = [];
        foreach ($this->members_fields as $k => $f) {
            // skip fields blacklisted for export
            if (
                $k === 'mdp_adh'
                || !FieldsConfig::isColumn($f)
                || $this->isNotExported($export_fields, $k)
            ) {
                continue;
            }

            // skip fields according to access control
            if (!FieldsConfig::isGranted((int)$visibles[$k], $access_level)) {
                continue;
            }

            $fields[] = $k;
            $labels[] = $f['label'];
        }
        return [$fields, $labels];
    }

    /**
     * Get groups pseudo fields to export, same names and format as import
     *
     * @param mixed         $export_fields Fields to export from local configuration
     * @param array<string> $labels        Columns labels
     *
     * @return array<string, string> Groups tables, per pseudo field
     */
    private function getGroupsFields(mixed $export_fields, array &$labels): array
    {
        $groups_fields = [];
        $groups_columns = [
            CsvIn::GROUPS_FIELD         => [Group::GROUPSUSERS_TABLE, _T('Groups')],
            CsvIn::MANAGED_GROUPS_FIELD => [Group::GROUPSMANAGERS_TABLE, _T('Managed groups')]
        ];
        foreach ($groups_columns as $k => [$table, $label]) {
            if ($this->isNotExported($export_fields, $k)) {
                continue;
            }
            $groups_fields[$k] = $table;
            $labels[] = $label;
        }
        return $groups_fields;
    }

    /**
     * Get values of pseudo fields that hold a list: groups, then parents
     *
     * @param array<int>            $ids           Members ids
     * @param array<string, string> $groups_fields Groups pseudo fields and their table
     * @param mixed                 $export_fields Fields to export from local configuration
     * @param array<string>         $labels        Columns labels
     *
     * @return array<string, array<int, array<int|string>>> Values per pseudo field and member id
     */
    private function getMembersLists(array $ids, array $groups_fields, mixed $export_fields, array &$labels): array
    {
        $members_lists = array_replace(
            array_fill_keys(array_keys($groups_fields), []),
            $this->getMembersGroups($ids, $groups_fields)
        );
        if ($this->exportsParents($export_fields)) {
            $labels[] = _T('Parents');
            $members_lists[CsvIn::PARENTS_FIELD] = $this->getMembersParents($ids);
        }
        return $members_lists;
    }

    /**
     * Is the parents pseudo field exported? Same name and format as import.
     *
     * It follows the visibility of the field that names parents in fields configuration;
     * as the identifier, it is kept for those who manage members when nobody can see it.
     *
     * @param mixed $export_fields Fields to export from local configuration; parent_id is the former name
     */
    private function exportsParents(mixed $export_fields): bool
    {
        $visibility = (int)$this->fields_config->getVisibilities()['parent_id'];
        if ($visibility === FieldsConfig::NOBODY) {
            $visibility = FieldsConfig::MANAGER;
        }
        return FieldsConfig::isGranted($visibility, $this->login->getAccessLevel())
            && (
                !$this->isNotExported($export_fields, CsvIn::PARENTS_FIELD)
                || !$this->isNotExported($export_fields, 'parent_id')
            );
    }

    /**
     * Get identifiers of the parents of members, the one attached first comes first
     *
     * @param array<int> $ids Members ids
     *
     * @return array<int, list<int>> Parents identifiers per member id
     */
    private function getMembersParents(array $ids): array
    {
        $members_parents = [];
        if (count($ids) === 0) {
            return $members_parents;
        }

        $select = $this->zdb->select(Adherent::PARENTS_TABLE);
        $select->columns([Adherent::PK, 'id_parent'])
            ->where([Adherent::PK => $ids])
            ->order(['creation_date ASC', 'id_parent ASC']);
        foreach ($this->zdb->execute($select) as $row) {
            $members_parents[(int)$row->{Adherent::PK}][] = (int)$row->id_parent;
        }
        return $members_parents;
    }

    /**
     * Get dynamic fields the current user can see, same names as import
     *
     * @param DynamicFieldsSet $fieldset      Dynamic fields set
     * @param mixed            $export_fields Fields to export from local configuration
     *
     * @return array<int, DynamicField>
     */
    private function getDynamicFields(DynamicFieldsSet $fieldset, mixed $export_fields): array
    {
        $dynamic_fields = [];
        foreach ($fieldset->getList('adh') as $field) {
            if (!$field->hasData() || $this->isNotExported($export_fields, 'dynfield_' . $field->getId())) {
                continue;
            }
            $dynamic_fields[(int)$field->getId()] = $field;
        }
        return $dynamic_fields;
    }

    /**
     * Get dynamic fields columns: one column per occurrence of repeatable fields,
     * as many as the exported members use
     *
     * @param array<int, DynamicField>                   $dynamic_fields   Exported dynamic fields
     * @param array<int, array<int, array<int, string>>> $members_dynamics Dynamic fields values of exported members
     * @param array<string>                              $labels           Columns labels
     *
     * @return array<string, array{0: DynamicField, 1: int}>
     */
    private function getDynamicColumns(array $dynamic_fields, array $members_dynamics, array &$labels): array
    {
        $dynamic_columns = [];
        foreach ($dynamic_fields as $fid => $field) {
            $label = __($field->getName());
            if (!$field->isRepeatable()) {
                $dynamic_columns['dynfield_' . $fid] = [$field, 0];
                $labels[] = $label;
                continue;
            }

            $occurrences = max([1, ...array_map(count(...), $members_dynamics[$fid] ?? [])]);
            if ($field->getRepeat() > 0) {
                $occurrences = min($occurrences, $field->getRepeat());
            }
            for ($i = 1; $i <= $occurrences; $i++) {
                $dynamic_columns['dynfield_' . $fid . '_' . $i] = [$field, $i - 1];
                //TRANS: %1$s is a dynamic field name, %2$s the occurrence number
                $labels[] = sprintf(_T('%1$s (occurrence %2$s)'), $label, (string)$i);
            }
        }
        return $dynamic_columns;
    }

    /**
     * Set textual values of an exported member: status, title, dates, gender and booleans
     *
     * @param object             $member   Exported member
     * @param array<int, string> $statuses Statuses
     * @param array<int, Title>  $titles   Titles
     */
    private function setExportedValues(object $member, array $statuses, array $titles): void
    {
        if (isset($member->id_statut)) {
            //add textual status
            $member->id_statut = $statuses[$member->id_statut];
        }

        if (isset($member->titre_adh)) {
            //add textuel title
            $member->titre_adh = $titles[$member->titre_adh]->short;
        }

        //handle dates
        foreach (['date_crea_adh', 'date_modif_adh', 'date_echeance', 'ddn_adh'] as $date) {
            if (isset($member->$date)) {
                $member->$date = $this->getExportedDate($member->$date);
            }
        }

        if (isset($member->sexe_adh)) {
            //handle gender; unknown values are kept
            $gender = $member->sexe_adh;
            $member->sexe_adh = match (true) {
                $gender == Adherent::MAN => _T("Man"),
                $gender == Adherent::WOMAN => _T("Woman"),
                $gender == Adherent::NC => _T("Unspecified"),
                default => $gender,
            };
        }

        //handle booleans
        foreach (['activite_adh', 'bool_admin_adh', 'bool_exempt_adh', 'bool_display_info'] as $bool) {
            if (isset($member->$bool)) {
                $member->$bool = ($member->$bool) ? _T("Yes") : _T("No");
            }
        }
    }

    /**
     * Get groups full names of members, limited to groups current user manages
     * if they are not admin nor staff
     *
     * @param array<int>            $ids    Members ids
     * @param array<string, string> $fields Groups pseudo fields and their table
     *
     * @return array<string, array<int, array<string>>> full names per field and member id
     */
    private function getMembersGroups(array $ids, array $fields): array
    {
        $members_groups = [];
        if (count($ids) === 0 || count($fields) === 0) {
            return $members_groups;
        }

        //null when every group can be read
        $managed = $this->getGroupScope('group:read', $this->login);
        if ($managed === []) {
            return $members_groups;
        }

        $names = Groups::getNames($this->zdb);
        foreach ($fields as $k => $table) {
            $select = $this->zdb->select($table);
            $select->columns([Adherent::PK, Group::PK]);
            $select->where->in(Adherent::PK, $ids);
            if ($managed !== null) {
                $select->where->in(Group::PK, $managed);
            }

            foreach ($this->zdb->execute($select) as $row) {
                $gid = (int)$row->{Group::PK};
                if (isset($names[$gid])) {
                    $members_groups[$k][(int)$row->{Adherent::PK}][] = $names[$gid]['full_name'];
                }
            }
            foreach (array_keys($members_groups[$k] ?? []) as $id) {
                sort($members_groups[$k][$id]);
            }
        }

        return $members_groups;
    }
}
