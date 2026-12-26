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
 * Tell mailings anyone allowed to see the public page can read; existing ones stay private
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231130 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Public mailings');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->addColumn('mailing_history', static fn(TableBuilder $table) => $table
            ->boolean('mailing_public', default: false));
    }
}
