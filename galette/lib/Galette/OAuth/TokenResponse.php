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
    /** Never found in an identifier nor in what is encrypted, both hexadecimal */
    private const string SEPARATOR = '.';

    /**
     * Encrypt the refresh token, the only thing the library encrypts here
     *
     * Its identifier comes first: the access can still be revoked with it once
     * the encryption key has been replaced.
     *
     * @param string $unencryptedData Content of the refresh token
     */
    protected function encrypt(string $unencryptedData): string
    {
        return $this->refreshToken->getIdentifier() . self::SEPARATOR . parent::encrypt($unencryptedData);
    }

    /**
     * Split a refresh token
     *
     * @param string $token Refresh token, as applications get it
     *
     * @return array{string, string} Identifier, empty in the first tokens given, and what is encrypted
     */
    public static function splitRefreshToken(#[SensitiveParameter] string $token): array
    {
        $parts = explode(self::SEPARATOR, $token, 2);
        return count($parts) === 2 ? $parts : ['', $token];
    }

    /**
     * Constructor
     *
     * @param IdTokenBuilder $id_token Identity tokens
     * @param GrantContext   $context  Context of the token request
     */
    public function __construct(private readonly IdTokenBuilder $id_token, private readonly GrantContext $context)
    {
    }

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
        $scopes = array_map(
            static fn(ScopeEntityInterface $scope): string => $scope->getIdentifier(),
            $accessToken->getScopes()
        );
        //scopes may not be the ones the application asked for
        $params = ['scope' => implode(' ', $scopes)];
        //refreshing does not sign the member in again
        if ($this->context->from_code && in_array(OpenIdProvider::SCOPE_OPENID, $scopes, strict: true)) {
            $params['id_token'] = $this->id_token->build($accessToken, $this->context);
        }
        return $params;
    }
}
