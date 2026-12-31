<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Middleware;

use DI\Attribute\Inject;
use Galette\Access\AccessControl;
use Galette\Core\GaletteMail;
use Galette\Core\Login;
use Galette\Core\TwoFactorAuth;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Analog\Analog;
use RKA\Session;
use RuntimeException;
use Safe\Exceptions\PcreException;
use Slim\Exception\HttpNotFoundException;
use Slim\Flash\Messages;
use Slim\Routing\RouteContext;
use Slim\Routing\RouteParser;

use function Safe\preg_match;

/**
 * Galette Slim middleware for authentication
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Authenticate
{
    /**
     * @var array<string, string>
     */
    #[Inject('acls')]
    protected array $acls;

    #[Inject]
    protected AccessControl $accessControl;

    /**
     * Constructor
     *
     * @param Login         $login       Login instance
     * @param Session       $session     Session instance
     * @param RouteParser   $routeparser Route parser instance
     * @param Messages      $flash       Flash messages instance
     * @param TwoFactorAuth $tfa         Second factor instance
     */
    public function __construct(
        protected readonly Login $login,
        protected readonly Session $session,
        private readonly RouteParser $routeparser,
        protected Messages $flash,
        private readonly TwoFactorAuth $tfa
    ) {
    }

    /**
     * Tell the visitor why the login page is shown
     *
     * @param Request $request PSR7 request
     */
    protected function askToSignIn(Request $request): void //phpcs:ignore SlevomatCodingStandard.Functions.UnusedParameter.UnusedParameter -- used by AuthenticateAuthorization
    {
        $this->flash->addMessage('error_detected', _T("Login required"));
    }

    /**
     * Middleware invokable class
     *
     * @param Request        $request PSR7 request
     * @param RequestHandler $handler PSR7 request handler
     */
    public function __invoke(Request $request, RequestHandler $handler): Response
    {
        $response = new \Slim\Psr7\Response();

        if (!$this->login->isLogged()) {
            if ($request->getMethod() === 'GET') {
                //the member is about to log in for this page, not for an application
                unset($this->session->oauth_session);
                $this->keepRequestedPage($request);
                Analog::log(
                    //without the query, that may hold anything
                    'Login required to access ' . $request->getUri()->getPath(),
                    Analog::DEBUG
                );
            }

            $this->askToSignIn($request);
            return $response
                ->withHeader(
                    'Location',
                    $this->routeparser->urlFor('slash')
                )->withStatus(302);
        }

        //check for ACLs
        $routeContext = RouteContext::fromRequest($request);
        $route = $routeContext->getRoute() ?? throw new HttpNotFoundException($request);
        $cur_route = $route->getName() ?? '';

        if ($this->mustEnrolSecondFactor($cur_route)) {
            //the first page asked for is the one to go back to, not those tried since
            if ($request->getMethod() === 'GET' && ($this->session->urlRedirect ?? null) === null) {
                $this->keepRequestedPage($request);
            }
            $this->flash->addMessage(
                'warning_detected',
                _T("Two-factor authentication is required. Please enable it to keep using your account.")
            );
            return $response
                ->withHeader('Location', $this->routeparser->urlFor('two-factor-enrol'))
                ->withStatus(302);
        }

        $acl = $this->getAclFor($cur_route);

        $go = $this->isAllowed($acl);
        if (!$go) {
            Analog::log(
                'Permission denied for route ' . $cur_route . ' for user ' . $this->login->login,
                Analog::DEBUG
            );
            $this->flash->addMessage(
                'error_detected',
                _T("You do not have permission for requested URL.")
            );
            return $response
                ->withHeader('Location', $this->routeparser->urlFor('slash'))
                ->withStatus(302);
        }

        //links in mails are built on the Host header of the request until the
        //Galette base URL is set: a logged in user's browser sends the real one
        GaletteMail::trustRequest();
        return $handler->handle($request);
    }

    /**
     * Keep the requested page, to be displayed once the member can reach it
     *
     * @param Request $request Request
     */
    private function keepRequestedPage(Request $request): void
    {
        $uri = $request->getUri();
        $this->session->set(
            'urlRedirect',
            $uri->getPath() . ($uri->getQuery() !== '' ? '?' . $uri->getQuery() : '')
        );
    }

    /**
     * Is current login allowed by an ACL rule?
     *
     * @param string $acl ACL rule, or permissions separated with a pipe
     */
    private function isAllowed(string $acl): bool
    {
        return match ($this->isPermission($acl) ? 'permission' : $acl) {
            'permission' => $this->hasAnyPermission($acl),
            'superadmin' => $this->login->isSuperAdmin(),
            'admin' => $this->login->isSuperAdmin()
                || $this->login->isAdmin(),
            'staff' => $this->login->isSuperAdmin()
                || $this->login->isAdmin()
                || $this->login->isStaff(),
            'groupmanager' => $this->login->isSuperAdmin()
                || $this->login->isAdmin()
                || $this->login->isStaff()
                || $this->login->isGroupManager(),
            'member' => true,
            default => throw new RuntimeException(
                sprintf(
                    //TRANS: parameter is the ACL rule name
                    _T('Unknown ACL rule \'%1$s\'!'),
                    $acl
                )
            ),
        };
    }

    /**
     * Is any of the permissions granted?
     *
     * @param string $acl Permissions separated with a pipe
     */
    private function hasAnyPermission(string $acl): bool
    {
        foreach (explode('|', $acl) as $permission) {
            if ($this->accessControl->can($permission)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Is an ACL rule a permission name, "domain:action", rather than a level?
     *
     * Several permissions can be separated with a pipe, any of them is then enough.
     *
     * @param string $acl ACL rule
     */
    private function isPermission(string $acl): bool
    {
        return str_contains($acl, ':');
    }

    /**
     * Must the current session enrol a second factor before going anywhere?
     *
     * @param string $cur_route Current route name
     */
    protected function mustEnrolSecondFactor(string $cur_route): bool
    {
        //routes the member has to reach in order to comply, or to give up
        $allowed = [
            'two-factor-enrol',
            'do-two-factor-enrol',
            'two-factor-manage',
            'do-two-factor-codes',
            'logout'
        ];

        if (in_array($cur_route, $allowed, strict: true)) {
            return false;
        }

        //the operator would register their own device on the member's account; the
        //member will be asked at their next login
        if ($this->login->isImpersonated()) {
            return false;
        }

        if (!$this->tfa->isRequiredFor($this->login)) {
            return false;
        }

        return !$this->tfa->storeFor($this->login)->isEnabled();
    }

    /**
     * Get ACL for route name
     *
     * @param string $name Route name
     *
     * @throws RuntimeException
     * @throws PcreException
     */
    public function getAclFor(string $name): string
    {
        //first, check for exact match
        if (isset($this->acls[$name])) {
            return $this->acls[$name];
        }

        //handle routes regexps
        foreach ($this->acls as $regex => $route_acl) {
            //looks like a regular expression, go
            if (preg_match('@/(.+)/[imsxADU]?@', $regex) && preg_match($regex, $name)) {
                return $route_acl;
            }
        }

        throw new RuntimeException(
            sprintf(
                _T('Route \'%1$s\' is not registered in ACLs!'),
                $name,
            )
        );
    }
}
