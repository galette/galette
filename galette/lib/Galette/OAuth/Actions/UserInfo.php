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
use Galette\OAuth\ClaimsBuilder;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * User information endpoint
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UserInfo extends AbstractAction
{
    /**
     * Constructor
     *
     * @param ClaimsBuilder $claims Members data
     */
    public function __construct(private readonly ClaimsBuilder $claims)
    {
    }

    /**
     * Get data of the member who signed in
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'openid.userinfo', pattern: '/oauth/userinfo', methods: ['GET', 'POST'])]
    public function __invoke(Request $request, Response $response): Response
    {
        $token = $this->getToken($request);
        $claims = $this->claims->getClaims($token->getMemberId(), array_values($token->getScopes()));
        if ($claims === null) {
            return $this->problem($response, 401, 'Token owner cannot log in.');
        }
        return $this->json($response, $claims)->withHeader('Cache-Control', 'no-store');
    }
}
