<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Twig;

use Galette\Tests\GaletteRoutingTestCase;
use Galette\Twig\CurrencyExtension;

/**
 * Twig amount filter tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CurrencyExtensionTest extends GaletteRoutingTestCase
{
    protected int $seed = 20261219143000;

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        parent::tearDown();
        //database changes are rolled back, the values held must follow
        $this->preferences->load();
    }

    /**
     * Amounts may be numbers or strings, or missing
     */
    public function testFilter(): void
    {
        $this->preferences->pref_currency = 'EUR';
        $extension = $this->container->get(CurrencyExtension::class);

        $this->assertSame('€12.50', $extension->formatAmount(12.5, 'en_US'));
        $this->assertSame('€12.50', $extension->formatAmount('12.50', 'en_US'));
        $this->assertSame('€0.00', $extension->formatAmount(0, 'en_US'));
        $this->assertSame('', $extension->formatAmount(null));
        $this->assertSame('', $extension->formatAmount(''));
        $this->assertSame('twelve', $extension->formatAmount('twelve'));
    }

    /**
     * Pages display amounts with the currency, fields keep the raw number
     */
    public function testPages(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->createContribution();
        $this->assertTrue($this->preferences->setValue('pref_currency', 'EUR', $this->login));

        $list = $this->createRequest('contributions', ['type' => 'contributions']);
        $body = (string)$this->app->handle($list)->getBody();
        $this->assertStringContainsString('data-col-label="Amount">€92.00</td>', $body);
        $this->assertStringContainsString('Found contributions total €92.00', $body);

        $form = $this->createRequest('editContribution', ['type' => 'fee', 'id' => (string)$this->contrib->id]);
        $body = (string)$this->app->handle($form)->getBody();
        $this->assertMatchesRegularExpression('/name="montant_cotis"[^>]+value="92"[^>]+aria-describedby="montant_cotis-currency"/', $body);
        $this->assertStringContainsString('id="montant_cotis-currency">€</div>', $body);

        $body = (string)$this->app->handle($this->createRequest('charts'))->getBody();
        $this->assertStringContainsString("currency: 'EUR'", $body);

        //no symbol when it is not set
        $this->assertTrue($this->preferences->setValue('pref_currency', '', $this->login));
        $body = (string)$this->app->handle($list)->getBody();
        $this->assertStringContainsString('data-col-label="Amount">92.00</td>', $body);
        $this->assertStringNotContainsString('montant_cotis-currency', (string)$this->app->handle($form)->getBody());

        $body = (string)$this->app->handle($this->createRequest('charts'))->getBody();
        $this->assertStringNotContainsString("style: 'currency'", $body);
    }
}
