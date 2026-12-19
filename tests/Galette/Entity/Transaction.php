<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Entity;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Safe\DateTime;
use Galette\Tests\GaletteTestCase;

/**
 * Transaction tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Transaction extends GaletteTestCase
{
    protected int $seed = 95842354;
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
     * Create test transaction in database
     */
    private function createTransaction(): \Galette\Entity\Transaction
    {
        $date = new DateTime(); // 2020-11-07
        $data = [
            'id_adh' => $this->adh->id,
            'trans_date' => $date->format('Y-m-d'),
            'trans_amount' => 92,
            'trans_desc' => 'FAKER' . $this->seed,
            'type_paiement_trans' => 6,
        ];

        $this->transaction = $this->container->make(\Galette\Entity\Transaction::class, ['login' => $this->login]);
        $check = $this->transaction->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $this->transaction->store($this->history);
        $this->assertTrue($store);

        return $this->transaction;
    }

    /**
     * Test empty transaction
     */
    public function testEmpty(): void
    {
        $this->assertNull($this->transaction->id);
        $this->assertEquals(date('Y-m-d'), $this->transaction->date);
        $this->assertNull($this->transaction->amount);
        $this->assertNull($this->transaction->description);

        $this->assertSame((float)0, $this->transaction->getDispatchedAmount());
        $this->assertSame((float)0, $this->transaction->getMissingAmount());
        $this->assertSame('transaction-normal', $this->transaction->getRowClass());
        $this->assertCount(6, $this->transaction->fields);
        $this->assertArrayHasKey(\Galette\Entity\Transaction::PK, $this->transaction->fields);
        $this->assertArrayHasKey(\Galette\Entity\Adherent::PK, $this->transaction->fields);
        $this->assertArrayHasKey('trans_date', $this->transaction->fields);
        $this->assertArrayHasKey('trans_amount', $this->transaction->fields);
        $this->assertArrayHasKey('trans_desc', $this->transaction->fields);
        $this->assertArrayHasKey('type_paiement_trans', $this->transaction->fields);

        $this->assertEquals(false, $this->transaction->unknown_property); //@phpstan-ignore property.notFound (expected)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Property unknown_property does not exist for transaction'
        );
    }

    /**
     * Test getter and setter special cases
     */
    public function testGetterSetter(): void
    {
        $transaction = $this->transaction;

        //a transaction always belongs to a member
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->assertTrue($transaction->check(['id_adh' => $this->adh->id], [], []));

        //set a bad date
        $data = ['trans_date' => 'mypassword'];
        $expected = ['- Wrong date format (Y-m-d) for Date!'];
        $check = $transaction->check($data, [], []);
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        //set a correct date
        $data = ['trans_date' => '1999-01-01'];
        $check = $transaction->check($data, [], []);
        $this->assertTrue($check);
        $this->assertSame('1999-01-01', $transaction->date);

        //set a bad amount
        $data = ['trans_amount' => 'mypassword'];
        $expected = ['Amount must be a positive number'];
        $check = $transaction->check($data, [], []);
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        //set a correct amount
        $data = ['trans_amount' => 1256];
        $check = $transaction->check($data, ['trans_amount' => 1], []);
        $this->assertTrue($check);
        $this->assertSame(1256.00, $transaction->amount);

        //set a bad description
        $data = ['trans_desc' => 'this is a very long description that should give an error; because the length of transaction description is limited to 150 characters long, even if this is quite hard to find something to write.'];
        $expected = ['- Transaction description must be 150 characters long maximum.'];
        $check = $transaction->check($data, [], []);
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);
        $this->login->logOut();
    }

    /**
     * Test a transaction cannot be stored without member
     */
    public function testMemberRequired(): void
    {
        $data = [
            'trans_date' => (new DateTime())->format('Y-m-d'),
            'trans_amount' => 92,
            'trans_desc' => 'FAKER' . $this->seed,
        ];
        //even when the form does not require it
        $check = $this->transaction->check($data, [], []);
        $this->assertSame(
            [
                sprintf(
                    '- Mandatory field %1$s empty.',
                    '<a href="#id_adh">' . $this->transaction->getFieldLabel('id_adh') . '</a>'
                )
            ],
            $check
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a transaction');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A transaction must belong to a member, check it first');
        $this->transaction->store($this->history);
    }

    /**
     * Test transaction creation
     */
    public function testCreation(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        //create transaction for member
        $this->createTransaction();
        $this->login->logOut();
    }

    /**
     * Test transaction update
     */
    public function testUpdate(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        //create transaction for member
        $this->createTransaction();

        $data = [
            'trans_amount' => 42
        ];
        $check = $this->transaction->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $this->transaction->store($this->history);
        $this->assertTrue($store);

        $transaction = $this->container->make(\Galette\Entity\Transaction::class, ['args' => $this->transaction->id]);
        $this->assertSame(42.00, $transaction->amount);
    }

    /**
     * Test fields labels
     */
    public function testGetFieldLabel(): void
    {
        $this->assertSame(
            'Amount',
            $this->transaction->getFieldLabel('trans_amount')
        );

        $this->assertSame(
            'Date',
            $this->transaction->getFieldLabel('trans_date')
        );

        $this->assertSame(
            'Description',
            $this->transaction->getFieldLabel('trans_desc')
        );

        $this->assertSame(
            'Originator',
            $this->transaction->getFieldLabel(\Galette\Entity\Adherent::PK)
        );
    }

    /**
     * Test transaction loading
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testLoad(): void
    {
        $this->login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, new \Galette\Core\I18n()])
            ->onlyMethods(['isLogged', 'isAdmin', 'isStaff'])
            ->getMock();
        $this->login->method('isLogged')->willReturn(true);
        $this->login->method('isAdmin')->willReturn(true);
        $this->login->method('isStaff')->willReturn(true);

        $this->logSuperAdmin();
        $this->getMemberOne();
        //create transaction for member
        $this->createTransaction();
        $this->login->logOut();

        $id = $this->transaction->id;
        $transaction = $this->container->make(\Galette\Entity\Transaction::class, ['login' => $this->login]);

        $this->assertTrue($transaction->load((int)$id));
        $this->assertFalse($transaction->load(1355522012));
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'No transaction #1355522012'
        );
    }

    /**
     * Test dynamic fields are looked up once when loading a transaction
     */
    public function testLoadDynamicFieldsOnce(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->createTransaction();
        $id = (int)$this->transaction->id;

        $field_types = PREFIX_DB . \Galette\DynamicFields\DynamicField::TABLE;
        \Galette\Core\RowsCache::clear();
        $this->assertSame(
            1,
            $this->countQueries(
                fn() => $this->container->make(\Galette\Entity\Transaction::class, ['args' => $id]),
                $field_types
            )
        );

        $select = $this->zdb->select(\Galette\Entity\Transaction::TABLE);
        $select->where([\Galette\Entity\Transaction::PK => $id]);
        $row = $this->zdb->execute($select)->current();
        \Galette\Core\RowsCache::clear();
        $this->assertSame(
            1,
            $this->countQueries(
                fn() => $this->container->make(\Galette\Entity\Transaction::class, ['args' => $row]),
                $field_types
            )
        );
    }

    /**
     * Test transaction removal
     */
    public function testRemove(): void
    {
        $this->logSuperAdmin();

        $this->getMemberOne();
        $this->createTransaction();

        $tid = self::notNull($this->transaction->id);
        $this->assertTrue($this->transaction->load($tid));
        $this->assertTrue($this->transaction->remove($this->history));
        $this->assertFalse($this->transaction->load($tid));
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'No transaction #' . $tid
        );
        $this->assertFalse($this->transaction->remove($this->history));
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Transaction has not been removed!'
        );
    }

    /**
     * Test can* methods
     */
    public function testCan(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        //create transaction for member
        $this->createTransaction();
        $transaction = $this->transaction;
        $this->login->logOut();

        $this->assertFalse($transaction->canCreate($this->login));
        $this->assertFalse($transaction->canShow($this->login));
        $this->assertFalse($transaction->canEdit($this->login));
        $this->assertFalse($transaction->canAttachAndDetach($this->login));
        $this->assertFalse($transaction->canDelete($this->login));

        //Superadmin can fully change transactions
        $this->logSuperAdmin();

        $this->assertTrue($transaction->canCreate($this->login));
        $this->assertTrue($transaction->canShow($this->login));
        $this->assertTrue($transaction->canEdit($this->login));
        $this->assertTrue($transaction->canAttachAndDetach($this->login));
        $this->assertTrue($transaction->canDelete($this->login));

        //logout
        $this->login->logOut();
        $this->assertFalse($this->login->isLogged());

        //Member can fully change its own transactions
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isLogged());
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $this->assertFalse($transaction->canCreate($this->login));
        $this->assertTrue($transaction->canShow($this->login));
        $this->assertFalse($transaction->canEdit($this->login));
        $this->assertFalse($transaction->canAttachAndDetach($this->login));
        $this->assertFalse($transaction->canDelete($this->login));

        //logout
        $this->login->logOut();
        $this->assertFalse($this->login->isLogged());

        //Another member has no access
        $member_two = $this->getMemberTwo();
        $mdata = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isLogged());
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $this->assertFalse($transaction->canShow($this->login));

        //parents can chow change children transactions
        $mdata = $this->dataAdherentOne();
        $this->logSuperAdmin();

        $child_data = [
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parent_id'     => $member_one->id,
            'attach'        => true,
            'login_adh'     => 'child.johny.doe',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $child = $this->createMember($child_data);
        $cid = self::notNull($child->id);

        //transaction for child
        $date = new DateTime(); // 2020-11-07

        $data = [
            'id_adh' => $cid,
            'trans_date' => $date->format('Y-m-d'),
            'trans_amount' => 92,
            'trans_desc' => 'FAKER' . $this->seed
        ];

        $ctransaction = $this->container->make(\Galette\Entity\Transaction::class);
        $check = $ctransaction->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $ctransaction->store($this->history);
        $this->assertTrue($store);

        $this->login->logOut();

        //load child from db
        $child = $this->container->make(\Galette\Entity\Adherent::class);
        $child->enableDep('parent');
        $this->assertTrue($child->load($cid));

        $this->assertSame($child_data['nom_adh'], $child->name);
        $this->assertInstanceOf(\Galette\Entity\Adherent::class, $child->parent);
        $this->assertSame($member_one->id, $child->parent->id);
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isLogged());
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $this->assertFalse($ctransaction->canCreate($this->login));
        $this->assertTrue($ctransaction->canShow($this->login));
        $this->assertFalse($ctransaction->canEdit($this->login));
        $this->assertFalse($ctransaction->canAttachAndDetach($this->login));
        $this->assertFalse($ctransaction->canDelete($this->login));

        //logout
        $this->login->logOut();
        $this->assertFalse($this->login->isLogged());

        $mdata = $this->dataAdherentTwo();
        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));

        //by default, groups manager can't do anything
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($transaction->canCreate($this->login));
        $this->assertFalse($transaction->canShow($this->login));
        $this->assertFalse($transaction->canEdit($this->login));
        $this->assertFalse($transaction->canAttachAndDetach($this->login));
        $this->assertFalse($transaction->canDelete($this->login));

        //change preferences so managers can see group members contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:read');

        //transaction member is not part of a managed group
        $this->assertFalse($transaction->canShow($this->login));
        $mtransaction = $this->container->make(\Galette\Entity\Transaction::class);
        $this->assertFalse($mtransaction->load(self::notNull($transaction->id)));
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'No transaction #' . $transaction->id
        );
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);
        $this->assertFalse($transaction->canAttachAndDetach($this->login));
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);

        //add transaction member to managed group
        $this->assertTrue($g1->setMembers([$member_one]));
        $this->assertTrue($mtransaction->load(self::notNull($transaction->id)));

        $this->assertFalse($transaction->canCreate($this->login));
        $this->assertTrue($transaction->canShow($this->login));
        $this->assertFalse($transaction->canEdit($this->login));
        $this->assertFalse($transaction->canAttachAndDetach($this->login));
        $this->assertFalse($transaction->canDelete($this->login));

        //can create && can see
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:create');

        $this->assertTrue($transaction->canCreate($this->login));
        $this->assertTrue($transaction->canShow($this->login));
        $this->assertFalse($transaction->canEdit($this->login));
        $this->assertFalse($transaction->canAttachAndDetach($this->login));
        $this->assertFalse($transaction->canDelete($this->login));

        //can attach and detach
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);

        $this->assertTrue($transaction->canAttachAndDetach($this->login));
    }

    /**
     * Test a transaction
     */
    public function testTransaction(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        //create transaction for member
        $this->createTransaction();

        $contribs_ids = [];
        $tid = self::notNull($this->transaction->id);

        //create a contribution attached to transaction
        $bdate = new DateTime(); // 2020-11-07
        $bdate->sub(new \DateInterval('P5M')); // 2020-06-07
        $bdate->add(new \DateInterval('P3D')); // 2020-06-10

        $edate = clone $bdate;
        $edate->add(new \DateInterval('P1Y'));

        $data = [
            'id_adh' => $this->adh->id,
            'id_type_cotis' => 1,
            'montant_cotis' => 25,
            'type_paiement_cotis' => 3,
            'info_cotis' => 'FAKER' . $this->seed,
            'date_enreg' => $bdate->format('Y-m-d'),
            'date_debut_cotis' => $bdate->format('Y-m-d'),
            'date_fin_cotis' => $edate->format('Y-m-d'),
            \Galette\Entity\Transaction::PK => $tid
        ];
        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => [
                'type' => $data['id_type_cotis'],
                'trans' => $tid
            ]]
        );
        $this->assertSame($this->transaction->payment_type, $contrib->payment_type);

        $contrib = $this->createContrib($data, $contrib);
        $contribs_ids[] = $contrib->id;

        $this->assertTrue($contrib->isTransactionPart());
        $this->assertTrue($contrib->isTransactionPartOf(self::notNull($this->transaction->id)));
        $this->assertNotEquals($this->transaction->payment_type, $contrib->payment_type);

        $this->assertSame(
            (float)25,
            $this->transaction->getDispatchedAmount()
        );
        $this->assertSame(
            (float)67,
            $this->transaction->getMissingAmount()
        );
        $this->assertSame('transaction-uncomplete', $this->transaction->getRowClass());

        //complete the transaction
        $data = [
            'id_adh' => $this->adh->id,
            'id_type_cotis' => 4, //donation
            'montant_cotis' => 67,
            'info_cotis' => 'FAKER' . $this->seed,
            'date_enreg' => $bdate->format('Y-m-d'),
            'date_debut_cotis' => $bdate->format('Y-m-d'),
            'date_fin_cotis' => $edate->format('Y-m-d'),
            \Galette\Entity\Transaction::PK => $tid
        ];
        $contrib = $this->createContrib($data);
        $contribs_ids[] = $contrib->id;

        $this->assertTrue($contrib->isTransactionPart());
        $this->assertTrue($contrib->isTransactionPartOf(self::notNull($this->transaction->id)));
        $this->assertFalse($contrib->isFee());
        $this->assertSame('Donation', $contrib->getTypeLabel());
        $this->assertSame('donation', $contrib->getRawType());
        $this->assertSame($this->transaction->payment_type, $contrib->payment_type);

        $this->assertSame(
            (float)92,
            $this->transaction->getDispatchedAmount()
        );
        $this->assertSame(
            (float)0,
            $this->transaction->getMissingAmount()
        );
        $this->assertSame('transaction-normal', $this->transaction->getRowClass());

        //cannot add more
        $data = [
            'id_adh' => $this->adh->id,
            'id_type_cotis' => 4, //donation
            'montant_cotis' => 36,
            'type_paiement_cotis' => 3,
            'info_cotis' => 'FAKER' . $this->seed,
            'date_enreg' => $bdate->format('Y-m-d'),
            'date_debut_cotis' => $bdate->format('Y-m-d'),
            'date_fin_cotis' => $edate->format('Y-m-d'),
            \Galette\Entity\Transaction::PK => $tid
        ];
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $check = $contrib->check($data, [], []);
        $this->assertSame(['- Sum of all contributions exceed corresponding transaction amount.'], $check);
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            '- Sum of all contributions exceed corresponding transaction amount.'
        );

        $contrib_id = $contribs_ids[0];
        $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['args' => $contrib_id]);
        $this->assertTrue($contrib->unsetTransactionPart($tid));

        $this->assertSame(
            (float)67,
            $this->transaction->getDispatchedAmount()
        );
        $this->assertSame(
            (float)25,
            $this->transaction->getMissingAmount()
        );
        $this->assertSame('transaction-uncomplete', $this->transaction->getRowClass());

        $this->assertTrue($contrib->setTransactionPart($tid));

        $this->assertSame(
            (float)92,
            $this->transaction->getDispatchedAmount()
        );
        $this->assertSame(
            (float)0,
            $this->transaction->getMissingAmount()
        );
        $this->assertSame('transaction-normal', $this->transaction->getRowClass());

        //delete transaction, and ensures all contributions has been removed as well
        $this->assertTrue($this->transaction->remove($this->history));
        $this->expectNoLogEntry();
        $this->assertFalse($this->transaction->load($tid));
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'No transaction #' . $tid
        );
        foreach ($contribs_ids as $contrib_id) {
            $this->assertFalse($this->contrib->load($contrib_id));
            $this->expectLogEntry(
                \Analog\Analog::ERROR,
                'No contribution #' . $contrib_id
            );
        }
    }

    /**
     * Test transactions are loaded and changed with edit permission alone
     */
    public function testEditScope(): void
    {
        $this->revokeFromRole(
            \Galette\Access\Roles::MANAGER,
            ['transaction:read', 'transaction:attach', 'transaction:create']
        );
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:edit');
        try {
            $this->logSuperAdmin();
            $member_two = $this->getMemberTwo();
            $transaction_id = self::notNull($this->createTransaction()->id);
            $this->login->logOut();

            $group = $this->logGroupManager();
            $this->assertTrue($group->setMembers([$member_two]));

            $data = [
                'id_adh' => $member_two->id,
                'trans_date' => (new DateTime())->format('Y-m-d'),
                'trans_amount' => 93,
                'trans_desc' => 'FAKER' . $this->seed,
                'type_paiement_trans' => 6,
            ];
            $transaction = $this->container->make(\Galette\Entity\Transaction::class);
            $this->assertTrue($transaction->load($transaction_id));
            $this->assertTrue($transaction->canEdit($this->login));
            $this->assertTrue($transaction->check($data, [], []));

            //a new transaction still requires create permission
            $transaction = $this->container->make(\Galette\Entity\Transaction::class);
            $check = $transaction->check($data, [], []);
            $this->assertIsArray($check);
            $this->assertContains('- Please select a member from a group you manage.', $check);
            $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a transaction');
        } finally {
            $this->login->logOut();
            $this->grantToRole(
                \Galette\Access\Roles::MANAGER,
                ['transaction:read', 'transaction:attach', 'transaction:create']
            );
            $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:edit');
        }
    }

    /**
     * Test a transaction can be fully dispatched with decimal amounts
     */
    public function testDispatchDecimalAmounts(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->createTransaction();
        $this->assertTrue($this->transaction->check(['trans_amount' => '0.3'], [], []));
        $this->assertTrue($this->transaction->store($this->history));

        $data = $this->getContribData();
        $data['id_type_cotis'] = 4; //donation
        $data[\Galette\Entity\Transaction::PK] = $this->transaction->id;

        //0.3 - 0.1 is lower than 0.2 with floats
        foreach (['0.1', '0.2'] as $amount) {
            $data['montant_cotis'] = $amount;
            $this->createContrib($data);
        }
        $this->assertSame(0.0, $this->transaction->getMissingAmount());

        //one more cent is refused
        $data['montant_cotis'] = '0.01';
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $expected = ['- Sum of all contributions exceed corresponding transaction amount.'];
        $this->assertSame($expected, $contrib->check($data, [], []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);
    }

    /**
     * Test a member can list its contribution that is part of a transaction from another member
     */
    public function testContributionInOtherMemberTransaction(): void
    {
        $this->logSuperAdmin();
        $member_two = $this->getMemberTwo();
        $this->getMemberOne();
        //transaction from member one
        $this->createTransaction();
        $tid = self::notNull($this->transaction->id);

        //contribution for member two, part of member one transaction
        $now = new DateTime();
        $data = [
            'id_adh' => $member_two->id,
            'id_type_cotis' => 4, //donation
            'montant_cotis' => 50,
            'type_paiement_cotis' => 3,
            'info_cotis' => 'FAKER' . $this->seed,
            'date_enreg' => $now->format('Y-m-d'),
            'date_debut_cotis' => $now->format('Y-m-d'),
            \Galette\Entity\Transaction::PK => $tid
        ];
        $contrib = $this->createContrib($data);
        $contrib_id = $contrib->id;
        $this->assertTrue($contrib->isTransactionPart());
        $this->assertFalse($contrib->isHiddenTransactionPart());
        $this->login->logOut();

        //member two is not allowed to load member one transaction
        $mdata = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['args' => $contrib_id]);
        $this->assertSame($contrib_id, $contrib->id);
        //only the link is known, without any detail and without logging any error
        $this->assertFalse($contrib->isTransactionPart());
        $this->assertTrue($contrib->isHiddenTransactionPart());
        $this->assertNull($contrib->transaction);
        $this->expectLogEntry(
            \Analog\Analog::INFO,
            'No transaction #' . $tid
        );
        $this->expectNoLogEntry();

        //still logged on a direct load
        $transaction = $this->container->make(\Galette\Entity\Transaction::class);
        $this->assertFalse($transaction->load($tid));
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'No transaction #' . $tid
        );

        //a new contribution is not attached to a transaction member two cannot load
        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => [
                'type' => 4,
                'trans' => $tid
            ]]
        );
        $this->assertFalse($contrib->isTransactionPart());
        $this->assertFalse($contrib->isHiddenTransactionPart());
        $this->assertNull($contrib->transaction);
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'No transaction #' . $tid
        );

        //quiet load is not logged as an error when not logged in either
        $this->login->logOut();
        $transaction = $this->container->make(\Galette\Entity\Transaction::class, ['args' => $tid, 'quiet' => true]);
        $this->assertNull($transaction->id);
        $this->expectLogEntry(
            \Analog\Analog::INFO,
            'Non-logged-in users cannot load transaction id `' . $tid . '`'
        );
        $this->expectNoLogEntry();
    }

    /**
     * Test decimals of an amount, once the currency has none
     */
    public function testAmountDecimals(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->createTransaction();
        $this->assertTrue($this->transaction->check(['trans_amount' => '30,50'], [], []));
        $this->assertTrue($this->transaction->store($this->history));
        $id = $this->transaction->id;
        $expected = ['Amounts have no decimals in the currency of the association'];

        $this->preferences->pref_currency = 'XPF';
        try {
            //already stored: the transaction can still be edited
            $transaction = $this->container->make(\Galette\Entity\Transaction::class, ['args' => $id]);
            $this->assertTrue($transaction->check(['trans_amount' => '30.50'], [], []));
            $this->assertSame($expected, $transaction->check(['trans_amount' => '31.50'], [], []));
            $this->assertSame($expected, $transaction->check(['trans_amount' => '31.50'], [], []));
            $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

            //only all that remains can be dispatched with decimals
            $data = $this->getContribData();
            $data['id_type_cotis'] = 4; //donation
            $data[\Galette\Entity\Transaction::PK] = $id;
            $data['montant_cotis'] = '10.50';
            $contrib = $this->container->make(\Galette\Entity\Contribution::class);
            $this->assertSame($expected, $contrib->check($data, [], []));
            $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);
            $data['montant_cotis'] = '30.50';
            $contrib = $this->container->make(\Galette\Entity\Contribution::class);
            $this->assertTrue($contrib->check($data, [], []));
        } finally {
            $this->preferences->pref_currency = '';
        }
    }
}
