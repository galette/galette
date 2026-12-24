<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Repository;

use Galette\Entity\ScheduledPayment;
use Galette\Filters\ScheduledPaymentsList;
use Laminas\Db\ResultSet\ResultSet;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Laminas\Db\Sql\Expression;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\History;
use Galette\Entity\Contribution;
use Galette\Entity\Adherent;
use Laminas\Db\Sql\Select;
use Safe\DateTime;

/**
 * Scheduled payments class for galette
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ScheduledPayments
{
    public const string TABLE = ScheduledPayment::TABLE;
    public const string PK = ScheduledPayment::PK;

    private int $count = 0;
    private float $sum = 0;

    /** @var array<int> */
    private array $current_selection;

    /**
     * Default constructor
     *
     * @param Db                     $zdb     Database
     * @param Login                  $login   Login
     * @param ?ScheduledPaymentsList $filters Filtering
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly ?ScheduledPaymentsList $filters = new ScheduledPaymentsList()
    ) {
    }

    /**
     * Get scheduled payments list for a specific contribution
     *
     * @param int $contrib_id Contribution identifier
     *
     * @return ScheduledPayment[]
     */
    public function getListFromContribution(int $contrib_id): array
    {
        $this->filters->from_contribution = $contrib_id;
        return $this->getList(as_object: true);
    }

    /**
     * Get scheduled payments list for a specific contribution
     *
     * @param array<int>     $ids       an array of members id that has been selected
     * @param bool           $as_object return the results as an array of
     * @param ?array<string> $fields    field(s) name(s) to get. Should be a string or
     *                                  an array. If null, all fields will be returned
     *
     * @return array<int, ScheduledPayment> empty when nothing has been selected
     */
    public function getArrayList(array $ids, bool $as_object = false, ?array $fields = null): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(intval(...), array_filter($ids, is_scalar(...))),
            static fn(int $id): bool => $id > 0
        )));
        if (count($ids) < 1) {
            Analog::log('No scheduled payment selected.', Analog::INFO);
            return [];
        }

        $this->current_selection = $ids;
        $list = $this->getList($as_object, $fields);
        $array_list = [];
        foreach ($list as $entry) {
            $array_list[] = $entry;
        }
        return $array_list;
    }

    /**
     * Get scheduled payments list
     *
     * @param bool           $as_object return the results as an array of
     *                                  ScheduledPayment object.
     * @param ?array<string> $fields    field(s) name(s) to get. Should be a string or
     *                                  an array. If null, all fields will be returned
     *
     * @return array<int, ScheduledPayment>|ResultSet
     */
    public function getList(bool $as_object = true, ?array $fields = null): array|ResultSet
    {
        try {
            $select = $this->buildSelect($fields);

            $this->filters->setLimits($select);

            $scheduleds = [];
            $results = $this->zdb->execute($select);
            if ($as_object) {
                foreach ($results as $row) {
                    $scheduleds[] = new ScheduledPayment($this->zdb, $row);
                }
            } else {
                $scheduleds = $results;
            }
            return $scheduleds;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot list scheduled payments', Analog::WARNING);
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

            $select = $this->zdb->select(self::TABLE, 's');
            $select->columns($fieldsList);

            $select->join(
                ['c' => PREFIX_DB . Contribution::TABLE],
                's.' . Contribution::PK . '= c.' . Contribution::PK,
                []
            );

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
            Logs::exception($e, 'Cannot build SELECT clause for scheduled payments', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Count scheduled payments from the query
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
            Logs::exception($e, 'Cannot count scheduled payments', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Calculate sum of all selected scheduled payments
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
                    'scheduledsum' => new Expression('SUM(amount)')
                ]
            );

            $results = $this->zdb->execute($sumSelect);
            $result = $results->current();
            if ($result->scheduledsum) {
                $this->sum = round((float)$result->scheduledsum, 2);
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot calculate scheduled payments sum', Analog::WARNING);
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
            case ScheduledPaymentsList::ORDERBY_ID:
                //identifier is always added below
                break;
            case ScheduledPaymentsList::ORDERBY_MEMBER:
                $order[] = 'a.nom_adh ' . $this->filters->getDirection();
                $order[] = 'a.prenom_adh ' . $this->filters->getDirection();
                break;
            case ScheduledPaymentsList::ORDERBY_DATE:
                $order[] = 'creation_date ' . $this->filters->getDirection();
                break;
            case ScheduledPaymentsList::ORDERBY_SCHEDULED_DATE:
                $order[] = 'scheduled_date ' . $this->filters->getDirection();
                break;
            case ScheduledPaymentsList::ORDERBY_CONTRIBUTION:
                $order[] = Contribution::PK . ' ' . $this->filters->getDirection();
                break;
            case ScheduledPaymentsList::ORDERBY_AMOUNT:
                $order[] = 'amount ' . $this->filters->getDirection();
                break;
            case ScheduledPaymentsList::ORDERBY_PAYMENT_TYPE:
                $order[] = 'id_paymenttype ' . $this->filters->getDirection();
                break;
            case ScheduledPaymentsList::ORDERBY_PAID:
                $order[] = 'paid ' . $this->filters->getDirection();
                break;
            default:
                $order[] = $this->filters->orderby . ' ' . $this->filters->getDirection();
                break;
        }

        //unique last column, so that no row is skipped nor repeated from one page to another
        $order[] = 's.' . self::PK . ' ' . $this->filters->getDirection();

        return $order;
    }

    /**
     * Builds where clause, for filtering on simple list mode
     *
     * @param Select $select Original select
     */
    private function buildWhereClause(Select $select): void
    {
        $field = match ($this->filters->date_field) {
            ScheduledPaymentsList::DATE_RECORD => 'creation_date',
            default => 'scheduled_date',
        };

        if (isset($this->current_selection)) {
            $select->where->in('s.' . self::PK, $this->current_selection);
        }

        $this->buildMemberWhereClause($select);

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
                    'id_paymenttype',
                    $this->filters->payment_type_filter
                );
            }

            if ($this->filters->from_contribution !== false) {
                $select->where->equalTo(
                    'c.' . Contribution::PK,
                    $this->filters->from_contribution
                );
            }

            if (!$this->login->isAdmin() && !$this->login->isStaff()) {
                $select->where(
                    [
                        'a.' . Adherent::PK => $this->login->id
                    ]
                );
            }

            if ($this->filters->paid != ScheduledPaymentsList::PAID_DC) {
                $select->where(['s.paid' => (bool)$this->filters->paid]);
            }
        } catch (Throwable $e) {
            Logs::exception($e, __METHOD__, Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Builds where clause for filtering on member
     *
     * @param Select $select Original select
     */
    private function buildMemberWhereClause(Select $select): void
    {
        if ($this->filters->member_filter == null) {
            return;
        }

        //handle case when list is filtered on a single member id
        if (!$this->login->isAdmin() && !$this->login->isStaff() && $this->filters->member_filter != $this->login->id) {
            $member = new Adherent(
                $this->zdb,
                (int)$this->filters->member_filter,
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
                //check if member is part of logged-in user managed groups
                $mgroup = $this->login->getManagedGroups();
                $groups = $member->getGroups();
                if (count(array_intersect(array_keys($mgroup), array_keys($groups))) == 0) {
                    Analog::log(
                        'Trying to display scheduled payments for member #' . $member->id
                        . ' without appropriate ACLs',
                        Analog::WARNING
                    );
                    $this->filters->member_filter = $this->login->id;
                }
            }
        }
        $select->where(
            [
                'a.' . Adherent::PK => $this->filters->member_filter
            ]
        );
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
     * Remove specified scheduled payments
     *
     * @param int|array<int> $ids         Scheduled payments identifiers to delete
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
            Analog::log('No valid scheduled payment to remove.', Analog::INFO);
            return false;
        }

        try {
            if ($transaction) {
                $this->zdb->beginTransaction();
            }
            $select = $this->zdb->select(self::TABLE);
            $select->where->in(self::PK, $list);
            $scheduleds = $this->zdb->execute($select);
            foreach ($scheduleds as $scheduled) {
                $c = new ScheduledPayment($this->zdb, $scheduled);
                $res = $c->remove();
                if ($res === false) {
                    throw new \Exception();
                }
            }
            if ($transaction) {
                $this->zdb->commit();
            }
            $hist->add(
                sprintf(
                    //TRANS: parameter is the list of deleted scheduled payments
                    _T('Scheduled payments deleted (%1$s)'),
                    print_r($list, return: true)
                )
            );
            return true;
        } catch (Throwable $e) {
            if ($transaction) {
                $this->zdb->rollback();
            }
            Logs::exception($e, 'An error occurred trying to remove scheduled payments', Analog::ERROR);
            throw $e;
        }
    }
}
