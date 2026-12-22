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
use Galette\Entity\ApiToken;
use Galette\Entity\OAuthClient;
use Galette\Middleware\AuthenticateAuthorization;
use Galette\OAuth\Consents;
use Galette\OAuth\Entities\ClientEntity;
use Galette\OAuth\Entities\ScopeEntity;
use Galette\OAuth\Entities\UserEntity;
use Galette\OAuth\GrantContext;
use Galette\OAuth\IdTokenReader;
use Galette\OAuth\MemberAccess;
use Galette\OAuth\OpenIdProvider;
use Galette\OAuth\ServerFactory;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

use function Safe\parse_url;
use function Safe\preg_match;

/**
 * Let a member give an application an access to the API, or sign in on it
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
    #[Inject]
    protected OpenIdProvider $provider;
    #[Inject]
    protected Consents $consents;
    #[Inject]
    protected MemberAccess $access;

    private const int NONCE_MAX_LENGTH = 255;

    /**
     * Ask the member
     *
     * Not asked again what they already agreed to, nor for the applications of
     * the association. Always asked for a public application: nothing proves
     * that it is the one it claims to be.
     */
    #[Route(
        name: 'oauthAuthorize',
        pattern: '/oauth/authorize',
        methods: ['GET'],
        requiresAuth: false,
        middleware: [AuthenticateAuthorization::class],
        extensions: [ServerFactory::EXTENSION]
    )]
    public function authorize(Request $request, Response $response): ResponseInterface
    {
        return $this->withAuthorizationRequest(
            $request,
            $response,
            fn(AuthorizationServer $server, AuthorizationRequestInterface $authorization): ResponseInterface => $this->mustAskConsent($request, $authorization)
                ? $this->askConsent($request, $response, $authorization)
                : $this->answer(server: $server, authorization: $authorization, response: $response, approved: true)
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
                'scopes' => self::getScopes($authorization),
                'scopes_labels' => OpenIdProvider::describeScopes(),
                'remembered' => $this->getClient($authorization)->isConfidential(),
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
        methods: ['POST'],
        extensions: [ServerFactory::EXTENSION]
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
                    $answer = $this->answer(
                        server: $server,
                        authorization: $authorization,
                        response: $response,
                        approved: isset($post['authorize'])
                    );
                    $this->consents->remember(
                        $this->getClient($authorization),
                        (int)$this->login->id,
                        self::getScopes($authorization)
                    );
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
     * Send the member back to the application
     *
     * @param AuthorizationServer           $server        Authorization server
     * @param AuthorizationRequestInterface $authorization Authorization request
     * @param Response                      $response      Response
     * @param bool                          $approved      Whether the application gets what it asked for
     *
     * @throws OAuthServerException When it does not
     */
    private function answer(
        AuthorizationServer $server,
        AuthorizationRequestInterface $authorization,
        Response $response,
        bool $approved
    ): ResponseInterface {
        $authorization->setUser(new UserEntity((int)$this->login->id));
        $authorization->setAuthorizationApproved($approved);
        try {
            return $server->completeAuthorizationRequest($authorization, $response);
        } finally {
            //refused or not, signing in again was for this answer only
            unset($this->session->oauth_sign_in);
        }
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
     * Must the member be asked whether they agree?
     *
     * @param Request                       $request       Request
     * @param AuthorizationRequestInterface $authorization Authorization request
     */
    private function mustAskConsent(Request $request, AuthorizationRequestInterface $authorization): bool
    {
        if (in_array('consent', AuthenticateAuthorization::getPrompts($request), strict: true)) {
            return true;
        }
        $client = $this->getClient($authorization);
        return !$client->isTrusted()
            && !$this->consents->covers($client, (int)$this->login->id, self::getScopes($authorization));
    }

    /**
     * Log out, on behalf of an application the member has just left
     *
     * Asked first, unless the application proves it signed this very member in,
     * in this very session: any page can lead here.
     */
    #[Route(
        name: 'oauthLogout',
        pattern: '/oauth/logout',
        methods: ['GET'],
        requiresAuth: false,
        extensions: [ServerFactory::EXTENSION]
    )]
    public function logout(Request $request, Response $response, IdTokenReader $reader): ResponseInterface
    {
        [$client, $target, $member] = $this->getLogoutRequest($request, $reader);
        if (!$this->login->isLogged() || $member !== null && $member === $this->login->id && !$this->login->isImpersonated()) {
            return $this->endSession($response, $target);
        }

        $origin = $target !== null ? OAuthClient::getRedirectOrigin($target) : null;
        if ($origin !== null) {
            $this->csp->addSource('form-action', $origin);
        }
        $this->view->render(
            $response,
            'pages/oauth_logout.html.twig',
            [
                'page_title' => _T('Log off'),
                'application' => $client?->getName(),
                'member_id' => $this->login->id,
                'form_url' => $this->routeparser->urlFor('doOauthLogout', [], $request->getQueryParams())
            ]
        );
        return $response;
    }

    /**
     * Log out, once the member confirmed
     */
    #[Route(
        name: 'doOauthLogout',
        pattern: '/oauth/logout',
        methods: ['POST'],
        requiresAuth: false,
        extensions: [ServerFactory::EXTENSION]
    )]
    public function doLogout(Request $request, Response $response, IdTokenReader $reader): ResponseInterface
    {
        $post = $request->getParsedBody();
        if ($this->login->isLogged() && (int)(is_array($post) ? $post['member_id'] ?? 0 : 0) !== (int)$this->login->id) {
            //someone else signed in since the question was asked: ask again
            return $this->logout($request, $response, $reader);
        }
        return $this->endSession($response, $this->getLogoutRequest($request, $reader)[1]);
    }

    /**
     * Read what an application asks when a member logs out
     *
     * @param Request       $request Request
     * @param IdTokenReader $reader  Identity tokens reader
     *
     * @return array{?OAuthClient, ?string, ?int} Application; address to send the member back to, if
     *                                            it is a registered one; member the application signed in,
     *                                            in this session
     */
    private function getLogoutRequest(Request $request, IdTokenReader $reader): array
    {
        $params = array_filter($request->getQueryParams(), is_string(...));
        $hint = $reader->read($params['id_token_hint'] ?? '');
        $client_id = $params['client_id'] ?? $hint['client_id'] ?? '';
        if ($hint !== null && $hint['client_id'] !== $client_id) {
            $hint = null;
        }
        //a token given before the member signed in again does not prove anything about this session
        $member = $hint !== null && $hint['auth_time'] !== null && $hint['auth_time'] === $this->login->getAuthTime()
            ? $hint['member']
            : null;
        $client = $client_id !== '' ? OAuthClient::findByClientId($this->zdb, $client_id) : null;
        if ($client?->isActive() !== true) {
            return [null, null, null];
        }

        $target = $params['post_logout_redirect_uri'] ?? '';
        if (!in_array($target, $client->getLogoutUris(), strict: true)) {
            return [$client, null, $member];
        }
        if (isset($params['state'])) {
            $target .= (str_contains($target, '?') ? '&' : '?') . 'state=' . rawurlencode($params['state']);
        }
        return [$client, $target, $member];
    }

    /**
     * Log out, and send the member back
     *
     * @param Response $response Response
     * @param ?string  $target   Address, null for the one of Galette
     */
    private function endSession(Response $response, ?string $target): Response
    {
        if ($this->login->isLogged()) {
            $this->login->logOut();
            $this->history->add(_T('Log off'));
            \RKA\Session::destroy();
        }
        return $response
            ->withStatus(302)
            ->withHeader('Location', $target ?? $this->routeparser->urlFor('slash'));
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
        if (!$this->server_factory->canIssue()) {
            //told what the application is meant for, before anything else is checked
            $client_id = $request->getQueryParams()['client_id'] ?? null;
            $client = is_string($client_id) ? OAuthClient::findByClientId($this->zdb, $client_id) : null;
            return $this->refuseDisabled($response, $client?->getScopes() ?? []);
        }
        //nobody is signed in, and the application does not want anybody to be asked to
        $error = $request->getAttribute(AuthenticateAuthorization::ATTRIBUTE);
        $reason = $this->getUserRefusal(signed_in: $error === null);
        if ($reason !== null) {
            return $this->refuse($response, $reason);
        }

        try {
            $context = new GrantContext();
            $server = $this->server_factory->create($context);
            $authorization = $server->validateAuthorizationRequest($request);
            ServerFactory::checkCodeChallengeMethod($request, $this->getRedirectUri($authorization));
            $this->limitScopes($authorization);
            if (!$this->server_factory->canIssue(self::getScopes($authorization))) {
                return $this->refuseDisabled($response, self::getScopes($authorization));
            }
            if (in_array(OpenIdProvider::SCOPE_OPENID, self::getScopes($authorization), strict: true)) {
                if ($this->provider->getIssuer() === null) {
                    return $this->refuse(
                        $response,
                        _T('Nobody can sign in with Galette until its address is set in the preferences. It must start with https.')
                    );
                }
                $context->nonce = $this->getNonce($request, $authorization);
                $context->auth_time = $this->login->getAuthTime();
            }
            $this->checkPrompt($request, $authorization, is_string($error) ? $error : null);
            if ($this->mustSignInAgain($request)) {
                return $this->signInAgain($request, $response);
            }
            if (!$this->access->isAllowed($this->getClient($authorization), (int)$this->login->id)) {
                return $this->refuseMember($request, $response, $authorization);
            }
            if ($this->access->lacksEmail(self::getScopes($authorization), (int)$this->login->id)) {
                return $this->refuseMember(
                    request: $request,
                    response: $response,
                    authorization: $authorization,
                    lacks_email: true
                );
            }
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
     * Why can the current user not give any access?
     *
     * @param bool $signed_in Whether somebody is signed in
     */
    private function getUserRefusal(bool $signed_in): ?string
    {
        return match (true) {
            $signed_in && ($this->login->isSuperAdmin() || $this->login->id === null) => _T('The super administrator is not a member and cannot give an access to an application.'),
            $this->login->isImpersonated() => _T('An access cannot be given to an application on behalf of someone else.'),
            default => null
        };
    }

    /**
     * Tell the member that the application can do nothing for now
     *
     * @param Response     $response Response
     * @param list<string> $scopes   What it could get
     */
    private function refuseDisabled(Response $response, array $scopes): Response
    {
        return $this->refuse(
            $response,
            $scopes === [ApiToken::SCOPE_READ]
                ? _T('The REST API is disabled on this instance: no access can be given to an application for now.')
                : _T('Signing in on other sites is disabled on this instance for now.')
        )->withStatus(403);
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
        $allowed = array_intersect(
            $this->getClient($authorization)->getScopes(),
            $this->server_factory->getScopes()
        );
        if ($allowed === []) {
            //what it is meant for is turned off
            throw OAuthServerException::invalidScope('', $this->getRedirectUri($authorization));
        }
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
     * Get the scopes of a request
     *
     * @param AuthorizationRequestInterface $authorization Authorization request
     *
     * @return list<string>
     */
    private static function getScopes(AuthorizationRequestInterface $authorization): array
    {
        return array_values(array_map(
            static fn(ScopeEntityInterface $scope): string => $scope->getIdentifier(),
            $authorization->getScopes()
        ));
    }

    /**
     * Get the value to send back in the identity token
     *
     * @param Request                       $request       Request
     * @param AuthorizationRequestInterface $authorization Authorization request
     *
     * @throws OAuthServerException
     */
    private function getNonce(Request $request, AuthorizationRequestInterface $authorization): ?string
    {
        $nonce = $request->getQueryParams()['nonce'] ?? null;
        if ($nonce === null) {
            return null;
        }
        if (!is_string($nonce) || mb_strlen($nonce) > self::NONCE_MAX_LENGTH || !mb_check_encoding($nonce, 'UTF-8')) {
            throw $this->error('invalid_request', 'Invalid nonce', $authorization);
        }
        return $nonce;
    }

    /**
     * Check what the application asks about the sign in
     *
     * @param Request                       $request       Request
     * @param AuthorizationRequestInterface $authorization Authorization request
     * @param ?string                       $error         Why nothing can be done without asking the member
     *
     * @throws OAuthServerException
     */
    private function checkPrompt(Request $request, AuthorizationRequestInterface $authorization, ?string $error): void
    {
        $params = $request->getQueryParams();
        foreach (['request', 'request_uri'] as $name) {
            if (isset($params[$name])) {
                throw $this->error($name . '_not_supported', 'Parameters must be sent in the query', $authorization);
            }
        }
        $max_age = $params['max_age'] ?? null;
        if ($max_age !== null && (!is_string($max_age) || preg_match('/^\d{1,9}$/D', $max_age) !== 1)) {
            throw $this->error('invalid_request', 'Invalid max_age', $authorization);
        }

        $prompts = AuthenticateAuthorization::getPrompts($request);
        if (!in_array('none', $prompts, strict: true)) {
            return;
        }
        if (count($prompts) > 1) {
            throw $this->error('invalid_request', 'No other prompt can be asked along with none', $authorization);
        }
        if ($error === null && $this->mustSignInAgain($request)) {
            $error = 'login_required';
        }
        $error ??= match (true) {
            !$this->access->isAllowed($this->getClient($authorization), (int)$this->login->id),
            $this->access->lacksEmail(self::getScopes($authorization), (int)$this->login->id) => 'access_denied',
            $this->mustAskConsent($request, $authorization) => 'consent_required',
            default => null
        };
        if ($error !== null) {
            throw $this->error($error, 'The member has to be asked', $authorization);
        }
    }

    /**
     * Tell the member why they cannot use the application, rather than sending
     * them back to it with nothing but an error code
     *
     * @param Request                       $request       Request
     * @param Response                      $response      Response
     * @param AuthorizationRequestInterface $authorization Authorization request
     * @param bool                          $lacks_email   Whether an email address is all they lack
     */
    private function refuseMember(
        Request $request,
        Response $response,
        AuthorizationRequestInterface $authorization,
        bool $lacks_email = false
    ): Response {
        $client = $this->getClient($authorization);
        $this->history->add(_T('Access to an application refused'), $client->getName());
        $back = $this->withState(
            $request,
            $this->error('access_denied', 'The member cannot use this application', $authorization)
                ->generateHttpResponse(new Response())
        );
        $this->view->render(
            $response,
            'pages/oauth_refused.html.twig',
            [
                'page_title' => _T('Access refused'),
                'application' => $client->getName(),
                'level' => $client->getAccessLevel(),
                'lacks_email' => $lacks_email,
                'member_id' => $this->login->id,
                'back_url' => $back->getHeaderLine('Location')
            ]
        );
        return $response->withStatus(403);
    }

    /**
     * Does the application want the member to sign in once more?
     *
     * @param Request $request Request
     */
    private function mustSignInAgain(Request $request): bool
    {
        $max_age = $request->getQueryParams()['max_age'] ?? null;
        $auth_time = $this->login->getAuthTime();
        if (
            !in_array('login', AuthenticateAuthorization::getPrompts($request), strict: true)
            && ($max_age === null || $auth_time !== null && time() - $auth_time <= (int)$max_age)
        ) {
            return false;
        }

        //already done for this very request
        $asked = $this->session->oauth_sign_in ?? null;
        return !is_array($asked)
            || $asked['request'] !== AuthenticateAuthorization::getFingerprint($request)
            || $auth_time === null
            || $auth_time < $asked['time'];
    }

    /**
     * Send the member to the login page, then back here
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    private function signInAgain(Request $request, Response $response): Response
    {
        $this->login->logOut();
        $this->session->login = $this->login;
        $this->session->oauth_sign_in = ['request' => AuthenticateAuthorization::getFingerprint($request), 'time' => time()];
        $this->session->urlRedirect = $this->routeparser->urlFor('oauthAuthorize', [], $request->getQueryParams());
        return $response
            ->withStatus(302)
            ->withHeader('Location', $this->routeparser->urlFor('login'));
    }

    /**
     * Build an error to send back to the application
     *
     * @param string                        $type          Error code
     * @param string                        $message       Explanation
     * @param AuthorizationRequestInterface $authorization Authorization request
     */
    private function error(string $type, string $message, AuthorizationRequestInterface $authorization): OAuthServerException
    {
        return new OAuthServerException(
            message: $message,
            code: 0,
            errorType: $type,
            redirectUri: $this->getRedirectUri($authorization)
        );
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
