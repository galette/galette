<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Fixtures;

use Galette\Core\Db;
use Laminas\Db\Adapter\Driver\Pdo\Result;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\SqlInterface;
use Laminas\Db\Sql\Update;

/**
 * Test database refusing some updates
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class FailingDb extends Db
{
    public string $refused = '';

    /**
     * Execute query, refusing updates containing the refused text
     *
     * @param SqlInterface $sql SQL object
     */
    public function execute(SqlInterface $sql): ResultSet|Result
    {
        if ($sql instanceof Update && str_contains($this->sql->buildSqlString($sql), $this->refused)) {
            throw new \RuntimeException('Database unavailable');
        }
        return parent::execute($sql);
    }
}
