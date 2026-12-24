<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Repository;

use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Safe\DateTime;

/**
 * Transactions repository tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Transactions extends GaletteTestCase
{
    protected int $seed = 20230328103438;
    private \Galette\Entity\Transaction $transaction;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $this->transaction = $this->container->make(\Galette\Entity\Transaction::class);

        $this->adh = $this->container->make(\Galette\Entity\Adherent::class);
    }

    /**
     * Create test transactions in database
     */
    private function createTransaction(): void
    {
        $date = new DateTime();
        $data = [
            'id_adh' => $this->adh->id,
            'trans_date' => $date->format('Y-m-d'),
            'trans_amount' => 92,
            'trans_desc' => 'FAKER' . $this->seed
        ];

        $this->transaction = $this->container->make(\Galette\Entity\Transaction::class);
        $check = $this->transaction->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $this->transaction->store($this->history);
        $this->assertTrue($store);
    }

    /**
     * Test dispatched amounts and member names of listed transactions are known without queries per row
     */
    public function testListData(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->createTransaction();
        $this->createContrib(array_merge(
            $this->getContribData(),
            ['trans_id' => $this->transaction->id, 'montant_cotis' => 30]
        ));

        $transactions = $this->container->make(\Galette\Repository\Transactions::class);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(1, $list);

        $listed = [];
        $this->assertSame(
            0,
            $this->countQueries(
                function () use ($list, &$listed): void {
                    foreach ($list as $transaction) {
                        $listed[] = [$transaction->getDispatchedAmount(), $transaction->getMissingAmount(), $transaction->getMemberName()];
                    }
                },
                PREFIX_DB
            )
        );

        $fresh = $this->container->make(\Galette\Entity\Transaction::class, ['args' => (int)$this->transaction->id]);
        $this->assertSame(
            [[30.0, 62.0, \Galette\Entity\Adherent::getSName($this->zdb, (int)$this->adh->id)]],
            $listed
        );
        $this->assertSame([$fresh->getDispatchedAmount(), $fresh->getMissingAmount()], array_slice($listed[0], 0, 2));

        //reloading drops the list data; a donation has no period to overlap
        $this->createContrib(array_merge(
            $this->getContribData(),
            ['trans_id' => $this->transaction->id, 'montant_cotis' => 20, 'id_type_cotis' => 5]
        ));
        $transaction = reset($list);
        $this->assertTrue($transaction->load((int)$this->transaction->id));
        $this->assertSame(50.0, $transaction->getDispatchedAmount());

        //outdated list data is not used to check the amount
        $transaction->setListData(0, '');
        $this->assertSame(
            ['- Sum of all contributions exceed corresponding transaction amount.'],
            $transaction->check(['trans_amount' => 10], [], [])
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a transaction');

        //nor to remove attached contributions
        $transaction = $this->container->make(\Galette\Entity\Transaction::class, ['args' => (int)$this->transaction->id]);
        $transaction->setListData(0, '');
        $this->assertTrue($transaction->remove($this->history));
        $select = $this->zdb->select(\Galette\Entity\Contribution::TABLE);
        $select->where(['trans_id' => $this->transaction->id]);
        $this->assertCount(0, $this->zdb->execute($select));
    }

    /**
     * Test getList
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetList(): void
    {
        $this->logSuperAdmin();
        $transactions = $this->container->make(\Galette\Repository\Transactions::class);
        $list = $transactions->getList(as_trans: true, fields: null);

        $this->assertIsArray($list);
        $this->assertCount(0, $list);
        $this->assertSame(0, $transactions->getCount());

        $member2 = $this->getMemberTwo();
        $this->getMemberOne();
        $this->createTransaction();

        $list = $transactions->getList(as_trans: true);
        $this->assertIsArray($list);
        $this->assertCount(1, $list);

        $filters = new \Galette\Filters\TransactionsList($this->preferences);
        $filters->filtre_cotis_adh = $member2->id;
        $transactions = $this->container->make(\Galette\Repository\Transactions::class, ['filters' => $filters]);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(0, $list);

        $filters = new \Galette\Filters\TransactionsList($this->preferences);
        $filters->filtre_cotis_adh = $this->adh->id;
        $transactions = $this->container->make(\Galette\Repository\Transactions::class, ['filters' => $filters]);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(1, $list);

        $filters = new \Galette\Filters\TransactionsList($this->preferences);
        $filters->start_date_filter = $this->transaction->date;
        $transactions = $this->container->make(\Galette\Repository\Transactions::class, ['filters' => $filters]);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(1, $list);

        $odate = new DateTime($this->transaction->date);
        $odate->modify('+10 day');
        $filters = new \Galette\Filters\TransactionsList($this->preferences);
        $filters->start_date_filter = $odate->format('Y-m-d');
        $transactions = $this->container->make(\Galette\Repository\Transactions::class, ['filters' => $filters]);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(0, $list);

        $filters = new \Galette\Filters\TransactionsList($this->preferences);
        $filters->end_date_filter = $this->transaction->date;
        $transactions = $this->container->make(\Galette\Repository\Transactions::class, ['filters' => $filters]);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(1, $list);

        $odate = new DateTime($this->transaction->date);
        $odate->modify('-10 day');
        $filters = new \Galette\Filters\TransactionsList($this->preferences);
        $filters->end_date_filter = $odate->format('Y-m-d');
        $transactions = $this->container->make(\Galette\Repository\Transactions::class, ['filters' => $filters]);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(0, $list);

        //member with a transaction
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'isStaff', 'isAdmin', 'isSuperAdmin'])
            ->getMock();

        $login->method('isLogged')->willReturn(true);
        $login->method('isStaff')->willReturn(false);
        $login->method('isAdmin')->willReturn(false);
        $login->method('isSuperAdmin')->willReturn(false);
        $login->setId(self::notNull($this->adh->id));
        $transactions = $this->container->make(\Galette\Repository\Transactions::class, ['login' => $login]);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(1, $list);

        $filters = new \Galette\Filters\TransactionsList($this->preferences);
        $filters->filtre_cotis_children = self::notNull($this->adh->id);
        $transactions = $this->container->make(\Galette\Repository\Transactions::class, ['login' => $login, 'filters' => $filters]);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(1, $list);

        //member does not have any transaction
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'isStaff', 'isAdmin', 'isSuperAdmin'])
            ->getMock();

        $login->method('isLogged')->willReturn(true);
        $login->method('isStaff')->willReturn(false);
        $login->method('isAdmin')->willReturn(false);
        $login->method('isSuperAdmin')->willReturn(false);
        $login->setId(self::notNull($member2->id));
        $transactions = $this->container->make(\Galette\Repository\Transactions::class, ['login' => $login]);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(0, $list);

        //cannot load another simple member's transactions
        $filters = new \Galette\Filters\TransactionsList($this->preferences);
        $filters->filtre_cotis_adh = $this->adh->id;
        $transactions = $this->container->make(\Galette\Repository\Transactions::class, ['login' => $login, 'filters' => $filters]);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(0, $list);
        $this->expectLogEntry(\Analog\Analog::WARNING, "Trying to display transactions for member #{$this->adh->id} without appropriate ACLs");
    }

    /**
     * Test getList as a group manager
     */
    public function testGetListAsGroupManager(): void
    {
        $this->logSuperAdmin();

        //two transactions for first member
        $member_one = $this->getMemberOne();
        $this->createTransaction();
        $this->createTransaction();

        //one transaction for second member, that will manage groups
        $member_two = $this->getMemberTwo();
        $this->createTransaction();

        //as admin, all transactions are listed and counted
        $transactions = $this->container->make(\Galette\Repository\Transactions::class);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(3, $list);
        $this->assertSame(3, $transactions->getCount());

        //second member manages two groups, first member is part of both of them
        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        $g2 = $this->container->make(\Galette\Entity\Group::class);
        $g2->setName('Group 2');
        $this->assertTrue($g2->store());
        $this->assertTrue($g2->setManagers([$member_two]));
        $this->assertTrue($g2->setMembers([$member_one]));

        $this->login->logOut();

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager());

        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:read');

        //group manager only sees its own transactions
        $transactions = $this->container->make(\Galette\Repository\Transactions::class);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(1, $list);
        $this->assertSame(1, $transactions->getCount());

        //let groups managers see their groups members transactions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:read');

        //first member is part of two managed groups, its transactions are listed only once
        $transactions = $this->container->make(\Galette\Repository\Transactions::class);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(3, $list);
        $this->assertSame(3, $transactions->getCount());

        //count is required for pagination to work
        $filters = new \Galette\Filters\TransactionsList($this->preferences);
        $filters->show = 2;
        $transactions = $this->container->make(\Galette\Repository\Transactions::class, ['filters' => $filters]);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(2, $list);
        $this->assertSame(3, $transactions->getCount());
        $this->assertSame(2, $filters->pages);

        $filters->current_page = 2;
        $transactions = $this->container->make(\Galette\Repository\Transactions::class, ['filters' => $filters]);
        $list = $transactions->getList(as_trans: true);
        $this->assertCount(1, $list);
        $this->assertSame(3, $transactions->getCount());

        //reset
        $this->assertTrue($this->preferences->store());
    }

    /**
     * Test a failure while building the where clause is not ignored,
     * the list would not be restricted to allowed members otherwise
     */
    public function testGetListWhereFailure(): void
    {
        $this->logSuperAdmin();
        $filters = new class ($this->preferences) extends \Galette\Filters\TransactionsList {
            /**
             * Return an invalid start date
             *
             * @param string $name name of the property we want to retrieve
             */
            public function __get(string $name): mixed
            {
                return match ($name) {
                    'rstart_date_filter' => 'not a date',
                    default => parent::__get($name),
                };
            }
        };
        $transactions = $this->container->make(\Galette\Repository\Transactions::class, ['filters' => $filters]);

        $thrown = null;
        try {
            $transactions->getList(as_trans: true);
        } catch (\Exception $e) {
            $thrown = $e;
        }
        $this->assertInstanceOf(\Exception::class, $thrown);
        $this->assertStringContainsString('not a date', $thrown->getMessage());

        $this->expectLogEntry(\Analog\Analog::WARNING, \Galette\Repository\Transactions::class . '::buildWhereClause');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Cannot build SELECT clause for transactions');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Cannot list transactions');
    }

    /**
     * Test remove
     */
    public function testRemove(): void
    {
        $this->logSuperAdmin();
        $transactions = $this->container->make(\Galette\Repository\Transactions::class);

        $this->getMemberOne();
        $this->createTransaction();

        $list = $transactions->getList(as_trans: true);
        $this->assertCount(1, $list);

        $this->assertTrue($transactions->remove(self::notNull($this->transaction->id), $this->history));

        $list = $transactions->getList(as_trans: true);
        $this->assertCount(0, $list);
    }

    /**
     * Test a crafted array selection cannot inject SQL nor remove anything
     */
    public function testRemoveArrayInjection(): void
    {
        $this->logSuperAdmin();
        $transactions = $this->container->make(\Galette\Repository\Transactions::class);

        $this->getMemberOne();
        $this->createTransaction();
        $this->assertCount(1, $transactions->getList(as_trans: true));

        //a crafted array element is dropped: nothing removed, no SQL injected
        $this->assertFalse($transactions->remove([['(SELECT 525252)' => 'literal']], $this->history)); //@phpstan-ignore argument.type
        $this->assertStringNotContainsString('(SELECT 525252)', $this->zdb->query_string);
        $this->assertCount(1, $transactions->getList(as_trans: true));
    }
}
