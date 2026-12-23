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
 * Remove feature flags; the former migration still needed them
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231105 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Feature flags');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $delete = $this->zdb->delete(Preferences::TABLE);
        $delete->where(['nom_pref' => 'pref_feature_flags']);
        $this->zdb->execute($delete);
    }
}
