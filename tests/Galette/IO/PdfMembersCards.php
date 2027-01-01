<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\IO;

use Galette\Core\I18n;
use Galette\Core\Logo;
use Galette\Core\Preferences;
use Galette\Entity\Adherent;
use Galette\IO\PdfMembersCards as PdfMembersCardsIO;
use Galette\Tests\GaletteTestCase;

use function Safe\filesize;
use function Safe\imagecreatetruecolor;
use function Safe\imagepng;

/**
 * Members cards PDF tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PdfMembersCards extends GaletteTestCase
{
    protected int $seed = 20261214;
    /** @var \ArrayObject<int, array{text: string, fill: ?string}> */
    private \ArrayObject $texts;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->adh = $this->container->make(Adherent::class);
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->cleanContributions();
        $this->deleteMembers();
        parent::tearDown();
        $this->preferences->load();
    }

    /**
     * Delete test members
     */
    private function deleteMembers(): void
    {
        $delete = $this->zdb->delete(Adherent::TABLE);
        $delete->where->like('email_adh', '%' . $this->seed . '%');
        $this->zdb->execute($delete);
    }

    /**
     * Get cards PDF, recording written texts
     */
    private function getCards(): PdfMembersCardsIO
    {
        $this->texts = new \ArrayObject();
        return new class (
            texts: $this->texts,
            prefs: $this->container->get(Preferences::class),
            i18n: $this->container->get(I18n::class),
            logo: $this->container->get(Logo::class),
            zdb: $this->zdb
        ) extends PdfMembersCardsIO {
            /**
             * Constructor
             *
             * @param \ArrayObject<int, array{text: string, fill: ?string}> $texts Written texts
             * @param Preferences                                           $prefs Preferences
             * @param I18n                                                  $i18n  I18n
             * @param Logo                                                  $logo  Logo
             * @param \Galette\Core\Db                                      $zdb   Database
             */
            public function __construct(
                private readonly \ArrayObject $texts,
                Preferences $prefs,
                I18n $i18n,
                Logo $logo,
                \Galette\Core\Db $zdb
            ) {
                parent::__construct($prefs, $i18n, $logo, $zdb);
            }

            /**
             * Record written text
             *
             * @param string  $text   Text
             * @param float   $w      Cell width
             * @param float   $h      Cell height
             * @param string  $align  Horizontal alignment
             * @param bool    $ln     Move to the next line
             * @param string  $valign Vertical alignment
             * @param ?string $fill   Background color
             * @param string  $border Borders
             * @param ?float  $x      Horizontal position
             * @param ?float  $y      Vertical position
             * @param bool    $wrap   Wrap text
             */
            public function text(
                string $text,
                float $w = 0,
                float $h = 0,
                string $align = '',
                bool $ln = true,
                string $valign = 'T',
                ?string $fill = null,
                string $border = '',
                ?float $x = null,
                ?float $y = null,
                bool $wrap = true
            ): float {
                $this->texts[] = ['text' => $text, 'fill' => $fill];
                return parent::text($text, $w, $h, $align, $ln, $valign, $fill, $border, $x, $y, $wrap);
            }
        };
    }

    /**
     * Get written texts
     *
     * @return array<string>
     */
    private function getTexts(): array
    {
        return array_column($this->texts->getArrayCopy(), 'text');
    }

    /**
     * Get strip background color of each card
     *
     * @return array<?string>
     */
    private function getStripColors(): array
    {
        $strips = array_filter($this->texts->getArrayCopy(), fn(array $text): bool => $text['fill'] !== null);
        return array_column($strips, 'fill');
    }

    /**
     * Data provider for card address line
     *
     * @return array<string, array{int, string}>
     */
    public static function addressProvider(): array
    {
        return [
            'email' => [0, 'meunier.josephine20261214@ledoux.com'],
            'zipcode and town' => [5, '39 069 - Martel'],
            'nickname' => [6, 'ubertrand'],
            'job' => [7, 'Chef de fabrication'],
            'number' => [8, 'A-0042'],
            'nothing' => [1, '']
        ];
    }

    /**
     * Test line printed below member name
     *
     * @param int    $address Address preference
     * @param string $line    Expected line
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('addressProvider')]
    public function testAddressLine(int $address, string $line): void
    {
        $member = $this->createMember(['num_adh' => 'A-0042'] + $this->dataAdherentOne());
        $this->preferences->pref_card_address = $address;

        $pdf = $this->getCards();
        $pdf->drawCards([$member]);
        $texts = $this->getTexts();

        //year shadow, year, number, abbreviation, name, address line, strip
        $this->assertCount(7, $texts);
        $this->assertSame($line, $texts[5]);
        $this->assertSame('Member n° : A-0042', $texts[2]);
    }

    /**
     * Test year, number and name
     */
    public function testCardTexts(): void
    {
        $member = $this->createMember($this->dataAdherentOne());
        $this->preferences->pref_card_year = '2042';
        $this->preferences->pref_card_abrev = 'GALETTE';
        $this->preferences->pref_bool_display_title = false;

        $pdf = $this->getCards();
        $pdf->drawCards([$member]);
        $texts = $this->getTexts();

        $this->assertSame('2042', $texts[0]);
        $this->assertSame('2042', $texts[1]);
        $this->assertSame('Member n° : ' . $member->id, $texts[2]);
        $this->assertSame('GALETTE', $texts[3]);
        $this->assertSame($member->sname, $texts[4]);
        $this->assertSame($this->preferences->pref_card_strip, $texts[6]);
    }

    /**
     * Test year replaced with member due date
     */
    public function testDeadlineYear(): void
    {
        $member = $this->createMember($this->dataAdherentOne());
        $this->preferences->pref_card_year = 'DEADLINE';

        $pdf = $this->getCards();
        $pdf->drawCards([$member]);
        $texts = $this->getTexts();

        $this->assertSame($member->due_date ?? '', $texts[0]);
        $this->assertSame($member->due_date ?? '', $texts[1]);
    }

    /**
     * Test name is split on two lines when it does not fit
     */
    public function testLongName(): void
    {
        $member = $this->createMember([
            'nom_adh' => str_repeat('Durand', 8),
            'prenom_adh' => str_repeat('René', 8)
        ] + $this->dataAdherentOne());
        $this->preferences->pref_bool_display_title = false;

        $pdf = $this->getCards();
        $pdf->drawCards([$member]);
        $texts = $this->getTexts();

        //name and surname are written on their own lines
        $this->assertCount(8, $texts);
        $this->assertSame(mb_strtoupper($member->name), $texts[4]);
        $this->assertSame($member->surname, $texts[5]);
    }

    /**
     * Test strip color depends on member status
     */
    public function testStripColors(): void
    {
        $this->preferences->pref_card_bcol = '#111111';
        $this->preferences->pref_card_hcol = '#222222';
        $this->preferences->pref_card_scol = '#333333';

        $staff = $this->createMember(['id_statut' => 4] + $this->dataAdherentOne());
        $founder = $this->createMember([
            'id_statut' => 6,
            'email_adh' => 'founder' . $this->seed . '@galette.eu',
            'login_adh' => 'founder' . $this->seed
        ] + $this->dataAdherentTwo());
        $active = $this->createMember([
            'id_statut' => 9,
            'email_adh' => 'active' . $this->seed . '@galette.eu',
            'login_adh' => 'active' . $this->seed
        ] + $this->dataAdherentTwo());
        $inactive = $this->createMember([
            'id_statut' => 9,
            'activite_adh' => false,
            'email_adh' => 'inactive' . $this->seed . '@galette.eu',
            'login_adh' => 'inactive' . $this->seed
        ] + $this->dataAdherentTwo());

        $pdf = $this->getCards();
        $pdf->drawCards([$staff, $founder, $active, $inactive]);

        $this->assertSame(
            ['#111111', '#222222', '#333333', '#000000'],
            $this->getStripColors()
        );
    }

    /**
     * Test a small card, with member title
     */
    public function testSmallCardWithTitle(): void
    {
        $member = $this->createMember([
            'titre_adh' => 1,
            'nom_adh' => str_repeat('Durand', 4),
            'prenom_adh' => str_repeat('René', 4)
        ] + $this->dataAdherentOne());
        $this->preferences->pref_bool_display_title = true;
        $this->preferences->pref_card_hsize = 60;
        $this->preferences->pref_card_vsize = 30;

        $pdf = $this->getCards();
        $pdf->drawCards([$member]);
        $texts = $this->getTexts();

        $this->assertSame(1, $pdf->getNumPages());
        $this->assertStringStartsWith($member->stitle . ' ', $texts[4]);
    }

    /**
     * Logos too wide to be one millimeter high once printed
     *
     * @return array<string, array{int, int}>
     */
    public static function wideLogoProvider(): array
    {
        return [
            'half a millimeter' => [1000, 19],
            'a quarter of a millimeter' => [1000, 10],
        ];
    }

    /**
     * Test cards are drawn with a very wide logo
     *
     * @param int $width  Width of the logo
     * @param int $height Height of the logo
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('wideLogoProvider')]
    public function testVeryWideLogo(int $width, int $height): void
    {
        $member = $this->createMember($this->dataAdherentOne());
        $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.png';
        imagepng(imagecreatetruecolor($width, $height), $source);
        $this->assertTrue((new \Galette\Core\PrintLogo())->storeFile(new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $source,
            name: 'logo.png',
            size: filesize($source),
            error: UPLOAD_ERR_OK
        )));

        try {
            $pdf = $this->getCards();
            $pdf->drawCards([$member]);
            $this->assertSame(1, $pdf->getNumPages());
        } finally {
            $this->assertTrue((new \Galette\Core\PrintLogo())->delete());
        }
    }

    /**
     * Test a new page is added when page is full
     */
    public function testPageBreak(): void
    {
        $member = $this->createMember($this->dataAdherentOne());

        $pdf = $this->getCards();
        $per_page = PdfMembersCardsIO::getCols($this->preferences) * PdfMembersCardsIO::getRows($this->preferences);
        $pdf->drawCards(array_fill(0, $per_page + 1, $member));

        $this->assertSame(2, $pdf->getNumPages());
    }
}
