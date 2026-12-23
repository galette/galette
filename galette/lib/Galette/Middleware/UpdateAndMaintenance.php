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
     * @param Request                            $request  PSR7 request
     * @param array{title: string, body: string} $contents Title as text, body as HTML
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

        $title = htmlspecialchars($contents['title'], ENT_QUOTES);
        $logo = $path . Themes::assetUrl('images/galette.webp');
        $favicon = $path . Themes::assetUrl('images/favicon.png');

        return '<!DOCTYPE html>
<html class="public_page" lang="' . $this->i18n->getWebID() . '"' . ($this->i18n->isRTL() ? ' dir="rtl"' : '') . '>
    <head>
        <title>' . $title . '</title>
        <meta charset="UTF-8"/>
        <meta name="viewport" content="width=device-width"/>
' . $this->getStylesheets($path) . '
        <link rel="shortcut icon" href="' . $favicon . '"/>
    </head>
    <body class="front-page service-page pushable">
        <main class="pusher">
            <div id="main" class="ui text container">
                <section class="vertically centered">
                    <div class="ui basic center aligned fitted segment">
                        <img width="200" class="logo" src="' . $logo . '" alt="Galette"/>
                    </div>
                    <h1 class="ui block center aligned header">' . $title . '</h1>
                    <div class="main-content">
                        <div class="ui segment">' . $contents['body'] . '</div>
                    </div>
                </section>
            </div>
        </main>
    </body>
</html>';
    }

    /**
     * Get links to the stylesheets, light or dark as the device is
     *
     * Nobody is logged in and the database may be missing: there is no choice
     * from a member to follow.
     *
     * @param string $path Base path, with an ending /
     */
    private function getStylesheets(string $path): string
    {
        $suffix = ($this->i18n->isRTL() ? '.rtl' : '') . '.min.css';
        $light = 'ui/semantic' . $suffix;
        $dark = 'ui/semantic.dark' . $suffix;
        $link = static fn(string $asset, string $media): string
            => '        <link rel="stylesheet" type="text/css" href="' . $path . Themes::assetUrl($asset) . '"' . $media . '/>';

        //a theme without a dark stylesheet keeps its light one
        if (!Themes::hasAsset($dark, fallback: false)) {
            return $link($light, '');
        }
        return $link($light, ' media="(prefers-color-scheme: light)"') . "\n"
            . $link($dark, ' media="(prefers-color-scheme: dark)"');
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
        $contents['body'] = '<p>'
            . _T("The Galette instance you are requesting is currently under maintenance. Please come back later.")
            . '</p>
            <p><a class="service-login" href="' . $this->routeParser->urlFor('login') . '">'
            . _T("Log in as super administrator") . '</a></p>';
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
        $contents['body'] = '<p>' . _T("Your Galette database is not present, or not up to date.") . '</p>
            <p><em>' . _T("Please run install or upgrade procedure (check the documentation)") . '</em></p>';
        return $this->renderPage($request, $contents);
    }
}
