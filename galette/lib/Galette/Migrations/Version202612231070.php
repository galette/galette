<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Schema\TableBuilder;

/**
 * Store the address members have proved to own, and codes sent to check them
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231070 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Verified email addresses');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->addColumn('adherents', static fn(TableBuilder $table) => $table
            ->string('email_verified', 255, nullable: true)
            ->datetime('date_email_verified', nullable: true));
        $this->createTable('email_checks', static fn(TableBuilder $table) => $table
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->string('email', 255)
            ->string('code', 255)
            ->small('attempts', default: 0)
            ->datetime('creation_date')
            ->primary('id_adh'));
    }
}
