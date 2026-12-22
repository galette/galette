<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Entity\OAuthClient;
use Galette\OAuth\ApplicationModel;
use Galette\Tests\GaletteRoutingTestCase;

/**
 * Applications controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class OAuthClientsController extends GaletteRoutingTestCase
{
    protected int $seed = 20261218233000;

    /**
     * Members cannot manage applications
     */
    public function testMemberRefused(): void
    {
        $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        foreach (['oauthClients' => [], 'addOauthClient' => [], 'editOauthClient' => ['id' => '1'], 'removeOauthClient' => ['id' => '1']] as $route => $args) {
            $this->expectAuthMiddlewareRefused($this->app->handle($this->createRequest($route, $args)));
        }
    }

    /**
     * Applications can be prepared while signing in is disabled, the list tells it
     */
    public function testSignInDisabled(): void
    {
        $this->assertTrue($this->preferences->updateApiEnabled(enabled: true));
        $this->logSuperAdmin();
        $message = 'Signing in on other sites is disabled on this instance';
        $body = (string)$this->app->handle($this->createRequest('oauthClients'))->getBody();
        $this->assertStringContainsString($message, $body);
        $this->assertStringNotContainsString('The REST API is disabled', $body);
        $this->expectOK($this->app->handle($this->createRequest('addOauthClient')));

        $this->assertTrue($this->preferences->updateOpenIdEnabled(enabled: true));
        $body = (string)$this->app->handle($this->createRequest('oauthClients'))->getBody();
        $this->assertStringNotContainsString($message, $body);
    }

    /**
     * Add, change and remove an application
     */
    public function testLifecycle(): void
    {
        $this->logSuperAdmin();

        $test_response = $this->app->handle($this->createRequest('oauthClients'));
        $this->expectOK($test_response);
        $this->assertStringContainsString('galette-mobile', (string)$test_response->getBody());
        //the API is disabled by default: applications can be prepared nevertheless
        $message = 'The REST API is disabled on this instance';
        $this->assertStringContainsString($message, (string)$test_response->getBody());
        $this->assertTrue($this->preferences->updateApiEnabled(enabled: true));
        $test_response = $this->app->handle($this->createRequest('oauthClients'));
        $this->assertStringNotContainsString($message, (string)$test_response->getBody());
        $this->expectOK($this->app->handle($this->createRequest('addOauthClient')));

        $test_response = $this->app->handle(
            $this->createRequest('doAddOauthClient', [], 'POST')
                ->withParsedBody(['name' => 'Website', 'redirect_uris' => 'javascript:<b>x</b>', 'active' => '1', 'scopes' => ['read']])
        );
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('is not a valid redirect URI', $body);
        $this->assertStringNotContainsString('<b>x</b>', $body);
        $this->assertCount(1, OAuthClient::getList($this->zdb));
        $this->flash_data = [];

        $post = [
            'name' => 'Website',
            'redirect_uris' => 'https://example.org/callback',
            'confidential' => '1',
            'active' => '1',
            'scopes' => ['read']
        ];
        $test_response = $this->app->handle($this->createRequest('doAddOauthClient', [], 'POST')->withParsedBody($post));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('<code>/oauth/token</code>', (string)$test_response->getBody());
        $this->assertSame(1, \Safe\preg_match('/value="(gos_[A-Za-z0-9_-]{43})"/', (string)$test_response->getBody(), $matches));
        $secret = self::notNull($matches[1] ?? null);
        $clients = array_filter(
            OAuthClient::getList($this->zdb),
            static fn(OAuthClient $client): bool => $client->getName() === 'Website'
        );
        $client = self::notNull(array_shift($clients));
        $this->assertTrue($client->isSecretValid($secret));

        $args = ['id' => (string)$client->getId()];
        $test_response = $this->app->handle($this->createRequest('editOauthClient', $args));
        $this->expectOK($test_response);
        $this->assertStringNotContainsString($secret, (string)$test_response->getBody());

        $test_response = $this->app->handle(
            $this->createRequest('doEditOauthClient', $args, 'POST')
                ->withParsedBody(['name' => 'Other', 'redirect_uris' => 'https://example.org/other', 'scopes' => ['read']])
        );
        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('oauthClients'),
            ['success_detected' => ['Application has been stored.']]
        );
        $stored = new OAuthClient($this->zdb, $client->getId());
        $this->assertSame('Other', $stored->getName());
        $this->assertFalse($stored->isActive());
        $this->assertTrue($stored->isSecretValid($secret));

        $this->assertSame(200, $this->app->handle($this->createRequest('removeOauthClient', $args))->getStatusCode());
        $test_response = $this->app->handle(
            $this->createRequest('doRemoveOauthClient', $args, 'POST')->withParsedBody(['confirm' => '1'])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertCount(1, OAuthClient::getList($this->zdb));
        $this->assertSame(404, $this->app->handle($this->createRequest('editOauthClient', $args))->getStatusCode());
        $this->flash_data = [];
    }

    /**
     * Build a request for the form of a kind of site
     *
     * @param string $model Kind of site
     */
    private function createModelRequest(string $model): \Slim\Psr7\Request
    {
        $request = $this->createRequest('addOauthClient');
        return $request->withQueryParams(['model' => $model]);
    }

    /**
     * Sites send members back to the address their extension gives, once logged out
     */
    public function testModelLogoutUris(): void
    {
        $address = 'https://example.org/site/';
        $this->assertSame(['https://example.org/site/doku.php'], ApplicationModel::DokuWiki->getLogoutUris($address, 'fr_FR'));
        $this->assertSame(
            [
                'https://example.org/site/wp-login.php?loggedout=true&wp_lang=fr_FR',
                'https://example.org/site/wp-login.php?loggedout=true&wp_lang=en_US',
                'https://example.org/site/',
                'https://example.org/site'
            ],
            ApplicationModel::WordPress->getLogoutUris($address, 'fr_FR')
        );
        $this->assertCount(3, ApplicationModel::WordPress->getLogoutUris($address, 'en_US'));
        $this->assertSame([], ApplicationModel::Other->getLogoutUris($address, 'fr_FR'));
    }

    /**
     * Sites send members back to a path that depends on their extension
     */
    public function testModelRedirectUris(): void
    {
        $address = 'https://example.org/site/';
        $this->assertSame(
            ['https://example.org/site/openid-connect/generic'],
            ApplicationModel::Drupal->getRedirectUris($address)
        );
        $this->assertSame(
            ['https://example.org/site/auth/oidc?provider=galette'],
            ApplicationModel::Flarum->getRedirectUris($address)
        );

        foreach ([ApplicationModel::Drupal, ApplicationModel::Flarum] as $model) {
            $this->assertSame([], $model->getLogoutUris($address, 'fr_FR'));
            $this->assertSame(['openid', 'profile', 'email'], $model->getScopes());

            $this->logSuperAdmin();
            $body = (string)$this->app->handle($this->createRequest('addOauthClient'))->getBody();
            $this->assertStringContainsString('model=' . $model->value, $body);
            $this->assertStringContainsString($model->getExtension(), $body);
            $body = (string)$this->app->handle($this->createModelRequest($model->value))->getBody();
            $this->assertStringContainsString('value="' . $model->getName() . '"', $body);
            $this->assertStringContainsString('name="address"', $body);
        }
    }

    /**
     * Only the address of a common site is needed
     */
    public function testModel(): void
    {
        $this->preferences->pref_galette_url = 'https://asso.example.org/';
        $this->logSuperAdmin();

        $body = (string)$this->app->handle($this->createModelRequest('nextcloud'))->getBody();
        $this->assertStringContainsString('value="Nextcloud"', $body);
        $this->assertStringContainsString('name="address"', $body);
        $this->assertStringNotContainsString('name="redirect_uris"', $body);
        $this->assertMatchesRegularExpression('/id="scope_groups" value="groups" checked="checked"/', $body);

        $post = [
            'model' => 'nextcloud',
            'name' => 'Files',
            'address' => 'http://cloud.example.org',
            'confidential' => '1',
            'trusted' => '1',
            'access_level' => OAuthClient::ACCESS_UP_TO_DATE,
            'active' => '1',
            'scopes' => ['openid', 'email']
        ];
        $add = fn(array $post): string => (string)$this->app->handle(
            $this->createRequest('doAddOauthClient', [], 'POST')->withParsedBody($post)
        )->getBody();
        $body = $add($post);
        $this->assertStringContainsString('is not a valid redirect URI', $body);
        //what was typed is kept
        $this->assertStringContainsString('value="http://cloud.example.org"', $body);
        $this->assertStringContainsString('At least one redirect URI', $add(['address' => ''] + $post));
        $this->assertStringContainsString('spared from agreeing', $add(array_diff_key($post, ['confidential' => ''])));
        $this->assertStringContainsString('Choose who can use', $add(['access_level' => 'nobody'] + $post));
        $this->assertCount(1, OAuthClient::getList($this->zdb));
        $this->flash_data = [];

        $body = $add(['address' => ' https://cloud.example.org/files/ '] + $post);
        $this->assertSame(1, \Safe\preg_match('/value="(gos_[A-Za-z0-9_-]{43})"/', $body, $matches));
        $secret = self::notNull($matches[1] ?? null);
        $client = $this->getClient('Files');
        $this->assertSame(
            [
                'https://cloud.example.org/files/apps/user_oidc/code',
                'https://cloud.example.org/files/index.php/apps/user_oidc/code'
            ],
            $client->getRedirectUris()
        );
        $this->assertSame(['https://cloud.example.org/files/', 'https://cloud.example.org/files'], $client->getLogoutUris());
        $this->assertTrue($client->isTrusted());
        $this->assertSame(OAuthClient::ACCESS_UP_TO_DATE, $client->getAccessLevel());

        //the list tells it
        $body = (string)$this->app->handle($this->createRequest('oauthClients'))->getBody();
        $this->assertStringContainsString('Members whose dues are up to date', $body);
        $this->assertStringContainsString('Application of the association', $body);

        //a lost secret is replaced, once confirmed
        $args = ['id' => (string)$client->getId()];
        $request = $this->createRequest('doRenewOauthClientSecret', $args, 'POST');
        $this->expectRedirect(
            $this->app->handle($request),
            $this->routeparser->urlFor('editOauthClient', $args),
            ['error_detected' => ['Confirm that you can change the settings of the application.']]
        );
        $this->assertTrue($this->getClient('Files')->isSecretValid($secret));
        $test_response = $this->app->handle($request->withParsedBody(['confirm' => '1']));
        $this->expectOK($test_response);
        $this->assertSame(1, \Safe\preg_match('/value="(gos_[A-Za-z0-9_-]{43})"/', (string)$test_response->getBody(), $matches));
        $client = $this->getClient('Files');
        $this->assertFalse($client->isSecretValid($secret));
        $this->assertTrue($client->isSecretValid(self::notNull($matches[1] ?? null)));

        //there is none to replace for a public application
        $mobile = self::notNull(OAuthClient::findByClientId($this->zdb, 'galette-mobile'));
        $request = $this->createRequest('doRenewOauthClientSecret', ['id' => (string)$mobile->getId()], 'POST');
        $this->assertSame(404, $this->app->handle($request->withParsedBody(['confirm' => '1']))->getStatusCode());
        $this->flash_data = [];
    }

    /**
     * Get an application from its name
     *
     * @param string $name Name
     */
    private function getClient(string $name): OAuthClient
    {
        $clients = array_filter(
            OAuthClient::getList($this->zdb),
            static fn(OAuthClient $client): bool => $client->getName() === $name
        );
        $this->assertCount(1, $clients);
        return self::notNull(array_shift($clients));
    }

    /**
     * A site members sign in on is given what its administrator chose
     */
    public function testOpenIdApplication(): void
    {
        $this->preferences->pref_galette_url = '';
        $this->logSuperAdmin();

        $warning = 'until its address is set in the preferences';
        //the kind of site is asked first
        $body = (string)$this->app->handle($this->createRequest('addOauthClient'))->getBody();
        $this->assertStringContainsString($warning, $body);
        $this->assertStringContainsString('?model=nextcloud', $body);
        $this->assertStringNotContainsString('name="redirect_uris"', $body);
        $body = (string)$this->app->handle($this->createModelRequest('other'))->getBody();
        $this->assertStringContainsString($warning, $body);
        $this->assertStringContainsString('name="redirect_uris"', $body);
        $this->assertMatchesRegularExpression('/id="scope_email" value="email" checked="checked"/', $body);
        $this->assertMatchesRegularExpression('/id="scope_read" value="read"\/>/', $body);

        $this->preferences->pref_galette_url = 'https://asso.example.org/';
        $post = [
            'name' => 'Cloud',
            'redirect_uris' => 'https://cloud.example.org/callback',
            'confidential' => '1',
            'active' => '1',
            'scopes' => ['email', 'groups', 'unknown']
        ];
        $test_response = $this->app->handle($this->createRequest('doAddOauthClient', [], 'POST')->withParsedBody($post));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString($warning, $body);
        $this->assertStringContainsString('value="https://asso.example.org"', $body);
        $this->assertStringContainsString('https://asso.example.org/oauth/token', $body);

        $clients = array_filter(OAuthClient::getList($this->zdb), static fn(OAuthClient $client): bool => $client->getName() === 'Cloud');
        $this->assertCount(1, $clients);
        $client = self::notNull(array_shift($clients));
        $this->assertSame(['openid', 'email', 'groups'], $client->getScopes());

        //at least one is needed
        unset($post['scopes']);
        $test_response = $this->app->handle(
            $this->createRequest('doEditOauthClient', ['id' => (string)$client->getId()], 'POST')->withParsedBody($post)
        );
        $this->assertStringContainsString('Invalid scopes.', (string)$test_response->getBody());
        $this->flash_data = [];
    }
}
