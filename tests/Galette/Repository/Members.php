<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Repository;

use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Safe\DateTime;

use function Safe\copy;
use function Safe\file_get_contents;
use function Safe\filesize;
use function Safe\json_decode;

/**
 * Members repository tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Members extends GaletteTestCase
{
    use \Galette\Tests\DynamicFieldsHelper;

    protected int $seed = 335689;
    /** @var int[] */
    private array $mids = [];


    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->createMembers();
    }

    /**
     * Create members and store their id
     */
    private function createMembers(): void
    {
        $this->logSuperAdmin();

        $status = $this->container->get(\Galette\Entity\Status::class);
        if (count($status->getList()) === 0) {
            $res = $status->installInit();
            $this->assertTrue($res);
        }

        $contribtypes = new \Galette\Entity\ContributionsTypes($this->zdb);
        if (count($contribtypes->getCompleteList()) === 0) {
            $res = $contribtypes->installInit();
            $this->assertTrue($res);
        }

        $tests_members = json_decode(file_get_contents(GALETTE_TESTS_PATH . '/fixtures/tests_members.json'));

        $mids = [];
        $first = true;
        $this->logSuperAdmin();
        foreach ($tests_members as $test_member) {
            $test_member = (array)$test_member;
            $member = $this->container->make(\Galette\Entity\Adherent::class);

            if (isset($test_member['societe_adh'])) {
                $test_member['is_company'] = true;
            }
            $this->assertTrue($member->check($test_member, [], []));
            $this->assertTrue($member->store());
            $mids[] = self::notNull($member->id);

            //set first member displayed publicly an active and up-to-date member
            if ($member->appearsInMembersList() && !$member->isDueFree() && $first === true) {
                $first = false;
                $contrib = $this->container->make(\Galette\Entity\Contribution::class);

                $now = new DateTime();
                $begin_date = clone $now;
                $begin_date->sub(new \DateInterval('P1D'));
                $due_date = clone $begin_date;
                $due_date->sub(new \DateInterval('P1D'));
                $due_date->add(new \DateInterval('P1Y'));

                $cdata = [
                    \Galette\Entity\Adherent::PK    => $member->id,
                    'type_paiement_cotis'           => \Galette\Entity\PaymentType::CASH,
                    'montant_cotis'                 => 20,
                    'date_enreg'                    => $begin_date->format('Y-m-d'),
                    'date_debut_cotis'              => $begin_date->format('Y-m-d'),
                    'date_fin_cotis'                => $due_date->format('Y-m-d'),
                    \Galette\Entity\ContributionsTypes::PK  => 1 // annual fee
                ];
                $this->assertTrue($contrib->check($cdata, [], []));
                $this->assertTrue($contrib->store());
            }

            //only one member is due free. add him a photo.
            if ($member->isDueFree()) {
                $file = GALETTE_TEMPIMAGES_PATH . 'fakephoto.jpg';
                $url = GALETTE_ROOT . '../tests/fake_image.jpg';

                copy($url, $file);
                $uploaded_file = new \Slim\Psr7\UploadedFile(
                    fileNameOrStream: $file,
                    name: 'fakephoto.jpg',
                    type: 'image/jpeg',
                    size: filesize($file),
                    error: UPLOAD_ERR_OK
                );
                $this->assertGreaterThan(0, (int)$member->getPicture()->storeFile($uploaded_file));
            }
        }
        $this->login->logOut();

        $this->login->logOut();
        $this->mids = $mids;
    }

    /**
     * Test sponsoring and groups management of listed members are known without queries per row
     */
    public function testListData(): void
    {
        $this->logSuperAdmin();
        $manager = $this->getMemberOne();
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Managed for list data');
        $this->assertTrue($group->store());
        $this->assertTrue($group->setManagers([$manager]));

        $sponsor = $this->getMemberTwo();
        $this->createContrib([
            'id_adh' => $sponsor->id,
            'id_type_cotis' => 5, //donation in money
            'montant_cotis' => '10',
            'type_paiement_cotis' => '6',
            'info_cotis' => 'FAKER' . $this->seed,
            'date_enreg' => date('Y-m-d'),
            'date_debut_cotis' => date('Y-m-d')
        ]);

        $ids = [(int)$manager->id, (int)$sponsor->id];
        $expected = [];
        foreach ($ids as $id) {
            $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $id]);
            $expected[$id] = [$member->isSponsor(), $member->managesGroups()];
        }
        $this->assertSame([false, true], $expected[(int)$manager->id]);
        $this->assertTrue($expected[(int)$sponsor->id][0]);

        $members = array_map(fn(int $id) => $this->container->make(\Galette\Entity\Adherent::class, ['args' => $id]), $ids);
        ($this->container->make(\Galette\Repository\Members::class))->setListData($members);
        $listed = [];
        $this->assertSame(
            0,
            $this->countQueries(
                function () use ($members, &$listed): void {
                    foreach ($members as $member) {
                        $listed[$member->id] = [$member->isSponsor(), $member->managesGroups()];
                    }
                },
                PREFIX_DB
            )
        );
        $this->assertSame($expected, $listed);

        //loading another member drops the list data
        $this->assertTrue($members[1]->load((int)$manager->id));
        $this->assertSame($expected[(int)$manager->id], [$members[1]->isSponsor(), $members[1]->managesGroups()]);
    }

    /**
     * Test getList
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetList(): void
    {
        $members = $this->container->make(\Galette\Repository\Members::class);

        $list = $members->getList();
        $this->assertCount(10, $list);

        $list = $members->getEmails($this->zdb);
        $this->assertCount(10, $list);
        $this->assertArrayHasKey('georges.didier@perrot.fr', $list);
        $this->assertArrayHasKey('marc25@pires.org', $list);

        //Filter on active accounts
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->filter_account = \Galette\Repository\Members::ACTIVE_ACCOUNT;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $this->assertSame($filters, $members->getFilters());
        $this->assertEmpty($members->getErrors());
        $list = $members->getList();

        $this->assertCount(9, $list);

        //Filter on inactive accounts
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->filter_account = \Galette\Repository\Members::INACTIVE_ACCOUNT;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        //Filter with email
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->email_filter = \Galette\Repository\Members::FILTER_W_EMAIL;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(10, $list);

        //Filter without email
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->email_filter = \Galette\Repository\Members::FILTER_WO_EMAIL;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(0, $list);

        //Search on job
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->filter_str = 'eur';
        $filters->field_filter = \Galette\Repository\Members::FILTER_JOB;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(3, $list);

        //Search on address
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->filter_str = 'avenue';
        $filters->field_filter = \Galette\Repository\Members::FILTER_ADDRESS;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(2, $list);

        //search on email
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->filter_str = '.fr';
        $filters->field_filter = \Galette\Repository\Members::FILTER_MAIL;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(6, $list);

        //search on name
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->filter_str = 'marc';
        $filters->field_filter = \Galette\Repository\Members::FILTER_NAME;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(4, $list);

        //search on company
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->filter_str = 'Galette';
        $filters->field_filter = \Galette\Repository\Members::FILTER_COMPANY_NAME;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(2, $list);

        //search on infos
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->filter_str = 'any';
        $filters->field_filter = \Galette\Repository\Members::FILTER_INFOS;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(0, $list);

        //search on member number
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->filter_str = (string)$this->mids[2];
        $filters->field_filter = \Galette\Repository\Members::FILTER_ID;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        //search on membership
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->membership_filter = \Galette\Repository\Members::MEMBERSHIP_UP2DATE;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(2, $list);

        //membership staff
        $filters->membership_filter = \Galette\Repository\Members::MEMBERSHIP_STAFF;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        //membership admin
        $filters->membership_filter = \Galette\Repository\Members::MEMBERSHIP_ADMIN;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        //membership never
        $filters->membership_filter = \Galette\Repository\Members::MEMBERSHIP_NEVER;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(8, $list);

        //membership none
        $filters->membership_filter = \Galette\Repository\Members::MEMBERSHIP_NONE;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(5, $list);

        //membership late
        $filters->membership_filter = \Galette\Repository\Members::MEMBERSHIP_LATE;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(0, $list);

        //membership nearly expired
        $filters->membership_filter = \Galette\Repository\Members::MEMBERSHIP_NEARLY;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(0, $list);

        //Search on groups
        //group is ignored if it does not exists... TODO: create a group
        /*$filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->group_filter = 3;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertSame(0, $list->count());*/

        // ADVANCED SEARCH

        //search on contribution begin date
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $contribdate = new DateTime();
        $contribdate->modify('+2 days');
        $filters->contrib_begin_date_begin = $contribdate->format('Y-m-d');
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(0, $list);

        $contribdate->modify('-5 days');
        $filters->contrib_begin_date_begin = $contribdate->format('Y-m-d');
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();
        $this->assertCount(1, $list);

        //search on contribution end date
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contrib_begin_date_end = $contribdate->format('Y-m-d');
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(0, $list);

        $contribdate->modify('+5 days');
        $filters->contrib_begin_date_end = $contribdate->format('Y-m-d');
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();
        $this->assertCount(1, $list);

        //search on public info visibility
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->show_public_infos = \Galette\Repository\Members::FILTER_W_PUBINFOS;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(6, $list);

        $filters->show_public_infos = \Galette\Repository\Members::FILTER_WO_PUBINFOS;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(4, $list);

        $filters->show_public_infos = \Galette\Repository\Members::FILTER_DC_PUBINFOS;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(10, $list);

        //search on status
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->status = \Galette\Entity\Status::DEFAULT_STATUS;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(5, $list);

        //search on status
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->status = [(string)\Galette\Entity\Status::DEFAULT_STATUS]; //@phpstan-ignore assign.propertyType (class handles this case)
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();
        $this->assertCount(5, $list);

        //search on non-existing status
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->status = [999];
        //criteria is removed on validation, not when set
        $this->assertSame(
            ['status #999 no longer exists'],
            $filters->validate($this->zdb, $this->preferences, $this->login)
        );
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();
        $this->assertCount(10, $list);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Status #999 does not exists!');

        //search on status from free search
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->free_search = [
            'idx' => 1,
            'field' => \Galette\Entity\Status::PK,
            'type' => 0,
            'search' => \Galette\Entity\Status::DEFAULT_STATUS,
            'log_op' => $filters::OP_AND,
            'qry_op' => $filters::OP_EQUALS
        ];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(5, $list);

        //search on contribution amount
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contrib_min_amount = 30.0;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(0, $list);

        $filters->contrib_min_amount = 20.0;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contrib_max_amount = 5.0;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(0, $list);

        $filters->contrib_max_amount = 20.0;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        //search on contribution type
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contributions_types = [1];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        //search on contribution type
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contributions_types = ['1']; //@phpstan-ignore assign.propertyType (class handles this case)
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        $filters->contributions_types = [
            1, // annual fee
            2 //reduced annual fee
        ];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        $filters->contributions_types = [2];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(0, $list);

        //search on non-existing contribution type
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contributions_types = [999];
        //criteria is removed on validation, not when set
        $this->assertSame(
            ['contribution type #999 no longer exists'],
            $filters->validate($this->zdb, $this->preferences, $this->login)
        );
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(10, $list);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Contribution type #999 does not exists!');

        //search on payment type
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->payments_types = [\Galette\Entity\PaymentType::CASH];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        $filters->payments_types = [
            \Galette\Entity\PaymentType::CASH,
            \Galette\Entity\PaymentType::CHECK
        ];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        $filters->payments_types = [
            \Galette\Entity\PaymentType::CHECK
        ];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(0, $list);

        //not filtered list
        $members = $this->container->make(\Galette\Repository\Members::class);
        $list = $members->getList(as_members: true);

        $this->assertCount(10, $list);

        //get list with specified fields
        $members = $this->container->make(\Galette\Repository\Members::class);
        $list = $members->getList(as_members: false, fields: ['nom_adh', 'prenom_adh', 'ville_adh']);
        $this->assertCount(10, $list);
        $arraylist = $list->toArray();
        foreach ($arraylist as $array) {
            $this->assertCount(5, $array);
            $this->assertArrayHasKey('nom_adh', $array);
            $this->assertArrayHasKey('prenom_adh', $array);
            $this->assertArrayHasKey('ville_adh', $array);
            $this->assertArrayHasKey('id_adh', $array);
            $this->assertArrayHasKey('priorite_statut', $array);
        }

        //get export list (no priorite_statut if not explicitely required)
        $members = $this->container->make(\Galette\Repository\Members::class);
        $list = $members->getMembersList(
            as_members: false,
            fields: ['nom_adh', 'prenom_adh', 'ville_adh'],
            count: true,
            staff: false,
            managed: false,
            limit: true,
            export: true
        );
        $this->assertCount(10, $list);
        $arraylist = $list->toArray();
        foreach ($arraylist as $array) {
            $this->assertCount(4, $array);
            $this->assertArrayHasKey('nom_adh', $array);
            $this->assertArrayHasKey('prenom_adh', $array);
            $this->assertArrayHasKey('ville_adh', $array);
            $this->assertArrayHasKey('id_adh', $array);
        }

        //Get staff
        $members = $this->container->make(\Galette\Repository\Members::class);
        $list = $members->getStaffMembersList();
        $this->assertCount(1, $list);

        //Remove 2 members
        $torm = [];
        $mids = $this->mids;
        $torm[] = self::notNull(array_pop($mids));
        $torm[] = self::notNull(array_pop($mids));
        $this->mids = $mids;

        $members = $this->container->make(\Galette\Repository\Members::class);
        $this->assertTrue($members->removeMembers($torm));

        $list = $members->getList();
        $this->assertCount(8, $list);

        //search on infos - as admin
        $login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isAdmin'])
            ->getMock();
        $login->method('isAdmin')->willReturn(true);

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->filter_str = 'any';
        $filters->field_filter = \Galette\Repository\Members::FILTER_INFOS;
        $members = $this->container->make(
            \Galette\Repository\Members::class,
            ['login' => $login, 'filters' => $filters]
        );
        $list = $members->getList();

        $this->assertCount(0, $list);
    }

    /**
     * Test search on relative dates
     */
    public function testGetListRelativeDates(): void
    {
        //contribution begun yesterday
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contrib_begin_date_begin = '@today+2d';
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $this->assertCount(0, $members->getList());

        $filters->contrib_begin_date_begin = '@today-3d';
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $this->assertCount(1, $members->getList());

        //and ends in about a year
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contrib_end_date_begin = '@today+11m';
        $filters->contrib_end_date_end = '@today+1y';
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $this->assertCount(1, $members->getList());

        //free search on birth date: members born more than 18 years ago
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->free_search = [
            'idx' => 1,
            'field' => 'ddn_adh',
            'type' => \Galette\DynamicFields\DynamicField::DATE,
            'search' => '@today-18y',
            'log_op' => $filters::OP_AND,
            'qry_op' => $filters::OP_BEFORE
        ];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $this->assertCount(8, $members->getList());

        $filters->free_search = [
            'idx' => 1,
            'field' => 'ddn_adh',
            'type' => \Galette\DynamicFields\DynamicField::DATE,
            'search' => '@today-18y',
            'log_op' => $filters::OP_AND,
            'qry_op' => $filters::OP_AFTER
        ];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $this->assertCount(2, $members->getList());
    }

    /**
     * Store a contribution as is, without any business rule
     *
     * @param int     $id_adh Member id
     * @param int     $type   Contribution type id
     * @param string  $begin  Beginning date
     * @param ?string $end    End date
     */
    private function insertRawContribution(int $id_adh, int $type, string $begin, ?string $end): void
    {
        $insert = $this->zdb->insert(\Galette\Entity\Contribution::TABLE);
        $insert->values([
            \Galette\Entity\Adherent::PK => $id_adh,
            \Galette\Entity\ContributionsTypes::PK => $type,
            'montant_cotis' => 20,
            'type_paiement_cotis' => \Galette\Entity\PaymentType::CASH,
            'date_enreg' => $begin,
            'date_debut_cotis' => $begin,
            'date_fin_cotis' => $end,
        ]);
        $this->zdb->execute($insert);
    }

    /**
     * Store contributions over past membership periods
     *
     * Periods go from September 1st to August 31st:
     * - first member: memberships for 2016/2017 and 2017/2018,
     * - second member: two memberships for 2017/2018,
     * - third member: a donation over 2017/2018,
     * - fourth member: a membership for 2016/2017 ending on the first day of
     *   2017/2018, as older contributions did.
     *
     * @return array<int> Members ids
     */
    private function createPastMemberships(): array
    {
        //leave aside the member setUp gave a current membership
        $select = $this->zdb->select(\Galette\Entity\Contribution::TABLE);
        $select->columns([\Galette\Entity\Adherent::PK]);
        $contributors = [];
        foreach ($this->zdb->execute($select) as $row) {
            $contributors[] = (int)$row->id_adh;
        }
        $this->assertCount(1, $contributors);
        [$one, $two, $three, $four] = array_slice(array_values(array_diff($this->mids, $contributors)), 0, 4);

        $this->insertRawContribution(id_adh: $one, type: 1, begin: '2016-09-01', end: '2017-08-31');
        $this->insertRawContribution(id_adh: $one, type: 1, begin: '2017-09-01', end: '2018-08-31');
        $this->insertRawContribution(id_adh: $two, type: 1, begin: '2017-09-01', end: '2018-08-31');
        $this->insertRawContribution(id_adh: $two, type: 2, begin: '2017-10-01', end: '2018-08-31');
        $this->insertRawContribution(id_adh: $three, type: 5, begin: '2017-10-01', end: '2018-09-30');
        $this->insertRawContribution(id_adh: $four, type: 3, begin: '2016-09-01', end: '2017-09-01');

        return [$one, $two, $three, $four];
    }

    /**
     * Get ids of listed members
     *
     * @param \Galette\Filters\AdvancedMembersList $filters Filters
     *
     * @return array<int>
     */
    private function getListedIds(\Galette\Filters\AdvancedMembersList $filters): array
    {
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $ids = [];
        foreach ($members->getList() as $member) {
            $ids[] = (int)$member->id_adh;
        }
        sort($ids);
        $this->assertSame(count($ids), $members->getCount());
        return $ids;
    }

    /**
     * Test search on members who had a membership over a period
     */
    public function testMembershipOverPeriod(): void
    {
        [$one, $two, , $four] = $this->createPastMemberships();

        //2017/2018: donation is ignored, and a membership ending on the first day does not count;
        //two memberships over the period count once
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->membership_period_begin = '2017-09-01';
        $filters->membership_period_end = '2018-08-31';
        $this->assertSame([$one, $two], $this->getListedIds($filters));

        //2016/2017
        $filters->membership_period_begin = '2016-09-01';
        $filters->membership_period_end = '2017-08-31';
        $this->assertSame([$one, $four], $this->getListedIds($filters));

        //before 2016/2017
        $filters->membership_period_begin = '2015-09-01';
        $filters->membership_period_end = '2016-08-31';
        $this->assertSame([], $this->getListedIds($filters));

        //missing bound means no limit
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->membership_period_end = '2016-12-31';
        $this->assertSame([$one, $four], $this->getListedIds($filters));

        //contributions filters still apply on their own
        $filters->membership_period_begin = '2016-01-01';
        $filters->contributions_types = [2];
        $filters->membership_period_end = '2018-08-31';
        $this->assertSame([$two], $this->getListedIds($filters));
    }

    /**
     * Test search on first membership date
     */
    public function testFirstMembership(): void
    {
        [$one, $two, , $four] = $this->createPastMemberships();

        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->first_membership_date_end = '2016-12-31';
        $this->assertSame([$one, $four], $this->getListedIds($filters));

        //first membership only: the second one of the first member is ignored
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->first_membership_date_begin = '2017-01-01';
        $filters->first_membership_date_end = '2017-12-31';
        $this->assertSame([$two], $this->getListedIds($filters));

        //votes recipe: a membership over 2017/2018, and members since at least a year
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->membership_period_begin = '2017-09-01';
        $filters->membership_period_end = '2018-08-31';
        $filters->first_membership_date_end = '2017-08-31';
        $this->assertSame([$one], $this->getListedIds($filters));

        //relative bound
        $filters->first_membership_date_end = '@today-1y';
        $this->assertSame([$one, $two], $this->getListedIds($filters));
    }

    /**
     * Test members per period chart
     */
    public function testMembersPerPeriodChart(): void
    {
        $this->createPastMemberships();

        //setUp stored a membership begun yesterday
        $start = new \Safe\DateTimeImmutable('2016-09-01');
        $this->setRawPreference('pref_beg_membership', '01/09');
        $current = $this->preferences->getMembershipPeriodStart();
        $this->assertNotNull($current);
        $periods = (int)$current->format('Y') - (int)$start->format('Y') + 1;

        $expected = array_fill(0, $periods, 0);
        $expected[0] = 2;
        $expected[1] = 2;
        //current membership, begun yesterday and ending in a year, overlaps the current period...
        $expected[$periods - 1] += 1;
        //... and the previous one if it began on its last day
        if ((new \Safe\DateTimeImmutable('yesterday')) < $current) {
            $expected[$periods - 2] += 1;
        }

        $charts = (new \Galette\IO\Charts($this->zdb, $this->preferences, [\Galette\IO\Charts::MEMBERS_PER_PERIOD]))->getCharts();
        $labels = json_decode($charts['MembersPerPeriodLabels']);
        $this->assertCount($periods, $labels);
        $this->assertSame('2016/2017', $labels[0]);
        $this->assertSame($expected, json_decode($charts['MembersPerPeriodData']));

        //rolling memberships: calendar years
        $this->setRawPreference('pref_beg_membership', '');
        $this_year = (int)(new \Safe\DateTimeImmutable())->format('Y');
        $years = $this_year - 2016 + 1;
        $expected = array_fill(0, $years, 0);
        $expected[0] = 2; //first and fourth members
        $expected[1] = 3; //first, second, and fourth until September 1st
        $expected[2] = 2; //first and second
        //current membership, begun yesterday and ending in a year
        $yesterday = new \Safe\DateTimeImmutable('yesterday');
        $expected[(int)$yesterday->format('Y') - 2016] += 1;
        if ((int)$yesterday->format('Y') < $this_year) {
            $expected[$years - 1] += 1;
        }

        $charts = (new \Galette\IO\Charts($this->zdb, $this->preferences, [\Galette\IO\Charts::MEMBERS_PER_PERIOD]))->getCharts();
        $labels = json_decode($charts['MembersPerPeriodLabels']);
        $this->assertCount($years, $labels);
        $this->assertSame('2016', $labels[0]);
        $this->assertSame($expected, json_decode($charts['MembersPerPeriodData']));
    }

    /**
     * Test advanced free search cannot inject SQL
     *
     * Field names are concatenated in the query as identifiers, and values
     * used to be as well; both come from the request.
     */
    public function testFreeSearchInjection(): void
    {
        $this->logSuperAdmin();

        //how many members an unfiltered list does return
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $expected = $members->getList()->count();
        $this->assertGreaterThan(0, $expected);

        //a crafted field name is discarded, and never reaches the query
        $payload = 'nom_adh) OR (1=1) -- ';
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->free_search = [
            'idx' => 1,
            'field' => $payload,
            'type' => 0,
            'search' => 'doe',
            'log_op' => $filters::OP_AND,
            'qry_op' => $filters::OP_CONTAINS
        ];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Advanced search on unknown or forbidden field `' . $payload . '`'
        );
        $this->assertStringNotContainsString('1=1', $this->zdb->query_string);
        //criteria has been discarded, so the whole list comes back
        $this->assertCount($expected, $list);

        //password is not searchable, it would make the list an oracle on the hash
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->free_search = [
            'idx' => 1,
            'field' => 'mdp_adh',
            'type' => 0,
            'search' => '$2y$',
            'log_op' => $filters::OP_AND,
            'qry_op' => $filters::OP_CONTAINS
        ];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Advanced search on unknown or forbidden field `mdp_adh`'
        );
        $this->assertStringNotContainsString('mdp_adh', $this->zdb->query_string);
        $this->assertCount($expected, $list);

        //a payload on a boolean column is not a boolean, so it is discarded
        //before reaching the query at all
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->free_search = [
            'idx' => 1,
            'field' => 'bool_admin_adh',
            'type' => 0,
            'search' => '1 OR 1=1',
            'log_op' => $filters::OP_AND,
            'qry_op' => $filters::OP_EQUALS
        ];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Advanced search on `bool_admin_adh` expects a boolean, `1 or 1=1` given'
        );
        $this->assertStringNotContainsString('1=1', $this->zdb->query_string);
        $this->assertCount($expected, $list);

        //a legitimate boolean criteria still works, and does split the list
        $counts = [];
        foreach (['0', '1'] as $bool) {
            $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
            $filters->free_search = [
                'idx' => 1,
                'field' => 'bool_admin_adh',
                'type' => 0,
                'search' => $bool,
                'log_op' => $filters::OP_AND,
                'qry_op' => $filters::OP_EQUALS
            ];
            $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
            $counts[$bool] = $members->getList()->count();
        }
        $this->assertGreaterThan(0, $counts['1']);
        $this->assertSame($expected, $counts['0'] + $counts['1']);

        //a payload in a text criteria stays a value
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->free_search = [
            'idx' => 1,
            'field' => 'nom_adh',
            'type' => 0,
            'search' => "' OR SLEEP(3) -- ",
            'log_op' => $filters::OP_AND,
            'qry_op' => $filters::OP_CONTAINS
        ];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();
        //quoting differs per engine (backslash on MySQL, doubled quote on
        //PostgreSQL), so compare against what the platform itself produces
        $this->assertStringContainsString(
            $this->zdb->platform->quoteValue("%' or sleep(3) -- %"),
            $this->zdb->query_string
        );
        $this->assertCount(0, $list);
    }

    /**
     * Test uppercase accented letters are found in names, whatever their case
     */
    public function testFilterOnAccentedName(): void
    {
        $this->logSuperAdmin();

        $member = $this->container->make(\Galette\Entity\Adherent::class);
        $data = array_merge(
            $this->dataAdherentOne(),
            [
                'nom_adh' => 'Doré',
                'login_adh' => 'dore',
                'mail_adh' => 'dore@galette.eu'
            ]
        );
        $this->assertTrue($member->check($data, [], []));
        $this->assertTrue($member->store());

        foreach (['doré', 'DORÉ', 'Doré'] as $search) {
            $filters = new \Galette\Filters\MembersList($this->preferences);
            $filters->filter_str = $search;
            $filters->field_filter = \Galette\Repository\Members::FILTER_NAME;
            $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
            $list = $members->getList();

            $this->assertCount(1, $list, $search);
        }
    }

    /**
     * Test a quote in a search criteria is searched, not interpreted
     */
    public function testFreeSearchOnQuotedValue(): void
    {
        $this->logSuperAdmin();

        $member = $this->container->make(\Galette\Entity\Adherent::class);
        $data = array_merge(
            $this->dataAdherentOne(),
            [
                'nom_adh' => "O'Brien",
                'login_adh' => 'obrien',
                'mail_adh' => 'obrien@galette.eu'
            ]
        );
        $this->assertTrue($member->check($data, [], []));
        $this->assertTrue($member->store());

        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->free_search = [
            'idx' => 1,
            'field' => 'nom_adh',
            'type' => 0,
            'search' => "O'Brien",
            'log_op' => $filters::OP_AND,
            'qry_op' => $filters::OP_EQUALS
        ];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);
    }

    /**
     * Test free search on empty and not empty fields
     */
    public function testFreeSearchEmptiness(): void
    {
        $this->logSuperAdmin();

        //two members only are companies
        $this->assertSame(8, $this->countEmptiness('societe_adh', empty: true));
        $this->assertSame(2, $this->countEmptiness('societe_adh', empty: false));
        //no member has a mobile phone
        $this->assertSame(10, $this->countEmptiness('gsm_adh', empty: true));
        $this->assertSame(0, $this->countEmptiness('gsm_adh', empty: false));
        //a value is ignored
        $this->assertSame(10, $this->countEmptiness('gsm_adh', empty: true, search: 'anything'));

        //dates
        $date = \Galette\DynamicFields\DynamicField::DATE;
        $this->assertSame(0, $this->countEmptiness(field: 'ddn_adh', empty: true, search: '', type: $date));
        $this->assertSame(10, $this->countEmptiness(field: 'ddn_adh', empty: false, search: '', type: $date));
        //only one member has a contribution
        $this->assertSame(1, $this->countEmptiness(field: 'date_echeance', empty: false, search: '', type: $date));

        //dynamic fields: no value at all, or an empty one
        $rank = $this->createDynamicField(\Galette\DynamicFields\DynamicField::LINE, 'Rank');
        $this->storeDynamicValues([
            [$this->mids[0], $rank, 1, 'a'],
            [$this->mids[1], $rank, 1, 'b'],
            [$this->mids[2], $rank, 1, ''],
        ]);
        $this->assertSame(8, $this->countEmptiness('dyn_' . $rank, empty: true));
        $this->assertSame(2, $this->countEmptiness('dyn_' . $rank, empty: false));

        //social networks: members without any of them are empty as well
        $socials = [
            $this->mids[0] => \Galette\Entity\Social::MASTODON,
            $this->mids[1] => \Galette\Entity\Social::BLOG
        ];
        foreach ($socials as $mid => $type) {
            $social = new \Galette\Entity\Social($this->zdb);
            $this->assertTrue(
                $social
                    ->setType($type)
                    ->setUrl('https://galette.eu/' . $mid)
                    ->setLinkedMember(id: $mid)
                    ->store()
            );
        }
        $mastodon = 'socials_' . \Galette\Entity\Social::MASTODON;
        $this->assertSame(9, $this->countEmptiness($mastodon, empty: true));
        $this->assertSame(1, $this->countEmptiness($mastodon, empty: false));

        //along with other criteria
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->free_search = [
            'idx' => 1,
            'field' => 'societe_adh',
            'type' => \Galette\DynamicFields\DynamicField::LINE,
            'search' => '',
            'log_op' => $filters::OP_AND,
            'qry_op' => $filters::OP_IS_NOT_EMPTY
        ];
        $filters->free_search = [
            'idx' => 2,
            'field' => $mastodon,
            'type' => \Galette\DynamicFields\DynamicField::LINE,
            'search' => '',
            'log_op' => $filters::OP_OR,
            'qry_op' => $filters::OP_IS_NOT_EMPTY
        ];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $found = [];
        foreach ($members->getList() as $member) {
            $found[] = (int)$member->id_adh;
        }

        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $select->columns([\Galette\Entity\Adherent::PK]);
        $select->where->isNotNull('societe_adh')->notEqualTo('societe_adh', '');
        $expected = [$this->mids[0]];
        foreach ($this->zdb->execute($select) as $row) {
            $expected[] = (int)$row->{\Galette\Entity\Adherent::PK};
        }
        $this->assertEqualsCanonicalizing(array_unique($expected), $found);
    }

    /**
     * Test free search on a dynamic boolean
     */
    public function testFreeSearchDynamicBoolean(): void
    {
        $this->logSuperAdmin();

        $boolean = $this->createDynamicField(\Galette\DynamicFields\DynamicField::BOOLEAN, 'Volunteer');
        $this->storeDynamicValues([[$this->mids[0], $boolean, 1, '1']]);

        foreach (['1' => 1, '0' => 9] as $search => $expected) {
            $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
            $filters->free_search = [
                'idx' => 1,
                'field' => 'dyn_' . $boolean,
                'type' => \Galette\DynamicFields\DynamicField::BOOLEAN,
                'search' => (string)$search,
                'log_op' => $filters::OP_AND,
                'qry_op' => $filters::OP_EQUALS
            ];
            $list = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters])->getList();
            $this->assertCount($expected, $list, (string)$search);
            if ($search === 1) {
                $row = $list->current();
                $this->assertNotNull($row);
                $this->assertSame($this->mids[0], (int)$row->id_adh);
            }
        }
    }

    /**
     * Count members whose field is empty, or not
     *
     * @param string $field  Field name
     * @param bool   $empty  Search empty fields, or not empty ones
     * @param string $search Search value
     * @param int    $type   Field type
     */
    private function countEmptiness(
        string $field,
        bool $empty,
        string $search = '',
        int $type = \Galette\DynamicFields\DynamicField::LINE
    ): int {
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->free_search = [
            'idx' => 1,
            'field' => $field,
            'type' => $type,
            'search' => $search,
            'log_op' => $filters::OP_AND,
            'qry_op' => $empty ? $filters::OP_IS_EMPTY : $filters::OP_IS_NOT_EMPTY
        ];
        return ($this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]))->getList()->count();
    }

    /**
     * Get sorted names of members found with free search criteria
     *
     * @param array<int,array{0:string,1:int,2:string,3?:int}> $criteria field, query operator, search and logical operator
     *
     * @return array<int,string>
     */
    private function getFreeSearchNames(array $criteria): array
    {
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        foreach ($criteria as $idx => $criterion) {
            $filters->free_search = [
                'idx' => $idx + 1,
                'field' => $criterion[0],
                'type' => \Galette\DynamicFields\DynamicField::LINE,
                'search' => $criterion[2],
                'log_op' => $criterion[3] ?? $filters::OP_AND,
                'qry_op' => $criterion[1]
            ];
        }
        return $this->getNames($filters);
    }

    /**
     * Get sorted names of members found with filters
     *
     * @param \Galette\Filters\AdvancedMembersList $filters Filters
     *
     * @return array<int,string>
     */
    private function getNames(\Galette\Filters\AdvancedMembersList $filters): array
    {
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $names = [];
        foreach ($members->getList() as $member) {
            $names[] = (string)$member->nom_adh;
        }
        sort($names);
        return $names;
    }

    /**
     * Get name of a member
     *
     * @param int $id Member id
     */
    private function getMemberName(int $id): string
    {
        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $select->columns(['nom_adh'])->where([\Galette\Entity\Adherent::PK => $id]);
        return (string)self::notNull($this->zdb->execute($select)->current())->nom_adh;
    }

    /**
     * Test free search operators
     */
    public function testFreeSearchOperators(): void
    {
        $this->logSuperAdmin();
        $filters = \Galette\Filters\AdvancedMembersList::class;

        $this->assertSame(
            ['De Volder', 'Doe', 'Dupont'],
            $this->getFreeSearchNames([['nom_adh', $filters::OP_STARTS_WITH, 'D']])
        );
        $this->assertSame(
            ['Doe', 'Veule'],
            $this->getFreeSearchNames([['nom_adh', $filters::OP_ENDS_WITH, 'E']])
        );
        $this->assertSame(
            ['Bertrand', 'Smith', 'Veule'],
            $this->getFreeSearchNames([['nom_adh', $filters::OP_NOT_CONTAINS, 'o']])
        );
        //unknown operator falls back to equals
        $this->assertSame(
            ['Doe'],
            $this->getFreeSearchNames([['nom_adh', 99, 'doe']])
        );
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Unknown query operator: 99 (will fallback to equals)');
        //logical or between criteria
        $this->assertSame(
            ['Lecoq', 'Smith'],
            $this->getFreeSearchNames([
                ['nom_adh', $filters::OP_EQUALS, 'smith'],
                ['nom_adh', $filters::OP_EQUALS, 'lecoq', $filters::OP_OR]
            ])
        );
        //unresolvable relative date discards the criteria
        $this->assertCount(
            10,
            $this->getFreeSearchNames([['nom_adh', $filters::OP_EQUALS, '@unknown']])
        );
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Unable to resolve date `@unknown`');
    }

    /**
     * Test free search on social networks and dynamic booleans
     */
    public function testFreeSearchSocialsAndBooleans(): void
    {
        $this->logSuperAdmin();
        $filters = \Galette\Filters\AdvancedMembersList::class;

        $social = new \Galette\Entity\Social($this->zdb);
        $this->assertTrue(
            $social
                ->setType(\Galette\Entity\Social::MASTODON)
                ->setUrl('https://galette.eu/mastodon')
                ->setLinkedMember(id: $this->mids[0])
                ->store()
        );
        $mastodon = 'socials_' . \Galette\Entity\Social::MASTODON;
        $this->assertSame(
            [$this->getMemberName($this->mids[0])],
            $this->getFreeSearchNames([[$mastodon, $filters::OP_CONTAINS, 'galette.eu']])
        );
        $this->assertSame(
            [],
            $this->getFreeSearchNames([[$mastodon, $filters::OP_CONTAINS, 'nothere']])
        );

        $boolean = $this->createDynamicField(\Galette\DynamicFields\DynamicField::BOOLEAN, 'Volunteer');
        $this->storeDynamicValues([[$this->mids[0], $boolean, 1, '1']]);
        $this->assertSame(
            [$this->getMemberName($this->mids[0])],
            $this->getFreeSearchNames([['dyn_' . $boolean, $filters::OP_EQUALS, '1']])
        );
        $this->assertCount(
            9,
            $this->getFreeSearchNames([['dyn_' . $boolean, $filters::OP_EQUALS, '0']])
        );
    }

    /**
     * Test criteria matching nothing, or discarded, on groups and contributions dynamic fields
     */
    public function testAdvancedSearchUnmatchedCriteria(): void
    {
        $this->logSuperAdmin();

        //a group without any member
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Nobody');
        $this->assertTrue($group->store());
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->groups_search = ['idx' => 1, 'group' => $group->getId()];
        $this->assertSame([], $this->getNames($filters));

        //contributions dynamic boolean set, without any contribution
        $boolean = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::BOOLEAN,
            'Paid by card',
            ['form_name' => 'contrib']
        );
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contrib_dynamic = [$boolean => 1];
        $this->assertSame([], $this->getNames($filters));

        //unresolvable relative date discards the contributions criteria
        $date = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::DATE,
            'Paid on',
            ['form_name' => 'contrib']
        );
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contrib_dynamic = [$date => '@unknown'];
        $this->assertCount(10, $this->getNames($filters));
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Unable to resolve date `@unknown`');
    }

    /**
     * Test getList with contribution dynamic fields
     */
    public function testGetListContributionDynamics(): void
    {
        // Advanced search on contributions dynamic fields

        //add dynamic fields on contributions
        $field_data = [
            'form_name'         => 'contrib',
            'field_name'        => 'Dynamic text field',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => \Galette\DynamicFields\DynamicField::TEXT,
            'field_required'    => 1,
            'field_repeat'      => 1
        ];

        $tdf = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $field_data['field_type']);

        $stored = $tdf->store($field_data);
        $error_detected = $tdf->getErrors();
        $warning_detected = $tdf->getWarnings();
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $tdf->getErrors() + $tdf->getWarnings()
            )
        );
        $this->assertEmpty($error_detected, implode(' ', $tdf->getErrors()));
        $this->assertEmpty($warning_detected, implode(' ', $tdf->getWarnings()));

        //new dynamic field, of type choice.
        $values = [
            'First value',
            'Second value',
            'Third value'
        ];
        $field_data = [
            'form_name'         => 'contrib',
            'field_name'        => 'Dynamic choice field',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => \Galette\DynamicFields\DynamicField::CHOICE,
            'field_required'    => 0,
            'field_repeat'      => 1,
            'fixed_values'      => implode("\n", $values)
        ];

        $cdf = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $field_data['field_type']);

        $stored = $cdf->store($field_data);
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
        /** @var \Galette\DynamicFields\ChoiceSpecifications $specifications */
        $specifications = $cdf->getSpecifications();
        $count = count($specifications->getChoices());
        $this->assertSame(3, $count);

        //new dynamic field, of type date.
        $field_data = [
            'form_name'         => 'contrib',
            'field_name'        => 'Dynamic date field',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => \Galette\DynamicFields\DynamicField::DATE,
            'field_required'    => 0,
            'field_repeat'      => 1
        ];

        $ddf = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $field_data['field_type']);

        $stored = $ddf->store($field_data);
        $error_detected = $ddf->getErrors();
        $warning_detected = $ddf->getWarnings();
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $ddf->getErrors() + $ddf->getWarnings()
            )
        );
        $this->assertEmpty($error_detected, implode(' ', $ddf->getErrors()));
        $this->assertEmpty($warning_detected, implode(' ', $ddf->getWarnings()));

        //search on contribution dynamic text field
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contrib_dynamic = [self::notNull($tdf->getId()) => 'text value'];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(0, $list);

        $contrib = $this->container->make(\Galette\Entity\Contribution::class);

        $now = new DateTime();
        $begin_date = clone $now;
        $begin_date->sub(new \DateInterval('P1D'));
        $due_date = clone $begin_date;
        $due_date->sub(new \DateInterval('P1D'));
        $due_date->add(new \DateInterval('P1Y'));

        $cdata = [
            \Galette\Entity\Adherent::PK    => $this->mids[0],
            'type_paiement_cotis'           => \Galette\Entity\PaymentType::CASH,
            'montant_cotis'                 => 20,
            'date_enreg'                    => $begin_date->format('Y-m-d'),
            'date_debut_cotis'              => $begin_date->format('Y-m-d'),
            'date_fin_cotis'                => $due_date->format('Y-m-d'),
            \Galette\Entity\ContributionsTypes::PK  => 4, //donation in kind
            'info_field_' . $tdf->getId() . '_1' => 'A contribution with a dynamic text value set on it'
        ];
        $this->logSuperAdmin();
        $this->assertTrue($contrib->check($cdata, [], []));
        $this->assertTrue($contrib->store());
        $this->login->logout();

        $list = $members->getList();
        $this->assertCount(1, $list);

        //search on contribution dynamic date field
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $ddate = new DateTime('2020-01-01');
        $filters->contrib_dynamic = [self::notNull($ddf->getId()) => $ddate->format(__('Y-m-d'))];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(0, $list);

        $cdata += [
            'id_cotis' => $contrib->id,
            'info_field_' . $ddf->getId() . '_1' => $ddate->format(__('Y-m-d'))
        ];
        $this->logSuperAdmin();
        $this->assertTrue($contrib->check($cdata, [], []));
        $this->assertTrue($contrib->store());
        $this->login->logout();

        $list = $members->getList();
        $this->assertCount(1, $list);

        //search on contribution dynamic choice field
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contrib_dynamic = [self::notNull($cdf->getId()) => 2]; //3rd options is selected
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(0, $list);

        $cdata += [
            'id_cotis' => $contrib->id,
            'info_field_' . $cdf->getId() . '_1' => '2'
        ];
        $this->logSuperAdmin();
        $this->assertTrue($contrib->check($cdata, [], []));
        $this->assertTrue($contrib->store());
        $this->login->logout();

        $list = $members->getList();
        $this->assertCount(1, $list);

        //search on multiple contribution dynamic choice field
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contrib_dynamic = [self::notNull($cdf->getId()) => [0, 2]]; //1st OR 3rd options are selected
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        //a crafted array element posted for a dynamic choice field is dropped:
        //the scalar options still match, but nothing reaches the query as SQL
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->{'cdsc_' . $cdf->getId()} = [0, ['(SELECT 1)' => 'literal'], 2];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);
        $this->assertStringNotContainsString('(SELECT 1)', $this->zdb->query_string);
    }

    /**
     * Test advanced search ignores dynamic fields current user cannot see
     */
    public function testDynamicSearchPermissions(): void
    {
        $staff = $this->createSearchField('adh', 'Staff note', \Galette\Entity\FieldsConfig::STAFF);
        $nobody = $this->createSearchField('adh', 'Nobody note', \Galette\Entity\FieldsConfig::NOBODY);
        $contrib_staff = $this->createSearchField('contrib', 'Staff contribution note', \Galette\Entity\FieldsConfig::STAFF);

        $this->logSuperAdmin();
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $begin_date = new DateTime();
        $due_date = clone $begin_date;
        $due_date->add(new \DateInterval('P1Y'));
        $this->assertTrue($contrib->check([
            \Galette\Entity\Adherent::PK    => $this->mids[0],
            'type_paiement_cotis'           => \Galette\Entity\PaymentType::CASH,
            'montant_cotis'                 => 20,
            'date_enreg'                    => $begin_date->format('Y-m-d'),
            'date_debut_cotis'              => $begin_date->format('Y-m-d'),
            'date_fin_cotis'                => $due_date->format('Y-m-d'),
            \Galette\Entity\ContributionsTypes::PK  => 4
        ], [], []));
        $this->assertTrue($contrib->store());
        $this->login->logout();

        $values = [
            [$this->mids[0], $staff, 'adh'],
            [$this->mids[0], $nobody, 'adh'],
            [$contrib->id, $contrib_staff, 'contrib'],
        ];
        foreach ($values as [$item, $field, $form]) {
            $insert = $this->zdb->insert(\Galette\Entity\DynamicFieldsHandle::TABLE);
            $insert->values([
                'item_id'       => $item,
                'field_id'      => $field,
                'field_form'    => $form,
                'val_index'     => 1,
                'field_val'     => 'needle'
            ]);
            $this->zdb->execute($insert);
        }

        $all = ($this->container->make(\Galette\Repository\Members::class, ['filters' => new \Galette\Filters\AdvancedMembersList($this->preferences)]))->getList()->count();
        $this->assertGreaterThan(1, $all);

        $searches = [
            'staff field' => ['free', $staff],
            'inaccessible field' => ['free', $nobody],
            'staff contribution field' => ['contrib', $contrib_staff],
        ];

        //staff sees staff fields, nobody sees inaccessible ones
        $this->logSuperAdmin();
        $expected = ['staff field' => 1, 'inaccessible field' => $all, 'staff contribution field' => 1];
        foreach ($searches as $label => [$kind, $field]) {
            $this->assertSame($expected[$label], $this->countDynamicSearch($kind, $field), $label);
        }
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Advanced search on unknown or forbidden');
        $this->login->logout();

        //criteria on fields a simple member cannot see are discarded
        foreach ($searches as $label => [$kind, $field]) {
            $this->assertSame($all, $this->countDynamicSearch($kind, $field), $label);
        }
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Advanced search on unknown or forbidden');
    }

    /**
     * Count members found searching 'needle' in a dynamic field
     *
     * @param string $kind  'free' for a members field, 'contrib' for a contributions one
     * @param int    $field Field id
     */
    private function countDynamicSearch(string $kind, int $field): int
    {
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        if ($kind === 'free') {
            $filters->free_search = [
                'idx' => 1,
                'field' => 'dyn_' . $field,
                'type' => \Galette\DynamicFields\DynamicField::LINE,
                'search' => 'needle',
                'log_op' => $filters::OP_AND,
                'qry_op' => $filters::OP_CONTAINS
            ];
        } else {
            $filters->contrib_dynamic = [$field => 'needle'];
        }
        return ($this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]))->getList()->count();
    }

    /**
     * Create a line dynamic field
     *
     * @param string $form Form name
     * @param string $name Field name
     * @param int    $perm Field permission
     *
     * @return int Field id
     */
    private function createSearchField(string $form, string $name, int $perm): int
    {
        $field = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, \Galette\DynamicFields\DynamicField::LINE);
        $this->assertTrue($field->store([
            'form_name'         => $form,
            'field_name'        => $name,
            'field_perm'        => $perm,
            'field_type'        => \Galette\DynamicFields\DynamicField::LINE,
            'field_required'    => 0,
            'field_repeat'      => 1
        ]), implode(' ', $field->getErrors()));
        return (int)$field->getId();
    }

    /**
     * Test ordering members list by a dynamic field
     */
    public function testOrderByDynamicField(): void
    {
        $rank = $this->createDynamicField(\Galette\DynamicFields\DynamicField::LINE, 'Rank');
        $staff = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::LINE,
            'Staff rank',
            ['field_perm' => \Galette\Entity\FieldsConfig::STAFF]
        );
        $repeatable = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::LINE,
            'Repeatable',
            ['field_repeat' => 0]
        );
        $text = $this->createDynamicField(\Galette\DynamicFields\DynamicField::TEXT, 'Text');
        $contrib = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::LINE,
            'Contribution rank',
            ['form_name' => 'contrib']
        );

        $this->storeDynamicValues([
            [$this->mids[0], $rank, 1, 'b'],
            [$this->mids[1], $rank, 1, 'a'],
            [$this->mids[2], $rank, 1, 'c'],
            [$this->mids[3], $rank, 1, ''],
            [$this->mids[0], $staff, 1, 'b'],
            [$this->mids[1], $staff, 1, 'a'],
            [$this->mids[2], $staff, 1, 'c'],
        ]);

        $this->logSuperAdmin();
        $default = $this->getOrderedIds(new \Galette\Filters\MembersList($this->preferences));
        $this->assertCount(count($this->mids), $default);

        //empty values come last, in default order, whatever the direction
        $others = array_values(array_diff($default, array_slice($this->mids, 0, 3)));
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->orderby = 'dyn_' . $rank;
        $this->assertSame(
            array_merge([$this->mids[1], $this->mids[0], $this->mids[2]], $others),
            $this->getOrderedIds($filters)
        );
        //same field again inverts direction
        $filters->orderby = 'dyn_' . $rank;
        $this->assertSame('DESC', $filters->getDirection());
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $ids = $this->getOrderedIds($filters);
        $this->assertSame([$this->mids[2], $this->mids[0], $this->mids[1]], array_slice($ids, 0, 3));
        $this->assertEqualsCanonicalizing($others, array_slice($ids, 3));
        $members->getMembersList(count: true);
        $this->assertSame(count($this->mids), $members->getCount());

        //along with an advanced search on the same field
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->free_search = [
            'idx' => 1,
            'field' => 'dyn_' . $rank,
            'type' => \Galette\DynamicFields\DynamicField::LINE,
            'search' => '',
            'log_op' => $filters::OP_AND,
            'qry_op' => $filters::OP_NOT_EQUALS
        ];
        $filters->orderby = 'dyn_' . $rank;
        $this->assertSame([$this->mids[1], $this->mids[0], $this->mids[2]], $this->getOrderedIds($filters));

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->orderby = 'dyn_' . $staff;
        $this->assertSame(
            [$this->mids[1], $this->mids[0], $this->mids[2]],
            array_slice($this->getOrderedIds($filters), 0, 3)
        );

        //fields that cannot be sorted fall back to default order
        foreach ([$repeatable, $text, $contrib, 999999] as $field) {
            $filters = new \Galette\Filters\MembersList($this->preferences);
            $filters->orderby = 'dyn_' . $field;
            $this->assertSame($default, $this->getOrderedIds($filters), 'dyn_' . $field);
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Cannot order members by dynamic field #' . $field);
        }
        $this->login->logOut();

        //staff field cannot be used by others
        $group = $this->logGroupManager();
        $this->assertTrue($group->setMembers(array_map(
            fn(int $id) => $this->container->make(\Galette\Entity\Adherent::class, ['args' => $id]),
            array_slice($this->mids, 0, 3)
        )));
        $managed_default = $this->getOrderedIds(new \Galette\Filters\MembersList($this->preferences), managed: true);
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->orderby = 'dyn_' . $staff;
        $this->assertCount(3, $managed_default);
        $this->assertSame($managed_default, $this->getOrderedIds($filters, managed: true));
        //while fields they can see are fine
        $filters->orderby = 'dyn_' . $rank;
        $this->assertSame([$this->mids[1], $this->mids[0], $this->mids[2]], $this->getOrderedIds($filters, managed: true));
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Cannot order members by dynamic field #' . $staff);
        $this->login->logOut();
    }

    /**
     * Group managers only find members of their groups, however criteria are joined
     */
    public function testFreeSearchInManagedGroups(): void
    {
        $group = $this->logGroupManager();
        $this->login->logOut();
        $this->logSuperAdmin();
        $mine = $this->getMemberTwo();
        $this->assertTrue($group->setMembers([$mine]));
        $one = $this->getMemberOne();
        $others = array_values(array_filter(
            $this->container->make(\Galette\Repository\Members::class)->getList(as_members: true),
            fn(\Galette\Entity\Adherent $member): bool => !in_array($member->id, [$one->id, $mine->id])
        ));
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Managed by someone else');
        $this->assertTrue($group->store());
        $this->assertTrue($group->setManagers([$others[0]]));
        $this->assertTrue($group->setMembers([$others[1], $others[2]]));
        $this->login->logOut();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        $criterion = fn(int $idx, string $search, int $log_op): array => [
            'idx' => $idx,
            'field' => 'nom_adh',
            'type' => 0,
            'search' => $search,
            'log_op' => $log_op,
            'qry_op' => \Galette\Filters\AdvancedMembersList::OP_CONTAINS
        ];
        $and = \Galette\Filters\AdvancedMembersList::OP_AND;
        $or = \Galette\Filters\AdvancedMembersList::OP_OR;
        $searches = [
            [$criterion(1, '', $or)],
            [$criterion(1, '', $and), $criterion(2, '', $or)],
            [$criterion(1, 'not a name', $and), $criterion(2, '', $or)],
        ];
        foreach ($searches as $search) {
            $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
            $filters->free_search = $search;
            $this->assertSame([(int)$mine->id], $this->getOrderedIds($filters, managed: true));
            $this->assertGreaterThan(5, count($this->getOrderedIds($filters)));
        }

        //no member matches
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->free_search = [$criterion(1, 'not a name', $and), $criterion(2, 'neither', $or)];
        $this->assertSame([], $this->getOrderedIds($filters, managed: true));
    }

    /**
     * Get ordered members ids
     *
     * @param \Galette\Filters\MembersList $filters Filters
     * @param bool                         $managed Get managed members only
     *
     * @return array<int>
     */
    private function getOrderedIds(\Galette\Filters\MembersList $filters, bool $managed = false): array
    {
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getMembersList(managed: $managed, limit: false);
        $ids = [];
        foreach ($list as $member) {
            $ids[] = (int)$member->id_adh;
        }
        return $ids;
    }

    /**
     * Test getPublicList
     */
    public function testGetPublicList(): void
    {
        $members = $this->container->make(\Galette\Repository\Members::class);

        $list = $members->getPublicList(with_photos: false);
        $this->assertSame(2, $members->getCount());
        $this->assertArrayHasKey('staff', $list);
        $this->assertArrayHasKey('members', $list);

        $staff = $list['staff'];
        $list_members = $list['members'];
        $this->assertCount(1, $staff);
        $this->assertCount(1, $list_members);

        $adh = $list_members[0];

        $this->assertTrue($adh->appearsInMembersList());
        $this->assertNull($adh->picture);

        $list = $members->getPublicList(with_photos: true);
        $this->assertSame(1, $members->getCount());

        $staff = $list['staff'];
        $list_members = $list['members'];
        $this->assertCount(1, $staff);
        $this->assertCount(0, $list_members);

        $adh = $staff[0];

        $this->assertTrue($adh->appearsInMembersList());

        $this->assertTrue($adh->hasPicture());

        //listed from the picture file only
        $this->assertTrue($adh->getPicture()->delete());
        $this->assertSame(1, $members->getFilters()->counter);
        $this->assertSame(['staff' => [], 'members' => []], $members->getPublicList(with_photos: true));
        $this->assertSame(0, $members->getCount());
        //pagination follows the empty result
        $this->assertSame(0, $members->getFilters()->counter);
        $members->getFilters()->setCounter(1);
        $this->assertSame(['staff' => [], 'groups' => []], $members->getPublicStaffList(with_photos: true));
        $this->assertSame(0, $members->getFilters()->counter);
    }

    /**
     * Test search on groups
     */
    public function testGroupsSearch(): void
    {
        $members = $this->container->make(\Galette\Repository\Members::class);
        $list = $members->getList(as_members: true);
        $this->assertCount(10, $list);
        $this->assertSame(10, $members->getCount());
        //$list is then reused for search results
        $adherents = $list;

        $world_group = $this->container->make(\Galette\Entity\Group::class);
        $world_group->setName('World');
        $this->assertTrue($world_group->store());
        $world = $world_group->getId();
        $this->assertGreaterThan(0, $world);

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Europe')->setParentGroup($world);
        $this->assertTrue($group->store());
        $europe = $group->getId();
        $this->assertGreaterThan(0, $europe);
        $this->assertTrue($group->setMembers([$list[0], $list[1]]));

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Asia')->setParentGroup($world);
        $this->assertTrue($group->store());
        $asia = $group->getId();
        $this->assertGreaterThan(0, $asia);
        $this->assertTrue($group->setMembers([$list[2], $list[3]]));

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Africa')->setParentGroup($world);
        $this->assertTrue($group->store());
        $africa = $group->getId();
        $this->assertGreaterThan(0, $africa);
        $this->assertTrue($group->setMembers([$list[4], $list[5]]));

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('America')->setParentGroup($world);
        $this->assertTrue($group->store());
        $america = $group->getId();
        $this->assertGreaterThan(0, $america);
        $this->assertTrue($group->setMembers([$list[6], $list[7]]));

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Antarctica')->setParentGroup($world);
        $this->assertTrue($group->store());
        $antarctica = $group->getId();
        $this->assertGreaterThan(0, $antarctica);
        $this->assertTrue($group->setMembers([$list[8], $list[9]]));

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Activities');
        $this->assertTrue($group->store());
        $activities = $group->getId();
        $this->assertGreaterThan(0, $activities);

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Pony')->setParentGroup($activities);
        $this->assertTrue($group->store());
        $pony = $group->getId();
        $this->assertGreaterThan(0, $pony);
        //assign Members to group
        $members = [];
        for ($i = 0; $i < 5; ++$i) {
            $members[] = $list[$i];
        }
        $this->assertTrue($group->setMembers($members));
        $this->assertCount(5, $group->getMembers());

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Swimming pool')->setParentGroup($activities);
        $this->assertTrue($group->store());
        $pool = $group->getId();
        $this->assertGreaterThan(0, $pool);
        //assign Members to group
        $members = [$list[0]];
        for ($i = 5; $i < 10; ++$i) {
            $members[] = $list[$i];
        }
        $this->assertTrue($group->setMembers($members));
        $this->assertCount(6, $group->getMembers());

        //all groups/members are set up. try to find them now.
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->groups_search_log_op = \Galette\Filters\AdvancedMembersList::OP_OR;
        $filters->groups_search = ['idx' => 1, 'group' => $europe];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(2, $list);

        $filters->groups_search = ['idx' => 2, 'group' => $pony];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(5, $list);

        $filters->groups_search_log_op = \Galette\Filters\AdvancedMembersList::OP_AND;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(2, $list);

        //another try
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->groups_search_log_op = \Galette\Filters\AdvancedMembersList::OP_OR;
        $filters->groups_search = ['idx' => 1, 'group' => $africa];
        $filters->groups_search = ['idx' => 2, 'group' => $pony];
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(6, $list);

        $filters->groups_search_log_op = \Galette\Filters\AdvancedMembersList::OP_AND;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        //test addMember
        //members are in sub groups only
        $world_group = $this->container->make(\Galette\Entity\Group::class, ['args' => $world]);
        $this->assertCount(0, $world_group->getMembers());
        $world_group->addMember($adherents[2]);
        $this->assertCount(1, $world_group->getMembers());

        //add same member, again: the rejected insert is ignored, but it leaves
        //a PostgreSQL transaction unusable, and each test runs inside one
        $this->zdb->db->query('SAVEPOINT duplicate_member', \Laminas\Db\Adapter\Adapter::QUERY_MODE_EXECUTE);
        $world_group->addMember($adherents[2]);
        $this->zdb->db->query('ROLLBACK TO SAVEPOINT duplicate_member', \Laminas\Db\Adapter\Adapter::QUERY_MODE_EXECUTE);
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Query error: INSERT INTO');
        $this->assertCount(1, $world_group->getMembers());

        $world_group = $this->container->make(\Galette\Entity\Group::class, ['args' => $world]);
        $this->assertCount(1, $world_group->getMembers());

        //cannot be parent of itself; must come last, as it ends the test
        $this->expectExceptionMessage('Group `World` cannot be set as parent!');
        $world_group->setParentGroup(self::notNull($world_group->getId()));
    }

    /**
     * Test members that do not belong to any group
     */
    public function testGroupFilterNone(): void
    {
        $members = $this->container->make(\Galette\Repository\Members::class);
        $list = $members->getList(as_members: true);
        $this->assertCount(10, $list);

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->group_filter = \Galette\Repository\Members::GROUP_NONE;
        $this->assertSame(\Galette\Repository\Members::GROUP_NONE, $filters->group_filter);
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $this->assertCount(10, $members->getList());

        $parent = $this->container->make(\Galette\Entity\Group::class);
        $parent->setName('Activities');
        $this->assertTrue($parent->store());

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Pony')->setParentGroup(self::notNull($parent->getId()));
        $this->assertTrue($group->store());
        $this->assertTrue($group->setMembers([$list[0], $list[1], $list[2]]));
        //managing a group is not belonging to it
        $this->assertTrue($group->setManagers([$list[3]]));

        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $found = $members->getList();
        $this->assertCount(7, $found);
        $found_ids = [];
        foreach ($found as $member) {
            $found_ids[] = (int)$member->id_adh;
        }
        $this->assertNotContains($list[0]->id, $found_ids);
        $this->assertContains($list[3]->id, $found_ids);

        //works on advanced search as well
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->group_filter = \Galette\Repository\Members::GROUP_NONE;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $this->assertCount(7, $members->getList());

        //regular group filter still includes children groups members
        $filters->group_filter = $parent->getId();
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $this->assertCount(3, $members->getList());

        //other negative values are rejected
        $filters->group_filter = -2;
        $this->assertSame($parent->getId(), $filters->group_filter);
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            '[MembersList] Value for group filter should be an integer (integer given)'
        );
    }

    /**
     * Test reminders count
     */
    public function testGetRemindersCount(): void
    {
        $this->logSuperAdmin();
        $members = $this->container->make(\Galette\Repository\Members::class);
        $counts = $members->getRemindersCount();
        $this->assertCount(3, $counts);
        $this->assertArrayHasKey('impending', $counts);
        $this->assertArrayHasKey('late', $counts);
        $this->assertArrayHasKey('nomail', $counts);

        $this->assertSame(0, (int)$counts['impending']);
        $this->assertSame(0, (int)$counts['late']);
        $this->assertSame(0, (int)$counts['nomail']['impending']);
        $this->assertSame(0, (int)$counts['nomail']['late']);

        //create a close to be expired contribution
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $now = new DateTime();
        $begin_date = clone $now;
        $begin_date->add(new \DateInterval('P6D'));
        $begin_date->sub(new \DateInterval('P1Y'));
        $due_date = clone $begin_date;
        $due_date->sub(new \DateInterval('P1D'));
        $due_date->add(new \DateInterval('P1Y'));

        $cdata = [
            \Galette\Entity\Adherent::PK    => $this->mids[9],
            'type_paiement_cotis'           => \Galette\Entity\PaymentType::CASH,
            'montant_cotis'                 => 20,
            'date_enreg'                    => $begin_date->format('Y-m-d'),
            'date_debut_cotis'              => $begin_date->format('Y-m-d'),
            'date_fin_cotis'                => $due_date->format('Y-m-d'),
            \Galette\Entity\ContributionsTypes::PK  => 1 // annual fee
        ];
        $this->logSuperAdmin();
        $this->assertTrue($contrib->check($cdata, [], []));
        $this->assertTrue($contrib->store());
        $this->login->logout();

        $counts = $members->getRemindersCount();
        $this->assertCount(3, $counts);
        $this->assertArrayHasKey('impending', $counts);
        $this->assertArrayHasKey('late', $counts);
        $this->assertArrayHasKey('nomail', $counts);

        $this->assertSame(1, (int)$counts['impending']);
        $this->assertSame(0, (int)$counts['late']);
        $this->assertSame(0, (int)$counts['nomail']['impending']);
        $this->assertSame(0, (int)$counts['nomail']['late']);

        //create an expired contribution
        $begin_date = clone $now;
        $begin_date->sub(new \DateInterval('P30D'));
        $begin_date->sub(new \DateInterval('P1Y'));
        $due_date = clone $begin_date;
        $due_date->sub(new \DateInterval('P1D'));
        $due_date->add(new \DateInterval('P1Y'));

        $cdata = [
            \Galette\Entity\Adherent::PK    => $this->mids[8],
            'type_paiement_cotis'           => \Galette\Entity\PaymentType::CHECK,
            'montant_cotis'                 => 20,
            'date_enreg'                    => $begin_date->format('Y-m-d'),
            'date_debut_cotis'              => $begin_date->format('Y-m-d'),
            'date_fin_cotis'                => $due_date->format('Y-m-d'),
            \Galette\Entity\ContributionsTypes::PK  => 1 // annual fee
        ];
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $this->logSuperAdmin();
        $this->assertTrue($contrib->check($cdata, [], []));
        $this->assertTrue($contrib->store());
        $this->login->logout();

        $counts = $members->getRemindersCount();
        $this->assertCount(3, $counts);
        $this->assertArrayHasKey('impending', $counts);
        $this->assertArrayHasKey('late', $counts);
        $this->assertArrayHasKey('nomail', $counts);

        $this->assertSame(1, (int)$counts['impending']);
        $this->assertSame(1, (int)$counts['late']);
        $this->assertSame(0, (int)$counts['nomail']['impending']);
        $this->assertSame(0, (int)$counts['nomail']['late']);

        //member without email
        $this->logSuperAdmin();
        $nomail = $this->container->make(\Galette\Entity\Adherent::class);
        $this->assertTrue($nomail->load($this->mids[9]));
        $nomail->setDuplicate();
        $this->assertTrue($nomail->check(['login' => 'nomail_login'], [], []));
        $stored = $nomail->store();
        if (!$stored) {
            var_dump($nomail->getErrors());
        }
        $this->assertTrue($nomail->store());
        $this->login->logout();
        $nomail_id = $nomail->id;

        //create an expired contribution without email
        $cdata = [
            \Galette\Entity\Adherent::PK    => $nomail_id,
            'type_paiement_cotis'           => \Galette\Entity\PaymentType::CHECK,
            'montant_cotis'                 => 20,
            'date_enreg'                    => $begin_date->format('Y-m-d'),
            'date_debut_cotis'              => $begin_date->format('Y-m-d'),
            'date_fin_cotis'                => $due_date->format('Y-m-d'),
            \Galette\Entity\ContributionsTypes::PK  => 1 // annual fee
        ];
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $this->logSuperAdmin();
        $this->assertTrue($contrib->check($cdata, [], []));
        $this->assertTrue($contrib->store());
        $this->login->logout();

        $counts = $members->getRemindersCount();
        $this->assertCount(3, $counts);
        $this->assertArrayHasKey('impending', $counts);
        $this->assertArrayHasKey('late', $counts);
        $this->assertArrayHasKey('nomail', $counts);

        $this->assertSame(1, (int)$counts['impending']);
        $this->assertSame(1, (int)$counts['late']);
        $this->assertSame(0, (int)$counts['nomail']['impending']);
        $this->assertSame(1, (int)$counts['nomail']['late']);

        //cleanup contribution
        $delete = $this->zdb->delete(\Galette\Entity\Contribution::TABLE);
        $delete->where([\Galette\Entity\Adherent::PK => $nomail_id]);
        $this->zdb->execute($delete);

        //create a close to be expired contribution without email
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $begin_date = clone $now;
        $begin_date->add(new \DateInterval('P6D'));
        $begin_date->sub(new \DateInterval('P1Y'));
        $due_date = clone $begin_date;
        $due_date->sub(new \DateInterval('P1D'));
        $due_date->add(new \DateInterval('P1Y'));

        $cdata = [
            \Galette\Entity\Adherent::PK    => $nomail_id,
            'type_paiement_cotis'           => \Galette\Entity\PaymentType::CASH,
            'montant_cotis'                 => 20,
            'date_enreg'                    => $begin_date->format('Y-m-d'),
            'date_debut_cotis'              => $begin_date->format('Y-m-d'),
            'date_fin_cotis'                => $due_date->format('Y-m-d'),
            \Galette\Entity\ContributionsTypes::PK  => 1 // annual fee
        ];
        $this->logSuperAdmin();
        $this->assertTrue($contrib->check($cdata, [], []));
        $this->assertTrue($contrib->store());
        $this->login->logout();

        $counts = $members->getRemindersCount();
        $this->assertCount(3, $counts);
        $this->assertArrayHasKey('impending', $counts);
        $this->assertArrayHasKey('late', $counts);
        $this->assertArrayHasKey('nomail', $counts);

        $this->assertSame(1, (int)$counts['impending']);
        $this->assertSame(1, (int)$counts['late']);
        $this->assertSame(1, (int)$counts['nomail']['impending']);
        $this->assertSame(0, (int)$counts['nomail']['late']);

        //cleanup contribution
        $delete = $this->zdb->delete(\Galette\Entity\Contribution::TABLE);
        $delete->where([\Galette\Entity\Adherent::PK => $nomail_id]);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(\Galette\Entity\Adherent::TABLE);
        $delete->where(['id_adh' => $nomail_id]);
        $this->zdb->execute($delete);
        $this->login->logout();
    }

    /**
     * Test dropdown members
     */
    public function testGetDropdownMembers(): void
    {
        $this->logSuperAdmin();
        $members = $this->container->make(\Galette\Repository\Members::class);
        $this->logSuperAdmin();
        $dropdown = $members->getDropdownMembers();
        $this->assertCount(10, $dropdown);
        $this->login->logOut();
    }

    /**
     * Test getArrayList
     */
    public function testGetArrayList(): void
    {
        $members = $this->container->make(\Galette\Repository\Members::class);
        $this->logSuperAdmin();

        $this->assertFalse($members->getArrayList($this->mids[0]));

        $selected = [
            $this->mids[0],
            $this->mids[3],
            $this->mids[6],
            $this->mids[9]
        ];
        $list = $members->getArrayList($selected, ['nom_adh', 'prenom_adh']);
        $this->assertIsArray($list);
        $this->assertCount(4, $list);

        //invalid and duplicated ids are dropped
        $list = $members->getArrayList(['abc', -1, 0, $this->mids[0], (string)$this->mids[0]]);
        $this->assertIsArray($list);
        $this->assertCount(1, $list);
        $this->assertFalse($members->getArrayList(['abc', -1, 0]));

        //a posted array element must never reach the query as SQL
        $list = $members->getArrayList([['(SELECT 1)' => 'literal'], $this->mids[0]]); //@phpstan-ignore argument.type
        $this->assertIsArray($list);
        $this->assertCount(1, $list);
        $this->assertStringNotContainsString('(SELECT 1)', $this->zdb->query_string);
        $this->assertFalse($members->getArrayList([['(SELECT 1)' => 'literal']])); //@phpstan-ignore argument.type

        //anonymous users cannot get anything...
        $this->login->logOut();
        $this->assertFalse($members->getArrayList($selected));
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Trying to list members without being logged in.');

        //...unless explicitly unscoped (internal use)
        $list = $members->getArrayList($selected, unscoped: true);
        $this->assertIsArray($list);
        $this->assertCount(4, $list);
    }

    /**
     * Test getArrayList is restricted to members current user can see
     */
    public function testGetArrayListScope(): void
    {
        $this->logSuperAdmin();

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Scoped');
        $this->assertTrue($group->store());
        $gid = self::notNull($group->getId());
        $this->assertTrue($group->setMembers([
            $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->mids[0]]),
            $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->mids[1]])
        ]));
        $this->assertTrue($group->setManagers([
            $this->container->make(\Galette\Entity\Adherent::class, ['args' => $this->mids[2]])
        ]));

        //mids[5] is a child of mids[4]
        $insert = $this->zdb->insert(\Galette\Entity\Adherent::PARENTS_TABLE);
        $insert->values([
            \Galette\Entity\Adherent::PK => $this->mids[5],
            'id_parent' => $this->mids[4],
            'creation_date' => date('Y-m-d H:i:s')
        ]);
        $this->zdb->execute($insert);
        $this->login->logOut();

        $all = $this->mids;

        //group manager: members of managed groups, and themselves
        $members = $this->container->make(
            \Galette\Repository\Members::class,
            ['login' => $this->getFakeLogin($this->mids[2], [$gid])]
        );
        $list = $members->getArrayList($all);
        $this->assertIsArray($list);
        $ids = array_map(
            fn($member) => (int)$member->id,
            $list
        );
        sort($ids);
        $this->assertSame([$this->mids[0], $this->mids[1], $this->mids[2]], $ids);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'requested 10 member(s), only 3 are accessible or exist.');

        $this->assertSame([], $members->getArrayList([$this->mids[3], $this->mids[9]]));
        $this->expectLogEntry(\Analog\Analog::WARNING, 'requested 2 member(s), only 0 are accessible or exist.');

        //simple member: themselves and their children
        $members = $this->container->make(
            \Galette\Repository\Members::class,
            ['login' => $this->getFakeLogin($this->mids[4])]
        );
        $list = $members->getArrayList($all);
        $this->assertIsArray($list);
        $ids = array_map(
            fn($member) => (int)$member->id,
            $list
        );
        sort($ids);
        $this->assertSame([$this->mids[4], $this->mids[5]], $ids);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'requested 10 member(s), only 2 are accessible or exist.');

        //unscoped
        $list = $members->getArrayList($all, unscoped: true);
        $this->assertIsArray($list);
        $this->assertCount(10, $list);
    }

    /**
     * Get a logged in login instance, without going through authentication
     *
     * @param int        $id             Member id
     * @param array<int> $managed_groups Managed groups ids
     */
    private function getFakeLogin(int $id, array $managed_groups = []): \Galette\Core\Login
    {
        $login = new class ($this->zdb, $this->i18n) extends \Galette\Core\Login {
            /**
             * Log in as a regular member
             *
             * @param array<int> $managed_groups Managed groups ids
             */
            public function fakeLogin(array $managed_groups): void
            {
                $this->logged = true;
                $this->managed_groups = $managed_groups;
            }
        };
        $login->setId($id);
        $login->fakeLogin($managed_groups);
        $this->assertTrue($login->isLogged());
        $this->assertFalse($login->isStaff());
        $this->assertSame(count($managed_groups) > 0, $login->isGroupManager());
        return $login;
    }

    /**
     * Test members removal with dependencies
     */
    public function testRemoveMembersWDeps(): void
    {
        $this->logSuperAdmin();

        //Filter on inactive accounts
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->filter_account = \Galette\Repository\Members::INACTIVE_ACCOUNT;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        $member_data = self::notNull($list->current());
        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => (int)$member_data[\Galette\Entity\Adherent::PK]]);

        //add member as sender for a mailing
        $values = [
            'mailing_sender'            => $member->id,
            'mailing_sender_name'       => 'test',
            'mailing_sender_address'    => 'test@test.com',
            'mailing_subject'           => $this->seed,
            'mailing_body'              => 'a mailing',
            'mailing_date'              => '2015-01-01 00:00:00',
            'mailing_recipients'        => \Galette\Core\Galette::jsonEncode([]),
            'mailing_sent'              => true
        ];
        $insert = $this->zdb->insert(\Galette\Core\MailingHistory::TABLE);
        $insert->values($values);
        $this->zdb->execute($insert);

        $this->assertFalse($members->removeMembers(self::notNull($member->id)));
        $this->assertSame(['Cannot remove a member who still have dependencies (mailings, ...)'], $members->getErrors());
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'Query error: DELETE FROM ' . ($this->zdb->isPostgres() ? '"galette_adherents"' : '`galette_adherents`')
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Member still have existing dependencies in the database');
        /** @var \ArrayObject<string, int|string> $warning */
        $warning = new \ArrayObject([
            'Level' => 'Error',
            'Code'  => 1451,
            'Message' => sprintf(
                "Cannot delete or update a parent row: a foreign key constraint fails (`%s`.`galette_mailing_history`, CONSTRAINT `galette_mailing_history_ibfk_1` FOREIGN KEY (`mailing_sender`) REFERENCES `galette_adherents` (`id_adh`) ON UPDATE CASCADE)",
                $this->zdb->getDatabase()
            )
        ]);
        $this->expected_mysql_warnings[] = $warning;

        //a rollback has been processed, member and mailing no longer exists.
    }

    /**
     * Test members removal
     */
    public function testRemoveMembers(): void
    {
        $this->logSuperAdmin();

        //Filter on inactive accounts
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->filter_account = \Galette\Repository\Members::INACTIVE_ACCOUNT;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $list = $members->getList();

        $this->assertCount(1, $list);

        $member_data = self::notNull($list->current());
        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => (int)$member_data[\Galette\Entity\Adherent::PK]]);

        //add member as sender for a mailing
        $mailhist = new \Galette\Core\MailingHistory($this->zdb, $this->login, $this->preferences);

        $values = [
            'mailing_sender'            => $member->id,
            'mailing_sender_name'       => 'test',
            'mailing_sender_address'    => 'test@test.com',
            'mailing_subject'           => $this->seed,
            'mailing_body'              => 'a mailing',
            'mailing_date'              => '2015-01-01 00:00:00',
            'mailing_recipients'        => \Galette\Core\Galette::jsonEncode([]),
            'mailing_sent'              => true
        ];
        $insert = $this->zdb->insert(\Galette\Core\MailingHistory::TABLE);
        $insert->values($values);
        $this->zdb->execute($insert);
        $mailing_id = $this->zdb->getLastGeneratedValue($mailhist);

        //remove mailing so member can be removed
        $this->assertTrue($mailhist->removeEntries($mailing_id, $this->history));
        $this->assertTrue($members->removeMembers(self::notNull($member->id)));
        $this->login->logOut();
    }

    /**
     * Test a posted array element cannot inject SQL nor remove a member
     */
    public function testRemoveMembersArrayInjection(): void
    {
        $this->logSuperAdmin();

        $members = $this->container->make(\Galette\Repository\Members::class);
        $before = $members->getList()->count();
        $this->assertGreaterThan(0, $before);

        //a crafted array element is dropped: no member is removed, no SQL injected
        $members->removeMembers([['(SELECT 515151)' => 'literal']]); //@phpstan-ignore argument.type
        $this->assertStringNotContainsString('(SELECT 515151)', $this->zdb->query_string);
        $this->assertCount($before, $this->container->make(\Galette\Repository\Members::class)->getList());

        $this->login->logOut();
    }

    /**
     * Test member.before_remove is emitted before deletion, within the transaction
     */
    public function testRemoveMembersEmitsBeforeRemove(): void
    {
        $member = $this->getMemberTwo();
        $id = (int)$member->id;
        $this->assertTrue((new \Galette\Util\FakeData())->addPhoto($member));

        $seen = null;
        $emitter = $this->container->get(\League\Event\EventDispatcher::class);
        $emitter->subscribeOnceTo(
            'member.before_remove',
            function (\Galette\Events\GaletteEvent $event) use (&$seen): void {
                $removed = $event->getObject();
                $this->assertInstanceOf(\ArrayObject::class, $removed);
                $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
                $select->where([\Galette\Entity\Adherent::PK => $removed->id_adh]);
                $seen = [
                    'id'             => (int)$removed->id_adh,
                    'exists'         => $this->zdb->execute($select)->count() === 1,
                    'in_transaction' => $this->zdb->inTransaction(),
                    'picture'        => (new \Galette\Core\Picture($removed->id_adh))->hasPicture()
                ];
            }
        );

        $members = $this->container->make(\Galette\Repository\Members::class);
        $this->assertTrue($members->removeMembers($id));
        $this->assertSame(['id' => $id, 'exists' => true, 'in_transaction' => true, 'picture' => true], $seen);
        //picture file is removed once changes are committed
        $this->assertFalse((new \Galette\Core\Picture($id))->hasPicture());
    }

    /**
     * Test removing a member removes its contributions and transactions through their entities
     */
    public function testRemoveMembersEmitsContributionsAndTransactionsEvents(): void
    {
        $this->logSuperAdmin();
        $member_two = $this->getMemberTwo();
        $member_one = $this->getMemberOne();

        $transaction = $this->container->make(\Galette\Entity\Transaction::class);
        $this->assertTrue($transaction->check([
            'id_adh' => $member_one->id,
            'trans_date' => date('Y-m-d'),
            'trans_amount' => 92,
            'trans_desc' => 'FAKER' . $this->seed,
            'type_paiement_trans' => 6,
        ], [], []));
        $this->assertTrue($transaction->store($this->history));

        $data = ['montant_cotis' => 46, \Galette\Entity\Transaction::PK => $transaction->id] + $this->getContribData();
        $own_contrib = $this->createContrib($data);
        $other_contrib = $this->createContrib(
            [\Galette\Entity\Adherent::PK => $member_two->id] + $data,
            $this->container->make(\Galette\Entity\Contribution::class, ['args' => ['type' => $data['id_type_cotis']]])
        );

        $removed = [];
        $emitter = $this->container->get(\League\Event\EventDispatcher::class);
        foreach (['contribution.remove', 'transaction.remove'] as $event_name) {
            $emitter->subscribeOnceTo(
                $event_name,
                function (\Galette\Events\GaletteEvent $event) use (&$removed): void {
                    $object = $event->getObject();
                    if ($object instanceof \Galette\Entity\Contribution || $object instanceof \Galette\Entity\Transaction) {
                        $removed[] = [$event->eventName(), $object->id];
                    }
                }
            );
        }

        $members = $this->container->make(\Galette\Repository\Members::class);
        $this->assertTrue($members->removeMembers((int)$member_one->id));
        $this->assertSame(
            [['contribution.remove', $own_contrib->id], ['transaction.remove', $transaction->id]],
            $removed
        );

        //contribution of another member is kept, without its link to the removed transaction
        $select = $this->zdb->select(\Galette\Entity\Contribution::TABLE);
        $select->where([\Galette\Entity\Contribution::PK => $other_contrib->id]);
        $row = $this->zdb->execute($select)->current();
        $this->assertNotNull($row);
        $this->assertNull($row->{\Galette\Entity\Transaction::PK});
        $this->login->logOut();
    }

    /**
     * Test a failing member.before_remove listener cancels removal
     */
    public function testRemoveMembersBeforeRemoveFailure(): void
    {
        $member = $this->getMemberTwo();
        $id = (int)$member->id;
        $this->assertTrue((new \Galette\Util\FakeData())->addPhoto($member));

        $emitter = $this->container->get(\League\Event\EventDispatcher::class);
        $emitter->subscribeOnceTo(
            'member.before_remove',
            function (): void {
                throw new \RuntimeException('Plugin refuses');
            }
        );

        $members = $this->container->make(\Galette\Repository\Members::class);
        try {
            $members->removeMembers($id);
            $this->fail('Exception expected');
        } catch (\RuntimeException $e) {
            $this->assertSame('Plugin refuses', $e->getMessage());
        }
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Unable to delete selected member(s) | Plugin refuses');
        //rolled back to its savepoint: the test transaction survives, and so does the member
        $this->assertTrue($this->zdb->inTransaction());
        $this->assertTrue($this->container->make(\Galette\Entity\Adherent::class)->load($id));

        //picture file is kept, as everything else
        $picture = new \Galette\Core\Picture($id);
        $this->assertTrue($picture->hasPicture());
        $this->assertTrue($picture->delete());
    }

    /**
     * Test a member with attached members cannot be removed alone
     */
    public function testRemoveMembersWithChildren(): void
    {
        $parent = $this->getMemberOne();

        $this->logSuperAdmin();
        $child = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parents'       => [$parent->id],
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $this->assertSame([$parent->id], $child->getParentIds());

        $exists = function (int ...$ids): int {
            $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
            $select->where->in(\Galette\Entity\Adherent::PK, $ids);
            return $this->zdb->execute($select)->count();
        };

        //parent cannot be removed while a member is attached to it
        $members = $this->container->make(\Galette\Repository\Members::class);
        $this->assertFalse($members->removeMembers(self::notNull($parent->id)));
        $this->assertSame(
            ['Cannot remove the only parent of a member: detach or remove that member first'],
            $members->getErrors()
        );
        $this->expectNoLogEntry();
        $this->assertSame(2, $exists(self::notNull($parent->id), self::notNull($child->id)));

        //a parent can be removed when another one is left
        $other = $this->getMemberTwo();
        $this->logSuperAdmin();
        $this->assertTrue($child->check(['parents' => [$parent->id, $other->id]], [], []));
        $this->assertTrue($child->store());
        $members = $this->container->make(\Galette\Repository\Members::class);
        $this->assertTrue($members->removeMembers(self::notNull($other->id)));
        $this->assertSame([], $members->getErrors());
        $this->assertSame(0, $exists(self::notNull($other->id)));
        $child = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $child->id]);
        $this->assertSame([$parent->id], $child->getParentIds());

        //but not all parents at once
        $other = $this->getMemberTwo();
        $this->logSuperAdmin();
        $this->assertTrue($child->check(['parents' => [$parent->id, $other->id]], [], []));
        $this->assertTrue($child->store());
        $members = $this->container->make(\Galette\Repository\Members::class);
        $this->assertFalse($members->removeMembers([self::notNull($parent->id), self::notNull($other->id)]));
        $this->assertSame(
            ['Cannot remove the only parent of a member: detach or remove that member first'],
            $members->getErrors()
        );
        $this->assertSame(3, $exists(self::notNull($parent->id), self::notNull($other->id), self::notNull($child->id)));

        //parents and child can be removed together
        $members = $this->container->make(\Galette\Repository\Members::class);
        $this->assertTrue($members->removeMembers([self::notNull($parent->id), self::notNull($child->id)]));
        $this->assertSame([], $members->getErrors());
        $this->assertSame(0, $exists(self::notNull($parent->id), self::notNull($child->id)));
        $this->assertSame(1, $exists(self::notNull($other->id)));
    }

    /**
     * Test members proposed as parent
     */
    public function testGetDropdownMembersAsParents(): void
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

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->show = 0;
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);

        $list = $members->getDropdownMembers();
        $this->assertArrayHasKey($parent->id, $list);
        $this->assertArrayHasKey($other->id, $list);
        $this->assertArrayHasKey($child->id, $list);

        //attached members cannot be parents, nor can the member itself
        $list = $members->getDropdownMembers(parents: true, child: $other->id);
        $this->assertArrayHasKey($parent->id, $list);
        $this->assertArrayNotHasKey($other->id, $list);
        $this->assertArrayNotHasKey($child->id, $list);

        //current parent is kept
        $list = $members->getDropdownMembers(current: $parent->id, parents: true, child: $child->id);
        $this->assertArrayHasKey($parent->id, $list);
        $this->assertArrayNotHasKey($child->id, $list);

        //members others are attached to cannot be children, nor can the member itself
        $list = $members->getDropdownMembers(children: true, parent: $other->id);
        $this->assertArrayNotHasKey($parent->id, $list);
        $this->assertArrayNotHasKey($other->id, $list);
        $this->assertArrayHasKey($child->id, $list);

        //children of a new member
        $list = $members->getDropdownMembers(children: true);
        $this->assertArrayNotHasKey($parent->id, $list);
        $this->assertArrayHasKey($other->id, $list);
        $this->assertArrayHasKey($child->id, $list);

        //following lists are not restricted
        $this->assertArrayHasKey($child->id, $members->getDropdownMembers());
        $this->assertArrayHasKey($parent->id, $members->getDropdownMembers());
    }
}
