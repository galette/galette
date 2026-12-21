<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use DateInterval;
use Defuse\Crypto\Crypto;
use Defuse\Crypto\Encoding;
use Defuse\Crypto\Exception\WrongKeyOrModifiedCiphertextException;
use Defuse\Crypto\Key;
use Galette\Core\Db;
use Galette\Core\PhpExtensions;
use Galette\Core\Preferences;
use Galette\Core\SecretBox;
use Galette\Entity\ApiToken;
use Galette\OAuth\Repositories\AccessTokenRepository;
use Galette\OAuth\Repositories\AuthCodeRepository;
use Galette\OAuth\Repositories\ClientRepository;
use Galette\OAuth\Repositories\RefreshTokenRepository;
use Galette\OAuth\Repositories\ScopeRepository;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Safe\Exceptions\JsonException;

use function Safe\json_decode;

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
    /** Keys are signed, and codes encrypted, with it: applications do not exist without it */
    public const string EXTENSION = 'openssl';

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
     * @param Db                 $zdb         Database instance
     * @param Preferences        $preferences Preferences
     * @param OpenIdProvider     $provider    OpenID Connect provider
     * @param IdTokenBuilder     $id_token    Identity tokens
     * @param MemberAccess       $access      Who can use applications
     */
    public function __construct(
        private Db $zdb,
        private Preferences $preferences,
        private OpenIdProvider $provider,
        private IdTokenBuilder $id_token,
        private MemberAccess $access
    ) {
    }

    /**
     * Can applications exist here?
     *
     * Without the PHP extension they need, neither applications nor signing in
     * on other sites are offered anywhere.
     */
    public static function isAvailable(): bool
    {
        return PhpExtensions::isLoaded(self::EXTENSION);
    }

    /**
     * Get the scopes applications may be given: reading the API and signing in
     * are enabled apart from each other
     *
     * @return list<string>
     */
    public function getScopes(): array
    {
        return [
            ...OpenIdProvider::SCOPES,
            ApiToken::SCOPE_READ
        ];
    }

    /**
     * Can applications get or renew an access?
     *
     * The API and signing in are enabled apart from each other in the settings.
     * An access that is still good for one of them is given with all its scopes,
     * the other one refuses it on its own: applications would otherwise lose
     * them for good when renewing it. There is no identity token without signing
     * in, though.
     *
     * @param ?list<string> $scopes Scopes of the access, null for any one
     */
    public function canIssue(?array $scopes = null): bool
    {
        if (!self::isAvailable()) {
            return false;
        }
        $sign_in = $this->provider->isEnabled();
        if ($scopes !== null && !$sign_in && in_array(OpenIdProvider::SCOPE_OPENID, $scopes, strict: true)) {
            return false;
        }
        $usable = [
            ...($sign_in ? OpenIdProvider::SCOPES : []),
            ...($this->preferences->pref_api_enabled ? [ApiToken::SCOPE_READ] : [])
        ];
        $enabled = $this->getScopes();
        return array_intersect($scopes ?? $enabled, $enabled, $usable) !== [];
    }

    /**
     * Error for applications whose access is disabled in the settings
     *
     * 403 as the API does, rather than 400: they would take the latter for a
     * refresh token that is no longer good, and forget it.
     */
    public static function disabled(): OAuthServerException
    {
        return new OAuthServerException(
            message: 'This access is disabled on this instance for now.',
            code: 14,
            errorType: 'unauthorized_client',
            httpStatusCode: 403
        );
    }

    /**
     * Build the server
     *
     * @param GrantContext $context Context of the request
     *
     * @throws RuntimeException When there is no key to encrypt codes with
     */
    public function create(GrantContext $context = new GrantContext()): AuthorizationServer
    {
        $server = new AuthorizationServer(
            clientRepository: new ClientRepository($this->zdb),
            accessTokenRepository: new AccessTokenRepository($this->zdb),
            scopeRepository: new ScopeRepository($this->getScopes(), $this->access, $this->canIssue(...)),
            privateKey: new NoPrivateKey(),
            encryptionKey: $this->getKey(),
            responseType: new TokenResponse($this->id_token, $context)
        );

        $refresh_tokens = new RefreshTokenRepository($this->zdb, $context);
        $code_grant = new CodeGrant(
            authCodeRepository: new AuthCodeRepository($this->zdb, $context),
            refreshTokenRepository: $refresh_tokens,
            authCodeTTL: new DateInterval(self::CODE_TTL)
        );
        $refresh_grant = new RefreshGrant($refresh_tokens);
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
     * @param ServerRequestInterface $request      Authorization request
     * @param string                 $redirect_uri Redirect URI, that has been checked
     *
     * @throws OAuthServerException
     */
    public static function checkCodeChallengeMethod(ServerRequestInterface $request, string $redirect_uri): void
    {
        $params = $request->getQueryParams();
        if (isset($params['code_challenge']) && ($params['code_challenge_method'] ?? null) !== 'S256') {
            //the library only adds where to send it to other errors
            $error = OAuthServerException::invalidRequest('code_challenge_method');
            throw new OAuthServerException(
                message: $error->getMessage(),
                code: $error->getCode(),
                errorType: $error->getErrorType(),
                httpStatusCode: $error->getHttpStatusCode(),
                hint: 'Code challenge method must be `S256`',
                redirectUri: $redirect_uri
            );
        }
    }

    /**
     * Get the identifier of a refresh token, as it is stored
     *
     * @param string $token     Refresh token, as applications get it
     * @param string $client_id Identifier of the application presenting it
     *
     * @return ?string null when it is not a refresh token of this application
     */
    public function getRefreshTokenId(string $token, string $client_id): ?string
    {
        [$id, $encrypted] = TokenResponse::splitRefreshToken($token);
        try {
            $data = json_decode(Crypto::decrypt($encrypted, $this->getKey()), associative: true);
        } catch (WrongKeyOrModifiedCiphertextException | JsonException) {
            // no log: anything may be presented
            // the key may also have been replaced since: only trust what is stored
            $refresh_tokens = new RefreshTokenRepository($this->zdb, new GrantContext());
            return $refresh_tokens->belongsTo($id, $client_id) ? $id : null;
        }
        return is_array($data)
            && ($data['client_id'] ?? null) === $client_id
            && is_string($data['refresh_token_id'] ?? null)
                ? $data['refresh_token_id']
                : null;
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
