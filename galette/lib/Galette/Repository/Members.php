<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Repository;

use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\Entity\Social;
use Galette\Events\GaletteEvent;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Predicate\In;
use Laminas\Db\Sql\Predicate\IsNull;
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
use Laminas\Db\Sql\Predicate\Operator;
use Galette\Entity\Adherent;
use Galette\Entity\FieldsConfig;
use Galette\Entity\ListsConfig;
use Galette\Entity\Contribution;
use Galette\Entity\Transaction;
use Galette\Entity\Reminder;
use Galette\Filters\MembersList;
use Galette\Filters\AdvancedMembersList;
use Galette\Util\RelativeDate;
use Galette\Core\Picture;
use Galette\Entity\Group;
use Galette\Entity\Status;
use Galette\Core\Db;
use Safe\DateTime;
use ArrayObject;

/**
 * Members class for galette
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Members
{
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
    /** @var array<string> */
    private array $errors = [];
    /** @var string[] */
    private array $extra_order = [];
    private ?DynamicField $order_dynamic = null;

    /**
     * Default constructor
     *
     * @param MembersList|AdvancedMembersList|null $filters Filtering
     */
    public function __construct(private readonly MembersList|AdvancedMembersList|null $filters = new MembersList())
    {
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
     * @return Adherent[]|ResultSet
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
     * Get managed members list (for groups managers)
     *
     * @param bool           $as_members return the results as an array of
     *                                   Member object.
     * @param ?array<string> $fields     field(s) name(s) to get. Should be a string or
     *                                   an array. If null, all fields will be
     *                                   returned
     * @param bool           $count      true if we want to count members
     * @param bool           $limit      true to LIMIT query
     *
     * @return Adherent[]|ResultSet
     */
    public function getManagedMembersList(
        bool $as_members = false,
        ?array $fields = null,
        bool $count = true,
        bool $limit = true
    ): array|ResultSet {
        return $this->getMembersList(
            as_members: $as_members,
            fields: $fields,
            count: $count,
            staff: false,
            managed: true,
            limit: $limit
        );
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
     * @return Adherent[]|ResultSet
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
        global $zdb;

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

            $rows = $zdb->execute($select);
            $this->filters->query = $zdb->query_string;

            $members = [];
            if ($as_members) {
                $deps = [
                    'picture'   => false,
                    'groups'    => false
                ];
                foreach ($rows as $row) {
                    $members[] = new Adherent($zdb, $row, $deps);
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
        global $zdb, $hist, $emitter, $login;

        $processed = [];
        $list = array_values(array_unique(array_filter(
            array_map(intval(...), array_filter(is_array($ids) ? $ids : [$ids], is_scalar(...))),
            static fn(int $id): bool => $id > 0
        )));

        if ($list === []) {
            Analog::log('No valid member to remove.', Analog::INFO);
            return false;
        }

        try {
            $zdb->beginTransaction();

            //Retrieve some information
            $select = $zdb->select(self::TABLE);
            $select->columns(
                [self::PK, 'nom_adh', 'prenom_adh', 'email_adh']
            )->where->in(self::PK, $list);

            $results = $zdb->execute($select);

            $infos = null;
            foreach ($results as $member) {
                $str_adh = $member->id_adh . ' (' . $member->nom_adh . ' '
                    . $member->prenom_adh . ')';
                $infos .= $str_adh . "\n";

                $p = new Picture($member->id_adh);
                if ($p->hasPicture()) {
                    if (!$p->delete(transaction: false)) {
                        Analog::log(
                            'Unable to delete picture for member ' . $str_adh,
                            Analog::ERROR
                        );
                        throw new \Exception(
                            'Unable to delete picture for member '
                            . $str_adh
                        );
                    } else {
                        $hist->add(
                            _T("Member Picture deleted"),
                            $str_adh
                        );
                    }
                }

                $processed[] = $member;
            }

            //let plugins handle their own dependencies, within the transaction
            foreach ($processed as $p) {
                $emitter->dispatch(new GaletteEvent('member.before_remove', $p));
            }

            //delete contributions, through entities so their events are dispatched
            $select = $zdb->select(Contribution::TABLE);
            $select->where->in(self::PK, $list);
            foreach ($zdb->execute($select) as $row) {
                $contribution = new Contribution($zdb, $login, $row);
                if (!$contribution->remove(transaction: false)) {
                    throw new \Exception('Unable to remove contribution #' . $contribution->id);
                }
            }

            //get transactions
            $select = $zdb->select(Transaction::TABLE);
            $select->where->in(self::PK, $list);
            $transactions = [];
            foreach ($zdb->execute($select) as $row) {
                $transactions[] = new Transaction($zdb, $login, $row);
            }

            if ($transactions !== []) {
                //contributions left on members transactions belong to other members:
                //unlink them, so removing transactions does not remove them
                $update = $zdb->update(Contribution::TABLE);
                $update->set([
                    Transaction::PK => new Expression('NULL')
                ])->where->in(
                    Transaction::PK,
                    array_map(fn(Transaction $transaction): int => $transaction->id, $transactions)
                );
                $zdb->execute($update);

                //delete transactions, through entities so their events are dispatched
                foreach ($transactions as $transaction) {
                    if (!$transaction->remove($hist, transaction: false)) {
                        throw new \Exception('Unable to remove transaction #' . $transaction->id);
                    }
                }
            }

            //delete groups membership/mamagmentship
            Groups::removeMembersFromGroups($list);

            //delete reminders
            $del_qry = $zdb->delete(Reminder::TABLE);
            $del_qry->where->in(
                'reminder_dest',
                $list
            );
            $zdb->execute($del_qry);

            //delete dynamic fields values; file names are built from them
            $files = File::getStoredFiles($zdb, 'adh', $list);
            $del_qry = $zdb->delete(DynamicFieldsHandle::TABLE);
            $del_qry->where(['field_form' => 'adh']);
            $del_qry->where->in('item_id', $list);
            $zdb->execute($del_qry);
            $zdb->afterCommit(fn() => File::removeFiles($files));

            //delete members
            $del_qry = $zdb->delete(self::TABLE);
            $del_qry->where->in(
                self::PK,
                $list
            );
            $zdb->execute($del_qry);

            //commit all changes
            $zdb->commit();

            foreach ($processed as $p) {
                $emitter->dispatch(new GaletteEvent('member.remove', $p));
            }

            //add a history entry
            $hist->add(
                _T("Delete members cards, transactions and dues"),
                $infos
            );

            return true;
        } catch (Throwable $e) {
            if ($zdb->inTransaction()) {
                $zdb->rollback();
            }
            if ($zdb->isForeignKeyException($e)) {
                Analog::log(
                    'Member still have existing dependencies in the '
                    . 'database, maybe a mailing or some content from a '
                    . 'plugin. Please remove dependencies before trying '
                    . 'to remove him.',
                    Analog::ERROR
                );
                $this->errors[] = _T("Cannot remove a member who still have dependencies (mailings, ...)");
            } else {
                Logs::exception($e, 'Unable to delete selected member(s)', Analog::ERROR);
                throw $e;
            }
            return false;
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
     * @return Adherent[]|ResultSet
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
        global $zdb;

        try {
            $this->extra_order = ['priorite_statut ASC'];
            $select = $this->buildSelect(
                mode: self::SHOW_PUBLIC_LIST,
                fields: null,
                photos: $with_photos,
                count: true
            );

            $this->filters->setLimits($select);

            $results = $zdb->execute($select);
            $deps = [
                'groups'    => false,
                'dues'      => false,
                'picture'   => $with_photos
            ];

            $staff = [];
            $members = [];
            foreach ($results as $row) {
                $member = new Adherent($zdb, $row, $deps);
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
        global $zdb, $preferences;

        try {
            $this->extra_order = ['priorite_statut ASC'];
            $select = $this->buildSelect(
                mode: self::SHOW_STAFF_PUBLIC_LIST,
                fields: null,
                photos: $with_photos,
                count: true
            );

            $results = $zdb->execute($select);
            $deps = [
                'groups'    => false,
                'dues'      => false,
                'picture'   => $with_photos
            ];

            $staff = [];
            $groups = [];
            foreach ($results as $row) {
                $member = new Adherent($zdb, $row, $deps);
                if ($member->isStaff()) {
                    $staff[$member->id] = $member;
                    continue 1;
                }

                if ($preferences->pref_bool_groupsmanagers_are_staff) {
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
     *
     * @return array <int,Adherent|ArrayObject<string, int|string>>|false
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
        bool $unscoped = false
    ): array|false {
        /**
         * @var Db $zdb
         * @var ?Login $login
         */
        global $zdb, $login;

        if (!is_array($ids) || count($ids) < 1) {
            Analog::log('No member selected for labels.', Analog::INFO);
            return false;
        }

        $ids = array_values(array_unique(array_filter(
            array_map(intval(...), array_filter($ids, is_scalar(...))),
            fn(int $id): bool => $id > 0
        )));
        if (count($ids) < 1) {
            Analog::log('No valid member selected.', Analog::INFO);
            return false;
        }

        $scoped = $unscoped === false
            && !(
                $login instanceof Login
                && ($login->isAdmin() || $login->isStaff() || $login->isCron())
            );
        if ($scoped && (!$login instanceof Login || !$login->isLogged())) {
            Analog::log('Trying to list members without being logged in.', Analog::WARNING);
            return false;
        }

        try {
            $damode = self::SHOW_ARRAY_LIST;
            if ($export === true) {
                $damode = self::SHOW_EXPORT;
            }
            $select = $this->buildSelect(
                mode: $damode,
                fields: $fields,
                photos: false,
                count: false
            );
            $select->where->in('a.' . self::PK, $ids);
            if ($scoped) {
                $select->where($this->getAccessibleMembersPredicate($login));
            }
            if (is_array($orderby) && count($orderby) > 0) {
                foreach ($orderby as $o) {
                    $select->order($o);
                }
            }

            $results = $zdb->execute($select);

            $members = [];
            $deps = [
                'picture'   => $with_photos,
                'groups'    => false,
                'dues'      => $dues,
                'parent'    => $parent
            ];
            foreach ($results as $o) {
                $members[] = $as_members === true ? new Adherent($zdb, $o, $deps) : $o;
            }

            if ($scoped && count($members) < count($ids)) {
                Analog::log(
                    sprintf(
                        'User #%1$d (%2$s) requested %3$d member(s), only %4$d are accessible or exist.',
                        $login->id,
                        $login->login,
                        count($ids),
                        count($members)
                    ),
                    Analog::WARNING
                );
            }
            return $members;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot load members form ids array', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Restrict members to the ones current user is allowed to see:
     * themselves, their children, and members of the groups they manage.
     * This is the list equivalent of Adherent::canShow().
     *
     * @param Login $login Login instance
     */
    private function getAccessibleMembersPredicate(Login $login): PredicateSet
    {
        /** @var Db $zdb */
        global $zdb;

        $predicates = [
            new Operator('a.' . self::PK, '=', $login->id),
            new Operator('a.parent_id', '=', $login->id)
        ];

        if ($login->isGroupManager()) {
            $managed = $zdb->select(Group::GROUPSUSERS_TABLE, 'gr');
            $managed->columns([Adherent::PK]);
            $managed->join(
                ['m' => PREFIX_DB . Group::GROUPSMANAGERS_TABLE],
                'gr.' . Group::PK . '=m.' . Group::PK,
                []
            );
            $managed->where(['m.' . Adherent::PK => $login->id]);
            $predicates[] = new In('a.' . self::PK, $managed);
        }

        return new PredicateSet($predicates, PredicateSet::OP_OR);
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
        /**
         * @var Db $zdb
         * @var Login $login
         * @var Preferences $preferences
         */
        global $zdb, $login, $preferences;

        try {
            if ($fields != null && !in_array('id_adh', $fields)) {
                $fields[] = 'id_adh';
            }

            $fieldsList = ['*'];
            if (is_array($fields) && count($fields)) {
                $fieldsList = $fields;
            }

            $select = $zdb->select(self::TABLE, 'a');

            $select->columns($fieldsList);

            $select->quantifier('DISTINCT');

            $select->join(
                name: ['so' => PREFIX_DB . Social::TABLE],
                on: 'a.' . Adherent::PK . '=so.' . Adherent::PK,
                columns: [],
                type: $select::JOIN_LEFT
            );

            $select->join(
                name: ['parent' => PREFIX_DB . self::TABLE],
                on: 'a.parent_id=parent.' . self::PK,
                columns: [],
                type: $select::JOIN_LEFT
            );

            switch ($mode) {
                case self::SHOW_STAFF:
                case self::SHOW_LIST:
                case self::SHOW_ARRAY_LIST:
                case self::SHOW_PUBLIC_LIST:
                case self::SHOW_STAFF_PUBLIC_LIST:
                    if ($photos) {
                        $select->join(
                            ['picture' => PREFIX_DB . Picture::TABLE],
                            'a.' . self::PK . '= picture.' . self::PK,
                            []
                        );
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
                    )->join(
                        ['gr' => PREFIX_DB . Group::GROUPSUSERS_TABLE],
                        'a.' . Adherent::PK . '=gr.' . Adherent::PK,
                        []
                    )->join(
                        ['m' => PREFIX_DB . Group::GROUPSMANAGERS_TABLE],
                        'gr.' . Group::PK . '=m.' . Group::PK,
                        []
                    )->where(['m.' . Adherent::PK => $login->id]);
                    break;
            }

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
                    $subselect = $zdb->select(DynamicFieldsHandle::TABLE, 'df');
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

            //order by a dynamic field: its value has to be selected, DISTINCT requires it on PostgreSQL
            $this->order_dynamic = $this->getOrderDynamicField();
            if ($this->order_dynamic !== null) {
                $subselect = $zdb->select(DynamicFieldsHandle::TABLE, 'dfs');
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
                $select->where->equalTo('a.bool_display_info', right: true);

                if ($preferences->pref_bool_groupsmanagers_are_staff) {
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

            if ($mode === self::SHOW_STAFF) {
                $select->where->lessThan(
                    'status.priorite_statut',
                    self::NON_STAFF_MEMBERS
                );
            }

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
        global $zdb;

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

            $results = $zdb->execute($countSelect);

            $this->count = (int)$results->current()->count;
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
        $order = $this->extra_order;

        switch ($this->filters->orderby) {
            case self::ORDERBY_NICKNAME:
                if ($this->canOrderBy('pseudo_adh', $fields)) {
                    $order[] = 'pseudo_adh ' . $this->filters->getDirection();
                }
                break;
            case self::ORDERBY_STATUS:
                if ($this->canOrderBy('priorite_statut', $fields)) {
                    $order[] = 'priorite_statut ' . $this->filters->getDirection();
                }
                break;
            case self::ORDERBY_MODIFDATE:
                if ($this->canOrderBy('date_modif_adh', $fields)) {
                    $order[] = 'date_modif_adh ' . $this->filters->getDirection();
                }
                break;
            case 'list_adh_contribstatus':
            case self::ORDERBY_FEE_STATUS:
                if ($this->canOrderBy('bool_exempt_adh', $fields)) {
                    $order[] = 'bool_exempt_adh ' . $this->filters->getDirection();
                }

                if ($this->canOrderBy('date_echeance', $fields)) {
                    $order[] = 'date_echeance ' . $this->filters->getDirection();
                }
                break;
            case self::ORDERBY_ID:
                if ($this->canOrderBy('id_adh', $fields)) {
                    $order[] = 'id_adh ' . $this->filters->getDirection();
                }
                break;
            case 'list_adh_name':
            case 'nom_adh':
            case 'prenom_adh':
            case self::ORDERBY_NAME:
                //defaults
                break;
            default:
                if (ListsConfig::getDynamicId((string)$this->filters->orderby) !== null) {
                    //invalid dynamic fields fall back to default order
                    if ($this->order_dynamic !== null) {
                        $order[] = 'dyn_sort_empty ASC';
                        $order[] = 'dyn_sort ' . $this->filters->getDirection();
                    }
                } elseif ($this->canOrderBy($this->filters->orderby, $fields)) {
                    $order[] = 'a.' . $this->filters->orderby . ' ' . $this->filters->getDirection();
                }
                break;
        }

        //anyway, we want to order by firstname, lastname
        if ($this->canOrderBy('nom_adh', $fields)) {
            $order[] = 'nom_adh ' . $this->filters->getDirection();
        }
        if ($this->canOrderBy('prenom_adh', $fields)) {
            $order[] = 'prenom_adh ' . $this->filters->getDirection();
        }

        //unique last column, so that no row is skipped nor repeated from one page to another
        if (!in_array($this->filters->orderby, [self::ORDERBY_ID, self::PK], strict: true)) {
            $order[] = 'a.' . self::PK . ' ' . $this->filters->getDirection();
        }

        $select->order($order);
        return $select;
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
        /** @var ?Login $login */
        global $login, $container;

        if (!$login instanceof Login || $login->isCron()) {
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
        $fields_config = $container->get(FieldsConfig::class);
        $lists_config = $container->get(ListsConfig::class);
        foreach (array_filter([$field, $shown_with[$field] ?? null]) as $name) {
            if (
                $fields_config->isVisibleFor($name, $access_level)
                || $lists_config->isVisibleFor($name, $access_level)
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
        /**
         * @var ?Login       $login
         * @var ?Preferences $preferences
         */
        global $login, $preferences;

        if ($field === 'socials') {
            return !($preferences instanceof Preferences && $preferences->pref_disable_members_socials);
        }

        if (!$login instanceof Login || !$login->isLogged() || $login->isCron()) {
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
        /**
         * @var Db $zdb
         */
        global $zdb;

        try {
            if (in_array($this->filters->email_filter, [self::FILTER_W_EMAIL, self::FILTER_WO_EMAIL])) {
                $this->getUsableFields($select, ['email_adh']);
            }
            if ($this->filters->email_filter == self::FILTER_W_EMAIL) {
                $select->where('(a.email_adh != \'\' OR a.parent_id IS NOT NULL AND parent.email_adh != \'\')');
            }
            if ($this->filters->email_filter == self::FILTER_WO_EMAIL) {
                $select->where('(a.email_adh = \'\' OR a.email_adh IS NULL) AND (parent.email_adh = \'\' OR parent.email_adh IS NULL)');
            }

            if ($this->filters->filter_str != '') {
                $token = '%' . mb_strtolower($this->filters->filter_str) . '%';
                $field_filter = $this->filters->field_filter ?? self::FILTER_NAME;
                $fields = isset(self::FILTER_FIELDS[$field_filter])
                    ? $this->getUsableFields($select, self::FILTER_FIELDS[$field_filter])
                    : [];
                switch ($field_filter) {
                    case self::FILTER_NAME:
                        if ($fields === []) {
                            break;
                        }
                        if ($zdb->isPostgres()) {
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
                        $select->where->equalTo('a.num_adh', $this->filters->filter_str);
                        break;
                    case self::FILTER_ID:
                        $select->where->equalTo('a.id_adh', $this->filters->filter_str);
                        break;
                }
            }

            if ($this->filters->membership_filter) {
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

            if ($this->filters->group_filter === self::GROUP_NONE) {
                $grouped = $zdb->select(Group::GROUPSUSERS_TABLE, 'gn');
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

            if ($this->filters instanceof AdvancedMembersList) {
                $this->buildAdvancedWhereClause($select);
            }
        } catch (Throwable $e) {
            Logs::exception($e, __METHOD__, Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Get the dynamic field list is ordered by, if any
     *
     * @return ?DynamicField null if order is not on a dynamic field that can be used to sort
     */
    private function getOrderDynamicField(): ?DynamicField
    {
        /** @var Db $zdb */
        global $zdb;

        $field_id = ListsConfig::getDynamicId((string)$this->filters->orderby);
        if ($field_id === null) {
            return null;
        }

        $field = DynamicField::loadFieldType($zdb, $field_id);
        if (!$this->canSearchDynamicField($field, 'adh') || !ListsConfig::isSortable($field)) {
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
        /** @var ?Login $login */
        global $login;

        return $field !== false
            && $field->getForm() === $form
            && $login instanceof Login
            && $field->isAccessible($login->getAccessLevel());
    }

    /**
     * Builds where clause, for advanced filtering on simple list mode
     *
     * @param Select $select Original select
     */
    private function buildAdvancedWhereClause(Select $select): void
    {
        global $zdb;

        if (!$this->filters instanceof AdvancedMembersList) {
            return;
        }

        if ($this->filters->withinContributions() && !$this->canFilterOnContributions()) {
            //ignoring the criteria would silently add members to the selection
            Analog::log(
                'Cannot filter members on contributions, current user cannot see them.',
                Analog::INFO
            );
            $select->where('false = true');
        }

        // Search members who belong to any (OR) or all (AND) listed groups.
        // Idea is to build an array of members ID that fits groups selection
        // we will use in the final query.
        // The OR case is quite simple, AND is a bit more complex; since we must
        // check each member do belongs to all listed groups.
        if (
            count($this->filters->groups_search) > 0
            && !isset($this->filters->groups_search['empty'])
        ) {
            $wheregroups = [];

            foreach ($this->filters->groups_search as $gs) { // then add a row for each group
                $wheregroups[] = $gs['group'];
            }

            $gselect = $zdb->select(Group::GROUPSUSERS_TABLE, 'gu');
            $gselect->columns(
                ['id_adh']
            )->join(
                ['g' => PREFIX_DB . Group::TABLE],
                'gu.id_group=g.' . Group::PK,
                [],
                $select::JOIN_LEFT
            )->where(
                [
                    'g.id_group'        => ':group',
                    'g.parent_group'    => ':pgroup'
                ],
                PredicateSet::OP_OR
            );
            $gselect->group(['gu.id_adh']);

            $stmt = $zdb->sql->prepareStatementForSqlObject($gselect);

            $mids = [];
            $ids = [];
            foreach ($this->filters->groups_search as $gs) { // then add a row for each ig/searched group pair
                $gresults = $stmt->execute(
                    [
                        'group'    => $gs['group'],
                        'pgroup'   => $gs['group']
                    ]
                );

                switch ($this->filters->groups_search_log_op) {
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

            if (count($ids)) {
                foreach ($ids as $id_adh => $count) {
                    if ($count == count($wheregroups)) {
                        $mids[$id_adh] = $id_adh;
                    }
                }
            }

            if (count($mids)) {
                //limit on found members
                $select->where->in('a.id_adh', $mids);
            } else {
                //no match in groups, end of game.
                $select->where('false = true');
            }
        }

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
            $bprop = "r{$property}_begin";
            $eprop = "r{$property}_end";
            if (str_starts_with($field, 'a.') && ($this->filters->$bprop || $this->filters->$eprop)) {
                $this->getUsableFields($select, [substr($field, 2)]);
            }
            if ($this->filters->$bprop) {
                $d = new DateTime($this->filters->$bprop);
                $select->where->greaterThanOrEqualTo(
                    $field,
                    $d->format('Y-m-d')
                );
            }
            if ($this->filters->$eprop) {
                $d = new DateTime($this->filters->$eprop);
                $select->where->lessThanOrEqualTo(
                    $field,
                    $d->format('Y-m-d')
                );
            }
        }

        if ($this->filters->show_public_infos) {
            switch ($this->filters->show_public_infos) {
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

        if ($this->filters->status) {
            $select->where->in(
                'a.id_statut',
                $this->filters->status
            );
        }

        if (
            $this->filters->contrib_min_amount
            || $this->filters->contrib_max_amount
        ) {
            if ($this->filters->contrib_min_amount) {
                $select->where->greaterThanOrEqualTo(
                    'ct.montant_cotis',
                    $this->filters->contrib_min_amount
                );
            }
            if ($this->filters->contrib_max_amount) {
                $select->where->lessThanOrEqualTo(
                    'ct.montant_cotis',
                    $this->filters->contrib_max_amount
                );
            }
        }

        if ($this->filters->contributions_types) {
            $select->where->in(
                'ct.id_type_cotis',
                $this->filters->contributions_types
            );
        }

        if ($this->filters->payments_types) {
            $select->where->in(
                'ct.type_paiement_cotis',
                $this->filters->payments_types
            );
        }

        if (
            count($this->filters->contrib_dynamic) > 0
        ) {
            foreach ($this->filters->contrib_dynamic as $k => $cd) {
                $qop = ' LIKE ';

                $dyn_field = DynamicField::loadFieldType($zdb, (int)$k);
                if (!$this->canSearchDynamicField($dyn_field, 'contrib')) {
                    Analog::log(
                        'Advanced search on unknown or forbidden contribution dynamic field `'
                        . $k . '`, criteria has been discarded.',
                        Analog::WARNING
                    );
                    continue;
                }

                if (RelativeDate::isRelative($cd)) {
                    $cd = $this->filters->resolveDate($cd);
                    if ($cd === null) {
                        continue;
                    }
                }

                if (is_array($cd)) {
                    //dynamic choice spotted!
                    $select->where
                        ->equalTo('dfc.field_form', 'contrib')
                        ->equalTo('dfc.field_id', $k)
                        ->in('dfc.field_val', $cd);
                } else {
                    //dynamic field spotted!
                    $prefix = 'dfc.';
                    $field = 'field_val';

                    $select->where
                        ->equalTo('dfc.field_form', 'contrib')
                        ->equalTo('dfc.field_id', $k);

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
            }
        }

        if (
            count($this->filters->free_search) > 0
            && !isset($this->filters->free_search['empty'])
        ) {
            $allowed = $this->getAllowedSearchFields();

            foreach ($this->filters->free_search as $fs) {
                $fs['search'] = mb_strtolower((string)$fs['search']);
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

                //resolve the requested field to the column to filter on.
                //Whatever is not a real, searchable field gets discarded, so
                //no field name from the request ever reaches the query as SQL.
                $dyn_field = false;
                $column = null;
                if (str_starts_with((string)$fs['field'], 'dyn_')) {
                    // simple dynamic field spotted!
                    $index = (int)str_replace('dyn_', '', (string)$fs['field']);
                    $dyn_field = DynamicField::loadFieldType($zdb, $index);
                    if (
                        $this->canSearchDynamicField($dyn_field, 'adh')
                        && !$dyn_field instanceof Separator
                        && !$dyn_field instanceof File
                    ) {
                        //field does exist, current user can see it and it is searchable, alias is set in buildSelect()
                        $column = 'df' . $index . '.val';
                    }
                } elseif (str_starts_with((string)$fs['field'], 'socials_')) {
                    //social networks: type is filtered as a value, search runs on the URL
                    $social_type = str_replace('socials_', '', (string)$fs['field']);
                    if ($qop === '') {
                        //members without any social network have no type at all,
                        //look for members that do have one of the requested type instead
                        $socials = $zdb->select(Social::TABLE, 'se');
                        $socials->columns([Adherent::PK]);
                        $socials->where(['se.type' => $social_type]);
                        $socials->where(new Operator('se.url', Operator::OP_NE, ''));
                        $predicate = $fs['qry_op'] === AdvancedMembersList::OP_IS_EMPTY
                            ? new NotIn('a.' . self::PK, $socials)
                            : new In('a.' . self::PK, $socials);
                        if ($fs['log_op'] === AdvancedMembersList::OP_AND) {
                            $select->where($predicate);
                        } elseif ($fs['log_op'] === AdvancedMembersList::OP_OR) {
                            $select->where($predicate, PredicateSet::OP_OR);
                        }
                        continue;
                    }
                    $select->where(['so.type' => $social_type]);
                    $column = 'so.url';
                } else {
                    $column = $allowed[(string)$fs['field']] ?? null;
                }

                if ($column === null) {
                    Analog::log(
                        'Advanced search on unknown or forbidden field `'
                        . $fs['field'] . '`, criteria has been discarded.',
                        Analog::WARNING
                    );
                    continue;
                }

                if (isset($allowed[(string)$fs['field']]) && !$this->canFilterOn((string)$fs['field'])) {
                    //no member matches, whatever the operator; other criteria still apply
                    $select->where(
                        'false = true',
                        $fs['log_op'] === AdvancedMembersList::OP_OR ? PredicateSet::OP_OR : PredicateSet::OP_AND
                    );
                    continue;
                }

                if (RelativeDate::isRelative($fs['search'])) {
                    $fs['search'] = $this->filters->resolveDate($fs['search']);
                    if ($fs['search'] === null) {
                        continue;
                    }
                }

                if ($qop === '') {
                    //NULL or empty string, whatever the column type
                    $field = $zdb->isPostgres() ? 'CAST(' . $column . ' AS TEXT)' : $column;
                    $predicate = new Expression(
                        'COALESCE(' . $field . ', \'\') '
                        . ($fs['qry_op'] === AdvancedMembersList::OP_IS_EMPTY ? '=' : '!=')
                        . ' \'\''
                    );
                } elseif ($dyn_field instanceof \Galette\DynamicFields\Boolean) {
                    if ($fs['search'] != 0) {
                        //stored as text, whatever the database engine
                        $predicate = new Expression($column . ' ' . $qop . ' ?', [$fs['search']]);
                    } else {
                        $predicate = new IsNull($column);
                    }
                } elseif (!strncmp((string)$fs['field'], 'bool_', strlen('bool_'))) {
                    //a real boolean column: anything else than a boolean is
                    //meaningless, and PostgreSQL rejects it outright
                    $bool = filter_var($fs['search'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    if ($bool === null) {
                        Analog::log(
                            'Advanced search on `' . $fs['field'] . '` expects a boolean, `'
                            . $fs['search'] . '` given, criteria has been discarded.',
                            Analog::WARNING
                        );
                        continue;
                    }
                    $predicate = new Expression($column . ' ' . $qop . ' ?', [(int)$bool]);
                } elseif (
                    $fs['qry_op'] === AdvancedMembersList::OP_BEFORE
                    || $fs['qry_op'] === AdvancedMembersList::OP_AFTER
                ) {
                    $predicate = new Expression($column . ' ' . $qop . ' ?', [$fs['search']]);
                } else {
                    $field = $zdb->isPostgres() ? 'CAST(' . $column . ' AS TEXT)' : $column;
                    $predicate = new Expression(
                        'LOWER(' . $field . ') ' . $qop . ' ?',
                        [$fs['search']]
                    );
                }

                if ($fs['log_op'] === AdvancedMembersList::OP_AND) {
                    $select->where($predicate);
                } elseif ($fs['log_op'] === AdvancedMembersList::OP_OR) {
                    $select->where($predicate, PredicateSet::OP_OR);
                }
            }
        }
    }

    /**
     * Can members be filtered on their contributions?
     *
     * Group managers need to be allowed to see contributions. There is nothing to hide when
     * nobody is logged in: filters are not set from a request.
     */
    public function canFilterOnContributions(): bool
    {
        /**
         * @var ?Login $login
         * @var Preferences $preferences
         */
        global $login, $preferences;

        if (!$login instanceof Login || !$login->isLogged() || $login->isCron()) {
            return true;
        }

        return $login->isAdmin()
            || $login->isStaff()
            || $login->isGroupManager() && $preferences->pref_bool_groupsmanagers_see_contributions;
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
        global $container;

        /** @var array<string, array<string, mixed>> $fields */
        $fields = $container->get('members_fields');

        $allowed = [];
        foreach ($fields as $name => $field) {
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
        global $zdb;

        try {
            $zdb->beginTransaction();
            $select = $zdb->select(Adherent::TABLE);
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

            $results = $zdb->execute($select);

            $processed = 0;
            if ($results->count() > 0) {
                $update = $zdb->update(Adherent::TABLE);
                $update->set(
                    [
                        'login_adh' => ':login',
                        'mdp_adh'   => ':pass'
                    ]
                )->where->equalTo(Adherent::PK, ':id');

                $stmt = $zdb->sql->prepareStatementForSqlObject($update);

                $p = new \Galette\Core\Password($zdb);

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
            $zdb->commit();
            $this->count = $processed;
            return true;
        } catch (Throwable $e) {
            $zdb->rollback();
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
        global $zdb;

        $reminders = [];

        // Count close to be expired reminders
        $select = $zdb->select(Adherent::TABLE, 'a');
        $select->columns(
            [
                'cnt' => new Expression('count(a.' . Adherent::PK . ')')
            ]
        );

        $select->join(
            ['parent' => PREFIX_DB . self::TABLE],
            'a.parent_id=parent.' . self::PK,
            [],
            $select::JOIN_LEFT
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
        $select->where(
            '(a.email_adh != \'\' OR a.parent_id IS NOT NULL AND parent.email_adh != \'\')'
        );
        $select_wo_mail->where(
            '(a.email_adh = \'\' OR a.email_adh IS NULL) AND (parent.email_adh = \'\' OR parent.email_adh IS NULL)'
        );

        $results = $zdb->execute($select);
        $res = $results->current();
        $reminders['impending'] = $res->cnt;

        $results_wo_mail = $zdb->execute($select_wo_mail);
        $res_wo_mail = $results_wo_mail->current();
        $reminders['nomail']['impending'] = $res_wo_mail->cnt;

        // Count late reminders
        $select = $zdb->select(Adherent::TABLE, 'a');
        $select->columns(
            [
                'cnt' => new Expression('count(a.' . Adherent::PK . ')')
            ]
        );

        $select->join(
            ['parent' => PREFIX_DB . self::TABLE],
            'a.parent_id=parent.' . self::PK,
            [],
            $select::JOIN_LEFT
        );

        $select
            ->where('a.activite_adh=true')
            ->where('a.bool_exempt_adh=false');

        $select->where
            ->lessThan('a.date_echeance', $now->format('Y-m-d'));

        $select_wo_mail = clone $select;
        //per default, limit to members who have an email address
        $select->where(
            '(a.email_adh != \'\' OR a.parent_id IS NOT NULL AND parent.email_adh != \'\')'
        );
        $select_wo_mail->where(
            '(a.email_adh = \'\' OR a.email_adh IS NULL) AND (parent.email_adh = \'\' OR parent.email_adh IS NULL)'
        );

        $results = $zdb->execute($select);
        $res = $results->current();
        $reminders['late'] = $res->cnt;

        $results_wo_mail = $zdb->execute($select_wo_mail);
        $res_wo_mail = $results_wo_mail->current();
        $reminders['nomail']['late'] = $res_wo_mail->cnt;

        return $reminders;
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
     * @param Db    $zdb     Database instance
     * @param Login $login   Login instance
     * @param ?int  $current Current member
     *
     * @return array<int, string>
     */
    public function getDropdownMembers(Db $zdb, Login $login, ?int $current = null): array
    {
        global $container;

        $members = [];
        $required_fields = [
            'id_adh',
            'nom_adh',
            'prenom_adh',
            'pseudo_adh'
        ];
        $show_nick = $login->isAdmin()
            || $container->get(FieldsConfig::class)->isVisibleFor('pseudo_adh', $login->getAccessLevel());

        $list_members = [];
        if ($login->isAdmin() || $login->isStaff()) {
            $list_members = $this->getList(as_members: false, fields: $required_fields);
        } elseif ($login->isGroupManager()) {
            $list_members = $this->getManagedMembersList(as_members: false, fields: $required_fields);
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
                = [$current => Adherent::getSName(zdb: $zdb, id: $current, wid: true, wnick: $show_nick)]
                + $members
            ;
        }

        return $members;
    }
}
