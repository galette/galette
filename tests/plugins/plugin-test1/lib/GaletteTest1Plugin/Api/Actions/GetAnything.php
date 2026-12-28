<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteTest1Plugin\Api\Actions;

use Galette\Api\Actions\AbstractAction;
use Galette\Controllers\Attributes\Route;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Anything, by its name
 *
 * Collected before ListThings, whose path it matches too.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class GetAnything extends AbstractAction
{
    /**
     * Get anything
     *
     * @param Request  $request  Request
     * @param Response $response Response
     * @param string   $name     Name
     */
    #[Route(name: 'api.plugin1.anything', pattern: '/{name}', methods: ['GET'], fallback: true)]
    public function __invoke(Request $request, Response $response, string $name): Response
    {
        return $this->json($response, ['data' => ['name' => $name]]);
    }
}
