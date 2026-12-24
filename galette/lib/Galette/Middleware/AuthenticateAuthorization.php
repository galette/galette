<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Middleware;

use DI\Attribute\Inject;
use Galette\Core\Db;
use Galette\Entity\OAuthClient;
use Galette\OAuth\ServerFactory;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

/**
 * Authentication of the page applications send members to
 *
 * Remembers the application a member has to log in for. An application may also
 * ask not to display anything (prompt=none): it is then told the member has to
 * sign in, rather than the member being asked to.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class AuthenticateAuthorization extends Authenticate
{
    #[Inject]
    protected ServerFactory $server_factory;
    #[Inject]
    protected Db $zdb;
    /** Request attribute holding the error to send to the application */
    public const string ATTRIBUTE = 'oauth_error';

    /**
     * Middleware invokable class
     *
     * @param Request        $request PSR7 request
     * @param RequestHandler $handler PSR7 request handler
     */
    public function __invoke(Request $request, RequestHandler $handler): Response
    {
        if (!$this->server_factory->canIssue()) {
            //no need to sign in to be told that no access can be given
            return $handler->handle($request);
        }
        if (in_array('none', self::getPrompts($request), strict: true)) {
            $error = match (true) {
                !$this->login->isLogged() => 'login_required',
                $this->mustEnrolSecondFactor('oauthAuthorize') => 'interaction_required',
                default => null
            };
            if ($error !== null) {
                return $handler->handle($request->withAttribute(self::ATTRIBUTE, $error));
            }
        }

        $logged = $this->login->isLogged();
        $response = parent::__invoke($request, $handler);
        if (!$logged) {
            $client_id = $request->getQueryParams()['client_id'] ?? null;
            $this->session->oauth_session = is_string($client_id) ? $client_id : null;
            //a fresh sign in, if that is what the application wants: not to be asked twice
            $this->session->oauth_sign_in = ['request' => self::getFingerprint($request), 'time' => time()];
        }
        return $response;
    }

    /**
     * Tell the member an application waits for them, rather than show an error
     *
     * @param Request $request PSR7 request
     */
    protected function askToSignIn(Request $request): void
    {
        $client_id = $request->getQueryParams()['client_id'] ?? null;
        $client = is_string($client_id) ? OAuthClient::findByClientId($this->zdb, $client_id) : null;
        if ($client?->isActive() === true) {
            $message = sprintf(
                //TRANS: %1$s is the name of the application asking for access
                _T('Sign in to authorize the application %1$s.'),
                //messages are displayed as HTML
                htmlspecialchars($client->getName())
            );
        } else {
            $message = _T('Sign in to authorize the application.');
        }
        $this->flash->addMessage('info_detected', $message);
    }

    /**
     * Get what the application wants the member to be asked
     *
     * @param Request $request Request
     *
     * @return list<string>
     */
    public static function getPrompts(Request $request): array
    {
        $prompt = $request->getQueryParams()['prompt'] ?? '';
        return is_string($prompt) ? array_values(array_filter(explode(' ', $prompt))) : [];
    }

    /**
     * Recognize a request once the member has signed in
     *
     * @param Request $request Request
     */
    public static function getFingerprint(Request $request): string
    {
        return hash('sha256', http_build_query($request->getQueryParams()));
    }
}
