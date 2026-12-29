<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Repository;

use DI\Attribute\Inject;
use Galette\Access\AccessControl;
use Galette\Access\MembersScope;
use Galette\Access\Ownership;
use Galette\Core\History;
use Galette\Core\Login;
use League\Event\EventDispatcher;
use Galette\Core\ObjectFactory;
use Galette\Features\AccessControlled;
use Galette\Core\Preferences;
use Galette\Entity\Social;
use Galette\Events\GaletteEvent;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Predicate\In;
use Laminas\Db\Sql\Predicate\IsNull;
use Laminas\Db\Sql\Predicate\Literal;
use Laminas\Db\Sql\Predicate\NotIn;
use Throwable;
use Galette\DynamicFields\DynamicField;
use Galette\DynamicFields\File;
use Galette\DynamicFields\Separator;
use Galette\Entity\DynamicFieldsHandle;
use Analog\Analog;
use Galette\Core\Logs;
use Laminas\Db\Sql\Predicate\Expression;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Where;
use Laminas\Db\Sql\Predicate\PredicateSet;
use Laminas\Db\Sql\Predicate\PredicateInterface;
use Laminas\Db\Sql\Predicate\Operator;
use Galette\Entity\Adherent;
use Galette\Entity\FieldsConfig;
use Galette\Entity\ListsConfig;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Entity\Transaction;
use Galette\Entity\Reminder;
use Galette\Filters\MembersList;
use Galette\Filters\AdvancedMembersList;
use Galette\Util\RelativeDate;
use Galette\Core\Picture;
use Galette\Entity\Group;
use Galette\Entity\Status;
use Galette\Core\Db;
use Galette\Maps\Coordinates;
use Galette\Maps\Positions;
use Safe\DateTime;
use Galette\Helpers\SqlDatesHelper;
use ArrayObject;

/**
 * Members class for galette
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Members
{
    use AccessControlled;

    public const string TABLE = Adherent::TABLE;
    public const string PK = Adherent::PK;

    public const int ALL_ACCOUNTS = 0;
    public const int ACTIVE_ACCOUNT = 1;
    public const int INACTIVE_ACCOUNT = 2;

    public const int SHOW_LIST = 0;
    public const int SHOW_PUBLIC_LIST = 1;
    public const int SHOW_ARRAY_LIST = 2;
    public const int SHOW_STAFF = 3;
    public const int SHOW_MANAGED = 4;
    public const int SHOW_EXPORT = 5;
    public const int SHOW_STAFF_PUBLIC_LIST = 6;

    public const int FILTER_NAME = 0;
    public const int FILTER_ADDRESS = 1;
    public const int FILTER_MAIL = 2;
    public const int FILTER_JOB = 3;
    public const int FILTER_INFOS = 4;
    public const int FILTER_DC_EMAIL = 5;
    public const int FILTER_W_EMAIL = 6;
    public const int FILTER_WO_EMAIL = 7;
    public const int FILTER_COMPANY_NAME = 8;
    public const int FILTER_DC_PUBINFOS = 9;
    public const int FILTER_W_PUBINFOS = 10;
    public const int FILTER_WO_PUBINFOS = 11;
    public const int FILTER_ID = 12;
    public const int FILTER_NUMBER = 13;

    public const int MEMBERSHIP_ALL = 0;
    public const int MEMBERSHIP_UP2DATE = 3;
    public const int MEMBERSHIP_NEARLY = 1;
    public const int MEMBERSHIP_LATE = 2;
    public const int MEMBERSHIP_NEVER = 4;
    public const int MEMBERSHIP_STAFF = 5;
    public const int MEMBERSHIP_ADMIN = 6;
    public const int MEMBERSHIP_NONE = 7;

    //group filter value for members that do not belong to any group
    public const int GROUP_NONE = -1;

    public const string ORDERBY_NAME = 'name';
    public const string ORDERBY_NICKNAME = 'nickname';
    public const string ORDERBY_STATUS = 'status';
    public const string ORDERBY_FEE_STATUS = 'fee_status';
    public const string ORDERBY_MODIFDATE = 'modif_date';
    public const string ORDERBY_ID = 'id';

    public const int NON_STAFF_MEMBERS = 30;

    /** Members fields each search applies to; 'socials' stands for social networks URLs */
    public const array FILTER_FIELDS = [
        self::FILTER_NAME => ['nom_adh', 'prenom_adh', 'pseudo_adh'],
        self::FILTER_NUMBER => ['num_adh'],
        self::FILTER_COMPANY_NAME => ['societe_adh'],
        self::FILTER_ADDRESS => ['adresse_adh', 'cp_adh', 'ville_adh', 'pays_adh'],
        self::FILTER_MAIL => ['email_adh', 'socials'],
        self::FILTER_JOB => ['prof_adh'],
        self::FILTER_INFOS => ['info_public_adh', 'info_adh'],
        self::FILTER_ID => ['id_adh']
    ];

    private int $count = 0;
    private readonly MembersList|AdvancedMembersList $filters;
    /** @var array<string> */
    private array $errors = [];
    /** @var string[] */
    private array $extra_order = [];
    private ?DynamicField $order_dynamic = null;
    /** @var ?int Member to list possible parents for; 0 for a new member */
    private ?int $parents_for = null;
    /** @var ?int Member to list possible children for; 0 for a new member */
    private ?int $children_for = null;
    /** @var ?array<int> Groups to restrict managed members list to */
    private ?array $groups_scope = null;
    /** Login groups scope applies to */
    private ?Login $scope_login = null;

    /**
     * Default constructor
     *
     * @param Db                                   $zdb            Database
     * @param Login                                $login          Login
     * @param Preferences                          $preferences    Preferences
     * @param History                              $history        History
     * @param EventDispatcher                      $emitter        Event dispatcher
     * @param AccessControl                        $accessControl  Access control
     * @param ObjectFactory                        $factory        Objects factory
     * @param array<string, array<string, mixed>>  $members_fields Members fields configuration
     * @param MembersList|AdvancedMembersList|null $filters        Filtering
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly Preferences $preferences,
        private readonly History $history,
        private readonly EventDispatcher $emitter,
        private readonly AccessControl $accessControl,
        private readonly ObjectFactory $factory,
        #[Inject('members_fields')]
        private readonly array $members_fields,
        private readonly FieldsConfig $fields_config,
        private readonly ListsConfig $lists_config,
        MembersList|AdvancedMembersList|null $filters = null
    ) {
        $this->filters = $filters ?? new MembersList($this->preferences);
    }

    /**
     * Get access control service
     */
    protected function getAccessControl(): AccessControl
    {
        return $this->accessControl;
    }

    /**
     * Get staff members list
     *
     * @param bool           $as_members return the results as an array of
     *                                   Member object.
     * @param ?array<string> $fields     field(s) name(s) to get. Should be a string or
     *                                   an array. If null, all fields will be
     *                                   returned
     * @param bool           $count      true if we want to count members
     * @param bool           $limit      true to LIMIT query
     *
     * @return ($as_members is true ? array<Adherent> : ResultSet)
     */
    public function getStaffMembersList(
        bool $as_members = false,
        ?array $fields = null,
        bool $count = true,
        bool $limit = true
    ): array|ResultSet {
        return $this->getMembersList(
            as_members: $as_members,
            fields: $fields,
            count: $count,
            staff: true,
            managed: false,
            limit: $limit
        );
    }

    /**
     * Get members current user is allowed to see in lists
     *
     * Everyone, or themselves, their children and members of the groups
     * member:read is granted on.
     *
     * @param bool           $as_members return the results as an array of
     *                                   Member object.
     * @param ?array<string> $fields     field(s) name(s) to get. Should be a string or
     *                                   an array. If null, all fields will be
     *                                   returned
     * @param bool           $count      true if we want to count members
     * @param bool           $limit      true to LIMIT query
     * @param ?Login         $login      Login to check, current one if null
     * @param ?string        $permission Another permission members must be granted on,
     *                                   like member:export to export them
     *
     * @return ($as_members is true ? array<Adherent> : ResultSet)
     */
    public function getVisibleMembersList(
        bool $as_members = false,
        ?array $fields = null,
        bool $count = true,
        bool $limit = true,
        ?Login $login = null,
        ?string $permission = null
    ): array|ResultSet {
        $login ??= $this->login;

        $scope = $this->getGroupScope($this->getScopePermissions($permission), $login);
        if ($scope === null) {
            return $this->getMembersList(
                as_members: $as_members,
                fields: $fields,
                count: $count,
                limit: $limit
            );
        }

        $this->groups_scope = $scope;
        $this->scope_login = $login;
        try {
            return $this->getMembersList(
                as_members: $as_members,
                fields: $fields,
                count: $count,
                managed: true,
                limit: $limit
            );
        } finally {
            $this->groups_scope = null;
            $this->scope_login = null;
        }
    }

    /**
     * Get members list
     *
     * @param bool           $as_members return the results as an array of
     *                                   Member object.
     * @param ?array<string> $fields     field(s) name(s) to get. Should be a string or
     *                                   an array. If null, all fields will be
     *                                   returned
     * @param bool           $count      true if we want to count members
     * @param bool           $staff      true if we want only staff members
     * @param bool           $managed    true if we want only managed groups
     * @param bool           $limit      true if we want records pagination
     * @param bool           $export     true if we are exporting
     *
     * @return ($as_members is true ? array<Adherent> : ResultSet)
     */
    public function getMembersList(
        bool $as_members = false,
        ?array $fields = null,
        bool $count = true,
        bool $staff = false,
        bool $managed = false,
        bool $limit = true,
        bool $export = false
    ): array|ResultSet {

        if ($limit === true) {
            //force count if limit is active
            $count = true;
        }

        try {
            $_mode = self::SHOW_LIST;
            if ($staff !== false) {
                $_mode = self::SHOW_STAFF;
            }
            if ($managed !== false) {
                $_mode = self::SHOW_MANAGED;
            }
            if ($export !== false) {
                $_mode = self::SHOW_EXPORT;
            }

            $select = $this->buildSelect(
                mode: $_mode,
                fields: $fields,
                photos: false,
                count: $count
            );

            //add limits to retrieve only relavant rows
            if ($limit === true) {
                $this->filters->setLimits($select);
            }

            $rows = $this->zdb->execute($select);
            $this->filters->query = $this->zdb->query_string;

            $members = [];
            if ($as_members) {
                $deps = [
                    'picture'   => false,
                    'groups'    => false
                ];
                foreach ($rows as $row) {
                    $members[] = $this->factory->make(Adherent::class, ['current_login' => $this->login, 'args' => $row, 'deps' => $deps]);
                }
            } else {
                $members = $rows;
            }
            return $members;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot list members', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Remove specified members
     *
     * @param int|array<int> $ids Members identifiers to delete
     */
    public function removeMembers(int|array $ids): bool
    {

        $processed = [];
        $pictures = [];
        $list = array_values(array_unique(array_filter(
            array_map(intval(...), array_filter(is_array($ids) ? $ids : [$ids], is_scalar(...))),
            static fn(int $id): bool => $id > 0
        )));

        if ($list === []) {
            Analog::log('No valid member to remove.', Analog::INFO);
            return false;
        }

        try {
            //members must keep a parent: those attached to removed ones only are to be detached or removed first
            $kept = $this->zdb->select(Adherent::PARENTS_TABLE, 'kept');
            $kept->columns([self::PK])->where->notIn('kept.id_parent', $list);
            $select = $this->zdb->select(Adherent::PARENTS_TABLE, 'links');
            $select->columns([self::PK])->where->in('links.id_parent', $list)->notIn('links.' . self::PK, $list);
            $select->where(new NotIn('links.' . self::PK, $kept));
            if ($this->zdb->execute($select)->count() > 0) {
                $this->errors[] = _T("Cannot remove the only parent of a member: detach or remove that member first");
                return false;
            }

            $this->zdb->beginTransaction();

            //Retrieve some information
            $select = $this->zdb->select(self::TABLE);
            $select->columns(
                [self::PK, 'nom_adh', 'prenom_adh', 'email_adh']
            )->where->in(self::PK, $list);

            $results = $this->zdb->execute($select);

            $infos = '';
            foreach ($results as $member) {
                $str_adh = $member->id_adh . ' (' . $member->nom_adh . ' '
                    . $member->prenom_adh . ')';
                $infos .= $str_adh . "\n";

                $p = new Picture($member->id_adh);
                if ($p->hasPicture()) {
                    //files are removed once changes are committed: a rollback could not restore them
                    $pictures[$str_adh] = $p;
                }

                $processed[] = $member;
            }

            //let plugins handle their own dependencies, within the transaction
            foreach ($processed as $p) {
                $this->emitter->dispatch(new GaletteEvent('member.before_remove', $p));
            }

            //delete contributions, through entities so their events are dispatched
            $this->removeMembersContributions($list);

            //get transactions
            $this->removeMembersTransactions($list);

            //delete groups membership/mamagmentship
            Groups::removeMembersFromGroups($this->zdb, $list);

            //delete reminders
            $del_qry = $this->zdb->delete(Reminder::TABLE);
            $del_qry->where->in(
                'reminder_dest',
                $list
            );
            $this->zdb->execute($del_qry);

            //delete dynamic fields values; file names are built from them
            $files = File::getStoredFiles($this->zdb, 'adh', $list);
            $del_qry = $this->zdb->delete(DynamicFieldsHandle::TABLE);
            $del_qry->where(['field_form' => 'adh']);
            $del_qry->where->in('item_id', $list);
            $this->zdb->execute($del_qry);
            $this->zdb->afterCommit(fn() => File::removeFiles($files));

            //delete geographic positions
            (new Positions($this->zdb))->remove(Coordinates::TYPE, $list);

            //delete members
            $del_qry = $this->zdb->delete(self::TABLE);
            $del_qry->where->in(
                self::PK,
                $list
            );
            $this->zdb->execute($del_qry);

            //pictures are removed once the outermost transaction is committed: a rollback must not lose them
            $this->zdb->afterCommit(fn() => $this->removeMembersPictures($pictures));

            //commit all changes
            $this->zdb->commit();

            foreach ($processed as $p) {
                $this->emitter->dispatch(new GaletteEvent('member.remove', $p));
            }

            //add a history entry
            $this->history->add(
                _T("Delete members cards, transactions and dues"),
                $infos
            );

            return true;
        } catch (Throwable $e) {
            if ($this->zdb->inTransaction()) {
                $this->zdb->rollback();
            }
            if (!$this->zdb->isForeignKeyException($e)) {
                Logs::exception($e, 'Unable to delete selected member(s)', Analog::ERROR);
                throw $e;
            }
            Analog::log(
                'Member still have existing dependencies in the '
                . 'database, maybe a mailing or some content from a '
                . 'plugin. Please remove dependencies before trying '
                . 'to remove him.',
                Analog::ERROR
            );
            $this->errors[] = _T("Cannot remove a member who still have dependencies (mailings, ...)");
            return false;
        }
    }

    /**
     * Remove contributions of members, through entities so their events are dispatched
     *
     * @param array<int> $list Members ids
     */
    private function removeMembersContributions(array $list): void
    {
        $select = $this->zdb->select(Contribution::TABLE);
        $select->where->in(self::PK, $list);
        foreach ($this->zdb->execute($select) as $row) {
            $contribution = $this->factory->make(
                Contribution::class,
                ['login' => $this->login, 'args' => $row]
            );
            if (!$contribution->remove(transaction: false)) {
                throw new \Exception('Unable to remove contribution #' . $contribution->id);
            }
        }
    }

    /**
     * Remove transactions of members, through entities so their events are dispatched
     *
     * @param array<int> $list Members ids
     */
    private function removeMembersTransactions(array $list): void
    {
        $select = $this->zdb->select(Transaction::TABLE);
        $select->where->in(self::PK, $list);
        $transactions = [];
        foreach ($this->zdb->execute($select) as $row) {
            $transactions[] = $this->factory->make(
                Transaction::class,
                ['login' => $this->login, 'args' => $row]
            );
        }

        if ($transactions === []) {
            return;
        }

        //contributions left on members transactions belong to other members:
        //unlink them, so removing transactions does not remove them
        $update = $this->zdb->update(Contribution::TABLE);
        $update->set([
            Transaction::PK => new Expression('NULL')
        ])->where->in(
            Transaction::PK,
            array_map(
                fn(Transaction $transaction): int => $transaction->id
                    ?? throw new \LogicException('Stored transaction has no id'),
                $transactions
            )
        );
        $this->zdb->execute($update);

        //delete transactions, through entities so their events are dispatched
        foreach ($transactions as $transaction) {
            if (!$transaction->remove($this->history, transaction: false)) {
                throw new \Exception('Unable to remove transaction #' . $transaction->id);
            }
        }
    }

    /**
     * Remove pictures of removed members
     *
     * @param array<string, Picture> $pictures Pictures, by member description
     */
    private function removeMembersPictures(array $pictures): void
    {
        foreach ($pictures as $str_adh => $picture) {
            if ($picture->delete()) {
                $this->history->add(
                    _T("Member Picture deleted"),
                    $str_adh
                );
            } else {
                Analog::log(
                    'Unable to delete picture for member ' . $str_adh,
                    Analog::ERROR
                );
            }
        }
    }

    /**
     * Get members list
     *
     * @param bool           $as_members return the results as an array of
     *                                   Member object.
     * @param ?array<string> $fields     field(s) name(s) to get. Should be a string or
     *                                   an array. If null, all fields will be
     *                                   returned
     *
     * @return ($as_members is true ? array<Adherent> : ResultSet)
     */
    public function getList(bool $as_members = false, ?array $fields = null): array|ResultSet
    {
        return $this->getMembersList(
            as_members: $as_members,
            fields: $fields,
            count: false,
            staff: false,
            managed: false,
            limit: true,
            export: false
        );
    }

    /**
     * Get members list with public information available
     *
     * @param bool $with_photos get only members which have uploaded a
     *                          photo (for gallery)
     *
     * @return array<string, Adherent[]>
     */
    public function getPublicList(bool $with_photos): array
    {

        if ($with_photos && Picture::getStoredIds() === []) {
            $this->count = 0;
            $this->filters->setCounter(0);
            return [
                'staff'     => [],
                'members'   => []
            ];
        }

        try {
            $this->extra_order = ['priorite_statut ASC'];
            $select = $this->buildSelect(
                mode: self::SHOW_PUBLIC_LIST,
                fields: null,
                photos: $with_photos,
                count: true
            );

            $this->filters->setLimits($select);

            $results = $this->zdb->execute($select);
            $deps = [
                'groups'    => false,
                'dues'      => false,
                'picture'   => $with_photos
            ];

            $staff = [];
            $members = [];
            foreach ($results as $row) {
                $member = $this->factory->make(Adherent::class, ['current_login' => $this->login, 'args' => $row, 'deps' => $deps]);
                if ($row->priorite_statut < self::NON_STAFF_MEMBERS) {
                    $staff[] = $member;
                } else {
                    $members[] = $member;
                }
            }
            return [
                'staff'     => $staff,
                'members'   => $members
            ];
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                'Cannot list members with public information (photos: '
                . $with_photos . ')',
                Analog::WARNING
            );
            throw $e;
        }
    }

    /**
     * Get members list with public information available
     *
     * @param bool $with_photos get only members which have uploaded a
     *                          photo (for gallery)
     *
     * @return array<string, Adherent[]|array<string, Adherent[]>>
     */
    public function getPublicStaffList(bool $with_photos): array
    {

        if ($with_photos && Picture::getStoredIds() === []) {
            $this->count = 0;
            $this->filters->setCounter(0);
            return [
                'staff' => [],
                'groups' => []
            ];
        }

        try {
            $this->extra_order = ['priorite_statut ASC'];
            $select = $this->buildSelect(
                mode: self::SHOW_STAFF_PUBLIC_LIST,
                fields: null,
                photos: $with_photos,
                count: true
            );

            $results = $this->zdb->execute($select);
            return $this->sortPublicStaff($results, $with_photos);
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                'Cannot list staff with public information (photos: '
                . $with_photos . ')',
                Analog::WARNING
            );
            throw $e;
        }
    }

    /**
     * Sort public staff members: staff members, and groups managers
     *
     * @param ResultSet $results     Public staff query results
     * @param bool      $with_photos Members with a photo only (for gallery)
     *
     * @return array<string, Adherent[]|array<string, Adherent[]>>
     */
    private function sortPublicStaff(ResultSet $results, bool $with_photos): array
    {
        $deps = [
            'groups'    => false,
            'dues'      => false,
            'picture'   => $with_photos
        ];

        $staff = [];
        $groups = [];
        foreach ($results as $row) {
            $member = $this->factory->make(Adherent::class, ['current_login' => $this->login, 'args' => $row, 'deps' => $deps]);
            if ($member->isStaff()) {
                $staff[$member->id] = $member;
                continue 1;
            }

            if ($this->preferences->pref_bool_groupsmanagers_are_staff) {
                $managed_groups = $member->getManagedGroups();
                foreach ($managed_groups as $managed_group) {
                    if ($with_photos) {
                        $staff[$member->id] = $member;
                    } else {
                        $groups[$managed_group->getName()][$member->id] = $member;
                    }
                }
            }
        }

        return [
            'staff' => $staff,
            'groups' => $groups
        ];
    }

    /**
     * Get valid identifiers among selected ones
     *
     * @param int|array<int|string> $ids an array of members id that has been selected
     *
     * @return ?list<int> null if none is valid
     */
    private function getSelectedIds(int|array $ids): ?array
    {
        if (!is_array($ids) || count($ids) < 1) {
            Analog::log('No member selected for labels.', Analog::INFO);
            return null;
        }

        $ids = array_values(array_unique(array_filter(
            array_map(intval(...), array_filter($ids, is_scalar(...))),
            fn(int $id): bool => $id > 0
        )));
        if (count($ids) < 1) {
            Analog::log('No valid member selected.', Analog::INFO);
            return null;
        }
        return $ids;
    }

    /**
     * Log that some requested members are not accessible
     *
     * @param int $requested Number of requested members
     * @param int $found     Number of accessible members
     */
    private function logInaccessibleMembers(int $requested, int $found): void
    {
        Analog::log(
            sprintf(
                'User #%1$d (%2$s) requested %3$d member(s), only %4$d are accessible or exist.',
                $this->login->id,
                $this->login->login,
                $requested,
                $found
            ),
            Analog::WARNING
        );
    }

    /**
     * Get list of members that has been selected
     *
     * @param int|array<int|string> $ids         an array of members id that has been selected
     * @param ?array<string>        $orderby     SQL order clause (optional)
     * @param bool                  $with_photos Should photos be loaded?
     * @param bool                  $as_members  Return Adherent[] or simple ResultSet
     * @param ?array<string>        $fields      Fields to use
     * @param bool                  $export      True if we are exporting
     * @param bool                  $dues        True if load dues as Adherent dependency
     * @param bool                  $parent      True if load parent as Adherent dependency
     * @param bool                  $unscoped    Do not restrict to members current user is allowed to see.
     *                                           For internal use only, never with ids coming from a request.
     * @param ?string               $permission  Another permission members must be granted on,
     *                                           like member:export to export them
     *
     * @return ($as_members is true ? array<int, Adherent>|false : array<int, ArrayObject<string, mixed>>|false)
     */
    public function getArrayList(
        int|array $ids,
        ?array $orderby = null,
        bool $with_photos = false,
        bool $as_members = true,
        ?array $fields = null,
        bool $export = false,
        bool $dues = false,
        bool $parent = false,
        bool $unscoped = false,
        ?string $permission = null
    ): array|false {
        $ids = $this->getSelectedIds($ids);
        if ($ids === null) {
            return false;
        }

        $scope = null;
        if ($unscoped === false && !$this->login->isCron()) {
            if (!$this->login->isLogged()) {
                Analog::log('Trying to list members without being logged in.', Analog::WARNING);
                return false;
            }
            $scope = $this->getGroupScope($this->getScopePermissions($permission), $this->login);
        }
        $scoped = $scope !== null;

        try {
            $select = $this->buildSelect(
                mode: $export === true ? self::SHOW_EXPORT : self::SHOW_ARRAY_LIST,
                fields: $fields,
                photos: false,
                count: false
            );
            $select->where->in('a.' . self::PK, $ids);
            if ($scoped) {
                $select->where($this->getAccessibleMembersPredicate($this->login, $scope));
            }
            foreach ($orderby ?? [] as $o) {
                $select->order($o);
            }

            $results = $this->zdb->execute($select);

            $members = [];
            $deps = [
                'picture'   => $with_photos,
                'groups'    => false,
                'dues'      => $dues,
                'parent'    => $parent
            ];
            foreach ($results as $o) {
                $members[] = $as_members === true
                    ? $this->factory->make(Adherent::class, ['current_login' => $this->login, 'args' => $o, 'deps' => $deps])
                    : $o;
            }

            if ($scoped && count($members) < count($ids)) {
                $this->logInaccessibleMembers(count($ids), count($members));
            }
            return $members;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot load members form ids array', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Permissions members lists are restricted on
     *
     * @param ?string $permission Another permission members must be granted on
     *
     * @return non-empty-array<string>
     */
    private function getScopePermissions(?string $permission): array
    {
        return $permission === null ? ['member:read'] : ['member:read', $permission];
    }

    /**
     * Restrict members to the ones current user is allowed to see:
     * themselves, their children, and members of the groups member:read is
     * granted on. This is the list equivalent of Adherent::canShow().
     *
     * @param Login      $login  Login instance
     * @param array<int> $groups Groups permissions are granted on
     */
    private function getAccessibleMembersPredicate(Login $login, array $groups): PredicateSet
    {
        $predicates = [(new Ownership($this->zdb))->predicate($login, 'a.' . self::PK)];

        if (count($groups) > 0) {
            $managed = $this->zdb->select(Group::GROUPSUSERS_TABLE, 'gr');
            $managed->columns([Adherent::PK]);
            $managed->where->in('gr.' . Group::PK, $groups);
            $predicates[] = new In('a.' . self::PK, $managed);
        }

        return new PredicateSet($predicates, PredicateSet::OP_OR);
    }

    /**
     * Set sponsoring, groups management and parents of listed members, rather than queries per row
     *
     * @param array<int, Adherent> $members Listed members
     */
    public function setListData(array $members): void
    {

        if (count($members) === 0) {
            return;
        }
        $ids = array_map(fn(Adherent $member): int => (int)$member->id, $members);

        $select = $this->zdb->select(Group::GROUPSMANAGERS_TABLE);
        $select->columns([Adherent::PK])->where([Adherent::PK => $ids]);
        $managers = [];
        foreach ($this->zdb->execute($select) as $row) {
            $managers[(int)$row->{Adherent::PK}] = true;
        }

        try {
            $sponsors = array_flip(Adherent::getSponsors($this->zdb, $this->preferences, $ids));
        } catch (\RuntimeException) {
            // no log: sponsoring period cannot be computed; isSponsor() reports it when asked
            $sponsors = null;
        }

        $select = $this->zdb->select(Adherent::PARENTS_TABLE);
        $select->columns([Adherent::PK, 'id_parent', 'can_edit'])
            ->where([Adherent::PK => $ids])
            ->order(['creation_date ASC', 'id_parent ASC']);
        $parents = [];
        foreach ($this->zdb->execute($select) as $row) {
            $parents[(int)$row->{Adherent::PK}][(int)$row->id_parent] = $row->can_edit == 1;
        }

        foreach ($members as $member) {
            $member->setListData(
                $sponsors !== null ? isset($sponsors[(int)$member->id]) : null,
                isset($managers[(int)$member->id]),
                $parents[(int)$member->id] ?? []
            );
        }
    }

    /**
     * Builds the SELECT statement
     *
     * @param int            $mode   the current mode (see self::SHOW_*)
     * @param ?array<string> $fields fields list to retrieve
     * @param bool           $photos true if we want to get only members with photos
     *                               Default to false, only relevant for SHOW_PUBLIC_LIST
     * @param bool           $count  true if we want to count members, defaults to false
     *
     * @return Select SELECT statement
     */
    private function buildSelect(int $mode, ?array $fields, bool $photos, bool $count = false): Select
    {

        try {
            //an empty list is not all fields
            if ($fields !== null && !in_array('id_adh', $fields)) {
                $fields[] = 'id_adh';
            }

            $fieldsList = $fields ?? ['*'];

            $select = $this->zdb->select(self::TABLE, 'a');

            $select->columns($fieldsList);

            $select->quantifier('DISTINCT');

            $select->join(
                name: ['so' => PREFIX_DB . Social::TABLE],
                on: 'a.' . Adherent::PK . '=so.' . Adherent::PK,
                columns: [],
                type: $select::JOIN_LEFT
            );

            $this->joinModeTables($select, $mode, $photos);

            $this->joinFilteredDynamicFields($select);

            $this->joinOrderDynamicField($select);

            $this->buildModeWhereClause($select, $mode);

            if ($count) {
                $this->proceedCount($select);
            }

            $this->buildOrderClause($select, $fields);

            return $select;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot build SELECT clause for members', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Join tables required by display mode
     *
     * @param Select $select Original select
     * @param int    $mode   Display mode
     * @param bool   $photos Only members with a picture
     */
    private function joinModeTables(Select $select, int $mode, bool $photos): void
    {
        switch ($mode) {
            case self::SHOW_STAFF:
            case self::SHOW_LIST:
            case self::SHOW_ARRAY_LIST:
            case self::SHOW_PUBLIC_LIST:
            case self::SHOW_STAFF_PUBLIC_LIST:
                if ($photos) {
                    //callers return early when no picture is stored, avoiding an empty IN ()
                    $select->where->in('a.' . self::PK, Picture::getStoredIds());
                }

                $select->join(
                    ['status' => PREFIX_DB . Status::TABLE],
                    'a.' . Status::PK . '=status.' . Status::PK,
                    ['priorite_statut']
                );
                break;
            case self::SHOW_EXPORT:
                $select->join(
                    ['status' => PREFIX_DB . Status::TABLE],
                    'a.' . Status::PK . '=status.' . Status::PK,
                    []
                );
                break;
            case self::SHOW_MANAGED:
                $select->join(
                    ['status' => PREFIX_DB . Status::TABLE],
                    'a.' . Status::PK . '=status.' . Status::PK
                );
                if ($this->groups_scope !== null) {
                    //same members as on their cards: themselves, their children, and members of the groups
                    $select->where(
                        $this->getAccessibleMembersPredicate($this->scope_login ?? $this->login, $this->groups_scope)
                    );
                } else {
                    $select->join(
                        ['gr' => PREFIX_DB . Group::GROUPSUSERS_TABLE],
                        'a.' . Adherent::PK . '=gr.' . Adherent::PK,
                        []
                    )->join(
                        ['m' => PREFIX_DB . Group::GROUPSMANAGERS_TABLE],
                        'gr.' . Group::PK . '=m.' . Group::PK,
                        []
                    )->where(['m.' . Adherent::PK => $this->login->id]);
                }
                break;
        }
    }

    /**
     * Join contributions and dynamic fields used in filters
     *
     * @param Select $select Original select
     */
    private function joinFilteredDynamicFields(Select $select): void
    {
        //check for contributions filtering
        if (
            $this->filters instanceof AdvancedMembersList
            && $this->filters->withinContributions()
        ) {
            $select->join(
                name: ['ct' => PREFIX_DB . Contribution::TABLE],
                on: 'ct.' . self::PK . '=a.' . self::PK,
                columns: [],
                type: $select::JOIN_LEFT
            );
        }

        //check if there are dynamic fields in filter
        $hasDf = false;
        $dfs = [];
        if ($this->filters instanceof AdvancedMembersList && ((bool)count($this->filters->free_search) && !isset($this->filters->free_search['empty']))) {
            $free_searches = $this->filters->free_search;
            foreach ($free_searches as $fs) {
                if (str_starts_with((string)$fs['field'], 'dyn_')) {
                    // simple dynamic fields
                    $hasDf = true;
                    $dfs[] = (int)str_replace('dyn_', '', (string)$fs['field']);
                }
            }
        }

        //check if there are dynamic fields for contributions in filter
        $hasDfc = false;

        if ($this->filters instanceof AdvancedMembersList && $this->filters->withinContributions() && count($this->filters->contrib_dynamic) > 0) {
            $hasDfc = true;
        }

        if ($hasDfc === true) {
            $select->join(
                name: ['dfc' => PREFIX_DB . DynamicFieldsHandle::TABLE],
                on: 'dfc.item_id=ct.' . Contribution::PK,
                columns: [],
                type: $select::JOIN_LEFT
            );
        }

        // simple dynamic fields
        if ($hasDf === true) {
            foreach ($dfs as $df) {
                $subselect = $this->zdb->select(DynamicFieldsHandle::TABLE, 'df');
                $subselect->columns(
                    [
                        'item_id'   => 'item_id',
                        'val'       => 'field_val'
                    ]
                );
                $subselect->where(['df.field_form' => 'adh']);
                $subselect->where(['df.field_id' => $df]);
                $select->join(
                    name: ['df' . $df => $subselect],
                    on: 'a.id_adh = df' . $df . '.item_id',
                    columns: [],
                    type: $select::JOIN_LEFT
                );
            }
        }
    }

    /**
     * Join dynamic field members are ordered by
     *
     * @param Select $select Original select
     */
    private function joinOrderDynamicField(Select $select): void
    {
        //order by a dynamic field: its value has to be selected, DISTINCT requires it on PostgreSQL
        $this->order_dynamic = $this->getOrderDynamicField();
        if ($this->order_dynamic !== null) {
            $subselect = $this->zdb->select(DynamicFieldsHandle::TABLE, 'dfs');
            $subselect->columns(
                [
                    'item_id'   => 'item_id',
                    'val'       => 'field_val'
                ]
            );
            $subselect->where([
                'dfs.field_form'    => 'adh',
                'dfs.field_id'      => $this->order_dynamic->getId(),
                'dfs.val_index'     => 1
            ]);
            $select->join(
                name: ['dfsort' => $subselect],
                on: 'a.id_adh = dfsort.item_id',
                columns: [
                    //empty values last, whatever the direction and the database engine
                    'dyn_sort_empty'    => new Expression(
                        'CASE WHEN NULLIF(dfsort.val, \'\') IS NULL THEN 1 ELSE 0 END'
                    ),
                    'dyn_sort'          => new Expression('NULLIF(dfsort.val, \'\')')
                ],
                type: $select::JOIN_LEFT
            );
        }
    }

    /**
     * Build where clause depending on display mode
     *
     * @param Select $select Original select
     * @param int    $mode   Display mode
     */
    private function buildModeWhereClause(Select $select, int $mode): void
    {
        if ($mode == self::SHOW_LIST || $mode == self::SHOW_MANAGED) {
            $this->addCriteria($select);
        } elseif ($mode == self::SHOW_PUBLIC_LIST) {
            $select->where(
                [
                    new PredicateSet(
                        [
                            new Operator(
                                'a.date_echeance',
                                '>=',
                                date('Y-m-d')
                            ),
                            new Operator(
                                'a.bool_exempt_adh',
                                '=',
                                new Expression('true')
                            )
                        ],
                        PredicateSet::OP_OR
                    ),
                    new PredicateSet(
                        [
                            new Operator(
                                'a.bool_display_info',
                                '=',
                                new Expression('true')
                            ),
                            new Operator(
                                'a.activite_adh',
                                '=',
                                new Expression('true')
                            )
                        ],
                        PredicateSet::OP_AND
                    )
                ]
            );
        } elseif ($mode === self::SHOW_STAFF_PUBLIC_LIST) {
            $this->buildStaffPublicWhereClause($select);
        }

        if ($mode === self::SHOW_STAFF) {
            $select->where->lessThan(
                'status.priorite_statut',
                self::NON_STAFF_MEMBERS
            );
        }
    }

    /**
     * Build where clause for public staff list
     *
     * @param Select $select Original select
     */
    private function buildStaffPublicWhereClause(Select $select): void
    {
        $select->where->equalTo('a.bool_display_info', right: true);

        if ($this->preferences->pref_bool_groupsmanagers_are_staff) {
            $select->join(
                name: ['gr' => PREFIX_DB . Group::GROUPSMANAGERS_TABLE],
                on: 'a.' . Adherent::PK . '=gr.' . Adherent::PK,
                columns: [],
                type: $select::JOIN_LEFT
            );
            $select->where
                ->nest()
                ->lessThan(
                    'status.priorite_statut',
                    self::NON_STAFF_MEMBERS
                )
                ->or
                ->isNotNull('gr.' . Group::PK);
        } else {
            $select->where->lessThan(
                'status.priorite_statut',
                self::NON_STAFF_MEMBERS
            );
        }
    }

    /**
     * Add filters criteria, apart from existing conditions
     *
     * Criteria may be joined with OR, members current user can access must remain limited.
     *
     * @param Select $select Original select
     */
    private function addCriteria(Select $select): void
    {
        $conditions = $select->where;
        $criteria = new Where();

        //passing a Where instance replaces the current one
        $select->where($criteria);
        $this->buildWhereClause($select);
        $select->where($conditions);

        if ($criteria->count() > 0) {
            $select->where->addPredicate($criteria);
        }
    }

    /**
     * Count members from the query
     *
     * @param Select $select Original select
     */
    private function proceedCount(Select $select): void
    {

        try {
            $countSelect = clone $select;
            $countSelect->reset($countSelect::COLUMNS);
            $countSelect->reset($countSelect::ORDER);
            $countSelect->reset($countSelect::HAVING);
            $joins = $countSelect->joins;
            $countSelect->reset($countSelect::JOINS);
            foreach ($joins as $join) {
                $countSelect->join(
                    name: $join['name'],
                    on: $join['on'],
                    columns: [],
                    type: $join['type']
                );
                unset($join['columns']);
            }
            $countSelect->columns(
                [
                    'count' => new Expression('count(DISTINCT a.' . self::PK . ')')
                ]
            );

            $have = $select->having;
            if ($have->count() > 0) {
                foreach ($have->getPredicates() as $h) {
                    $countSelect->where($h);
                }
            }

            $this->count = (int)$this->zdb->executeRow($countSelect)->count;
            $this->filters->setCounter($this->count);
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot count members', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Builds the order clause
     *
     * @param Select         $select Original select
     * @param ?array<string> $fields Fields list to ensure ORDER clause
     *                               references selected fields. Optional.
     */
    private function buildOrderClause(Select $select, ?array $fields = null): Select
    {
        $order = [...$this->extra_order, ...$this->getOrder($fields)];

        //anyway, we want to order by firstname, lastname
        foreach (['nom_adh', 'prenom_adh'] as $field_name) {
            if ($this->canOrderBy($field_name, $fields)) {
                $order[] = $field_name . ' ' . $this->filters->getDirection();
            }
        }

        //unique last column, so that no row is skipped nor repeated from one page to another
        if (!in_array($this->filters->orderby, [self::ORDERBY_ID, self::PK], strict: true)) {
            $order[] = 'a.' . self::PK . ' ' . $this->filters->getDirection();
        }

        $select->order($order);
        return $select;
    }

    /**
     * Get order from requested one
     *
     * @param ?array<string> $fields Fields list to ensure ORDER clause
     *                               references selected fields. Optional.
     *
     * @return array<string>
     */
    private function getOrder(?array $fields): array
    {
        $field_names = match ($this->filters->orderby) {
            self::ORDERBY_NICKNAME => ['pseudo_adh'],
            self::ORDERBY_STATUS => ['priorite_statut'],
            self::ORDERBY_MODIFDATE => ['date_modif_adh'],
            'list_adh_contribstatus', self::ORDERBY_FEE_STATUS => ['bool_exempt_adh', 'date_echeance'],
            self::ORDERBY_ID => ['id_adh'],
            //defaults; parents are a list, not a column to order by
            'list_adh_name', 'nom_adh', 'prenom_adh', 'parent_id', self::ORDERBY_NAME => [],
            default => null
        };

        if ($field_names === null) {
            return $this->getOtherOrder($fields);
        }

        $order = [];
        foreach ($field_names as $field_name) {
            if ($this->canOrderBy($field_name, $fields)) {
                $order[] = $field_name . ' ' . $this->filters->getDirection();
            }
        }
        return $order;
    }

    /**
     * Get order on a dynamic field or on another member field
     *
     * @param ?array<string> $fields Fields list to ensure ORDER clause
     *                               references selected fields. Optional.
     *
     * @return array<string>
     */
    private function getOtherOrder(?array $fields): array
    {
        if (ListsConfig::getDynamicId((string)$this->filters->orderby) !== null) {
            //invalid dynamic fields fall back to default order
            if ($this->order_dynamic !== null) {
                return [
                    'dyn_sort_empty ASC',
                    'dyn_sort ' . $this->filters->getDirection()
                ];
            }
        } elseif ($this->canOrderBy((string)$this->filters->orderby, $fields)) {
            return ['a.' . $this->filters->orderby . ' ' . $this->filters->getDirection()];
        }
        return [];
    }

    /**
     * Is field allowed to order? it should be present in
     * provided fields list (those that are SELECT'ed).
     *
     * @param string         $field_name Field name to order by
     * @param ?array<string> $fields     SELECTE'ed fields
     */
    private function canOrderBy(string $field_name, ?array $fields): bool
    {
        if (!$this->isFieldVisible($field_name === 'priorite_statut' ? Status::PK : $field_name)) {
            Analog::log(
                'Cannot order members by ' . $field_name . ', current user cannot see it.',
                Analog::INFO
            );
            return false;
        }

        if ($fields === null) {
            return true;
        } elseif (in_array($field_name, $fields)) {
            return true;
        } else {
            Analog::log(
                'Trying to order by ' . $field_name . ' while it is not in '
                . 'selected fields.',
                Analog::WARNING
            );
            return false;
        }
    }

    /**
     * Can current user see a member field, or what it holds, in members lists?
     *
     * @param string $field Field name
     */
    private function isFieldVisible(string $field): bool
    {
        $login = $this->scope_login ?? $this->login;
        if ($login->isCron()) {
            return true;
        }

        if ($field === 'mdp_adh') {
            return false;
        }

        //lists always show the identifier, and tell active accounts, dues exemptions and administrators
        if (in_array($field, [self::PK, 'activite_adh', 'bool_exempt_adh', 'bool_admin_adh'])) {
            return true;
        }

        //members pages always show status and due date
        if ($login->isLogged() && in_array($field, [Status::PK, 'date_echeance'])) {
            return true;
        }

        $shown_with = [
            'prenom_adh' => 'nom_adh', //full name
            'date_echeance' => 'list_adh_contribstatus' //state of dues
        ];
        $access_level = $login->getAccessLevel();
        foreach (array_filter([$field, $shown_with[$field] ?? null]) as $name) {
            if (
                $this->fields_config->isVisibleFor($name, $access_level)
                || $this->lists_config->isVisibleFor($name, $access_level)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Can members be filtered on a field?
     *
     * Only on fields current user can see. There is nothing to hide when nobody is logged in:
     * filters are not set from a request. Social networks are shown along the member,
     * unless they are disabled.
     *
     * @param string $field Field name
     */
    public function canFilterOn(string $field): bool
    {
        if ($field === 'socials') {
            return !$this->preferences->pref_disable_members_socials;
        }

        $login = $this->scope_login ?? $this->login;
        if (!$login->isLogged() || $login->isCron()) {
            return $field !== 'info_adh';
        }

        return $this->isFieldVisible($field);
    }

    /**
     * Check fields a criteria relies on; no member matches if none can be used.
     *
     * Ignoring the criteria would silently add members to the selection.
     *
     * @param Select        $select Original select
     * @param array<string> $fields Fields names
     *
     * @return array<string> Fields that can be used
     */
    private function getUsableFields(Select $select, array $fields): array
    {
        $usable = array_values(array_filter($fields, $this->canFilterOn(...)));
        if ($usable === []) {
            Analog::log(
                'Cannot filter members on ' . implode(', ', $fields) . ', current user cannot see it.',
                Analog::INFO
            );
            $select->where('false = true');
        }
        return $usable;
    }

    /**
     * Builds where clause, for filtering on simple list mode
     *
     * @param Select $select Original select
     */
    private function buildWhereClause(Select $select): void
    {

        try {
            if (in_array($this->filters->email_filter, [self::FILTER_W_EMAIL, self::FILTER_WO_EMAIL])) {
                $this->getUsableFields($select, ['email_adh']);
            }
            if ($this->filters->email_filter == self::FILTER_W_EMAIL) {
                $this->filterOnEmail($select, with: true);
            }
            if ($this->filters->email_filter == self::FILTER_WO_EMAIL) {
                $this->filterOnEmail($select, with: false);
            }

            if ($this->filters->filter_str != '') {
                $this->buildFilterStrClause($select, $this->filters->filter_str);
            }

            if ($this->filters->membership_filter) {
                $this->buildMembershipClause($select);
            }

            if ($this->parents_for !== null) {
                //members are attached on a single level: one that has parents cannot be a parent
                $children = $this->zdb->select(Adherent::PARENTS_TABLE);
                $children->columns([self::PK]);
                $select->where(new NotIn('a.' . self::PK, $children));
                $select->where->notEqualTo('a.' . self::PK, $this->parents_for);
            }

            if ($this->children_for !== null) {
                //the other way round: a member others are attached to cannot be attached
                $parents = $this->zdb->select(Adherent::PARENTS_TABLE);
                $parents->columns(['id_parent']);
                $select->where(new NotIn('a.' . self::PK, $parents));
                $select->where->notEqualTo('a.' . self::PK, $this->children_for);
            }

            if ($this->filters->filter_account) {
                switch ($this->filters->filter_account) {
                    case self::ACTIVE_ACCOUNT:
                        $select->where('a.activite_adh=true');
                        break;
                    case self::INACTIVE_ACCOUNT:
                        $select->where('a.activite_adh=false');
                        break;
                }
            }

            $this->buildGroupClause($select);

            if ($this->filters instanceof AdvancedMembersList) {
                $this->buildAdvancedWhereClause($select);
            }
        } catch (Throwable $e) {
            Logs::exception($e, __METHOD__, Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Builds where clause for the search string
     *
     * @param Select $select     Original select
     * @param string $filter_str Search string
     */
    private function buildFilterStrClause(Select $select, string $filter_str): void
    {
        $token = '%' . mb_strtolower($filter_str) . '%';
        $field_filter = $this->filters->field_filter ?? self::FILTER_NAME;
        $fields = isset(self::FILTER_FIELDS[$field_filter])
            ? $this->getUsableFields($select, self::FILTER_FIELDS[$field_filter])
            : [];
        switch ($field_filter) {
            case self::FILTER_NAME:
                if ($fields === []) {
                    break;
                }
                if ($this->zdb->isPostgres()) {
                    $sep = " || ' ' || ";
                    $pre = '';
                    $post = '';
                } else {
                    $sep = ', " ", ';
                    $pre = 'CONCAT(';
                    $post = ')';
                }

                $clauses = [];
                foreach ([$fields, ['prenom_adh', 'nom_adh', 'pseudo_adh']] as $names) {
                    $columns = array_map(
                        fn(string $field): string => 'LOWER(a.' . $field . ')',
                        array_intersect($names, $fields)
                    );
                    $clauses[] = $pre . implode($sep, $columns) . $post . ' LIKE ?';
                }
                $select->where(
                    new Expression('(' . implode(' OR ', $clauses) . ')', [$token, $token])
                );
                break;
            case self::FILTER_COMPANY_NAME:
            case self::FILTER_ADDRESS:
            case self::FILTER_MAIL:
            case self::FILTER_JOB:
            case self::FILTER_INFOS:
                $clauses = array_map(
                    fn(string $field): string => match ($field) {
                        'cp_adh' => 'a.cp_adh',
                        'socials' => 'LOWER(so.url)',
                        default => 'LOWER(a.' . $field . ')'
                    } . ' LIKE ?',
                    $fields
                );
                if ($clauses !== []) {
                    $select->where(
                        new Expression(
                            '(' . implode(' OR ', $clauses) . ')',
                            array_fill(0, count($clauses), $token)
                        )
                    );
                }
                break;
            case self::FILTER_NUMBER:
                $select->where->equalTo('a.num_adh', $filter_str);
                break;
            case self::FILTER_ID:
                $select->where->equalTo('a.id_adh', $filter_str);
                break;
        }
    }

    /**
     * Builds where clause for membership filter
     *
     * @param Select $select Original select
     */
    private function buildMembershipClause(Select $select): void
    {
        switch ($this->filters->membership_filter) {
            case self::MEMBERSHIP_NEARLY:
                $now = new DateTime();
                $due_date = clone $now;
                $due_date->modify('+30 days');
                $select->where
                    ->greaterThanOrEqualTo(
                        'a.date_echeance',
                        $now->format('Y-m-d')
                    )->lessThanOrEqualTo(
                        'a.date_echeance',
                        $due_date->format('Y-m-d')
                    )->equalTo('a.bool_exempt_adh', new Expression('false'));
                break;
            case self::MEMBERSHIP_LATE:
                $select->where
                    ->lessThan(
                        'a.date_echeance',
                        date('Y-m-d', time())
                    )->equalTo('a.bool_exempt_adh', new Expression('false'));
                break;
            case self::MEMBERSHIP_UP2DATE:
                $select->where(
                    '(' . 'a.date_echeance >= \'' . date('Y-m-d', time())
                    . '\' OR a.bool_exempt_adh=true)'
                );
                break;
            case self::MEMBERSHIP_NEVER:
                $select->where('a.date_echeance IS NULL')
                    ->where('a.bool_exempt_adh = false');
                break;
            case self::MEMBERSHIP_STAFF:
                $select->where->lessThan(
                    'status.priorite_statut',
                    self::NON_STAFF_MEMBERS
                );
                break;
            case self::MEMBERSHIP_ADMIN:
                $select->where->equalTo('a.bool_admin_adh', right: true);
                break;
            case self::MEMBERSHIP_NONE:
                $select->where->equalTo('a.id_statut', Status::DEFAULT_STATUS);
                break;
        }
    }

    /**
     * Builds where clause for group filter
     *
     * @param Select $select Original select
     */
    private function buildGroupClause(Select $select): void
    {
        if ($this->filters->group_filter === self::GROUP_NONE) {
            $grouped = $this->zdb->select(Group::GROUPSUSERS_TABLE, 'gn');
            $grouped->columns([Adherent::PK]);
            $select->where(new NotIn('a.' . self::PK, $grouped));
        } elseif ($this->filters->group_filter) {
            $select->join(
                name: ['g' => PREFIX_DB . Group::GROUPSUSERS_TABLE],
                on: 'a.' . Adherent::PK . '=g.' . Adherent::PK,
                columns: [],
                type: $select::JOIN_LEFT
            )->join(
                name: ['gs' => PREFIX_DB . Group::TABLE],
                on: 'gs.' . Group::PK . '=g.' . Group::PK,
                columns: [],
                type: $select::JOIN_LEFT
            )->where(
                //the `gs.parent_group = NULL` term this clause used to
                //carry could never be true, and has been dropped
                new PredicateSet(
                    [
                        new Operator('g.' . Group::PK, '=', $this->filters->group_filter),
                        new Operator('gs.parent_group', '=', $this->filters->group_filter)
                    ],
                    PredicateSet::OP_OR
                )
            );
        }
    }

    /**
     * Get the dynamic field list is ordered by, if any
     *
     * @return ?DynamicField null if order is not on a dynamic field that can be used to sort
     */
    private function getOrderDynamicField(): ?DynamicField
    {

        $field_id = ListsConfig::getDynamicId((string)$this->filters->orderby);
        if ($field_id === null) {
            return null;
        }

        $field = DynamicField::loadFieldType($this->zdb, $field_id);
        if ($field === false || !$this->canSearchDynamicField($field, 'adh') || !ListsConfig::isSortable($field)) {
            Analog::log(
                'Cannot order members by dynamic field #' . $field_id,
                Analog::WARNING
            );
            return null;
        }

        return $field;
    }

    /**
     * Can current user search on a dynamic field?
     *
     * @param DynamicField|false $field Dynamic field, false if it does not exist
     * @param string             $form  Expected form name
     */
    private function canSearchDynamicField(DynamicField|false $field, string $form): bool
    {
        return $field !== false
            && $field->getForm() === $form
            && $field->isAccessible($this->login->getAccessLevel());
    }

    /**
     * Members who had a membership over a period
     *
     * A member counts on the period when one of their membership contributions
     * (donations excluded) begins on or before the end of the period, and ends
     * after its beginning. The end bound is strict on purpose: some older
     * contributions end on the first day of the next period, they must not
     * count in that one.
     *
     * Use it as a sub query: `$select->where->in('a.id_adh', $sub)`. Joining
     * contributions instead would duplicate members, and mix this criteria with
     * the other contributions filters.
     *
     * @param Db                  $zdb   Database instance
     * @param ?\DateTimeInterface $begin First day of the period, no limit if null
     * @param ?\DateTimeInterface $end   Last day of the period, no limit if null
     */
    public static function getMembershipOverPeriodSelect(
        Db $zdb,
        ?\DateTimeInterface $begin,
        ?\DateTimeInterface $end
    ): Select {
        $select = $zdb->select(Contribution::TABLE, 'mp');
        $select->columns([self::PK])
            ->join(
                ['mpt' => PREFIX_DB . ContributionsTypes::TABLE],
                'mp.' . ContributionsTypes::PK . '=mpt.' . ContributionsTypes::PK,
                []
            );
        $select->where->notEqualTo('mpt.cotis_extension', ContributionsTypes::DONATION_TYPE);
        if ($end instanceof \DateTimeInterface) {
            $select->where->lessThanOrEqualTo('mp.date_debut_cotis', $end->format('Y-m-d'));
        }
        if ($begin instanceof \DateTimeInterface) {
            $select->where->greaterThan('mp.date_fin_cotis', $begin->format('Y-m-d'));
        }

        return $select;
    }

    /**
     * Members whose first membership began between two dates
     *
     * Only the first membership contribution (donations excluded) is taken
     * into account: whether memberships have been renewed every year since is
     * not checked.
     *
     * Use it as a sub query: `$select->where->in('a.id_adh', $sub)`.
     *
     * @param Db                  $zdb   Database instance
     * @param ?\DateTimeInterface $begin Lower bound, no limit if null
     * @param ?\DateTimeInterface $end   Upper bound, no limit if null
     */
    public static function getFirstMembershipSelect(
        Db $zdb,
        ?\DateTimeInterface $begin,
        ?\DateTimeInterface $end
    ): Select {
        $select = $zdb->select(Contribution::TABLE, 'fm');
        $select->columns([self::PK])
            ->join(
                ['fmt' => PREFIX_DB . ContributionsTypes::TABLE],
                'fm.' . ContributionsTypes::PK . '=fmt.' . ContributionsTypes::PK,
                []
            )
            ->group('fm.' . self::PK);
        $select->where->notEqualTo('fmt.cotis_extension', ContributionsTypes::DONATION_TYPE);
        if ($begin instanceof \DateTimeInterface) {
            $select->having(
                new Expression('MIN(fm.date_debut_cotis) >= ?', [$begin->format('Y-m-d')])
            );
        }
        if ($end instanceof \DateTimeInterface) {
            $select->having(
                new Expression('MIN(fm.date_debut_cotis) <= ?', [$end->format('Y-m-d')])
            );
        }

        return $select;
    }

    /**
     * Beginning date of the oldest membership contribution
     *
     * @param Db $zdb Database instance
     */
    public static function getOldestMembershipDate(Db $zdb): ?\Safe\DateTimeImmutable
    {
        $select = $zdb->select(Contribution::TABLE, 'om');
        $select->columns(['oldest' => new \Laminas\Db\Sql\Expression('MIN(om.date_debut_cotis)')])
            ->join(
                ['omt' => PREFIX_DB . ContributionsTypes::TABLE],
                'om.' . ContributionsTypes::PK . '=omt.' . ContributionsTypes::PK,
                []
            );
        $select->where->notEqualTo('omt.cotis_extension', ContributionsTypes::DONATION_TYPE);

        $oldest = $zdb->execute($select)->current()->oldest ?? null;
        if ($oldest === null) {
            return null;
        }

        return new \Safe\DateTimeImmutable((string)$oldest);
    }

    /**
     * Builds where clause, for advanced filtering on simple list mode
     *
     * @param Select $select Original select
     */
    private function buildAdvancedWhereClause(Select $select): void
    {

        if (!$this->filters instanceof AdvancedMembersList) {
            return;
        }

        $filters = $this->filters;
        if ($filters->withinContributions() || $filters->withinMemberships()) {
            $this->restrictToReadableContributions($select);
        }
        $this->buildGroupsWhereClause($select, $filters);
        $this->buildDatesWhereClause($select, $filters);
        $this->buildMembershipDatesWhereClause($select, $filters);
        $this->buildMemberInfosWhereClause($select, $filters);
        $this->buildContributionsWhereClause($select, $filters);

        foreach ($filters->contrib_dynamic as $k => $cd) {
            $this->addContribDynamicCriteria(select: $select, filters: $filters, k: $k, cd: $cd);
        }

        if (
            count($filters->free_search) > 0
            && !isset($filters->free_search['empty'])
        ) {
            $allowed = $this->getAllowedSearchFields();

            foreach ($filters->free_search as $fs) {
                $this->addFreeSearchCriteria(select: $select, filters: $filters, fs: $fs, allowed: $allowed);
            }
        }
    }

    /**
     * Builds where clause on groups for advanced filtering
     *
     * Search members who belong to any (OR) or all (AND) listed groups.
     * Idea is to build an array of members ID that fits groups selection
     * we will use in the final query.
     *
     * @param Select              $select  Original select
     * @param AdvancedMembersList $filters Filters
     */
    private function buildGroupsWhereClause(Select $select, AdvancedMembersList $filters): void
    {
        if (
            count($filters->groups_search) === 0
            || isset($filters->groups_search['empty'])
        ) {
            return;
        }

        $mids = $this->getGroupsMembers($filters);
        if (count($mids)) {
            //limit on found members
            $select->where->in('a.id_adh', $mids);
        } else {
            //no match in groups, end of game.
            $select->where('false = true');
        }
    }

    /**
     * Get members matching groups search
     *
     * The OR case is quite simple, AND is a bit more complex; since we must
     * check each member do belongs to all listed groups.
     *
     * @param AdvancedMembersList $filters Filters
     *
     * @return array<int|string,mixed>
     */
    private function getGroupsMembers(AdvancedMembersList $filters): array
    {
        $wheregroups = [];

        foreach ($filters->groups_search as $gs) { // then add a row for each group
            $wheregroups[] = $gs['group'];
        }

        $gselect = $this->zdb->select(Group::GROUPSUSERS_TABLE, 'gu');
        $gselect->columns(
            ['id_adh']
        )->join(
            name: ['g' => PREFIX_DB . Group::TABLE],
            on: 'gu.id_group=g.' . Group::PK,
            columns: [],
            type: $gselect::JOIN_LEFT
        )->where(
            [
                'g.id_group'        => ':group',
                'g.parent_group'    => ':pgroup'
            ],
            PredicateSet::OP_OR
        );
        $gselect->group(['gu.id_adh']);

        $stmt = $this->zdb->sql->prepareStatementForSqlObject($gselect);

        $mids = [];
        $ids = [];
        foreach ($filters->groups_search as $gs) { // then add a row for each ig/searched group pair
            $gresults = $stmt->execute(
                [
                    'group'    => $gs['group'],
                    'pgroup'   => $gs['group']
                ]
            );
            $this->addGroupResults(
                gresults: $gresults,
                log_op: $filters->groups_search_log_op,
                ids: $ids,
                mids: $mids
            );
        }

        foreach ($ids as $id_adh => $count) {
            if ($count == count($wheregroups)) {
                $mids[$id_adh] = $id_adh;
            }
        }

        return $mids;
    }

    /**
     * Add members found in a group
     *
     * @param iterable<array<string,mixed>> $gresults Group members
     * @param int                           $log_op   Logical operator
     * @param array<int|string,int>         $ids      Number of groups each member is in, for AND operator
     * @param array<int|string,mixed>       $mids     Found members, for OR operator
     */
    private function addGroupResults(iterable $gresults, int $log_op, array &$ids, array &$mids): void
    {
        switch ($log_op) {
            case AdvancedMembersList::OP_AND:
                foreach ($gresults as $gresult) {
                    $ids[$gresult['id_adh']] ??= 0;
                    $ids[$gresult['id_adh']] += 1;
                }
                break;
            case AdvancedMembersList::OP_OR:
                foreach ($gresults as $gresult) {
                    $mids[$gresult['id_adh']] = $gresult['id_adh'];
                }
                break;
        }
    }

    /**
     * Builds where clause on dates for advanced filtering
     *
     * @param Select              $select  Original select
     * @param AdvancedMembersList $filters Filters
     */
    private function buildDatesWhereClause(Select $select, AdvancedMembersList $filters): void
    {
        $dates = [
            'a.ddn_adh'               => 'birth_date',
            'a.date_crea_adh'         => 'creation_date',
            'a.date_modif_adh'        => 'modif_date',
            'a.date_echeance'         => 'due_date',
            'ct.date_enreg'         => 'contrib_creation_date',
            'ct.date_debut_cotis'   => 'contrib_begin_date',
            'ct.date_fin_cotis'     => 'contrib_end_date'
        ];

        foreach ($dates as $field => $property) {
            $start = $filters->getResolvedDate($property . '_begin', $this->preferences);
            $end = $filters->getResolvedDate($property . '_end', $this->preferences);
            if (str_starts_with($field, 'a.') && ($start || $end)) {
                $this->getUsableFields($select, [substr($field, 2)]);
            }
            SqlDatesHelper::addDateRange(select: $select, field: $field, start: $start, end: $end);
        }
    }

    /**
     * Builds where clause on membership period and first membership for advanced filtering
     *
     * @param Select              $select  Original select
     * @param AdvancedMembersList $filters Filters
     */
    private function buildMembershipDatesWhereClause(Select $select, AdvancedMembersList $filters): void
    {
        $period_begin = $filters->getResolvedDate('membership_period_begin', $this->preferences);
        $period_end = $filters->getResolvedDate('membership_period_end', $this->preferences);
        if ($period_begin || $period_end) {
            $select->where->in(
                'a.' . self::PK,
                self::getMembershipOverPeriodSelect(
                    $this->zdb,
                    $period_begin ? new DateTime($period_begin) : null,
                    $period_end ? new DateTime($period_end) : null
                )
            );
        }

        $first_begin = $filters->getResolvedDate('first_membership_date_begin', $this->preferences);
        $first_end = $filters->getResolvedDate('first_membership_date_end', $this->preferences);
        if ($first_begin || $first_end) {
            $select->where->in(
                'a.' . self::PK,
                self::getFirstMembershipSelect(
                    $this->zdb,
                    $first_begin ? new DateTime($first_begin) : null,
                    $first_end ? new DateTime($first_end) : null
                )
            );
        }
    }

    /**
     * Builds where clause on public information and status for advanced filtering
     *
     * @param Select              $select  Original select
     * @param AdvancedMembersList $filters Filters
     */
    private function buildMemberInfosWhereClause(Select $select, AdvancedMembersList $filters): void
    {
        if ($filters->show_public_infos) {
            switch ($filters->show_public_infos) {
                case self::FILTER_W_PUBINFOS:
                    $this->getUsableFields($select, ['bool_display_info']);
                    $select->where('a.bool_display_info = true');
                    break;
                case self::FILTER_WO_PUBINFOS:
                    $this->getUsableFields($select, ['bool_display_info']);
                    $select->where('a.bool_display_info = false');
                    break;
                case self::FILTER_DC_PUBINFOS:
                    //nothing to do here.
                    break;
            }
        }

        if ($filters->status) {
            $select->where->in(
                'a.id_statut',
                is_array($filters->status) ? $filters->status : [$filters->status]
            );
        }
    }

    /**
     * Can members be filtered on their contributions?
     *
     * Contributions must be readable, on some groups at least. There is nothing to hide when
     * nobody is logged in: filters are not set from a request.
     */
    public function canFilterOnContributions(): bool
    {
        return $this->getContributionsScope() !== [];
    }

    /**
     * Get the groups current user can read contributions of
     *
     * @return ?array<int> Null for all, groups identifiers otherwise
     */
    private function getContributionsScope(): ?array
    {
        $login = $this->scope_login ?? $this->login;
        if (!$login->isLogged() || $login->isCron()) {
            return null;
        }
        return $this->getGroupScope('contribution:read', $login);
    }

    /**
     * Only match members whose contributions can be read by current user; none if there are not any.
     *
     * Ignoring criteria on contributions would silently add members to the selection.
     *
     * @param Select $select Original select
     */
    private function restrictToReadableContributions(Select $select): void
    {
        $groups = $this->getContributionsScope();
        if ($groups === []) {
            Analog::log(
                'Cannot filter members on contributions, current user cannot see them.',
                Analog::INFO
            );
            $select->where('false = true');
            return;
        }

        $login = $this->scope_login ?? $this->login;
        (new MembersScope($this->zdb, $login, $groups))->restrict(
            select: $select,
            column: 'a.' . self::PK,
            parent: $groups === null ? null : $login->id
        );
    }

    /**
     * Builds where clause on contributions for advanced filtering
     *
     * @param Select              $select  Original select
     * @param AdvancedMembersList $filters Filters
     */
    private function buildContributionsWhereClause(Select $select, AdvancedMembersList $filters): void
    {
        if ($filters->contrib_min_amount) {
            $select->where->greaterThanOrEqualTo(
                'ct.montant_cotis',
                $filters->contrib_min_amount
            );
        }
        if ($filters->contrib_max_amount) {
            $select->where->lessThanOrEqualTo(
                'ct.montant_cotis',
                $filters->contrib_max_amount
            );
        }

        if ($filters->contributions_types) {
            $select->where->in(
                'ct.id_type_cotis',
                $filters->contributions_types
            );
        }

        if ($filters->payments_types) {
            $select->where->in(
                'ct.type_paiement_cotis',
                $filters->payments_types
            );
        }
    }

    /**
     * Add a contributions dynamic field criteria for advanced filtering
     *
     * @param Select              $select  Original select
     * @param AdvancedMembersList $filters Filters
     * @param int|string          $k       Dynamic field id
     * @param mixed               $cd      Searched value
     */
    private function addContribDynamicCriteria(
        Select $select,
        AdvancedMembersList $filters,
        int|string $k,
        mixed $cd
    ): void {
        $dyn_field = DynamicField::loadFieldType($this->zdb, (int)$k);
        if (!$this->canSearchDynamicField($dyn_field, 'contrib')) {
            Analog::log(
                'Advanced search on unknown or forbidden contribution dynamic field `'
                . $k . '`, criteria has been discarded.',
                Analog::WARNING
            );
            return;
        }

        if (RelativeDate::isRelative($cd)) {
            $cd = $filters->resolveDate($cd, $this->preferences);
            if ($cd === null) {
                return;
            }
        }

        if (is_array($cd)) {
            //dynamic choice spotted!
            $select->where
                ->equalTo('dfc.field_form', 'contrib')
                ->equalTo('dfc.field_id', $k)
                ->in('dfc.field_val', $cd);
            return;
        }

        //dynamic field spotted!
        $select->where
            ->equalTo('dfc.field_form', 'contrib')
            ->equalTo('dfc.field_id', $k);
        $this->addContribDynamicValue($select, $dyn_field, $cd);
    }

    /**
     * Add searched value of a contributions dynamic field
     *
     * @param Select             $select    Original select
     * @param DynamicField|false $dyn_field Dynamic field
     * @param mixed              $cd        Searched value
     */
    private function addContribDynamicValue(Select $select, DynamicField|false $dyn_field, mixed $cd): void
    {
        $qop = ' LIKE ';
        $prefix = 'dfc.';
        $field = 'field_val';

        if ($dyn_field instanceof \Galette\DynamicFields\Boolean) {
            if ($cd == 1) {
                $select->where->equalTo($field, (int)$cd);
            }
        } elseif ($dyn_field instanceof \Galette\DynamicFields\Date) {
            $select->where->equalTo($prefix . $field, $cd);
        } else {
            $select->where(
                new Expression(
                    'LOWER(' . $prefix . $field . ')' . $qop . '?',
                    ['%' . mb_strtolower((string)$cd) . '%']
                )
            );
        }
    }

    /**
     * Add a free search criteria for advanced filtering
     *
     * @param Select               $select  Original select
     * @param AdvancedMembersList  $filters Filters
     * @param array<string,mixed>  $fs      Free search criteria
     * @param array<string,string> $allowed Allowed fields
     */
    private function addFreeSearchCriteria(
        Select $select,
        AdvancedMembersList $filters,
        array $fs,
        array $allowed
    ): void {
        $fs['search'] = mb_strtolower((string)$fs['search']);
        $qop = $this->getFreeSearchOperator($fs);

        //resolve the requested field to the column to filter on.
        //Whatever is not a real, searchable field gets discarded, so
        //no field name from the request ever reaches the query as SQL.
        $field = (string)$fs['field'];
        $dyn_field = false;
        if (str_starts_with($field, 'dyn_')) {
            // simple dynamic field spotted!
            $dyn_field = DynamicField::loadFieldType($this->zdb, (int)str_replace('dyn_', '', $field));
        } elseif (str_starts_with($field, 'socials_') && $qop === '') {
            $this->addFreeSearchPredicate($select, $this->getSocialsEmptinessPredicate($fs), $fs['log_op']);
            return;
        }
        $column = $this->getFreeSearchColumn(select: $select, field: $field, dyn_field: $dyn_field, allowed: $allowed);

        if ($column === null) {
            Analog::log(
                'Advanced search on unknown or forbidden field `'
                . $fs['field'] . '`, criteria has been discarded.',
                Analog::WARNING
            );
            return;
        }

        if (isset($allowed[$field]) && !$this->canFilterOn($field)) {
            //no member matches, whatever the operator; other criteria still apply
            $this->addFreeSearchPredicate($select, new Expression('false = true'), $fs['log_op']);
            return;
        }

        if (RelativeDate::isRelative($fs['search'])) {
            $fs['search'] = $filters->resolveDate($fs['search'], $this->preferences);
            if ($fs['search'] === null) {
                return;
            }
        }

        $predicate = $this->getFreeSearchPredicate(column: $column, qop: $qop, fs: $fs, dyn_field: $dyn_field);
        if ($predicate !== null) {
            $this->addFreeSearchPredicate($select, $predicate, $fs['log_op']);
        }
    }

    /**
     * Get SQL operator of a free search criteria, and adapt searched value
     *
     * @param array<string,mixed> $fs Free search criteria
     */
    private function getFreeSearchOperator(array &$fs): string
    {
        switch ($fs['qry_op']) {
            case AdvancedMembersList::OP_EQUALS:
                $qop = '=';
                break;
            case AdvancedMembersList::OP_CONTAINS:
                $qop = 'LIKE';
                $fs['search'] = '%' . $fs['search'] . '%';
                break;
            case AdvancedMembersList::OP_NOT_EQUALS:
                $qop = '!=';
                break;
            case AdvancedMembersList::OP_NOT_CONTAINS:
                $qop = 'NOT LIKE';
                $fs['search'] = '%' . $fs['search'] . '%';
                break;
            case AdvancedMembersList::OP_STARTS_WITH:
                $qop = 'LIKE';
                $fs['search'] .= '%';
                break;
            case AdvancedMembersList::OP_ENDS_WITH:
                $qop = 'LIKE';
                $fs['search'] = '%' . $fs['search'];
                break;
            case AdvancedMembersList::OP_BEFORE:
                $qop = '<';
                break;
            case AdvancedMembersList::OP_AFTER:
                $qop = '>';
                break;
            case AdvancedMembersList::OP_IS_EMPTY:
            case AdvancedMembersList::OP_IS_NOT_EMPTY:
                //no value to compare with, predicate is built below
                $qop = '';
                break;
            default:
                Analog::log(
                    'Unknown query operator: ' . $fs['qry_op']
                    . ' (will fallback to equals)',
                    Analog::WARNING
                );
                $qop = '=';
                break;
        }
        return $qop;
    }

    /**
     * Get the column a free search criteria filters on
     *
     * @param Select               $select    Original select
     * @param string               $field     Requested field
     * @param DynamicField|false   $dyn_field Dynamic field, if requested
     * @param array<string,string> $allowed   Allowed fields
     *
     * @return ?string Column, null if field is not searchable
     */
    private function getFreeSearchColumn(
        Select $select,
        string $field,
        DynamicField|false $dyn_field,
        array $allowed
    ): ?string {
        if (str_starts_with($field, 'dyn_')) {
            if (
                $this->canSearchDynamicField($dyn_field, 'adh')
                && !$dyn_field instanceof Separator
                && !$dyn_field instanceof File
            ) {
                //field does exist, current user can see it and it is searchable, alias is set in buildSelect()
                return 'df' . (int)str_replace('dyn_', '', $field) . '.val';
            }
            return null;
        }

        if (str_starts_with($field, 'socials_')) {
            //social networks: type is filtered as a value, search runs on the URL
            $select->where(['so.type' => str_replace('socials_', '', $field)]);
            return 'so.url';
        }

        return $allowed[$field] ?? null;
    }

    /**
     * Get predicate for an emptiness search on social networks
     *
     * Members without any social network have no type at all,
     * look for members that do have one of the requested type instead
     *
     * @param array<string,mixed> $fs Free search criteria
     */
    private function getSocialsEmptinessPredicate(array $fs): PredicateInterface
    {
        $social_type = str_replace('socials_', '', (string)$fs['field']);
        $socials = $this->zdb->select(Social::TABLE, 'se');
        $socials->columns([Adherent::PK]);
        $socials->where(['se.type' => $social_type]);
        $socials->where(new Operator('se.url', Operator::OP_NE, ''));
        return $fs['qry_op'] === AdvancedMembersList::OP_IS_EMPTY
            ? new NotIn('a.' . self::PK, $socials)
            : new In('a.' . self::PK, $socials);
    }

    /**
     * Get predicate of a free search criteria
     *
     * @param string              $column    Column to filter on
     * @param string              $qop       SQL operator
     * @param array<string,mixed> $fs        Free search criteria
     * @param DynamicField|false  $dyn_field Dynamic field, if requested
     *
     * @return ?PredicateInterface Predicate, null if criteria is discarded
     */
    private function getFreeSearchPredicate(
        string $column,
        string $qop,
        array $fs,
        DynamicField|false $dyn_field
    ): ?PredicateInterface {
        if ($qop === '') {
            //NULL or empty string, whatever the column type
            $field = $this->zdb->castToText($column);
            return new Expression(
                'COALESCE(' . $field . ', \'\') '
                . ($fs['qry_op'] === AdvancedMembersList::OP_IS_EMPTY ? '=' : '!=')
                . ' \'\''
            );
        }

        if ($dyn_field instanceof \Galette\DynamicFields\Boolean) {
            return $this->getDynamicBooleanPredicate($column, $qop, $fs['search']);
        }

        if (!strncmp((string)$fs['field'], 'bool_', strlen('bool_'))) {
            return $this->getBooleanPredicate($column, $qop, $fs);
        }

        if (
            $fs['qry_op'] === AdvancedMembersList::OP_BEFORE
            || $fs['qry_op'] === AdvancedMembersList::OP_AFTER
        ) {
            return new Expression($column . ' ' . $qop . ' ?', [$fs['search']]);
        }

        $field = $this->zdb->castToText($column);
        return new Expression(
            'LOWER(' . $field . ') ' . $qop . ' ?',
            [$fs['search']]
        );
    }

    /**
     * Get predicate of a free search criteria on a dynamic boolean
     *
     * @param string $column Column to filter on
     * @param string $qop    SQL operator
     * @param mixed  $search Searched value
     */
    private function getDynamicBooleanPredicate(string $column, string $qop, mixed $search): PredicateInterface
    {
        if ($search != 0) {
            //stored as text, whatever the database engine
            return new Expression($column . ' ' . $qop . ' ?', [$search]);
        }
        return new IsNull($column);
    }

    /**
     * Get predicate of a free search criteria on a real boolean column
     *
     * Anything else than a boolean is meaningless, and PostgreSQL rejects it outright
     *
     * @param string              $column Column to filter on
     * @param string              $qop    SQL operator
     * @param array<string,mixed> $fs     Free search criteria
     *
     * @return ?PredicateInterface Predicate, null if criteria is discarded
     */
    private function getBooleanPredicate(string $column, string $qop, array $fs): ?PredicateInterface
    {
        $bool = filter_var($fs['search'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($bool === null) {
            Analog::log(
                'Advanced search on `' . $fs['field'] . '` expects a boolean, `'
                . $fs['search'] . '` given, criteria has been discarded.',
                Analog::WARNING
            );
            return null;
        }
        return new Expression($column . ' ' . $qop . ' ?', [(int)$bool]);
    }

    /**
     * Add a free search predicate, with its logical operator
     *
     * @param Select             $select    Original select
     * @param PredicateInterface $predicate Predicate
     * @param mixed              $log_op    Logical operator
     */
    private function addFreeSearchPredicate(Select $select, PredicateInterface $predicate, mixed $log_op): void
    {
        if ($log_op === AdvancedMembersList::OP_AND) {
            $select->where($predicate);
        } elseif ($log_op === AdvancedMembersList::OP_OR) {
            $select->where($predicate, PredicateSet::OP_OR);
        }
    }

    /**
     * Get the member fields advanced search is allowed to filter on
     *
     * Field names come from the request, so they must be checked against
     * the real columns before they get anywhere.
     * Dynamic fields and socials are resolved apart, see buildAdvancedWhereClause().
     *
     * This is a structural check only, not an ACL one, on purpose: see canFilterOn().
     *
     * @return array<string, string> Field name, as sent by the form, to the column to filter on
     */
    private function getAllowedSearchFields(): array
    {
        $allowed = [];
        foreach ($this->members_fields as $name => $field) {
            if (!FieldsConfig::isColumn($field)) {
                //not a database column
                continue;
            }
            if ($name === 'mdp_adh') {
                //never let a search run on the password
                continue;
            }
            $allowed[$name] = 'a.' . $name;
        }

        return $allowed;
    }

    /**
     * Login and password field cannot be empty.
     *
     * If those are not required, or if a file has been imported
     * (from a CSV file for example), we fill here random values.
     */
    public function emptyLogins(): bool
    {

        try {
            $this->zdb->beginTransaction();
            $select = $this->zdb->select(Adherent::TABLE);
            $select->columns(
                ['id_adh', 'login_adh', 'mdp_adh']
            )->where(
                new PredicateSet(
                    [
                        new Operator(
                            'login_adh',
                            '=',
                            ''
                        ),
                        new IsNull('login_adh'),
                        new Operator(
                            'mdp_adh',
                            '=',
                            ''
                        ),
                        new IsNull('mdp_adh'),
                    ],
                    PredicateSet::OP_OR
                )
            );

            $results = $this->zdb->execute($select);

            $processed = 0;
            if ($results->count() > 0) {
                $update = $this->zdb->update(Adherent::TABLE);
                $update->set(
                    [
                        'login_adh' => ':login',
                        'mdp_adh'   => ':pass'
                    ]
                )->where->equalTo(Adherent::PK, ':id');

                $stmt = $this->zdb->sql->prepareStatementForSqlObject($update);

                $p = new \Galette\Core\Password($this->zdb);

                foreach ($results as $m) {
                    $dirty = false;
                    if (
                        $m->login_adh == ''
                        || !isset($m->login_adh)
                        || $m->login_adh == 'NULL'
                    ) {
                        $m->login_adh = $p->makeRandomLogin();
                        $dirty = true;
                    }

                    if (
                        $m->mdp_adh == ''
                        || !isset($m->mdp_adh)
                        || $m->mdp_adh == 'NULL'
                    ) {
                        $m->mdp_adh = $p->makeUnusablePasswordHash();
                        $dirty = true;
                    }

                    if ($dirty === true) {
                        $stmt->execute(
                            [
                                'login' => $m->login_adh,
                                'pass'  => $m->mdp_adh,
                                'id'    => $m->id_adh
                            ]
                        );
                        $processed++;
                    }
                }
            }
            $this->zdb->commit();
            $this->count = $processed;
            return true;
        } catch (Throwable $e) {
            $this->zdb->rollback();
            Logs::exception(
                $e,
                'An error occurred trying to retrieve members with '
                . 'empty logins/passwords',
                Analog::ERROR
            );
            throw $e;
        }
    }

    /**
     * Get reminders count based on members state of dues
     *
     * @return array<string, mixed>
     */
    public function getRemindersCount(): array
    {

        $reminders = [];

        // Count close to be expired reminders
        $select = $this->zdb->select(Adherent::TABLE, 'a');
        $select->columns(
            [
                'cnt' => new Expression('count(a.' . Adherent::PK . ')')
            ]
        );

        $select
            ->where('a.activite_adh=true')
            ->where('a.bool_exempt_adh=false');

        $now = new DateTime();
        $due_date = clone $now;
        $due_date->modify('+30 days');

        $select->where
            ->greaterThanOrEqualTo('a.date_echeance', $now->format('Y-m-d'))
            ->lessThanOrEqualTo('a.date_echeance', $due_date->format('Y-m-d'));

        $select_wo_mail = clone $select;
        //per default, limit to members who have an email address
        $this->filterOnEmail($select, with: true);
        $this->filterOnEmail($select_wo_mail, with: false);

        $res = $this->zdb->executeRow($select);
        $reminders['impending'] = $res->cnt;

        $res_wo_mail = $this->zdb->executeRow($select_wo_mail);
        $reminders['nomail']['impending'] = $res_wo_mail->cnt;

        // Count late reminders
        $select = $this->zdb->select(Adherent::TABLE, 'a');
        $select->columns(
            [
                'cnt' => new Expression('count(a.' . Adherent::PK . ')')
            ]
        );

        $select
            ->where('a.activite_adh=true')
            ->where('a.bool_exempt_adh=false');

        $select->where
            ->lessThan('a.date_echeance', $now->format('Y-m-d'));

        $select_wo_mail = clone $select;
        //per default, limit to members who have an email address
        $this->filterOnEmail($select, with: true);
        $this->filterOnEmail($select_wo_mail, with: false);

        $res = $this->zdb->executeRow($select);
        $reminders['late'] = $res->cnt;

        $res_wo_mail = $this->zdb->executeRow($select_wo_mail);
        $reminders['nomail']['late'] = $res_wo_mail->cnt;

        return $reminders;
    }

    /**
     * Keep members that can be reached by email, or those that cannot
     *
     * A member with no email address is reached through its parents, when one of them has one.
     *
     * @param Select $select Select on members, as "a"
     * @param bool   $with   Keep members that can be reached, those that cannot otherwise
     */
    private function filterOnEmail(Select $select, bool $with): void
    {
        $reached = $this->zdb->select(Adherent::PARENTS_TABLE, 'links');
        $reached->columns([self::PK])
            ->join(
                name: ['parents' => PREFIX_DB . self::TABLE],
                on: 'links.id_parent=parents.' . self::PK,
                columns: []
            )
            ->where('parents.email_adh != \'\'');

        if ($with) {
            $select->where(new PredicateSet(
                [new Literal('a.email_adh != \'\''), new In('a.' . self::PK, $reached)],
                PredicateSet::OP_OR
            ));
        } else {
            $select->where('(a.email_adh = \'\' OR a.email_adh IS NULL)');
            $select->where(new NotIn('a.' . self::PK, $reached));
        }
    }

    /**
     * Get count for current query
     */
    public function getCount(): int
    {
        return $this->count;
    }

    /**
     * Get registered errors
     *
     * @return array<string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Get all existing emails
     *
     * @param Db $zdb Database instance
     *
     * @return array<string,int> ['email' => 'id_adh']
     */
    public static function getEmails(Db $zdb): array
    {
        $emails = [];
        $select = $zdb->select(self::TABLE);
        $select->columns([
            self::PK,
            'email_adh'
        ]);
        $select->where('email_adh != \'\' AND email_adh IS NOT NULL');
        $rows = $zdb->execute($select);
        foreach ($rows as $row) {
            $emails[(string)$row->email_adh] = (int)$row->{self::PK};
        }
        return $emails;
    }

    /**
     * Get current filters
     */
    public function getFilters(): MembersList|AdvancedMembersList
    {
        return $this->filters;
    }

    /**
     * Get members list to instantiate dropdowns
     *
     * @param ?int $current  Current member
     * @param bool $parents  Only members another one can be attached to
     * @param ?int $child    Member parents are listed for, if it exists
     * @param bool $children Only members that can be attached to another one
     * @param ?int $parent   Member children are listed for, if it exists
     *
     * @return array<int, string>
     */
    public function getDropdownMembers(
        ?int $current = null,
        bool $parents = false,
        ?int $child = null,
        bool $children = false,
        ?int $parent = null
    ): array {
        $members = [];
        $required_fields = [
            'id_adh',
            'nom_adh',
            'prenom_adh',
            'pseudo_adh'
        ];
        $show_nick = $this->login->isAdmin()
            || $this->fields_config->isVisibleFor('pseudo_adh', $this->login->getAccessLevel());

        $list_members = [];
        if ($this->getGroupScope('member:read', $this->login) !== []) {
            $this->parents_for = $parents ? (int)$child : null;
            $this->children_for = $children ? (int)$parent : null;
            try {
                $list_members = $this->getVisibleMembersList(
                    as_members: false,
                    fields: $required_fields,
                    count: false
                );
            } finally {
                $this->parents_for = null;
                $this->children_for = null;
            }
        }

        if (count($list_members) > 0) {
            foreach ($list_members as $member) {
                $pk = Adherent::PK;

                $members[(int)$member->$pk] = Adherent::getNameWithCase(
                    name: $member->nom_adh,
                    surname: $member->prenom_adh,
                    title: false,
                    id: (int)$member->id_adh,
                    nick: $show_nick ? $member->pseudo_adh : false
                );
            }
        }

        //check if current attached member is part of the list
        if ($current !== null && !isset($members[$current])) {
            $members
                = [$current => Adherent::getSName(zdb: $this->zdb, id: $current, wid: true, wnick: $show_nick)]
                + $members
            ;
        }

        return $members;
    }
}
