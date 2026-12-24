<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Repository;

use Laminas\Db\ResultSet\ResultSet;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Galette\Core\Db;
use Galette\Helpers\ListTotalsHelper;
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
    use ListTotalsHelper;

    public const string TABLE = SavedSearch::TABLE;
    public const string PK = SavedSearch::PK;

    private int $count = 0;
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
            $query = $this->buildQuery($fields);
            $this->filters->setLimits($query);

            $searches = [];
            $results = $this->zdb->rows($query);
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
     * @return QueryBuilder SELECT statement
     */
    private function buildQuery(?array $fields): QueryBuilder
    {
        try {
            $fieldsList = ['*'];
            if ($fields !== null && count($fields)) {
                $fieldsList = $fields;
            }

            $query = $this->zdb->qb()
                ->select(...$fieldsList)
                ->from(PREFIX_DB . self::TABLE)
                //searches can only be ordered by date, orderby is never used as a column name
                ->orderBy('creation_date', $this->filters->getDirection())
                //unique last column, so that no row is skipped nor repeated from one page to another
                ->addOrderBy(self::PK, $this->filters->getDirection());
            $this->restrictToOwner($query);

            $this->count = $this->countRows(select: $query, pk: self::PK, label: 'saved searches');
            $this->filters->setCounter($this->count);

            return $query;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot build SELECT clause for saved searches', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Restrict query to searches owned by current user
     *
     * @param QueryBuilder $query Query to restrict
     */
    private function restrictToOwner(QueryBuilder $query): void
    {
        $owner = (int)$this->login->id;
        if ($owner === 0) {
            $query->andWhere(Adherent::PK . ' IS NULL');
        } else {
            $query->andWhere(Adherent::PK . ' = :owner')
                ->setParameter('owner', $owner);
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
     * Remove specified searches
     *
     * @param int|array<int> $ids         Searches identifiers to delete
     * @param History        $hist        History
     * @param bool           $transaction True to begin a database transaction
     */
    public function remove(int|array $ids, History $hist, bool $transaction = true): bool
    {
        $list = array_values(array_unique(array_filter(
            array_map(intval(...), array_filter(is_array($ids) ? $ids : [$ids], is_scalar(...))),
            static fn(int $id): bool => $id > 0
        )));

        if (!count($list)) {
            //not numeric and not an array: incorrect.
            Analog::log(
                'Asking to remove searches, but without providing an array or a single numeric value.',
                Analog::WARNING
            );
            return false;
        }

        $query = $this->zdb->qb()
            ->select('*')
            ->from(PREFIX_DB . self::TABLE)
            ->where(self::PK . ' IN (:ids)')
            ->setParameter('ids', $list, ArrayParameterType::INTEGER);
        $this->restrictToOwner($query);
        $searches = $this->zdb->rows($query);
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
            $this->removeSearches($searches);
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
    }

    /**
     * Remove searches
     *
     * @param iterable<\ArrayObject<string, int|string>> $searches Searches to remove
     */
    private function removeSearches(iterable $searches): void
    {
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
    }
}
