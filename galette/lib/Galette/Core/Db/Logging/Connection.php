<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Logging;

use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement as StatementInterface;

/**
 * Connection logging queries it runs
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class Connection extends AbstractConnectionMiddleware
{
    /**
     * Prepare a statement, logged when executed
     *
     * @param string $sql Query
     */
    public function prepare(string $sql): StatementInterface
    {
        return new Statement(parent::prepare($sql), $sql);
    }

    /**
     * Run a query
     *
     * @param string $sql Query
     */
    public function query(string $sql): Result
    {
        return QueryLogger::run($sql, [], fn(): Result => parent::query($sql));
    }

    /**
     * Run a statement
     *
     * @param string $sql Query
     */
    public function exec(string $sql): int|string
    {
        return QueryLogger::run($sql, [], fn(): int|string => parent::exec($sql));
    }
}
