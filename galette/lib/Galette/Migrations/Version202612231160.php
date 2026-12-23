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
        $this->dropForeignKey('payments_schedules', 'id_paymenttype');
        $this->addForeignKey('payments_schedules', static fn(TableBuilder $table) => $table
            ->reference('id_paymenttype', 'paymenttypes', 'type_id'));
    }
}
