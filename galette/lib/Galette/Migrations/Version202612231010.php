<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Updater\StoredPictures;

/**
 * Drop pictures from the database, they are stored on disk only
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231010 extends AbstractMigration
{
    /** Id the custom logo was stored under in the pictures table */
    private const int LOGO_ID = 0;
    /** Id the custom print logo was stored under in the pictures table */
    private const int PRINT_LOGO_ID = 999999;

    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Pictures storage');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        //write those missing on disk first; on failure, the table is kept and the update can be run again
        $restored = (new StoredPictures($this->zdb, $this->report))->restore(
            table: 'pictures',
            pk: 'id_adh',
            store_path: GALETTE_PHOTOS_PATH,
            filename: static fn(int|string $id): string => match ((int)$id) {
                self::LOGO_ID => 'custom_logo',
                self::PRINT_LOGO_ID => 'custom_print_logo',
                default => (string)$id
            }
        );
        if (!$restored) {
            throw new \RuntimeException('Some pictures cannot be written');
        }
        $this->dropTable('pictures');
    }
}
