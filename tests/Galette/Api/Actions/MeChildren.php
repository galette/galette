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

/**
 * API token owner children tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MeChildren extends GaletteApiTestCase
{
    protected int $seed = 20261220100000;

    /**
     * Create a member, attached to a parent
     *
     * @param string $name    Name
     * @param string $surname Surname
     * @param int    $parent  Parent identifier
     */
    private function createChild(string $name, string $surname, int $parent): Adherent
    {
        $data = $this->dataAdherentTwo();
        $data['nom_adh'] = $name;
        $data['prenom_adh'] = $surname;
        $data['login_adh'] = strtolower($name) . $this->seed;
        $data['email_adh'] = strtolower($name) . $this->seed . '@example.com';
        $child = $this->createMember($data);
        $this->attach($child, $parent);
        return $child;
    }

    /**
     * Attach a member to a parent
     *
     * @param Adherent $child  Child
     * @param int      $parent Parent identifier
     */
    private function attach(Adherent $child, int $parent): void
    {
        $this->zdb->dbal->insert(
            PREFIX_DB . Adherent::PARENTS_TABLE,
            [
                Adherent::PK => (int)$child->id,
                'id_parent' => $parent,
                'creation_date' => date('Y-m-d H:i:s')
            ]
        );
    }

    /**
     * Identifiers of listed members, in their order
     *
     * @param array<string, mixed> $body Decoded body
     *
     * @return list<int>
     */
    private function getIds(array $body): array
    {
        return array_values(array_map(fn(array $entry): int => $entry['id'], $body['data']));
    }

    /**
     * Parents get their children by name, nobody else's; children get neither their parent nor siblings
     */
    public function testChildren(): void
    {
        $this->buildApi();
        $parent = $this->getMemberOne();
        $token = $this->createToken((int)$parent->id);

        //no child yet
        $response = $this->apiRequest('/me/children', $token);
        $this->assertSame(200, $response->getStatusCode());
        $body = $this->decode($response);
        $this->assertSame([], $body['data']);
        $this->assertSame(['total' => 0, 'page' => 1, 'per_page' => 20], $body['meta']);

        $lucas = $this->getMemberTwo();
        $this->attach($lucas, (int)$parent->id);
        $anne = $this->createChild('Hoarau', 'Anne', (int)$parent->id);
        $zoe = $this->createChild('Bernard', 'Zoé', (int)$parent->id);
        //child of another member
        $other = $this->createChild('Aubert', 'Paul', (int)$zoe->id);

        $body = $this->decode($this->apiRequest('/me/children', $token));
        $this->assertSame([(int)$zoe->id, (int)$anne->id, (int)$lucas->id], $this->getIds($body));
        $this->assertSame(['total' => 3, 'page' => 1, 'per_page' => 20], $body['meta']);
        $this->assertSame('Hoarau', $body['data'][1]['family_name']);
        $this->assertSame('Anne', $body['data'][1]['given_name']);
        //each child tells whether the token owner can change it
        $this->assertSame([true, true, true], array_column($body['data'], 'can_edit'));
        $update = $this->zdb->update(Adherent::PARENTS_TABLE);
        $update->set(['can_edit' => false])->where([Adherent::PK => (int)$anne->id, 'id_parent' => (int)$parent->id]);
        $this->zdb->execute($update);
        $this->assertSame(
            [true, false, true],
            array_column($this->decode($this->apiRequest('/me/children', $token))['data'], 'can_edit')
        );
        $update->set(['can_edit' => true]);
        $this->zdb->execute($update);
        //parents are always told
        $this->assertSame([['id' => (int)$parent->id]], $body['data'][1]['parents']);
        $this->attach($anne, (int)$zoe->id);
        $both = [(int)$parent->id, (int)$zoe->id];
        sort($both);
        $this->assertSame(
            array_map(static fn(int $id): array => ['id' => $id], $both),
            $this->decode($this->apiRequest('/me/children', $token))['data'][1]['parents']
        );
        $delete = $this->zdb->delete(Adherent::PARENTS_TABLE);
        $delete->where([Adherent::PK => (int)$anne->id, 'id_parent' => (int)$zoe->id]);
        $this->zdb->execute($delete);
        //fields are those the token owner sees
        $this->assertArrayNotHasKey('status', $body['data'][1]);
        $this->assertArrayNotHasKey('password', $body['data'][1]);

        //children get neither their parent nor their siblings
        $body = $this->decode($this->apiRequest('/me/children', $this->createToken((int)$lucas->id)));
        $this->assertSame([], $body['data']);
        $this->assertSame(0, $body['meta']['total']);

        //a child may be a parent as well
        $body = $this->decode($this->apiRequest('/me/children', $this->createToken((int)$zoe->id)));
        $this->assertSame([(int)$other->id], $this->getIds($body));
    }

    /**
     * Parents always know the state of the dues of their children, as on their cards
     */
    public function testChildrenDues(): void
    {
        $this->buildApi();
        $parent = $this->getMemberOne();
        $token = $this->createToken((int)$parent->id);
        $child = $this->getMemberTwo();
        $this->attach($child, (int)$parent->id);

        //never contributed
        $body = $this->decode($this->apiRequest('/me/children', $token));
        $this->assertArrayHasKey('due_date', $body['data'][0]);
        $this->assertNull($body['data'][0]['due_date']);
        $this->assertFalse($body['data'][0]['dues_exempt']);

        $update = $this->zdb->update(Adherent::TABLE);
        $update->set(['date_echeance' => '2026-12-31', 'bool_exempt_adh' => true]);
        $update->where([Adherent::PK => $child->id]);
        $this->zdb->execute($update);

        $body = $this->decode($this->apiRequest('/me/children', $token));
        $this->assertSame('2026-12-31', $body['data'][0]['due_date']);
        $this->assertTrue($body['data'][0]['dues_exempt']);

        //hidden by the configuration of the fields
        $body = $this->decode($this->apiRequest('/members/' . $child->id, $token));
        $this->assertArrayNotHasKey('due_date', $body['data']);
        $this->assertArrayNotHasKey('dues_exempt', $body['data']);
    }

    /**
     * Children are listed page by page
     */
    public function testChildrenPages(): void
    {
        $this->buildApi();
        $parent = $this->getMemberOne();
        $token = $this->createToken((int)$parent->id);
        $lucas = $this->getMemberTwo();
        $this->attach($lucas, (int)$parent->id);
        $anne = $this->createChild('Hoarau', 'Anne', (int)$parent->id);
        $zoe = $this->createChild('Bernard', 'Zoé', (int)$parent->id);

        $body = $this->decode($this->apiRequest('/me/children', $token, query: ['per_page' => '2']));
        $this->assertSame([(int)$zoe->id, (int)$anne->id], $this->getIds($body));
        $this->assertSame(['total' => 3, 'page' => 1, 'per_page' => 2], $body['meta']);

        $query = ['per_page' => '2', 'page' => '2'];
        $body = $this->decode($this->apiRequest('/me/children', $token, query: $query));
        $this->assertSame([(int)$lucas->id], $this->getIds($body));
        $this->assertSame(['total' => 3, 'page' => 2, 'per_page' => 2], $body['meta']);

        //past the last page
        $query = ['per_page' => '2', 'page' => '3'];
        $body = $this->decode($this->apiRequest('/me/children', $token, query: $query));
        $this->assertSame([], $body['data']);
        $this->assertSame(['total' => 3, 'page' => 3, 'per_page' => 2], $body['meta']);

        $this->assertProblem($this->apiRequest('/me/children', $token, query: ['per_page' => '0']), 400);
        $this->assertProblem($this->apiRequest('/me/children', $token, query: ['page' => 'x']), 400);
    }
}
