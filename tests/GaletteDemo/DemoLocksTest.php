<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Demo;

use Galette\Console\Command\Api\ApiEnable;
use Galette\Console\Command\OAuth\OpenIdEnable;
use Galette\Core\Galette;
use Galette\Core\Plugins;
use Galette\Core\TwoFactorAuth;
use Galette\Entity\Adherent;
use Galette\Core\TwoFactorSecret;
use Galette\OAuth\OpenIdProvider;
use Galette\Tests\GaletteRoutingTestCase;
use Galette\Util\Telemetry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function Safe\preg_replace;

/**
 * What a demonstration instance locks
 *
 * GALETTE_MODE cannot change during a test run: this suite is run on its own,
 * with TESTENV=DEMO, which also declares the demo.account demonstration account.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class DemoLocksTest extends GaletteRoutingTestCase
{
    private const string DEMO_LOGIN = 'demo.account';
    protected int $seed = 20261223103000;
    protected bool $load_plugins = true;

    /**
     * Create a member
     *
     * @param string $login Login
     */
    private function createAccount(string $login): Adherent
    {
        return $this->createMember(['login_adh' => $login] + $this->dataAdherentOne());
    }

    /**
     * Get stored login, password and town of a member
     *
     * @param Adherent $member Member
     *
     * @return array{town: string, login: string, password: string}
     */
    private function getStored(Adherent $member): array
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->where([Adherent::PK => $member->id]);
        $row = self::notNull($this->zdb->execute($select)->current());
        return [
            'town' => (string)$row->ville_adh,
            'login' => (string)$row->login_adh,
            'password' => (string)$row->mdp_adh
        ];
    }

    /**
     * Change login, password and town of a member, as its form does
     *
     * @param Adherent $member Member
     */
    private function changeAccount(Adherent $member): void
    {
        $this->logSuperAdmin();
        $loaded = $this->container->make(Adherent::class);
        $this->assertTrue($loaded->load(self::notNull($member->id)));
        $this->assertTrue(
            $loaded->check(
                [
                    'login_adh' => 'changed.login',
                    'mdp_adh' => 'An0ther-P@ss',
                    'mdp_adh2' => 'An0ther-P@ss',
                    'ville_adh' => 'Testville'
                ] + $this->dataAdherentOne(),
                [],
                []
            )
        );
        $this->assertTrue($loaded->store());
    }

    /**
     * The suite is run in the expected mode
     */
    public function testMode(): void
    {
        $this->assertTrue(Galette::isDemo());
        $this->assertTrue(Galette::isDemoAccount(self::DEMO_LOGIN));
        $this->assertFalse(Galette::isDemoAccount('someone.else'));
    }

    /**
     * The API and signing in on other sites are off, whatever is stored
     */
    public function testStoredSwitchesAreIgnored(): void
    {
        $this->setRawPreference('pref_api_enabled', value: true);
        $this->setRawPreference('pref_openid_enabled', value: true);

        $this->assertFalse($this->preferences->pref_api_enabled);
        $this->assertFalse($this->preferences->pref_openid_enabled);
    }

    /**
     * Not even the OAuth2 plugin keeps signing in on other sites enabled
     */
    public function testPluginDoesNotEnableOpenId(): void
    {
        $plugins = $this->createStub(Plugins::class);
        $plugins->method('getActiveModules')->willReturn([
            'plugin-oauth2' => ['name' => 'Galette OAuth2', 'route' => OpenIdProvider::PLUGIN_ROUTE] + $this->plugins->getModule('plugin-test2')
        ]);
        $provider = new OpenIdProvider($this->preferences, $plugins);
        $this->assertSame('Galette OAuth2', $provider->getKeepingPlugin());
        $this->assertFalse($provider->isEnabled());
    }

    /**
     * Commands that are refused
     *
     * @return array<string, array{class-string<Command>, string}>
     */
    public static function commandsProvider(): array
    {
        return [
            'API' => [ApiEnable::class, 'The REST API cannot be enabled in demo mode.'],
            'OpenID' => [OpenIdEnable::class, 'Signing in on other sites cannot be enabled in demo mode.'],
        ];
    }

    /**
     * They cannot be enabled from the console
     *
     * @param class-string<Command> $command Command
     * @param string                $message Expected message
     */
    #[DataProvider('commandsProvider')]
    public function testCommandsAreRefused(string $command, string $message): void
    {
        $tester = new CommandTester($this->container->make($command, ['basepath' => GALETTE_ROOT]));
        $tester->execute([], ['interactive' => false]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString($message, preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /**
     * Enrolment routes
     *
     * @return array<string, array{string, string}>
     */
    public static function enrolmentProvider(): array
    {
        return [
            'page' => ['two-factor-enrol', 'GET'],
            'forged form' => ['do-two-factor-enrol', 'POST'],
        ];
    }

    /**
     * Nobody enrols: the next visitor would not have the code
     *
     * @param string $route  Route name
     * @param string $method HTTP method
     */
    #[DataProvider('enrolmentProvider')]
    public function testEnrolmentIsRefused(string $route, string $method): void
    {
        $this->createAccount(self::DEMO_LOGIN);
        $this->assertTrue($this->login->logIn(self::DEMO_LOGIN, $this->dataAdherentOne()['mdp_adh']));

        $request = $this->createRequest($route, [], $method)->withParsedBody(['code' => '123456']);
        $test_response = $this->app->handle($request);

        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('two-factor-manage')]],
            $test_response->getHeaders()
        );
        $this->expectFlashData([
            'error_detected' => ['Application runs under demo mode. This functionnality is not enabled, sorry.']
        ]);
        $this->assertCount(0, $this->zdb->execute($this->zdb->select(TwoFactorSecret::TABLE)));
    }

    /**
     * A second factor is never required, members would be sent to an enrolment that is refused
     */
    public function testSecondFactorIsNotRequired(): void
    {
        $this->logSuperAdmin();
        $this->setRawPreference('pref_2fa_mode', TwoFactorAuth::MODE_REQUIRED_ALL);
        $this->assertFalse($this->container->get(TwoFactorAuth::class)->isRequiredFor($this->login));
    }

    /**
     * Credentials of a demonstration account are kept, the rest is stored
     */
    public function testDemoAccountKeepsItsCredentials(): void
    {
        $member = $this->createAccount(self::DEMO_LOGIN);
        $before = $this->getStored($member);

        $this->changeAccount($member);
        $this->assertSame(['town' => 'Testville'] + $before, $this->getStored($member));

        $this->assertFalse(Adherent::updatePassword($this->zdb, self::notNull($member->id), 'An0ther-P@ss'));
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Password of demonstration account `' . $member->id . '` cannot be changed.'
        );
        $this->assertSame($before['password'], $this->getStored($member)['password']);
    }

    /**
     * Other accounts are not locked
     */
    public function testOtherAccountsCanChange(): void
    {
        $member = $this->createAccount('someone.else');
        $before = $this->getStored($member);

        $this->changeAccount($member);
        $after = $this->getStored($member);
        $this->assertSame('changed.login', $after['login']);
        $this->assertNotSame($before['password'], $after['password']);

        $this->assertTrue(Adherent::updatePassword($this->zdb, self::notNull($member->id), 'Y3t-An0ther-P@ss'));
        $this->assertNotSame($after['password'], $this->getStored($member)['password']);
    }

    /**
     * Telemetry is never sent on its own from a demonstration
     */
    public function testTelemetryIsNotSentOnItsOwn(): void
    {
        $telemetry = new Telemetry($this->zdb, $this->preferences, $this->plugins);
        $this->assertTrue($telemetry->isEnabled());

        //never sent
        $this->assertFalse($telemetry->isDue());

        //as if it had been sent before the instance became a demonstration
        $update = $this->zdb->update(\Galette\Core\Preferences::TABLE);
        $update
            ->set(['val_pref' => (new \Safe\DateTime('-8 days'))->format('Y-m-d H:i:s')])
            ->where(['nom_pref' => 'pref_telemetry_date']);
        $this->zdb->execute($update);
        $this->preferences->load();
        $this->assertTrue($telemetry->isSent());
        $this->assertFalse($telemetry->isDue());
    }
}
