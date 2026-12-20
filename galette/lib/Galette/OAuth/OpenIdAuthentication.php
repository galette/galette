<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use Galette\Api\Middleware\TokenAuthentication;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Authenticates requests with a token given to sign in, that may not read the API
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class OpenIdAuthentication extends TokenAuthentication
{
    /**
     * Get the scope a request needs
     *
     * @param ServerRequestInterface $request Request
     */
    protected function getRequiredScope(ServerRequestInterface $request): string
    {
        return OpenIdProvider::SCOPE_OPENID;
    }
}
