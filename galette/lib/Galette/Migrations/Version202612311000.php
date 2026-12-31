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
 * Let parents invite another parent
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612311000 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Invitations between parents of members');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->createTable('members_parents_invitations', static fn(TableBuilder $table) => $table
            ->id('id_invitation')
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            //as it was entered; the member who has it, if any, is the only one who can answer
            ->string('email', 255)
            ->reference(
                name: 'id_parent',
                table: 'adherents',
                column: 'id_adh',
                //kept, as when nobody has the address: whoever invited is not told a member had it
                on_delete: ReferentialAction::SET_NULL,
                nullable: true
            )
            ->reference(
                name: 'id_inviter',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->boolean('can_edit', default: true)
            ->datetime('creation_date')
            //kept until it expires, hidden: whoever said no is not asked again
            ->datetime('refusal_date', nullable: true)
            ->unique(
                ['id_adh', 'email'],
                mysql: 'galette_members_parents_invitations_email',
                pgsql: 'galette_members_parents_invitations_email_idx'
            )
            ->index(['id_parent'], pgsql: 'galette_members_parents_invitations_id_parent_idx')
            ->index(['id_inviter'], pgsql: 'galette_members_parents_invitations_id_inviter_idx'));
    }
}
