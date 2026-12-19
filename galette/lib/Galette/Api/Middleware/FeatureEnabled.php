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
use Galette\Core\SlimApp;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * Answer every API request with a 404 while the API feature flag is off
 *
 * OAuth endpoints are not part of the API: they check their own flags.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class FeatureEnabled implements MiddlewareInterface
{
    public const string FLAG = 'api';

    /**
     * Constructor
     *
     * @param FeatureFlagManager $flags Feature flags manager
     */
    public function __construct(private readonly FeatureFlagManager $flags)
    {
    }

    /**
     * Process request
     *
     * @param ServerRequestInterface  $request Request
     * @param RequestHandlerInterface $handler Handler
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!SlimApp::isOAuthPath($request->getUri()->getPath()) && !$this->flags->isEnabled(self::FLAG)) {
            return Problem::fromStatus(404)->toResponse(new Response());
        }
        return $handler->handle($request);
    }
}
