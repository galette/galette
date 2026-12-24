<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\OAuth;

use Galette\Core\AuthThrottle;
use Galette\Core\Csp;
use Galette\Core\SlimApp;
use Galette\Core\TwoFactorAuth;
use Galette\Core\SecretBox;
use Galette\Entity\ApiToken;
use Galette\Entity\OAuthClient;
use Galette\OAuth\Actions\AbstractOAuthAction;
use Galette\OAuth\PostedAuthorization;
use Galette\OAuth\Repositories\AuthCodeRepository;
use Galette\OAuth\Repositories\RefreshTokenRepository;
use Galette\Tests\GaletteApiTestCase;
use Psr\Http\Message\ResponseInterface;

use function Safe\mkdir;
use function Safe\parse_url;
use function Safe\rmdir;
use function Safe\unlink;

/**
 * Access of third party applications, from the consent page to the API
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class AuthorizationCodeFlow extends GaletteApiTestCase
{
    private const string MOBILE = 'galette-mobile';
    private const string MOBILE_URI = 'eu.galette:/oauth';
    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    protected int $seed = 20261218230000;

    /**
     * Build both applications
     */
    private function build(): void
    {
        $this->buildApi();
    }

    /**
     * Log member one in
     */
    private function logMemberOne(): int
    {
        $member = $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        return self::notNull($member->id);
    }

    /**
     * Parameters of a valid authorization request
     *
     * @param array<string, ?string> $changes Parameters to change, null to remove one
     *
     * @return array<string, string>
     */
    private function params(array $changes = []): array
    {
        return array_filter(
            $changes + [
                'response_type' => 'code',
                'client_id' => self::MOBILE,
                'redirect_uri' => self::MOBILE_URI,
                'state' => 'some-state',
                'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, binary: true)), '+/', '-_'), '='),
                'code_challenge_method' => 'S256'
            ],
            static fn(?string $value): bool => $value !== null
        );
    }

    /**
     * Call the consent page
     *
     * @param array<string, string>  $params Query parameters
     * @param ?array<string, string> $post   Answer, null to display the page
     */
    private function consent(array $params, ?array $post = null): ResponseInterface
    {
        $uri = (new \Slim\Psr7\Factory\UriFactory())->createUri(
            $this->routeparser->urlFor('oauthAuthorize', [], $params)
        );
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())
            ->createServerRequest($post === null ? 'GET' : 'POST', $uri);
        if ($post !== null) {
            //the page was displayed for whoever is logged in, unless told otherwise
            $request = $request->withParsedBody($post + ['member_id' => (string)$this->login->id]);
        }
        return $this->app->handle($request);
    }

    /**
     * Authorize an application
     *
     * @param array<string, ?string> $changes Parameters to change
     *
     * @return string Authorization code
     */
    private function getCode(array $changes = []): string
    {
        $params = $this->params($changes);
        $response = $this->consent($params, ['authorize' => '1']);
        $this->assertSame(302, $response->getStatusCode(), (string)$response->getBody());
        $location = $response->getHeaderLine('Location');
        $this->assertStringStartsWith($params['redirect_uri'] . '?', $location);
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('some-state', $query['state']);
        $this->assertIsString($query['code']);
        return $query['code'];
    }

    /**
     * Post to an OAuth endpoint of the API
     *
     * @param string                $path Path
     * @param array<string, string> $post Parameters
     * @param string                $auth Credentials sent with HTTP Basic authentication, if any
     */
    private function post(string $path, array $post, string $auth = ''): ResponseInterface
    {
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())
            ->createServerRequest('POST', '/oauth/' . $path)
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody((new \Slim\Psr7\Factory\StreamFactory())->createStream(http_build_query($post)));
        if ($auth !== '') {
            $request = $request->withHeader('Authorization', 'Basic ' . base64_encode($auth));
        }
        $response = $this->api->handle($request);
        $this->assertDocumented('POST', '/oauth/' . $path, $response);
        return $response;
    }

    /**
     * Exchange a code
     *
     * @param string                $code    Code
     * @param array<string, string> $changes Parameters to change
     */
    private function exchange(string $code, array $changes = []): ResponseInterface
    {
        return $this->post('token', $changes + [
            'grant_type' => 'authorization_code',
            'client_id' => self::MOBILE,
            'redirect_uri' => self::MOBILE_URI,
            'code_verifier' => self::VERIFIER,
            'code' => $code
        ]);
    }

    /**
     * Refresh tokens
     *
     * @param string $token Refresh token
     */
    private function refresh(string $token): ResponseInterface
    {
        return $this->post('token', [
            'grant_type' => 'refresh_token',
            'client_id' => self::MOBILE,
            'refresh_token' => $token
        ]);
    }

    /**
     * Assert an OAuth endpoint refused a request
     *
     * @param ResponseInterface $response Response
     * @param int               $status   Expected status
     * @param string            $error    Expected error
     */
    private function assertRefused(ResponseInterface $response, int $status, string $error): void
    {
        $this->assertSame($status, $response->getStatusCode(), (string)$response->getBody());
        $this->assertSame($error, $this->decode($response)['error']);
    }

    /**
     * Count rows of a table
     *
     * @param string $table Table
     */
    private function countRows(string $table): int
    {
        return (int)$this->zdb->dbal->fetchOne('SELECT COUNT(*) FROM ' . PREFIX_DB . $table);
    }

    /**
     * Make codes and refresh tokens used so far look like they were a minute ago
     */
    private function ageUsedTokens(): void
    {
        $date = date('Y-m-d H:i:s', time() - 60);
        $this->zdb->dbal->executeStatement(
            'UPDATE ' . PREFIX_DB . RefreshTokenRepository::TABLE . ' SET expiration_date = ? WHERE id_token IS NULL',
            [$date]
        );
        $this->zdb->dbal->executeStatement(
            'UPDATE ' . PREFIX_DB . AuthCodeRepository::TABLE . ' SET used_date = ? WHERE used_date IS NOT NULL',
            [$date]
        );
    }

    /**
     * Count refresh tokens that have not been used
     */
    private function countUsableRefreshTokens(): int
    {
        return (int)$this->zdb->dbal->fetchOne(
            'SELECT COUNT(*) FROM ' . PREFIX_DB . RefreshTokenRepository::TABLE . ' WHERE id_token IS NOT NULL'
        );
    }

    /**
     * Count authorization codes that have not been used
     */
    private function countUsableCodes(): int
    {
        return (int)$this->zdb->dbal->fetchOne(
            'SELECT COUNT(*) FROM ' . PREFIX_DB . AuthCodeRepository::TABLE . ' WHERE family IS NULL'
        );
    }

    /**
     * The mobile application signs a member in, refreshes, and signs out
     */
    public function testFlow(): void
    {
        $this->build();
        $id = $this->logMemberOne();

        $response = $this->consent($this->params());
        $body = (string)$response->getBody();
        $this->assertSame(200, $response->getStatusCode(), $body);
        $this->assertStringContainsString('<strong>Galette Mobile</strong>', $body);
        $this->assertStringContainsString(self::MOBILE_URI, $body);
        //or browsers would block the way back to the application
        $this->assertStringContainsString(
            "form-action 'self' eu.galette:",
            $this->container->get(Csp::class)->getFullPolicy()
        );

        $code = $this->getCode();
        $response = $this->exchange($code);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $tokens = $this->decode($response);
        $this->assertMatchesRegularExpression('/^gal_[A-Za-z0-9_-]{43}$/', $tokens['access_token']);
        $this->assertEqualsWithDelta(3600, $tokens['expires_in'], 5);

        $response = $this->apiRequest('/me', $tokens['access_token']);
        $this->assertSame(200, $response->getStatusCode());
        $me = $this->decode($response);
        $this->assertSame($id, $me['data']['id']);
        $this->assertSame('Galette Mobile', $me['meta']['token']['name']);
        $this->assertSame([ApiToken::SCOPE_READ], $me['meta']['token']['scopes']);

        //a code is used once
        $this->assertRefused($this->exchange($code), 400, 'invalid_grant');

        $response = $this->refresh($tokens['refresh_token']);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $refreshed = $this->decode($response);
        $this->assertProblem($this->apiRequest('/me', $tokens['access_token']), 401);
        $this->assertSame(200, $this->apiRequest('/me', $refreshed['access_token'])->getStatusCode());
        $this->assertCount(1, ApiToken::getList($this->zdb, $id));

        //so is a refresh token
        $this->assertRefused($this->refresh($tokens['refresh_token']), 400, 'invalid_grant');
        $this->assertSame(200, $this->apiRequest('/me', $refreshed['access_token'])->getStatusCode());

        //another application cannot revoke it
        $other = $this->storeClient(confidential: false);
        $revoke = ['token' => $refreshed['access_token'], 'client_id' => $other->getClientId()];
        $this->assertSame(200, $this->post('revoke', $revoke)->getStatusCode());
        $this->assertCount(1, ApiToken::getList($this->zdb, $id));

        $revoke['client_id'] = self::MOBILE;
        $this->assertSame(200, $this->post('revoke', $revoke)->getStatusCode());
        $this->assertCount(0, ApiToken::getList($this->zdb, $id));
        $this->assertSame(0, $this->countUsableRefreshTokens());
        $this->assertProblem($this->apiRequest('/me', $refreshed['access_token']), 401);
        $this->assertRefused($this->refresh($refreshed['refresh_token']), 400, 'invalid_grant');
        //nothing left is not an error
        $this->assertSame(200, $this->post('revoke', $revoke)->getStatusCode());
    }

    /**
     * Revoking the access from the interface also stops refreshes
     */
    public function testRevokedByMember(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $tokens = $this->decode($this->exchange($this->getCode()));

        $list = ApiToken::getList($this->zdb, $id);
        $this->assertCount(1, $list);
        $token = self::notNull(array_shift($list));
        $this->assertTrue($token->isFromApplication());
        $this->assertTrue($token->delete());
        $this->assertProblem($this->apiRequest('/me', $tokens['access_token']), 401);
        $this->assertRefused($this->refresh($tokens['refresh_token']), 400, 'invalid_grant');
    }

    /**
     * Presenting a refresh token already used revokes the access it belonged to, and only that one
     */
    public function testRefreshTokenReplay(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $other = $this->decode($this->exchange($this->getCode()));
        $stolen = $this->decode($this->exchange($this->getCode()));
        $tokens = $this->decode($this->refresh($stolen['refresh_token']));
        $tokens = $this->decode($this->refresh($tokens['refresh_token']));
        $this->assertSame(ApiToken::SCOPE_READ, $tokens['scope']);

        //a request sent twice is only refused
        $this->assertRefused($this->refresh($stolen['refresh_token']), 400, 'invalid_grant');
        $this->assertCount(2, ApiToken::getList($this->zdb, $id));

        //refreshing in the meantime does not extend the delay
        $this->ageUsedTokens();
        $tokens = $this->decode($this->refresh($tokens['refresh_token']));
        $this->assertRefused($this->refresh($stolen['refresh_token']), 400, 'invalid_grant');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'a refresh token already used has been presented again');
        $this->assertProblem($this->apiRequest('/me', $tokens['access_token']), 401);
        $this->assertRefused($this->refresh($tokens['refresh_token']), 400, 'invalid_grant');
        $this->assertSame(200, $this->apiRequest('/me', $other['access_token'])->getStatusCode());
        $this->assertSame(200, $this->refresh($other['refresh_token'])->getStatusCode());
    }

    /**
     * A refresh token used long ago is no longer stored, and is still recognized
     */
    public function testForgottenRefreshToken(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $first = $this->decode($this->exchange($this->getCode()));
        $tokens = $this->decode($this->refresh($first['refresh_token']));
        $this->assertSame(2, $this->countRows(RefreshTokenRepository::TABLE));
        $this->ageUsedTokens();
        //also removes what is no longer needed
        $tokens = $this->decode($this->refresh($tokens['refresh_token']));
        $this->assertSame(2, $this->countRows(RefreshTokenRepository::TABLE));

        $this->assertRefused($this->refresh($first['refresh_token']), 400, 'invalid_grant');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'a refresh token already used has been presented again');
        $this->assertCount(0, ApiToken::getList($this->zdb, $id));
        $this->assertRefused($this->refresh($tokens['refresh_token']), 400, 'invalid_grant');
    }

    /**
     * An application may give back its refresh token rather than its access token
     */
    public function testRevokeRefreshToken(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $other = $this->decode($this->exchange($this->getCode()));
        $tokens = $this->decode($this->exchange($this->getCode()));

        //not the one of another application
        $client = $this->storeClient(confidential: false);
        $revoke = ['token' => $tokens['refresh_token'], 'client_id' => $client->getClientId()];
        $this->assertSame(200, $this->post('revoke', $revoke)->getStatusCode());
        $this->assertCount(2, ApiToken::getList($this->zdb, $id));

        $revoke['client_id'] = self::MOBILE;
        $this->assertSame(200, $this->post('revoke', $revoke)->getStatusCode());
        $this->assertProblem($this->apiRequest('/me', $tokens['access_token']), 401);
        $this->assertRefused($this->refresh($tokens['refresh_token']), 400, 'invalid_grant');
        $this->assertSame(200, $this->apiRequest('/me', $other['access_token'])->getStatusCode());

        //the answer to a refresh has been lost: the application only has the former token
        $this->refresh($other['refresh_token']);
        $revoke['token'] = $other['refresh_token'];
        $this->assertSame(200, $this->post('revoke', $revoke)->getStatusCode());
        $this->assertCount(0, ApiToken::getList($this->zdb, $id));

        foreach (['garbage', 'gal_' . str_repeat('a', 43)] as $garbage) {
            $this->assertSame(200, $this->post('revoke', ['token' => $garbage] + $revoke)->getStatusCode());
        }
    }

    /**
     * Once the encryption key has been replaced, a refresh token can still be given back, but is no longer good
     */
    public function testRevokeWithAnotherKey(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $first = $this->decode($this->exchange($this->getCode()));
        $tokens = $this->decode($this->exchange($this->getCode()));
        $refreshed = $this->decode($this->refresh($tokens['refresh_token']));
        $client = $this->storeClient(confidential: false);

        $dir = sys_get_temp_dir() . '/galette-oauth-key-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o700);
        $instances = new \ReflectionProperty(SecretBox::class, 'instances');
        $original = $instances->getValue();
        $instances->setValue(
            objectOrValue: null,
            value: [SecretBox::fromConfig()->getKeyFile() => new SecretBox($dir . '/' . SecretBox::KEY_FILE)]
        );
        try {
            $this->assertRefused($this->refresh($first['refresh_token']), 400, 'invalid_grant');

            //neither by another application, nor without its identifier
            $revoke = ['token' => $first['refresh_token'], 'client_id' => $client->getClientId()];
            $this->assertSame(200, $this->post('revoke', $revoke)->getStatusCode());
            $revoke['client_id'] = self::MOBILE;
            $altered = [
                explode('.', $first['refresh_token'])[1],
                str_repeat('a', 112) . '.' . explode('.', $first['refresh_token'])[1]
            ];
            foreach ($altered as $token) {
                $this->assertSame(200, $this->post('revoke', ['token' => $token] + $revoke)->getStatusCode());
            }
            $this->assertCount(2, ApiToken::getList($this->zdb, $id));

            $this->assertSame(200, $this->post('revoke', $revoke)->getStatusCode());
            $this->assertProblem($this->apiRequest('/me', $first['access_token']), 401);
            $this->assertSame(200, $this->apiRequest('/me', $refreshed['access_token'])->getStatusCode());

            //the answer to the last refresh has been lost: the application only has the former token
            $revoke['token'] = $tokens['refresh_token'];
            $this->assertSame(200, $this->post('revoke', $revoke)->getStatusCode());
            $this->assertCount(0, ApiToken::getList($this->zdb, $id));
        } finally {
            $instances->setValue(objectOrValue: null, value: $original);
            unlink($dir . '/' . SecretBox::KEY_FILE);
            rmdir($dir);
        }
    }

    /**
     * Refresh tokens given before they began with their identifier are still good
     */
    public function testFormerRefreshToken(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $former = fn(array $tokens): string => explode('.', $tokens['refresh_token'])[1];

        $tokens = $this->decode($this->exchange($this->getCode()));
        $response = $this->refresh($former($tokens));
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $revoke = ['token' => $former($this->decode($response)), 'client_id' => self::MOBILE];
        $this->assertSame(200, $this->post('revoke', $revoke)->getStatusCode());
        $this->assertCount(0, ApiToken::getList($this->zdb, $id));
    }

    /**
     * Presenting a code already used revokes the access it gave, even refreshed since, and only that one
     */
    public function testCodeReplay(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $other = $this->decode($this->exchange($this->getCode()));
        $code = $this->getCode();
        $tokens = $this->decode($this->exchange($code));
        $tokens = $this->decode($this->refresh($tokens['refresh_token']));

        //a page reloaded is only refused
        $this->assertRefused($this->exchange($code), 400, 'invalid_grant');
        $this->assertCount(2, ApiToken::getList($this->zdb, $id));

        //refreshing in the meantime does not extend the delay
        $this->ageUsedTokens();
        $tokens = $this->decode($this->refresh($tokens['refresh_token']));
        $this->assertRefused($this->exchange($code), 400, 'invalid_grant');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'an authorization code already used has been presented again');
        $this->assertProblem($this->apiRequest('/me', $tokens['access_token']), 401);
        $this->assertRefused($this->refresh($tokens['refresh_token']), 400, 'invalid_grant');
        $this->assertSame(200, $this->apiRequest('/me', $other['access_token'])->getStatusCode());
    }

    /**
     * Requests applications post are sent again as a link, answers of members are not
     */
    public function testPostedRequest(): void
    {
        $server = $_SERVER;
        $params = ['client_id' => 'cloud', 'scope' => 'openid email', 'state' => "a&b\r\nc"];
        try {
            foreach (['' => '/index.php', '/galette' => '/galette/index.php'] as $base => $script) {
                $_SERVER['SCRIPT_NAME'] = $script;
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_SERVER['REQUEST_URI'] = $base . '/oauth/authorize';
                $this->assertSame(
                    $base . '/oauth/authorize?client_id=cloud&scope=openid+email&state=a%26b%0D%0Ac',
                    PostedAuthorization::getLocation($_SERVER, $params + ['nested' => ['x']])
                );
                $this->assertNull(PostedAuthorization::getLocation($_SERVER, ['authorize' => '1']));

                $_SERVER['REQUEST_METHOD'] = 'GET';
                $this->assertNull(PostedAuthorization::getLocation($_SERVER, $params));

                $_SERVER['REQUEST_METHOD'] = 'POST';
                foreach (['/oauth/token', '/login'] as $path) {
                    $_SERVER['REQUEST_URI'] = $base . $path;
                    $this->assertNull(PostedAuthorization::getLocation($_SERVER, $params), $path);
                }
            }
        } finally {
            $_SERVER = $server;
        }
    }

    /**
     * Secrets cannot be guessed, whatever the endpoint
     */
    public function testWrongSecretsAreThrottled(): void
    {
        $this->build();
        $this->logMemberOne();
        $client = $this->storeClient(confidential: true);
        $post = ['client_id' => $client->getClientId(), 'client_secret' => 'wrong', 'token' => 'x', 'grant_type' => 'refresh_token'];
        for ($i = 0; $i < AbstractOAuthAction::MAX_FAILURES; ++$i) {
            $this->assertRefused($this->post($i % 2 === 0 ? 'token' : 'revoke', $post), 401, 'invalid_client');
        }
        foreach (['token', 'revoke'] as $path) {
            $response = $this->post($path, $post);
            $this->assertProblem($response, 429);
            $this->assertGreaterThan(0, (int)$response->getHeaderLine('Retry-After'));
        }

        //those who prove who they are, and other applications, go on
        $secret = ['client_secret' => self::notNull($client->getSecret())];
        $this->assertSame(200, $this->post('revoke', $secret + $post)->getStatusCode());
        $tokens = $this->decode($this->exchange($this->getCode()));
        $this->assertSame(200, $this->refresh($tokens['refresh_token'])->getStatusCode());

        $locks = (new AuthThrottle($this->zdb, $this->preferences))->getLocks();
        $this->assertCount(1, $locks);
        $this->assertSame(AuthThrottle::SCOPE_OAUTH_CLIENT_IP, $locks[0]['scope']);
        $this->assertSame('127.0.0.1', $locks[0]['address']);
    }

    /**
     * Turning an application off revokes what it has been given
     */
    public function testClientTurnedOff(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $tokens = $this->decode($this->exchange($this->getCode()));
        $code = $this->getCode();

        $client = self::notNull(OAuthClient::findByClientId($this->zdb, self::MOBILE));
        $this->assertTrue($client->setActive(active: false)->save());
        $this->assertCount(0, ApiToken::getList($this->zdb, $id));
        $this->assertProblem($this->apiRequest('/me', $tokens['access_token']), 401);
        $this->assertRefused($this->refresh($tokens['refresh_token']), 401, 'invalid_client');
        $this->assertRefused($this->exchange($code), 401, 'invalid_client');
        $this->assertSame(400, $this->consent($this->params())->getStatusCode());
    }

    /**
     * Who can use the application is checked each time the API is called
     */
    public function testAccessLevel(): void
    {
        $this->build();
        $this->logMemberOne();
        $tokens = $this->decode($this->exchange($this->getCode()));
        $this->assertSame(200, $this->apiRequest('/me', $tokens['access_token'])->getStatusCode());

        $client = self::notNull(OAuthClient::findByClientId($this->zdb, self::MOBILE));
        $this->assertTrue($client->setAccessLevel(OAuthClient::ACCESS_STAFF)->save());
        $this->assertProblem($this->apiRequest('/me', $tokens['access_token']), 401);

        $this->assertTrue($client->setAccessLevel(OAuthClient::ACCESS_ACTIVE)->save());
        $this->assertSame(200, $this->apiRequest('/me', $tokens['access_token'])->getStatusCode());
    }

    /**
     * Without the PHP extension applications need, their tokens no longer open
     * the API; personal tokens still do
     */
    public function testWithoutOpenSsl(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $personal = $this->createToken($id);
        $tokens = $this->decode($this->exchange($this->getCode()));

        \Galette\Core\PhpExtensions::pretendMissing(\Galette\OAuth\ServerFactory::EXTENSION);
        try {
            $this->assertProblem($this->apiRequest('/me', $tokens['access_token']), 401);
            $this->assertSame(200, $this->apiRequest('/me', $personal)->getStatusCode());
        } finally {
            \Galette\Core\PhpExtensions::pretendMissing();
        }
        $this->assertSame(200, $this->apiRequest('/me', $tokens['access_token'])->getStatusCode());
    }

    /**
     * Changing a password signs applications out, personal tokens are kept
     */
    public function testPasswordChanged(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $personal = $this->createToken($id);
        $newpass = 'Ch4nged-P@ss!2026';
        $by_form = function () use ($id, $newpass): void {
            $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $id]);
            $check = $member->check(['mdp_adh' => $newpass, 'mdp_adh2' => $newpass] + $this->dataAdherentOne(), [], []);
            $this->assertTrue($check, print_r($check, return: true));
            $this->assertTrue($member->store());
            $this->assertTrue($member->isPasswordChanged());
        };
        $by_recovery = fn() => $this->assertTrue(\Galette\Entity\Adherent::updatePassword($this->zdb, $id, $newpass));

        foreach ([$by_form, $by_recovery] as $change) {
            $tokens = $this->decode($this->exchange($this->getCode()));
            $code = $this->getCode();
            $change();
            $this->assertProblem($this->apiRequest('/me', $tokens['access_token']), 401);
            $this->assertRefused($this->refresh($tokens['refresh_token']), 400, 'invalid_grant');
            $this->assertRefused($this->exchange($code), 400, 'invalid_grant');
            $this->assertSame(200, $this->apiRequest('/me', $personal)->getStatusCode());
        }

        //other changes sign no one out
        $tokens = $this->decode($this->exchange($this->getCode()));
        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $id]);
        $data = $this->dataAdherentOne();
        unset($data['mdp_adh'], $data['mdp_adh2']);
        $check = $member->check(['ville_adh' => 'Elsewhere'] + $data, [], []);
        $this->assertTrue($check, print_r($check, return: true));
        $this->assertTrue($member->store());
        $this->assertSame(200, $this->apiRequest('/me', $tokens['access_token'])->getStatusCode());
    }

    /**
     * The password is not changed when applications cannot be signed out
     */
    public function testPasswordChangeIsAllOrNothing(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $get_password = fn(): string => (string)$this->zdb->dbal->fetchOne(
            'SELECT mdp_adh FROM ' . PREFIX_DB . \Galette\Entity\Adherent::TABLE . ' WHERE id_adh = ?',
            [$id]
        );
        $former = $get_password();
        $newpass = 'Ch4nged-P@ss!2026';

        //same database, except that nothing can be deleted through DBAL
        $dbal = $this->createStub(\Doctrine\DBAL\Connection::class);
        $dbal->method('delete')->willThrowException(new \RuntimeException('Database is gone'));
        $failing = $this->getStubBuilder(\Galette\Core\Db::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__get'])
            ->getStub();
        $failing->method('__get')->willReturnCallback(
            fn(string $name): mixed => $name === 'dbal' ? $dbal : $this->zdb->$name
        );
        foreach ((new \ReflectionClass(\Galette\Core\Db::class))->getProperties() as $property) {
            if (!$property->isStatic() && $property->isInitialized($this->zdb)) {
                $property->setValue($failing, $property->getValue($this->zdb));
            }
        }

        $by_form = function () use ($id, $newpass, $failing): void {
            $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $id, 'zdb' => $failing]);
            $check = $member->check(['mdp_adh' => $newpass, 'mdp_adh2' => $newpass] + $this->dataAdherentOne(), [], []);
            $this->assertTrue($check, print_r($check, return: true));
            $member->store();
        };
        $by_recovery = fn() => \Galette\Entity\Adherent::updatePassword($failing, $id, $newpass);
        foreach ([$by_form, $by_recovery] as $change) {
            try {
                $change();
                $this->fail('Password has been changed');
            } catch (\RuntimeException $e) {
                $this->assertSame('Database is gone', $e->getMessage());
            }
            $this->assertSame($former, $get_password());
        }
        $this->expectLogEntry(\Analog\Analog::ERROR, 'An error occurred storing member #' . $id);
    }

    /**
     * A refresh that replaces the access being revoked does not save it
     */
    public function testRevokeWhileRefreshing(): void
    {
        $family = RefreshTokenRepository::getNewFamily();
        $dbal = $this->createMock(\Doctrine\DBAL\Connection::class);
        $dbal->expects($this->exactly(3))->method('fetchFirstColumn')->willReturnOnConsecutiveCalls([1], [2], []);
        $deleted = [];
        $dbal->expects($this->exactly(2))->method('delete')->willReturnCallback(
            function (string $table, array $criteria) use (&$deleted): int {
                $deleted[] = $criteria[\Galette\Entity\ApiToken::PK];
                //the first one has been removed by the refresh
                return $criteria[\Galette\Entity\ApiToken::PK] === 1 ? 0 : 1;
            }
        );
        $zdb = $this->createStub(\Galette\Core\Db::class);
        $zdb->method('__get')->willReturn($dbal);

        (new RefreshTokenRepository($zdb, new \Galette\OAuth\GrantContext()))->revokeAccess($family . 'whatever');
        $this->assertSame([1, 2], $deleted);
    }

    /**
     * Members changing their password are reminded of their personal tokens
     */
    public function testPasswordChangeWarning(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $warning = 'Your API tokens still work: revoke those someone else may know.';
        $change = function (array $files = [], bool $fails = false) use ($id): array {
            $uri = (new \Slim\Psr7\Factory\UriFactory())->createUri($this->routeparser->urlFor('doEditMember', ['id' => (string)$id]));
            $response = $this->app->handle(
                (new \Slim\Psr7\Factory\ServerRequestFactory())
                    ->createServerRequest('POST', $uri)
                    ->withParsedBody(['id_adh' => (string)$id] + $this->dataAdherentOne())
                    ->withUploadedFiles($files)
            );
            $this->assertSame(301, $response->getStatusCode(), (string)$response->getBody());
            $flash = $this->flash_data['slimFlash'] ?? [];
            $this->flash_data = [];
            $this->assertSame($fails, isset($flash['error_detected']), print_r($flash, return: true));
            return $flash['warning_detected'] ?? [];
        };

        $this->assertSame([], $change());
        $this->createToken($id);
        $this->assertSame([$warning], $change());
        //the password is changed, even if the picture is not
        $photo = new \Slim\Psr7\UploadedFile(
            fileNameOrStream: '',
            name: 'photo.png',
            type: 'image/png',
            size: 0,
            error: UPLOAD_ERR_PARTIAL
        );
        $this->assertSame([$warning], $change(['photo' => $photo], fails: true));
        $this->expectLogEntry(\Analog\Analog::WARNING, 'The uploaded file was only partially uploaded');
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a member files');
    }

    /**
     * An expired access token is still refreshed, then both expire
     */
    public function testExpiration(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $tokens = $this->decode($this->exchange($this->getCode()));

        $this->zdb->dbal->executeStatement(
            'UPDATE ' . PREFIX_DB . ApiToken::TABLE . " SET expiration_date = '2020-01-01 00:00:00'"
        );
        $this->assertProblem($this->apiRequest('/me', $tokens['access_token']), 401);

        //signing in elsewhere does not remove what can still be refreshed
        $this->assertSame(200, $this->exchange($this->getCode())->getStatusCode());
        $this->assertCount(2, ApiToken::getList($this->zdb, $id));
        $response = $this->refresh($tokens['refresh_token']);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());

        foreach ([ApiToken::TABLE, RefreshTokenRepository::TABLE] as $table) {
            $this->zdb->dbal->executeStatement(
                'UPDATE ' . PREFIX_DB . $table . " SET expiration_date = '2020-01-01 00:00:00'"
            );
        }
        $personal = $this->createToken($id);
        $this->assertSame(200, $this->exchange($this->getCode())->getStatusCode());
        //the new one, and the personal one
        $this->assertCount(2, ApiToken::getList($this->zdb, $id));
        $this->assertSame(1, $this->countUsableRefreshTokens());
        $this->assertSame(200, $this->apiRequest('/me', $personal)->getStatusCode());
    }

    /**
     * A failed exchange stores nothing, and leaves the code usable
     */
    public function testExchangeErrors(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $code = $this->getCode();

        $wrong = str_repeat('a', 43);
        $this->assertRefused($this->exchange($code, ['code_verifier' => $wrong]), 400, 'invalid_grant');
        $this->assertRefused($this->exchange($code, ['redirect_uri' => 'eu.galette:/other']), 400, 'invalid_request');
        $this->assertRefused($this->exchange('garbage'), 400, 'invalid_grant');
        $other = $this->storeClient(confidential: false);
        $this->assertRefused($this->exchange($code, ['client_id' => $other->getClientId()]), 400, 'invalid_request');
        $this->assertRefused($this->exchange($code, ['client_id' => 'unknown']), 401, 'invalid_client');
        $this->assertRefused(
            $this->post('token', [
                'grant_type' => 'password',
                'client_id' => self::MOBILE,
                'username' => 'someone',
                'password' => 'something'
            ]),
            400,
            'unsupported_grant_type'
        );
        $this->assertCount(0, ApiToken::getList($this->zdb, $id));
        $this->assertSame(1, $this->countRows(AuthCodeRepository::TABLE));

        $this->assertSame(200, $this->exchange($code)->getStatusCode());
        $this->assertSame(0, $this->countUsableCodes());
    }

    /**
     * Invalid authorization requests never redirect to an address that is not registered
     */
    public function testAuthorizeErrors(): void
    {
        $this->build();
        $this->logMemberOne();

        $cases = [
            ['client_id' => 'unknown'],
            ['redirect_uri' => 'https://evil.example.org/'],
            ['redirect_uri' => 'eu.galette:/oauth/other'],
            ['response_type' => 'token']
        ];
        foreach ($cases as $case) {
            foreach ([null, ['authorize' => '1']] as $post) {
                $response = $this->consent($this->params($case), $post);
                $this->assertSame(400, $response->getStatusCode(), json_encode($case, JSON_THROW_ON_ERROR));
                $this->assertFalse($response->hasHeader('Location'));
            }
        }

        //the application is told about the others
        $response = $this->consent($this->params(['scope' => 'write']));
        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringStartsWith(self::MOBILE_URI . '?', $response->getHeaderLine('Location'));
        $this->assertStringContainsString('error=invalid_scope', $response->getHeaderLine('Location'));
        $this->assertStringContainsString('state=some-state', $response->getHeaderLine('Location'));

        $challenges = [
            ['code_challenge_method' => 'plain'],
            ['code_challenge_method' => null],
            ['code_challenge_method' => 'unknown'],
            ['code_challenge' => null],
            ['code_challenge' => null, 'code_challenge_method' => null],
            ['code_challenge' => 'too-short']
        ];
        foreach ($challenges as $challenge) {
            $response = $this->consent($this->params($challenge), ['authorize' => '1']);
            $this->assertSame(302, $response->getStatusCode());
            $location = $response->getHeaderLine('Location');
            $this->assertStringStartsWith(self::MOBILE_URI . '?', $location);
            $this->assertStringContainsString('error=invalid_request', $location);
            $this->assertStringContainsString('state=some-state', $location);
        }
        //but never at an address that is not registered
        foreach ($challenges as $challenge) {
            foreach ([['redirect_uri' => 'https://evil.example.org/'], ['client_id' => 'unknown']] as $case) {
                $response = $this->consent($this->params($challenge + $case));
                $this->assertSame(400, $response->getStatusCode());
                $this->assertFalse($response->hasHeader('Location'));
            }
        }

        //nor when something else is malformed
        foreach (['client_id', 'redirect_uri', 'state', 'scope'] as $name) {
            $request = (new \Slim\Psr7\Factory\ServerRequestFactory())
                ->createServerRequest('GET', $this->routeparser->urlFor('oauthAuthorize'))
                ->withQueryParams([$name => ['malformed']] + $this->params());
            $response = $this->app->handle($request);
            $this->assertSame(400, $response->getStatusCode(), $name);
            $this->assertFalse($response->hasHeader('Location'));
        }

        //the redirect URI is optional when there is only one
        $response = $this->consent($this->params(['redirect_uri' => null, 'code_challenge' => null]));
        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringStartsWith(self::MOBILE_URI . '?', $response->getHeaderLine('Location'));

        $response = $this->consent($this->params(), ['refuse' => '1']);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringContainsString('error=access_denied', $response->getHeaderLine('Location'));
        $this->assertStringContainsString('state=some-state', $response->getHeaderLine('Location'));
        $this->assertSame(0, $this->countRows(AuthCodeRepository::TABLE));
    }

    /**
     * A confidential application proves who it is with its secret
     */
    public function testConfidentialClient(): void
    {
        $this->build();
        $this->logMemberOne();
        $client = $this->storeClient(confidential: true);
        $secret = self::notNull($client->getSecret());
        $request = ['client_id' => $client->getClientId(), 'redirect_uri' => 'https://app.example.org/callback'];

        //PKCE is up to it
        $code = $this->getCode($request + ['code_challenge' => null, 'code_challenge_method' => null]);
        $exchange = $request + ['grant_type' => 'authorization_code', 'code' => $code];
        $this->assertRefused($this->post('token', $exchange), 400, 'invalid_request');
        $this->assertRefused($this->post('token', $exchange + ['client_secret' => 'wrong']), 401, 'invalid_client');
        $response = $this->post('token', $exchange + ['client_secret' => $secret]);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());

        $revoke = ['token' => $this->decode($response)['access_token'], 'client_id' => $client->getClientId()];
        $this->assertRefused($this->post('revoke', $revoke), 401, 'invalid_client');
        $this->assertSame(200, $this->post('revoke', $revoke + ['client_secret' => $secret])->getStatusCode());
        $this->assertProblem($this->apiRequest('/me', $revoke['token']), 401);

        //both endpoints also take HTTP Basic authentication
        $auth = $client->getClientId() . ':';
        $exchange['code'] = $this->getCode($request + ['code_challenge' => null, 'code_challenge_method' => null]);
        unset($exchange['client_id'], $revoke['client_id']);
        $response = $this->post('token', $exchange, $auth . $secret);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $revoke['token'] = $this->decode($response)['access_token'];
        $this->assertRefused($this->post('revoke', $revoke, $auth . 'wrong'), 401, 'invalid_client');
        foreach (['', 'no separator'] as $wrong) {
            $this->assertRefused($this->post('revoke', $revoke, $wrong), 400, 'invalid_request');
        }
        $this->assertSame(200, $this->apiRequest('/me', $revoke['token'])->getStatusCode());
        $this->assertSame(200, $this->post('revoke', $revoke, $auth . $secret)->getStatusCode());
        $this->assertProblem($this->apiRequest('/me', $revoke['token']), 401);
    }

    /**
     * The answer is the one of the member the page was displayed for
     */
    public function testAnotherMemberAnswers(): void
    {
        $this->build();
        $displayed_for = self::notNull($this->getMemberTwo()->id);
        $id = $this->logMemberOne();

        $page = (string)$this->consent($this->params())->getBody();
        $this->assertStringContainsString('name="member_id" value="' . $id . '"', $page);

        foreach (['authorize', 'refuse'] as $answer) {
            $response = $this->consent($this->params(), [$answer => '1', 'member_id' => (string)$displayed_for]);
            $this->assertSame(200, $response->getStatusCode());
            $body = (string)$response->getBody();
            $this->assertStringContainsString('name="member_id" value="' . $id . '"', $body);
            $this->assertStringContainsString('Please answer again.', $body);
            $this->flash_data = [];
        }
        $this->assertSame(200, $this->consent($this->params(), ['authorize' => '1', 'member_id' => ''])->getStatusCode());
        $this->flash_data = [];
        $this->assertSame(0, $this->countRows(AuthCodeRepository::TABLE));
        $this->assertTrue($this->login->isLogged());

        $this->getCode();
        $this->assertSame(1, $this->countUsableCodes());
    }

    /**
     * Nobody gives an access on behalf of someone else
     */
    public function testNotAMember(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $this->login->logOut();

        $this->logSuperAdmin();
        $this->assertSame(400, $this->consent($this->params())->getStatusCode());
        $this->assertSame(400, $this->consent($this->params(), ['authorize' => '1'])->getStatusCode());

        $this->assertTrue($this->login->impersonate($id));
        $this->assertSame(400, $this->consent($this->params(), ['authorize' => '1'])->getStatusCode());
        $this->assertSame(0, $this->countRows(AuthCodeRepository::TABLE));
    }

    /**
     * The request of the application survives signing in
     */
    public function testLoginKeepsRequest(): void
    {
        $this->build();
        $params = $this->params();
        $response = $this->consent($params);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($this->routeparser->urlFor('slash'), $response->getHeaderLine('Location'));
        $this->assertSame(
            $this->routeparser->urlFor('oauthAuthorize', [], $params),
            $this->session->urlRedirect
        );
        $this->session->urlRedirect = null;
        $this->assertSame(
            ['info_detected' => ['Sign in to authorize the application Galette Mobile.']],
            $this->flash_data['slimFlash'] ?? []
        );
        $this->flash_data = [];
    }

    /**
     * The name of the application is text, in a message displayed as HTML
     */
    public function testSignInEscapesApplicationName(): void
    {
        $this->build();
        $client = $this->storeClient(confidential: false)->setName('R&D <3');
        $this->assertTrue($client->save());
        $this->assertSame(302, $this->consent($this->params(['client_id' => $client->getClientId()]))->getStatusCode());
        $this->session->urlRedirect = null;
        $this->assertSame(
            ['info_detected' => ['Sign in to authorize the application R&amp;D &lt;3.']],
            $this->flash_data['slimFlash'] ?? []
        );
        $this->flash_data = [];
    }

    /**
     * Signing in is asked without naming an application that cannot be used
     */
    public function testSignInWithoutApplication(): void
    {
        $this->build();
        $turned_off = $this->storeClient(confidential: false)->setActive(active: false);
        $this->assertTrue($turned_off->save());
        foreach (['unknown', $turned_off->getClientId(), null] as $client_id) {
            $this->assertSame(302, $this->consent($this->params(['client_id' => $client_id]))->getStatusCode());
            $this->session->urlRedirect = null;
            $this->assertSame(
                ['info_detected' => ['Sign in to authorize the application.']],
                $this->flash_data['slimFlash'] ?? []
            );
            $this->flash_data = [];
        }
    }

    /**
     * Logging in only to connect a phone does not leave the browser logged in
     */
    public function testSessionOfPublicApplication(): void
    {
        $this->build();
        $ask = function (array $changes = []): void {
            $this->assertSame(302, $this->consent($this->params($changes))->getStatusCode());
            $this->flash_data = [];
            $this->session->urlRedirect = null;
        };

        $ask();
        $this->logMemberOne();
        $this->assertSame(200, $this->consent($this->params())->getStatusCode());
        $this->assertTrue($this->login->isLogged());
        $this->getCode();
        $this->assertFalse($this->login->isLogged());

        //refusing is an answer too
        $ask();
        $this->logMemberOne();
        $response = $this->consent($this->params(), ['refuse' => '1']);
        $this->assertStringContainsString('error=access_denied', $response->getHeaderLine('Location'));
        $this->assertFalse($this->login->isLogged());

        //the member was already logged in
        $this->logMemberOne();
        $this->getCode();
        $this->assertTrue($this->login->isLogged());
        $this->login->logOut();

        //or logged in for another page since
        $ask();
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())
            ->createServerRequest('GET', $this->routeparser->urlFor('apiTokens'));
        $this->assertSame(302, $this->app->handle($request)->getStatusCode());
        $this->flash_data = [];
        $this->session->urlRedirect = null;
        $this->logMemberOne();
        $this->getCode();
        $this->assertTrue($this->login->isLogged());
        $this->login->logOut();

        $client = $this->storeClient(confidential: true);
        $site = ['client_id' => $client->getClientId(), 'redirect_uri' => 'https://app.example.org/callback'];

        //answering a site meanwhile does not keep the one of the phone
        $ask();
        $this->logMemberOne();
        $this->getCode($site);
        $this->assertTrue($this->login->isLogged());
        $this->getCode();
        $this->assertFalse($this->login->isLogged());

        //sites share the session
        $ask($site);
        $this->logMemberOne();
        $this->getCode($site);
        $this->assertTrue($this->login->isLogged());
    }

    /**
     * The second factor is not suggested in the middle of a sign in
     */
    public function testSecondFactorIsNotSuggested(): void
    {
        $this->build();
        $this->preferences->pref_2fa_mode = TwoFactorAuth::MODE_OPTIONAL;
        $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $login = fn(): ResponseInterface => $this->app->handle(
            (new \Slim\Psr7\Factory\ServerRequestFactory())
                ->createServerRequest('POST', $this->routeparser->urlFor('dologin'))
                ->withParsedBody(['login' => $mdata['login_adh'], 'password' => $mdata['mdp_adh']])
        );

        $params = $this->params();
        $this->assertSame(302, $this->consent($params)->getStatusCode());
        $this->flash_data = [];
        $response = $login();
        $this->assertTrue($this->login->isLogged());
        $this->assertSame([$this->routeparser->urlFor('oauthAuthorize', [], $params)], $response->getHeader('Location'));
        $this->assertArrayNotHasKey('suggest_two_factor', $this->flash_data['slimFlash'] ?? []);
        $this->login->logOut();

        //it is the next time they log in to Galette itself
        $login();
        $this->assertTrue($this->login->isLogged());
        $this->assertArrayHasKey('suggest_two_factor', $this->flash_data['slimFlash'] ?? []);
        $this->flash_data = [];
    }

    /**
     * No access is given nor renewed while the API is disabled, but they can be given back
     */
    public function testApiDisabled(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $tokens = $this->decode($this->exchange($this->getCode()));
        $code = $this->getCode();
        $this->setApiEnabled(enabled: false);

        $message = 'The REST API is disabled on this instance';
        foreach ([null, ['authorize' => '1']] as $post) {
            $response = $this->consent($this->params(), $post);
            $this->assertSame(403, $response->getStatusCode());
            $this->assertStringContainsString($message, (string)$response->getBody());
            $this->assertFalse($response->hasHeader('Location'));
        }
        $this->assertSame(1, $this->countUsableCodes());

        //more times than failures are accepted: nothing is counted
        for ($i = 0; $i <= AbstractOAuthAction::MAX_FAILURES; ++$i) {
            $this->assertRefused($this->exchange('unknown'), 403, 'unauthorized_client');
        }
        $this->assertRefused($this->exchange($code), 403, 'unauthorized_client');
        $this->assertRefused($this->refresh($tokens['refresh_token']), 403, 'unauthorized_client');
        $this->assertSame([], (new \Galette\Core\AuthThrottle($this->zdb, $this->preferences))->getLocks());
        $this->assertCount(1, ApiToken::getList($this->zdb, $id));
        $this->assertSame(1, $this->countUsableCodes());

        //nothing is lost once it is back on
        $this->setApiEnabled(enabled: true);
        $this->assertSame(200, $this->apiRequest('/me', $tokens['access_token'])->getStatusCode());
        $tokens = $this->decode($this->refresh($tokens['refresh_token']));
        $this->decode($this->exchange($code));
        $this->assertCount(2, ApiToken::getList($this->zdb, $id));

        $this->setApiEnabled(enabled: false);
        $response = $this->post('revoke', ['token' => $tokens['refresh_token'], 'client_id' => self::MOBILE]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(1, ApiToken::getList($this->zdb, $id));
    }

    /**
     * Members are not asked to sign in to be told that the API is disabled
     */
    public function testApiDisabledNotLogged(): void
    {
        $this->build();
        $this->setApiEnabled(enabled: false);
        $response = $this->consent($this->params());
        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('The REST API is disabled on this instance', (string)$response->getBody());
        $this->assertSame([], $this->flash_data['slimFlash'] ?? []);

        $this->setApiEnabled(enabled: true);
        $this->assertSame($this->routeparser->urlFor('slash'), $this->consent($this->params())->getHeaderLine('Location'));
        $this->flash_data = [];
    }

    /**
     * An application only gets its own scopes
     */
    public function testScopes(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $client = self::notNull(OAuthClient::findByClientId($this->zdb, self::MOBILE));
        $this->assertSame([ApiToken::SCOPE_READ], $client->getScopes());

        $tokens = $this->decode($this->exchange($this->getCode(['scope' => ApiToken::SCOPE_READ])));
        $code = $this->getCode();

        //no longer allowed to read
        $this->assertTrue($client->setScopes(['other'])->save());
        $response = $this->consent($this->params(['scope' => ApiToken::SCOPE_READ]), ['authorize' => '1']);
        $this->assertSame(302, $response->getStatusCode());
        $location = $response->getHeaderLine('Location');
        $this->assertStringStartsWith(self::MOBILE_URI . '?', $location);
        $this->assertStringContainsString('error=invalid_scope', $location);
        $this->assertStringContainsString('state=some-state', $location);
        $this->assertSame(1, $this->countUsableCodes());

        $this->assertRefused($this->exchange($code), 400, 'invalid_scope');
        $this->assertRefused($this->refresh($tokens['refresh_token']), 400, 'invalid_scope');
        $this->assertCount(1, ApiToken::getList($this->zdb, $id));
    }

    /**
     * The API refuses a token of an application that cannot read it
     */
    public function testApiNeedsReadScope(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $response = $this->apiRequest('/me', $this->createToken($id, ['other']));
        $this->assertProblem($response, 403);
        $this->assertStringContainsString('scope="read"', $response->getHeaderLine('WWW-Authenticate'));
    }

    /**
     * Endpoints are served without session, and do not depend on the API
     */
    public function testEndpointsPaths(): void
    {
        $server = $_SERVER;
        try {
            foreach (['' => '/index.php', '/galette' => '/galette/index.php'] as $base => $script) {
                $_SERVER['SCRIPT_NAME'] = $script;
                foreach (['/oauth/token' => true, '/oauth/revoke?a=b' => true, '/api/v1/me' => true, '/oauth/authorize' => false, '/oauth/clients' => false, '/oauth/token/x' => false] as $path => $expected) {
                    $_SERVER['REQUEST_URI'] = $base . $path;
                    $this->assertSame($expected, SlimApp::isApiRequest(), $base . $path);
                }
            }
        } finally {
            $_SERVER = $server;
        }

        $this->build();
        //reached, unlike the API
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/oauth/token');
        $this->assertProblem($this->api->handle($request), 405);
        //no longer part of the API
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/api/v1/oauth/token');
        $this->assertProblem($this->api->handle($request), 404);
    }

    /**
     * Store an application
     *
     * @param bool $confidential Whether it has a secret
     */
    private function storeClient(bool $confidential): OAuthClient
    {
        $client = (new OAuthClient($this->zdb))
            ->setName('Some <b>application</b>')
            ->setRedirectUris('https://app.example.org/callback')
            ->setConfidential($confidential);
        $this->assertSame([], $client->validate());
        $this->assertTrue($client->save());
        return $client;
    }
}
