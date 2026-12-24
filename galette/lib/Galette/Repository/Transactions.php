<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Repository;

use ArrayObject;
use Exception;
use Galette\Entity\Group;
use Laminas\Db\Adapter\Driver\Pdo\Result;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Select;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Laminas\Db\Sql\Expression;
use Galette\Entity\Transaction;
use Galette\Entity\Adherent;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\History;
use Galette\Filters\TransactionsList;
use Safe\DateTime;

/**
 * Transactions class for galette
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Transactions
{
    public const string TABLE = Transaction::TABLE;
    public const string PK = Transaction::PK;

    private int $count = 0;

    /**
     * Default constructor
     *
     * @param Db                $zdb     Database
     * @param Login             $login   Login
     * @param ?TransactionsList $filters Filtering
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly ?TransactionsList $filters = new TransactionsList()
    ) {
    }

    /**
     * Get transactions list
     *
     * @param bool           $as_trans return the results as an array of
     *                                 Transaction object.
     * @param ?array<string> $fields   field(s) name(s) to get. Should be a string or
     *                                 an array. If null, all fields will be returned
     *
     * @return array<int, Transaction>|ResultSet|Result
     */
    public function getList(bool $as_trans = false, ?array $fields = null): array|ResultSet|Result
    {
        try {
            $select = $this->buildSelect($fields);
            $this->filters->setLimits($select);

            $transactions = [];
            $results = $this->zdb->execute($select);
            if ($as_trans) {
                foreach ($results as $row) {
                    /** @var ArrayObject<string, int|string> $row */
                    $transactions[] = new Transaction($this->zdb, $this->login, $row);
                }
            } else {
                $transactions = $results;
            }
            return $transactions;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot list transactions', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Builds the SELECT statement
     *
     * @param ?array<string> $fields fields list to retrieve
     *
     * @return Select SELECT statement
     */
    private function buildSelect(?array $fields): Select
    {
        try {
            $select = $this->zdb->select(self::TABLE, 't');
            if ($fields === null || !count($fields)) {
                $fields = [
                    'trans_date',
                    'trans_id',
                    'trans_desc',
                    'id_adh',
                    'trans_amount',
                    'type_paiement_trans'
                ];
            }
            $select->columns($fields)->join(
                ['a' => PREFIX_DB . Adherent::TABLE],
                't.' . Adherent::PK . '=' . 'a.' . Adherent::PK,
                []
            );

            $this->buildWhereClause($select);
            $select->order(self::buildOrderClause());

            $this->proceedCount($select);

            return $select;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot build SELECT clause for transactions', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Count transactions from the query
     *
     * @param Select $select Original select
     */
    private function proceedCount(Select $select): void
    {
        try {
            $countSelect = clone $select;
            $countSelect->reset($countSelect::COLUMNS);
            $countSelect->reset($countSelect::ORDER);
            $countSelect->columns(
                [
                    self::PK => new Expression('COUNT(' . self::PK . ')')
                ]
            );

            $results = $this->zdb->execute($countSelect);
            $result = $results->current();

            $k = self::PK;
            $this->count = (int)$result->$k;
            $this->filters->setCounter($this->count);
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot count transactions', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Builds the order clause
     *
     * @return array<string> SQL ORDER clauses
     */
    private function buildOrderClause(): array
    {
        $order = [];

        switch ($this->filters->orderby) {
            case TransactionsList::ORDERBY_ID:
                //identifier is always added below
                break;
            case TransactionsList::ORDERBY_DATE:
                $order[] = 'trans_date' . ' ' . $this->filters->getDirection();
                break;
            case TransactionsList::ORDERBY_MEMBER:
                $order[] = 'nom_adh' . ' ' . $this->filters->getDirection();
                $order[] = 'prenom_adh' . ' ' . $this->filters->getDirection();
                break;
            case TransactionsList::ORDERBY_AMOUNT:
                $order[] = 'trans_amount' . ' ' . $this->filters->getDirection();
                break;
            case TransactionsList::ORDERBY_PAYMENT_TYPE:
                $order[] = 'type_paiement_trans' . ' ' . $this->filters->getDirection();
                break;
            default:
                $order[] = $this->filters->orderby . ' ' . $this->filters->getDirection();
                break;
        }

        //unique last column, so that no row is skipped nor repeated from one page to another
        $order[] = 't.' . self::PK . ' ' . $this->filters->getDirection();

        return $order;
    }

    /**
     * Builds where clause, for filtering on simple list mode
     *
     * @param Select $select Original select
     */
    private function buildWhereClause(Select $select): void
    {
        global $preferences;

        try {
            if ($this->filters->start_date_filter != null) {
                $d = new DateTime($this->filters->rstart_date_filter);
                $select->where->greaterThanOrEqualTo(
                    'trans_date',
                    $d->format('Y-m-d')
                );
            }

            if ($this->filters->end_date_filter != null) {
                $d = new DateTime($this->filters->rend_date_filter);
                $select->where->lessThanOrEqualTo(
                    'trans_date',
                    $d->format('Y-m-d')
                );
            }

            $member_clause = null;
            if (!$this->login->isAdmin() && !$this->login->isStaff()) {
                //default case, only display transactions for current member
                $member_clause = [$this->login->id];
            }
            if ($this->filters->filtre_cotis_adh != null) {
                //handle case when list is filtered on a single member id
                if (!$this->login->isAdmin() && !$this->login->isStaff() && $this->filters->filtre_cotis_adh != $this->login->id) {
                    $member = new Adherent(
                        $this->zdb,
                        (int)$this->filters->filtre_cotis_adh,
                        [
                            'picture' => false,
                            'groups' => false,
                            'dues' => false,
                            'parent' => true
                        ]
                    );
                    if (
                        !$member->hasParent()
                        || $member->parent->id != $this->login->id
                    ) {
                        //check if member is part of logged-in user managed groups, when managers are allowed to
                        $mgroup = $this->login->getManagedGroups();
                        $groups = $member->getGroups();
                        if (
                            !$preferences->pref_bool_groupsmanagers_see_transactions
                            || count(array_intersect(array_keys($mgroup), array_keys($groups))) == 0
                        ) {
                            Analog::log(
                                'Trying to display transactions for member #' . $member->id
                                . ' without appropriate ACLs',
                                Analog::WARNING
                            );
                            $this->filters->filtre_cotis_adh = $this->login->id;
                        }
                    }
                }
                $member_clause = [$this->filters->filtre_cotis_adh];
            } elseif ($this->filters->filtre_cotis_children !== false) {
                //handle children case
                $member = new Adherent(
                    $this->zdb,
                    (int)$this->filters->filtre_cotis_children,
                    [
                        'picture' => false,
                        'groups' => false,
                        'dues' => false,
                        'children' => true
                    ]
                );
                foreach ($member->children as $child) {
                    $member_clause[] = $child->id;
                }
            }

            if (
                $this->filters->filtre_cotis_adh == null
                && !$this->login->isAdmin()
                && !$this->login->isStaff()
                && $this->login->isGroupManager()
                && $preferences->pref_bool_groupsmanagers_see_transactions
            ) {
                //limit to managed members from managed groups
                $mgroups = $this->login->getManagedGroups();

                //use a subquery rather than a join, so a member belonging to
                //several managed groups does not duplicate its transactions
                $groups_select = $this->zdb->select(Group::GROUPSUSERS_TABLE, 'users_groups');
                $groups_select->columns([Adherent::PK]);
                $groups_select->where->in(
                    'users_groups.' . Group::PK,
                    array_values($mgroups)
                );

                $select->where->nest()
                    ->in('t.' . Adherent::PK, $groups_select)
                    ->or
                    ->in('t.' . Adherent::PK, $member_clause);

                //member clause is already handled, reset it
                $member_clause = null;
            }

            if ($member_clause !== null) {
                $select->where(
                    [
                        't.' . Adherent::PK => $member_clause
                    ]
                );
            }
        } catch (Throwable $e) {
            Logs::exception($e, __METHOD__, Analog::WARNING);
            throw $e;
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
     * Remove specified transactions
     *
     * @param array<int>|int $ids  Transactions identifiers to delete
     * @param History        $hist History
     */
    public function remove(array|int $ids, History $hist): bool
    {
        $list = array_values(array_unique(array_filter(
            array_map(intval(...), array_filter(is_array($ids) ? $ids : [$ids], is_scalar(...))),
            static fn(int $id): bool => $id > 0
        )));

        if ($list === []) {
            Analog::log('No valid transaction to remove.', Analog::INFO);
            return false;
        }

        try {
            $this->zdb->beginTransaction();

            $select = $this->zdb->select(self::TABLE);
            $select->where->in(self::PK, $list);

            $results = $this->zdb->execute($select);
            foreach ($results as $transaction) {
                /** @var ArrayObject<string, int|string> $transaction */
                $c = new Transaction($this->zdb, $this->login, $transaction);
                $res = $c->remove($hist, transaction: false);
                if ($res === false) {
                    throw new Exception();
                }
            }
            $this->zdb->commit();
            $hist->add(
                "Transactions deleted (" . print_r($list, return: true) . ')'
            );
            return true;
        } catch (Throwable $e) {
            $this->zdb->rollback();
            Logs::exception($e, 'An error occurred trying to remove transactions', Analog::ERROR);
            return false;
        }
    }
}
