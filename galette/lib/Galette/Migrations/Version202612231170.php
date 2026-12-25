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
 * Link PDF models to their parent one
 *
 * MySQL silently ignored the foreign key up to version 9, because it was declared along with its column.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231170 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Parents of PDF models');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        //without the foreign key, the parent may have been removed;
        //MySQL reads the table it updates only through a derived one, that DISTINCT keeps apart
        $this->execute(sprintf(
            'UPDATE %1$s SET model_parent = NULL WHERE model_parent IS NOT NULL'
            . ' AND model_parent NOT IN (SELECT model_id FROM (SELECT DISTINCT model_id FROM %1$s) known)',
            $this->getTableName('pdfmodels')
        ));
        $this->addForeignKey('pdfmodels', static fn(TableBuilder $table) => $table
            ->reference(
                name: 'model_parent',
                table: 'pdfmodels',
                column: 'model_id',
                nullable: true
            ));
    }
}
