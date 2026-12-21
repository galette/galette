<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers\Crud;

use Galette\Tests\GaletteRoutingTestCase;

use function Safe\json_decode;
use function Safe\preg_match_all;

/**
 * Groups controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class GroupsController extends GaletteRoutingTestCase
{
    protected int $seed = 20260927091500;

    /**
     * Test removal refused by a group.before_remove listener displays its reason
     */
    public function testRemoveBlockedGroup(): void
    {
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('A used group');
        $this->assertTrue($group->store());
        $group_id = self::notNull($group->getId());

        $emitter = $this->container->get(\League\Event\EventDispatcher::class);
        $emitter->subscribeOnceTo(
            'group.before_remove',
            function (\Galette\Events\GaletteEvent $event): void {
                $object = $event->getObject();
                if ($object instanceof \Galette\Entity\Group) {
                    $object->preventRemoval('Group is used by 2 events, it cannot be deleted.');
                }
            }
        );

        $route_name = 'doRemoveGroup';
        $route_arguments = ['id' => (string)$group_id];

        $this->logSuperAdmin();
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody(['id' => (string)$group_id, 'confirm' => true, 'cascade' => true]);
        $test_response = $this->app->handle($request);
        $this->login->logout();
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('groups')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Group "A used group" cannot be removed: Group is used by 2 events, it cannot be deleted.'
        );
        $this->expectFlashData(['error_detected' => ['Group is used by 2 events, it cannot be deleted.']]);
        $this->assertTrue($group->load($group_id));

        //without listener, group is removed
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->login->logout();
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);
        $this->assertFalse($group->load($group_id));
    }

    /**
     * Test group managers cannot change managers nor members from the group page
     */
    public function testGroupManagerEditScope(): void
    {
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'group:edit');

        $group = $this->logGroupManager();
        $this->login->logOut();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        //member two is a simple member of the group, so in member one scope
        $this->logSuperAdmin();
        $this->assertTrue($group->setMembers([$member_two]));
        $this->login->logOut();

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        //group form posts current managers and members back: no change, no warning
        $request = $this->createRequest('doEditGroup', ['id' => (string)$group->getId()], 'POST');
        $request = $request->withParsedBody([
            'group_name' => 'Renamed by member one',
            'parent_group' => '',
            'managers' => [$member_one->id],
            'members' => [$member_two->id]
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->flash_data = [];
        $this->assertSame('Renamed by member one', $this->container->make(\Galette\Entity\Group::class, ['args' => $group->getId()])->getName());

        //forged request: member two promoted as co-manager, and removed from members
        $request = $this->createRequest('doEditGroup', ['id' => (string)$group->getId()], 'POST');
        $request = $request->withParsedBody([
            'group_name' => 'Renamed by member one',
            'parent_group' => '',
            'managers' => [$member_one->id, $member_two->id],
            'members' => [$member_one->id]
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->flash_data = [];
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Trying to change managers of group ' . $group->getId() . ' without appropriate permissions'
        );
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Trying to change members of group ' . $group->getId() . ' without appropriate permissions'
        );
        $this->login->logOut();

        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $group->getId()]);
        $this->assertSame(
            [(int)$member_one->id],
            array_map(fn($m) => (int)$m->id, $group->getManagers())
        );
        $this->assertSame(
            [(int)$member_two->id],
            array_map(fn($m) => (int)$m->id, $group->getMembers())
        );
        $member_two->loadGroups();
        $this->assertSame([], $member_two->getManagedGroups());

        //staff still manages managers and members from the group page
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->flash_data = [];
        $this->login->logOut();

        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $group->getId()]);
        $managers = array_map(fn($m) => (int)$m->id, $group->getManagers());
        sort($managers);
        $expected = [(int)$member_one->id, (int)$member_two->id];
        sort($expected);
        $this->assertSame($expected, $managers);
        $this->assertSame(
            [(int)$member_one->id],
            array_map(fn($m) => (int)$m->id, $group->getMembers())
        );

        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'group:edit');
    }

    /**
     * Test persons table of the group page: added rows, and emptied lists
     */
    public function testEditPersons(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        $this->logSuperAdmin();
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Persons of the group page');
        $this->assertTrue($group->store());
        $this->assertTrue($group->setManagers([$member_one]));
        $this->assertTrue($group->setMembers([$member_one, $member_two]));

        //page lists each person once, with both toggles
        $request = $this->createRequest('editGroup', ['id' => (string)$group->getId()]);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertSame(1, substr_count($body, 'id="person_row_' . $member_one->id . '"'));
        $this->assertStringContainsString('id="person_role_' . $member_one->id . '_manager"', $body);
        $this->assertStringContainsString('id="person_add"', $body);

        //row of a person added from the page
        $request = $this->createRequest('ajaxGroupMembers', [], 'POST')
            ->withParsedBody(['id_adh' => (string)$member_two->id]);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="person_row_' . $member_two->id . '"', $body);
        $this->assertStringContainsString('data-linked="0"', $body);
        $this->assertStringContainsString('data-role="member"', $body);

        //several persons at once, with the same role
        foreach (['member', 'manager', 'both'] as $role) {
            $request = $this->createRequest('ajaxGroupMembers', [], 'POST')
                ->withParsedBody([
                    'id_adh' => [(string)$member_one->id, (string)$member_two->id, (string)$member_two->id],
                    'id_group' => (string)$group->getId(),
                    'role' => $role
                ]);
            $test_response = $this->app->handle($request);
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertSame(1, substr_count($body, 'id="person_row_' . $member_one->id . '"'));
            $this->assertSame(1, substr_count($body, 'id="person_row_' . $member_two->id . '"'));
            $this->assertSame(2, substr_count($body, 'data-role="' . $role . '"'));
        }

        $request = $this->createRequest('ajaxGroupMembers', [], 'POST')
            ->withParsedBody(['id_adh' => '0']);
        $test_response = $this->app->handle($request);
        $this->assertSame(404, $test_response->getStatusCode());

        //only the empty values are posted when every person is removed
        $request = $this->createRequest('doEditGroup', ['id' => (string)$group->getId()], 'POST');
        $request = $request->withParsedBody([
            'group_name' => 'Persons of the group page',
            'parent_group' => '',
            'managers' => [''],
            'members' => ['', (string)$member_two->id]
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->flash_data = [];

        $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $group->getId()]);
        $this->assertSame([], $group->getManagers());
        $this->assertSame(
            [(int)$member_two->id],
            array_map(fn($m) => (int)$m->id, $group->getMembers())
        );

        $this->login->logOut();
    }

    /**
     * Test groups are reordered only by those who can edit them
     */
    public function testReorderPermissions(): void
    {
        $group = $this->logGroupManager();
        $this->login->logOut();
        $member_one = $this->getMemberOne();

        $this->logSuperAdmin();
        $other = $this->container->make(\Galette\Entity\Group::class);
        $other->setName('Not managed');
        $this->assertTrue($other->store());
        $managed_parent = $this->container->make(\Galette\Entity\Group::class);
        $managed_parent->setName('Managed parent');
        $this->assertTrue($managed_parent->store());
        $this->assertTrue($managed_parent->setManagers([$member_one]));
        $this->login->logOut();

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($group->getId()));
        $this->assertTrue($this->login->isGroupManager($managed_parent->getId()));
        $this->assertFalse($this->login->isGroupManager($other->getId()));

        $reorder = function (string $reordered): ?int {
            $request = $this->createRequest('reorderGroups', method: 'POST')
                ->withParsedBody(['reordered' => [$reordered]]);
            $test_response = $this->app->handle($request);
            $this->assertSame(301, $test_response->getStatusCode());
            $this->flash_data = [];
            return $this->container->make(\Galette\Entity\Group::class, ['args' => (int)explode('|', $reordered)[0]])->getParentGroup()?->getId();
        };

        foreach ([false, true] as $allowed) {
            if ($allowed) {
                $this->grantToRole(\Galette\Access\Roles::MANAGER, 'group:edit');
            } else {
                $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'group:edit');
            }

            //group not managed cannot be moved
            $this->assertNull($reorder($other->getId() . '|' . $group->getId()));
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                'Trying to reorder group ' . $other->getId() . ' without appropriate permissions'
            );

            //managed group cannot be moved under a group not managed
            $this->assertNull($reorder($group->getId() . '|' . $other->getId()));
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                $allowed
                    ? 'Trying to move group ' . $group->getId() . ' under group ' . $other->getId()
                        . ' without appropriate permissions'
                    : 'Trying to reorder group ' . $group->getId() . ' without appropriate permissions'
            );

            //managed group can be moved under a managed group, and back to the top, when preferences allow it
            $this->assertSame(
                $allowed ? $managed_parent->getId() : null,
                $reorder($group->getId() . '|' . $managed_parent->getId())
            );
            if (!$allowed) {
                $this->expectLogEntry(
                    \Analog\Analog::WARNING,
                    'Trying to reorder group ' . $group->getId() . ' without appropriate permissions'
                );
            }
            $this->assertNull($reorder($group->getId() . '|0'));
            if (!$allowed) {
                $this->expectLogEntry(
                    \Analog\Analog::WARNING,
                    'Trying to reorder group ' . $group->getId() . ' without appropriate permissions'
                );
            }
        }
        $this->login->logOut();

        //staff can move any group anywhere
        $this->logSuperAdmin();
        $this->assertSame($other->getId(), $reorder($group->getId() . '|' . $other->getId()));
        $this->login->logOut();
    }

    /**
     * Test group managers cannot set a parent they do not manage from other routes
     */
    public function testParentScope(): void
    {
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'group:edit');

        $group = $this->logGroupManager();
        $this->login->logOut();
        $member_one = $this->getMemberOne();

        $this->logSuperAdmin();
        $other = $this->container->make(\Galette\Entity\Group::class);
        $other->setName('Not managed');
        $this->assertTrue($other->store());
        $managed_parent = $this->container->make(\Galette\Entity\Group::class);
        $managed_parent->setName('Managed parent');
        $this->assertTrue($managed_parent->store());
        $this->assertTrue($managed_parent->setManagers([$member_one]));
        $this->login->logOut();

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $parent_id = fn(): ?int => $this->container->make(\Galette\Entity\Group::class, ['args' => $group->getId()])->getParentGroup()?->getId();
        $warning = 'Trying to move group ' . $group->getId() . ' under group ' . $other->getId()
            . ' without appropriate permissions';
        $edit = function (string $parent) use ($group): void {
            $request = $this->createRequest('doEditGroup', ['id' => (string)$group->getId()], 'POST')
                ->withParsedBody([
                    'group_name' => $group->getName(),
                    'parent_group' => $parent
                ]);
            $test_response = $this->app->handle($request);
            $this->assertSame(301, $test_response->getStatusCode());
        };
        $ajax_reorder = function (string $parent) use ($group): bool {
            $request = $this->createRequest('ajax_groups_reorder', method: 'POST')
                ->withParsedBody(['id_group' => (string)$group->getId(), 'to' => $parent]);
            $test_response = $this->app->handle($request);
            $this->assertSame(200, $test_response->getStatusCode());
            return json_decode((string)$test_response->getBody(), associative: true)['success'];
        };

        //group edition
        $edit((string)$other->getId());
        $this->expectLogEntry(\Analog\Analog::WARNING, $warning);
        $this->expectFlashData(['error_detected' => [sprintf('Group `%1$s` cannot be set as parent!', $other->getName())]]);
        $this->assertNull($parent_id());

        $edit((string)$managed_parent->getId());
        $this->flash_data = [];
        $this->assertSame($managed_parent->getId(), $parent_id());

        //ajax reorder
        $this->assertFalse($ajax_reorder((string)$other->getId()));
        $this->expectLogEntry(\Analog\Analog::WARNING, $warning);
        $this->assertSame($managed_parent->getId(), $parent_id());

        $this->assertTrue($ajax_reorder(''));
        $this->assertNull($parent_id());
        $this->login->logOut();

        //a current parent not managed is kept when saving the group
        $this->logSuperAdmin();
        $this->assertTrue($ajax_reorder((string)$other->getId()));
        $this->login->logOut();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $edit((string)$other->getId());
        $this->flash_data = [];
        $this->assertSame($other->getId(), $parent_id());
        $this->login->logOut();

        //an unknown parent is refused, even to staff, and current parent is kept
        $this->logSuperAdmin();
        $unknown = '999999';
        $unknown_warning = 'Trying to move group ' . $group->getId() . ' under group ' . $unknown
            . ' without appropriate permissions';
        $edit($unknown);
        $this->expectLogEntry(\Analog\Analog::WARNING, $unknown_warning);
        $this->expectFlashData(['error_detected' => [sprintf('Group `%1$s` cannot be set as parent!', $unknown)]]);
        $this->assertSame($other->getId(), $parent_id());
        $this->assertFalse($ajax_reorder($unknown));
        $this->expectLogEntry(\Analog\Analog::WARNING, $unknown_warning);
        $this->assertSame($other->getId(), $parent_id());
        $request = $this->createRequest('reorderGroups', method: 'POST')
            ->withParsedBody(['reordered' => [$group->getId() . '|' . $unknown]]);
        $this->assertSame(301, $this->app->handle($request)->getStatusCode());
        $this->flash_data = [];
        $this->expectLogEntry(\Analog\Analog::WARNING, $unknown_warning);
        $this->assertSame($other->getId(), $parent_id());
        $this->login->logOut();

        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'group:edit');
    }

    /**
     * Test a group is moved, or not, from ajax route
     */
    public function testAjaxReorder(): void
    {
        $this->logSuperAdmin();
        $create = function (string $name, ?int $parent = null): int {
            $group = $this->container->make(\Galette\Entity\Group::class);
            $group->setName($name);
            if ($parent !== null) {
                $group->setParentGroup($parent);
            }
            $this->assertTrue($group->store());
            return self::notNull($group->getId());
        };
        $sports = $create('Sports');
        $youth = $create('Youth');
        $football = $create('Football', $sports);
        $juniors = $create('Juniors', $football);
        $youth_juniors = $create('Juniors', $youth);
        $top_football = $create('Football');

        $move = function (int|string $id, int|string $to): array {
            $request = $this->createRequest('ajax_groups_reorder', method: 'POST')
                ->withParsedBody(['id_group' => (string)$id, 'to' => (string)$to]);
            $test_response = $this->app->handle($request);
            $this->assertSame(200, $test_response->getStatusCode());
            return json_decode((string)$test_response->getBody(), associative: true);
        };
        $assert_parent = function (?int $expected, int $id): void {
            $group = $this->container->make(\Galette\Entity\Group::class, ['args' => $id]);
            $this->assertSame($expected, $group->getParentGroup()?->getId());
        };

        //moved, then undone with previous parent
        $this->assertSame(
            ['success' => true, 'message' => 'Group `Football` has been moved under `Youth`.', 'previous_parent' => $sports],
            $move($football, $youth)
        );
        $assert_parent($youth, $football);
        $this->assertSame($youth, $move($football, $sports)['previous_parent']);
        $assert_parent($sports, $football);

        //to the top level, and back
        $this->assertSame(
            ['success' => true, 'message' => 'Group `Juniors` has been moved to the top level.', 'previous_parent' => $football],
            $move($juniors, 0)
        );
        $assert_parent(null, $juniors);
        $this->assertNull($move($juniors, $football)['previous_parent']);
        $assert_parent($football, $juniors);

        //under itself, or a subgroup
        foreach ([$football, $juniors] as $to) {
            $this->assertSame(
                ['success' => false, 'message' => 'A group cannot be moved under itself or one of its subgroups.'],
                $move($football, $to)
            );
            $assert_parent($sports, $football);
        }

        //name already used by target parent, or at the top level: group stays where it was
        $this->assertSame(
            ['success' => false, 'message' => 'There is already a group named `Juniors` there.'],
            $move($juniors, $youth)
        );
        $assert_parent($football, $juniors);
        $this->assertSame(
            ['success' => false, 'message' => 'There is already a group named `Football` there.'],
            $move($football, '')
        );
        $assert_parent($sports, $football);
        $assert_parent($youth, $youth_juniors);
        $assert_parent(null, $top_football);

        //unknown group, missing group
        $this->assertSame(
            ['success' => false, 'message' => 'Requested group does not exist.'],
            $move(999999, $sports)
        );
        $this->assertSame(
            ['success' => false, 'message' => 'An error occurred :('],
            $move('', $sports)
        );
    }

    /**
     * Test a group is created under a parent
     */
    public function testAddUnderParent(): void
    {
        $this->logSuperAdmin();
        $add = function (array $post): array {
            $request = $this->createRequest('doAddGroup', method: 'POST')
                ->withHeader('X-Requested-With', 'XMLHttpRequest')
                ->withParsedBody($post);
            $test_response = $this->app->handle($request);
            $this->assertSame(200, $test_response->getStatusCode());
            $this->flash_data = [];
            return json_decode((string)$test_response->getBody(), associative: true);
        };
        $full_names = fn(): array => array_map(
            fn(array $node): ?string => $node['group']->getFullName(),
            $this->container->make(\Galette\Repository\Groups::class)->getTree()
        );

        $this->assertTrue($add(['gname' => 'Sports'])['success']);
        $this->assertTrue($add(['gname' => 'Youth', 'parent_group' => ''])['success']);
        $ids = array_flip(\Galette\Repository\Groups::getSimpleList($this->zdb));

        //same name under different parents
        $this->assertTrue($add(['gname' => 'Juniors', 'parent_group' => (string)$ids['Sports']])['success']);
        $this->assertTrue($add(['gname' => 'Juniors', 'parent_group' => (string)$ids['Youth']])['success']);
        $expected = ['Sports', 'Sports / Juniors', 'Youth', 'Youth / Juniors'];
        $this->assertSame($expected, $full_names());

        //but not twice under the same one, tags being removed from names
        foreach (['Juniors', '<b>Juniors</b>'] as $name) {
            $this->assertSame(
                ['success' => false, 'message' => 'Group name already exists!'],
                $add(['gname' => $name, 'parent_group' => (string)$ids['Youth']])
            );
        }
        foreach ([[], ['gname' => ''], ['gname' => '<b></b>']] as $post) {
            $this->assertSame(['success' => false, 'message' => 'Group name is missing!'], $add($post));
        }

        //unknown parent
        $this->assertSame(
            ['success' => false, 'message' => 'The selected parent group is not allowed.'],
            $add(['gname' => 'Lost', 'parent_group' => '999999'])
        );
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Trying to move group (new) under group 999999 without appropriate permissions'
        );
        $this->assertSame($expected, $full_names());
    }

    /**
     * Test group managers only see their groups and their ancestors in the list
     */
    public function testListScope(): void
    {
        $group = $this->logGroupManager();
        $this->login->logOut();

        $this->logSuperAdmin();
        $created = [];
        foreach (
            [
                'Scope root' => null,
                'Scope parent' => 'Scope root',
                'Scope sibling' => 'Scope root',
                'Scope child' => $group->getName(),
                'Unrelated root' => null,
                'Unrelated child' => 'Unrelated root'
            ] as $name => $parent
        ) {
            $created[$name] = $this->container->make(\Galette\Entity\Group::class);
            $created[$name]->setName($name);
            if ($parent !== null) {
                $created[$name]->setParentGroup(self::notNull(($created[$parent] ?? $group)->getId()));
            }
            $this->assertTrue($created[$name]->store());
        }
        $group->setParentGroup(self::notNull($created['Scope parent']->getId()));
        $this->assertTrue($group->store());

        $listed = function (string $body): array {
            preg_match_all('/<tr data-label="([^"]+)" data-group=/', $body, $matches);
            return $matches[1];
        };

        //staff sees every group
        $test_response = $this->app->handle($this->createRequest('groups'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertSame(
            [
                'Scope root',
                'Scope parent',
                $group->getName(),
                'Scope child',
                'Scope sibling',
                'Unrelated root',
                'Unrelated child'
            ],
            $listed($body)
        );
        $this->login->logOut();

        //group manager sees managed group and its ancestors only
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $test_response = $this->app->handle($this->createRequest('groups'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertSame(['Scope root', 'Scope parent', $group->getName()], $listed($body));
        $this->assertStringNotContainsString('Scope sibling', $body);
        $this->assertStringNotContainsString('Unrelated', $body);
        $this->assertStringContainsString(
            $this->routeparser->urlFor('editGroup', ['id' => (string)$group->getId()]),
            $body
        );
        $this->assertStringNotContainsString(
            $this->routeparser->urlFor('editGroup', ['id' => (string)$created['Scope parent']->getId()]),
            $body
        );
        $this->login->logOut();
    }

    /**
     * Test groups managers display only groups they manage
     */
    public function testGroupManagerDisplay(): void
    {
        $group = $this->logGroupManager();
        $this->login->logOut();

        $other = $this->container->make(\Galette\Entity\Group::class);
        $other->setName('Not managed');
        $this->assertTrue($other->store());

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        //whole tree is listed, only managed group can be opened; no creation nor removal
        $test_response = $this->app->handle($this->createRequest('groups'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            $this->routeparser->urlFor('editGroup', ['id' => (string)$group->getId()]),
            $body
        );
        $this->assertStringNotContainsString(
            $this->routeparser->urlFor('editGroup', ['id' => (string)$other->getId()]),
            $body
        );
        $this->assertStringNotContainsString('id="newgroup"', $body);
        $this->assertStringNotContainsString(
            $this->routeparser->urlFor('removeGroup', ['id' => (string)$group->getId()]),
            $body
        );

        //managed group page is displayed, other one is forbidden
        $test_response = $this->app->handle($this->createRequest('editGroup', ['id' => (string)$group->getId()]));
        $this->expectOK($test_response);
        $test_response = $this->app->handle($this->createRequest('editGroup', ['id' => (string)$other->getId()]));
        $this->assertSame(403, $test_response->getStatusCode());

        //creation and removal are refused from middleware
        $this->expectAuthMiddlewareRefused(
            $this->app->handle($this->createRequest('removeGroup', ['id' => (string)$group->getId()]))
        );
        $this->login->logOut();

        //a simple member cannot reach groups at all
        $mdata = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isGroupManager());
        $test_response = $this->app->handle($this->createRequest('groups'));
        $this->assertSame(302, $test_response->getStatusCode());
        $this->flash_data = [];
        $this->login->logOut();
    }

    /**
     * Test groups can be dragged only under groups that can be edited
     */
    public function testDragUnderEditableGroupsOnly(): void
    {
        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'group:read');
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'group:edit');
        try {
            $group = $this->logGroupManager();
            $this->login->logOut();
            $other = $this->container->make(\Galette\Entity\Group::class);
            $other->setName('Read only');
            $this->assertTrue($other->store());

            $mdata = $this->dataAdherentOne();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $test_response = $this->app->handle($this->createRequest('groups'));
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertMatchesRegularExpression(
                '/data-group="' . $group->getId() . '"[^>]+data-managed="1"/',
                $body
            );
            $this->assertMatchesRegularExpression(
                '/data-group="' . $other->getId() . '"[^>]+data-managed="0"/',
                $body
            );
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'group:read');
            $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'group:edit');
            $this->login->logOut();
        }
    }

    /**
     * Test group removal is checked on the removed group, and on its subgroups when cascading
     */
    public function testDeleteGroupScope(): void
    {
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'group:delete');
        try {
            $group = $this->logGroupManager();
            $this->login->logOut();

            $other = $this->container->make(\Galette\Entity\Group::class);
            $other->setName('Not managed');
            $this->assertTrue($other->store());
            $child = $this->container->make(\Galette\Entity\Group::class);
            $child->setName('Not managed child');
            $child->setParentGroup(self::notNull($group->getId()));
            $this->assertTrue($child->store());

            $mdata = $this->dataAdherentOne();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

            $test_response = $this->app->handle($this->createRequest('groups'));
            $this->expectOK($test_response);
            $this->assertStringContainsString(
                $this->routeparser->urlFor('removeGroup', ['id' => (string)$group->getId()]),
                (string)$test_response->getBody()
            );

            foreach ([$other, $group] as $target) {
                $request = $this->createRequest('doRemoveGroup', ['id' => (string)$target->getId()], 'POST');
                $request = $request->withParsedBody(
                    ['id' => (string)$target->getId(), 'confirm' => true, 'cascade' => true]
                );
                $test_response = $this->app->handle($request);
                $this->assertSame(301, $test_response->getStatusCode());
                $this->expectFlashData(['error_detected' => ['An error occurred trying to delete :(']]);
                //managed group subgroup is not managed
                $refused = $target === $other ? $other : $child;
                $this->expectLogEntry(
                    \Analog\Analog::WARNING,
                    'Trying to remove group ' . $refused->getId() . ' without appropriate permissions'
                );
                $this->expectLogEntry(\Analog\Analog::ERROR, 'An error occurred on delete');
                $this->assertTrue($this->container->make(\Galette\Entity\Group::class)->load(self::notNull($target->getId())));
            }
            $this->assertTrue($this->container->make(\Galette\Entity\Group::class)->load(self::notNull($child->getId())));

            //without subgroups, managed group can be removed
            $this->assertTrue($child->remove());
            $request = $this->createRequest('doRemoveGroup', ['id' => (string)$group->getId()], 'POST');
            $request = $request->withParsedBody(['id' => (string)$group->getId(), 'confirm' => true, 'cascade' => true]);
            $test_response = $this->app->handle($request);
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);
            $this->assertFalse($this->container->make(\Galette\Entity\Group::class)->load(self::notNull($group->getId())));
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'group:delete');
            $this->login->logOut();
        }
    }

    /**
     * Test group managers allowed to edit groups do not change persons from the group page
     */
    public function testEditPersonsAsGroupManager(): void
    {
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'group:edit');
        try {
            $group = $this->logGroupManager();
            $request = $this->createRequest('editGroup', ['id' => (string)$group->getId()]);
            $test_response = $this->app->handle($request);
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString('id="group_persons_list"', $body);
            $this->assertStringNotContainsString('id="person_add"', $body);
            $this->assertStringNotContainsString('name="members[]" value=""', $body);
            $this->login->logOut();

            //a role reading every member, without staff status
            $this->grantToRole(\Galette\Access\Roles::MEMBER, ['member:read', 'group:read', 'group:edit']);
            $mdata = $this->dataAdherentOne();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $this->assertFalse($this->login->isStaff());
            $test_response = $this->app->handle($request);
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString('id="person_add"', $body);
            $this->assertStringContainsString('name="members[]" value=""', $body);

            //managers are changed only with member:manage on the group
            $this->assertStringNotContainsString('name="managers[]"', $body);
            $member_one = $this->getMemberOne();
            $member_two = $this->getMemberTwo();
            //a manager stays so, but can become a member as well
            $this->assertMatchesRegularExpression('/id="person_role_' . $member_one->id . '_member"[^>]+disabled/', $body);
            $this->assertDoesNotMatchRegularExpression('/id="person_role_' . $member_one->id . '_both"[^>]+disabled/', $body);
            $this->assertStringNotContainsString('button person-remove"', $body);
            $test_response = $this->app->handle(
                $this->createRequest('ajaxGroupMembers', [], 'POST')->withParsedBody([
                    'id_adh' => [(string)$member_two->id],
                    'id_group' => (string)$group->getId(),
                    'role' => 'both'
                ])
            );
            $this->expectOK($test_response);
            $added = (string)$test_response->getBody();
            $this->assertStringContainsString('data-role="member"', $added);
            $this->assertStringNotContainsString('name="managers[]"', $added);
            $post = $this->createRequest('doEditGroup', ['id' => (string)$group->getId()], 'POST')
                ->withParsedBody([
                    'group_name' => 'Managed by member one',
                    'parent_group' => '',
                    'managers' => ['', (string)$member_two->id],
                    'members' => ['', (string)$member_two->id]
                ]);
            $test_response = $this->app->handle($post);
            $this->assertSame(301, $test_response->getStatusCode());
            $this->flash_data = [];
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                'Trying to change managers of group ' . $group->getId() . ' without appropriate permissions'
            );
            $stored = $this->container->make(\Galette\Entity\Group::class, ['args' => $group->getId()]);
            $this->assertSame(
                [(int)$member_one->id],
                array_map(fn($m) => (int)$m->id, $stored->getManagers())
            );
            $this->assertSame(
                [(int)$member_two->id],
                array_map(fn($m) => (int)$m->id, $stored->getMembers())
            );

            $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:manage');
            $test_response = $this->app->handle($request);
            $this->expectOK($test_response);
            $this->assertStringContainsString('name="managers[]" value=""', (string)$test_response->getBody());
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MANAGER, ['group:edit', 'member:manage']);
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, ['member:read', 'group:read', 'group:edit']);
            $this->login->logOut();
        }
    }
}
