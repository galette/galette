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
 * Change tables; may be interrupted once all is done, but before it is recorded
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202601020000 extends AbstractMigration
{
    public static bool $fail = false;

    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return 'Change tables';
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->addColumn('migrtest_children', static fn(TableBuilder $table) => $table
            ->datetime('since', nullable: true)
            ->boolean('active', default: true)
            ->unsigned('id_third', nullable: true));
        $this->changeColumn('migrtest_children', static fn(TableBuilder $table) => $table
            ->string(name: 'label', length: 100, nullable: true, default: 'b'));
        $this->dropColumn('migrtest_children', 'old');
        $this->addIndex('migrtest_children', static fn(TableBuilder $table) => $table
            ->string('label', 100)
            ->boolean('active')
            ->index(['active'], 'galette_migrtest_children_active', 'galette_migrtest_children_active')
            ->unique(['label']));
        $this->dropForeignKey('migrtest_children', 'id_parent');
        $this->addForeignKey('migrtest_children', static fn(TableBuilder $table) => $table
            ->reference('id_parent', 'migrtest_parents', 'id_parent')
            ->reference(
                name: 'id_third',
                table: 'migrtest_parents',
                column: 'id_parent',
                on_delete: ReferentialAction::SET_NULL,
                nullable: true
            ));

        if (self::$fail) {
            throw new \RuntimeException('Interrupted');
        }
        $this->report->warning('Something to check');
    }
}
