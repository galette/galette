<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Access\test\units;

use Galette\Access\MembersScope;
use Galette\Entity\Adherent;
use Galette\Entity\Group;
use Galette\Tests\GaletteTestCase;

/**
 * Members scope tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MembersScopeTest extends GaletteTestCase
{
    protected int $seed = 20261216;
    private Adherent $member_one;
    private Adherent $member_two;
    private Adherent $child;
    private int $group_id;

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

        $group = $this->container->make(Group::class);
        $group->setName('Scope group');
        $this->assertTrue($group->store());
        $this->assertTrue($group->setMembers([$this->member_two]));
        $this->group_id = self::notNull($group->getId());

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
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
     * Members of the tests a restricted list returns
     *
     * @param ?array<int> $groups Groups permission is granted on, null for all
     * @param ?int        $parent Member whose children are listed as well
     *
     * @return array<int>
     */
    private function getRestricted(?array $groups, ?int $parent = null): array
    {
        $select = $this->zdb->select(Adherent::TABLE, 'a');
        $select->columns([Adherent::PK])->where(['a.fingerprint' => 'FAKER' . $this->seed]);
        (new MembersScope($this->zdb, $this->login, $groups))->restrict($select, 'a.' . Adherent::PK, $parent);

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
     * Test restrict
     */
    public function testRestrict(): void
    {
        //permission granted on every member
        $this->assertSame($this->ids($this->member_one, $this->member_two, $this->child), $this->getRestricted(groups: null));
        $this->assertSame($this->ids($this->child), $this->getRestricted(groups: null, parent: $this->member_one->id));

        //permission granted on current user only
        $this->assertSame($this->ids($this->member_one), $this->getRestricted([]));
        $this->assertSame($this->ids($this->member_one, $this->child), $this->getRestricted([], $this->member_one->id));

        //permission granted on a group
        $this->assertSame($this->ids($this->member_one, $this->member_two), $this->getRestricted([$this->group_id]));
        $this->assertSame(
            $this->ids($this->member_one, $this->member_two, $this->child),
            $this->getRestricted([$this->group_id], $this->member_one->id)
        );
    }

    /**
     * Test filteredMember
     */
    public function testFilteredMember(): void
    {
        $scope = new MembersScope($this->zdb, $this->login, []);
        $this->assertSame($this->member_one->id, $scope->filteredMember((int)$this->member_one->id, 'tests'));
        $this->assertSame($this->child->id, $scope->filteredMember((int)$this->child->id, 'tests'));

        //not allowed: current user instead
        $this->assertSame($this->login->id, $scope->filteredMember((int)$this->member_two->id, 'tests'));
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Trying to display tests for member #' . $this->member_two->id . ' without appropriate ACLs'
        );

        $scope = new MembersScope($this->zdb, $this->login, [$this->group_id]);
        $this->assertSame($this->member_two->id, $scope->filteredMember((int)$this->member_two->id, 'tests'));

        $scope = new MembersScope($this->zdb, $this->login, groups: null);
        $this->assertSame($this->member_two->id, $scope->filteredMember((int)$this->member_two->id, 'tests'));
    }

    /**
     * A child its parent can only see is left out when the permission lets change something
     */
    public function testReadOnlyParent(): void
    {
        $child = (int)$this->child->id;
        $one = (int)$this->member_one->id;
        $get_restricted = function (bool $write) use ($one): array {
            $select = $this->zdb->select(Adherent::TABLE, 'a');
            $select->columns([Adherent::PK])->where(['a.fingerprint' => 'FAKER' . $this->seed]);
            (new MembersScope(zdb: $this->zdb, login: $this->login, groups: [], write: $write))->restrict($select, 'a.' . Adherent::PK, $one);
            $ids = [];
            foreach ($this->zdb->execute($select) as $row) {
                $ids[] = (int)$row->{Adherent::PK};
            }
            sort($ids);
            return $ids;
        };

        //parents can change their child unless told otherwise
        $this->assertTrue((new MembersScope(zdb: $this->zdb, login: $this->login, groups: [], write: true))->allows($child));
        $this->assertSame($this->ids($this->member_one, $this->child), $get_restricted(true));

        $update = $this->zdb->update(Adherent::PARENTS_TABLE);
        $update->set(['can_edit' => false])->where([Adherent::PK => $child, 'id_parent' => $one]);
        $this->zdb->execute($update);

        $this->assertTrue((new MembersScope($this->zdb, $this->login, []))->allows($child));
        $this->assertSame($this->ids($this->member_one, $this->child), $get_restricted(false));
        $scope = new MembersScope(zdb: $this->zdb, login: $this->login, groups: [], write: true);
        $this->assertFalse($scope->allows($child));
        $this->assertTrue($scope->allows($one));
        $this->assertSame($this->ids($this->member_one), $get_restricted(true));
        $this->assertSame($one, $scope->filteredMember($child, 'tests'));
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Trying to display tests for member #' . $child . ' without appropriate ACLs'
        );
    }
}
