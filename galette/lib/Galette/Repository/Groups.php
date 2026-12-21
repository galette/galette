<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Repository;

use ArrayObject;
use Galette\Entity\Status;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Laminas\Db\Sql\Expression;
use Galette\Entity\Group;
use Galette\Entity\Adherent;
use Galette\Core\Login;
use Galette\Core\Db;
use Galette\Core\ObjectFactory;
use Galette\Access\AccessControl;
use Galette\Features\AccessControlled;

/**
 * Groups entity
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Groups
{
    use AccessControlled;

    /**
     * Constructor
     *
     * Build it from the container.
     *
     * @param Db            $zdb           Database instance
     * @param Login         $login         Login instance
     * @param AccessControl $accessControl Access control
     * @param ObjectFactory $factory       Objects factory
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly AccessControl $accessControl,
        private readonly ObjectFactory $factory
    ) {
    }

    /**
     * Get access control service
     */
    protected function getAccessControl(): AccessControl
    {
        return $this->accessControl;
    }

    /**
     * Get simple groups list (only id and names)
     *
     * @param Db $zdb Database instance
     *
     * @return array<int, string>
     */
    public static function getSimpleList(Db $zdb): array
    {
        try {
            $select = $zdb->select(Group::TABLE);
            $select->columns(
                [Group::PK, 'group_name']
            );
            $groups = [];
            foreach ($zdb->execute($select) as $row) {
                $groups[(int)$row->{Group::PK}] = $row->group_name;
            }
            return $groups;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot list groups (simple)', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Get every group, whatever the permissions of current user
     *
     * @return array<int, Group>
     */
    public function getAll(): array
    {
        try {
            $groups = [];
            foreach ($this->zdb->execute($this->zdb->select(Group::TABLE)) as $row) {
                $groups[(int)$row->{Group::PK}] = $this->factory->make(Group::class, ['args' => $row]);
            }
            return $groups;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot list groups', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Get groups list
     *
     * @param bool     $full       Return full list or root only
     * @param int|null $id         Group ID to retrieve
     * @param string   $permission Permission groups must be granted on
     *
     * @return Group[]
     */
    public function getList(bool $full = true, ?int $id = null, string $permission = 'group:read'): array
    {
        try {
            $select = $this->zdb->select(Group::TABLE, 'ggroup');

            $scope = $this->getGroupScope($permission, $this->login);
            if ($scope !== null && $full === true) {
                $select->where->in('ggroup.' . Group::PK, $scope ?: [0]);
            }

            $select->join(
                name: ['gusers' => PREFIX_DB . Group::GROUPSUSERS_TABLE],
                on: 'ggroup.' . Group::PK . '=gusers.' . Group::PK,
                columns: ['members' => new Expression('count(gusers.' . Group::PK . ')')],
                type: $select::JOIN_LEFT
            );

            if ($full !== true && $id === null) {
                $select->where('ggroup.parent_group IS NULL');
            }

            if ($id !== null) {
                $select->where(['ggroup.' . Group::PK => $id]);
            }

            $select->group('ggroup.' . Group::PK)
                ->group('ggroup.group_name')
                ->group('ggroup.creation_date')
                ->group('ggroup.parent_group')
                ->order('ggroup.group_name ASC');

            $groups = [];

            $results = $this->zdb->execute($select);

            foreach ($results as $row) {
                if ($id !== null && (int)$row->id_group !== $id) {
                    continue;
                }
                /** @var ArrayObject<string, int|string> $row */
                $group = $this->factory->make(Group::class, ['args' => $row]);
                $group->setLogin($this->login);
                $groups[$group->getFullName()] = $group;

                if ($id !== null) {
                    $this->appendDescendants($groups, $group);
                }
            }
            if ($full) { // Order by tree name instead of name
                ksort($groups);
            }
            return $groups;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot list groups', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Get groups as a tree, flattened in display order: each group is followed by its subgroups
     *
     * The whole tree takes two queries, whatever the number of groups. When permission is
     * granted on some groups only, their ancestors are listed as well, to keep the tree
     * readable: those are out of scope, and come without members count nor managers.
     *
     * @param string $permission Permission groups must be granted on
     *
     * @return list<array{group: Group, level: int, parent: ?int, in_scope: bool, managers: list<Adherent>}>
     */
    public function getTree(string $permission = 'group:read'): array
    {
        try {
            $scope = $this->getGroupScope($permission, $this->login);

            $select = $this->zdb->select(Group::TABLE, 'ggroup');
            $select->join(
                name: ['gusers' => PREFIX_DB . Group::GROUPSUSERS_TABLE],
                on: 'ggroup.' . Group::PK . '=gusers.' . Group::PK,
                columns: ['members' => new Expression('count(gusers.' . Group::PK . ')')],
                type: $select::JOIN_LEFT
            );
            $select->group('ggroup.' . Group::PK)
                ->group('ggroup.group_name')
                ->group('ggroup.creation_date')
                ->group('ggroup.parent_group')
                ->order(['ggroup.group_name ASC', 'ggroup.' . Group::PK . ' ASC']);

            $rows = [];
            $children = [];
            foreach ($this->zdb->execute($select) as $row) {
                $id = (int)$row->{Group::PK};
                $rows[$id] = $row;
                $children[(int)$row->parent_group][] = $id;
            }

            $in_scope = $scope === null ? $rows : array_intersect_key($rows, array_flip($scope));
            $visible = $this->withAncestors(array_keys($in_scope), $rows);
            $managers = $this->getManagersByGroup(array_keys($in_scope));

            $tree = [];
            $groups = [];
            //depth first; last in is first out, so siblings are stacked in reverse order
            $stack = array_reverse($children[0] ?? []);
            while (($id = array_pop($stack)) !== null) {
                if (!isset($visible[$id])) {
                    continue;
                }

                $row = $rows[$id];
                $parent_id = $row->parent_group !== null ? (int)$row->parent_group : null;
                if ($parent_id !== null) {
                    $row->parent_group = $groups[$parent_id]['group'];
                }
                if (!isset($in_scope[$id])) {
                    unset($row->members);
                }
                $group = $this->factory->make(Group::class, ['args' => $row]);
                $group->setLogin($this->login);

                $groups[$id] = [
                    'group'     => $group,
                    'level'     => $parent_id !== null ? $groups[$parent_id]['level'] + 1 : 0,
                    'parent'    => $parent_id,
                    'in_scope'  => isset($in_scope[$id]),
                    'managers'  => $managers[$id] ?? []
                ];
                $tree[] = $groups[$id];
                array_push($stack, ...array_reverse($children[$id] ?? []));
            }

            return $tree;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot get groups tree', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Get groups and all their ancestors
     *
     * @param array<int>                             $ids  Groups ids
     * @param array<int, ArrayObject<string, mixed>> $rows Every group, indexed by id
     *
     * @return array<int, true> indexed by group id
     */
    private function withAncestors(array $ids, array $rows): array
    {
        $groups = [];
        foreach ($ids as $id) {
            while ($id !== 0 && !isset($groups[$id])) {
                $groups[$id] = true;
                $id = (int)$rows[$id]->parent_group;
            }
        }
        return $groups;
    }

    /**
     * Get managers of several groups at once
     *
     * @param array<int> $ids Groups ids
     *
     * @return array<int, list<Adherent>> indexed by group id
     */
    private function getManagersByGroup(array $ids): array
    {
        if (count($ids) === 0) {
            return [];
        }

        $select = $this->zdb->select(Adherent::TABLE, 'a');
        $select->join(
            ['status' => PREFIX_DB . Status::TABLE],
            'a.' . Status::PK . '=status.' . Status::PK,
            ['priorite_statut']
        )->join(
            ['g' => PREFIX_DB . Group::GROUPSMANAGERS_TABLE],
            'g.' . Adherent::PK . '=a.' . Adherent::PK,
            [Group::PK]
        )->order(['nom_adh ASC', 'prenom_adh ASC']);
        $select->where->in('g.' . Group::PK, $ids);

        $deps = [
            'picture'   => false,
            'groups'    => false,
            'dues'      => false
        ];
        $managers = [];
        foreach ($this->zdb->execute($select) as $row) {
            $managers[(int)$row->{Group::PK}][] = $this->factory->make(
                Adherent::class,
                ['args' => $row, 'deps' => $deps]
            );
        }
        return $managers;
    }

    /**
     * Add all descendants of a group to list.
     *
     * @param array<string, Group> $groups
     */
    private function appendDescendants(array &$groups, Group $group): void
    {
        $queue = $group->getGroups();

        while (count($queue) > 0) {
            /** @var Group $current */
            $current = array_shift($queue);
            $key = $current->getFullName();

            if (isset($groups[$key])) {
                continue;
            }

            $groups[$key] = $current;

            foreach ($current->getGroups() as $child) {
                $queue[] = $child;
            }
        }
    }

    /**
     * Loads managed groups for specific member
     *
     * @param int $id Member id
     *
     * @return array<int, Group>
     */
    public function loadManagedGroups(int $id): array
    {
        return $this->loadGroups($id, managed: true);
    }

    /**
     * Loads groups for specific member
     *
     * @param int  $id      Member id
     * @param bool $managed Retrieve managed groups (defaults to false)
     *
     * @return array<int, Group>
     */
    public function loadGroups(int $id, bool $managed = false): array
    {
        $groups = [];
        foreach (self::selectMemberGroups($this->zdb, $id, $managed) as $row) {
            $groups[(int)$row->{Group::PK}] = $this->factory->make(Group::class, ['args' => $row]);
        }
        return $groups;
    }

    /**
     * Get identifiers of the groups of a member
     *
     * @param Db   $zdb     Database instance
     * @param int  $id      Member id
     * @param bool $managed Retrieve managed groups (defaults to false)
     *
     * @return array<int, int>
     */
    public static function getMemberGroupIds(Db $zdb, int $id, bool $managed = false): array
    {
        $groups = [];
        foreach (self::selectMemberGroups($zdb, $id, $managed) as $row) {
            $groups[(int)$row->{Group::PK}] = (int)$row->{Group::PK};
        }
        return $groups;
    }

    /**
     * Query the groups of a member
     *
     * @param Db   $zdb     Database instance
     * @param int  $id      Member id
     * @param bool $managed Retrieve managed groups
     *
     * @return iterable<ArrayObject<string, mixed>>
     */
    private static function selectMemberGroups(Db $zdb, int $id, bool $managed): iterable
    {
        try {
            $join_table = ($managed)
                ? Group::GROUPSMANAGERS_TABLE : Group::GROUPSUSERS_TABLE;

            $select = $zdb->select(Group::TABLE, 'group');
            $select->join(
                [
                    'b' => PREFIX_DB . $join_table
                ],
                'group.' . Group::PK . '=b.' . Group::PK,
                []
            )->where(['b.' . Adherent::PK => $id]);

            return $zdb->execute($select);
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot load member groups for id `' . $id . '`', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Add a member to specified groups
     *
     * Out of admin and staff, only groups managed by current user are changed,
     * unless a scope is given.
     *
     * @param Adherent              $adh         Member
     * @param array<string>         $groups      Groups Groups list. Each entry must contain
     *                                           the group id, name each value separated
     *                                           by a pipe.
     * @param bool                  $manager     Add member as manager, defaults to false
     * @param bool                  $transaction Does a SQL transaction already exists? Defaults
     *                                           to false.
     * @param array<int>|false|null $scope       Groups that can be changed, as a permission
     *                                           group scope: null for every group. Defaults
     *                                           to groups current user manages.
     */
    public function addMemberToGroups(
        Adherent $adh,
        array $groups,
        bool $manager = false,
        bool $transaction = false,
        array|false|null $scope = false
    ): bool {
        //null means no restriction; an empty list means nothing to change
        $managed_groups = $this->getChangeableGroups($adh, $scope);
        if ($managed_groups === []) {
            return true;
        }

        try {
            if ($transaction === false) {
                $this->zdb->beginTransaction();
            }

            $table = $manager === true ? Group::GROUPSMANAGERS_TABLE : Group::GROUPSUSERS_TABLE;

            //first, remove current groups members
            $delete = $this->zdb->delete($table);
            $delete->where([Adherent::PK => $adh->id]);
            if ($managed_groups !== null) {
                $delete->where->in(Group::PK, $managed_groups);
            }
            $this->zdb->execute($delete);

            if ($manager === true) {
                $msg = 'Member `' . $adh->sname . '` has been detached from groups he manages';
            } else {
                $msg = 'Member `' . $adh->sname . '` has been detached of its groups';
            }
            Analog::log(
                $msg . ', we can now store new ones.',
                Analog::INFO
            );

            //we proceed, if groups has been specified
            if (count($groups)) {
                $this->insertMemberGroups(
                    table: $table,
                    adh: $adh,
                    groups: $groups,
                    manager: $manager,
                    managed_groups: $managed_groups
                );
            }
            if ($transaction === false) {
                //commit all changes
                $this->zdb->commit();
            }
            return true;
        } catch (Throwable $e) {
            if ($transaction === false) {
                $this->zdb->rollback();
            }
            $msg = 'Unable to add member `' . $adh->sname . '` (' . $adh->id
                . ') to specified groups ' . print_r($groups, return: true);
            if ($manager === true) {
                $msg .= ' as a manager';
            }
            Logs::exception($e, $msg);
            throw $e;
        }
    }

    /**
     * Get groups whose members current user can change
     *
     * @param Adherent              $adh   Member
     * @param array<int>|false|null $scope Groups that can be changed, as a permission
     *
     * @return ?array<int, Group|int> null when there is no restriction; an empty list means nothing to change
     */
    private function getChangeableGroups(Adherent $adh, array|false|null $scope): ?array
    {
        if ($scope !== false) {
            $managed_groups = $scope === null ? null : array_map(intval(...), $scope);
            if ($managed_groups === []) {
                Analog::log(
                    'Trying to change groups of member #' . $adh->id . ' out of allowed groups',
                    Analog::WARNING
                );
            }
            return $managed_groups;
        }

        if (!$this->login->isSuperAdmin() && !$this->login->isAdmin() && !$this->login->isStaff()) {
            $managed_groups = $this->login->getManagedGroups();
            if (count($managed_groups) === 0) {
                Analog::log(
                    'Trying to change groups of member #' . $adh->id . ' without managing any group',
                    Analog::WARNING
                );
            }
            return $managed_groups;
        }

        return null;
    }

    /**
     * Attach a member to groups
     *
     * @param string                 $table          Members or managers groups table
     * @param Adherent               $adh            Member
     * @param array<string>          $groups         Posted groups
     * @param bool                   $manager        Attach as manager
     * @param ?array<int, Group|int> $managed_groups Groups that can be changed, null for all
     */
    private function insertMemberGroups(
        string $table,
        Adherent $adh,
        array $groups,
        bool $manager,
        ?array $managed_groups
    ): void {
        $insert = $this->zdb->insert($table);
        $insert->values(
            [
                Group::PK       => ':group',
                Adherent::PK    => ':adh'
            ]
        );
        $stmt = $this->zdb->sql->prepareStatementForSqlObject($insert);

        foreach (Group::parsePosted($groups) as $gid => $gname) {
            if ($managed_groups !== null && !in_array($gid, $managed_groups)) {
                continue;
            }

            //a failure throws, and the whole change is rolled back
            $stmt->execute(
                [
                    'group' => $gid,
                    'adh'   => $adh->id
                ]
            );

            $msg = 'Member `' . $adh->sname . '` attached to group `'
                . $gname . '` (' . $gid . ')';
            if ($manager === true) {
                $msg .= ' as a manager';
            }
            Analog::log(
                $msg,
                Analog::DEBUG
            );
        }
    }

    /**
     * Remove members from all their groups
     *
     * @param Db         $zdb Database instance
     * @param array<int> $ids Members ids
     */
    public static function removeMembersFromGroups(Db $zdb, array $ids): void
    {
        try {
            $del_qry = $zdb->delete(Group::GROUPSUSERS_TABLE);
            $del_qry->where->in(Adherent::PK, $ids);
            $zdb->execute($del_qry);

            $del_qry = $zdb->delete(Group::GROUPSMANAGERS_TABLE);
            $del_qry->where->in(Adherent::PK, $ids);
            $zdb->execute($del_qry);
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to remove member #' . implode(', ', $ids) . ' from his groups', Analog::ERROR);
            throw $e;
        }
    }

    /**
     * Remove member from all his groups
     *
     * @param Db  $zdb Database instance
     * @param int $id  Member's id
     */
    public static function removeMemberFromGroups(Db $zdb, int $id): void
    {
        self::removeMembersFromGroups($zdb, [$id]);
    }

    /**
     * Check if a group exists
     *
     * @param Db  $zdb Database instance
     * @param int $id  Group identifier
     */
    public static function exists(Db $zdb, int $id): bool
    {
        $select = $zdb->select(Group::TABLE);
        $select->columns([Group::PK])->where([Group::PK => $id]);
        return $zdb->execute($select)->count() > 0;
    }

    /**
     * Check if groupname is unique
     *
     * @param Db       $zdb     Database instance
     * @param string   $name    Requested name
     * @param int|null $parent  Parent group (defaults to null)
     * @param int|null $current Current ID to be excluded (defaults to null)
     */
    public static function isUnique(Db $zdb, string $name, ?int $parent = null, ?int $current = null): bool
    {
        try {
            $select = $zdb->select(Group::TABLE);
            $select->columns(['group_name'])
                ->where(['group_name'    => $name]);

            if ($parent === null) {
                $select->where('parent_group IS NULL');
            } else {
                $select->where(['parent_group' => $parent]);
            }

            if ($current !== null) {
                $select->where->notEqualTo(Group::PK, $current);
            }

            $results = $zdb->execute($select);
            return $results->count() <= 0;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot check group name uniqueness', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Get every group name and full name, the latter built in memory
     * from a single query
     *
     * @param Db $zdb Database instance
     *
     * @return array<int, array{name: string, full_name: string}> indexed by group id
     */
    public static function getNames(Db $zdb): array
    {
        try {
            $select = $zdb->select(Group::TABLE);
            $select->columns([Group::PK, 'group_name', 'parent_group'])
                ->order(Group::PK);

            $rows = [];
            foreach ($zdb->execute($select) as $row) {
                $rows[(int)$row->{Group::PK}] = [
                    'name'      => (string)$row->group_name,
                    'parent'    => $row->parent_group !== null ? (int)$row->parent_group : null
                ];
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot list groups names', Analog::WARNING);
            throw $e;
        }

        $names = [];
        foreach ($rows as $id => $row) {
            $full_name = $row['name'];
            $parent = $row['parent'];
            //keep track of visited groups, a broken hierarchy must not loop forever
            $seen = [$id => true];
            while ($parent !== null && isset($rows[$parent]) && !isset($seen[$parent])) {
                $seen[$parent] = true;
                $full_name = $rows[$parent]['name'] . ' / ' . $full_name;
                $parent = $rows[$parent]['parent'];
            }
            $names[$id] = [
                'name'      => $row['name'],
                'full_name' => $full_name
            ];
        }

        return $names;
    }

    /**
     * Find groups by their full name or, failing that, their name
     *
     * A name is only reliable when a single group matches: names are unique
     * among siblings only.
     *
     * @param string                                             $name  Name to look for
     * @param array<int, array{name: string, full_name: string}> $names As returned by getNames()
     *
     * @return array<int, string> matching groups full names, indexed by group id
     */
    public static function findByName(string $name, array $names): array
    {
        $name = trim($name);
        $by_full_name = [];
        $by_name = [];
        foreach ($names as $id => $group) {
            if ($group['full_name'] === $name) {
                $by_full_name[$id] = $group['full_name'];
            }
            if ($group['name'] === $name) {
                $by_name[$id] = $group['full_name'];
            }
        }

        return count($by_full_name) ? $by_full_name : $by_name;
    }

    /**
     * Get managed users id list
     *
     * @param array<int, Group|int> $groups List of managed groups.
     *                                      If empty, the groups current user manages
     *
     * @return array<int>|false
     */
    public function getManagerUsers(array $groups = []): array|false
    {
        if (!$this->login->isGroupManager()) {
            return false;
        }
        if (!count($groups)) {
            $groups = self::getMemberGroupIds($this->zdb, $this->login->id ?? 0, managed: true);
        }

        $select = $this->zdb->select(Adherent::TABLE, 'adh');
        $select->columns(
            [Adherent::PK]
        )->join(
            ['status' => PREFIX_DB . Status::TABLE],
            'adh.' . Status::PK . '=status.' . Status::PK,
            ['priorite_statut']
        )->join(
            ['b' => PREFIX_DB . Group::GROUPSUSERS_TABLE],
            'adh.' . Adherent::PK . '=b.' . Adherent::PK,
            []
        )->where->in('b.' . Group::PK, $groups);

        $results = $this->zdb->execute($select);

        $ids_adh = [];
        foreach ($results as $r) {
            $ids_adh[] = $r->id_adh;
        }
        return $ids_adh;
    }
}
