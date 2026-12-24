<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Repository;

use Galette\Entity\Group;
use Laminas\Db\ResultSet\ResultSet;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Predicate\Expression as PredicateExpression;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\History;
use Galette\Entity\Contribution;
use Galette\Entity\Adherent;
use Galette\Entity\Transaction;
use Galette\Entity\ContributionsTypes;
use Galette\Filters\ContributionsList;
use Laminas\Db\Sql\Select;
use Safe\DateTime;

/**
 * Contributions class for galette
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Contributions
{
    public const string TABLE = Contribution::TABLE;
    public const string PK = Contribution::PK;

    private int $count = 0;

    private float $sum = 0;
    /** @var array<int> */
    private array $current_selection;

    /**
     * Default constructor
     *
     * @param Db                 $zdb     Database
     * @param Login              $login   Login
     * @param ?ContributionsList $filters Filtering
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly ?ContributionsList $filters = new ContributionsList()
    ) {
    }

    /**
     * Get contributions list for a specific transaction
     *
     * @param int $trans_id Transaction identifier
     *
     * @return Contribution[]
     */
    public function getListFromTransaction(int $trans_id): array
    {
        $this->filters->from_transaction = $trans_id;
        return $this->getList(as_contrib: true);
    }

    /**
     * Get contributions list for a specific transaction
     *
     * @param array<int>     $ids        an array of members id that has been selected
     * @param bool           $as_contrib return the results as an array of
     * @param ?array<string> $fields     field(s) name(s) to get. Should be a string or
     *                                   an array. If null, all fields will be returned
     *
     * @return array<int, Contribution> empty when nothing has been selected
     */
    public function getArrayList(array $ids, bool $as_contrib = false, ?array $fields = null): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(intval(...), array_filter($ids, is_scalar(...))),
            static fn(int $id): bool => $id > 0
        )));
        if (count($ids) < 1) {
            Analog::log('No contribution selected.', Analog::INFO);
            return [];
        }

        $this->current_selection = $ids;
        $list = $this->getList($as_contrib, $fields);
        $array_list = [];
        foreach ($list as $entry) {
            $array_list[] = $entry;
        }
        return $array_list;
    }

    /**
     * Get contributions list
     *
     * @param bool           $as_contrib return the results as an array of
     *                                   Contribution object.
     * @param ?array<string> $fields     field(s) name(s) to get. Should be a string or
     *                                   an array. If null, all fields will be returned
     *
     * @return array<int, Contribution>|ResultSet
     */
    public function getList(bool $as_contrib = false, ?array $fields = null): array|ResultSet
    {
        try {
            $select = $this->buildSelect($fields);

            $this->filters->setLimits($select);

            $contributions = [];
            $results = $this->zdb->execute($select);
            if ($as_contrib) {
                foreach ($results as $row) {
                    $contributions[] = new Contribution($this->zdb, $this->login, $row);
                }
            } else {
                $contributions = $results;
            }
            return $contributions;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot list contributions', Analog::WARNING);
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
            $fieldsList = ['*'];
            if (is_array($fields) && count($fields)) {
                $fieldsList = $fields;
            }

            $select = $this->zdb->select(self::TABLE, 'c');
            $select->columns($fieldsList);

            $select->join(
                ['a' => PREFIX_DB . Adherent::TABLE],
                'c.' . Adherent::PK . '= a.' . Adherent::PK,
                []
            );

            $this->buildWhereClause($select);
            $select->order(self::buildOrderClause());

            $this->calculateSum($select);

            $this->proceedCount($select);

            return $select;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot build SELECT clause for contributions', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Count contributions from the query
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

            if (!$result) {
                return;
            }

            $k = self::PK;
            $this->count = (int)$result->$k;
            $this->filters->setCounter($this->count);
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot count contributions', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Calculate sum of all selected contributions
     *
     * @param Select $select Original select
     */
    private function calculateSum(Select $select): void
    {
        try {
            $sumSelect = clone $select;
            $sumSelect->reset($sumSelect::COLUMNS);
            $sumSelect->reset($sumSelect::ORDER);
            $sumSelect->columns(
                [
                    'contribsum' => new Expression('SUM(montant_cotis)')
                ]
            );

            $results = $this->zdb->execute($sumSelect);
            $result = $results->current();
            if ($result && $result->contribsum) {
                $this->sum = round((float)$result->contribsum, 2);
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot calculate contributions sum', Analog::WARNING);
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
            case ContributionsList::ORDERBY_ID:
                //identifier is always added below
                break;
            case ContributionsList::ORDERBY_DATE:
                $order[] = 'date_enreg ' . $this->filters->getDirection();
                break;
            case ContributionsList::ORDERBY_BEGIN_DATE:
                $order[] = 'date_debut_cotis ' . $this->filters->getDirection();
                break;
            case ContributionsList::ORDERBY_END_DATE:
                $order[] = 'date_fin_cotis ' . $this->filters->getDirection();
                break;
            case ContributionsList::ORDERBY_MEMBER:
                $order[] = 'nom_adh ' . $this->filters->getDirection();
                $order[] = 'prenom_adh ' . $this->filters->getDirection();
                break;
            case ContributionsList::ORDERBY_TYPE:
                $order[] = ContributionsTypes::PK;
                break;
            case ContributionsList::ORDERBY_AMOUNT:
                $order[] = 'montant_cotis ' . $this->filters->getDirection();
                break;
            case ContributionsList::ORDERBY_PAYMENT_TYPE:
                $order[] = 'type_paiement_cotis ' . $this->filters->getDirection();
                break;
        }

        //unique last column, so that no row is skipped nor repeated from one page to another
        $order[] = 'c.' . self::PK . ' ' . $this->filters->getDirection();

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

        $field = match ($this->filters->date_field) {
            ContributionsList::DATE_RECORD => 'date_enreg',
            ContributionsList::DATE_END => 'date_fin_cotis',
            default => 'date_debut_cotis',
        };

        if (isset($this->current_selection)) {
            $select->where->in('c.' . self::PK, $this->current_selection);
        }

        try {
            if ($this->filters->start_date_filter != null) {
                $d = new DateTime($this->filters->rstart_date_filter);
                $select->where->greaterThanOrEqualTo(
                    $field,
                    $d->format('Y-m-d')
                );
            }

            if ($this->filters->end_date_filter != null) {
                $d = new DateTime($this->filters->rend_date_filter);
                $select->where->lessThanOrEqualTo(
                    $field,
                    $d->format('Y-m-d')
                );
            }

            if ($this->filters->payment_type_filter !== null) {
                $select->where->equalTo(
                    'type_paiement_cotis',
                    $this->filters->payment_type_filter
                );
            }

            if ($this->filters->contrib_type_filter !== null) {
                $select->where->equalTo(
                    ContributionsTypes::PK,
                    $this->filters->contrib_type_filter
                );
            }

            if ($this->filters->from_transaction !== false) {
                $select->where->equalTo(
                    Transaction::PK,
                    $this->filters->from_transaction
                );
            }

            if ($this->filters->max_amount !== null) {
                $select->where(
                    new PredicateExpression(
                        '(montant_cotis <= ? OR montant_cotis IS NULL)',
                        [$this->filters->max_amount]
                    )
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
                            'groups' => true,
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
                            !$preferences->pref_bool_groupsmanagers_see_contributions
                            || count(array_intersect(array_keys($mgroup), array_keys($groups))) == 0
                        ) {
                            Analog::log(
                                'Trying to display contributions for member #' . $member->id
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
                        'picture'   => false,
                        'groups'    => false,
                        'dues'      => false,
                        'children'  => true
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
                && $preferences->pref_bool_groupsmanagers_see_contributions
            ) {
                //limit to managed members from managed groups
                $mgroups = $this->login->getManagedGroups();

                //use a subquery rather than a join, so a member belonging to
                //several managed groups does not duplicate its contributions
                $groups_select = $this->zdb->select(Group::GROUPSUSERS_TABLE, 'users_groups');
                $groups_select->columns([Adherent::PK]);
                $groups_select->where->in(
                    'users_groups.' . Group::PK,
                    array_values($mgroups)
                );

                $select->where->nest()
                    ->in('c.' . Adherent::PK, $groups_select)
                    ->or
                    ->in('c.' . Adherent::PK, $member_clause);

                //member clause is already handled, reset it
                $member_clause = null;
            }

            if ($member_clause !== null) {
                $select->where(
                    [
                        'c.' . Adherent::PK => $member_clause
                    ]
                );
            }

            if ($this->filters->filtre_transactions === true) {
                $select->where('c.trans_id IS NULL');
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
     * Get sum
     */
    public function getSum(): float
    {
        return $this->sum;
    }

    /**
     * Remove specified contributions
     *
     * @param int|array<int> $ids         Contributions identifiers to delete
     * @param History        $hist        History
     * @param bool           $transaction True to begin a database transaction
     */
    public function remove(int|array $ids, History $hist, bool $transaction = true): bool
    {
        $list = array_values(array_unique(array_filter(
            array_map(intval(...), array_filter(is_array($ids) ? $ids : [$ids], is_scalar(...))),
            static fn(int $id): bool => $id > 0
        )));

        if ($list === []) {
            Analog::log('No valid contribution to remove.', Analog::INFO);
            return false;
        }

        try {
            if ($transaction) {
                $this->zdb->beginTransaction();
            }
            $select = $this->zdb->select(self::TABLE);
            $select->where->in(self::PK, $list);
            $contributions = $this->zdb->execute($select);
            foreach ($contributions as $contribution) {
                $c = new Contribution($this->zdb, $this->login, $contribution);
                $res = $c->remove(transaction: false);
                if ($res === false) {
                    throw new \Exception();
                }
            }
            if ($transaction) {
                $this->zdb->commit();
            }
            $hist->add(
                sprintf(
                    //TRANS: parameter is the list of deleted contributions
                    _T('Contributions deleted (%1$s)'),
                    print_r($list, return: true)
                )
            );
            return true;
        } catch (Throwable $e) {
            if ($transaction) {
                $this->zdb->rollback();
            }
            Logs::exception($e, 'An error occurred trying to remove contributions', Analog::ERROR);
            throw $e;
        }
    }
}
