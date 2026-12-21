<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Repository;

use Analog\Analog;
use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Groups repository tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Groups extends GaletteTestCase
{
    protected int $seed = 855224771456;

    /**
     * Groups provider
     *
     * @return array<int, array{parent_name: string, children: array<string, array<string|string[]>>}>
     */
    public static function groupsProvider(): array
    {
        return [
            [
                'parent_name' => 'Europe',
                'children' => [
                    'France' => [
                        'Nord' => [
                            'Lille',
                            'Wimereux'
                        ],
                        'Hérault' => [
                            'Béziers',
                            'Agde',
                            'Montpellier'
                        ],
                        'Vaucluse',
                        'Gironde'
                    ],
                    'Belgique' => [
                        'Wallonie',
                        'Flandres'
                    ],
                    'Allemagne' => []
                ]
            ], [
                'parent_name' => 'Afrique',
                'children' => []
            ], [
                'parent_name' => 'Amérique',
                'children' => [
                    'États-unis' => [
                        'Californie',
                        'Ohio',
                        'Massachusetts'
                    ],
                    'Mexique' => []
                ]
            ]
        ];
    }

    /**
     * Create groups for tests
     *
     * @param string                                $parent_name Parent name
     * @param array<string, array<string|string[]>> $children    Children
     */
    #[DataProvider('groupsProvider')]
    public function testCreateGroups(string $parent_name, array $children): void
    {
        $parent_group = $this->container->make(\Galette\Entity\Group::class);
        $parent_group->setName($parent_name);
        $this->assertTrue($parent_group->store());
        $parent_id = self::notNull($parent_group->getId());

        foreach ($children as $child => $firstchildren) {
            $first_child_group = $this->container->make(\Galette\Entity\Group::class);
            $first_child_group->setName($child);
            $first_child_group->setParentGroup($parent_id);
            $this->assertTrue($first_child_group->store());
            $first_child_id = self::notNull($first_child_group->getId());

            foreach ($firstchildren as $firstchild => $secondchildren) {
                $second_child_group = $this->container->make(\Galette\Entity\Group::class);
                $firstname = is_array($secondchildren) ? $firstchild : $secondchildren;
                $second_child_group->setName($firstname);
                $second_child_group->setParentGroup($first_child_id);
                $this->assertTrue($second_child_group->store());
                $second_child_id = self::notNull($second_child_group->getId());
                if (is_array($secondchildren)) {
                    foreach ($secondchildren as $secondchild) {
                        $third_child_group = $this->container->make(\Galette\Entity\Group::class);
                        $third_child_group->setName($secondchild);
                        $third_child_group->setParentGroup($second_child_id);
                        $this->assertTrue($third_child_group->store());
                    }
                }
            }
        }
    }

    /**
     * Test getSimpleList
     */
    public function testGetSimpleList(): void
    {
        $groups = self::groupsProvider();
        foreach ($groups as $group) {
            $this->testCreateGroups($group['parent_name'], $group['children']);
        }

        $list = \Galette\Repository\Groups::getSimpleList($this->zdb);
        $this->assertCount(22, $list);

        foreach ($list as $group_name) {
            $this->assertNotEmpty($group_name);
        }

        $list = $this->container->make(\Galette\Repository\Groups::class)->getAll();
        $this->assertCount(22, $list);
        foreach ($list as $group) {
            $this->assertNotEmpty($group->getName());
        }
    }

    /**
     * Test getSimpleList
     */
    public function testGetList(): void
    {
        $this->logSuperAdmin();

        $groups = self::groupsProvider();
        foreach ($groups as $group) {
            $this->testCreateGroups($group['parent_name'], $group['children']);
        }

        $groups = $this->container->make(\Galette\Repository\Groups::class);

        $parents_list = $groups->getList(full: false);
        $this->assertCount(3, $parents_list);

        $parents_list = $groups->getList(full: true);
        $this->assertCount(22, $parents_list);

        $select = $this->zdb->select(\Galette\Entity\Group::TABLE);
        $select->where(['group_name' => 'Europe']);
        $result = $this->zdb->executeRow($select);
        $europe = (int)$result->{\Galette\Entity\Group::PK};

        $children_list = $groups->getList(full: false, id: $europe);
        $this->assertCount(15, $children_list);

        //set manager on one group, impersonate him, and check it gets only one group
        $this->getMemberOne();
        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => (int)$europe]);
        $this->assertTrue($group->setManagers([$this->adh]));

        $this->login->impersonate(self::notNull($this->adh->id));

        $groups = $this->container->make(\Galette\Repository\Groups::class);
        $parents_list = $groups->getList();
        $this->assertCount(1, $parents_list);
    }

    /**
     * Test groups tree: order, members count and managers of each level
     */
    public function testGetTree(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        /** @var array<string, \Galette\Entity\Group> $created */
        $created = [];
        foreach (
            [
                'Bravo' => null,
                'Alpha' => null,
                'Zulu' => 'Alpha',
                'Delta' => 'Alpha',
                'Echo' => 'Delta'
            ] as $name => $parent
        ) {
            $created[$name] = $this->container->make(\Galette\Entity\Group::class);
            $created[$name]->setName($name);
            if ($parent !== null) {
                $created[$name]->setParentGroup(self::notNull($created[$parent]->getId()));
            }
            $this->assertTrue($created[$name]->store());
        }
        $this->assertTrue($created['Alpha']->setMembers([$member_one]));
        $this->assertTrue($created['Delta']->setMembers([$member_two]));
        $this->assertTrue($created['Echo']->setMembers([$member_one, $member_two]));
        $this->assertTrue($created['Echo']->setManagers([$member_one]));

        $tree = fn(): array => array_map(
            fn(array $node): array => [
                $node['group']->getFullName(),
                $node['level'],
                $node['parent'],
                $node['in_scope'],
                $node['group']->getMemberCount(),
                array_map(fn(\Galette\Entity\Adherent $manager): int => (int)$manager->id, $node['managers'])
            ],
            $this->container->make(\Galette\Repository\Groups::class)->getTree()
        );

        $alpha = $created['Alpha']->getId();
        $delta = $created['Delta']->getId();
        $this->assertSame(
            [
                ['Alpha', 0, null, true, 1, []],
                ['Alpha / Delta', 1, $alpha, true, 1, []],
                ['Alpha / Delta / Echo', 2, $delta, true, 2, [(int)$member_one->id]],
                ['Alpha / Zulu', 1, $alpha, true, 0, []],
                ['Bravo', 0, null, true, 0, []]
            ],
            $tree()
        );

        //a manager gets managed group; ancestors come without members count nor managers
        $this->assertTrue($created['Alpha']->setManagers([$member_two]));
        $this->login->impersonate(self::notNull($member_one->id));
        $this->assertSame(
            [
                ['Alpha', 0, null, false, 0, []],
                ['Alpha / Delta', 1, $alpha, false, 0, []],
                ['Alpha / Delta / Echo', 2, $delta, true, 2, [(int)$member_one->id]]
            ],
            $tree()
        );
    }

    /**
     * Test groups tree of someone who cannot see any group
     */
    public function testGetTreeWithoutScope(): void
    {
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Alone');
        $this->assertTrue($group->store());

        $this->logSuperAdmin();
        $member = $this->getMemberOne();
        $this->login->impersonate(self::notNull($member->id));
        $this->assertSame([], $this->container->make(\Galette\Repository\Groups::class)->getTree());
    }

    /**
     * Test group name uniqueness
     */
    public function testUniqueness(): void
    {
        $groups = self::groupsProvider();
        foreach ($groups as $group) {
            $this->testCreateGroups($group['parent_name'], $group['children']);
        }

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setLogin($this->login);
        $unique_name = 'One group to rule them all';
        $group->setName($unique_name);
        $this->assertTrue($group->store());
        $group_id = $group->getId();

        $select = $this->zdb->select(\Galette\Entity\Group::TABLE);
        $select->where(['group_name' => 'Europe']);
        $result = $this->zdb->executeRow($select);
        $europe = (int)$result->{\Galette\Entity\Group::PK};

        $select = $this->zdb->select(\Galette\Entity\Group::TABLE);
        $select->where(['group_name' => 'France']);
        $result = $this->zdb->executeRow($select);
        $france = (int)$result->{\Galette\Entity\Group::PK};

        //name already exists - not unique
        $this->assertFalse(\Galette\Repository\Groups::isUnique($this->zdb, $unique_name));
        //name does not exist on another level - unique
        $this->assertTrue(\Galette\Repository\Groups::isUnique($this->zdb, $unique_name, $europe));
        //name is the current one - unique
        $this->assertTrue(\Galette\Repository\Groups::isUnique(
            zdb: $this->zdb,
            name: $unique_name,
            parent: null,
            current: $group_id
        ));

        //tests on another level
        $this->assertFalse(\Galette\Repository\Groups::isUnique($this->zdb, 'Nord', $france));
        $this->assertTrue(\Galette\Repository\Groups::isUnique($this->zdb, 'Creuse', $france));
    }

    /**
     * Test group existence check
     */
    public function testExists(): void
    {
        $this->testGetList();

        $select = $this->zdb->select(\Galette\Entity\Group::TABLE);
        $select->where(['group_name' => 'Europe']);
        $europe = (int)$this->zdb->executeRow($select)->{\Galette\Entity\Group::PK};

        $this->assertTrue(\Galette\Repository\Groups::exists($this->zdb, $europe));
        $this->assertFalse(\Galette\Repository\Groups::exists($this->zdb, $europe + 1000));
    }

    /**
     * Test groups names and lookup by name
     */
    public function testFindByName(): void
    {
        $groups = self::groupsProvider();
        foreach ($groups as $group) {
            $this->testCreateGroups($group['parent_name'], $group['children']);
        }

        $names = \Galette\Repository\Groups::getNames($this->zdb);
        $this->assertCount(22, $names);
        $full_names = array_column($names, 'full_name');
        $this->assertContains('Europe / France / Nord / Lille', $full_names);
        $this->assertContains('Afrique', $full_names);

        //short name, unique
        $found = \Galette\Repository\Groups::findByName(' Lille ', $names);
        $this->assertSame(['Europe / France / Nord / Lille'], array_values($found));
        $this->assertSame('Lille', $names[self::notNull(array_key_first($found))]['name']);

        //unknown
        $this->assertSame([], \Galette\Repository\Groups::findByName('Creuse', $names));
        $this->assertSame([], \Galette\Repository\Groups::findByName('France / Creuse', $names));

        //same name under another parent
        $select = $this->zdb->select(\Galette\Entity\Group::TABLE);
        $select->where(['group_name' => 'Belgique']);
        $belgique = (int)$this->zdb->executeRow($select)->{\Galette\Entity\Group::PK};
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Nord');
        $group->setParentGroup($belgique);
        $this->assertTrue($group->store());

        $names = \Galette\Repository\Groups::getNames($this->zdb);
        $found = \Galette\Repository\Groups::findByName('Nord', $names);
        $this->assertCount(2, $found);
        $this->assertEqualsCanonicalizing(
            ['Europe / France / Nord', 'Europe / Belgique / Nord'],
            array_values($found)
        );

        //full name is not ambiguous
        $found = \Galette\Repository\Groups::findByName('Europe / Belgique / Nord', $names);
        $this->assertSame([$group->getId() => 'Europe / Belgique / Nord'], $found);
    }

    /**
     * Test members/groups
     */
    public function testMembersGroups(): void
    {
        $groups = self::groupsProvider();
        foreach ($groups as $group) {
            $this->testCreateGroups($group['parent_name'], $group['children']);
        }

        $france = $this->container->make(\Galette\Entity\Group::class);
        $this->assertTrue($france->loadFromName('France'));

        $allemagne = $this->container->make(\Galette\Entity\Group::class);
        $this->assertTrue($allemagne->loadFromName('Allemagne'));

        $member = $this->getMemberOne();
        $member->loadGroups();
        $this->assertSame([], $member->getManagedGroups());
        $this->assertSame([], $member->getGroups());

        $this->logSuperAdmin();
        //add member to France and Allemagne groups, as simple member
        $this->assertTrue(
            $this->container->make(\Galette\Repository\Groups::class, ['login' => $this->login])->addMemberToGroups(
                $member,
                [
                    sprintf('%s|%s', $france->getId(), $france->getName()),
                    sprintf('%s|%s', $allemagne->getId(), $allemagne->getName())
                ]
            )
        );

        $member->loadGroups();
        $this->assertSame([], $member->getManagedGroups());
        $this->assertCount(2, $member->getGroups());

        //Add as manager of France
        $this->assertTrue(
            $this->container->make(\Galette\Repository\Groups::class, ['login' => $this->login])->addMemberToGroups(
                $member,
                [
                    sprintf('%s|%s', $france->getId(), $france->getName())
                ],
                manager: true
            ),
        );

        $member->loadGroups();
        $this->assertCount(1, $member->getManagedGroups());
        $this->assertCount(2, $member->getGroups());

        $member2 = $this->getMemberTwo();
        //Add as manager of France
        $this->assertTrue(
            $this->container->make(\Galette\Repository\Groups::class, ['login' => $this->login])->addMemberToGroups(
                $member2,
                [
                    sprintf('%s|%s', $france->getId(), $france->getName())
                ],
                manager: true
            ),
        );

        $member2->loadGroups();
        $this->assertCount(1, $member2->getManagedGroups());
        $this->assertCount(0, $member2->getGroups());

        $this->logSuperAdmin();
        $this->login->impersonate(self::notNull($member2->id));

        $groups = $this->container->make(\Galette\Repository\Groups::class);
        $users = $groups->getManagerUsers([self::notNull($allemagne->getId())]);
        $this->assertEquals([$member->id], $users);
        $users = $groups->getManagerUsers([self::notNull($france->getId())]);
        $this->assertEquals([$member->id], $users);

        \Galette\Repository\Groups::removeMemberFromGroups($this->zdb, self::notNull($member->id));
        $member->loadGroups();
        $this->assertSame([], $member->getManagedGroups());
        $this->assertSame([], $member->getGroups());
        //make sure old discouraged way still works
        $this->assertSame([], $member->managed_groups);
        $this->expectLogEntry(Analog::WARNING, 'Calling property "managed_groups" directly is discouraged.');
        $this->assertSame([], $member->groups);
        $this->expectLogEntry(Analog::WARNING, 'Calling property "groups" directly is discouraged.');
    }

    /**
     * Test members/groups changes are limited to managed groups
     */
    public function testAddMemberToGroupsScope(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        $this->logSuperAdmin();
        $managed = $this->container->make(\Galette\Entity\Group::class);
        $managed->setName('Managed by member one');
        $this->assertTrue($managed->store());
        $this->assertTrue($managed->setManagers([$member_one]));
        $other = $this->container->make(\Galette\Entity\Group::class);
        $other->setName('Not managed');
        $this->assertTrue($other->store());
        $this->login->logOut();

        $all = [
            sprintf('%s|%s', $managed->getId(), $managed->getName()),
            sprintf('%s|%s', $other->getId(), $other->getName())
        ];
        $groups_ids = function (): array {
            $member = $this->getMemberTwo();
            $member->loadGroups();
            $ids = array_map(fn($group) => $group->getId(), $member->getGroups());
            sort($ids);
            return $ids;
        };

        //staff changes every group
        $staff_member = $this->getStaffMember($member_one);
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isStaff());
        $this->assertTrue($this->container->make(\Galette\Repository\Groups::class, ['login' => $this->login])->addMemberToGroups($member_two, $all));
        $this->assertSame([$managed->getId(), $other->getId()], $groups_ids());
        $this->assertTrue($this->container->make(\Galette\Repository\Groups::class, ['login' => $this->login])->addMemberToGroups($member_two, []));
        $this->assertSame([], $groups_ids());
        $this->login->logOut();
        $this->resetStaffStatus($staff_member, $member_one);

        $this->logSuperAdmin();
        $this->assertTrue($this->container->make(\Galette\Repository\Groups::class, ['login' => $this->login])->addMemberToGroups($member_two, [$all[1]]));
        $this->login->logOut();

        //group manager changes only the groups they manage
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isStaff());
        $this->assertTrue($this->login->isGroupManager($managed->getId()));
        $this->assertTrue($this->container->make(\Galette\Repository\Groups::class, ['login' => $this->login])->addMemberToGroups($member_two, [$all[0]]));
        //added to managed group, not removed from the other one
        $this->assertSame([$managed->getId(), $other->getId()], $groups_ids());
        $this->assertTrue($this->container->make(\Galette\Repository\Groups::class, ['login' => $this->login])->addMemberToGroups($member_two, []));
        $this->assertSame([$other->getId()], $groups_ids());
        $this->login->logOut();

        //simple member changes nothing
        $mdata = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());
        $warning = 'Trying to change groups of member #' . $member_two->id . ' without managing any group';
        $this->assertTrue($this->container->make(\Galette\Repository\Groups::class, ['login' => $this->login])->addMemberToGroups($member_two, [$all[0]]));
        $this->expectLogEntry(Analog::WARNING, $warning);
        $this->assertSame([$other->getId()], $groups_ids());
        $this->assertTrue($this->container->make(\Galette\Repository\Groups::class, ['login' => $this->login])->addMemberToGroups($member_two, [], manager: true));
        $this->expectLogEntry(Analog::WARNING, $warning);
        $this->assertSame([$other->getId()], $groups_ids());
        $this->login->logOut();
        $member_one->loadGroups();
        $this->assertCount(1, $member_one->getManagedGroups());
    }
}
