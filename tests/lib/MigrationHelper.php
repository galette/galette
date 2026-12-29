<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests;

use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Migrations\Report;
use Psr\Log\NullLogger;

/**
 * Run a migration, or a part of it, on a database that is already up to date
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
trait MigrationHelper
{
    /**
     * Run a migration
     *
     * @param class-string<AbstractMigration> $migration Migration
     * @param string                          $method    Method to run, the whole migration by default
     * @param mixed                           ...$params Parameters of the method
     *
     * @return Report What the migration reported
     *
     * @phpstan-impure
     */
    protected function migrate(string $migration, string $method = 'migrate', mixed ...$params): Report
    {
        $report = new Report();
        (new \ReflectionMethod($migration, $method))->invoke(
            new $migration($this->zdb, $report, new NullLogger()),
            ...$params
        );
        return $report;
    }
}
