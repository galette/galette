<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;
use SensitiveParameter;

/**
 * Tokens sent to an application
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class TokenResponse extends BearerTokenResponse
{
    /**
     * Get what is sent along with the tokens
     *
     * @param AccessTokenEntityInterface $accessToken Access token
     *
     * @return array<string, string>
     */
    protected function getExtraParams(
        #[SensitiveParameter]
        AccessTokenEntityInterface $accessToken
    ): array {
        return [
            //they may not be the ones the application asked for
            'scope' => implode(' ', array_map(
                static fn(ScopeEntityInterface $scope): string => $scope->getIdentifier(),
                $accessToken->getScopes()
            ))
        ];
    }
}
