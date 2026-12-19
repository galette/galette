<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Util;

use Collator;
use Galette\Core\I18n;
use Galette\Core\Preferences;
use NumberFormatter;
use Symfony\Component\Intl\Currencies;

/**
 * Currency of the instance, and amounts written with it
 *
 * There is one currency for the whole instance, taken from the preferences; it
 * may not be set, amounts are then written without any symbol.
 *
 * Names, symbols and formats come from ICU, there is nothing to translate.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Currency
{
    /** Decimals amounts are stored with */
    private const int STORED_DIGITS = 2;

    /**
     * Constructor
     *
     * @param Preferences $preferences Preferences
     * @param I18n        $i18n        Language of the user
     */
    public function __construct(
        private readonly Preferences $preferences,
        private readonly I18n $i18n
    ) {
    }

    /**
     * Is that a currency Galette knows of?
     *
     * Currencies that are no longer in use are known as well: one may be stored.
     *
     * @param string $code ISO 4217 code
     */
    public static function exists(string $code): bool
    {
        return Currencies::exists($code);
    }

    /**
     * ISO 4217 code of the currency, null when it is not set
     */
    public function getCode(): ?string
    {
        $code = (string)$this->preferences->pref_currency;
        return $code !== '' && self::exists($code) ? $code : null;
    }

    /**
     * Write an amount with the currency, the way the language does
     *
     * An amount is never rounded to fit the currency: one stored with more
     * decimals than it has keeps them.
     *
     * @param ?float  $amount Amount, an empty string is returned when null
     * @param ?string $lang   Language identifier; defaults to the one of the user
     */
    public function format(?float $amount, ?string $lang = null): string
    {
        if ($amount === null) {
            return '';
        }

        $code = $this->getCode();
        $formatter = new NumberFormatter(
            $this->getLocale($lang),
            $code === null ? NumberFormatter::DECIMAL : NumberFormatter::CURRENCY
        );
        if ($code !== null) {
            $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $code);
        }

        $digits = $this->getFractionDigits();
        if ($digits < self::STORED_DIGITS && round($amount, $digits) !== round($amount, self::STORED_DIGITS)) {
            $digits = self::STORED_DIGITS;
        }
        //set last, the currency comes with its own
        $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, $digits);

        $formatted = $formatter->format($amount);
        return $formatted === false ? (string)$amount : $formatted;
    }

    /**
     * Symbol of the currency, null when it is not set
     *
     * The code stands for the symbol when the language has none.
     *
     * @param ?string $lang Language identifier; defaults to the one of the user
     */
    public function getSymbol(?string $lang = null): ?string
    {
        $code = $this->getCode();
        return $code === null ? null : Currencies::getSymbol($code, $this->getLocale($lang));
    }

    /**
     * Number of decimals amounts are usually written with
     *
     * This is how ICU writes amounts, not the minor unit of ISO 4217: ICU gives
     * none to HUF, IDR or MGA, ISO 4217 gives them 2. Never rely on it to send
     * an amount in minor units to a payment provider.
     */
    public function getFractionDigits(): int
    {
        $code = $this->getCode();
        return $code === null ? self::STORED_DIGITS : Currencies::getFractionDigits($code);
    }

    /**
     * Number of decimals an amount can be entered with: those of the currency,
     * within what is stored
     */
    public function getInputDigits(): int
    {
        return min(self::STORED_DIGITS, $this->getFractionDigits());
    }

    /**
     * Check an entered amount does not have more decimals than it can
     *
     * @param float  $amount Entered amount
     * @param ?float $known  Amounts accepted whatever their decimals are: the one
     *                       already stored, or what remains of another one. They
     *                       may come from another currency.
     *
     * @return ?string Error message, null when the amount is correct
     */
    public function checkDecimals(float $amount, ?float ...$known): ?string
    {
        $digits = $this->getInputDigits();
        foreach ([round($amount, $digits), ...$known] as $accepted) {
            //floats are not exact
            if ($accepted !== null && abs($amount - $accepted) < 0.00001) {
                return null;
            }
        }

        return $digits === 0
            ? _T('Amounts have no decimals in the currency of the association')
            : sprintf(
                //TRANS: parameter is a number of decimals
                _Tn('Amount cannot have more than %1$s decimal', 'Amount cannot have more than %1$s decimals', $digits),
                $digits
            );
    }

    /**
     * Currencies in use, along with the one that is set even if it no longer is
     *
     * @param ?string $lang Language identifier; defaults to the one of the user
     *
     * @return array<string, string> Names, by code
     */
    public function getList(?string $lang = null): array
    {
        $locale = $this->getLocale($lang);
        $current = $this->getCode();

        $list = array_filter(
            Currencies::getNames($locale),
            fn(string $code) => $code === $current || Currencies::isValidInAnyCountry($code),
            ARRAY_FILTER_USE_KEY
        );
        (new Collator($locale))->asort($list);

        return $list;
    }

    /**
     * Locale of a language
     *
     * @param ?string $lang Language identifier; defaults to the one of the user
     */
    private function getLocale(?string $lang): string
    {
        return $lang === null
            ? $this->i18n->getLongID(noutf: true)
            : str_replace('.utf8', '', $lang);
    }
}
