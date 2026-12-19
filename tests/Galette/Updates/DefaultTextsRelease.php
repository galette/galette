<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Updates;

use Galette\Entity\Texts;
use Galette\Tests\GaletteTestCase;
use Galette\Updater\AbstractUpdater;

use function Safe\file_put_contents;
use function Safe\tempnam;
use function Safe\unlink;

/**
 * Removal of emails texts that were never customized (1.40 upgrade script)
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class DefaultTextsRelease extends GaletteTestCase
{
    /** Default texts as they were stored, from several releases */
    private const string SUBJECT_EN = '[{ASSO_NAME}] Your identifiers';
    private const string SUBJECT_FR = '[{ASSO_NAME}] Vos Identifiants';
    private const string PWD_EN = 'Hello,{NEWLINE}Someone (probably you) asked to recover your password.{NEWLINE}Please login at this address to set your new password :{BR}{CHG_PWD_URI}{NEWLINE}Username: {LOGIN}{BR}The above link will be valid until {LINK_VALIDITY}.{NEWLINE}See you soon!{NEWLINE}(this email was sent automatically)';
    private const string PWD_FR = "Bonjour,{NEWLINE}Quelqu'un (probablement vous) a demandé la récupération de votre mot de passe.{NEWLINE}Connectez vous à cette adresse pour valider le nouveau mot de passe :{BR}{CHG_PWD_URI}{NEWLINE}Identifiant : {LOGIN}{BR}Le lien ci-dessus sera valide jusqu'au {LINK_VALIDITY}.{NEWLINE}A Bientôt!{NEWLINE}(Ce courriel est un envoi automatique)";
    private const string SUB_EN_096 = "Hello,{NEWLINE}You've just been subscribed on the members management system of {ASSO_NAME}.{NEWLINE}It is now possible to follow in real time the state of your subscription and to update your preferences from the web interface.{NEWLINE}Please login at this address to set your new password :{BR}{CHG_PWD_URI}{NEWLINE}Username: {LOGIN}{BR}The above link will be valid until {LINK_VALIDITY}.{NEWLINE}See you soon!{NEWLINE}(this email was sent automatically)";

    /** Hashes of released texts, as bin/mail-texts-sums writes them */
    private string $sums;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $sums = static fn(string ...$texts): array => array_map(Texts::sum(...), $texts);
        $released = [
            'pwd' => [
                'en_US' => ['tsubject' => $sums(self::SUBJECT_EN), 'tbody' => $sums(self::PWD_EN)],
                'fr_FR' => ['tsubject' => $sums(self::SUBJECT_FR), 'tbody' => $sums(self::PWD_FR)]
            ],
            'sub' => [
                'en_US' => ['tsubject' => $sums(self::SUBJECT_EN), 'tbody' => $sums('A newer text', self::SUB_EN_096)]
            ]
        ];
        $this->sums = tempnam(sys_get_temp_dir(), 'sums');
        file_put_contents($this->sums, '<?php return ' . var_export($released, return: true) . ';');
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        unlink($this->sums);
        $this->zdb->execute($this->zdb->delete(Texts::TABLE));
        parent::tearDown();
    }

    /**
     * Only texts that are exactly a released default one are removed
     */
    public function testRelease(): void
    {
        $browser = static fn(string $text): string => str_replace(['{BR}', '{NEWLINE}'], ["\r\n", "\r\n\r\n"], $text);
        $texts = [
            //never changed
            ['pwd', 'en_US', self::SUBJECT_EN, self::PWD_EN, 'kept' => false],
            ['pwd', 'fr_FR', self::SUBJECT_FR, self::PWD_FR, 'kept' => false],
            //from an old release
            ['sub', 'en_US', self::SUBJECT_EN, self::SUB_EN_096, 'kept' => false],
            //saved without any change
            ['pwd', 'es', self::SUBJECT_EN, $browser(self::PWD_EN) . "\r\n", 'kept' => false],
            //not translated when copied, in debug mode or not
            ['pwd', 'br', self::SUBJECT_EN . ' (not translated)', self::PWD_EN . ' (not translated)', 'kept' => false],
            ['pwd', 'ar', self::SUBJECT_EN, self::PWD_EN, 'kept' => false],
            //customized: subject alone, body alone, text of another language or of another reference
            ['sub', 'fr_FR', 'Bienvenue', self::PWD_FR, 'kept' => true],
            ['sub', 'es', 'Mine', self::SUB_EN_096, 'kept' => true],
            ['pwd', 'it_IT', self::SUBJECT_EN, self::PWD_EN . '{BR}Regards', 'kept' => true],
            ['pwd', 'de_DE', self::SUBJECT_FR, self::PWD_FR, 'kept' => true],
            ['newadh', 'en_US', self::SUBJECT_EN, self::PWD_EN, 'kept' => true],
            //unknown reference, and former language code
            ['plugin_text', 'en_US', self::SUBJECT_EN, self::PWD_EN, 'kept' => true],
            ['pwd', 'en_EN', 'My subject', 'My text', 'kept' => true],
        ];
        $expected = [];
        foreach ($texts as $text) {
            $insert = $this->zdb->insert(Texts::TABLE);
            $insert->values(['tref' => $text[0], 'tlang' => $text[1], 'tsubject' => $text[2], 'tbody' => $text[3]]);
            $this->zdb->execute($insert);
            if ($text['kept']) {
                $expected[$text[0] . ' ' . $text[1]] = $text[3];
            }
        }

        $updater = $this->release($this->sums);

        $stored = [];
        foreach ($this->zdb->execute($this->zdb->select(Texts::TABLE)) as $row) {
            $stored[$row->tref . ' ' . $row->tlang] = $row->tbody;
        }
        ksort($stored);
        ksort($expected);
        $this->assertSame($expected, $stored);

        //the former language code is not reported
        $messages = array_column($updater->getReport(), 'message');
        $this->assertCount(2, $messages);
        $this->assertStringContainsString(': 6.', $messages[0]);
        $this->assertStringContainsString(': 6.', $messages[1]);
    }

    /**
     * Without hashes of released texts, all are kept and it is reported
     */
    public function testUnknownReleases(): void
    {
        $updater = $this->release('/nonexistent.php');
        $this->assertSame([], $updater->getReport());

        $insert = $this->zdb->insert(Texts::TABLE);
        $insert->values(['tref' => 'pwd', 'tlang' => 'en_US', 'tsubject' => self::SUBJECT_EN, 'tbody' => self::PWD_EN]);
        $this->zdb->execute($insert);

        $updater = $this->release('/nonexistent.php');
        $report = $updater->getReport();
        $this->assertCount(1, $this->zdb->execute($this->zdb->select(Texts::TABLE)));
        $this->assertSame(
            [AbstractUpdater::REPORT_WARNING, AbstractUpdater::REPORT_SUCCESS],
            array_column($report, 'type')
        );
        $this->assertStringContainsString('/nonexistent.php', $report[0]['message']);
    }

    /**
     * Run the part of the upgrade script that releases texts
     *
     * @param string $file Hashes of released texts
     */
    private function release(string $file): AbstractUpdater
    {
        include_once GALETTE_BASE_PATH . 'install/scripts/upgrade-to-1.40.php';
        $updater = new \Galette\Updates\UpgradeTo140();
        (new \ReflectionProperty($updater, 'zdb'))->setValue($updater, $this->zdb);
        (new \ReflectionMethod($updater, 'releaseDefaultTexts'))->invoke($updater, $file);
        return $updater;
    }
}
