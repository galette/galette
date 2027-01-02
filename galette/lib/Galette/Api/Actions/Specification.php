<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions;

use Galette\Api\PluginsSpecification;
use Galette\Controllers\Attributes\Route;
use Galette\Core\SlimApp;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Symfony\Component\Yaml\Yaml;

/**
 * OpenAPI description of the API
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Specification extends AbstractAction
{
    public const string FILE = GALETTE_ROOT . 'lib/Galette/Api/openapi.yaml';
    private const string PATH = '/openapi.json';

    /**
     * Constructor
     *
     * @param PluginsSpecification $plugins What plugins describe
     */
    public function __construct(private readonly PluginsSpecification $plugins)
    {
    }

    /**
     * Get the OpenAPI description
     *
     * It describes nothing of the instance but its URL and the endpoints of
     * its plugins, a token is not needed.
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'api.specification', pattern: self::PATH, methods: ['GET'], requiresAuth: false)]
    public function __invoke(Request $request, Response $response): Response
    {
        $specification = $this->plugins->addTo(Yaml::parseFile(self::FILE));
        //the path the API is served at depends on the instance one
        $api_path = substr($request->getUri()->getPath(), 0, -strlen(self::PATH));
        $specification['servers'] = [['url' => $api_path]];
        //so does the one of OAuth endpoints, at the root of the instance
        $root = substr($api_path, 0, -strlen(SlimApp::API_PATH . SlimApp::API_VERSION_PATH));
        foreach (SlimApp::OAUTH_PATHS as $path) {
            foreach (array_keys($specification['paths'][$path]) as $method) {
                $specification['paths'][$path][$method]['servers'] = [['url' => $root !== '' ? $root : '/']];
            }
        }
        return $this->json($response, $specification);
    }
}
