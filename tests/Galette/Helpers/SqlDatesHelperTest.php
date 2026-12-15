<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Helpers;

use Galette\Helpers\SqlDatesHelper;
use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * SQL dates helper tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class SqlDatesHelperTest extends GaletteTestCase
{
    /**
     * Periods, and the conditions they give
     *
     * @return array<string, array{?string, ?string, bool, string}>
     */
    public static function rangesProvider(): array
    {
        return [
            'no period' => [null, null, false, ''],
            'empty ends' => ['', '', true, ''],
            'start only' => ['2025-03-10', null, false, ' WHERE "d" >= \'2025-03-10\''],
            'end only' => [null, '2025-03-11', false, ' WHERE "d" <= \'2025-03-11\''],
            'both ends' => [
                '2025-03-10',
                '2025-03-11',
                false,
                ' WHERE "d" >= \'2025-03-10\' AND "d" <= \'2025-03-11\''
            ],
            'datetime column' => [
                '2025-03-10',
                '2025-03-11',
                true,
                ' WHERE "d" >= \'2025-03-10 00:00:00\' AND "d" <= \'2025-03-11 23:59:59\''
            ],
            'times are dropped' => [
                '2025-03-10 12:00:00',
                '2025-03-11 08:00:00',
                true,
                ' WHERE "d" >= \'2025-03-10 00:00:00\' AND "d" <= \'2025-03-11 23:59:59\''
            ],
        ];
    }

    /**
     * Test period conditions
     *
     * @param ?string $start    First day
     * @param ?string $end      Last day
     * @param bool    $datetime Datetime column
     * @param string  $expected Expected WHERE clause
     */
    #[DataProvider('rangesProvider')]
    public function testAddDateRange(?string $start, ?string $end, bool $datetime, string $expected): void
    {
        $select = $this->zdb->select('dummy', 't');
        SqlDatesHelper::addDateRange(
            select: $select,
            field: 'd',
            start: $start,
            end: $end,
            datetime: $datetime
        );

        $sql = str_replace('`', '"', $this->zdb->sql->buildSqlString($select));
        $this->assertSame(
            'SELECT "t".* FROM "' . PREFIX_DB . 'dummy" AS "t"' . $expected,
            $sql
        );
    }

    /**
     * Test an invalid date is not silently ignored
     */
    public function testInvalidDate(): void
    {
        $this->expectException(\Throwable::class);
        SqlDatesHelper::addDateRange(
            select: $this->zdb->select('dummy', 't'),
            field: 'd',
            start: 'not a date',
            end: null
        );
    }
}
