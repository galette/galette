<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\SecretBox;
use Galette\Core\StoredSecrets;

/**
 * Encrypt the secrets stored in clear until now, such as the SMTP password
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231110 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Secrets encryption');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $encrypted = (new StoredSecrets($this->zdb))->encrypt();
        if ($encrypted === null) {
            $this->report->warning(
                sprintf(
                    //TRANS: %1$s is a file path, %2$s a command
                    _T('Secrets such as the SMTP password are still stored in clear: encryption key %1$s cannot be created. Make its directory writable, then run %2$s.'),
                    GALETTE_CONFIG_PATH . SecretBox::KEY_FILE,
                    'bin/console secrets:encrypt'
                )
            );
            return;
        }

        if (array_sum($encrypted) > 0) {
            $this->report->success(_T('Stored secrets have been encrypted.'));
        }
    }
}
