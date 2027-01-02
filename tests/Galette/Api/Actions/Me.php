<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Api\Actions;

use Galette\Entity\Adherent;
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
        $this->assertSame($member->login, $body['data']['username']);
        $this->assertSame('Durand', $body['data']['family_name']);
        $this->assertSame('René', $body['data']['given_name']);
        //as OpenID Connect claims are
        $this->assertSame('en-US', $body['data']['locale']);
        $this->assertSame(
            [
                'formatted' => "66, boulevard De Oliveira\n39 069 Martel\nCaribbean\nAntarctique",
                'street_address' => '66, boulevard De Oliveira',
                'locality' => 'Martel',
                'region' => 'Caribbean',
                'postal_code' => '39 069',
                'country' => 'Antarctique'
            ],
            $body['data']['address']
        );
        $this->assertSame(
            ['id' => Adherent::NC, 'label' => 'Unspecified', 'translated_label' => 'Unspecified'],
            $body['data']['gender']
        );
        $this->assertSame([], $body['data']['parents']);
        //booleans are never null
        $this->assertTrue($body['data']['publicly_listed']);
        //former names are gone
        foreach (['name', 'surname', 'login', 'language', 'town', 'zipcode', 'parent', 'appears_in_list'] as $former) {
            $this->assertArrayNotHasKey($former, $body['data']);
        }
        $this->assertSame('meunier.josephine' . $this->seed . '@ledoux.com', $body['data']['email']);
        //password is never sent, staff only fields are not shown to the member
        $this->assertArrayNotHasKey('password', $body['data']);
        $this->assertArrayNotHasKey('mdp_adh', $body['data']);
        $this->assertArrayNotHasKey('status', $body['data']);
        $this->assertArrayNotHasKey('admin', $body['data']);

        $stored = self::notNull(\Galette\Entity\ApiToken::findByToken($this->zdb, $token));
        $this->assertSame(
            [
                'id' => $stored->getId(),
                'name' => 'Tests',
                'scopes' => ['read'],
                'expires_at' => null
            ],
            $body['meta']['token']
        );
        $this->assertSame(['token', 'roles', 'permissions'], array_keys($body['meta']));

        //the same moment, whatever the time zone it is given in
        $expiration = new DateTimeImmutable('2090-07-01 12:00:00', new \DateTimeZone('Pacific/Auckland'));
        $token = $this->createToken((int)$member->id, expiration: $expiration);
        $sent = $this->decode($this->apiRequest('/me', $token))['meta']['token']['expires_at'];
        $this->assertMatchesRegularExpression('/T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $sent);
        $this->assertSame($expiration->getTimestamp(), (new DateTimeImmutable($sent))->getTimestamp());
    }

    /**
     * Members always know the state of their own dues, staff only fields elsewhere
     */
    public function testMeDues(): void
    {
        $this->buildApi();
        $member = $this->getMemberOne();
        $token = $this->createToken((int)$member->id);

        //never contributed
        $body = $this->decode($this->apiRequest('/me', $token));
        $this->assertArrayHasKey('due_date', $body['data']);
        $this->assertNull($body['data']['due_date']);
        $this->assertFalse($body['data']['dues_exempt']);

        $update = $this->zdb->update(Adherent::TABLE);
        $update->set(['date_echeance' => '2026-12-31', 'bool_exempt_adh' => true]);
        $update->where([Adherent::PK => $member->id]);
        $this->zdb->execute($update);

        $body = $this->decode($this->apiRequest('/me', $token));
        $this->assertSame('2026-12-31', $body['data']['due_date']);
        $this->assertTrue($body['data']['dues_exempt']);

        //other endpoints follow the configured visibility
        $body = $this->decode($this->apiRequest('/members/' . $member->id, $token));
        $this->assertArrayNotHasKey('due_date', $body['data']);
        $this->assertArrayNotHasKey('dues_exempt', $body['data']);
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

    /**
     * Get what /me tells about the rights of a member
     *
     * @param int $id Member id
     *
     * @return array{0: list<string>, 1: array<string, string>} Roles, and scope of each permission
     */
    private function getRights(int $id): array
    {
        $this->login->logOut();
        $meta = $this->decode($this->apiRequest('/me', $this->createToken($id)))['meta'];
        return [$meta['roles'], array_column($meta['permissions'], 'scope', 'name')];
    }

    /**
     * Roles and permissions of the token owner tell what an application can offer
     */
    public function testRolesAndPermissions(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();

        //a simple member only reads what they own, which needs no permission
        [$roles, $permissions] = $this->getRights((int)$two->id);
        $this->assertSame([], $roles);
        foreach (['member:read', 'contribution:read', 'transaction:read', 'group:read'] as $name) {
            $this->assertArrayNotHasKey($name, $permissions);
        }

        $this->logGroupManager();
        [$roles, $permissions] = $this->getRights((int)$one->id);
        $this->assertSame(['groupmanager'], $roles);
        $this->assertSame('groups', $permissions['member:read']);
        $this->assertSame('groups', $permissions['group:read']);
        $this->assertArrayNotHasKey('contribution:read', $permissions);
        $this->assertArrayNotHasKey('member:delete', $permissions);

        //as the OpenID Connect claim: staff members still are managers of their groups
        $staff = $this->getStaffMember($one);
        [$roles, $permissions] = $this->getRights((int)$staff->id);
        $this->assertSame(['staff', 'groupmanager'], $roles);
        foreach (['member:read', 'contribution:read', 'transaction:read', 'group:read'] as $name) {
            $this->assertSame('all', $permissions[$name]);
        }
        $this->assertArrayNotHasKey('role:manage', $permissions);

        $admin = $this->getAdminMember($two);
        [$roles, $permissions] = $this->getRights((int)$admin->id);
        $this->assertSame(['admin'], $roles);
        $this->assertSame(['all'], array_values(array_unique($permissions)));
        //known permissions only, the ones of plugins included
        $all = array_keys($this->api_container->get(\Galette\Access\Permissions::class)->getAll());
        $this->assertSame([], array_diff(array_keys($permissions), $all));
        foreach (['member:read', 'role:manage', 'api:manage', 'plugin1:manage'] as $name) {
            $this->assertArrayHasKey($name, $permissions);
        }
    }
}
