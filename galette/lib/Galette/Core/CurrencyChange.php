<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Entity\ScheduledPayment;
use Galette\Entity\Transaction;
use Galette\Util\Currency;
use Galette\Util\Html;

/**
 * Change of the currency of the instance
 *
 * Stored amounts are not converted: once there are some, going from a currency
 * to another one changes what they are worth. It has to be confirmed, and is
 * kept in the history.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CurrencyChange
{
    /** Field confirming the change */
    public const string CONFIRM_FIELD = 'pref_currency_confirm';

    /** Amounts stored without any currency: table => column */
    private const array AMOUNTS = [
        Contribution::TABLE       => 'montant_cotis',
        Transaction::TABLE        => 'trans_amount',
        ScheduledPayment::TABLE   => 'amount',
        ContributionsTypes::TABLE => 'amount',
    ];

    /**
     * Constructor
     *
     * @param Db          $zdb         Database
     * @param Preferences $preferences Preferences
     * @param History     $history     History
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Preferences $preferences,
        private readonly History $history
    ) {
    }

    /**
     * Would any other currency have to be confirmed?
     *
     * Setting the currency for the first time tells what amounts already are:
     * there is nothing to confirm.
     */
    public function isGuarded(): bool
    {
        return (string)$this->preferences->pref_currency !== '' && $this->hasAmounts();
    }

    /**
     * Check a change is confirmed, when it has to be
     *
     * An unknown currency is left to the validation of the preferences.
     *
     * @param mixed $value     Submitted currency
     * @param bool  $confirmed Has the change been confirmed?
     *
     * @return list<string> Errors
     */
    public function check(mixed $value, bool $confirmed): array
    {
        //same cleanup as in the preferences: judge the value that will be stored
        $code = is_string($value) ? trim(Html::strip($value)) : '';
        if (
            $confirmed
            || $code === (string)$this->preferences->pref_currency
            || ($code !== '' && !Currency::exists($code))
            || !$this->isGuarded()
        ) {
            return [];
        }

        Analog::log('Currency change refused, it has not been confirmed', Analog::INFO);
        return [
            _T("Please confirm the currency change")
        ];
    }

    /**
     * Keep a change in the history
     *
     * What is stored is what counts: saving preferences may fail before the
     * currency is written, or once it is.
     *
     * @param string $previous Currency before the preferences were stored
     */
    public function log(string $previous): void
    {
        $current = (string)$this->zdb->qb()
            ->select('val_pref')
            ->from(PREFIX_DB . Preferences::TABLE)
            ->where('nom_pref = :name')
            ->setParameter('name', 'pref_currency')
            ->executeQuery()
            ->fetchOne();
        if ($current === $previous) {
            return;
        }

        $this->history->add(
            _T("Currency changed"),
            ($previous === '' ? '-' : $previous) . ' > ' . ($current === '' ? '-' : $current)
        );
    }

    /**
     * Is there any amount stored?
     */
    private function hasAmounts(): bool
    {
        foreach (self::AMOUNTS as $table => $column) {
            $found = $this->zdb->qb()
                ->select('1')
                ->from(PREFIX_DB . $table)
                ->where($column . ' <> 0')
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchOne();
            if ($found !== false) {
                return true;
            }
        }

        return false;
    }
}
