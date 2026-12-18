<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Logging;

use Galette\Core\Db;
use Galette\Core\Galette;
use Galette\Core\Logs;
use Galette\Core\RowsCache;
use Galette\Debug\QueryProfiler;
use Throwable;

use function Safe\file_put_contents;
use function Safe\preg_match;

/**
 * Runs a DBAL query the way Db::execute() runs Laminas ones
 *
 * The query goes to the SQL debug log and to the profiler; a write forgets
 * cached rows of its table; a failure is logged, bound values hidden.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class QueryLogger
{
    private const string WRITE = '/^\s*(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+[\x60"]?(\w+)/i';

    /**
     * Run a query
     *
     * @template T
     *
     * @param string                   $sql    Query
     * @param array<int|string, mixed> $params Bound values
     * @param callable(): T            $run    Runs the query
     *
     * @return T
     */
    public static function run(string $sql, array $params, callable $run): mixed
    {
        if (Galette::isSqlDebugEnabled()) {
            file_put_contents(GALETTE_LOGS_PATH . 'galette_sql.log', $sql . "\n", FILE_APPEND);
        }
        preg_match(self::WRITE, $sql, $matches);
        if (isset($matches[1])) {
            RowsCache::forget($matches[1]);
        }

        $profiler = Db::getProfiler();
        $mark = $profiler instanceof QueryProfiler ? $profiler->getMark() : 0;
        $profiler?->profilerStart($sql);
        try {
            $result = $run();
            $profiler?->profilerFinish();
            return $result;
        } catch (Throwable $e) {
            if ($profiler instanceof QueryProfiler) {
                $profiler->profilerFailed($e->getMessage(), $mark);
            } else {
                $profiler?->profilerFinish();
            }
            //database errors may quote values of the query
            Logs::hideValues($e, $params);
            Logs::exception($e, 'Query error: ' . $sql);
            throw $e;
        }
    }
}
