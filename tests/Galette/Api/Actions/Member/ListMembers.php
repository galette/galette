<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Api\Actions\Member;

use Galette\Tests\GaletteApiTestCase;

/**
 * API members list tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ListMembers extends GaletteApiTestCase
{
    protected int $seed = 20261217121500;

    /**
     * Get ids of listed members
     *
     * @param array<string, mixed> $body Decoded response
     *
     * @return array<int>
     */
    private function getIds(array $body): array
    {
        $this->assertIsArray($body['data']);
        $ids = array_map(fn(array $member): int => $member['id'], $body['data']);
        sort($ids);
        return $ids;
    }

    /**
     * Get ids of all members, in database
     *
     * @return array<int>
     */
    private function getAllIds(): array
    {
        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $select->columns([\Galette\Entity\Adherent::PK]);
        $ids = [];
        foreach ($this->zdb->execute($select) as $row) {
            $ids[] = (int)$row->{\Galette\Entity\Adherent::PK};
        }
        sort($ids);
        return $ids;
    }

    /**
     * Members cannot list other members
     */
    public function testMemberRefused(): void
    {
        $this->buildApi();
        $token = $this->createToken((int)$this->getMemberOne()->id);

        $problem = $this->assertProblem($this->apiRequest('/members', $token), 403);
        $this->assertSame('You are not allowed to list members.', $problem['detail']);
    }

    /**
     * Staff members list everyone, paginated and filtered
     */
    public function testStaffList(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();
        $staff = $this->getStaffMember($one);
        $token = $this->createToken((int)$staff->id);

        $all = $this->getAllIds();
        $this->assertContains((int)$one->id, $all);
        $this->assertContains((int)$two->id, $all);

        $body = $this->decode($this->apiRequest('/members', $token));
        $this->assertSame($all, $this->getIds($body));
        $this->assertSame(['total' => count($all), 'page' => 1, 'per_page' => 20], $body['meta']);
        //staff see staff fields, never passwords
        $this->assertArrayHasKey('status', $body['data'][0]);
        $this->assertArrayNotHasKey('mdp_adh', $body['data'][0]);

        $body = $this->decode($this->apiRequest('/members', $token, query: ['per_page' => '1', 'page' => '2']));
        $this->assertCount(1, $body['data']);
        $this->assertSame(['total' => count($all), 'page' => 2, 'per_page' => 1], $body['meta']);

        $body = $this->decode($this->apiRequest('/members', $token, query: ['q' => 'Hoarau']));
        $this->assertSame([(int)$two->id], $this->getIds($body));
    }

    /**
     * Invalid pagination is refused
     */
    public function testInvalidPagination(): void
    {
        $this->buildApi();
        $staff = $this->getStaffMember($this->getMemberOne());
        $token = $this->createToken((int)$staff->id);

        foreach ([['page' => '0'], ['page' => 'abc'], ['per_page' => '0'], ['per_page' => '101']] as $query) {
            $this->assertProblem($this->apiRequest('/members', $token, query: $query), 400);
        }
    }

    /**
     * Groups managers list themselves and the members of their groups
     */
    public function testGroupManagerList(): void
    {
        $this->buildApi();
        $group = $this->logGroupManager();
        $this->login->logOut();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();
        $token = $this->createToken((int)$one->id);

        $body = $this->decode($this->apiRequest('/members', $token));
        $this->assertSame([(int)$one->id], $this->getIds($body));

        $this->assertTrue($group->setMembers([$two]));
        $body = $this->decode($this->apiRequest('/members', $token));
        $this->assertSame([(int)$one->id, (int)$two->id], $this->getIds($body));
    }
}
