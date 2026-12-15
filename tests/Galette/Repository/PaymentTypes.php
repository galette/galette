<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Repository;

use Galette\Tests\GaletteTestCase;

/**
 * Payment types repository tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PaymentTypes extends GaletteTestCase
{
    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $types = new \Galette\Repository\PaymentTypes($this->zdb, $this->preferences, $this->login);
        $res = $types->installInit(check_first: false);
        $this->assertTrue($res);
    }

    /**
     * Test getList
     */
    public function testGetList(): void
    {
        $types = new \Galette\Repository\PaymentTypes($this->zdb, $this->preferences, $this->login);

        //non admin users will not see scheduled payment type
        $list = $types->getList();
        $this->assertCount(8, $list);

        $this->logSuperadmin();
        $list = $types->getList();
        $this->assertCount(9, $list);
        $this->login->logout();

        if ($this->zdb->isPostgres()) {
            $select = $this->zdb->select($this->zdb->getSequenceName(\Galette\Entity\PaymentType::TABLE, \Galette\Entity\PaymentType::PK));
            $select->columns(['last_value']);
            $result = $this->zdb->executeRow($select);
            $this->assertGreaterThanOrEqual(9, $result->last_value, 'Incorrect payments types sequence');
        }

        //reinstall payment types
        $types->installInit();

        $this->logSuperadmin();
        $list = $types->getList();
        $this->assertCount(9, $list);
        $this->login->logout();

        if ($this->zdb->isPostgres()) {
            $select = $this->zdb->select($this->zdb->getSequenceName(\Galette\Entity\PaymentType::TABLE, \Galette\Entity\PaymentType::PK));
            $select->columns(['last_value']);
            $result = $this->zdb->executeRow($select);
            $this->assertGreaterThanOrEqual(
                9,
                $result->last_value,
                'Incorrect payment types sequence ' . $result->last_value
            );
        }
    }

    /**
     * Test installInit keeps existing payment types when it checks first
     */
    public function testInstallInitKeepsExistingTypes(): void
    {
        global $i18n; // globals :(
        $i18n = $this->i18n;

        $type = new \Galette\Entity\PaymentType($this->zdb);
        $type->name = 'Custom payment type';
        $this->assertTrue($type->store());
        $custom_id = $type->id;

        //a missing default type
        $delete = $this->zdb->delete(\Galette\Entity\PaymentType::TABLE);
        $delete->where([\Galette\Entity\PaymentType::PK => \Galette\Entity\PaymentType::CHECK]);
        $this->zdb->execute($delete);

        $types = new \Galette\Repository\PaymentTypes($this->zdb, $this->preferences, $this->login);
        $this->assertTrue($types->installInit());

        $this->logSuperadmin();
        $list = $types->getList();
        $this->login->logout();
        $this->assertCount(10, $list);
        $this->assertArrayHasKey($custom_id, $list);
        $this->assertArrayHasKey(\Galette\Entity\PaymentType::CHECK, $list);

        //nothing to add: installInit does not change anything
        $this->assertTrue($types->installInit());
        $this->logSuperadmin();
        $this->assertCount(10, $types->getList());
        $this->login->logout();

        //without checking first, only default types are kept
        $this->assertTrue($types->installInit(check_first: false));
        $this->logSuperadmin();
        $list = $types->getList();
        $this->login->logout();
        $this->assertCount(9, $list);
        $this->assertArrayNotHasKey($custom_id, $list);
    }
}
