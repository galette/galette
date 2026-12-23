<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Schema\TableBuilder;

/**
 * Make room for the names of forms plugins declare, which are longer
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231080 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Dynamic fields of plugins');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $describe = static fn(TableBuilder $table) => $table->string('field_form', 50);
        $this->changeColumn('field_types', $describe);
        $this->changeColumn('dynamic_fields', $describe);
    }
}
