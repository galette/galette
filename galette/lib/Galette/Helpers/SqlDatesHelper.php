<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Helpers;

use Laminas\Db\Sql\Select;
use Safe\DateTime;

/**
 * Dates conditions in queries
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @internal
 */
final class SqlDatesHelper
{
    /**
     * Restrict a query to a period, both ends included
     *
     * On a date column, the ends are compared as dates. On a datetime column,
     * the period runs from the start of its first day to the end of its last day.
     *
     * @param Select  $select   Query to restrict
     * @param string  $field    Column to compare
     * @param ?string $start    First day of the period, null or empty for none
     * @param ?string $end      Last day of the period, null or empty for none
     * @param bool    $datetime Whether the column holds a datetime
     */
    public static function addDateRange(
        Select $select,
        string $field,
        ?string $start,
        ?string $end,
        bool $datetime = false
    ): void {
        $format = $datetime ? 'Y-m-d H:i:s' : 'Y-m-d';

        if ($start !== null && $start !== '') {
            $d = new DateTime($start);
            $d->setTime(0, 0, 0);
            $select->where->greaterThanOrEqualTo($field, $d->format($format));
        }

        if ($end !== null && $end !== '') {
            $d = new DateTime($end);
            $d->setTime(23, 59, 59);
            $select->where->lessThanOrEqualTo($field, $d->format($format));
        }
    }
}
