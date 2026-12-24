<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

use function Safe\define;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\mb_convert_encoding;
use function Safe\preg_match;
use function Safe\unlink;

/**
 * Galette tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Galette extends GaletteTestCase
{
    /**
     * Test gitVersion
     */
    public function testGitVersion(): void
    {
        $gitversion = \Galette\Core\Galette::gitVersion();
        $version = str_replace('-dev', '', GALETTE_VERSION);
        $this->assertNotEmpty($version);
        $this->assertStringStartsWith($version, $gitversion);
        $this->assertSame(
            1,
            preg_match(
                '/-git-.+ \(\d{4}-\d{2}-\d{2}\)/',
                str_replace(GALETTE_VERSION, '', $gitversion)
            )
        );
    }

    /**
     * Git version is asked to git once, then read from cache
     */
    public function testGitVersionCache(): void
    {
        $key = new \ReflectionMethod(\Galette\Core\Galette::class, 'getGitStateKey');
        if ($key->invoke(null) === null) {
            $this->markTestSkipped('Without HEAD reflog, git version is not cached');
        }

        $cache = GALETTE_CACHE_DIR . \Galette\Core\Galette::GIT_CACHE_FILE;
        if (file_exists($cache)) {
            unlink($cache);
        }

        $gitversion = \Galette\Core\Galette::gitVersion(time: true);
        $this->assertFileExists($cache);

        //what cache holds is what is displayed
        $cached = json_decode(file_get_contents($cache), associative: true);
        $this->assertStringContainsString('-git-' . $cached['hash'] . ' (', $gitversion);
        $cached['hash'] = 'cachedhash';
        file_put_contents($cache, json_encode($cached));
        $this->assertStringContainsString('-git-cachedhash (', \Galette\Core\Galette::gitVersion());

        //a cache written for another state of the checkout is not used
        $cached['key'] = 'another';
        file_put_contents($cache, json_encode($cached));
        $this->assertSame($gitversion, \Galette\Core\Galette::gitVersion(time: true));
        //and is written again
        $this->assertNotSame('another', json_decode(file_get_contents($cache), associative: true)['key']);

        //neither is a cache that cannot be read, or that holds something else
        foreach (['not json', '[]', '{"key": 12}'] as $content) {
            file_put_contents($cache, $content);
            $this->assertSame($gitversion, \Galette\Core\Galette::gitVersion(time: true), $content);
            $this->assertIsString(json_decode(file_get_contents($cache), associative: true)['hash'], $content);
        }
    }

    /**
     * Test storing into session of various objects to detect serialization issues
     */
    public function testSerialization(): void
    {
        //global objects
        $login = new \Galette\Core\Login($this->zdb, $this->i18n);
        $this->session->login_test = $login;

        $mailing = $this->container->make(\Galette\Core\Mailing::class);
        $this->session->mailing_test = $mailing->toDraft();

        $gaptcha = new \Galette\Core\Gaptcha($this->i18n);
        $this->session->gaptcha_test = $gaptcha;

        $plugin_install = new \Galette\Core\PluginInstall();
        $this->session->plugininstall_test = $plugin_install;

        $i18n = new \Galette\Core\I18n();
        $this->session->i18n_test = $i18n;

        //entities
        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, \Galette\DynamicFields\DynamicField::LINE);
        $this->session->df_filter_test = $df;

        //filters
        $contribution_filter = new \Galette\Filters\ContributionsList($this->preferences);
        $this->session->contribution_filter_test = $contribution_filter;

        $member_advanced_filter = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $this->session->member_advanced_filter_test = $member_advanced_filter;

        $member_filter = new \Galette\Filters\MembersList($this->preferences);
        $this->session->member_filter_test = $member_filter;

        $history_filter = new \Galette\Filters\HistoryList($this->preferences);
        $this->session->history_filter_test = $history_filter;

        $mailing_filter = new \Galette\Filters\MailingsList($this->preferences);
        $this->session->mailing_filter_test = $mailing_filter;

        $saved_filter = new \Galette\Filters\SavedSearchesList($this->preferences);
        $this->session->saved_filter_test = $saved_filter;

        $transaction_filter = new \Galette\Filters\TransactionsList($this->preferences);
        $this->session->transaction_filter_test = $transaction_filter;

        //session is stored serialized: entities receiving services cannot be part of it,
        //and every object must come back as it went
        $restored = unserialize(serialize($_SESSION));
        $this->assertIsArray($restored);
        $this->assertIsArray($restored['mailing_test']);
        $expected = [
            'login_test' => \Galette\Core\Login::class,
            'gaptcha_test' => \Galette\Core\Gaptcha::class,
            'plugininstall_test' => \Galette\Core\PluginInstall::class,
            'i18n_test' => \Galette\Core\I18n::class,
            'df_filter_test' => \Galette\DynamicFields\Line::class,
            'contribution_filter_test' => \Galette\Filters\ContributionsList::class,
            'member_advanced_filter_test' => \Galette\Filters\AdvancedMembersList::class,
            'member_filter_test' => \Galette\Filters\MembersList::class,
            'history_filter_test' => \Galette\Filters\HistoryList::class,
            'mailing_filter_test' => \Galette\Filters\MailingsList::class,
            'saved_filter_test' => \Galette\Filters\SavedSearchesList::class,
            'transaction_filter_test' => \Galette\Filters\TransactionsList::class,
        ];
        foreach ($expected as $key => $class) {
            $this->assertInstanceOf($class, $restored[$key], $key);
        }
    }

    /**
     * Test isNightly
     */
    public function testIsNightly(): void
    {
        $this->assertFalse(\Galette\Core\Galette::isNightly());
    }

    /**
     * Test isSqlDebugEnabled
     *
     * Neither the constant nor debug mode: nothing to dump.
     */
    public function testIsSqlDebugEnabled(): void
    {
        $this->assertFalse(defined('GALETTE_SQL_DEBUG'));
        $this->assertFalse(\Galette\Core\Galette::isDebugEnabled());
        $this->assertFalse(\Galette\Core\Galette::isSqlDebugEnabled());
    }

    /**
     * Declared to false, the dump stays off
     *
     * The value is what counts, not the mere existence of the constant.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSqlDebugDeclaredFalse(): void
    {
        define('GALETTE_SQL_DEBUG', value: false);
        $this->assertFalse(\Galette\Core\Galette::isSqlDebugEnabled());
    }

    /**
     * Declared to true, every query is dumped
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSqlDebugDeclaredTrue(): void
    {
        define('GALETTE_SQL_DEBUG', value: true);
        $this->assertTrue(\Galette\Core\Galette::isSqlDebugEnabled());
    }

    /**
     * Only well-formed demonstration accounts are kept
     */
    public function testFilterDemoAccounts(): void
    {
        $this->assertSame([], \Galette\Core\Galette::filterDemoAccounts(accounts: null));
        $this->assertSame([], \Galette\Core\Galette::filterDemoAccounts('admin'));

        $this->assertSame(
            [
                ['login' => 'admin', 'password' => 'secret', 'label' => 'Super administrator'],
                ['login' => 'member', 'password' => 'secret', 'label' => 'member'],
                ['login' => 'staff', 'password' => 'secret', 'label' => 'staff'],
            ],
            \Galette\Core\Galette::filterDemoAccounts([
                ['login' => 'admin', 'password' => 'secret', 'label' => 'Super administrator'],
                ['login' => 'member', 'password' => 'secret'],
                ['login' => 'staff', 'password' => 'secret', 'label' => ' '],
                ['login' => 'nopassword'],
                ['login' => 'emptypassword', 'password' => ''],
                ['login' => ' ', 'password' => 'secret'],
                ['password' => 'secret'],
                ['login' => 42, 'password' => 'secret'],
                'admin',
            ])
        );
    }

    /**
     * Declared accounts are not offered out of demonstration mode
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDemoAccountsOnlyInDemoMode(): void
    {
        $this->assertSame([], \Galette\Core\Galette::getDemoAccounts());

        define('GALETTE_DEMO_ACCOUNTS', [['login' => 'admin', 'password' => 'admin']]);
        $this->assertFalse(\Galette\Core\Galette::isDemo());
        $this->assertSame([], \Galette\Core\Galette::getDemoAccounts());
        $this->assertFalse(\Galette\Core\Galette::isDemoAccount('admin'));
    }

    /**
     * An account is looked for by its exact login
     */
    public function testHasAccount(): void
    {
        $accounts = \Galette\Core\Galette::filterDemoAccounts([
            ['login' => 'admin', 'password' => 'secret', 'label' => 'Super administrator'],
            ['login' => 'leia.organa', 'password' => 'secret'],
        ]);
        $this->assertTrue(\Galette\Core\Galette::hasAccount('leia.organa', $accounts));
        $this->assertFalse(\Galette\Core\Galette::hasAccount('leia', $accounts));
        $this->assertFalse(\Galette\Core\Galette::hasAccount('Super administrator', $accounts));
        $this->assertFalse(\Galette\Core\Galette::hasAccount('', $accounts));
        $this->assertFalse(\Galette\Core\Galette::hasAccount('admin', []));
    }

    /**
     * Only a version that is not published yet leads to a release
     */
    public function testGetUpcomingRelease(): void
    {
        foreach (
            [
                'v2.0-dev' => '2.0',
                'v2.0.0-alpha1' => '2.0.0',
                'v2.0.0-beta.2' => '2.0.0',
                'v2.0.0RC1' => '2.0.0',
                '2.1.0-rc1' => '2.1.0',
            ] as $version => $release
        ) {
            $this->assertSame($release, \Galette\Core\Galette::getUpcomingRelease($version), $version);
        }

        foreach (['v2.0.0', '1.3.5', 'v2.0.0.1', '', 'dev'] as $version) {
            $this->assertNull(\Galette\Core\Galette::getUpcomingRelease($version), $version);
        }

        //tests do not run in demonstration mode
        $this->assertNull(\Galette\Core\Galette::getPreviewedRelease());
    }

    /**
     * Test jsonDecode
     */
    public function testJsonDecode(): void
    {
        $json = '{"key1": "value1", "key2": "value2"}';
        $decoded = \Galette\Core\Galette::jsonDecode($json);
        $this->assertEquals(
            [
                'key1' => 'value1',
                'key2' => 'value2',
            ],
            $decoded
        );

        $invalid_json = '{"key1": "value1", "key2": "value2"'; // missing closing brace
        $this->expectExceptionMessage('JSON decode error: Syntax error');
        \Galette\Core\Galette::jsonDecode($invalid_json);
    }

    /**
     * Test jsonEncode
     */
    public function testJsonEncode(): void
    {
        $data = [
            'key1' => 'value1',
            'key2' => 'value2',
        ];
        $encoded = \Galette\Core\Galette::jsonEncode($data);
        $this->assertJsonStringEqualsJsonString(
            '{"key1":"value1","key2":"value2"}',
            $encoded
        );

        // Test with an invalid data type
        $data['key3'] = mb_convert_encoding('éè', 'ISO-8859-1', 'UTF-8'); //invalid UTF-8 characters
        $this->expectExceptionMessage('JSON encode error: Malformed UTF-8 characters, possibly incorrectly encoded');
        \Galette\Core\Galette::jsonEncode($data);
    }

    /**
     * HTTPS is detected on the server, or on the proxy in front of it
     */
    public function testIsHttps(): void
    {
        $server = $_SERVER;
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);

        try {
            $this->assertFalse(\Galette\Core\Galette::isHttps());
            $_SERVER['HTTPS'] = 'off';
            $this->assertFalse(\Galette\Core\Galette::isHttps());
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
            $this->assertFalse(\Galette\Core\Galette::isHttps());
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
            $this->assertTrue(\Galette\Core\Galette::isHttps());
            unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
            $_SERVER['HTTPS'] = 'on';
            $this->assertTrue(\Galette\Core\Galette::isHttps());
        } finally {
            $_SERVER = $server;
        }
    }
}
