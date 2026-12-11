<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Tests\GaletteRoutingTestCase;

/**
 * Contributions controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ScheduledPaymentController extends GaletteRoutingTestCase
{
    protected int $seed = 20250906091032;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->adh = $this->container->make(\Galette\Entity\Adherent::class);
        $this->adh->setDependencies(
            $this->preferences,
            $this->members_fields,
            $this->history
        );
    }

    /**
     * Test scheduled payments list
     */
    public function testList(): void
    {
        $this->logSuperAdmin();
        $contrib_data = $this->getContribData();
        $contrib_data['type_paiement_cotis'] = \Galette\Entity\PaymentType::SCHEDULED;

        $member_one = $this->getMemberOne();
        $contrib_data[\Galette\Entity\Adherent::PK] = $member_one->id;
        $this->createContrib($contrib_data);
        $contrib_one = $this->contrib;

        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());
        $contrib_data[\Galette\Entity\Adherent::PK] = $member_two->id;
        $this->createContrib($contrib_data);
        $contrib_two = $this->contrib;
        $this->login->logOut();

        $route_name = 'scheduledPayments';
        $request = $this->createRequest($route_name);

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with simple member: can show its own scheduled payment only from "my" route
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);
        $this->assertSame($member_one->id, $contrib_one->member);

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        $my_request = $this->createRequest('myScheduledPayments');
        $my_test_response = $this->app->handle($my_request);
        $this->expectOK($my_test_response);
        $body = (string)$my_test_response->getBody();
        //no scheduled payment
        $this->assertStringContainsString(
            'No scheduled payment',
            $body
        );
        $this->login->logOut();

        $this->logSuperAdmin();
        //create scheduled payment for both contributions
        $data = [
            \Galette\Entity\Contribution::PK => $contrib_one->id,
            'amount' => 42,
            'scheduled_date' => date('Y-m-d'),
            'id_paymenttype' => \Galette\Entity\PaymentType::CREDITCARD
        ];
        $scheduled_one = $this->container->make(\Galette\Entity\ScheduledPayment::class);
        $check = $scheduled_one->check($data);
        $this->assertTrue($check, print_r($scheduled_one->getErrors(), return: true));
        $store = $scheduled_one->store();
        $this->assertTrue($store);

        $data = [
            \Galette\Entity\Contribution::PK => $contrib_two->id,
            'amount' => 42,
            'scheduled_date' => date('Y-m-d'),
            'id_paymenttype' => \Galette\Entity\PaymentType::CREDITCARD
        ];
        $scheduled_two = $this->container->make(\Galette\Entity\ScheduledPayment::class);
        $check = $scheduled_two->check($data);
        $this->assertTrue($check, print_r($scheduled_two->getErrors(), return: true));
        $store = $scheduled_two->store();
        $this->assertTrue($store);
        $this->login->logOut();

        //check again - scheduled payments have been created
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $my_test_response = $this->app->handle($my_request);
        $this->expectOK($my_test_response);
        $body = (string)$my_test_response->getBody();

        //member one scheduled payment is listed
        $this->assertStringContainsString(
            sprintf('<input type="checkbox" name="entries_sel[]" id="scheduled_checkbox_%1$s" value="%1$s"/>', $scheduled_one->getId()),
            $body
        );

        //member two scheduled payment is not listed
        $this->assertStringNotContainsString(
            sprintf('<input type="checkbox" name="entries_sel[]" id="scheduled_checkbox_%1$s" value="%1$s"/>', $scheduled_two->getId()),
            $body
        );
        $this->login->logOut();

        $staff_member = $this->getStaffMember($member_one);
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isStaff());
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member one scheduled payment is listed
        $this->assertStringContainsString(
            sprintf('<input type="checkbox" name="entries_sel[]" id="scheduled_checkbox_%1$s" value="%1$s"/>', $scheduled_one->getId()),
            $body
        );
        //member two scheduled payment is listed
        $this->assertStringContainsString(
            sprintf('<input type="checkbox" name="entries_sel[]" id="scheduled_checkbox_%1$s" value="%1$s"/>', $scheduled_two->getId()),
            $body
        );

        //reset staff status
        $this->resetStaffStatus($staff_member, $member_one);

        $admin_member = $this->getAdminMember($member_one);
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member one scheduled payment is listed
        $this->assertStringContainsString(
            sprintf('<input type="checkbox" name="entries_sel[]" id="scheduled_checkbox_%1$s" value="%1$s"/>', $scheduled_one->getId()),
            $body
        );
        //member two scheduled payment is listed
        $this->assertStringContainsString(
            sprintf('<input type="checkbox" name="entries_sel[]" id="scheduled_checkbox_%1$s" value="%1$s"/>', $scheduled_two->getId()),
            $body
        );

        //reset adim status
        $this->resetAdminStatus($admin_member);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //by default, group manager can only see its own contributions
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);
    }

    /**
     * Test scheduled payment filters
     */
    public function testListFilter(): void
    {
        $this->logSuperAdmin();
        $contrib_data = $this->getContribData();
        $contrib_data['type_paiement_cotis'] = \Galette\Entity\PaymentType::SCHEDULED;

        $member_one = $this->getMemberOne();
        $contrib_data[\Galette\Entity\Adherent::PK] = $member_one->id;
        $this->createContrib($contrib_data);
        $contrib_one = $this->contrib;
        $this->login->logOut();

        $controller = new \Galette\Controllers\Crud\ScheduledPaymentController($this->container);
        $filter_name = $controller->getFilterName($controller->getDefaultFilterName());
        unset($this->session->$filter_name);

        $filterroute_name = 'filterScheduledPayments';
        $request = $this->createRequest($filterroute_name, [], 'POST');
        $request = $request->withParsedBody(['payment_type_filter' => \Galette\Entity\PaymentType::CHECK]);

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        $mdata = $this->dataAdherentOne();

        //staff member can filter scheduled payments standard list
        $staff_member = $this->getStaffMember($member_one);
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isStaff());
        $request = $this->createRequest($filterroute_name, [], 'POST');
        $request = $request->withParsedBody(['payment_type_filter' => \Galette\Entity\PaymentType::CHECK]);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('scheduledPayments')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $filter = $this->session->$filter_name;
        $this->assertInstanceOf(\Galette\Filters\ScheduledPaymentsList::class, $filter);
        $this->assertSame(\Galette\Entity\PaymentType::CHECK, $filter->payment_type_filter);
        unset($this->session->$filter_name);

        $this->resetStaffStatus($staff_member, $member_one);

        //test with simple member: can show its own scheduled payment only from "my" route
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);
        $this->assertSame($member_one->id, $contrib_one->member);

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        $my_request = $this->createRequest('filterMyScheduledPayments', [], 'POST');
        $my_request = $my_request->withParsedBody(['payment_type_filter' => \Galette\Entity\PaymentType::TRANSFER]);
        $my_test_response = $this->app->handle($my_request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('myScheduledPayments')]], $my_test_response->getHeaders());
        $this->assertSame(301, $my_test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        //make sure filter has been updated in session
        $filter = $this->session->$filter_name;
        $this->assertInstanceOf(\Galette\Filters\ScheduledPaymentsList::class, $filter);
        $this->assertSame(\Galette\Entity\PaymentType::TRANSFER, $filter->payment_type_filter);
        unset($this->session->$filter_name);
        $this->login->logOut();
    }

    /**
     * Test scheduled payment add page
     */
    public function testAddPage(): void
    {
        $this->logSuperAdmin();
        $contrib_data = $this->getContribData();
        $contrib_data['type_paiement_cotis'] = \Galette\Entity\PaymentType::SCHEDULED;

        $member_one = $this->getMemberOne();
        $contrib_data[\Galette\Entity\Adherent::PK] = $member_one->id;
        $this->createContrib($contrib_data);
        $contrib_one = $this->contrib;

        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());
        $this->login->logOut();

        $route_name = 'addScheduledPayment';
        $route_arguments = [\Galette\Entity\Contribution::PK => (string)$contrib_one->id];

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can access add page
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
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
        //reset statut
        $this->resetStaffStatus($staff_member, $member_one);

        //set member as admin
        $adm_member = $this->getAdminMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $request = $this->createRequest($route_name, $route_arguments);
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
        $this->login->logout();
    }

    /**
     * Test only values of a submission that could not be stored are kept in session
     */
    public function testKeepSubmittedValues(): void
    {
        $this->logSuperAdmin();
        $contrib_data = $this->getContribData();
        $contrib_data['type_paiement_cotis'] = \Galette\Entity\PaymentType::SCHEDULED;
        $contrib_data[\Galette\Entity\Adherent::PK] = $this->getMemberOne()->id;
        $contrib = $this->createContrib($contrib_data);
        $route_arguments = [\Galette\Entity\Contribution::PK => (string)$contrib->id];

        $values = [
            \Galette\Entity\Contribution::PK => (string)$contrib->id,
            'id_paymenttype' => (string)\Galette\Entity\PaymentType::CASH,
            'scheduled_date' => (new \Safe\DateTime())->format('Y-m-d'),
            'amount' => '999999'
        ];
        $request = $this->createRequest('doAddScheduledPayment', $route_arguments, 'POST');
        $test_response = $this->app->handle($request->withParsedBody($values));
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('addScheduledPayment', $route_arguments)]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['error_detected' => ['Amount cannot be greater than non allocated amount']]);

        //only values are kept, the session can be stored
        $this->assertSame($values, $this->session->form_values_scheduled_payment_new);
        $this->assertIsArray(unserialize(serialize($_SESSION)));

        $test_response = $this->app->handle($this->createRequest('addScheduledPayment', $route_arguments));
        $this->expectOK($test_response);
        $this->assertNull($this->session->form_values_scheduled_payment_new ?? null);

        $this->login->logout();
    }

    /**
     * Test scheduled payments are managed only for contributions permission is granted on
     */
    public function testScheduleGroupScope(): void
    {
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'contribution:schedule');
        //every contribution can be displayed, only some can be scheduled
        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'contribution:read');
        try {
            $this->logSuperAdmin();
            $member_two = $this->getMemberTwo();
            $contrib_data = $this->getContribData();
            $contrib_data['type_paiement_cotis'] = \Galette\Entity\PaymentType::SCHEDULED;
            $this->createContrib($contrib_data);
            $scheduled = $this->container->make(\Galette\Entity\ScheduledPayment::class);
            $this->assertTrue($scheduled->check([
                \Galette\Entity\Contribution::PK => $this->contrib->id,
                'id_paymenttype' => \Galette\Entity\PaymentType::CASH,
                'scheduled_date' => (new \Safe\DateTime())->format('Y-m-d'),
                'comment' => 'FAKER' . $this->seed,
                'amount' => 10.0,
                'paid' => false
            ]));
            $this->assertTrue($scheduled->store());
            $this->login->logOut();

            //member two is not part of a managed group
            $group = $this->logGroupManager();
            $add = $this->createRequest(
                'addScheduledPayment',
                [\Galette\Entity\Contribution::PK => (string)$this->contrib->id]
            );
            $edit = $this->createRequest('editScheduledPayment', ['id' => (string)$scheduled->getId()]);
            foreach (['contribution #' . $this->contrib->id => $add, 'scheduled payment #' . $scheduled->getId() => $edit] as $target => $request) {
                $test_response = $this->app->handle($request);
                $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
                $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);
                $this->expectLogEntry(
                    \Analog\Analog::WARNING,
                    'Trying to manage scheduled payments of ' . $target . ' without appropriate permissions'
                );
            }

            $request = $this->createRequest('doRemoveScheduledPayment', ['id' => (string)$scheduled->getId()], 'POST');
            $request = $request->withParsedBody(['id' => (string)$scheduled->getId(), 'confirm' => true]);
            $test_response = $this->app->handle($request);
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['error_detected' => ['An error occurred trying to delete :(']]);
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                'Trying to remove scheduled payment #' . $scheduled->getId() . ' without appropriate permissions'
            );
            $this->expectLogEntry(\Analog\Analog::ERROR, 'An error occurred on delete');
            $this->assertTrue($this->container->make(\Galette\Entity\ScheduledPayment::class)->load($scheduled->getId()));

            //once member two is managed, contribution can be scheduled
            $this->assertTrue($group->setMembers([$member_two]));
            $this->expectOK($this->app->handle($add));
            $this->expectOK($this->app->handle($edit));
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:schedule');
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'contribution:read');
            $this->login->logOut();
        }
    }
}
