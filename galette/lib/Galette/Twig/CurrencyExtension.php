<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Twig;

use Galette\Util\Currency;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Twig extension to write amounts with the currency of the instance
 *
 * Only for what is read: form fields and scripts need the raw number.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CurrencyExtension extends AbstractExtension
{
    /**
     * Constructor
     *
     * @param Currency $currency Currency of the instance
     */
    public function __construct(private readonly Currency $currency)
    {
    }

    /**
     * Get filters
     *
     * @return TwigFilter[]
     */
    public function getFilters(): array
    {
        return [
            new TwigFilter('amount', $this->formatAmount(...)),
        ];
    }

    /**
     * Get functions
     *
     * @return TwigFunction[]
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('currency_symbol', $this->currency->getSymbol(...)),
        ];
    }

    /**
     * Write an amount with the currency
     *
     * @param float|int|string|null $amount Amount; nothing is written when there is none
     * @param ?string               $lang   Language identifier; defaults to the one of the user
     */
    public function formatAmount(float|int|string|null $amount, ?string $lang = null): string
    {
        if (is_string($amount) && !is_numeric($amount)) {
            //nothing, or something that is not an amount: left as is
            return $amount;
        }

        return $this->currency->format($amount === null ? null : (float)$amount, $lang);
    }
}
