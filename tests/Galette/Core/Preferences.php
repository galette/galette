<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Tests\GaletteTestCase;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

use function Safe\define;
use function Safe\filesize;
use function Safe\getimagesize;
use function Safe\imagecreatetruecolor;
use function Safe\imagepng;
use function Safe\preg_replace;
use function Safe\putenv;
use function Safe\unlink;

/**
 * Preferences tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Preferences extends GaletteTestCase
{
    protected int $seed = 20240917074915;

    /**
     * What a full preferences form posts: every default, minus the secrets.
     *
     * A secret is never rendered, so the form sends its field back empty, and
     * an empty one leaves what is stored alone. Handing the stored value back
     * is something no caller does.
     *
     * @return array<string, mixed>
     */
    private function postedDefaults(): array
    {
        $posted = [];
        foreach ($this->preferences->getDefaults() as $key => $value) {
            if (\Galette\Core\PreferencesSchema::isSensitive($key)) {
                continue;
            }
            $posted[$key] = $value;
        }

        return $posted;
    }

    /**
     * Test preferences initialization
     */
    public function testInstallInit(): void
    {
        $result = $this->preferences->installInit(
            'en_US',
            'da_admin',
            \Galette\Util\Password::hash('da_secret')
        );
        $this->assertTrue($result);

        //new object with values loaded from database to compare
        $prefs = new \Galette\Core\Preferences($this->zdb);

        foreach ($prefs->getDefaults() as $key => $expected) {
            $value = $prefs->$key;

            switch ($key) {
                case 'pref_admin_login':
                    $this->assertSame('da_admin', $value);
                    break;
                case 'pref_admin_pass':
                    $pw_checked = password_verify('da_secret', (string)$value);
                    $this->assertTrue($pw_checked);
                    break;
                case 'pref_lang':
                    $this->assertSame('en_US', $value);
                    break;
                case 'pref_card_year':
                    $this->assertSame(date('Y'), $value);
                    break;
                case 'pref_first_launch':
                    //a new installation has nothing set up yet
                    $this->assertSame(\Galette\Core\Preferences::FIRST_LAUNCH_PENDING, $value);
                    break;
                case 'pref_currency':
                    $this->assertSame('EUR', $value);
                    break;
                default:
                    $this->assertEquals($expected, $value, 'Wrong value for ' . $key);
                    break;
            }
        }

        //try to set and get a non-existent value
        $prefs->doesnotexists = 'that *does* not exists.'; // @phpstan-ignore property.notFound (class handle that)
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Trying to set a preference value which does not seem to exist (doesnotexists)'
        );
        $false_result = $prefs->doesnotexists;
        $this->assertFalse($false_result); // @phpstan-ignore method.impossibleType (unknown preference is not stored, false is read back)

        //change slogan
        $slogan = 'One Galette to rule them all';
        $prefs->pref_slogan = $slogan;
        //read through __get: a property fetch would be narrowed to the assigned value
        $this->assertSame($slogan, $prefs->__get('pref_slogan'));

        //change password
        $new_pass = 'anoth3er_s3cr3t';
        $prefs->pref_admin_pass = $new_pass;
        $pass = $prefs->pref_admin_pass;
        $pw_checked = password_verify($new_pass, $pass);
        $this->assertTrue($pw_checked);

        $this->preferences->pref_nom = 'Galette';
        $this->preferences->pref_ville = 'Avignon';
        $this->preferences->pref_cp = '84000';
        $this->preferences->pref_adresse = 'Palais des Papes';
        $this->preferences->pref_adresse2 = 'Au milieu';
        $this->preferences->pref_pays = 'France';

        $expected = "Galette\nPalais des Papes\nAu milieu\n84000 Avignon - France";
        $address = $this->preferences->getPostalAddress();

        $this->assertSame($expected, $address);

        $slogan = $this->preferences->pref_slogan;
        $this->assertEquals('', $slogan);

        $slogan = 'One Galette to rule them all';
        $this->preferences->pref_slogan = $slogan;
        $result = $this->preferences->store();

        $this->assertTrue($result);

        $prefs = new \Galette\Core\Preferences($this->zdb);
        $check_slogan = $prefs->pref_slogan;
        $this->assertEquals($slogan, $check_slogan);

        //reset database value...
        $this->preferences->pref_slogan = '';
        $this->preferences->store();
    }

    /**
     * The currency is a known one, or is not set
     */
    public function testCurrency(): void
    {
        $this->logSuperAdmin();
        $this->assertTrue($this->preferences->setValue('pref_currency', 'XPF', $this->login));
        $this->assertFalse($this->preferences->setValue('pref_currency', 'NOPE', $this->login));
        $this->assertSame(["- Unknown currency 'NOPE'!"], $this->preferences->getErrors());
        $this->assertSame('XPF', (new \Galette\Core\Preferences($this->zdb))->pref_currency);
        $this->assertTrue($this->preferences->setValue('pref_currency', '', $this->login));

        //an updated instance has to choose its own
        $this->zdb->dbal->delete(PREFIX_DB . \Galette\Core\Preferences::TABLE, ['nom_pref' => 'pref_currency']);
        $this->assertSame('', (new \Galette\Core\Preferences($this->zdb))->pref_currency);
    }

    /**
     * Test writing a single preference
     */
    public function testSetValue(): void
    {
        $this->preferences->load();
        $original = $this->preferences->pref_numrows;

        $this->assertTrue(
            $this->preferences->setValue('pref_numrows', 42, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertSame(42, $this->preferences->pref_numrows);

        //value really reached database
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame(42, $prefs->pref_numrows);

        //reset to default
        $this->assertTrue(
            $this->preferences->resetValue('pref_numrows', $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertSame(
            $this->preferences->getDefaults()['pref_numrows'],
            $this->preferences->pref_numrows
        );

        $this->preferences->setValue('pref_numrows', $original, $this->login);
    }

    /**
     * No submitted markup reaches storage as it came
     */
    public function testMarkupIsTakenOutOnWrite(): void
    {
        $this->preferences->load();
        $originals = [
            'pref_nom' => $this->preferences->pref_nom,
            'pref_footer' => $this->preferences->pref_footer,
            'pref_mail_smtp_password' => $this->preferences->pref_mail_smtp_password,
        ];

        //a text preference comes back as text: Twig escapes it on output, and
        //escaping it here too would show the entity to the reader
        $this->preferences->pref_nom = '<script>alert(1)</script>Amis & Compagnie';
        $this->assertSame('Amis & Compagnie', $this->preferences->pref_nom);

        //an HTML one keeps the markup it is allowed, and loses the rest
        $this->preferences->pref_footer = '<p onclick="alert(1)">Footer<script>alert(2)</script></p>';
        $this->assertSame('<p>Footer</p>', $this->preferences->pref_footer);

        //a secret is stored as typed: taking a `<` out of an SMTP password
        //would silently break the authentication
        $password = 'p@ss<w>&"ord';
        $this->preferences->pref_mail_smtp_password = $password;
        $this->assertSame($password, $this->preferences->pref_mail_smtp_password);

        foreach ($originals as $name => $value) {
            $this->preferences->$name = $value;
        }
    }

    /**
     * The mail signature keeps the lines it was written with
     */
    public function testMailSignatureKeepsItsLines(): void
    {
        $this->preferences->load();
        $original = $this->preferences->pref_mail_sign;

        //the signature is written as text in a textarea, and the browser sends
        //CRLF back. Saving the settings again must not move a line
        $signature = "{ASSO_NAME}\r\n{ASSO_SLOGAN}\r\n\r\n{ASSO_ADDRESS_MULTI}\r\n\r\n{ASSO_WEBSITE}";
        $this->preferences->pref_mail_sign = $signature;
        for ($i = 0; $i < 3; $i++) {
            $shown = $this->preferences->pref_mail_sign;
            $this->assertSame($signature, $shown);
            $this->preferences->pref_mail_sign = preg_replace('/\r\n|\r|\n/', "\r\n", $shown);
        }
        $this->assertSame($signature, $this->preferences->pref_mail_sign);

        //a signature a release running on Windows has already doubled is
        //repaired rather than carried over
        $this->preferences->pref_mail_sign = "{ASSO_NAME}\r\r\n{ASSO_WEBSITE}";
        $this->assertSame("{ASSO_NAME}\r\n{ASSO_WEBSITE}", $this->preferences->pref_mail_sign);

        $this->preferences->pref_mail_sign = $original;
    }

    /**
     * A single write goes through the per-field constraints of the schema
     */
    public function testSetValueChecksField(): void
    {
        $this->preferences->load();

        $this->assertFalse($this->preferences->setValue('pref_card_vsize', 12, $this->login));
        $this->assertSame(
            ['- The card height have to be an integer between 40 and 55!'],
            $this->preferences->getErrors()
        );

        //the refused value is not kept in memory either
        $this->assertNotSame(12, $this->preferences->pref_card_vsize);

        //nothing was stored
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertNotSame(12, $prefs->pref_card_vsize);
    }

    /**
     * No new post contribution script can be set; one already there can still
     * be changed or removed
     */
    public function testNoNewContribScript(): void
    {
        $this->logSuperAdmin();
        $this->preferences->load();
        $this->assertSame('', $this->preferences->pref_new_contrib_script);
        $deprecated = 'The post contribution script is deprecated and will be removed in Galette 2.1: use webhooks instead.';

        //from the advanced configuration
        $this->assertFalse(
            $this->preferences->setValue('pref_new_contrib_script', 'galette://post_contribution_test.php', $this->login)
        );
        $this->assertSame([$deprecated], $this->preferences->getErrors());
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame('', $prefs->pref_new_contrib_script);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Refused to set a new post contribution script.');

        //from a forged settings form, which does not render the field
        $post = array_merge(
            $this->postedDefaults(),
            ['pref_new_contrib_script' => 'galette://post_contribution_test.php']
        );
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame([$deprecated], $this->preferences->getErrors());
        $this->assertSame('', $this->preferences->pref_new_contrib_script);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Refused to set a new post contribution script.');

        //a script set before the deprecation
        $update = $this->zdb->update(\Galette\Core\Preferences::TABLE);
        $update->set(['val_pref' => 'galette://post_contribution_test.php'])
            ->where->equalTo('nom_pref', 'pref_new_contrib_script');
        $this->zdb->execute($update);

        try {
            $this->preferences->load();
            $this->assertTrue(
                $this->preferences->setValue('pref_new_contrib_script', 'get://example.com/hook', $this->login),
                print_r($this->preferences->getErrors(), return: true)
            );
            $this->assertSame('get://example.com/hook', $this->preferences->pref_new_contrib_script);

            $this->assertTrue($this->preferences->setValue('pref_new_contrib_script', '', $this->login));
            $this->assertFalse(
                $this->preferences->setValue('pref_new_contrib_script', 'get://example.com/hook', $this->login)
            );
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Refused to set a new post contribution script.');
        } finally {
            $update = $this->zdb->update(\Galette\Core\Preferences::TABLE);
            $update->set(['val_pref' => ''])->where->equalTo('nom_pref', 'pref_new_contrib_script');
            $this->zdb->execute($update);
            $this->preferences->load();
        }
    }

    /**
     * A single write cannot break a relation between preferences either
     */
    public function testSetValueChecksRelations(): void
    {
        $this->preferences->load();
        $original = $this->preferences->pref_beg_membership;

        //default has an extension set, so a beginning of membership conflicts
        $this->assertGreaterThan(0, $this->preferences->pref_membership_ext);
        $this->assertFalse($this->preferences->setValue('pref_beg_membership', '01/06', $this->login));
        $this->assertSame(
            ['- Default membership extension and beginning of membership are mutually exclusive.'],
            $this->preferences->getErrors()
        );

        $this->preferences->setValue('pref_beg_membership', $original, $this->login);
    }

    /**
     * Several values are stored at once, the others are left alone
     */
    public function testSetValues(): void
    {
        $this->preferences->load();
        $footer = $this->preferences->pref_footer;

        $this->assertTrue(
            $this->preferences->setValues(
                [
                    'pref_nom' => '  My association  ',
                    'pref_ville' => 'Avignon',
                    'pref_noindex' => true,
                ],
                $this->login
            ),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertSame('My association', $this->preferences->pref_nom);
        $this->assertSame('Avignon', $this->preferences->pref_ville);
        $this->assertTrue($this->preferences->pref_noindex);

        //values really reached database, others were not blanked
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame('My association', $prefs->pref_nom);
        $this->assertSame('Avignon', $prefs->pref_ville);
        $this->assertTrue($prefs->pref_noindex);
        $this->assertSame($footer, $prefs->pref_footer);
        $this->assertSame($this->preferences->pref_numrows, $prefs->pref_numrows);

        //nothing to store is not an error
        $this->assertTrue($this->preferences->setValues([], $this->login));
    }

    /**
     * Values breaking a relation are all refused, none is stored
     */
    public function testSetValuesChecksRelations(): void
    {
        $this->preferences->load();
        $this->assertGreaterThan(0, $this->preferences->pref_membership_ext);
        $nom = $this->preferences->pref_nom;

        $this->assertFalse(
            $this->preferences->setValues(
                [
                    'pref_nom' => 'Refused association',
                    'pref_beg_membership' => '01/06',
                ],
                $this->login
            )
        );
        $this->assertSame(
            ['- Default membership extension and beginning of membership are mutually exclusive.'],
            $this->preferences->getErrors()
        );
        $this->assertSame($nom, $this->preferences->pref_nom);
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame($nom, $prefs->pref_nom);
        $this->assertSame('', $prefs->pref_beg_membership);

        //switching both at once is fine
        $this->assertTrue(
            $this->preferences->setValues(
                [
                    'pref_membership_ext' => '',
                    'pref_beg_membership' => '01/06',
                    'pref_membership_offermonths' => 2,
                ],
                $this->login
            ),
            print_r($this->preferences->getErrors(), return: true)
        );
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame('01/06', $prefs->pref_beg_membership);
        $this->assertSame(2, $prefs->pref_membership_offermonths);

        //a value refused by its own check leaves the valid ones out as well
        $this->assertFalse(
            $this->preferences->setValues(
                [
                    'pref_nom' => 'Refused association',
                    'pref_card_vsize' => 12,
                ],
                $this->login
            )
        );
        $this->assertSame(
            ['- The card height have to be an integer between 40 and 55!'],
            $this->preferences->getErrors()
        );
        $this->assertSame($nom, $this->preferences->pref_nom);
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame($nom, $prefs->pref_nom);
    }

    /**
     * Test a relation reading a stored boolean the values leave out
     */
    public function testSetValuesReadsStoredBooleans(): void
    {
        $this->assertTrue(
            $this->preferences->setValues(
                [
                    'pref_email' => 'sender@example.org',
                    'pref_mail_method' => \Galette\Core\GaletteMail::METHOD_SMTP,
                    'pref_mail_smtp_host' => 'smtp.example.org',
                    'pref_mail_smtp_auth' => false,
                ],
                $this->login
            ),
            print_r($this->preferences->getErrors(), return: true)
        );

        //values read back from the database, as on the next request
        $this->preferences->load();
        $this->assertFalse($this->preferences->pref_mail_smtp_auth);

        //no SMTP credentials are asked for a change unrelated to emails
        $this->assertTrue(
            $this->preferences->setValues(['pref_bool_publicpages' => true], $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertFalse($this->preferences->pref_mail_smtp_auth);
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertTrue($prefs->pref_bool_publicpages);
        $this->assertFalse($prefs->pref_mail_smtp_auth);
    }

    /**
     * An empty secret keeps the one held, unless a single value is set
     */
    public function testSetValuesKeepsEmptySecrets(): void
    {
        $this->preferences->load();

        $mail = [
            'pref_mail_method' => \Galette\Core\GaletteMail::METHOD_SMTP,
            'pref_email_nom' => 'Galette',
            'pref_email' => 'test@galette.eu',
            'pref_mail_smtp_host' => 'smtp.galette.eu',
            'pref_mail_smtp_auth' => true,
            'pref_mail_smtp_user' => 'galette',
            'pref_mail_smtp_password' => 'sekret',
        ];
        $this->assertTrue(
            $this->preferences->setValues($mail, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertSame('sekret', $this->preferences->pref_mail_smtp_password);

        //the form sends it back empty
        $mail['pref_mail_smtp_password'] = '';
        $mail['pref_mail_smtp_host'] = 'smtp2.galette.eu';
        $this->assertTrue(
            $this->preferences->setValues($mail, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame('sekret', $prefs->pref_mail_smtp_password);
        $this->assertSame('smtp2.galette.eu', $prefs->pref_mail_smtp_host);

        //no secret held and none given: the relation asks for one
        $this->assertTrue($this->preferences->setValue('pref_mail_smtp_auth', value: false, login: $this->login));
        $this->assertTrue($this->preferences->setValue('pref_mail_smtp_password', '', $this->login));
        $this->assertSame('', $this->preferences->pref_mail_smtp_password);
        $this->assertFalse($this->preferences->setValues($mail, $this->login));
        $this->assertSame(
            ['- You must provide a password for SMTP authentication.'],
            $this->preferences->getErrors()
        );
    }

    /**
     * Read-only and unknown preferences are refused, along with the others
     */
    public function testSetValuesRefusals(): void
    {
        $this->preferences->load();
        $nom = $this->preferences->pref_nom;

        $this->assertFalse(
            $this->preferences->setValues(
                [
                    'pref_nom' => 'Refused association',
                    'pref_first_launch' => \Galette\Core\Preferences::FIRST_LAUNCH_PENDING,
                    'pref_nope' => 'x',
                    'pref_admin_login' => 'someone',
                ],
                $this->login
            )
        );
        $this->assertSame(
            [
                "Preference 'pref_first_launch' is maintained by Galette and cannot be changed!",
                "Unknown preference 'pref_nope'!",
                "You are not allowed to change preference 'pref_admin_login'!",
            ],
            $this->preferences->getErrors()
        );
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame($nom, $prefs->pref_nom);
    }

    /**
     * State of the first launch assistant
     */
    public function testFirstLaunch(): void
    {
        $this->preferences->load();

        $this->assertTrue($this->preferences->updateFirstLaunch(\Galette\Core\Preferences::FIRST_LAUNCH_PENDING));
        $this->assertTrue($this->preferences->isFirstLaunchPending());
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertTrue($prefs->isFirstLaunchPending());

        $this->assertTrue($this->preferences->updateFirstLaunch(\Galette\Core\Preferences::FIRST_LAUNCH_DONE));
        $this->assertFalse($this->preferences->isFirstLaunchPending());
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertFalse($prefs->isFirstLaunchPending());

        $this->expectException(\InvalidArgumentException::class);
        $this->preferences->updateFirstLaunch('maybe');
    }

    /**
     * An instance updated from a version with no assistant is set up already
     */
    public function testFirstLaunchOnUpdate(): void
    {
        $delete = $this->zdb->delete(\Galette\Core\Preferences::TABLE);
        $delete->where(['nom_pref' => 'pref_first_launch']);
        $this->zdb->execute($delete);

        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame(\Galette\Core\Preferences::FIRST_LAUNCH_DONE, $prefs->pref_first_launch);
        $this->assertFalse($prefs->isFirstLaunchPending());

        //and the missing row has been created
        $select = $this->zdb->select(\Galette\Core\Preferences::TABLE);
        $select->where(['nom_pref' => 'pref_first_launch']);
        $row = $this->zdb->execute($select)->current();
        $this->assertNotNull($row);
        $this->assertSame(\Galette\Core\Preferences::FIRST_LAUNCH_DONE, $row->val_pref);
    }

    /**
     * Unknown preferences are refused rather than silently created
     */
    public function testSetValueRefusesUnknown(): void
    {
        $this->preferences->load();

        $this->assertFalse($this->preferences->setValue('pref_nope', 'x', $this->login));
        $this->assertSame(["Unknown preference 'pref_nope'!"], $this->preferences->getErrors());

        $this->assertFalse($this->preferences->resetValue('pref_nope', $this->login));
        $this->assertSame(["Unknown preference 'pref_nope'!"], $this->preferences->getErrors());
    }

    /**
     * Superadmin credentials require the superadmin level
     */
    public function testSetValueHonoursAcl(): void
    {
        $this->preferences->load();

        $this->assertFalse($this->preferences->setValue('pref_admin_login', 'someone', $this->login));
        $this->assertSame(
            ["You are not allowed to change preference 'pref_admin_login'!"],
            $this->preferences->getErrors()
        );

        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertNotSame('someone', $prefs->pref_admin_login);
    }

    /**
     * A secret must not be resettable to a publicly known default
     */
    public function testResetValueRefusesSecrets(): void
    {
        $this->preferences->load();
        $stored = $this->preferences->pref_admin_pass;

        $this->logSuperAdmin();
        $this->assertFalse($this->preferences->resetValue('pref_admin_pass', $this->login));
        $this->assertSame(
            ["Preference 'pref_admin_pass' holds a secret and cannot be reset to its default!"],
            $this->preferences->getErrors()
        );

        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame($stored, $prefs->pref_admin_pass);
    }

    /**
     * A preference with no legacy constant reads straight from database
     */
    public function testGetConfigValue(): void
    {
        $this->preferences->load();

        $this->assertNull(\Galette\Core\PreferencesSchema::getConstant('pref_numrows'));
        $this->assertSame(
            $this->preferences->pref_numrows,
            $this->preferences->getConfigValue('pref_numrows')
        );
    }

    /**
     * A defined legacy constant wins over the stored value, and says so once
     *
     * Isolated: define() cannot be undone, and the constant would otherwise
     * leak into every test running after this one in the same process.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testConstantOverridesPreference(): void
    {
        $this->preferences->load();

        //pref_galette_url is the one superseding GALETTE_URI
        $constant = \Galette\Core\PreferencesSchema::getConstant('pref_galette_url');
        $this->assertSame('GALETTE_URI', $constant);

        if (defined($constant)) {
            $this->markTestSkipped($constant . ' is defined in this environment');
        }

        //not defined: the stored value is used, and nothing is logged
        $this->preferences->setValue('pref_galette_url', 'https://example.com', $this->login);
        $this->assertSame('https://example.com', $this->preferences->getConfigValue('pref_galette_url'));

        define('GALETTE_URI', 'https://from-the-file.example.com');

        $this->assertSame(
            'https://from-the-file.example.com',
            $this->preferences->getConfigValue('pref_galette_url')
        );
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Constant GALETTE_URI is defined and takes precedence over preference pref_galette_url.'
        );

        //reported once only, so reading it in a loop does not flood the log
        $this->preferences->getConfigValue('pref_galette_url');
        $this->expectNoLogEntry();

        $this->preferences->setValue('pref_galette_url', '', $this->login);
    }

    /**
     * Values Galette maintains itself are never writable from a payload
     */
    public function testReadOnlyPreferences(): void
    {
        $this->preferences->load();
        $this->logSuperAdmin();

        $readonly = [
            'pref_instance_uuid',
            'pref_registration_uuid',
            'pref_telemetry_date',
            'pref_telemetry_enabled',
            'pref_telemetry_reminder',
            'pref_registration_date',
            'pref_adhesion_form',
            'pref_first_launch',
        ];

        foreach ($readonly as $name) {
            $this->assertTrue(
                \Galette\Core\PreferencesSchema::isReadOnly($name),
                $name . ' should be read-only'
            );

            $this->assertFalse($this->preferences->setValue($name, 'tampered', $this->login));
            $this->assertSame(
                ["Preference '" . $name . "' is maintained by Galette and cannot be changed!"],
                $this->preferences->getErrors()
            );

            $this->assertFalse($this->preferences->resetValue($name, $this->login));
        }

        //nor through the settings form
        $uuid = $this->preferences->pref_instance_uuid;
        $values = $this->preferences->getDefaults();
        $values['pref_nom'] = 'Galette';
        $values['pref_instance_uuid'] = 'tampered';
        $this->preferences->check($values, $this->login);
        $this->assertSame($uuid, $this->preferences->pref_instance_uuid);
    }

    /**
     * New instances get the biscuit theme, unless another one is chosen
     */
    public function testInstallInitTheme(): void
    {
        $password = \Galette\Util\Password::hash('da_secret');
        $this->assertTrue($this->preferences->installInit('en_US', 'da_admin', $password));
        $this->assertSame('biscuit', (new \Galette\Core\Preferences($this->zdb))->pref_theme);

        $this->assertTrue($this->preferences->installInit(
            lang: 'en_US',
            adm_login: 'da_admin',
            adm_pass: $password,
            theme: 'classic'
        ));
        $this->assertSame('classic', (new \Galette\Core\Preferences($this->zdb))->pref_theme);
    }

    /**
     * Only available themes are stored
     */
    public function testThemeValidation(): void
    {
        $this->logSuperAdmin();
        $this->assertTrue($this->preferences->setValue('pref_theme', 'classic', $this->login));

        foreach (['unknown', 'default', '../classic'] as $theme) {
            $this->assertFalse($this->preferences->setValue('pref_theme', $theme, $this->login));
            $this->assertSame(["- Unknown theme '$theme'!"], array_values($this->preferences->getErrors()));
            $this->assertSame('classic', $this->preferences->pref_theme);
            $this->assertSame('classic', (new \Galette\Core\Preferences($this->zdb))->pref_theme);
        }

        //default value can be set back, available or not
        $this->assertTrue($this->preferences->resetValue('pref_theme', $this->login));
        $this->assertSame('biscuit', $this->preferences->pref_theme);
    }

    /**
     * Settings can be saved while the stored theme is not available, and a
     * form without any theme keeps it
     */
    public function testUnavailableThemeIsKept(): void
    {
        $this->logSuperAdmin();
        $update = $this->zdb->update(\Galette\Core\Preferences::TABLE);
        $update->set(['val_pref' => 'removed'])->where(['nom_pref' => 'pref_theme']);
        $this->zdb->execute($update);
        $this->preferences->load();

        $posted = $this->postedDefaults();
        unset($posted['pref_theme']);
        $this->assertTrue(
            $this->preferences->check($posted, $this->login),
            implode(' ', $this->preferences->getErrors())
        );
        $this->assertSame('removed', $this->preferences->pref_theme);
    }

    /**
     * Installation keeps what the telemetry step, which comes first, stored
     */
    public function testInstallInitKeepsTelemetry(): void
    {
        $instance = $this->preferences->generateUUID('instance');
        $registration = $this->preferences->generateUUID('registration');
        $this->assertTrue($this->preferences->updateTelemetryDate());
        $sent = $this->preferences->pref_telemetry_date;

        $this->assertTrue($this->preferences->installInit(
            'en_US',
            'da_admin',
            \Galette\Util\Password::hash('da_secret')
        ));

        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame($instance, $prefs->pref_instance_uuid);
        $this->assertSame($registration, $prefs->pref_registration_uuid);
        $this->assertSame($sent, $prefs->pref_telemetry_date);
        $this->assertSame('', $prefs->pref_registration_date);
        $this->assertSame('da_admin', $prefs->pref_admin_login);
    }

    /**
     * Galette still writes those values itself
     */
    public function testReadOnlyPreferencesAreStillMaintained(): void
    {
        $this->preferences->load();

        $uuid = $this->preferences->generateUUID('instance');
        $this->assertMatchesRegularExpression('/^[0-9a-zA-Z]{40}$/', $uuid);
        $this->assertSame($uuid, $this->preferences->pref_instance_uuid);

        $this->assertTrue($this->preferences->updateTelemetryDate());
        $this->assertNotEmpty($this->preferences->pref_telemetry_date);
    }

    /**
     * Galette must never define a constant superseded by a preference
     *
     * behavior.inc.php is skipped under GALETTE_TESTS, so anything defined
     * here was defined by Galette's own bootstrap. That makes the setting look
     * overridden by the file on every instance, hides it behind a read-only
     * cell, and logs a bogus override warning on each read.
     */
    public function testGaletteDefinesNoSupersededConstant(): void
    {
        foreach (\Galette\Core\PreferencesSchema::getConstants() as $name => $constant) {
            $this->assertFalse(
                defined($constant),
                $constant . ' is defined by Galette itself, ' . $name . ' would look locked everywhere'
            );
        }
    }

    /**
     * Test fields names
     *
     * Every declared preference must have a row. The converse does not hold:
     * a plugin that has been deactivated, or an older version of Galette,
     * leaves rows behind, and the advanced configuration page reports them as
     * unknown rather than pretending they cannot exist.
     */
    public function testFieldsNames(): void
    {
        $this->preferences->load();
        $fields_names = $this->preferences->getFieldsNames();
        $expected = array_keys($this->preferences->getDefaults());

        $this->assertSame(
            [],
            array_values(array_diff($expected, $fields_names)),
            'declared preferences missing from database'
        );

        foreach (array_diff($fields_names, $expected) as $name) {
            $this->assertFalse(
                \Galette\Core\PreferencesSchema::has($name),
                $name . ' is declared but has no row'
            );
        }
    }

    /**
     * Test preferences updating when some are missing
     */
    public function testUpdate(): void
    {
        $delete = $this->zdb->delete(\Galette\Core\Preferences::TABLE);
        $delete->where(
            [
                'nom_pref' => 'pref_footer'
            ]
        );
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(\Galette\Core\Preferences::TABLE);
        $delete->where(
            [
                'nom_pref' => 'pref_new_contrib_script'
            ]
        );
        $this->zdb->execute($delete);

        $this->preferences->load();
        $footer = $this->preferences->pref_footer;
        $new_contrib_script = $this->preferences->pref_new_contrib_script;

        $this->assertFalse($footer); // @phpstan-ignore method.impossibleType (row deleted, load() alone does not restore it)
        $this->assertFalse($new_contrib_script); // @phpstan-ignore method.impossibleType (row deleted, load() alone does not restore it)

        $prefs = new \Galette\Core\Preferences($this->zdb);
        $footer = $prefs->pref_footer;
        $new_contrib_script = $prefs->pref_new_contrib_script;

        $this->assertSame('', $footer);
        $this->assertSame('', $new_contrib_script);
    }

    /**
     * Test public pages visibility
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testPublicPagesVisibility(): void
    {
        $this->preferences->load();

        $visibilities = [
            'pref_publicpages_visibility_memberslist',
            'pref_publicpages_visibility_membersgallery',
            'pref_publicpages_visibility_stafflist',
            'pref_publicpages_visibility_staffgallery',
            'pref_publicpages_visibility_documents',
            'pref_publicpages_visibility_mailings',
        ];

        foreach ($visibilities as $visibility) {
            $this->preferences->$visibility = \Galette\Enums\PublicPageVisibility::UpToDateMembers->value;
        }

        $anon_login = new \Galette\Core\Login(
            $this->zdb,
            new \Galette\Core\I18n()
        );

        $this->preferences->pref_bool_publicpages = true;

        $superadmin_login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, new \Galette\Core\I18n()])
            ->onlyMethods(['isSuperAdmin', 'isAdmin'])
            ->getMock();
        $superadmin_login->method('isSuperAdmin')->willReturn(true);
        $superadmin_login->method('isAdmin')->willReturn(true);

        $admin_login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, new \Galette\Core\I18n()])
            ->onlyMethods(['isAdmin'])
            ->getMock();
        $admin_login->method('isAdmin')->willReturn(true);

        $user_login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, new \Galette\Core\I18n()])
            ->onlyMethods(['isUp2Date'])
            ->getMock();
        $user_login->method('isUp2Date')->willReturn(true);

        foreach ($visibilities as $visibility) {
            $visible = $this->preferences->showPublicPage($anon_login, $visibility);
            $this->assertFalse($visible);

            $visible = $this->preferences->showPublicPage($admin_login, $visibility);
            $this->assertTrue($visible);

            $visible = $this->preferences->showPublicPage($user_login, $visibility);
            $this->assertTrue($visible);

            $visible = $this->preferences->showPublicPage($superadmin_login, $visibility);
            $this->assertTrue($visible, $visibility);
        }

        foreach ($visibilities as $visibility) {
            $this->preferences->$visibility = \Galette\Enums\PublicPageVisibility::Everyone->value;

            $visible = $this->preferences->showPublicPage($anon_login, $visibility);
            $this->assertTrue($visible);

            $visible = $this->preferences->showPublicPage($admin_login, $visibility);
            $this->assertTrue($visible);

            $visible = $this->preferences->showPublicPage($user_login, $visibility);
            $this->assertTrue($visible);

            $visible = $this->preferences->showPublicPage($superadmin_login, $visibility);
            $this->assertTrue($visible);
        }

        foreach ($visibilities as $visibility) {
            $this->preferences->$visibility = \Galette\Enums\PublicPageVisibility::StaffOnly->value;

            $visible = $this->preferences->showPublicPage($anon_login, $visibility);
            $this->assertFalse($visible);

            $visible = $this->preferences->showPublicPage($admin_login, $visibility);
            $this->assertTrue($visible);

            $visible = $this->preferences->showPublicPage($user_login, $visibility);
            $this->assertFalse($visible);

            $visible = $this->preferences->showPublicPage($superadmin_login, $visibility);
            $this->assertTrue($visible);
        }

        foreach ($visibilities as $visibility) {
            $this->preferences->$visibility = \Galette\Enums\PublicPageVisibility::Hidden->value;

            $visible = $this->preferences->showPublicPage($anon_login, $visibility);
            $this->assertFalse($visible);

            $visible = $this->preferences->showPublicPage($admin_login, $visibility);
            $this->assertFalse($visible);

            $visible = $this->preferences->showPublicPage($user_login, $visibility);
            $this->assertFalse($visible);

            $visible = $this->preferences->showPublicPage($superadmin_login, $visibility);
            $this->assertFalse($visible);
        }

        $this->assertSame(
            \Galette\Enums\PublicPageVisibility::UpToDateMembers->value,
            $this->preferences->pref_publicpages_visibility_generic
        );
        foreach ($visibilities as $visibility) {
            $this->preferences->$visibility = \Galette\Enums\PublicPageVisibility::Inherit->value;

            $visible = $this->preferences->showPublicPage($anon_login, $visibility);
            $this->assertFalse($visible);

            $visible = $this->preferences->showPublicPage($admin_login, $visibility);
            $this->assertTrue($visible);

            $visible = $this->preferences->showPublicPage($user_login, $visibility);
            $this->assertTrue($visible);

            $visible = $this->preferences->showPublicPage($superadmin_login, $visibility);
            $this->assertTrue($visible);
        }

        $this->preferences->pref_publicpages_visibility_generic = \Galette\Enums\PublicPageVisibility::Hidden->value;
        foreach ($visibilities as $visibility) {
            $this->preferences->$visibility = \Galette\Enums\PublicPageVisibility::Inherit->value;

            $visible = $this->preferences->showPublicPage($anon_login, $visibility);
            $this->assertFalse($visible);

            $visible = $this->preferences->showPublicPage($admin_login, $visibility);
            $this->assertFalse($visible);

            $visible = $this->preferences->showPublicPage($user_login, $visibility);
            $this->assertFalse($visible);

            $visible = $this->preferences->showPublicPage($superadmin_login, $visibility);
            $this->assertFalse($visible);
        }
    }

    /**
     * A visibility out of the enum is refused, rather than stored and thrown
     * on at every page load
     */
    public function testPublicPagesVisibilityIsBounded(): void
    {
        $this->preferences->load();

        foreach ([5, -1, 'abc'] as $value) {
            $this->assertFalse(
                $this->preferences->setValue('pref_publicpages_visibility_documents', $value, $this->login),
                var_export($value, return: true) . ' was accepted'
            );
            $this->assertSame(
                ["- Unknown visibility for 'pref_publicpages_visibility_documents'!"],
                $this->preferences->getErrors()
            );
        }

        //the default right has nothing to inherit from
        $this->assertFalse(
            $this->preferences->setValue(
                'pref_publicpages_visibility_generic',
                \Galette\Enums\PublicPageVisibility::Inherit->value,
                $this->login
            )
        );
        $this->assertSame(
            \Galette\Enums\PublicPageVisibility::UpToDateMembers->value,
            $this->preferences->pref_publicpages_visibility_generic
        );

        //any other page may
        $this->assertTrue(
            $this->preferences->setValue(
                'pref_publicpages_visibility_documents',
                \Galette\Enums\PublicPageVisibility::Inherit->value,
                $this->login
            ),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertTrue($this->preferences->resetValue('pref_publicpages_visibility_documents', $this->login));
    }

    /**
     * Membership reminders hour is an hour of the day
     */
    public function testRemindersHour(): void
    {
        $this->preferences->load();
        $this->assertSame(8, $this->preferences->pref_reminders_hour);

        foreach ([0, 23] as $hour) {
            $this->assertTrue(
                $this->preferences->setValue('pref_reminders_hour', $hour, $this->login),
                print_r($this->preferences->getErrors(), return: true)
            );
            $this->preferences->load();
            $this->assertSame($hour, $this->preferences->pref_reminders_hour);
        }

        foreach ([24, -1, 'abc'] as $value) {
            $this->assertFalse(
                $this->preferences->setValue('pref_reminders_hour', $value, $this->login),
                var_export($value, return: true) . ' was accepted'
            );
        }
        $this->preferences->load();
        $this->assertSame(23, $this->preferences->pref_reminders_hour);

        $this->assertTrue($this->preferences->resetValue('pref_reminders_hour', $this->login));
        $this->preferences->load();
        $this->assertSame(8, $this->preferences->pref_reminders_hour);
    }

    /**
     * The settings form offers every visibility, inheriting where it makes sense
     */
    public function testPublicPagesVisibilityChoices(): void
    {
        $this->assertSame(
            [
                \Galette\Enums\PublicPageVisibility::Inherit->value => 'Inherit',
                \Galette\Enums\PublicPageVisibility::Hidden->value => 'Hidden',
                \Galette\Enums\PublicPageVisibility::Everyone->value => 'Everyone',
                \Galette\Enums\PublicPageVisibility::UpToDateMembers->value => 'Up to date members',
                \Galette\Enums\PublicPageVisibility::StaffOnly->value => 'Admin and staff only',
            ],
            \Galette\Enums\PublicPageVisibility::choices()
        );

        $this->assertArrayNotHasKey(
            \Galette\Enums\PublicPageVisibility::Inherit->value,
            \Galette\Enums\PublicPageVisibility::choices(inherit: false)
        );
        $this->assertCount(4, \Galette\Enums\PublicPageVisibility::choices(inherit: false));
    }

    /**
     * Test a stored visibility that is not a plain integer
     *
     * Casting it would read as zero, that is "visible by everyone": a row
     * Galette cannot make sense of has to close the page, not open it.
     */
    public function testCorruptedPublicPageVisibility(): void
    {
        $right = 'pref_publicpages_visibility_generic';
        $default = \Galette\Core\PreferencesSchema::getDefaults()[$right];

        $update = $this->zdb->update(\Galette\Core\Preferences::TABLE);
        $update->set(['val_pref' => 'garbage'])->where->equalTo('nom_pref', $right);
        $this->zdb->execute($update);

        $preferences = new \Galette\Core\Preferences($this->zdb);
        $preferences->pref_bool_publicpages = true;

        try {
            $preferences->showPublicPage(
                new \Galette\Core\Login($this->zdb, new \Galette\Core\I18n()),
                $right
            );
            $this->fail('An unusable visibility must not let the page through.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unknown public pages right: garbage', $e->getMessage());
        } finally {
            $update = $this->zdb->update(\Galette\Core\Preferences::TABLE);
            $update->set(['val_pref' => $default])->where->equalTo('nom_pref', $right);
            $this->zdb->execute($update);
            $this->preferences->load();
        }
    }

    /**
     * Data provider for colors
     *
     * @return array<array{prop: string, color: string, expected: string}>
     */
    public static function colorsProvider(): array
    {
        return [
            [
                'prop' => 'tcol',
                'color' => '#f0f0f0',
                'expected' => '#f0f0f0'
            ], [
                'prop' => 'tcol',
                'color' => '#f0f0f0f0',
                'expected' => '#FFFFFF'
            ], [
                'prop' => 'tcol',
                'color' => 'f0f0f0',
                'expected' => '#f0f0f0'
            ], [
                'prop' => 'tcol',
                'color' => 'azerty',
                'expected' => '#FFFFFF'

            ]
        ];
    }

    /**
     * Test colors
     *
     * @param string $prop     Property to be set
     * @param string $color    Color to set
     * @param string $expected Expected color
     */
    #[DataProvider('colorsProvider')]
    public function testColors(string $prop, string $color, string $expected): void
    {
        $prop = 'pref_card_' . $prop;
        $this->preferences->$prop = $color;
        $this->assertSame($expected, $this->preferences->$prop);
    }

    /**
     * Test social networks
     */
    public function testSocials(): void
    {
        $preferences = $this->postedDefaults();

        $preferences = array_merge($preferences, [
            'pref_nom' => 'Galette',
            'pref_ville' => 'Avignon',
            'pref_cp' => '84000',
            'pref_adresse' => 'Palais des Papes',
            'pref_adresse2' => 'Au milieu',
            'pref_pays' => 'France'
        ]);

        //will create 2 social networks in table
        $post = [
            'notasocial' => 'notasocial', //must be ignored
            'social_new_type_1' => \Galette\Entity\Social::MASTODON,
            'social_new_value_1' => 'Galette mastodon URL',
            'social_new_type_2' => \Galette\Entity\Social::JABBER,
            'social_new_value_2' => 'Galette jabber ID',
            'social_new_type_3' => \Galette\Entity\Social::FACEBOOK,
            'social_new_value_3' => '', //empty value, no entry
            'social_new_type_4' => \Galette\Entity\Social::BLOG, //no value, no entry
        ];

        $post = array_merge($preferences, $post);

        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertTrue($this->preferences->store());

        $socials = \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null);
        $this->assertCount(2, $socials);

        $this->assertCount(
            1,
            \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null, type: \Galette\Entity\Social::MASTODON)
        );
        $this->assertCount(
            1,
            \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null, type: \Galette\Entity\Social::JABBER)
        );
        $this->assertCount(
            0,
            \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null, type: \Galette\Entity\Social::FACEBOOK)
        );
        $this->assertCount(
            0,
            \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null, type: \Galette\Entity\Social::BLOG)
        );

        //create one new social network
        $post = [
            'social_new_type_1' => \Galette\Entity\Social::FACEBOOK,
            'social_new_value_1' => 'Galette does not have facebook',
        ];

        //existing social networks, change jabber ID
        foreach ($socials as $social) {
            $post['social_' . $social->id] = $social->url . ($social->type == \Galette\Entity\Social::JABBER ? ' - modified' : '');
        }

        $post = array_merge($preferences, $post);

        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertTrue($this->preferences->store());

        $socials = \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null);
        $this->assertCount(3, $socials);

        $search = \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null, type: \Galette\Entity\Social::MASTODON);
        $this->assertCount(1, $search);
        $masto = array_pop($search);
        $this->assertSame('Galette mastodon URL', $masto->url);

        $search = \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null, type: \Galette\Entity\Social::JABBER);
        $this->assertCount(1, $search);
        $jabber = array_pop($search);
        $this->assertSame('Galette jabber ID - modified', $jabber->url);

        $search = \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null, type: \Galette\Entity\Social::FACEBOOK);
        $this->assertCount(1, $search);
        $facebook = array_pop($search);
        $this->assertSame('Galette does not have facebook', $facebook->url);

        $post = [];

        //existing social networks, drop mastodon
        foreach ($socials as $social) {
            if ($social->type != \Galette\Entity\Social::MASTODON) {
                $post['social_' . $social->id] = $social->url;
            }
        }

        $post = array_merge($preferences, $post);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertTrue($this->preferences->store());

        $socials = \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null);
        $this->assertCount(2, $socials);

        $this->assertCount(
            0,
            \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null, type: \Galette\Entity\Social::MASTODON)
        );
        $this->assertCount(
            1,
            \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null, type: \Galette\Entity\Social::JABBER)
        );
        $this->assertCount(
            1,
            \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null, type: \Galette\Entity\Social::FACEBOOK)
        );

        $this->assertTrue(
            $this->preferences->check($preferences, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertTrue($this->preferences->store());
    }

    /**
     * Test association social networks are read once for signatures and legend
     */
    public function testSocialsReadOnce(): void
    {
        $social = new \Galette\Entity\Social($this->zdb);
        $this->assertTrue(
            $social
                ->setType(\Galette\Entity\Social::MASTODON)
                ->setUrl('https://mastodon.social/@galette')
                ->setLinkedMember(id: null)
                ->store()
        );
        $mail = new PHPMailer();
        $this->preferences->getMailSignature($mail, $this->routeparser);

        $this->assertSame(
            0,
            $this->countQueries(
                function () use ($mail): void {
                    $this->preferences->getMailSignature($mail, $this->routeparser);
                    $this->preferences->getLegend();
                },
                PREFIX_DB . \Galette\Entity\Social::TABLE
            )
        );
    }

    /**
     * Test email signature
     */
    public function testGetMailSignature(): void
    {
        $mail = new PHPMailer();
        $this->assertSame("\r\n-- \r\nGalette", $this->preferences->getMailSignature($mail, $this->routeparser));

        $this->preferences->pref_website = 'https://galette.eu';
        $this->assertSame(
            "\r\n-- \r\nGalette\r\n\r\nhttps://galette.eu",
            $this->preferences->getMailSignature($mail, $this->routeparser)
        );
        //the line breaks the signature is written with survive the conversion
        $this->assertSame(
            "\r\n-- \r\nGalette\n\nhttps://galette.eu",
            $this->preferences->getMailSignature($mail, $this->routeparser, as_text: true)
        );

        //with legacy values
        $this->preferences->pref_mail_sign = "{NAME}\r\n\r\n{WEBSITE}\r\n{FACEBOOK}\r\n{TWITTER}\r\n{LINKEDIN}\r\n{VIADEO}";
        $this->assertSame(
            "\r\n-- \r\nGalette\r\n\r\nhttps://galette.eu",
            $this->preferences->getMailSignature($mail, $this->routeparser)
        );

        $social = new \Galette\Entity\Social($this->zdb);
        $this->assertTrue(
            $social
                ->setType(\Galette\Entity\Social::MASTODON)
                ->setUrl('https://framapiaf.org/@galette')
                ->setLinkedMember(id: null)
                ->store()
        );
        $this->assertCount(
            1,
            \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null, type: \Galette\Entity\Social::MASTODON)
        );

        $this->preferences->pref_mail_sign = "{ASSO_NAME}\r\n\r\n{ASSO_WEBSITE} - {ASSO_SOCIAL_MASTODON}";
        $this->assertSame(
            "\r\n-- \r\nGalette\r\n\r\nhttps://galette.eu - https://framapiaf.org/@galette",
            $this->preferences->getMailSignature($mail, $this->routeparser)
        );

        $social = new \Galette\Entity\Social($this->zdb);
        $this->assertTrue(
            $social
                ->setType(\Galette\Entity\Social::MASTODON)
                ->setUrl('Galette mastodon URL - the return')
                ->setLinkedMember(id: null)
                ->store()
        );
        $this->assertCount(
            2,
            \Galette\Entity\Social::getListForMember($this->zdb, id_adh: null, type: \Galette\Entity\Social::MASTODON)
        );
        $this->assertSame(
            "\r\n-- \r\nGalette\r\n\r\nhttps://galette.eu - https://framapiaf.org/@galette, Galette mastodon URL - the return",
            $this->preferences->getMailSignature($mail, $this->routeparser)
        );

        $this->preferences->pref_mail_sign = "{NAME}\r\n\r\n{ASSO_LOGO} <a href=\"{WEBSITE}\">our website</a>\r\n{FACEBOOK}\r\n{TWITTER}\r\n{LINKEDIN}\r\n{VIADEO}";
        $logo = new \Galette\Core\Logo();
        $this->assertSame(
            "\r\n-- \r\nGalette\r\n\r\n<img src=\"http:///logo\" width=\"" . $logo->getOptimalWidth() . "\" height=\"" . $logo->getOptimalHeight() . "\" alt=\"\" /> <a href=\"https://galette.eu\">our website</a>",
            $this->preferences->getMailSignature($mail, $this->routeparser)
        );
        $this->assertSame(
            "\r\n-- \r\nGalette\n\n(http:///logo) [our website](https://galette.eu)",
            $this->preferences->getMailSignature($mail, $this->routeparser, as_text: true)
        );
    }

    /**
     * Test a multiline signature is not collapsed in the text version
     */
    public function testGetMultilineMailSignature(): void
    {
        $mail = new PHPMailer();
        $this->preferences->pref_slogan = 'Free your association management!';
        $this->preferences->pref_website = 'https://galette.eu';
        $this->preferences->pref_org_email = 'contact@galette.eu';
        $this->preferences->pref_adresse = 'Somewhere';
        $this->preferences->pref_cp = '00000';
        $this->preferences->pref_ville = 'Anytown';
        $this->preferences->pref_pays = 'FRANCE';
        $this->preferences->pref_mail_sign = "{ASSO_NAME}\r\n{ASSO_SLOGAN}\r\n\r\n"
            . "{ASSO_ADDRESS_MULTI}\r\n\r\n{ASSO_WEBSITE}\r\n{ASSO_EMAIL}";

        $this->assertSame(
            "\r\n-- \r\n"
            . "Galette\n"
            . "Free your association management!\n"
            . "\n"
            . "Galette\n"
            . "Somewhere\n"
            . "00000 Anytown - FRANCE\n"
            . "\n"
            . "https://galette.eu\n"
            . "contact@galette.eu",
            $this->preferences->getMailSignature($mail, $this->routeparser, as_text: true)
        );
    }

    /**
     * Test getLegend
     */
    public function testGetLegend(): void
    {
        $legend = [];
        $this->assertSame(
            //social networks are looked up once
            1,
            $this->countQueries(
                function () use (&$legend): void {
                    $legend = $this->preferences->getLegend();
                },
                PREFIX_DB . \Galette\Entity\Social::TABLE
            )
        );
        $this->assertCount(3, $legend);
        $this->assertIsArray($legend['main']['patterns']);
        $this->assertCount(12, $legend['main']['patterns']);
        $this->assertIsArray($legend['documents']['patterns']);
        $this->assertCount(6, $legend['documents']['patterns']);
        $this->assertIsArray($legend['socials']['patterns']);
        $this->assertCount(10, $legend['socials']['patterns']);
        $this->assertSame(
            [
                'title' => __('Mastodon'),
                'pattern' => '/{ASSO_SOCIAL_MASTODON}/'
            ],
            $legend['socials']['patterns']['asso_social_mastodon']
        );

        $social = new \Galette\Entity\Social($this->zdb);
        $this->assertTrue(
            $social
                ->setType('mynewtype')
                ->setUrl('Galette specific social network URL')
                ->setLinkedMember(id: null)
                ->store()
        );

        $legend = $this->preferences->getLegend();
        $this->assertCount(3, $legend);
        $this->assertIsArray($legend['socials']['patterns']);
        $this->assertCount(11, $legend['socials']['patterns']);
        $this->assertTrue(isset($legend['socials']['patterns']['asso_social_mynewtype']));
        $this->assertSame(
            [
                'title' => 'mynewtype',
                'pattern' => '/{ASSO_SOCIAL_MYNEWTYPE}/'
            ],
            $legend['socials']['patterns']['asso_social_mynewtype']
        );
    }

    /**
     * Test website URL
     */
    public function testWebsiteURL(): void
    {
        $preferences = $this->postedDefaults();

        $post = array_merge($preferences, ['pref_website' => 'https://galette.eu']);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $post = array_merge($preferences, ['pref_website' => 'galette.eu']);
        $this->assertFalse(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertSame(['- Invalid website URL.'], $this->preferences->getErrors());
    }

    /**
     * Test updateTelemetryDate
     */
    public function testUpdateTelemetryDate(): void
    {
        $this->assertSame('', $this->preferences->pref_telemetry_date);
        $this->assertSame('Never', $this->preferences->getTelemetryDate());

        $this->preferences->updateTelemetryDate();
        $this->assertStringStartsWith(date('Y-m-d'), $this->preferences->pref_telemetry_date);
        $this->assertSame($this->preferences->pref_telemetry_date, $this->preferences->getTelemetryDate());
    }

    /**
     * Telemetry is sent unless it has been refused: the settings form changes nothing about it
     */
    public function testTelemetryPreferences(): void
    {
        $this->assertTrue($this->preferences->pref_telemetry_enabled);
        $this->assertSame('', $this->preferences->pref_telemetry_reminder);

        $reminder = new \Safe\DateTime('+1 year');
        $this->assertTrue($this->preferences->updateTelemetryEnabled(enabled: false));
        $this->assertTrue($this->preferences->updateTelemetryReminder($reminder));
        $this->assertFalse($this->preferences->pref_telemetry_enabled);

        //read from database: PostgreSQL gives a false boolean back as "f"
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertFalse($prefs->pref_telemetry_enabled);
        $this->assertSame($reminder->format('Y-m-d H:i:s'), $prefs->pref_telemetry_reminder);

        //the form does not send them; it would not be listened to either
        $this->logSuperAdmin();
        $this->preferences->load();
        foreach ([[], ['pref_telemetry_enabled' => '1', 'pref_telemetry_reminder' => '2020-01-01 00:00:00']] as $sent) {
            $post = array_merge($this->postedDefaults(), ['pref_nom' => 'Galette']);
            unset($post['pref_telemetry_enabled'], $post['pref_telemetry_reminder']);
            $post = array_merge($post, $sent);
            $this->assertTrue(
                $this->preferences->check($post, $this->login),
                implode(' ', $this->preferences->getErrors())
            );
            $this->assertTrue($this->preferences->store());

            $stored = new \Galette\Core\Preferences($this->zdb);
            $this->assertFalse($stored->pref_telemetry_enabled);
            $this->assertSame($reminder->format('Y-m-d H:i:s'), $stored->pref_telemetry_reminder);
        }

        //turned back on
        $this->assertTrue($prefs->updateTelemetryEnabled(enabled: true));
        $this->assertTrue($prefs->updateTelemetryReminder(reminder: null));
        $stored = new \Galette\Core\Preferences($this->zdb);
        $this->assertTrue($stored->pref_telemetry_enabled);
        $this->assertSame('', $stored->pref_telemetry_reminder);
    }

    /**
     * An instance updated from a version that only sent telemetry when asked for sends it as well
     */
    public function testTelemetryOnUpdate(): void
    {
        $delete = $this->zdb->delete(\Galette\Core\Preferences::TABLE);
        $delete->where->in('nom_pref', ['pref_telemetry_enabled', 'pref_telemetry_reminder']);
        $this->zdb->execute($delete);

        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertTrue($prefs->pref_telemetry_enabled);
        $this->assertSame('', $prefs->pref_telemetry_reminder);

        //and the missing rows have been created
        $this->assertTrue((new \Galette\Core\Preferences($this->zdb))->pref_telemetry_enabled);
        $this->assertNotSame('', $this->storedValue('pref_telemetry_enabled'));
        $this->assertSame('', $this->storedValue('pref_telemetry_reminder'));
    }

    /**
     * Test updateRegistrationDate
     */
    public function testUpdateRegistrationDate(): void
    {
        $this->assertSame('', $this->preferences->pref_registration_date);
        $this->assertNull($this->preferences->getRegistrationDate());

        $this->preferences->updateRegistrationDate();
        $this->assertStringStartsWith(date('Y-m-d'), $this->preferences->pref_registration_date);
        $this->assertSame($this->preferences->pref_registration_date, $this->preferences->getRegistrationDate());
    }

    /**
     * Test updateTwoFactorSuspension writes that preference alone
     */
    public function testUpdateTwoFactorSuspension(): void
    {
        $until = time() + 3600;
        try {
            //a pending change elsewhere must not be committed along
            $this->preferences->pref_nom = 'Not stored';
            $this->assertTrue($this->preferences->updateTwoFactorSuspension($until));

            $this->preferences->load();
            $this->assertSame($until, $this->preferences->pref_2fa_suspended_until);
            $this->assertNotSame('Not stored', $this->preferences->pref_nom);

            $this->assertTrue($this->preferences->updateTwoFactorSuspension(0));
            $this->preferences->load();
            $this->assertSame(0, $this->preferences->pref_2fa_suspended_until);
        } finally {
            $this->preferences->load();
        }
    }

    /**
     * Test generateUUID
     */
    public function testGenerateUUID(): void
    {
        $this->assertSame('', $this->preferences->pref_instance_uuid);
        $this->assertSame('', $this->preferences->pref_registration_uuid);
        $uuid = $this->preferences->generateUUID('instance');
        $this->assertMatchesRegularExpression('/^[0-9a-zA-Z]{40}$/', $uuid);
        $this->assertSame($uuid, $this->preferences->pref_instance_uuid);
        $this->assertSame('', $this->preferences->pref_registration_uuid);
    }

    /**
     * Test for required end of membership parameter(s) presence and values
     */
    public function testRequiredEndOfMembership(): void
    {
        $preferences = $this->postedDefaults();

        $post = array_merge($preferences, ['pref_membership_ext' => null, 'pref_beg_membership' => null]);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(['- You must indicate a membership extension or a beginning of membership.'], $this->preferences->getErrors());

        $post = array_merge($preferences, ['pref_membership_ext' => '10', 'pref_beg_membership' => '01/01']);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(['- Default membership extension and beginning of membership are mutually exclusive.'], $this->preferences->getErrors());

        $post = array_merge($preferences, ['pref_membership_ext' => 0, 'pref_beg_membership' => null]);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(['- Invalid number of months of membership extension.'], $this->preferences->getErrors());

        $post = array_merge($preferences, ['pref_membership_ext' => '10', 'pref_beg_membership' => null]);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $post = array_merge($preferences, ['pref_membership_ext' => null, 'pref_beg_membership' => '10']);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(['- Invalid format of beginning of membership.'], $this->preferences->getErrors());

        $post = array_merge($preferences, ['pref_membership_ext' => null, 'pref_beg_membership' => '01/01']);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $post = array_merge($preferences, ['pref_membership_ext' => '10', 'pref_beg_membership' => null, 'pref_membership_offermonths' => -1]);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(['- Invalid number of offered months.'], $this->preferences->getErrors());

        $post = array_merge($preferences, ['pref_membership_ext' => '10', 'pref_beg_membership' => null, 'pref_membership_offermonths' => 2]);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(['- Offering months is only compatible with beginning of membership.'], $this->preferences->getErrors());

        $post = array_merge($preferences, ['pref_membership_ext' => null, 'pref_beg_membership' => '01/01', 'pref_membership_offermonths' => 2]);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $post = array_merge($preferences, ['pref_membership_ext' => '10', 'pref_beg_membership' => null, 'pref_membership_continuity' => -1]);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(['- Invalid number of months late for membership continuity.'], $this->preferences->getErrors());

        $post = array_merge($preferences, ['pref_membership_ext' => null, 'pref_beg_membership' => '01/01', 'pref_membership_continuity' => 2]);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(['- Membership continuity is only compatible with membership extension.'], $this->preferences->getErrors());

        $post = array_merge($preferences, ['pref_membership_ext' => '10', 'pref_beg_membership' => null, 'pref_membership_continuity' => 2]);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
    }

    /**
     * Test email related parameters
     */
    public function testEmailParameters(): void
    {
        $preferences = $this->postedDefaults();

        $post = array_merge($preferences, ['pref_email' => 'notvalid']);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(
            ["- Invalid E-Mail address notvalid (pref_email)"],
            $this->preferences->getErrors()
        );
        $this->expectLogEntry(\Analog\Analog::WARNING, "- Invalid E-Mail address notvalid (pref_email)");

        $post = array_merge($preferences, ['pref_email' => 'email@address.com']);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertSame('email@address.com', $this->preferences->pref_email);

        $post = array_merge($preferences, ['pref_email' => 'email+me@address.com']);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $post = array_merge($preferences, ['pref_email' => 'email-me@address.com']);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $post = array_merge($preferences, ['pref_email' => 'email.me@address.com']);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $post = array_merge($preferences, ['pref_email' => 'email@localhost']);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(
            ["- Invalid E-Mail address email@localhost (pref_email)"],
            $this->preferences->getErrors()
        );
        $this->expectLogEntry(\Analog\Analog::WARNING, "- Invalid E-Mail address email@localhost (pref_email)");

        //can be a coma separated value only for pref_email_newadh
        $post = array_merge($preferences, ['pref_email' => 'email@address.com,another@galette.eu']);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(
            ["- Invalid E-Mail address email@address.com,another@galette.eu (pref_email)"],
            $this->preferences->getErrors()
        );
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            "- Invalid E-Mail address email@address.com,another@galette.eu (pref_email)"
        );


        $post = array_merge($preferences, ['pref_email_newadh' => 'email@address.com,another@galette.eu']);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertSame('email@address.com', $this->preferences->pref_email_newadh);
        $this->assertSame(['email@address.com', 'another@galette.eu'], $this->preferences->vpref_email_newadh);

        $post = array_merge(
            $preferences,
            [
                'pref_mail_method' => \Galette\Core\GaletteMail::METHOD_DISABLED,
                'pref_email_nom' => null,
                'pref_email' => null,
            ]
        );
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $post = array_merge(
            $preferences,
            [
                'pref_mail_method' => \Galette\Core\GaletteMail::METHOD_PHPMAIL,
                'pref_email_nom' => null,
                'pref_email' => null,
            ]
        );
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(
            [
                '- You must indicate a sender name for emails!',
                '- You must indicate an email address Galette should use to send emails!',
            ],
            $this->preferences->getErrors()
        );

        $post = array_merge(
            $preferences,
            [
                'pref_mail_method' => \Galette\Core\GaletteMail::METHOD_DISABLED,
                'pref_email_nom' => 'G@l3tt3',
                'pref_email' => 'test@galette.eu',
            ]
        );
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $post = array_merge(
            $preferences,
            [
                'pref_mail_method' => \Galette\Core\GaletteMail::METHOD_SMTP,
                'pref_email_nom' => 'G@l3tt3',
                'pref_email' => 'test@galette.eu',
            ]
        );
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(
            [
                '- You must indicate the SMTP server you want to use!'
            ],
            $this->preferences->getErrors()
        );

        $post = array_merge(
            $preferences,
            [
                'pref_mail_method' => \Galette\Core\GaletteMail::METHOD_SMTP,
                'pref_email_nom' => 'G@l3tt3',
                'pref_email' => 'test@galette.eu',
                'pref_mail_smtp_host' => 'smtp.galette.eu',
            ]
        );
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $post = array_merge(
            $preferences,
            [
                'pref_mail_method' => \Galette\Core\GaletteMail::METHOD_SMTP,
                'pref_email_nom' => 'G@l3tt3',
                'pref_email' => 'test@galette.eu',
                'pref_mail_smtp_host' => 'smtp.galette.eu',
                'pref_mail_smtp_auth' => 1,
            ]
        );
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(
            [
                '- You must provide a login for SMTP authentication.',
                '- You must provide a password for SMTP authentication.'
            ],
            $this->preferences->getErrors()
        );
    }

    /**
     * A secret is never rendered, so the settings form sends its field back
     * empty. That must neither blank what is held, nor be read as "there is
     * none" by the relation that asks for one -- an instance using SMTP
     * authentication could otherwise not save its settings at all.
     */
    public function testHeldSecretsSurviveASave(): void
    {
        $this->logSuperAdmin();
        $stored_pass = $this->preferences->pref_admin_pass;
        $this->assertNotEmpty($stored_pass);

        $post = array_merge(
            $this->postedDefaults(),
            [
                'pref_mail_method' => \Galette\Core\GaletteMail::METHOD_SMTP,
                'pref_email_nom' => 'G@l3tt3',
                'pref_email' => 'test@galette.eu',
                'pref_mail_smtp_host' => 'smtp.galette.eu',
                'pref_mail_smtp_auth' => 1,
                'pref_mail_smtp_user' => 'galette',
                'pref_mail_smtp_password' => 'sekret',
            ]
        );
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertSame('sekret', $this->preferences->pref_mail_smtp_password);

        //the very same form as the browser sends it back, with every secret
        //field empty
        $post['pref_mail_smtp_password'] = '';
        $post['pref_admin_pass'] = '';
        $post['pref_admin_pass_check'] = '';
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertSame('sekret', $this->preferences->pref_mail_smtp_password);
        $this->assertSame($stored_pass, $this->preferences->pref_admin_pass);

        //a secret actually typed in does get through
        $post['pref_mail_smtp_password'] = 'another';
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertSame('another', $this->preferences->pref_mail_smtp_password);
    }

    /**
     * Read a preference as it is stored
     *
     * @param string $name Preference name
     */
    private function storedValue(string $name): string
    {
        $select = $this->zdb->select(\Galette\Core\Preferences\Storage::TABLE);
        $select->where(['nom_pref' => $name]);
        return (string)self::notNull($this->zdb->execute($select)->current())->val_pref;
    }

    /**
     * Write a preference as it is stored
     *
     * @param string $name  Preference name
     * @param string $value Raw value
     */
    private function storeRawValue(string $name, string $value): void
    {
        $update = $this->zdb->update(\Galette\Core\Preferences\Storage::TABLE);
        $update->set(['val_pref' => $value])->where(['nom_pref' => $name]);
        $this->zdb->execute($update);
    }

    /**
     * A SMTP password provided by the environment is neither asked for nor stored
     */
    public function testProvidedSmtpPassword(): void
    {
        $this->logSuperAdmin();
        $post = array_merge(
            $this->postedDefaults(),
            [
                'pref_mail_method' => \Galette\Core\GaletteMail::METHOD_SMTP,
                'pref_email_nom' => 'G@l3tt3',
                'pref_email' => 'test@galette.eu',
                'pref_mail_smtp_host' => 'smtp.galette.eu',
                'pref_mail_smtp_auth' => 1,
                'pref_mail_smtp_user' => 'galette',
            ]
        );
        //a disabled field is not posted
        unset($post['pref_mail_smtp_password']);

        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertContains(
            '- You must provide a password for SMTP authentication.',
            $this->preferences->getErrors()
        );

        putenv(\Galette\Core\ProvidedSecret::SMTP_PASSWORD . '=provided');
        try {
            $this->assertTrue(
                $this->preferences->check($post, $this->login),
                print_r($this->preferences->getErrors(), return: true)
            );
            $this->assertSame('', $this->preferences->pref_mail_smtp_password);
        } finally {
            putenv(\Galette\Core\ProvidedSecret::SMTP_PASSWORD);
        }
    }

    /**
     * Secrets Galette has to read back are stored encrypted; passwords stay hashed
     */
    public function testSecretsAreStoredEncrypted(): void
    {
        $this->assertTrue(\Galette\Core\PreferencesSchema::isEncrypted('pref_mail_smtp_password'));
        $this->assertTrue(\Galette\Core\PreferencesSchema::isEncrypted('pref_2fa_superadmin_secret'));
        $this->assertFalse(\Galette\Core\PreferencesSchema::isEncrypted('pref_admin_pass'));
        $this->assertFalse(\Galette\Core\PreferencesSchema::isEncrypted('pref_mail_smtp_user'));

        $this->preferences->pref_mail_smtp_password = 'sekret';
        $this->assertTrue($this->preferences->store());

        $stored = $this->storedValue('pref_mail_smtp_password');
        $this->assertTrue(\Galette\Core\SecretBox::isSealed($stored));
        $this->assertStringNotContainsString('sekret', $stored);
        $this->assertSame('sekret', $this->preferences->pref_mail_smtp_password);

        $preferences = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame('sekret', $preferences->pref_mail_smtp_password);

        //an unchanged secret is not encrypted again
        $this->assertTrue($preferences->store(updating: true));
        $this->assertSame($stored, $this->storedValue('pref_mail_smtp_password'));

        //a changed one is
        $preferences->pref_mail_smtp_password = 'another';
        $this->assertTrue($preferences->store(updating: true));
        $this->assertNotSame($stored, $this->storedValue('pref_mail_smtp_password'));
        $this->assertSame('another', (new \Galette\Core\Preferences($this->zdb))->pref_mail_smtp_password);

        //a single value goes through the same path
        $this->logSuperAdmin();
        $this->assertTrue(
            $preferences->setValue('pref_mail_smtp_password', 'single', $this->login),
            print_r($preferences->getErrors(), return: true)
        );
        $this->assertTrue(\Galette\Core\SecretBox::isSealed($this->storedValue('pref_mail_smtp_password')));
        $this->assertSame('single', (new \Galette\Core\Preferences($this->zdb))->pref_mail_smtp_password);

        //the hashed admin password is left as it is
        $this->assertFalse(\Galette\Core\SecretBox::isSealed($this->storedValue('pref_admin_pass')));
    }

    /**
     * A secret stored before encryption existed is still read, and encrypted on the next save
     */
    public function testClearSecretsAreEncryptedOnSave(): void
    {
        $this->storeRawValue('pref_mail_smtp_password', 'legacy');

        $preferences = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame('legacy', $preferences->pref_mail_smtp_password);

        $this->assertTrue($preferences->store(updating: true));
        $this->assertTrue(\Galette\Core\SecretBox::isSealed($this->storedValue('pref_mail_smtp_password')));
        $this->assertSame('legacy', (new \Galette\Core\Preferences($this->zdb))->pref_mail_smtp_password);
    }

    /**
     * A secret that cannot be decrypted reads as empty, and is not lost by a save:
     * it comes back if its key is restored
     */
    public function testUndecryptableSecretIsKept(): void
    {
        $sealed = (new \Galette\Core\SecretBox(GALETTE_CACHE_DIR . 'another.key'))
            ->seal('sekret', 'preferences/pref_mail_smtp_password');
        unlink(GALETTE_CACHE_DIR . 'another.key');
        $this->storeRawValue('pref_mail_smtp_password', $sealed);

        $preferences = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame('', $preferences->pref_mail_smtp_password);
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Secret for preferences/pref_mail_smtp_password cannot be decrypted');

        $this->assertTrue($preferences->store(updating: true));
        $this->assertSame($sealed, $this->storedValue('pref_mail_smtp_password'));

        //entered again, it is encrypted with the current key
        $preferences->pref_mail_smtp_password = 'again';
        $this->assertTrue($preferences->store(updating: true));
        $this->assertSame('again', (new \Galette\Core\Preferences($this->zdb))->pref_mail_smtp_password);
    }

    /**
     * Preferences that cannot encrypt: the key cannot be created
     */
    private function preferencesWithoutKey(): \Galette\Core\Preferences
    {
        $preferences = new \Galette\Core\Preferences($this->zdb);
        $box = new \Galette\Core\SecretBox('/nonexistent-' . $this->seed . '/' . \Galette\Core\SecretBox::KEY_FILE);
        $storage = new \Galette\Core\Preferences\Storage($this->zdb, $box);
        (new \ReflectionProperty($preferences, 'storage'))->setValue($preferences, $storage);
        $this->assertNotNull($storage->readAll());
        return $preferences;
    }

    /**
     * A secret is refused rather than stored in clear
     */
    public function testSecretRefusedWithoutKey(): void
    {
        $this->logSuperAdmin();
        $preferences = $this->preferencesWithoutKey();

        $this->assertFalse($preferences->setValue('pref_mail_smtp_password', 'sekret', $this->login));
        $this->assertStringContainsString('cannot be stored', implode(' ', $preferences->getErrors()));
        $this->assertSame('', $this->storedValue('pref_mail_smtp_password'));

        //other preferences are still saved
        $this->assertTrue(
            $preferences->setValue('pref_nom', 'Without key', $this->login),
            print_r($preferences->getErrors(), return: true)
        );
    }

    /**
     * A secret left in clear by a version that did not encrypt does not prevent
     * saving the other preferences, it is not lost either
     */
    public function testClearSecretKeptWithoutKey(): void
    {
        $this->storeRawValue('pref_mail_smtp_password', 'legacy');
        $this->logSuperAdmin();
        $preferences = $this->preferencesWithoutKey();
        $this->assertSame('legacy', $preferences->pref_mail_smtp_password);

        $this->assertTrue(
            $preferences->setValue('pref_nom', 'Without key', $this->login),
            print_r($preferences->getErrors(), return: true)
        );
        $this->assertSame('legacy', $this->storedValue('pref_mail_smtp_password'));
    }

    /**
     * Same for the secret of a plugin, declared after preferences have been read
     */
    public function testPluginClearSecretKeptWithoutKey(): void
    {
        $name = 'pref_plugin1_token';
        $insert = $this->zdb->insert(\Galette\Core\Preferences::TABLE);
        $insert->values(['nom_pref' => $name, 'val_pref' => 'legacy']);
        $this->zdb->execute($insert);

        $this->logSuperAdmin();
        $preferences = $this->preferencesWithoutKey();
        try {
            \Galette\Core\PreferencesSchema::register(
                'plugin1',
                [
                    $name => [
                        'type' => \Galette\Core\PreferencesSchema::TYPE_STRING,
                        'default' => '',
                        'sensitive' => true
                    ]
                ]
            );
            $this->assertTrue(\Galette\Core\PreferencesSchema::isEncrypted($name));

            $storage = (new \ReflectionProperty($preferences, 'storage'))->getValue($preferences);
            $this->assertTrue($storage->updateMany(['pref_nom' => 'Without key', $name => 'legacy']));
            $this->assertSame('legacy', $this->storedValue($name));
            $this->assertSame('Without key', $this->storedValue('pref_nom'));
        } finally {
            \Galette\Core\PreferencesSchema::unregister('plugin1');
        }
    }

    /**
     * A secret of a plugin is refused as well, telling why
     */
    public function testPluginSecretRefusedWithoutKey(): void
    {
        $this->logSuperAdmin();
        $name = 'pref_plugin1_secret';
        \Galette\Core\PreferencesSchema::register(
            'plugin1',
            [
                $name => [
                    'type' => \Galette\Core\PreferencesSchema::TYPE_STRING,
                    'default' => '',
                    'sensitive' => true
                ]
            ]
        );
        try {
            $preferences = $this->preferencesWithoutKey();
            $this->assertFalse($preferences->setValue($name, 'sekret', $this->login));
            $this->assertStringContainsString('cannot be stored', implode(' ', $preferences->getErrors()));
            $this->assertSame('', $this->storedValue($name));
        } finally {
            \Galette\Core\PreferencesSchema::unregister('plugin1');
        }
    }

    /**
     * Every preference is validated on every save, so the address standing in
     * the way is often in a field the administrator did not touch. The message
     * has to say which one -- the settings page carries four of them.
     */
    public function testInvalidEmailNamesItsPreference(): void
    {
        $preferences = $this->postedDefaults();

        $fields = [
            'pref_email',
            'pref_email_reply_to',
            'pref_email_newadh',
            'pref_org_email',
        ];

        foreach ($fields as $field) {
            $post = array_merge($preferences, [$field => 'admin']);
            $this->assertFalse(
                $this->preferences->check($post, $this->login),
                $field . ' should not accept an address that is not one'
            );
            $this->assertSame(
                ['- Invalid E-Mail address admin (' . $field . ')'],
                $this->preferences->getErrors()
            );
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                '- Invalid E-Mail address admin (' . $field . ')'
            );
        }

        //the one that takes a list names itself as well, once per bad address
        $post = array_merge(
            $preferences,
            ['pref_email_newadh' => 'good@galette.eu,admin,worse@localhost']
        );
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(
            [
                "- Invalid E-Mail address admin (pref_email_newadh)",
                "- Invalid E-Mail address worse@localhost (pref_email_newadh)",
            ],
            $this->preferences->getErrors()
        );
        $this->expectLogEntry(\Analog\Analog::WARNING, "- Invalid E-Mail address admin (pref_email_newadh)");
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            "- Invalid E-Mail address worse@localhost (pref_email_newadh)"
        );

        //and a change to something else is refused along with it, which is how
        //this is met in practice
        $post = array_merge(
            $preferences,
            ['pref_email_reply_to' => 'admin', 'pref_nom' => 'Some association']
        );
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(
            ["- Invalid E-Mail address admin (pref_email_reply_to)"],
            $this->preferences->getErrors()
        );
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            "- Invalid E-Mail address admin (pref_email_reply_to)"
        );
    }

    /**
     * Test for required fields
     */
    public function testRequireds(): void
    {
        $preferences = $this->postedDefaults();

        $count_required = 17;
        $this->assertCount($count_required, $this->preferences->getRequiredFields());

        $post = array_merge($preferences, ['pref_nom' => null]);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(['- Mandatory field pref_nom empty.'], $this->preferences->getErrors());

        $post = array_merge($preferences, ['pref_nom' => 'Galette']);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $this->logSuperAdmin();
        $this->assertCount($count_required, $this->preferences->getRequiredFields());

        $post = array_merge($preferences, ['pref_nom' => null]);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(['- Mandatory field pref_nom empty.'], $this->preferences->getErrors());

        $post = array_merge($preferences, ['pref_nom' => 'Galette']);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
    }

    /**
     * The settings form does not change the superadmin credentials anymore
     *
     * They have their own page, which asks for the current password: a payload
     * carrying them must not get around it.
     */
    public function testSettingsFormIgnoresAdminCredentials(): void
    {
        $this->logSuperAdmin();
        $stored_pass = $this->preferences->pref_admin_pass;

        $post = array_merge(
            $this->postedDefaults(),
            [
                'pref_admin_login' => 'GSuperUser',
                'pref_admin_pass' => 'G@L3tt3',
                'pref_admin_pass_check' => 'another'
            ]
        );
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertSame('admin', $this->preferences->pref_admin_login);
        $this->assertSame($stored_pass, $this->preferences->pref_admin_pass);
    }

    /**
     * Test superadmin password change
     */
    public function testStoreAdminPassword(): void
    {
        $this->logSuperAdmin();
        $stored_pass = $this->preferences->pref_admin_pass;

        //a refused password leaves the login alone, even a valid one
        $this->assertFalse($this->preferences->storeAdminCredentials('GSuperUser', 'abc', $this->login));
        $this->assertSame(
            [
                'Too short (8 characters minimum, 3 found)',
                'Password is too easy to guess',
                'Sequences, like "abc" or "6543", are easy to guess.',
                'Add another word or two, uncommon words are better.'
            ],
            $this->preferences->getErrors()
        );
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame('admin', $prefs->pref_admin_login);
        $this->assertSame($stored_pass, $prefs->pref_admin_pass);
        $this->assertSame('admin', $this->preferences->pref_admin_login);

        //the password must not be the login it goes with
        $this->preferences->pref_password_strength = \Galette\Enums\PasswordStrength::Weak->value;
        $this->assertFalse($this->preferences->storeAdminCredentials('GSuperUser', 'GSuperUser', $this->login));
        $this->assertContains('Do not use any of your personal information as password!', $this->preferences->getErrors());
        $this->preferences->pref_password_strength = \Galette\Enums\PasswordStrength::None->value;

        $this->assertTrue(
            $this->preferences->storeAdminCredentials('GSuperUser', 'an0th3r_s3cr3t', $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame('GSuperUser', $prefs->pref_admin_login);
        $this->assertTrue(password_verify('an0th3r_s3cr3t', $prefs->pref_admin_pass));
        $this->assertTrue(password_verify('an0th3r_s3cr3t', $this->preferences->pref_admin_pass));
    }

    /**
     * Test postal address
     */
    public function testPostalAddress(): void
    {
        $preferences = $this->postedDefaults();

        $post = array_merge($preferences, ['pref_postal_address' => \Galette\Enums\ContactSource::Preferences->value]);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $post = array_merge($preferences, ['pref_postal_address' => \Galette\Enums\ContactSource::StaffMember->value]);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(['You have to select a staff member to retrieve its address'], $this->preferences->getErrors());

        $memberOne = $this->getMemberOne();
        $post = array_merge(
            $preferences,
            [
                'pref_postal_address' => \Galette\Enums\ContactSource::StaffMember->value,
                'pref_postal_staff_member' => $memberOne->id
            ]
        );
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $expected = "DURAND René\nGalette association's Non-member\n66, boulevard De Oliveira\n39 069 Martel - Antarctique";
        $this->assertSame($expected, $this->preferences->getPostalAddress());
    }

    /**
     * Test a stored contact source the enum cannot read
     *
     * Anything but a designated staff member has to fall back on the
     * preferences: reading from a member nobody chose would hand out an
     * arbitrary address.
     */
    public function testCorruptedPostalAddressSource(): void
    {
        $right = 'pref_postal_address';
        $default = \Galette\Core\PreferencesSchema::getDefaults()[$right];

        //what the preferences source yields, to compare against
        $from_prefs = $this->preferences->getPostalAddress();

        //99 is a plain integer, so it survives the cast, and no enum case
        $update = $this->zdb->update(\Galette\Core\Preferences::TABLE);
        $update->set(['val_pref' => 99])->where->equalTo('nom_pref', $right);
        $this->zdb->execute($update);

        try {
            $corrupted = (new \Galette\Core\Preferences($this->zdb))->getPostalAddress();
            $this->assertSame($from_prefs, $corrupted);
        } finally {
            $update = $this->zdb->update(\Galette\Core\Preferences::TABLE);
            $update->set(['val_pref' => $default])->where->equalTo('nom_pref', $right);
            $this->zdb->execute($update);
            $this->preferences->load();
        }
    }

    /**
     * Test phone number
     */
    public function testOrgPhone(): void
    {
        $preferences = $this->postedDefaults();

        $post = array_merge($preferences, ['pref_org_phone' => \Galette\Enums\ContactSource::Preferences->value]);
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $post = array_merge($preferences, ['pref_org_phone' => \Galette\Enums\ContactSource::StaffMember->value]);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(['You have to select a staff member to retrieve its phone number'], $this->preferences->getErrors());

        $post = array_merge($preferences, ['pref_org_phone' => \Galette\Enums\ContactSource::StaffMemberMobile->value]);
        $this->assertFalse($this->preferences->check($post, $this->login));
        $this->assertSame(['You have to select a staff member to retrieve its phone number'], $this->preferences->getErrors());

        $memberOne = $this->getMemberOne();
        $post = array_merge(
            $preferences,
            [
                'pref_org_phone' => \Galette\Enums\ContactSource::StaffMember->value,
                'pref_org_phone_staff_member' => $memberOne->id
            ]
        );
        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $expected = '0439153432';
        $this->assertSame($expected, $this->preferences->getPhoneNumber());
    }

    /**
     * Test for admin login
     */
    public function testAdminLogin(): void
    {
        $stored_pass = $this->preferences->pref_admin_pass;

        //not superadmin, cannot change admin login nor password
        $this->assertFalse($this->preferences->storeAdminCredentials('GSuperUser', '', $this->login));
        $this->assertSame(
            ["You are not allowed to change preference 'pref_admin_login'!"],
            $this->preferences->getErrors()
        );
        $this->assertSame('admin', $this->preferences->pref_admin_login);

        $this->logSuperAdmin();
        foreach (['abc', ''] as $admin_login) {
            $this->assertFalse($this->preferences->storeAdminCredentials($admin_login, '', $this->login));
            $this->assertSame(
                ['- The username must be composed of at least 4 characters!'],
                $this->preferences->getErrors()
            );
        }

        $memberOne = $this->getMemberOne();
        $this->assertFalse($this->preferences->storeAdminCredentials(self::notNull($memberOne->login), '', $this->login));
        $this->assertSame(['- This username is already used by another member !'], $this->preferences->getErrors());
        $this->assertSame('admin', $this->preferences->pref_admin_login);

        //an empty password keeps the current one
        $this->assertTrue(
            $this->preferences->storeAdminCredentials('GSuperUser', '', $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $prefs = new \Galette\Core\Preferences($this->zdb);
        $this->assertSame('GSuperUser', $prefs->pref_admin_login);
        $this->assertSame($stored_pass, $prefs->pref_admin_pass);
    }

    /**
     * Test the superadmin login check runs on the caller's login
     *
     * An instance built by hand has none injected; storeAdminCredentials() is
     * given one and has to use it, or an already taken login would go through.
     */
    public function testAdminLoginCheckedWithoutInjection(): void
    {
        $this->logSuperAdmin();
        $memberOne = $this->getMemberOne();

        $preferences = new \Galette\Core\Preferences($this->zdb);
        $this->assertFalse($preferences->storeAdminCredentials(self::notNull($memberOne->login), '', $this->login));
        $this->assertContains(
            '- This username is already used by another member !',
            $preferences->getErrors()
        );
    }

    /**
     * Test __isset
     */
    public function testIsset(): void
    {
        $this->assertFalse(isset($this->preferences->defaults)); //@phpstan-ignore staticProperty.nonStaticAccess (expected to be false)
        $this->assertFalse(isset($this->preferences->pref_not_exists));
        $this->assertTrue(isset($this->preferences->pref_nom));
        $this->assertTrue(isset($this->preferences->vpref_email_newadh));
        $this->assertTrue(isset($this->preferences->socials));
    }

    /**
     * Test that saving the settings form leaves advanced preferences alone
     *
     * They are not rendered by that form, so the payload never carries them.
     * Blanking them, as any other missing field, would reset them on every
     * save.
     */
    public function testFormSaveKeepsAdvancedPreferences(): void
    {
        $this->logSuperAdmin();

        $this->preferences->pref_session_timeout = 42;
        $this->preferences->pref_x_forwarded_for_index = 2;

        //what the settings form submits: every preference it renders
        $post = [];
        foreach ($this->preferences->getFieldsNames() as $name) {
            if (!\Galette\Core\PreferencesSchema::isAdvanced($name)) {
                $post[$name] = $this->preferences->$name;
            }
        }
        $post['pref_admin_pass'] = '';
        $post['pref_admin_pass_bis'] = '';

        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );

        $this->assertSame(42, $this->preferences->pref_session_timeout);
        $this->assertSame(2, $this->preferences->pref_x_forwarded_for_index);
    }

    /**
     * Test start of current membership period
     */
    public function testMembershipPeriodStart(): void
    {
        $this->setRawPreference('pref_beg_membership', '01/09');
        $this->assertSame(
            '2024-09-01',
            $this->preferences->getMembershipPeriodStart(new \Safe\DateTime('2025-03-15 18:00:00'))?->format('Y-m-d')
        );
        //period begins on reference day
        $this->assertSame(
            '2025-09-01',
            $this->preferences->getMembershipPeriodStart(new \Safe\DateTime('2025-09-01'))?->format('Y-m-d')
        );
        $this->assertSame(
            '2025-08-31',
            $this->preferences->getMembershipPeriodStart(new \Safe\DateTime('2025-08-31'))?->modify('+1 year -1 day')->format('Y-m-d')
        );

        //rolling memberships have no common period
        $this->setRawPreference('pref_beg_membership', '');
        $this->assertNull($this->preferences->getMembershipPeriodStart());
    }

    /**
     * Test membership periods list
     */
    public function testMembershipPeriods(): void
    {
        $now = new \Safe\DateTime('2019-10-15');
        $since = new \Safe\DateTime('2017-05-01');
        $summary = fn(array $periods): array => array_map(
            fn(array $period): string => $period['label'] . ' ' . $period['begin']->format('Y-m-d')
                . ' ' . $period['end']->format('Y-m-d'),
            $periods
        );

        //from date to date
        $this->setRawPreference('pref_beg_membership', '01/09');
        $this->assertSame(
            [
                '2016/2017 2016-09-01 2017-08-31',
                '2017/2018 2017-09-01 2018-08-31',
                '2018/2019 2018-09-01 2019-08-31',
                '2019/2020 2019-09-01 2020-08-31',
            ],
            $summary($this->preferences->getMembershipPeriods($since, $now))
        );

        //periods beginning on January 1st are labelled with their year only
        $this->setRawPreference('pref_beg_membership', '01/01');
        $expected = [
            '2017 2017-01-01 2017-12-31',
            '2018 2018-01-01 2018-12-31',
            '2019 2019-01-01 2019-12-31',
        ];
        $this->assertSame($expected, $summary($this->preferences->getMembershipPeriods($since, $now)));

        //rolling memberships fall back to calendar years
        $this->setRawPreference('pref_beg_membership', '');
        $this->assertSame($expected, $summary($this->preferences->getMembershipPeriods($since, $now)));

        //at least the current period, even from a date to come
        $this->assertSame(
            ['2019 2019-01-01 2019-12-31'],
            $summary($this->preferences->getMembershipPeriods(new \Safe\DateTime('2020-02-01'), $now))
        );
    }

    /**
     * Storing all preferences leaves alone those changed elsewhere meanwhile
     */
    public function testStoreLeavesSwitchesAlone(): void
    {
        $stored = fn(): \Galette\Core\Preferences => new \Galette\Core\Preferences($this->zdb);
        $until = time() + 3600;
        try {
            $this->assertTrue($this->preferences->updateWebhooksEnabled(enabled: true));
            $this->assertTrue($this->preferences->updateApiEnabled(enabled: true));

            //another request, that has loaded preferences already
            $other = $this->container->make(\Galette\Core\Preferences::class);
            $this->assertTrue($this->preferences->updateWebhooksEnabled(enabled: false));
            $this->assertTrue($this->preferences->updateApiEnabled(enabled: false));
            $this->assertTrue($this->preferences->updateTwoFactorSuspension($until));
            $this->assertTrue($other->store());
            $this->assertFalse($stored()->pref_webhooks_enabled);
            $this->assertFalse($stored()->pref_api_enabled);
            $this->assertSame($until, $stored()->pref_2fa_suspended_until);

            //a change is stored, and only once
            $other = $this->container->make(\Galette\Core\Preferences::class);
            $other->pref_webhooks_enabled = true;
            $this->assertTrue($other->store());
            $this->assertTrue($stored()->pref_webhooks_enabled);
            $this->assertTrue($this->preferences->updateWebhooksEnabled(enabled: false));
            $this->assertTrue($other->store());
            $this->assertFalse($stored()->pref_webhooks_enabled);
        } finally {
            $this->preferences->updateWebhooksEnabled(enabled: false);
            $this->preferences->updateApiEnabled(enabled: false);
            $this->preferences->updateTwoFactorSuspension(0);
        }
    }

    /**
     * Test a logo larger than the largest stored size is reduced when it is sent
     */
    public function testLogoSizeFollowsPreferences(): void
    {
        $previous = $this->preferences->pref_picture_max_size;
        $stored = GALETTE_PHOTOS_PATH . 'custom_logo.png';

        try {
            foreach ([[600, [600, 200]], [\Galette\Core\Picture::DEFAULT_MAX_SIZE, [900, 300]]] as [$max, $expected]) {
                $this->preferences->pref_picture_max_size = $max;
                $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.png';
                imagepng(imagecreatetruecolor(900, 300), $source);
                $this->assertTrue($this->preferences->handleLogo(
                    new \Galette\Core\Logo(),
                    new \Slim\Psr7\UploadedFile(
                        fileNameOrStream: $source,
                        name: 'logo.png',
                        size: filesize($source),
                        error: UPLOAD_ERR_OK
                    )
                ));
                [$width, $height] = getimagesize($stored);
                $this->assertSame($expected, [$width, $height]);
            }
        } finally {
            $this->preferences->pref_picture_max_size = $previous;
            $this->assertTrue((new \Galette\Core\Logo())->delete());
        }
    }
}
