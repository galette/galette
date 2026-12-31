<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Core\Themes;
use Galette\Tests\GaletteRoutingTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Safe\DateTime;

use function Safe\copy;
use function Safe\filesize;
use function Safe\file_put_contents;
use function Safe\preg_match;

/**
* Galette controller tests
*
* @author Johan Cwiklinski <johan@x-tnd.be>
*/
class GaletteController extends GaletteRoutingTestCase
{
    use \Galette\Tests\DynamicFieldsHelper;

    protected int $seed = 20250802103040;

    /**
     * What a full preferences form posts: every default, minus the secrets.
     *
     * A secret is never rendered, so the form sends its field back empty, and
     * an empty one leaves what is stored alone.
     *
     * @return array<string, mixed>
     */
    private function postedDefaults(): array
    {
        $posted = [];
        foreach ($this->preferences->getDefaults() as $key => $value) {
            if (\Galette\Core\PreferencesSchema::isSensitive($key)) {
                continue;
            }
            $posted[$key] = $value;
        }

        return $posted;
    }

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->contrib = $this->container->make(\Galette\Entity\Contribution::class);

        $this->adh = $this->container->make(\Galette\Entity\Adherent::class);
    }

    /**
     * Test main route (redirections)
     */
    public function testSlash(): void
    {
        $request = $this->createRequest('slash');

        //non logged-in users gets redirected to login page
        $test_response = $this->app->handle($request);
        $this->assertEquals(301, $test_response->getStatusCode());
        $this->assertSame(['Location' => [$this->routeparser->urlFor('login')]], $test_response->getHeaders());

        //superadmin user will be redirected to dashboard
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertEquals(301, $test_response->getStatusCode());
        $this->assertSame(['Location' => [$this->routeparser->urlFor('dashboard')]], $test_response->getHeaders());
    }

    /**
     * Test system information route
     */
    public function testSystemInformation(): void
    {
        $request = $this->createRequest('sysinfos');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //superadmin will get page displayed
        $this->logSuperAdmin();
        $_SERVER['HTTP_USER_AGENT'] = 'Galette test suite';

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Dashboard', $body);
        $this->assertMatchesRegularExpression(
            '/Browser:\.+ Galette test suite/',
            $body
        );
        $this->assertMatchesRegularExpression(
            '/PHP version:\.+ ' . preg_quote(phpversion()) . '/',
            $body
        );
    }

    /**
     * Test dashboard route
     */
    public function testDashboard(): void
    {
        $request = $this->createRequest('dashboard');
        $request = $request->withCookieParams(['show_galette_dashboard' => '1']);

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //superadmin will get dashboard displayed
        $this->logSuperAdmin();

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Dashboard', $body);

        //news are expected for a superadmin, but loaded from the 'ajaxNews' route:
        //the page carries the placeholder, never a post
        $this->assertStringContainsString('id="dashboard-news"', $body);
        $this->assertStringContainsString($this->routeparser->urlFor('ajaxNews'), $body);
        $this->assertStringNotContainsString('Galette 1.0.0rc1', $body);
    }

    /**
     * Telemetry is sent on its own: it is only asked for once, a year after it has been refused
     */
    public function testDashboardTelemetry(): void
    {
        $request = $this->createRequest('dashboard');
        $this->logSuperAdmin();
        try {
            //the dashboard only offers registration
            $body = (string)$this->app->handle($request)->getBody();
            $this->assertStringNotContainsString('id="telemetry_block"', $body);
            $this->assertStringNotContainsString('id="telemetry_infos"', $body);
            $this->assertStringContainsString('id="register_block"', $body);
            $this->assertStringContainsString('id="hide_telemetry"', $body);

            //preferences tell when it is sent, and offer to turn it off
            $view = $this->container->get(\Slim\Views\Twig::class);
            $body = (string)$this->app->handle($this->createRequest('preferences'))->getBody();
            $this->assertStringContainsString('id="telemetry_date">', $body);
            $this->assertStringNotContainsString('<span id="telemetry_date">Disabled</span>', $body);
            $this->assertStringContainsString('id="refuse_telemetry" class="ui button telemetry-on" data-confirm="1">Disable<', $body);
            $dialog = $view->fetch('modals/telemetry.html.twig', ['part' => 'dialog']);
            $this->assertStringContainsString('<p class="telemetry-off displaynone">', $dialog);
            $this->assertStringNotContainsString('refuse_telemetry', $dialog);
            $script = $view->fetch('modals/telemetry.html.twig', ['part' => 'jsdialog']);
            $this->assertStringContainsString($this->routeparser->urlFor('telemetryRefuse'), $script);
            //from there, it is asked to be confirmed
            $this->assertStringContainsString("$(this).is('[data-confirm]')", $script);

            //turned off: preferences tell it, and their dialog only offers to send
            $telemetry = new \Galette\Util\Telemetry($this->zdb, $this->preferences, $this->plugins);
            $this->assertTrue($telemetry->disable());
            $body = (string)$this->app->handle($this->createRequest('preferences'))->getBody();
            $this->assertStringContainsString('<span id="telemetry_date">Disabled</span>', $body);
            $this->assertStringContainsString('id="refuse_telemetry" class="ui button telemetry-on displaynone"', $body);
            $dialog = $view->fetch('modals/telemetry.html.twig', ['part' => 'dialog']);
            $this->assertStringContainsString(
                '<p class="telemetry-off">Telemetry is disabled. Sending figures enables it again.</p>',
                $dialog
            );
            $this->assertStringContainsString('<p class="telemetry-on displaynone">', $dialog);

            //nothing is asked on the dashboard before a year
            $body = (string)$this->app->handle($request)->getBody();
            $this->assertStringNotContainsString('id="telemetry_block"', $body);

            //a year later: asked once, even when the registration panel has been hidden
            $this->assertTrue($this->preferences->updateTelemetryReminder(new \Safe\DateTime('-1 minute')));
            $body = (string)$this->app->handle($request)->getBody();
            $this->assertStringContainsString('id="telemetry_block"', $body);
            //answering it is not asked to be confirmed
            $this->assertStringContainsString('id="refuse_telemetry" class="ui button">No, thanks<', $body);
            $this->assertStringContainsString('id="register_block"', $body);

            $_COOKIE['hide_galette_telemetry'] = '1';
            $body = (string)$this->app->handle($request)->getBody();
            $this->assertStringContainsString('id="telemetry_block"', $body);
            $this->assertStringNotContainsString('id="register_block"', $body);
            $this->assertStringNotContainsString('id="hide_telemetry"', $body);
            $dialog = $view->fetch('modals/telemetry.html.twig', ['part' => 'dialog']);
            $this->assertStringContainsString('id="send_telemetry"', $dialog);

            //refused again: never asked anymore
            $this->assertTrue($telemetry->disable());
            $this->assertSame('', $this->preferences->pref_telemetry_reminder);
            $body = (string)$this->app->handle($request)->getBody();
            $this->assertStringNotContainsString('id="telemetry_share"', $body);
        } finally {
            unset($_COOKIE['hide_galette_telemetry']);
            $this->preferences->updateTelemetryEnabled(enabled: true);
            $this->preferences->updateTelemetryReminder(reminder: null);
        }
    }

    /**
     * Test site map route
     */
    public function testSiteMap(): void
    {
        $request = $this->createRequest('siteMap');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();

        //one titled block per menu, reachable from the list at the top
        $this->assertStringContainsString('href="#site-map-1"', $body);
        $this->assertStringContainsString('id="site-map-1-title"', $body);
        //sections are headings, entries come with their description and shortcuts
        $this->assertStringContainsString('<h3 class="ui small header">Reference lists</h3>', $body);
        $this->assertStringContainsString(
            'href="' . $this->routeparser->urlFor('preferences') . '"',
            $body
        );
        $this->assertStringContainsString(
            'href="' . $this->routeparser->urlFor('preferences', [], ['tab' => 'mail']) . '"',
            $body
        );
        $this->assertStringContainsString('Manage payment types', $body);
        //the menu leads to it
        $this->assertStringContainsString('href="' . $this->routeparser->urlFor('siteMap') . '"', $body);
    }

    /**
     * Test the super administrator is warned while script protection is turned off
     */
    public function testDashboardCspWarning(): void
    {
        $warning = 'Script protection is turned off';
        $this->logSuperAdmin();
        try {
            $this->container->set(\Galette\Core\Csp::class, new \Galette\Core\Csp($this->preferences, $this->plugins));
            $test_response = $this->app->handle($this->createRequest('dashboard'));
            $this->expectOK($test_response);
            $this->assertStringNotContainsString($warning, (string)$test_response->getBody());

            $this->assertTrue($this->preferences->setValue('pref_csp_enforce', value: false, login: $this->login));
            $this->container->set(\Galette\Core\Csp::class, new \Galette\Core\Csp($this->preferences, $this->plugins));
            $test_response = $this->app->handle($this->createRequest('dashboard'));
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString($warning, $body);
            $this->assertStringContainsString('Turn it back on from the advanced configuration', $body);

            //members are not told
            $member = $this->getMemberOne();
            $mdata = $this->dataAdherentOne();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $test_response = $this->app->handle($this->createRequest('dashboard'));
            $this->expectOK($test_response);
            $this->assertStringNotContainsString($warning, (string)$test_response->getBody());

            //administrators are, even if they cannot turn it back on
            $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
            $update->set(['bool_admin_adh' => true])->where([\Galette\Entity\Adherent::PK => $member->id]);
            $this->zdb->execute($update);
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $this->assertTrue($this->login->isAdmin());
            $test_response = $this->app->handle($this->createRequest('dashboard'));
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString($warning, $body);
            $this->assertStringContainsString('Only the super administrator can turn it back on', $body);
        } finally {
            if (isset($member)) {
                $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
                $update->set(['bool_admin_adh' => false])->where([\Galette\Entity\Adherent::PK => $member->id]);
                $this->zdb->execute($update);
            }
            $this->logSuperAdmin();
            $this->preferences->setValue('pref_csp_enforce', value: true, login: $this->login);
        }
    }

    /**
     * Staff are told while the second factor is suspended, members are not
     */
    public function testDashboardTwoFactorSuspended(): void
    {
        $label = 'Two-factor suspended';
        $this->logSuperAdmin();
        try {
            $test_response = $this->app->handle($this->createRequest('dashboard'));
            $this->expectOK($test_response);
            $this->assertStringNotContainsString($label, (string)$test_response->getBody());

            $this->preferences->pref_2fa_suspended_until = time() + 3600;
            $test_response = $this->app->handle($this->createRequest('dashboard'));
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString($label, $body);
            $this->assertStringContainsString('twofactor:suspend --resume', $body);

            $this->getMemberOne();
            $mdata = $this->dataAdherentOne();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $test_response = $this->app->handle($this->createRequest('dashboard'));
            $this->expectOK($test_response);
            $this->assertStringNotContainsString($label, (string)$test_response->getBody());
        } finally {
            $this->preferences->pref_2fa_suspended_until = 0;
            $this->logSuperAdmin();
        }
    }

    /**
     * Administrators and staff are told when mails from public pages are not
     * sent for want of an instance URL
     */
    public function testDashboardWarnsMailsNeedURL(): void
    {
        if (defined('GALETTE_URI')) {
            $this->markTestSkipped('GALETTE_URI is defined in this environment');
        }
        $warning = 'Galette base URL is not set';
        $settings = 'href="' . $this->routeparser->urlFor('preferences') . '"';
        $this->logSuperAdmin();

        //mail disabled: nothing to say
        $this->preferences->pref_galette_url = '';
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_DISABLED;
        $test_response = $this->app->handle($this->createRequest('dashboard'));
        $this->assertStringNotContainsString($warning, (string)$test_response->getBody());

        //mail enabled, no URL: warned, with a way to fix it
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_PHPMAIL;
        \Galette\Core\GaletteMail::trustRequest(trusted: false);
        $test_response = $this->app->handle($this->createRequest('dashboard'));
        //and mails sent from there do go: the authentication middleware trusts the request
        $this->assertTrue(\Galette\Core\GaletteMail::canBuildLinks($this->preferences));
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($warning, $body);
        $this->assertStringContainsString($settings, $body);

        //URL set: not anymore
        $this->preferences->pref_galette_url = 'https://galette.example.org';
        $test_response = $this->app->handle($this->createRequest('dashboard'));
        $this->assertStringNotContainsString($warning, (string)$test_response->getBody());

        $this->preferences->pref_galette_url = '';
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_DISABLED;
    }

    /**
     * Test dashboard route when the browser does not send the display cookie
     */
    public function testDashboardWithoutCookie(): void
    {
        $this->logSuperAdmin();
        $checkbox = '/<input type="checkbox" name="show_dashboard" id="show_dashboard" value="1" checked="checked"\/>/';

        //no cookie: dashboard is displayed, checkbox defaults to checked
        $test_response = $this->app->handle($this->createRequest('dashboard'));
        $this->expectOK($test_response);
        $this->assertMatchesRegularExpression($checkbox, (string)$test_response->getBody());

        //cookie disabling the dashboard on login: checkbox is unchecked
        $request = $this->createRequest('dashboard')->withCookieParams(['show_galette_dashboard' => '0']);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $this->assertDoesNotMatchRegularExpression($checkbox, (string)$test_response->getBody());
    }

    /**
     * Test preferences route
     */
    public function testPreferences(): void
    {
        $request = $this->createRequest('preferences');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //superadmin will get page displayed
        $this->logSuperAdmin();

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Settings', $body);
        $this->assertStringContainsString('<input type="text" name="pref_nom" id="pref_nom" value="Galette"', $body);

        //public pages visibilities: the default one has nothing to inherit from
        $generic = $this->getSelect($body, 'pref_publicpages_visibility_generic');
        $this->assertStringContainsString('aria-describedby="pref_publicpages_visibility_generic-tip"', $generic);
        $this->assertStringNotContainsString('>Inherit<', $generic);
        $this->assertStringContainsString(
            'value="' . \Galette\Enums\PublicPageVisibility::UpToDateMembers->value . '" selected="selected"',
            $generic
        );
        $documents = $this->getSelect($body, 'pref_publicpages_visibility_documents');
        $this->assertSame(5, substr_count($documents, '<option '));
        $this->assertStringContainsString('>Inherit<', $documents);

        //membership reminders hour, hidden while emailing is disabled
        $hours = $this->getSelect($body, 'pref_reminders_hour');
        $this->assertSame(24, substr_count($hours, '<option '));
        $this->assertMatchesRegularExpression('/value="8"\s+selected="selected"\s*>\s*08:00/', $hours);
        $this->assertSame(
            \Galette\Core\GaletteMail::METHOD_DISABLED,
            $this->preferences->pref_mail_method
        );
        $this->assertStringContainsString('<div id="reminders_hour" class="field displaynone">', $body);

        //plugin-test1 declares a public page: it is offered with the core ones
        $plugin = $this->getSelect($body, 'pref_plugin1_publicpages_visibility_page');
        $this->assertStringContainsString(
            '<label for="pref_plugin1_publicpages_visibility_page">Plugin one page (Galette Test1 Plugin)</label>',
            $body
        );
        $this->assertStringContainsString(
            'value="' . \Galette\Enums\PublicPageVisibility::Inherit->value . '" selected="selected"',
            $plugin
        );

        //simulate error while saving, values are kept in session
        $this->session->form_values_preferences = ['pref_nom' => 'Name from test suite'];
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Settings', $body);
        $this->assertStringContainsString('<input type="text" name="pref_nom" id="pref_nom" value="Name from test suite"', $body);
    }

    /**
     * The post contribution script is deprecated: it is only offered when one
     * is already set, with a notice pointing to webhooks
     */
    public function testPreferencesPostContributionScriptDeprecated(): void
    {
        $request = $this->createRequest('preferences');
        $this->logSuperAdmin();

        $original = $this->preferences->pref_new_contrib_script;
        try {
            //none set: no new one can be configured
            $this->setContribScript('');
            $body = (string)$this->app->handle($request)->getBody();
            $this->assertStringNotContainsString('name="pref_new_contrib_script"', $body);
            $this->assertStringNotContainsString('pref_new_contrib_script-deprecated', $body);

            //an existing one can still be changed, and is flagged as deprecated
            $this->setContribScript('posts://example.org/post-contribution');
            $body = (string)$this->app->handle($request)->getBody();
            $this->assertStringContainsString(
                'name="pref_new_contrib_script" id="pref_new_contrib_script" '
                . 'aria-describedby="pref_new_contrib_script-tip pref_new_contrib_script-deprecated" '
                . 'value="posts://example.org/post-contribution"',
                $body
            );
            $this->assertStringContainsString(
                'The post contribution script is deprecated and will be removed in Galette 2.1: use webhooks instead.',
                $body
            );
            $this->assertStringContainsString(
                '<a href="' . $this->routeparser->urlFor('webhooks') . '" class="ui small labeled icon button">',
                $body
            );
        } finally {
            $this->setContribScript($original);
        }
    }

    /**
     * The registration link always carries a UUID, the registration check
     * looks the reference up with it
     */
    public function testPreferencesRegistrationLinkHasUuid(): void
    {
        $request = $this->createRequest('preferences');
        $this->logSuperAdmin();

        $original = $this->preferences->pref_registration_uuid;
        try {
            //never generated yet
            $this->preferences->pref_registration_uuid = '';

            $body = (string)$this->app->handle($request)->getBody();
            $uuid = $this->preferences->pref_registration_uuid;
            $this->assertMatchesRegularExpression('/^[0-9A-Za-z]{40}$/', $uuid);
            $this->assertStringContainsString(
                '<a href="' . GALETTE_TELEMETRY_URI . 'reference?showmodal&uuid=' . $uuid . '" id="register"',
                $body
            );
            $this->assertStringContainsString(
                '<input type="hidden" name="pref_registration_uuid" value="' . $uuid . '"/>',
                $body
            );
        } finally {
            //generated in database as well
            $update = $this->zdb->update(\Galette\Core\Preferences::TABLE);
            $update->set(['val_pref' => $original])->where(['nom_pref' => 'pref_registration_uuid']);
            $this->zdb->execute($update);
            $this->preferences->load();
        }
    }

    /**
     * Get a select element out of a rendered page
     *
     * @param string $body Rendered page
     * @param string $name Select name
     */
    private function getSelect(string $body, string $name): string
    {
        $matches = [];
        $this->assertSame(
            1,
            preg_match('/<select name="' . $name . '".*?<\/select>/s', $body, $matches),
            $name . ' is not rendered'
        );
        $this->assertArrayHasKey(0, $matches);
        return $matches[0];
    }

    /**
     * Every second factor policy is offered, and the one that applies is selected
     */
    public function testPreferencesOfferTheSecondFactorPolicies(): void
    {
        $request = $this->createRequest('preferences');
        $this->logSuperAdmin();

        $body = (string)$this->app->handle($request)->getBody();
        $this->assertStringContainsString('name="pref_2fa_mode"', $body);
        //the setting no longer carries the experimental mark
        $this->assertStringNotContainsString('flask', explode('name="pref_2fa_mode"', $body)[0]);
        $this->assertStringContainsString('Required for administrators and staff', $body);
        $this->assertStringContainsString('Required for everyone', $body);

        //there is no policy below "optional" any more
        $this->assertStringNotContainsString('Disabled (default)', $body);

        try {
            //or a mandatory policy sends to enrolment first
            $this->preferences->pref_2fa_suspended_until = time() + 3600;
            foreach (
                [
                    \Galette\Core\TwoFactorAuth::MODE_OPTIONAL,
                    \Galette\Core\TwoFactorAuth::MODE_REQUIRED_STAFF,
                    \Galette\Core\TwoFactorAuth::MODE_REQUIRED_ALL,
                ] as $mode
            ) {
                $this->preferences->pref_2fa_mode = $mode;
                $select = $this->getSelect((string)$this->app->handle($request)->getBody(), 'pref_2fa_mode');
                $this->assertStringContainsString('value="' . $mode . '" selected="selected"', $select);
            }
        } finally {
            $this->preferences->pref_2fa_mode = \Galette\Core\TwoFactorAuth::MODE_OPTIONAL;
            $this->preferences->pref_2fa_suspended_until = 0;
        }
    }

    /**
     * Test store preferences
     */
    public function testStorePreferences(): void
    {
        $request = $this->createRequest('store-preferences', [], 'POST');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //superadmin can store preferences
        $this->logSuperAdmin();

        $request = $request->withParsedBody(
            ['pref_nom' => 'Name changed from test suite', 'pref_reminders_hour' => '10', 'valid' => 1]
            + $this->postedDefaults()
        );
        $test_response = $this->app->handle($request);
        $this->assertEquals(301, $test_response->getStatusCode());
        $this->assertSame(['Location' => [$this->routeparser->urlFor('preferences')]], $test_response->getHeaders());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' =>  ['Preferences has been saved.']]);

        //check for change
        $preferences = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame('Name changed from test suite', $preferences->pref_nom);
        $this->assertSame(10, $preferences->pref_reminders_hour);

        //restore
        $request = $request->withParsedBody(['pref_nom' => 'Galette', 'valid' => 1] + $this->postedDefaults());
        $test_response = $this->app->handle($request);
        $this->assertEquals(301, $test_response->getStatusCode());
        $preferences = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame('Galette', $preferences->pref_nom);
        $this->assertSame(8, $preferences->pref_reminders_hour);
    }

    /**
     * The API is enabled and disabled from the settings form
     */
    public function testApiSetting(): void
    {
        $this->logSuperAdmin();
        $display = function (): string {
            $test_response = $this->app->handle($this->createRequest('preferences'));
            $this->expectOK($test_response);
            return (string)$test_response->getBody();
        };
        $store = function (array $post): bool {
            $posted = $this->postedDefaults();
            unset($posted['pref_api_enabled']);
            $test_response = $this->app->handle(
                $this->createRequest('store-preferences', [], 'POST')->withParsedBody($post + ['valid' => 1] + $posted)
            );
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['success_detected' => ['Preferences has been saved.']]);
            return (new \Galette\Core\Preferences($this->zdb))->pref_api_enabled;
        };
        $history = function (string $action): int {
            $select = $this->zdb->select(\Galette\Core\History::TABLE);
            $select->where(['action_log' => $action]);
            return $this->zdb->execute($select)->count();
        };

        $body = $display();
        $this->assertMatchesRegularExpression('/type="hidden" name="pref_api_enabled" value="0"/', $body);
        $this->assertDoesNotMatchRegularExpression('/id="pref_api_enabled"[^>]* checked/', $body);
        $this->assertStringNotContainsString('/api/v1', $body);

        $this->assertTrue($store(['pref_api_enabled' => '1']));
        $this->assertTrue($store(['pref_api_enabled' => '1']));
        $this->assertSame(1, $history('REST API enabled'));
        $body = $display();
        $this->assertMatchesRegularExpression('/id="pref_api_enabled"[^>]* checked/', $body);
        $this->assertStringContainsString('>' . $this->preferences->getURL() . '/api/v1</code>', $body);

        //what the form sends for an unchecked box
        $this->assertFalse($store(['pref_api_enabled' => '0']));
        $this->assertSame(1, $history('REST API disabled'));
    }

    /**
     * Saving other settings does not undo what has been disabled meanwhile
     */
    public function testSwitchesLeftAlone(): void
    {
        $this->logSuperAdmin();
        $names = ['pref_api_enabled', 'pref_openid_enabled', 'pref_webhooks_enabled'];
        $store = function (array $post) use ($names): array {
            $posted = array_diff_key($this->postedDefaults(), array_flip($names));
            $test_response = $this->app->handle(
                $this->createRequest('store-preferences', [], 'POST')->withParsedBody($post + ['valid' => 1] + $posted)
            );
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['success_detected' => ['Preferences has been saved.']]);
            $stored = new \Galette\Core\Preferences($this->zdb);
            return array_map(fn(string $name): bool => $stored->$name, $names);
        };
        $displayed = fn(string $value): array => array_fill_keys(
            array_map(fn(string $name): string => 'displayed_' . $name, $names),
            $value
        );
        $checked = array_fill_keys($names, '1');
        $unchecked = array_fill_keys($names, '0');

        $this->assertSame([true, true, true], $store($checked + $displayed('0')));
        $body = (string)$this->app->handle($this->createRequest('preferences'))->getBody();
        foreach ($names as $name) {
            $this->assertStringContainsString('name="displayed_' . $name . '" value="1"', $body);
        }

        //disabled from elsewhere once the form has been displayed
        $this->assertTrue($this->preferences->updateApiEnabled(enabled: false));
        $this->assertTrue($this->preferences->updateOpenIdEnabled(enabled: false));
        $this->assertTrue($this->preferences->updateWebhooksEnabled(enabled: false));
        $this->assertSame([false, false, false], $store($checked + $displayed('1')));

        //really asked for
        $this->assertSame([true, true, true], $store($checked + $displayed('0')));
        $this->assertSame([false, false, false], $store($unchecked + $displayed('1')));
    }

    /**
     * A logo, as uploaded by the settings form
     *
     * @param string $name Uploaded file name, from the fixtures
     */
    private function uploadedLogo(string $name = 'galette_pro.png'): \Slim\Psr7\UploadedFile
    {
        $path = sys_get_temp_dir() . '/' . $name;
        copy(GALETTE_TESTS_PATH . '/fixtures/' . $name, $path);
        return new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $path,
            name: $name,
            type: 'image/png',
            size: filesize($path),
            error: UPLOAD_ERR_OK
        );
    }

    /**
     * Settings that cannot be saved are displayed again, without the secrets;
     * logos are not handled, and have to be selected again
     */
    public function testStorePreferencesKeepsValuesNotFiles(): void
    {
        $this->logSuperAdmin();

        $request = $this->createRequest('store-preferences', [], 'POST')
            ->withUploadedFiles([
                'logo' => $this->uploadedLogo(),
                'card_logo' => $this->uploadedLogo()
            ])
            ->withParsedBody(
                [
                    'pref_nom' => '',
                    'pref_slogan' => 'Slogan from test suite',
                    'pref_mail_smtp_password' => 'not to be kept',
                    'valid' => 1
                ] + $this->postedDefaults()
            );
        $test_response = $this->app->handle($request);
        $this->assertEquals(301, $test_response->getStatusCode());
        $this->assertSame(['Location' => [$this->routeparser->urlFor('preferences')]], $test_response->getHeaders());
        $this->assertNotEmpty($this->flash_data['slimFlash']['error_detected'] ?? []);

        //logos were not handled
        $this->assertFalse(file_exists(GALETTE_PHOTOS_PATH . '/custom_logo.png'));
        $this->assertFalse(file_exists(GALETTE_PHOTOS_PATH . '/custom_print_logo.png'));

        //values are kept, the SMTP password is not
        $kept = $this->session->form_values_preferences;
        $this->assertIsArray($kept);
        $this->assertSame('Slogan from test suite', $kept['pref_slogan']);
        $this->assertArrayNotHasKey('pref_mail_smtp_password', $kept);
        $this->assertSame(
            ['logo' => 'galette_pro.png', 'card_logo' => 'galette_pro.png'],
            $this->session->form_files_preferences
        );

        //the form is displayed again, asking for the logos
        $this->flash_data = [];
        $test_response = $this->app->handle($this->createRequest('preferences'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('value="Slogan from test suite"', $body);
        $this->assertStringContainsString(
            'Files are not kept when a form is displayed again: select galette_pro.png, galette_pro.png again.',
            $body
        );
        $this->assertSame(2, substr_count($body, '<div class="field wide ui items warning">'));

        //and forgets them
        $this->assertNull($this->session->form_values_preferences ?? null);
        $this->assertNull($this->session->form_files_preferences ?? null);
    }

    /**
     * A refused logo is reported on its own: values were valid, the logo has
     * been handled, there is nothing to select again
     */
    public function testStorePreferencesRefusedLogo(): void
    {
        $this->logSuperAdmin();

        $path = sys_get_temp_dir() . '/not_a_logo.png';
        file_put_contents($path, 'not an image');
        $request = $this->createRequest('store-preferences', [], 'POST')
            ->withUploadedFiles([
                'logo' => new \Slim\Psr7\UploadedFile(
                    fileNameOrStream: $path,
                    name: 'not_a_logo.png',
                    type: 'image/png',
                    size: filesize($path),
                    error: UPLOAD_ERR_OK
                )
            ])
            ->withParsedBody(['valid' => 1] + $this->postedDefaults());
        $test_response = $this->app->handle($request);
        $this->assertEquals(301, $test_response->getStatusCode());
        $this->assertNotEmpty($this->flash_data['slimFlash']['error_detected'] ?? []);
        $this->assertFalse(file_exists(GALETTE_PHOTOS_PATH . '/custom_logo.png'));
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Mimetype `text/plain` not allowed');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Some errors were thrown while attempting to edit/store the logo');

        $this->assertIsArray($this->session->form_values_preferences);
        $this->assertNull($this->session->form_files_preferences ?? null);

        $this->flash_data = [];
        $test_response = $this->app->handle($this->createRequest('preferences'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('Files are not kept when a form is displayed again', $body);
        $this->assertStringNotContainsString('<div class="field wide ui items warning">', $body);
    }

    /**
     * A plugin public page visibility is saved from the core settings form
     */
    public function testStorePluginPublicPage(): void
    {
        $name = 'pref_plugin1_publicpages_visibility_page';
        $this->logSuperAdmin();

        $request = $this->createRequest('store-preferences', [], 'POST')->withParsedBody(
            [$name => (string)\Galette\Enums\PublicPageVisibility::Hidden->value, 'valid' => 1]
            + $this->postedDefaults()
        );

        try {
            $test_response = $this->app->handle($request);
            $this->assertEquals(301, $test_response->getStatusCode());
            $this->expectNoLogEntry();
            $this->expectFlashData(['success_detected' => ['Preferences has been saved.']]);

            $preferences = new \Galette\Core\Preferences($this->zdb);
            $this->assertSame(
                \Galette\Enums\PublicPageVisibility::Hidden->value,
                $preferences->getPluginValue($name)
            );
        } finally {
            $this->preferences->resetValue($name, $this->login);
        }
    }

    /**
     * Test store logo
     */
    public function testStoreLogo(): void
    {
        $this->logSuperAdmin();

        copy(GALETTE_TESTS_PATH . '/fixtures/galette_pro.png', sys_get_temp_dir() . '/galette_pro.png');
        $uploaded_files = [
            'logo' => new \Slim\Psr7\UploadedFile(
                fileNameOrStream: sys_get_temp_dir() . '/galette_pro.png',
                name: 'galette_pro.png',
                type: 'impage/png',
                size: filesize(sys_get_temp_dir() . '/galette_pro.png'),
                error: UPLOAD_ERR_OK
            )
        ];

        $request = $this->createRequest('store-preferences', [], 'POST');
        $request = $request->withUploadedFiles($uploaded_files);
        $request = $request->withParsedBody(['valid' => 1] + $this->postedDefaults());
        $test_response = $this->app->handle($request);
        $this->assertEquals(301, $test_response->getStatusCode());
        $this->assertSame(['Location' => [$this->routeparser->urlFor('preferences')]], $test_response->getHeaders());
        $this->expectFlashData(['success_detected' =>  ['Preferences has been saved.']]);

        //check for new logo presence
        $this->assertTrue(file_exists(GALETTE_PHOTOS_PATH . '/custom_logo.png'));

        //delete logo
        $request = $this->createRequest('store-preferences', [], 'POST');
        $request = $request->withParsedBody(['del_logo' => 1, 'valid' => 1] + $this->postedDefaults());
        $test_response = $this->app->handle($request);
        $this->assertEquals(301, $test_response->getStatusCode());
        $this->assertSame(['Location' => [$this->routeparser->urlFor('preferences')]], $test_response->getHeaders());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' =>  ['Preferences has been saved.']]);

        //check logo has been removed
        $this->assertFalse(file_exists(GALETTE_PHOTOS_PATH . '/custom_logo.png'));
    }

    /**
     * Test store print logo
     */
    public function testStorePrintLogo(): void
    {
        $this->logSuperAdmin();

        copy(GALETTE_TESTS_PATH . '/fixtures/galette_pro.png', sys_get_temp_dir() . '/galette_pro.png');
        $uploaded_files = [
            'card_logo' => new \Slim\Psr7\UploadedFile(
                fileNameOrStream: sys_get_temp_dir() . '/galette_pro.png',
                name: 'galette_pro.png',
                type: 'impage/png',
                size: filesize(sys_get_temp_dir() . '/galette_pro.png'),
                error: UPLOAD_ERR_OK
            )
        ];

        $request = $this->createRequest('store-preferences', [], 'POST');
        $request = $request->withUploadedFiles($uploaded_files);
        $request = $request->withParsedBody(['valid' => 1] + $this->postedDefaults());
        $test_response = $this->app->handle($request);
        $this->assertEquals(301, $test_response->getStatusCode());
        $this->assertSame(['Location' => [$this->routeparser->urlFor('preferences')]], $test_response->getHeaders());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' =>  ['Preferences has been saved.']]);

        //check for new logo presence
        $this->assertTrue(file_exists(GALETTE_PHOTOS_PATH . '/custom_print_logo.png'));

        //delete logo
        $request = $this->createRequest('store-preferences', [], 'POST');
        $request = $request->withParsedBody(['del_card_logo' => 1, 'valid' => 1] + $this->postedDefaults());
        $test_response = $this->app->handle($request);
        $this->assertEquals(301, $test_response->getStatusCode());
        $this->assertSame(['Location' => [$this->routeparser->urlFor('preferences')]], $test_response->getHeaders());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' =>  ['Preferences has been saved.']]);

        //check logo has been removed
        $this->assertFalse(file_exists(GALETTE_PHOTOS_PATH . '/custom_print_logo.png'));
    }

    /**
     * Test theme preview from the settings, which is then kept or given up
     */
    public function testThemePreview(): void
    {
        $authenticate = $this->container->get(\Galette\Middleware\Authenticate::class);
        $this->assertSame('config:preferences', $authenticate->getAclFor('themePreview'));

        $this->logSuperAdmin();
        $this->assertTrue($this->preferences->setValue('pref_theme', Themes::BASE, $this->login));
        $this->assertTrue($this->preferences->setValue('pref_bool_dedup_check', value: true, login: $this->login));
        $name = $this->preferences->pref_nom;

        try {
            //nothing is stored, what has been changed is displayed again
            $post = ['valid' => 1, 'pref_nom' => 'Not stored yet', Themes::PREVIEW_FIELD => Themes::DEFAULT] + $this->postedDefaults();
            unset($post['pref_bool_dedup_check']);
            $test_response = $this->app->handle(
                $this->createRequest('store-preferences', [], 'POST')->withParsedBody($post)
            );
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('preferences') . '?tab=appearance']],
                $test_response->getHeaders()
            );
            $this->assertSame(Themes::DEFAULT, $this->session->{Themes::SESSION_PREVIEW});
            $this->assertSame(Themes::BASE, $this->preferences->pref_theme);
            $this->assertSame($name, $this->preferences->pref_nom);

            Themes::setPreview($this->session->{Themes::SESSION_PREVIEW});
            $body = (string)$this->app->handle($this->createRequest('preferences'))->getBody();
            $this->assertStringContainsString('value="Not stored yet"', $body);
            $this->assertMatchesRegularExpression('/id="pref_bool_dedup_check" value="1"\/>/', $body);
            $this->assertMatchesRegularExpression('/id="pref_theme_biscuit" value="biscuit" checked="checked"/', $body);
            $this->assertStringContainsString('id="theme_preview"', $body);

            //given up: back to the page it comes from
            $request = $this->createRequest('themePreview', [], 'POST');
            $referer = (string)$request->getUri()->withPath('/members');
            $test_response = $this->app->handle(
                $request->withHeader('Referer', $referer)->withParsedBody(['action' => 'cancel'])
            );
            $this->assertSame(['Location' => [$referer]], $test_response->getHeaders());
            $this->assertNull($this->session->{Themes::SESSION_PREVIEW} ?? null);
            $this->assertSame(Themes::BASE, $this->preferences->pref_theme);

            //nothing to keep anymore
            $request = $this->createRequest('themePreview', [], 'POST')
                ->withHeader('Referer', 'https://elsewhere.example.org/')
                ->withParsedBody(['action' => 'keep']);
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
            $this->assertSame(Themes::BASE, $this->preferences->pref_theme);

            //kept
            $this->session->{Themes::SESSION_PREVIEW} = Themes::DEFAULT;
            $this->app->handle($request);
            $this->assertSame(Themes::DEFAULT, $this->preferences->pref_theme);
            $this->assertNull($this->session->{Themes::SESSION_PREVIEW} ?? null);
            $this->expectFlashData(['success_detected' => ['The theme has been changed.']]);
        } finally {
            unset($this->session->{Themes::SESSION_PREVIEW});
            Themes::setPreview(theme: null);
        }
    }

    /**
     * Test email test route
     */
    public function testTestEmail(): void
    {
        $request = $this->createRequest('testEmail', [], 'POST');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //superadmin can test email
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('preferences')]], $test_response->getHeaders());
        $this->assertSame(302, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['You asked Galette to send a test email, but email has been disabled in the preferences.']]);

        //settings come from the form, so a method that is disabled in database
        //no longer stands in the way
        $smtp = [
            'pref_mail_method' => (string)\Galette\Core\GaletteMail::METHOD_SMTP,
            'pref_mail_smtp_host' => '127.0.0.1',
            'pref_mail_smtp_port' => '1'
        ];

        //test invalid test email
        $invalid_request = $request->withParsedBody($smtp + ['adress' => 'invalidemail']);
        $test_response = $this->app->handle($invalid_request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('preferences')]], $test_response->getHeaders());
        $this->assertSame(302, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Invalid email adress!']]);

        //standard working test email - no real email provider setup so gives an error
        $smtp_request = $request->withParsedBody($smtp);
        $test_response = $this->app->handle($smtp_request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('preferences')]], $test_response->getHeaders());
        $this->assertSame(302, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        //failure is detailed with what the mailer had to say
        $this->assertStringStartsWith(
            "No email sent to mail@domain.com ",
            $this->flash_data['slimFlash']['error_detected'][0]
        );
        $this->flash_data = [];

        //testing does not store anything: neither the live instance nor the
        //database know about the settings that have just been tried
        $this->assertSame(
            \Galette\Core\GaletteMail::METHOD_DISABLED,
            $this->preferences->pref_mail_method
        );
        $stored = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame(\Galette\Core\GaletteMail::METHOD_DISABLED, $stored->pref_mail_method);
        $this->assertNotSame('127.0.0.1', $stored->pref_mail_smtp_host);

        //ajax test email - no real email provider setup so gives an error
        $json_request = $smtp_request->withHeader('X-Requested-With', 'XMLHttpRequest');
        $test_response = $this->app->handle($json_request);
        $this->assertSame(['Content-Type' => ['application/json']], $test_response->getHeaders());
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectNoLogEntry();

        $body = (string)$test_response->getBody();
        $this->assertSame('{"sent":0}', $body);
        $this->assertStringStartsWith(
            "No email sent to mail@domain.com ",
            $this->flash_data['slimFlash']['error_detected'][0]
        );
        $this->flash_data = [];
    }

    /**
     * Test email connection test route
     */
    public function testTestEmailConnection(): void
    {
        $request = $this->createRequest('testEmailConnection', [], 'POST');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        $this->logSuperAdmin();

        //nothing to connect to as long as emailing is disabled
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('preferences')]], $test_response->getHeaders());
        $this->assertSame(302, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([
            'error_detected' => [
                'Those emailing settings do not work. '
                . 'Emailing has been disabled in the preferences.'
            ]
        ]);

        //PHP hands messages over on its own, there is nothing to reach
        $php_request = $request->withParsedBody(
            ['pref_mail_method' => (string)\Galette\Core\GaletteMail::METHOD_PHPMAIL]
        );
        $test_response = $this->app->handle($php_request);
        $this->assertSame(302, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([
            'success_detected' => ['Those emailing settings work.']
        ]);

        //nothing listens on port 1; connection is refused right away
        $smtp_request = $request->withParsedBody([
            'pref_mail_method' => (string)\Galette\Core\GaletteMail::METHOD_SMTP,
            'pref_mail_smtp_host' => '127.0.0.1',
            'pref_mail_smtp_port' => '1'
        ]);
        $test_response = $this->app->handle($smtp_request);
        $this->assertSame(302, $test_response->getStatusCode());
        $this->assertStringStartsWith(
            "Those emailing settings do not work. ",
            $this->flash_data['slimFlash']['error_detected'][0]
        );
        $this->flash_data = [];

        //ajax variant
        $json_request = $smtp_request->withHeader('X-Requested-With', 'XMLHttpRequest');
        $test_response = $this->app->handle($json_request);
        $this->assertSame(['Content-Type' => ['application/json']], $test_response->getHeaders());
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertSame('{"connected":false}', (string)$test_response->getBody());
        $this->flash_data = [];
    }

    /**
     * Test charts route
     */
    public function testCharts(): void
    {
        $request = $this->createRequest('charts');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //superadmin will get page displayed
        $this->logSuperAdmin();

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Charts', $body);
    }

    /**
     * Test core fields configuration route
     */
    public function testCoreFieldsConfiguration(): void
    {
        $request = $this->createRequest('configureCoreFields');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //superadmin will get page displayed
        $this->logSuperAdmin();

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Core fields', $body);
    }

    /**
     * Test core fields configuration storage route
     */
    public function testStoreCoreFieldsConfiguration(): void
    {
        $request = $this->createRequest('storeCoreFieldsConfig', [], 'POST');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        $fields_config = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $fields_config->installInit();
        $fields_config->load();

        //prepare data with some changes
        $fields = $fields_config->getCategorizedFields();
        //town
        $town = &$fields[\Galette\Entity\FieldsCategories::ADH_CATEGORY_CONTACT][2];
        $this->assertTrue($town['required']);
        $this->assertSame(\Galette\Entity\FieldsConfig::USER_WRITE, $town['visible']);

        $town['required'] = false;
        $town['visible'] = \Galette\Entity\FieldsConfig::NOBODY;

        //gsm
        $gsm = $fields[\Galette\Entity\FieldsCategories::ADH_CATEGORY_CONTACT][5];
        $gsm['position'] = count($fields[1]);
        unset($fields[\Galette\Entity\FieldsCategories::ADH_CATEGORY_CONTACT][5]);
        $gsm['category'] = \Galette\Entity\FieldsCategories::ADH_CATEGORY_IDENTITY;
        $fields[\Galette\Entity\FieldsCategories::ADH_CATEGORY_IDENTITY][] = $gsm;

        //prepare post data
        $post = [
            'categories' => [],
            'fields' => [],
        ];
        foreach ($fields as $category => $fields_list) {
            $post['categories'][] = $category;
            foreach ($fields_list as $field) {
                $post['fields'][] = $field['field_id'];
                $post[$field['field_id'] . '_category'] = $category;
                $post[$field['field_id'] . '_label'] = $field['label'];
                $post[$field['field_id'] . '_required'] = (int)$field['required'];
                $post[$field['field_id'] . '_visible'] = $field['visible'];
            }
        }

        $this->logSuperAdmin();
        $request = $request->withParsedBody($post);
        $test_response = $this->app->handle($request);
        $this->assertEquals(301, $test_response->getStatusCode());
        $this->assertSame(['Location' => [$this->routeparser->urlFor('configureCoreFields')]], $test_response->getHeaders());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' =>  ['Fields configuration has been successfully stored']]);

        //check if changes have been stored in database
        $fields_config->load();
        $fields = $fields_config->getCategorizedFields();

        $town = $fields[\Galette\Entity\FieldsCategories::ADH_CATEGORY_CONTACT][2];
        $this->assertFalse($town['required']);
        $this->assertSame(\Galette\Entity\FieldsConfig::NOBODY, $town['visible']);

        $gsm2 = $fields[\Galette\Entity\FieldsCategories::ADH_CATEGORY_IDENTITY][14];
        $this->assertSame($gsm, $gsm2);
    }

    /**
     * Test core list configuration route
     */
    public function testConfigureListFields(): void
    {
        $request = $this->createRequest('configureListFields', ['table' => 'adherents']);

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //superadmin will get page displayed
        $this->logSuperAdmin();

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Core lists', $body);
        $this->assertStringNotContainsString('data-dynamic="1"', $body);

        //dynamic fields, listed or not
        $listed = $this->createDynamicField(\Galette\DynamicFields\DynamicField::LINE, 'Listed & dynamic');
        $remaining = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::BOOLEAN,
            'Remaining "dynamic"',
            ['field_perm' => \Galette\Entity\FieldsConfig::STAFF]
        );
        $lists_config = $this->container->get(\Galette\Entity\ListsConfig::class);
        $lists_config->installInit();
        $lists_config->load();
        $new_list = [];
        foreach (['id_adh', 'list_adh_name', 'dyn_' . $listed] as $key) {
            $new_list[] = $lists_config->getField($key);
        }
        $this->assertTrue($lists_config->setListFields($new_list));

        //strict_variables follows GALETTE_DEBUG: an undefined template key only breaks debugging instances
        $twig = $this->container->get(\Slim\Views\Twig::class)->getEnvironment();
        $twig->enableStrictVariables();
        try {
            $test_response = $this->app->handle($request);
        } finally {
            $twig->disableStrictVariables();
        }
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '<tr data-fid="dyn_' . $listed . '" data-label="Listed &amp; dynamic" data-permission="'
                . _T('User, read/write') . '" data-dynamic="1">',
            $body
        );
        $this->assertStringContainsString(
            '<div class="item" data-fid="dyn_' . $remaining . '" data-label="Remaining &quot;dynamic&quot;" data-permission="'
                . _T('Staff member') . '" data-dynamic="1">',
            $body
        );
        $this->assertMatchesRegularExpression('/data-fid="pseudo_adh"[^>]+data-dynamic="0"/', $body);
        $this->assertSame(2, substr_count($body, '<span class="ui mini basic label">' . _T('Dynamic field') . '</span>'));
    }

    /**
     * Test core list configuration storage route
     */
    public function testStoreConfigureListFields(): void
    {
        $request = $this->createRequest('storeListFields', ['table' => 'adherents'], 'POST');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        $lists_config = $this->container->get(\Galette\Entity\ListsConfig::class);
        $lists_config->installInit();
        $lists_config->load();

        $list = $lists_config->getListedFields();
        $this->assertCount(6, $list);

        $expecteds = [
            'id_adh',
            'list_adh_name',
            'pseudo_adh',
            'id_statut',
            'list_adh_contribstatus',
            'date_modif_adh'
        ];
        foreach ($expecteds as $k => $expected) {
            $this->assertSame($expected, $list[$k]['field_id']);
            $this->assertSame($k, $list[$k]['list_position']);
        }

        //prepare data with some changes
        $dynamic = $this->createDynamicField(\Galette\DynamicFields\DynamicField::LINE, 'Dynamic');
        $lists_config->load();
        $expecteds = [
            'id_adh',
            'list_adh_name',
            'email_adh',
            'dyn_' . $dynamic,
            'tel_adh',
            'id_statut',
            'list_adh_contribstatus',
            'ville_adh'
        ];

        $new_list = [];
        $post = ['fields' => []];
        foreach ($expecteds as $key) {
            $new_list[] = $lists_config->getField($key);
            $post['fields'][] = $key;
        }

        $this->logSuperAdmin();
        $request = $request->withParsedBody($post);
        $test_response = $this->app->handle($request);
        $this->assertEquals(301, $test_response->getStatusCode());
        $this->assertSame(['Location' => [$this->routeparser->urlFor('configureListFields', ['table' => 'adherents'])]], $test_response->getHeaders());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' =>  ['List configuration has been successfully stored']]);


        //check if changes have been stored in database
        $list = $lists_config->getListedFields();
        $this->assertCount(8, $list);
        $this->assertTrue($list[3]['is_dynamic']);

        foreach ($expecteds as $k => $expected) {
            $this->assertSame($expected, $list[$k]['field_id']);
            $this->assertSame($k, $list[$k]['list_position']);
        }

        $field = $lists_config->getField('pseudo_adh');
        $this->assertSame(-1, $field['list_position']);
        $this->assertFalse($field['list_visible']);

        $field = $lists_config->getField('date_modif_adh');
        $this->assertSame(-1, $field['list_position']);
        $this->assertFalse($field['list_visible']);
    }

    /**
     * Test reminders route
     */
    public function testReminders(): void
    {
        $request = $this->createRequest('reminders');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //superadmin will get page displayed
        $this->logSuperAdmin();

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Reminders', $body);
        $this->assertStringContainsString(
            '<a href="/members/reminder-filter/nearly/withmail">0 members with an email address</a>',
            $body
        );
        $this->assertStringContainsString(
            '<a href="/members/reminder-filter/nearly/withoutmail">0 members without email address</a>',
            $body
        );
        $this->assertStringContainsString(
            '<a href="/members/reminder-filter/late/withmail">0 members with an email address</a>',
            $body
        );
        $this->assertStringContainsString(
            '<a href="/members/reminder-filter/late/withoutmail">0 members without email address</a>',
            $body
        );

        //previews are in the interface language, not in the default instance one
        $pref_lang = $this->preferences->pref_lang;
        $this->preferences->pref_lang = 'fr_FR';
        try {
            $test_response = $this->app->handle($request);
        } finally {
            $this->preferences->pref_lang = $pref_lang;
        }
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Your membership is about to expire', $body);
        $this->assertStringNotContainsString('Votre adhésion arrive à terme', $body);
    }

    /**
     * Test do reminders route
     */
    public function testDoReminders(): void
    {
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_SMTP;
        $request = $this->createRequest('doReminders', [], 'POST');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //superadmin will get page displayed
        //no reminder to send by default
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->expectNoLogEntry();
        $this->expectFlashData(['warning_detected' =>  ['No reminder to send for now.']]);
        $this->assertEquals(301, $test_response->getStatusCode());
        $this->assertSame(['Location' => [$this->routeparser->urlFor('reminders')]], $test_response->getHeaders());

        //impendings
        $ireminders = $this->container->make(\Galette\Repository\Reminders::class, ['selected' => [\Galette\Entity\Reminder::IMPENDING]]);
        $this->assertSame([], $ireminders->getList());

        //lates
        $lreminders = $this->container->make(\Galette\Repository\Reminders::class, ['selected' => [\Galette\Entity\Reminder::LATE]]);
        $this->assertSame([], $lreminders->getList());

        //all
        $reminders = $this->container->make(\Galette\Repository\Reminders::class);
        $this->assertSame([], $reminders->getList());

        //create member
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        $now = new DateTime();

        //create a close to be expired contribution
        $due_date = clone $now;
        $due_date->add(new \DateInterval('P30D'));
        $begin_date = clone $due_date;
        $begin_date->add(new \DateInterval('P1D'));
        $begin_date->sub(new \DateInterval('P1Y'));

        $this->createContrib([
            'id_adh'                => $member_one->id,
            'id_type_cotis'         => 3,
            'montant_cotis'         => '111',
            'type_paiement_cotis'   => '6',
            'info_cotis'            => 'FAKER' . $this->seed,
            'date_fin_cotis'        => $due_date->format('Y-m-d'),
            'date_enreg'            => $begin_date->format('Y-m-d'),
            'date_debut_cotis'      => $begin_date->format('Y-m-d')
        ]);

        $this->assertTrue($member_one->load(self::notNull($member_one->id)));

        //member is up-to-date, and close to be expired, one impending reminder to send
        $this->assertTrue($member_one->isUp2Date());

        //create an expired contribution, late by 40 days
        $due_date = clone $now;
        $due_date->sub(new \DateInterval('P40D'));
        $begin_date = clone $due_date;
        $begin_date->add(new \DateInterval('P1D'));
        $begin_date->sub(new \DateInterval('P1Y'));

        $this->createContrib([
            'id_adh'                => $member_two->id,
            'id_type_cotis'         => 3,
            'montant_cotis'         => '111',
            'type_paiement_cotis'   => '6',
            'info_cotis'            => 'FAKER' . $this->seed,
            'date_fin_cotis'        => $due_date->format('Y-m-d'),
            'date_enreg'            => $begin_date->format('Y-m-d'),
            'date_debut_cotis'      => $begin_date->format('Y-m-d')
        ]);

        $this->assertTrue($member_two->load(self::notNull($member_two->id)));

        //member is late, one late reminder to send
        $this->assertFalse($member_two->isUp2Date());

        $this->assertCount(2, $reminders->getList());
        $this->assertCount(1, $lreminders->getList());
        $this->assertCount(1, $ireminders->getList());

        //with a quota set, sending has to be spread over time: reminders are
        //queued and the progress page takes over from there
        $this->preferences->pref_mail_daily_limit = 10;
        $test_response = $this->app->handle($request);
        $this->expectNoLogEntry();
        $this->expectFlashData([]);
        $this->assertEquals(301, $test_response->getStatusCode());
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('remindersQueue')]],
            $test_response->getHeaders()
        );

        $queue = $this->container->make(\Galette\Core\MailingQueue::class);
        $stats = $queue->getStats(mailing_id: null, kind: \Galette\Core\MailingQueue::KIND_REMINDER);
        $this->assertSame(2, $stats['total']);
        $this->assertSame(2, $stats['remaining']);
        $this->assertSame(0, $stats['sent_total']);

        //queuing records nothing in the reminders audit table: the very same
        //reminders are still due once the queue is emptied
        $this->zdb->execute(
            $this->zdb->delete(\Galette\Core\MailingQueue::TABLE)
        );
        $this->preferences->pref_mail_daily_limit = 0;
        $this->assertCount(2, $reminders->getList());

        //without a quota, reminders are sent from the request, as before
        $test_response = $this->app->handle($request);
        $this->expectNoLogEntry();
        // no real email provider setup so gives an error
        $this->expectFlashData(
            [
                'error_detected' =>  [
                    'Reminder has not been sent:',
                    'DURAND René <meunier.josephine20250802103040@ledoux.com> (30 days)',
                    'HOARAU Lucas <phoarau20250802103040@tele2.fr> (40 days)',
                ]
            ]
        );
        $this->assertEquals(301, $test_response->getStatusCode());
        $this->assertSame(['Location' => [$this->routeparser->urlFor('reminders')]], $test_response->getHeaders());
        $this->assertSame(0, $queue->getStats(
            mailing_id: null,
            kind: \Galette\Core\MailingQueue::KIND_REMINDER
        )['total']);

        //emailing disabled: nothing is sent, nor queued, quota or not
        //failed attempts above are recorded, and make reminders no longer due
        $this->zdb->execute(
            $this->zdb->delete(\Galette\Entity\Reminder::TABLE)
        );
        $this->assertCount(2, $reminders->getList());
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_DISABLED;
        foreach ([0, 10] as $daily_limit) {
            $this->preferences->pref_mail_daily_limit = $daily_limit;
            $test_response = $this->app->handle($request);
            $this->expectNoLogEntry();
            $this->expectFlashData(['error_detected' => ['Emailing has been disabled in the preferences.']]);
            $this->assertEquals(301, $test_response->getStatusCode());
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('reminders')]],
                $test_response->getHeaders()
            );
            $this->assertSame(0, $queue->getStats(
                mailing_id: null,
                kind: \Galette\Core\MailingQueue::KIND_REMINDER
            )['total']);
        }
        $this->preferences->pref_mail_daily_limit = 0;
        //still due: nothing has been recorded as sent
        $this->assertCount(2, $reminders->getList());
    }

    /**
     * Test filter reminders route
     */
    public function testFilterReminders(): void
    {
        $request = $this->createRequest('reminders-filter', ['membership' => 'nearly', 'mail' => 'withmail']);

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //superadmin will get page displayed
        $this->logSuperAdmin();

        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->assertEquals(301, $test_response->getStatusCode());
    }

    /**
     * Test direct link route
     */
    public function testDocumentLink(): void
    {
        $request = $this->createRequest('directlink', ['hash' => 'testhash']);

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Download document', $body);
        $this->assertStringContainsString(
            sprintf('<form action="%s"', $this->routeparser->urlFor('get-directlink', ['hash' => 'testhash'])),
            $body
        );
        $this->assertStringContainsString(
            '<input type="hidden" name="hash" value="testhash"/>',
            $body
        );
    }

    /**
     * Data provider for empty routes
     *
     * @return array<string[]>
     */
    public static function emptyRoutesProvider(): iterable
    {
        return [
            ['favicon.ico'],
            ['robots.txt']
        ];
    }

    /**
     * Test empty route (default favicon.ico, robots.txt, ...)
     *
     * @param string $url URL to test
     */
    #[DataProvider('emptyRoutesProvider')]
    public function testEmptyRoute(string $url): void
    {
        $request = $this->createRequest('defaultEmpty', ['url' => $url]);

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
    }
}
