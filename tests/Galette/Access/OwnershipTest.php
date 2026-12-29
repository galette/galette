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
            'parents' => [$this->member_one->id],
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
        $new->setParents([(int)$this->member_one->id]);
        $this->assertTrue($this->ownership->ownsMember($parent, $new));
        $this->assertFalse($this->ownership->ownsMember($other, $new));

        //nobody
        $anonymous = new Login($this->zdb, $this->i18n);
        $this->assertFalse($this->ownership->ownsMember($anonymous, $this->child));
        $this->assertFalse($this->ownership->ownsMember($anonymous, $this->container->make(Adherent::class)));
    }

    /**
     * A parent who can only see their child owns it, but when it is about changing something
     */
    public function testReadOnlyParent(): void
    {
        $one = (int)$this->member_one->id;
        $two = (int)$this->member_two->id;
        $child = $this->createMember([
            'nom_adh' => 'Doe',
            'prenom_adh' => 'Jenny',
            'parents' => [$one, $two],
            'parents_rights' => [$two => '0'],
            'login_adh' => 'child.jenny.doe',
            'fingerprint' => 'FAKER' . $this->seed
        ]);
        $id = (int)$child->id;
        $this->assertSame([$one => true, $two => false], $child->getParentsRights());

        $editor = $this->loginOf($this->member_one);
        $reader = $this->loginOf($this->member_two);
        foreach ([false, true] as $write) {
            $this->assertTrue($this->ownership->owns($editor, $id, $write));
            $this->assertTrue($this->ownership->ownsMember($editor, $child, $write));
            $this->assertTrue($child->isOwnedBy($editor, $write));
            //one's own card is not concerned
            $this->assertTrue($this->ownership->owns($reader, $two, $write));
            $this->assertTrue($this->ownership->ownsMember($reader, $this->member_two, $write));
        }
        $this->assertTrue($this->ownership->owns($reader, $id));
        $this->assertFalse($this->ownership->owns($reader, $id, write: true));
        $this->assertTrue($this->ownership->ownsMember($reader, $child));
        $this->assertFalse($this->ownership->ownsMember($reader, $child, write: true));
        $this->assertTrue($child->isOwnedBy($reader));
        $this->assertFalse($child->isOwnedBy($reader, write: true));

        //lists are about seeing
        $this->assertSame([$two, $id], $this->ownership->ownedIds($reader));
        $this->assertSame([$id], $this->ownership->childrenIds($two));
        $this->assertSame([], $this->ownership->childrenIds($two, write: true));
        $this->assertSame($this->ids($this->child, $child), $this->ownership->childrenIds($one, write: true));
        $this->assertSame($this->ids($this->member_two, $child), $this->getRestricted($reader));

        //a member that is not stored yet
        $new = $this->container->make(Adherent::class);
        $new->setParents([$one, $two], readonly: [$two]);
        $this->assertSame([$one => true, $two => false], $new->getParentsRights());
        $this->assertTrue($this->ownership->ownsMember($reader, $new));
        $this->assertFalse($this->ownership->ownsMember($reader, $new, write: true));
        $this->assertTrue($this->ownership->ownsMember($editor, $new, write: true));

        //rights are changed along with the member, links are kept
        $this->logSuperAdmin();
        $stored = $this->container->make(Adherent::class, ['args' => $id]);
        $this->assertTrue($stored->check(['parents_rights' => [$one => '0', $two => '1']], [], []));
        $this->assertTrue($stored->store());
        $this->assertSame([$one => false, $two => true], $stored->getParentsRights());
        $this->assertSame(
            [$one => false, $two => true],
            $this->container->make(Adherent::class, ['args' => $id])->getParentsRights()
        );
        $this->assertFalse($this->ownership->owns($editor, $id, write: true));
        $this->assertTrue($this->ownership->owns($reader, $id, write: true));

        //rights that are not given are left as they are
        $this->assertTrue($stored->check(['parents' => [$one, $two]], [], []));
        $this->assertTrue($stored->store());
        $this->assertSame([$one => false, $two => true], $stored->getParentsRights());
        $this->login->logOut();

        //who does not manage members changes nothing
        $this->assertTrue($stored->check(['parents_rights' => [$one => '1', $two => '1']], [], []));
        $this->assertSame([$one => false, $two => true], $stored->getParentsRights());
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
