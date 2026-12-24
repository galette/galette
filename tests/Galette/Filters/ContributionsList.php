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
 * Contribution filters tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ContributionsList extends GaletteTestCase
{
    /**
     * Test filter defaults values
     *
     * @param \Galette\Filters\ContributionsList $filters Filters instance
     */
    protected function testDefaults(\Galette\Filters\ContributionsList $filters): void
    {
        $this->assertSame(\Galette\Filters\ContributionsList::ORDERBY_BEGIN_DATE, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::DESC->value, $filters->getDirection());
        $this->assertSame(\Galette\Filters\ContributionsList::DATE_BEGIN, $filters->date_field);
        $this->assertNull($filters->start_date_filter);
        $this->assertNull($filters->end_date_filter);
        $this->assertNull($filters->payment_type_filter);
        $this->assertFalse($filters->filtre_transactions);
        $this->assertNull($filters->filtre_cotis_adh);
        $this->assertFalse($filters->filtre_cotis_children);
        $this->assertFalse($filters->from_transaction);
        $this->assertNull($filters->max_amount);
        $this->assertEmpty($filters->selected);
    }

    /**
     * Test creation
     */
    public function testCreate(): void
    {
        $filters = new \Galette\Filters\ContributionsList($this->preferences);

        $this->testDefaults($filters);

        //change order field
        $filters->orderby = \Galette\Filters\ContributionsList::ORDERBY_AMOUNT;
        $this->assertSame(\Galette\Filters\ContributionsList::ORDERBY_AMOUNT, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::DESC->value, $filters->getDirection());

        //same order field again: direction inverted
        $filters->orderby = \Galette\Filters\ContributionsList::ORDERBY_AMOUNT;
        $this->assertSame(\Galette\Filters\ContributionsList::ORDERBY_AMOUNT, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::ASC->value, $filters->getDirection());

        //not existing order, same kept
        $filters->setDirection('abcde');
        $this->assertSame(\Galette\Filters\ContributionsList::ORDERBY_AMOUNT, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::ASC->value, $filters->getDirection());
        $this->expectLogEntry(
            \Analog\Analog::INFO,
            sprintf(
                '[Galette\Filters\ContributionsList|Pagination] Invalid direction | "abcde" is not a valid backing value for enum %1$s',
                \Galette\Enums\SQLOrder::class
            )
        );

        //change direction only
        $filters->setDirection(\Galette\Enums\SQLOrder::DESC);
        $this->assertSame(\Galette\Filters\ContributionsList::ORDERBY_AMOUNT, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::DESC->value, $filters->getDirection());

        //change direction only -- deprecated notation
        $filters->ordered = \Galette\Enums\SQLOrder::DESC;
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            '[Galette\Filters\ContributionsList|Pagination] ordered is deprecated, use setDirection() instead'
        );
        $this->assertSame(\Galette\Filters\ContributionsList::ORDERBY_AMOUNT, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::DESC->value, $filters->ordered); // @phpstan-ignore argument.unresolvableType (deprecated ordered reads back the direction value)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            '[Galette\Filters\ContributionsList|Pagination] ordered is deprecated, use getDirection() instead'
        );

        //set filter on children
        $filters->filtre_cotis_children = 5;
        $this->assertSame(5, $filters->filtre_cotis_children);

        $filters->date_field = \Galette\Filters\ContributionsList::DATE_END;
        $this->assertSame(\Galette\Filters\ContributionsList::DATE_END, $filters->date_field);

        $filters->payment_type_filter = 42;
        $this->assertSame(42, $filters->payment_type_filter);

        $filters->filtre_transactions = true;
        $this->assertTrue($filters->filtre_transactions);

        $filters->filtre_cotis_adh = 42;
        $this->assertSame(42, $filters->filtre_cotis_adh);

        $filters->from_transaction = 18;
        $this->assertSame(18, $filters->from_transaction);

        $filters->max_amount = 42.5;
        $this->assertSame(42.5, $filters->max_amount);

        $filters->selected = [1, 2, 3];
        $this->assertSame([1, 2, 3], $filters->selected);
        //a posted selection is reduced to positive integers; crafted array
        //elements and invalid values are dropped
        $filters->selected = ['2', 0, -1, ['(SELECT 1)' => 'literal'], 2, 3]; //@phpstan-ignore assign.propertyType
        $this->assertSame([2, 3], $filters->selected);

        //reinit and test defaults are back
        $filters->reinit();
        $this->testDefaults($filters);
    }

    /**
     * Test localized date in filter
     */
    public function testLocalizedDates(): void
    {
        $filters = new \Galette\Filters\ContributionsList($this->preferences);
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
