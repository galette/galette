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
 * Refuse to remove a payment type that schedules use; MySQL removed them along with it
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231160 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Payment types of schedules');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        if ($this->zdb->isPostgres()) {
            return;
        }
        $this->convertTable();
        $this->removeOrphans('id_cotis', 'cotisations', 'id_cotis');
        $this->removeOrphans('id_paymenttype', 'paymenttypes', 'type_id');
        $this->dropForeignKey('payments_schedules', 'id_paymenttype');
        $this->addForeignKey('payments_schedules', static fn(TableBuilder $table) => $table
            ->reference(
                name: 'id_cotis',
                table: 'cotisations',
                column: 'id_cotis',
                on_delete: ReferentialAction::CASCADE
            )
            ->reference('id_paymenttype', 'paymenttypes', 'type_id'));
    }

    /**
     * Convert the table to InnoDB
     *
     * It was created without any engine, and former updates carry on when they fail to
     * convert it: other engines silently ignore foreign keys.
     */
    private function convertTable(): void
    {
        $table = $this->getTableName('payments_schedules');
        $engine = $this->connection->fetchOne(
            'SELECT engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        );
        if (strtolower((string)$engine) === 'innodb') {
            return;
        }
        $this->execute(sprintf(
            'ALTER TABLE %1$s ENGINE=InnoDB, CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci',
            $table
        ));
        $this->report->success(sprintf(
            //TRANS: %1$s is a table name
            _T('Table %1$s has been converted to InnoDB/utf8mb4.'),
            $table
        ));
    }

    /**
     * Remove schedules a missing foreign key left behind; they would prevent from adding it
     *
     * @param string $column     Column name
     * @param string $referenced Referenced table
     * @param string $key        Referenced column
     */
    private function removeOrphans(string $column, string $referenced, string $key): void
    {
        $table = $this->getTableName('payments_schedules');
        $removed = $this->connection->executeStatement(sprintf(
            'DELETE FROM %1$s WHERE %2$s NOT IN (SELECT %3$s FROM %4$s)',
            $table,
            $column,
            $key,
            $this->getTableName($referenced)
        ));
        if ($removed > 0) {
            $this->report->warning(sprintf(
                //TRANS: %1$s is a number of rows, %2$s a column name, %3$s a table name
                _T('%1$s orphaned rows (unknown %2$s) have been removed from %3$s.'),
                (string)$removed,
                $column,
                $table
            ));
        }
    }
}
