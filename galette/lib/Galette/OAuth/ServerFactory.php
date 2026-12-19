<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use DateInterval;
use Defuse\Crypto\Encoding;
use Defuse\Crypto\Key;
use Galette\Core\Db;
use Galette\Core\FeatureFlagManager;
use Galette\Core\SecretBox;
use Galette\OAuth\Repositories\AccessTokenRepository;
use Galette\OAuth\Repositories\AuthCodeRepository;
use Galette\OAuth\Repositories\ClientRepository;
use Galette\OAuth\Repositories\RefreshTokenRepository;
use Galette\OAuth\Repositories\ScopeRepository;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

/**
 * Builds the OAuth 2 authorization server
 *
 * Only the authorization code grant, and refreshing what it gave: members sign
 * in on Galette itself, applications never see their password.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class ServerFactory
{
    public const string FLAG = 'api-oauth2';

    /** Time an application has to exchange a code */
    public const string CODE_TTL = 'PT5M';
    public const string ACCESS_TOKEN_TTL = 'PT1H';
    /** Counted from the last refresh: an application used now and then stays connected */
    public const string REFRESH_TOKEN_TTL = 'P90D';

    /** What the key of codes and refresh tokens is derived for */
    private const string KEY_PURPOSE = 'oauth';

    /**
     * Constructor
     *
     * @param Db                 $zdb   Database instance
     * @param FeatureFlagManager $flags Feature flags manager
     */
    public function __construct(private Db $zdb, private FeatureFlagManager $flags)
    {
    }

    /**
     * Can applications ask for an access?
     */
    public function isEnabled(): bool
    {
        return $this->flags->isEnabled(self::FLAG);
    }

    /**
     * Build the server
     *
     * @param GrantContext $context Context of the token request
     *
     * @throws RuntimeException When there is no key to encrypt codes with
     */
    public function create(GrantContext $context = new GrantContext()): AuthorizationServer
    {
        $server = new AuthorizationServer(
            clientRepository: new ClientRepository($this->zdb),
            accessTokenRepository: new AccessTokenRepository($this->zdb),
            scopeRepository: new ScopeRepository(),
            privateKey: new NoPrivateKey(),
            encryptionKey: $this->getKey(),
            responseType: new TokenResponse()
        );

        $refresh_tokens = new RefreshTokenRepository($this->zdb, $context);
        $code_grant = new AuthCodeGrant(
            authCodeRepository: new AuthCodeRepository($this->zdb, $context),
            refreshTokenRepository: $refresh_tokens,
            authCodeTTL: new DateInterval(self::CODE_TTL)
        );
        $refresh_grant = new RefreshTokenGrant($refresh_tokens);
        foreach ([$code_grant, $refresh_grant] as $grant) {
            $grant->setRefreshTokenTTL(new DateInterval(self::REFRESH_TOKEN_TTL));
            $server->enableGrantType($grant, new DateInterval(self::ACCESS_TOKEN_TTL));
        }
        return $server;
    }

    /**
     * Refuse the "plain" PKCE method, that protects from nothing once the
     * authorization request has been seen; the library accepts it, and takes it
     * as the default one
     *
     * @param ServerRequestInterface $request Authorization request
     *
     * @throws OAuthServerException
     */
    public static function checkCodeChallengeMethod(ServerRequestInterface $request): void
    {
        $params = $request->getQueryParams();
        if (isset($params['code_challenge']) && ($params['code_challenge_method'] ?? null) !== 'S256') {
            throw OAuthServerException::invalidRequest(
                'code_challenge_method',
                'Code challenge method must be `S256`'
            );
        }
    }

    /**
     * Key codes and refresh tokens are encrypted with
     *
     * Derived from the one of the configuration directory: nothing else to
     * generate nor to back up.
     */
    private function getKey(): Key
    {
        $bytes = SecretBox::fromConfig()->deriveKey(self::KEY_PURPOSE);
        if ($bytes === null) {
            throw new RuntimeException('Encryption key is not available.');
        }
        return Key::loadFromAsciiSafeString(
            Encoding::saveBytesToChecksummedAsciiSafeString(Key::KEY_CURRENT_VERSION, $bytes)
        );
    }
}
