<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Core\Db;
use Galette\Core\FirstLaunch;
use Galette\Core\Preferences;
use Galette\Core\Preferences\Storage;
use Galette\Core\ProvidedSecret;
use Galette\Core\Themes;
use Galette\Entity\ContributionsTypes;
use Galette\Tests\GaletteRoutingTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\json_decode;
use function Safe\putenv;

/**
 * First launch assistant controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class FirstLaunchControllerTest extends GaletteRoutingTestCase
{
    protected int $seed = 20261217101500;

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        unset($this->session->{FirstLaunch::SESSION_STEPS});
        unset($this->session->{FirstLaunch::SESSION_LATER});
        unset($this->session->{FirstLaunch::SESSION_REOPEN});
        unset($this->session->{Themes::SESSION_PREVIEW});
        Themes::setPreview(theme: null);
        parent::tearDown();
        //database changes are rolled back, the values held must follow
        $this->preferences->load();
    }

    /**
     * Start from a new instance, the assistant still to be offered
     */
    private function pending(): void
    {
        $this->assertTrue($this->preferences->updateFirstLaunch(Preferences::FIRST_LAUNCH_PENDING));
    }

    /**
     * Every route of the assistant is reserved to whom can change the preferences
     */
    public function testRoutesAcl(): void
    {
        $authenticate = $this->container->get(\Galette\Middleware\Authenticate::class);

        $routes = ['firstLaunch', 'doFirstLaunch', 'firstLaunchSummary', 'doFirstLaunchSummary', 'firstLaunchLater'];
        foreach ($routes as $route) {
            $this->assertSame(
                'config:preferences',
                $authenticate->getAclFor($route),
                $route . ' is not reserved to preferences managers'
            );
        }

        $test_response = $this->app->handle($this->createRequest('firstLaunch'));
        $this->expectLogin($test_response);
    }

    /**
     * Call made by the modal of the assistant
     *
     * @param string               $route  Route name
     * @param array<string, mixed> $args   Route arguments
     * @param string               $method HTTP method
     */
    private function ajaxRequest(string $route, array $args = [], string $method = 'GET'): \Slim\Psr7\Request
    {
        return $this->createRequest($route, $args, $method)->withHeader('X-Requested-With', 'XMLHttpRequest');
    }

    /**
     * An administrator of a new instance gets the assistant on the dashboard
     */
    public function testDashboardOpensAssistant(): void
    {
        $this->logSuperAdmin();

        //instance set up already: the dashboard, with a way to run the assistant again
        $test_response = $this->app->handle($this->createRequest('dashboard'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('id="first_launch_open"', $body);
        $this->assertStringNotContainsString('_flLoad(_flUrl);', $body);
        $this->assertStringContainsString('href="' . $this->routeparser->urlFor('firstLaunch') . '"', $body);
        $this->assertStringContainsString('#first_launch_modal', $body);

        //new instance: the assistant opens on the dashboard, the header has a button to come back to it
        $this->pending();
        $test_response = $this->app->handle($this->createRequest('dashboard'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="first_launch_open"', $body);
        $this->assertStringContainsString('<span id="first_launch_handled">0</span>/6', $body);
        $this->assertStringContainsString('_flLoad(_flUrl);', $body);

        //other pages have the button, and do not open the assistant
        $test_response = $this->app->handle($this->createRequest('contributionsTypes'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="first_launch_open"', $body);
        $this->assertStringNotContainsString('_flLoad(_flUrl);', $body);

        //the preferences page holds the same fields: links go to the assistant page from there
        $test_response = $this->app->handle($this->createRequest('preferences'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="first_launch_open"', $body);
        $this->assertStringNotContainsString('#first_launch_modal', $body);

        //the modal opens on the welcome screen, without the steps
        $test_response = $this->app->handle($this->ajaxRequest('firstLaunch'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('<html', $body);
        $this->assertStringContainsString('id="first_launch_welcome"', $body);
        $this->assertStringNotContainsString('id="first_launch_steps"', $body);
        $this->assertStringContainsString(
            'href="' . $this->routeparser->urlFor('firstLaunch', ['step' => 'identity']) . '"',
            $body
        );
        $this->assertStringContainsString('form="first_launch_form" name="action" value="dismiss"', $body);
        $this->assertStringContainsString('first-launch-later', $body);

        //the modal loads the steps without the page around them
        $test_response = $this->app->handle($this->ajaxRequest('firstLaunch', ['step' => 'identity']));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('<html', $body);
        $this->assertStringContainsString('<div class="scrolling content">', $body);
        $this->assertStringContainsString('form="first_launch_form" name="action" value="save"', $body);
        $this->assertStringContainsString(
            'action="' . $this->routeparser->urlFor('doFirstLaunch', ['step' => 'identity']) . '"',
            $body
        );
        $this->assertStringContainsString('name="pref_nom"', $body);
        //what the assistant leaves to the settings page is not there
        $this->assertStringNotContainsString('name="pref_postal_address"', $body);
        $this->assertStringNotContainsString('name="pref_footer"', $body);

        //without javascript, it is a page of its own
        $test_response = $this->app->handle($this->createRequest('firstLaunch'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('<html', $body);
        $this->assertStringContainsString('id="first_launch_welcome"', $body);
        $this->assertStringContainsString('name="action" value="later"', $body);
        $this->assertStringNotContainsString('#first_launch_modal', $body);

        $test_response = $this->app->handle($this->createRequest('firstLaunch', ['step' => 'identity']));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('<html', $body);
        $this->assertStringContainsString('name="pref_nom"', $body);
        $this->assertStringNotContainsString('#first_launch_modal', $body);
    }

    /**
     * A theme is previewed from the appearance step, the page reloads and the
     * assistant opens again; nothing is stored until the step is saved
     */
    public function testPreviewTheme(): void
    {
        $this->logSuperAdmin();
        $stored = Themes::current();
        $other = $stored === Themes::BASE ? Themes::DEFAULT : Themes::BASE;
        $this->assertTrue($this->preferences->setValue('pref_theme', $stored, $this->login));

        $request = $this->ajaxRequest('doFirstLaunch', ['step' => 'appearance'], 'POST')
            ->withParsedBody([Themes::PREVIEW_FIELD => $other, 'pref_theme' => $stored]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['success' => true, 'reload' => true],
            json_decode((string)$test_response->getBody(), associative: true)
        );
        $this->assertSame($other, $this->session->{Themes::SESSION_PREVIEW});
        $this->assertSame($stored, $this->preferences->pref_theme);
        $this->assertArrayNotHasKey('appearance', $this->session->{FirstLaunch::SESSION_STEPS} ?? []);

        //the assistant opens again on the page, only once, with the theme and the way out of the preview
        Themes::setPreview($this->session->{Themes::SESSION_PREVIEW});
        $reopened = "_flLoad('" . $this->routeparser->urlFor('firstLaunch', ['step' => 'appearance']) . "');";
        $body = html_entity_decode((string)$this->app->handle($this->createRequest('siteMap'))->getBody());
        $body = str_replace(['\\/', '\\u002D', '\\u002F'], ['/', '-', '/'], $body);
        $this->assertStringContainsString($reopened, $body);
        $this->assertStringContainsString('themes/' . $other . '/ui/semantic', $body);
        $this->assertStringContainsString('id="theme_preview"', $body);
        $body = (string)$this->app->handle($this->createRequest('siteMap'))->getBody();
        $this->assertStringNotContainsString("                _flLoad('", $body);

        //once saved it is the one of the instance: nothing to reload, no preview anymore
        $request = $this->ajaxRequest('doFirstLaunch', ['step' => 'appearance'], 'POST')
            ->withParsedBody(['action' => 'save', 'pref_theme' => $other]);
        $result = json_decode((string)$this->app->handle($request)->getBody(), associative: true);
        $this->assertSame($this->routeparser->urlFor('firstLaunchSummary'), $result['next']);
        $this->assertSame($other, $this->preferences->pref_theme);
        $this->assertNull($this->session->{Themes::SESSION_PREVIEW} ?? null);

        //skipping the step gives the preview up: back to the theme of the instance, then the summary
        $this->assertTrue($this->preferences->setValue('pref_theme', $stored, $this->login));
        $request = $this->ajaxRequest('doFirstLaunch', ['step' => 'appearance'], 'POST')
            ->withParsedBody(['action' => 'skip', 'pref_theme' => $other]);
        $result = json_decode((string)$this->app->handle($request)->getBody(), associative: true);
        $this->assertTrue($result['reload']);
        $this->assertSame(FirstLaunch::SUMMARY, $this->session->{FirstLaunch::SESSION_REOPEN});
        $this->assertSame($stored, $this->preferences->pref_theme);

        //without javascript, the page of the step is displayed again
        $request = $this->createRequest('doFirstLaunch', ['step' => 'appearance'], 'POST')
            ->withParsedBody([Themes::PREVIEW_FIELD => 'unknown']);
        $test_response = $this->app->handle($request);
        $this->expectRedirect($test_response, $this->routeparser->urlFor('firstLaunch', ['step' => 'appearance']));
        $this->assertNull($this->session->{Themes::SESSION_PREVIEW} ?? null);
    }

    /**
     * Left for later, the assistant does not open by itself again during the session
     */
    public function testLater(): void
    {
        $this->logSuperAdmin();
        $this->pending();

        $request = $this->createRequest('doFirstLaunch', ['step' => 'identity'], 'POST')
            ->withParsedBody(['action' => 'later', 'pref_nom' => 'Not stored']);
        $test_response = $this->app->handle($request);
        $this->expectRedirect($test_response, $this->routeparser->urlFor('dashboard'));
        $this->assertTrue($this->preferences->isFirstLaunchPending());
        $this->assertNotSame('Not stored', $this->preferences->pref_nom);

        //from the welcome screen of the page without javascript as well
        unset($this->session->{FirstLaunch::SESSION_LATER});
        $request = $this->createRequest('doFirstLaunchSummary', [], 'POST')
            ->withParsedBody(['action' => 'later']);
        $test_response = $this->app->handle($request);
        $this->expectRedirect($test_response, $this->routeparser->urlFor('dashboard'));
        $this->assertTrue($this->session->{FirstLaunch::SESSION_LATER});
        $this->assertTrue((new Preferences($this->zdb))->isFirstLaunchPending());

        //the header button still opens it
        $test_response = $this->app->handle($this->createRequest('dashboard'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="first_launch_open"', $body);
        $this->assertStringNotContainsString('_flLoad(_flUrl);', $body);

        //closing the modal leaves it for later as well
        unset($this->session->{FirstLaunch::SESSION_LATER});
        $test_response = $this->app->handle($this->ajaxRequest('firstLaunchLater', [], 'POST'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertSame(['success' => true], json_decode((string)$test_response->getBody(), associative: true));
        $this->assertTrue($this->session->{FirstLaunch::SESSION_LATER});
    }

    /**
     * Members who cannot change preferences never see it
     */
    public function testMemberNotOffered(): void
    {
        $this->pending();
        $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());

        $test_response = $this->app->handle($this->createRequest('dashboard'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('id="first_launch_open"', $body);
        $this->assertStringNotContainsString('#first_launch_modal', $body);

        $test_response = $this->app->handle($this->createRequest('firstLaunch'));
        $this->expectAuthMiddlewareRefused($test_response);
    }

    /**
     * Each step and the summary display
     */
    public function testSteps(): void
    {
        $this->logSuperAdmin();

        $fields = [
            'identity' => 'name="pref_slogan"',
            'mail' => 'name="pref_mail_smtp_host"',
            'membership' => 'name="pref_beg_membership"',
            'fees' => 'name="ctypes[1][amount]"',
            'publicpages' => 'name="pref_noindex"',
            'appearance' => 'name="pref_theme"',
        ];
        foreach ($fields as $step => $field) {
            $test_response = $this->app->handle($this->createRequest('firstLaunch', ['step' => $step]));
            $this->assertSame(200, $test_response->getStatusCode(), $step);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString($field, $body, $step);
            $this->assertStringContainsString('aria-current="step"', $body, $step);
        }

        //the mail step has its tests
        $test_response = $this->app->handle($this->createRequest('firstLaunch', ['step' => 'mail']));
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="btnmail"', $body);
        $this->assertStringNotContainsString('name="pref_galette_url"', $body);
        $this->assertStringNotContainsString('name="pref_mail_sign"', $body);

        //membership fees have a step of their own
        $test_response = $this->app->handle($this->createRequest('firstLaunch', ['step' => 'membership']));
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('name="ctypes[', $body);
        //the explanation is about the membership fields, below the default status and payment type
        $this->assertGreaterThan(
            (int)strpos($body, 'name="pref_default_paymenttype"'),
            (int)strpos($body, 'ui blue message')
        );

        //membership fees are edited inline, donations are left out
        $test_response = $this->app->handle($this->createRequest('firstLaunch', ['step' => 'fees']));
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('name="ctypes[1][label]" value="annual fee"', $body);
        $this->assertStringContainsString('name="ctypes[7][amount]"', $body);
        $this->assertStringContainsString('name="ctypes[3][extension]"', $body);
        //the default extension is named after the preferences
        $this->assertStringContainsString('<option value="-1" selected="selected">As set in preferences (12 months)</option>', $body);
        $this->assertStringNotContainsString('donation in kind', $body);
        $this->assertStringNotContainsString('name="ctypes[6]', $body);
        $this->assertStringNotContainsString('class="ui small basic labeled icon button" target="_blank"', $body);

        $test_response = $this->app->handle($this->createRequest('firstLaunchSummary'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('id="first_launch_summary"', (string)$test_response->getBody());
    }

    /**
     * The SMTP password is not asked for when the server environment provides it
     */
    public function testProvidedSmtpPassword(): void
    {
        $this->logSuperAdmin();

        putenv(ProvidedSecret::SMTP_PASSWORD . '=provided');
        try {
            $test_response = $this->app->handle($this->createRequest('firstLaunch', ['step' => 'mail']));
            $this->assertSame(200, $test_response->getStatusCode());
            $this->assertMatchesRegularExpression(
                '/<input[^>]+id="pref_mail_smtp_password"[^>]+disabled="disabled"/',
                (string)$test_response->getBody()
            );
        } finally {
            putenv(ProvidedSecret::SMTP_PASSWORD);
        }
    }

    /**
     * A step stores its own preferences, and leaves the others alone
     */
    public function testSaveStep(): void
    {
        $this->logSuperAdmin();
        $this->pending();
        $footer = $this->preferences->pref_footer;
        $email = $this->preferences->pref_email;

        $request = $this->createRequest('doFirstLaunch', ['step' => 'identity'], 'POST')
            ->withParsedBody([
                'action' => 'save',
                'pref_nom' => 'Les amis de Galette',
                'pref_ville' => 'Avignon',
                'pref_galette_url' => ' https://galette.example.org/ ',
                //not part of the step
                'pref_email' => 'not.stored@galette.eu',
            ]);
        $test_response = $this->app->handle($request);
        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('firstLaunch', ['step' => 'mail'])
        );

        $prefs = new Preferences($this->zdb);
        $this->assertSame('Les amis de Galette', $prefs->pref_nom);
        $this->assertSame('Avignon', $prefs->pref_ville);
        $this->assertSame('https://galette.example.org', $prefs->pref_galette_url);
        $this->assertSame($footer, $prefs->pref_footer);
        $this->assertSame($email, $prefs->pref_email);
        $this->assertTrue($prefs->isFirstLaunchPending());
        $this->assertSame(
            ['identity' => FirstLaunch::STATE_SAVED],
            $this->session->{FirstLaunch::SESSION_STEPS}
        );

        //skip the next one; the assistant then opens on the first step not handled
        $request = $this->createRequest('doFirstLaunch', ['step' => 'mail'], 'POST')
            ->withParsedBody(['action' => 'skip', 'pref_email' => 'not.stored@galette.eu']);
        $test_response = $this->app->handle($request);
        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('firstLaunch', ['step' => 'membership'])
        );
        $this->assertSame($email, (new Preferences($this->zdb))->pref_email);

        $test_response = $this->app->handle($this->createRequest('firstLaunch'));
        $this->assertStringContainsString(
            'action="' . $this->routeparser->urlFor('doFirstLaunch', ['step' => 'membership']) . '"',
            (string)$test_response->getBody()
        );

        //checkboxes are not posted when unchecked
        $this->assertTrue($this->preferences->pref_bool_publicpages);
        $request = $this->createRequest('doFirstLaunch', ['step' => 'publicpages'], 'POST')
            ->withParsedBody(['action' => 'save', 'pref_noindex' => '1', 'pref_bool_selfsubscribe' => '1']);
        $test_response = $this->app->handle($request);
        $this->expectRedirect($test_response, $this->routeparser->urlFor('firstLaunch', ['step' => 'appearance']));
        $prefs = new Preferences($this->zdb);
        $this->assertFalse($prefs->pref_bool_publicpages);
        $this->assertTrue($prefs->pref_noindex);
        $this->assertTrue($prefs->pref_bool_selfsubscribe);

        $test_response = $this->app->handle($this->createRequest('firstLaunchSummary'));
        $body = (string)$test_response->getBody();
        $this->assertSame(4, substr_count($body, 'Current values are kept'));
        $this->assertSame(2, substr_count($body, '<i class="green check icon" aria-hidden="true"></i>'));
        $this->assertSame(1, substr_count($body, '<span class="ui small basic label">Skipped</span>'));
        $this->assertSame(3, substr_count($body, '<span class="ui small basic label">Not visited</span>'));
        $this->assertSame(4, substr_count($body, 'class="ui small basic blue labeled icon button"'));
        $this->assertStringContainsString('2 of 6 steps saved.', $body);
        $this->assertStringContainsString('aria-valuenow="2"', $body);
    }

    /**
     * The modal sends the steps and gets JSON back
     */
    public function testAjaxSteps(): void
    {
        $this->logSuperAdmin();
        $this->pending();

        $request = $this->ajaxRequest('doFirstLaunch', ['step' => 'identity'], 'POST')
            ->withParsedBody([
                'action' => 'save',
                'pref_nom' => 'Les amis de Galette',
                'pref_galette_url' => 'https://galette.example.org',
            ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertSame(
            [
                'success' => true,
                'next' => $this->routeparser->urlFor('firstLaunch', ['step' => 'mail']),
                'handled' => 1
            ],
            json_decode((string)$test_response->getBody(), associative: true)
        );
        $this->assertSame('Les amis de Galette', (new Preferences($this->zdb))->pref_nom);

        //a refused step stays in the modal, which displays the errors
        $request = $this->ajaxRequest('doFirstLaunch', ['step' => 'membership'], 'POST')
            ->withParsedBody([
                'action' => 'save',
                'pref_membership_ext' => '12',
                'pref_beg_membership' => '01/09',
            ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertSame(
            [
                'success' => false,
                'errors' => ['- Default membership extension and beginning of membership are mutually exclusive.']
            ],
            json_decode((string)$test_response->getBody(), associative: true)
        );
        $this->assertSame([], $this->flash_data['slimFlash'] ?? []);

        $request = $this->ajaxRequest('doFirstLaunch', ['step' => 'publicpages'], 'POST')
            ->withParsedBody(['action' => 'skip']);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            [
                'success' => true,
                'next' => $this->routeparser->urlFor('firstLaunch', ['step' => 'appearance']),
                'handled' => 2
            ],
            json_decode((string)$test_response->getBody(), associative: true)
        );

        $test_response = $this->app->handle($this->ajaxRequest('firstLaunchSummary'));
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="first_launch_summary"', $body);
        $this->assertStringContainsString('form="first_launch_form" name="action" value="finish"', $body);

        //closing it displays its outcome on the page, which is not reloaded
        $closed = 'The setup assistant is closed. You can run it again from "Set up Galette" in the configuration menu.';
        $request = $this->ajaxRequest('doFirstLaunchSummary', [], 'POST')
            ->withParsedBody(['action' => 'finish']);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['success' => true, 'successes' => [$closed], 'errors' => []],
            json_decode((string)$test_response->getBody(), associative: true)
        );
        $this->assertSame([], $this->flash_data['slimFlash'] ?? []);
        $this->assertFalse((new Preferences($this->zdb))->isFirstLaunchPending());

        //a step has been saved: the page is reloaded, and displays the outcome
        $this->pending();
        $request = $this->ajaxRequest('doFirstLaunch', ['step' => 'mail'], 'POST')
            ->withParsedBody(['action' => 'dismiss', 'reload' => '1']);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['success' => true, 'reload' => true],
            json_decode((string)$test_response->getBody(), associative: true)
        );
        $this->assertSame(['success_detected' => [$closed]], $this->flash_data['slimFlash'] ?? []);
        $this->assertFalse((new Preferences($this->zdb))->isFirstLaunchPending());
    }

    /**
     * URLs refused by the identity step
     *
     * @return array<string, array{0: ?string, 1: string}>
     */
    public static function refusedUrlsProvider(): array
    {
        $empty = '- Mandatory field Galette base URL empty.';
        $invalid = '- Invalid Galette base URL, it must start with http:// or https://.';
        return [
            'missing' => [null, $empty],
            'empty' => ['', $empty],
            'spaces' => ['  ', $empty],
            'no scheme' => ['galette.example.org', $invalid],
            'other scheme' => ['ftp://galette.example.org', $invalid],
            'no host' => ['https://', $invalid],
            'query' => ['https://galette.example.org/?page=1', $invalid],
            'credentials' => ['https://user@galette.example.org', $invalid],
            'markup' => ['https://galette.example.org/"><b>', $invalid],
            'port not a number' => ['http://galette.example.org:abc', $invalid],
            'port out of range' => ['http://galette.example.org:70000', $invalid],
            'IPv6 bracket not closed' => ['https://[::1:8443/asso', $invalid],
            'IPv6 without brackets' => ['https://::1/asso', $invalid],
        ];
    }

    /**
     * The instance URL is required, and nothing is stored without a valid one
     *
     * @param ?string $url   URL sent, null for none
     * @param string  $error Expected error
     */
    #[DataProvider('refusedUrlsProvider')]
    public function testRefusedUrl(?string $url, string $error): void
    {
        $this->logSuperAdmin();
        $this->pending();

        $post = ['action' => 'save', 'pref_nom' => 'Not stored'];
        if ($url !== null) {
            $post['pref_galette_url'] = $url;
        }
        $request = $this->createRequest('doFirstLaunch', ['step' => 'identity'], 'POST')->withParsedBody($post);
        $this->expectRedirect(
            $this->app->handle($request),
            $this->routeparser->urlFor('firstLaunch', ['step' => 'identity']),
            ['error_detected' => [$error]]
        );
        $prefs = new Preferences($this->zdb);
        $this->assertNotSame('Not stored', $prefs->pref_nom);
        $this->assertSame('', $prefs->pref_galette_url);
        $this->assertNull($this->session->{FirstLaunch::SESSION_STEPS} ?? null);

        //the step can still be skipped
        $this->flash_data = [];
        $request = $this->createRequest('doFirstLaunch', ['step' => 'identity'], 'POST')
            ->withParsedBody(['action' => 'skip'] + $post);
        $this->expectRedirect(
            $this->app->handle($request),
            $this->routeparser->urlFor('firstLaunch', ['step' => 'mail'])
        );
    }

    /**
     * The detected URL is proposed, unless one is stored; local ones are accepted
     */
    public function testProposedUrl(): void
    {
        $this->logSuperAdmin();
        $this->assertSame('', $this->preferences->pref_galette_url);

        $test_response = $this->app->handle($this->createRequest('firstLaunch', ['step' => 'identity']));
        $this->assertStringContainsString(
            'value="' . $this->preferences->getDefaultURL() . '" required="required"/>',
            (string)$test_response->getBody()
        );

        foreach (['http://localhost:8080', 'http://192.168.1.9', 'http://galette_web', 'https://[::1]:8443/asso'] as $url) {
            $request = $this->createRequest('doFirstLaunch', ['step' => 'identity'], 'POST')
                ->withParsedBody(['action' => 'save', 'pref_nom' => 'Les amis de Galette', 'pref_galette_url' => $url]);
            $this->expectRedirect(
                $this->app->handle($request),
                $this->routeparser->urlFor('firstLaunch', ['step' => 'mail'])
            );
            $this->assertSame($url, (new Preferences($this->zdb))->pref_galette_url);
        }

        $test_response = $this->app->handle($this->createRequest('firstLaunch', ['step' => 'identity']));
        $this->assertStringContainsString('value="https://[::1]:8443/asso"', (string)$test_response->getBody());
    }

    /**
     * A refused step is displayed again, with what has been sent
     */
    public function testSaveRefused(): void
    {
        $this->logSuperAdmin();
        $this->assertGreaterThan(0, $this->preferences->pref_membership_ext);

        $request = $this->createRequest('doFirstLaunch', ['step' => 'membership'], 'POST')
            ->withParsedBody([
                'action' => 'save',
                'pref_membership_ext' => '12',
                'pref_beg_membership' => '01/09',
            ]);
        $test_response = $this->app->handle($request);
        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('firstLaunch', ['step' => 'membership']),
            ['error_detected' => ['- Default membership extension and beginning of membership are mutually exclusive.']]
        );
        $this->assertSame('', (new Preferences($this->zdb))->pref_beg_membership);
        $this->assertNull($this->session->{FirstLaunch::SESSION_STEPS} ?? null);

        $test_response = $this->app->handle($this->createRequest('firstLaunch', ['step' => 'membership']));
        $this->assertStringContainsString(
            'name="pref_beg_membership" id="pref_beg_membership" value="01/09"',
            (string)$test_response->getBody()
        );

        //every recipient is displayed again, not only the first one
        $this->flash_data = [];
        $request = $this->createRequest('doFirstLaunch', ['step' => 'mail'], 'POST')
            ->withParsedBody([
                'action' => 'save',
                'pref_email' => 'not-an-email',
                'pref_email_newadh' => 'one@galette.eu,two@galette.eu',
            ]);
        $this->app->handle($request);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Invalid E-Mail address not-an-email (pref_email)');
        $this->assertNull($this->session->{FirstLaunch::SESSION_STEPS} ?? null);
        $test_response = $this->app->handle($this->createRequest('firstLaunch', ['step' => 'mail']));
        $this->assertStringContainsString(
            'value="one@galette.eu,two@galette.eu"',
            (string)$test_response->getBody()
        );
    }

    /**
     * When nothing can be stored, steps are not saved and the assistant is not closed
     */
    public function testStorageFailure(): void
    {
        $this->logSuperAdmin();
        $this->pending();

        $zdb = $this->createStub(Db::class);
        $zdb->method('beginTransaction')->willThrowException(new \RuntimeException('No storage'));
        $zdb->method('update')->willThrowException(new \RuntimeException('No storage'));
        $property = new \ReflectionProperty(Preferences::class, 'storage');
        $storage = $property->getValue($this->preferences);
        $property->setValue($this->preferences, new Storage($zdb));

        try {
            $request = $this->ajaxRequest('doFirstLaunch', ['step' => 'identity'], 'POST')
                ->withParsedBody([
                    'action' => 'save',
                    'pref_nom' => 'Not stored',
                    'pref_galette_url' => 'https://galette.example.org',
                ]);
            $test_response = $this->app->handle($request);
            $this->assertSame(
                [
                    'success' => false,
                    'errors' => ['An SQL error has occurred while saving preferences. Please try again, and contact the administrator if the problem persists.']
                ],
                json_decode((string)$test_response->getBody(), associative: true)
            );
            $this->assertNull($this->session->{FirstLaunch::SESSION_STEPS} ?? null);
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Unable to store preferences');

            //what has been done is not forgotten
            $states = ['identity' => FirstLaunch::STATE_SKIPPED];
            $this->session->{FirstLaunch::SESSION_STEPS} = $states;
            $request = $this->createRequest('doFirstLaunchSummary', [], 'POST')
                ->withParsedBody(['action' => 'finish']);
            $test_response = $this->app->handle($request);
            $this->expectRedirect(
                $test_response,
                $this->routeparser->urlFor('dashboard'),
                ['error_detected' => ['An error occurred closing the setup assistant :(']]
            );
            $this->assertSame($states, $this->session->{FirstLaunch::SESSION_STEPS});
            $this->assertTrue($this->preferences->isFirstLaunchPending());
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Unable to store update field pref_first_launch');
        } finally {
            $property->setValue($this->preferences, $storage);
        }
    }

    /**
     * The fees step stores names, amounts and extensions of membership fees
     */
    public function testSaveMembershipFees(): void
    {
        $this->logSuperAdmin();
        $ctypes = new ContributionsTypes($this->zdb);

        //too many decimals: nothing is stored
        $request = $this->createRequest('doFirstLaunch', ['step' => 'fees'], 'POST')
            ->withParsedBody([
                'action' => 'save',
                'ctypes' => [1 => ['label' => 'annual fee', 'amount' => '20,555', 'extension' => '6']]
            ]);
        $this->expectRedirect(
            $this->app->handle($request),
            $this->routeparser->urlFor('firstLaunch', ['step' => 'fees']),
            ['error_detected' => ['annual fee: Amount cannot have more than 2 decimals']]
        );

        //a wrong amount: nothing is stored
        $request = $this->createRequest('doFirstLaunch', ['step' => 'fees'], 'POST')
            ->withParsedBody([
                'action' => 'save',
                'ctypes' => [
                    1 => ['label' => 'annual fee', 'amount' => '20', 'extension' => '6'],
                    2 => ['label' => 'reduced annual fee', 'amount' => 'ten'],
                ]
            ]);
        $test_response = $this->app->handle($request);
        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('firstLaunch', ['step' => 'fees']),
            ['error_detected' => ['reduced annual fee: Amount must be a positive number']]
        );
        $list = $ctypes->getCompleteList();
        $this->assertNull($list[1]['amount']);
        $this->assertSame(-1, (int)$list[1]['extra']);

        //what has been sent is displayed again
        $test_response = $this->app->handle($this->createRequest('firstLaunch', ['step' => 'fees']));
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('name="ctypes[1][amount]" id="ctype_1_amount" value="20"', $body);
        $this->assertStringContainsString('name="ctypes[2][amount]" id="ctype_2_amount" value="ten"', $body);
        $this->assertStringContainsString('<option value="6" selected="selected">', $body);
        $this->flash_data = [];

        $request = $this->createRequest('doFirstLaunch', ['step' => 'fees'], 'POST')
            ->withParsedBody([
                'action' => 'save',
                'ctypes' => [
                    1 => ['label' => 'annual fee', 'amount' => '25,50', 'extension' => '-1'],
                    2 => ['label' => 'Students', 'amount' => '', 'extension' => '6'],
                    //a donation is not an extension the step offers
                    3 => ['label' => 'company fee', 'amount' => '', 'extension' => '0'],
                    //donations are not part of the step
                    4 => ['label' => 'Gifts', 'amount' => '99'],
                ]
            ]);
        $test_response = $this->app->handle($request);
        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('firstLaunch', ['step' => 'publicpages'])
        );
        $this->assertSame(
            ['fees' => FirstLaunch::STATE_SAVED],
            $this->session->{FirstLaunch::SESSION_STEPS}
        );

        $list = $ctypes->getCompleteList();
        //a name left as is keeps its label, and then its translations
        $this->assertSame('annual fee', $list[1]['text_orig']);
        $this->assertEquals(25.5, $list[1]['amount']);
        $this->assertSame(-1, (int)$list[1]['extra']);
        $this->assertSame('Students', $list[2]['text_orig']);
        $this->assertNull($list[2]['amount']);
        $this->assertSame(6, (int)$list[2]['extra']);
        $this->assertSame('company fee', $list[3]['text_orig']);
        $this->assertSame(-1, (int)$list[3]['extra']);
        $this->assertSame('donation in kind', $list[4]['text_orig']);
        $this->assertNull($list[4]['amount']);
    }

    /**
     * With a beginning of membership date, the extension of fees is not offered
     */
    public function testMembershipFeesWithFixedPeriod(): void
    {
        $this->logSuperAdmin();
        $this->assertTrue($this->preferences->setValues(
            ['pref_membership_ext' => '', 'pref_beg_membership' => '01/09'],
            $this->login
        ));

        $test_response = $this->app->handle($this->createRequest('firstLaunch', ['step' => 'fees']));
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('name="ctypes[1][extension]"', $body);
        $this->assertStringContainsString('Until the end of the membership period (31/08)', $body);

        $request = $this->createRequest('doFirstLaunch', ['step' => 'fees'], 'POST')
            ->withParsedBody([
                'action' => 'save',
                'ctypes' => [
                    3 => ['label' => 'company fee', 'amount' => '100', 'extension' => '6'],
                ]
            ]);
        $test_response = $this->app->handle($request);
        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('firstLaunch', ['step' => 'publicpages'])
        );
        $list = (new ContributionsTypes($this->zdb))->getCompleteList();
        $this->assertEquals(100, $list[3]['amount']);
        $this->assertSame(-1, (int)$list[3]['extra']);
    }

    /**
     * Dismissed or finished, the assistant is not offered anymore
     */
    public function testDismissAndFinish(): void
    {
        $this->logSuperAdmin();
        $closed = ['success_detected' => ['The setup assistant is closed. You can run it again from "Set up Galette" in the configuration menu.']];

        $this->pending();
        $request = $this->createRequest('doFirstLaunch', ['step' => 'mail'], 'POST')
            ->withParsedBody(['action' => 'dismiss']);
        $test_response = $this->app->handle($request);
        $this->expectRedirect($test_response, $this->routeparser->urlFor('dashboard'), $closed);
        $this->assertFalse((new Preferences($this->zdb))->isFirstLaunchPending());

        $test_response = $this->app->handle($this->createRequest('dashboard'));
        $this->assertSame(200, $test_response->getStatusCode());

        //still available from the menu
        $test_response = $this->app->handle($this->createRequest('firstLaunch'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringNotContainsString('value="later"', (string)$test_response->getBody());

        $this->pending();
        $request = $this->createRequest('doFirstLaunch', ['step' => 'identity'], 'POST')
            ->withParsedBody(['action' => 'skip']);
        $this->app->handle($request);
        $this->flash_data = [];

        $request = $this->createRequest('doFirstLaunchSummary', [], 'POST')
            ->withParsedBody(['action' => 'finish']);
        $test_response = $this->app->handle($request);
        $this->expectRedirect($test_response, $this->routeparser->urlFor('dashboard'), $closed);
        $this->assertFalse((new Preferences($this->zdb))->isFirstLaunchPending());
        $this->assertNull($this->session->{FirstLaunch::SESSION_STEPS} ?? null);
    }
}
