<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Core\AuthThrottle;
use Galette\Core\Galette;
use Galette\Tests\GaletteRoutingTestCase;

/**
 * Logging in while Galette is under maintenance
 *
 * GALETTE_MODE cannot change during a test run; the mode is read from the
 * container, which is set to maintenance here.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MaintenanceLoginTest extends GaletteRoutingTestCase
{
    protected int $seed = 20261221103000;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->container->set('galette.mode', Galette::MODE_MAINT);
    }

    /**
     * Build a login request
     *
     * @param string $login    Login
     * @param string $password Password
     */
    private function loginRequest(string $login, string $password): \Slim\Psr7\Request
    {
        return $this->createRequest('dologin', [], 'POST')
            ->withParsedBody(['login' => $login, 'password' => $password]);
    }

    /**
     * The login page says that only the super administrator can log in, and
     * offers no password recovery
     */
    public function testLoginPageWarns(): void
    {
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_PHPMAIL;
        $this->preferences->pref_galette_url = 'https://galette.example.org';

        $test_response = $this->app->handle($this->createRequest('login'));
        $body = (string)$test_response->getBody();

        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString(
            'Galette is currently under maintenance, only the super administrator can log in.',
            $body
        );
        $this->assertStringNotContainsString('password-lost', $body);
        $this->expectFlashData([]);
    }

    /**
     * The super administrator logs in
     */
    public function testSuperAdminLogsIn(): void
    {
        $test_response = $this->app->handle(
            $this->loginRequest($this->preferences->pref_admin_login, 'admin')
        );

        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertTrue($this->login->isLogged());
        $this->assertTrue($this->login->isSuperAdmin());
        $this->flash_data = [];
    }

    /**
     * Any other account is refused, even with the right password, before its
     * credentials are checked: nothing is counted against it
     */
    public function testOtherAccountsAreRefused(): void
    {
        $member = $this->createMember($this->dataAdherentOne());

        $test_response = $this->app->handle($this->loginRequest(self::notNull($member->login), 'J^B-()f7kWz'));

        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('login'),
            ['loginfault' => ['Galette is currently under maintenance, only the super administrator can log in.']]
        );
        $this->assertFalse($this->login->isLogged());
        $this->expectNoLogEntry();

        //an unknown account gets the very same answer
        $test_response = $this->app->handle($this->loginRequest('nobody-' . $this->seed, 'whatever'));

        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('login'),
            ['loginfault' => ['Galette is currently under maintenance, only the super administrator can log in.']]
        );
        $this->assertFalse($this->login->isLogged());

        $throttle = $this->container->get(AuthThrottle::class);
        $this->assertSame(0, $throttle->getRetryDelay(self::notNull($member->login)));
    }
}
