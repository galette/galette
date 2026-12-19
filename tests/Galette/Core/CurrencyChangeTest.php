<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\CurrencyChange;
use Galette\Core\History;
use Galette\Core\Preferences;
use Galette\Tests\GaletteRoutingTestCase;

/**
 * Change of the currency of the instance
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CurrencyChangeTest extends GaletteRoutingTestCase
{
    protected int $seed = 20261219101500;

    /** Error displayed when the change is not confirmed */
    private const string ERROR = 'Please confirm the currency change';

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        unset($this->session->{\Galette\Core\FirstLaunch::SESSION_STEPS});
        unset($this->session->form_values_preferences);
        parent::tearDown();
        //database changes are rolled back, the values held must follow
        $this->preferences->load();
    }

    /**
     * Store a currency, without going through any page
     *
     * @param string $code Currency code
     */
    private function setCurrency(string $code): void
    {
        $this->assertTrue($this->preferences->setValue('pref_currency', $code, $this->login));
    }

    /**
     * Currency stored in database
     */
    private function getStored(): string
    {
        return (new Preferences($this->zdb))->pref_currency;
    }

    /**
     * Count currency changes in the history
     *
     * @param string $change Expected change
     */
    private function countLogs(string $change): int
    {
        return (int)$this->zdb->qb()
            ->select('COUNT(*)')
            ->from(PREFIX_DB . History::TABLE)
            ->where('text_log = :change')
            ->setParameter('change', $change)
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * A change has to be confirmed once there are amounts, and a currency
     */
    public function testCheck(): void
    {
        $this->logSuperAdmin();
        $change = $this->container->get(CurrencyChange::class);

        //no amount yet
        $this->setCurrency('EUR');
        $this->assertFalse($change->isGuarded());
        $this->assertSame([], $change->check('CHF', confirmed: false));

        $this->getMemberOne();
        $this->createContribution();
        $this->assertTrue($change->isGuarded());
        $this->assertSame([self::ERROR], $change->check('CHF', confirmed: false));
        $this->assertSame([self::ERROR], $change->check('', confirmed: false));
        //the preferences strip markup, then accept the code
        $this->assertSame([self::ERROR], $change->check('<b>CHF</b>', confirmed: false));
        $this->assertSame([], $change->check('CHF', confirmed: true));
        $this->assertSame([], $change->check('EUR', confirmed: false));
        //refused by the preferences
        $this->assertSame([], $change->check('NOPE', confirmed: false));

        //nothing to confirm when none was set
        $this->setCurrency('');
        $this->assertFalse($change->isGuarded());
        $this->assertSame([], $change->check('CHF', confirmed: false));
    }

    /**
     * The history follows what is stored, whatever the preferences hold
     */
    public function testLog(): void
    {
        $this->logSuperAdmin();
        $change = $this->container->get(CurrencyChange::class);
        $this->setCurrency('EUR');

        $this->preferences->pref_currency = 'CHF';
        $change->log('EUR');
        $this->assertSame(0, $this->countLogs('EUR > CHF'));

        $this->preferences->load();
        $this->setCurrency('CHF');
        $this->preferences->pref_currency = 'EUR';
        $change->log('EUR');
        $this->assertSame(1, $this->countLogs('EUR > CHF'));
    }

    /**
     * Change the currency from the settings
     */
    public function testPreferences(): void
    {
        $this->logSuperAdmin();
        $this->setCurrency('EUR');
        $this->getMemberOne();
        $this->createContribution();

        $posted = ['valid' => 1, 'pref_currency' => 'CHF'];
        foreach ($this->preferences->getDefaults() as $key => $value) {
            if (!\Galette\Core\PreferencesSchema::isSensitive($key)) {
                $posted += [$key => $value];
            }
        }

        $body = (string)$this->app->handle($this->createRequest('preferences'))->getBody();
        $this->assertStringContainsString('<option value="EUR" selected="selected">Euro (EUR)</option>', $body);
        $this->assertStringContainsString('name="pref_currency_confirm"', $body);

        $request = $this->createRequest('store-preferences', method: 'POST');
        $this->app->handle($request->withParsedBody($posted));
        $this->expectFlashData(['error_detected' => [self::ERROR]]);
        $this->assertSame('EUR', $this->getStored());
        $this->assertSame(0, $this->countLogs('EUR > CHF'));

        //each request has its own preferences
        $this->preferences->load();
        $this->app->handle($request->withParsedBody($posted + [CurrencyChange::CONFIRM_FIELD => '1']));
        $this->expectFlashData(['success_detected' => ['Preferences has been saved.']]);
        $this->assertSame('CHF', $this->getStored());
        $this->assertSame(1, $this->countLogs('EUR > CHF'));
    }

    /**
     * Change the currency from the first launch assistant
     */
    public function testFirstLaunch(): void
    {
        $this->logSuperAdmin();
        $this->setCurrency('EUR');

        $request = $this->createRequest('firstLaunch', ['step' => 'membership']);
        $body = (string)$this->app->handle($request)->getBody();
        $this->assertStringContainsString('name="pref_currency"', $body);
        $this->assertStringNotContainsString('name="pref_currency_confirm"', $body);

        $this->getMemberOne();
        $this->createContribution();
        $body = (string)$this->app->handle($request)->getBody();
        $this->assertStringContainsString('name="pref_currency_confirm"', $body);

        $request = $this->createRequest('doFirstLaunch', ['step' => 'membership'], 'POST');
        $posted = ['action' => 'save', 'pref_currency' => 'CHF'];
        $this->app->handle($request->withParsedBody($posted));
        $this->expectFlashData(['error_detected' => [self::ERROR]]);
        $this->assertSame('EUR', $this->getStored());

        $this->app->handle($request->withParsedBody($posted + [CurrencyChange::CONFIRM_FIELD => '1']));
        $this->assertSame('CHF', $this->getStored());
        $this->assertSame(1, $this->countLogs('EUR > CHF'));
    }

    /**
     * Change the currency from the advanced configuration
     */
    public function testAdvancedConfig(): void
    {
        $this->logSuperAdmin();
        $password = 'aV3ry-S3cret!';
        $this->assertTrue($this->preferences->setValue('pref_admin_pass', $password, $this->login));
        $this->app->handle(
            $this->createRequest('confirmAdvancedConfig', method: 'POST')->withParsedBody(['password' => $password])
        );
        $this->setCurrency('EUR');
        $this->getMemberOne();
        $this->createContribution();

        $body = (string)$this->app->handle($this->createRequest('advancedConfig'))->getBody();
        $this->assertStringContainsString('<select id="value_pref_currency"', $body);
        $this->assertStringContainsString('name="pref_currency_confirm"', $body);

        $request = $this->createRequest('saveAdvancedConfig', method: 'POST');
        $posted = ['name' => 'pref_currency', 'value' => 'CHF'];
        $this->app->handle($request->withParsedBody($posted));
        $this->expectFlashData(['error_detected' => [self::ERROR]]);
        $this->assertSame('EUR', $this->getStored());

        $this->app->handle($request->withParsedBody($posted + [CurrencyChange::CONFIRM_FIELD => '1']));
        $this->expectFlashData(['success_detected' => ["Preference 'pref_currency' has been stored."]]);
        $this->assertSame('CHF', $this->getStored());

        $reset = $this->createRequest('resetAdvancedConfig', method: 'POST');
        $this->app->handle($reset->withParsedBody(['name' => 'pref_currency']));
        $this->expectFlashData(['error_detected' => [self::ERROR]]);
        $this->assertSame('CHF', $this->getStored());
        $this->assertSame(1, $this->countLogs('EUR > CHF'));
    }
}
