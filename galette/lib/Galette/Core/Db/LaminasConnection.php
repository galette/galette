<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db;

use Doctrine\DBAL\Connection as DbalConnection;
use Galette\Core\Db;
use Laminas\Db\Adapter\Driver\Pdo\Connection;

/**
 * Laminas connection running on the PDO instance owned by Doctrine DBAL
 *
 * Both libraries track their own transaction depth. Transactions are delegated
 * to Db so there is only one depth to follow, whichever API the caller uses:
 * plugins still calling beginTransaction() on the Laminas connection end up in
 * the very same transaction, with savepoints for nested levels, and the same
 * handling of Db::afterCommit() callbacks and cached rows.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LaminasConnection extends Connection
{
    /**
     * Constructor
     *
     * @param Db             $zdb  Database instance, handling transactions
     * @param DbalConnection $dbal DBAL connection owning the PDO instance
     */
    public function __construct(private readonly Db $zdb, private readonly DbalConnection $dbal)
    {
        $pdo = $dbal->getNativeConnection();
        if (!$pdo instanceof \PDO) {
            throw new \LogicException('DBAL connection does not run on PDO');
        }
        parent::__construct($pdo);
    }

    /**
     * Start a transaction, or a savepoint when one is already running
     */
    public function beginTransaction(): static
    {
        $this->zdb->beginTransaction();
        return $this;
    }

    /**
     * Commit current transaction, or release its savepoint when nested
     */
    public function commit(): static
    {
        $this->zdb->commit();
        return $this;
    }

    /**
     * Rollback current transaction, or to its savepoint when nested
     */
    public function rollback(): static
    {
        $this->zdb->rollback();
        return $this;
    }

    /**
     * Is a transaction actually running?
     */
    public function inTransaction(): bool
    {
        return $this->zdb->inTransaction();
    }

    /**
     * Connection is owned by DBAL, it cannot be closed from here
     */
    public function disconnect(): static
    {
        return $this;
    }
}
