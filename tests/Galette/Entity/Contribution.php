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
use Galette\Tests\FakeTime;
use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Contribution tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Contribution extends GaletteTestCase
{
    use FakeTime;

    protected int $seed = 95842354;

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->restoreRealTime();
        parent::tearDown();
    }

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->contrib = $this->container->make(\Galette\Entity\Contribution::class);

        $this->adh = $this->container->make(\Galette\Entity\Adherent::class);
    }

    /**
     * pref_beg_membership provider
     *
     * @return array<array{interval: string}>
     */
    public static function begProvider(): array
    {
        return [
            ['interval' => 'P10M'],
            ['interval' => 'P1M'],
        ];
    }

    /**
     * Test empty contribution
     */
    public function testMembershipExtensionJustEmpty(): void
    {
        $contrib = $this->contrib;
        $this->assertNull($contrib->id);
        $this->assertNull($contrib->date);
        $this->assertNull($contrib->begin_date);
        $this->assertNull($contrib->end_date);
        $this->assertNull($contrib->raw_date);
        $this->assertNull($contrib->raw_begin_date);
        $this->assertNull($contrib->raw_end_date);
        $this->assertEmpty($contrib->duration);
        $this->assertSame((int)$this->preferences->pref_default_paymenttype, $contrib->payment_type);
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertNull($contrib->model);
        $this->assertNull($contrib->member);
        $this->assertNull($contrib->type);
        $this->assertNull($contrib->amount);
        $this->assertNull($contrib->orig_amount);
        $this->assertNull($contrib->info);
        $this->assertNull($contrib->transaction);
        $this->assertCount(11, $contrib->fields);
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Contribution::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Adherent::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\ContributionsTypes::PK]));
        $this->assertTrue(isset($contrib->fields['montant_cotis']));
        $this->assertTrue(isset($contrib->fields['type_paiement_cotis']));
        $this->assertTrue(isset($contrib->fields['info_cotis']));
        $this->assertTrue(isset($contrib->fields['date_debut_cotis']));

        $this->assertSame('cotis-give', $contrib->getRowClass());
        $this->assertNull($contrib::getDueDate($this->zdb, 1));
        $this->assertFalse($contrib->isTransactionPart());
        $this->assertFalse($contrib->isTransactionPartOf(1));
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertNull($contrib->unknown_property); //@phpstan-ignore property.notFound (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            "Unknown property 'unknown_property'"
        );
    }

    /**
     * Test empty contribution with begin of membership set in preferences
     *
     * @param string $interval Interval to subtract from now to set begin of membership
     */
    #[DataProvider("begProvider")]
    public function testBeginMembershipJustEmpty(string $interval): void
    {
        //preg_beg_membership date, some months ago
        $beg_membership = new DateTime();
        $beg_membership->sub(new \DateInterval($interval));
        $this->preferences->pref_beg_membership = $beg_membership->format('01/m');
        $this->preferences->pref_membership_ext = '';

        $this->assertTrue($this->preferences->store());

        $contrib = $this->container->make(\Galette\Entity\Contribution::class);

        //Reset preferences
        $this->preferences->pref_beg_membership = $this->preferences->getDefaults()['pref_beg_membership'];
        $this->preferences->pref_membership_ext = $this->preferences->getDefaults()['pref_membership_ext'];
        $this->assertTrue($this->preferences->store());

        $this->assertNull($contrib->id);
        $this->assertNull($contrib->date);
        $this->assertNull($contrib->begin_date);
        $this->assertNull($contrib->end_date);
        $this->assertNull($contrib->raw_date);
        $this->assertNull($contrib->raw_begin_date);
        $this->assertNull($contrib->raw_end_date);
        $this->assertEmpty($contrib->duration);
        $this->assertSame((int)$this->preferences->pref_default_paymenttype, $contrib->payment_type);
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertNull($contrib->model);
        $this->assertNull($contrib->member);
        $this->assertNull($contrib->type);
        $this->assertNull($contrib->amount);
        $this->assertNull($contrib->orig_amount);
        $this->assertNull($contrib->info);
        $this->assertNull($contrib->transaction);
        $this->assertCount(11, $contrib->fields);
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Contribution::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Adherent::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\ContributionsTypes::PK]));
        $this->assertTrue(isset($contrib->fields['montant_cotis']));
        $this->assertTrue(isset($contrib->fields['type_paiement_cotis']));
        $this->assertTrue(isset($contrib->fields['info_cotis']));
        $this->assertTrue(isset($contrib->fields['date_debut_cotis']));

        $this->assertSame('cotis-give', $contrib->getRowClass());
        $this->assertNull($contrib::getDueDate($this->zdb, 1));
        $this->assertFalse($contrib->isTransactionPart());
        $this->assertFalse($contrib->isTransactionPartOf(1));
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertNull($contrib->unknown_property); //@phpstan-ignore property.notFound (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            "Unknown property 'unknown_property'"
        );
    }

    /**
     * Test empty donation
     */
    public function testEmptyDonation(): void
    {
        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 4]] //donation in kind
        );
        $this->assertNull($contrib->id);
        $this->assertEquals(date('Y-m-d'), $contrib->date);
        $this->assertEquals(date('Y-m-d'), $contrib->begin_date);
        $this->assertNull($contrib->end_date);
        $this->assertInstanceOf(DateTime::class, $contrib->raw_date);
        $this->assertEquals(date('Y-m-d'), $contrib->raw_date->format('Y-m-d'));
        $this->assertInstanceOf(DateTime::class, $contrib->raw_begin_date);
        $this->assertEquals(date('Y-m-d'), $contrib->raw_begin_date->format('Y-m-d'));
        $this->assertNull($contrib->raw_end_date);
        $this->assertEmpty($contrib->duration);
        $this->assertSame((int)$this->preferences->pref_default_paymenttype, $contrib->payment_type);
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PdfModel::RECEIPT_MODEL, $contrib->model);
        $this->assertNull($contrib->member);
        $this->assertInstanceOf(\Galette\Entity\ContributionsTypes::class, $contrib->type);
        $this->assertSame(4, $contrib->type->id);
        $this->assertNull($contrib->amount);
        $this->assertNull($contrib->orig_amount);
        $this->assertNull($contrib->info);
        $this->assertNull($contrib->transaction);
        $this->assertCount(11, $contrib->fields);
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Contribution::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Adherent::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\ContributionsTypes::PK]));
        $this->assertTrue(isset($contrib->fields['montant_cotis']));
        $this->assertTrue(isset($contrib->fields['type_paiement_cotis']));
        $this->assertTrue(isset($contrib->fields['info_cotis']));
        $this->assertTrue(isset($contrib->fields['date_debut_cotis']));

        $this->assertSame('cotis-give', $contrib->getRowClass());
        $this->assertNull($contrib::getDueDate($this->zdb, 1));
        $this->assertFalse($contrib->isTransactionPart());
        $this->assertFalse($contrib->isTransactionPartOf(1));
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertNull($contrib->unknown_property); //@phpstan-ignore property.notFound (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            "Unknown property 'unknown_property'"
        );
    }

    /**
     * Test empty donation with begin of membership set in preferences
     *
     * @param string $interval Interval to subtract from now to set begin of membership
     */
    #[DataProvider("begProvider")]
    public function testBeginMembershipEmptyDonation(string $interval): void
    {
        $now = new DateTime();

        //preg_beg_membership date, some months ago
        $beg_membership = new DateTime();
        $beg_membership->sub(new \DateInterval($interval));
        $this->preferences->pref_beg_membership = $beg_membership->format('01/m');
        $this->preferences->pref_membership_ext = '';

        $this->assertTrue($this->preferences->store());

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 4]] //donation in kind
        );

        //Reset preferences
        $this->preferences->pref_beg_membership = $this->preferences->getDefaults()['pref_beg_membership'];
        $this->preferences->pref_membership_ext = $this->preferences->getDefaults()['pref_membership_ext'];
        $this->assertTrue($this->preferences->store());

        $this->assertNull($contrib->id);
        $this->assertEquals($now->format('Y-m-d'), $contrib->date);
        $this->assertEquals($now->format('Y-m-d'), $contrib->begin_date);
        $this->assertNull($contrib->end_date);
        $this->assertInstanceOf(DateTime::class, $contrib->raw_date);
        $this->assertEquals($now->format('Y-m-d'), $contrib->raw_date->format('Y-m-d'));
        $this->assertInstanceOf(DateTime::class, $contrib->raw_begin_date);
        $this->assertEquals($now->format('Y-m-d'), $contrib->raw_begin_date->format('Y-m-d'));
        $this->assertNull($contrib->raw_end_date);
        $this->assertEmpty($contrib->duration);
        $this->assertSame((int)$this->preferences->pref_default_paymenttype, $contrib->payment_type);
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PdfModel::RECEIPT_MODEL, $contrib->model);
        $this->assertNull($contrib->member);
        $this->assertInstanceOf(\Galette\Entity\ContributionsTypes::class, $contrib->type);
        $this->assertSame(4, $contrib->type->id);
        $this->assertNull($contrib->amount);
        $this->assertNull($contrib->orig_amount);
        $this->assertNull($contrib->info);
        $this->assertNull($contrib->transaction);
        $this->assertCount(11, $contrib->fields);
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Contribution::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Adherent::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\ContributionsTypes::PK]));
        $this->assertTrue(isset($contrib->fields['montant_cotis']));
        $this->assertTrue(isset($contrib->fields['type_paiement_cotis']));
        $this->assertTrue(isset($contrib->fields['info_cotis']));
        $this->assertTrue(isset($contrib->fields['date_debut_cotis']));

        $this->assertSame('cotis-give', $contrib->getRowClass());
        $this->assertNull($contrib::getDueDate($this->zdb, 1));
        $this->assertFalse($contrib->isTransactionPart());
        $this->assertFalse($contrib->isTransactionPartOf(1));
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertNull($contrib->unknown_property); //@phpstan-ignore property.notFound (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            "Unknown property 'unknown_property'"
        );
    }

    /**
     * Test empty fee
     */
    public function testEmptyFee(): void
    {
        $now = new DateTime();

        //expected begin date
        $expected_begin = new DateTime($now->format('Y-m-d'));

        $expected_end = clone $expected_begin;
        $expected_end->add(new \DateInterval('P1Y'));
        $expected_end->sub(new \DateInterval('P1D'));

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1]] //annual fee
        );
        $this->assertNull($contrib->id);
        $this->assertEquals($now->format('Y-m-d'), $contrib->date);
        $this->assertEquals($expected_begin->format('Y-m-d'), $contrib->begin_date);
        $this->assertSame($expected_end->format('Y-m-d'), $contrib->end_date);
        $this->assertInstanceOf(DateTime::class, $contrib->raw_date);
        $this->assertEquals($now->format('Y-m-d'), $contrib->raw_date->format('Y-m-d'));
        $this->assertInstanceOf(DateTime::class, $contrib->raw_begin_date);
        $this->assertEquals($expected_begin->format('Y-m-d'), $contrib->raw_begin_date->format('Y-m-d'));
        $this->assertInstanceOf(DateTime::class, $contrib->raw_end_date);
        $this->assertEquals($expected_end->format('Y-m-d'), $contrib->raw_end_date->format('Y-m-d'));
        $this->assertSame(12, $contrib->duration);
        $this->assertSame($this->preferences->pref_default_paymenttype, $contrib->payment_type);
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PdfModel::INVOICE_MODEL, $contrib->model);
        $this->assertNull($contrib->member);
        $this->assertInstanceOf(\Galette\Entity\ContributionsTypes::class, $contrib->type);
        $this->assertSame(1, $contrib->type->id);
        $this->assertNull($contrib->amount);
        $this->assertNull($contrib->orig_amount);
        $this->assertNull($contrib->info);
        $this->assertNull($contrib->transaction);
        $this->assertCount(11, $contrib->fields);
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Contribution::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Adherent::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\ContributionsTypes::PK]));
        $this->assertTrue(isset($contrib->fields['montant_cotis']));
        $this->assertTrue(isset($contrib->fields['type_paiement_cotis']));
        $this->assertTrue(isset($contrib->fields['info_cotis']));
        $this->assertTrue(isset($contrib->fields['date_debut_cotis']));

        $this->assertSame('cotis-normal', $contrib->getRowClass());
        $this->assertNull($contrib::getDueDate($this->zdb, 1));
        $this->assertFalse($contrib->isTransactionPart());
        $this->assertFalse($contrib->isTransactionPartOf(1));
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertNull($contrib->unknown_property); //@phpstan-ignore property.notFound (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            "Unknown property 'unknown_property'"
        );
    }

    /**
     * Test empty fee with a "monthly" contribution type
     */
    public function testEmptyMonthlyFee(): void
    {
        $now = new DateTime();

        //expected begin date
        $expected_begin = new DateTime($now->format('Y-m-d'));

        //create monthly fee type - 2 months extension
        $contribtype = new \Galette\Entity\ContributionsTypes($this->zdb);
        $this->assertTrue($contribtype->add(
            label: 'FAKER' . $this->seed,
            description: 'Fake description',
            amount: 10.00,
            extension: 2
        ));

        $expected_end = clone $expected_begin;
        $expected_end->add(new \DateInterval('P2M'));
        $expected_end->sub(new \DateInterval('P1D'));

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => $contribtype->id]] //annual fee
        );
        $this->assertNull($contrib->id);
        $this->assertEquals($now->format('Y-m-d'), $contrib->date);
        $this->assertEquals($expected_begin->format('Y-m-d'), $contrib->begin_date);
        $this->assertSame($expected_end->format('Y-m-d'), $contrib->end_date);
        $this->assertInstanceOf(DateTime::class, $contrib->raw_date);
        $this->assertEquals($now->format('Y-m-d'), $contrib->raw_date->format('Y-m-d'));
        $this->assertInstanceOf(DateTime::class, $contrib->raw_begin_date);
        $this->assertEquals($expected_begin->format('Y-m-d'), $contrib->raw_begin_date->format('Y-m-d'));
        $this->assertInstanceOf(DateTime::class, $contrib->raw_end_date);
        $this->assertEquals($expected_end->format('Y-m-d'), $contrib->raw_end_date->format('Y-m-d'));
        $this->assertSame(2, $contrib->duration);
        $this->assertSame($this->preferences->pref_default_paymenttype, $contrib->payment_type);
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PdfModel::INVOICE_MODEL, $contrib->model);
        $this->assertNull($contrib->member);
        $this->assertInstanceOf(\Galette\Entity\ContributionsTypes::class, $contrib->type);
        $this->assertSame($contribtype->id, $contrib->type->id);
        $this->assertNull($contrib->amount);
        $this->assertNull($contrib->orig_amount);
        $this->assertNull($contrib->info);
        $this->assertNull($contrib->transaction);
        $this->assertCount(11, $contrib->fields);
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Contribution::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Adherent::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\ContributionsTypes::PK]));
        $this->assertTrue(isset($contrib->fields['montant_cotis']));
        $this->assertTrue(isset($contrib->fields['type_paiement_cotis']));
        $this->assertTrue(isset($contrib->fields['info_cotis']));
        $this->assertTrue(isset($contrib->fields['date_debut_cotis']));

        $this->assertSame('cotis-normal', $contrib->getRowClass());
        $this->assertNull($contrib::getDueDate($this->zdb, 1));
        $this->assertFalse($contrib->isTransactionPart());
        $this->assertFalse($contrib->isTransactionPartOf(1));
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertNull($contrib->unknown_property); //@phpstan-ignore property.notFound (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            "Unknown property 'unknown_property'"
        );
    }

    /**
     * Test empty fee with begin of membership set in preferences
     *
     * @param string $interval Interval to subtract from now to set begin of membership
     */
    #[DataProvider("begProvider")]
    public function testBeginMembershipEmptyFee(string $interval): void
    {
        $now = new DateTime();

        //preg_beg_membership date, some months ago
        $beg_membership = new DateTime();
        $beg_membership->sub(new \DateInterval($interval));

        //expected begin date
        $expected_begin = new DateTime($beg_membership->format('Y-m-01'));

        $expected_end = clone $expected_begin;
        $expected_end->add(new \DateInterval('P1Y'));
        $expected_end->sub(new \DateInterval('P1D'));
        $this->preferences->pref_beg_membership = $beg_membership->format('01/m');
        $this->preferences->pref_membership_ext = '';

        $this->assertTrue($this->preferences->store());

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1]] //annual fee
        );

        //Reset preferences
        $this->preferences->pref_beg_membership = $this->preferences->getDefaults()['pref_beg_membership'];
        $this->preferences->pref_membership_ext = $this->preferences->getDefaults()['pref_membership_ext'];
        $this->assertTrue($this->preferences->store());

        $this->assertNull($contrib->id);

        $this->assertEquals($now->format('Y-m-d'), $contrib->date);
        $this->assertInstanceOf(DateTime::class, $contrib->raw_date);
        $this->assertEquals($now->format('Y-m-d'), $contrib->raw_date->format('Y-m-d'));

        $this->assertEquals($expected_begin->format('Y-m-d'), $contrib->begin_date);
        $this->assertInstanceOf(DateTime::class, $contrib->raw_begin_date);
        $this->assertEquals($expected_begin->format('Y-m-d'), $contrib->raw_begin_date->format('Y-m-d'));

        $this->assertSame($expected_end->format('Y-m-d'), $contrib->end_date);
        $this->assertInstanceOf(DateTime::class, $contrib->raw_end_date);
        $this->assertEquals($expected_end->format('Y-m-d'), $contrib->raw_end_date->format('Y-m-d'));

        $this->assertSame(12, $contrib->duration);
        $this->assertSame($this->preferences->pref_default_paymenttype, $contrib->payment_type);
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PdfModel::INVOICE_MODEL, $contrib->model);
        $this->assertNull($contrib->member);
        $this->assertInstanceOf(\Galette\Entity\ContributionsTypes::class, $contrib->type);
        $this->assertSame(1, $contrib->type->id);
        $this->assertNull($contrib->amount);
        $this->assertNull($contrib->orig_amount);
        $this->assertNull($contrib->info);
        $this->assertNull($contrib->transaction);
        $this->assertCount(11, $contrib->fields);
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Contribution::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Adherent::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\ContributionsTypes::PK]));
        $this->assertTrue(isset($contrib->fields['montant_cotis']));
        $this->assertTrue(isset($contrib->fields['type_paiement_cotis']));
        $this->assertTrue(isset($contrib->fields['info_cotis']));
        $this->assertTrue(isset($contrib->fields['date_debut_cotis']));

        $this->assertSame('cotis-normal', $contrib->getRowClass());
        $this->assertNull($contrib::getDueDate($this->zdb, 1));
        $this->assertFalse($contrib->isTransactionPart());
        $this->assertFalse($contrib->isTransactionPartOf(1));
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertNull($contrib->unknown_property); //@phpstan-ignore property.notFound (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            "Unknown property 'unknown_property'"
        );
    }

    /**
     * Test empty fee with begin of membership set in preferences and a "monthly" contribution type
     *
     * @param string $interval Interval to subtract from now to set begin of membership
     */
    #[DataProvider("begProvider")]
    public function testBeginMembershipEmptyMonthlyFee(string $interval): void
    {
        $now = new DateTime();

        //preg_beg_membership date, some months ago
        $beg_membership = new DateTime();
        $beg_membership->sub(new \DateInterval($interval));

        //expected begin date
        $expected_begin = new DateTime($beg_membership->format('Y-m-01'));

        //create monthly fee type - 2 months extension
        //extension should be ignored since we use a beg membership date in settings
        $contribtype = new \Galette\Entity\ContributionsTypes($this->zdb);
        $this->assertTrue($contribtype->add(
            label: 'FAKER' . $this->seed,
            description: 'Fake description',
            amount: 10.00,
            extension: 2
        ));

        $expected_end = clone $expected_begin;
        $expected_end->add(new \DateInterval('P1Y'));
        $expected_end->sub(new \DateInterval('P1D'));
        $this->preferences->pref_beg_membership = $beg_membership->format('01/m');
        $this->preferences->pref_membership_ext = '';

        $this->assertTrue($this->preferences->store());

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1]] //annual fee
        );

        //Reset preferences
        $this->preferences->pref_beg_membership = $this->preferences->getDefaults()['pref_beg_membership'];
        $this->preferences->pref_membership_ext = $this->preferences->getDefaults()['pref_membership_ext'];
        $this->assertTrue($this->preferences->store());

        $this->assertNull($contrib->id);

        $this->assertEquals($now->format('Y-m-d'), $contrib->date);
        $this->assertInstanceOf(DateTime::class, $contrib->raw_date);
        $this->assertEquals($now->format('Y-m-d'), $contrib->raw_date->format('Y-m-d'));

        $this->assertEquals($expected_begin->format('Y-m-d'), $contrib->begin_date);
        $this->assertInstanceOf(DateTime::class, $contrib->raw_begin_date);
        $this->assertEquals($expected_begin->format('Y-m-d'), $contrib->raw_begin_date->format('Y-m-d'));

        $this->assertSame($expected_end->format('Y-m-d'), $contrib->end_date);
        $this->assertInstanceOf(DateTime::class, $contrib->raw_end_date);
        $this->assertEquals($expected_end->format('Y-m-d'), $contrib->raw_end_date->format('Y-m-d'));

        $this->assertSame(12, $contrib->duration);
        $this->assertSame($this->preferences->pref_default_paymenttype, $contrib->payment_type);
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PdfModel::INVOICE_MODEL, $contrib->model);
        $this->assertNull($contrib->member);
        $this->assertInstanceOf(\Galette\Entity\ContributionsTypes::class, $contrib->type);
        $this->assertSame(1, $contrib->type->id);
        $this->assertNull($contrib->amount);
        $this->assertNull($contrib->orig_amount);
        $this->assertNull($contrib->info);
        $this->assertNull($contrib->transaction);
        $this->assertCount(11, $contrib->fields);
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Contribution::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\Adherent::PK]));
        $this->assertTrue(isset($contrib->fields[\Galette\Entity\ContributionsTypes::PK]));
        $this->assertTrue(isset($contrib->fields['montant_cotis']));
        $this->assertTrue(isset($contrib->fields['type_paiement_cotis']));
        $this->assertTrue(isset($contrib->fields['info_cotis']));
        $this->assertTrue(isset($contrib->fields['date_debut_cotis']));

        $this->assertSame('cotis-normal', $contrib->getRowClass());
        $this->assertNull($contrib::getDueDate($this->zdb, 1));
        $this->assertFalse($contrib->isTransactionPart());
        $this->assertFalse($contrib->isTransactionPartOf(1));
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertNull($contrib->unknown_property); //@phpstan-ignore property.notFound (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            "Unknown property 'unknown_property'"
        );
    }

    /**
     * Test getter and setter special cases
     */
    public function testGetterSetter(): void
    {
        $contrib = $this->contrib;

        //set a bad date
        $contrib->begin_date = 'not a date';
        $this->assertNull($contrib->raw_begin_date);
        $this->assertNull($contrib->begin_date);

        $contrib->begin_date = '2017-06-17';
        //raw date is computed by the magic setter: read it again
        $contrib = $this->contrib;
        $this->assertInstanceOf('DateTime', $contrib->raw_begin_date);
        $this->assertSame('2017-06-17', $contrib->begin_date);

        $contrib->amount = 'not an amount'; //@phpstan-ignore assign.propertyType (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Trying to set an amount with a non numeric value, or with a zero value'
        );
        $this->assertNull($contrib->amount);
        $contrib->amount = 0;
        $this->assertNull($contrib->amount);
        $contrib->amount = 42;
        $this->assertSame(42.0, $contrib->amount);
        $contrib->amount = '42'; //@phpstan-ignore assign.propertyType (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Trying to set an amount with a non numeric value, or with a zero value'
        );
        $this->assertSame(42.0, $contrib->amount);

        $contrib->type = 156; //@phpstan-ignore assign.propertyType (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'Unknown ID 156'
        );
        $this->assertInstanceOf(\Galette\Entity\ContributionsTypes::class, $contrib->type); // @phpstan-ignore method.impossibleType (setter turns the id into an object)
        $this->assertFalse($contrib->type->id);
        $contrib->type = 1; //@phpstan-ignore assign.propertyType (class handle that)
        $this->assertInstanceOf(\Galette\Entity\ContributionsTypes::class, $contrib->type); // @phpstan-ignore method.impossibleType (setter turns the id into an object)
        $this->assertEquals(1, $contrib->type->id);

        $contrib->transaction = 'not a transaction id'; //@phpstan-ignore assign.propertyType (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Trying to set a transaction from an id that is not an integer.'
        );
        $this->assertNull($contrib->transaction);
        $contrib->transaction = 46; //@phpstan-ignore assign.propertyType (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'Non-logged-in users cannot load transaction id `46`'
        );
        $this->assertNull($contrib->transaction);
        $this->assertFalse($contrib->isTransactionPart());
        $this->assertFalse($contrib->isHiddenTransactionPart());

        $contrib->member = 'not a member'; //@phpstan-ignore assign.propertyType (class handle that)
        $this->assertNull($contrib->member);
        $contrib->member = 118218;
        $this->assertSame(118218, $contrib->member);

        $contrib->not_a_property = 'abcde'; //@phpstan-ignore property.notFound (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            '[Galette\Entity\Contribution]: Trying to set an unknown property (not_a_property)'
        );
        $this->assertFalse(property_exists($contrib, 'not_a_property'));

        $contrib->payment_type = \Galette\Entity\PaymentType::CASH;
        $this->assertSame('Cash', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PaymentType::CASH, $contrib->getPaymentTypeId());

        $contrib->payment_type = \Galette\Entity\PaymentType::CHECK;
        $this->assertSame('Check', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PaymentType::CHECK, $contrib->getPaymentTypeId());

        $contrib->payment_type = \Galette\Entity\PaymentType::OTHER;
        $this->assertSame('Other', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PaymentType::OTHER, $contrib->getPaymentTypeId());

        $contrib->payment_type = \Galette\Entity\PaymentType::CREDITCARD;
        $this->assertSame('Credit card', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PaymentType::CREDITCARD, $contrib->getPaymentTypeId());

        $contrib->payment_type = \Galette\Entity\PaymentType::TRANSFER;
        $this->assertSame('Transfer', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PaymentType::TRANSFER, $contrib->getPaymentTypeId());

        $contrib->payment_type = \Galette\Entity\PaymentType::PAYPAL;
        $this->assertSame('Paypal', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PaymentType::PAYPAL, $contrib->getPaymentTypeId());

        $contrib->payment_type = \Galette\Entity\PaymentType::STRIPE;
        $this->assertSame('Stripe', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PaymentType::STRIPE, $contrib->getPaymentTypeId());

        $contrib->payment_type = \Galette\Entity\PaymentType::HELLOASSO;
        $this->assertSame('HelloAsso', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PaymentType::HELLOASSO, $contrib->getPaymentTypeId());

        $this->logSuperAdmin();
        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1]]
        );
        $contrib->payment_type = \Galette\Entity\PaymentType::SCHEDULED;
        $this->assertSame('Payment schedule', $contrib->getPaymentType());
        $this->assertSame(\Galette\Entity\PaymentType::SCHEDULED, $contrib->getPaymentTypeId());
    }

    /**
     * Test contribution creation
     */
    public function testCreation(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        //create contribution for member
        $this->createContribution();
        $this->login->logout();
    }

    /**
     * Test contributions can have an amount equals to zero
     */
    public function testZeroAmountContribution(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => [
                'type' => 1 //annual fee
            ]]
        );

        //create contribution for member
        $data = [
            'id_adh' => $this->adh->id,
            'id_type_cotis' => 1, //annual fee
            'montant_cotis' => 0,
            'type_paiement_cotis' => 3,
            'info_cotis' => 'FAKER' . $this->seed,
            'date_enreg' => $contrib->date,
            'date_debut_cotis' => $contrib->begin_date,
            'date_fin_cotis' => $contrib->end_date,
        ];

        $check = $contrib->check($data, $contrib->getRequired(), []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $contrib->store();
        $this->assertTrue($store);
        $this->assertSame(0.0, $contrib->amount);

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => $contrib->id]
        );
        $this->assertSame(0.0, $contrib->amount);
    }

    /**
     * Test donation update
     */
    public function testDonationUpdate(): void
    {
        $this->getMemberOne();
        //create contribution for member
        $begin_date = new DateTime(); // 2020-11-07
        $begin_date->sub(new \DateInterval('P5M')); // 2020-06-07
        $begin_date->add(new \DateInterval('P3D')); // 2020-06-10

        $due_date = new DateTime(); //fake due date; not kept for donations.

        $data = [
            'id_adh' => $this->adh->id,
            'id_type_cotis' => 4, //donation
            'montant_cotis' => 12,
            'type_paiement_cotis' => 3,
            'info_cotis' => 'FAKER' . $this->seed,
            'date_enreg' => $begin_date->format('Y-m-d'),
            'date_debut_cotis' => $begin_date->format('Y-m-d'),
            'date_fin_cotis' => $due_date->format('Y-m-d'),
        ];
        $this->logSuperAdmin();
        $contrib = $this->createContrib($data);
        $this->login->logout();
        $this->assertSame(
            [
                'id_type_cotis'     => 1,
                'id_adh'            => 1,
                'date_enreg'        => 1,
                'date_debut_cotis'  => 1,
                'date_fin_cotis'    => 0,
                'montant_cotis'     => 0
            ],
            $this->contrib->getRequired()
        );

        $this->logSuperAdmin();
        $this->assertTrue($contrib->load($contrib->id));
        $this->assertNull($contrib->end_date);

        $data = [
            'id_adh' => $this->adh->id,
            'id_type_cotis' => 4, //donation
            'montant_cotis' => 1280,
            'type_paiement_cotis' => 4,
            'info_cotis' => 'FAKER' . $this->seed,
            'date_enreg' => $begin_date->format('Y-m-d'),
            'date_debut_cotis' => $begin_date->format('Y-m-d'),
            'date_fin_cotis' => $due_date->format('Y-m-d'),
        ];
        $this->createContrib($data);

        $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['args' => $this->contrib->id]);
        $this->assertSame(1280.00, $contrib->amount);
        $this->assertNull($contrib->end_date);

        //empty amount
        $data = [
            'id_adh' => $this->adh->id,
            'id_type_cotis' => 4, //donation
            'montant_cotis' => 0,
            'type_paiement_cotis' => 4,
            'info_cotis' => 'FAKER' . $this->seed,
            'date_enreg' => $begin_date->format('Y-m-d'),
            'date_debut_cotis' => $begin_date->format('Y-m-d'),
            'date_fin_cotis' => $due_date->format('Y-m-d'),
        ];
        $this->createContrib($data);

        $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['args' => $this->contrib->id]);
        $this->assertSame(0.00, $contrib->amount);
        $this->assertNull($contrib->end_date);
    }

    /**
     * Test contribution update
     */
    public function testContributionUpdate(): void
    {
        $this->logSuperAdmin();

        $this->getMemberOne();
        //create contribution for member
        $begin_date = new DateTime(); // 2020-11-07
        $begin_date->sub(new \DateInterval('P5M')); // 2020-06-07
        $begin_date->add(new \DateInterval('P3D')); // 2020-06-10

        $due_date = clone $begin_date;
        $due_date->add(new \DateInterval('P1Y'));
        $due_date->sub(new \DateInterval('P1D'));

        //instantiate contribution as annual fee
        $this->contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => [
                'type' => 1 //annual fee
            ]]
        );
        $this->assertSame(
            [
                'id_type_cotis'     => 1,
                'id_adh'            => 1,
                'date_enreg'        => 1,
                'date_debut_cotis'  => 1,
                'date_fin_cotis'    => 1, //should be 1
                'montant_cotis'     => 1 // should be 1
            ],
            $this->contrib->getRequired()
        );

        $data = [
            'id_adh' => $this->adh->id,
            'id_type_cotis' => 1, //annual fee
            'montant_cotis' => 0,
            'type_paiement_cotis' => 3,
            'info_cotis' => 'FAKER' . $this->seed,
            'date_enreg' => $begin_date->format('Y-m-d'),
            'date_debut_cotis' => $begin_date->format('Y-m-d'),
            'date_fin_cotis' => $due_date->format('Y-m-d'),
        ];

        $this->createContrib($data, $this->contrib);

        $this->assertSame(0.0, $this->contrib->amount);
        $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['args' => $this->contrib->id]);
        $this->assertSame(0.0, $contrib->amount);

        //change amount
        $data['montant_cotis'] = 42;
        $check = $contrib->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $contrib->store();
        $this->assertTrue($store);

        $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['args' => $this->contrib->id]);
        $this->assertSame(42.0, $contrib->amount);

        //change amount back to 0
        $data['montant_cotis'] = 0;
        $check = $contrib->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $contrib->store();
        $this->assertTrue($store);

        $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['args' => $this->contrib->id]);
        $this->assertSame(0.0, $contrib->amount);
    }

    /**
     * Moving a membership fee to another member updates both due dates
     */
    public function testMemberChangeUpdatesDeadlines(): void
    {
        $this->logSuperAdmin();

        $member_two = $this->getMemberTwo();
        $member_one = $this->getMemberOne();

        $data = $this->getContribData();
        $contrib = $this->createContrib($data);
        $due_date = $data['date_fin_cotis'];

        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member_one->id]);
        $this->assertSame($due_date, $member->rdue_date);
        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member_two->id]);
        $this->assertNull($member->rdue_date);

        //move contribution to the second member
        $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['args' => $contrib->id]);
        $data['id_adh'] = $member_two->id;
        $this->assertTrue($contrib->check($data, [], []));
        $this->assertTrue($contrib->store());

        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member_two->id]);
        $this->assertSame($due_date, $member->rdue_date);
        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member_one->id]);
        $this->assertNull($member->rdue_date);

        //and back, from the same instance
        $data['id_adh'] = $member_one->id;
        $this->assertTrue($contrib->check($data, [], []));
        $this->assertTrue($contrib->store());

        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member_one->id]);
        $this->assertSame($due_date, $member->rdue_date);
        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member_two->id]);
        $this->assertNull($member->rdue_date);
    }

    /**
     * Test end date retrieving
     * This is based on some Preferences parameters
     */
    public function testRetrieveEndDate(): void
    {
        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1]] //annual fee
        );

        // First, check for 12 months renewal
        $due_date = new DateTime();
        $due_date->add(new \DateInterval('P1Y'));
        $due_date->sub(new \DateInterval('P1D'));
        $this->assertSame($due_date->format('Y-m-d'), $contrib->end_date);

        // Second, test with beginning of membership date
        $this->preferences->pref_beg_membership = '29/05';
        $due_date = new DateTime();
        $due_date->setDate((int)date('Y'), 5, 28);
        if ($due_date <= new DateTime()) {
            $due_date->add(new \DateInterval('P1Y'));
        }

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1]] // annual fee
        );
        $this->assertSame($due_date->format('Y-m-d'), $contrib->end_date);

        // Third, test with beginning of membership date and 2 last months offered
        $begin_date = new DateTime();
        $begin_date->add(new \DateInterval('P1M'));
        $this->preferences->pref_beg_membership = $begin_date->format('01/m');
        $this->preferences->pref_membership_offermonths = 2;
        $due_date = new DateTime($begin_date->format('Y-m-01'));
        $due_date->add(new \DateInterval('P1Y'));
        $due_date->sub(new \DateInterval('P1D'));

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1]] // annual fee
        );
        $this->assertSame($due_date->format('Y-m-d'), $contrib->end_date);

        //then, test with a contribution type with a 2 months extension (will be ignored since we setup beg membershipe date)
        //create monthly fee type - 2 months extension
        $contribtype = new \Galette\Entity\ContributionsTypes($this->zdb);
        $this->assertTrue($contribtype->add(
            label: 'FAKER' . $this->seed,
            description: 'Fake description',
            amount: 10.00,
            extension: 2
        ));

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => $contribtype->id]] // "monthly" fee
        );
        $this->assertSame($due_date->format('Y-m-d'), $contrib->end_date);

        //reset
        $this->preferences->pref_beg_membership = $this->preferences->getDefaults()['pref_beg_membership'];
        $this->preferences->pref_membership_ext = $this->preferences->getDefaults()['pref_membership_ext'];
        $this->preferences->pref_membership_offermonths = $this->preferences->getDefaults()['pref_membership_offermonths'];

        //unset pref_beg_membership and pref_membership_ext
        $this->preferences->pref_beg_membership = '';
        //refused by the schema, which requires at least one month
        $this->setRawPreference('pref_membership_ext', 0);

        $this->expectException('RuntimeException');
        $this->expectExceptionMessage('Unable to define end date; none of pref_beg_membership nor pref_membership_ext are defined!');
        $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1]] //annual fee
        );
    }

    /**
     * Test monthly contribution
     */
    public function testMonthlyContribution(): void
    {
        //create monthly fee type - 2 months extension
        $contribtype = new \Galette\Entity\ContributionsTypes($this->zdb);
        $this->assertTrue($contribtype->add(
            label: 'FAKER' . $this->seed,
            description: 'Fake description',
            amount: 10.00,
            extension: 2
        ));

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => $contribtype->id]] //monthly fee
        );

        $due_date = new DateTime();
        $due_date->add(new \DateInterval('P2M'));
        $due_date->sub(new \DateInterval('P1D'));
        $this->assertSame($due_date->format('Y-m-d'), $contrib->end_date);
    }

    /**
     * Test checkOverlap method
     */
    public function testCheckOverlap(): void
    {
        $this->logSuperAdmin();
        $adh = $this->container->make(\Galette\Entity\Adherent::class);

        $check = $adh->check(
            [
                'nom_adh'                   => 'Overlapped',
                'date_crea_adh'             => date(_T("Y-m-d")),
                \Galette\Entity\Status::PK  => \Galette\Entity\Status::DEFAULT_STATUS,
                'fingerprint'               => 'FAKER' . $this->seed
            ],
            [],
            []
        );
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $adh->store();
        $this->assertTrue($store);

        //create first contribution for member
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);

        $now = new DateTime();
        $due_date = clone $now;
        $due_date->add(new \DateInterval('P1Y'));
        $due_date->sub(new \DateInterval('P1D'));
        $data = [
            \Galette\Entity\Adherent::PK            => $adh->id,
            \Galette\Entity\ContributionsTypes::PK  => 1, //annual fee
            'montant_cotis'                         => 20,
            'type_paiement_cotis'                   => \Galette\Entity\PaymentType::CHECK,
            'date_enreg'                            => $now->format(_T("Y-m-d")),
            'date_debut_cotis'                      => $now->format(_T("Y-m-d")),
            'date_fin_cotis'                        => $due_date->format(_T("Y-m-d")),
            'info_cotis'                            => 'FAKER' . $this->seed
        ];

        $check = $contrib->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($contrib->checkOverlap());

        $store = $contrib->store();
        $this->assertTrue($store);

        //load member from db
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $adh->id]);

        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $begin_date = clone $due_date;
        $begin_date->add(new \DateInterval('P1D'));
        $begin_date->sub(new \DateInterval('P3M'));
        $due_date = clone $begin_date;
        $due_date->add(new \DateInterval('P1Y'));
        $due_date->sub(new \DateInterval('P1D'));
        $data = [
            \Galette\Entity\Adherent::PK            => $adh->id,
            \Galette\Entity\ContributionsTypes::PK  => 1, //annual fee
            'montant_cotis'                         => 20,
            'type_paiement_cotis'                   => \Galette\Entity\PaymentType::CHECK,
            'date_enreg'                            => $now->format(_T("Y-m-d")),
            'date_debut_cotis'                      => $begin_date->format(_T("Y-m-d")),
            'date_fin_cotis'                        => $due_date->format(_T("Y-m-d")),
            'info_cotis'                            => 'FAKER' . $this->seed
        ];

        $check = $contrib->check($data, [], []);
        $this->assertSame(
            [
                '- Membership period overlaps period starting at ' . $now->format('Y-m-d')
            ],
            $check
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            '- Membership period overlaps period starting at ' . $now->format('Y-m-d')
        );

        //a period within an existing one overlaps as well
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $begin_date = clone $now;
        $begin_date->add(new \DateInterval('P3M'));
        $due_date = clone $now;
        $due_date->add(new \DateInterval('P6M'));
        $check = $contrib->check(
            [
                'date_debut_cotis'  => $begin_date->format(_T("Y-m-d")),
                'date_fin_cotis'    => $due_date->format(_T("Y-m-d")),
            ] + $data,
            [],
            []
        );
        $this->assertSame(
            [
                '- Membership period overlaps period starting at ' . $now->format('Y-m-d')
            ],
            $check
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            '- Membership period overlaps period starting at ' . $now->format('Y-m-d')
        );

        $this->expectException('RuntimeException');
        $this->expectExceptionMessage('Existing errors prevents storing contribution');
        $contrib->store();
    }

    /**
     * Test fields labels
     */
    public function testGetFieldLabel(): void
    {
        $this->assertSame(
            'Amount',
            $this->contrib->getFieldLabel('montant_cotis')
        );

        $this->assertSame(
            'Date of contribution',
            $this->contrib->getFieldLabel('date_debut_cotis')
        );

        $this->contrib->type = 1; //@phpstan-ignore assign.propertyType (class handle that)
        $this->assertSame(
            'Start date of membership',
            $this->contrib->getFieldLabel('date_debut_cotis')
        );

        $this->assertSame(
            'Comments',
            $this->contrib->getFieldLabel('info_cotis')
        );
    }

    /**
     * Test contribution loading
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testLoad(): void
    {
        $this->login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'isStaff', 'isAdmin'])
            ->getMock();
        $this->login->method('isLogged')->willReturn(true);
        $this->login->method('isStaff')->willReturn(true);
        $this->login->method('isAdmin')->willReturn(true);

        $this->getMemberOne();

        //create contribution for member
        $this->createContribution();

        $id = $this->contrib->id;
        $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['login' => $this->login]);

        $this->assertTrue($contrib->load((int)$id));
        $this->checkContribExpected($contrib);

        $this->assertFalse($contrib->load(1355522012));
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'No contribution #1355522012 (user )'
        );
    }

    /**
     * Test dynamic fields are looked up once when loading a contribution
     */
    public function testLoadDynamicFieldsOnce(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->createContribution();
        $id = (int)$this->contrib->id;

        $field_types = PREFIX_DB . \Galette\DynamicFields\DynamicField::TABLE;
        \Galette\Core\RowsCache::clear();
        $this->assertSame(
            1,
            $this->countQueries(
                fn() => $this->container->make(\Galette\Entity\Contribution::class, ['args' => $id]),
                $field_types
            )
        );

        $select = $this->zdb->select(\Galette\Entity\Contribution::TABLE);
        $select->where([\Galette\Entity\Contribution::PK => $id]);
        $row = $this->zdb->execute($select)->current();
        \Galette\Core\RowsCache::clear();
        $this->assertSame(
            1,
            $this->countQueries(
                fn() => $this->container->make(\Galette\Entity\Contribution::class, ['args' => $row]),
                $field_types
            )
        );
    }

    /**
     * Test contribution removal
     */
    public function testRemove(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->createContribution();

        $this->assertTrue($this->contrib->remove());
        $this->expectNoLogEntry();
        $this->assertFalse($this->contrib->remove());
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Contribution has not been removed!'
        );
    }

    /**
     * Test can* methods
     */
    public function testCan(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        //create contribution for member
        $this->createContribution();
        $contrib = $this->contrib;
        $this->login->logOut();

        $this->assertFalse($contrib->canShow($this->login));

        //Superadmin can fully change contributions
        $this->logSuperAdmin();

        $this->assertTrue($contrib->canShow($this->login));

        //logout
        $this->login->logOut();
        $this->assertFalse($this->login->isLogged());

        //Member can fully change its own contributions
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isLogged());
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $this->assertTrue($contrib->canShow($this->login));

        //logout
        $this->login->logOut();
        $this->assertFalse($this->login->isLogged());

        //Another member has no access
        $member2 = $this->getMemberTwo();
        $mdata = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isLogged());
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $this->assertFalse($contrib->canShow($this->login));

        //parents can chow change children contributions
        $this->getMemberOne();
        $member = $this->adh;
        $mdata = $this->dataAdherentOne();
        $this->logSuperAdmin();

        $child_data = [
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parent_id'     => $member->id,
            'attach'        => true,
            'login_adh'     => 'child.johny.doe',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $child = $this->createMember($child_data);
        $cid = self::notNull($child->id);

        //contribution for child
        $begin_date = new DateTime(); // 2020-11-07
        $begin_date->sub(new \DateInterval('P5M')); // 2020-06-07
        $begin_date->add(new \DateInterval('P3D')); // 2020-06-10

        $due_date = clone $begin_date;
        $due_date->add(new \DateInterval('P1Y'));
        $due_date->sub(new \DateInterval('P1D'));

        $data = [
            'id_adh' => $cid,
            'id_type_cotis' => 1,
            'montant_cotis' => 25,
            'type_paiement_cotis' => 3,
            'info_cotis' => 'FAKER' . $this->seed,
            'date_enreg' => $begin_date->format('Y-m-d'),
            'date_debut_cotis' => $begin_date->format('Y-m-d'),
            'date_fin_cotis' => $due_date->format('Y-m-d'),
        ];
        $ccontrib = $this->createContrib($data);

        $this->login->logOut();

        //load child from db
        $child = $this->container->make(\Galette\Entity\Adherent::class);
        $child->enableDep('parent');
        $this->assertTrue($child->load($cid));

        $this->assertSame($child_data['nom_adh'], $child->name);
        $this->assertInstanceOf(\Galette\Entity\Adherent::class, $child->parent);
        $this->assertSame($member->id, $child->parent->id);
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isLogged());
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $this->assertTrue($ccontrib->canShow($this->login));

        //logout
        $this->login->logOut();
        $this->assertFalse($this->login->isLogged());

        //tests for group managers
        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member2]));
        $this->assertTrue($g1->setMembers([$member]));

        $mdata = $this->dataAdherentTwo();
        $this->assertTrue($this->login->logIn($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($contrib->canShow($this->login));

        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:attach']);
        $this->assertTrue($contrib->canShow($this->login));
    }

    /**
     * "Now" dates for next year contribution tests.
     *
     * Subtracting one year from February 29th overflows to March 1st, which
     * used to break those tests on leap days (see https://bugs.galette.eu/issues/1796).
     *
     * @return array<string, array{now: string}>
     */
    public static function nextYearNowProvider(): array
    {
        return [
            //the originally reported failing case
            'February 29th (leap)'      => ['now' => '2024-02-29'],
            'end of February, leap year' => ['now' => '2024-02-28'],
            'end of February'           => ['now' => '2026-02-28'],
            'beginning of March'        => ['now' => '2026-03-01'],
            'end of December'           => ['now' => '2026-12-31'],
            //plain mid-month control case
            'mid-month control'         => ['now' => '2026-05-15'],
        ];
    }

    /**
     * Same day one year before the given date; clamped to the last day of
     * the month when it does not exist (2024-02-29 gives 2023-02-28).
     *
     * @param DateTime $date Reference date
     */
    private function oneYearBefore(DateTime $date): DateTime
    {
        $year = (int)$date->format('Y') - 1;
        $month = (int)$date->format('m');
        $last_day = (int)(new DateTime(sprintf('%04d-%02d-01', $year, $month)))->format('t');
        $day = min((int)$date->format('d'), $last_day);
        return new DateTime(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }

    /**
     * Test next year contribution
     *
     * @param string $now Date to freeze "now" to
     */
    #[DataProvider('nextYearNowProvider')]
    public function testNextYear(string $now): void
    {
        $this->setFakeTime($now . ' 12:00:00');

        $this->logSuperAdmin();
        $this->getMemberOne();

        //create contribution for member
        $ny_begin_date = new DateTime((new DateTime())->format('Y-m-d'));
        $begin_date = $this->oneYearBefore($ny_begin_date);
        $end_date = clone $begin_date;
        $end_date->add(new \DateInterval('P12M'));
        $end_date->sub(new \DateInterval('P1D'));

        $data = [
            'id_adh' => $this->adh->id,
            'id_type_cotis' => 1, //contribution
            'montant_cotis' => 100,
            'type_paiement_cotis' => 3,
            'info_cotis' => 'FAKER' . $this->seed,
            'date_enreg' => $begin_date->format('Y-m-d'),
            'date_debut_cotis' => $begin_date->format('Y-m-d'),
            'duree_mois_cotis' => 12
        ];
        $this->createContrib($data);

        $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['args' => $this->contrib->id]);
        $this->assertSame(100.00, $contrib->amount);
        $this->assertSame($end_date->format('Y-m-d'), $contrib->end_date);

        $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['args' => ['type' => 1, 'adh' => $this->adh->id]]);
        $this->assertSame($ny_begin_date->format('Y-m-d'), $contrib->begin_date);
    }

    /**
     * Test next year contribution from a 0.9.x
     *
     * @param string $now Date to freeze "now" to
     */
    #[DataProvider('nextYearNowProvider')]
    public function testNextYearFrom096(string $now): void
    {
        $this->setFakeTime($now . ' 12:00:00');

        $this->logSuperAdmin();
        $this->getMemberOne();

        //create contribution for member; 0.9.x ended contributions on the
        //same day as they began, one year later: that is today, except on
        //February 29th where it is the day before.
        $ny_begin_date = new DateTime((new DateTime())->format('Y-m-d'));
        $begin_date = $this->oneYearBefore($ny_begin_date);
        $due_date = clone $begin_date;
        $due_date->add(new \DateInterval('P1Y'));
        $end_date = clone $due_date;

        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $insert = $this->zdb->insert(\Galette\Entity\Contribution::TABLE);
        $insert->values(
            [
                'id_adh' => $this->adh->id,
                'id_type_cotis' => 1, //contribution
                'montant_cotis' => 100,
                'type_paiement_cotis' => 3,
                'info_cotis' => 'FAKER' . $this->seed,
                'date_enreg' => $begin_date->format('Y-m-d'),
                'date_debut_cotis' => $begin_date->format('Y-m-d'),
                'date_fin_cotis' => $due_date->format('Y-m-d')
            ]
        );
        $add = $this->zdb->execute($insert);
        $this->assertCount(1, $add);
        $contribution_id = (int)($add->getGeneratedValue() ?? $this->zdb->getLastGeneratedValue($contrib));

        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update->set(
            ['date_echeance' => $due_date->format('Y-m-d')]
        )->where(
            [\Galette\Entity\Adherent::PK => $this->adh->id]
        );
        $this->zdb->execute($update);

        $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['args' => $contribution_id]);
        $this->assertSame(100.00, $contrib->amount);
        $this->assertSame($end_date->format('Y-m-d'), $contrib->end_date);

        //next contribution starts the day after due date: tomorrow when member
        //is still up to date today, today when membership ended yesterday
        $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['args' => ['type' => 1, 'adh' => $this->adh->id, 'payment_type' => 1]]);
        $ny_begin_date = clone $due_date;
        $ny_begin_date->add(new \DateInterval('P1D'));
        $this->assertSame($ny_begin_date->format('Y-m-d'), $contrib->begin_date);

        //0.9.x contributions ended on the next begin date; starting the new one
        //on that very day must not be considered as an overlap
        //see https://bugs.galette.eu/issues/1762
        $ny_end_date = clone $due_date;
        $ny_end_date->add(new \DateInterval('P1Y'));
        $ny_end_date->sub(new \DateInterval('P1D'));
        $check = $contrib->check(
            [
                'type_paiement_cotis' => 1,
                'montant_cotis' => 1,
                'info_cotis' => 'FAKER' . $this->seed,
                'date_debut_cotis' => $due_date->format(_T('Y-m-d')),
                'date_fin_cotis' => $ny_end_date->format(_T('Y-m-d')),
            ],
            [],
            []
        );
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $contrib->store();
        $this->assertTrue($store);
        $this->assertSame($due_date->format('Y-m-d'), $contrib->begin_date);
    }

    /**
     * Test next year contribution with a beginning of membership date set.
     * When the member is already up to date for the current period, a new
     * contribution must start on the next membership begin date - not overlap
     * the existing one.
     */
    public function testNextYearWithBeginMembership(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();

        //membership begins the first day of next month
        $beg_membership = new DateTime();
        $beg_membership->add(new \DateInterval('P1M'));
        $beg_membership = new DateTime($beg_membership->format('Y-m-01'));

        //current period ends the day before the membership begin date (in the future)
        $due_date = clone $beg_membership;
        $due_date->sub(new \DateInterval('P1D'));

        //current period begin date
        $begin_date = clone $beg_membership;
        $begin_date->sub(new \DateInterval('P1Y'));

        $this->preferences->pref_beg_membership = $beg_membership->format('01/m');
        $this->preferences->pref_membership_ext = '';

        //existing contribution covering the current period
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $insert = $this->zdb->insert(\Galette\Entity\Contribution::TABLE);
        $insert->values(
            [
                'id_adh' => $this->adh->id,
                'id_type_cotis' => 1, //contribution
                'montant_cotis' => 100,
                'type_paiement_cotis' => 3,
                'info_cotis' => 'FAKER' . $this->seed,
                'date_enreg' => $begin_date->format('Y-m-d'),
                'date_debut_cotis' => $begin_date->format('Y-m-d'),
                'date_fin_cotis' => $due_date->format('Y-m-d')
            ]
        );
        $add = $this->zdb->execute($insert);
        $this->assertCount(1, $add);

        //next contribution must start on the next membership begin date and
        //cover the whole next period
        $ny_end_date = clone $beg_membership;
        $ny_end_date->add(new \DateInterval('P1Y'));
        $ny_end_date->sub(new \DateInterval('P1D'));

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1, 'adh' => $this->adh->id]]
        );

        //reset preferences before asserting, so a failure does not leak
        $this->preferences->pref_beg_membership = $this->preferences->getDefaults()['pref_beg_membership'];
        $this->preferences->pref_membership_ext = $this->preferences->getDefaults()['pref_membership_ext'];

        $this->assertSame($beg_membership->format('Y-m-d'), $contrib->begin_date);
        $this->assertSame($ny_end_date->format('Y-m-d'), $contrib->end_date);
    }

    /**
     * Test offered months with a beginning of membership date set.
     *
     * Offering months is only compatible with beginning of membership
     * (pref_membership_ext must be empty). Two situations are checked:
     * - a brand new member subscribing within the offered months window gets
     *   the remaining months for free and the next full period;
     * - a member already up to date must NOT get the offer applied a second
     *   time: the continuous renewal already covers the next full period.
     */
    public function testNextYearWithBeginMembershipAndOfferedMonths(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();

        //membership begins the first day of next month, so "now" always falls
        //within the offered months window below.
        $beg_membership = new DateTime();
        $beg_membership->add(new \DateInterval('P1M'));
        $beg_membership = new DateTime($beg_membership->format('Y-m-01'));

        $this->preferences->pref_beg_membership = $beg_membership->format('01/m');
        $this->preferences->pref_membership_ext = '';
        $this->preferences->pref_membership_offermonths = 2;

        //the contribution always ends the day before the next membership begin
        //date, one year later - the offer must not add an extra year on top.
        $end_date = clone $beg_membership;
        $end_date->add(new \DateInterval('P1Y'));
        $end_date->sub(new \DateInterval('P1D'));

        //case 1: brand new member (no contribution yet). The current period
        //started one year before the next begin date and is offered for free.
        $new_begin_date = clone $beg_membership;
        $new_begin_date->sub(new \DateInterval('P1Y'));

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1, 'adh' => $this->adh->id]]
        );
        $this->assertSame($new_begin_date->format('Y-m-d'), $contrib->begin_date);
        $this->assertSame($end_date->format('Y-m-d'), $contrib->end_date);

        //case 2: member already up to date for the current period.
        $due_date = clone $beg_membership;
        $due_date->sub(new \DateInterval('P1D'));
        $begin_date = clone $beg_membership;
        $begin_date->sub(new \DateInterval('P1Y'));

        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $insert = $this->zdb->insert(\Galette\Entity\Contribution::TABLE);
        $insert->values(
            [
                'id_adh' => $this->adh->id,
                'id_type_cotis' => 1, //contribution
                'montant_cotis' => 100,
                'type_paiement_cotis' => 3,
                'info_cotis' => 'FAKER' . $this->seed,
                'date_enreg' => $begin_date->format('Y-m-d'),
                'date_debut_cotis' => $begin_date->format('Y-m-d'),
                'date_fin_cotis' => $due_date->format('Y-m-d')
            ]
        );
        $add = $this->zdb->execute($insert);
        $this->assertCount(1, $add);

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1, 'adh' => $this->adh->id]]
        );

        //reset preferences before asserting, so a failure does not leak
        $this->preferences->pref_beg_membership = $this->preferences->getDefaults()['pref_beg_membership'];
        $this->preferences->pref_membership_ext = $this->preferences->getDefaults()['pref_membership_ext'];
        $this->preferences->pref_membership_offermonths = $this->preferences->getDefaults()['pref_membership_offermonths'];

        //the new contribution starts the day after the current end of membership
        //and covers the next full period, without the offer being applied twice.
        $this->assertSame($beg_membership->format('Y-m-d'), $contrib->begin_date);
        $this->assertSame($end_date->format('Y-m-d'), $contrib->end_date);
    }

    /**
     * Critical "now" dates for membership renewal.
     *
     * Each entry pins "now" to the very last valid day of a membership period
     * (the day before the next membership begin date). These are the dates that
     * used to break: for instance a member renewing on July 31st (period ending
     * that day, next period starting on August 1st) got a contribution starting
     * one year in the past, while the same scenario on August 1st worked fine.
     *
     * The list focuses on month/year boundaries and leap years, which is where
     * date arithmetic (adding/subtracting months or years) overflows.
     *
     * @return array<string, array{now: string}>
     */
    public static function lastMembershipDayProvider(): array
    {
        return [
            //the originally reported failing case (PR opened on July 31st)
            'end of July (reported)'  => ['now' => '2026-07-31'],
            //end of a 30-days month
            'end of June'             => ['now' => '2026-06-30'],
            //end of February, non leap year
            'end of February'         => ['now' => '2026-02-28'],
            //end of February, leap year (2024-02-29 minus one year is invalid)
            'end of February (leap)'  => ['now' => '2024-02-29'],
            //month before a short month (Jan 31st + 1 month overflows)
            'end of January'          => ['now' => '2026-01-31'],
            //year boundary
            'end of December'         => ['now' => '2026-12-31'],
            //plain mid-month control case, must keep working too
            'mid-month control'       => ['now' => '2026-05-15'],
        ];
    }

    /**
     * A member renewing on the very last valid day of their membership must get
     * a contribution continuing the current period (starting the day after the
     * current end of membership), never one starting a year in the past.
     *
     * This is a regression test for the July 31st failure: the check comparing
     * the stored due date (midnight) against "now" (with the current time)
     * wrongly considered an up-to-date member as expired on their last valid day.
     *
     * @param string $now Date to freeze "now" to (last valid membership day)
     */
    #[DataProvider('lastMembershipDayProvider')]
    public function testRenewalOnLastMembershipDay(string $now): void
    {
        //freeze the clock at noon on the given day
        $this->setFakeTime($now . ' 12:00:00');

        $this->logSuperAdmin();
        $this->getMemberOne();

        //today is the last valid day; the next period begins tomorrow
        $today = new DateTime((new DateTime())->format('Y-m-d'));
        $next_begin_date = clone $today;
        $next_begin_date->add(new \DateInterval('P1D'));

        //current period begins one year before the next begin date
        $begin_date = clone $next_begin_date;
        $begin_date->sub(new \DateInterval('P1Y'));

        $this->preferences->pref_beg_membership = $next_begin_date->format('d/m');
        $this->preferences->pref_membership_ext = '';

        //existing contribution covering the current period, ending today
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $insert = $this->zdb->insert(\Galette\Entity\Contribution::TABLE);
        $insert->values(
            [
                'id_adh' => $this->adh->id,
                'id_type_cotis' => 1, //contribution
                'montant_cotis' => 100,
                'type_paiement_cotis' => 3,
                'info_cotis' => 'FAKER' . $this->seed,
                'date_enreg' => $begin_date->format('Y-m-d'),
                'date_debut_cotis' => $begin_date->format('Y-m-d'),
                'date_fin_cotis' => $today->format('Y-m-d')
            ]
        );
        $add = $this->zdb->execute($insert);
        $this->assertCount(1, $add);

        //the renewal must cover the next full period
        $ny_end_date = clone $next_begin_date;
        $ny_end_date->add(new \DateInterval('P1Y'));
        $ny_end_date->sub(new \DateInterval('P1D'));

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1, 'adh' => $this->adh->id]]
        );

        //reset preferences before asserting, so a failure does not leak
        $this->preferences->pref_beg_membership = $this->preferences->getDefaults()['pref_beg_membership'];
        $this->preferences->pref_membership_ext = $this->preferences->getDefaults()['pref_membership_ext'];

        $this->assertSame(
            $next_begin_date->format('Y-m-d'),
            $contrib->begin_date,
            'Renewal on the last valid day must start on the next membership begin date'
        );
        $this->assertSame($ny_end_date->format('Y-m-d'), $contrib->end_date);
    }

    /**
     * Same as testRenewalOnLastMembershipDay, with a membership extension
     * instead of a beginning of membership date: a member renewing on their
     * very last valid day must get a contribution starting the day after,
     * not one starting today and overlapping the current period.
     *
     * @param string $now Date to freeze "now" to (last valid membership day)
     */
    #[DataProvider('lastMembershipDayProvider')]
    public function testRenewalOnLastMembershipDayWithExtension(string $now): void
    {
        //freeze the clock at noon on the given day
        $this->setFakeTime($now . ' 12:00:00');

        $this->logSuperAdmin();
        $this->getMemberOne();

        //today is the last valid day; the next period begins tomorrow
        $today = new DateTime((new DateTime())->format('Y-m-d'));
        $next_begin_date = clone $today;
        $next_begin_date->add(new \DateInterval('P1D'));

        //any begin date in the past will do
        $begin_date = clone $today;
        $begin_date->sub(new \DateInterval('P6M'));

        //existing contribution ending today
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $insert = $this->zdb->insert(\Galette\Entity\Contribution::TABLE);
        $insert->values(
            [
                'id_adh' => $this->adh->id,
                'id_type_cotis' => 1, //contribution
                'montant_cotis' => 100,
                'type_paiement_cotis' => 3,
                'info_cotis' => 'FAKER' . $this->seed,
                'date_enreg' => $begin_date->format('Y-m-d'),
                'date_debut_cotis' => $begin_date->format('Y-m-d'),
                'date_fin_cotis' => $today->format('Y-m-d')
            ]
        );
        $add = $this->zdb->execute($insert);
        $this->assertCount(1, $add);

        //the renewal must cover the next full period
        $ny_end_date = clone $next_begin_date;
        $ny_end_date->add(new \DateInterval('P12M'));
        $ny_end_date->sub(new \DateInterval('P1D'));

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1, 'adh' => $this->adh->id, 'payment_type' => 1]]
        );

        $this->assertSame(
            $next_begin_date->format('Y-m-d'),
            $contrib->begin_date,
            'Renewal on the last valid day must start the day after'
        );
        $this->assertSame($ny_end_date->format('Y-m-d'), $contrib->end_date);

        $check = $contrib->check(['type_paiement_cotis' => 1, 'montant_cotis' => 1, 'info_cotis' => 'FAKER' . $this->seed], [], []);
        $this->assertTrue($check);
        $this->assertTrue($contrib->store());
    }

    /**
     * Months of continuity and lateness, with expected continuity of membership
     *
     * @return array<string, array{int, string, bool}>
     */
    public static function lateRenewalProvider(): array
    {
        return [
            'no continuity' => [0, 'P1M', false],
            'within continuity' => [2, 'P1M', true],
            'beyond continuity' => [2, 'P3M', false],
            'on time, no continuity' => [0, 'P0D', true],
        ];
    }

    /**
     * A late renewal with a membership extension continues the previous
     * membership when paid within the continuity months, and starts on the
     * payment date otherwise
     *
     * @param int    $months     Months late for membership continuity
     * @param string $late       Time since the end of membership
     * @param bool   $continuous Whether the renewal continues the previous membership
     */
    #[DataProvider('lateRenewalProvider')]
    public function testLateRenewalWithExtension(int $months, string $late, bool $continuous): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->preferences->pref_membership_continuity = $months;

        $today = new DateTime((new DateTime())->format('Y-m-d'));
        $due_date = clone $today;
        $due_date->sub(new \DateInterval($late));
        $begin_date = clone $due_date;
        $begin_date->sub(new \DateInterval('P6M'));

        //existing contribution, ended $late ago
        $insert = $this->zdb->insert(\Galette\Entity\Contribution::TABLE);
        $insert->values(
            [
                'id_adh' => $this->adh->id,
                'id_type_cotis' => 1, //contribution
                'montant_cotis' => 100,
                'type_paiement_cotis' => 3,
                'info_cotis' => 'FAKER' . $this->seed,
                'date_enreg' => $begin_date->format('Y-m-d'),
                'date_debut_cotis' => $begin_date->format('Y-m-d'),
                'date_fin_cotis' => $due_date->format('Y-m-d')
            ]
        );
        $add = $this->zdb->execute($insert);
        $this->assertCount(1, $add);

        if ($continuous) {
            $expected_begin = clone $due_date;
            $expected_begin->add(new \DateInterval('P1D'));
        } else {
            $expected_begin = clone $today;
        }
        $expected_end = clone $expected_begin;
        $expected_end->add(new \DateInterval('P12M'));
        $expected_end->sub(new \DateInterval('P1D'));

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1, 'adh' => $this->adh->id, 'payment_type' => 1]]
        );
        $this->preferences->pref_membership_continuity = $this->preferences->getDefaults()['pref_membership_continuity'];

        $this->assertSame($expected_begin->format('Y-m-d'), $contrib->begin_date);
        $this->assertSame($expected_end->format('Y-m-d'), $contrib->end_date);
    }

    /**
     * End of membership, continuity months, payment date, and expected continuity
     *
     * @return array<string, array{string, int, string, bool}>
     */
    public static function continuityBoundsProvider(): array
    {
        return [
            'month end, last continuity day' => ['2026-12-31', 2, '2027-02-28', true],
            'month end, no overflow' => ['2026-12-31', 2, '2027-03-01', false],
            'leap year, last continuity day' => ['2027-12-31', 2, '2028-02-29', true],
            'leap year, no overflow' => ['2027-12-31', 2, '2028-03-01', false],
            'clamped day, last continuity day' => ['2026-01-30', 1, '2026-02-28', true],
            'clamped day, no overflow' => ['2026-01-30', 1, '2026-03-01', false],
            'short month end stays an end' => ['2026-02-28', 1, '2026-03-31', true],
            'mid month, last continuity day' => ['2026-04-15', 1, '2026-05-15', true],
            'mid month, day after' => ['2026-04-15', 1, '2026-05-16', false],
        ];
    }

    /**
     * Continuity months are added calendar-wise, without overflowing into the next month
     *
     * @param string $due_date   End of the previous membership
     * @param int    $months     Months late for membership continuity
     * @param string $now        Payment date
     * @param bool   $continuous Whether the renewal continues the previous membership
     */
    #[DataProvider('continuityBoundsProvider')]
    public function testLateRenewalContinuityBounds(string $due_date, int $months, string $now, bool $continuous): void
    {
        $this->setFakeTime($now . ' 12:00:00');

        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->preferences->pref_membership_continuity = $months;

        $due = new DateTime($due_date);
        $begin_date = clone $due;
        $begin_date->sub(new \DateInterval('P6M'));

        $insert = $this->zdb->insert(\Galette\Entity\Contribution::TABLE);
        $insert->values(
            [
                'id_adh' => $this->adh->id,
                'id_type_cotis' => 1, //contribution
                'montant_cotis' => 100,
                'type_paiement_cotis' => 3,
                'info_cotis' => 'FAKER' . $this->seed,
                'date_enreg' => $begin_date->format('Y-m-d'),
                'date_debut_cotis' => $begin_date->format('Y-m-d'),
                'date_fin_cotis' => $due->format('Y-m-d')
            ]
        );
        $add = $this->zdb->execute($insert);
        $this->assertCount(1, $add);

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1, 'adh' => $this->adh->id, 'payment_type' => 1]]
        );
        $this->preferences->pref_membership_continuity = $this->preferences->getDefaults()['pref_membership_continuity'];

        $expected_begin = $continuous ? $due->add(new \DateInterval('P1D'))->format('Y-m-d') : $now;
        $this->assertSame($expected_begin, $contrib->begin_date);
    }

    /**
     * Test contribution end date is set after start date - when relevant
     */
    public function testEndDateBeforeStartDate(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();

        $now = new DateTime(); // 2020-11-07
        $begin_date = clone $now;

        $due_date = clone $now; //due date is before begin date
        $due_date->sub(new \DateInterval('P1Y')); // 2019-11-07

        $contrib_data = $this->getContribData();
        $contrib_data['date_debut_cotis'] = $begin_date->format('Y-m-d');
        $contrib_data['duree_mois_cotis'] = 6;
        $contrib_data['date_fin_cotis'] = $due_date->format('Y-m-d');

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1]] //annual fee
        );
        $check = $contrib->check($contrib_data, [], []);
        $this->assertTrue($check);
        $this->assertSame($contrib->begin_date, $contrib_data['date_debut_cotis']);
        //end date is calculated, not the one sent
        $this->assertNotSame($contrib->end_date, $contrib_data['date_fin_cotis']);
        $this->preferences->pref_beg_membership = '01/09';
        $this->preferences->pref_membership_ext = '';

        $this->assertTrue($this->preferences->store());

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1]] //annual fee
        );
        $check = $contrib->check($contrib_data, [], []);

        $this->preferences->pref_beg_membership = $this->preferences->getDefaults()['pref_beg_membership'];
        $this->preferences->pref_membership_ext = $this->preferences->getDefaults()['pref_membership_ext'];
        $this->assertTrue($this->preferences->store());

        $this->assertEquals($contrib->begin_date, $contrib_data['date_debut_cotis']);
        $this->assertNotTrue($check);
        $this->expectLogEntry(\Analog\Analog::ERROR, '- The end date must be after the start date!');
        $this->assertSame(['- The end date must be after the start date!'], $check);
    }

    /**
     * Test a membership extension posted without a contribution type
     */
    public function testDurationWithoutType(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();

        $contrib_data = $this->getContribData();
        $contrib_data['id_type_cotis'] = '';
        $contrib_data['duree_mois_cotis'] = 6;

        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $check = $contrib->check($contrib_data, $contrib->getRequired(), []);
        $this->assertIsArray($check);
        $this->assertCount(1, $check);
        $this->assertStringContainsString('href="#id_type_cotis"', $check[0]);
        $this->expectLogEntry(\Analog\Analog::ERROR, $check[0]);
    }

    /**
     * Test amount that is not a number
     */
    public function testCheckInvalidAmount(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();

        $contrib_data = $this->getContribData();
        $contrib_data['montant_cotis'] = 'abc';
        $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['args' => ['type' => 1]]);

        $expected = ['Amount must be a positive number'];
        $this->assertSame($expected, $contrib->check($contrib_data, [], []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);
    }

    /**
     * Test login checks
     */
    public function testCheckLogin(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->login->logout();

        $now = new DateTime(); // 2020-11-07
        $begin_date = clone $now;

        $due_date = clone $now; //due date is before begin date
        $due_date->sub(new \DateInterval('P1Y')); // 2019-11-07

        $contrib_data = $this->getContribData();
        $contrib_data['date_debut_cotis'] = $begin_date->format('Y-m-d');
        $contrib_data['duree_mois_cotis'] = 6;
        $contrib_data['date_fin_cotis'] = $due_date->format('Y-m-d');

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => ['type' => 1]] //annual fee
        );

        //user not logged-in, check fails.
        $check = $contrib->check($contrib_data, [], []);
        $this->assertNotTrue($check);
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'Please select a member from a group you manage.'
        );
        $this->assertSame(
            $check,
            [
                '- Please select a member from a group you manage.',
            ]
        );

        //force no check login, check passes
        $check = $contrib->setNoCheckLogin()->check($contrib_data, [], []);
        $this->assertTrue($check);
        $this->expectNoLogEntry();
    }

    /**
     * Test contributions are loaded and changed with edit permission alone
     */
    public function testEditScope(): void
    {
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'contribution:create']);
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'contribution:edit');
        try {
            $this->logSuperAdmin();
            $member_two = $this->getMemberTwo();
            $this->createContribution();
            $contrib_id = $this->contrib->id;
            $data = $this->getContribData();
            $this->login->logOut();

            $group = $this->logGroupManager();
            $this->assertTrue($group->setMembers([$member_two]));

            $contribution = $this->container->make(\Galette\Entity\Contribution::class);
            $this->assertTrue($contribution->load($contrib_id));
            $this->assertTrue($contribution->canEdit($this->login));
            $data['montant_cotis'] = 93;
            $this->assertTrue($contribution->check($data, $contribution->getRequired(), []));

            //a new contribution still requires create permission
            $contribution = $this->container->make(\Galette\Entity\Contribution::class, ['args' => ['type' => 1]]);
            $check = $contribution->check($data, $contribution->getRequired(), []);
            $this->assertIsArray($check);
            $this->assertContains('- Please select a member from a group you manage.', $check);
            $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been threw attempting to edit/store a contribution');
        } finally {
            $this->login->logOut();
            $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'contribution:create']);
            $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:edit');
        }
    }

    /**
     * Test attaching a contribution to a transaction is checked on that transaction
     */
    public function testAttachScope(): void
    {
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:attach');
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['transaction:read', 'contribution:create']);
        try {
            $this->logSuperAdmin();
            $member_two = $this->getMemberTwo();
            $transaction = $this->container->make(\Galette\Entity\Transaction::class);
            $this->assertTrue(
                $transaction->check(
                    [
                        'id_adh' => $member_two->id,
                        'trans_date' => (new DateTime())->format('Y-m-d'),
                        'trans_amount' => 92,
                        'trans_desc' => 'FAKER' . $this->seed,
                        'type_paiement_trans' => 6,
                    ],
                    [],
                    []
                )
            );
            $this->assertTrue($transaction->store($this->history));
            $data = $this->getContribData();
            $data[\Galette\Entity\Transaction::PK] = $transaction->id;
            $this->login->logOut();

            $group = $this->logGroupManager();
            $this->assertTrue($group->setMembers([$member_two]));

            $contribution = $this->container->make(\Galette\Entity\Contribution::class, ['args' => ['type' => 1]]);
            $check = $contribution->check($data, $contribution->getRequired(), []);
            $this->assertIsArray($check);
            $this->assertContains('- You are not allowed to attach a contribution to this transaction!', $check);
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                'Trying to attach a contribution to transaction #' . $transaction->id . ' without appropriate permissions'
            );
            $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been threw attempting to edit/store a contribution');

            $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:attach');
            $contribution = $this->container->make(\Galette\Entity\Contribution::class, ['args' => ['type' => 1]]);
            $this->assertTrue($contribution->check($data, $contribution->getRequired(), []));
        } finally {
            $this->login->logOut();
            $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:attach');
        }
    }

    /**
     * Test errors on posted values
     */
    public function testCheckErrors(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $contribution = $this->container->make(\Galette\Entity\Contribution::class, ['args' => ['type' => 1]]);
        $data = [
            \Galette\Entity\ContributionsTypes::PK => 1,
            'montant_cotis' => ' not an amount ',
            'type_paiement_cotis' => 6,
            'date_debut_cotis' => (new DateTime())->format('Y-m-d'),
        ];
        $check = $contribution->check($data, $contribution->getRequired(), []);
        $this->assertSame(
            [
                'Amount must be a positive number',
                sprintf(
                    '- Mandatory field %1$s empty.',
                    '<a href="#id_adh">' . $contribution->getFieldLabel('id_adh') . '</a>'
                ),
            ],
            $check
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been threw attempting to edit/store a contribution');

        //values checked again only log an information
        $check = $contribution->check($data, $contribution->getRequired(), [], quiet: true);
        $this->assertIsArray($check);
        $this->assertCount(2, $check);
        $this->expectLogEntry(\Analog\Analog::INFO, 'Some errors has been threw attempting to edit/store a contribution');

        $data['montant_cotis'] = ' 12,5 ';
        $data['id_adh'] = $this->adh->id;
        $this->assertTrue($contribution->check($data, $contribution->getRequired(), []));
        $this->assertSame(12.5, $contribution->amount);
        $this->login->logOut();
    }

    /**
     * Test decimals of an amount, once the currency has none
     */
    public function testAmountDecimals(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $data = $this->getContribData();
        $data['montant_cotis'] = '12,50';
        $id = $this->createContrib($data)->id;

        $this->preferences->pref_currency = 'XPF';
        try {
            //already stored: the contribution can still be edited
            $contrib = $this->container->make(\Galette\Entity\Contribution::class, ['args' => $id]);
            $this->assertTrue($contrib->check($data, [], []));

            $data['montant_cotis'] = '12.4';
            $expected = ['Amounts have no decimals in the currency of the association'];
            $this->assertSame($expected, $contrib->check($data, [], []));
            //still refused when checked again
            $this->assertSame($expected, $contrib->check($data, [], []));
            $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

            $data['montant_cotis'] = '12';
            $this->assertTrue($contrib->check($data, [], []));
        } finally {
            $this->preferences->pref_currency = '';
        }
    }
}
