<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Migrations\Single;

use Closure;
use Galette\Core\Db;
use Galette\Core\Db\Migrations\AbstractMigration;

/**
 * Do what a test asks for
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202601010000 extends AbstractMigration
{
    /** @var ?Closure(Db): void */
    public static ?Closure $change = null;

    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return 'Single change';
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        if (self::$change instanceof Closure) {
            (self::$change)($this->zdb);
        }
    }
}
