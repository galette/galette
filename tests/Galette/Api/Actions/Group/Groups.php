<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Api\Actions\Group;

use Galette\Entity\Group;
use Galette\Tests\GaletteApiTestCase;

/**
 * Groups reading tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Groups extends GaletteApiTestCase
{
    protected int $seed = 20261217163000;

    /**
     * Create a group
     *
     * @param string $name   Name
     * @param ?Group $parent Parent group
     */
    private function createGroup(string $name, ?Group $parent = null): Group
    {
        $this->logSuperAdmin();
        $group = $this->container->make(Group::class);
        $group->setName($name);
        if ($parent !== null) {
            $group->setParentGroup(self::notNull($parent->getId()));
        }
        $this->assertTrue($group->store());
        $this->login->logOut();
        return $group;
    }

    /**
     * Names of listed groups
     *
     * @param array<string, mixed> $body Decoded body
     *
     * @return list<string>
     */
    private function getNames(array $body): array
    {
        return array_values(array_map(fn(array $entry): string => $entry['name'], $body['data']));
    }

    /**
     * Staff members read every group
     */
    public function testStaff(): void
    {
        $this->buildApi();
        $parent = $this->createGroup('Board');
        $child = $this->createGroup('Treasury', $parent);
        $staff = $this->getStaffMember($this->getMemberOne());
        $token = $this->createToken((int)$staff->id);

        $body = $this->decode($this->apiRequest('/groups', $token));
        $this->assertSame(['Board', 'Treasury'], $this->getNames($body));
        $this->assertSame(['total' => 2, 'page' => 1, 'per_page' => 20], $body['meta']);

        $body = $this->decode($this->apiRequest('/groups', $token, query: ['per_page' => '1', 'page' => '2']));
        $this->assertSame(['Treasury'], $this->getNames($body));
        $this->assertSame(['total' => 2, 'page' => 2, 'per_page' => 1], $body['meta']);
        $body = $this->decode($this->apiRequest('/groups', $token, query: ['page' => '2']));
        $this->assertSame([], $body['data']);
        $this->assertSame(2, $body['meta']['total']);
        $this->assertProblem($this->apiRequest('/groups', $token, query: ['per_page' => '101']), 400);

        $body = $this->decode($this->apiRequest('/groups/' . $child->getId(), $token));
        $this->assertSame(
            ['id' => $child->getId(), 'name' => 'Treasury', 'parent_id' => $parent->getId()],
            array_intersect_key($body['data'], ['id' => 1, 'name' => 1, 'parent_id' => 1])
        );
        //a point in time comes with its time zone
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/',
            $body['data']['created_at']
        );
        $this->assertArrayNotHasKey('creation_date', $body['data']);
        $this->assertProblem($this->apiRequest('/groups/999999', $token), 404);
        $this->assertProblem($this->apiRequest('/groups/99999999999', $token), 404);
    }

    /**
     * Groups managers read the groups they manage, members none
     */
    public function testManagerAndMember(): void
    {
        $this->buildApi();
        $this->createGroup('Board');
        $managed = $this->logGroupManager();
        $this->login->logOut();

        $token = $this->createToken((int)$this->getMemberOne()->id);
        $body = $this->decode($this->apiRequest('/groups', $token));
        $this->assertSame(['Managed by member one'], $this->getNames($body));
        $body = $this->decode($this->apiRequest('/groups/' . $managed->getId(), $token));
        $this->assertSame($managed->getId(), $body['data']['id']);

        $token = $this->createToken((int)$this->getMemberTwo()->id);
        $this->assertSame([], $this->decode($this->apiRequest('/groups', $token))['data']);
        $problem = $this->assertProblem($this->apiRequest('/groups/' . $managed->getId(), $token), 404);
        $this->assertSame('Group not found.', $problem['detail']);
    }
}
