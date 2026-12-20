<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Middleware;

use Galette\Api\Problem;
use Galette\Core\FeatureFlagManager;
use Galette\Core\Preferences;
use Galette\Core\SlimApp;
use Galette\OAuth\OpenIdProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * Answer every API request with a 404 while the API feature flag is off, and
 * with a 403 while the API is disabled in the preferences
 *
 * Not with a 401: applications would forget an access that will work again.
 *
 * OAuth endpoints are not part of the API: signing in on other sites has its
 * own flag and setting, and what is shared checks them on its own.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class FeatureEnabled implements MiddlewareInterface
{
    public const string FLAG = 'api';

    /**
     * Constructor
     *
     * @param FeatureFlagManager $flags       Feature flags manager
     * @param Preferences        $preferences Preferences
     */
    public function __construct(
        private readonly FeatureFlagManager $flags,
        private readonly Preferences $preferences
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
        if (SlimApp::isOAuthPath($path, SlimApp::OPENID_PATHS)) {
            return match (true) {
                !$this->flags->isEnabled(OpenIdProvider::FLAG) => Problem::fromStatus(404)->toResponse(new Response()),
                !$this->preferences->pref_openid_enabled => Problem::fromStatus(403, 'Signing in on other sites is disabled on this instance.')->toResponse(new Response()),
                default => $handler->handle($request)
            };
        }
        if (SlimApp::isOAuthPath($path)) {
            //shared by several features, they check them on their own
            return $handler->handle($request);
        }
        if (!$this->flags->isEnabled(self::FLAG)) {
            return Problem::fromStatus(404)->toResponse(new Response());
        }
        if (!$this->preferences->pref_api_enabled) {
            return Problem::disabled()->toResponse(new Response());
        }
        return $handler->handle($request);
    }
}
