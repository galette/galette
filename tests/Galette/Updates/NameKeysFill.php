<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Updates;

use Galette\Entity\Adherent;
use Galette\Tests\GaletteTestCase;
use Galette\Updater\AbstractUpdater;
use Laminas\Db\Sql\Expression;

/**
 * Members name keys, computed for existing members (2.00 upgrade script)
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class NameKeysFill extends GaletteTestCase
{
    protected int $seed = 20261213;

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->cleanMembers();
        parent::tearDown();
    }

    /**
     * Get 2.00 upgrade script
     */
    private function getUpdater(): AbstractUpdater
    {
        include_once GALETTE_BASE_PATH . 'install/scripts/upgrade-to-2.00.php';
        $updater = new \Galette\Updates\UpgradeTo200();
        $zdb = new \ReflectionProperty($updater, 'zdb');
        $zdb->setValue($updater, $this->zdb);
        return $updater;
    }

    /**
     * Members stored before 2.0.0 get their key
     */
    public function testFill(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $nameless = $this->createMember([
            'nom_adh' => '',
            'prenom_adh' => '',
            'login_adh' => 'nameless' . $this->seed,
            'fingerprint' => 'FAKER' . $this->seed
        ]);

        //as versions before 2.0.0 stored them
        $update = $this->zdb->update(Adherent::TABLE);
        $update->set([Adherent::NAME_KEY => new Expression('NULL')])
            ->where(['fingerprint' => 'FAKER' . $this->seed]);
        $this->zdb->execute($update);
        //and one already keyed by an interrupted upgrade
        $update = $this->zdb->update(Adherent::TABLE);
        $update->set([Adherent::NAME_KEY => 'kept|key'])->where([Adherent::PK => $member_two->id]);
        $this->zdb->execute($update);

        $updater = $this->getUpdater();
        $fill = new \ReflectionMethod($updater, 'fillNameKeys');
        $fill->invoke($updater);
        //running it again changes nothing
        $fill->invoke($updater);

        $select = $this->zdb->select(Adherent::TABLE);
        $select->columns([Adherent::PK, Adherent::NAME_KEY])
            ->where(['fingerprint' => 'FAKER' . $this->seed])
            ->order(Adherent::PK);
        $keys = [];
        foreach ($this->zdb->execute($select) as $row) {
            $keys[(int)$row->id_adh] = $row->{Adherent::NAME_KEY};
        }
        $this->assertSame(
            [
                (int)$member_one->id => 'durand|rene',
                (int)$member_two->id => 'kept|key',
                (int)$nameless->id => null
            ],
            $keys
        );
    }
}
