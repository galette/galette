<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\OAuth;

use Galette\Console\Command\OAuth\ImportPlugin;
use Galette\Core\FeatureFlagManager;
use Galette\Entity\OAuthClient;
use Galette\OAuth\ImportedApplication;
use Galette\OAuth\OpenIdProvider;
use Galette\OAuth\PluginImport;
use Galette\Tests\GaletteRoutingTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function Safe\file_put_contents;
use function Safe\mkdir;
use function Safe\rmdir;
use function Safe\tempnam;
use function Safe\unlink;

/**
 * Import of the applications of the OAuth2 plugin
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PluginImportTest extends GaletteRoutingTestCase
{
    private const string SECRET = 'a-long-enough-secret-for-tests';
    private const string CONFIG = <<<YAML
        global:
            password: abc123
            redirect_uri: 'https://example.org/global'
        galette_flarum:
            password: a-long-enough-secret-for-tests
            title: 'Forum'
            redirect_logout: 'http://forum.example.org'
            redirect_uri: 'https://forum.example.org/auth/passport'
            authorize: uptodate
        galette_nc:
            password: short-secret
            title: 'Cloud <b>x</b>'
            redirect_logout: 'https://cloud.example.org'
            redirect_uri:
                - 'https://cloud.example.org/apps/sociallogin/custom_oauth2/galette'
                - 'http://cloud.example.org/apps/sociallogin/custom_oauth2/galette'
            options: teamonly
            legacy_data: true
            scopes:
                - member
                - member:localization
                - member:phones
                - Member:Groups
                - member:phone
        galette_cli:
            password: a-long-enough-secret-for-tests
            redirect_uri: 'http://127.0.0.1/callback'
            authorize: everybody
            scopes: 'member:due_date;member:localization:precise, email'
        galette_http:
            password: a-long-enough-secret-for-tests
            redirect_uri: 'http://localhost/nextcloud'
        galette_noredirect:
            password: a-long-enough-secret-for-tests
        galette_nopassword:
            redirect_uri: 'https://example.org/nopassword'
        galette_defaultpassword:
            password: abc123
            redirect_uri: 'https://example.org/defaultpassword'
        YAML;

    protected int $seed = 20261219100000;
    private string $file;
    private ?string $directory = null;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->file = tempnam(sys_get_temp_dir(), 'galette-oauth2-');
        file_put_contents($this->file, self::CONFIG);
        $this->setFlags([OpenIdProvider::FLAG]);
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        unlink($this->file);
        if ($this->directory !== null) {
            unlink($this->directory . '/config/config.yml');
            foreach (['/config', '/lib/GaletteOAuth2', '/lib', ''] as $path) {
                rmdir($this->directory . $path);
            }
        }
        parent::tearDown();
    }

    /**
     * Turn feature flags on
     *
     * @param list<string> $flags Flags
     */
    private function setFlags(array $flags): void
    {
        $this->assertTrue($this->preferences->storeFeatureFlags($flags));
        $manager = new FeatureFlagManager($this->preferences);
        $this->container->set(FeatureFlagManager::class, $manager);
        $this->container->set(OpenIdProvider::class, new OpenIdProvider($this->preferences, $manager));
    }

    /**
     * Run the command
     *
     * @param array<string, mixed> $options Options
     */
    private function runImport(array $options = []): CommandTester
    {
        $tester = new CommandTester($this->container->make(ImportPlugin::class, ['basepath' => GALETTE_ROOT]));
        $tester->execute($options + ['--file' => $this->file], ['interactive' => false]);
        return $tester;
    }

    /**
     * Read the file
     *
     * @return array<string, ImportedApplication> By identifier
     */
    private function read(): array
    {
        $applications = $this->container->get(PluginImport::class)->read($this->file);
        return array_column($applications, column_key: null, index_key: 'identifier');
    }

    /**
     * Everything that can be is kept, nothing more is given
     */
    public function testRead(): void
    {
        $applications = $this->read();
        $this->assertCount(7, $applications);
        $this->assertArrayNotHasKey('global', $applications);

        $forum = $applications['galette_flarum'];
        $client = self::notNull($forum->client);
        $this->assertSame('Forum', $client->getName());
        $this->assertSame(OpenIdProvider::DEFAULT_SCOPES, $client->getScopes());
        $this->assertSame(OAuthClient::ACCESS_UP_TO_DATE, $client->getAccessLevel());
        $this->assertFalse($client->isTrusted());
        $this->assertSame([], $client->getLogoutUris());
        $this->assertCount(1, $forum->warnings);
        $this->assertStringContainsString('http://forum.example.org', $forum->warnings[0]);

        $cloud = $applications['galette_nc'];
        $client = self::notNull($cloud->client);
        $this->assertSame(['openid', 'profile', 'email', 'phone', 'groups', 'roles'], $client->getScopes());
        $this->assertSame(OAuthClient::ACCESS_MANAGERS, $client->getAccessLevel());
        $this->assertSame(
            ['https://cloud.example.org/apps/sociallogin/custom_oauth2/galette'],
            $client->getRedirectUris()
        );
        $this->assertSame(['https://cloud.example.org'], $client->getLogoutUris());
        $warnings = implode("\n", $cloud->warnings);
        foreach (['secret is short', 'legacy_data', 'only got the town', '"member:phone" is not known', 'http://cloud.example.org/apps'] as $warning) {
            $this->assertStringContainsString($warning, $warnings);
        }
        $this->assertCount(5, $cloud->warnings);

        $cli = $applications['galette_cli'];
        $client = self::notNull($cli->client);
        $this->assertSame('galette_cli', $client->getName());
        $this->assertSame(['openid', 'profile', 'email', 'membership', 'address'], $client->getScopes());
        //as the plugin does
        $this->assertSame(OAuthClient::ACCESS_MANAGERS, $client->getAccessLevel());
        $this->assertCount(1, $cli->warnings);

        foreach (['galette_http', 'galette_noredirect', 'galette_nopassword', 'galette_defaultpassword'] as $identifier) {
            $this->assertNull($applications[$identifier]->client);
            $this->assertNotSame([], $applications[$identifier]->errors);
        }
    }

    /**
     * The command imports once, and never displays any secret
     */
    public function testCommand(): void
    {
        $tester = $this->runImport(['--dry-run' => true]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('3 application(s) would be imported', $tester->getDisplay());
        $this->assertStringNotContainsString(self::SECRET, $tester->getDisplay());
        $this->assertNull(OAuthClient::findByClientId($this->zdb, 'galette_flarum'));

        $tester = $this->runImport();
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('3 application(s) imported', $tester->getDisplay());
        $client = self::notNull(OAuthClient::findByClientId($this->zdb, 'galette_flarum'));
        $this->assertTrue($client->isActive());
        $this->assertTrue($client->isConfidential());
        $this->assertTrue($client->isSecretValid(self::SECRET));
        $this->assertFalse($client->isSecretValid(''));
        $this->assertNull(OAuthClient::findByClientId($this->zdb, 'galette_http'));

        //what has been changed since is kept
        $this->assertTrue($client->setName('Changed')->save());
        $tester = $this->runImport();
        $this->assertStringContainsString('0 application(s) imported', $tester->getDisplay());
        $this->assertSame('Changed', self::notNull(OAuthClient::findByClientId($this->zdb, 'galette_flarum'))->getName());
        $this->login->logOut();
    }

    /**
     * Errors are reported
     */
    public function testCommandErrors(): void
    {
        $tester = $this->runImport(['--file' => '/does/not/exist.yml']);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('not found', $tester->getDisplay());

        file_put_contents($this->file, "galette_a:\n    password: 'unclosed-secret\n  x: [");
        $tester = $this->runImport();
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('not a valid YAML file', $tester->getDisplay());
        $this->assertStringNotContainsString('unclosed-secret', $tester->getDisplay());

        $this->setFlags([]);
        $tester = $this->runImport();
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('openid-connect', $tester->getDisplay());
    }

    /**
     * The same from the interface, as long as there is something to import
     */
    public function testInterface(): void
    {
        $this->logSuperAdmin();
        $label = 'Import applications of the OAuth2 plugin';
        $list = fn(): string => (string)$this->app->handle($this->createRequest('oauthClients'))->getBody();
        $this->assertStringNotContainsString($label, $list());
        $this->assertSame(404, $this->app->handle($this->createRequest('importOauthClients'))->getStatusCode());

        $this->directory = GALETTE_PLUGINS_PATH . 'plugin-oauth2-import-test';
        mkdir($this->directory . '/lib/GaletteOAuth2', 0o777, recursive: true);
        mkdir($this->directory . '/config');
        file_put_contents($this->directory . '/config/config.yml', self::CONFIG);

        $this->assertStringContainsString($label, $list());
        $test_response = $this->app->handle($this->createRequest('importOauthClients'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Cloud x', $body);
        $this->assertStringNotContainsString('<b>x</b>', $body);
        $this->assertStringContainsString('Cannot be imported', $body);
        $this->assertStringNotContainsString(self::SECRET, $body);
        $this->assertNull(OAuthClient::findByClientId($this->zdb, 'galette_nc'));

        $this->expectRedirect(
            $this->app->handle($this->createRequest('doImportOauthClients', [], 'POST')),
            $this->routeparser->urlFor('oauthClients'),
            ['success_detected' => ['3 applications have been imported.']]
        );
        $this->assertNotNull(OAuthClient::findByClientId($this->zdb, 'galette_nc'));
        $this->assertStringNotContainsString($label, $list());

        //an unreadable file does not break the page
        file_put_contents($this->directory . '/config/config.yml', "a:\n  b: 'c\n d: [");
        $this->assertStringNotContainsString($label, $list());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'cannot be read, see line');
        $this->flash_data = [];
    }

    /**
     * Groups managers were part of the team
     */
    public function testManagersAccess(): void
    {
        $member = $this->getMemberOne();
        $id = self::notNull($member->id);
        $access = $this->container->get(\Galette\OAuth\MemberAccess::class);
        $client = (new OAuthClient($this->zdb))->setAccessLevel(OAuthClient::ACCESS_MANAGERS);
        $this->assertFalse($access->isAllowed($client, $id));

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Managed');
        $this->assertTrue($group->store());
        $this->assertTrue($group->setManagers([$member]));
        $this->assertTrue($access->isAllowed($client, $id));
        $this->assertFalse($access->isAllowed($client->setAccessLevel(OAuthClient::ACCESS_STAFF), $id));
    }
}
