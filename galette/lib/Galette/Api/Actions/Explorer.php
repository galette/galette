<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions;

use Galette\Controllers\Attributes\Route;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteContext;

use function Safe\json_encode;

/**
 * Explore the API from a browser
 *
 * A Scalar page reading the OpenAPI description, to browse the endpoints
 * and call them with a token.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Explorer extends AbstractAction
{
    /** Scalar bundle, copied from node_modules at build time */
    public const string SCRIPT = '/assets/js/scalar/standalone.js';

    /**
     * Scalar configuration: everything stays on the instance
     *
     * No request proxy, no telemetry, no AI agent nor MCP, which would send
     * the description or the requests to third party services; no button to
     * the hosted client either, whose site loads trackers.
     */
    private const array CONFIGURATION = [
        'telemetry' => false,
        'agent' => ['disabled' => true],
        'mcp' => ['disabled' => true],
        'showDeveloperTools' => 'never',
        'hideClientButton' => true,
        'persistAuth' => false,
    ];

    /**
     * Get the explorer page
     *
     * The page is public, as the description is; calls need a token.
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'api.explorer', pattern: '/explorer', methods: ['GET'], requiresAuth: false)]
    public function __invoke(Request $request, Response $response): Response
    {
        $script = RouteContext::fromRequest($request)->getBasePath() . self::SCRIPT;

        $response->getBody()->write(sprintf(
            <<<'HTML'
                <!DOCTYPE html>
                <html lang="en">
                <head>
                    <meta charset="utf-8">
                    <meta name="viewport" content="width=device-width, initial-scale=1">
                    <meta name="robots" content="noindex">
                    <title>Galette API</title>
                </head>
                <body>
                    <script id="api-reference" data-url="openapi.json" data-configuration="%s"></script>
                    <script src="%s"></script>
                </body>
                </html>
                HTML,
            htmlspecialchars(json_encode(self::CONFIGURATION)),
            htmlspecialchars($script)
        ));

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
