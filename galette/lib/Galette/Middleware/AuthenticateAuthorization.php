<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Middleware;

use DI\Attribute\Inject;
use Galette\OAuth\ServerFactory;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

/**
 * Authentication of the page applications send members to
 *
 * Remembers the application a member has to log in for.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class AuthenticateAuthorization extends Authenticate
{
    #[Inject]
    protected ServerFactory $server_factory;

    /**
     * Middleware invokable class
     *
     * @param Request        $request PSR7 request
     * @param RequestHandler $handler PSR7 request handler
     */
    public function __invoke(Request $request, RequestHandler $handler): Response
    {
        if ($this->server_factory->isEnabled() && !$this->server_factory->canIssue()) {
            //no need to sign in to be told that no access can be given
            return $handler->handle($request);
        }

        $logged = $this->login->isLogged();
        $response = parent::__invoke($request, $handler);
        if (!$logged) {
            $client_id = $request->getQueryParams()['client_id'] ?? null;
            $this->session->oauth_session = is_string($client_id) ? $client_id : null;
        }
        return $response;
    }
}
