<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\OAuth;

use Galette\Core\FeatureFlagManager;
use Galette\Core\Preferences;
use Galette\Core\SlimApp;
use Galette\Entity\ApiToken;
use Galette\Entity\OAuthClient;
use Galette\OAuth\OpenIdProvider;
use Galette\OAuth\SigningKeys;
use Galette\Tests\GaletteApiTestCase;
use Psr\Http\Message\ResponseInterface;

use function Safe\base64_decode;
use function Safe\json_decode;
use function Safe\openssl_verify;
use function Safe\parse_url;

/**
 * Signing in on other sites, from their request to the data they get
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class OpenIdConnect extends GaletteApiTestCase
{
    private const string ISSUER = 'https://asso.example.org/galette';
    private const string CALLBACK = 'https://cloud.example.org/callback';

    protected int $seed = 20261218230000;
    private OAuthClient $client;

    /**
     * Build both applications, and store a site members sign in on
     *
     * @param list<string> $flags  Feature flags
     * @param list<string> $scopes Scopes of the site
     */
    private function build(
        array $flags = [OpenIdProvider::FLAG],
        array $scopes = OpenIdProvider::DEFAULT_SCOPES
    ): void {
        $this->buildApi();
        $this->assertTrue($this->preferences->updateOpenIdEnabled(enabled: true));
        $this->preferences->pref_galette_url = self::ISSUER . '/';
        $this->assertTrue($this->preferences->storeFeatureFlags($flags));
        $this->api_container->set(Preferences::class, $this->preferences);
        foreach ([$this->container, $this->api_container] as $container) {
            $container->set(FeatureFlagManager::class, new FeatureFlagManager($this->preferences));
        }

        $this->client = (new OAuthClient($this->zdb))
            ->setName('Cloud')
            ->setRedirectUris(self::CALLBACK)
            ->setScopes($scopes)
            ->setConfidential(confidential: true);
        $this->assertSame([], $this->client->validate());
        $this->assertTrue($this->client->save());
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
     * Call the page the site sends members to
     *
     * @param array<string, string> $params Additional query parameters
     * @param bool                  $agree  Whether the member agrees, rather than displaying the page
     */
    private function authorize(array $params = [], bool $agree = false): ResponseInterface
    {
        $uri = (new \Slim\Psr7\Factory\UriFactory())->createUri($this->getAuthorizeUrl($params));
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest($agree ? 'POST' : 'GET', $uri);
        if ($agree) {
            $request = $request->withParsedBody(['authorize' => '1', 'member_id' => (string)$this->login->id]);
        }
        return $this->app->handle($request);
    }

    /**
     * Get the address the site sends members to
     *
     * @param array<string, string> $params Additional query parameters
     */
    private function getAuthorizeUrl(array $params): string
    {
        return $this->routeparser->urlFor('oauthAuthorize', [], $params + [
            'response_type' => 'code',
            'client_id' => $this->client->getClientId(),
            'redirect_uri' => self::CALLBACK,
            'state' => 'some-state',
            'scope' => implode(' ', $this->client->getScopes())
        ]);
    }

    /**
     * Sign in on the site
     *
     * @param array<string, string> $params Additional query parameters
     *
     * @return array<string, mixed> Tokens
     */
    private function signIn(array $params = []): array
    {
        $response = $this->exchange($this->getCode($this->authorize($params, agree: true)));
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        return $this->decode($response);
    }

    /**
     * Get the code sent to the site
     *
     * @param ResponseInterface $response Response
     */
    private function getCode(ResponseInterface $response): string
    {
        $query = $this->getAnswer($response);
        $this->assertArrayHasKey('code', $query);
        return $query['code'];
    }

    /**
     * Get what is sent to the site
     *
     * @param ResponseInterface $response Response
     *
     * @return array<string, string>
     */
    private function getAnswer(ResponseInterface $response): array
    {
        $this->assertSame(302, $response->getStatusCode(), (string)$response->getBody());
        $location = $response->getHeaderLine('Location');
        $this->assertStringStartsWith(self::CALLBACK . '?', $location);
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('some-state', $query['state']);
        /** @var array<string, string> $query */
        return $query;
    }

    /**
     * Exchange a code
     *
     * @param string $code Code
     */
    private function exchange(string $code): ResponseInterface
    {
        return $this->send('POST', '/oauth/token', post: [
            'grant_type' => 'authorization_code',
            'client_id' => $this->client->getClientId(),
            'client_secret' => self::notNull($this->client->getSecret()),
            'redirect_uri' => self::CALLBACK,
            'code' => $code
        ]);
    }

    /**
     * Send a request to an endpoint
     *
     * @param string                $method HTTP method
     * @param string                $path   Path
     * @param ?string               $token  Bearer token, if any
     * @param array<string, string> $post   Posted values
     */
    private function send(string $method, string $path, ?string $token = null, array $post = []): ResponseInterface
    {
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest($method, $path);
        if ($token !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $token);
        }
        if ($post !== []) {
            $request = $request
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withBody((new \Slim\Psr7\Factory\StreamFactory())->createStream(http_build_query($post)));
        }
        $response = $this->api->handle($request);
        $this->assertDocumented($method, $path, $response);
        return $response;
    }

    /**
     * Check the signature of an identity token with published keys, as a site does
     *
     * @param string $token Identity token
     *
     * @return array<string, mixed> Claims
     */
    private function verify(string $token): array
    {
        [$header, $claims, $signature] = explode('.', $token);
        $decoded = json_decode(self::base64url($header), associative: true);
        $this->assertSame('RS256', $decoded['alg']);

        $keys = $this->decode($this->send('GET', '/oauth/keys'))['keys'];
        $keys = array_column($keys, column_key: null, index_key: 'kid');
        $this->assertArrayHasKey($decoded['kid'], $keys);
        $key = $keys[$decoded['kid']];
        $this->assertSame(
            1,
            openssl_verify(
                data: $header . '.' . $claims,
                signature: self::base64url($signature),
                public_key: self::toPem(self::base64url($key['n']), self::base64url($key['e'])),
                algorithm: OPENSSL_ALGO_SHA256
            )
        );
        return json_decode(self::base64url($claims), associative: true);
    }

    /**
     * Decode base64url
     *
     * @param string $value Value
     */
    private static function base64url(string $value): string
    {
        return base64_decode(strtr($value, '-_', '+/'));
    }

    /**
     * Build a public key from its parameters
     *
     * @param string $n Modulus
     * @param string $e Exponent
     */
    private static function toPem(string $n, string $e): string
    {
        $der = static function (int $tag, string $value): string {
            $length = strlen($value);
            $size = ltrim(pack('N', $length), "\0");
            return pack('C', $tag) . ($length < 128 ? '' : pack('C', 0x80 | strlen($size))) . $size . $value;
        };
        $rsa = $der(0x30, $der(0x02, "\0" . $n) . $der(0x02, $e));
        //rsaEncryption
        $algorithm = $der(0x30, "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
        $key = $der(0x30, $algorithm . $der(0x03, "\0" . $rsa));
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($key), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /**
     * A member signs in on a site, that reads who they are
     */
    public function testFlow(): void
    {
        $this->build();
        $this->setApiEnabled(enabled: false);
        $before = time();
        $id = $this->logMemberOne();
        $member = $this->getMemberOne();

        $body = (string)$this->authorize()->getBody();
        $this->assertStringContainsString('<strong>Cloud</strong>', $body);
        $this->assertStringContainsString('<li>Email address</li>', $body);
        //nothing else is asked for
        $this->assertStringNotContainsString('read your own data', $body);
        $this->assertStringNotContainsString('Postal address', $body);

        $tokens = $this->signIn(['nonce' => 'n-0S6_WzA2Mj é']);
        $this->assertSame('openid profile email', $tokens['scope']);

        $claims = $this->verify($tokens['id_token']);
        $this->assertSame(self::ISSUER, $claims['iss']);
        $this->assertSame((string)$id, $claims['sub']);
        $this->assertSame($this->client->getClientId(), $claims['aud']);
        $this->assertSame('n-0S6_WzA2Mj é', $claims['nonce']);
        $this->assertIsInt($claims['iat']);
        $this->assertSame(300, $claims['exp'] - $claims['iat']);
        $this->assertGreaterThanOrEqual($before, $claims['auth_time']);
        $this->assertLessThanOrEqual(time(), $claims['auth_time']);
        $half = substr(hash('sha256', $tokens['access_token'], binary: true), 0, 16);
        $this->assertSame($half, self::base64url($claims['at_hash']));
        $this->assertSame($member->email, $claims['email']);
        $this->assertArrayNotHasKey('email_verified', $claims);

        foreach (['GET', 'POST'] as $method) {
            $response = $this->send($method, '/oauth/userinfo', $tokens['access_token']);
            $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
            $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
            $this->assertEquals(
                [
                    'sub' => (string)$id,
                    'name' => $member->surname . ' ' . $member->name,
                    'given_name' => $member->surname,
                    'family_name' => $member->name,
                    'preferred_username' => $member->login,
                    'locale' => 'en-US',
                    'email' => $member->email
                ],
                $this->decode($response)
            );
        }

        //refreshing does not sign in again
        $response = $this->send('POST', '/oauth/token', post: [
            'grant_type' => 'refresh_token',
            'client_id' => $this->client->getClientId(),
            'client_secret' => self::notNull($this->client->getSecret()),
            'refresh_token' => $tokens['refresh_token']
        ]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('id_token', $this->decode($response));
    }

    /**
     * Signing in does not give any access to the API, nor the other way round
     */
    public function testScopesAreKeptApart(): void
    {
        $this->build([OpenIdProvider::FLAG, 'api', 'api-oauth2']);
        $id = $this->logMemberOne();
        $tokens = $this->signIn();
        $this->assertProblem($this->apiRequest('/me', $tokens['access_token']), 403);
        $response = $this->send('GET', '/oauth/userinfo', $this->createToken($id));
        $this->assertProblem($response, 403);
        $this->assertStringContainsString('scope="openid"', $response->getHeaderLine('WWW-Authenticate'));
        $this->assertProblem($this->send('GET', '/oauth/userinfo'), 401);

        //a site cannot get more than it has been set up for
        foreach (['openid ' . ApiToken::SCOPE_READ, 'openid address'] as $scope) {
            $this->assertSame('invalid_scope', $this->getAnswer($this->authorize(['scope' => $scope]))['error']);
        }
        //no identity without openid
        $this->assertArrayNotHasKey('id_token', $this->signIn(['scope' => 'profile']));
    }

    /**
     * Everything that can be known about a member
     */
    public function testAllScopes(): void
    {
        $this->build(scopes: OpenIdProvider::SCOPES);
        $id = $this->logMemberOne();
        $member = $this->getMemberOne();
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('admin');
        $this->assertTrue($group->store());
        $this->assertTrue($group->setMembers([$member]));

        $claims = $this->decode($this->send('GET', '/oauth/userinfo', $this->signIn()['access_token']));
        $this->assertSame((string)$id, $claims['sub']);
        //a group does not give any role
        $this->assertSame(['admin'], $claims['groups']);
        $this->assertSame([], $claims['roles']);
        $this->assertFalse($claims['membership_up_to_date']);
        $this->assertNotEmpty($claims['membership_status']);
        $this->assertSame($member->rbirthdate, $claims['birthdate']);
        $this->assertSame($member->getTown(), $claims['address']['locality']);
        $this->assertStringContainsString($member->getTown(), $claims['address']['formatted']);
        $this->assertIsArray($claims['socials']);

        //what is not set is not sent, lists are
        $this->zdb->dbal->update(PREFIX_DB . 'adherents', ['email_adh' => null, 'ville_adh' => '', 'cp_adh' => '', 'adresse_adh' => '', 'pays_adh' => '', 'region_adh' => ''], ['id_adh' => $id]);
        $this->assertTrue($group->setMembers([]));
        $claims = $this->decode($this->send('GET', '/oauth/userinfo', $this->signIn()['access_token']));
        $this->assertArrayNotHasKey('email', $claims);
        $this->assertArrayNotHasKey('address', $claims);
        $this->assertSame([], $claims['groups']);
    }

    /**
     * An inactive member does not sign in anywhere
     */
    public function testInactiveMember(): void
    {
        $this->build();
        $id = $this->logMemberOne();
        $token = $this->signIn()['access_token'];
        $code = $this->getCode($this->authorize(agree: true));

        $this->zdb->dbal->executeStatement('UPDATE ' . PREFIX_DB . 'adherents SET activite_adh = ? WHERE id_adh = ?', [$this->zdb->isPostgres() ? 'false' : 0, $id]);
        $response = $this->exchange($code);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('invalid_grant', $this->decode($response)['error']);
        $this->assertCount(1, ApiToken::getList($this->zdb, $id));
        $this->assertProblem($this->send('GET', '/oauth/userinfo', $token), 401);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'API token owner #' . $id . ' is inactive');
    }

    /**
     * Sites configure themselves
     */
    public function testConfiguration(): void
    {
        $this->build();
        $path = '/.well-known/openid-configuration';
        $configuration = $this->decode($this->send('GET', $path));
        $this->assertSame(self::ISSUER, $configuration['issuer']);
        $this->assertSame(OpenIdProvider::SCOPES, $configuration['scopes_supported']);
        $this->assertSame(['S256'], $configuration['code_challenge_methods_supported']);
        $this->assertSame(self::ISSUER . $this->routeparser->urlFor('oauthAuthorize'), $configuration['authorization_endpoint']);
        $routes = $this->api->getRouteCollector()->getRouteParser();
        foreach (['token_endpoint' => 'oauth.token', 'revocation_endpoint' => 'oauth.revoke', 'userinfo_endpoint' => 'openid.userinfo', 'jwks_uri' => 'openid.keys'] as $name => $route) {
            $this->assertSame(self::ISSUER . $routes->urlFor($route), $configuration[$name]);
        }

        //the address is never guessed, nor sent in clear
        $this->logMemberOne();
        foreach (['', 'http://asso.example.org', 'https://asso.example.org/?a=b'] as $url) {
            $this->preferences->pref_galette_url = $url;
            $this->assertProblem($this->send('GET', $path), 503);
            $this->assertSame(400, $this->authorize()->getStatusCode(), $url);
        }
        $this->preferences->pref_galette_url = 'http://localhost:8080/';
        $this->assertSame('http://localhost:8080', $this->decode($this->send('GET', $path))['issuer']);
    }

    /**
     * Signing in works while the API is disabled, and does not make sites lose their access to it
     */
    public function testApiDisabled(): void
    {
        $this->build([OpenIdProvider::FLAG, 'api', 'api-oauth2'], [OpenIdProvider::SCOPE_OPENID, ApiToken::SCOPE_READ]);
        $this->logMemberOne();
        $refresh_token = $this->signIn()['refresh_token'];

        $this->setApiEnabled(enabled: false);
        $this->assertArrayHasKey('id_token', $this->signIn());
        $response = $this->send('POST', '/oauth/token', post: [
            'grant_type' => 'refresh_token',
            'client_id' => $this->client->getClientId(),
            'client_secret' => self::notNull($this->client->getSecret()),
            'refresh_token' => $refresh_token
        ]);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $tokens = $this->decode($response);
        $this->assertSame('openid read', $tokens['scope']);
        $this->assertSame(200, $this->send('GET', '/oauth/userinfo', $tokens['access_token'])->getStatusCode());
        $this->assertProblem($this->apiRequest('/me', $tokens['access_token']), 403);
        $this->setApiEnabled(enabled: true);
        $this->assertSame(200, $this->apiRequest('/me', $tokens['access_token'])->getStatusCode());

        //nothing to sign in with: refused, without using the code up
        $params = ['scope' => ApiToken::SCOPE_READ];
        $code = $this->getCode($this->authorize($params, agree: true));
        $this->setApiEnabled(enabled: false);
        foreach ([false, true] as $agree) {
            $response = $this->authorize($params, $agree);
            $this->assertSame(403, $response->getStatusCode());
            $this->assertStringContainsString('The REST API is disabled on this instance', (string)$response->getBody());
        }
        $response = $this->exchange($code);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('unauthorized_client', $this->decode($response)['error']);
        $this->setApiEnabled(enabled: true);
        $this->assertSame(200, $this->exchange($code)->getStatusCode());
    }

    /**
     * Nobody signs in while it is disabled in the settings, and sites lose nothing
     */
    public function testSettingDisabled(): void
    {
        $this->build([OpenIdProvider::FLAG, 'api', 'api-oauth2'], [OpenIdProvider::SCOPE_OPENID, ApiToken::SCOPE_READ]);
        $this->logMemberOne();
        $tokens = $this->signIn();
        $code = $this->getCode($this->authorize(agree: true));
        $refresh = fn(): ResponseInterface => $this->send('POST', '/oauth/token', post: [
            'grant_type' => 'refresh_token',
            'client_id' => $this->client->getClientId(),
            'client_secret' => self::notNull($this->client->getSecret()),
            'refresh_token' => $tokens['refresh_token']
        ]);

        $this->assertTrue($this->preferences->updateOpenIdEnabled(enabled: false));
        foreach (SlimApp::OPENID_PATHS as $path) {
            $this->assertProblem($this->send('GET', $path, $tokens['access_token']), 403);
        }
        foreach ([false, true] as $agree) {
            $response = $this->authorize(agree: $agree);
            $this->assertSame(403, $response->getStatusCode());
            $this->assertStringContainsString('Signing in on other sites is disabled', (string)$response->getBody());
        }
        foreach ([$this->exchange($code), $refresh()] as $response) {
            $this->assertSame(403, $response->getStatusCode());
            $this->assertSame('unauthorized_client', $this->decode($response)['error']);
        }
        //the API has its own setting
        $this->assertSame(200, $this->apiRequest('/me', $tokens['access_token'])->getStatusCode());
        $this->getCode($this->authorize(['scope' => ApiToken::SCOPE_READ], agree: true));

        $this->assertTrue($this->preferences->updateOpenIdEnabled(enabled: true));
        $this->assertArrayHasKey('id_token', $this->decode($this->exchange($code)));
        $this->assertSame(200, $refresh()->getStatusCode());
    }

    /**
     * Nothing answers without the flag
     */
    public function testDisabled(): void
    {
        $this->build(['api', 'api-oauth2']);
        foreach (SlimApp::OPENID_PATHS as $path) {
            $this->assertProblem($this->send('GET', $path), 404);
        }
        $this->logMemberOne();
        $this->assertSame('invalid_scope', $this->getAnswer($this->authorize())['error']);
    }

    /**
     * The page does not exist when no feature needs it, even for a silent request
     */
    public function testAllDisabled(): void
    {
        $this->build([]);
        $this->assertSame(404, $this->authorize(['prompt' => 'none'])->getStatusCode());
        $this->logMemberOne();
        $this->assertSame(404, $this->authorize()->getStatusCode());
    }

    /**
     * Keys are created when needed, and replaced without breaking anything
     */
    public function testKeys(): void
    {
        $this->build();
        $this->logMemberOne();
        $keys = $this->decode($this->send('GET', '/oauth/keys'))['keys'];
        $this->assertCount(1, $keys);
        $stored = (string)$this->zdb->dbal->fetchOne('SELECT private_key FROM ' . PREFIX_DB . SigningKeys::TABLE);
        $this->assertTrue(\Galette\Core\SecretBox::isSealed($stored));

        $token = $this->signIn()['id_token'];
        $this->verify($token);
        $new = (new SigningKeys($this->zdb))->rotate();
        $this->assertNotSame($keys[0]['kid'], $new['kid']);
        $this->assertSame(
            [$new['kid'], $keys[0]['kid']],
            array_column($this->decode($this->send('GET', '/oauth/keys'))['keys'], 'kid')
        );
        //signed with the previous one, then with the new one
        $this->verify($token);
        $this->verify($this->signIn()['id_token']);

        $this->zdb->dbal->executeStatement(
            'UPDATE ' . PREFIX_DB . SigningKeys::TABLE . " SET retired_date = '2020-01-01 00:00:00' WHERE retired_date IS NOT NULL"
        );
        $this->assertSame([$new['kid']], array_column($this->decode($this->send('GET', '/oauth/keys'))['keys'], 'kid'));

        //a key that cannot be decrypted any more is replaced
        $this->zdb->dbal->executeStatement(
            'UPDATE ' . PREFIX_DB . SigningKeys::TABLE . " SET private_key = '\$gx1\$00000000\$AAAA'"
        );
        $this->verify($this->signIn()['id_token']);
        $this->expectLogEntry(\Analog\Analog::ERROR, 'cannot be decrypted');
        $this->assertCount(2, (new SigningKeys($this->zdb))->getPublished());
    }

    /**
     * A site that does not want anything displayed is told why it cannot be done
     */
    public function testPromptNone(): void
    {
        $this->build();
        $this->assertSame('login_required', $this->getAnswer($this->authorize(['prompt' => 'none']))['error']);
        $this->assertNull($this->session->urlRedirect);
        $this->assertSame('invalid_request', $this->getAnswer($this->authorize(['prompt' => 'none login']))['error']);
        $this->assertNull($this->session->urlRedirect);
        //never sent to an address that is not registered
        $response = $this->authorize(['prompt' => 'none', 'redirect_uri' => 'https://evil.example.org/']);
        $this->assertSame(400, $response->getStatusCode());

        $this->logMemberOne();
        $this->assertSame('consent_required', $this->getAnswer($this->authorize(['prompt' => 'none']))['error']);
        $this->setAuthTime(time() - 10);
        $this->assertSame('login_required', $this->getAnswer($this->authorize(['prompt' => 'none', 'max_age' => '5']))['error']);
        $this->assertTrue($this->login->isLogged());
        $this->assertSame('invalid_request', $this->getAnswer($this->authorize(['prompt' => 'none login']))['error']);

        $this->preferences->pref_2fa_mode = \Galette\Core\TwoFactorAuth::MODE_REQUIRED_ALL;
        $this->assertTrue($this->preferences->storeFeatureFlags([OpenIdProvider::FLAG, 'two-factor-required']));
        $this->assertSame('interaction_required', $this->getAnswer($this->authorize(['prompt' => 'none']))['error']);
    }

    /**
     * A site can ask for the member to sign in again, once
     */
    public function testSignInAgain(): void
    {
        $this->build();
        foreach ([['prompt' => 'login'], ['max_age' => '0']] as $params) {
            $this->logMemberOne();
            $this->setAuthTime(time() - 10);
            foreach ([false, true] as $agree) {
                //answering without having displayed the page does not help
                $this->setAuthTime(time() - 10);
                $response = $this->authorize($params, agree: $agree);
                $this->assertSame(302, $response->getStatusCode());
                $this->assertSame($this->routeparser->urlFor('login'), $response->getHeaderLine('Location'));
                $this->assertFalse($this->login->isLogged());
                $this->assertSame($this->getAuthorizeUrl($params), $this->session->urlRedirect);
                $this->logMemberOne();
            }

            $this->assertSame(200, $this->authorize($params)->getStatusCode());
            $claims = $this->verify($this->signIn($params)['id_token']);
            $this->assertEqualsWithDelta(time(), $claims['auth_time'], 5);

            //the next request asks again
            $this->setAuthTime(time() - 10);
            $this->assertSame(
                $this->routeparser->urlFor('login'),
                $this->authorize($params)->getHeaderLine('Location')
            );
        }

        $this->logMemberOne();
        $this->assertSame(200, $this->authorize(['max_age' => '3600'])->getStatusCode());
        $this->session->urlRedirect = null;
    }

    /**
     * Invalid or unsupported parameters are reported to the site
     */
    public function testParameters(): void
    {
        $this->build();
        $this->logMemberOne();
        $cases = [
            'invalid_request' => [['nonce' => str_repeat('n', 256)], ['max_age' => 'abc']],
            'request_not_supported' => [['request' => 'jwt']],
            'request_uri_not_supported' => [['request_uri' => 'https://cloud.example.org/request']]
        ];
        foreach ($cases as $error => $requests) {
            foreach ($requests as $params) {
                $this->assertSame($error, $this->getAnswer($this->authorize($params))['error']);
            }
        }
    }

    /**
     * Change when the member signed in
     *
     * @param int $time Timestamp
     */
    private function setAuthTime(int $time): void
    {
        (new \ReflectionProperty($this->login, 'auth_time'))->setValue($this->login, $time);
    }
}
