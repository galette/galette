<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Entities;

use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\UserEntityInterface;

/**
 * Member authorizing an application, as league/oauth2-server handles it
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class UserEntity implements UserEntityInterface
{
    use EntityTrait;

    /**
     * Constructor
     *
     * @param int $id_adh Member id
     */
    public function __construct(int $id_adh)
    {
        $this->setIdentifier((string)$id_adh);
    }
}
