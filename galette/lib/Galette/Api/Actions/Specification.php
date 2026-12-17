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
     * Get the OpenAPI description
     *
     * It describes nothing of the instance but its URL, a token is not needed.
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'api.specification', pattern: self::PATH, methods: ['GET'], requiresAuth: false)]
    public function __invoke(Request $request, Response $response): Response
    {
        $specification = Yaml::parseFile(self::FILE);
        //the path the API is served at depends on the instance one
        $specification['servers'] = [
            ['url' => substr($request->getUri()->getPath(), 0, -strlen(self::PATH))]
        ];
        return $this->json($response, $specification);
    }
}
