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
use Galette\OAuth\OpenIdProvider;
use Galette\OAuth\ServerFactory;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * OpenID Connect discovery endpoint
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Configuration extends AbstractAction
{
    /**
     * Constructor
     *
     * @param OpenIdProvider $provider OpenID Connect provider
     * @param ServerFactory  $factory  Authorization server factory
     */
    public function __construct(
        private readonly OpenIdProvider $provider,
        private readonly ServerFactory $factory
    ) {
    }

    /**
     * Tell applications where everything is
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'openid.configuration', pattern: '/.well-known/openid-configuration', methods: ['GET'], requiresAuth: false, extensions: [ServerFactory::EXTENSION])]
    public function __invoke(Request $request, Response $response): Response
    {
        $issuer = $this->provider->getIssuer();
        if ($issuer === null) {
            return $this->problem($response, 503, 'The https address of this Galette instance must be set in its preferences.');
        }
        return $this->json($response, OpenIdProvider::getConfiguration($issuer, $this->factory->getScopes()));
    }
}
