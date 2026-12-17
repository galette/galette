<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Api\Actions;

use Galette\Tests\GaletteApiTestCase;
use Safe\DateTimeImmutable;

/**
 * API token owner tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Me extends GaletteApiTestCase
{
    protected int $seed = 20261217120000;

    /**
     * Token owner and token are shown, with fields visible to the owner only
     */
    public function testMe(): void
    {
        $this->buildApi();
        $member = $this->getMemberOne();
        $token = $this->createToken((int)$member->id);

        $response = $this->apiRequest('/me', $token);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $body = $this->decode($response);

        $this->assertSame($member->id, $body['data']['id']);
        $this->assertSame($member->login, $body['data']['login']);
        $this->assertSame('Durand', $body['data']['name']);
        $this->assertSame('meunier.josephine' . $this->seed . '@ledoux.com', $body['data']['email']);
        //password is never sent, staff only fields are not shown to the member
        $this->assertArrayNotHasKey('password', $body['data']);
        $this->assertArrayNotHasKey('mdp_adh', $body['data']);
        $this->assertArrayNotHasKey('status', $body['data']);
        $this->assertArrayNotHasKey('admin', $body['data']);

        $stored = self::notNull(\Galette\Entity\ApiToken::findByToken($this->zdb, $token));
        $this->assertSame(
            [
                'token' => [
                    'id' => $stored->getId(),
                    'name' => 'Tests',
                    'scopes' => ['read'],
                    'expiration_date' => null
                ]
            ],
            $body['meta']
        );

        //the same moment, whatever the time zone it is given in
        $expiration = new DateTimeImmutable('2090-07-01 12:00:00', new \DateTimeZone('Pacific/Auckland'));
        $token = $this->createToken((int)$member->id, expiration: $expiration);
        $sent = $this->decode($this->apiRequest('/me', $token))['meta']['token']['expiration_date'];
        $this->assertMatchesRegularExpression('/T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $sent);
        $this->assertSame($expiration->getTimestamp(), (new DateTimeImmutable($sent))->getTimestamp());
    }

    /**
     * Staff members see staff fields of their own
     */
    public function testMeStaff(): void
    {
        $this->buildApi();
        $staff = $this->getStaffMember($this->getMemberOne());
        $token = $this->createToken((int)$staff->id);

        $body = $this->decode($this->apiRequest('/me', $token));
        $this->assertArrayHasKey('status', $body['data']);
    }
}
