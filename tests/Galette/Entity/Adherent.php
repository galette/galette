<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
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

        $this->adh = new \Galette\Entity\Adherent($this->zdb);
        $this->adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );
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
        $adh = new \Galette\Entity\Adherent($this->zdb, args: null, deps: false);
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
        $adh = new \Galette\Entity\Adherent($this->zdb, args: null, deps: ['dynamics' => true]);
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

        $adh->enableAllDeps(); // @phpstan-ignore method.resultUnused (no need to use result here)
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
        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            args: null,
            deps: $deps
        );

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
        $adh = new \Galette\Entity\Adherent($this->zdb, $this->adh->id);
        $this->checkMemberOneExpected($adh);
    }

    /**
     * Test send email property
     */
    public function testSendEmail(): void
    {
        $this->getMemberOne();
        $this->assertFalse($this->adh->sendEMail());
        $this->assertInstanceOf(\Galette\Entity\Adherent::class, $this->adh->setSendmail(send: true));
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

        $adh = new \Galette\Entity\Adherent($this->zdb, $login);
        $this->checkMemberOneExpected($adh);

        $adh = new \Galette\Entity\Adherent($this->zdb, $email);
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
        \Galette\Entity\Adherent::updatePassword($this->zdb, $this->adh->id, $newpass);
        $adh = new \Galette\Entity\Adherent($this->zdb, $this->adh->id);
        $pw_checked = password_verify($newpass, (string)$adh->password);
        $this->assertTrue($pw_checked);

        //reset original password
        \Galette\Entity\Adherent::updatePassword($this->zdb, $this->adh->id, 'J^B-()f');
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

        $member = new \Galette\Entity\Adherent($this->zdb);
        $member->setDependencies($this->preferences, $this->members_fields, $this->history);
        $this->assertTrue($member->check($data, [], []));
        $this->assertTrue($member->store());

        $stored = new \Galette\Entity\Adherent($this->zdb, $member->id);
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
        global $login;
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isAdmin'])
            ->getMock();
        $login->method('isAdmin')->willReturn(true);

        $adh = $this->adh;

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
        $expected = ['Too short (6 characters minimum, 5 found)'];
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

        global $login;
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isStaff'])
            ->getMock();
        $login->method('isStaff')->willReturn(true);

        $data = ['id_statut' => 256];
        $expected = ['Status #256 does not exists in database.'];
        $check = $adh->check($data, [], []);
        $this->assertSame($expected, $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        //tests for group managers
        //test insert failing
        $g1 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->onlyMethods(['getId'])
            ->getMock();
        $g1->method('getId')->willReturn(1);

        $g2 = $this->getMockBuilder(\Galette\Entity\Group::class)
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
     * Test a group manager checking their own card
     *
     * @see https://bugs.galette.eu/issues/2032
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCheckOwnCardAsGroupManager(): void
    {
        global $login;

        $this->logSuperAdmin();
        $member = $this->getMemberOne();

        //the group our manager owns; they are not a member of it
        $managed = new \Galette\Entity\Group();
        $managed->setName('Managed group');
        $this->assertTrue($managed->store());

        $manager = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isGroupManager'])
            ->getMock();
        $manager->method('isGroupManager')->willReturnCallback(
            fn($gid) => $gid === null || $gid == $managed->getId()
        );
        $login = $manager;

        //someone else's card still has to be attached to a group they own
        $expected = ['You have to select a group you own!'];
        $this->assertSame($expected, $member->check([], [], []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $expected[0]);

        //their own card does not
        $manager->setId($member->id);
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
        global $login;

        $this->logSuperAdmin();
        $member = $this->getMemberOne();
        $this->assertTrue($member->check(['info_adh' => 'Admin note'], [], []));
        $this->assertTrue($member->store());
        $this->assertSame('Admin note', $member->others_infos_admin);

        //staff can store a card with admin information
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isStaff'])
            ->getMock();
        $login->method('isStaff')->willReturn(true);
        $this->assertFalse($login->isAdmin());

        $this->assertTrue($member->check([], [], []));
        $this->assertTrue($member->check(['info_adh' => 'Admin note'], [], []));
        $this->assertTrue($member->check(['info_adh' => 'Staff note'], [], []));
        $this->assertSame('Staff note', $member->others_infos_admin);
        $this->assertTrue($member->load($member->id));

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
        $login->setId($member->id);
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
     * Test picture
     */
    public function testPhoto(): void
    {
        $this->getMemberOne();

        $fakedata = new \Galette\Util\FakeData();
        $this->assertTrue($fakedata->addPhoto($this->adh));
        //Process tries to remove any existing photo
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Unable to remove picture database entry for ' . $this->adh->id);

        $this->assertTrue($this->adh->hasPicture());

        //remove photo
        $this->assertTrue($this->adh->picture->delete());
    }

    /**
     * Test canEdit
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCanEdit(): void
    {
        $adh = new \Galette\Entity\Adherent($this->zdb);

        //non authorized
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isGroupManager'])
            ->getMock();
        $this->assertFalse($adh->canEdit($login));

        //admin => authorized
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isAdmin'])
            ->getMock();
        $login->method('isAdmin')->willReturn(true);
        $this->assertTrue($adh->canEdit($login));

        //staff => authorized
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isStaff'])
            ->getMock();
        $login->method('isStaff')->willReturn(true);
        $this->assertTrue($adh->canEdit($login));

        //group managers
        $adh = $this->getMockBuilder(\Galette\Entity\Adherent::class)
            ->setConstructorArgs([$this->zdb])
            ->onlyMethods(['getGroups'])
            ->getMock();

        $g1 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->onlyMethods(['getId'])
            ->getMock();
        $g1->method('getId')->willReturn(1);

        $g2 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->onlyMethods(['getId'])
            ->getMock();
        $g2->method('getId')->willReturn(2);

        $adh->method('getGroups')->willReturn([$g1, $g2]);

        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isGroupManager'])
            ->getMock();

        $this->assertFalse($adh->canEdit($login));

        $login->method('isGroupManager')->willReturnCallback(
            fn($gid) => $gid === null || $gid == $g1->getId()
        );
        $this->assertFalse($adh->canEdit($login));

        $this->preferences->pref_bool_groupsmanagers_edit_member = true;
        $this->assertTrue($adh->canEdit($login));
        $this->preferences->pref_bool_groupsmanagers_edit_member = false; //reset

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
            ->onlyMethods(['isAdmin', 'isStaff', 'isGroupManager'])
            ->getMock();
        $login->method('isAdmin')->willReturn(in_array('isAdmin', $rights));
        $login->method('isStaff')->willReturn(in_array('isStaff', $rights));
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
        global $login;

        $refused = ['- You are not allowed to change the username, the password or the email address of this member.'];

        $this->logSuperAdmin();
        $member = $this->getMemberOne();
        $group = new \Galette\Entity\Group();
        $group->setName('Managed group');
        $this->assertTrue($group->store());
        $this->assertTrue($group->setMembers([$member]));

        $child = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parent_id'     => $member->id,
            'attach'        => true,
            'login_adh'     => 'child.johny.doe',
            'fingerprint'   => 'FAKER' . $this->seed
        ]);

        $logins = [
            'admin'     => $this->getLoginWithRights(['isAdmin']),
            'staff'     => $this->getLoginWithRights(['isStaff']),
            'manager'   => $this->getLoginWithRights([], [$group->getId()]),
            'self'      => $this->getLoginWithRights([]),
            'other'     => $this->getLoginWithRights([])
        ];
        $logins['self']->setId($member->id);
        $superadmin = $login;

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

        $this->preferences->pref_bool_groupsmanagers_edit_member = true;
        foreach ($ranks as $rank => [$values, $expecteds]) {
            $login = $superadmin;
            $this->assertTrue($member->check($values, [], []));
            $this->assertTrue($member->store());
            $this->assertTrue($member->load($member->id));
            $stored = [$member->login, $member->email, $member->password];

            foreach ($expecteds as $who => $expected) {
                $message = $who . ' on ' . $rank . ' member';
                $login = $logins[$who];
                $this->assertSame($expected, $member->canEditCredentials($login), $message);
                if ($who !== 'self') {
                    //rights of this one are not those of the member
                    $this->assertSame($expected, $member->canDelete($login), $message);
                }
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
                $this->assertTrue($member->check($unchanged, [], []), $message);
                $this->assertSame('Changed name', $member->name);
                $this->assertTrue($member->load($member->id));

                $changes = [
                    ['login_adh' => 'changed.login'],
                    ['email_adh' => 'changed@example.org'],
                    ['mdp_adh' => 'Ch@ng3d-passw0rd', 'mdp_adh2' => 'Ch@ng3d-passw0rd']
                ];
                foreach ($changes as $change) {
                    $check = $member->check($change, [], []);
                    if ($expected) {
                        $this->assertTrue($check, $message);
                    } else {
                        $this->assertSame($refused, $check, $message);
                        $this->expectLogEntry(\Analog\Analog::ERROR, $refused[0]);
                        $this->assertSame($stored, [$member->login, $member->email, $member->password], $message);
                    }
                    $this->assertTrue($member->load($member->id));
                }
            }
        }

        //email address cannot be removed either, and is not reported as missing when it is required
        $login = $logins['staff'];
        $this->assertSame($refused, $member->check(['email_adh' => ''], [], []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $refused[0]);
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update->set(['email_adh' => null])->where([\Galette\Entity\Adherent::PK => $member->id]);
        $this->zdb->execute($update);
        $this->assertTrue($member->load($member->id));
        $this->assertTrue($member->check(['email_adh' => ''], ['email_adh' => true], []));

        //group managers cannot anymore if they are not allowed to edit members
        $this->assertTrue($child->load($child->id));
        $this->assertTrue($group->setMembers([$child]));
        $this->assertTrue($child->load($child->id));
        $this->assertTrue($child->canEditCredentials($logins['manager']));
        $this->preferences->pref_bool_groupsmanagers_edit_member = false;
        $this->assertFalse($child->canEditCredentials($logins['manager']));

        //parents can, unless their child has more rights
        $this->assertTrue($child->canEditCredentials($logins['self']));
        $login = $superadmin;
        $this->assertTrue($child->check(['id_statut' => '1', 'attach' => true, 'parent_id' => $member->id], [], []));
        $this->assertTrue($child->store());
        $this->assertTrue($child->load($child->id));
        $this->assertTrue($child->isStaff());
        $this->assertTrue($child->canEdit($logins['self']));
        $this->assertFalse($child->canEditCredentials($logins['self']));

        //there are no credentials yet on a new member
        $this->assertTrue((new \Galette\Entity\Adherent($this->zdb))->canEditCredentials($logins['staff']));

        $this->cleanMembers();
    }

    /**
     * Test canDelete
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCanDelete(): void
    {
        $adh = new \Galette\Entity\Adherent($this->zdb);

        //non authorized
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isGroupManager'])
            ->getMock();
        $this->assertFalse($adh->canDelete($login));

        //admin => authorized
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isAdmin'])
            ->getMock();
        $login->method('isAdmin')->willReturn(true);
        $this->assertTrue($adh->canDelete($login));

        //staff => authorized
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isStaff'])
            ->getMock();
        $login->method('isStaff')->willReturn(true);
        $this->assertTrue($adh->canDelete($login));

        //group managers
        $adh = $this->getMockBuilder(\Galette\Entity\Adherent::class)
            ->setConstructorArgs([$this->zdb])
            ->onlyMethods(['getGroups'])
            ->getMock();

        $g1 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->onlyMethods(['getId'])
            ->getMock();
        $g1->method('getId')->willReturn(1);

        $g2 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->onlyMethods(['getId'])
            ->getMock();
        $g2->method('getId')->willReturn(2);

        $adh->method('getGroups')->willReturn([$g1, $g2]);

        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isGroupManager'])
            ->getMock();

        $this->assertFalse($adh->canDelete($login));

        $login->method('isGroupManager')->willReturnCallback(
            fn($gid) => $gid === null || $gid == $g1->getId()
        );
        $this->assertFalse($adh->canDelete($login));

        $this->preferences->pref_bool_groupsmanagers_edit_member = true;
        $this->assertTrue($adh->canDelete($login));
        $this->preferences->pref_bool_groupsmanagers_edit_member = false; //reset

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
        $adh = new \Galette\Entity\Adherent($this->zdb, $this->adh->id);
        $this->checkMemberOneExpected($adh);

        $adh->setDuplicate();

        $this->assertStringContainsString('Duplicated from', $adh->others_infos_admin);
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
        $parent = new \Galette\Entity\Adherent($this->zdb, $this->adh->id);
        $this->checkMemberOneExpected($parent);

        $this->logSuperAdmin();

        $child_data = [
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parent_id'     => $parent->id,
            'attach'        => true,
            'fingerprint'   => 'FAKER' . $this->seed
        ];
        $child = $this->createMember($child_data);

        $this->assertSame($child_data['nom_adh'], $child->name);
        $this->assertInstanceOf(\Galette\Entity\Adherent::class, $child->parent);
        $this->assertSame($parent->id, $child->parent->id);

        $parent->hasChildren();
        $this->assertFalse($parent->hasChildren());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Children has not been loaded!');

        $parent = new \Galette\Entity\Adherent($this->zdb, $parent->id, ['children' => true]);
        $this->assertTrue($parent->hasChildren());

        //check parent inherited fields
        $this->assertSame(
            [
                'adresse_adh',
                'cp_adh',
                'ville_adh',
                'region_adh',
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
        $child = new \Galette\Entity\Adherent($this->zdb, $child->id, ['parents' => true]);
        $child->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );
        $this->assertNotSame($parent->getAddress(), $child->getAddress(), $parent->getAddress() . '|' . $child->getAddress());
        $this->assertSame('Child address', $child->getAddress());
        $this->assertSame('', $child->getZipcode());
        $this->assertSame('Child town', $child->getTown());
        $this->assertSame('', $child->getRegion());
        $this->assertSame($parent->getEmail(), $child->getEmail()); //still inherited

        $check = $child->check(['detach_parent' => true], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($child->store());
        $this->assertNull($child->parent);

        $this->assertInstanceOf(\Galette\Entity\Adherent::class, $child->setParent($parent->id));
        $this->assertInstanceOf(\Galette\Entity\Adherent::class, $child->parent);
        $this->assertSame($parent->id, $child->parent->id);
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
            'parent_id'     => $parent->id,
            'attach'        => true,
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $this->assertSame($parent->id, $child->parent->id);
        $this->login->logout();

        $load = function (int $id): \Galette\Entity\Adherent {
            $member = new \Galette\Entity\Adherent($this->zdb, $id);
            $member->setDependencies(
                $this->preferences,
                $this->members_fields,
                $this->history
            );
            return $member;
        };

        //a simple member cannot attach its own card to another member
        $odata = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($odata['login_adh'], $odata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $member = $load($other->id);
        $this->assertTrue($member->check(['attach' => true, 'parent_id' => $parent->id], [], []));
        $this->assertTrue($member->store());
        $this->assertNull($load($other->id)->parent);

        //nor can it create an attached member
        $member = new \Galette\Entity\Adherent($this->zdb);
        $member->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );
        $check = $member->check(
            [
                'nom_adh'       => 'Doe',
                'prenom_adh'    => 'Jane',
                'parent_id'     => $parent->id,
                'fingerprint'   => 'FAKER' . $this->seed
            ],
            [],
            []
        );
        $this->assertTrue($check);
        $this->assertTrue($member->store());
        $this->assertNull($load($member->id)->parent);
        $this->login->logout();

        //a parent cannot detach its child
        $pdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($pdata['login_adh'], $pdata['mdp_adh']));
        $this->assertFalse($this->login->isStaff());

        $member = $load($child->id);
        $this->assertTrue($member->check(['detach_parent' => true], [], []));
        $this->assertTrue($member->store());
        $this->assertSame($parent->id, $load($child->id)->parent_id);

        //nor attach it to someone else
        $member = $load($child->id);
        $this->assertTrue($member->check(['attach' => true, 'parent_id' => $other->id], [], []));
        $this->assertTrue($member->store());
        $this->assertSame($parent->id, $load($child->id)->parent_id);
        $this->login->logout();

        //staff members can do both
        $this->logSuperAdmin();
        $member = $load($other->id);
        $this->assertTrue($member->check(['id_statut' => 1], [], []));
        $this->assertTrue($member->store());
        $this->login->logout();

        $this->assertTrue($this->login->login($odata['login_adh'], $odata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $member = $load($child->id);
        $this->assertTrue($member->check(['detach_parent' => true], [], []));
        $this->assertTrue($member->store());
        $this->assertNull($load($child->id)->parent);

        $member = $load($child->id);
        $this->assertTrue($member->check(['attach' => true, 'parent_id' => $parent->id], [], []));
        $this->assertTrue($member->store());
        $this->assertSame($parent->id, $load($child->id)->parent_id);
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
        $member = new \Galette\Entity\Adherent($this->zdb, $this->adh->id);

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
        $this->assertTrue($member->canCreate($this->login));
        $this->assertTrue($member->canEdit($this->login));
        $this->assertTrue($member->canDelete($this->login));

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
        global $login;
        $login = $this->login;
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
        $cid = $child->id;
        $this->login->logOut();

        //load child from db
        $child = new \Galette\Entity\Adherent($this->zdb);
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

        $this->assertTrue($child->canShow($this->login));
        $this->assertFalse($child->canCreate($this->login));
        $this->assertTrue($child->canEdit($this->login));
        $this->assertTrue($child->canDelete($this->login));

        //logout
        $this->login->logOut();
        $this->assertFalse($this->login->isLogged());

        //tests for group managers
        $adh = $this->getMockBuilder(\Galette\Entity\Adherent::class)
            ->setConstructorArgs([$this->zdb])
            ->onlyMethods(['getGroups'])
            ->getMock();

        $g1 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->onlyMethods(['getId'])
            ->getMock();
        $g1->method('getId')->willReturn(1);

        $g2 = $this->getMockBuilder(\Galette\Entity\Group::class)
            ->onlyMethods(['getId'])
            ->getMock();
        $g2->method('getId')->willReturn(2);

        //groups managers can show members of the groups they own
        $adh->method('getGroups')->willReturn([$g1, $g2]);

        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isGroupManager'])
            ->getMock();
        $this->assertFalse($adh->canShow($login));

        $login->method('isGroupManager')->willReturnCallback(fn($gid) => $gid === null || $gid == $g1->getId());
        $this->assertTrue($adh->canShow($login));

        //groups managers cannot show members of the groups they do not own
        $adh = $this->getMockBuilder(\Galette\Entity\Adherent::class)
            ->setConstructorArgs([$this->zdb])
            ->onlyMethods(['getGroups'])
            ->getMock();
        $adh->method('getGroups')->willReturn([$g2]);
        $this->assertFalse($adh->canShow($login));
    }

    /**
     * Names provider
     *
     * @return array<array{name: string, surname: string, title: \Galette\Entity\Title|false, id: int|false, nick: string|false, expected: string}>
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
                'title' => new \Galette\Entity\Title(\Galette\Entity\Title::MR),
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
                'title' => new \Galette\Entity\Title(\Galette\Entity\Title::MR),
                'id' => 42,
                'nick' => 'foo',
                'expected' => 'Mr. DOE John (foo, 42)'
            ],
        ];
    }

    /**
     * Test getNameWithCase
     *
     * @param string                      $name     Name
     * @param string                      $surname  Surname
     * @param \Galette\Entity\Title|false $title    Title
     * @param int|false                   $id       ID
     * @param string|false                $nick     Nick
     * @param string                      $expected Expected result
     */
    #[DataProvider('nameCaseProvider')]
    public function testsGetNameWithCase(
        string $name,
        string $surname,
        \Galette\Entity\Title|false $title,
        int|false $id,
        string|false $nick,
        string $expected
    ): void {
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
        $this->assertTrue($this->adh->load($this->adh->id));
    }

    /**
     * Test getDueStatus
     */
    public function testGetDueStatus(): void
    {
        $this->logSuperAdmin();
        $now = new DateTime();
        $member = new \Galette\Entity\Adherent($this->zdb);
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
        $this->assertTrue($this->adh->load($this->adh->id));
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
        $this->assertTrue($this->adh->load($this->adh->id));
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
        $member = new \Galette\Entity\Adherent($this->zdb);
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
        $this->assertTrue($this->adh->load($this->adh->id));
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

        $this->assertTrue($this->adh->load($this->adh->id));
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

        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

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
            $dynamics->getValues($dboolean->getId())
        );

        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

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

        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

        $dynamics = $adh->getDynamicFields();
        $dfields = $dynamics->getFields();
        $this->assertCount(1, $dfields);
        $this->assertArrayHasKey($dboolean->getId(), $dfields);
        $dboolean = $dfields[$dboolean->getId()];
        $this->assertSame(
            [
                0 => [
                    'item_id'       => "$adh->id",
                    'field_form'    => 'adh',
                    'val_index'     => "1",
                    'field_val'     => "1",
                ]
            ],
            $dynamics->getValues($dboolean->getId())
        );

        //remove boolean value
        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

        //no dynamic boolean means boolean false.
        $data = $this->dataAdherentOne();

        $check = $adh->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $adh->store();
        $this->assertTrue($store);

        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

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
            $dynamics->getValues($dboolean->getId())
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

        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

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
            $dynamics->getValues($ddate->getId())
        );

        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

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

        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

        $dynamics = $adh->getDynamicFields();
        $dfields = $dynamics->getFields();
        $this->assertCount(1, $dfields);
        $this->assertArrayHasKey($ddate->getId(), $dfields);
        $ddate = $dfields[$ddate->getId()];
        $this->assertSame(
            [
                0 => [
                    'item_id'       => "$adh->id",
                    'field_form'    => 'adh',
                    'val_index'     => "1",
                    'field_val'     => date('Y-m-d'),
                ]
            ],
            $dynamics->getValues($ddate->getId())
        );

        //remove date value
        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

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

        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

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
            $dynamics->getValues($ddate->getId())
        );

        //test with wrong date format
        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

        $data = $this->dataAdherentOne() + [
            'info_field_' . $ddate->getId() . '_1'   => date('d/m/Y')
        ];

        $check = $adh->check($data, [], []);
        $this->assertIsArray($check);
        $this->assertContains('- Wrong date format (Y-m-d) for Dynamic date field!', $check);
        $this->expectLogEntry(\Analog\Analog::ERROR, '- Wrong date format (Y-m-d) for Dynamic date field!');

        //test with localized date. Will be stored as default date format (Y-m-d)
        $this->i18n->changeLanguage('fr_FR');
        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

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

        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

        $dynamics = $adh->getDynamicFields();
        $dfields = $dynamics->getFields();
        $this->assertCount(1, $dfields);
        $this->assertArrayHasKey($ddate->getId(), $dfields);
        $ddate = $dfields[$ddate->getId()];
        $this->assertSame(
            [
                0 => [
                    'item_id'       => "$adh->id",
                    'field_form'    => 'adh',
                    'val_index'     => "1",
                    'field_val'     => date('Y-m-d'),
                ]
            ],
            $dynamics->getValues($ddate->getId())
        );

        //still localized, but using raw format is also OK
        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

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

        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

        $dynamics = $adh->getDynamicFields();
        $dfields = $dynamics->getFields();
        $this->assertCount(1, $dfields);
        $this->assertArrayHasKey($ddate->getId(), $dfields);
        $ddate = $dfields[$ddate->getId()];
        $this->assertSame(
            [
                0 => [
                    'item_id'       => "$adh->id",
                    'field_form'    => 'adh',
                    'val_index'     => "1",
                    'field_val'     => date('Y-m-d'),
                ]
            ],
            $dynamics->getValues($ddate->getId())
        );

        $this->i18n->changeLanguage('en_US');

        //test with wrong date should fail
        $adh = new \Galette\Entity\Adherent(
            $this->zdb,
            $this->adh->id,
            ['dynamics' => true] + $this->adh->deps
        );
        $adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );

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

        $g1 = new \Galette\Entity\Group();
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$adh2]));

        $g2 = new \Galette\Entity\Group();
        $g2->setName('Group 2');
        $this->assertTrue($g2->store());
        $this->assertTrue($g2->setMembers([$adh1, $adh2]));

        //do not load group dependency, to make sure loadGroups() is called
        $adh = new \Galette\Entity\Adherent($this->zdb, $adh1->id, ['groups' => false]);
        $this->assertFalse($adh->isGroupMember($g1->getName()));
        $this->assertTrue($adh->isGroupMember($g2->getName()));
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
        $adh = new \Galette\Entity\Adherent($this->zdb, $adh1->id, ['groups' => false]);
        $this->assertTrue($adh->isAdmin());
        $this->assertFalse($adh->isGroupManager($g1->getName()));
        $this->assertFalse($adh->isGroupManager($g2->getName()));
        $this->assertTrue($adh->isGroupManager(group_name: null));

        //do not load group dependency, to make sure loadGroups() is called
        $adh = new \Galette\Entity\Adherent($this->zdb, $adh2->id, ['groups' => false]);
        $this->assertFalse($adh->isGroupMember($g1->getName()));
        $this->assertTrue($adh->isGroupMember($g2->getName()));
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
            $this->assertInstanceOf(\Galette\Util\QrCode::class, $qrcodes[$key]);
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

        $this->assertTrue($adh->load($adh->id));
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
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Unable to remove picture database entry for ' . $this->adh->id);
        $this->assertTrue($this->adh->hasPicture());
        $this->assertTrue($this->adh->check(values: [], required: $required, disabled: [], files: []));

        //stored picture is deleted, and not replaced
        $this->assertSame($expected, $this->adh->check(values: ['del_photo' => '1'], required: $required, disabled: [], files: []));
        $this->expectLogEntry(\Analog\Analog::ERROR, $log);

        //stored picture is deleted, and replaced
        $this->assertTrue($this->adh->check(values: ['del_photo' => '1'], required: $required, disabled: [], files: $files));

        $this->assertTrue($this->adh->picture->delete());
        $this->login->logOut();
    }
}
