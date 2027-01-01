<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Updates;

use Galette\Entity\Adherent;
use Galette\Migrations\Version202612281020;
use Galette\Tests\GaletteTestCase;
use Galette\Tests\MigrationHelper;
use Laminas\Db\Sql\Expression;

/**
 * Members name keys, computed for existing members (2.0 migration)
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class NameKeysFill extends GaletteTestCase
{
    use MigrationHelper;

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

        $this->migrate(Version202612281020::class, 'addNameKeys');
        //running it again changes nothing
        $this->migrate(Version202612281020::class, 'addNameKeys');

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
