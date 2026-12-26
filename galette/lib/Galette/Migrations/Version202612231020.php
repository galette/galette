<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Galette\Core\Db\Migrations\AbstractMigration;

/**
 * Follow a sentence of the adhesion form renamed in 1.3.0: models stored before are no longer translated
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231020 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('PDF models');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . $this->getTableName('pdfmodels') . ' SET model_body = REPLACE(model_body, ?, ?)',
            [
                'in order to complete your subscription.")',
                'in order to complete your membership.")'
            ]
        );
    }
}
