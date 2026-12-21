<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\OAuth;

use Galette\Console\GaletteApplication;
use Galette\Core\PhpExtensions;
use Galette\OAuth\ServerFactory;
use Galette\Tests\GaletteRoutingTestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Applications, and signing in on other sites, do not exist without the PHP
 * extension they need
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class WithoutOpenSsl extends GaletteRoutingTestCase
{
    /**
     * Set up tests: routes are declared while the application is built
     */
    public function setUp(): void
    {
        PhpExtensions::pretendMissing(ServerFactory::EXTENSION);
        parent::setUp();
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        PhpExtensions::pretendMissing();
        parent::tearDown();
    }

    /**
     * No address answers
     */
    public function testRoutes(): void
    {
        $this->assertFalse(ServerFactory::isAvailable());
        $this->preferences->pref_openid_enabled = true;
        $this->preferences->pref_api_enabled = true;
        $this->assertTrue($this->preferences->store());

        foreach (['oauthClients', 'oauthAuthorize', 'connectedApplications', 'openid.configuration', 'oauth.token'] as $name) {
            try {
                $this->routeparser->urlFor($name);
                $this->fail($name . ' is declared');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($name, $e->getMessage());
            }
        }

        $factory = new ServerRequestFactory();
        foreach (
            [
                ['GET', '/.well-known/openid-configuration'],
                ['GET', '/oauth/keys'],
                ['POST', '/oauth/token'],
                ['POST', '/oauth/revoke'],
            ] as [$method, $path]
        ) {
            $response = $this->app->handle($factory->createServerRequest($method, $path));
            $this->assertSame(404, $response->getStatusCode(), $path);
        }

        $this->logSuperAdmin();
        $response = $this->app->handle($factory->createServerRequest('GET', '/oauth/authorize'));
        $this->assertSame(404, $response->getStatusCode());
        $response = $this->app->handle($factory->createServerRequest('GET', '/oauth/clients'));
        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * Neither menus nor settings offer them
     */
    public function testInterface(): void
    {
        $this->preferences->pref_openid_enabled = true;
        $this->preferences->pref_api_enabled = true;
        $this->assertTrue($this->preferences->store());

        $this->logSuperAdmin();
        $response = $this->app->handle($this->createRequest('preferences'));
        $this->expectOK($response);
        $body = (string)$response->getBody();
        //menus
        $this->assertStringContainsString('href="' . $this->routeparser->urlFor('allApiTokens') . '"', $body);
        $this->assertStringNotContainsString('/oauth/clients', $body);
        //settings
        $this->assertStringContainsString('id="pref_api_enabled"', $body);
        $this->assertStringNotContainsString('pref_openid_enabled', $body);
    }

    /**
     * The login page does not look for a pending authorization
     */
    public function testLoginPage(): void
    {
        $this->session->urlRedirect = '/oauth/authorize?client_id=any';
        $response = $this->app->handle($this->createRequest('login'));
        $this->expectOK($response);
    }

    /**
     * Their commands are not there
     */
    public function testCommands(): void
    {
        $application = new GaletteApplication(GALETTE_ROOT);
        $application->init($this->container, $this->app, $this->app->getRouteCollector());
        $this->assertTrue($application->has('galette:api:enable'));
        foreach (['galette:openid:enable', 'galette:openid:disable', 'galette:oauth:key:rotate', 'galette:oauth:import-plugin'] as $name) {
            $this->assertFalse($application->has($name), $name);
        }
    }
}
