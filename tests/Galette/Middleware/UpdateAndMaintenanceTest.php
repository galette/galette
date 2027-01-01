<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Middleware;

use Galette\Core\I18n;
use Galette\Middleware\UpdateAndMaintenance;
use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Interfaces\RouteInterface;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Slim\Routing\RouteContext;
use Slim\Routing\RouteParser;

/**
 * Maintenance and update middleware tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UpdateAndMaintenanceTest extends GaletteTestCase
{
    /**
     * Run the middleware on a request
     *
     * @param int     $mode       UpdateAndMaintenance::MAINTENANCE or NEED_UPDATE
     * @param string  $path       Requested path
     * @param ?string $route_name Name of the resolved route, if any
     */
    private function handle(int $mode, string $path, ?string $route_name): ResponseInterface
    {
        $request = new Request(
            method: 'GET',
            uri: (new UriFactory())->createUri('https://galette.example.org' . $path),
            headers: new Headers(),
            cookies: [],
            serverParams: [],
            body: (new StreamFactory())->createStream()
        );

        if ($route_name !== null) {
            $route = $this->createStub(RouteInterface::class);
            $route->method('getName')->willReturn($route_name);
            $request = $request->withAttribute(RouteContext::ROUTE, $route);
        }

        $handler = new class implements RequestHandlerInterface {
            /**
             * Serve the page, with a status the maintenance page never uses
             *
             * @param ServerRequestInterface $request PSR7 request
             */
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response())->withStatus(204);
            }
        };

        $middleware = new UpdateAndMaintenance(
            $this->container->get(I18n::class),
            $this->container->get(RouteParser::class),
            $mode
        );
        return $middleware($request, $handler);
    }

    /**
     * Routes the super administrator needs to log in
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function loginRoutesProvider(): array
    {
        return [
            'login page' => ['/login', 'login'],
            'login page with a redirection' => ['/login/dashboard', 'login'],
            'login form' => ['/login', 'dologin'],
            'second factor challenge' => ['/two-factor', 'two-factor'],
            'second factor form' => ['/two-factor', 'do-two-factor'],
            'logout' => ['/logout', 'logout'],
            'logo' => ['/logo', 'logo'],
            'local file' => ['/local/galette_local.css', 'localFile'],
        ];
    }

    /**
     * Under maintenance, the routes needed to log in are served
     *
     * @param string $path       Requested path
     * @param string $route_name Route name
     */
    #[DataProvider('loginRoutesProvider')]
    public function testLoginRoutesAreServedUnderMaintenance(string $path, string $route_name): void
    {
        $response = $this->handle(UpdateAndMaintenance::MAINTENANCE, $path, $route_name);
        //the page itself answered, not the maintenance one
        $this->assertSame(204, $response->getStatusCode());
    }

    /**
     * Under maintenance, anything else shows the maintenance page
     */
    public function testOtherRoutesShowTheMaintenancePage(): void
    {
        foreach (
            [
                ['/', 'slash'],
                ['/dashboard', 'dashboard'],
                ['/password-lost', 'password-lost'],
                ['/two-factor/manage', 'two-factor-manage'],
                ['/members/public', 'publicList'],
            ] as [$path, $route_name]
        ) {
            $response = $this->handle(UpdateAndMaintenance::MAINTENANCE, $path, $route_name);
            $this->assertSame(503, $response->getStatusCode(), $route_name);
            $this->assertStringContainsString(
                _T("Galette is currently under maintenance!"),
                (string)$response->getBody()
            );
        }

        //no resolved route: nothing to let through
        $response = $this->handle(UpdateAndMaintenance::MAINTENANCE, '/login', route_name: null);
        $this->assertSame(503, $response->getStatusCode());
    }

    /**
     * When the database needs an update, nobody can log in, not even the
     * super administrator
     */
    public function testLoginIsNotServedWhenAnUpdateIsNeeded(): void
    {
        $response = $this->handle(UpdateAndMaintenance::NEED_UPDATE, '/login', 'login');
        $this->assertSame(503, $response->getStatusCode());
        $this->assertStringContainsString(
            _T("Galette needs update!"),
            (string)$response->getBody()
        );
        //nothing to log in to
        $this->assertStringNotContainsString('/login', (string)$response->getBody());
    }

    /**
     * The maintenance page suits phones, and leads the super administrator to
     * the login page
     */
    public function testMaintenancePageContents(): void
    {
        $body = (string)$this->handle(UpdateAndMaintenance::MAINTENANCE, '/', 'slash')->getBody();
        $this->assertStringContainsString('<meta name="viewport"', $body);
        $this->assertStringContainsString(
            'href="' . $this->container->get(RouteParser::class)->urlFor('login') . '"',
            $body
        );
        $this->assertStringContainsString('ui/semantic.min.css', $body);
        $this->assertStringNotContainsString('.rtl.', $body);
        $this->assertStringNotContainsString('dir="rtl"', $body);
    }

    /**
     * Right to left languages have their own stylesheet
     */
    public function testMaintenancePageRightToLeft(): void
    {
        $i18n = $this->container->get(I18n::class);
        $lang = $i18n->getID();
        try {
            $i18n->changeLanguage('ar');
            $body = (string)$this->handle(UpdateAndMaintenance::MAINTENANCE, '/', 'slash')->getBody();
        } finally {
            $i18n->changeLanguage($lang);
        }
        $this->assertStringContainsString('dir="rtl"', $body);
        $this->assertStringContainsString('ui/semantic.rtl.min.css', $body);
        $this->assertStringNotContainsString('ui/semantic.min.css', $body);
    }
}
