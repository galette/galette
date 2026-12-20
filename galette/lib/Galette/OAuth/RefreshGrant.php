<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use League\OAuth2\Server\Grant\RefreshTokenGrant;

/**
 * Refresh token grant, for tokens that begin with their identifier
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class RefreshGrant extends RefreshTokenGrant
{
    /**
     * Decrypt a refresh token
     *
     * @param string $encryptedData Refresh token, as applications get it
     */
    protected function decrypt(string $encryptedData): string
    {
        return parent::decrypt(TokenResponse::splitRefreshToken($encryptedData)[1]);
    }
}
