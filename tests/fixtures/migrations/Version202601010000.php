<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Migrations;

use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Schema\TableBuilder;

/**
 * Create tables
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202601010000 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return 'Create tables';
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->createTable('migrtest_parents', static fn(TableBuilder $table) => $table
            ->id('id_parent')
            ->string('name', 50)
            ->unique(['name']));
        $this->createTable('migrtest_children', static fn(TableBuilder $table) => $table
            ->id('id_child')
            ->reference(
                name: 'id_parent',
                table: 'migrtest_parents',
                column: 'id_parent',
                on_delete: ReferentialAction::CASCADE
            )
            ->reference(
                name: 'id_other',
                table: 'migrtest_parents',
                column: 'id_parent',
                nullable: true
            )
            ->string('label', 20, default: 'a')
            ->text('old', nullable: true));

        $this->connection->insert($this->getTableName('migrtest_parents'), ['name' => 'First']);
        $this->connection->insert($this->getTableName('migrtest_children'), ['id_parent' => 1, 'label' => 'child']);
    }
}
