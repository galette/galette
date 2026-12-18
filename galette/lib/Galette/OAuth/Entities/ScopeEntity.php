<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Entities;

use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

/**
 * Scope, as league/oauth2-server handles it
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class ScopeEntity implements ScopeEntityInterface
{
    use EntityTrait;

    /**
     * Constructor
     *
     * @param non-empty-string $identifier Scope
     */
    public function __construct(string $identifier)
    {
        $this->setIdentifier($identifier);
    }

    /**
     * Get the value stored in codes and refresh tokens
     */
    public function jsonSerialize(): string
    {
        return $this->getIdentifier();
    }
}
