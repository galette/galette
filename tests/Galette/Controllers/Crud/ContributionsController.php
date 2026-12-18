<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Tests\GaletteRoutingTestCase;

use function Safe\file_put_contents;
use function Safe\filesize;
use function Safe\unlink;

/**
 * Contributions controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ContributionsController extends GaletteRoutingTestCase
{
    protected int $seed = 20250705080320;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->adh = $this->container->make(\Galette\Entity\Adherent::class);
    }

    /**
     * Test contributions list
     */
    public function testList(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $this->createContribution();
        $contrib_one = $this->contrib;

        $member_two = $this->getMemberTwo();
        $this->createContribution();
        $contrib_two = $this->contrib;
        $this->login->logOut();

        $route_name = 'contributions';
        $route_arguments = ['type' => 'contributions'];
        $request = $this->createRequest($route_name, $route_arguments);

        $controller = new \Galette\Controllers\Crud\ContributionsController($this->container);
        $filter_name = $controller->getFilterName('contributions');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with simple member: can show its own contributions only
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);
        $this->assertSame($member_one->id, $contrib_one->member);
        $request = $this->createRequest($route_name, $route_arguments);

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_one->id),
            $body
        );
        //second member contribution is not listed
        $this->assertStringNotContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_two->id),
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
            'id_type_cotis' => 1, //annual fee
            'montant_cotis' => 22,
            'type_paiement_cotis' => 1,
            'info_cotis' => 'FAKER' . $this->seed,
            'date_enreg' => '2020-05-01',
            'date_debut_cotis' => '2020-05-01',
            'date_fin_cotis' => '2021-04-30',
        ];
        $child_contrib = $this->createContrib($data);
        $this->login->logOut();

        //simple member can show its own contributions and children ones
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);
        $this->assertSame($member_one->id, $contrib_one->member);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_one->id),
            $body
        );
        //member child contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $child_contrib->id),
            $body
        );
        //second member contribution is not listed
        $this->assertStringNotContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_two->id),
            $body
        );

        //when showing "my contributions"; shows only member contributions
        $request = $this->createRequest('myContributions', $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_one->id),
            $body
        );
        //member child contribution is not listed
        $this->assertStringNotContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $child_contrib->id),
            $body
        );
        //second member contribution is not listed
        $this->assertStringNotContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_two->id),
            $body
        );

        //cannot show contributions of another member
        $request = $this->createRequest($route_name, $route_arguments + ['option' => 'member', 'value' => (string)$member_two->id]);
        $test_response = $this->app->handle($request);
        $this->expectLogEntry(\Analog\Analog::WARNING, sprintf('Trying to display contributions for member #%1$s without appropriate ACLs', $member_two->id));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_one->id),
            $body
        );
        //member child contribution is not listed
        $this->assertStringNotContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $child_contrib->id),
            $body
        );
        //second member contribution is not listed
        $this->assertStringNotContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_two->id),
            $body
        );

        //can show contributions of children
        $request = $this->createRequest($route_name, $route_arguments + ['option' => 'member', 'value' => (string)$child->id]);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member contribution is not listed
        $this->assertStringNotContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_one->id),
            $body
        );
        //member child contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $child_contrib->id),
            $body
        );
        //second member contribution is not listed
        $this->assertStringNotContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_two->id),
            $body
        );
        $this->login->logout();

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertSame($m2data['login_adh'], $member_two->login);
        $this->assertSame($member_two->id, $contrib_two->member);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        //FIXME: should not happen
        $this->expectLogEntry(\Analog\Analog::WARNING, sprintf('Trying to display contributions for member #%1$s without appropriate ACLs', $child->id));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member one contribution is not listed
        $this->assertStringNotContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_one->id),
            $body
        );
        //member child contribution is not listed
        $this->assertStringNotContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $child_contrib->id),
            $body
        );
        //second member contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_two->id),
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
        //member one contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="checkbox" name="entries_sel[]" id="entry_sel_%1$s" value="%1$s"/>', $contrib_one->id),
            $body
        );
        //member child contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="checkbox" name="entries_sel[]" id="entry_sel_%1$s" value="%1$s"/>', $child_contrib->id),
            $body
        );
        //second member contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="checkbox" name="entries_sel[]" id="entry_sel_%1$s" value="%1$s"/>', $contrib_two->id),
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
        //member one contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="checkbox" name="entries_sel[]" id="entry_sel_%1$s" value="%1$s"/>', $contrib_one->id),
            $body
        );
        //member child contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="checkbox" name="entries_sel[]" id="entry_sel_%1$s" value="%1$s"/>', $child_contrib->id),
            $body
        );
        //second member contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="checkbox" name="entries_sel[]" id="entry_sel_%1$s" value="%1$s"/>', $contrib_two->id),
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

        //by default, group manager can only see its own contributions
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member one contribution is not listed
        $this->assertStringNotContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_one->id),
            $body
        );
        //member child contribution is not listed
        $this->assertStringNotContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $child_contrib->id),
            $body
        );
        //second member contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_two->id),
            $body
        );

        //change preferences so managers can see group members contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:attach']);

        unset($this->session->$filter_name);
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:read');

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member one contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_one->id),
            $body
        );
        //member child contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $child_contrib->id),
            $body
        );
        //second member contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_two->id),
            $body
        );
    }

    /**
     * Test contributions filters
     */
    public function testListFilter(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $this->createContribution();
        $contrib_one = $this->contrib;
        $this->login->logOut();

        $filterroute_name = 'filterContributions';
        $filterroute_arguments = ['type' => 'contributions'];

        //filter request with correct payment type (3)
        $request = $this->createRequest($filterroute_name, $filterroute_arguments, 'POST');
        $request = $request->withParsedBody(['payment_type_filter' => '3']);

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);
        $this->assertSame($member_one->id, $contrib_one->member);

        $route_name = 'contributions';
        $route_arguments = ['type' => 'contributions'];

        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor($route_name, $route_arguments)]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member contribution is listed
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_one->id),
            $body
        );

        //filter request with another payment type (not 3)
        $request = $this->createRequest($filterroute_name, $filterroute_arguments, 'POST');
        $request = $request->withParsedBody(['payment_type_filter' => '1']);

        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => ['/contributions']], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member contribution is not listed
        $this->assertStringNotContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_one->id),
            $body
        );

        //all donations: the membership fee is not listed
        $request = $this->createRequest($filterroute_name, $filterroute_arguments, 'POST');
        $request = $request->withParsedBody([
            'payment_type_filter' => '-1',
            'contrib_type_filter' => \Galette\Entity\Contribution::TYPE_DONATION
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_one->id),
            $body
        );
        $this->assertStringContainsString('<option value="donation" selected="selected">', $body);

        //all membership fees: it is listed
        $request = $this->createRequest($filterroute_name, $filterroute_arguments, 'POST');
        $request = $request->withParsedBody(['contrib_type_filter' => \Galette\Entity\Contribution::TYPE_FEE]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="contrib_id" value="%1$s"/>', $contrib_one->id),
            $body
        );
        $this->assertStringContainsString('<option value="fee" selected="selected">', $body);
        $this->assertStringContainsString('<optgroup label="Donations">', $body);

        //one contribution type replaces the kind
        $request = $this->createRequest($filterroute_name, $filterroute_arguments, 'POST');
        $request = $request->withParsedBody(['contrib_type_filter' => '1']);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('<option value="fee" selected="selected">', $body);
        $this->assertStringContainsString('<option value="1" selected="selected">', $body);
    }

    /**
     * Test decimal part of amounts from query string is kept
     */
    public function testDecimalAmounts(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $contrib_data = $this->getContribData();
        $contrib_data['montant_cotis'] = '25.5';
        $contrib = $this->createContrib($contrib_data);
        $row = sprintf('id="row_%1$s"', $contrib->id);

        //contributions that can be attached to a transaction
        foreach (['25.5' => true, '25.49' => false] as $max_amount => $listed) {
            $request = $this->createRequest(
                'contributions',
                ['type' => 'contributions'],
                query_params: ['ajax' => 'true', 'max_amount' => (string)$max_amount]
            );
            $test_response = $this->app->handle($request);
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString(
                sprintf('name="max_amount" value="%1$s"', $max_amount),
                $body
            );
            $this->assertSame($listed, str_contains($body, $row));
        }

        //amount set from query string
        $request = $this->createRequest(
            'addContribution',
            ['type' => \Galette\Entity\Contribution::TYPE_FEE],
            query_params: ['montant_cotis' => '25.5']
        );
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $this->assertStringContainsString(
            'id="montant_cotis" value="25.5"',
            (string)$test_response->getBody()
        );
    }

    /**
     * Data provider for contribution type
     *
     * @return array<int, array<string, int|string>>
     */
    public static function contributionTypeProvider(): array
    {
        return [
            ['type' => \Galette\Entity\Contribution::TYPE_FEE],
            ['type' => \Galette\Entity\Contribution::TYPE_DONATION]
        ];
    }

    /**
     * Test contributions add page
     *
     * @param string $type Contribution type
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('contributionTypeProvider')]
    public function testAddPage(string $type): void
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

        $route_name = 'addContribution';
        $route_arguments = ['type' => $type];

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

        //change preferences so managers can create contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:create');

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
        $cdata = $this->getContribData();
        $cdata['id_type_cotis'] = 5; //donation
        $cdata['id_adh'] = $member_three->id; //member not part of "Group 1"

        $contrib = $this->container->make(
            \Galette\Entity\Contribution::class,
            ['args' => [
                'type' => $cdata['id_type_cotis'], //donation
                'adh' => $cdata['id_adh'],  //member not part of "Group 1"
            ]]
        );
        $check = $contrib->check($cdata, $contrib->getRequired(), []);
        $this->assertSame(
            [
                '- Please select a member from a group you manage.',
                '- Mandatory field <a href="#id_adh">Contributor</a> empty.'
            ],
            $check
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Please select a member from a group you manage');
        $this->session->form_values_contribution_new = $cdata;

        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        //change preferences so managers can create contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:create');

        $this->expectOK($test_response);

        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('New ', $body);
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
     * Test contributions edit page
     *
     * @param string $type Contribution type
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('contributionTypeProvider')]
    public function testEditPage(string $type): void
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
        $contrib_data = $this->getContribData();
        $contrib_data['id_type_cotis'] = $type === \Galette\Entity\Contribution::TYPE_FEE ? 1 : 5; //annual fee or donation in money
        $this->createContrib($contrib_data);
        $expected = [];
        if ($type === \Galette\Entity\Contribution::TYPE_DONATION) {
            $expected = [
                'id_type_cotis' => 5,
                'row_class' => 'active-account cotis-never',
                'type' => \Galette\Entity\Contribution::TYPE_DONATION
            ];
        }
        $this->checkContribExpected(contrib: null, new_expecteds: $expected);
        $this->login->logout();

        $route_name = 'editContribution';
        $route_arguments = ['type' => $type, 'id' => (string)$this->contrib->id];

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can access add page
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);

        //contribution that does not exists
        $request = $this->createRequest($route_name, ['id' => '999999'] + $route_arguments);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'contributions'])]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'No contribution #999999');
        $this->expectFlashData(['error_detected' => ['Unable to load contribution #999999!']]);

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

        //groups manager: refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        //change preferences so managers can see and create group members contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:attach']);
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:read');
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:create');

        $this->expectAuthMiddlewareRefused($test_response);

        $this->login->logout();
    }

    /**
     * Test add contributions
     *
     * @param string $type Contribution type
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('contributionTypeProvider')]
    public function testAddContribution(string $type): void
    {
        $member_one = $this->getMemberOne();
        $contrib_data = $this->getContribData();
        $contrib_data['id_type_cotis'] = $type === \Galette\Entity\Contribution::TYPE_FEE ? 1 : 5; //annual fee or donation in money
        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());

        $route_name = 'doAddContribution';
        $route_arguments = ['type' => $type];

        $expected_count = 0;
        $count_select = $this->zdb->select(\Galette\Entity\Contribution::TABLE);
        $remove_contributions = $this->zdb->delete(\Galette\Entity\Contribution::TABLE);
        $result = $this->zdb->execute($count_select);
        $this->assertCount($expected_count, $result);

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody($contrib_data);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        $result = $this->zdb->execute($count_select);
        $this->assertCount(0, $result); //no contribution added

        //super-admin can access add page
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'contributions']) . '?id_adh=' . $member_one->id]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Contribution has been successfully stored']]);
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
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'contributions']) . '?id_adh=' . $member_one->id]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Contribution has been successfully stored']]);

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
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'contributions']) . '?id_adh=' . $member_one->id]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Contribution has been successfully stored']]);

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
        $this->assertCount(0, $result); //no contribution added

        //change preferences so managers can create group members contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);

        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:create');

        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('slash')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Contribution has been successfully stored']]);

        $result = $this->zdb->execute($count_select);
        $this->assertCount(1, $result); //one contribution added by group manager
        $this->assertCount(1, $this->zdb->execute($remove_contributions));

        //Test group manager cannot create contribution for a member he do not own
        $contrib_data['id_adh'] = $member_new->id; //set contribution for new member
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody($contrib_data);

        //change preferences so managers can create group members contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);

        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:create');

        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor($route_name, $route_arguments)]],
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
                    '- Mandatory field <a href="#id_adh">Contributor</a> empty.'
                ]
            ]
        );

        $this->login->logout();

        $result = $this->zdb->execute($count_select);
        $this->assertCount(0, $result); //no contribution added
    }

    /**
     * Test values of a submission that could not be stored are displayed again
     */
    public function testKeepSubmittedValues(): void
    {
        $this->getMemberTwo();
        $this->logSuperAdmin();
        $contrib = $this->createContrib($this->getContribData());
        $type = \Galette\Entity\Contribution::TYPE_FEE;

        $cases = [
            'new' => [
                'store' => $this->createRequest('doAddContribution', ['type' => $type], 'POST'),
                'form' => $this->createRequest('addContribution', ['type' => $type])
            ],
            (string)$contrib->id => [
                'store' => $this->createRequest('doEditContribution', ['type' => $type, 'id' => (string)$contrib->id], 'POST'),
                'form' => $this->createRequest('editContribution', ['type' => $type, 'id' => (string)$contrib->id])
            ]
        ];

        foreach ($cases as $key => $requests) {
            $values = [
                'montant_cotis' => 4242,
                'info_cotis' => 'Kept information',
                'date_enreg' => 'not a date'
            ] + $this->getContribData();
            $test_response = $this->app->handle($requests['store']->withParsedBody($values));
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been threw attempting to edit/store a contribution');
            $this->expectFlashData(['error_detected' => ['- Wrong date format (Y-m-d) for Date!']]);

            //only values are kept, the session can be stored
            $this->assertSame($values, $this->session->{'form_values_contribution_' . $key});
            $this->assertIsArray(unserialize(serialize($_SESSION)));

            $test_response = $this->app->handle($requests['form']);
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString('>Kept information</textarea>', $body);
            $this->assertStringContainsString('value="4242"', $body);
            $this->assertNull($this->session->{'form_values_contribution_' . $key} ?? null);
        }

        $this->login->logout();
    }

    /**
     * Test controls the contribution does not carry are displayed as submitted, and files are asked again
     */
    public function testKeepSubmittedControls(): void
    {
        $this->getMemberTwo();
        $this->logSuperAdmin();
        $type = \Galette\Entity\Contribution::TYPE_FEE;
        $mail_method = $this->preferences->pref_mail_method;
        $mailowner = $this->preferences->pref_bool_mailowner;
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_PHPMAIL;
        $this->preferences->pref_bool_mailowner = false;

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
        $values = ['date_enreg' => 'not a date', 'mail_confirm' => '1'] + $this->getContribData();
        $test_response = $this->app->handle(
            $this->createRequest('doAddContribution', ['type' => $type], 'POST')
                ->withParsedBody($values)
                ->withUploadedFiles($uploaded)
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been threw attempting to edit/store a contribution');
        $this->expectFlashData(['error_detected' => ['- Wrong date format (Y-m-d) for Date!']]);
        $this->assertSame(['info_field_42_1' => 'receipt.pdf'], $this->session->form_files_contribution_new);

        $test_response = $this->app->handle($this->createRequest('addContribution', ['type' => $type]));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="mail_confirm" value="1" checked="checked"', $body);
        $this->assertStringContainsString(
            'Files are not kept when a form is displayed again: select receipt.pdf again.',
            $body
        );
        $this->assertNull($this->session->form_files_contribution_new ?? null);

        //an unchecked box stays unchecked, whatever the preference
        $this->preferences->pref_bool_mailowner = true;
        $this->session->form_values_contribution_new = $this->getContribData();
        $test_response = $this->app->handle($this->createRequest('addContribution', ['type' => $type]));
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="mail_confirm" value="1"/>', $body);
        $this->assertStringNotContainsString('Files are not kept', $body);

        unlink($file);
        $this->preferences->pref_mail_method = $mail_method;
        $this->preferences->pref_bool_mailowner = $mailowner;
        $this->login->logout();
    }

    /**
     * Test edit contributions
     *
     * @param string $type Contribution type
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('contributionTypeProvider')]
    public function testEditContribution(string $type): void
    {
        $member_one = $this->getMemberOne();

        $this->logSuperAdmin();
        $contrib_data = $this->getContribData();
        $contrib_data['id_type_cotis'] = $type === \Galette\Entity\Contribution::TYPE_FEE ? 1 : 5; //annual fee or donation in money
        $this->createContrib($contrib_data);
        $expected = [];
        if ($type === \Galette\Entity\Contribution::TYPE_DONATION) {
            $expected = [
                'id_type_cotis' => 5,
                'row_class' => 'active-account cotis-never',
                'type' => \Galette\Entity\Contribution::TYPE_DONATION
            ];
        }
        $this->checkContribExpected(contrib: null, new_expecteds: $expected);
        $this->login->logout();

        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());

        $route_name = 'doEditContribution';
        $route_arguments = ['type' => $type, 'id' => (string)$this->contrib->id];

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody($contrib_data);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can access add page
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'contributions']) . '?id_adh=' . $member_one->id]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Contribution has been successfully stored']]);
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
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'contributions']) . '?id_adh=' . $member_one->id]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Contribution has been successfully stored']]);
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
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'contributions']) . '?id_adh=' . $member_one->id]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Contribution has been successfully stored']]);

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

        //change preferences so managers can see and create group members contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:attach']);
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);

        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:read');
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:create');

        $this->expectAuthMiddlewareRefused($test_response);

        $this->login->logout();
    }

    /**
     * Test remove contribution page
     */
    public function testRemovePage(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $this->createContribution();
        $contrib_one = $this->contrib;
        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());

        $this->createContribution();
        $contrib_two = $this->contrib;
        $this->login->logOut();

        $route_name = 'removeContribution';
        $route_arguments = ['type' => 'contributions', 'id' => (string)$contrib_one->id];

        $request = $this->createRequest($route_name, $route_arguments);

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Remove contribution #' . $contrib_one->id, $body);
        $this->expectOK($test_response);

        $batch_request = $this->createRequest('removeContributions', ['type' => 'contributions']);
        $batch_request = $batch_request->withParsedBody([
            'id' => [
                $contrib_one->id,
                $contrib_two->id
            ]
        ]);
        $test_response = $this->app->handle($batch_request);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Remove 2 contributions', $body);
        $this->login->logout();

        //test with simple member: refused from authenticate middleware
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);
        $this->assertSame($member_one->id, $contrib_one->member);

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
        $this->assertStringContainsString('Remove contribution #' . $contrib_one->id, $body);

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
        $this->assertStringContainsString('Remove contribution #' . $contrib_one->id, $body);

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
     * Test delete contribution
     */
    public function testDeleteContribution(): void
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

        $this->createContribution();
        $contrib_two = $this->contrib;
        $member_one = $this->getMemberOne();
        $this->createContribution();
        $contrib_one = $this->contrib;
        $this->login->logOut();

        $route_name = 'doRemoveContribution';
        $route_arguments = ['type' => 'contributions'];

        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody(['id' => [$contrib_one->id, $contrib_two->id]]);

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'contributions'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Removal has not been confirmed!']]);

        //make sure contributions still exists
        $select = $this->zdb->select(\Galette\Entity\Contribution::TABLE)
            ->where(['id_cotis' => [$contrib_one->id, $contrib_two->id]]);
        $result = $this->zdb->execute($select);
        $this->assertCount(2, $result);

        $request = $request->withParsedBody(['id' => [$contrib_one->id, $contrib_two->id], 'confirm' => true]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'contributions'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);

        //make sure contributions no longer exists
        $select = $this->zdb->select(\Galette\Entity\Contribution::TABLE)
            ->where(['id_cotis' => [$contrib_one->id, $contrib_two->id]]);
        $result = $this->zdb->execute($select);
        $this->assertCount(0, $result);
        $this->login->logout();

        $request = $this->createRequest($route_name, $route_arguments, 'POST');

        //test with simple member: refused from authenticate middleware
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);
        $this->assertSame($member_one->id, $contrib_one->member);

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        //set member as staff
        $this->logSuperAdmin();
        $this->createContribution();
        $contrib = $this->contrib;
        $this->login->logOut();
        $staff_member = $this->getStaffMember($member_one);
        $request = $request->withParsedBody(['id' => [$contrib->id], 'confirm' => true]);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'contributions'])]],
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
        $this->createContribution();
        $contrib = $this->contrib;
        $this->login->logOut();
        $request = $request->withParsedBody(['id' => [$contrib->id], 'confirm' => true]);

        $adm_member = $this->getAdminMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'contributions'])]],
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
     * Test each contribution is checked on removal, as delete may be granted on some groups only
     */
    public function testDeleteContributionGroupScope(): void
    {
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'contribution:delete');
        try {
            $this->logSuperAdmin();
            $this->getMemberTwo();
            $this->createContribution();
            $contrib_two = $this->contrib;
            $this->login->logOut();

            $this->logGroupManager();
            $request = $this->createRequest('doRemoveContribution', ['type' => 'contributions'], 'POST')
                ->withParsedBody(['id' => [$contrib_two->id], 'confirm' => true]);
            $test_response = $this->app->handle($request);
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['error_detected' => ['An error occurred trying to delete :(']]);
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                'Trying to remove contributions #' . $contrib_two->id . ' without appropriate permissions'
            );
            $this->expectLogEntry(\Analog\Analog::ERROR, 'An error occurred on delete');

            $select = $this->zdb->select(\Galette\Entity\Contribution::TABLE)
                ->where(['id_cotis' => $contrib_two->id]);
            $this->assertCount(1, $this->zdb->execute($select));
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:delete');
            $this->login->logOut();
        }
    }

    /**
     * Test mass contributions are refused to group managers
     */
    public function testMassAddContributionsGroupManager(): void
    {
        $this->logGroupManager();
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);

        $requests = [
            $this->createRequest('massAddContributionsChooseType', []),
            $this->createRequest('massAddContributions', [], 'POST'),
            $this->createRequest('doMassAddContributions', [], 'POST'),
        ];
        foreach ($requests as $request) {
            $test_response = $this->app->handle($request);
            $this->expectAuthMiddlewareRefused($test_response);
        }
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:create');

        $this->login->logOut();
    }

    /**
     * Test groups managers see their groups members contributions and transactions
     * only when preferences allow it
     */
    public function testListGroupManagerPreferences(): void
    {
        $group = $this->logGroupManager();
        $this->login->logOut();
        $this->logSuperAdmin();
        $member_two = $this->getMemberTwo();
        $this->assertTrue($group->setMembers([$member_two]));
        $this->createContribution();
        $transaction = $this->container->make(\Galette\Entity\Transaction::class);
        $this->assertTrue(
            $transaction->check(
                [
                    'id_adh' => $member_two->id,
                    'trans_date' => date('Y-m-d'),
                    'trans_amount' => 77,
                    'trans_desc' => 'FAKER' . $this->seed,
                    'type_paiement_trans' => 6,
                ],
                [],
                []
            )
        );
        $this->assertTrue($transaction->store($this->history));
        $this->login->logOut();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));


        foreach (['contributions', 'transactions'] as $type) {
            foreach ([false, true] as $allowed) {
                if ($allowed) {
                    $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:read']);
                } else {
                    $this->revokeFromRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:read']);
                }
                unset($this->session->{$type . '_filter'});

                $request = $this->createRequest(
                    'contributions',
                    ['type' => $type],
                    query_params: [\Galette\Entity\Adherent::PK => (string)$member_two->id]
                );
                $test_response = $this->app->handle($request);
                $this->assertSame(200, $test_response->getStatusCode());
                $body = (string)$test_response->getBody();
                if ($allowed) {
                    $this->assertStringContainsString($member_two->sname, $body);
                } else {
                    $this->assertStringNotContainsString($member_two->sname, $body);
                    $this->expectLogEntry(
                        \Analog\Analog::WARNING,
                        'Trying to display ' . $type . ' for member #' . $member_two->id
                        . ' without appropriate ACLs'
                    );
                }
            }
        }

        $this->login->logOut();
    }

    /**
     * Test add page does not preselect a member out of reach
     */
    public function testAddPageMemberScope(): void
    {
        $member_two = $this->getMemberTwo();
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);

        $group = $this->logGroupManager();
        $request = $this->createRequest(
            'addContribution',
            ['type' => \Galette\Entity\Contribution::TYPE_FEE],
            query_params: [\Galette\Entity\Adherent::PK => (string)$member_two->id]
        );

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $this->assertStringNotContainsString($member_two->sname, (string)$test_response->getBody());

        $this->assertTrue($group->setMembers([$member_two]));
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $this->assertStringContainsString($member_two->sname, (string)$test_response->getBody());

        $this->login->logOut();
    }

    /**
     * Create one contribution for members one and two, and select both for mass change
     *
     * @return array<int,\Galette\Entity\Contribution>
     */
    private function prepareMassChange(): array
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->createContribution();
        $contrib_one = $this->contrib;
        $member_two = $this->getMemberTwo();
        //change language
        $this->assertTrue($member_two->check(['pref_lang' => 'en_US'], [], []));
        $this->assertTrue($member_two->store());
        $this->createContribution();
        $contrib_two = $this->contrib;
        $this->login->logOut();

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->selected = [$contrib_one->id, $contrib_two->id];
        $controller = new \Galette\Controllers\Crud\ContributionsController($this->container);
        $this->session->{$controller->getFilterName('contributions', ['suffix' => 'masschange'])} = $filters;

        return [$contrib_one, $contrib_two];
    }

    /**
     * Test batch action redirecting to mass change
     */
    public function testBatchMassChange(): void
    {
        [$contrib_one, $contrib_two] = $this->prepareMassChange();

        $this->logSuperAdmin();
        $request = $this->createRequest('batch-contributionslist', ['type' => 'contributions'], 'POST');
        $request = $request->withParsedBody([
            'masschange' => true,
            'entries_sel' => [$contrib_one->id, $contrib_two->id]
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('masschangeContributions')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());

        $controller = new \Galette\Controllers\Crud\ContributionsController($this->container);
        $filters = $this->session->{$controller->getFilterName('contributions', ['suffix' => 'masschange'])};
        $this->assertSame([$contrib_one->id, $contrib_two->id], $filters->selected);

        //neither mass change nor CSV export are available on transactions
        foreach (['masschange', 'csv'] as $action) {
            $request = $this->createRequest('batch-contributionslist', ['type' => 'transactions'], 'POST');
            $request = $request->withParsedBody([
                $action => true,
                'entries_sel' => [1]
            ]);
            $test_response = $this->app->handle($request);
            $this->assertSame(500, $test_response->getStatusCode(), $action);
        }
    }

    /**
     * Test mass change page
     */
    public function testMassChangePage(): void
    {
        $this->prepareMassChange();
        $expected_title = 'Mass change 2 contributions';

        //login is required to access this page
        $request = $this->createRequest('masschangeContributions');
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can access page
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($expected_title, $body);
        $this->assertStringContainsString('name="mass_type_paiement_cotis"', $body);
        $this->assertStringContainsString('name="mass_date_enreg"', $body);
        $this->assertStringContainsString('name="mass_info_cotis"', $body);
        //fields that cannot be mass changed
        $this->assertStringNotContainsString('name="montant_cotis"', $body);
        $this->assertStringNotContainsString('name="id_adh"', $body);
        $this->login->logout();

        //member cannot access page
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);
        $this->login->logout();

        //staff can access page
        $member_one = $this->getMemberOne();
        $staff_member = $this->getStaffMember($member_one);
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isStaff());
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $this->assertStringContainsString($expected_title, (string)$test_response->getBody());
        $this->login->logout();
        $this->resetStaffStatus($staff_member, $member_one);

        //group manager cannot access page
        $member_two = $this->getMemberTwo();
        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);
    }

    /**
     * Test mass change review page
     */
    public function testValidateMassChange(): void
    {
        [$contrib_one, $contrib_two] = $this->prepareMassChange();
        $expected_title = 'Review mass change 2 contributions';

        //login is required to access this page
        $request = $this->createRequest('masschangeContributionsReview', [], 'POST');
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);

        //confirmation is expected
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['Mass changes has not been confirmed!']]);

        $request = $request->withParsedBody(['confirm' => 1]);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($expected_title, $body);
        $this->assertStringContainsString('No changes selected', $body);

        //value without its mass checkbox is ignored
        $request = $request->withParsedBody([
            'confirm' => 1,
            'info_cotis' => 'Not checked'
        ]);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $this->assertStringContainsString('No changes selected', (string)$test_response->getBody());

        $request = $request->withParsedBody([
            'confirm' => 1,
            'mass_info_cotis' => 'on',
            'info_cotis' => 'Mass comment',
            'mass_type_paiement_cotis' => 'on',
            'type_paiement_cotis' => \Galette\Entity\PaymentType::CASH,
            'mass_montant_cotis' => 'on',
            'montant_cotis' => 1000
        ]);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($expected_title, $body);
        $this->assertStringNotContainsString('No changes selected', $body);
        $this->assertStringContainsString('<input type="hidden" name="info_cotis" value="Mass comment"/>', $body);
        $this->assertStringContainsString('Comments: Mass comment', $body);
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="type_paiement_cotis" value="%1$s"/>', \Galette\Entity\PaymentType::CASH),
            $body
        );
        $this->assertStringContainsString('Payment type: Cash', $body);
        $this->assertStringNotContainsString('name="montant_cotis"', $body);
        foreach ([$contrib_one->id, $contrib_two->id] as $id) {
            $this->assertStringContainsString(sprintf('<input type="hidden" name="id[]" value="%1$s"/>', $id), $body);
        }
    }

    /**
     * Test mass change storage
     */
    public function testDoMassChange(): void
    {
        [$contrib_one, $contrib_two] = $this->prepareMassChange();

        //a boolean dynamic field, set on first contribution
        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, \Galette\DynamicFields\DynamicField::BOOLEAN);
        $this->assertTrue(
            $df->store([
                'form_name'         => 'contrib',
                'field_name'        => 'Checked',
                'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
                'field_type'        => \Galette\DynamicFields\DynamicField::BOOLEAN,
                'field_required'    => 0,
                'field_repeat'      => 1
            ]),
            implode(' ', $df->getErrors())
        );
        $bool_field = 'info_field_' . $df->getId() . '_1';

        $this->logSuperAdmin();
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $this->assertTrue($contrib->load($contrib_one->id));
        $this->assertTrue($contrib->check([$bool_field => '1'], [], []));
        $this->assertTrue($contrib->store());
        $this->login->logout();

        $redirect = $this->routeparser->urlFor('contributions', ['type' => 'contributions']);
        $ids = [$contrib_one->id, $contrib_two->id];

        //login is required
        $request = $this->createRequest('massstorecontributions', [], 'POST');
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$redirect]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['Mass changes has not been confirmed!']]);

        $request = $request->withParsedBody(['confirm' => 1, 'id' => $ids]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['Nothing to do!']]);

        //fields that cannot be mass changed are dropped
        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $ids,
            'montant_cotis' => 1000
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Permission issue mass editing field montant_cotis');
        $this->expectFlashData(['error_detected' => ['Nothing to do!']]);

        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $ids,
            'type_paiement_cotis' => \Galette\Entity\PaymentType::CASH,
            'date_enreg' => '2020-01-15',
            'montant_cotis' => 1000
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$redirect]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Permission issue mass editing field montant_cotis');
        $this->expectFlashData(['success_detected' => ['2 contributions have been changed successfully!']]);

        foreach ([$contrib_one, $contrib_two] as $orig) {
            $contrib = $this->container->make(\Galette\Entity\Contribution::class);
            $this->assertTrue($contrib->load($orig->id));
            $this->assertSame(\Galette\Entity\PaymentType::CASH, $contrib->payment_type);
            $this->assertSame('2020-01-15', self::notNull($contrib->raw_date)->format('Y-m-d'));
            //not posted fields are left untouched
            $this->assertSame($orig->amount, $contrib->amount);
            $this->assertSame('FAKER' . $this->seed, $contrib->info);
            $this->assertSame(self::notNull($orig->raw_begin_date)->format('Y-m-d'), self::notNull($contrib->raw_begin_date)->format('Y-m-d'));
            $this->assertSame(self::notNull($orig->raw_end_date)->format('Y-m-d'), self::notNull($contrib->raw_end_date)->format('Y-m-d'));
        }

        //not posted boolean dynamic field is left untouched
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $this->assertTrue($contrib->load($contrib_one->id));
        $values = $contrib->getDynamicFields()->getValues(self::notNull($df->getId()));
        $this->assertSame('1', (string)$values[0]['field_val']);

        //boolean dynamic field can be mass unset
        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $ids,
            $bool_field => 0
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['2 contributions have been changed successfully!']]);
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $this->assertTrue($contrib->load($contrib_one->id));
        $values = $contrib->getDynamicFields()->getValues(self::notNull($df->getId()));
        $this->assertSame('0', (string)$values[0]['field_val']);

        //payment type cannot be changed on a contribution with a scheduled payment
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $this->assertTrue($contrib->load($contrib_two->id));
        $contrib->payment_type = \Galette\Entity\PaymentType::SCHEDULED;
        $this->assertTrue($contrib->store());
        $scheduled = $this->container->make(\Galette\Entity\ScheduledPayment::class);
        $this->assertTrue($scheduled->check([
            \Galette\Entity\Contribution::PK => $contrib_two->id,
            'id_paymenttype' => \Galette\Entity\PaymentType::CASH,
            'scheduled_date' => date('Y-m-d'),
            'comment' => 'FAKER' . $this->seed
        ]));
        $this->assertTrue($scheduled->store());

        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $ids,
            'type_paiement_cotis' => \Galette\Entity\PaymentType::CHECK
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Cannot change payment type if there is an attached scheduled payment');
        $this->expectFlashData([
            'success_detected' => ['1 contribution has been changed successfully!'],
            'error_detected' => [
                sprintf(
                    'Contribution #%1$s: Cannot change payment type if there is an attached scheduled payment',
                    $contrib_two->id
                )
            ]
        ]);
        $contrib = $this->container->make(\Galette\Entity\Contribution::class);
        $this->assertTrue($contrib->load($contrib_two->id));
        $this->assertSame(\Galette\Entity\PaymentType::SCHEDULED, $contrib->payment_type);
        $this->assertTrue($contrib->load($contrib_one->id));
        $this->assertSame(\Galette\Entity\PaymentType::CHECK, $contrib->payment_type);
        $this->login->logout();

        //member cannot mass change
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);
    }
}
