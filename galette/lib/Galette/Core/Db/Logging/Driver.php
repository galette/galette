<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Logging;

use Doctrine\DBAL\Driver\Connection as ConnectionInterface;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use SensitiveParameter;

/**
 * Driver opening logged connections
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class Driver extends AbstractDriverMiddleware
{
    /**
     * Open a connection
     *
     * @param array<string, mixed> $params Connection parameters
     */
    public function connect(#[SensitiveParameter] array $params): ConnectionInterface
    {
        return new Connection(parent::connect($params));
    }
}
