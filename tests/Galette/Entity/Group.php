<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Entity;

use Galette\Tests\GaletteTestCase;

/**
 * Group tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Group extends GaletteTestCase
{
    /**
     * Test empty group
     */
    public function testGroup(): void
    {
        $group = $this->container->make(\Galette\Entity\Group::class);
        $this->logSuperAdmin();
        $group->setLogin($this->login);
        $this->assertNull($group->getId());
        $this->assertSame(0, $group->getLevel());
        $this->assertNull($group->getName());
        $this->assertNull($group->getFullName());
        $this->assertNull($group->getIndentName()); // @phpstan-ignore method.deprecated (tests the deprecated API)
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Group::getIndentName() is deprecated');
        $this->assertNull($group->getParentGroup());
    }

    /**
     * Test single group
     */
    public function testSingleGroup(): void
    {
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setLogin($this->login);

        $group->setName('A group');
        $this->assertTrue($group->store());

        $this->assertFalse($group->isManager($this->login));
        $group_id = $group->getId();
        $this->assertGreaterThan(0, $group_id);
        $this->assertSame(0, $group->getLevel());
        $this->assertSame('A group', $group->getName());
        $this->assertSame('A group', $group->getFullName());
        $this->assertSame('A group', $group->getIndentName()); // @phpstan-ignore method.deprecated (tests the deprecated API)
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Group::getIndentName() is deprecated');
        $this->assertEmpty($group->getMembers());
        $this->assertSame(0, $group->getMemberCount());
        $this->assertEmpty($group->getManagers());
        $this->assertEmpty($group->getGroups());
        $this->assertNull($group->getParentGroup());

        //edit group
        $group = $this->container->make(\Galette\Entity\Group::class);
        $this->assertTrue($group->load($group_id));
        $this->assertSame('A group', $group->getName());

        $group->setName('A group - edited');
        $this->assertTrue($group->store());

        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $group_id]);
        $this->assertSame('A group - edited', $group->getName());
    }

    /**
     * Test group name uniqueness when adding
     */
    public function testAddUnicity(): void
    {
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setLogin($this->login);

        $group->setName('A group');
        $this->assertTrue($group->store());

        //Adding another group with same name throws an exception
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setLogin($this->login);

        $this->expectExceptionMessage('The group name you have requested already exists in the database.');
        $group->setName('A group');
        $this->assertFalse($group->store());
    }

    /**
     * Test group name uniqueness when editing
     */
    public function testEditUnicity(): void
    {
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setLogin($this->login);

        $group->setName('A group');
        $this->assertTrue($group->store());
        $group_id = $group->getId();

        //update without changes should be ok
        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $group_id]);
        $this->assertTrue($group->store());

        //update with changes should be ok
        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $group_id]);
        $group->setName('A group - edited');
        $this->assertTrue($group->store());

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Unique one');
        $this->assertTrue($group->store());

        //editing using an existing name is not ok
        $this->expectExceptionMessage('The group name you have requested already exists in the database.');
        $group->setName('A group - edited');
        $this->assertFalse($group->store());
    }

    /**
     * Test sub groups
     */
    public function testSubGroup(): void
    {
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('A parent group');
        $this->assertTrue($group->store());
        $parent_id = self::notNull($group->getId());

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('A child group');
        $group->setParentGroup($parent_id);
        $this->assertTrue($group->store());
        $child_id_1 = $group->getId();
        $this->assertSame($parent_id, self::notNull($group->getParentGroup())->getId());

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Another child group');
        $this->assertTrue($group->store());
        $child_id_2 = self::notNull($group->getId());

        $group->setParentGroup($parent_id);
        $this->assertTrue($group->store());
        $this->assertSame($parent_id, self::notNull($group->getParentGroup())->getId());

        //non-logged-in will not see children groups
        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $parent_id]);
        $group->setLogin($this->login);
        $children = $group->getGroups();
        $this->assertCount(0, $children);

        //admin will not see children groups
        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $parent_id]);
        $this->logSuperAdmin();
        $group->setLogin($this->login);
        $children = $group->getGroups();
        $this->assertCount(2, $children);

        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $child_id_1]);
        $this->assertTrue($group->detach());

        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $parent_id]);
        $this->logSuperAdmin();
        $group->setLogin($this->login);
        $children = $group->getGroups();
        $this->assertCount(1, $children);
        $this->assertSame('Another child group', $children[0]->getName());

        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $child_id_2]);
        $this->assertSame(['A parent group'], $group->getParents());

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('A second level child group');
        $group->setParentGroup($child_id_2);
        $this->assertTrue($group->store());
        $child_id_3 = $group->getId();
        $this->assertSame($child_id_2, self::notNull($group->getParentGroup())->getId());

        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $child_id_3]);
        $this->assertSame(['A parent group', 'Another child group'], $group->getParents());

        //an unknown parent is refused, current one is kept
        $exception_thrown = false;
        try {
            $group->setParentGroup(999999);
        } catch (\Exception $e) {
            $exception_thrown = true;
            $this->assertSame('Group `999999` cannot be set as parent!', $e->getMessage());
        }
        $this->assertTrue($exception_thrown, 'No exception has been thrown');
        $this->assertSame($child_id_2, self::notNull($group->getParentGroup())->getId());

        $this->assertTrue($group->detach());
    }

    /**
     * Test removal
     */
    public function testRemove(): void
    {
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('A parent group');
        $this->assertTrue($group->store());
        $parent_id = self::notNull($group->getId());

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('A child group');
        $group->setParentGroup($parent_id);
        $this->assertTrue($group->store());
        $this->assertSame($parent_id, self::notNull($group->getParentGroup())->getId());

        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $parent_id]);
        $this->logSuperAdmin();
        $group->setLogin($this->login);
        $this->assertFalse($group->remove()); //still have children, not removed

        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Group "A parent group" still have members!'
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'Query error: DELETE FROM ' . ($this->zdb->isPostgres() ? '"galette_groups"' : '`galette_groups`')
        );
        /** @var \ArrayObject<string, int|string> $warning */
        $warning = new \ArrayObject([
            'Level' => 'Error',
            'Code'  => 1451,
            'Message' => sprintf(
                "Cannot delete or update a parent row: a foreign key constraint fails (`%s`.`galette_groups`, CONSTRAINT `galette_groups_ibfk_1` FOREIGN KEY (`parent_group`) REFERENCES `galette_groups` (`id_group`) ON UPDATE CASCADE)",
                $this->zdb->getDatabase()
            )
        ]);
        $this->expected_mysql_warnings[] = $warning;
    }

    /**
     * Test cascade removal
     */
    public function testCascadeRemove(): void
    {
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('A parent group');
        $this->assertTrue($group->store());
        $parent_id = self::notNull($group->getId());

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('A child group');
        $group->setParentGroup($parent_id);
        $this->assertTrue($group->store());
        $this->assertSame($parent_id, self::notNull($group->getParentGroup())->getId());

        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $parent_id]);
        $this->logSuperAdmin();
        $group->setLogin($this->login);
        $this->assertTrue($group->remove(cascade: true)); //cascade removal, all will be removed
        $this->assertFalse($group->load($parent_id));
    }

    /**
     * Test a group.before_remove listener prevents removal
     */
    public function testRemoveBlocked(): void
    {
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('A used group');
        $this->assertTrue($group->store());
        $group_id = self::notNull($group->getId());

        $seen = null;
        $emitter = $this->container->get(\League\Event\EventDispatcher::class);
        $emitter->subscribeOnceTo(
            'group.before_remove',
            function (\Galette\Events\GaletteEvent $event) use (&$seen): void {
                $object = $event->getObject();
                if ($object instanceof \Galette\Entity\Group) {
                    $seen = $object->getId();
                    $object->preventRemoval('Group is used by a plugin.');
                }
            }
        );

        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $group_id]);
        $this->assertFalse($group->remove());
        $this->assertSame($group_id, $seen);
        $this->assertSame(['Group is used by a plugin.'], $group->getRemovalBlockers());
        $this->assertTrue($group->load($group_id));
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Group "A used group" cannot be removed: Group is used by a plugin.'
        );

        //listener is gone, blockers of a previous attempt are forgotten
        $this->assertTrue($group->remove());
        $this->assertSame([], $group->getRemovalBlockers());
        $this->assertFalse($group->load($group_id));
    }

    /**
     * Test a group.before_remove listener on a subgroup prevents cascade removal
     */
    public function testCascadeRemoveBlockedBySubgroup(): void
    {
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('A parent group');
        $this->assertTrue($group->store());
        $parent_id = self::notNull($group->getId());

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('A used child group');
        $group->setParentGroup($parent_id);
        $this->assertTrue($group->store());
        $child_id = self::notNull($group->getId());

        $emitter = $this->container->get(\League\Event\EventDispatcher::class);
        //no way to unsubscribe: listener is switched off once done
        $switch = new \ArrayObject(['on' => true]);
        $listener = function (\Galette\Events\GaletteEvent $event) use ($child_id, $switch): void {
            $object = $event->getObject();
            if ($switch['on'] && $object instanceof \Galette\Entity\Group && $object->getId() === $child_id) {
                $object->preventRemoval('Child group is used by a plugin.');
            }
        };
        $emitter->subscribeTo('group.before_remove', $listener);

        try {
            $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $parent_id]);
            $this->logSuperAdmin();
            $group->setLogin($this->login);
            $this->assertFalse($group->remove(cascade: true));
            $this->assertSame(['Child group is used by a plugin.'], $group->getRemovalBlockers());
            $this->assertTrue($group->load($parent_id));
            $this->assertTrue($group->load($child_id));
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                'Group "A parent group" cannot be removed: Child group is used by a plugin.'
            );
        } finally {
            $switch['on'] = false;
        }
    }

    /**
     * Test group.add, group.edit and group.remove events
     */
    public function testEvents(): void
    {
        $emitter = $this->container->get(\League\Event\EventDispatcher::class);
        //no way to unsubscribe: listener is switched off once done
        $switch = new \ArrayObject(['on' => true]);
        /** @var \ArrayObject<int, array{string, ?string}> $seen */
        $seen = new \ArrayObject();
        $listener = function (\Galette\Events\GaletteEvent $event) use ($switch, $seen): void {
            $object = $event->getObject();
            if ($switch['on'] && $object instanceof \Galette\Entity\Group) {
                $seen->append([$event->eventName(), $object->getName()]);
            }
        };
        foreach (['group.add', 'group.edit', 'group.remove'] as $name) {
            $emitter->subscribeTo($name, $listener);
        }

        try {
            $group = $this->container->make(\Galette\Entity\Group::class);
            $group->setName('An evented group');
            $this->assertTrue($group->store());
            $parent_id = self::notNull($group->getId());

            $group->setName('A renamed evented group');
            $this->assertTrue($group->store());

            $child = $this->container->make(\Galette\Entity\Group::class);
            $child->setName('An evented child group');
            $child->setParentGroup($parent_id);
            $this->assertTrue($child->store());

            //disabled events are not sent
            $child->disableEvents();
            $this->assertTrue($child->store());

            $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $parent_id]);
            $this->logSuperAdmin();
            $group->setLogin($this->login);
            $this->assertTrue($group->remove(cascade: true));

            $this->assertSame(
                [
                    ['group.add', 'An evented group'],
                    ['group.edit', 'A renamed evented group'],
                    ['group.add', 'An evented child group'],
                    ['group.remove', 'An evented child group'],
                    ['group.remove', 'A renamed evented group'],
                ],
                $seen->getArrayCopy()
            );
        } finally {
            $switch['on'] = false;
        }
    }

    /**
     * Test canEdit
     */
    #[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
    public function testCanEdit(): void
    {
        $this->logSuperAdmin();
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Editable group');
        $this->assertTrue($group->store());
        $this->login->logOut();

        $getLogin = function (array $methods): \Galette\Core\Login {
            /** @var list<non-empty-string> $mocked */
            $mocked = array_merge(['isLogged'], array_keys($methods));
            $login = $this->getMockBuilder(\Galette\Core\Login::class)
                ->setConstructorArgs([$this->zdb, $this->i18n])
                ->onlyMethods($mocked)
                ->getMock();
            $login->method('isLogged')->willReturn(true);
            foreach ($methods as $method => $value) {
                $login->method($method)->willReturn($value);
            }
            return $login;
        };

        //not a manager
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'group:edit');
        $this->assertFalse($group->canEdit($getLogin([])));

        //admin and staff
        $this->assertTrue($group->canEdit($getLogin(['isAdmin' => true])));
        $this->assertTrue($group->canEdit($getLogin(['isStaff' => true])));

        //group manager, only when their role allows it
        $manager = $getLogin(['getManagedGroups' => [(int)$group->getId()]]);
        $this->assertTrue($group->canEdit($manager));
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'group:edit');
        $this->assertFalse($group->canEdit($manager));
    }

    /**
     * Test groups posted by the member form are read as names by id
     */
    public function testParsePosted(): void
    {
        $this->assertSame(
            [3 => 'Group', 5 => 'With|pipe', 7 => ''],
            \Galette\Entity\Group::parsePosted(['3|Group', '5|With|pipe', '7', '0|Zero', 'x|Nope', ['9|Array'], '3|Group'])
        );
        $this->assertSame([], \Galette\Entity\Group::parsePosted(values: null));
        $this->assertSame([], \Galette\Entity\Group::parsePosted('3|Group'));
    }
}
