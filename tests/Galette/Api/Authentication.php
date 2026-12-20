<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Api;

use Galette\Api\Middleware\TokenAuthentication;
use Galette\Core\AuthThrottle;
use Galette\Tests\GaletteApiTestCase;
use Safe\DateTimeImmutable;

/**
 * API authentication tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Authentication extends GaletteApiTestCase
{
    protected int $seed = 20261217113000;

    /**
     * The whole API answers 404 while its flag is off
     */
    public function testDisabled(): void
    {
        $this->buildApi(enabled: false);
        $token = $this->createToken((int)$this->getMemberOne()->id);

        $problem = $this->assertProblem($this->apiRequest('/me', $token), 404);
        $this->assertSame('Not Found', $problem['title']);
        $this->assertProblem($this->apiRequest('/members', $token), 404);
    }

    /**
     * The API only answers when both its flag and its setting are on
     */
    public function testActivation(): void
    {
        $this->assertFalse((new \Galette\Core\Preferences($this->zdb))->pref_api_enabled);
        $token = $this->createToken((int)$this->getMemberOne()->id);

        foreach ([[false, false, 404], [false, true, 404], [true, false, 403], [true, true, 200]] as [$flag, $setting, $expected]) {
            $this->buildApi(enabled: $flag, setting: $setting);
            foreach (['/me', '/openapi.json', '/explorer'] as $path) {
                $this->assertSame(
                    $expected,
                    $this->apiRequest($path, $token)->getStatusCode(),
                    sprintf('%s, flag %d, setting %d', $path, $flag, $setting)
                );
            }
        }
    }

    /**
     * Tokens are not even looked at while the API is disabled, and are good once it is back
     */
    public function testDisabledSetting(): void
    {
        $this->buildApi(setting: false);
        $token = $this->createToken((int)$this->getMemberOne()->id);

        $response = $this->apiRequest('/me', $token);
        $problem = $this->assertProblem($response, 403);
        $this->assertSame('The API is disabled on this instance.', $problem['detail']);
        //published: applications tell it from a missing right with this value
        $this->assertSame('tag:galette.eu,2026:api-disabled', $problem['type']);
        $this->assertSame('API disabled', $problem['title']);
        $this->assertFalse($response->hasHeader('WWW-Authenticate'));
        $this->assertNull(
            self::notNull(\Galette\Entity\ApiToken::findByToken($this->zdb, $token))->getLastUsedDate()
        );

        //neither a missing token nor guesses make a difference
        $this->assertProblem($this->apiRequest('/me'), 403);
        for ($i = 0; $i <= TokenAuthentication::MAX_FAILURES; ++$i) {
            $this->assertProblem($this->apiRequest('/me', 'gal_' . str_repeat('d', 43)), 403);
        }
        $this->assertSame([], (new AuthThrottle($this->zdb, $this->preferences))->getLocks());
        $this->assertProblem($this->apiRequest('/nothing-here', $token), 403);

        $this->setApiEnabled(enabled: true);
        $this->assertSame(200, $this->apiRequest('/me', $token)->getStatusCode());
    }

    /**
     * A bearer token is required
     */
    public function testMissingToken(): void
    {
        $this->buildApi();

        $response = $this->apiRequest('/me');
        $problem = $this->assertProblem($response, 401);
        $this->assertStringStartsWith('A bearer token is required.', $problem['detail']);
        $this->assertSame('Bearer realm="galette"', $response->getHeaderLine('WWW-Authenticate'));

        //not a bearer one
        $response = $this->apiRequest('/me', headers: ['Authorization' => 'Basic YWRtaW46YWRtaW4=']);
        $this->assertProblem($response, 401);

        //a missing token is not a guess: nothing counted
        $this->assertSame([], (new AuthThrottle($this->zdb, $this->preferences))->getLocks());
    }

    /**
     * Unknown and expired tokens are refused
     */
    public function testInvalidToken(): void
    {
        $this->buildApi();
        $member = $this->getMemberOne();

        $response = $this->apiRequest('/me', 'gal_' . str_repeat('a', 43));
        $problem = $this->assertProblem($response, 401);
        $this->assertSame('Invalid or expired token.', $problem['detail']);
        $this->assertSame(
            'Bearer realm="galette", error="invalid_token"',
            $response->getHeaderLine('WWW-Authenticate')
        );

        $token = $this->createToken((int)$member->id, expiration: new DateTimeImmutable('+1 hour'));
        $update = $this->zdb->update(\Galette\Entity\ApiToken::TABLE);
        $update->set(['expiration_date' => date('Y-m-d H:i:s', time() - 1)]);
        $this->zdb->execute($update);
        //more times than invalid tokens are accepted: an expired one is not a guess
        for ($i = 0; $i <= TokenAuthentication::MAX_FAILURES; ++$i) {
            $this->assertProblem($this->apiRequest('/me', $token), 401);
        }
        $this->assertSame([], (new AuthThrottle($this->zdb, $this->preferences))->getLocks());
    }

    /**
     * Too many invalid tokens from an address are refused for a while, valid ones still work
     */
    public function testThrottled(): void
    {
        $this->buildApi();
        $token = $this->createToken((int)$this->getMemberOne()->id);

        for ($i = 0; $i < TokenAuthentication::MAX_FAILURES; ++$i) {
            $this->assertProblem($this->apiRequest('/me', 'gal_' . str_repeat('b', 43)), 401);
        }

        $response = $this->apiRequest('/me', 'gal_' . str_repeat('c', 43));
        $this->assertProblem($response, 429);
        $this->assertGreaterThan(0, (int)$response->getHeaderLine('Retry-After'));

        //other clients behind the same address go on
        $this->assertSame(200, $this->apiRequest('/me', $token)->getStatusCode());

        $locks = (new AuthThrottle($this->zdb, $this->preferences))->getLocks();
        $this->assertCount(1, $locks);
        $this->assertSame(AuthThrottle::SCOPE_API_TOKEN_IP, $locks[0]['scope']);
        $this->assertSame('127.0.0.1', $locks[0]['address']);
    }

    /**
     * A token limited to some addresses is refused from others
     */
    public function testAllowedAddresses(): void
    {
        $this->buildApi();
        $id_adh = (int)$this->getMemberOne()->id;
        $token = $this->createToken($id_adh, addresses: '192.0.2.0/24 2001:db8::/32');
        $id_token = self::notNull(\Galette\Entity\ApiToken::findByToken($this->zdb, $token))->getId();

        foreach (['192.0.2.10', '::ffff:192.0.2.10', '2001:db8::1'] as $address) {
            $_SERVER['REMOTE_ADDR'] = $address;
            $this->assertSame(200, $this->apiRequest('/me', $token)->getStatusCode(), $address);
        }

        $update = $this->zdb->update(\Galette\Entity\ApiToken::TABLE);
        $update->set(['last_used_date' => null])->where([\Galette\Entity\ApiToken::PK => $id_token]);
        $this->zdb->execute($update);

        $_SERVER['REMOTE_ADDR'] = '198.51.100.1';
        $problem = $this->assertProblem($this->apiRequest('/me', $token), 403);
        $this->assertSame('Token cannot be used from this address.', $problem['detail']);
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'API token #' . $id_token . ' refused from address 198.51.100.1'
        );
        $stored = self::notNull(\Galette\Entity\ApiToken::findByToken($this->zdb, $token));
        $this->assertNull($stored->getLastUsedDate());

        //the token is a valid one: nothing counted
        $this->assertSame([], (new AuthThrottle($this->zdb, $this->preferences))->getLocks());

        //a client cannot choose its address: the header is ignored unless proxies are configured
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '192.0.2.10';
        try {
            $this->assertProblem($this->apiRequest('/me', $token), 403);
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                'API token #' . $id_token . ' refused from address 198.51.100.1'
            );
        } finally {
            unset($_SERVER['HTTP_X_FORWARDED_FOR']);
        }
    }

    /**
     * Tokens of inactive members are refused
     */
    public function testInactiveMember(): void
    {
        $this->buildApi();
        $member = $this->getMemberOne();
        $token = $this->createToken((int)$member->id);

        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update->set(['activite_adh' => $this->zdb->boolValue(value: false)])
            ->where([\Galette\Entity\Adherent::PK => $member->id]);
        $this->zdb->execute($update);

        $this->assertProblem($this->apiRequest('/me', $token), 401);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'API token owner #' . $member->id . ' is inactive');
    }

    /**
     * Writing requires the write scope, no token has it for now
     *
     * No route writes yet: the middleware is called directly.
     */
    public function testWriteScope(): void
    {
        $this->buildApi();
        $token = $this->createToken((int)$this->getMemberOne()->id);

        $middleware = $this->api_container->get(TokenAuthentication::class);
        $handler = new class implements \Psr\Http\Server\RequestHandlerInterface {
            /**
             * Answer with no content
             *
             * @param \Psr\Http\Message\ServerRequestInterface $request Request
             */
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                return new \Slim\Psr7\Response(204);
            }
        };
        $factory = new \Slim\Psr7\Factory\ServerRequestFactory();

        $request = $factory->createServerRequest('GET', '/api/v1/me')
            ->withHeader('Authorization', 'Bearer ' . $token);
        $this->assertSame(204, $middleware->process($request, $handler)->getStatusCode());

        $response = $middleware->process($request->withMethod('POST'), $handler);
        $this->assertProblem($response, 403);
        $this->assertSame(
            'Bearer realm="galette", error="insufficient_scope", scope="write"',
            $response->getHeaderLine('WWW-Authenticate')
        );
    }

    /**
     * Unknown routes and methods answer problems too
     */
    public function testNotFound(): void
    {
        $this->buildApi();
        $token = $this->createToken((int)$this->getMemberOne()->id);

        $this->assertProblem($this->apiRequest('/nothing-here', $token), 404);
        $this->assertProblem($this->apiRequest('/members/abc', $token), 404);
        $response = $this->apiRequest('/me', $token, 'DELETE');
        $this->assertProblem($response, 405);
    }

    /**
     * The API runs without any session started
     */
    public function testWithoutSession(): void
    {
        $member = $this->getMemberOne();
        $token = $this->createToken((int)$member->id);

        $session = $_SESSION;
        unset($_SESSION);
        try {
            $this->buildApi();
            $this->assertSame(200, $this->apiRequest('/me', $token)->getStatusCode());
        } finally {
            $_SESSION = $session;
        }
    }

    /**
     * Last use is recorded, and a member logged in for the request only
     */
    public function testLastUse(): void
    {
        $this->buildApi();
        $member = $this->getMemberOne();
        $token = $this->createToken((int)$member->id);

        $session = $_SESSION;
        $this->assertSame(200, $this->apiRequest('/me', $token)->getStatusCode());
        $stored = self::notNull(\Galette\Entity\ApiToken::findByToken($this->zdb, $token));
        $this->assertNotNull($stored->getLastUsedDate());

        //the web side is not affected
        $this->assertFalse($this->login->isLogged());
        $this->assertSame($session, $_SESSION);
    }
}
