<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Helpers;

use Analog\Analog;
use Galette\Core\Logs;
use Doctrine\DBAL\Query\QueryBuilder;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Select;
use Throwable;

/**
 * Count and sum of the rows of a list query, whatever page is displayed
 *
 * Classes using it must have a $zdb property holding the database.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @internal
 */
trait ListTotalsHelper
{
    /**
     * Count the rows a list query returns
     *
     * @param Select|QueryBuilder $select      List query, columns and order are ignored
     * @param string              $pk          Primary key of the listed rows
     * @param string              $label       What is counted, for the logs
     * @param bool                $reset_joins Whether joins can be dropped, when they never filter the rows; Laminas queries only
     */
    private function countRows(Select|QueryBuilder $select, string $pk, string $label, bool $reset_joins = false): int
    {
        try {
            if ($select instanceof QueryBuilder) {
                $count = clone $select;
                return (int)$count->select('COUNT(' . $pk . ')')->resetOrderBy()->fetchOne();
            }

            $countSelect = clone $select;
            $countSelect->reset($countSelect::COLUMNS);
            if ($reset_joins) {
                $countSelect->reset($countSelect::JOINS);
            }
            $countSelect->reset($countSelect::ORDER);
            $countSelect->columns(
                [
                    $pk => new Expression('COUNT(' . $pk . ')')
                ]
            );

            $result = $this->zdb->executeRow($countSelect);
            return (int)$result->$pk;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot count ' . $label, Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Sum a column over the rows a list query returns
     *
     * @param Select $select List query, columns and order are ignored
     * @param string $column Column to sum
     * @param string $label  What is summed, for the logs
     *
     * @return float Sum rounded to cents, 0 without any row
     */
    private function sumColumn(Select $select, string $column, string $label): float
    {
        try {
            $sumSelect = clone $select;
            $sumSelect->reset($sumSelect::COLUMNS);
            $sumSelect->reset($sumSelect::ORDER);
            $sumSelect->columns(
                [
                    'total' => new Expression('SUM(' . $column . ')')
                ]
            );

            $result = $this->zdb->executeRow($sumSelect);
            return round((float)$result->total, 2);
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot calculate ' . $label . ' sum', Analog::WARNING);
            throw $e;
        }
    }
}
