<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Logging;

use Doctrine\DBAL\Driver as DriverInterface;
use Doctrine\DBAL\Driver\Middleware as MiddlewareInterface;

/**
 * Logs and profiles queries run with DBAL, as Db::execute() does for Laminas ones
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class Middleware implements MiddlewareInterface
{
    /**
     * Wrap the driver
     *
     * @param DriverInterface $driver Driver to wrap
     */
    public function wrap(DriverInterface $driver): DriverInterface
    {
        return new Driver($driver);
    }
}
