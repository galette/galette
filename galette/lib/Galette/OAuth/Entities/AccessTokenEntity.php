<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Entities;

use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;
use LogicException;

/**
 * Access token, as league/oauth2-server handles it
 *
 * The library makes it a JWT. Here it is an API token like any other: opaque,
 * stored hashed, and revoked at once by removing it. Its identifier is the one
 * of the stored API token.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class AccessTokenEntity implements AccessTokenEntityInterface
{
    use EntityTrait;
    use TokenEntityTrait;

    private ?string $token = null;

    /**
     * Set the key JWT are signed with: there is none
     *
     * @param CryptKeyInterface $privateKey Key
     */
    public function setPrivateKey(CryptKeyInterface $privateKey): void //phpcs:ignore SlevomatCodingStandard.Functions.UnusedParameter.UnusedParameter -- required by interface
    {
    }

    /**
     * Set the token sent to the application
     *
     * @param string $token Token
     */
    public function setToken(string $token): void
    {
        $this->token = $token;
    }

    /**
     * Get the token sent to the application
     */
    public function toString(): string
    {
        return $this->token ?? throw new LogicException('Access token has not been stored.');
    }
}
