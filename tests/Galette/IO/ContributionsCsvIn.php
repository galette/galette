<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\IO;

use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\PaymentType;
use Galette\Events\GaletteEvent;
use Galette\IO\CsvOut;
use Galette\Tests\GaletteTestCase;
use Safe\DateTime;

use function Safe\file_put_contents;
use function Safe\unlink;

/**
 * ContributionsCsvIn tests class
 *
 * An import rolls its own transaction back on error or dry run, which would
 * take the test transaction away: nothing is wrapped here, tearDown() cleans up.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ContributionsCsvIn extends GaletteTestCase
{
    private const string FILE = 'test-contributions-import.csv';
    private const int FEE = 1;
    private const int DONATION = 5;

    protected int $seed = 20261213101530;
    protected bool $db_transactions = false;

    private \Galette\IO\ContributionsCsvIn $csv;
    private int $one;
    private int $two;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->logSuperAdmin();
        $this->one = self::notNull($this->getMemberOne()->id);
        $this->two = self::notNull($this->getMemberTwo()->id);
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->zdb->execute($this->zdb->delete(Contribution::TABLE));
        $this->cleanMembers();
        $this->zdb->execute($this->zdb->delete(\Galette\Core\History::TABLE));

        if (file_exists(GALETTE_IMPORTS_PATH . self::FILE)) {
            unlink(GALETTE_IMPORTS_PATH . self::FILE);
        }

        $defaults = $this->preferences->getDefaults();
        $this->preferences->pref_beg_membership = $defaults['pref_beg_membership'];
        $this->preferences->pref_membership_ext = $defaults['pref_membership_ext'];
        $this->login->logOut();

        parent::tearDown();
    }

    /**
     * Write a file to the imports directory, and import it
     *
     * @param array<string>        $header Column names
     * @param array<array<string>> $rows   Rows
     * @param bool                 $dryrun Dry run
     * @param string               $prefix What file begins with
     *
     * @phpstan-impure
     */
    private function import(
        array $header,
        array $rows,
        bool $dryrun = false,
        string $prefix = CsvOut::UTF8_BOM
    ): bool|int {
        $content = $prefix;
        foreach ([$header, ...$rows] as $line) {
            $content .= '"' . implode('";"', $line) . "\"\r\n";
        }
        file_put_contents(GALETTE_IMPORTS_PATH . self::FILE, $content);

        $this->csv = $this->container->make(\Galette\IO\ContributionsCsvIn::class);
        return $this->csv->import(self::FILE, $dryrun);
    }

    /**
     * Check errors of the last import, which are logged as well
     *
     * @param array<string> $expected Expected errors
     */
    private function assertErrors(array $expected): void
    {
        $this->assertSame($expected, $this->csv->getErrors());
        foreach (array_unique($expected) as $error) {
            $this->expectLogEntry(\Analog\Analog::ERROR, '[Galette\IO\ContributionsCsvIn] ' . $error);
        }
    }

    /**
     * Get stored contributions
     *
     * @return array<int, array<string, mixed>>
     */
    private function getContributions(): array
    {
        $select = $this->zdb->select(Contribution::TABLE);
        $select->order(Contribution::PK);
        $list = [];
        foreach ($this->zdb->execute($select) as $row) {
            $list[] = (array)$row;
        }
        return $list;
    }

    /**
     * Get due date of a member
     *
     * @param int $id Member identifier
     */
    private function getDueDate(int $id): ?string
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->columns(['date_echeance'])->where([Adherent::PK => $id]);
        return $this->zdb->executeRow($select)->date_echeance;
    }

    /**
     * Test every member key finds the member, alone or together
     */
    public function testMemberKeys(): void
    {
        $update = $this->zdb->update(Adherent::TABLE);
        $update->set(['num_adh' => 'NUM-One'])->where([Adherent::PK => $this->one]);
        $this->zdb->execute($update);
        $email = (string)$this->dataAdherentOne()['email_adh'];

        $result = $this->import(
            ['id_adh', 'num_adh', 'email_adh', 'nom_adh', 'prenom_adh', 'id_type_cotis', 'montant_cotis'],
            [
                [(string)$this->one, '', '', '', '', (string)self::DONATION, '1'],
                ['', 'num-one', '', '', '', (string)self::DONATION, '2'],
                ['', '', strtoupper($email), '', '', (string)self::DONATION, '3'],
                ['', '', '', 'durand', 'RENÉ', (string)self::DONATION, '4,5'],
                [(string)$this->one, ' NUM-One ', $email, 'Durand', 'René', (string)self::DONATION, '5'],
            ]
        );
        $this->assertSame([], $this->csv->getErrors());
        $this->assertTrue($result);
        $this->assertSame(['rows' => 5, 'created' => 5], $this->csv->getStats());

        $contributions = $this->getContributions();
        $this->assertCount(5, $contributions);
        $amounts = [];
        foreach ($contributions as $contribution) {
            $this->assertSame($this->one, (int)$contribution['id_adh']);
            $this->assertSame(self::DONATION, (int)$contribution['id_type_cotis']);
            $this->assertSame(PaymentType::CHECK, (int)$contribution['type_paiement_cotis']);
            $this->assertSame(date('Y-m-d'), $contribution['date_enreg']);
            $this->assertSame(date('Y-m-d'), $contribution['date_debut_cotis']);
            $this->assertNull($contribution['date_fin_cotis']);
            $amounts[] = (float)$contribution['montant_cotis'];
        }
        $this->assertSame([1.0, 2.0, 3.0, 4.5, 5.0], $amounts);
        $this->assertNull($this->getDueDate($this->one));
    }

    /**
     * Test rows whose member cannot be told
     */
    public function testMemberErrors(): void
    {
        //same name as member one
        $homonym = $this->dataAdherentOne();
        $homonym['login_adh'] = 'homonym' . $this->seed;
        $homonym['email_adh'] = 'homonym' . $this->seed . '@example.com';
        $this->createMember($homonym);

        $result = $this->import(
            ['id_adh', 'email_adh', 'nom_adh', 'prenom_adh', 'id_type_cotis', 'montant_cotis'],
            [
                [(string)$this->one, (string)$this->dataAdherentTwo()['email_adh'], '', '', (string)self::DONATION, '1'],
                ['', 'nobody@example.com', '', '', (string)self::DONATION, '2'],
                ['', '', 'Durand', 'René', (string)self::DONATION, '3'],
                ['', '', '', '', (string)self::DONATION, '4'],
                [(string)$this->two, '', '', '', (string)self::DONATION, '5'],
                ['0', '', 'Nobody', '<b>Here</b>', (string)self::DONATION, '6'],
            ]
        );
        $this->assertSame(\Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR, $result);
        $this->assertErrors([
            'Line 2: id_adh and email_adh are not those of the same member',
            'Line 3: no member found with email_adh "nobody@example.com"',
            'Line 4: several members found with nom_adh, prenom_adh "Durand René", use another column instead',
            'Line 5: nothing to find the member from',
            'Line 7: no member found with id_adh "0"',
            'Line 7: no member found with nom_adh, prenom_adh "Nobody &lt;b&gt;Here&lt;/b&gt;"',
        ]);
        $this->assertSame('An error occurred while importing contributions', $this->csv->getErrorMessage($result));
        //valid row has not been stored
        $this->assertCount(0, $this->getContributions());
        $this->assertFalse($this->zdb->inTransaction());
    }

    /**
     * Test contribution and payment types, from their identifier or label
     */
    public function testTypes(): void
    {
        $result = $this->import(
            ['id_adh', 'id_type_cotis', 'montant_cotis', 'type_paiement_cotis', 'info_cotis'],
            [
                [(string)$this->one, (string)self::DONATION, '1', (string)PaymentType::CASH, 'by id'],
                [(string)$this->one, 'Donation in MONEY', '2', ' transfer ', 'by label'],
                [(string)$this->one, 'partnership', '', '', ''],
            ]
        );
        $this->assertSame([], $this->csv->getErrors());
        $this->assertTrue($result);

        $contributions = $this->getContributions();
        $this->assertCount(3, $contributions);
        $this->assertSame(
            [self::DONATION, self::DONATION, 6],
            array_map(intval(...), array_column($contributions, 'id_type_cotis'))
        );
        $this->assertSame(
            [PaymentType::CASH, PaymentType::TRANSFER, PaymentType::CHECK],
            array_map(intval(...), array_column($contributions, 'type_paiement_cotis'))
        );
        $this->assertSame(['by id', 'by label'], array_slice(array_column($contributions, 'info_cotis'), 0, 2));
        //a donation may come without an amount
        $this->assertSame(0.0, (float)$contributions[2]['montant_cotis']);

        $result = $this->import(
            ['id_adh', 'id_type_cotis', 'montant_cotis', 'type_paiement_cotis'],
            [
                [(string)$this->two, 'nope', '1', 'bitcoin'],
                [(string)$this->two, '', '1', ''],
                [(string)$this->two, '999', '1', '999'],
            ]
        );
        $this->assertSame(\Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR, $result);
        $this->assertErrors([
            'Line 2: contribution type "nope" does not exist',
            'Line 2: payment type "bitcoin" does not exist',
            'Line 3: contribution type is missing',
            'Line 4: contribution type "999" does not exist',
            'Line 4: payment type "999" does not exist',
        ]);
        $this->assertCount(3, $this->getContributions());
    }

    /**
     * Test membership fees dates, when memberships are extended by a number of months
     */
    public function testFeeDatesWithExtension(): void
    {
        $year = (int)date('Y');
        $result = $this->import(
            ['id_adh', 'id_type_cotis', 'montant_cotis', 'date_enreg', 'date_debut_cotis', 'date_fin_cotis', 'duree_mois_cotis'],
            [
                [(string)$this->one, 'annual fee', '20', '', '', '', ''],
                [(string)$this->two, (string)self::FEE, '20', ($year - 2) . '-03-02', ($year - 2) . '-03-01', '', ''],
                [(string)$this->two, (string)self::FEE, '20', '', ($year - 4) . '-03-01', '', '6'],
                [(string)$this->two, (string)self::FEE, '20', '', ($year - 6) . '-01-01', ($year - 6) . '-06-30', ''],
                //renewal: begins when current membership ends
                [(string)$this->one, (string)self::FEE, '21', '', '', '', ''],
            ]
        );
        $this->assertSame([], $this->csv->getErrors());
        $this->assertTrue($result);

        $end = new DateTime('today');
        $end->add(new \DateInterval('P12M'))->sub(new \DateInterval('P1D'));
        $renewal_begin = (clone $end)->add(new \DateInterval('P1D'));
        $renewal_end = (clone $renewal_begin)->add(new \DateInterval('P12M'))->sub(new \DateInterval('P1D'));
        //february may have 29 days
        $two_end = (new DateTime(($year - 1) . '-03-01'))->sub(new \DateInterval('P1D'))->format('Y-m-d');

        $contributions = $this->getContributions();
        $this->assertSame(
            [
                [date('Y-m-d'), date('Y-m-d'), $end->format('Y-m-d')],
                [($year - 2) . '-03-02', ($year - 2) . '-03-01', $two_end],
                [date('Y-m-d'), ($year - 4) . '-03-01', ($year - 4) . '-08-31'],
                [date('Y-m-d'), ($year - 6) . '-01-01', ($year - 6) . '-06-30'],
                [date('Y-m-d'), $renewal_begin->format('Y-m-d'), $renewal_end->format('Y-m-d')],
            ],
            array_map(
                fn(array $c): array => [$c['date_enreg'], $c['date_debut_cotis'], $c['date_fin_cotis']],
                $contributions
            )
        );
        $this->assertSame($renewal_end->format('Y-m-d'), $this->getDueDate($this->one));
        $this->assertSame($two_end, $this->getDueDate($this->two));
    }

    /**
     * Test membership fees dates, when memberships begin on a fixed date
     */
    public function testFeeDatesWithFixedBeginning(): void
    {
        $this->preferences->pref_beg_membership = '01/01';
        $this->preferences->pref_membership_ext = '';
        $this->preferences->pref_membership_offermonths = 0;

        $year = (int)date('Y');
        $result = $this->import(
            ['id_adh', 'id_type_cotis', 'montant_cotis', 'date_debut_cotis'],
            [
                [(string)$this->one, (string)self::FEE, '20', ''],
                [(string)$this->two, (string)self::FEE, '20', ($year - 2) . '-03-01'],
            ]
        );
        $this->assertSame([], $this->csv->getErrors());
        $this->assertTrue($result);

        $contributions = $this->getContributions();
        $this->assertSame(
            [
                [$year . '-01-01', $year . '-12-31'],
                [($year - 2) . '-03-01', ($year - 2) . '-12-31'],
            ],
            array_map(fn(array $c): array => [$c['date_debut_cotis'], $c['date_fin_cotis']], $contributions)
        );

        //a duration makes no sense there
        $result = $this->import(
            ['id_adh', 'id_type_cotis', 'montant_cotis', 'date_debut_cotis', 'duree_mois_cotis'],
            [[(string)$this->two, (string)self::FEE, '20', ($year - 4) . '-03-01', '6']]
        );
        $this->assertSame(\Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR, $result);
        $this->assertErrors([
            'Line 2: a duration can only be set for a membership fee, when memberships are extended by a number of months'
        ]);
        $this->assertCount(2, $this->getContributions());
    }

    /**
     * Test offered months are counted from the beginning of an imported membership
     */
    public function testFeeDatesWithOfferedMonths(): void
    {
        $this->preferences->pref_beg_membership = '01/01';
        $this->preferences->pref_membership_ext = '';
        $this->preferences->pref_membership_offermonths = 2;

        $year = (int)date('Y');
        $result = $this->import(
            ['id_adh', 'id_type_cotis', 'montant_cotis', 'date_debut_cotis'],
            [
                [(string)$this->one, (string)self::FEE, '20', ($year - 2) . '-03-01'],
                [(string)$this->two, (string)self::FEE, '20', ($year - 2) . '-11-15'],
            ]
        );
        $this->assertSame([], $this->csv->getErrors());
        $this->assertTrue($result);

        $this->assertSame(
            [
                [($year - 2) . '-03-01', ($year - 2) . '-12-31'],
                [($year - 2) . '-11-15', ($year - 1) . '-12-31'],
            ],
            array_map(fn(array $c): array => [$c['date_debut_cotis'], $c['date_fin_cotis']], $this->getContributions())
        );
    }

    /**
     * Test membership fees dates errors, when memberships are extended by a number of months
     */
    public function testFeeDatesErrors(): void
    {
        $year = (int)date('Y');
        $result = $this->import(
            ['id_adh', 'id_type_cotis', 'montant_cotis', 'date_debut_cotis', 'date_fin_cotis', 'duree_mois_cotis'],
            [
                [(string)$this->one, (string)self::FEE, '20', ($year - 2) . '-03-01', '', '0.5'],
                [(string)$this->one, (string)self::FEE, '20', ($year - 2) . '-03-01', '', '0'],
                [(string)$this->one, (string)self::FEE, '20', ($year - 2) . '-03-01', '', '1000'],
                [(string)$this->one, (string)self::FEE, '20', ($year - 2) . '-03-01', ($year - 2) . '-06-30', '6'],
                [(string)$this->two, (string)self::FEE, '20', ($year - 2) . '-06-01', ($year - 2) . '-05-01', ''],
            ]
        );
        $this->assertSame(\Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR, $result);
        $this->assertErrors([
            'Line 2: The duration must be a positive integer!',
            'Line 3: The duration must be a positive integer!',
            'Line 4: The duration must be a positive integer!',
            'Line 5: a duration and an end date cannot be both set',
            'Line 6: The end date must be after the start date!',
        ]);
        $this->assertCount(0, $this->getContributions());
    }

    /**
     * Test errors are reported on the line a row begins, when values span several lines
     */
    public function testMultilineValues(): void
    {
        $result = $this->import(
            ['id_adh', 'id_type_cotis', 'montant_cotis', 'info_cotis'],
            [
                [(string)$this->one, (string)self::DONATION, '10', "first line\nsecond line"],
                [(string)$this->one, 'unknown type', '10', ''],
            ]
        );
        $this->assertSame(\Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR, $result);
        $this->assertErrors(['Line 4: contribution type "unknown type" does not exist']);

        //header may span several lines as well
        $result = $this->import(
            ["id_adh\n", 'id_type_cotis', 'montant_cotis'],
            [[(string)$this->one, 'unknown type', '10']]
        );
        $this->assertSame(\Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR, $result);
        $this->assertErrors(['Line 3: contribution type "unknown type" does not exist']);
    }

    /**
     * Test a quoted value left open is refused
     */
    public function testUnclosedQuote(): void
    {
        $header = CsvOut::UTF8_BOM . '"id_adh";"id_type_cotis";"montant_cotis";"info_cotis"' . "\r\n";
        $import = function (string $contents): bool|int {
            file_put_contents(GALETTE_IMPORTS_PATH . self::FILE, $contents);
            $this->csv = $this->container->make(\Galette\IO\ContributionsCsvIn::class);
            return $this->csv->import(self::FILE, dryrun: false);
        };

        //next lines would be read as part of an unclosed value, and would not be imported
        $this->assertSame(
            \Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR,
            $import(
                $header
                . '"' . $this->one . '";"' . self::DONATION . '";"10";"first' . "\r\n"
                . $this->two . ';' . self::DONATION . ';10;second' . "\r\n"
            )
        );
        $this->assertErrors(['Line 2: a quoted value is not closed']);
        $this->assertCount(0, $this->getContributions());

        //a quote within a value that does not begin with one is just a character
        $this->assertTrue($import($header . '"' . $this->one . '";"' . self::DONATION . '";"10";a "note"' . "\r\n"));
        $this->assertSame([['info_cotis' => 'a "note"']], array_map(
            fn(array $c): array => ['info_cotis' => $c['info_cotis']],
            $this->getContributions()
        ));
    }

    /**
     * Test file name is escaped in messages
     */
    public function testFileName(): void
    {
        $this->csv = $this->container->make(\Galette\IO\ContributionsCsvIn::class);
        $this->assertSame(\Galette\IO\ContributionsCsvIn::INVALID_FILE, $this->csv->import('<b>missing</b>.csv', dryrun: false));
        $this->assertErrors(['File &lt;b&gt;missing&lt;/b&gt;.csv cannot be open!']);
    }

    /**
     * Test a failing listener does not prevent other contributions from being notified
     */
    public function testFailingListener(): void
    {
        $members = [];
        $this->container->get(\League\Event\EventDispatcher::class)->subscribeTo(
            'contribution.add',
            function (GaletteEvent $event) use (&$members): void {
                /** @var Contribution $contrib */
                $contrib = $event->getObject();
                $members[] = $contrib->member;
                if (count($members) === 1) {
                    throw new \RuntimeException('Listener failure');
                }
            }
        );

        $this->assertTrue($this->import(
            ['id_adh', 'id_type_cotis', 'montant_cotis'],
            [
                [(string)$this->one, (string)self::DONATION, '10'],
                [(string)$this->two, (string)self::DONATION, '10'],
            ]
        ));
        $this->assertSame([$this->one, $this->two], $members);
        $this->assertCount(2, $this->getContributions());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Notification of imported contribution #');
    }

    /**
     * Test membership fees cannot overlap, nor be imported twice
     */
    public function testOverlapInFile(): void
    {
        $begin = ((int)date('Y') - 2) . '-03-01';
        $result = $this->import(
            ['id_adh', 'id_type_cotis', 'montant_cotis', 'date_debut_cotis'],
            [
                [(string)$this->one, (string)self::FEE, '20', $begin],
                [(string)$this->one, (string)self::FEE, '20', $begin],
            ]
        );
        $this->assertSame(\Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR, $result);
        $this->assertErrors(['Line 3: Membership period overlaps period starting at ' . $begin]);
        $this->assertCount(0, $this->getContributions());
        $this->assertNull($this->getDueDate($this->one));

        //without dates, the same fee would be a renewal: it is refused as well
        $header = ['id_adh', 'id_type_cotis', 'montant_cotis'];
        $row = [(string)$this->one, (string)self::FEE, '20'];
        $this->assertTrue($this->import($header, [$row]));
        $due_date = $this->getDueDate($this->one);
        $this->assertSame(\Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR, $this->import($header, [$row]));
        $this->assertErrors(['Line 2: this contribution already exists']);
        $this->assertSame(\Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR, $this->import($header, [$row], dryrun: true));
        $this->assertErrors(['Line 2: this contribution already exists']);
        $this->assertCount(1, $this->getContributions());
        $this->assertSame($due_date, $this->getDueDate($this->one));
    }

    /**
     * Test a donation cannot be imported twice
     */
    public function testDuplicatedDonation(): void
    {
        $header = ['email_adh', 'id_type_cotis', 'montant_cotis', 'date_debut_cotis'];
        $row = [(string)$this->dataAdherentOne()['email_adh'], (string)self::DONATION, '12,50', '2025-04-01'];

        $this->assertTrue($this->import($header, [$row]));
        $this->assertCount(1, $this->getContributions());

        //already in database
        $this->assertSame(\Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR, $this->import($header, [$row]));
        $this->assertErrors(['Line 2: this contribution already exists']);

        //twice in the same file
        $row[0] = (string)$this->dataAdherentTwo()['email_adh'];
        $this->assertSame(\Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR, $this->import($header, [$row, $row]));
        $this->assertErrors(['Line 3: this contribution already exists']);
        $this->assertCount(1, $this->getContributions());

        //another amount or another date is another donation
        $other_amount = $row;
        $other_amount[2] = '13';
        $other_date = $row;
        $other_date[3] = '2025-04-02';
        $this->assertTrue($this->import($header, [$row, $other_amount, $other_date]));
        $this->assertCount(4, $this->getContributions());
    }

    /**
     * Test every error of a file is reported, and nothing is stored
     */
    public function testAllErrorsReported(): void
    {
        $result = $this->import(
            ['id_adh', 'id_type_cotis', 'montant_cotis', 'date_debut_cotis'],
            [
                [(string)$this->one, (string)self::FEE, '20', ''],
                [(string)$this->two, (string)self::FEE, '20', 'yesterday'],
                [(string)$this->two, (string)self::DONATION, '20', ''],
                [(string)$this->two, (string)self::FEE, 'much', ''],
                [(string)$this->two, (string)self::FEE],
                [(string)$this->two, (string)self::FEE, '', ''],
            ]
        );
        $this->assertSame(\Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR, $result);
        $this->assertErrors([
            'Line 3: Wrong date format (Y-m-d) for Start date of membership!',
            'Line 5: Amount must be a positive number',
            'Line 6: there should be 4 columns, and there are 2',
            'Line 7: Mandatory field Amount empty.',
        ]);
        $this->assertSame(6, $this->csv->getStats()['rows']);
        $this->assertSame(0, $this->csv->getStats()['created']);
        $this->assertCount(0, $this->getContributions());
        $this->assertNull($this->getDueDate($this->one));
    }

    /**
     * Test header line
     */
    public function testHeader(): void
    {
        //no byte order mark, any order, any case, blank lines
        $this->assertTrue(
            $this->import(
                [' Montant_Cotis', 'ID_TYPE_COTIS ', 'id_adh'],
                [['7', (string)self::DONATION, (string)$this->one], [''], ['', '', '']],
                prefix: ''
            )
        );
        $contributions = $this->getContributions();
        $this->assertCount(1, $contributions);
        $this->assertSame(7.0, (float)$contributions[0]['montant_cotis']);
        $this->assertSame(['rows' => 1, 'created' => 1], $this->csv->getStats());

        $row = [(string)$this->one, (string)self::DONATION, '8'];
        $this->assertSame(
            \Galette\IO\ContributionsCsvIn::INVALID_FILE,
            $this->import(['id_adh', 'id_type_cotis', 'id_adh', 'amount<', 'nom_adh'], [$row])
        );
        $this->assertErrors([
            'Column "id_adh" is present several times.',
            'Column "amount&lt;" is not known.',
            'Columns "nom_adh" and "prenom_adh" come together.',
        ]);

        $this->assertSame(\Galette\IO\ContributionsCsvIn::INVALID_FILE, $this->import(['montant_cotis'], [['8']]));
        $this->assertErrors([
            'No column to find members from; add one of: id_adh, num_adh, email_adh, nom_adh.',
            'Column "id_type_cotis" is required.',
        ]);

        //header only
        $this->assertSame(
            \Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR,
            $this->import(['id_adh', 'id_type_cotis'], [])
        );
        $this->assertErrors(['File is empty!']);

        //nothing at all
        file_put_contents(GALETTE_IMPORTS_PATH . self::FILE, '');
        $this->assertSame(\Galette\IO\ContributionsCsvIn::INVALID_FILE, $this->csv->import(self::FILE, dryrun: false));
        $this->assertErrors(['File is empty!']);

        //only files from the imports directory
        foreach (['missing.csv', '../imports/' . self::FILE] as $file) {
            $this->assertSame(\Galette\IO\ContributionsCsvIn::INVALID_FILE, $this->csv->import($file, dryrun: false));
            $this->assertErrors(['File ' . $file . ' cannot be open!']);
        }

        $this->assertCount(1, $this->getContributions());
    }

    /**
     * Test dry run stores nothing, and events are sent once everything is stored
     */
    public function testDryRunAndEvents(): void
    {
        //an object rather than a reference: PHPStan does not see a captured reference change
        /** @var \ArrayObject<int, array{member: int|null, transaction: bool, stored: int, mail: bool}> $events */
        $events = new \ArrayObject();
        $this->container->get(\League\Event\EventDispatcher::class)->subscribeTo(
            'contribution.add',
            function (GaletteEvent $event) use ($events): void {
                /** @var Contribution $contrib */
                $contrib = $event->getObject();
                $events[] = [
                    'member' => $contrib->member,
                    'transaction' => $this->zdb->inTransaction(),
                    'stored' => count($this->getContributions()),
                    'mail' => $contrib->sendEMail()
                ];
            }
        );

        $header = ['id_adh', 'id_type_cotis', 'montant_cotis'];
        $rows = [
            [(string)$this->one, (string)self::FEE, '20'],
            [(string)$this->two, (string)self::DONATION, '10'],
        ];

        $this->assertTrue($this->import($header, $rows, dryrun: true));
        $this->assertSame(['rows' => 2, 'created' => 2], $this->csv->getStats());
        $this->assertCount(0, $this->getContributions());
        $this->assertNull($this->getDueDate($this->one));
        $this->assertFalse($this->zdb->inTransaction());
        $this->assertSame([], $events->getArrayCopy());

        //no event either when file is refused
        $this->assertSame(
            \Galette\IO\ContributionsCsvIn::DATA_IMPORT_ERROR,
            $this->import($header, [...$rows, [(string)$this->two, 'nope', '1']])
        );
        $this->assertErrors(['Line 4: contribution type "nope" does not exist']);
        $this->assertSame([], $events->getArrayCopy());

        $this->assertTrue($this->import($header, $rows));
        $this->assertCount(2, $this->getContributions());
        //both were stored and committed before the first event; member is never sent an email
        $this->assertSame(
            [
                ['member' => $this->one, 'transaction' => false, 'stored' => 2, 'mail' => false],
                ['member' => $this->two, 'transaction' => false, 'stored' => 2, 'mail' => false],
            ],
            $events->getArrayCopy()
        );
    }

    /**
     * Test exported values are imported as they were stored
     */
    public function testImportExportedValues(): void
    {
        $values = ['=1+1', "'=1+1", '- one', '-12.50', "'s-Hertogenbosch"];
        $rows = array_map(
            //amounts differ: the same donation is not imported twice
            fn(string $value, int $i): array => [(string)$this->one, (string)self::DONATION, (string)(10 + $i), $value],
            $values,
            array_keys($values)
        );
        file_put_contents(
            GALETTE_IMPORTS_PATH . self::FILE,
            (new CsvOut())->export(
                rs: $rows,
                separator: CsvOut::DEFAULT_SEPARATOR,
                quote: CsvOut::DEFAULT_QUOTE,
                titles: ['id_adh', 'id_type_cotis', 'montant_cotis', 'info_cotis']
            )
        );

        $this->csv = $this->container->make(\Galette\IO\ContributionsCsvIn::class);
        $this->assertTrue($this->csv->import(self::FILE, dryrun: false));
        $this->assertSame([], $this->csv->getErrors());
        $this->assertSame($values, array_column($this->getContributions(), 'info_cotis'));
    }
}
