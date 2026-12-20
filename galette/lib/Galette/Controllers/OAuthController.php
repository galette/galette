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
use Galette\Middleware\AuthenticateAuthorization;
use Galette\OAuth\Entities\ClientEntity;
use Galette\OAuth\Entities\ScopeEntity;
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

use function Safe\parse_url;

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
        methods: ['GET'],
        requiresAuth: false,
        middleware: [AuthenticateAuthorization::class]
    )]
    public function authorize(Request $request, Response $response): ResponseInterface
    {
        return $this->withAuthorizationRequest(
            $request,
            $response,
            fn(AuthorizationServer $server, AuthorizationRequestInterface $authorization): Response => $this->askConsent($request, $response, $authorization) //phpcs:ignore SlevomatCodingStandard.Functions.UnusedParameter.UnusedParameter -- same signature as the answer one
        );
    }

    /**
     * Display the consent page
     *
     * @param Request                       $request       Request
     * @param Response                      $response      Response
     * @param AuthorizationRequestInterface $authorization Authorization request
     */
    private function askConsent(Request $request, Response $response, AuthorizationRequestInterface $authorization): Response
    {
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
                'member_id' => $this->login->id,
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
                $post = $this->getPostedData($request);
                if ((int)($post['member_id'] ?? 0) !== (int)$this->login->id) {
                    //someone else has logged in since the page was displayed
                    $this->flash->addMessageNow(
                        'warning_detected',
                        _T('You are not logged in with the account this page was displayed for. Please answer again.')
                    );
                    return $this->askConsent($request, $response, $authorization);
                }
                try {
                    $approved = isset($post['authorize']);
                    $authorization->setUser(new UserEntity((int)$this->login->id));
                    $authorization->setAuthorizationApproved($approved);
                    $answer = $server->completeAuthorizationRequest($authorization, $response);
                    $this->history->add(_T('Application authorized'), $authorization->getClient()->getName());
                    return $answer;
                } finally {
                    //refusing is an answer too
                    $this->closeSession($this->getClient($authorization));
                }
            }
        );
    }

    /**
     * Log the member off, once they answered, when they only logged in for an
     * application of their phone or computer
     *
     * They would not know they are still logged in on the browser it opened.
     * A session that was already there is kept, and so is the one opened for a
     * site, that other sites rely on. Answering another application meanwhile
     * changes nothing.
     *
     * @param OAuthClient $client Application
     */
    private function closeSession(OAuthClient $client): void
    {
        if (($this->session->oauth_session ?? null) !== $client->getClientId()) {
            return;
        }
        unset($this->session->oauth_session);
        if ($client->isConfidential()) {
            return;
        }
        $this->login->logOut();
        $this->history->add(_T('Log off'));
        \RKA\Session::destroy();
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
        if (!$this->server_factory->canIssue()) {
            return $this->refuse(
                $response,
                _T('The REST API is disabled on this instance: no access can be given to an application for now.')
            )->withStatus(403);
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
            $server = $this->server_factory->create();
            $authorization = $server->validateAuthorizationRequest($request);
            ServerFactory::checkCodeChallengeMethod($request, $this->getRedirectUri($authorization));
            $this->limitScopes($authorization);
            return $handle($server, $authorization);
        } catch (OAuthServerException $e) {
            // no log: answered to the application, or displayed
            if ($e->hasRedirect()) {
                //the redirect URI has been checked by then
                return $this->withState($request, $e->generateHttpResponse($response));
            }
            return $this->refuse(
                $response,
                _T('The request of the application is not valid, or the application is not known here.'),
                trim($e->getMessage() . ' ' . $e->getHint())
            );
        }
    }

    /**
     * Limit a request to the scopes of the application, that gets them all when
     * it does not ask for any
     *
     * @param AuthorizationRequestInterface $authorization Authorization request
     *
     * @throws OAuthServerException
     */
    private function limitScopes(AuthorizationRequestInterface $authorization): void
    {
        $allowed = $this->getClient($authorization)->getScopes();
        if ($authorization->getScopes() === []) {
            $authorization->setScopes(array_map(
                static fn(string $scope): ScopeEntity => new ScopeEntity($scope),
                array_values(array_filter($allowed, static fn(string $scope): bool => $scope !== ''))
            ));
        }
        foreach ($authorization->getScopes() as $scope) {
            if (!in_array($scope->getIdentifier(), $allowed, strict: true)) {
                throw OAuthServerException::invalidScope(
                    $scope->getIdentifier(),
                    $this->getRedirectUri($authorization)
                );
            }
        }
    }

    /**
     * Add the state of the request to an error sent back to the application,
     * that needs it to accept the answer; the library does not always do it
     *
     * @param Request           $request  Request
     * @param ResponseInterface $response Redirection
     */
    private function withState(Request $request, ResponseInterface $response): ResponseInterface
    {
        $state = $request->getQueryParams()['state'] ?? null;
        $location = $response->getHeaderLine('Location');
        parse_str((string)parse_url($location, PHP_URL_QUERY), $sent);
        if (!is_string($state) || isset($sent['state'])) {
            return $response;
        }
        return $response->withHeader('Location', $location . '&state=' . rawurlencode($state));
    }

    /**
     * Get the application of a request
     *
     * @param AuthorizationRequestInterface $authorization Authorization request
     */
    private function getClient(AuthorizationRequestInterface $authorization): OAuthClient
    {
        $client = $authorization->getClient();
        if (!$client instanceof ClientEntity) {
            throw new LogicException('Unexpected application entity.');
        }
        return $client->client;
    }

    /**
     * Get the URI the member is sent back to
     *
     * @param AuthorizationRequestInterface $authorization Authorization request
     */
    private function getRedirectUri(AuthorizationRequestInterface $authorization): string
    {
        //optional in the request when the application has a single one
        return $authorization->getRedirectUri() ?? $this->getClient($authorization)->getRedirectUris()[0];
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
