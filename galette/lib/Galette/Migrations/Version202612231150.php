<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Preferences;

/**
 * Ask to choose the currency of stored amounts, which cannot be guessed
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231150 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Currency');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => 'pref_currency']);
        $currency = $this->zdb->execute($select)->current();
        if ($currency !== null && (string)$currency->val_pref !== '') {
            return;
        }

        $this->report->warning(_T('The currency of the association is not set: amounts are displayed without any until it is chosen from the preferences.'));
    }
}
