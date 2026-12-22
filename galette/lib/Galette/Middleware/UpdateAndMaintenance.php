<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Middleware;

use Galette\Core\I18n;
use Galette\Core\Themes;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Interfaces\RouteInterface;
use Slim\Routing\RouteContext;
use Slim\Routing\RouteParser;

/**
 * Galette Slim middleware for maintenance and needs update pages display.
 *
 * Relies on Slim modes. Set 'MAINT' for maintenance mode, and 'NEED_UPDATE' for the need update one.
 * Maintenance mode page will be displayed if current logged in user is not super admin.
 *
 * Renders maintenance and needs update pages, as 503 (service not available)
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UpdateAndMaintenance
{
    public const int MAINTENANCE = 0;
    public const int NEED_UPDATE = 1;

    /**
     * Routes still served under maintenance, so that the super administrator
     * can log in: the login page and its form, the second factor challenge,
     * the logout link it offers, and what the login page itself loads.
     * Refusing any other account is the login's job.
     *
     * @var array<string>
     */
    public const array MAINTENANCE_ROUTES = [
        'login',
        'dologin',
        'two-factor',
        'do-two-factor',
        'logout',
        'logo',
        'getDarkCSS',
    ];

    /**
     * @var callable
     */
    protected $callback;

    /**
     * Whether the login routes are let through
     */
    private bool $login_allowed = false;

    /**
     * Constructor
     *
     * @param I18n         $i18n        I18n instance
     * @param RouteParser  $routeParser Route parser
     * @param callable|int $callback    Callable or local constant
     */
    public function __construct(
        protected I18n $i18n,
        protected RouteParser $routeParser,
        callable|int $callback = self::MAINTENANCE
    ) {
        if ($callback === self::MAINTENANCE) {
            $this->callback = $this->maintenancePage(...);
            $this->login_allowed = true;
        } elseif ($callback === self::NEED_UPDATE) {
            $this->callback = $this->needsUpdatePage(...);
        } elseif (!is_callable($callback)) {
            throw new \InvalidArgumentException('argument callback must be callable');
        } else {
            $this->callback = $callback;
        }
    }

    /**
     * Middleware invokable class
     *
     * @param Request        $request PSR7 request
     * @param RequestHandler $handler PSR7 request handler
     */
    public function __invoke(Request $request, RequestHandler $handler): Response
    {
        if ($this->login_allowed) {
            $route = $request->getAttribute(RouteContext::ROUTE);
            if ($route instanceof RouteInterface && in_array($route->getName(), self::MAINTENANCE_ROUTES, strict: true)) {
                return $handler->handle($request);
            }
        }

        $response = (new \Slim\Psr7\Response())
            ->withStatus(503)
            ->withHeader('Content-type', 'text/html');
        $response->getBody()->write(call_user_func($this->callback, $request));
        return $response;
    }

    /**
     * Renders the page
     *
     * @param Request              $request  PSR7 request
     * @param array<string, mixed> $contents HTML page contents
     */
    private function renderPage(Request $request, array $contents): string
    {
        $path = $this->routeParser->urlFor('slash');

        //add ending / if missing
        if (
            $path === ''
            || $path !== '/'
            && !str_ends_with($path, '/')
        ) {
            $path .= '/';
        }


        return "<!DOCTYPE html>
<html class=\"public_page\" lang=\"" . $this->i18n->getWebID() . "\"" . ($this->i18n->isRTL() ? " dir=\"rtl\"" : "") . ">
    <head>
        <title>" . $contents['title'] . "</title>
        <meta charset=\"UTF-8\"/>
        <link rel=\"stylesheet\" type=\"text/css\" href=\"" . $path . Themes::assetUrl('ui/semantic.min.css') . "\"/>
        <link rel=\"shortcut icon\" href=\"" . $path . Themes::assetUrl('images/favicon.png') . "\"/>
    </head>
    <body class=\"notup2date pushable\">
        <div class=\"pusher\">
            <div id=\"main\" class=\"ui container\">
                <div class=\"ui basic segment\">
                    <div class=\"ui basic center aligned fitted segment\">
                        <img width=\"200\" src=\"" . $path . Themes::assetUrl('images/galette.webp') . "\" alt=\"\"/>
                    </div>
                    <div class=\"ui center aligned message\">" . $contents['body'] . "</div>
                </div>
            </div>
        </div>
    </body>
</html>";
    }

    /**
     * Displays maintenance page
     *
     * @param Request $request PSR7 request
     */
    private function maintenancePage(Request $request): string
    {
        $contents = [];
        $contents['title'] = _T("Galette is currently under maintenance!");
        $contents['body'] = "<h1>" . $contents['title'] . "</h1>
            <p>" . _T("The Galette instance you are requesting is currently under maintenance. Please come back later.") . "</p>";
        return $this->renderPage($request, $contents);
    }

    /**
     * Displays needs update page
     *
     * @param Request $request PSR7 request
     */
    private function needsUpdatePage(Request $request): string
    {
        $contents = [];
        $contents['title'] = _T("Galette needs update!");
        $contents['body'] = "<h1>" . $contents['title'] . "</h1>
            <p>" . _T("Your Galette database is not present, or not up to date.") . "</p>
            <p><em>" . _T("Please run install or upgrade procedure (check the documentation)") . "</em></p>";
        return $this->renderPage($request, $contents);
    }
}
