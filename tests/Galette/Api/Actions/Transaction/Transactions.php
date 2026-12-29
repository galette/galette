<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Api\Actions\Transaction;

use Galette\Entity\Adherent;
use Galette\Entity\Transaction;
use Galette\Tests\GaletteApiTestCase;

/**
 * Transactions reading tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Transactions extends GaletteApiTestCase
{
    protected int $seed = 20261217161500;

    /**
     * Create a transaction for a member
     *
     * @param Adherent $member Member
     */
    private function transactionFor(Adherent $member): Transaction
    {
        $this->logSuperAdmin();
        $transaction = $this->container->make(Transaction::class);
        $check = $transaction->check(
            [
                'id_adh' => $member->id,
                'trans_date' => date('Y-m-d'),
                'trans_amount' => 92,
                'payment_type' => 3,
                'trans_desc' => 'FAKER' . $this->seed
            ],
            [],
            []
        );
        $this->assertTrue($check);
        $this->assertTrue($transaction->store($this->history));
        $this->login->logOut();
        return $transaction;
    }

    /**
     * Identifiers of listed entries
     *
     * @param array<string, mixed> $body Decoded body
     *
     * @return list<int>
     */
    private function getIds(array $body): array
    {
        $ids = array_map(fn(array $entry): int => $entry['id'], $body['data']);
        sort($ids);
        return $ids;
    }

    /**
     * Members read their own transactions only
     */
    public function testMember(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();
        $own = $this->transactionFor($one);
        $other = $this->transactionFor($two);
        $token = $this->createToken((int)$one->id);

        $body = $this->decode($this->apiRequest('/transactions', $token));
        $this->assertSame([(int)$own->id], $this->getIds($body));
        $this->assertSame(['total' => 1, 'page' => 1, 'per_page' => 20], $body['meta']);
        $this->assertSame(92.0, (float)$body['data'][0]['amount']);
        $this->assertArrayNotHasKey('description', $body['data'][0]);

        $this->assertProblem(
            $this->apiRequest('/transactions', $token, query: ['member' => (string)$two->id]),
            404
        );

        $body = $this->decode($this->apiRequest('/transactions/' . $own->id, $token));
        $this->assertSame((int)$own->id, $body['data']['id']);
        $problem = $this->assertProblem($this->apiRequest('/transactions/' . $other->id, $token), 404);
        $this->assertSame('Transaction not found.', $problem['detail']);
        $this->assertProblem($this->apiRequest('/transactions/999999', $token), 404);
        $this->assertProblem($this->apiRequest('/transactions/99999999999', $token), 404);
        $this->assertProblem($this->apiRequest('/transactions', $token, query: ['member' => '99999999999']), 400);
    }

    /**
     * Parents also read the transactions of their children
     */
    public function testParent(): void
    {
        $this->buildApi();
        $parent = $this->getMemberOne();
        $child = $this->getMemberTwo();
        $of_child = $this->transactionFor($child);
        $own = $this->transactionFor($parent);
        $token = $this->createToken((int)$parent->id);
        $body = $this->decode($this->apiRequest('/transactions', $token));
        $this->assertSame([(int)$own->id], $this->getIds($body));

        $this->zdb->dbal->insert(
            PREFIX_DB . Adherent::PARENTS_TABLE,
            [
                Adherent::PK => (int)$child->id,
                'id_parent' => (int)$parent->id,
                'creation_date' => date('Y-m-d H:i:s')
            ]
        );
        $body = $this->decode($this->apiRequest('/transactions', $token));
        $this->assertSame([(int)$of_child->id, (int)$own->id], $this->getIds($body));
        $this->assertSame(2, $body['meta']['total']);

        //a single member is still a single member
        $body = $this->decode($this->apiRequest('/transactions', $token, query: ['member' => (string)$parent->id]));
        $this->assertSame([(int)$own->id], $this->getIds($body));

        //children do not read the ones of their parent
        $body = $this->decode($this->apiRequest('/transactions', $this->createToken((int)$child->id)));
        $this->assertSame([(int)$of_child->id], $this->getIds($body));
    }

    /**
     * Staff members read every transaction, staff fields included
     */
    public function testStaff(): void
    {
        $this->buildApi();
        $two = $this->getMemberTwo();
        $other = $this->transactionFor($two);
        $staff = $this->getStaffMember($this->getMemberOne());
        $own = $this->transactionFor($staff);
        $token = $this->createToken((int)$staff->id);

        $body = $this->decode($this->apiRequest('/transactions', $token));
        $this->assertSame([(int)$other->id, (int)$own->id], $this->getIds($body));

        $body = $this->decode($this->apiRequest('/transactions', $token, query: ['member' => (string)$two->id]));
        $this->assertSame([(int)$other->id], $this->getIds($body));

        $body = $this->decode($this->apiRequest('/transactions/' . $other->id, $token));
        $this->assertSame('FAKER' . $this->seed, $body['data']['description']);
        $this->assertSame((int)$two->id, $body['data']['member']['id']);
    }
}
