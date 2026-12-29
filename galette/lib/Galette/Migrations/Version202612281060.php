<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Analog\Analog;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Schema\TableBuilder;
use Galette\Entity\PaymentType;

use function Safe\json_encode;

/**
 * Fix foreign keys that differ between MySQL and PostgreSQL
 *
 * Must remain apart from the previous migrations: development databases updated by the
 * script used before migrations already have them, but not this one.
 * See CoreMigrations::LAST_SCRIPTED.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612281060 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Foreign keys');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->changeSchedulesKeys();
        $this->linkPdfModels();
    }

    /**
     * Refuse to remove a payment type that schedules use; MySQL removed them along with it
     */
    private function changeSchedulesKeys(): void
    {
        if ($this->zdb->isPostgres()) {
            return;
        }
        $this->convertTable();
        $this->removeOrphans();
        $this->replaceUnknownTypes();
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
     * Remove schedules whose contribution does not exist; they would prevent from adding the foreign key
     */
    private function removeOrphans(): void
    {
        $removed = $this->getUnknown('id_cotis', 'cotisations', 'id_cotis');
        foreach ($removed as $schedule) {
            $this->connection->delete(
                $this->getTableName('payments_schedules'),
                ['id_schedule' => $schedule['id_schedule']]
            );
            Analog::log(
                'Scheduled payment removed, its contribution does not exist: ' . json_encode($schedule),
                Analog::WARNING
            );
        }
        if ($removed !== []) {
            $this->report->warning(sprintf(
                //TRANS: %1$s is a number of rows, %2$s a column name, %3$s a table name
                _T('%1$s orphaned rows (unknown %2$s) have been removed from %3$s.'),
                (string)count($removed),
                'id_cotis',
                $this->getTableName('payments_schedules')
            ));
        }
    }

    /**
     * Give another payment type to schedules whose one does not exist: their contribution is still there
     */
    private function replaceUnknownTypes(): void
    {
        $changed = $this->getUnknown('id_paymenttype', 'paymenttypes', 'type_id');
        foreach ($changed as $schedule) {
            $this->connection->update(
                $this->getTableName('payments_schedules'),
                ['id_paymenttype' => PaymentType::OTHER],
                ['id_schedule' => $schedule['id_schedule']]
            );
            Analog::log(
                'Payment type of a scheduled payment does not exist, replaced with "Other": ' . json_encode($schedule),
                Analog::WARNING
            );
        }
        if ($changed !== []) {
            $this->report->warning(sprintf(
                //TRANS: %1$s is a number of scheduled payments
                _T('%1$s scheduled payments had an unknown payment type, it has been replaced with "Other".'),
                (string)count($changed)
            ));
        }
    }

    /**
     * Get schedules that reference something that does not exist
     *
     * @param string $column     Column name
     * @param string $referenced Referenced table
     * @param string $key        Referenced column
     *
     * @return list<array<string, mixed>>
     */
    private function getUnknown(string $column, string $referenced, string $key): array
    {
        return $this->connection->fetchAllAssociative(sprintf(
            'SELECT id_schedule, id_cotis, id_paymenttype, scheduled_date, amount, paid FROM %1$s'
            . ' WHERE %2$s NOT IN (SELECT %3$s FROM %4$s) ORDER BY id_schedule',
            $this->getTableName('payments_schedules'),
            $column,
            $key,
            $this->getTableName($referenced)
        ));
    }

    /**
     * Link PDF models to their parent one
     *
     * MySQL silently ignored the foreign key up to version 9, because it was declared along with its column.
     */
    private function linkPdfModels(): void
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
