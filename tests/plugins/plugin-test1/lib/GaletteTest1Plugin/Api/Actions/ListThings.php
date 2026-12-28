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
use Galette\Core\Login;
use GaletteTest1Plugin\Thing;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Things the token owner can see
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ListThings extends AbstractAction
{
    /**
     * Constructor
     *
     * @param Login $login Login of the token owner
     */
    public function __construct(private readonly Login $login)
    {
    }

    /**
     * List things
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'api.plugin1.things', pattern: '/things', methods: ['GET'])]
    public function __invoke(Request $request, Response $response): Response
    {
        $data = [];
        foreach ([1, 2] as $id) {
            if (Thing::canSee($id, $this->login)) {
                $data[] = ['id' => $id];
            }
        }
        return $this->json($response, ['data' => $data]);
    }
}
