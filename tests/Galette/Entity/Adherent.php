<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Entity;

use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Safe\DateTime;

use function Safe\filesize;

/**
 * Adherent tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Adherent extends GaletteTestCase
{
    protected int $seed = 95842354;
    /** @var array<string, bool> */
    private array $default_deps;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->default_deps = [
            'picture'   => true,
            'groups'    => true,
            'dues'      => true,
            'parent'    => false,
            'children'  => false,
            'dynamics'  => false,
            'socials'   => false
        ];

        $this->adh = $this->container->make(\Galette\Entity\Adherent::class);
    }

    /**
     * Test empty member
     */
    public function testEmpty(): void
    {
        $adh = $this->adh;
        $this->assertFalse($adh->isAdmin());
        $this->assertFalse($adh->admin);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Calling property "admin" directly is discouraged.');
        $this->assertFalse($adh->isStaff());
        $this->assertFalse($adh->staff);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Calling property "staff" directly is discouraged.');
        $this->assertFalse($adh->isDueFree());
        $this->assertFalse($adh->due_free);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Calling property "due_free" directly is discouraged.');
        $this->assertFalse($adh->isGroupMember('any'));
        $this->assertFalse($adh->isGroupManager('any'));
        $this->assertFalse($adh->isCompany());
        $this->assertFalse($adh->isMan());
        $this->assertFalse($adh->isWoman());
        $this->assertTrue($adh->isActive());
        $this->assertTrue($adh->active);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Calling property "active" directly is discouraged.');
        $this->assertFalse($adh->isUp2Date());
        $this->assertFalse($adh->appearsInMembersList());
        $this->assertFalse($adh->appears_in_list);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Calling property "appears_in_list" directly is discouraged.');
        $this->assertFalse($adh->duplicate);
        $this->assertFalse($adh->isDuplicate());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Calling property "duplicate" directly is discouraged.');
        $this->assertEquals([], $adh->groups);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Calling property "groups" directly is discouraged.');
        $this->assertEquals([], $adh->getGroups());
        $this->assertEquals([], $adh->managed_groups);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Calling property "managed_groups" directly is discouraged.');
        $this->assertEquals([], $adh->getManagedGroups());

        $this->assertNull($adh->fake_prop); //@phpstan-ignore property.notFound (class handles that)
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Unknown property \'fake_prop\'');

        $this->assertSame($this->default_deps, $adh->deps);
        $this->assertFalse($adh->sendEMail());
        $this->assertSame([], $adh->getErrors());
        $this->assertMatchesRegularExpression('/^Never contributed.+/', $adh->getDues());
    }

    /**
     * Test member load dependencies
     */
    public function testDependencies(): void
    {
        $adh = $this->adh;
        $this->assertSame($this->default_deps, $adh->deps);

        $adh = clone $this->adh;
        $adh->disableAllDeps();
        $expected = [
            'picture'   => false,
            'groups'    => false,
            'dues'      => false,
            'parent'    => false,
            'children'  => false,
            'dynamics'  => false,
            'socials'   => false
        ];
        $this->assertSame($expected, $adh->deps);

        $expected = [
            'picture'   => false,
            'groups'    => false,
            'dues'      => true,
            'parent'    => false,
            'children'  => true,
            'dynamics'  => true,
            'socials'   => true
        ];
        $adh
            ->enableDep('dues')
            ->enableDep('dynamics')
            ->enableDep('children')
            ->enableDep('socials');
        $this->assertSame($expected, $adh->deps);

        $expected = [
            'picture'   => false,
            'groups'    => false,
            'dues'      => true,
            'parent'    => false,
            'children'  => false,
            'dynamics'  => true,
            'socials'   => false
        ];
        $adh->disableDep('children');
        $adh->disableDep('socials');
        $this->assertSame($expected, $adh->deps);

        $adh->disableDep('none')->enableDep('anothernone');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'dependency none does not exists!');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'dependency anothernone does not exists!');
        $this->assertSame($expected, $adh->deps);

        $expected = [
            'picture'   => false,
            'groups'    => false,
            'dues'      => true,
            'parent'    => false,
            'children'  => true,
            'dynamics'  => true,
            'socials'   => false
        ];
        $adh->enableDep('children');
        $this->assertSame($expected, $adh->deps);

        //all deps can be disabled on instanciation
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => null, 'deps' => false]);
        $expected = [
            'picture'   => false,
            'groups'    => false,
            'dues'      => false,
            'parent'    => false,
            'children'  => false,
            'dynamics'  => false,
            'socials'   => false
        ];
        $this->assertSame($expected, $adh->deps);

        //dyanmics deps can be used on instanciation
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => null, 'deps' => ['dynamics' => true]]);
        $expected = [
            'picture'   => true,
            'groups'    => true,
            'dues'      => true,
            'parent'    => false,
            'children'  => false,
            'dynamics'  => true,
            'socials'   => false
        ];
        $this->assertSame($expected, $adh->deps);

        $adh->enableAllDeps();
        $expected = [
            'picture'   => true,
            'groups'    => true,
            'dues'      => true,
            'parent'    => true,
            'children'  => true,
            'dynamics'  => true,
            'socials'   => true
        ];
        $this->assertSame($expected, $adh->deps);
    }

    /**
     * Tests getter
     */
    public function testGetterWException(): void
    {
        $adh = $this->adh;

        $this->expectException('RuntimeException');
        $adh->row_classes; //@phpstan-ignore property.private,expr.resultUnused (just throws an exception)
    }

    /**
     * Test virtual and computed getters not covered elsewhere
     */
    public function testOtherGetters(): void
    {
        $adh = $this->getMemberOne();
        $gender = new \ReflectionProperty($adh, 'gender');
        foreach (
            [
                \Galette\Entity\Adherent::MAN => 'Man',
                \Galette\Entity\Adherent::WOMAN => 'Woman',
                \Galette\Entity\Adherent::NC => 'Unspecified'
            ] as $value => $label
        ) {
            $gender->setValue($adh, $value);
            $this->assertSame($label, $adh->sgender);
        }

        //dues are computed on another instance, to compare with the virtual property
        $fresh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $adh->id]);
        $this->assertNull($fresh->rdue_date);
        $this->assertSame($fresh->getDues(), $adh->contribstatus);

        //a bad date is returned as is
        $creation_date = new \ReflectionProperty($adh, 'creation_date');
        $creation_date->setValue($adh, 'not a date');
        $this->assertSame('not a date', $adh->creation_date);

        //no website has been set
        $this->assertNull($adh->website); //@phpstan-ignore property.notFound
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Calling property "website" directly is deprecated.');
    }

    /**
     * Set dependencies from constructor
     */
    public function testDepsAtConstuct(): void
    {
        $deps = [
            'picture'   => false,
            'groups'    => false,
            'dues'      => false,
            'parent'    => false,
            'children'  => false,
            'dynamics'  => false,
            'socials'   => false
        ];
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => null, 'deps' => $deps]);

        $this->assertSame($deps, $adh->deps);
    }

    /**
     * Test simple member creation
     */
    public function testSimpleMember(): void
    {
        $this->getMemberOne();
        $this->checkMemberOneExpected();

        //load member from db
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id]);
        $this->checkMemberOneExpected($adh);
    }

    /**
     * Test second member creation, a company with another language
     */
    public function testSecondMember(): void
    {
        $this->getMemberTwo();
        $this->checkMemberTwoExpected();

        //load member from db
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id]);
        $this->checkMemberTwoExpected($adh);
    }

    /**
     * Test send email property
     */
    public function testSendEmail(): void
    {
        $this->getMemberOne();
        $this->assertFalse($this->adh->sendEMail());
        $this->adh->setSendmail(send: true);
        $this->assertTrue($this->adh->sendEMail());
    }

    /**
     * Test isset
     */
    public function testIsset(): void
    {
        $this->getMemberOne();

        foreach ($this->adh->getVirtualProperties() as $property) {
            $this->assertTrue(isset($this->adh->{$property}));
        }

        foreach ($this->adh->getForbiddenProperties() as $property) {
            $this->assertFalse(isset($this->adh->{$property}), $property);
        }

        foreach (array_keys($this->adh->getDeprecatedProperties()) as $property) {
            $this->assertTrue(isset($this->adh->{$property}), $property);
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Calling property "' . $property . '" directly is discouraged.');
        }

        $this->assertFalse(isset($this->adh->fake_prop));
        $this->assertTrue(isset($this->adh->name));
    }

    /**
     * Test load form login and email
     */
    public function testLoadForLogin(): void
    {
        $this->getMemberOne();

        $login = $this->adh->login;
        $email = $this->adh->email;

        $this->assertSame($this->adh->getEmail(), $this->adh->email);

        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $login]);
        $this->checkMemberOneExpected($adh);

        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $email]);
        $this->checkMemberOneExpected($adh);
    }

    /**
     * Test password updating
     */
    public function testUpdatePassword(): void
    {
        $this->getMemberOne();

        $this->checkMemberOneExpected();

        $newpass = 'aezrty';
        \Galette\Entity\Adherent::updatePassword($this->zdb, self::notNull($this->adh->id), $newpass);
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id]);
        $pw_checked = password_verify($newpass, (string)$adh->password);
        $this->assertTrue($pw_checked);

        //reset original password
        \Galette\Entity\Adherent::updatePassword($this->zdb, self::notNull($this->adh->id), 'J^B-()f7kWz');
    }

    /**
     * A member created without login nor password - typically from a CSV import
     * that does not carry those columns - gets generated ones. The generated
     * password must be stored hashed, and must not be usable.
     */
    public function testGeneratedCredentialsOnCreation(): void
    {
        $this->logSuperAdmin();

        $data = $this->dataAdherentOne();
        unset($data['login_adh'], $data['mdp_adh'], $data['mdp_adh2']);

        $member = $this->container->make(\Galette\Entity\Adherent::class);
        $this->assertTrue($member->check($data, [], []));
        $this->assertTrue($member->store());

        $stored = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member->id]);
        $this->assertNotEmpty($stored->login);
        $this->assertNotEmpty($stored->password);
        $this->assertSame(
            '$2y$',
            substr((string)$stored->password, 0, 4),
            'Generated password is not stored as a hash: ' . $stored->password
        );
    }

    /**
     * Tests check errors
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCheckErrors(): void
    {
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isAdmin'])
            ->getMock();
        $login->method('isAdmin')->willReturn(true);

        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['current_login' => $login]);

        $data = ['ddn_adh' => 'not a date'];
        $expected = ['- Wrong date format (Y-m-d) for Birth date!'];
        $check = $adh->check($data, [], []);
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        $data = [
            'ddn_adh'       => '',
            'date_crea_adh' => 'not a date'
        ];
        $expected = ['- Wrong date format (Y-m-d) for Creation date!'];
        $check = $adh->check($data, [], []);
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        //reste creation date to its default value
        $data = ['date_crea_adh' => date('Y-m-d')];
        $check = $adh->check($data, [], []);
        $this->assertTrue($check);

        $data = ['email_adh' => 'not an email'];
        $expected = ['- Non-valid E-Mail address! (E-Mail)'];
        $check = $adh->check($data, [], []);
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        $data = ['login_adh' => 'a'];
        $expected = ['- The username must be composed of at least 2 characters!'];
        $check = $adh->check($data, [], []);
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        $data = ['login_adh' => 'login@galette'];
        $expected = ['- The username cannot contain the @ character'];
        $check = $adh->check($data, [], []);
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        $data = [
            'login_adh' => '',
            'mdp_adh'   => 'short',
            'mdp_adh2'  => 'short'
        ];
        $expected = [
            'Too short (8 characters minimum, 5 found)',
            'Password is too easy to guess',
            'Common words are easy to guess.',
            'Add another word or two, uncommon words are better.'
        ];
        $check = $adh->check($data, [], []);
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        $data = ['mdp_adh' => 'mypassword'];
        $expected = ['- The passwords don\'t match!'];
        $check = $adh->check($data, [], []);
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        $data = [
            'mdp_adh'   => 'mypassword',
            'mdp_adh2'  => 'mypasswor'
        ];
        $expected = ['- The passwords don\'t match!'];
        $check = $adh->check($data, [], []);
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isStaff'])
            ->getMock();
        $login->method('isStaff')->willReturn(true);
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['current_login' => $login]);

        $data = ['id_statut' => 256];
        $expected = ['Status #256 does not exists in database.'];
        $check = $adh->check($data, [], []);
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        //tests for group managers
        //test insert failing
        $g1 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $g1->method('getId')->willReturn(1);

        $g2 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $g2->method('getId')->willReturn(2);

        //groups managers must specify a group they manage
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isGroupManager'])
            ->getMock();
        $login->method('isGroupManager')->willReturnCallback(
            fn($gid) => $gid === null || $gid == $g1->getId()
        );
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['current_login' => $login]);

        $data = ['id_statut' => \Galette\Entity\Status::DEFAULT_STATUS];
        $check = $adh->check($data, [], []);
        $expected = ['You have to select a group you own!'];
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        $data = ['groups_adh' => [$g2->getId()]];
        $check = $adh->check($data, [], []);
        $expected = ['You have to select a group you own!'];
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        $data = ['groups_adh' => [$g1->getId()]];
        $check = $adh->check($data, [], []);
        $this->assertTrue($check);

        //staff cannot set admin flag
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isStaff'])
            ->getMock();
        $login->method('isStaff')->willReturn(true);

        //force admin flag to be allowed for everyone
        $fc = $this->getMockBuilder(\Galette\Entity\FieldsConfig::class)
            ->setConstructorArgs([
                $this->zdb,
                \Galette\Entity\Adherent::TABLE,
                $this->members_fields,
                $this->members_fields_cats
            ])
            ->onlyMethods(['getAllowedFields'])
            ->getMock();
        $orig_fields = $fc->getCategorizedFields();
        $fields = [];
        foreach ($orig_fields as $fieldset) {
            foreach ($fieldset as $field) {
                if (\Galette\Entity\FieldsConfig::isColumn($this->members_fields[$field['field_id']])) {
                    $fields[] = $field['field_id'];
                }
            }
        }
        $fc->method('getAllowedFields')->willReturn($fields);
        $this->container->set(\Galette\Entity\FieldsConfig::class, $fc);
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['current_login' => $login]);

        $data = ['bool_admin_adh' => true];
        $exception_thrown = false;
        try {
            $adh->check($data, [], []);
        } catch (\RuntimeException $e) {
            $exception_thrown = true;
            $this->assertSame('No right to store member #', $e->getMessage());
        }
        $this->assertTrue($exception_thrown, 'No exception has been thrown');
        $this->expectLogEntry(\Analog\Analog::CRITICAL, 'Non allowed user  attempting to change member  admin flag');
    }

    /**
     * Test check errors on dates, uniqueness and parents
     */
    public function testCheckMoreErrors(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $adh = $this->container->make(\Galette\Entity\Adherent::class);

        $data = ['ddn_adh' => (new DateTime('+1 year'))->format('Y-m-d')];
        $expected = ['- Birthdate must be set in the past!'];
        $this->assertSame($expected, $adh->check($data, [], []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        $data = ['ddn_adh' => (new DateTime('-250 years'))->format('Y-m-d')];
        $expected = ['- Members must be less than 200 years old (currently 250)!'];
        $this->assertSame($expected, $adh->check($data, [], []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        //a date that does not exist
        $data = ['ddn_adh' => '2020-02-31'];
        $expected = ['- Wrong date format (Y-m-d) for Birth date!'];
        $this->assertSame($expected, $adh->check($data, [], []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        $data = ['ddn_adh' => '', 'email_adh' => $member_one->email];
        $expected = ['- This E-Mail address is already used by another member!'];
        $this->assertSame($expected, $adh->check($data, [], []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        $expected = ['- This username is already in use, please choose another one!'];
        foreach ([$member_one->login, $this->preferences->pref_admin_login] as $login) {
            $data = ['email_adh' => '', 'login_adh' => $login];
            $this->assertSame($expected, $adh->check($data, [], []));
            $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);
        }

        $data = ['login_adh' => '', 'sexe_adh' => '5'];
        $expected = ['Gender 5 does not exists!'];
        $this->assertSame($expected, $adh->check($data, [], []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        //empty boolean, duplication trace
        $data = ['sexe_adh' => '0', 'bool_display_info' => '', 'duplicate' => '1'];
        $this->assertTrue($adh->check($data, [], []));
        $this->assertFalse($adh->appearsInMembersList());
        $this->assertTrue($adh->isDuplicate());

        //an existing member: what the form posted when a member had a single parent is not read
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member_one->id]);
        $this->assertTrue($adh->check(['attach' => '1', 'parent_id' => $member_two->id], [], []));
        $this->assertFalse($adh->hasParent());

        $data = ['parents' => [$member_one->id]];
        $expected = ['A member cannot be its own parent!'];
        $this->assertSame($expected, $adh->check($data, [], []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);
        $this->assertFalse($adh->hasParent());

        //parents are identifiers of members that exist; valid ones are kept
        $data = ['parents' => ['someone', $member_two->id, '', '999999']];
        $expected = [
            'someone is not the identifier of a member, it cannot be a parent!',
            'Member 999999 does not exist, it cannot be a parent!'
        ];
        $this->assertSame($expected, $adh->check($data, [], []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);
        $this->assertSame([$member_two->id], $adh->getParentIds());
    }

    /**
     * Test password check on self subscription
     *
     * The self subscription form shows a captcha instead of the password: only a crafted request posts one.
     */
    public function testCheckSelfSubscriptionPassword(): void
    {
        $adh = $this->container->make(\Galette\Entity\Adherent::class);
        $adh->setSelfMembership();

        $data = ['mdp_adh' => 'my own password', 'mdp_adh2' => 'another one', 'mdp_crypt' => ''];
        $expected = ['Password misrepeated: '];
        $this->assertSame($expected, $adh->check($data, [], []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        //repeated password is not checked
        $adh = $this->container->make(\Galette\Entity\Adherent::class);
        $adh->setSelfMembership();
        $data = ['mdp_adh' => 'my own password', 'mdp_adh2' => 'another one', 'mdp_crypt' => 'any'];
        $this->assertTrue($adh->check($data, [], []));
        $this->assertTrue(password_verify('my own password', self::notNull($adh->password)));
    }

    /**
     * Test a member that cannot be stored
     */
    public function testStoreFailure(): void
    {
        $this->logSuperAdmin();
        $adh = $this->container->make(\Galette\Entity\Adherent::class);
        $data = ['nom_adh' => str_repeat('a', 300)];
        $this->assertTrue($adh->check($data, [], []));

        $exception_thrown = false;
        try {
            $adh->store();
        } catch (\Throwable) {
            $exception_thrown = true;
        }
        $this->assertTrue($exception_thrown, 'No exception has been thrown');
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Query error: INSERT INTO');
        $this->expectLogEntry(\Analog\Analog::ERROR, 'An error occurred storing member #new');
        $this->assertNull($adh->id);

        //MariaDB reports the failed insert as a warning as well
        /** @var \ArrayObject<string, int|string> $warning */
        $warning = new \ArrayObject([
            'Level' => 'Error',
            'Code'  => 1406,
            'Message' => "Data too long for column 'nom_adh' at row 1"
        ]);
        $this->expected_mysql_warnings[] = $warning;
    }

    /**
     * Test a group manager checking their own card
     *
     * @see https://bugs.galette.eu/issues/2032
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCheckOwnCardAsGroupManager(): void
    {
        $this->logSuperAdmin();
        $member = $this->getMemberOne();

        //the group our manager owns; they are not a member of it
        $managed = $this->container->make(\Galette\Entity\Group::class);
        $managed->setName('Managed group');
        $this->assertTrue($managed->store());

        $manager = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isGroupManager'])
            ->getMock();
        $manager->method('isGroupManager')->willReturnCallback(
            fn($gid) => $gid === null || $gid == $managed->getId()
        );
        $member = $this->container->make(\Galette\Entity\Adherent::class, ['current_login' => $manager, 'args' => $member->id]);

        //someone else's card still has to be attached to a group they own
        $expected = ['You have to select a group you own!'];
        $this->assertSame($expected, $member->check([], [], []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        //their own card does not
        $manager->setId(self::notNull($member->id));
        $this->assertTrue($member->check([], [], []));

        //not even when the form posts back the groups they belong to,
        //none of which they own
        $this->assertTrue($member->check(['groups_adh' => ['0|Another group']], [], []));

        $this->cleanMembers();
    }

    /**
     * Test checking admin information
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCheckAdminInfo(): void
    {
        $this->logSuperAdmin();
        $member = $this->getMemberOne();
        $this->assertTrue($member->check(['info_adh' => 'Admin note'], [], []));
        $this->assertTrue($member->store());
        $this->assertSame('Admin note', $member->others_infos_admin);

        //staff can store a card with admin information
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'isStaff'])
            ->getMock();
        $login->method('isLogged')->willReturn(true);
        $login->method('isStaff')->willReturn(true);
        $this->assertFalse($login->isAdmin());
        $member = $this->container->make(\Galette\Entity\Adherent::class, ['current_login' => $login, 'args' => $member->id]);

        $this->assertTrue($member->check([], [], []));
        $this->assertTrue($member->check(['info_adh' => 'Admin note'], [], []));
        $this->assertTrue($member->check(['info_adh' => 'Staff note'], [], []));
        $this->assertSame('Staff note', $member->others_infos_admin);
        $this->assertTrue($member->load(self::notNull($member->id)));

        //force admin information to be allowed for everyone
        $fc = $this->getMockBuilder(\Galette\Entity\FieldsConfig::class)
            ->setConstructorArgs([
                $this->zdb,
                \Galette\Entity\Adherent::TABLE,
                $this->members_fields,
                $this->members_fields_cats
            ])
            ->onlyMethods(['getAllowedFields'])
            ->getMock();
        $fc->method('getAllowedFields')->willReturn(['info_adh']);
        $this->container->set(\Galette\Entity\FieldsConfig::class, $fc);

        //other members cannot change it
        $login = new \Galette\Core\Login($this->zdb, $this->i18n);
        $login->setId(self::notNull($member->id));
        $member = $this->container->make(\Galette\Entity\Adherent::class, ['current_login' => $login, 'args' => $member->id]);
        $this->assertTrue($member->check([], [], []));
        $this->assertTrue($member->check(['info_adh' => 'Admin note'], [], []));

        $exception_thrown = false;
        try {
            $member->check(['info_adh' => 'Member note'], [], []);
        } catch (\RuntimeException $e) {
            $exception_thrown = true;
            $this->assertSame('No right to store member #' . $member->id, $e->getMessage());
        }
        $this->assertTrue($exception_thrown, 'No exception has been thrown');
        $this->assertSame('Admin note', $member->others_infos_admin);
        $this->expectLogEntry(
            \Analog\Analog::CRITICAL,
            sprintf(
                'Non allowed user %1$s attempting to change member %2$s admin information',
                $member->id,
                $member->id
            )
        );

        $this->cleanMembers();
    }

    /**
     * Test member:manage granted on a group cannot give or take staff statuses,
     * and member:grant-admin cannot be granted on a group
     */
    public function testGroupScopedStatusAndAdmin(): void
    {
        $member_two = $this->getMemberTwo();
        $group = $this->logGroupManager();
        $this->assertTrue($group->setMembers([$member_two]));
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['member:edit', 'member:manage', 'member:grant-admin']);

        $fc = $this->getStubBuilder(\Galette\Entity\FieldsConfig::class)
            ->setConstructorArgs([
                $this->zdb,
                \Galette\Entity\Adherent::TABLE,
                $this->members_fields,
                $this->members_fields_cats
            ])
            ->onlyMethods(['getAllowedFields'])
            ->getStub();
        $fc->method('getAllowedFields')->willReturn(['id_statut', 'bool_admin_adh']);
        $this->container->set(\Galette\Entity\FieldsConfig::class, $fc);
        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => (int)$member_two->id]);

        $refused = function (array $values, string $what) use ($member): void {
            $exception_thrown = false;
            try {
                $member->check($values, [], []);
            } catch (\RuntimeException $e) {
                $exception_thrown = true;
                $this->assertSame('No right to store member #' . $member->id, $e->getMessage());
            }
            $this->assertTrue($exception_thrown, 'No exception has been thrown');
            $this->expectLogEntry(
                \Analog\Analog::CRITICAL,
                sprintf(
                    'Non allowed user %1$s attempting to change member %2$s ' . $what,
                    $this->login->id,
                    $member->id
                )
            );
            if ($what === 'status') {
                $this->expectLogEntry(\Analog\Analog::ERROR, 'An error occurred checking status existence');
            }
        };

        //non staff statuses can be changed
        $this->assertTrue($member->check(['id_statut' => '4'], [], []));
        $this->assertSame(4, $member->status);

        //staff statuses, and administrator flag, apply on every member
        $refused(['id_statut' => '1'], 'status');
        $this->assertSame(4, $member->status);
        $refused(['bool_admin_adh' => '1'], 'admin flag');
        $this->assertFalse($member->isAdmin());

        //a staff member cannot be demoted either
        $this->assertTrue($member->store());
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update->set(['id_statut' => 1])->where([\Galette\Entity\Adherent::PK => $member->id]);
        $this->zdb->execute($update);
        $this->assertTrue($member->load((int)$member->id));
        $refused(['id_statut' => '4'], 'status');
        $this->assertSame(1, $member->status);

        $this->login->logOut();
        $this->cleanMembers();
    }

    /**
     * Get the name key stored for a member
     *
     * @param int $id Member identifier
     */
    private function getStoredNameKey(int $id): ?string
    {
        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $select->columns([\Galette\Entity\Adherent::NAME_KEY])->where([\Galette\Entity\Adherent::PK => $id]);
        return $this->zdb->executeRow($select)->{\Galette\Entity\Adherent::NAME_KEY};
    }

    /**
     * Get a new member, not stored, with given values
     *
     * @param array<string, string> $values Values to check
     */
    private function getUnstoredMember(array $values): \Galette\Entity\Adherent
    {
        $member = $this->container->make(\Galette\Entity\Adherent::class);
        $this->assertTrue($member->check($values, [], []));
        return $member;
    }

    /**
     * Test name key is stored, and members with the same name are found
     */
    public function testHomonyms(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $this->assertSame('durand|rene', $this->getStoredNameKey((int)$member_one->id));

        //a member is not its own homonym
        $this->assertSame(['members' => [], 'hidden' => 0], $member_one->findHomonyms());

        $expected = [
            'id' => (int)$member_one->id,
            'name' => 'DURAND René',
            'birthdate' => (new DateTime($mdata['ddn_adh']))->format(__('Y-m-d')),
            'same_birthdate' => false
        ];
        //accents and case do not matter, nor first and last names order
        foreach ([['DURAND', 'rene'], ['René', 'Durand'], ['Du-Rand', 'René']] as [$name, $surname]) {
            $member = $this->getUnstoredMember(['nom_adh' => $name, 'prenom_adh' => $surname]);
            $this->assertSame(['members' => [$expected], 'hidden' => 0], $member->findHomonyms(), $name . ' ' . $surname);
        }

        $member = $this->getUnstoredMember(['nom_adh' => 'Durand', 'prenom_adh' => 'René', 'ddn_adh' => $mdata['ddn_adh']]);
        $this->assertTrue($member->findHomonyms()['members'][0]['same_birthdate']);

        $member = $this->getUnstoredMember(['nom_adh' => 'Durand', 'prenom_adh' => 'Renée']);
        $this->assertSame(['members' => [], 'hidden' => 0], $member->findHomonyms());

        //renaming changes the key
        $this->assertTrue($member_one->check(['prenom_adh' => 'Jean-Noël'], [], []));
        $this->assertTrue($member_one->store());
        $this->assertSame('durand|jeannoel', $this->getStoredNameKey((int)$member_one->id));

        //no name, no key
        $this->assertTrue($member_one->check(['nom_adh' => '', 'prenom_adh' => ''], [], []));
        $this->assertSame(['members' => [], 'hidden' => 0], $member_one->findHomonyms());

        $this->login->logOut();
        $this->cleanMembers();
    }

    /**
     * Test members out of group managers scope are only counted
     */
    public function testHomonymsGroupScope(): void
    {
        $this->logSuperAdmin();
        $outside = $this->createMember([
            'nom_adh' => 'Outside',
            'prenom_adh' => 'Member',
            'login_adh' => 'outside.member' . $this->seed,
            'fingerprint' => 'FAKER' . $this->seed
        ]);
        $this->assertNotNull($outside->id);
        //scope is the one of the login searching
        $inside_homonym = $this->getUnstoredMember(['nom_adh' => 'Hoarau', 'prenom_adh' => 'Lucas']);
        $outside_homonym = $this->getUnstoredMember(['nom_adh' => 'OUTSIDE', 'prenom_adh' => 'member']);
        $this->assertCount(1, $outside_homonym->findHomonyms()['members']);
        $this->login->logOut();

        $member_two = $this->getMemberTwo();
        $group = $this->logGroupManager();
        $this->assertTrue($group->setMembers([$member_two]));

        $homonyms = $inside_homonym->findHomonyms();
        $this->assertSame(0, $homonyms['hidden']);
        $this->assertSame([(int)$member_two->id], array_column($homonyms['members'], 'id'));

        $this->assertSame(['members' => [], 'hidden' => 1], $outside_homonym->findHomonyms());

        //birth date restricted to staff is not shown, nor compared
        $this->assertNotSame('', $homonyms['members'][0]['birthdate']);
        $fields_config = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $fields = $fields_config->getCategorizedFields();
        foreach ($fields as &$category) {
            foreach ($category as &$field) {
                if ($field['field_id'] === 'ddn_adh') {
                    $field['visible'] = \Galette\Entity\FieldsConfig::STAFF;
                }
            }
        }
        unset($category, $field);
        $this->assertTrue($fields_config->setFields($fields));
        $fields_config->load();
        $homonyms = $inside_homonym->findHomonyms();
        $fields_config->installInit();
        $this->assertSame('', $homonyms['members'][0]['birthdate']);
        $this->assertFalse($homonyms['members'][0]['same_birthdate']);

        $this->login->logOut();
        $this->cleanMembers();
    }

    /**
     * Test the birth date old versions stored when unknown is not shown
     */
    public function testHomonymsLegacyBirthdate(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update->set(['ddn_adh' => \Galette\Core\Db::UNSET_DATE])->where([\Galette\Entity\Adherent::PK => $member_one->id]);
        $this->zdb->execute($update);

        $homonyms = $this->getUnstoredMember(['nom_adh' => 'Durand', 'prenom_adh' => 'René'])->findHomonyms();
        $this->assertSame([(int)$member_one->id], array_column($homonyms['members'], 'id'));
        $this->assertSame('', $homonyms['members'][0]['birthdate']);

        $this->login->logOut();
        $this->cleanMembers();
    }

    /**
     * Test picture
     */
    public function testPhoto(): void
    {
        $this->getMemberOne();

        $fakedata = new \Galette\Util\FakeData();
        $this->assertTrue($fakedata->addPhoto($this->adh));
        //Process tries to remove any existing photo

        $this->assertTrue($this->adh->hasPicture());

        //remove photo
        $this->assertTrue($this->adh->getPicture()->delete());
    }

    /**
     * Test canEdit
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCanEdit(): void
    {
        $adh = $this->container->make(\Galette\Entity\Adherent::class);

        //non authorized
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isGroupManager'])
            ->getMock();
        $this->assertFalse($adh->canEdit($login));

        //admin => authorized
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'isAdmin'])
            ->getMock();
        $login->method('isLogged')->willReturn(true);
        $login->method('isAdmin')->willReturn(true);
        $this->assertTrue($adh->canEdit($login));

        //staff => authorized
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'isStaff'])
            ->getMock();
        $login->method('isLogged')->willReturn(true);
        $login->method('isStaff')->willReturn(true);
        $this->assertTrue($adh->canEdit($login));

        //group managers
        $adh = $this->getMockBuilder(\Galette\Entity\Adherent::class)
            ->setConstructorArgs($this->getAdherentConstructorArgs())
            ->onlyMethods(['getGroups'])
            ->getMock();

        $g1 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $g1->method('getId')->willReturn(1);

        $g2 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $g2->method('getId')->willReturn(2);

        $adh->method('getGroups')->willReturn([$g1, $g2]);
        (new \ReflectionProperty(\Galette\Entity\Adherent::class, 'id'))->setValue($adh, 999999);

        $managed = new \ArrayObject();
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'getManagedGroups'])
            ->getMock();
        $login->method('isLogged')->willReturn(true);
        $login->method('getManagedGroups')->willReturnCallback(fn(): array => $managed->getArrayCopy());

        $this->assertFalse($adh->canEdit($login));

        $managed->exchangeArray([$g1->getId()]);
        $this->assertFalse($adh->canEdit($login));

        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:edit');
        $this->assertTrue($adh->canEdit($login));
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:edit'); //reset

        //groups managers cannot edit members of the groups they do not own
        $adh->method('getGroups')->willReturn([$g2]);
        $this->assertFalse($adh->canEdit($login));
    }

    /**
     * Get a login with given rights
     *
     * @param array<string> $rights  Methods that return true
     * @param int[]         $managed Managed groups
     */
    private function getLoginWithRights(array $rights, array $managed = []): \Galette\Core\Login
    {
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'isAdmin', 'isStaff', 'getManagedGroups', 'isGroupManager'])
            ->getMock();
        $login->method('isLogged')->willReturn(true);
        $login->method('isAdmin')->willReturn(in_array('isAdmin', $rights));
        $login->method('isStaff')->willReturn(in_array('isStaff', $rights));
        $login->method('getManagedGroups')->willReturn($managed);
        $login->method('isGroupManager')->willReturnCallback(
            fn($gid) => count($managed) > 0 && ($gid === null || in_array($gid, $managed))
        );
        return $login;
    }

    /**
     * Test canEditCredentials and canDelete depending on ranks, and check of credentials
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCredentials(): void
    {
        $refused = ['- You are not allowed to change the username, the password or the email address of this member.'];

        $this->logSuperAdmin();
        $member = $this->getMemberOne();
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Managed group');
        $this->assertTrue($group->store());
        $this->assertTrue($group->setMembers([$member]));

        $child = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parents'       => [$member->id],
            'login_adh'     => 'child.johny.doe',
            'fingerprint'   => 'FAKER' . $this->seed
        ]);

        $logins = [
            'admin'     => $this->getLoginWithRights(['isAdmin']),
            'staff'     => $this->getLoginWithRights(['isStaff']),
            'manager'   => $this->getLoginWithRights([], [(int)$group->getId()]),
            'self'      => $this->getLoginWithRights([]),
            'other'     => $this->getLoginWithRights([])
        ];
        $logins['self']->setId((int)$member->id);
        $load = fn(string $who, \Galette\Entity\Adherent $adh): \Galette\Entity\Adherent => $this->container->make(
            \Galette\Entity\Adherent::class,
            ['current_login' => $logins[$who], 'args' => $adh->id]
        );

        $ranks = [
            'simple' => [
                ['bool_admin_adh' => '0', 'id_statut' => (string)$member->status],
                ['admin' => true, 'staff' => true, 'manager' => true, 'self' => true, 'other' => false]
            ],
            'staff'  => [
                ['bool_admin_adh' => '0', 'id_statut' => '1'],
                ['admin' => true, 'staff' => true, 'manager' => false, 'self' => true, 'other' => false]
            ],
            'admin'  => [
                ['bool_admin_adh' => '1', 'id_statut' => (string)$member->status],
                ['admin' => true, 'staff' => false, 'manager' => false, 'self' => true, 'other' => false]
            ],
            'admin and staff' => [
                ['bool_admin_adh' => '1', 'id_statut' => '1'],
                ['admin' => true, 'staff' => false, 'manager' => false, 'self' => true, 'other' => false]
            ]
        ];

        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:edit');
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:delete');
        foreach ($ranks as $rank => [$values, $expecteds]) {
            $this->assertTrue($member->check($values, [], []));
            $this->assertTrue($member->store());
            $this->assertTrue($member->load((int)$member->id));
            $stored = [$member->login, $member->email, $member->password];

            foreach ($expecteds as $who => $expected) {
                $message = $who . ' on ' . $rank . ' member';
                $target = $load($who, $member);
                $this->assertSame($expected, $target->canEditCredentials($logins[$who]), $message);
                //members cannot remove themselves
                $this->assertSame($expected && $who !== 'self', $target->canDelete($logins[$who]), $message);
                if ($who === 'other') {
                    //cannot edit member at all
                    continue;
                }

                //stored values are posted back by the form, password is empty
                $unchanged = [
                    'nom_adh'   => 'Changed name',
                    'login_adh' => $member->login,
                    'email_adh' => $member->email,
                    'mdp_adh'   => '',
                    'mdp_adh2'  => ''
                ];
                $this->assertTrue($target->check($unchanged, [], []), $message);
                $this->assertSame('Changed name', $target->name);

                $changes = [
                    ['login_adh' => 'changed.login'],
                    ['email_adh' => 'changed@example.org'],
                    ['mdp_adh' => 'Ch@ng3d-passw0rd', 'mdp_adh2' => 'Ch@ng3d-passw0rd']
                ];
                foreach ($changes as $change) {
                    $target = $load($who, $member);
                    $check = $target->check($change, [], []);
                    if ($expected) {
                        $this->assertTrue($check, $message);
                    } else {
                        $this->assertSame($refused, $check, $message);
                        $this->expectLogEntry(\Analog\Analog::ERROR, $refused[0]);
                        $this->assertSame($stored, [$target->login, $target->email, $target->password], $message);
                    }
                }
            }
        }

        //email address cannot be removed either, and is not reported as missing when it is required
        $this->assertSame($refused, $load('staff', $member)->check(['email_adh' => ''], [], []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $refused[0]);
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update->set(['email_adh' => null])->where([\Galette\Entity\Adherent::PK => $member->id]);
        $this->zdb->execute($update);
        $this->assertTrue($load('staff', $member)->check(['email_adh' => ''], ['email_adh' => true], []));

        //group managers cannot anymore if they are not allowed to edit members
        $this->assertTrue($group->setMembers([$child]));
        $this->assertTrue($load('manager', $child)->canEditCredentials($logins['manager']));
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:edit');
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:delete');
        $this->assertFalse($load('manager', $child)->canEditCredentials($logins['manager']));

        //parents can, unless their child has more rights
        $this->assertTrue($child->canEditCredentials($logins['self']));
        $this->assertTrue($child->check(['id_statut' => '1', 'parents' => [$member->id]], [], []));
        $this->assertTrue($child->store());
        $this->assertTrue($child->load((int)$child->id));
        $this->assertTrue($child->isStaff());
        $this->assertTrue($child->canEdit($logins['self']));
        $this->assertFalse($child->canEditCredentials($logins['self']));

        //there are no credentials yet on a new member
        $this->assertTrue($this->container->make(\Galette\Entity\Adherent::class)->canEditCredentials($logins['staff']));

        $this->cleanMembers();
    }

    /**
     * Test canDelete
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCanDelete(): void
    {
        $adh = $this->container->make(\Galette\Entity\Adherent::class);

        //non authorized
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isGroupManager'])
            ->getMock();
        $this->assertFalse($adh->canDelete($login));

        //admin => authorized
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'isAdmin'])
            ->getMock();
        $login->method('isLogged')->willReturn(true);
        $login->method('isAdmin')->willReturn(true);
        $this->assertTrue($adh->canDelete($login));

        //staff => authorized
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'isStaff'])
            ->getMock();
        $login->method('isLogged')->willReturn(true);
        $login->method('isStaff')->willReturn(true);
        $this->assertTrue($adh->canDelete($login));

        //group managers
        $adh = $this->getMockBuilder(\Galette\Entity\Adherent::class)
            ->setConstructorArgs($this->getAdherentConstructorArgs())
            ->onlyMethods(['getGroups'])
            ->getMock();

        $g1 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $g1->method('getId')->willReturn(1);

        $g2 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $g2->method('getId')->willReturn(2);

        $adh->method('getGroups')->willReturn([$g1, $g2]);
        (new \ReflectionProperty(\Galette\Entity\Adherent::class, 'id'))->setValue($adh, 999999);

        $managed = new \ArrayObject();
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'getManagedGroups'])
            ->getMock();
        $login->method('isLogged')->willReturn(true);
        $login->method('getManagedGroups')->willReturnCallback(fn(): array => $managed->getArrayCopy());

        $this->assertFalse($adh->canDelete($login));

        $managed->exchangeArray([$g1->getId()]);
        $this->assertFalse($adh->canDelete($login));

        //groups managers cannot delete members, even when they can edit them
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:edit');
        $this->assertFalse($adh->canDelete($login));
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:edit'); //reset

        //groups managers cannot edit members of the groups they do not own
        $adh->method('getGroups')->willReturn([$g2]);
        $this->assertFalse($adh->canDelete($login));
    }

    /**
     * Test member duplication
     */
    public function testDuplicate(): void
    {
        $this->getMemberOne();

        $this->checkMemberOneExpected();

        //load member from db
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id]);
        $this->checkMemberOneExpected($adh);

        $adh->setDuplicate();

        $this->assertStringContainsString('Duplicated from', self::notNull($adh->others_infos_admin));
        $this->assertNull($adh->email);
        $this->assertNull($adh->id);
        $this->assertNull($adh->login);
        $this->assertNull($adh->birthdate);
        $this->assertNull($adh->surname);
    }

    /**
     * Test parents
     */
    public function testParents(): void
    {
        $this->getMemberOne();
        $this->checkMemberOneExpected();

        //load member from db
        $parent = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id]);
        $this->checkMemberOneExpected($parent);

        $this->logSuperAdmin();

        $child_data = [
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parents'       => [$parent->id],
            'fingerprint'   => 'FAKER' . $this->seed
        ];
        $child = $this->createMember($child_data);

        $this->assertSame($child_data['nom_adh'], $child->name);
        $this->assertTrue($child->hasParent());
        $this->assertSame([$parent->id], $child->getParentIds());
        $this->assertSame([$parent->id], $child->getStoredParentIds());
        $parents = $child->getParents();
        $this->assertSame([$parent->id], array_keys($parents));
        $this->assertSame($parent->id, $parents[self::notNull($parent->id)]->id);

        //what a member with a single parent had is still there, but should not be used anymore
        $this->assertSame($parent->id, $child->parent_id);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Property "parent_id" is deprecated');
        $this->assertSame($parent->id, self::notNull($child->parent)->id);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Property "parent" is deprecated');

        $parent->hasChildren();
        $this->assertFalse($parent->hasChildren());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Children has not been loaded!');

        $parent = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $parent->id, 'deps' => ['children' => true]]);
        $this->assertTrue($parent->hasChildren());

        //check parent inherited fields
        $this->assertSame(
            [
                'adresse_adh',
                'cp_adh',
                'ville_adh',
                'region_adh',
                'pays_adh',
                'email_adh'
            ],
            $this->adh->getParentFields()
        );
        $this->assertSame($parent->getAddress(), $child->getAddress());
        $this->assertSame($parent->getZipcode(), $child->getZipcode());
        $this->assertSame($parent->getTown(), $child->getTown());
        $this->assertSame($parent->getRegion(), $child->getRegion());
        $this->assertSame($parent->getEmail(), $child->getEmail());

        //set an address to child; to ensure it is not inherited
        $check = $child->check(['adresse_adh' => 'Child address', 'ville_adh' => 'Child town'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($child->store());
        $child = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $child->id, 'deps' => ['parents' => true]]);
        $this->assertNotSame($parent->getAddress(), $child->getAddress(), $parent->getAddress() . '|' . $child->getAddress());
        $this->assertSame('Child address', $child->getAddress());
        $this->assertSame('', $child->getZipcode());
        $this->assertSame('Child town', $child->getTown());
        $this->assertSame('', $child->getRegion());
        $this->assertSame($parent->getEmail(), $child->getEmail()); //still inherited

        //an empty list detaches the member
        $check = $child->check(['parents_sent' => '1'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($child->store());
        $this->assertFalse($child->hasParent());
        $this->assertSame([], $child->getStoredParentIds());
        $this->assertSame(0, $child->parent_id);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Property "parent_id" is deprecated');
        $this->assertNull($child->parent);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Property "parent" is deprecated');

        //parents that are set are not stored yet
        $child->setParents([self::notNull($parent->id)]);
        $this->assertSame([$parent->id], $child->getParentIds());
        $this->assertSame([], $child->getStoredParentIds());
    }

    /**
     * A member may have several parents, all equal
     */
    public function testSeveralParents(): void
    {
        $first = $this->getMemberOne();
        $second = $this->getMemberTwo();

        $this->logSuperAdmin();
        $child = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parents'       => [$second->id, $first->id],
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $cid = self::notNull($child->id);

        $load = fn(int $id, array $deps = []): \Galette\Entity\Adherent => $this->container->make(
            \Galette\Entity\Adherent::class,
            ['args' => $id, 'deps' => $deps]
        );

        //both are parents, and both have the child
        $child = $load($cid, ['parent' => true]);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $child->getParentIds());
        foreach ([$first, $second] as $parent) {
            $parent = $load(self::notNull($parent->id), ['children' => true]);
            $this->assertTrue($parent->hasChildren());
            $this->assertSame([$cid], array_map(fn(\Galette\Entity\Adherent $c): ?int => $c->id, $parent->children));
            $login = new \Galette\Core\Login($this->zdb, $this->i18n);
            $login->setId(self::notNull($parent->id));
            $this->assertTrue($child->isOwnedBy($login));
        }

        //the child takes the email address of the first parent that has one
        $ids = $child->getParentIds();
        $oldest = $load($ids[0]);
        $this->assertSame($oldest->getEmail(), $child->getEmail());
        $this->assertSame($ids[0], $child->getEmailParent()?->id);
        $this->assertNull($oldest->getEmailParent());
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update->set(['email_adh' => ''])->where([\Galette\Entity\Adherent::PK => $ids[0]]);
        $this->zdb->execute($update);
        \Galette\Core\RowsCache::clear();
        $child = $load($cid);
        $this->assertSame($load($ids[1])->getEmail(), $child->getEmail());
        $this->assertNotSame('', $child->getEmail());
        $this->assertSame($ids[1], $child->getEmailParent()?->id);

        //storing the child without posting its parents leaves them as they are
        $this->assertTrue($child->check(['prenom_adh' => 'John'], [], []));
        $this->assertTrue($child->store());
        $this->assertSame($ids, $load($cid)->getParentIds());

        //one parent is removed, the other one is kept
        //a change of parents alone is a change of the member
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update->set(['date_modif_adh' => '2020-01-01'])->where([\Galette\Entity\Adherent::PK => $cid]);
        $this->zdb->execute($update);
        \Galette\Core\RowsCache::clear();
        $child = $load($cid);
        $this->assertSame('2020-01-01', $child->modification_date);
        $this->assertTrue($child->check(['parents_sent' => '1', 'parents' => [$ids[1]]], [], []));
        $this->assertTrue($child->store());
        $this->assertSame([$ids[1]], $load($cid)->getParentIds());
        $this->assertSame(date('Y-m-d'), $load($cid)->modification_date);

        //and added back: the one that was kept is now the oldest
        $child = $load($cid);
        $this->assertTrue($child->check(['parents_sent' => '1', 'parents' => [$ids[0], $ids[1]]], [], []));
        $this->assertSame([$ids[1], $ids[0]], $child->getParentIds());
        $this->assertSame([$ids[1]], $child->getStoredParentIds());
        $this->assertTrue($child->store());
        $this->assertEqualsCanonicalizing($ids, $load($cid)->getParentIds());

        //the parents a list knows are not read again
        $members = $this->container->make(\Galette\Repository\Members::class);
        $listed = [$load($cid), $load(self::notNull($first->id))];
        $members->setListData($listed);
        $delete = $this->zdb->delete(\Galette\Entity\Adherent::PARENTS_TABLE);
        $this->zdb->execute($delete);
        $this->assertEqualsCanonicalizing($ids, $listed[0]->getParentIds());
        $this->assertFalse($listed[1]->hasParent());
        $this->assertFalse($load($cid)->hasParent());
    }

    /**
     * Test what each parent can do: change the member, or only see it
     */
    public function testParentsRights(): void
    {
        $first = $this->getMemberOne();
        $second = $this->getMemberTwo();
        $one = self::notNull($first->id);
        $two = self::notNull($second->id);

        $this->logSuperAdmin();
        $child = $this->createMember([
            'nom_adh'           => 'Doe',
            'prenom_adh'        => 'Johny',
            'parents'           => [$one, $two],
            'parents_rights'    => [$one => '0'],
            'fingerprint'       => 'FAKER' . $this->seed
        ]);
        $cid = self::notNull($child->id);
        $load = fn(): \Galette\Entity\Adherent => $this->container->make(\Galette\Entity\Adherent::class, ['args' => $cid]);
        $data = ['nom_adh' => 'Doe', 'prenom_adh' => 'Johny'];
        $check = function (array $values) use ($load, $data): \Galette\Entity\Adherent {
            $member = $load();
            $this->assertTrue($member->check($values + $data, [], []));
            $this->assertTrue($member->store());
            return $member;
        };
        $login = function (int $id): \Galette\Core\Login {
            $login = new \Galette\Core\Login($this->zdb, $this->i18n);
            $login->setId($id);
            return $login;
        };

        //parents can change the member unless told otherwise
        $child = $load();
        $this->assertSame([$one => false, $two => true], $child->getParentsRights());
        $this->assertSame($child->getParentsRights(), $child->getStoredParentsRights());
        $this->assertSame([$one, $two], $child->getParentIds());

        //both own the member, only one when it is about changing it
        $this->assertTrue($child->isOwnedBy($login($one)));
        $this->assertFalse($child->isOwnedBy($login($one), write: true));
        $this->assertTrue($child->isOwnedBy($login($two)));
        $this->assertTrue($child->isOwnedBy($login($two), write: true));
        $this->login->logOut();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($child->canShow($this->login));
        $this->assertFalse($child->canEdit($this->login));
        $this->assertFalse($child->canEditCredentials($this->login));
        $this->login->logOut();
        $mdata = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($child->canShow($this->login));
        $this->assertTrue($child->canEdit($this->login));
        $this->assertTrue($child->canEditCredentials($this->login));
        $this->login->logOut();
        $this->logSuperAdmin();

        //rights are left as they are when they are not given
        $this->assertSame([$one => false, $two => true], $check([])->getParentsRights());
        $this->assertSame([$one => false, $two => true], $check(['parents_sent' => '1', 'parents' => [$one, $two]])->getParentsRights());
        $this->assertSame([$one => false, $two => true], $load()->getParentsRights());

        //they change without the list of parents
        $child = $check(['parents_rights' => [$one => '1', $two => '0']]);
        $this->assertSame([$one => true, $two => false], $child->getParentsRights());
        $this->assertSame([$one => true, $two => false], $load()->getParentsRights());
        $this->assertSame([$one, $two], $load()->getParentIds());

        //a parent that is not given keeps what it can do
        $this->assertSame([$one => false, $two => false], $check(['parents_rights' => [$one => '0']])->getParentsRights());
        $this->assertSame([$one => false, $two => false], $load()->getParentsRights());
        //someone who is not a parent gets nothing, and what is not a right changes nothing
        $this->assertSame(
            [$one => false, $two => true],
            $check(['parents_rights' => [$two => '1', $cid => '1', 999999 => '1']])->getParentsRights()
        );
        $this->assertSame([$one => false, $two => true], $load()->getParentsRights());
        $this->assertSame([$one => false, $two => true], $check(['parents_rights' => '1'])->getParentsRights());
        $this->assertSame([$one => false, $two => false], $check(['parents_rights' => [$two => 'yes']])->getParentsRights());
        $this->assertSame([$one => false, $two => true], $check(['parents_rights' => [$two => true]])->getParentsRights());
        $this->assertSame([$one => false, $two => true], $load()->getParentsRights());

        //a parent that is attached again can change the member, unless told otherwise
        $this->assertSame([$two => true], $check(['parents_sent' => '1', 'parents' => [$two]])->getParentsRights());
        //links stored in the same second are ordered by parent
        $this->assertEquals([$two => true, $one => true], $check(['parents_sent' => '1', 'parents' => [$two, $one]])->getParentsRights());
        $this->assertSame([$two => true], $check(['parents_sent' => '1', 'parents' => [$two]])->getParentsRights());
        $child = $check(['parents_sent' => '1', 'parents' => [$two, $one], 'parents_rights' => [$one => '0']]);
        $this->assertEqualsCanonicalizing([$one, $two], $child->getParentIds());
        $this->assertEquals([$one => false, $two => true], $load()->getParentsRights());

        //from code: parents can change the member, but those who already could not and those given as read only
        $child = $load();
        $child->setParents([$one, $two]);
        $this->assertTrue($child->store());
        $this->assertEquals([$one => false, $two => true], $load()->getParentsRights());
        $child = $load();
        $child->setParents([$one, $two], readonly: [$two]);
        $this->assertTrue($child->store());
        $this->assertSame([false, false], array_values($load()->getParentsRights()));

        //a change of rights alone dates the member
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update->set(['date_modif_adh' => '2020-01-01'])->where([\Galette\Entity\Adherent::PK => $cid]);
        $this->zdb->execute($update);
        \Galette\Core\RowsCache::clear();
        $this->assertSame('2020-01-01', $load()->modification_date);
        $check(['parents_rights' => [$one => '1']]);
        $this->assertSame(date('Y-m-d'), $load()->modification_date);
    }

    /**
     * Test contact details a member without any takes from its parents
     */
    public function testParentsContactDetails(): void
    {
        $this->logSuperAdmin();
        $cid = self::notNull($this->createChildOfBoth(first_readonly: true)->id);
        $first = $this->getMemberOne();
        $second = $this->getMemberTwo();
        $one = self::notNull($first->id);
        $two = self::notNull($second->id);
        $load = fn(): \Galette\Entity\Adherent => $this->container->make(\Galette\Entity\Adherent::class, ['args' => $cid]);
        $first_address = [
            'address' => $first->address,
            'zipcode' => $first->zipcode,
            'town'    => $first->town,
            'region'  => $first->region,
            'country' => $first->country
        ];
        $second_address = [
            'address' => $second->address,
            'zipcode' => $second->zipcode,
            'town'    => $second->town,
            'region'  => '',
            'country' => ''
        ];
        $this->assertContains('pays_adh', $load()->getParentFields());

        //every parent is written to; only the ones that can change the member when it gives access to its account
        $child = $load();
        $this->assertSame([$first->email => $one, $second->email => $two], $child->getEmailRecipients());
        $this->assertSame([$second->email => $two], $child->getEmailRecipients(editors: true));
        $this->assertSame([$first->email, $second->email], $child->getEmails());
        $this->assertSame([$second->email], $child->getEmails(editors: true));
        $this->assertSame([$first_address, $second_address], $child->getPostalAddresses());

        //where a single value is needed, the parent attached first gives it
        $this->assertSame($first->email, $child->getEmail());
        $this->assertSame($one, $child->getEmailParent()?->id);
        $this->assertSame($first->address, $child->getAddress());
        $this->assertSame($first->country, $child->getCountry());

        //unless a message is written to another one: a parent never gets the address of another
        $child->setContactParent($two);
        $this->assertSame($second->email, $child->getEmail());
        $this->assertSame($second->address, $child->getAddress());
        $this->assertSame($second->zipcode, $child->getZipcode());
        $this->assertSame($second->town, $child->getTown());
        $this->assertSame('', $child->getRegion());
        $this->assertSame('', $child->getCountry());
        $this->assertSame([$second_address], $child->getPostalAddresses());
        $child->setContactParent(parent_id: null);
        $this->assertSame($first->email, $child->getEmail());
        //those who manage the member are told the address of each recipient
        $this->assertSame($first->email, $child->getRecipientLabel((string)$first->email, $one));
        $this->assertSame($second->email, $child->getRecipientLabel((string)$second->email, $two));

        //a parent only sees its own contact details through its child
        $this->login->logOut();
        $mdata = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $child = $load();
        $this->assertSame($second->email, $child->getEmail());
        $this->assertSame($two, $child->getEmailParent()?->id);
        $this->assertSame($second->address, $child->getAddress());
        $this->assertSame([$second_address], $child->getPostalAddresses());
        //messages are still for every parent
        $this->assertSame([$first->email, $second->email], $child->getEmails());
        //the other parent is named, its address is not given
        $this->assertSame($first->sname, $child->getRecipientLabel((string)$first->email, $one));
        $this->assertSame($second->email, $child->getRecipientLabel((string)$second->email, $two));
        $child->setContactParent($one);
        $this->assertSame($first->sname, $child->getRecipientLabel((string)$first->email, $one));
        $child->setContactParent(parent_id: null);
        $this->login->logOut();
        $this->logSuperAdmin();

        //a parent without address gives none, and does not get the one of the other
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update->set(['adresse_adh' => '', 'email_adh' => ''])->where([\Galette\Entity\Adherent::PK => $two]);
        $this->zdb->execute($update);
        $child = $load();
        $this->assertSame([$first->email => $one], $child->getEmailRecipients());
        $this->assertSame([], $child->getEmailRecipients(editors: true));
        $this->assertSame([$first_address], $child->getPostalAddresses());
        $child->setContactParent($two);
        $this->assertSame('', $child->getEmail());
        $this->assertSame('', $child->getAddress());
        $this->assertSame([], $child->getPostalAddresses());

        //a member that has its own contact details does not take any
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update->set(['adresse_adh' => '1, own street', 'email_adh' => 'johny' . $this->seed . '@example.com'])
            ->where([\Galette\Entity\Adherent::PK => $cid]);
        $this->zdb->execute($update);
        $child = $load();
        $this->assertSame(['johny' . $this->seed . '@example.com' => null], $child->getEmailRecipients(editors: true));
        $this->assertSame(['johny' . $this->seed . '@example.com'], $child->getEmails());
        $this->assertCount(1, $child->getPostalAddresses());
        $this->assertSame('1, own street', $child->getPostalAddresses()[0]['address']);
        $this->assertNull($child->getEmailParent());
    }

    /**
     * Members are attached on a single level
     */
    public function testParentsSingleLevel(): void
    {
        $parent = $this->getMemberOne();
        $other = $this->getMemberTwo();

        $this->logSuperAdmin();
        $child = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parents'       => [$parent->id],
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $this->assertSame([$parent->id], $child->getParentIds());

        $load = fn(int $id): \Galette\Entity\Adherent => $this->container->make(
            \Galette\Entity\Adherent::class,
            ['args' => $id]
        );

        //a member other members are attached to cannot be attached
        $member = $load(self::notNull($parent->id));
        $this->assertSame(
            ['A member other members are attached to cannot be attached to another one!'],
            $member->check(['parents' => [$other->id]], [], [])
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a member');
        $this->assertFalse($load(self::notNull($parent->id))->hasParent());

        //a member cannot be attached to an attached member
        $member = $load(self::notNull($other->id));
        $this->assertSame(
            ['A member cannot be attached to a member who is attached to another one!'],
            $member->check(['parents' => [$child->id]], [], [])
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a member');
        $this->assertFalse($load(self::notNull($other->id))->hasParent());

        //nor can an attached member be the parent of a new one
        $member = $this->container->make(\Galette\Entity\Adherent::class);
        $check = $member->check(
            [
                'nom_adh'       => 'Doe',
                'prenom_adh'    => 'Jane',
                'parents'       => [$child->id],
                'fingerprint'   => 'FAKER' . $this->seed
            ],
            [],
            []
        );
        $this->assertSame(['A member cannot be attached to a member who is attached to another one!'], $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a member');

        //nor can whoever adds a child be attached to someone
        $member = $this->container->make(\Galette\Entity\Adherent::class);
        $member->setParents([self::notNull($child->id)]);
        $check = $member->check(['nom_adh' => 'Doe', 'prenom_adh' => 'Jane'], [], []);
        $this->assertSame(['A member cannot be attached to a member who is attached to another one!'], $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a member');
        $this->assertFalse($member->hasParent());

        //an attached member can still be saved, and moved to another parent
        $member = $load(self::notNull($child->id));
        $this->assertTrue($member->check(['parents' => [$parent->id]], [], []));
        $this->assertTrue($member->store());
        $this->assertSame([$parent->id], $load(self::notNull($child->id))->getParentIds());

        $member = $load(self::notNull($child->id));
        $this->assertTrue($member->check(['parents' => [$other->id]], [], []));
        $this->assertTrue($member->store());
        $this->assertSame([$other->id], $load(self::notNull($child->id))->getParentIds());

        //existing chains can still be saved
        $insert = $this->zdb->insert(\Galette\Entity\Adherent::PARENTS_TABLE);
        $insert->values([
            \Galette\Entity\Adherent::PK => $other->id,
            'id_parent' => $parent->id,
            'creation_date' => date('Y-m-d H:i:s')
        ]);
        $this->zdb->execute($insert);

        $member = $load(self::notNull($child->id));
        $this->assertTrue($member->check(['parents' => [$other->id]], [], []));
        $this->assertTrue($member->store());
        $member = $load(self::notNull($other->id));
        $this->assertTrue($member->check(['parents' => [$parent->id]], [], []));
        $this->assertTrue($member->store());
        $this->assertSame([$parent->id], $load(self::notNull($other->id))->getParentIds());
    }

    /**
     * Test children set from their parent
     */
    public function testChildren(): void
    {
        $parent = $this->getMemberOne();
        $other = $this->getMemberTwo();

        $this->logSuperAdmin();
        $first = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $second = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Jenny',
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $pid = self::notNull($parent->id);
        $load = fn(int $id): \Galette\Entity\Adherent => $this->container->make(
            \Galette\Entity\Adherent::class,
            ['args' => $id]
        );

        //children are attached from their parent, and read from both sides
        $member = $load($pid);
        $this->assertSame([], $member->getChildrenIds());
        $this->assertTrue($member->check(['children' => [$first->id, (string)$second->id, '']], [], []));
        $this->assertSame([$first->id, $second->id], $member->getChildrenIds());
        $this->assertSame([], $member->getStoredChildrenIds());
        $this->assertTrue($member->store());
        $this->assertSame([$first->id, $second->id], $member->getStoredChildrenIds());
        $this->assertSame([$pid], $load(self::notNull($first->id))->getParentIds());
        $this->assertSame([$pid], $load(self::notNull($second->id))->getParentIds());
        $member = $this->container->make(\Galette\Entity\Adherent::class)->enableDep('children');
        $this->assertTrue($member->load($pid));
        $this->assertTrue($member->hasChildren());
        $this->assertCount(2, $member->children);

        //a list that is not given changes nothing; an empty one detaches all
        $this->assertTrue($member->check(['nom_adh' => $parent->name], [], []));
        $this->assertTrue($member->store());
        $this->assertSame([$first->id, $second->id], $load($pid)->getChildrenIds());

        //what is not a member is reported, others are kept
        $member = $load($pid);
        $this->assertSame(
            [
                'nope is not the identifier of a member, it cannot be attached!',
                'Member 999999 does not exist, it cannot be attached!',
                'A member cannot be its own parent!'
            ],
            $member->check(['children' => [$second->id, 'nope', 999999, $pid]], [], [])
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a member');
        $this->assertSame([$second->id], $member->getChildrenIds());

        //children loaded with the member follow what is stored
        $member = $this->container->make(\Galette\Entity\Adherent::class)->enableDep('children');
        $this->assertTrue($member->load($pid));
        $this->assertTrue($member->check(['children_sent' => '1', 'children' => [$second->id]], [], []));
        $this->assertTrue($member->store());
        $this->assertCount(1, $member->children);
        $this->assertSame($second->id, $member->children[0]->id);
        $this->assertFalse($load(self::notNull($first->id))->hasParent());

        //a new member is stored along with its children
        $member = $this->container->make(\Galette\Entity\Adherent::class);
        $check = $member->check(
            [
                'nom_adh'       => 'Doe',
                'prenom_adh'    => 'Jane',
                'children'      => [$first->id, $second->id],
                'fingerprint'   => 'FAKER' . $this->seed
            ],
            [],
            []
        );
        $this->assertTrue($check);
        $this->assertTrue($member->store());
        $this->assertSame([$first->id, $second->id], $load(self::notNull($member->id))->getChildrenIds());
        $this->assertSame([$pid, $member->id], $load(self::notNull($second->id))->getParentIds());

        //members are attached on a single level: parents come first when both are given
        $member = $load(self::notNull($other->id));
        $this->assertSame(
            ['A member cannot be attached to a member who is attached to another one!'],
            $member->check(['parents' => [$pid], 'children' => [$first->id]], [], [])
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a member');
        $this->assertSame([$pid], $member->getParentIds());
        $this->assertSame([], $member->getChildrenIds());

        //children that are all detached leave room for parents
        $member = $load($pid);
        $this->assertTrue($member->check(['children_sent' => '1', 'parents' => [$other->id]], [], []));
        $this->assertTrue($member->store());
        $this->assertSame([], $load($pid)->getChildrenIds());
        $this->assertSame([$other->id], $load($pid)->getParentIds());
    }

    /**
     * Links that have only been read are left as they are, and are read back as they are stored
     */
    public function testFamilyLinksOnlyRead(): void
    {
        $first = $this->getMemberOne();
        $second = $this->getMemberTwo();

        $this->logSuperAdmin();
        $child = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parents'       => [$second->id],
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $cid = self::notNull($child->id);
        $load = fn(int $id): \Galette\Entity\Adherent => $this->container->make(
            \Galette\Entity\Adherent::class,
            ['args' => $id]
        );
        $link = function (int $id, int $parent): void {
            $insert = $this->zdb->insert(\Galette\Entity\Adherent::PARENTS_TABLE);
            $insert->values([
                \Galette\Entity\Adherent::PK => $id,
                'id_parent' => $parent,
                'creation_date' => '2026-12-29 10:00:00'
            ]);
            $this->zdb->execute($insert);
        };

        //a parent attached meanwhile, from elsewhere, is kept when the member is stored
        $member = $load($cid);
        $this->assertSame([$second->id], $member->getParentIds());
        $link($cid, self::notNull($first->id));
        $this->assertTrue($member->check(['nom_adh' => 'Doe'], [], []));
        $this->assertTrue($member->store());
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $load($cid)->getParentIds());

        //so are parents a list already knew
        $delete = $this->zdb->delete(\Galette\Entity\Adherent::PARENTS_TABLE);
        $delete->where([\Galette\Entity\Adherent::PK => $cid, 'id_parent' => $first->id]);
        $this->zdb->execute($delete);
        $member = $load($cid)->setListData(is_sponsor: null, manages_groups: false, parents: [(int)$second->id => true]);
        $link($cid, self::notNull($first->id));
        $this->assertTrue($member->store());
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $load($cid)->getParentIds());

        //as well as children
        $other = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Jenny',
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $parent = $load(self::notNull($second->id));
        $this->assertSame([$cid], $parent->getChildrenIds());
        $link(self::notNull($other->id), self::notNull($second->id));
        $this->assertTrue($parent->check(['nom_adh' => $second->name], [], []));
        $this->assertTrue($parent->store());
        $this->assertEqualsCanonicalizing([$cid, $other->id], $load(self::notNull($second->id))->getChildrenIds());

        //links added one after the other are known as they are read back, even within the same second
        $member = $load(self::notNull($other->id));
        $this->assertTrue($member->check(['parents' => [$second->id, $first->id]], [], []));
        $this->assertTrue($member->store());
        $this->assertSame($load(self::notNull($other->id))->getParentIds(), $member->getParentIds());
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $member->getParentIds());
    }

    /**
     * Who manages members of a group only attaches members they manage, to parents they can see
     */
    public function testFamilyLinksScope(): void
    {
        $manager = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->logSuperAdmin();
        $inside = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $outside = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Jenny',
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $this->login->logOut();

        $group = $this->logGroupManager();
        $this->assertTrue($group->setMembers([$member_two, $inside]));
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['member:read', 'member:edit', 'member:manage']);
        $load = fn(int $id): \Galette\Entity\Adherent => $this->container->make(
            \Galette\Entity\Adherent::class,
            ['args' => $id]
        );
        $refused = function (\Galette\Entity\Adherent $member, array $values, array $errors): void {
            $this->assertSame($errors, $member->check($values, [], []));
            $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a member');
        };

        try {
            //parents are picked among members that can be seen
            $member = $load(self::notNull($inside->id));
            $refused(
                $member,
                ['parents' => [$outside->id, 999999]],
                [
                    'You are not allowed to attach a member to member ' . $outside->id . '!',
                    'You are not allowed to attach a member to member 999999!'
                ]
            );
            $this->assertSame([], $member->getParentIds());
            $this->assertTrue($member->check(['parents' => [$member_two->id]], [], []));
            $this->assertTrue($member->store());
            $this->assertSame([$member_two->id], $load(self::notNull($inside->id))->getParentIds());

            //a link gives rights on the child: it has to be a member the manager manages
            $member = $load(self::notNull($member_two->id));
            $refused(
                $member,
                ['children' => [$inside->id, $outside->id]],
                ['You are not allowed to attach member ' . $outside->id . '!']
            );
            $this->assertSame([$inside->id], $member->getChildrenIds());
            $this->assertTrue($member->store());
            $this->assertFalse($load(self::notNull($outside->id))->hasParent());

            //the manager cannot take a member either
            $this->assertTrue($member->check(['children_sent' => '1'], [], []));
            $this->assertTrue($member->store());
            $member = $load(self::notNull($manager->id));
            $this->assertTrue($member->check(['children' => [$outside->id]], [], []));
            $this->assertTrue($member->store());
            $this->assertFalse($load(self::notNull($outside->id))->hasParent());
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MANAGER, ['member:read', 'member:edit', 'member:manage']);
            $this->login->logOut();
        }
    }

    /**
     * Only admins and staff members can attach a member to a parent, or detach it
     */
    public function testParentsRequireStaff(): void
    {
        $parent = $this->getMemberOne();
        $other = $this->getMemberTwo();

        $this->logSuperAdmin();
        $child = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parents'       => [$parent->id],
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $this->assertSame([$parent->id], $child->getParentIds());
        $this->login->logout();

        $load = fn(int $id): \Galette\Entity\Adherent => $this->container->make(
            \Galette\Entity\Adherent::class,
            ['args' => $id]
        );

        //a simple member cannot attach its own card to another member
        $odata = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($odata['login_adh'], $odata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $member = $load(self::notNull($other->id));
        $this->assertTrue($member->check(['parents_sent' => '1', 'parents' => [$parent->id]], [], []));
        $this->assertTrue($member->store());
        $this->assertFalse($load(self::notNull($other->id))->hasParent());

        //nor can it create an attached member
        $member = $this->container->make(\Galette\Entity\Adherent::class);
        $check = $member->check(
            [
                'nom_adh'       => 'Doe',
                'prenom_adh'    => 'Jane',
                'parents'       => [$parent->id],
                'fingerprint'   => 'FAKER' . $this->seed
            ],
            [],
            []
        );
        $this->assertTrue($check);
        $this->assertTrue($member->store());
        $this->assertFalse($load(self::notNull($member->id))->hasParent());
        $this->login->logout();

        //a parent cannot detach its child
        $pdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($pdata['login_adh'], $pdata['mdp_adh']));
        $this->assertFalse($this->login->isStaff());

        $member = $load(self::notNull($child->id));
        $this->assertTrue($member->check(['parents_sent' => '1'], [], []));
        $this->assertTrue($member->store());
        $this->assertSame([$parent->id], $load(self::notNull($child->id))->getParentIds());

        //nor attach it to someone else
        $member = $load(self::notNull($child->id));
        $this->assertTrue($member->check(['parents_sent' => '1', 'parents' => [$parent->id, $other->id]], [], []));
        $this->assertTrue($member->store());
        $this->assertSame([$parent->id], $load(self::notNull($child->id))->getParentIds());
        $this->login->logout();

        //staff members can do both
        $this->logSuperAdmin();
        $member = $load(self::notNull($other->id));
        $this->assertTrue($member->check(['id_statut' => 1], [], []));
        $this->assertTrue($member->store());
        $this->login->logout();

        $this->assertTrue($this->login->login($odata['login_adh'], $odata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $member = $load(self::notNull($child->id));
        $this->assertTrue($member->check(['parents_sent' => '1'], [], []));
        $this->assertTrue($member->store());
        $this->assertFalse($load(self::notNull($child->id))->hasParent());

        $member = $load(self::notNull($child->id));
        $this->assertTrue($member->check(['parents' => [$parent->id]], [], []));
        $this->assertTrue($member->store());
        $this->assertSame([$parent->id], $load(self::notNull($child->id))->getParentIds());
    }

    /**
     * Test XSS/SQL injection
     */
    public function testInjection(): void
    {
        $data = [
            'nom_adh'           => 'Doe',
            'prenom_adh'        => 'Johny <script>console.log("anything");</script>',
            'email_adh'         => 'jdoe@doe.com',
            'login_adh'         => 'jdoe',
            'info_public_adh'   => 'Any <script>console.log("useful");</script> information',
            'fingerprint'       => 'FAKER' . $this->seed
        ] + $this->dataAdherentOne();
        $member = $this->createMember($data);

        $this->assertSame('DOE Johny Console.log("anything");', $member->sfullname);
        $this->assertSame('Any console.log("useful"); information', $member->others_infos);
    }

    /**
     * Test can* methods
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCan(): void
    {
        $this->getMemberOne();
        //load member from db
        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id]);

        $this->assertFalse($member->canShow($this->login));
        $this->assertFalse($member->canCreate($this->login));
        $this->assertFalse($member->canEdit($this->login));
        $this->assertFalse($member->canDelete($this->login));

        //Superadmin can fully change members
        $this->logSuperAdmin();

        $this->assertTrue($member->canShow($this->login));
        $this->assertTrue($member->canCreate($this->login));
        $this->assertTrue($member->canEdit($this->login));
        $this->assertTrue($member->canDelete($this->login));

        //logout
        $this->login->logOut();
        $this->assertFalse($this->login->isLogged());

        //Member can fully change its own information
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isLogged());
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $this->assertTrue($member->canShow($this->login));
        //creating is checked on new members only
        $this->assertFalse($member->canCreate($this->login));
        $this->assertTrue($member->canEdit($this->login));
        //but cannot delete its own card
        $this->assertFalse($member->canDelete($this->login));

        //logout
        $this->login->logOut();
        $this->assertFalse($this->login->isLogged());

        //Another member has no access
        $this->getMemberTwo();
        $mdata = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isLogged());
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $this->assertFalse($member->canShow($this->login));
        $this->assertFalse($member->canCreate($this->login));
        $this->assertFalse($member->canEdit($this->login));
        $this->assertFalse($member->canDelete($this->login));

        //parents can fully change children information
        $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $this->logSuperAdmin();

        $child_data = [
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parents'       => [$member->id],
            'login_adh'     => 'child.johny.doe',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $child = $this->createMember($child_data);
        $cid = self::notNull($child->id);
        $this->login->logOut();

        //load child from db
        $child = $this->container->make(\Galette\Entity\Adherent::class);
        $child->enableDep('parent');
        $this->assertTrue($child->load($cid));

        $this->assertSame($child_data['nom_adh'], $child->name);
        $this->assertSame([$member->id], $child->getParentIds());
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isLogged());
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $this->assertTrue($child->canShow($this->login));
        $this->assertFalse($child->canCreate($this->login));
        $this->assertTrue($child->canEdit($this->login));
        $this->assertFalse($child->canDelete($this->login));

        //logout
        $this->login->logOut();
        $this->assertFalse($this->login->isLogged());

        //tests for group managers
        $adh = $this->getMockBuilder(\Galette\Entity\Adherent::class)
            ->setConstructorArgs($this->getAdherentConstructorArgs())
            ->onlyMethods(['getGroups'])
            ->getMock();

        $g1 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $g1->method('getId')->willReturn(1);

        $g2 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $g2->method('getId')->willReturn(2);

        //groups managers can show members of the groups they own
        $adh->method('getGroups')->willReturn([$g1, $g2]);
        $id = new \ReflectionProperty(\Galette\Entity\Adherent::class, 'id');
        $id->setValue($adh, 999999);

        $managed = new \ArrayObject();
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'getManagedGroups'])
            ->getMock();
        $login->method('isLogged')->willReturn(true);
        $login->method('getManagedGroups')->willReturnCallback(fn(): array => $managed->getArrayCopy());
        $this->assertFalse($adh->canShow($login));

        $managed->exchangeArray([$g1->getId()]);
        $this->assertTrue($adh->canShow($login));

        //groups managers cannot show members of the groups they do not own
        $adh = $this->getMockBuilder(\Galette\Entity\Adherent::class)
            ->setConstructorArgs($this->getAdherentConstructorArgs())
            ->onlyMethods(['getGroups'])
            ->getMock();
        $adh->method('getGroups')->willReturn([$g2]);
        $id->setValue($adh, 999999);
        $this->assertFalse($adh->canShow($login));
    }

    /**
     * Names provider
     *
     * @return array<array{name: string, surname: string, title: int|false, id: int|false, nick: string|false, expected: string}>
     */
    public static function nameCaseProvider(): array
    {
        return [
            [
                'name' => 'Doe',
                'surname' => 'John',
                'title' => false,
                'id' => false,
                'nick' => false,
                'expected' => 'DOE John'
            ],
            [
                'name' => 'Doéè',
                'surname' => 'John',
                'title' => false,
                'id' => false,
                'nick' => false,
                'expected' => 'DOÉÈ John'
            ],
            [
                'name' => 'Doe',
                'surname' => 'John',
                'title' => \Galette\Entity\Title::MR,
                'id' => false,
                'nick' => false,
                'expected' => 'Mr. DOE John'
            ],
            [
                'name' => 'Doe',
                'surname' => 'John',
                'title' => false,
                'id' => false,
                'nick' => 'foo',
                'expected' => 'DOE John (foo)'
            ],
            [
                'name' => 'Doe',
                'surname' => 'John',
                'title' => false,
                'id' => 42,
                'nick' => false,
                'expected' => 'DOE John (42)'
            ],
            [
                'name' => 'Doe',
                'surname' => 'John',
                'title' => \Galette\Entity\Title::MR,
                'id' => 42,
                'nick' => 'foo',
                'expected' => 'Mr. DOE John (foo, 42)'
            ],
        ];
    }

    /**
     * Test getNameWithCase
     *
     * @param string       $name     Name
     * @param string       $surname  Surname
     * @param int|false    $title    Title identifier
     * @param int|false    $id       ID
     * @param string|false $nick     Nick
     * @param string       $expected Expected result
     */
    #[DataProvider('nameCaseProvider')]
    public function testsGetNameWithCase(
        string $name,
        string $surname,
        int|false $title,
        int|false $id,
        string|false $nick,
        string $expected
    ): void {
        if ($title !== false) {
            $title = $this->container->make(\Galette\Entity\Title::class, ['args' => $title]);
        }
        $this->assertSame(
            $expected,
            \Galette\Entity\Adherent::getNameWithCase(
                name: $name,
                surname: $surname,
                title: $title,
                id: $id,
                nick: $nick,
            )
        );
    }

    /**
     * Change member active status
     *
     * @param bool $active Activation status
     */
    private function changeMemberActivation(bool $active): void
    {
        $check = $this->adh->check(['activite_adh' => $active], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($this->adh->store());
        $this->assertTrue($this->adh->load(self::notNull($this->adh->id)));
    }

    /**
     * Test getDueStatus
     */
    public function testGetDueStatus(): void
    {
        $this->logSuperAdmin();
        $now = new DateTime();
        $member = $this->container->make(\Galette\Entity\Adherent::class);
        $this->assertSame(\Galette\Entity\Contribution::STATUS_UNKNOWN, $member->getDueStatus());
        $this->assertMatchesRegularExpression('/^Never contributed.+/', $member->getDues());

        $this->getMemberOne();

        $this->assertTrue($this->adh->isActive());
        $this->assertSame(\Galette\Entity\Contribution::STATUS_NEVER, $this->adh->getDueStatus());

        //non-active members always have OLD due status
        $this->changeMemberActivation(active: false);
        $this->assertSame(\Galette\Entity\Contribution::STATUS_OLD, $this->adh->getDueStatus());
        $this->assertSame('Never contributed', $this->adh->getDues());
        $this->changeMemberActivation(active: true);

        //create a close to be expired contribution
        $due_date = clone $now;
        $due_date->add(new \DateInterval('P30D'));
        $begin_date = clone $due_date;
        $begin_date->add(new \DateInterval('P1D'));
        $begin_date->sub(new \DateInterval('P1Y'));

        $this->cleanContributions();
        $this->createContrib([
            'id_adh'                => $this->adh->id,
            'id_type_cotis'         => 3,
            'montant_cotis'         => '111',
            'type_paiement_cotis'   => '6',
            'info_cotis'            => 'FAKER' . $this->seed,
            'date_fin_cotis'        => $due_date->format('Y-m-d'),
            'date_enreg'            => $begin_date->format('Y-m-d'),
            'date_debut_cotis'      => $begin_date->format('Y-m-d')
        ]);

        //member is up-to-date, close to be expired
        $this->assertTrue($this->adh->load(self::notNull($this->adh->id)));
        $this->assertTrue($this->adh->isActive());
        $this->assertTrue($this->adh->isUp2Date());
        $this->assertSame(\Galette\Entity\Contribution::STATUS_IMPENDING, $this->adh->getDueStatus());
        $this->assertSame(
            '30 days remaining (ending on ' . $due_date->format('Y-m-d') . ')',
            $this->adh->getDues()
        );

        //non-active members always have OLD due status
        $this->changeMemberActivation(active: false);
        $this->assertSame(\Galette\Entity\Contribution::STATUS_OLD, $this->adh->getDueStatus());
        $this->assertSame(
            '30 days remaining (ending on ' . $due_date->format('Y-m-d') . ')',
            $this->adh->getDues()
        );
        $this->changeMemberActivation(active: true);

        //create an expired contribution, 29 days ago
        $due_date = clone $now;
        $due_date->sub(new \DateInterval('P29D'));
        $begin_date = clone $due_date;
        $begin_date->add(new \DateInterval('P1D'));
        $begin_date->sub(new \DateInterval('P1Y'));

        $this->cleanContributions();
        $this->createContrib([
            'id_adh'                => $this->adh->id,
            'id_type_cotis'         => 3,
            'montant_cotis'         => '111',
            'type_paiement_cotis'   => '6',
            'info_cotis'            => 'FAKER' . $this->seed,
            'date_fin_cotis'        => $due_date->format('Y-m-d'),
            'date_enreg'            => $begin_date->format('Y-m-d'),
            'date_debut_cotis'      => $begin_date->format('Y-m-d')
        ]);

        //member is late, but for less than 30 days, no reminder to send
        $this->assertTrue($this->adh->load(self::notNull($this->adh->id)));
        $this->assertTrue($this->adh->isActive());
        $this->assertFalse($this->adh->isUp2Date());
        $this->assertSame(\Galette\Entity\Contribution::STATUS_LATE, $this->adh->getDueStatus());
        $this->assertSame(
            'Late of 29 days (since ' . $due_date->format('Y-m-d') . ')',
            $this->adh->getDues()
        );

        //non-active members always have OLD due status
        $this->changeMemberActivation(active: false);
        $this->assertSame(\Galette\Entity\Contribution::STATUS_OLD, $this->adh->getDueStatus());
        $this->assertSame(
            'No longer member',
            $this->adh->getDues()
        );
        $this->changeMemberActivation(active: true);
        $this->login->logout();
    }

    /**
     * Computing dues does not set a due date for a member who never contributed
     */
    public function testDuesKeepDueDate(): void
    {
        $adh = $this->getMemberOne();
        $this->assertNull($adh->due_date);

        $dues = $adh->getDues();
        $this->assertStringStartsWith('Never contributed', $dues);
        $this->assertNull($adh->due_date);
        $this->assertNull($adh->rdue_date);
        //same result on a second call
        $this->assertSame($dues, $adh->getDues());
        $this->assertSame($dues, $adh->contribstatus);
    }

    /**
     * Test isSponsor
     */
    public function testIsSponsor(): void
    {
        $now = new DateTime();
        $member = $this->container->make(\Galette\Entity\Adherent::class);
        $this->assertSame(\Galette\Entity\Contribution::STATUS_UNKNOWN, $member->getDueStatus());

        $this->getMemberOne();

        $this->assertTrue($this->adh->isActive());
        $this->assertFalse($this->adh->isSponsor());
        $this->assertSame(\Galette\Entity\Contribution::STATUS_NEVER, $this->adh->getDueStatus());

        //create a close to be expired contribution
        $due_date = clone $now;
        $due_date->add(new \DateInterval('P30D'));
        $begin_date = clone $due_date;
        $begin_date->add(new \DateInterval('P1D'));
        $begin_date->sub(new \DateInterval('P1Y'));

        $this->logSuperAdmin();
        $this->cleanContributions();
        $this->createContrib([
            'id_adh'                => $this->adh->id,
            'id_type_cotis'         => 3,
            'montant_cotis'         => '111',
            'type_paiement_cotis'   => '6',
            'info_cotis'            => 'FAKER' . $this->seed,
            'date_fin_cotis'        => $due_date->format('Y-m-d'),
            'date_enreg'            => $begin_date->format('Y-m-d'),
            'date_debut_cotis'      => $begin_date->format('Y-m-d')
        ]);
        $this->login->logout();

        //member is up-to-date, close to be expired - still not sponsor
        $this->assertTrue($this->adh->load(self::notNull($this->adh->id)));
        $this->assertTrue($this->adh->isActive());
        $this->assertTrue($this->adh->isUp2Date());
        $this->assertSame(\Galette\Entity\Contribution::STATUS_IMPENDING, $this->adh->getDueStatus());
        $this->assertFalse($this->adh->isSponsor());

        //create a donation
        $this->logSuperAdmin();
        $this->createContrib([
            'id_adh'                => $this->adh->id,
            'id_type_cotis'         => 5, //donation in money
            'montant_cotis'         => '10',
            'type_paiement_cotis'   => '6',
            'info_cotis'            => 'FAKER' . $this->seed,
            'date_enreg'            => $begin_date->format('Y-m-d'),
            'date_debut_cotis'      => $begin_date->format('Y-m-d')
        ]);
        $this->login->logout();

        $this->assertTrue($this->adh->load(self::notNull($this->adh->id)));
        $this->assertTrue($this->adh->isSponsor());
    }

    /**
     * Test dynamic boolean field uncheck
     * @see https://bugs.galette.eu/issues/1472
     */
    public function testDynamicBooleanUncheck(): void
    {
        $this->logSuperAdmin();
        $delete = $this->zdb->delete(\Galette\Entity\DynamicFieldsHandle::TABLE);
        $this->zdb->execute($delete);

        //new dynamic field, of type boolean.
        $cfield_data = [
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic boolean field',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => \Galette\DynamicFields\DynamicField::BOOLEAN,
            'field_required'    => 0,
            'field_repeat'      => 1
        ];

        $cdf = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $cfield_data['field_type']);

        $stored = $cdf->store($cfield_data);
        $error_detected = $cdf->getErrors();
        $warning_detected = $cdf->getWarnings();
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $cdf->getErrors() + $cdf->getWarnings()
            )
        );
        $this->assertEmpty($error_detected, implode(' ', $cdf->getErrors()));
        $this->assertEmpty($warning_detected, implode(' ', $cdf->getWarnings()));

        //create/load member
        $this->getMemberOne();

        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $dynamics = $adh->getDynamicFields();
        $dfields = $dynamics->getFields();
        $this->assertCount(1, $dfields);
        $dboolean = array_pop($dfields);
        $this->assertSame(
            [
                0 => [
                    'item_id'       => $adh->id,
                    'field_form'    => 'adh',
                    'val_index'     => 1,
                    'field_val'     => '',
                    'is_new'        => true,
                ]
            ],
            $dynamics->getValues(self::notNull($dboolean->getId()))
        );

        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $data = $this->dataAdherentOne() + [
            'info_field_' . $dboolean->getId() . '_1'   => '1'
        ];

        $check = $adh->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $adh->store();
        $this->assertTrue($store);

        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $dynamics = $adh->getDynamicFields();
        $dfields = $dynamics->getFields();
        $this->assertCount(1, $dfields);
        $this->assertArrayHasKey($dboolean->getId(), $dfields);
        $dboolean = $dfields[$dboolean->getId()];
        $this->assertSame(
            [
                0 => [
                    'item_id'       => $adh->id,
                    'field_form'    => 'adh',
                    'val_index'     => 1,
                    'field_val'     => "1",
                ]
            ],
            $dynamics->getValues(self::notNull($dboolean->getId()))
        );

        //remove boolean value
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        //no dynamic boolean means boolean false.
        $data = $this->dataAdherentOne();

        $check = $adh->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $adh->store();
        $this->assertTrue($store);

        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $dynamics = $adh->getDynamicFields();
        $dfields = $dynamics->getFields();
        $this->assertCount(1, $dfields);
        $this->assertArrayHasKey($dboolean->getId(), $dfields);
        $dboolean = $dfields[$dboolean->getId()];
        $this->assertSame(
            [
                0 => [
                    'item_id'       => $adh->id,
                    'field_form'    => 'adh',
                    'val_index'     => 1,
                    'field_val'     => '',
                    'is_new'        => true
                ]
            ],
            $dynamics->getValues(self::notNull($dboolean->getId()))
        );
    }

    /**
     * Test dynamic dates
     * @see https://bugs.galette.eu/issues/1881
     */
    public function testDynamicDates(): void
    {
        $this->logSuperAdmin();
        $delete = $this->zdb->delete(\Galette\Entity\DynamicFieldsHandle::TABLE);
        $this->zdb->execute($delete);

        //new dynamic field, of type date.
        $cfield_data = [
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic date field',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => \Galette\DynamicFields\DynamicField::DATE,
            'field_required'    => 0,
            'field_repeat'      => 1
        ];

        $cdf = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $cfield_data['field_type']);

        $stored = $cdf->store($cfield_data);
        $error_detected = $cdf->getErrors();
        $warning_detected = $cdf->getWarnings();
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $cdf->getErrors() + $cdf->getWarnings()
            )
        );
        $this->assertEmpty($error_detected, implode(' ', $cdf->getErrors()));
        $this->assertEmpty($warning_detected, implode(' ', $cdf->getWarnings()));

        //create/load member
        $this->getMemberOne();

        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $dynamics = $adh->getDynamicFields();
        $dfields = $dynamics->getFields();
        $this->assertCount(1, $dfields);
        $ddate = array_pop($dfields);
        $this->assertSame(
            [
                0 => [
                    'item_id'       => $adh->id,
                    'field_form'    => 'adh',
                    'val_index'     => 1,
                    'field_val'     => '',
                    'is_new'        => true,
                ]
            ],
            $dynamics->getValues(self::notNull($ddate->getId()))
        );

        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $data = $this->dataAdherentOne() + [
            'info_field_' . $ddate->getId() . '_1'   => date('Y-m-d')
        ];

        $check = $adh->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $adh->store();
        $this->assertTrue($store);

        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $dynamics = $adh->getDynamicFields();
        $dfields = $dynamics->getFields();
        $this->assertCount(1, $dfields);
        $this->assertArrayHasKey($ddate->getId(), $dfields);
        $ddate = $dfields[$ddate->getId()];
        $this->assertSame(
            [
                0 => [
                    'item_id'       => $adh->id,
                    'field_form'    => 'adh',
                    'val_index'     => 1,
                    'field_val'     => date('Y-m-d'),
                ]
            ],
            $dynamics->getValues(self::notNull($ddate->getId()))
        );

        //remove date value
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $data = $this->dataAdherentOne() + [
            'info_field_' . $ddate->getId() . '_1'   => ''
        ];

        $check = $adh->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $adh->store();
        $this->assertTrue($store);

        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $dynamics = $adh->getDynamicFields();
        $dfields = $dynamics->getFields();
        $this->assertCount(1, $dfields);
        $this->assertArrayHasKey($ddate->getId(), $dfields);
        $ddate = $dfields[$ddate->getId()];
        $this->assertSame(
            [
                0 => [
                    'item_id'       => $adh->id,
                    'field_form'    => 'adh',
                    'val_index'     => 1,
                    'field_val'     => '',
                    'is_new'        => true
                ]
            ],
            $dynamics->getValues(self::notNull($ddate->getId()))
        );

        //test with wrong date format
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $data = $this->dataAdherentOne() + [
            'info_field_' . $ddate->getId() . '_1'   => date('d/m/Y')
        ];

        $check = $adh->check($data, [], []);
        $this->assertIsArray($check);
        $this->assertContains('- Wrong date format (Y-m-d) for Dynamic date field!', $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, '- Wrong date format (Y-m-d) for Dynamic date field!');

        //test with localized date. Will be stored as default date format (Y-m-d)
        $this->i18n->changeLanguage('fr_FR');
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $data = $this->dataAdherentOne() + [
            'info_field_' . $ddate->getId() . '_1'   => date('d/m/Y')
        ];

        $check = $adh->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $adh->store();
        $this->assertTrue($store);

        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $dynamics = $adh->getDynamicFields();
        $dfields = $dynamics->getFields();
        $this->assertCount(1, $dfields);
        $this->assertArrayHasKey($ddate->getId(), $dfields);
        $ddate = $dfields[$ddate->getId()];
        $this->assertSame(
            [
                0 => [
                    'item_id'       => $adh->id,
                    'field_form'    => 'adh',
                    'val_index'     => 1,
                    'field_val'     => date('Y-m-d'),
                ]
            ],
            $dynamics->getValues(self::notNull($ddate->getId()))
        );

        //still localized, but using raw format is also OK
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $data = $this->dataAdherentOne() + [
            'info_field_' . $ddate->getId() . '_1'   => date('Y-m-d')
        ];

        $check = $adh->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $adh->store();
        $this->assertTrue($store);

        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $dynamics = $adh->getDynamicFields();
        $dfields = $dynamics->getFields();
        $this->assertCount(1, $dfields);
        $this->assertArrayHasKey($ddate->getId(), $dfields);
        $ddate = $dfields[$ddate->getId()];
        $this->assertSame(
            [
                0 => [
                    'item_id'       => $adh->id,
                    'field_form'    => 'adh',
                    'val_index'     => 1,
                    'field_val'     => date('Y-m-d'),
                ]
            ],
            $dynamics->getValues(self::notNull($ddate->getId()))
        );

        $this->i18n->changeLanguage('en_US');

        //test with wrong date should fail
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->adh->id, 'deps' => ['dynamics' => true] + $this->adh->deps]);

        $data = $this->dataAdherentOne() + [
            'info_field_' . $ddate->getId() . '_1'   => '2025-13-13'
        ];

        $check = $adh->check($data, [], []);
        $this->assertIsArray($check);
        $this->assertContains('- Wrong date format (Y-m-d) for Dynamic date field!', $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, '- Wrong date format (Y-m-d) for Dynamic date field!');
    }

    /**
     * Test group membership
     */
    public function testTitle(): void
    {
        $this->getMemberOne();

        //set title
        $check = $this->adh->check(['titre_adh' => \Galette\Entity\Title::MRS], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $this->adh->store();
        $this->assertTrue($store);

        $this->getMemberOne();
        $this->assertSame('Mrs.', $this->adh->stitle);

        //required title, "Not supplied" selected
        $expected = ['- Mandatory field <a href="#titre_adh">Title</a> empty.'];
        foreach (['', '-1'] as $value) {
            $check = $this->adh->check(['titre_adh' => $value], ['titre_adh' => true], []);
            $this->assertSame($expected, $check);
            $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);
        }

        //not required title can be left empty
        $check = $this->adh->check(['titre_adh' => ''], [], []);
        $this->assertTrue($check);
        $this->assertNull($this->adh->title);
    }

    /**
     * Test group membership
     */
    public function testGroupMembership(): void
    {
        $this->logSuperAdmin();

        $adh1 = $this->getMemberOne();
        $adh2 = $this->getMemberTwo();

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$adh2]));

        $g2 = $this->container->make(\Galette\Entity\Group::class);
        $g2->setName('Group 2');
        $this->assertTrue($g2->store());
        $this->assertTrue($g2->setMembers([$adh1, $adh2]));

        //do not load group dependency, to make sure loadGroups() is called
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $adh1->id, 'deps' => ['groups' => false]]);
        $this->assertFalse($adh->isGroupMember(self::notNull($g1->getName())));
        $this->assertTrue($adh->isGroupMember(self::notNull($g2->getName())));
        $this->assertFalse($adh->isGroupManager($g1->getName()));
        $this->assertFalse($adh->isGroupManager($g2->getName()));
        $this->assertFalse($adh->isGroupManager(group_name: null));

        //make member1 admin
        $check = $adh1->check(['bool_admin_adh' => true], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $adh1->store();
        $this->assertTrue($store);

        //do not load group dependency, to make sure loadGroups() is called
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $adh1->id, 'deps' => ['groups' => false]]);
        $this->assertTrue($adh->isAdmin());
        $this->assertFalse($adh->isGroupManager($g1->getName()));
        $this->assertFalse($adh->isGroupManager($g2->getName()));
        $this->assertTrue($adh->isGroupManager(group_name: null));

        //do not load group dependency, to make sure loadGroups() is called
        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $adh2->id, 'deps' => ['groups' => false]]);
        $this->assertFalse($adh->isGroupMember(self::notNull($g1->getName())));
        $this->assertTrue($adh->isGroupMember(self::notNull($g2->getName())));
        $this->assertTrue($adh->isGroupManager($g1->getName()));
        $this->assertFalse($adh->isGroupManager($g2->getName()));
        $this->assertTrue($adh->isGroupManager(group_name: null));

        $this->login->logOut();
    }

    /**
     * Test vCard export
     */
    public function testgetVCard(): void
    {
        $this->logSuperAdmin();

        $adh = $this->getMemberOne();
        $vcard = $adh->getVCard();

        $this->assertSame('DURAND René', (string)$vcard->FN);
        $this->assertSame('meunier.josephine95842354@ledoux.com', (string)$vcard->EMAIL);

        $this->login->logOut();
    }

    /**
     * Test QR codes generation
     */
    public function testGetQrCodes(): void
    {
        $this->logSuperAdmin();

        $adh = $this->getMemberOne();
        $qrcodes = $adh->getQrCodes();

        $this->assertCount(3, $qrcodes);
        $expected_keys = ['vcard', 'email', 'phone'];
        foreach ($expected_keys as $key) {
            $this->assertArrayHasKey($key, $qrcodes);
            $this->assertStringStartsWith('data:image/svg+xml;base64', $qrcodes[$key]->getImage());
        }

        $this->assertSame('DURAND René', $qrcodes['vcard']->getLabel());
        $this->assertSame($this->routeparser->urlFor('memberVCard', ['id' => (string)$adh->id]), $qrcodes['vcard']->getURL());

        $this->assertSame('meunier.josephine95842354@ledoux.com', $qrcodes['email']->getLabel());
        $this->assertSame('mailto:meunier.josephine95842354@ledoux.com', $qrcodes['email']->getURL());

        $this->assertSame('0439153432', $qrcodes['phone']->getLabel());
        $this->assertSame('tel:0439153432', $qrcodes['phone']->getURL());

        $this->login->logOut();
    }

    /**
     * Test there is no empty login possible
     */
    public function testNoEmptyLogin(): void
    {
        $this->logSuperAdmin();
        $adh = $this->getMemberOne();

        $check = $this->adh->check(['login_adh' => ''], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($adh->store());

        $this->assertTrue($adh->load(self::notNull($adh->id)));
        $this->assertNotEmpty($adh->login);
        $this->assertNotEquals($this->dataAdherentOne()['login_adh'], $adh->login);

        $this->login->logOut();
    }

    /**
     * Test a required field the user cannot change is not reported as missing
     */
    public function testRequiredDisabledField(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();

        $expected = ['- Mandatory field <a href="#gpgid">Id GNUpg (GPG)</a> empty.'];
        $check = $this->adh->check([], ['gpgid' => true], []);
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        $check = $this->adh->check([], ['gpgid' => true], ['gpgid']);
        $this->assertTrue($check);

        $this->login->logOut();
    }

    /**
     * Test required picture
     */
    public function testRequiredPicture(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->assertFalse($this->adh->hasPicture());

        $required = ['photo' => true];
        $expected = ['- Mandatory field <a href="#photo_new">Picture</a> empty.'];
        $log = 'Some errors has been thew attempting to edit/store a member';

        //files are not known: not checked
        $this->assertTrue($this->adh->check([], $required, []));

        //no file
        $this->assertSame($expected, $this->adh->check(values: [], required: $required, disabled: [], files: []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $log);

        //picture field cannot be changed
        $this->assertTrue($this->adh->check(values: [], required: $required, disabled: ['photo'], files: []));

        //a failed upload is not a picture
        $files = ['photo' => new \Slim\Psr7\UploadedFile(
            fileNameOrStream: 'php://memory',
            name: 'big.png',
            size: 0,
            error: UPLOAD_ERR_INI_SIZE
        )];
        $this->assertSame($expected, $this->adh->check(values: [], required: $required, disabled: [], files: $files));
        $this->expectLogEntry(\Analog\Analog::ERROR, $log);

        //a picture is sent
        $files = ['photo' => new \Slim\Psr7\UploadedFile(
            fileNameOrStream: GALETTE_TESTS_PATH . '/fixtures/galette_pro.png',
            name: 'galette_pro.png',
            type: 'image/png',
            size: filesize(GALETTE_TESTS_PATH . '/fixtures/galette_pro.png'),
            error: UPLOAD_ERR_OK
        )];
        $this->assertTrue($this->adh->check(values: [], required: $required, disabled: [], files: $files));

        //a picture is stored
        $fakedata = new \Galette\Util\FakeData();
        $this->assertTrue($fakedata->addPhoto($this->adh));
        $this->assertTrue($this->adh->hasPicture());
        $this->assertTrue($this->adh->check(values: [], required: $required, disabled: [], files: []));

        //stored picture is deleted, and not replaced
        $this->assertSame($expected, $this->adh->check(values: ['del_photo' => '1'], required: $required, disabled: [], files: []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $log);

        //stored picture is deleted, and replaced
        $this->assertTrue($this->adh->check(values: ['del_photo' => '1'], required: $required, disabled: [], files: $files));

        $this->assertTrue($this->adh->getPicture()->delete());
        $this->login->logOut();
    }
}
