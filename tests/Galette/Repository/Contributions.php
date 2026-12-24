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
 * Contributions repository tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Contributions extends GaletteTestCase
{
    protected int $seed = 20230327215258;

    /**
     * Test schedules and member names of listed contributions are known without a query per row
     */
    public function testListData(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->createContribution();
        $scheduled_contrib = $this->contrib;
        $scheduled_contrib->payment_type = \Galette\Entity\PaymentType::SCHEDULED;
        $this->assertTrue($scheduled_contrib->store());
        $scheduled = $this->container->make(\Galette\Entity\ScheduledPayment::class);
        $this->assertTrue($scheduled->check([
            \Galette\Entity\Contribution::PK => $scheduled_contrib->id,
            'id_paymenttype' => \Galette\Entity\PaymentType::CASH,
            'scheduled_date' => date('Y-m-d'),
            'comment' => 'FAKER' . $this->seed
        ]));
        $this->assertTrue($scheduled->store());
        $this->getMemberTwo();
        $this->createContrib(array_merge($this->getContribData(), ['id_adh' => $this->adh->id]));

        $contributions = $this->container->make(\Galette\Repository\Contributions::class);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(2, $list);

        $expected = [];
        $this->assertSame(
            //nothing is looked up row by row
            0,
            $this->countQueries(
                function () use ($list, &$expected): void {
                    foreach ($list as $contribution) {
                        $expected[$contribution->id] = [$contribution->hasSchedule(), $contribution->isScheduleFullyAllocated(), $contribution->getMemberName()];
                    }
                },
                PREFIX_DB
            )
        );
        foreach ($list as $contribution) {
            $this->assertSame(
                [
                    $contribution->id === $scheduled_contrib->id,
                    ($this->container->make(\Galette\Entity\Contribution::class, ['args' => (int)$contribution->id]))->isScheduleFullyAllocated(),
                    \Galette\Entity\Adherent::getSName($this->zdb, self::notNull($contribution->member))
                ],
                $expected[$contribution->id]
            );
        }

        //outdated list data does not allow changing the payment type of a scheduled contribution
        $stale = $this->container->make(\Galette\Entity\Contribution::class, ['args' => (int)$scheduled_contrib->id]);
        $stale->setListData(has_schedule: false, allocated: 0, member_name: '');
        $stale->setPaymentType(\Galette\Entity\PaymentType::CASH);
        $this->assertSame(\Galette\Entity\PaymentType::SCHEDULED, $stale->payment_type);
        $this->assertSame(['Cannot change payment type if there is an attached scheduled payment'], $stale->getErrors());

        //loading another contribution drops the list data
        $listed = array_values(array_filter($list, fn($contribution) => $contribution->id === $scheduled_contrib->id))[0];
        $other = array_values(array_filter($list, fn($contribution) => $contribution->id !== $scheduled_contrib->id))[0];
        $this->assertTrue($listed->load((int)$other->id));
        $this->assertFalse($listed->hasSchedule());
    }

    /**
     * Test getList
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetList(): void
    {
        $this->logSuperAdmin();
        $contributions = $this->container->make(\Galette\Repository\Contributions::class);

        $list = $contributions->getList(as_contrib: true, fields: null);
        $this->assertCount(0, $list);
        $this->assertSame(0, $contributions->getCount());
        $this->assertSame(0.0, $contributions->getSum());
        $member2 = $this->getMemberTwo();
        $this->getMemberOne();
        $this->createContribution();

        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);
        $this->assertSame(92.0, $contributions->getSum());

        //filters
        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->filtre_cotis_adh = $member2->id;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(0, $list);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->filtre_cotis_adh = $this->adh->id;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->max_amount = 90;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(0, $list);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->max_amount = 95;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->start_date_filter = $this->contrib->begin_date;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->start_date_filter = $this->contrib->end_date;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(0, $list);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->date_field = \Galette\Filters\ContributionsList::DATE_END;
        $filters->end_date_filter = $this->contrib->end_date;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->date_field = \Galette\Filters\ContributionsList::DATE_RECORD;
        $filters->start_date_filter = $this->contrib->date;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->date_field = \Galette\Filters\ContributionsList::DATE_RECORD;
        $filters->start_date_filter = $this->contrib->end_date;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(0, $list);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->payment_type_filter = $this->contrib->payment_type;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->contrib_type_filter = self::notNull($this->contrib->type)->id;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);

        //all membership fees, or all donations
        $is_fee = self::notNull($this->contrib->type)->isExtension();
        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->contrib_kind_filter = \Galette\Entity\Contribution::TYPE_FEE;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount($is_fee ? 1 : 0, $list);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->contrib_kind_filter = \Galette\Entity\Contribution::TYPE_DONATION;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount($is_fee ? 0 : 1, $list);

        //create a transaction
        $date = new DateTime();
        $data = [
            'id_adh' => $this->adh->id,
            'trans_date' => $date->format('Y-m-d'),
            'trans_amount' => 92,
            'trans_desc' => 'FAKER' . $this->seed
        ];

        $transaction = $this->container->make(\Galette\Entity\Transaction::class);
        $check = $transaction->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $transaction->store($this->history);
        $this->assertTrue($store);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->from_transaction = false;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->from_transaction = self::notNull($transaction->id);
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(0, $list);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->contrib_type_filter = self::notNull($this->contrib->type)->id;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);

        //member with a contribution
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'isStaff', 'isAdmin', 'isSuperAdmin'])
            ->getMock();

        $login->method('isLogged')->willReturn(true);
        $login->method('isStaff')->willReturn(false);
        $login->method('isAdmin')->willReturn(false);
        $login->method('isSuperAdmin')->willReturn(false);
        $login->setId(self::notNull($this->adh->id));
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['login' => $login]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->date_field = \Galette\Filters\ContributionsList::DATE_END;
        $filters->filtre_cotis_children = self::notNull($this->adh->id);
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['login' => $login, 'filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);

        //member does not have any contribution
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'isStaff', 'isAdmin', 'isSuperAdmin'])
            ->getMock();

        $login->method('isLogged')->willReturn(true);
        $login->method('isStaff')->willReturn(false);
        $login->method('isAdmin')->willReturn(false);
        $login->method('isSuperAdmin')->willReturn(false);
        $login->setId(self::notNull($member2->id));
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['login' => $login]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(0, $list);

        //cannot load another simple member's contribution
        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->filtre_cotis_adh = $this->adh->id;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['login' => $login, 'filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(0, $list);
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            "Trying to display contributions for member #{$this->adh->id} without appropriate ACLs"
        );
    }

    /**
     * Test getList as a group manager
     */
    public function testGetListAsGroupManager(): void
    {
        $this->logSuperAdmin();

        //two contributions for first member
        $member_one = $this->getMemberOne();
        $this->createContribution();
        $data = $this->getContribData();
        $data['id_type_cotis'] = 4; //donation
        $data['montant_cotis'] = 8;
        $this->createContrib($data);

        //one contribution for second member, that will manage groups
        $member_two = $this->getMemberTwo();
        $this->createContribution();

        //as admin, all contributions are listed and counted
        $contributions = $this->container->make(\Galette\Repository\Contributions::class);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(3, $list);
        $this->assertSame(3, $contributions->getCount());
        $this->assertSame(192.0, $contributions->getSum());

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

        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:read');

        //group manager only sees its own contributions
        $contributions = $this->container->make(\Galette\Repository\Contributions::class);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);
        $this->assertSame(1, $contributions->getCount());
        $this->assertSame(92.0, $contributions->getSum());

        //let groups managers see their groups members contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:attach']);

        //first member is part of two managed groups, its contributions are listed only once
        $contributions = $this->container->make(\Galette\Repository\Contributions::class);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(3, $list);
        $this->assertSame(3, $contributions->getCount());
        $this->assertSame(192.0, $contributions->getSum());

        //count is required for pagination to work
        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->show = 2;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(2, $list);
        $this->assertSame(3, $contributions->getCount());
        $this->assertSame(2, $filters->pages);

        $filters->current_page = 2;
        $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);
        $this->assertSame(3, $contributions->getCount());

        //reset
        $this->assertTrue($this->preferences->store());
    }

    /**
     * Test getArrayList
     */
    public function testGetArrayList(): void
    {
        $this->logSuperAdmin();
        $contributions = $this->container->make(\Galette\Repository\Contributions::class);

        $this->getMemberOne();
        $this->createContribution();

        $list = $contributions->getArrayList([$this->contrib->id], as_contrib: true);
        $this->assertCount(1, $list);
        $contrib = array_pop($list);
        $this->assertSame($this->contrib->id, $contrib->id);

        $list = $contributions->getArrayList([$this->contrib->id], as_contrib: false);
        $this->assertCount(1, $list);
        $contrib = array_pop($list);
        $this->assertSame($this->contrib->id, (int)$contrib[\Galette\Entity\Contribution::PK]);

        $this->assertSame([], $contributions->getArrayList([]));

        //a posted array element must never reach the query as SQL
        $this->assertSame([], $contributions->getArrayList([['(SELECT 1)' => 'literal']])); //@phpstan-ignore argument.type
        $list = $contributions->getArrayList([['(SELECT 1)' => 'literal'], $this->contrib->id], as_contrib: true); //@phpstan-ignore argument.type
        $this->assertCount(1, $list);
        $this->assertStringNotContainsString('(SELECT 1)', $this->zdb->query_string);
    }

    /**
     * Test remove
     */
    public function testRemove(): void
    {
        $this->logSuperAdmin();
        $contributions = $this->container->make(\Galette\Repository\Contributions::class);

        $this->getMemberOne();
        $this->createContribution();

        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);

        $this->assertTrue($contributions->remove($this->contrib->id, $this->history));

        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(0, $list);
    }

    /**
     * Test that a crafted array selection cannot inject SQL nor remove anything
     */
    public function testRemoveArrayInjection(): void
    {
        $this->logSuperAdmin();
        $contributions = $this->container->make(\Galette\Repository\Contributions::class);

        $this->getMemberOne();
        $this->createContribution();
        $this->assertCount(1, $contributions->getList(as_contrib: true));

        //a crafted array element is dropped: nothing removed, no SQL injected
        $this->assertFalse($contributions->remove([['(SELECT 424242)' => 'literal']], $this->history)); //@phpstan-ignore argument.type
        $this->assertStringNotContainsString('(SELECT 424242)', $this->zdb->query_string);
        $this->assertCount(1, $contributions->getList(as_contrib: true));

        $this->login->logOut();
    }

    /**
     * Test order by
     *
     * @throws \Throwable
     */
    public function testOrderBy(): void
    {
        $this->logSuperAdmin();
        $contributions = $this->container->make(\Galette\Repository\Contributions::class);

        $list = $contributions->getList(as_contrib: true, fields: null);
        $this->assertCount(0, $list);
        $this->assertSame(0, $contributions->getCount());
        $this->assertSame(0.0, $contributions->getSum());
        $this->getMemberOne();
        $this->createContribution();

        $list = $contributions->getList(as_contrib: true);
        $this->assertCount(1, $list);
        $this->assertSame(92.0, $contributions->getSum());

        $order_fields = [
            \Galette\Filters\ContributionsList::ORDERBY_DATE,
            \Galette\Filters\ContributionsList::ORDERBY_BEGIN_DATE,
            \Galette\Filters\ContributionsList::ORDERBY_END_DATE,
            \Galette\Filters\ContributionsList::ORDERBY_MEMBER,
            \Galette\Filters\ContributionsList::ORDERBY_TYPE,
            \Galette\Filters\ContributionsList::ORDERBY_AMOUNT,
            \Galette\Filters\ContributionsList::ORDERBY_PAYMENT_TYPE,
            \Galette\Filters\ContributionsList::ORDERBY_ID,
        ];

        foreach ($order_fields as $order_field) {
            $filters = new \Galette\Filters\ContributionsList($this->preferences);
            $filters->orderby = $order_field;
            $contributions = $this->container->make(\Galette\Repository\Contributions::class, ['filters' => $filters]);
            $list = $contributions->getList(as_contrib: true);
            $this->assertCount(1, $list);
            $this->assertSame(92.0, $contributions->getSum());
        }
    }
}
