<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Logging;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement as StatementInterface;
use Doctrine\DBAL\ParameterType;

/**
 * Prepared statement logged when executed
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class Statement extends AbstractStatementMiddleware
{
    /** @var array<int|string, mixed> */
    private array $params = [];

    /**
     * Constructor
     *
     * @param StatementInterface $statement Statement to wrap
     * @param string             $sql       Prepared query
     */
    public function __construct(StatementInterface $statement, private readonly string $sql)
    {
        parent::__construct($statement);
    }

    /**
     * Bind a value, kept to hide it from logged errors
     *
     * @param int|string    $param Parameter
     * @param mixed         $value Value
     * @param ParameterType $type  Type
     */
    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $this->params[$param] = $value;
        parent::bindValue($param, $value, $type);
    }

    /**
     * Execute the statement
     */
    public function execute(): Result
    {
        return QueryLogger::run($this->sql, $this->params, fn(): Result => parent::execute());
    }
}
