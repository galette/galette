<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Repository;

use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Select;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Laminas\Db\Sql\Expression;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\Core\History;
use Galette\Entity\SavedSearch;
use Galette\Filters\SavedSearchesList;
use Galette\Entity\Adherent;

/**
 * Saved searches
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class SavedSearches
{
    public const string TABLE = SavedSearch::TABLE;
    public const string PK = SavedSearch::PK;

    private ?int $count = null;
    private readonly SavedSearchesList $filters;

    /**
     * Default constructor
     *
     * @param Db                 $zdb         Database
     * @param Login              $login       Login
     * @param Preferences        $preferences Preferences
     * @param ?SavedSearchesList $filters     Filtering
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly Preferences $preferences,
        ?SavedSearchesList $filters = null
    ) {
        $this->filters = $filters ?? new SavedSearchesList($this->preferences);
    }

    /**
     * Get saved searches list
     *
     * @param bool           $as_search return the results as an array of
     *                                  SavedSearch object.
     * @param ?array<string> $fields    field(s) name(s) to get. Should be a string or
     *                                  an array. If null, all fields will be returned
     *
     * @return array<int, SavedSearch>|ResultSet
     */
    public function getList(bool $as_search = false, ?array $fields = null): array|ResultSet
    {
        try {
            $select = $this->buildSelect($fields);
            $this->filters->setLimits($select);

            $searches = [];
            $results = $this->zdb->execute($select);
            if ($as_search) {
                foreach ($results as $row) {
                    $searches[] = new SavedSearch(
                        zdb: $this->zdb,
                        login: $this->login,
                        preferences: $this->preferences,
                        args: $row
                    );
                }
            } else {
                $searches = $results;
            }
            return $searches;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot list saved searches', Analog::WARNING);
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
            if ($fields !== null && count($fields)) {
                $fieldsList = $fields;
            }

            $select = $this->zdb->select(self::TABLE, 's');
            $select->columns($fieldsList);
            $this->restrictToOwner($select);

            $select->order(self::buildOrderClause());

            $this->proceedCount($select);

            return $select;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot build SELECT clause for saved searches', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Restrict query to searches owned by current user
     *
     * @param Select $select Select to restrict
     */
    private function restrictToOwner(Select $select): void
    {
        if (0 === $this->login->id) {
            $select->where->isNull(Adherent::PK);
        } else {
            $select->where([Adherent::PK => $this->login->id]);
        }
    }

    /**
     * Count searches from the query
     *
     * @param Select $select Original select
     */
    private function proceedCount(Select $select): void
    {
        try {
            $countSelect = clone $select;
            $countSelect->reset($countSelect::COLUMNS);
            $countSelect->reset($countSelect::JOINS);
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
            Logs::exception($e, 'Cannot count saved searches', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Builds the order clause
     *
     * @return array<string>
     */
    private function buildOrderClause(): array
    {
        $order = [];
        //searches can only be ordered by date, orderby is never used as a column name
        $order[] = 'creation_date ' . $this->filters->getDirection();

        return $order;
    }

    /**
     * Get count for current query
     */
    public function getCount(): int
    {
        return $this->count;
    }

    /**
     * Remove specified searches
     *
     * @param int|array<int> $ids         Searches identifiers to delete
     * @param History        $hist        History
     * @param bool           $transaction True to begin a database transaction
     */
    public function remove(int|array $ids, History $hist, bool $transaction = true): bool
    {
        $list = [];
        if (is_numeric($ids)) {
            //we've got only one identifier
            $list[] = $ids;
        } else {
            $list = $ids;
        }

        if (count($list)) {
            $select = $this->zdb->select(self::TABLE);
            $select->where->in(self::PK, $list);
            $this->restrictToOwner($select);
            $searches = $this->zdb->execute($select);
            if ($searches->count() !== count(array_unique($list))) {
                Analog::log(
                    'Asking to remove searches that do not exist or are not owned by current user.',
                    Analog::WARNING
                );
                return false;
            }

            try {
                if ($transaction) {
                    $this->zdb->beginTransaction();
                }
                foreach ($searches as $search) {
                    $s = new SavedSearch(
                        zdb: $this->zdb,
                        login: $this->login,
                        preferences: $this->preferences,
                        args: $search
                    );
                    $res = $s->remove();
                    if ($res === false) {
                        throw new \Exception('Cannot remove saved search');
                    }
                }
                if ($transaction) {
                    $this->zdb->commit();
                }
                $hist->add(
                    sprintf(
                        //TRANS: parameter is the list of deleted searches
                        _T('Searches deleted (%1$s)'),
                        print_r($list, return: true)
                    )
                );
                return true;
            } catch (Throwable $e) {
                if ($transaction) {
                    $this->zdb->rollback();
                }
                Logs::exception($e, 'An error occurred trying to remove searches', Analog::ERROR);
                throw $e;
            }
        } else {
            //not numeric and not an array: incorrect.
            Analog::log(
                'Asking to remove searches, but without providing an array or a single numeric value.',
                Analog::WARNING
            );
            return false;
        }
    }
}
