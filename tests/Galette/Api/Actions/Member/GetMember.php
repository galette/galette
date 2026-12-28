<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Api\Actions\Member;

use Galette\Tests\GaletteApiTestCase;

/**
 * API member tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class GetMember extends GaletteApiTestCase
{
    protected int $seed = 20261217123000;

    /**
     * Members see themselves, and nobody else
     */
    public function testMember(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();
        $token = $this->createToken((int)$one->id);

        $body = $this->decode($this->apiRequest('/members/' . $one->id, $token));
        $this->assertSame($one->id, $body['data']['id']);
        $this->assertArrayNotHasKey('status', $body['data']);

        //existing or not, the same answer
        $problem = $this->assertProblem($this->apiRequest('/members/' . $two->id, $token), 404);
        $this->assertSame('Member not found.', $problem['detail']);
        $this->assertProblem($this->apiRequest('/members/999999', $token), 404);
    }

    /**
     * Staff members see everyone, staff fields included
     */
    public function testStaff(): void
    {
        $this->buildApi();
        $two = $this->getMemberTwo();
        $staff = $this->getStaffMember($this->getMemberOne());
        $token = $this->createToken((int)$staff->id);

        $body = $this->decode($this->apiRequest('/members/' . $two->id, $token));
        $this->assertSame($two->id, $body['data']['id']);
        $this->assertSame('Hoarau', $body['data']['family_name']);
        $this->assertArrayHasKey('status', $body['data']);
        $this->assertArrayNotHasKey('mdp_adh', $body['data']);

        //the last ones are more than databases, then PHP, can hold
        foreach (['999999', '99999999999', str_repeat('9', 23)] as $id) {
            $this->assertProblem($this->apiRequest('/members/' . $id, $token), 404);
        }
    }

    /**
     * Groups managers see the members of their groups
     */
    public function testGroupManager(): void
    {
        $this->buildApi();
        $group = $this->logGroupManager();
        $this->login->logOut();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();
        $token = $this->createToken((int)$one->id);

        $this->assertProblem($this->apiRequest('/members/' . $two->id, $token), 404);
        $this->assertTrue($group->setMembers([$two]));
        $body = $this->decode($this->apiRequest('/members/' . $two->id, $token));
        $this->assertSame($two->id, $body['data']['id']);
    }
}
