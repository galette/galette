<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Schema\TableBuilder;

/**
 * Attach members to several parents
 *
 * The parent a member was attached to becomes the first of its parents.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612291000 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Parents of members');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->createTable('members_parents', static fn(TableBuilder $table) => $table
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->reference(
                name: 'id_parent',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->boolean('can_edit', default: true)
            ->datetime('creation_date')
            ->primary('id_adh', 'id_parent')
            ->index(['id_parent'], pgsql: 'galette_members_parents_id_parent_idx'));

        if ($this->columnExists('adherents', 'parent_id')) {
            //links that are already there are kept: the migration may have been interrupted
            $this->execute(sprintf(
                'INSERT INTO %1$s (id_adh, id_parent, can_edit, creation_date)'
                . ' SELECT a.id_adh, a.parent_id, %3$s, CURRENT_TIMESTAMP FROM %2$s a'
                . ' WHERE a.parent_id IS NOT NULL AND a.parent_id <> a.id_adh'
                . ' AND NOT EXISTS (SELECT 1 FROM %1$s known WHERE known.id_adh = a.id_adh AND known.id_parent = a.parent_id)',
                $this->getTableName('members_parents'),
                $this->getTableName('adherents'),
                $this->platform->convertBooleans(item: true)
            ));
        }
        $this->dropColumn('adherents', 'parent_id');
    }
}
