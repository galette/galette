<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Filters;

use Galette\Tests\GaletteTestCase;
use Safe\DateTime;

/**
 * Transaction filters tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class TransactionsList extends GaletteTestCase
{
    /**
     * Test filter defaults values
     *
     * @param \Galette\Filters\TransactionsList $filters Filters instance
     */
    protected function testDefaults(\Galette\Filters\TransactionsList $filters): void
    {
        $this->assertSame(\Galette\Filters\TransactionsList::ORDERBY_DATE, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::DESC->value, $filters->getDirection());
        $this->assertFalse($filters->filtre_cotis_children);
        $this->assertNull($filters->start_date_filter);
        $this->assertNull($filters->end_date_filter);
        $this->assertNull($filters->filtre_cotis_adh);
    }

    /**
     * Test creation
     */
    public function testCreate(): void
    {
        $filters = new \Galette\Filters\TransactionsList($this->preferences);

        $this->testDefaults($filters);

        //change order field
        $filters->orderby = \Galette\Filters\TransactionsList::ORDERBY_AMOUNT;
        $this->assertSame(\Galette\Filters\TransactionsList::ORDERBY_AMOUNT, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::DESC->value, $filters->getDirection());

        //same order field again: direction inverted
        $filters->orderby = \Galette\Filters\TransactionsList::ORDERBY_AMOUNT;
        $this->assertSame(\Galette\Filters\TransactionsList::ORDERBY_AMOUNT, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::ASC->value, $filters->getDirection());

        //not existing order, same kept
        $filters->setDirection('abcde');
        $this->assertSame(\Galette\Filters\TransactionsList::ORDERBY_AMOUNT, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::ASC->value, $filters->getDirection());
        $this->expectLogEntry(
            \Analog\Analog::INFO,
            sprintf(
                '[Galette\Filters\TransactionsList|Pagination] Invalid direction | "abcde" is not a valid backing value for enum %1$s',
                \Galette\Enums\SQLOrder::class
            )
        );

        //change direction only
        $filters->setDirection(\Galette\Enums\SQLOrder::DESC);
        $this->assertSame(\Galette\Filters\TransactionsList::ORDERBY_AMOUNT, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::DESC->value, $filters->getDirection());

        //change direction only - deprecated way
        $filters->ordered = \Galette\Enums\SQLOrder::DESC;
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            '[Galette\Filters\TransactionsList|Pagination] ordered is deprecated, use setDirection() instead'
        );
        $this->assertSame(\Galette\Filters\TransactionsList::ORDERBY_AMOUNT, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::DESC->value, $filters->ordered); // @phpstan-ignore argument.unresolvableType (deprecated ordered reads back the direction value)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            '[Galette\Filters\TransactionsList|Pagination] ordered is deprecated, use getDirection() instead'
        );

        //set filter on children
        $filters->filtre_cotis_children = 18;
        $this->assertSame(18, $filters->filtre_cotis_children);

        //reinit and test defaults are back
        $filters->reinit();
        $this->testDefaults($filters);
    }

    /**
     * Test localized date in filter
     */
    public function testLocalizedDates(): void
    {
        $filters = new \Galette\Filters\TransactionsList($this->preferences);
        $this->testDefaults($filters);

        $i18n = new \Galette\Core\I18n(
            \Galette\Core\I18n::DEFAULT_LANG
        );
        $langs = $i18n->getList();
        $filter_date = new DateTime('2000-01-01'); //day of the bug :D

        foreach ($langs as $lang) {
            $i18n->changeLanguage($lang->getID());
            $this->assertSame($i18n->getID(), $lang->getID());
            try {
                $filters->start_date_filter = $filter_date->format(__('Y-m-d'));
                $filters->start_date_filter = $filter_date->format(__('Y-m'));
                $filters->start_date_filter = $filter_date->format(__('Y'));
            } catch (\Throwable $e) {
                $this->fail(
                    sprintf(
                        'Failed to set start date filter with lang %s: %s',
                        $lang->getID(),
                        $e->getMessage()
                    )
                );
            }
        }
    }
}
