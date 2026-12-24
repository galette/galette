<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Repository;

use Galette\Tests\GaletteTestCase;
use Safe\DateTime;

/**
 * Scheduled payments repository tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ScheduledPayments extends GaletteTestCase
{
    protected int $seed = 20240407181603;

    /**
     * Test contributions of listed scheduled payments are loaded at once
     */
    public function testListData(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->createContribution();
        $this->contrib->payment_type = \Galette\Entity\PaymentType::SCHEDULED;
        $this->assertTrue($this->contrib->store());
        foreach ([10.0, 25.0] as $amount) {
            $scheduledPayment = $this->container->make(\Galette\Entity\ScheduledPayment::class);
            $this->assertTrue($scheduledPayment->check([
                \Galette\Entity\Contribution::PK => $this->contrib->id,
                'id_paymenttype' => \Galette\Entity\PaymentType::CASH,
                'scheduled_date' => date('Y-m-d'),
                'comment' => 'FAKER' . $this->seed,
                'amount' => $amount
            ]));
            $this->assertTrue($scheduledPayment->store());
        }

        $scheduledPayments = $this->container->make(\Galette\Repository\ScheduledPayments::class);
        $list = [];
        $this->assertSame(
            //list, count and sum queries, then one for all listed contributions
            4,
            $this->countQueries(
                function () use ($scheduledPayments, &$list): void {
                    $list = $scheduledPayments->getList(as_object: true);
                },
                PREFIX_DB . \Galette\Entity\Contribution::TABLE
            )
        );
        $this->assertCount(2, $list);

        $listed = [];
        $this->assertSame(
            0,
            $this->countQueries(
                function () use ($list, &$listed): void {
                    foreach ($list as $scheduled) {
                        $contribution = $scheduled->getContribution();
                        $listed[] = [$contribution->id, $contribution->getMemberName(), $contribution->hasSchedule(), $contribution->isScheduleFullyAllocated()];
                    }
                },
                PREFIX_DB
            )
        );

        $fresh = $this->container->make(\Galette\Entity\Contribution::class, ['args' => (int)$this->contrib->id]);
        $expected = [$fresh->id, \Galette\Entity\Adherent::getSName($this->zdb, (int)$this->adh->id), $fresh->hasSchedule(), $fresh->isScheduleFullyAllocated()];
        $this->assertSame([$expected, $expected], $listed);

        //reloading reads the contribution again
        $update = $this->zdb->update(\Galette\Entity\Contribution::TABLE);
        $update->set(['montant_cotis' => 35])->where([\Galette\Entity\Contribution::PK => $this->contrib->id]);
        $this->zdb->execute($update);
        $scheduled = reset($list);
        $this->assertTrue($scheduled->load((int)$scheduled->getId()));
        $this->assertSame(35.0, $scheduled->getContribution()->amount);
    }

    /**
     * Test getList
     */
    public function testGetList(): void
    {
        $this->logSuperAdmin();
        $scheduledPayments = $this->container->make(\Galette\Repository\ScheduledPayments::class);

        $list = $scheduledPayments->getList(as_object: true, fields: null);
        $this->assertCount(0, $list);
        $this->assertSame(0, $scheduledPayments->getCount());
        $this->assertSame(0.0, $scheduledPayments->getSum());

        //create contribution, and associated scheduled payments
        $this->logSuperAdmin();
        $this->getMemberOne();
        //create contribution for member
        $this->createContribution();

        $scheduledPayment = $this->container->make(\Galette\Entity\ScheduledPayment::class);
        $now = new DateTime();

        $data = [
            \Galette\Entity\Contribution::PK => $this->contrib->id,
            'id_paymenttype' => \Galette\Entity\PaymentType::CASH,
            'scheduled_date' => $now->format('Y-m-d'),
            'comment' => 'FAKER' . $this->seed,
            'amount' => 10.0,
            'paid' => true
        ];
        $this->contrib->payment_type = \Galette\Entity\PaymentType::SCHEDULED;
        $this->assertTrue($this->contrib->store());
        $this->assertSame([], $this->contrib->getErrors());

        $check = $scheduledPayment->check($data);
        if (count($scheduledPayment->getErrors())) {
            var_dump($scheduledPayment->getErrors());
        }
        $this->assertTrue($check);
        $this->assertTrue($scheduledPayment->store());

        $scheduledPayment = $this->container->make(\Galette\Entity\ScheduledPayment::class);
        $scheduled_date = $now->modify('+1 month');
        $data['scheduled_date'] = $scheduled_date->format('Y-m-d');
        $data['amount'] = 25.0;
        $data['paid'] = false;
        $data['id_paymenttype'] = \Galette\Entity\PaymentType::CREDITCARD;
        $check = $scheduledPayment->check($data);
        if (count($scheduledPayment->getErrors())) {
            var_dump($scheduledPayment->getErrors());
        }
        $this->assertTrue($check);
        $this->assertTrue($scheduledPayment->store());

        $list = $scheduledPayments->getList(as_object: true);
        $this->assertCount(2, $list);
        $this->assertSame(35.0, $scheduledPayments->getSum());

        //filters
        $filters = new \Galette\Filters\ScheduledPaymentsList($this->preferences);
        $filters->from_contribution = $this->contrib->id + 1;
        $scheduledPayments = $this->container->make(\Galette\Repository\ScheduledPayments::class, ['filters' => $filters]);
        $list = $scheduledPayments->getList(as_object: true);
        $this->assertCount(0, $list);

        $filters = new \Galette\Filters\ScheduledPaymentsList($this->preferences);
        $filters->date_field = \Galette\Filters\ScheduledPaymentsList::DATE_SCHEDULED;
        $filters->start_date_filter = $scheduled_date->modify('-1 day')->format('Y-m-d');
        $filters->end_date_filter = $scheduled_date->modify('+1 day')->format('Y-m-d');
        $scheduledPayments = $this->container->make(\Galette\Repository\ScheduledPayments::class, ['filters' => $filters]);
        $list = $scheduledPayments->getList(as_object: true);
        $this->assertCount(1, $list);
        $this->assertSame(25.0, $scheduledPayments->getSum());

        $filters = new \Galette\Filters\ScheduledPaymentsList($this->preferences);
        $filters->payment_type_filter = \Galette\Entity\PaymentType::CASH;
        $scheduledPayments = $this->container->make(\Galette\Repository\ScheduledPayments::class, ['filters' => $filters]);
        $list = $scheduledPayments->getList(as_object: true);
        $this->assertCount(1, $list);
        $this->assertSame(10.0, $scheduledPayments->getSum());

        $filters = new \Galette\Filters\ScheduledPaymentsList($this->preferences);
        $filters->paid = \Galette\Filters\ScheduledPaymentsList::PAID_DC;
        $scheduledPayments = $this->container->make(\Galette\Repository\ScheduledPayments::class, ['filters' => $filters]);
        $list = $scheduledPayments->getList(as_object: true);
        $this->assertCount(2, $list);
        $this->assertSame(35.0, $scheduledPayments->getSum());

        $filters->paid = \Galette\Filters\ScheduledPaymentsList::PAID_YES;
        $scheduledPayments = $this->container->make(\Galette\Repository\ScheduledPayments::class, ['filters' => $filters]);
        $list = $scheduledPayments->getList(as_object: true);
        $this->assertCount(1, $list);
        $this->assertSame(10.0, $scheduledPayments->getSum());

        $filters->paid = \Galette\Filters\ScheduledPaymentsList::PAID_NO;
        $scheduledPayments = $this->container->make(\Galette\Repository\ScheduledPayments::class, ['filters' => $filters]);
        $list = $scheduledPayments->getList(as_object: true);
        $this->assertCount(1, $list);
        $this->assertSame(25.0, $scheduledPayments->getSum());
    }

    /**
     * Test list is restricted to members of the groups permission is granted on
     */
    public function testGetListGroupScope(): void
    {
        //schedule permission is enough to load the contributions of the scheduled payments
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:read');
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'contribution:schedule');
        try {
            $this->logSuperAdmin();
            $member_two = $this->getMemberTwo();
            $this->createContribution();
            $this->contrib->payment_type = \Galette\Entity\PaymentType::SCHEDULED;
            $this->assertTrue($this->contrib->store());

            $scheduledPayment = $this->container->make(\Galette\Entity\ScheduledPayment::class);
            $this->assertTrue($scheduledPayment->check([
                \Galette\Entity\Contribution::PK => $this->contrib->id,
                'id_paymenttype' => \Galette\Entity\PaymentType::CASH,
                'scheduled_date' => (new DateTime())->format('Y-m-d'),
                'comment' => 'FAKER' . $this->seed,
                'amount' => 10.0,
                'paid' => false
            ]));
            $this->assertTrue($scheduledPayment->store());
            $this->login->logOut();

            //member two is not part of a managed group
            $group = $this->logGroupManager();
            $scheduledPayments = $this->container->make(\Galette\Repository\ScheduledPayments::class);
            $this->assertCount(0, $scheduledPayments->getList(as_object: true));

            $this->assertTrue($group->setMembers([$member_two]));
            $scheduledPayments = $this->container->make(\Galette\Repository\ScheduledPayments::class);
            $this->assertCount(1, $scheduledPayments->getList(as_object: true));

            $filters = new \Galette\Filters\ScheduledPaymentsList($this->preferences);
            $filters->member_filter = $member_two->id;
            $scheduledPayments = $this->container->make(\Galette\Repository\ScheduledPayments::class, ['filters' => $filters]);
            $this->assertCount(1, $scheduledPayments->getList(as_object: true));
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:schedule');
            $this->grantToRole(\Galette\Access\Roles::MANAGER, 'contribution:read');
            $this->login->logOut();
        }
    }

    /**
     * Test getArrayList
     */
    public function testGetArrayList(): void
    {
        $this->logSuperAdmin();
        $scheduledPayments = $this->container->make(\Galette\Repository\ScheduledPayments::class);

        $list = $scheduledPayments->getList(as_object: true, fields: null);
        $this->assertCount(0, $list);
        $this->assertSame(0, $scheduledPayments->getCount());
        $this->assertSame(0.0, $scheduledPayments->getSum());

        //create contribution, and associated scheduled payments
        $this->logSuperAdmin();
        $this->getMemberOne();
        //create contribution for member
        $this->createContribution();

        $scheduledPayment = $this->container->make(\Galette\Entity\ScheduledPayment::class);
        $now = new DateTime();

        $data = [
            \Galette\Entity\Contribution::PK => $this->contrib->id,
            'id_paymenttype' => \Galette\Entity\PaymentType::CASH,
            'scheduled_date' => $now->format('Y-m-d'),
            'comment' => 'FAKER' . $this->seed,
            'amount' => 10.0
        ];
        $this->contrib->payment_type = \Galette\Entity\PaymentType::SCHEDULED;
        $this->assertTrue($this->contrib->store());
        $this->assertSame([], $this->contrib->getErrors());

        $check = $scheduledPayment->check($data);
        if (count($scheduledPayment->getErrors())) {
            var_dump($scheduledPayment->getErrors());
        }
        $this->assertTrue($check);
        $this->assertTrue($scheduledPayment->store());
        $id_1 = self::notNull($scheduledPayment->getId());

        $scheduledPayment = $this->container->make(\Galette\Entity\ScheduledPayment::class);
        $scheduled_date = $now->modify('+1 month');
        $data['scheduled_date'] = $scheduled_date->format('Y-m-d');
        $data['amount'] = 25.0;
        $data['id_paymenttype'] = \Galette\Entity\PaymentType::CREDITCARD;
        $check = $scheduledPayment->check($data);
        if (count($scheduledPayment->getErrors())) {
            var_dump($scheduledPayment->getErrors());
        }
        $this->assertTrue($check);
        $this->assertTrue($scheduledPayment->store());
        $id_2 = self::notNull($scheduledPayment->getId());

        $list = $scheduledPayments->getArrayList([$id_1, $id_2], as_object: true);
        $this->assertCount(2, $list);
        $contrib = array_pop($list);
        $this->assertContains($contrib->getId(), [$id_1, $id_2]);

        $list = $scheduledPayments->getArrayList([$id_1, $id_2], as_object: false);
        $this->assertCount(2, $list);
        $contrib = array_pop($list);
        $this->assertContains((int)$contrib[\Galette\Entity\ScheduledPayment::PK], [$id_1, $id_2]);

        //a posted array element must never reach the query as SQL
        $this->assertSame([], $scheduledPayments->getArrayList([['(SELECT 1)' => 'literal']])); //@phpstan-ignore argument.type
        $list = $scheduledPayments->getArrayList([['(SELECT 1)' => 'literal'], $id_1], as_object: true); //@phpstan-ignore argument.type
        $this->assertCount(1, $list);
        $this->assertStringNotContainsString('(SELECT 1)', $this->zdb->query_string);
    }

    /**
     * Test remove
     */
    public function testRemove(): void
    {
        $this->logSuperAdmin();
        $scheduledPayments = $this->container->make(\Galette\Repository\ScheduledPayments::class);

        $list = $scheduledPayments->getList(as_object: true, fields: null);
        $this->assertCount(0, $list);
        $this->assertSame(0, $scheduledPayments->getCount());
        $this->assertSame(0.0, $scheduledPayments->getSum());

        //create contribution, and associated scheduled payments
        $this->logSuperAdmin();
        $this->getMemberOne();
        //create contribution for member
        $this->createContribution();

        $scheduledPayment = $this->container->make(\Galette\Entity\ScheduledPayment::class);
        $now = new DateTime();

        $data = [
            \Galette\Entity\Contribution::PK => $this->contrib->id,
            'id_paymenttype' => \Galette\Entity\PaymentType::CASH,
            'scheduled_date' => $now->format('Y-m-d'),
            'comment' => 'FAKER' . $this->seed,
            'amount' => 10.0
        ];
        $this->contrib->payment_type = \Galette\Entity\PaymentType::SCHEDULED;
        $this->assertTrue($this->contrib->store());
        $this->assertSame([], $this->contrib->getErrors());

        $check = $scheduledPayment->check($data);
        if (count($scheduledPayment->getErrors())) {
            var_dump($scheduledPayment->getErrors());
        }
        $this->assertTrue($check);
        $this->assertTrue($scheduledPayment->store());
        $id_1 = self::notNull($scheduledPayment->getId());

        $scheduledPayment = $this->container->make(\Galette\Entity\ScheduledPayment::class);
        $scheduled_date = $now->modify('+1 month');
        $data['scheduled_date'] = $scheduled_date->format('Y-m-d');
        $data['amount'] = 25.0;
        $data['id_paymenttype'] = \Galette\Entity\PaymentType::CREDITCARD;
        $check = $scheduledPayment->check($data);
        if (count($scheduledPayment->getErrors())) {
            var_dump($scheduledPayment->getErrors());
        }
        $this->assertTrue($check);
        $this->assertTrue($scheduledPayment->store());
        $id_2 = self::notNull($scheduledPayment->getId());

        $list = $scheduledPayments->getList(as_object: true);
        $this->assertCount(2, $list);

        $this->assertTrue($scheduledPayments->remove([$id_1, $id_2], $this->history));

        $list = $scheduledPayments->getList(as_object: true);
        $this->assertCount(0, $list);
    }

    /**
     * Test that a crafted array selection cannot inject SQL nor remove anything
     */
    public function testRemoveArrayInjection(): void
    {
        $this->logSuperAdmin();
        $scheduledPayments = $this->container->make(\Galette\Repository\ScheduledPayments::class);

        //a crafted array element is dropped: remove refuses it, no SQL injected
        $this->assertFalse($scheduledPayments->remove([['(SELECT 313131)' => 'literal']], $this->history)); //@phpstan-ignore argument.type
        $this->assertStringNotContainsString('(SELECT 313131)', $this->zdb->query_string);

        $this->login->logOut();
    }
}
