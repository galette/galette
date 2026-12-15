<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\IO;

use Galette\Access\AccessControl;
use Safe\DateTime;
use DI\Attribute\Inject;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Entity\Status;
use Galette\Entity\Adherent;
use Galette\Entity\Group;
use Galette\Entity\Title;
use Galette\DynamicFields\DynamicField;
use Galette\Repository\DynamicFieldsSet;
use Galette\Features\AccessControlled;
use Galette\Repository\Groups;
use Galette\Repository\Titles;
use Galette\Repository\Members;
use Galette\Entity\FieldsConfig;
use Galette\Filters\MembersList;
use Safe\Exceptions\FilesystemException;
use Analog\Analog;
use Galette\Core\Logs;

use function Safe\fclose;
use function Safe\fopen;

/**
 * Members CSV exports
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class MembersCsv extends CsvOut
{
    use AccessControlled;

    private readonly string $filename;
    private readonly string $path;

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
        $this->filename = __('filtered_memberslist') . '.csv';
        $this->path = self::DEFAULT_DIRECTORY . $this->filename;
        parent::__construct();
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
        $members_groups = $this->getMembersGroups($ids, $groups_fields);
        $members_dynamics = $fieldset->getValuesFor('adh', $ids, array_keys($dynamic_fields));

        $dynamic_columns = $this->getDynamicColumns($dynamic_fields, $members_dynamics, $labels);

        $statuses = $this->status->getList();

        $t = new Titles($this->zdb);
        $titles = $t->getList();

        foreach ($members_list as &$member) {
            $this->setExportedValues(member: $member, statuses: $statuses, titles: $titles);

            foreach (array_keys($groups_fields) as $k) {
                $member->$k = implode(
                    CsvIn::GROUPS_SEPARATOR,
                    $members_groups[$k][(int)$member->{Adherent::PK}] ?? []
                );
            }

            foreach ($dynamic_columns as $k => [$field, $pos]) {
                $value = $members_dynamics[(int)$field->getId()][(int)$member->{Adherent::PK}][$pos] ?? null;
                $member->$k = $value === null ? '' : DynamicFieldsSet::getTextValue($field, $value);
            }
        }

        try {
            $fp = fopen($this->path, 'w');
            $this->export(
                rs: $members_list,
                separator: self::DEFAULT_SEPARATOR,
                quote: self::DEFAULT_QUOTE,
                titles: $labels,
                file: $fp
            );
            fclose($fp);
        } catch (FilesystemException $e) {
            Logs::exception($e, 'Unable to write members CSV export to ' . $this->path, Analog::ERROR);
        }
    }

    /**
     * Get fields to export from local configuration, if any
     */
    private function getExportFields(): mixed
    {
        $export_fields = null;
        if (file_exists(GALETTE_CONFIG_PATH . 'local_export_fields.inc.php')) {
            include_once GALETTE_CONFIG_PATH . 'local_export_fields.inc.php';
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
        //hack for id_adh and parent_id
        $hacks = ['id_adh', 'parent_id'];
        foreach ($hacks as $hack) {
            if ($visibles[$hack] == FieldsConfig::NOBODY) {
                $visibles[$hack] = FieldsConfig::MANAGER;
            }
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
     * Get exported date; empty when not set
     *
     * @param mixed $date Date value
     */
    private function getExportedDate(mixed $date): string
    {
        if ($date != '' && $date != '1901-01-01') {
            return (new DateTime($date))->format(__("Y-m-d"));
        }
        return '';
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

    /**
     * Get file path on disk
     */
    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Get file name
     */
    public function getFileName(): string
    {
        return $this->filename;
    }
}
