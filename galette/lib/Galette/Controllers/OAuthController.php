<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use DI\Attribute\Inject;
use Galette\Controllers\Attributes\Route;
use Galette\Core\Csp;
use Galette\Entity\OAuthClient;
use Galette\OAuth\Entities\ClientEntity;
use Galette\OAuth\Entities\UserEntity;
use Galette\OAuth\ServerFactory;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

/**
 * Let a member give an application an access to the API
 *
 * The application sends the browser of the member here; the member signs in as
 * usual if needed, agrees or not, and is sent back to the application.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class OAuthController extends AbstractController
{
    #[Inject]
    protected ServerFactory $server_factory;
    #[Inject]
    protected Csp $csp;

    /**
     * Ask the member
     *
     * Always asked, even for an application authorized before: nothing proves
     * that a public application is the one it claims to be.
     */
    #[Route(
        name: 'oauthAuthorize',
        pattern: '/oauth/authorize',
        methods: ['GET']
    )]
    public function authorize(Request $request, Response $response): ResponseInterface
    {
        return $this->withAuthorizationRequest(
            $request,
            $response,
            function (AuthorizationServer $server, AuthorizationRequestInterface $authorization) use ($request, $response): Response { //phpcs:ignore SlevomatCodingStandard.Functions.UnusedParameter.UnusedParameter -- same signature as the answer one
                $redirect_uri = $this->getRedirectUri($authorization);
                $origin = OAuthClient::getRedirectOrigin($redirect_uri);
                if ($origin !== null) {
                    //browsers also check where the answer to a form redirects to
                    $this->csp->addSource('form-action', $origin);
                }

                $this->view->render(
                    $response,
                    'pages/oauth_authorize.html.twig',
                    [
                        'page_title' => _T('Authorize an application'),
                        'application' => $authorization->getClient()->getName(),
                        'redirect_uri' => $redirect_uri,
                        //the request is checked again once answered
                        'form_url' => $this->routeparser->urlFor(
                            'doOauthAuthorize',
                            [],
                            $request->getQueryParams()
                        )
                    ]
                );
                return $response;
            }
        );
    }

    /**
     * Send the member back to the application, with their answer
     */
    #[Route(
        name: 'doOauthAuthorize',
        pattern: '/oauth/authorize',
        methods: ['POST']
    )]
    public function doAuthorize(Request $request, Response $response): ResponseInterface
    {
        return $this->withAuthorizationRequest(
            $request,
            $response,
            function (AuthorizationServer $server, AuthorizationRequestInterface $authorization) use ($request, $response): ResponseInterface {
                $approved = isset($this->getPostedData($request)['authorize']);
                $authorization->setUser(new UserEntity((int)$this->login->id));
                $authorization->setAuthorizationApproved($approved);
                $answer = $server->completeAuthorizationRequest($authorization, $response);
                $this->history->add(_T('Application authorized'), $authorization->getClient()->getName());
                return $answer;
            }
        );
    }

    /**
     * Check the request of the application, then handle it
     *
     * @param Request                                                                         $request  Request
     * @param Response                                                                        $response Response
     * @param callable(AuthorizationServer, AuthorizationRequestInterface): ResponseInterface $handle   What to do with a valid request
     */
    private function withAuthorizationRequest(Request $request, Response $response, callable $handle): ResponseInterface
    {
        if (!$this->server_factory->isEnabled()) {
            throw new HttpNotFoundException($request);
        }
        if ($this->login->isSuperAdmin() || $this->login->id === null) {
            return $this->refuse(
                $response,
                _T('The super administrator is not a member and cannot give an access to an application.')
            );
        }
        if ($this->login->isImpersonated()) {
            return $this->refuse(
                $response,
                _T('An access cannot be given to an application on behalf of someone else.')
            );
        }

        try {
            ServerFactory::checkCodeChallengeMethod($request);
            $server = $this->server_factory->create();
            return $handle($server, $server->validateAuthorizationRequest($request));
        } catch (OAuthServerException $e) {
            // no log: answered to the application, or displayed
            if ($e->hasRedirect()) {
                //the redirect URI has been checked by then
                return $e->generateHttpResponse($response);
            }
            return $this->refuse(
                $response,
                _T('The request of the application is not valid, or the application is not known here.'),
                trim($e->getMessage() . ' ' . $e->getHint())
            );
        }
    }

    /**
     * Get the URI the member is sent back to
     *
     * @param AuthorizationRequestInterface $authorization Authorization request
     */
    private function getRedirectUri(AuthorizationRequestInterface $authorization): string
    {
        $client = $authorization->getClient();
        if (!$client instanceof ClientEntity) {
            throw new LogicException('Unexpected application entity.');
        }
        //optional in the request when the application has a single one
        return $authorization->getRedirectUri() ?? $client->client->getRedirectUris()[0];
    }

    /**
     * Tell the member why the application cannot be authorized
     *
     * @param Response $response Response
     * @param string   $reason   Reason
     * @param string   $details  Details, for the author of the application
     */
    private function refuse(Response $response, string $reason, string $details = ''): Response
    {
        $this->view->render(
            $response,
            'pages/oauth_error.html.twig',
            [
                'page_title' => _T('Authorize an application'),
                'reason' => $reason,
                'details' => $details
            ]
        );
        return $response->withStatus(400);
    }
}
