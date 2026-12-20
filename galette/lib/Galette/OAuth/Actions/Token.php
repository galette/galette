<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Actions;

use Galette\Controllers\Attributes\Route;
use Galette\OAuth\GrantContext;
use Galette\OAuth\Repositories\RefreshTokenRepository;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

/**
 * Give an application its tokens
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Token extends AbstractOAuthAction
{
    /**
     * Exchange an authorization code or a refresh token
     *
     * Errors are the ones of RFC 6749, that OAuth libraries know, rather than
     * problem details.
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'oauth.token', pattern: '/oauth/token', methods: ['POST'], requiresAuth: false)]
    public function __invoke(Request $request, Response $response): Response
    {
        if (!$this->factory->isEnabled()) {
            return $this->problem($response, 404);
        }
        if (!$this->factory->canIssue()) {
            //403 as the API does, rather than 400: applications would take the
            //latter for a refresh token that is no longer good, and forget it
            return $this->refuse(
                new OAuthServerException(
                    message: 'The API is disabled on this instance.',
                    code: 14,
                    errorType: 'unauthorized_client',
                    httpStatusCode: 403
                ),
                $response
            );
        }

        $context = new GrantContext();
        //all or nothing: a code or a refresh token is only used up once what
        //it gives has been stored
        $this->zdb->beginTransaction();
        try {
            $answer = $this->factory->create($context)->respondToAccessTokenRequest($request, $response);
            $this->zdb->commit();
            return $answer->withHeader('Content-Type', self::CONTENT_TYPE);
        } catch (OAuthServerException $e) {
            // no log: answered to the application
            $this->zdb->rollback();
            (new RefreshTokenRepository($this->zdb, $context))->revokeReplayed();
            return $this->refuse($e, $response);
        } catch (Throwable $e) {
            $this->zdb->rollback();
            throw $e;
        }
    }
}
