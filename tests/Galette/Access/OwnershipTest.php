<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Access\test\units;

use Galette\Access\Ownership;
use Galette\Core\Login;
use Galette\Entity\Adherent;
use Galette\Tests\GaletteTestCase;

/**
 * Ownership tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class OwnershipTest extends GaletteTestCase
{
    protected int $seed = 20261228;
    private Adherent $member_one;
    private Adherent $member_two;
    private Adherent $child;
    private Ownership $ownership;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->member_one = $this->getMemberOne();
        $this->member_two = $this->getMemberTwo();
        $this->child = $this->createMember([
            'nom_adh' => 'Doe',
            'prenom_adh' => 'Johny',
            'parent_id' => $this->member_one->id,
            'attach' => true,
            'login_adh' => 'child.johny.doe',
            'fingerprint' => 'FAKER' . $this->seed
        ]);

        $this->ownership = new Ownership($this->zdb);
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->cleanMembers();
        parent::tearDown();
    }

    /**
     * Get the login of a member
     *
     * @param Adherent $member Member
     */
    private function loginOf(Adherent $member): Login
    {
        $login = new Login($this->zdb, $this->i18n);
        $login->setId(self::notNull($member->id));
        return $login;
    }

    /**
     * Members of the tests a query restricted to what login owns returns
     *
     * @param Login $login Login
     *
     * @return array<int>
     */
    private function getRestricted(Login $login): array
    {
        $select = $this->zdb->select(Adherent::TABLE, 'a');
        $select->columns([Adherent::PK])->where(['a.fingerprint' => 'FAKER' . $this->seed]);
        $select->where($this->ownership->predicate($login, 'a.' . Adherent::PK));

        $ids = [];
        foreach ($this->zdb->execute($select) as $row) {
            $ids[] = (int)$row->{Adherent::PK};
        }
        sort($ids);
        return $ids;
    }

    /**
     * Sorted members identifiers
     *
     * @param Adherent ...$members Members
     *
     * @return array<int>
     */
    private function ids(Adherent ...$members): array
    {
        $ids = array_map(fn(Adherent $member): int => (int)$member->id, $members);
        sort($ids);
        return $ids;
    }

    /**
     * Test owns
     */
    public function testOwns(): void
    {
        $parent = $this->loginOf($this->member_one);
        $this->assertTrue($this->ownership->owns($parent, (int)$this->member_one->id));
        $this->assertTrue($this->ownership->owns($parent, (int)$this->child->id));
        $this->assertFalse($this->ownership->owns($parent, (int)$this->member_two->id));
        $this->assertFalse($this->ownership->owns($parent, 0));

        //a child owns nothing but themselves
        $child = $this->loginOf($this->child);
        $this->assertTrue($this->ownership->owns($child, (int)$this->child->id));
        $this->assertFalse($this->ownership->owns($child, (int)$this->member_one->id));

        $other = $this->loginOf($this->member_two);
        $this->assertTrue($this->ownership->owns($other, (int)$this->member_two->id));
        $this->assertFalse($this->ownership->owns($other, (int)$this->child->id));

        //nobody
        $anonymous = new Login($this->zdb, $this->i18n);
        $this->assertFalse($this->ownership->owns($anonymous, (int)$this->child->id));
        $this->assertFalse($this->ownership->owns($anonymous, 0));
    }

    /**
     * Test ownsMember
     */
    public function testOwnsMember(): void
    {
        $parent = $this->loginOf($this->member_one);
        $this->assertTrue($this->ownership->ownsMember($parent, $this->member_one));
        $this->assertTrue($this->ownership->ownsMember($parent, $this->child));
        $this->assertFalse($this->ownership->ownsMember($parent, $this->member_two));

        $this->assertTrue($this->member_one->isOwnedBy($parent));
        $this->assertTrue($this->child->isOwnedBy($parent));
        $this->assertFalse($this->member_two->isOwnedBy($parent));

        $child = $this->loginOf($this->child);
        $this->assertTrue($this->ownership->ownsMember($child, $this->child));
        $this->assertFalse($this->ownership->ownsMember($child, $this->member_one));

        $other = $this->loginOf($this->member_two);
        $this->assertFalse($this->ownership->ownsMember($other, $this->child));

        //a member that is not stored yet: owned once attached, in memory only
        $new = $this->container->make(Adherent::class);
        $this->assertFalse($this->ownership->ownsMember($parent, $new));
        $new->setParent((int)$this->member_one->id);
        $this->assertTrue($this->ownership->ownsMember($parent, $new));
        $this->assertFalse($this->ownership->ownsMember($other, $new));

        //nobody
        $anonymous = new Login($this->zdb, $this->i18n);
        $this->assertFalse($this->ownership->ownsMember($anonymous, $this->child));
        $this->assertFalse($this->ownership->ownsMember($anonymous, $this->container->make(Adherent::class)));
    }

    /**
     * Test ownedIds and childrenIds
     */
    public function testOwnedIds(): void
    {
        $owned = $this->ownership->ownedIds($this->loginOf($this->member_one));
        sort($owned);
        $this->assertSame($this->ids($this->member_one, $this->child), $owned);

        $this->assertSame(
            [(int)$this->member_two->id],
            $this->ownership->ownedIds($this->loginOf($this->member_two))
        );
        $this->assertSame([(int)$this->child->id], $this->ownership->ownedIds($this->loginOf($this->child)));
        $this->assertSame([], $this->ownership->ownedIds(new Login($this->zdb, $this->i18n)));

        $this->assertSame([(int)$this->child->id], $this->ownership->childrenIds((int)$this->member_one->id));
        $this->assertSame([], $this->ownership->childrenIds((int)$this->member_two->id));
        $this->assertSame([], $this->ownership->childrenIds((int)$this->child->id));
    }

    /**
     * Test predicate
     */
    public function testPredicate(): void
    {
        $this->assertSame(
            $this->ids($this->member_one, $this->child),
            $this->getRestricted($this->loginOf($this->member_one))
        );
        $this->assertSame($this->ids($this->member_two), $this->getRestricted($this->loginOf($this->member_two)));
        $this->assertSame($this->ids($this->child), $this->getRestricted($this->loginOf($this->child)));
        $this->assertSame([], $this->getRestricted(new Login($this->zdb, $this->i18n)));
    }
}
