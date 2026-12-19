<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Util;

use Galette\Tests\GaletteTestCase;
use Galette\Util\Currency;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\preg_replace;

/**
 * Currency tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CurrencyTest extends GaletteTestCase
{
    /**
     * Get currency of the instance, once set
     *
     * @param string $code Currency code, empty for none
     */
    private function getCurrency(string $code): Currency
    {
        $this->preferences->pref_currency = $code;
        return new Currency($this->preferences, $this->i18n);
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        parent::tearDown();
        $this->preferences->load();
    }

    /**
     * Amounts, and how they are written; spaces are normalized, direction marks removed
     *
     * @return iterable<string, array{string, string, float, string}>
     */
    public static function amountsProvider(): iterable
    {
        yield 'euro in French' => ['EUR', 'fr_FR', 1234.5, '1 234,50 €'];
        yield 'euro in English' => ['EUR', 'en_US', 1234.5, '€1,234.50'];
        yield 'negative' => ['EUR', 'en_US', -12.5, '-€12.50'];
        yield 'euro in Arabic' => ['EUR', 'ar', 12.5, '12.50 €'];
        yield 'language with its encoding' => ['EUR', 'fr_FR.utf8', 12.5, '12,50 €'];
        yield 'no decimals' => ['XPF', 'fr_FR', 1200.0, '1 200 FCFP'];
        yield 'never rounded to fit the currency' => ['XPF', 'fr_FR', 12.5, '12,50 FCFP'];
        yield 'one cent is not lost' => ['XPF', 'en_US', 12.01, 'CFPF 12.01'];
        yield 'three decimals' => ['TND', 'fr_FR', 12.5, '12,500 TND'];
        yield 'third decimal is kept' => ['TND', 'fr_FR', 12.345, '12,345 TND'];
        yield 'forint' => ['HUF', 'en_US', 12.0, 'HUF 12'];
        yield 'not set, in French' => ['', 'fr_FR', 1234.5, '1 234,50'];
        yield 'not set, in English' => ['', 'en_US', 1234.5, '1,234.50'];
        yield 'zero' => ['EUR', 'en_US', 0.0, '€0.00'];
    }

    /**
     * Test amounts format
     *
     * @param string $code     Currency code
     * @param string $lang     Language
     * @param float  $amount   Amount
     * @param string $expected Expected text
     */
    #[DataProvider('amountsProvider')]
    public function testFormat(string $code, string $lang, float $amount, string $expected): void
    {
        $formatted = $this->getCurrency($code)->format($amount, $lang);
        $formatted = preg_replace('/[\x{200E}\x{200F}\x{061C}]/u', '', $formatted);
        $this->assertSame($expected, preg_replace('/[\x{00A0}\x{202F}]/u', ' ', $formatted));
    }

    /**
     * The language of the user is the default one, and there may be no amount
     */
    public function testFormatDefaults(): void
    {
        $currency = $this->getCurrency('EUR');
        $this->assertSame($currency->format(12.5, $this->i18n->getLongID()), $currency->format(12.5));
        $this->assertSame('', $currency->format(amount: null));
    }

    /**
     * Test code, symbol and decimals
     */
    public function testProperties(): void
    {
        $currency = $this->getCurrency('');
        $this->assertNull($currency->getCode());
        $this->assertNull($currency->getSymbol());
        $this->assertSame(2, $currency->getFractionDigits());

        $currency = $this->getCurrency('XPF');
        $this->assertSame('XPF', $currency->getCode());
        $this->assertSame('FCFP', $currency->getSymbol('fr_FR'));
        $this->assertSame(0, $currency->getFractionDigits());

        $this->assertSame(3, $this->getCurrency('TND')->getFractionDigits());
    }

    /**
     * Entered amounts, with the ones already known
     *
     * @return iterable<string, array{string, float, list<?float>, ?string}>
     */
    public static function enteredAmountsProvider(): iterable
    {
        $two = 'Amount cannot have more than 2 decimals';
        $none = 'Amounts have no decimals in the currency of the association';
        yield 'two decimals' => ['EUR', 12.34, [], null];
        yield 'third decimal' => ['EUR', 12.345, [], $two];
        yield 'not set' => ['', 12.34, [], null];
        yield 'third decimal, not set' => ['', 12.345, [], $two];
        yield 'third decimal is not stored' => ['TND', 12.345, [], $two];
        yield 'whole' => ['XPF', 12.0, [], null];
        yield 'no decimals' => ['XPF', 12.5, [], $none];
        yield 'already stored' => ['XPF', 12.5, [null, 12.5], null];
        yield 'another amount stored' => ['XPF', 12.5, [12.4, null], $none];
        yield 'result of a subtraction' => ['EUR', 0.3 - 0.1, [], null];
    }

    /**
     * Test decimals of entered amounts
     *
     * @param string       $code     Currency code
     * @param float        $amount   Entered amount
     * @param list<?float> $known    Amounts already known
     * @param ?string      $expected Expected error
     */
    #[DataProvider('enteredAmountsProvider')]
    public function testCheckDecimals(string $code, float $amount, array $known, ?string $expected): void
    {
        $this->assertSame($expected, $this->getCurrency($code)->checkDecimals($amount, ...$known));
    }

    /**
     * Test currencies list
     */
    public function testGetList(): void
    {
        $list = $this->getCurrency('EUR')->getList('fr_FR');
        $this->assertSame('euro', $list['EUR']);
        $this->assertSame('franc CFP', $list['XPF']);
        $this->assertArrayNotHasKey('FRF', $list);

        //a currency that is no longer in use stays in the list while it is set
        $list = $this->getCurrency('FRF')->getList('fr_FR');
        $this->assertArrayHasKey('FRF', $list);
        $this->assertArrayHasKey('EUR', $list);
    }
}
