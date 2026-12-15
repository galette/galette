<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Helpers;

use Galette\Core\Db;
use Galette\Helpers\ListTotalsHelper;
use Galette\Tests\GaletteTestCase;
use Laminas\Db\Sql\Select;

/**
 * List totals helper tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ListTotalsHelperTest extends GaletteTestCase
{
    protected int $seed = 20251215;

    /**
     * Test counts and sums follow the list query, whatever its columns, order and limits
     */
    public function testTotals(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->createContribution();
        $this->getMemberTwo();
        $this->createContrib(
            array_merge($this->getContribData(), ['id_adh' => $this->adh->id, 'montant_cotis' => 12.345])
        );

        $totals = new readonly class ($this->zdb) {
            use ListTotalsHelper;

            /**
             * Constructor
             *
             * @param Db $zdb Database instance
             */
            public function __construct(private Db $zdb)
            {
            }

            /**
             * Count rows
             *
             * @param Select $select      List query
             * @param bool   $reset_joins Drop joins
             */
            public function count(Select $select, bool $reset_joins = false): int
            {
                return $this->countRows(select: $select, pk: 'id_cotis', label: 'tests', reset_joins: $reset_joins);
            }

            /**
             * Sum amounts
             *
             * @param Select $select List query
             */
            public function sum(Select $select): float
            {
                return $this->sumColumn(select: $select, column: 'montant_cotis', label: 'tests');
            }
        };

        $select = $this->zdb->select(\Galette\Entity\Contribution::TABLE, 'c');
        $select->columns(['id_cotis', 'info_cotis'])
            ->order('date_enreg DESC');
        $expected_sum = 0.0;
        $expected_count = 0;
        foreach ($this->zdb->execute($select) as $row) {
            ++$expected_count;
        }
        foreach ($this->zdb->execute($this->zdb->select(\Galette\Entity\Contribution::TABLE)) as $row) {
            $expected_sum += (float)$row->montant_cotis;
        }
        $this->assertSame(2, $expected_count);

        $this->assertSame($expected_count, $totals->count($select));
        $this->assertSame(round($expected_sum, 2), $totals->sum($select));

        //a join that filters rows is kept, unless dropped on purpose
        $joined = clone $select;
        $joined->join(
            ['a' => PREFIX_DB . \Galette\Entity\Adherent::TABLE],
            new \Laminas\Db\Sql\Predicate\Expression('a.id_adh = c.id_adh AND a.id_adh = 0'),
            []
        );
        $this->assertSame(0, $totals->count($joined));
        $this->assertSame(0.0, $totals->sum($joined));
        $this->assertSame($expected_count, $totals->count($joined, reset_joins: true));
    }
}
