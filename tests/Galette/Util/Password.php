<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Util;

use Galette\Enums\PasswordStrength;
use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\chmod;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\fileperms;
use function Safe\unlink;

/**
 * Password tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Password extends GaletteTestCase
{
    /**
     * Passwords data provider
     *
     * @return array<int, array{0: int, 1: string, 2: array<int, string>}>
     */
    public static function passProvider(): array
    {
        return [
            // [strength, password, errors]
            [PasswordStrength::Weak->value, 'weaker', ['A', '1', '@']],
            [PasswordStrength::Weak->value, '123456', ['nl', '@']],
            [PasswordStrength::Weak->value, '²²²²²²', ['nl', '@']],
            [PasswordStrength::Weak->value, 'foobar', ['A', '1', '@']],
            [PasswordStrength::Weak->value, 'ömgwat', ['A', '1', '@']],
            [PasswordStrength::Weak->value, '!.!.!.', ['nl', '1']],
            [PasswordStrength::Weak->value, '!.!.!﴾', ['nl', '1']],
            [PasswordStrength::Weak->value, '7857375923752947', ['nl', '@']],
            [PasswordStrength::Weak->value, 'FSDFJSLKFFSDFDSF', ['a', '1', '@']],
            [PasswordStrength::Weak->value, 'FÜKFJSLKFFSDFDSF', ['a', '1', '@']],
            [PasswordStrength::Weak->value, 'fjsfjdljfsjsjjlsj', ['A', '1', '@']],

            [PasswordStrength::Medium->value, 'wee6eak', ['A', '@']],
            [PasswordStrength::Medium->value, 'foobar!', ['A', '1']],
            [PasswordStrength::Medium->value, 'Foobar', ['1', '@']],
            [PasswordStrength::Medium->value, '123456!', ['nl']],
            [PasswordStrength::Medium->value, 'fjsfjdljfsjsjjls1', ['A', '@']],
            [PasswordStrength::Medium->value, '785737592375294b', ['A', '@']],

            [PasswordStrength::Strong->value, 'Foobar﴾', ['1']],
            [PasswordStrength::Strong->value, 'foo-b0r!', ['A']],

            [PasswordStrength::VeryStrong->value, 'Foobar!55!', []],
            [PasswordStrength::VeryStrong->value, 'Foobar$55', []],
            [PasswordStrength::VeryStrong->value, 'Foobar€55', []],
            [PasswordStrength::VeryStrong->value, 'Foobar€55', []],
            [PasswordStrength::VeryStrong->value, 'Foobar$55_4&F', []],
            [PasswordStrength::VeryStrong->value, 'L33RoyJ3Jenkins!', []],
        ];
    }

    /**
     * Test password validation
     *
     * @param int                $level  Password level
     * @param string             $pass   Password
     * @param array<int, string> $errors Errors
     */
    #[DataProvider('passProvider')]
    public function testValidatePassword(int $level, string $pass, array $errors): void
    {
        //error messages mapping
        foreach ($errors as &$err) {
            switch ($err) {
                case 'nl':
                    $err = 'Does not contains letters';
                    break;
                case 'a':
                    $err = 'Does not contains lowercase letters';
                    break;
                case 'A':
                    $err = 'Does not contains uppercase letters';
                    break;
                case 1:
                    $err = 'Does not contains numbers';
                    break;
                case '@':
                    $err = 'Does not contains special characters';
                    break;
            }
        }

        //only strength matters here
        $this->preferences->pref_password_length = 6;
        $this->preferences->pref_password_blacklist = false;

        if ($level < PasswordStrength::VeryStrong->value) {
            $this->preferences->pref_password_strength = $level + 1;
            $password = new \Galette\Util\Password($this->preferences);
            $this->assertFalse($password->isValid($pass));
            $this->assertEquals($errors, $password->getErrors());
        }

        $this->preferences->pref_password_strength = $level;
        $password = new \Galette\Util\Password($this->preferences);
        $this->assertTrue($password->isValid($pass), implode(', ', $password->getErrors()));
        $this->assertSame([], $password->getErrors());
        $this->assertEquals($errors, $password->getStrenghtErrors());
    }

    /**
     * Password strength levels have a label
     */
    public function testPasswordStrengthLabel(): void
    {
        $this->assertSame('None', PasswordStrength::None->getLabel());
        $this->assertSame('Strong', PasswordStrength::Strong->getLabel());
        $this->assertSame('Very strong', PasswordStrength::VeryStrong->getLabel());
    }

    /**
     * Test rules, reported to the strength indicator
     */
    public function testGetRules(): void
    {
        $this->preferences->pref_password_length = 6;
        $this->preferences->pref_password_strength = PasswordStrength::Strong->value;
        $this->preferences->pref_password_blacklist = true;

        //valid with the strong policy, but without any special character
        $password = new \Galette\Util\Password($this->preferences);
        $this->assertTrue($password->isValid('Kawa42'));
        $this->assertSame(3, $password->getStrenght());
        $this->assertSame([], $password->getOtherErrors());
        $this->assertSame(
            [
                'length' => ['label' => 'At least 6 characters', 'met' => true],
                'strength' => [
                    ['label' => 'Letters', 'met' => true],
                    ['label' => 'Lowercase and uppercase letters', 'met' => true],
                    ['label' => 'Numbers', 'met' => true],
                    ['label' => 'Special characters', 'met' => false],
                ]
            ],
            $password->getRules('Kawa42')
        );

        //strength errors are not cumulated across checks
        $this->assertTrue($password->isValid('Kawa42'));
        $this->assertSame(['Does not contains special characters'], $password->getStrenghtErrors());

        //rules are still reported for a blacklisted password
        $this->assertFalse($password->isValid('starwars'));
        $this->assertSame(['Password is blacklisted!'], $password->getOtherErrors());
        $rules = $password->getRules('starwars');
        $this->assertTrue(self::notNull($rules['length'])['met']);
        $this->assertTrue($rules['strength'][0]['met']);
        $this->assertFalse($rules['strength'][1]['met']);

        //no length rule when there is no minimum
        $this->preferences->pref_password_length = 0;
        $password = new \Galette\Util\Password($this->preferences);
        $password->isValid('abc');
        $this->assertNull($password->getRules('abc')['length']);
    }

    /**
     * Blacklist password provider
     *
     * @return array<int, array{0: string, 1: bool}>
     */
    public static function blacklistProvider(): array
    {
        return [
            ['galette', true],
            ['toto', false],
            ['mypassisgreat', false],
            ['starwars', true],
            ['123456', true],
            ['588795', false],
            ['Password123', true],
            ['motdepasse', true],
            ['galette123', true]
        ];
    }

    /**
     * Test password blacklist
     *
     * @param string $pass     Password to test
     * @param bool   $expected Expected return
     */
    #[DataProvider('blacklistProvider')]
    public function testBlacklist(string $pass, bool $expected): void
    {
        $this->preferences->pref_password_blacklist = true;
        $password = new \Galette\Util\Password($this->preferences);
        $this->assertSame($expected, $password->isBlacklisted($pass), $pass);

        $this->preferences->pref_password_blacklist = false;
        $password = new \Galette\Util\Password($this->preferences);
        $this->assertFalse($password->isBlacklisted($pass));
    }

    /**
     * Test provided blacklist is used when it cannot be copied to data directory
     */
    public function testBlacklistWithReadOnlyDataDirectory(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('Directories are always writable for root.');
        }

        $file = GALETTE_DATA_PATH . '/blacklist.txt';
        $previous = file_exists($file) ? file_get_contents($file) : null;
        if ($previous !== null) {
            unlink($file);
        }

        $this->preferences->pref_password_blacklist = true;
        $password = new \Galette\Util\Password($this->preferences);

        $mode = fileperms(GALETTE_DATA_PATH) & 0o777;
        chmod(GALETTE_DATA_PATH, 0o555);
        try {
            $this->assertTrue($password->isBlacklisted('starwars'));
            $this->assertFalse($password->isBlacklisted('mypassisgreat'));
            $this->assertFileDoesNotExist($file);
        } finally {
            chmod(GALETTE_DATA_PATH, $mode);
            if ($previous !== null) {
                file_put_contents($file, $previous);
            }
        }
    }

    /**
     * Test a strength value the enum cannot read
     *
     * Only an explicit "none" turns the personal information check off; a
     * stored value out of range must not disable it.
     */
    public function testPersonalInformationWithUnknownStrength(): void
    {
        $this->preferences->pref_password_strength = 99;

        $password = new \Galette\Util\Password($this->preferences);
        $password->addPersonalInformation(['mylogin']);

        $this->assertFalse($password->isValid('mylogin'));
        $this->assertContains(
            'Do not use any of your personal information as password!',
            $password->getErrors()
        );
    }

    /**
     * Test with personal information
     */
    public function testPersonalInformation(): void
    {
        $infos = [
            'mylogin',
            'myname',
            'mysurname',
            'mynickname'
        ];

        $this->preferences->pref_password_length = 6;
        $this->preferences->pref_password_strength = PasswordStrength::None->value;
        $password = new \Galette\Util\Password($this->preferences);
        $password->addPersonalInformation($infos);
        foreach ($infos as $info) {
            $this->assertTrue($password->isValid($info), implode(', ', $password->getErrors()));
            $this->assertSame([], $password->getErrors());
        }

        $this->preferences->pref_password_strength = PasswordStrength::Weak->value;
        $password = new \Galette\Util\Password($this->preferences);
        $password->addPersonalInformation($infos);
        foreach ($infos as $info) {
            $this->assertFalse($password->isValid($info));
            $this->assertEquals(
                ['Do not use any of your personal information as password!'],
                $password->getErrors()
            );
        }

        $this->assertFalse($password->isValid('MyLoGiN'));
        $this->assertTrue($password->isValid('iMyLoGiN'));

        //create member
        $adh = $this->container->make(\Galette\Entity\Adherent::class);

        $adh_data = [
            'nom_adh'       => 'Pignon',
            'prenom_adh'    => 'Jean-Cloud Juste',
            'ddn_adh'       => '1980-05-01',
            'ville_adh'     => 'Paris',
            'pseudo_adh'    => 'petit-cheval-de-manège',
            'login_adh'     => 'log_In',
            'email_adh'     => 'mail@galette.eu',
            //required for check to work
            'date_crea_adh' => date('Y-m-d'),
            'sexe_adh'      => \Galette\Entity\Adherent::NC
        ];
        $check = $adh->check($adh_data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $password = new \Galette\Util\Password($this->preferences);
        $password->setAdherent($adh);

        unset($adh_data['date_crea_adh']);
        unset($adh_data['sexe_adh']);
        //add compounds
        $adh_data['c00'] = 'jean-cloud justepignon';
        $adh_data['c000'] = 'pignonjean-cloud juste';
        $adh_data['c01'] = 'jcjpignon';
        $adh_data['c02'] = 'pignonjcj';
        $adh_data['c03'] = 'pignonj';
        $adh_data['c04'] = 'jpignon';

        $adh_data['c10'] = 'log_inpignon';
        $adh_data['c100'] = 'pignonlog_in';
        $adh_data['c11'] = 'pignonli';
        $adh_data['c12'] = 'lipignon';
        $adh_data['c13'] = 'lpignon';
        $adh_data['c14'] = 'pignonl';

        $adh_data['c20'] = 'petit-cheval-de-manègepignon';
        $adh_data['c200'] = 'pignonpetit-cheval-de-manège';
        $adh_data['c21'] = 'pignonpcdm';
        $adh_data['c22'] = 'pcdmpignon';
        $adh_data['c23'] = 'ppignon';
        $adh_data['c24'] = 'pignonp';

        foreach ($adh_data as $key => $data) {
            $this->assertFalse($password->isValid($data), $key);
        }

        $this->assertFalse($password->isValid('19800501'));
        $this->assertFalse($password->isValid('01051980'));
    }
}
