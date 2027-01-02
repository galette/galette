<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Webhooks;

use ArrayObject;
use Galette\Core\Authentication;
use Galette\Entity\Adherent;
use Galette\Tests\GaletteTestCase;
use Galette\Webhooks\Payload\PayloadBuilder;
use Galette\Webhooks\WebhookEvent;
use InvalidArgumentException;

use function Safe\json_encode;

/**
 * Webhooks payloads tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Payload extends GaletteTestCase
{
    protected int $seed = 20261004203000;

    /**
     * Get builder
     */
    private function getBuilder(): PayloadBuilder
    {
        return $this->container->get(PayloadBuilder::class);
    }

    /**
     * Test envelope
     */
    public function testEnvelope(): void
    {
        $envelope = $this->getBuilder()->ping();
        $json = json_encode($envelope);
        $this->assertMatchesRegularExpression(
            '/^\{"type":"webhook\.ping","timestamp":"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}",'
            . '"data":\{"message":"This is a test event sent from Galette\."\}\}$/',
            $json
        );
    }

    /**
     * Test member data is filtered by access level
     */
    public function testMember(): void
    {
        $member = $this->getMemberOne();
        $builder = $this->getBuilder();

        $data = $builder->build(WebhookEvent::MemberCreated, $member, Authentication::ACCESS_STAFF)->data;
        $this->assertSame($member->id, $data['id']);
        $this->assertSame('Durand', $data['family_name']);
        $this->assertSame('René', $data['given_name']);
        $this->assertSame('Martel', $data['address']['locality']);
        $this->assertSame(
            "66, boulevard De Oliveira\n39 069 Martel\nCaribbean\nAntarctique",
            $data['address']['formatted']
        );
        $this->assertSame('en-US', $data['locale']);
        $this->assertSame(['id' => Adherent::NC, 'label' => 'Unspecified'], $data['gender']);
        $this->assertSame('2020-06-10', $data['creation_date']);
        $this->assertTrue($data['active']);
        $this->assertFalse($data['dues_exempt']);
        //administrator flag is for administrators only
        $this->assertArrayNotHasKey('admin', $data);
        $this->assertSame(['id' => 9, 'label' => 'Non-member'], $data['status']);
        $this->assertNull($data['title']);
        $this->assertArrayHasKey('other_info_admin', $data);
        $this->assertArrayNotHasKey('password', $data);
        $this->assertArrayNotHasKey('mdp_adh', $data);
        //parents are always sent, the one attached first comes first
        $this->assertSame([], $data['parents']);
        $this->assertArrayNotHasKey('parent_id', $data);
        $member_two = $this->getMemberTwo();
        $insert = $this->zdb->insert(Adherent::PARENTS_TABLE);
        $insert->values([
            Adherent::PK => $member->id,
            'id_parent' => $member_two->id,
            'creation_date' => '2026-12-29 10:00:00'
        ]);
        $this->zdb->execute($insert);
        $data = $builder->build(WebhookEvent::MemberUpdated, $member, Authentication::ACCESS_MANAGER)->data;
        $this->assertSame([['id' => $member_two->id]], $data['parents']);
        $delete = $this->zdb->delete(Adherent::PARENTS_TABLE);
        $delete->where([Adherent::PK => $member->id]);
        $this->zdb->execute($delete);

        $data = $builder->build(WebhookEvent::MemberCreated, $member, Authentication::ACCESS_ADMIN)->data;
        $this->assertFalse($data['admin']);
        $this->assertArrayNotHasKey('password', $data);

        //group managers do not see staff only fields
        $data = $builder->build(WebhookEvent::MemberUpdated, $member, Authentication::ACCESS_MANAGER)->data;
        $this->assertSame($member->id, $data['id']);
        $this->assertSame('Durand', $data['family_name']);
        $this->assertArrayNotHasKey('other_info_admin', $data);
        $this->assertArrayNotHasKey('status', $data);
        $this->assertArrayNotHasKey('password', $data);
    }

    /**
     * Test removed member, only known from its database row
     */
    public function testRemovedMember(): void
    {
        $row = new ArrayObject(
            [
                Adherent::PK => '42',
                'nom_adh' => 'Durand',
                'prenom_adh' => 'René',
                'email_adh' => 'rene@example.com',
                'mdp_adh' => 'hash',
            ],
            ArrayObject::ARRAY_AS_PROPS
        );
        $data = $this->getBuilder()->build(WebhookEvent::MemberDeleted, $row, Authentication::ACCESS_STAFF)->data;
        $this->assertSame(
            ['id' => 42, 'family_name' => 'Durand', 'given_name' => 'René', 'email' => 'rene@example.com'],
            $data
        );
    }

    /**
     * Test contribution data
     */
    public function testContribution(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->createContribution();
        $this->preferences->pref_currency = '';
        $builder = $this->getBuilder();

        $data = $builder->build(WebhookEvent::ContributionCreated, $this->contrib, Authentication::ACCESS_STAFF)->data;
        $this->assertSame($this->contrib->id, $data['id']);
        $this->assertSame('membership', $data['kind']);
        $this->assertSame(['id' => 1, 'label' => 'annual fee'], $data['type']);
        $this->assertEqualsWithDelta(92.0, $data['amount'], 0.001);
        $this->assertNull($data['currency']);
        $this->assertSame(3, $data['payment_type']['id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $data['begin_date']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $data['end_date']);
        $this->assertNull($data['transaction_id']);
        $this->assertSame('FAKER' . $this->seed, $data['info']);
        $this->assertSame(
            [
                'id' => $this->adh->id,
                'family_name' => 'Durand',
                'given_name' => 'René',
                'company_name' => null,
                'email' => 'meunier.josephine' . $this->seed . '@ledoux.com',
            ],
            $data['member']
        );

        //part of a transaction whoever triggered the event cannot see
        $transaction_id = new \ReflectionProperty(\Galette\Entity\Contribution::class, 'transaction_id');
        $transaction_id->setValue($this->contrib, 12);
        $this->assertTrue($this->contrib->isHiddenTransactionPart());
        $data = $builder->build(WebhookEvent::ContributionCreated, $this->contrib, Authentication::ACCESS_STAFF)->data;
        $this->assertSame(12, $data['transaction_id']);

        //comments are kept for staff
        $data = $builder->build(WebhookEvent::ContributionCreated, $this->contrib, Authentication::ACCESS_MANAGER)->data;
        $this->assertArrayNotHasKey('info', $data);

        //labels do not depend on the language of whoever triggers the event
        $this->i18n->changeLanguage('fr_FR');
        try {
            $data = $builder->build(WebhookEvent::ContributionCreated, $this->contrib, Authentication::ACCESS_STAFF)->data;
            $this->assertSame(['id' => 1, 'label' => 'annual fee'], $data['type']);
            $this->assertSame(['id' => 3, 'label' => 'Check'], $data['payment_type']);
        } finally {
            $this->i18n->changeLanguage('en_US');
        }

        //an end date given to a donation is not stored, nor sent
        $donation = $this->createContrib([
            'id_adh' => $this->adh->id,
            'id_type_cotis' => 4,
            'montant_cotis' => '10,01',
            'type_paiement_cotis' => 3,
            'date_enreg' => date('Y-m-d'),
            'date_debut_cotis' => date('Y-m-d'),
            'date_fin_cotis' => date('Y-m-d', time() + 365 * 86400),
        ]);
        $this->assertFalse($donation->isFee());
        $this->preferences->pref_currency = 'CHF';
        try {
            $data = $builder->build(WebhookEvent::ContributionCreated, $donation, Authentication::ACCESS_STAFF)->data;
        } finally {
            $this->preferences->pref_currency = '';
        }
        $this->assertSame('donation', $data['kind']);
        $this->assertNull($data['end_date']);
        //amount as it is stored
        $this->assertSame(10.01, $data['amount']);
        $this->assertSame('CHF', $data['currency']);
        $this->assertSame(10.01, ($this->container->make(\Galette\Entity\Contribution::class, ['args' => $donation->id]))->amount);
    }

    /**
     * Test transaction data
     */
    public function testTransaction(): void
    {
        $this->logSuperAdmin();
        $member = $this->getMemberOne();
        $transaction = $this->container->make(\Galette\Entity\Transaction::class);
        $this->assertTrue($transaction->check(
            [
                'id_adh' => $member->id,
                'trans_date' => '2026-10-01',
                'trans_amount' => '150,01',
                'trans_desc' => 'Desc ' . $this->seed,
                'type_paiement_trans' => \Galette\Entity\PaymentType::CHECK,
            ],
            [],
            []
        ));
        $this->assertTrue($transaction->store($this->history));

        $data = $this->getBuilder()->build(
            WebhookEvent::TransactionCreated,
            $transaction,
            Authentication::ACCESS_STAFF
        )->data;
        $this->assertSame($transaction->id, $data['id']);
        $this->assertSame('2026-10-01', $data['date']);
        //amount as it is stored
        $this->assertSame(150.01, $data['amount']);
        $this->assertArrayHasKey('currency', $data);
        $this->assertSame(
            150.01,
            ($this->container->make(\Galette\Entity\Transaction::class, ['args' => $transaction->id]))->amount
        );
        $this->assertSame(\Galette\Entity\PaymentType::CHECK, $data['payment_type']['id']);
        $this->assertSame('Desc ' . $this->seed, $data['description']);
        $this->assertSame($member->id, $data['member']['id']);

        //label does not depend on the language of whoever triggers the event
        $this->i18n->changeLanguage('fr_FR');
        try {
            $data = $this->getBuilder()->build(
                WebhookEvent::TransactionCreated,
                $transaction,
                Authentication::ACCESS_STAFF
            )->data;
            $this->assertSame(['id' => \Galette\Entity\PaymentType::CHECK, 'label' => 'Check'], $data['payment_type']);
        } finally {
            $this->i18n->changeLanguage('en_US');
        }
    }

    /**
     * Test group data
     */
    public function testGroup(): void
    {
        $parent = $this->container->make(\Galette\Entity\Group::class);
        $parent->setName('Payload parent');
        $this->assertTrue($parent->store());
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Payload child');
        $group->setParentGroup(self::notNull($parent->getId()));
        $this->assertTrue($group->store());

        $data = $this->getBuilder()->build(WebhookEvent::GroupCreated, $group, Authentication::ACCESS_MANAGER)->data;
        $this->assertSame($group->getId(), $data['id']);
        $this->assertSame('Payload child', $data['name']);
        $this->assertSame($parent->getId(), $data['parent_id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $data['created_at']);
    }

    /**
     * Test unsupported objects are refused
     */
    public function testUnsupported(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->getBuilder()->build(WebhookEvent::MemberCreated, new \stdClass(), Authentication::ACCESS_STAFF);
    }
}
