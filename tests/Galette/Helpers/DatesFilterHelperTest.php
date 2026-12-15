<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Helpers;

use Galette\Core\Pagination;
use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Dates filter helper tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class DatesFilterHelperTest extends GaletteTestCase
{
    /**
     * Filters on a period, and the names of their ISO dates
     *
     * @return array<string, array{class-string<Pagination>, string, string}>
     */
    public static function filtersProvider(): array
    {
        return [
            'contributions' => [\Galette\Filters\ContributionsList::class, 'rstart_date_filter', 'rend_date_filter'],
            'transactions' => [\Galette\Filters\TransactionsList::class, 'rstart_date_filter', 'rend_date_filter'],
            'scheduled payments' => [\Galette\Filters\ScheduledPaymentsList::class, 'rstart_date_filter', 'rend_date_filter'],
            'documents' => [\Galette\Filters\DocumentsList::class, 'raw_start_date_filter', 'raw_end_date_filter'],
            'history' => [\Galette\Filters\HistoryList::class, 'raw_start_date_filter', 'raw_end_date_filter'],
            'mailings' => [\Galette\Filters\MailingsList::class, 'raw_start_date_filter', 'raw_end_date_filter'],
        ];
    }

    /**
     * Test the period is read localized, and in ISO format under the name templates use
     *
     * @param class-string<Pagination> $class Filter class
     * @param string                   $start Name of the ISO start date
     * @param string                   $end   Name of the ISO end date
     */
    #[DataProvider('filtersProvider')]
    public function testPeriod(string $class, string $start, string $end): void
    {
        $filters = new $class($this->preferences);

        $this->assertTrue(isset($filters->start_date_filter));
        $this->assertTrue(isset($filters->$start));
        $this->assertFalse(isset($filters->unknown_filter));
        $this->assertNull($filters->$start);

        $filters->__set('start_date_filter', '2024');
        $filters->__set('end_date_filter', '2025-02');
        $this->assertSame('2024-01-01', $filters->$start);
        $this->assertSame('2025-02-28', $filters->$end);
        $this->assertSame('2024-01-01', $filters->__get('start_date_filter'));

        //the other name is not known
        $other = $start === 'rstart_date_filter' ? 'raw_start_date_filter' : 'rstart_date_filter';
        $this->assertFalse(isset($filters->$other));
        $this->expectException(\RuntimeException::class);
        $filters->__get($other);
    }

    /**
     * Test fields stored as integers
     */
    public function testIntegers(): void
    {
        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        //values are posted as strings
        $filters->__set('date_field', '2');
        $filters->__set('filtre_cotis_adh', '3');
        $this->assertSame(2, $filters->date_field);
        $this->assertSame(3, $filters->filtre_cotis_adh);

        $filters = new \Galette\Filters\TransactionsList($this->preferences);
        $filters->__set('filtre_cotis_adh', '3');
        $this->assertSame(3, $filters->filtre_cotis_adh);

        $filters = new \Galette\Filters\ScheduledPaymentsList($this->preferences);
        $filters->__set('member_filter', '7');
        $this->assertSame(7, $filters->member_filter);

        $filters = new \Galette\Filters\DocumentsList($this->preferences);
        $filters->type_filter = 'statutes';
        $this->assertSame('statutes', $filters->type_filter);
    }
}
