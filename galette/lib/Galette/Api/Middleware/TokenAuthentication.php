<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Middleware;

use Analog\Analog;
use Galette\Api\Problem;
use Galette\Core\AuthThrottle;
use Galette\Core\Db;
use Galette\Core\History;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\Entity\ApiToken;
use Galette\Entity\OAuthClient;
use Galette\OAuth\MemberAccess;
use Galette\OAuth\ServerFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

use function Safe\preg_match;

/**
 * Authenticate API requests with a personal access token
 *
 * The token is read from the Authorization header, never from the URL: URLs
 * end up in logs and browser histories. The member it belongs to is logged in
 * for this request only, and the token is passed to actions as a request
 * attribute.
 *
 * Invalid tokens are counted per client address, so that guessing one is
 * slowed down the same way guessing a password is. A token limited to some
 * addresses is refused from any other one.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class TokenAuthentication implements MiddlewareInterface
{
    /** Request attribute holding the ApiToken */
    public const string ATTRIBUTE = 'api_token';
    /** Invalid tokens accepted from one address over the window */
    public const int MAX_FAILURES = 10;
    /** Seconds over which invalid tokens are counted */
    public const int WINDOW = 600;

    /** Methods that only read */
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * Constructor
     *
     * @param Db           $zdb         Database
     * @param Login        $login       Login, stateless in the API
     * @param Preferences  $preferences Preferences
     * @param AuthThrottle $throttle    Throttling
     * @param MemberAccess $access      Who can use applications
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly Preferences $preferences,
        private readonly AuthThrottle $throttle,
        private readonly MemberAccess $access
    ) {
    }

    /**
     * Process request
     *
     * @param ServerRequestInterface  $request Request
     * @param RequestHandlerInterface $handler Handler
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $matches = [];
        if (
            preg_match('/^Bearer\s+(\S+)$/i', $request->getHeaderLine('Authorization'), $matches) !== 1
            || !isset($matches[1])
        ) {
            return $this->unauthorized(
                'A bearer token is required. If one was sent, the web server did not pass the Authorization header on.'
            );
        }

        $token = ApiToken::findByTokenEvenExpired($this->zdb, $matches[1]);
        if ($token === null) {
            return $this->refuseUnknown();
        }
        if ($token->isExpired()) {
            //not a guess: its owner has to renew it
            return $this->unauthorized('Invalid or expired token.', 'invalid_token');
        }

        $client_address = History::findUserIPAddress($this->preferences);
        if (!$token->isAllowedFrom($client_address)) {
            //either a token that leaked, or a proxy Galette does not know of:
            //the address it sees is what is needed to tell them apart
            Analog::log(
                sprintf(
                    'API token #%d refused from address %s',
                    $token->getId(),
                    $client_address !== '' ? $client_address : 'unknown'
                ),
                Analog::WARNING
            );
            return Problem::fromStatus(403, 'Token cannot be used from this address.')
                ->toResponse(new Response());
        }

        if (!$this->login->logFromApiToken($token->getMemberId())) {
            return $this->unauthorized('Token owner cannot log in.', 'invalid_token');
        }

        $application = $token->getApplicationId();
        if ($application !== null && !ServerFactory::isAvailable()) {
            return $this->unauthorized('Applications do not exist on this instance.', 'invalid_token');
        }
        if (
            $application !== null
            && !$this->access->isAllowed(new OAuthClient($this->zdb, $application), $token->getMemberId())
        ) {
            //who can use the application may have changed since the token was given
            return $this->unauthorized('Token owner can no longer use this application.', 'invalid_token');
        }

        $scope = $this->getRequiredScope($request);
        if (!$token->hasScope($scope)) {
            return Problem::fromStatus(403, sprintf('Token lacks the "%s" scope.', $scope))
                ->toResponse(new Response())
                ->withHeader(
                    'WWW-Authenticate',
                    sprintf('Bearer realm="galette", error="insufficient_scope", scope="%s"', $scope)
                );
        }

        $token->touch();
        return $handler->handle($request->withAttribute(self::ATTRIBUTE, $token));
    }

    /**
     * Refuse an unknown token, and count it
     *
     * Only such tokens are delayed: many clients may share an address, and the
     * mistakes of one must not stop the others. Tokens are too long to be
     * guessed anyway.
     */
    private function refuseUnknown(): ResponseInterface
    {
        $address = AuthThrottle::normalizeAddress(History::findUserIPAddress($this->preferences));
        //an unknown address is still counted, all together
        $address = $address !== '' ? $address : 'unknown';

        $delay = $this->throttle->getDelayForEvent(AuthThrottle::SCOPE_API_TOKEN_IP, $address);
        if ($delay > 0) {
            return Problem::fromStatus(429, 'Too many invalid tokens, retry later.')
                ->toResponse(new Response())
                ->withHeader('Retry-After', (string)$delay);
        }

        $this->throttle->recordEvent(
            scope: AuthThrottle::SCOPE_API_TOKEN_IP,
            identifier: $address,
            attempts: self::MAX_FAILURES,
            window: self::WINDOW
        );
        return $this->unauthorized('Invalid or expired token.', 'invalid_token');
    }

    /**
     * Get the scope a request needs
     *
     * @param ServerRequestInterface $request Request
     */
    protected function getRequiredScope(ServerRequestInterface $request): string
    {
        return in_array($request->getMethod(), self::SAFE_METHODS, strict: true) ? ApiToken::SCOPE_READ : 'write';
    }

    /**
     * Build an unauthorized response
     *
     * @param string  $detail Explanation
     * @param ?string $error  Bearer error code (RFC 6750), none when no token was sent
     */
    private function unauthorized(string $detail, ?string $error = null): ResponseInterface
    {
        $challenge = 'Bearer realm="galette"';
        if ($error !== null) {
            $challenge .= sprintf(', error="%s"', $error);
        }
        return Problem::fromStatus(401, $detail)
            ->toResponse(new Response())
            ->withHeader('WWW-Authenticate', $challenge);
    }
}
