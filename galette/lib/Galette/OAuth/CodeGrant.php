<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Authorization code grant, that tells applications about a wrong code challenge
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class CodeGrant extends AuthCodeGrant
{
    /** Is the request checked again, without its code challenge? */
    private bool $without_challenge = false;

    /**
     * Check an authorization request
     *
     * The library does not say where to send errors about the code challenge,
     * while it checks it last: they are for the application when the request is
     * valid without it, its redirect URI included.
     *
     * @param ServerRequestInterface $request Authorization request
     *
     * @throws OAuthServerException
     */
    public function validateAuthorizationRequest(ServerRequestInterface $request): AuthorizationRequestInterface
    {
        try {
            return parent::validateAuthorizationRequest($request);
        } catch (OAuthServerException $e) {
            // no log: answered to the application, or displayed
            if ($this->without_challenge || $e->hasRedirect() || $e->getErrorType() !== 'invalid_request') {
                throw $e;
            }

            $params = $request->getQueryParams();
            unset($params['code_challenge'], $params['code_challenge_method']);
            $grant = clone $this;
            $grant->without_challenge = true;
            $grant->disableRequireCodeChallengeForPublicClients();
            //throws again when something else is wrong
            $authorization = $grant->validateAuthorizationRequest($request->withQueryParams($params));

            throw new OAuthServerException(
                message: $e->getMessage(),
                code: $e->getCode(),
                errorType: $e->getErrorType(),
                httpStatusCode: $e->getHttpStatusCode(),
                hint: $e->getHint(),
                redirectUri: $authorization->getRedirectUri()
                    ?? $this->getClientRedirectUri($authorization->getClient()),
                previous: $e
            );
        }
    }
}
