<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Actions;

use Galette\Api\Actions\AbstractAction;
use Galette\Core\AuthThrottle;
use Galette\Core\Db;
use Galette\Core\History;
use Galette\Core\Preferences;
use Galette\OAuth\ServerFactory;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * Base action of the OAuth 2 endpoints applications call
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
abstract class AbstractOAuthAction extends AbstractAction
{
    /** Failed authentications of applications accepted from one address over the window */
    public const int MAX_FAILURES = 10;
    /** Seconds over which failures are counted */
    public const int WINDOW = 600;

    /**
     * Constructor
     *
     * @param Db            $zdb         Database
     * @param ServerFactory $factory     Authorization server factory
     * @param Preferences   $preferences Preferences
     * @param AuthThrottle  $throttle    Throttling
     */
    public function __construct(
        protected readonly Db $zdb,
        protected readonly ServerFactory $factory,
        private readonly Preferences $preferences,
        private readonly AuthThrottle $throttle
    ) {
    }

    /**
     * Tell the application what is wrong, and count it if it did not prove who it is
     *
     * Only such requests are delayed: many applications may share an address,
     * and one that has been removed must not stop the others. Secrets are too
     * long to be guessed anyway.
     *
     * @param OAuthServerException $error    Error
     * @param Response             $response Response
     */
    protected function refuse(OAuthServerException $error, Response $response): Response
    {
        if ($error->getErrorType() === 'invalid_client') {
            $delay = $this->throttle->getDelayForEvent(AuthThrottle::SCOPE_OAUTH_CLIENT_IP, $this->getAddress());
            if ($delay > 0) {
                return $this->problem($response, 429, 'Too many failed authentications, retry later.')
                    ->withHeader('Retry-After', (string)$delay);
            }
            $this->throttle->recordEvent(
                scope: AuthThrottle::SCOPE_OAUTH_CLIENT_IP,
                identifier: $this->getAddress(),
                attempts: self::MAX_FAILURES,
                window: self::WINDOW
            );
        }
        return $error->generateHttpResponse($response)->withHeader('Content-Type', self::CONTENT_TYPE);
    }

    /**
     * Address failures are counted for
     */
    private function getAddress(): string
    {
        $address = AuthThrottle::normalizeAddress(History::findUserIPAddress($this->preferences));
        //an unknown address is still counted, all together
        return $address !== '' ? $address : 'unknown';
    }
}
