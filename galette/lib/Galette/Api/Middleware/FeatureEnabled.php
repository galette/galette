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
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * Answer every API request with a 404 while the API feature flag is off
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class FeatureEnabled implements MiddlewareInterface
{
    public const string FLAG = 'api';

    /**
     * Constructor
     *
     * @param Preferences $preferences Preferences, flags may be stored in
     */
    public function __construct(private readonly Preferences $preferences)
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
        //built here: the container one is autowired without preferences, it
        //would only know flags from configuration
        if (!(new FeatureFlagManager($this->preferences))->isEnabled(self::FLAG)) {
            return Problem::fromStatus(404)->toResponse(new Response());
        }
        return $handler->handle($request);
    }
}
