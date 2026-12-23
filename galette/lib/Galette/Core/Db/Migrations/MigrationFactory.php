<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Migrations;

use Doctrine\Migrations\AbstractMigration as DoctrineMigration;
use Doctrine\Migrations\Version\MigrationFactory as DoctrineFactory;
use Galette\Core\Db;
use Psr\Log\LoggerInterface;

/**
 * Create migrations, with what they need from Galette
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MigrationFactory implements DoctrineFactory
{
    /**
     * Constructor
     *
     * @param Db              $zdb    Database instance
     * @param Report          $report Report migrations write to
     * @param LoggerInterface $logger Logger
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Report $report,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Create a migration
     *
     * @param string $migrationClassName Class name
     */
    public function createVersion(string $migrationClassName): DoctrineMigration
    {
        if (!is_subclass_of($migrationClassName, AbstractMigration::class)) {
            throw new \LogicException(sprintf('%1$s must extend %2$s', $migrationClassName, AbstractMigration::class));
        }
        return new $migrationClassName($this->zdb, $this->report, $this->logger);
    }
}
