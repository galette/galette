<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Actions;

use Galette\Api\Actions\AbstractAction;
use Galette\Controllers\Attributes\Route;
use Galette\OAuth\ServerFactory;
use Galette\OAuth\SigningKeys;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Signing keys endpoint
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Keys extends AbstractAction
{
    /**
     * Constructor
     *
     * @param SigningKeys $keys Signing keys
     */
    public function __construct(private readonly SigningKeys $keys)
    {
    }

    /**
     * Get the public keys identity tokens are checked with
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'openid.keys', pattern: '/oauth/keys', methods: ['GET'], requiresAuth: false, extensions: [ServerFactory::EXTENSION])]
    public function __invoke(Request $request, Response $response): Response
    {
        return $this->json($response, ['keys' => $this->keys->getPublished()])
            ->withHeader('Cache-Control', 'public, max-age=3600');
    }
}
