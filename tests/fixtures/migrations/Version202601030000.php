<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Migrations;

use Galette\Core\Db\Migrations\AbstractMigration;

/**
 * Drop a table
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202601030000 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return 'Drop a table';
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->dropTable('migrtest_dropped');
    }
}
