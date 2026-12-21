<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Entity;

use Galette\Core\ObjectFactory;
use ArrayObject;
use Safe\DateTime;
use Exception;
use Galette\Events\GaletteEvent;
use Galette\Features\HasEvent;
use Galette\Features\AccessControlled;
use Galette\Repository\Groups;
use OverflowException;
use RuntimeException;
use Throwable;
use Galette\Access\AccessControl;
use Galette\Core\Db;
use Galette\Core\History;
use Galette\Core\Login;
use Analog\Analog;
use Galette\Core\Logs;
use Laminas\Db\Sql\Expression;
use League\Event\EventDispatcher;

/**
 * Group entity
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Group
{
    use HasEvent;
    use AccessControlled;

    public const string TABLE = 'groups';
    public const string PK = 'id_group';
    //relations tables
    public const string GROUPSUSERS_TABLE = 'groups_members';
    public const string GROUPSMANAGERS_TABLE = 'groups_managers';

    public const int MEMBER_TYPE = 0;
    public const int MANAGER_TYPE = 1;

    private int $id;
    private string $group_name;
    private ?Group $parent_group = null;
    /** @var array<int,Adherent>|null */
    private ?array $managers = null;
    /** @var array<int,Adherent>|null */
    private ?array $members = null;
    /** @var array<int,Group>|null */
    private ?array $groups = null;
    private string $creation_date;
    private int $count_members;
    private bool $isempty;
    /** @var array<string> */
    private array $removal_blockers = [];
    private Login $login;

    /**
     * Default constructor
     *
     * Build it from the container, giving only $args.
     *
     * @param Db                                      $zdb           Database instance
     * @param History                                 $history       History instance
     * @param EventDispatcher                         $emitter       Events dispatcher
     * @param AccessControl                           $accessControl Access control
     * @param ObjectFactory                           $factory       Objects factory
     * @param null|int|ArrayObject<string,int|string> $args          Either a ResultSet row or its id for to load
     *                                                               a specific group, or null to just
     *                                                               instantiate object
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly History $history,
        private readonly EventDispatcher $emitter,
        private readonly AccessControl $accessControl,
        private readonly ObjectFactory $factory,
        ArrayObject|int|null $args = null
    ) {
        $this
            ->withAddEvent()
            ->withEditEvent()
            ->withDeleteEvent();

        if ($args === null || is_int($args)) {
            if (is_int($args) && $args > 0) {
                $this->load($args);
            }
        } elseif ($args instanceof ArrayObject) {
            $this->loadFromRS($args);
        }
    }

    /**
     * Loads a group from its id
     *
     * @param int $id the identifier for the group to load
     *
     * @return bool true if query succeed, false otherwise
     */
    public function load(int $id): bool
    {
        try {
            $select = $this->zdb->select(self::TABLE);
            $select->where([self::PK => $id]);

            $row = $this->zdb->execute($select)->current();

            if ($row !== null) {
                $this->loadFromRS($row);
                return true;
            } else {
                Analog::log('Load group #' . $id . ': group not found', Analog::INFO);
                return false;
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot load group from id `' . $id . '`', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Load group from its name
     *
     * @param string $group_name Group name
     */
    public function loadFromName(string $group_name): bool
    {
        try {
            $select = $this->zdb->select(self::TABLE);
            $select->where(['group_name' => $group_name]);

            $row = $this->zdb->execute($select)->current();

            if ($row !== null) {
                $this->loadFromRS($row);
                return true;
            } else {
                Analog::log('Load group `' . $group_name . '`: group not found', Analog::INFO);
                return false;
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot load group from name `' . $group_name . '`', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Populate object from a resultset row
     *
     * @param ArrayObject<string, covariant int|string|Group> $r the resultset row; parent group may be
     *                                                           an already loaded one, to save a query
     */
    private function loadFromRS(ArrayObject $r): void
    {
        $this->id = (int)$r->id_group;
        $this->group_name = $r->group_name;
        $this->creation_date = $r->creation_date;
        if ($r->parent_group instanceof self) {
            $this->parent_group = $r->parent_group;
        } elseif ($r->parent_group) {
            $this->parent_group = $this->newGroup((int)$r->parent_group);
        }
        if (isset($r->members)) {
            //we're from a list, we just want members count
            $this->count_members = (int)$r->members;
        }
    }

    /**
     * Loads members for the current group
     *
     * @param int $type Either self::MEMBER_TYPE or self::MANAGER_TYPE
     */
    private function loadPersons(int $type): void
    {
        if (isset($this->id)) {
            try {
                $join = null;
                switch ($type) {
                    case self::MEMBER_TYPE:
                        $join = PREFIX_DB . self::GROUPSUSERS_TABLE;
                        break;
                    case self::MANAGER_TYPE:
                        $join = PREFIX_DB . self::GROUPSMANAGERS_TABLE;
                        break;
                }

                $select = $this->zdb->select(Adherent::TABLE, 'a');
                $select->join(
                    ['status' => PREFIX_DB . Status::TABLE],
                    'a.' . Status::PK . '=status.' . Status::PK,
                    ['priorite_statut']
                );
                $select->join(
                    ['g' => $join],
                    'g.' . Adherent::PK . '=a.' . Adherent::PK,
                    []
                )->where([
                    'g.' . self::PK => $this->id
                ])->order([
                    'nom_adh ASC',
                    'prenom_adh ASC'
                ]);

                $results = $this->zdb->execute($select);
                $members = [];

                $deps = [
                    'picture'   => false,
                    'groups'    => false,
                    'dues'      => false
                ];

                foreach ($results as $m) {
                    $members[] = $this->factory->make(Adherent::class, ['args' => $m, 'deps' => $deps]);
                }

                if ($type === self::MEMBER_TYPE) {
                    $this->members = $members;
                } else {
                    $this->managers = $members;
                }
            } catch (Throwable $e) {
                Logs::exception($e, 'Cannot get group persons', Analog::WARNING);
                throw $e;
            }
        }
    }

    /**
     * Load sub-groups
     */
    private function loadSubGroups(): void
    {
        if (!isset($this->login) || !$this->login->isLogged()) {
            $this->groups = [];
            return;
        }

        try {
            $select = $this->zdb->select(self::TABLE, 'a');

            $select->where(['parent_group' => $this->id])
                ->order('group_name ASC');

            $results = $this->zdb->execute($select);
            $groups = [];
            $grppk = self::PK;
            foreach ($results as $m) {
                $group = $this->newGroup((int)$m->$grppk);
                $group->setLogin($this->login);
                $groups[] = $group;
            }
            $this->groups = $groups;
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                'Cannot get subgroup for group ' . $this->group_name . ' (' . $this->id . ')',
                Analog::WARNING
            );
            throw $e;
        }
    }

    /**
     * Remove specified group
     *
     * @param bool $cascade Also remove members and managers
     */
    public function remove(bool $cascade = false): bool
    {
        $transaction = false;

        if ($this->hasRemovalBlockers($cascade)) {
            Analog::log(
                sprintf(
                    'Group "%1$s" cannot be removed: %2$s',
                    $this->group_name,
                    implode(' ', $this->removal_blockers)
                ),
                Analog::WARNING
            );
            return false;
        }

        try {
            if (!$this->zdb->inTransaction()) {
                $this->zdb->beginTransaction();
                $transaction = true;
            }

            if ($cascade === true) {
                $this->removeMembersAndSubgroups();
            }

            //delete group itself
            $delete = $this->zdb->delete(self::TABLE);
            $delete->where([self::PK => $this->id]);
            $this->zdb->execute($delete);

            //commit all changes
            if ($transaction) {
                $this->zdb->commit();
            }

            //named .remove like the other removal events, HasEvent would build .delete;
            //on a cascade removal, subgroups events are sent before the outer commit,
            //as contributions ones are when removing a transaction
            if ($this->hasDeleteEvent()) {
                $this->emitter->dispatch(new GaletteEvent('group.remove', $this));
            }

            return true;
        } catch (Throwable $e) {
            if ($transaction) {
                $this->zdb->rollback();
            }
            if ($this->zdb->isForeignKeyException($e)) {
                Analog::log(
                    sprintf(
                        'Group "%1$s" still have members!',
                        $this->group_name,
                    ),
                    Analog::WARNING
                );
                $this->isempty = false;
            } else {
                Logs::exception($e, 'Unable to delete group ' . $this->group_name . ' (' . $this->id . ')');
                throw $e;
            }
            return false;
        }
    }

    /**
     * Ask group.before_remove listeners whether the group, and its subgroups
     * on a cascade removal, can be removed
     *
     * @param bool $cascade Subgroups are removed as well
     */
    private function hasRemovalBlockers(bool $cascade): bool
    {
        $this->removal_blockers = [];
        $this->emitter->dispatch(new GaletteEvent('group.before_remove', $this));
        if ($cascade) {
            foreach ($this->getGroups() as $subgroup) {
                $subgroup->hasRemovalBlockers(cascade: true);
                array_push($this->removal_blockers, ...$subgroup->getRemovalBlockers());
            }
        }
        $this->removal_blockers = array_values(array_unique($this->removal_blockers));

        return count($this->removal_blockers) > 0;
    }

    /**
     * Prevent group removal, from a group.before_remove listener
     *
     * @param string $reason Why the group cannot be removed, displayed as is
     */
    public function preventRemoval(string $reason): self
    {
        $this->removal_blockers[] = $reason;
        return $this;
    }

    /**
     * Why the group could not be removed, according to group.before_remove listeners
     *
     * @return array<string>
     */
    public function getRemovalBlockers(): array
    {
        return $this->removal_blockers;
    }

    /**
     * Is group empty? (after first deletion try)
     */
    public function isEmpty(): bool
    {
        return $this->isempty;
    }

    /**
     * Detach a group from its parent
     */
    public function detach(): bool
    {
        try {
            $update = $this->zdb->update(self::TABLE);
            $update->set(
                ['parent_group' => new Expression('NULL')]
            )->where(
                [self::PK => $this->id]
            );

            $edit = $this->zdb->execute($update);

            //edit == 0 does not mean there were an error, but that there
            //were nothing to change
            if ($edit->count() > 0) {
                $this->parent_group = null;
                $this->history->add(
                    _T("Group has been detached from its parent"),
                    $this->group_name
                );
            }

            return true;
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                'Something went wrong detaching group `' . $this->group_name
                . '` (' . $this->id . ') from its parent'
            );
            throw $e;
        }
    }

    /**
     * Remove subgroups, and detach members and managers, before removing the group
     */
    private function removeMembersAndSubgroups(): void
    {
        $subgroups = $this->getGroups();
        if (count($subgroups) > 0) {
            Analog::log(
                'Cascading remove ' . $this->group_name
                . '. Subgroups, their members and managers will be detached.',
                Analog::INFO
            );
            foreach ($subgroups as $subgroup) {
                $subgroup->remove(cascade: true);
            }
        }

        Analog::log(
            'Cascading remove ' . $this->group_name
            . '. Members and managers will be detached.',
            Analog::INFO
        );

        //delete members
        $delete = $this->zdb->delete(self::GROUPSUSERS_TABLE);
        $delete->where([self::PK => $this->id]);
        $this->zdb->execute($delete);

        //delete managers
        $delete = $this->zdb->delete(self::GROUPSMANAGERS_TABLE);
        $delete->where([self::PK => $this->id]);
        $this->zdb->execute($delete);
    }

    /**
     * Store the group
     */
    public function store(): bool
    {
        $parent_group = null;
        if ($this->parent_group) {
            $parent_group = $this->parent_group->getId();
        }
        if (
            !Groups::isUnique(
                zdb: $this->zdb,
                name: $this->getName() ?? throw new \LogicException('A group name is required to store it.'),
                parent: $parent_group,
                current: $this->id ?? null
            )
        ) {
            throw new RuntimeException(
                "The group name you have requested already exists in the database."
            );
        }

        try {
            $values = [
                'group_name' => $this->group_name
            ];

            if ($this->parent_group) {
                $values['parent_group'] = $parent_group;
            }

            /** FIXME: also store members and managers? */
            if (!isset($this->id)) {
                return $this->insertGroup($values);
            }
            return $this->updateGroup($values);
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred storing group `' . $this->group_name . '` (' . ($this->id ?? 'new') . ')');
            throw $e;
        }
    }

    /**
     * Insert a new group
     *
     * @param array<string, mixed> $values Values to store
     */
    private function insertGroup(array $values): bool
    {
        //we're inserting a new group
        $this->creation_date = date("Y-m-d H:i:s");
        $values['creation_date'] = $this->creation_date;

        $insert = $this->zdb->insert(self::TABLE);
        $insert->values($values);
        $add = $this->zdb->execute($insert);
        if ($add->count() > 0) {
            $this->id = $this->zdb->getLastGeneratedValue($this);

            // logging
            $this->history->add(
                _T("Group added"),
                $this->group_name
            );
            if ($this->hasAddEvent()) {
                $this->emitter->dispatch(new GaletteEvent((string)$this->getAddEventName(), $this));
            }
            return true;
        } else {
            $this->history->add(_T("Fail to add new group."));
            throw new Exception(
                'An error occurred inserting new group!'
            );
        }
    }

    /**
     * Update an existing group
     *
     * @param array<string, mixed> $values Values to store
     */
    private function updateGroup(array $values): bool
    {
        //we're editing an existing group
        $values[self::PK] = $this->id;
        $update = $this->zdb->update(self::TABLE);
        $update
            ->set($values)
            ->where([self::PK => $this->id]);

        $edit = $this->zdb->execute($update);

        //edit == 0 does not mean there were an error, but that there
        //were nothing to change
        if ($edit->count() > 0) {
            $this->history->add(
                _T("Group updated"),
                $this->group_name
            );
        }
        if ($this->hasEditEvent()) {
            $this->emitter->dispatch(new GaletteEvent((string)$this->getEditEventName(), $this));
        }
        return true;
    }

    /**
     * Is current logged-in user manager of the group?
     *
     * @param Login $login Login instance
     */
    public function isManager(Login $login): bool
    {
        if ($login->isAdmin() || $login->isStaff()) {
            //admins as well as staff members are managers for all groups!
            return true;
        } else {
            //let's check if current logged-in user is part of group managers
            if (!is_array($this->managers)) {
                $this->loadPersons(self::MANAGER_TYPE);
            }

            foreach ($this->managers ?? [] as $manager) {
                if ($login->login == $manager->login) {
                    return true;
                }
            }
            return false;
        }
    }

    /**
     * Get group id
     */
    public function getId(): ?int
    {
        return $this->id ?? null;
    }

    /**
     * Get Level of the group
     */
    public function getLevel(): int
    {
        if ($this->parent_group) {
            return $this->parent_group->getLevel() + 1;
        }
        return 0;
    }

    /**
     * Get the full name of the group "foo / bar"
     */
    public function getFullName(): ?string
    {
        if ($this->parent_group) {
            return $this->parent_group->getFullName() . ' / ' . $this->group_name;
        }
        return $this->group_name ?? null;
    }

    /**
     * Get parents as an array
     *
     * @return array<int, string>
     */
    public function getParents(): array
    {
        $parents = [];
        $group = $this;
        while ($group = $group->getParentGroup()) {
            array_unshift($parents, $group->getName() ?? throw new \LogicException('Stored group has no name'));
        }
        return $parents;
    }


    /**
     * Get the indented short name of the group "  >> bar"
     *
     * @deprecated 1.3.2 will be removed in 2.0.0, use getFullName() instead.
     */
    public function getIndentName(): ?string
    {
        Analog::log(
            'Group::getIndentName() is deprecated and will be removed in 2.0.0, use Group::getFullName() instead.',
            Analog::WARNING
        );
        if ($level = $this->getLevel()) {
            return str_repeat("&nbsp;", 3 * $level) . '&raquo; ' . $this->group_name;
        }
        return $this->group_name ?? null;
    }

    /**
     * Get group name
     */
    public function getName(): ?string
    {
        return $this->group_name ?? null;
    }

    /**
     * Get group members
     *
     * @return array<int, Adherent>
     */
    public function getMembers(): array
    {
        if (!is_array($this->members)) {
            $this->loadPersons(self::MEMBER_TYPE);
        }
        return $this->members ?? [];
    }

    /**
     * Get groups managers
     *
     * @return array<int, Adherent>
     */
    public function getManagers(): array
    {
        if (!is_array($this->managers)) {
            $this->loadPersons(self::MANAGER_TYPE);
        }
        return $this->managers ?? [];
    }

    /**
     * Get subgroups
     *
     * @return array<int, Group>
     */
    public function getGroups(): array
    {
        if (!is_array($this->groups)) {
            $this->loadSubGroups();
        }
        return $this->groups ?? [];
    }

    /**
     * Get parent group
     */
    public function getParentGroup(): ?Group
    {
        return $this->parent_group;
    }

    /**
     * Get group creation date
     *
     * @param bool $formatted Return date formatted, raw if false
     */
    public function getCreationDate(bool $formatted = true): string
    {
        if ($formatted === true) {
            $date = new DateTime($this->creation_date);
            return $date->format(__("Y-m-d"));
        } else {
            return $this->creation_date;
        }
    }

    /**
     * Get member count
     *
     * @param bool $force Force members load, defaults to false
     */
    public function getMemberCount(bool $force = false): int
    {
        if (isset($this->members)) {
            return count($this->members);
        } elseif (isset($this->count_members)) {
            return $this->count_members;
        } elseif ($force === true) {
            return count($this->getMembers());
        } else {
            return 0;
        }
    }

    /**
     * Set name
     *
     * @param string $name Group name
     */
    public function setName(string $name): self
    {
        $this->group_name = strip_tags($name);
        return $this;
    }

    /**
     * check if can Set parent group
     *
     * @param Group $group Parent group
     */
    public function canSetParentGroup(Group $group): bool
    {
        do {
            if ($group->getId() == $this->getId()) {
                return false;
            }
        } while ($group = $group->getParentGroup());

        return true;
    }

    /**
     * Set parent group
     *
     * @param int $id Parent group identifier
     */
    public function setParentGroup(int $id): self
    {
        $group = $this->newGroup((int)$id);

        //an unknown parent would be stored as no parent at all
        if ($group->getId() === null || !$this->canSetParentGroup($group)) {
            //does not seem to work :/
            throw new Exception(
                sprintf(
                    _T('Group `%1$s` cannot be set as parent!'),
                    $group->getName() ?? (string)$id
                )
            );
        }

        $this->parent_group = $group;
        return $this;
    }

    /**
     * Add member to group
     *
     * @param Adherent $member Member to add
     */
    public function addMember(Adherent $member): void
    {
        try {
            $insert = $this->zdb->insert(self::GROUPSUSERS_TABLE);
            $insert->values(
                [
                    self::PK => $this->getId(),
                    Adherent::PK => $member->id
                ]
            );
            $this->zdb->execute($insert);
            $this->members[] = $member;
        } catch (OverflowException) {
            //nothing to do, member is already in group
            Analog::log(
                'Member `' . $member->sname . '` already in group `'
                . $this->group_name . '` (' . $this->id . ').',
                Analog::INFO
            );
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot add member to group `' . $this->group_name . '` (' . $this->id . ')');
            throw $e;
        }
    }

    /**
     * Set members
     *
     * @param Adherent[] $members Members list
     *
     * @throws Throwable
     */
    public function setMembers(array $members = []): bool
    {
        try {
            $this->zdb->beginTransaction();

            //first, remove current groups members
            $delete = $this->zdb->delete(self::GROUPSUSERS_TABLE);
            $delete->where([self::PK => $this->id]);
            $this->zdb->execute($delete);

            Analog::log(
                'Group members has been removed for `' . $this->group_name
                . '`, we can now store new ones.',
                Analog::INFO
            );

            $insert = $this->zdb->insert(self::GROUPSUSERS_TABLE);
            $insert->values(
                [
                    self::PK        => ':group',
                    Adherent::PK    => ':adh'
                ]
            );

            $stmt = $this->zdb->sql->prepareStatementForSqlObject($insert);

            foreach ($members as $m) {
                //throws on failure
                $stmt->execute(
                    [
                        'group' => $this->id,
                        'adh'   => $m->id
                    ]
                );

                Analog::log(
                    'Member `' . $m->sname . '` attached to group `'
                    . $this->group_name . '`.',
                    Analog::DEBUG
                );
            }

            //commit all changes
            $this->zdb->commit();

            Analog::log(
                'Group members updated successfully.',
                Analog::INFO
            );

            return true;
        } catch (Throwable $e) {
            $this->zdb->rollback();
            Logs::exception(
                $e,
                'Unable to attach members to group `' . $this->group_name . '` (' . $this->id . ')'
            );
            throw new RuntimeException('Unable to attach members to group', $e->getCode(), $e);
        }
    }

    /**
     * Set managers
     *
     * @param Adherent[] $members Managers list
     *
     * @throws Throwable
     */
    public function setManagers(array $members = []): bool
    {
        try {
            $this->zdb->beginTransaction();

            //first, remove current groups managers
            $delete = $this->zdb->delete(self::GROUPSMANAGERS_TABLE);
            $delete->where([self::PK => $this->id]);
            $this->zdb->execute($delete);

            Analog::log(
                'Group managers has been removed for `' . $this->group_name
                . '`, we can now store new ones.',
                Analog::INFO
            );

            $insert = $this->zdb->insert(self::GROUPSMANAGERS_TABLE);
            $insert->values(
                [
                    self::PK        => ':group',
                    Adherent::PK    => ':adh'
                ]
            );

            $stmt = $this->zdb->sql->prepareStatementForSqlObject($insert);

            foreach ($members as $m) {
                //throws on failure
                $stmt->execute(
                    [
                        'group' => $this->id,
                        'adh'   => $m->id
                    ]
                );

                Analog::log(
                    'Manager `' . $m->sname . '` attached to group `'
                    . $this->group_name . '`.',
                    Analog::DEBUG
                );
            }

            //commit all changes
            $this->zdb->commit();

            Analog::log(
                'Groups managers updated successfully.',
                Analog::INFO
            );

            return true;
        } catch (Throwable $e) {
            $this->zdb->rollback();
            Logs::exception(
                $e,
                'Unable to attach managers to group `' . $this->group_name . '` (' . $this->id . ')'
            );
            throw $e;
        }
    }

    /**
     * Set login instance
     *
     * @param Login $login Login instance
     */
    public function setLogin(Login $login): self
    {
        $this->login = $login;
        return $this;
    }

    /**
     * Can current logged-in user display group
     *
     * @param Login $login Login instance
     */
    public function canShow(Login $login): bool
    {
        return $this->isGranted('group:read', $login);
    }

    /**
     * Can current logged-in user edit group
     *
     * @param Login $login Login instance
     */
    public function canEdit(Login $login): bool
    {
        return $this->isGranted('group:edit', $login);
    }

    /**
     * Get access control service
     */
    protected function getAccessControl(): AccessControl
    {
        return $this->accessControl;
    }

    /**
     * Build another group with the same services
     *
     * @param int $id Group identifier
     */
    private function newGroup(int $id): self
    {
        return new self(
            zdb: $this->zdb,
            history: $this->history,
            emitter: $this->emitter,
            accessControl: $this->accessControl,
            factory: $this->factory,
            args: $id
        );
    }

    /**
     * Get prefix for events
     */
    protected function getEventsPrefix(): string
    {
        return 'group';
    }

    /**
     * Read groups posted by the member form, each one as "id|name"
     *
     * @param mixed $values Posted values
     *
     * @return array<int, string> Group names, by group id
     */
    public static function parsePosted(mixed $values): array
    {
        $groups = [];
        foreach (array_filter(is_array($values) ? $values : [], is_scalar(...)) as $value) {
            [$gid, $name] = array_pad(explode('|', (string)$value, 2), 2, '');
            $groups[(int)$gid] = $name;
        }
        return array_filter($groups, fn(int $gid): bool => $gid > 0, ARRAY_FILTER_USE_KEY);
    }
}
