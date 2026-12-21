<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Controllers\AdvancedConfigController;
use Galette\Core\CacheManager;
use Galette\Tests\GaletteRoutingTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

use function Safe\define;
use function Safe\file_put_contents;
use function Safe\glob;
use function Safe\mkdir;
use function Safe\preg_match;
use function Safe\rmdir;
use function Safe\unlink;

/**
 * Advanced configuration controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class AdvancedConfigControllerTest extends GaletteRoutingTestCase
{
    protected int $seed = 20260824104500;

    /** Password used by the tests confirming access to the page */
    private const string PASSWORD = 'aV3ry-S3cret!';

    /**
     * Log in as superadmin and get through the password confirmation
     */
    private function reachPage(): void
    {
        $this->logSuperAdmin();
        $this->assertTrue(
            $this->preferences->setValue('pref_admin_pass', self::PASSWORD, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $request = $this->createRequest('confirmAdvancedConfig', method: 'POST')
            ->withParsedBody(['password' => self::PASSWORD]);
        $test_response = $this->app->handle($request);

        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('advancedConfig')]],
            $test_response->getHeaders()
        );
    }

    /**
     * The tab the page was left on survives the password confirmation
     */
    public function testConfirmationKeepsTab(): void
    {
        $this->logSuperAdmin();
        $this->assertTrue($this->preferences->setValue('pref_admin_pass', self::PASSWORD, $this->login));

        $request = $this->createRequest('advancedConfig', query_params: ['tab' => 'features']);
        $body = (string)$this->app->handle($request)->getBody();
        $this->assertStringContainsString('<input type="hidden" name="tab" value="features"/>', $body);

        //an unknown tab falls back to the default one
        $request = $this->createRequest('advancedConfig', query_params: ['tab' => '"><script>']);
        $body = (string)$this->app->handle($request)->getBody();
        $this->assertStringContainsString('<input type="hidden" name="tab" value="settings"/>', $body);

        $request = $this->createRequest('confirmAdvancedConfig', method: 'POST')
            ->withParsedBody(['password' => self::PASSWORD, 'tab' => 'features']);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('advancedConfig') . '?tab=features']],
            $test_response->getHeaders()
        );

        $body = (string)$this->app->handle(
            $this->createRequest('advancedConfig', query_params: ['tab' => 'features'])
        )->getBody();
        $this->assertStringContainsString('class="ui active tab segment" data-tab="features"', $body);
    }

    /**
     * Every route of the page is reserved to the superadmin
     */
    public function testRoutesAreSuperAdminOnly(): void
    {
        $authenticate = $this->container->get(\Galette\Middleware\Authenticate::class);

        foreach (
            [
                'advancedConfig',
                'saveAdvancedConfig',
                'resetAdvancedConfig',
                'saveFeatureFlagAdvancedConfig',
                'clearCacheAdvancedConfig',
                'closeSessionsAdvancedConfig',
                'revokeApiAccessesAdvancedConfig',
            ] as $route
        ) {
            $this->assertSame(
                'superadmin',
                $authenticate->getAclFor($route),
                $route . ' is not reserved to the superadmin'
            );
        }
    }

    /**
     * Anonymous visitors are sent to the login page
     */
    public function testPageRequiresLogin(): void
    {
        $test_response = $this->app->handle($this->createRequest('advancedConfig'));
        $this->expectLogin($test_response);
    }

    /**
     * Storing then resetting one setting, through the page
     */
    public function testSaveThenReset(): void
    {
        $this->reachPage();
        $default = $this->preferences->getDefaults()['pref_numrows'];

        $request = $this->createRequest('saveAdvancedConfig', method: 'POST')
            ->withParsedBody(['name' => 'pref_numrows', 'value' => '42']);
        $test_response = $this->app->handle($request);

        $this->assertSame(['Location' => [$this->routeparser->urlFor('advancedConfig')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ["Preference 'pref_numrows' has been stored."]]);

        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame(42, $prefs->pref_numrows);

        $request = $this->createRequest('resetAdvancedConfig', method: 'POST')
            ->withParsedBody(['name' => 'pref_numrows']);
        $test_response = $this->app->handle($request);

        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ["Preference 'pref_numrows' has been reset to its default."]]);

        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame($default, $prefs->pref_numrows);
    }

    /**
     * Enabling then disabling the API or webhooks is kept in the history
     */
    public function testServiceSwitchesHistory(): void
    {
        $this->reachPage();
        $steps = [
            ['saveAdvancedConfig', ['name' => 'pref_api_enabled', 'value' => '1'], 'REST API enabled', true],
            ['resetAdvancedConfig', ['name' => 'pref_api_enabled'], 'REST API disabled', false],
            ['saveAdvancedConfig', ['name' => 'pref_openid_enabled', 'value' => '1'], 'Sign in on other sites enabled', true],
            ['resetAdvancedConfig', ['name' => 'pref_openid_enabled'], 'Sign in on other sites disabled', false],
            ['saveAdvancedConfig', ['name' => 'pref_webhooks_enabled', 'value' => '1'], 'Webhooks enabled', true],
            ['resetAdvancedConfig', ['name' => 'pref_webhooks_enabled'], 'Webhooks disabled', false]
        ];
        foreach ($steps as [$route, $post, $action, $expected]) {
            $test_response = $this->app->handle($this->createRequest($route, method: 'POST')->withParsedBody($post));
            $this->assertSame(301, $test_response->getStatusCode());
            $this->flash_data = [];
            $this->assertSame($expected, (new \Galette\Core\Preferences($this->zdb))->{$post['name']});

            $select = $this->zdb->select(\Galette\Core\History::TABLE);
            $select->where(['action_log' => $action]);
            $this->assertCount(1, $this->zdb->execute($select));
        }
    }

    /**
     * Turning an experimental feature on then off, through the page
     */
    public function testTurnFeatureOnThenOff(): void
    {
        $this->reachPage();
        $redirect = ['Location' => [$this->routeparser->urlFor('advancedConfig') . '?tab=features']];

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $this->assertStringContainsString('<code>two-factor-required</code>', $body);
        $this->assertStringNotContainsString('power off icon', $body);

        $request = $this->createRequest('saveFeatureFlagAdvancedConfig', method: 'POST')
            ->withParsedBody(['flag' => 'two-factor-required', 'value' => '1']);
        $test_response = $this->app->handle($request);

        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame($redirect, $test_response->getHeaders());
        $this->expectFlashData(['success_detected' => ['Feature turned on: two-factor-required.']]);

        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame(['two-factor-required'], $prefs->getFeatureFlags());
        $this->assertTrue((new \Galette\Core\FeatureFlagManager($prefs))->isEnabled('two-factor-required'));

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $this->assertStringContainsString('power off icon', $body);

        $request = $this->createRequest('saveFeatureFlagAdvancedConfig', method: 'POST')
            ->withParsedBody(['flag' => 'two-factor-required', 'value' => '0']);
        $test_response = $this->app->handle($request);

        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['Feature turned off: two-factor-required.']]);

        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame([], $prefs->getFeatureFlags());
    }

    /**
     * A feature declared outside of the page cannot be changed from it
     */
    public function testDeclaredFeatureIsLocked(): void
    {
        $this->reachPage();
        $form = '<input type="hidden" name="flag" value="two-factor-required"/>';

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $this->assertStringContainsString($form, $body);

        $_ENV['GALETTE_FEATURE_TWO-FACTOR-REQUIRED'] = '1';
        try {
            $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        } finally {
            unset($_ENV['GALETTE_FEATURE_TWO-FACTOR-REQUIRED']);
        }
        $this->assertStringNotContainsString($form, $body);
        $this->assertStringContainsString('Declared in behavior.inc.php or in the environment, which takes precedence.', $body);
    }

    /**
     * Only registered features can be turned on from the page
     */
    public function testTurnOnRefusesUnknown(): void
    {
        $this->reachPage();

        $request = $this->createRequest('saveFeatureFlagAdvancedConfig', method: 'POST')
            ->withParsedBody(['flag' => 'unknown', 'value' => '1']);
        $test_response = $this->app->handle($request);

        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['An error occurred :(']]);

        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame([], $prefs->getFeatureFlags());
    }

    /**
     * A refused value comes back as an error, and nothing is stored
     */
    public function testRefusedValue(): void
    {
        $this->reachPage();
        $stored = $this->preferences->pref_card_vsize;

        $request = $this->createRequest('saveAdvancedConfig', method: 'POST')
            ->withParsedBody(['name' => 'pref_card_vsize', 'value' => '12']);
        $test_response = $this->app->handle($request);

        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(
            ['error_detected' => ['- The card height have to be an integer between 40 and 55!']]
        );

        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame($stored, $prefs->pref_card_vsize);
    }

    /**
     * The superadmin gets the whole list
     */
    public function testPageListsEverySetting(): void
    {
        $this->reachPage();

        $test_response = $this->app->handle($this->createRequest('advancedConfig'));
        $this->expectOK($test_response);

        $body = (string)$test_response->getBody();
        //a setting the settings form does show
        $this->assertStringContainsString('pref_numrows', $body);
        //and one it does not
        $this->assertStringContainsString('pref_registration_uuid', $body);
        //secrets are listed but never rendered
        $this->assertStringContainsString('pref_admin_pass', $body);
        $this->assertStringNotContainsString((string)$this->preferences->pref_admin_pass, $body);

        //experimental settings carry the mark, the second factor no longer does
        $row = function (string $name) use ($body): string {
            $this->assertSame(1, preg_match('/<tr data-name="' . $name . '".*?<\/tr>/s', $body, $matches));
            $this->assertArrayHasKey(0, $matches);
            return $matches[0];
        };
        $this->assertStringContainsString('circular basic flask icon', $row('pref_mail_batch_size'));
        $this->assertStringNotContainsString('circular basic flask icon', $row('pref_2fa_mode'));
        $this->assertStringNotContainsString('circular basic flask icon', $row('pref_throttle_second_factor_attempts'));
    }

    /**
     * A value Galette maintains is shown, but offers no way to change it
     */
    public function testReadOnlyRowsOfferNoControl(): void
    {
        $this->reachPage();
        $uuid = $this->preferences->generateUUID('instance');

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();

        //listed, with its value
        $this->assertStringContainsString('pref_instance_uuid', $body);
        $this->assertStringContainsString($uuid, $body);
        //but no field to change it
        $this->assertStringNotContainsString('cfg_pref_instance_uuid', $body);
        //while an editable one does have its form
        $this->assertStringContainsString('cfg_pref_numrows', $body);
    }

    /**
     * The page asks for the password before showing anything
     */
    public function testPasswordIsRequired(): void
    {
        $this->logSuperAdmin();

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $this->assertStringContainsString('name="password"', $body);
        //no setting leaks through the confirmation screen
        $this->assertStringNotContainsString('pref_numrows', $body);

        $this->reachPage();

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        //emergency actions ask for it again, the confirmation screen is gone
        $this->assertStringNotContainsString('id="password"', $body);
        $this->assertStringContainsString('pref_numrows', $body);
    }

    /**
     * A wrong password says so, and is logged
     */
    public function testWrongPasswordIsRefused(): void
    {
        $this->logSuperAdmin();

        $request = $this->createRequest('confirmAdvancedConfig', method: 'POST')
            ->withParsedBody(['password' => 'not the one']);
        $test_response = $this->app->handle($request);

        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['Wrong password!']]);
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Wrong password given to reach the advanced configuration page.'
        );

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $this->assertStringContainsString('name="password"', $body);
    }

    /**
     * Wrong passwords count as failed logins, and lock the page out
     */
    public function testWrongPasswordsAreThrottled(): void
    {
        $this->logSuperAdmin();
        $this->assertTrue(
            $this->preferences->setValue('pref_admin_pass', self::PASSWORD, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        for ($i = 0; $i < $this->preferences->pref_throttle_account_ip_attempts; $i++) {
            $request = $this->createRequest('confirmAdvancedConfig', method: 'POST')
                ->withParsedBody(['password' => 'not the one']);
            $this->app->handle($request);
            $this->expectFlashData(['error_detected' => ['Wrong password!']]);
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                'Wrong password given to reach the advanced configuration page.'
            );
        }

        $throttle = new \Galette\Core\AuthThrottle($this->zdb, $this->preferences, clean: false);
        $this->assertGreaterThan(0, $throttle->getRetryDelay($this->preferences->pref_admin_login));

        //the right one is refused as well, until the delay has passed
        $request = $this->createRequest('confirmAdvancedConfig', method: 'POST')
            ->withParsedBody(['password' => self::PASSWORD]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['Too many failed attempts. Please try again later.']]);

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $this->assertStringContainsString('name="password"', $body);
    }

    /**
     * The cache tab sums caches up, and clears them all at once
     */
    public function testClearCache(): void
    {
        $this->reachPage();
        $redirect = ['Location' => [$this->routeparser->urlFor('advancedConfig') . '?tab=cache']];
        $cfile = GALETTE_CACHE_DIR . 'releases.cache';
        file_put_contents($cfile, 'releases');

        try {
            $body = (string)$this->app->handle(
                $this->createRequest('advancedConfig', query_params: ['tab' => 'cache'])
            )->getBody();
            $this->assertStringContainsString('class="ui active tab segment" data-tab="cache"', $body);
            $this->assertStringContainsString('<div class="card" data-cache="all">', $body);
            $this->assertStringContainsString('name="cache" value="all"', $body);
            //tests cache directory has no previous versions next to it
            $this->assertStringNotContainsString('data-cache="old_versions"', $body);
            $this->assertStringNotContainsString('value="old_versions"', $body);

            //one cache only is for the command line
            $request = $this->createRequest('clearCacheAdvancedConfig', method: 'POST')
                ->withParsedBody(['cache' => 'releases']);
            $test_response = $this->app->handle($request);

            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['error_detected' => ['Unknown cache.']]);
            $this->assertFileExists($cfile);

            $request = $this->createRequest('clearCacheAdvancedConfig', method: 'POST')
                ->withParsedBody(['cache' => 'all']);
            $test_response = $this->app->handle($request);

            $this->assertSame(301, $test_response->getStatusCode());
            $this->assertSame($redirect, $test_response->getHeaders());
            $this->expectFlashData(['success_detected' => ['Cache has been cleared.']]);
            $this->assertFileDoesNotExist($cfile);
        } finally {
            if (file_exists($cfile)) {
                unlink($cfile);
            }
        }
    }

    /**
     * Signing everybody out, but the super administrator
     */
    public function testCloseSessions(): void
    {
        $this->reachPage();
        //the password has just been changed, which closes the session otherwise
        $this->login->logAdmin($this->preferences->pref_admin_login, $this->preferences, challenge: false);
        //opened a while ago
        (new \ReflectionProperty(\Galette\Core\Login::class, 'opened_at'))->setValue($this->login, time() - 60);
        $this->session->login = $this->login;
        $redirect = ['Location' => [$this->routeparser->urlFor('advancedConfig') . '?tab=emergency']];

        $body = (string)$this->app->handle(
            $this->createRequest('advancedConfig', query_params: ['tab' => 'emergency'])
        )->getBody();
        $this->assertStringContainsString('class="ui active tab segment" data-tab="emergency"', $body);
        $this->assertStringContainsString('action="' . $this->routeparser->urlFor('closeSessionsAdvancedConfig') . '"', $body);
        //no token: nothing to revoke
        $this->assertMatchesRegularExpression('/<button type="submit" class="ui labeled icon red button" disabled="disabled">\s*<i class="ban icon"/', $body);

        //password is asked again
        $request = $this->createRequest('closeSessionsAdvancedConfig', method: 'POST')
            ->withParsedBody(['password' => 'not the one']);
        $test_response = $this->app->handle($request);
        $this->assertSame($redirect, $test_response->getHeaders());
        $this->expectFlashData(['error_detected' => ['Wrong password!']]);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Wrong password given for an emergency action.');
        $this->preferences->load();
        $this->assertSame(0, $this->preferences->pref_sessions_valid_from);

        $request = $this->createRequest('closeSessionsAdvancedConfig', method: 'POST')
            ->withParsedBody(['password' => self::PASSWORD]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame($redirect, $test_response->getHeaders());
        $this->expectFlashData(['success_detected' => ['All sessions have been closed, but yours.']]);
        $this->preferences->load();
        $this->assertGreaterThan(0, $this->preferences->pref_sessions_valid_from);

        //this session is still open
        $login = \Galette\Core\Login::fromSession($this->session, $this->zdb, $this->i18n);
        $this->assertTrue($login->isSuperAdmin());
    }

    /**
     * Revoking every API access
     */
    public function testRevokeApiAccesses(): void
    {
        $this->reachPage();
        $member = $this->getMemberOne();
        foreach (['First', 'Second'] as $name) {
            $token = (new \Galette\Entity\ApiToken($this->zdb))
                ->setMemberId((int)$member->id)
                ->setName($name)
                ->setScopes([\Galette\Entity\ApiToken::SCOPE_READ]);
            $this->assertTrue($token->save());
        }

        $body = (string)$this->app->handle(
            $this->createRequest('advancedConfig', query_params: ['tab' => 'emergency'])
        )->getBody();
        $this->assertStringContainsString('2 accesses are open', $body);
        $this->assertStringContainsString('action="' . $this->routeparser->urlFor('revokeApiAccessesAdvancedConfig') . '"', $body);

        $request = $this->createRequest('revokeApiAccessesAdvancedConfig', method: 'POST')
            ->withParsedBody([]);
        $this->app->handle($request);
        $this->expectFlashData(['error_detected' => ['Wrong password!']]);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Wrong password given for an emergency action.');
        $this->assertCount(2, \Galette\Entity\ApiToken::getList($this->zdb));

        $request = $this->createRequest('revokeApiAccessesAdvancedConfig', method: 'POST')
            ->withParsedBody(['password' => self::PASSWORD]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('advancedConfig') . '?tab=emergency']],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['success_detected' => ['2 API accesses have been revoked.']]);
        $this->assertCount(0, \Galette\Entity\ApiToken::getList($this->zdb));
    }

    /**
     * Emergency actions need a recent confirmation, even with the password
     */
    public function testEmergencyRequiresConfirmation(): void
    {
        $this->reachPage();
        $this->session->advanced_config_confirmed_at = time() - AdvancedConfigController::CONFIRM_LIFETIME - 1;

        foreach (['closeSessionsAdvancedConfig', 'revokeApiAccessesAdvancedConfig'] as $route) {
            $request = $this->createRequest($route, method: 'POST')
                ->withParsedBody(['password' => self::PASSWORD]);
            $test_response = $this->app->handle($request);
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['error_detected' => ['Please confirm your password again.']]);
        }
        $this->preferences->load();
        $this->assertSame(0, $this->preferences->pref_sessions_valid_from);
    }

    /**
     * Caches "Clear cache" keeps are not counted in its figures
     */
    public function testClearCacheFiguresLeaveSensitiveOut(): void
    {
        $this->reachPage();
        $dir = GALETTE_DATA_PATH . 'cachefigures-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/telemetry.cache', 'sent');
        $this->container->set(CacheManager::class, new CacheManager($dir));

        try {
            $body = (string)$this->app->handle(
                $this->createRequest('advancedConfig', query_params: ['tab' => 'cache'])
            )->getBody();
            $this->assertMatchesRegularExpression('/<div class="meta">0 files?<\/div>/', $body);
            $this->assertMatchesRegularExpression('/value="all"[^>]* disabled>/', $body);

            file_put_contents($dir . '/releases.cache', 'releases');
            $body = (string)$this->app->handle(
                $this->createRequest('advancedConfig', query_params: ['tab' => 'cache'])
            )->getBody();
            $this->assertMatchesRegularExpression('/<div class="meta">1 file<\/div>/', $body);
            $this->assertDoesNotMatchRegularExpression('/value="all"[^>]* disabled>/', $body);
        } finally {
            array_map(unlink(...), glob($dir . '/*'));
            rmdir($dir);
        }
    }

    /**
     * Clearing cache requires a fresh password confirmation
     */
    public function testClearCacheRequiresConfirmation(): void
    {
        $this->reachPage();
        $this->session->advanced_config_confirmed_at = time() - AdvancedConfigController::CONFIRM_LIFETIME - 1;
        $cfile = GALETTE_CACHE_DIR . 'releases.cache';
        file_put_contents($cfile, 'releases');

        try {
            $request = $this->createRequest('clearCacheAdvancedConfig', method: 'POST')
                ->withParsedBody(['cache' => 'all']);
            $test_response = $this->app->handle($request);

            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['error_detected' => ['Please confirm your password again.']]);
            $this->assertFileExists($cfile);
        } finally {
            unlink($cfile);
        }
    }

    /**
     * The confirmation expires, and writing is refused once it has
     */
    public function testConfirmationExpires(): void
    {
        $this->reachPage();

        //pretend the confirmation happened just beyond its lifetime
        $lifetime = \Galette\Controllers\AdvancedConfigController::CONFIRM_LIFETIME;
        $this->session->advanced_config_confirmed_at = time() - $lifetime - 1;

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $this->assertStringContainsString('name="password"', $body);

        $request = $this->createRequest('saveAdvancedConfig', method: 'POST')
            ->withParsedBody(['name' => 'pref_numrows', 'value' => '42']);
        $test_response = $this->app->handle($request);

        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['Please confirm your password again.']]);

        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertNotSame(42, $prefs->pref_numrows);
    }

    /**
     * A colour is the same colour whatever the case it was typed in
     */
    public function testColourCaseIsNotAChange(): void
    {
        $this->reachPage();

        $default = $this->preferences->getDefaults()['pref_card_tcol'];
        $this->assertSame('#FFFFFF', $default);

        $this->assertTrue(
            $this->preferences->setValue('pref_card_tcol', '#ffffff', $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        //stored as typed, validateValue() does not touch the case
        $this->assertSame('#ffffff', $this->preferences->pref_card_tcol);

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $row = $this->rowFor($body, 'pref_card_tcol');
        $this->assertStringContainsString('>' . _T("default") . '<', $row);
        $this->assertStringNotContainsString('>' . _T("modified") . '<', $row);

        //a genuinely different colour is still reported as modified
        $this->preferences->setValue('pref_card_tcol', '#123456', $this->login);
        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $row = $this->rowFor($body, 'pref_card_tcol');
        $this->assertStringContainsString('>' . _T("modified") . '<', $row);

        $this->preferences->resetValue('pref_card_tcol', $this->login);
    }

    /**
     * Every status the table can show is explained in the legend
     */
    public function testLegendCoversEveryStatus(): void
    {
        $this->reachPage();

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();

        $this->assertStringContainsString('id="legende"', $body);
        $this->assertStringContainsString('show_legend', $body);

        foreach (['default', 'modified', 'read-only', 'secret', 'locked', 'unknown'] as $status) {
            $this->assertStringContainsString(
                '>' . _T($status) . '<',
                $body,
                'status ' . $status . ' missing from the legend'
            );
        }
    }

    /**
     * A preference a plugin declares is listed, editable, and credited to it
     */
    public function testPluginPreferenceIsEditable(): void
    {
        $this->reachPage();

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $row = $this->rowFor($body, 'pref_plugin1_label');

        $this->assertStringContainsString('>plugin1<', $row, 'owning plugin not shown');
        $this->assertStringContainsString('name="value"', $row, 'not offered for edition');
    }

    /**
     * A row nothing describes is still rendered
     *
     * Such rows exist in the field, left by an older version or by a plugin
     * that has been removed, and they carry none of what the table shows for
     * a described one.
     */
    public function testUnknownRowIsRendered(): void
    {
        $this->reachPage();

        $insert = $this->zdb->insert(\Galette\Core\Preferences::TABLE);
        $insert->values(['nom_pref' => 'pref_left_over', 'val_pref' => 'from an older version']);
        $this->zdb->execute($insert);
        //the instance the page renders from was loaded before that row existed
        $this->preferences->load();

        try {
            $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
            $row = $this->rowFor($body, 'pref_left_over');

            $this->assertStringContainsString('>' . _T("unknown") . '<', $row);
            $this->assertStringContainsString('from an older version', $row);
            $this->assertStringNotContainsString('name="value"', $row, 'offered for edition');

            //the table reads those outside of any "known" guard, so every entry
            //has to carry them. strict_variables follows GALETTE_DEBUG, so a
            //missing one only breaks the page on a debugging instance
            $method = new \ReflectionMethod(AdvancedConfigController::class, 'getEntries');
            $entries = $method->invoke($this->container->get(AdvancedConfigController::class));
            foreach ($entries as $entry) {
                foreach (['name', 'known', 'plugin', 'value'] as $key) {
                    $this->assertArrayHasKey($key, $entry, $entry['name'] . ' has no ' . $key);
                }
            }
        } finally {
            $delete = $this->zdb->delete(\Galette\Core\Preferences::TABLE);
            $delete->where(['nom_pref' => 'pref_left_over']);
            $this->zdb->execute($delete);
        }
    }

    /**
     * Extract the table row describing one preference
     */
    private function rowFor(string $body, string $name): string
    {
        $start = strpos($body, 'data-name="' . $name . '"');
        $this->assertNotFalse($start, $name . ' not found in the page');
        $end = strpos($body, '</tr>', $start);
        $this->assertNotFalse($end);

        return substr($body, $start, $end - $start);
    }

    /**
     * Constants only settable in behavior.inc.php are listed too
     */
    public function testFileOnlyConstantsAreListed(): void
    {
        $this->reachPage();

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();

        foreach (\Galette\Core\BehaviorConstants::getStatus() as $constant) {
            $this->assertStringContainsString($constant['name'], $body);
            $this->assertNotEmpty($constant['description'], $constant['name'] . ' has no description');
        }

        //GALETTE_MODE is always defined, so its value shows
        $this->assertStringContainsString('GALETTE_MODE', $body);
        $this->assertStringContainsString(GALETTE_MODE, $body);

        //constants a preference supersedes are listed too, flagged as such
        //a constant a preference supersedes only shows up while it is declared
        foreach (\Galette\Core\PreferencesSchema::getConstants() as $superseded) {
            $this->assertSame(
                defined($superseded),
                str_contains($body, $superseded),
                $superseded . ' should be listed only when declared'
            );
        }
    }

    /**
     * The session duration is editable, not reported as locked
     *
     * main.inc.php used to define GALETTE_TIMEOUT from the preference, which
     * made pref_session_timeout look overridden by behavior.inc.php on every
     * single instance, and hid its value behind a read-only cell.
     */
    public function testSessionTimeoutIsEditable(): void
    {
        $this->reachPage();
        $this->assertFalse(defined('GALETTE_TIMEOUT'));

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $row = $this->rowFor($body, 'pref_session_timeout');

        $this->assertStringNotContainsString('>' . _T("locked") . '<', $row);
        $this->assertStringContainsString('cfg_pref_session_timeout', $row);
        $this->assertStringContainsString('type="number"', $row);
    }
    /**
     * A locked row shows the value that applies, not the one in database
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLockedRowShowsTheConstantValue(): void
    {
        $this->reachPage();

        $this->assertTrue(
            $this->preferences->setValue('pref_galette_url', 'https://stored.example.com', $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        define('GALETTE_URI', 'https://from-the-file.example.com');

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $row = $this->rowFor($body, 'pref_galette_url');

        $this->assertStringContainsString('>' . _T("locked") . '<', $row);
        $this->assertStringContainsString('https://from-the-file.example.com', $row);
        $this->assertStringNotContainsString('https://stored.example.com', $row);
    }

    /**
     * A secret is never reported as modified
     *
     * It is stored hashed, so comparing it to the shipped default says nothing
     * and used to read as modified on every single instance.
     */
    public function testSecretsHaveTheirOwnStatus(): void
    {
        $this->reachPage();

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $row = $this->rowFor($body, 'pref_admin_pass');

        $this->assertStringContainsString('>' . _T("secret") . '<', $row);
        $this->assertStringNotContainsString('>' . _T("modified") . '<', $row);
        $this->assertStringNotContainsString('>' . _T("default") . '<', $row);
        //still says whether one is set, and offers no field
        $this->assertStringContainsString(_T("set"), $row);
        $this->assertStringNotContainsString('cfg_pref_admin_pass', $row);
    }

    /**
     * A deprecated constant links to the setting replacing it
     *
     * Built in the template rather than inside the description: Twig escapes
     * what comes from PHP, so an anchor put in the translated string shows up
     * as markup instead of a link.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDeprecatedConstantsLinkToTheirSetting(): void
    {
        $this->reachPage();

        //every preference row carries the anchor a constant would point at
        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        foreach (array_keys(\Galette\Core\PreferencesSchema::getConstants()) as $preference) {
            $this->assertStringContainsString('id="' . $preference . '"', $body);
        }

        //no constant is declared here, so none is listed and none links
        $this->assertStringNotContainsString('href="#pref_galette_url"', $body);

        define('GALETTE_URI', 'https://from-the-file.example.com');

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $this->assertStringContainsString('href="#pref_galette_url"', $body);
        $this->assertStringContainsString('https://from-the-file.example.com', $body);

        //no escaped markup left in a description
        $this->assertStringNotContainsString('&lt;a href=', $body);
    }
}
