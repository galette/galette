<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use League\OAuth2\Server\CryptKeyInterface;

/**
 * Stands for the key league/oauth2-server signs JWT access tokens with
 *
 * Galette access tokens are opaque, see Entities\AccessTokenEntity: nothing is
 * signed, and no key has to be generated nor kept on the instance.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class NoPrivateKey implements CryptKeyInterface
{
    /**
     * Retrieve key path
     */
    public function getKeyPath(): string
    {
        return '';
    }

    /**
     * Retrieve key pass phrase
     */
    public function getPassPhrase(): ?string
    {
        return null;
    }

    /**
     * Get key contents
     */
    public function getKeyContents(): string
    {
        return '';
    }
}
