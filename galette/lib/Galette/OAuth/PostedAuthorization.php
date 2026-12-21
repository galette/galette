<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use Galette\Core\SlimApp;

/**
 * Authorization requests applications send with a form, as OpenID Connect allows
 *
 * The browser is told to send the same request as a link would. It has to be
 * before any session is started: cookies of the member do not come along with a
 * form of another site, and a new session would replace the one they have.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class PostedAuthorization
{
    private const string PATH = '/oauth/authorize';

    /**
     * Get the address to send the browser to
     *
     * @param array<string, mixed>     $server Server variables
     * @param array<int|string, mixed> $post   Posted values
     *
     * @return ?string null when this is not such a request: the answer of the
     *                 member is posted there as well, without any of its parameters
     */
    public static function getLocation(array $server, array $post): ?string
    {
        if (($server['REQUEST_METHOD'] ?? null) !== 'POST' || !isset($post['client_id'])) {
            return null;
        }
        $path = explode('?', (string)($server['REQUEST_URI'] ?? ''), 2)[0];
        if (!SlimApp::isOAuthPath($path, [self::PATH])) {
            return null;
        }
        return SlimApp::detectBasePath() . self::PATH . '?' . http_build_query(array_filter($post, is_string(...)));
    }
}
