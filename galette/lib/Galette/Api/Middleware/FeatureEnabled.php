<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Middleware;

use Galette\Api\Problem;
use Galette\Core\Preferences;
use Galette\Core\SlimApp;
use Galette\OAuth\OpenIdProvider;
use Galette\OAuth\ServerFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * Answer every API request with a 403 while the API is disabled in the preferences
 *
 * Not with a 401: applications would forget an access that will work again.
 *
 * OAuth endpoints are not part of the API: signing in on other sites has its
 * own setting, and what is shared checks them on its own.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class FeatureEnabled implements MiddlewareInterface
{
    /**
     * Constructor
     *
     * @param Preferences    $preferences Preferences
     * @param OpenIdProvider $provider    OpenID Connect provider
     */
    public function __construct(
        private readonly Preferences $preferences,
        private readonly OpenIdProvider $provider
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
        $path = $request->getUri()->getPath();
        if (SlimApp::isOAuthPath($path) && !ServerFactory::isAvailable()) {
            //not declared: not found
            return $handler->handle($request);
        }
        if (SlimApp::isOAuthPath($path, SlimApp::OPENID_PATHS)) {
            return $this->provider->isEnabled()
                ? $handler->handle($request)
                : Problem::fromStatus(403, 'Signing in on other sites is disabled on this instance.')->toResponse(new Response());
        }
        if (SlimApp::isOAuthPath($path)) {
            //shared by several features, they check them on their own
            return $handler->handle($request);
        }
        if (!$this->preferences->pref_api_enabled) {
            return Problem::disabled()->toResponse(new Response());
        }
        return $handler->handle($request);
    }
}
