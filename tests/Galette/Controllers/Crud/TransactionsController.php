<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Safe\DateTime;
use Galette\Tests\GaletteRoutingTestCase;

use function Safe\file_put_contents;
use function Safe\filesize;
use function Safe\unlink;

/**
 * Transactions controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class TransactionsController extends GaletteRoutingTestCase
{
    protected int $seed = 20250716083517;

    private \Galette\Entity\Transaction $transaction;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->adh = $this->container->make(\Galette\Entity\Adherent::class);
    }

    /**
     * Create test transactions in database
     *
     * @param array<string, mixed> $data Data to set
     */
    private function createTransaction(array $data = []): \Galette\Entity\Transaction
    {
        $date = new DateTime();
        $data = array_merge(
            [
                'id_adh' => $this->adh->id,
                'trans_date' => $date->format('Y-m-d'),
                'trans_amount' => 92,
                'payment_type' => 3, //bank check
            ],
            $data
        );
        $data['trans_desc'] = 'FAKER' . $this->seed;

        $this->transaction = $this->container->make(\Galette\Entity\Transaction::class);
        $check = $this->transaction->check($data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $store = $this->transaction->store($this->history);
        $this->assertTrue($store);
        return $this->transaction;
    }

    /**
     * Test list actions follow each permission: attaching contributions happens on the edit page
     */
    public function testListActionsAttachOnly(): void
    {
        $this->revokeFromRole(
            \Galette\Access\Roles::MANAGER,
            ['transaction:create', 'transaction:edit', 'transaction:delete']
        );
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['transaction:read', 'transaction:attach']);
        try {
            $this->logSuperAdmin();
            $member_two = $this->getMemberTwo();
            $transaction = $this->createTransaction();
            $this->login->logOut();

            $group = $this->logGroupManager();
            $this->assertTrue($group->setMembers([$member_two]));

            $test_response = $this->app->handle(
                $this->createRequest('contributions', ['type' => 'transactions'])
            );
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString(
                'href="' . $this->routeparser->urlFor('editTransaction', ['id' => (string)$transaction->id]) . '"',
                $body
            );
            $this->assertStringNotContainsString(
                $this->routeparser->urlFor('removeContribution', ['type' => 'transactions', 'id' => (string)$transaction->id]),
                $body
            );
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MANAGER, ['transaction:read', 'transaction:attach']);
            $this->grantToRole(
                \Galette\Access\Roles::MANAGER,
                ['transaction:create', 'transaction:edit', 'transaction:delete']
            );
            $this->login->logOut();
        }
    }

    /**
     * Test transactions list
     */
    public function testList(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $transaction_one = $this->createTransaction();

        $member_two = $this->getMemberTwo();
        $transaction_two = $this->createTransaction();
        $this->login->logOut();

        $route_name = 'contributions';
        $route_arguments = ['type' => 'transactions'];
        $request = $this->createRequest($route_name, $route_arguments);

        $controller = new \Galette\Controllers\Crud\TransactionsController($this->container);
        $filter_name = $controller->getFilterName('transactions');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with simple member: can show its own transactions only
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);
        $this->assertSame($member_one->id, $transaction_one->member);
        $request = $this->createRequest($route_name, $route_arguments);

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '<div class="ui label">1 transaction</div>',
            $body
        );
        //member transaction is listed
        $this->assertStringContainsString(
            (string)$transaction_one->id,
            $body
        );

        $this->logSuperAdmin();
        //add a child member to first member
        $child_data = [
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parent_id'     => $member_one->id,
            'attach'        => true,
            'login_adh'     => 'child.johny.doe',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $child = $this->createMember($child_data);
        $cid = $child->id;

        $data = [
            'id_adh' => $cid,
            'trans_date' => '2020-05-01',
            'trans_amount' => 42,
        ];
        $child_transaction = $this->createTransaction($data);
        $this->login->logOut();

        //simple member can show its own contributions and children ones
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);
        $this->assertSame($member_one->id, $transaction_one->member);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '<div class="ui label">2 transactions</div>',
            $body
        );
        //member transaction is listed
        $this->assertStringContainsString(
            (string)$transaction_one->id,
            $body
        );
        //member child contribution is listed
        $this->assertStringContainsString(
            (string)$child_transaction->id,
            $body
        );

        //when showing "my transactions"; shows only member transactions
        $request = $this->createRequest('myContributions', $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '<div class="ui label">1 transaction</div>',
            $body
        );
        //member contribution is listed
        $this->assertStringContainsString(
            (string)$transaction_one->id,
            $body
        );

        //cannot show contributions of another member
        $request = $this->createRequest($route_name, $route_arguments + ['option' => 'member', 'value' => (string)$member_two->id]);
        $test_response = $this->app->handle($request);
        $this->expectLogEntry(\Analog\Analog::WARNING, sprintf('Trying to display transactions for member #%1$s without appropriate ACLs', $member_two->id));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '<div class="ui label">1 transaction</div>',
            $body
        );
        //member contribution is listed
        $this->assertStringContainsString(
            (string)$transaction_one->id,
            $body
        );

        //can show transactions of children
        $request = $this->createRequest($route_name, $route_arguments + ['option' => 'member', 'value' => (string)$child->id]);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '<div class="ui label">1 transaction</div>',
            $body
        );
        //member child contribution is listed
        $this->assertStringContainsString(
            (string)$child_transaction->id,
            $body
        );
        $this->login->logout();

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertSame($m2data['login_adh'], $member_two->login);
        $this->assertSame($member_two->id, $transaction_two->member);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        //FIXME: should not happen
        $this->expectLogEntry(\Analog\Analog::WARNING, sprintf('Trying to display transactions for member #%1$s without appropriate ACLs', $child->id));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '<div class="ui label">1 transaction</div>',
            $body
        );
        //second member contribution is listed
        $this->assertStringContainsString(
            (string)$transaction_two->id,
            $body
        );
        $this->login->logOut();

        //set member as staff
        $staff_member = $this->getStaffMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        unset($this->session->$filter_name);
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '<div class="ui label">3 transactions</div>',
            $body
        );
        //member one contribution is listed
        $this->assertStringContainsString(
            (string)$transaction_one->id,
            $body
        );
        //member child contribution is listed
        $this->assertStringContainsString(
            (string)$child_transaction->id,
            $body
        );
        //second member contribution is listed
        $this->assertStringContainsString(
            (string)$transaction_two->id,
            $body
        );

        $this->login->logout();

        //reset staff status
        $this->resetStaffStatus($staff_member, $member_one);

        //set member as admin
        $adm_member = $this->getAdminMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        unset($this->session->$filter_name);
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '<div class="ui label">3 transactions</div>',
            $body
        );
        //member one contribution is listed
        $this->assertStringContainsString(
            (string)$transaction_one->id,
            $body
        );
        //member child contribution is listed
        $this->assertStringContainsString(
            (string)$child_transaction->id,
            $body
        );
        //second member contribution is listed
        $this->assertStringContainsString(
            (string)$transaction_two->id,
            $body
        );

        //reset admin status
        $this->resetAdminStatus($adm_member);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two, $child]));

        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //by default, group manager can only see its own transactions
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '<div class="ui label">1 transaction</div>',
            $body
        );
        //second member contribution is listed
        $this->assertStringContainsString(
            (string)$transaction_two->id,
            $body
        );

        //change preferences so managers can see group members contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:read');

        unset($this->session->$filter_name);
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:read');

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '<div class="ui label">3 transactions</div>',
            $body
        );
        //member one contribution is listed
        $this->assertStringContainsString(
            (string)$transaction_one->id,
            $body
        );
        //member child contribution is listed
        $this->assertStringContainsString(
            (string)$child_transaction->id,
            $body
        );
        //second member contribution is listed
        $this->assertStringContainsString(
            (string)$transaction_two->id,
            $body
        );
    }

    /**
     * Test transactions filters
     */
    public function testListFilter(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $transaction_one = $this->createTransaction();
        $this->login->logOut();

        $filterroute_name = 'filterContributions';
        $filterroute_arguments = ['type' => 'transactions'];

        //filter request with correct transaction
        $request = $this->createRequest($filterroute_name, $filterroute_arguments, 'POST');
        $request = $request->withParsedBody(['end_date_filter' => $transaction_one->date]);

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);
        $this->assertSame($member_one->id, $transaction_one->member);

        $route_name = 'contributions';
        $route_arguments = ['type' => 'transactions'];

        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor($route_name, $route_arguments)]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '<div class="ui label">1 transaction</div>',
            $body
        );
        //member contribution is listed
        $this->assertStringContainsString(
            (string)$transaction_one->id,
            $body
        );

        //filter request to exclude transaction
        $request = $this->createRequest($filterroute_name, $filterroute_arguments, 'POST');
        $request = $request->withParsedBody(['end_date_filter' => '2020-01-01']);

        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor($route_name, $route_arguments)]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '<div class="ui label">0 transactions</div>',
            $body
        );
    }

    /**
     * Test contributions add page
     */
    public function testAddPage(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());

        $route_name = 'addTransaction';

        //login is required to access this page
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can access add page
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $this->login->logout();

        //test with simple member: refused from authenticate middleware
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);
        $this->login->logout();

        //set member as staff
        $staff_member = $this->getStaffMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);

        $this->login->logOut();
        //reset statut
        $this->resetStaffStatus($staff_member, $member_one);

        //set member as admin
        $adm_member = $this->getAdminMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);

        $this->login->logOut();
        //reset admin status
        $this->resetAdminStatus($adm_member);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //with default preferences, groups manager cannot access add page
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        //change preferences so managers can see group members contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:create');

        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:create');

        $this->expectOK($test_response);

        $this->login->logout();

        $this->logSuperAdmin();
        //add a new member
        $member_three_data = [
            'nom_adh'       => 'Nongroupmember',
            'prenom_adh'    => 'Joe',
            'login_adh'     => 'non.group.member',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $member_three = $this->createMember($member_three_data);
        $this->login->logout();

        //simulate error while saving, values are kept in session
        $transaction = $this->container->make(\Galette\Entity\Transaction::class);
        $date = new DateTime();
        $tdata = [
            'id_adh' => $member_three->id, //member not part of "Group 1"
            'trans_date' => $date->format('Y-m-d'),
            'trans_amount' => 92,
            'payment_type' => 3, //bank check
            'trans_desc' => 'FAKER' . $this->seed
        ];
        $check = $transaction->check($tdata, [], []);
        $this->assertSame(
            [
                '- Please select a member from a group you manage.',
                //a transaction always belongs to a member
                '- Mandatory field <a href="#id_adh">Originator</a> empty.'
            ],
            $check
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Please select a member from a group you manage');
        $this->session->form_values_transaction_new = $tdata;

        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        //change preferences so managers can create transactions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:create');

        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:create');

        $this->expectOK($test_response);

        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('New transaction', $body);
        //member_one is listed
        $this->assertStringContainsString(
            $member_one->getNameWithCase(
                name: $member_one->name,
                surname: $member_one->surname,
                title: false,
                id: (int)$member_one->id,
                nick: $member_one->nickname
            ),
            $body
        );
        //member_two is listed
        $this->assertStringContainsString(
            $member_two->getNameWithCase(
                name: $member_two->name,
                surname: $member_two->surname,
                title: false,
                id: (int)$member_two->id,
                nick: $member_two->nickname
            ),
            $body
        );
        //member_three is not listed
        $this->assertStringNotContainsStringIgnoringCase($member_three->name, $body);

        $this->login->logout();
    }

    /**
     * Test transactions edit page
     */
    public function testEditPage(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());

        $this->logSuperAdmin();
        $this->createTransaction();
        $this->login->logout();

        $route_name = 'editTransaction';
        $route_arguments = ['id' => (string)$this->transaction->id];

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can access add page
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);

        //transaction that does not exist
        $request = $this->createRequest($route_name, ['id' => '999999'] + $route_arguments);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'transactions'])]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'No transaction #999999');
        $this->expectFlashData(['error_detected' => ['Unable to load transaction #999999!']]);

        $this->login->logout();

        //test with simple member: refused from authenticate middleware
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());
        $request = $this->createRequest($route_name, $route_arguments);

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);
        $this->login->logout();

        //set member as staff
        $staff_member = $this->getStaffMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);

        $this->login->logOut();
        //reset staff statut
        $this->resetStaffStatus($staff_member, $member_one);

        //set member as admin
        $adm_member = $this->getAdminMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $body = (string)$test_response->getBody();
        $this->expectOK($test_response);
        //check for submit form requirements
        $this->assertStringContainsString('<button type="submit" name="valid"', $body, 'Submit button not found');

        $this->login->logOut();
        //reset admin status
        $this->resetAdminStatus($adm_member);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //groups manager: refused per default configuration
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        //change preferences so managers can access transaction edit page
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:attach']);
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $body = (string)$test_response->getBody();

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:read');
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:create');

        //groups manager: allowed to display edit page per configuration - to attach/detach contributions
        $this->expectOK($test_response);

        $this->assertStringNotContainsString(
            'Remove transaction',
            $body
        );
        //check for submit form requirements
        $this->assertStringNotContainsString('<button type="submit" name="valid"', $body, 'Submit button found!');

        //all attachments features are present
        $this->assertStringContainsString($this->routeparser->urlFor('addContribution', ['type' => \Galette\Entity\Contribution::TYPE_FEE]), $body);
        $this->assertStringContainsString($this->routeparser->urlFor('addContribution', ['type' => \Galette\Entity\Contribution::TYPE_DONATION]), $body);
        $this->assertStringContainsString('id="contribslist"', $body);

        //change preferences so managers cannot create contributions but can see them
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:attach']);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $body = (string)$test_response->getBody();

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:read');

        //all attachments features are present
        $this->assertStringNotContainsString($this->routeparser->urlFor('addContribution', ['type' => \Galette\Entity\Contribution::TYPE_FEE]), $body);
        $this->assertStringNotContainsString($this->routeparser->urlFor('addContribution', ['type' => \Galette\Entity\Contribution::TYPE_DONATION]), $body);
        $this->assertStringContainsString('id="contribslist"', $body);

        //contributions cannot be selected without attach permission
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:attach');
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:edit']);
        $test_response = $this->app->handle($this->createRequest($route_name, $route_arguments));
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:edit']);
        $this->expectOK($test_response);
        $this->assertStringNotContainsString('id="contribslist"', (string)$test_response->getBody());

        $this->login->logout();
    }

    /**
     * Test transaction details popup
     */
    public function testDetailsPopup(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        $this->logSuperAdmin();
        $this->createTransaction();
        $id = $this->notNull($this->transaction->id);

        $popup = fn(int $id): \Psr\Http\Message\ResponseInterface => $this->app->handle(
            $this->createRequest('editTransaction', ['id' => (string)$id])
                ->withHeader('X-Requested-With', 'XMLHttpRequest')
        );

        //popup content only, without any way to edit
        $test_response = $popup($id);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('<html', $body);
        $this->assertStringNotContainsString('<form', $body);
        $this->assertStringNotContainsString('<button', $body);
        $this->assertStringNotContainsString('<a ', $body);
        $this->assertStringContainsString('data-modal-readonly', $body);
        $this->assertStringContainsString('FAKER' . $this->seed, $body);
        $this->assertStringContainsString('class="emptylist"', $body);

        //attached contributions are listed
        $contribution = $this->container->make(\Galette\Entity\Contribution::class);
        $check = $contribution->check(
            [
                'id_adh' => $member_one->id,
                'id_type_cotis' => 4, //donation
                'montant_cotis' => 32,
                'type_paiement_cotis' => 3,
                'info_cotis' => 'FAKER' . $this->seed,
                'date_enreg' => date('Y-m-d'),
                'date_debut_cotis' => date('Y-m-d'),
                'trans_id' => $id
            ],
            [],
            []
        );
        $this->assertTrue($check);
        $this->assertTrue($contribution->store());

        $body = (string)$popup($id)->getBody();
        $this->assertStringNotContainsString('class="emptylist"', $body);
        $this->assertMatchesRegularExpression('/<td class="right aligned collapsing">€32\.00<\/td>/', $body);
        $this->assertMatchesRegularExpression('/<td class="right aligned">€60\.00<\/td>/', $body);

        //contribution form gives access to the popup, and shows what is dispatched: 32 out of 92
        $test_response = $this->app->handle(
            $this->createRequest('addContribution', ['type' => \Galette\Entity\Contribution::TYPE_FEE])
                ->withQueryParams(['trans_id' => (string)$id])
        );
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="view_transaction"', $body);
        $this->assertStringContainsString('aria-valuenow="35"', $body);

        //missing transaction: an error, not the page a redirection would lead to
        $test_response = $popup(999999);
        $this->assertSame(404, $test_response->getStatusCode());
        $this->assertSame([], $test_response->getHeader('Location'));
        $this->expectLogEntry(\Analog\Analog::ERROR, 'No transaction #999999');

        //groups manager: refused per default configuration
        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_one]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));
        $this->login->logout();

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->expectAuthMiddlewareRefused($popup($id));

        //allowed to reach the route, but not to display this transaction
        $this->grantToRole(
            \Galette\Access\Roles::MANAGER,
            ['transaction:read', 'transaction:create', 'contribution:read', 'contribution:create']
        );
        $test_response = $popup($id);
        $this->assertSame(403, $test_response->getStatusCode());
        $this->assertSame([], $test_response->getHeader('Location'));
        $this->assertSame('', (string)$test_response->getBody());
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Trying to edit transaction without appropriate ACLs'
        );

        //so contribution form does not propose it
        $test_response = $this->app->handle(
            $this->createRequest('addContribution', ['type' => \Galette\Entity\Contribution::TYPE_FEE])
                ->withQueryParams(['trans_id' => (string)$id])
        );
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('aria-valuenow="35"', $body);
        $this->assertStringNotContainsString('id="view_transaction"', $body);
        $this->login->logout();
    }

    /**
     * Test dynamic fields in transaction details popup
     */
    public function testDetailsPopupDynamicFields(): void
    {
        $this->getMemberOne();
        $this->logSuperAdmin();
        $this->createTransaction();
        $id = $this->notNull($this->transaction->id);

        $fields = [
            'Bank reference' => [\Galette\DynamicFields\DynamicField::LINE, '<b>REF</b>'],
            'Reconciled by' => [\Galette\DynamicFields\DynamicField::LINE, null],
            'Papers' => [\Galette\DynamicFields\DynamicField::SEPARATOR, null],
            'Receipt' => [\Galette\DynamicFields\DynamicField::FILE, 'receipt.pdf'],
            'Missing receipt' => [\Galette\DynamicFields\DynamicField::FILE, null],
            'Bank site' => [\Galette\DynamicFields\DynamicField::LINE, 'https://bank.example.org'],
            'Remark' => [\Galette\DynamicFields\DynamicField::TEXT, "First line\nSecond line"]
        ];
        $file_field_id = 0;
        foreach ($fields as $name => [$type, $value]) {
            $field = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $type);
            $this->assertTrue(
                $field->store([
                    'field_name' => $name,
                    'field_perm' => (string)\Galette\Entity\FieldsConfig::USER_WRITE,
                    'field_type' => (string)$type,
                    'field_required' => '0',
                    'form_name' => 'trans'
                ]),
                implode(' ', $field->getErrors() + $field->getWarnings())
            );
            $field_id = $this->notNull($field->getId());
            if ($value !== null) {
                if ($type === \Galette\DynamicFields\DynamicField::FILE) {
                    $file_field_id = $field_id;
                }
                $insert = $this->zdb->insert(\Galette\Entity\DynamicFieldsHandle::TABLE);
                $insert->values([
                    'item_id' => $id,
                    'field_id' => $field_id,
                    'field_form' => 'trans',
                    'val_index' => 1,
                    'field_val' => $value
                ]);
                $this->zdb->execute($insert);
            }
        }

        $test_response = $this->app->handle(
            $this->createRequest('editTransaction', ['id' => (string)$id])
                ->withHeader('X-Requested-With', 'XMLHttpRequest')
        );
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $displayed = fn(string $name, string $value): string => sprintf(
            '#<strong>%1$s</strong>\s*<div[^>]*>\s*%2$s\s*</div>#',
            preg_quote($name, '#'),
            $value
        );

        //same display as other information, before contributions
        $this->assertStringNotContainsString('accordion', $body);
        $previous = 0;
        foreach (array_keys($fields) as $name) {
            $position = strpos($body, '>' . $name . '<');
            $this->assertIsInt($position, $name);
            $this->assertGreaterThan($previous, $position, $name);
            $previous = $position;
        }
        $this->assertGreaterThan($previous, strpos($body, 'Attached contributions'));

        $this->assertMatchesRegularExpression($displayed('Bank reference', '&lt;b&gt;REF&lt;/b&gt;'), $body);
        $this->assertStringContainsString('<div class="ui small header">Papers</div>', $body);
        $this->assertMatchesRegularExpression($displayed('Remark', 'First line<br />\s*Second line'), $body);

        //fields without value
        $this->assertMatchesRegularExpression($displayed('Reconciled by', '-'), $body);
        $this->assertMatchesRegularExpression($displayed('Missing receipt', '-'), $body);

        //links do not replace the contribution form
        $file_url = $this->routeparser->urlFor(
            'getDynamicFile',
            ['form_name' => 'trans', 'id' => (string)$id, 'fid' => (string)$file_field_id, 'pos' => '1', 'name' => 'receipt.pdf']
        );
        $this->assertStringContainsString('<a href="' . $file_url . '" target="_blank">receipt.pdf</a>', $body);
        $this->assertStringContainsString('<a href="https://bank.example.org" target="_blank"', $body);
        $this->assertSame(2, substr_count($body, '<a '));
        $this->login->logout();
    }

    /**
     * Test add transactions
     */
    public function testAddTransaction(): void
    {
        $member_one = $this->getMemberOne();
        $date = new DateTime();
        $transaction_data = [
            'id_adh' => $this->adh->id,
            'trans_date' => $date->format('Y-m-d'),
            'trans_amount' => 92,
            'payment_type' => 3, //bank check
            'trans_desc' => 'FAKER' . $this->seed
        ];
        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());

        $route_name = 'doAddTransaction';

        $expected_count = 0;
        $count_select = $this->zdb->select(\Galette\Entity\Transaction::TABLE);
        $remove_contributions = $this->zdb->delete(\Galette\Entity\Transaction::TABLE);
        $result = $this->zdb->execute($count_select);
        $this->assertCount($expected_count, $result);

        //login is required to access this page
        $request = $this->createRequest($route_name, [], 'POST');
        $request = $request->withParsedBody($transaction_data);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        $result = $this->zdb->execute($count_select);
        $this->assertCount(0, $result); //no contribution added

        //super-admin can access add page
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'transactions'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Transaction has been successfully stored']]);
        $this->login->logout();

        $result = $this->zdb->execute($count_select);
        $this->assertCount(1, $result); //one contribution added by super-admin
        $this->assertCount(1, $this->zdb->execute($remove_contributions));

        //test with simple member: refused from authenticate middleware
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);
        $this->login->logout();

        $result = $this->zdb->execute($count_select);
        $this->assertCount($expected_count, $result); //no new contribution

        //set member as staff
        $staff_member = $this->getStaffMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'transactions'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Transaction has been successfully stored']]);

        $this->login->logOut();
        //reset statut
        $this->resetStaffStatus($staff_member, $member_one);

        $result = $this->zdb->execute($count_select);
        $this->assertCount(1, $result); //one contribution added by staff member
        $this->assertCount(1, $this->zdb->execute($remove_contributions));

        //set member as admin
        $adm_member = $this->getAdminMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'transactions'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Transaction has been successfully stored']]);

        $this->login->logOut();
        //reset admin status
        $this->resetAdminStatus($adm_member);

        $result = $this->zdb->execute($count_select);
        $this->assertCount(1, $result); //one contribution added by admin member
        $this->assertCount(1, $this->zdb->execute($remove_contributions));

        $this->logSuperAdmin();
        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        $new_data = [
            'nom_adh'       => 'Alone',
            'prenom_adh'    => 'Cowboy',
            'attach'        => true,
            'login_adh'     => 'cow.boy',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $member_new = $this->createMember($new_data);
        $this->login->logout();

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //with default preferences, groups manager cannot access add page
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        $result = $this->zdb->execute($count_select);
        $this->assertCount(0, $result); //no transaction added

        //change preferences so managers can create group members contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:create');

        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:create');

        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('slash')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Transaction has been successfully stored']]);

        //Test group manager cannot create contribution for a member he do not own
        $transaction_data['id_adh'] = $member_new->id; //set contribution for new member
        $request = $this->createRequest($route_name, [], 'POST');
        $request = $request->withParsedBody($transaction_data);

        //change preferences so managers can create group members contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:create');

        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:create');

        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor($route_name)]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'Please select a member from a group you manage.'
        );
        $this->expectFlashData(
            [
                'error_detected' => [
                    '- Please select a member from a group you manage.',
                    '- Mandatory field <a href="#id_adh">Originator</a> empty.'
                ]
            ]
        );

        $this->login->logout();

        $result = $this->zdb->execute($count_select);
        $this->assertCount(1, $result); //one contribution added by admin member
        $this->assertCount(1, $this->zdb->execute($remove_contributions));
    }

    /**
     * Test values of a submission that could not be stored are displayed again
     */
    public function testKeepSubmittedValues(): void
    {
        $this->getMemberTwo();
        $this->logSuperAdmin();
        $transaction = $this->createTransaction();

        $cases = [
            'new' => [
                'store' => $this->createRequest('doAddTransaction', [], 'POST'),
                'form' => $this->createRequest('addTransaction')
            ],
            (string)$transaction->id => [
                'store' => $this->createRequest('doEditTransaction', ['id' => (string)$transaction->id], 'POST'),
                'form' => $this->createRequest('editTransaction', ['id' => (string)$transaction->id])
            ]
        ];

        foreach ($cases as $key => $requests) {
            $values = [
                'id_adh' => (string)$this->adh->id,
                'trans_date' => 'not a date',
                'trans_amount' => 4242,
                'payment_type' => \Galette\Entity\PaymentType::CHECK,
                'trans_desc' => 'Kept description'
            ];
            $test_response = $this->app->handle($requests['store']->withParsedBody($values));
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a transaction');
            $this->expectFlashData(['error_detected' => ['- Wrong date format (Y-m-d) for Date!']]);

            //only values are kept, the session can be stored
            $this->assertSame($values, $this->session->{'form_values_transaction_' . $key});
            $this->assertEquals($_SESSION, unserialize(serialize($_SESSION)));

            $test_response = $this->app->handle($requests['form']);
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString('value="Kept description"', $body);
            $this->assertStringContainsString('value="4242"', $body);
            $this->assertNull($this->session->{'form_values_transaction_' . $key} ?? null);
        }

        $this->login->logout();
    }

    /**
     * Test controls the transaction does not carry are displayed as submitted, and files are asked again
     */
    public function testKeepSubmittedControls(): void
    {
        $this->getMemberTwo();
        $this->logSuperAdmin();

        $file = sys_get_temp_dir() . '/kept_receipt.pdf';
        file_put_contents($file, '%PDF-1.4');
        $uploaded = [
            'info_field_42_1' => new \Slim\Psr7\UploadedFile(
                fileNameOrStream: $file,
                name: 'receipt.pdf',
                type: 'application/pdf',
                size: filesize($file),
                error: UPLOAD_ERR_OK
            )
        ];
        $values = [
            'id_adh' => (string)$this->adh->id,
            'trans_date' => 'not a date',
            'trans_amount' => 4242,
            'payment_type' => \Galette\Entity\PaymentType::CHECK,
            'trans_desc' => 'Kept description',
            'contrib_type' => \Galette\Entity\Contribution::TYPE_DONATION
        ];
        $test_response = $this->app->handle(
            $this->createRequest('doAddTransaction', [], 'POST')
                ->withParsedBody($values)
                ->withUploadedFiles($uploaded)
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a transaction');
        $this->expectFlashData(['error_detected' => ['- Wrong date format (Y-m-d) for Date!']]);
        $this->assertSame(['info_field_42_1' => 'receipt.pdf'], $this->session->form_files_transaction_new);

        $test_response = $this->app->handle($this->createRequest('addTransaction'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertMatchesRegularExpression('/id="contrib_type_donation" value="donation" checked="checked"/', $body);
        $this->assertDoesNotMatchRegularExpression('/id="contrib_type_fee" value="fee" checked="checked"/', $body);
        $this->assertStringContainsString(
            'Files are not kept when a form is displayed again: select receipt.pdf again.',
            $body
        );

        //without a submission, no dispatch type is chosen
        $test_response = $this->app->handle($this->createRequest('addTransaction'));
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('checked="checked" aria-describedby="contrib_type-tip"', $body);
        $this->assertStringNotContainsString('Files are not kept', $body);

        unlink($file);
        $this->login->logout();
    }

    /**
     * Test edit transactions
     */
    public function testEditTransaction(): void
    {
        $member_one = $this->getMemberOne();

        $this->logSuperAdmin();
        $date = new DateTime();
        $transaction_data = [
            'id_adh' => $this->adh->id,
            'trans_date' => $date->format('Y-m-d'),
            'trans_amount' => 92,
            'payment_type' => 3, //bank check
            'trans_desc' => 'FAKER' . $this->seed
        ];
        $this->createTransaction($transaction_data);
        $this->login->logout();

        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());

        $route_name = 'doEditTransaction';
        $route_arguments = ['id' => (string)$this->transaction->id];

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody($transaction_data);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can access add page
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'transactions'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Transaction has been successfully stored']]);
        $this->login->logout();

        //test with simple member: refused from authenticate middleware
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);
        $this->login->logout();

        //set member as staff
        $staff_member = $this->getStaffMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'transactions'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Transaction has been successfully stored']]);

        $this->login->logOut();
        //reset statut
        $this->resetStaffStatus($staff_member, $member_one);

        //set member as admin
        $adm_member = $this->getAdminMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'transactions'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Transaction has been successfully stored']]);

        $this->login->logOut();
        //reset admin status
        $this->resetAdminStatus($adm_member);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //groups manager cannot edit transactions
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        //change preferences so managers can see and create group members contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:read');
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:create');

        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:read');
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:create');

        $this->expectAuthMiddlewareRefused($test_response);

        $this->login->logout();
    }

    /**
     * Test remove transaction page
     */
    public function testRemovePage(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $transaction_one = $this->createTransaction();
        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());
        $this->login->logOut();

        $route_name = 'removeContribution';
        $route_arguments = ['type' => 'transactions', 'id' => (string)$transaction_one->id];

        $request = $this->createRequest($route_name, $route_arguments);

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Remove transaction #' . $transaction_one->id, $body);
        $this->expectOK($test_response);
        $this->login->logout();

        //test with simple member: refused from authenticate middleware
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);
        $this->assertSame($member_one->id, $transaction_one->member);

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        //set member as staff
        $staff_member = $this->getStaffMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Remove transaction #' . $transaction_one->id, $body);

        $this->login->logOut();
        //reset statut
        $this->resetStaffStatus($staff_member, $member_one);

        //set member as admin
        $adm_member = $this->getAdminMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Remove transaction #' . $transaction_one->id, $body);

        $this->login->logOut();
        //reset admin status
        $this->resetAdminStatus($adm_member);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //groups manager: refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);
    }

    /**
     * Test delete transaction
     */
    public function testDeleteTransaction(): void
    {
        $this->logSuperAdmin();
        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());

        $transaction_two = $this->createTransaction();
        $member_one = $this->getMemberOne();
        $transaction_one = $this->createTransaction();
        $this->login->logOut();

        $route_name = 'doRemoveContribution';
        $route_arguments = ['type' => 'transactions'];

        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody(['id' => [$transaction_one->id, $transaction_two->id]]);

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'transactions'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Removal has not been confirmed!']]);

        //make sure transactions still exists
        $select = $this->zdb->select(\Galette\Entity\Transaction::TABLE)
            ->where(['trans_id' => [$transaction_one->id, $transaction_two->id]]);
        $result = $this->zdb->execute($select);
        $this->assertCount(2, $result);

        $request = $request->withParsedBody(['id' => [$transaction_one->id, $transaction_two->id], 'confirm' => true]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'transactions'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);

        //make sure contributions no longer exists
        $select = $this->zdb->select(\Galette\Entity\Transaction::TABLE)
            ->where(['trans_id' => [$transaction_one->id, $transaction_two->id]]);
        $result = $this->zdb->execute($select);
        $this->assertCount(0, $result);
        $this->login->logout();

        $request = $this->createRequest($route_name, $route_arguments, 'POST');

        //test with simple member: refused from authenticate middleware
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);
        $this->assertSame($member_one->id, $transaction_one->member);

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        //set member as staff
        $this->logSuperAdmin();
        $trans = $this->createTransaction();
        $this->login->logOut();
        $staff_member = $this->getStaffMember($member_one);

        $request = $request->withParsedBody(['id' => [$trans->id], 'confirm' => true]);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'transactions'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);

        $this->login->logOut();
        //reset statut
        $this->resetStaffStatus($staff_member, $member_one);

        //set member as admin
        $this->logSuperAdmin();
        $trans = $this->createTransaction();
        $this->login->logOut();
        $request = $request->withParsedBody(['id' => [$trans->id], 'confirm' => true]);

        $adm_member = $this->getAdminMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'transactions'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);

        $this->login->logOut();
        //reset admin status
        $this->resetAdminStatus($adm_member);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //groups manager: refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);
    }

    /**
     * Test attach contribution
     */
    public function testAttachContribution(): void
    {
        $this->logSuperAdmin();
        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());

        $member_one = $this->getMemberOne();
        $contrib_data = $this->getContribData();
        $contrib_data['id_type_cotis'] = 5; //annual fee or donation in money
        $contribution_two = $this->createContrib($contrib_data);
        $transaction_two = $this->createTransaction();
        $this->createContribution();
        $contribution_one = $this->contrib;
        $transaction_one = $this->createTransaction();
        $this->login->logOut();

        $route_name = 'attach_contribution';
        $route_arguments = [
            'id' => (string)$transaction_one->id,
            'cid' => (string)$contribution_one->id
        ];
        $request = $this->createRequest($route_name, $route_arguments, 'POST');

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('editTransaction', ['id' => (string)$transaction_one->id])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Contribution has been successfully attached to current transaction']]);

        //reload and check attachment
        $this->assertTrue($contribution_one->load($contribution_one->id));
        $this->assertTrue($contribution_one->isTransactionPartOf(self::notNull($transaction_one->id)));
        //Detach and reload
        $this->assertTrue($contribution_one->unsetTransactionPart(self::notNull($transaction_one->id)));
        $this->assertTrue($contribution_one->load($contribution_one->id));
        $this->assertFalse($contribution_one->isTransactionPart());
        $this->login->logOut();

        $route_arguments = [
            'id' => (string)$transaction_two->id,
            'cid' => (string)$contribution_two->id
        ];
        $request = $this->createRequest($route_name, $route_arguments, 'POST');

        //test with group manager
        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //groups manager: refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        //groups manager: refused from authenticate middleware
        //change preferences so managers can see group members contributions and see transactions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:read');
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:attach']);

        $test_response = $this->app->handle($request);
        //Reset preferences
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:read');
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:read');

        $this->assertSame(['Location' => ['/']], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Contribution has been successfully attached to current transaction']]);
    }

    /**
     * A contribution already dispatched, or exceeding what remains
     * to dispatch, cannot be attached to a transaction
     */
    public function testAttachContributionChecks(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();

        $this->createContribution();
        $fee = $this->contrib;
        $transaction_one = $this->createTransaction();
        $transaction_two = $this->createTransaction();
        $this->assertTrue($fee->setTransactionPart(self::notNull($transaction_one->id)));

        $donations = [];
        foreach ([100, 50, 50] as $amount) {
            $contrib_data = $this->getContribData();
            $contrib_data['id_type_cotis'] = 4; //donation in money
            $contrib_data['montant_cotis'] = $amount;
            $donations[] = $this->createContrib($contrib_data);
        }

        $route_name = 'attach_contribution';
        $attach = function (\Galette\Entity\Transaction $transaction, \Galette\Entity\Contribution $contribution) use ($route_name): void {
            $request = $this->createRequest(
                $route_name,
                [
                    'id' => (string)$transaction->id,
                    'cid' => (string)$contribution->id
                ],
                'POST'
            );
            $test_response = $this->app->handle($request);
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('editTransaction', ['id' => (string)$transaction->id])]],
                $test_response->getHeaders()
            );
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectNoLogEntry();
        };

        //contribution is part of another transaction: it stays there
        $attach($transaction_two, $fee);
        $this->expectFlashData(['error_detected' => ['Unable to attach contribution to transaction']]);
        $this->assertTrue($fee->load($fee->id));
        $this->assertTrue($fee->isTransactionPartOf(self::notNull($transaction_one->id)));

        //contribution amount exceeds transaction amount
        $attach($transaction_two, $donations[0]);
        $this->expectFlashData(['error_detected' => ['Unable to attach contribution to transaction']]);
        $this->assertTrue($donations[0]->load($donations[0]->id));
        $this->assertFalse($donations[0]->isTransactionPart());

        //contribution amount fits
        $attach($transaction_two, $donations[1]);
        $this->expectFlashData(['success_detected' => ['Contribution has been successfully attached to current transaction']]);
        $this->assertTrue($donations[1]->load($donations[1]->id));
        $this->assertTrue($donations[1]->isTransactionPartOf(self::notNull($transaction_two->id)));
        $this->assertSame(42.0, $transaction_two->getMissingAmount());

        //contribution amount exceeds what remains to dispatch
        $attach($transaction_two, $donations[2]);
        $this->expectFlashData(['error_detected' => ['Unable to attach contribution to transaction']]);
        $this->assertTrue($donations[2]->load($donations[2]->id));
        $this->assertFalse($donations[2]->isTransactionPart());
        $this->assertSame(42.0, $transaction_two->getMissingAmount());
    }

    /**
     * Test deattach contribution
     */
    public function testDetachContribution(): void
    {
        $this->logSuperAdmin();
        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());

        $member_one = $this->getMemberOne();
        $contrib_data = $this->getContribData();
        $contrib_data['id_type_cotis'] = 5; //annual fee or donation in money
        $contribution_two = $this->createContrib($contrib_data);
        $transaction_two = $this->createTransaction();
        $this->assertTrue($contribution_two->setTransactionPart(self::notNull($transaction_two->id)));
        $this->createContribution();
        $contribution_one = $this->contrib;
        $transaction_one = $this->createTransaction();
        $this->assertTrue($contribution_one->setTransactionPart(self::notNull($transaction_one->id)));
        $this->login->logOut();

        $route_name = 'detach_contribution';
        $route_arguments = [
            'id' => (string)$transaction_one->id,
            'cid' => (string)$contribution_one->id
        ];
        $request = $this->createRequest($route_name, $route_arguments, 'POST');

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);
        //reload and check attachment
        $this->logSuperAdmin();
        $this->assertTrue($contribution_one->load($contribution_one->id));
        $this->assertTrue($contribution_one->isTransactionPartOf(self::notNull($transaction_one->id)));
        $this->login->logOut();

        //test with logged-in user
        $this->logSuperAdmin();

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('editTransaction', ['id' => (string)$transaction_one->id])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Contribution has been successfully detached from current transaction']]);

        //reload and check detachment
        $this->assertTrue($contribution_one->load($contribution_one->id));
        $this->assertFalse($contribution_one->isTransactionPartOf(self::notNull($transaction_one->id)));
        //Attach and reload
        $this->assertTrue($contribution_one->setTransactionPart(self::notNull($transaction_one->id)));
        $this->assertTrue($contribution_one->load($contribution_one->id));
        $this->assertTrue($contribution_one->isTransactionPartOf(self::notNull($transaction_one->id)));
        $this->login->logOut();

        $route_arguments = [
            'id' => (string)$transaction_two->id,
            'cid' => (string)$contribution_two->id
        ];
        $request = $this->createRequest($route_name, $route_arguments, 'POST');

        //test with group manager
        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //groups manager: refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        //reload and check attachment
        $this->logSuperAdmin();
        $this->assertTrue($contribution_two->load($contribution_two->id));
        $this->assertTrue($contribution_two->isTransactionPartOf(self::notNull($transaction_two->id)));
        $this->login->logOut();

        //groups manager: refused from authenticate middleware
        //change preferences so managers can see group members contributions and see transactions
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));

        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:read');
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:attach']);

        $test_response = $this->app->handle($request);
        //Reset preferences
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:read');
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:read');

        $this->assertSame(['Location' => ['/']], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Contribution has been successfully detached from current transaction']]);
        $this->login->logOut();

        //reload and check detachment
        $this->logSuperAdmin();
        $this->assertTrue($contribution_two->load($contribution_two->id));
        $this->assertFalse($contribution_two->isTransactionPartOf(self::notNull($transaction_two->id)));
        $this->login->logOut();
    }
}
