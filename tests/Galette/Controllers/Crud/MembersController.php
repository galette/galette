<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Tests\GaletteRoutingTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

use function Safe\copy;
use function Safe\file_get_contents;
use function Safe\filesize;
use function Safe\imagecreatetruecolor;
use function Safe\imagepng;
use function Safe\json_encode;
use function Safe\preg_match_all;

/**
 * Members controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MembersController extends GaletteRoutingTestCase
{
    use \Galette\Tests\DynamicFieldsHelper;
    use \Galette\Tests\Fixtures\RecordsMails;

    protected int $seed = 20250817103312;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->adh = $this->container->make(\Galette\Entity\Adherent::class);
    }

    /**
     * Test members list
     */
    public function testList(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        //add a child member to first member
        $child_data = [
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parents'       => [$member_one->id],
            'login_adh'     => 'child.johny.doe',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $child = $this->createMember($child_data);

        $route_name = 'members';
        $request = $this->createRequest($route_name);

        $controller = new \Galette\Controllers\Crud\MembersController($this->container);
        $filter_name = $controller->getFilterName($controller::getDefaultFilterName());

        //Need to be logged-in
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //superamdin can list - and can impersonate
        $this->logSuperAdmin();
        unset($this->session->$filter_name);
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member is listed and impersonate link is present
        $this->assertStringContainsString(
            $member_one->sfullname,
            $body
        );
        $this->assertStringContainsString(
            $this->routeparser->urlFor('impersonate', ['id' => (string)$member_one->id]),
            $body
        );

        //member child is listed and impersonate link is present
        $this->assertStringContainsString(
            $child->sfullname,
            $body
        );
        $this->assertStringContainsString(
            $this->routeparser->urlFor('impersonate', ['id' => (string)$child->id]),
            $body
        );

        //second member is listed and impersonate link is present
        $this->assertStringContainsString(
            $member_two->sfullname,
            $body
        );
        $this->assertStringContainsString(
            $this->routeparser->urlFor('impersonate', ['id' => (string)$member_two->id]),
            $body
        );

        $this->login->logOut();

        //test with simple member: cannot show a list of members
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);
        $request = $this->createRequest($route_name);

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        //set member as staff
        $staff_member = $this->getStaffMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        unset($this->session->$filter_name);
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member is listed
        $this->assertStringContainsString(
            $member_one->sfullname,
            $body
        );
        //member child is listed
        $this->assertStringContainsString(
            $child->sfullname,
            $body
        );
        //second member is listed
        $this->assertStringContainsString(
            $member_two->sfullname,
            $body
        );
        //no impersonate
        $this->assertStringNotContainsString(
            str_replace((string)$member_one->id, '', $this->routeparser->urlFor('impersonate', ['id' => (string)$member_one->id])),
            $body
        );

        $this->login->logOut();

        //reset staff status
        $this->resetStaffStatus($staff_member, $member_one);

        //set member as admin
        $adm_member = $this->getAdminMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        unset($this->session->$filter_name);
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member is listed
        $this->assertStringContainsString(
            $member_one->sfullname,
            $body
        );
        //member child is listed
        $this->assertStringContainsString(
            $child->sfullname,
            $body
        );
        //second member is listed
        $this->assertStringContainsString(
            $member_two->sfullname,
            $body
        );
        //no impersonate
        $this->assertStringNotContainsString(
            str_replace((string)$member_one->id, '', $this->routeparser->urlFor('impersonate', ['id' => (string)$member_one->id])),
            $body
        );

        //reset admin status
        $this->resetAdminStatus($adm_member);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two/*, $child*/]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //group manager can list members he owns
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member is listed
        $this->assertStringContainsString(
            $member_one->sfullname,
            $body
        );
        //member child is *not* listed
        $this->assertStringNotContainsString(
            $child->sfullname,
            $body
        );
        //second member is listed
        $this->assertStringContainsString(
            $member_two->sfullname,
            $body
        );
        //no impersonate
        $this->assertStringNotContainsString(
            str_replace((string)$member_one->id, '', $this->routeparser->urlFor('impersonate', ['id' => (string)$member_one->id])),
            $body
        );
    }

    /**
     * Test public members list
     */
    public function testPublicMembersList(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $this->createContribution();
        $this->assertTrue($member_one->load(self::notNull($member_one->id)));
        $member_two = $this->getMemberTwo();
        $this->createContribution();
        $this->assertTrue($member_two->load(self::notNull($member_two->id)));
        $this->login->logOut();

        //members are up to date
        $this->assertTrue($member_one->isUp2Date());
        $this->assertTrue($member_two->isUp2Date());
        //member one appears in public lists, not member two
        $this->assertTrue($member_one->appearsInMembersList());
        $this->assertFalse($member_two->appearsInMembersList());

        $route_name = 'publicMembersList';
        $request = $this->createRequest($route_name);

        //No access per default
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('slash')]],
            $test_response->getHeaders()
        );
        $this->assertSame(302, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Unauthorized']]);

        // enable public page
        $this->preferences->pref_publicpages_visibility_memberslist = \Galette\Enums\PublicPageVisibility::Everyone->value;
        $this->assertTrue($this->preferences->store());

        $test_response = $this->app->handle($request);

        //reset
        $this->preferences->pref_publicpages_visibility_memberslist = \Galette\Enums\PublicPageVisibility::StaffOnly->value;
        $this->assertTrue($this->preferences->store());

        //$this->expectOK($test_response); //FIXME: Adherent::website direct call is deprecated
        $this->assertSame([], $test_response->getHeaders());
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Calling property "website" directly is deprecated.');
        $this->expectFlashData([]);

        $body = (string)$test_response->getBody();
        //member one is listed
        $this->assertStringContainsString(
            $member_one->sfullname,
            $body
        );
        //member two is not listed
        $this->assertStringNotContainsString(
            $member_two->sfullname,
            $body
        );
    }

    /**
     * Former public members list and gallery URLs redirect to the current ones
     */
    public function testLegacyPublicPages(): void
    {
        $visibility = $this->preferences->pref_publicpages_visibility_generic;
        $this->preferences->pref_publicpages_visibility_generic = \Galette\Enums\PublicPageVisibility::Everyone->value;
        $this->assertTrue($this->preferences->store());

        $list = $this->app->handle(
            $this->createRequest('publicMembersListLegacy', ['orig' => 'list', 'option' => 'page', 'value' => '2'])
        );
        $members = $this->app->handle($this->createRequest('publicMembersListLegacy', ['orig' => 'members']));
        $gallery = $this->app->handle($this->createRequest('publicMembersGalleryLegacy', ['orig' => 'trombi']));

        //reset
        $this->preferences->pref_publicpages_visibility_generic = $visibility;
        $this->assertTrue($this->preferences->store());

        $this->assertSame(301, $list->getStatusCode());
        $this->assertSame(
            [$this->routeparser->urlFor('publicMembersList', ['option' => 'page', 'value' => '2'])],
            $list->getHeader('Location')
        );
        $this->assertSame(301, $members->getStatusCode());
        $this->assertSame([$this->routeparser->urlFor('publicMembersList')], $members->getHeader('Location'));
        $this->assertSame(301, $gallery->getStatusCode());
        $this->assertSame([$this->routeparser->urlFor('publicMembersGallery')], $gallery->getHeader('Location'));
        $this->expectFlashData([]);
    }

    /**
     * Test public members gallery
     */
    public function testPublicMembersGallery(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $this->createContribution();
        $this->assertTrue($member_one->load(self::notNull($member_one->id)));
        $member_two = $this->getMemberTwo();
        $this->createContribution();
        $this->assertTrue($member_two->load(self::notNull($member_two->id)));
        $this->login->logOut();

        //members are up to date
        $this->assertTrue($member_one->isUp2Date());
        $this->assertTrue($member_two->isUp2Date());
        //member one appears in public lists, not member two
        $this->assertTrue($member_one->appearsInMembersList());
        $this->assertFalse($member_two->appearsInMembersList());

        $route_name = 'publicMembersGallery';
        $request = $this->createRequest($route_name);

        //No access per default
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('slash')]],
            $test_response->getHeaders()
        );
        $this->assertSame(302, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Unauthorized']]);

        // enable public page
        $this->preferences->pref_publicpages_visibility_membersgallery = \Galette\Enums\PublicPageVisibility::Everyone->value;
        $this->assertTrue($this->preferences->store());

        $test_response = $this->app->handle($request);

        //reset
        $this->preferences->pref_publicpages_visibility_membersgallery = \Galette\Enums\PublicPageVisibility::StaffOnly->value;
        $this->assertTrue($this->preferences->store());

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //no member has picture
        $this->assertStringNotContainsString(
            $member_one->sfullname,
            $body
        );
        $this->assertStringNotContainsString(
            $member_two->sfullname,
            $body
        );
    }

    /**
     * Test public staff list
     */
    public function testPublicStaffList(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $this->createContribution();
        $this->assertTrue($member_one->load(self::notNull($member_one->id)));
        $member_two = $this->getMemberTwo();
        $this->createContribution();
        $this->assertTrue($member_two->load(self::notNull($member_two->id)));
        $this->login->logOut();

        //members are up to date
        $this->assertTrue($member_one->isUp2Date());
        $this->assertTrue($member_two->isUp2Date());
        //member one appears in public lists, not member two
        $this->assertTrue($member_one->appearsInMembersList());
        $this->assertFalse($member_two->appearsInMembersList());
        $staff_member = $this->getStaffMember($member_one);

        $route_name = 'publicStaffList';
        $request = $this->createRequest($route_name);

        //No access per default
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('slash')]],
            $test_response->getHeaders()
        );
        $this->assertSame(302, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Unauthorized']]);

        // enable public page
        $this->preferences->pref_publicpages_visibility_stafflist = \Galette\Enums\PublicPageVisibility::Everyone->value;
        $this->assertTrue($this->preferences->store());

        $test_response = $this->app->handle($request);

        //reset
        $this->preferences->pref_publicpages_visibility_stafflist = \Galette\Enums\PublicPageVisibility::StaffOnly->value;
        $this->assertTrue($this->preferences->store());

        //$this->expectOK($test_response); //FIXME: Adherent::website direct call is deprecated
        $this->assertSame([], $test_response->getHeaders());
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Calling property "website" directly is deprecated.');
        $this->expectFlashData([]);

        $body = (string)$test_response->getBody();
        //member one is listed
        $this->assertStringContainsString(
            $staff_member->sfullname,
            $body
        );
        //member two is not listed
        $this->assertStringNotContainsString(
            $member_two->sfullname,
            $body
        );
    }

    /**
     * Test public staff gallery
     */
    public function testPublicStaffGallery(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $this->createContribution();
        $this->assertTrue($member_one->load(self::notNull($member_one->id)));
        $member_two = $this->getMemberTwo();
        $this->createContribution();
        $this->assertTrue($member_two->load(self::notNull($member_two->id)));
        $this->login->logOut();

        //members are up to date
        $this->assertTrue($member_one->isUp2Date());
        $this->assertTrue($member_two->isUp2Date());
        //member one appears in public lists, not member two
        $this->assertTrue($member_one->appearsInMembersList());
        $this->assertFalse($member_two->appearsInMembersList());
        $staff_member = $this->getStaffMember($member_one);

        $route_name = 'publicStaffGallery';
        $request = $this->createRequest($route_name);

        //No access per default
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('slash')]],
            $test_response->getHeaders()
        );
        $this->assertSame(302, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Unauthorized']]);

        // enable public page
        $this->preferences->pref_publicpages_visibility_staffgallery = \Galette\Enums\PublicPageVisibility::Everyone->value;
        $this->assertTrue($this->preferences->store());

        $test_response = $this->app->handle($request);

        //reset
        $this->preferences->pref_publicpages_visibility_staffgallery = \Galette\Enums\PublicPageVisibility::StaffOnly->value;
        $this->assertTrue($this->preferences->store());

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //no member has picture
        $this->assertStringNotContainsString(
            $staff_member->sfullname,
            $body
        );
        $this->assertStringNotContainsString(
            $member_two->sfullname,
            $body
        );
    }

    /**
     * Test dynamic fields in members list
     */
    public function testListDynamicFields(): void
    {
        $managed = $this->logGroupManager();
        $this->login->logOut();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        $this->logSuperAdmin();
        $this->assertTrue($this->container->make(\Galette\Repository\Groups::class, ['login' => $this->login])->addMemberToGroups(
            $member_one,
            [$managed->getId() . '|' . $managed->getName()]
        ));

        $nickname = $this->createDynamicField(\Galette\DynamicFields\DynamicField::LINE, 'Long nickname');
        $phones = $this->createDynamicField(\Galette\DynamicFields\DynamicField::LINE, 'Phones', ['field_repeat' => 0]);
        $size = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::CHOICE,
            'Size',
            [
                'fixed_values' => "Small\nMedium\nLarge",
                'field_perm' => \Galette\Entity\FieldsConfig::STAFF
            ]
        );
        $volunteer = $this->createDynamicField(\Galette\DynamicFields\DynamicField::BOOLEAN, 'Volunteer');
        $notes = $this->createDynamicField(\Galette\DynamicFields\DynamicField::TEXT, 'Notes');

        $member_one_id = self::notNull($member_one->id);
        $member_two_id = self::notNull($member_two->id);
        $this->storeDynamicValues([
            [$member_one_id, $nickname, 1, 'A <rather> long nickname "indeed"'],
            [$member_one_id, $phones, 1, '0102030405'],
            [$member_one_id, $phones, 2, '0607080910'],
            [$member_one_id, $size, 1, '1'],
            [$member_one_id, $volunteer, 1, '1'],
            [$member_one_id, $notes, 1, "First\nSecond"],
            [$member_two_id, $volunteer, 1, '0'],
        ]);

        $lists_config = $this->container->get(\Galette\Entity\ListsConfig::class);
        $lists_config->load();
        $new_list = [];
        foreach (['id_adh', 'list_adh_name', 'dyn_' . $nickname, 'dyn_' . $phones, 'dyn_' . $size, 'dyn_' . $volunteer, 'dyn_' . $notes] as $key) {
            $new_list[] = $lists_config->getField($key);
        }
        $this->assertTrue($lists_config->setListFields($new_list));

        $controller = new \Galette\Controllers\Crud\MembersController($this->container);
        $filter_name = $controller->getFilterName($controller::getDefaultFilterName());
        unset($this->session->$filter_name);
        $request = $this->createRequest('members');
        //strict_variables follows GALETTE_DEBUG: an undefined template key only breaks debugging instances
        $twig = $this->container->get(\Slim\Views\Twig::class)->getEnvironment();
        $twig->enableStrictVariables();
        try {
            $test_response = $this->app->handle($request);
        } finally {
            $twig->disableStrictVariables();
        }
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();

        foreach (['Long nickname', 'Phones', 'Size', 'Volunteer', 'Notes'] as $label) {
            $this->assertMatchesRegularExpression('/<th[^>]*>\s*(<a [^>]*>\s*)?' . $label . '\s*</', $body);
        }
        //repeatable and text fields cannot be sorted
        foreach ([$nickname, $size, $volunteer] as $sortable) {
            $this->assertStringContainsString(
                $this->routeparser->urlFor('members', ['option' => 'order', 'value' => 'dyn_' . $sortable]),
                $body
            );
        }
        foreach ([$phones, $notes] as $unsortable) {
            $this->assertStringNotContainsString(
                $this->routeparser->urlFor('members', ['option' => 'order', 'value' => 'dyn_' . $unsortable]),
                $body
            );
        }

        //truncated values, with full value as a tooltip
        $this->assertStringContainsString(
            '<span title="A &lt;rather&gt; long nickname &quot;indeed&quot;">A &lt;rather&gt; long nick…</span>',
            $body
        );
        $this->assertStringContainsString(
            '<span title="0102030405, 0607080910">0102030405, 06070809…</span>',
            $body
        );
        //short values as is
        $this->assertMatchesRegularExpression('/<td data-col-label="Size">\s*Medium\s*<\/td>/', $body);
        $this->assertMatchesRegularExpression('/<td data-col-label="Notes">\s*First Second\s*<\/td>/', $body);
        $this->assertMatchesRegularExpression('/<td data-col-label="Volunteer">\s*Yes\s*<\/td>/', $body);
        $this->assertMatchesRegularExpression('/<td data-col-label="Volunteer">\s*No\s*<\/td>/', $body);

        //order by a dynamic field
        $request = $this->createRequest('members', ['option' => 'order', 'value' => 'dyn_' . $volunteer]);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertSame('dyn_' . $volunteer, $this->session->$filter_name->orderby);
        $this->assertMatchesRegularExpression('/aria-sort="ascending">\s*<a [^>]*>\s*Volunteer/', $body);
        $this->assertLessThan(
            strpos($body, 'id="member_checkbox_' . $member_one->id . '"'),
            strpos($body, 'id="member_checkbox_' . $member_two->id . '"'),
            '"No" must be listed before "Yes"'
        );
        $this->login->logOut();

        //group manager does not see staff fields
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isStaff());
        unset($this->session->$filter_name);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('Size', $body);
        $this->assertStringNotContainsString('Medium', $body);
        $this->assertStringContainsString('0102030405, 06070809…', $body);

        unset($this->session->$filter_name);
        $this->login->logOut();
    }

    /**
     * Test advanced filters on groups
     */
    public function testAdvancedFilterGroups(): void
    {
        $controller = new \Galette\Controllers\Crud\MembersController($this->container);
        $filter_name = $controller->getFilterName($controller::getDefaultFilterName());
        $this->logSuperAdmin();

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Filtered');
        $this->assertTrue($group->store());

        unset($this->session->$filter_name);
        $request = $this->createRequest('filter-memberslist', [], 'POST')->withParsedBody([
            'advanced_filtering' => '1',
            'groups_logical_operator' => (string)\Galette\Filters\AdvancedMembersList::OP_OR,
            'groups_search' => [(string)$group->getId()],
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();

        $filters = $this->session->$filter_name;
        $this->assertSame(\Galette\Filters\AdvancedMembersList::OP_OR, $filters->groups_search_log_op);
        $this->assertSame([0 => ['group' => (string)$group->getId()]], $filters->groups_search);

        $this->assertTrue($group->remove());
    }

    /**
     * Test members filters
     */
    public function testListFilter(): void
    {
        $controller = new \Galette\Controllers\Crud\MembersController($this->container);
        $filter_name = $controller->getFilterName($controller::getDefaultFilterName());

        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        //add a child member to first member
        $child_data = [
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parents'       => [$member_one->id],
            'login_adh'     => 'child.johny.doe',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $child = $this->createMember($child_data);

        //add another member
        $m3data = [
            'nom_adh'       => 'Special',
            'prenom_adh'    => 'Member',
            'login_adh'     => 'special.member',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $member_three = $this->createMember($m3data);

        $filterroute_name = 'filter-memberslist';

        //filter request on member one name
        unset($this->session->$filter_name);
        $request = $this->createRequest($filterroute_name, [], 'POST');
        $request = $request->withParsedBody([
            'field_filter' => \Galette\Repository\Members::FILTER_NAME,
            'filter_str' => $member_one->name,
        ]);

        $this->logSuperAdmin();

        $route_name = 'members';

        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor($route_name)]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member is listed
        $this->assertStringContainsString(
            $member_one->sfullname,
            $body
        );
        //member child is not listed
        $this->assertStringNotContainsString(
            $child->sfullname,
            $body
        );
        //second member is not listed
        $this->assertStringNotContainsString(
            $member_two->sfullname,
            $body
        );
        //third member is not listed
        $this->assertStringNotContainsString(
            $member_three->sfullname,
            $body
        );

        //filter request on members with mail
        unset($this->session->$filter_name);
        $request = $this->createRequest($filterroute_name, [], 'POST');
        $request = $request->withParsedBody(['email_filter' => \Galette\Repository\Members::FILTER_W_EMAIL]);

        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor($route_name)]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member is listed
        $this->assertStringContainsString(
            $member_one->sfullname,
            $body
        );
        //member child is listed
        $this->assertStringContainsString(
            $child->sfullname,
            $body
        );
        //second member is listed
        $this->assertStringContainsString(
            $member_two->sfullname,
            $body
        );
        //third member is not listed
        $this->assertStringNotContainsString(
            $member_three->sfullname,
            $body
        );

        //filter request on members without mail
        unset($this->session->$filter_name);
        $request = $this->createRequest($filterroute_name, [], 'POST');
        $request = $request->withParsedBody(['email_filter' => \Galette\Repository\Members::FILTER_WO_EMAIL]);

        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor($route_name)]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        //member is not listed
        $this->assertStringNotContainsString(
            $member_one->sfullname,
            $body
        );
        //member child is not listed
        $this->assertStringNotContainsString(
            $child->sfullname,
            $body
        );
        //second member is not listed
        $this->assertStringNotContainsString(
            $member_two->sfullname,
            $body
        );
        //third member is listed
        $this->assertStringContainsString(
            $member_three->sfullname,
            $body
        );

        //filter request on members that do not belong to any group
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Grouped');
        $this->assertTrue($group->store());
        $this->assertTrue($group->setMembers([$member_one, $member_two]));

        unset($this->session->$filter_name);
        $request = $this->createRequest($filterroute_name, [], 'POST');
        $request = $request->withParsedBody(['group_filter' => \Galette\Repository\Members::GROUP_NONE]);

        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor($route_name)]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);
        $this->assertSame(\Galette\Repository\Members::GROUP_NONE, $this->session->$filter_name->group_filter);

        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '<option value="' . \Galette\Repository\Members::GROUP_NONE . '" selected="selected">Not in any group</option>',
            $body
        );
        //member is not listed
        $this->assertStringNotContainsString(
            $member_one->sfullname,
            $body
        );
        //member child is listed
        $this->assertStringContainsString(
            $child->sfullname,
            $body
        );
        //second member is not listed
        $this->assertStringNotContainsString(
            $member_two->sfullname,
            $body
        );
        //third member is listed
        $this->assertStringContainsString(
            $member_three->sfullname,
            $body
        );
    }

    /**
     * Test members filters resets, simple criteria and saved search
     */
    public function testFilterCriteria(): void
    {
        $controller = new \Galette\Controllers\Crud\MembersController($this->container);
        $filter_name = $controller->getFilterName($controller::getDefaultFilterName());
        $filterroute_name = 'filter-memberslist';
        $this->logSuperAdmin();

        //reset filters
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->filter_str = 'something';
        $this->session->$filter_name = $filters;
        $request = $this->createRequest($filterroute_name, [], 'POST')
            ->withParsedBody(['clear_filter' => '1', 'filter_str' => 'ignored']);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertNull($this->session->$filter_name->filter_str);

        //reset advanced filters, and go to advanced search
        foreach (['clear_adv_filter' => false, 'adv_criteria' => true] as $key => $kept) {
            $this->session->$filter_name = $filters;
            $request = $this->createRequest($filterroute_name, [], 'POST')->withParsedBody([$key => '1']);
            $test_response = $this->app->handle($request);
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('advanced-search')]],
                $test_response->getHeaders()
            );
            $this->assertSame(301, $test_response->getStatusCode());
            $this->assertSame($kept, isset($this->session->$filter_name));
        }

        //simple criteria
        unset($this->session->$filter_name);
        $request = $this->createRequest($filterroute_name, [], 'POST')->withParsedBody([
            'filter_str' => 'Durand',
            'field_filter' => (string)\Galette\Repository\Members::FILTER_NAME,
            'membership_filter' => (string)\Galette\Repository\Members::MEMBERSHIP_UP2DATE,
            'filter_account' => (string)\Galette\Repository\Members::ACTIVE_ACCOUNT,
            'email_filter' => (string)\Galette\Repository\Members::FILTER_W_EMAIL,
            'group_filter' => '-42',
            'nbshow' => '20',
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);
        $filters = $this->session->$filter_name;
        $this->assertInstanceOf(\Galette\Filters\MembersList::class, $filters);
        $this->assertSame('Durand', $filters->filter_str);
        $this->assertSame(\Galette\Repository\Members::FILTER_NAME, $filters->field_filter);
        $this->assertSame(\Galette\Repository\Members::MEMBERSHIP_UP2DATE, $filters->membership_filter);
        $this->assertSame(\Galette\Repository\Members::ACTIVE_ACCOUNT, $filters->filter_account);
        $this->assertSame(\Galette\Repository\Members::FILTER_W_EMAIL, $filters->email_filter);
        $this->assertNull($filters->group_filter);
        $this->assertSame(20, $filters->show);

        //non numeric values are ignored
        $request = $this->createRequest($filterroute_name, [], 'POST')->withParsedBody([
            'field_filter' => 'name',
            'membership_filter' => 'up2date',
            'filter_account' => 'active',
        ]);
        $this->app->handle($request);
        $filters = $this->session->$filter_name;
        $this->assertSame(\Galette\Repository\Members::FILTER_NAME, $filters->field_filter);
        $this->assertSame(\Galette\Repository\Members::MEMBERSHIP_UP2DATE, $filters->membership_filter);
        $this->assertSame(\Galette\Repository\Members::ACTIVE_ACCOUNT, $filters->filter_account);

        //save search: criteria are posted again to the saved searches
        $post = ['filter_str' => 'Durand', 'savesearch' => '1'];
        $request = $this->createRequest($filterroute_name, [], 'POST')->withParsedBody($post);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('saveSearch')]],
            $test_response->getHeaders()
        );
        $this->assertSame(307, $test_response->getStatusCode());
    }

    /**
     * Test members advanced filters
     */
    public function testFilterAdvancedCriteria(): void
    {
        $controller = new \Galette\Controllers\Crud\MembersController($this->container);
        $filter_name = $controller->getFilterName($controller::getDefaultFilterName());
        $filterroute_name = 'filter-memberslist';
        $this->logSuperAdmin();

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Filtered');
        $this->assertTrue($group->store());

        unset($this->session->$filter_name);
        $request = $this->createRequest($filterroute_name, [], 'POST')->withParsedBody([
            'advanced_filtering' => '1',
            //posted criteria are all set on advanced filters
            'filter_str' => 'Durand',
            'free_field' => ['nom_adh', 'ville_adh', 'email_adh', ''],
            'free_query_operator' => [
                (string)\Galette\Filters\AdvancedMembersList::OP_CONTAINS,
                (string)\Galette\Filters\AdvancedMembersList::OP_CONTAINS,
                (string)\Galette\Filters\AdvancedMembersList::OP_IS_EMPTY,
                (string)\Galette\Filters\AdvancedMembersList::OP_CONTAINS,
            ],
            'free_text' => ['Dur', ' ', '', 'any'],
            'free_logical_operator' => ['0', '0', '1', '0'],
            'free_type' => ['0', '0', '0', '0'],
            'free_search_extra' => 'any',
            'groups_logical_operator' => (string)\Galette\Filters\AdvancedMembersList::OP_OR,
            'groups_search' => [(string)$group->getId(), ''],
            'contrib_min_amount' => '12,5',
            'contrib_max_amount' => ' ',
            'show_public_infos' => '1',
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData([]);

        $filters = $this->session->$filter_name;
        $this->assertInstanceOf(\Galette\Filters\AdvancedMembersList::class, $filters);
        $this->assertSame('Durand', $filters->filter_str);
        $this->assertSame(
            [
                0 => [
                    'idx' => 0,
                    'field' => 'nom_adh',
                    'type' => 0,
                    'search' => 'Dur',
                    'log_op' => 0,
                    'qry_op' => \Galette\Filters\AdvancedMembersList::OP_CONTAINS
                ],
                2 => [
                    'idx' => 2,
                    'field' => 'email_adh',
                    'type' => 0,
                    'search' => '',
                    'log_op' => 1,
                    'qry_op' => \Galette\Filters\AdvancedMembersList::OP_IS_EMPTY
                ],
            ],
            $filters->free_search
        );
        $this->assertSame(\Galette\Filters\AdvancedMembersList::OP_OR, $filters->groups_search_log_op);
        $this->assertSame([0 => ['group' => (string)$group->getId()]], $filters->groups_search);
        $this->assertSame(12.5, $filters->contrib_min_amount);
        $this->assertNull($filters->contrib_max_amount);
        $this->assertSame(1, $filters->show_public_infos);

        //discarded criteria
        $request = $this->createRequest($filterroute_name, [], 'POST')->withParsedBody([
            'advanced_filtering' => '1',
            'status' => ['999'],
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Status #999 does not exists!');
        $this->expectFlashData(['warning_detected' => ['Some search criteria have been ignored: status #999 no longer exists']]);
        $this->assertSame([], $this->session->$filter_name->status);

        $this->assertTrue($group->remove());
    }

    /**
     * Test redirections after a member has been added, and forced picture ratio
     */
    public function testStoreRedirections(): void
    {
        $remove_members = $this->zdb->delete(\Galette\Entity\Adherent::TABLE);
        $remove_members->where(['nom_adh' => 'Redirected']);
        $this->logSuperAdmin();

        $cases = [
            \Galette\Entity\Adherent::AFTER_ADD_TRANS => $this->routeparser->urlFor('addTransaction'),
            \Galette\Entity\Adherent::AFTER_ADD_NEW => $this->routeparser->urlFor('addMember'),
            \Galette\Entity\Adherent::AFTER_ADD_SHOW => null,
            \Galette\Entity\Adherent::AFTER_ADD_LIST => $this->routeparser->urlFor('members'),
            \Galette\Entity\Adherent::AFTER_ADD_HOME => $this->routeparser->urlFor('slash'),
        ];
        $this->preferences->pref_force_picture_ratio = true;
        try {
            foreach ($cases as $redirect => $expected) {
                $request = $this->createRequest('doAddMember', [], 'POST')->withParsedBody([
                    'nom_adh' => 'Redirected',
                    //distinct names: homonyms would have to be confirmed
                    'prenom_adh' => ['', 'Alice', 'Bob', 'Carol', 'Dave', 'Eve'][$redirect],
                    'login_adh' => 'redirected.member' . $redirect,
                    'adresse_adh' => 'A street',
                    'cp_adh' => '12345',
                    'ville_adh' => 'A town',
                    'redirect_on_create' => (string)$redirect,
                ]);
                $test_response = $this->app->handle($request);
                $this->assertSame(301, $test_response->getStatusCode());
                $this->expectNoLogEntry();
                $this->expectFlashData(['success_detected' => ['New member has been successfully added.']]);

                $location = $test_response->getHeaderLine('Location');
                if ($expected === null) {
                    $stored = $this->zdb->execute(
                        $this->zdb->select(\Galette\Entity\Adherent::TABLE)
                            ->where(['login_adh' => 'redirected.member' . $redirect])
                    )->current();
                    $expected = $this->routeparser->urlFor('member', ['id' => (string)self::notNull($stored)->id_adh]);
                }
                $this->assertSame($expected, $location);
            }
        } finally {
            $this->preferences->pref_force_picture_ratio = false;
            $this->zdb->execute($remove_members);
        }
    }

    /**
     * Set visibility of members fields
     *
     * @param array<string,int> $visibilities Visibility per field name
     */
    private function setFieldsVisibility(array $visibilities): void
    {
        foreach ($visibilities as $field => $visible) {
            $update = $this->zdb->update(\Galette\Entity\FieldsConfig::TABLE);
            $update->set(['visible' => $visible])->where([
                'table_name' => \Galette\Entity\Adherent::TABLE,
                'field_id' => $field
            ]);
            $this->zdb->execute($update);
        }
        $this->container->get(\Galette\Entity\FieldsConfig::class)->load();
        $this->container->get(\Galette\Entity\ListsConfig::class)->load();
    }

    /**
     * Get members listed once filters have been submitted
     *
     * @param array<string,mixed> $post  Submitted filters
     * @param array<string>       $order Arguments of the list route
     *
     * @return array<int> Members identifiers but current user, in displayed order
     */
    private function getFilteredList(array $post, array $order = []): array
    {
        $filter_name = \Galette\Controllers\Crud\MembersController::getDefaultFilterName();
        $filter_name = (new \Galette\Controllers\Crud\MembersController($this->container))->getFilterName($filter_name);
        unset($this->session->$filter_name);

        $test_response = $this->app->handle($this->createRequest('filter-memberslist', [], 'POST')->withParsedBody($post));
        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());

        $test_response = $this->app->handle($this->createRequest('members', $order));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        preg_match_all('/id="member_checkbox_(\d+)"/', $body, $matches);
        $this->assertMatchesRegularExpression('/\b' . count($matches[1]) . ' members?\b/', $body);
        unset($this->session->$filter_name);
        //managers also see themselves
        return array_values(array_diff(array_map(intval(...), $matches[1]), [$this->login->id]));
    }

    /**
     * Check filters that rely on fields that may be hidden are offered, or not
     *
     * @param bool $shown Should they be offered?
     */
    private function checkOfferedFilters(bool $shown): void
    {
        $twig = $this->container->get(\Slim\Views\Twig::class)->getEnvironment();
        $offered = [
            'members' => ['name="email_filter" id="filter_with_email"', '>Member number</option>', '>Job</option>'],
            'advanced-search' => ['id="filter_with_email"', '>Member number</option>', 'name="birth_date_begin"']
        ];
        foreach ($offered as $route => $contents) {
            $twig->enableStrictVariables();
            try {
                $test_response = $this->app->handle($this->createRequest($route));
            } finally {
                $twig->disableStrictVariables();
            }
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString('>Member ID</option>', $body);
            $this->assertStringContainsString('>Latecomers</option>', $body);
            $this->assertStringContainsString('>Non members</option>', $body);
            if ($route === 'advanced-search') {
                $this->assertStringContainsString('name="status[]"', $body);
                $this->assertStringContainsString('name="due_date_begin"', $body);
            }
            foreach ($contents as $content) {
                $this->assertSame($shown, str_contains($body, $content), $route . ' ' . $content);
            }
        }
    }

    /**
     * Test members list filters and order only rely on fields current user can see
     */
    public function testListFilterOnHiddenFields(): void
    {
        $staff = \Galette\Entity\FieldsConfig::STAFF;
        $manager = \Galette\Entity\FieldsConfig::MANAGER;

        $group = $this->logGroupManager();
        $this->login->logOut();
        $this->logSuperAdmin();
        $values = [
            'num_adh' => 'N42',
            'societe_adh' => 'Needle company',
            'pseudo_adh' => 'needlenick',
            'adresse_adh' => 'Needle street',
            'ville_adh' => 'Needletown',
            'email_adh' => 'needle.one@galette.eu',
            'prof_adh' => 'Needler',
            'info_public_adh' => 'Needle notes',
            'ddn_adh' => '1931-02-03'
        ];
        $one = $this->createMember([
            'nom_adh' => 'Zed',
            'prenom_adh' => 'Found',
            'login_adh' => 'needle.one',
            'is_company' => true,
            'fingerprint' => 'FAKER' . $this->seed
        ] + $values);
        $two = $this->createMember([
            'nom_adh' => 'Abe',
            'prenom_adh' => 'Other',
            'login_adh' => 'needle.two',
            'pseudo_adh' => 'zzz',
            'fingerprint' => 'FAKER' . $this->seed
        ]);
        $this->assertTrue($group->setMembers([$one, $two]));
        $this->login->logOut();

        $members = \Galette\Repository\Members::class;
        $advanced = \Galette\Filters\AdvancedMembersList::class;
        $free = fn(string $field, string $search, int $operator): array => [
            'advanced_filtering' => '1',
            'free_field' => [$field],
            'free_text' => [$search],
            'free_type' => ['0'],
            'free_logical_operator' => [(string)$advanced::OP_AND],
            'free_query_operator' => [(string)$operator]
        ];
        $search = fn(int $field, string $value): array => ['field_filter' => $field, 'filter_str' => $value];

        //field => filters that match the first member only
        $filters = [
            ['num_adh', $search($members::FILTER_NUMBER, 'N42')],
            ['societe_adh', $search($members::FILTER_COMPANY_NAME, 'needle')],
            ['pseudo_adh', $search($members::FILTER_NAME, 'needlenick')],
            ['adresse_adh', $search($members::FILTER_ADDRESS, 'needle street')],
            ['ville_adh', $search($members::FILTER_ADDRESS, 'needletown')],
            ['email_adh', $search($members::FILTER_MAIL, 'needle.one')],
            ['email_adh', ['email_filter' => $members::FILTER_W_EMAIL]],
            ['prof_adh', $search($members::FILTER_JOB, 'needler')],
            ['info_public_adh', $search($members::FILTER_INFOS, 'needle')],
            ['ddn_adh', ['advanced_filtering' => '1', 'birth_date_begin' => '1931-02-01', 'birth_date_end' => '1931-02-28']],
            ['email_adh', $free('email_adh', 'needle', $advanced::OP_CONTAINS)],
            ['email_adh', $free('email_adh', '', $advanced::OP_IS_NOT_EMPTY)],
        ];

        $fields = array_fill_keys(array_column($filters, 0), $manager);
        $mdata = $this->dataAdherentOne();
        $this->setFieldsVisibility($fields);
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        foreach ($filters as [$field, $post]) {
            $this->assertSame([$one->id], $this->getFilteredList($post), $field . ' ' . json_encode($post));
        }
        $this->assertSame([$one->id, $two->id], $this->getFilteredList([], ['option' => 'order', 'value' => 'nickname']));

        foreach (array_keys($fields) as $hidden) {
            $this->setFieldsVisibility([$hidden => $staff] + $fields);
            foreach ($filters as [$field, $post]) {
                $this->assertSame(
                    $field === $hidden ? [] : [$one->id],
                    $this->getFilteredList($post),
                    $hidden . ' hidden, filtering on ' . $field . ' ' . json_encode($post)
                );
            }
        }

        //other columns of a same filter still apply
        $this->setFieldsVisibility(array_fill_keys(array_keys($fields), $staff));
        $this->assertSame([$one->id], $this->getFilteredList($search($members::FILTER_NAME, 'found zed')));
        $this->assertSame([$one->id], $this->getFilteredList($search($members::FILTER_NAME, 'zed found')));
        $this->assertSame([$one->id], $this->getFilteredList($search($members::FILTER_ID, (string)$one->id)));
        //whatever the operator, and other criteria
        $this->assertSame([], $this->getFilteredList($free('email_adh', 'needle', $advanced::OP_NOT_CONTAINS)));
        $this->assertSame([], $this->getFilteredList(['email_filter' => $members::FILTER_WO_EMAIL]));
        //default order is used
        foreach (['nickname', 'pseudo_adh', 'email_adh', 'mdp_adh'] as $order) {
            $this->assertSame([$two->id, $one->id], $this->getFilteredList([], ['option' => 'order', 'value' => $order]), $order);
        }

        //what the list tells whatever the configuration can be filtered on
        $listed = [
            ['filter_account' => $members::ACTIVE_ACCOUNT],
            ['membership_filter' => $members::MEMBERSHIP_NEVER],
            ['advanced_filtering' => '1', 'status' => [(string)$one->status]],
        ];
        foreach ($listed as $post) {
            $this->assertEqualsCanonicalizing([$one->id, $two->id], $this->getFilteredList($post), json_encode($post));
        }
        foreach ([$members::MEMBERSHIP_LATE, $members::MEMBERSHIP_STAFF, $members::MEMBERSHIP_ADMIN] as $membership) {
            $this->assertSame([], $this->getFilteredList(['membership_filter' => $membership]));
        }

        //filters that cannot be used are not offered
        $this->checkOfferedFilters(shown: false);
        $this->login->logOut();

        //staff can see those fields
        $this->logSuperAdmin();
        foreach ($filters as [$field, $post]) {
            $this->assertContains($one->id, $this->getFilteredList($post), $field . ' ' . json_encode($post));
            $this->assertNotContains($two->id, $this->getFilteredList($post), $field . ' ' . json_encode($post));
        }
        $this->checkOfferedFilters(shown: true);
        $this->login->logOut();
    }

    /**
     * Test email search of members list also looks into social networks
     */
    public function testListFilterOnSocials(): void
    {
        $members = \Galette\Repository\Members::class;
        $group = $this->logGroupManager();
        $this->login->logOut();
        $this->logSuperAdmin();
        $one = $this->createMember([
            'nom_adh' => 'Zed',
            'prenom_adh' => 'Found',
            'login_adh' => 'needle.one',
            'email_adh' => 'needle.one@galette.eu',
            'fingerprint' => 'FAKER' . $this->seed
        ]);
        $two = $this->createMember([
            'nom_adh' => 'Abe',
            'prenom_adh' => 'Other',
            'login_adh' => 'needle.two',
            'email_adh' => 'needle.two@galette.eu',
            'fingerprint' => 'FAKER' . $this->seed
        ]);
        $social = new \Galette\Entity\Social($this->zdb);
        $this->assertTrue(
            $social
                ->setType(\Galette\Entity\Social::MASTODON)
                ->setUrl('https://mastodon.example/@NeedleSocial')
                ->setLinkedMember(id: $one->id)
                ->store()
        );
        $this->assertTrue($group->setMembers([$one, $two]));
        $this->login->logOut();

        $search = fn(string $value): array => ['field_filter' => $members::FILTER_MAIL, 'filter_str' => $value];
        $offered = function (): bool {
            $test_response = $this->app->handle($this->createRequest('members'));
            $this->expectOK($test_response);
            return str_contains((string)$test_response->getBody(), '>Email,URL,IM</option>');
        };

        $this->logSuperAdmin();
        $this->assertSame([$one->id], $this->getFilteredList($search('needlesocial')));
        $this->assertSame([$two->id], $this->getFilteredList($search('needle.two')));
        $this->login->logOut();

        //social networks are searched even when email is hidden
        $this->setFieldsVisibility(['email_adh' => \Galette\Entity\FieldsConfig::STAFF]);
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame([$one->id], $this->getFilteredList($search('needlesocial')));
        $this->assertSame([], $this->getFilteredList($search('needle.two')));
        $this->assertTrue($offered());

        //but not when they are disabled
        $this->preferences->pref_disable_members_socials = true;
        try {
            $this->assertSame([], $this->getFilteredList($search('needlesocial')));
            $this->assertFalse($offered());
        } finally {
            $this->preferences->pref_disable_members_socials = false;
        }
        $this->login->logOut();
    }

    /**
     * Test public members list filters
     */
    public function testPublicMembersListFilter(): void
    {
        $controller = new \Galette\Controllers\Crud\MembersController($this->container);
        $filter_name = $controller->getFilterName($controller->getDefaultFilterName(), ['prefix' => 'public', 'suffix' => 'list']);

        $filterroute_name = 'filterPublicMembersList';

        //show 42 elements
        unset($this->session->$filter_name);
        $request = $this->createRequest($filterroute_name, [], 'POST');
        $request = $request->withParsedBody([
            'nbshow' => 42
        ]);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('publicMembersList')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $this->assertSame(42, $this->session->$filter_name->show);
    }

    /**
     * Test public members gallery filters
     */
    public function testPublicMembersGalleryFilter(): void
    {
        $controller = new \Galette\Controllers\Crud\MembersController($this->container);
        $filter_name = $controller->getFilterName($controller->getDefaultFilterName(), ['prefix' => 'public', 'suffix' => 'trombi']);

        $filterroute_name = 'filterPublicMembersGallery';

        //show 42 elements
        unset($this->session->$filter_name);
        $request = $this->createRequest($filterroute_name, [], 'POST');
        $request = $request->withParsedBody([
            'nbshow' => 42
        ]);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('publicMembersGallery')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $this->assertSame(42, $this->session->$filter_name->show);
    }

    /**
     * Test members add page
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

        $route_name = 'addMember';

        //login is required to access this page
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can access add page
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $this->login->logout();

        //test with simple member: refused from authenticate middleware
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());
        $request = $this->createRequest($route_name);

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        //change preferences so members can create child members - route is still not accessible
        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $this->expectAuthMiddlewareRefused($test_response);

        $this->login->logout();

        //set member as staff
        $staff_member = $this->getStaffMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $request = $this->createRequest($route_name);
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

        $request = $this->createRequest($route_name);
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
        $this->expectAuthMiddlewareRefused($this->app->handle($request));

        //change preferences so managers can create members
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:create');

        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:create');

        $this->expectOK($test_response);
        $this->login->logout();

        //simulate error while saving, values are kept in session
        $this->logSuperAdmin();
        $mdata = $this->dataAdherentOne();
        $mdata['login_adh'] = 'login_4_test';
        $mdata['email_adh'] = 'email_4_test@galette.eu';
        unset($mdata['nom_adh']);
        $this->session->form_values_member_new = $mdata;

        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);

        $this->expectOK($test_response);

        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($mdata['email_adh'], $body);
        $this->login->logout();
    }

    /**
     * Test members self subscription page
     */
    public function testSelfSubscriptionPage(): void
    {
        $route_name = 'subscribe';
        $request = $this->createRequest($route_name);

        //preference is required to access this page - enabled per default
        $this->preferences->pref_bool_selfsubscribe = false;
        $this->assertTrue($this->preferences->store());

        $test_response = $this->app->handle($request);

        //Reset
        $this->preferences->pref_bool_selfsubscribe = true;
        $this->assertTrue($this->preferences->store());

        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('slash')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('slash')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);
        $this->login->logout();

        $test_response = $this->app->handle($request);

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('<title>Registration', $body);
        $this->assertStringContainsString('name="gaptcha"', $body);
        $this->assertStringContainsString('name="photo"', $body);
    }

    /**
     * Test members add child page
     */
    public function testAddChildPage(): void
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

        $route_name = 'addMemberChild';

        //login is required to access this page
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin cannot access add child page, since it's not a regular member
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

        //change preferences so members can create child members - route is still not accessible
        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

        $this->login->logout();

        //by default, simple members cannot add child members
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);

        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

        //change preferences so members can create child members - route is now accessible
        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $this->expectOK($test_response);
        $body  = (string)$test_response->getBody();
        //the child is attached to who adds it
        $this->assertStringContainsString(
            sprintf(
                '<a href="%1$s">%2$s</a>',
                $this->routeparser->urlFor('member', ['id' => (string)$member_one->id]),
                $member_one->sname
            ),
            $body
        );
        $this->assertStringNotContainsString('name="parents[]"', $body);
        //child form is stored from the child route, other ones require member:create
        $this->assertStringContainsString(
            sprintf('<form action="%1$s"', $this->routeparser->urlFor('doAddMemberChild')),
            $body
        );
        $this->assertStringContainsString('<input type="hidden" name="addchild" value="true"/>', $body);

        //groups managers using addMemberChild route must be set as parent, as every other member
        $this->logSuperAdmin();
        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));
        $this->login->logout();

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //by default, groups managers like simple members cannot add child members
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

        //change preferences so managers can create child members
        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            sprintf(
                '<a href="%1$s">%2$s</a>',
                $this->routeparser->urlFor('member', ['id' => (string)$member_two->id]),
                $member_two->sname
            ),
            $body
        );
        $this->assertStringNotContainsString('name="parents[]"', $body);
    }

    /**
     * Test members edit page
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

        $route_name = 'editMember';
        $route_arguments = ['id' => (string)$member_one->id];

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can access edit page
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(self::notNull($member_one->login), $body);
        $this->assertStringContainsString($member_one->name, $body);
        //actions menu: display page first, then impersonating for super-admin only
        $this->assertStringContainsString(
            'href="' . $this->routeparser->urlFor('member', $route_arguments) . '"',
            $body
        );
        $impersonate_link = 'formaction="' . $this->routeparser->urlFor('impersonate', $route_arguments) . '"';
        $this->assertStringContainsString($impersonate_link, $body);

        //member that does not exists
        $request = $this->createRequest($route_name, ['id' => '999999']);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'No member #999999');
        $this->expectFlashData(['error_detected' => ['No member #999999.']]);

        $this->login->logout();

        //member can edit his own information
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());
        $request = $this->createRequest($route_name, $route_arguments);

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(self::notNull($member_one->login), $body);
        $this->assertStringContainsString($member_one->name, $body);
        $this->assertStringNotContainsString($impersonate_link, $body);

        $this->login->logout();

        //another member cannot edit information
        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('me')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([
            'error_detected' => ['You do not have permission for requested URL.']
        ]);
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
        //only super-admin can impersonate
        $this->assertStringNotContainsString($impersonate_link, (string)$test_response->getBody());

        $this->login->logOut();
        //reset admin status
        $this->resetAdminStatus($adm_member);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        //with default preferences, groups manager cannot access edit page
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('me')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

        $this->assertTrue($g1->setMembers([]));

        //change preferences so managers can edit group members
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:edit');

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:edit');

        //NOK since member_one is not part of group 1
        $this->assertSame(['Location' => [$this->routeparser->urlFor('me')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        //change preferences so managers can edit group members
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:edit');

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:edit');

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(self::notNull($member_one->login), $body);
        $this->assertStringContainsString($member_one->name, $body);

        $this->login->logout();
    }

    /**
     * Test members show page
     */
    public function testShowPage(): void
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

        $route_name = 'member';
        $route_arguments = ['id' => (string)$member_one->id];

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can access show page
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($member_one->sfullname, $body);
        $this->assertStringContainsString($member_one->getEmail(), $body);
        $this->assertStringContainsString(
            'formaction="' . $this->routeparser->urlFor('impersonate', $route_arguments) . '"',
            $body
        );

        //member that does not exists
        $request = $this->createRequest($route_name, ['id' => '999999']);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'No member #999999');
        $this->expectFlashData(['error_detected' => ['No member #999999.']]);

        $this->login->logout();

        //member can show his own information
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());
        $request = $this->createRequest($route_name, $route_arguments);

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($member_one->sfullname, $body);
        $this->assertStringContainsString($member_one->getEmail(), $body);

        $this->login->logout();

        //another member cannot show information
        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('me')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([
            'error_detected' => ['You do not have permission for requested URL.']
        ]);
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

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //groups manager can access show page of their members only
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('me')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

        $this->assertTrue($g1->setMembers([$member_one, $member_two]));
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($member_one->sfullname, $body);
        $this->assertStringContainsString($member_one->getEmail(), $body);
    }

    /**
     * Test roles on member card, displayed to those who manage roles only
     */
    public function testShowPageRoles(): void
    {
        $member_one = $this->getMemberOne();
        $role = $this->container->make(\Galette\Access\Role::class);
        $role->setName('Treasurer');
        $this->assertTrue($role->save());
        $roles = $this->container->get(\Galette\Access\Roles::class);
        $this->assertTrue($roles->give(self::notNull($member_one->id), $role->getId()));

        $route_name = 'member';
        $route_arguments = ['id' => (string)$member_one->id];

        $this->logSuperAdmin();
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Roles:', $body);
        $this->assertStringContainsString(
            $this->routeparser->urlFor('editRole', ['id' => (string)$role->getId()]),
            $body
        );
        $this->assertStringContainsString('Treasurer', $body);
        $this->login->logout();

        //member does not see roles on their own card
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('Roles:', $body);
        $this->assertStringNotContainsString(
            $this->routeparser->urlFor('editRole', ['id' => (string)$role->getId()]),
            $body
        );
    }

    /**
     * Test attaching a member to parents and detaching it from the member edition form
     */
    public function testEditParents(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->logSuperAdmin();
        $child = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'login_adh'     => 'child.johny.doe',
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $cid = self::notNull($child->id);
        $cdata = ['id_adh' => $cid, 'nom_adh' => 'Doe', 'prenom_adh' => 'Johny', 'login_adh' => 'child.johny.doe'];
        $edit_args = ['id' => (string)$cid];
        $stored = fn(): array => $this->container->make(\Galette\Entity\Adherent::class, ['args' => $cid])->getParentIds();
        $row = fn(\Galette\Entity\Adherent $parent): string => sprintf(
            '<input type="hidden" name="parents[]" value="%1$s" form="form"/>',
            $parent->id
        );
        $link = fn(\Galette\Entity\Adherent $parent): string => sprintf(
            '<a href="%1$s">%2$s</a>',
            $this->routeparser->urlFor('member', ['id' => (string)$parent->id]),
            $parent->sname
        );

        //managers attach a member to several parents
        $test_response = $this->app->handle($this->createRequest('editMember', $edit_args));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('<div class="family-links" data-kind="parents">', $body);
        $this->assertStringContainsString('<input type="hidden" name="parents_sent" value="1" form="form"/>', $body);
        $this->assertStringNotContainsString($row($member_one), $body);
        $this->assertStringNotContainsString('name="attach"', $body);

        $request = $this->createRequest('doEditMember', $edit_args, 'POST');
        $request = $request->withParsedBody($cdata + ['parents_sent' => '1', 'parents' => [$member_one->id, $member_two->id]]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('member', $edit_args)]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertEqualsCanonicalizing([$member_one->id, $member_two->id], $stored());

        $body = (string)$this->app->handle($this->createRequest('editMember', $edit_args))->getBody();
        $this->assertStringContainsString($row($member_one), $body);
        $this->assertStringContainsString($row($member_two), $body);

        //all of them are told on the member page
        $body = (string)$this->app->handle($this->createRequest('member', $edit_args))->getBody();
        $this->assertStringContainsString($link($member_one), $body);
        $this->assertStringContainsString($link($member_two), $body);
        $this->assertStringNotContainsString('family-manage', $body);
        //as well as the one its email address is taken from
        $email_parent = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $cid])->getEmailParent();
        $this->assertNotNull($email_parent);
        $this->assertStringContainsString('Email of ' . $email_parent->sname, $body);
        $this->assertStringContainsString($email_parent->getEmail(), $body);

        //parents not posted are kept
        $request = $this->createRequest('doEditMember', $edit_args, 'POST');
        $this->app->handle($request->withParsedBody($cdata));
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertEqualsCanonicalizing([$member_one->id, $member_two->id], $stored());

        //a refused parent is displayed again with the ones that are kept, as posted
        $request = $this->createRequest('doEditMember', $edit_args, 'POST');
        $test_response = $this->app->handle(
            $request->withParsedBody($cdata + ['parents_sent' => '1', 'parents' => [$member_two->id, $cid]])
        );
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('editMember', $edit_args)]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['error_detected' => ['A member cannot be its own parent!']]);
        $this->expectLogEntry(\Analog\Analog::ERROR, 'A member cannot be its own parent!');
        $this->assertEqualsCanonicalizing([$member_one->id, $member_two->id], $stored());
        $body = (string)$this->app->handle($this->createRequest('editMember', $edit_args))->getBody();
        $this->assertStringContainsString($row($member_two), $body);
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="parents[]" value="%1$s" form="form" disabled="disabled"/>', $member_one->id),
            $body
        );

        //parents see their child, but not who else it is attached to in a way they could change
        $this->login->logout();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $test_response = $this->app->handle($this->createRequest('editMember', $edit_args));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('data-kind="parents"', $body);
        $this->assertStringNotContainsString('name="parents[]"', $body);
        $this->assertStringContainsString($link($member_one), $body);
        $this->assertStringNotContainsString($link($member_two), $body);
        $this->assertStringContainsString($member_two->sname, $body);
        $this->assertStringNotContainsString('family-manage', $body);

        //and cannot detach it
        $request = $this->createRequest('doEditMember', $edit_args, 'POST');
        $this->app->handle($request->withParsedBody($cdata + ['parents_sent' => '1']));
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertEqualsCanonicalizing([$member_one->id, $member_two->id], $stored());

        //their own form tells who is attached to them
        $body = (string)$this->app->handle($this->createRequest('editMember', ['id' => (string)$member_one->id]))->getBody();
        $this->assertStringContainsString('<div class="item" id="member_children">', $body);
        $this->assertStringContainsString($link($child), $body);
        $this->assertStringNotContainsString('data-kind="parents"', $body);
        $this->assertStringNotContainsString('name="children[]"', $body);
        $this->login->logout();

        //managers detach from one parent, then from all
        $this->logSuperAdmin();
        $request = $this->createRequest('doEditMember', $edit_args, 'POST');
        $this->app->handle($request->withParsedBody($cdata + ['parents_sent' => '1', 'parents' => [$member_two->id]]));
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame([$member_two->id], $stored());

        $request = $this->createRequest('doEditMember', $edit_args, 'POST');
        $this->app->handle($request->withParsedBody($cdata + ['parents_sent' => '1']));
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame([], $stored());

        //a member other members are attached to cannot be attached: parents are not proposed
        $body = (string)$this->app->handle($this->createRequest('editMember', ['id' => (string)$member_two->id]))->getBody();
        $this->assertStringContainsString('<div class="family-links" data-kind="parents">', $body);
        $this->assertStringContainsString('<div class="family-links" data-kind="children">', $body);
        $request = $this->createRequest('doEditMember', $edit_args, 'POST');
        $this->app->handle($request->withParsedBody($cdata + ['parents_sent' => '1', 'parents' => [$member_two->id]]));
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $body = (string)$this->app->handle($this->createRequest('editMember', ['id' => (string)$member_two->id]))->getBody();
        $this->assertStringContainsString('<div class="family-links displaynone" data-kind="parents">', $body);
        $this->assertStringContainsString('<div class="family-links" data-kind="children">', $body);
        $this->assertStringContainsString(sprintf('<input type="hidden" name="children[]" value="%1$s" form="form"/>', $cid), $body);

        //and the other way round
        $body = (string)$this->app->handle($this->createRequest('editMember', $edit_args))->getBody();
        $this->assertStringContainsString('<div class="family-links" data-kind="parents">', $body);
        $this->assertStringContainsString('<div class="family-links displaynone" data-kind="children">', $body);
    }

    /**
     * Test choosing what each parent can do from the member edition form: change the member, or only see it
     */
    public function testEditParentsRights(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->logSuperAdmin();
        $child = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'login_adh'     => 'child.johny.doe',
            'parents'       => [$member_one->id, $member_two->id],
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $cid = self::notNull($child->id);
        $one = self::notNull($member_one->id);
        $two = self::notNull($member_two->id);
        $cdata = ['id_adh' => $cid, 'nom_adh' => 'Doe', 'prenom_adh' => 'Johny', 'login_adh' => 'child.johny.doe'];
        $edit_args = ['id' => (string)$cid];
        $edit_url = $this->routeparser->urlFor('editMember', $edit_args);
        $load = fn(): \Galette\Entity\Adherent => $this->container->make(\Galette\Entity\Adherent::class, ['args' => $cid]);
        //the list of a parent: what is stored, and what is selected
        $right = fn(int $parent, bool $stored, bool $can_edit): string => sprintf(
            '/<select name="parents_rights\[%1$s\]" id="parents_right_%1$s" form="form" [^>]* data-stored="%2$s">\s*<option value="1"%3$s>[^<]+<\/option>\s*<option value="0"%4$s>/',
            $parent,
            $stored ? '1' : '0',
            $can_edit ? ' selected="selected"' : '',
            $can_edit ? '' : ' selected="selected"'
        );
        $readonly = '<span class="family-readonly">(read only)</span>';
        $store = function (array $values) use ($cdata, $edit_args): \Psr\Http\Message\ResponseInterface {
            $request = $this->createRequest('doEditMember', $edit_args, 'POST');
            return $this->app->handle($request->withParsedBody($values + $cdata));
        };

        //parents can change their child unless told otherwise
        $this->assertSame([$one => true, $two => true], $load()->getParentsRights());
        $body = (string)$this->app->handle($this->createRequest('editMember', $edit_args))->getBody();
        $this->assertStringContainsString('Every parent sees the profile of the member.', $body);
        $this->assertMatchesRegularExpression($right($one, true, true), $body);
        $this->assertMatchesRegularExpression($right($two, true, true), $body);
        $this->assertStringContainsString(
            sprintf(
                '<label for="parents_right_%1$s" class="visually-hidden">What %2$s can do</label>',
                $one,
                $this->container->make(\Galette\Entity\Adherent::class, ['args' => $one])->sname
            ),
            $body
        );
        $this->assertStringNotContainsString($readonly, $body);
        //children have no such right
        $this->assertSame(2, substr_count($body, 'name="parents_rights['));

        //managers choose who can
        $store(['parents_sent' => '1', 'parents' => [$one, $two], 'parents_rights' => [$one => '0', $two => '1']]);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame([$one => false, $two => true], $load()->getParentsRights());
        $body = (string)$this->app->handle($this->createRequest('editMember', $edit_args))->getBody();
        $this->assertMatchesRegularExpression($right($one, false, false), $body);
        $this->assertMatchesRegularExpression($right($two, true, true), $body);
        $this->assertSame(1, substr_count($body, $readonly));
        $body = (string)$this->app->handle($this->createRequest('member', $edit_args))->getBody();
        $this->assertSame(1, substr_count($body, $readonly));

        //rights that are not posted are left as they are
        $store(['parents_sent' => '1', 'parents' => [$one, $two]]);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame([$one => false, $two => true], $load()->getParentsRights());

        //a submission that is refused is displayed again as it was posted
        $store(['parents_sent' => '1', 'parents' => [$one, $two, $cid], 'parents_rights' => [$one => '1', $two => '0']]);
        $this->expectFlashData(['error_detected' => ['A member cannot be its own parent!']]);
        $this->expectLogEntry(\Analog\Analog::ERROR, 'A member cannot be its own parent!');
        $this->assertSame([$one => false, $two => true], $load()->getParentsRights());
        $body = (string)$this->app->handle($this->createRequest('editMember', $edit_args))->getBody();
        $this->assertMatchesRegularExpression($right($one, false, true), $body);
        $this->assertMatchesRegularExpression($right($two, true, false), $body);
        $this->login->logout();

        //the parent who can only see the member is told so, and cannot change it
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $test_response = $this->app->handle($this->createRequest('member', $edit_args));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertSame(1, substr_count($body, $readonly));
        $this->assertStringNotContainsString($edit_url, $body);
        $this->expectRedirect(
            $this->app->handle($this->createRequest('editMember', $edit_args)),
            $this->routeparser->urlFor('me'),
            ['error_detected' => ['You do not have permission for requested URL.']]
        );
        $this->assertSame(403, $store(['nom_adh' => 'Changed'])->getStatusCode());
        $this->assertSame('Doe', $load()->name);
        //their own card is not concerned
        $this->expectOK($this->app->handle($this->createRequest('editMember', ['id' => (string)$one])));
        $this->login->logout();

        //the other parent changes the member, but not what parents can do; it is not told what the other one can
        $mdata = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $body = (string)$this->app->handle($this->createRequest('member', $edit_args))->getBody();
        $this->assertStringNotContainsString($readonly, $body);
        $this->assertStringContainsString($edit_url, $body);
        $test_response = $this->app->handle($this->createRequest('editMember', $edit_args));
        $this->expectOK($test_response);
        $this->assertStringNotContainsString('parents_rights', (string)$test_response->getBody());
        $store(['nom_adh' => 'Changed', 'parents_rights' => [$one => '1']]);
        //member two speaks catalan
        $this->expectFlashData(['success_detected' => ["S'ha modificat el compte del membre."]]);
        $this->assertSame('Changed', $load()->name);
        $this->assertSame([$one => false, $two => true], $load()->getParentsRights());
    }

    /**
     * Test attaching children to a member and detaching them from the member edition form
     */
    public function testEditChildren(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->logSuperAdmin();
        $first = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'login_adh'     => 'child.johny.doe',
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $second = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Jenny',
            'login_adh'     => 'child.jenny.doe',
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $pid = self::notNull($member_one->id);
        $pdata = ['id_adh' => $pid, 'nom_adh' => $member_one->name, 'prenom_adh' => $member_one->surname, 'login_adh' => $member_one->login];
        $edit_args = ['id' => (string)$pid];
        $load = fn(int $id): \Galette\Entity\Adherent => $this->container->make(\Galette\Entity\Adherent::class, ['args' => $id]);
        $children = fn(): array => $load($pid)->getChildrenIds();
        $post = function (array $values) use ($edit_args, $pdata): void {
            $request = $this->createRequest('doEditMember', $edit_args, 'POST');
            $this->app->handle($request->withParsedBody($pdata + $values));
        };
        $row = fn(\Galette\Entity\Adherent $child): string => sprintf(
            '<input type="hidden" name="children[]" value="%1$s" form="form"/>',
            $child->id
        );

        //managers attach children from the form of their parent
        $body = (string)$this->app->handle($this->createRequest('editMember', $edit_args))->getBody();
        $this->assertStringContainsString('<input type="hidden" name="children_sent" value="1" form="form"/>', $body);
        $this->assertStringNotContainsString($row($first), $body);

        $post(['children_sent' => '1', 'children' => [$first->id, $second->id]]);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame([$first->id, $second->id], $children());
        $this->assertSame([$pid], $load(self::notNull($first->id))->getParentIds());

        $body = (string)$this->app->handle($this->createRequest('editMember', $edit_args))->getBody();
        $this->assertStringContainsString($row($first), $body);
        $this->assertStringContainsString($row($second), $body);

        //children not posted are kept
        $post([]);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame([$first->id, $second->id], $children());

        //they may have another parent, attached from its own form
        $request = $this->createRequest('doEditMember', ['id' => (string)$member_two->id], 'POST');
        $this->app->handle($request->withParsedBody([
            'id_adh'        => $member_two->id,
            'nom_adh'       => $member_two->name,
            'prenom_adh'    => $member_two->surname,
            'login_adh'     => $member_two->login,
            'children_sent' => '1',
            'children'      => [$first->id]
        ]));
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame([$pid, $member_two->id], $load(self::notNull($first->id))->getParentIds());

        //a refused child is displayed again with the ones that are kept, as posted
        $post(['children_sent' => '1', 'children' => [$second->id, $member_two->id, $pid]]);
        $this->expectFlashData(['error_detected' => [
            'A member other members are attached to cannot be attached to another one!',
            'A member cannot be its own parent!'
        ]]);
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'A member other members are attached to cannot be attached to another one!'
        );
        $this->assertSame([$first->id, $second->id], $children());
        $body = (string)$this->app->handle($this->createRequest('editMember', $edit_args))->getBody();
        $this->assertStringContainsString($row($second), $body);
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="children[]" value="%1$s" form="form" disabled="disabled"/>', $first->id),
            $body
        );

        //a member attached to parents has no children
        $request = $this->createRequest('doEditMember', ['id' => (string)$second->id], 'POST');
        $this->app->handle($request->withParsedBody([
            'id_adh'        => $second->id,
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Jenny',
            'login_adh'     => 'child.jenny.doe',
            'children_sent' => '1',
            'children'      => [$first->id]
        ]));
        $this->expectFlashData(['error_detected' => [
            'A member cannot be attached to a member who is attached to another one!'
        ]]);
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'A member cannot be attached to a member who is attached to another one!'
        );
        $this->assertSame([], $load(self::notNull($second->id))->getChildrenIds());

        //parents cannot change their children list
        $this->login->logout();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $body = (string)$this->app->handle($this->createRequest('editMember', $edit_args))->getBody();
        $this->assertStringNotContainsString('name="children_sent"', $body);
        $post(['children_sent' => '1']);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame([$first->id, $second->id], $children());
        $this->login->logout();

        //managers detach one child, then all; children are kept, with their other parents
        $this->logSuperAdmin();
        $post(['children_sent' => '1', 'children' => [$second->id]]);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame([$second->id], $children());
        $this->assertSame([$member_two->id], $load(self::notNull($first->id))->getParentIds());

        //once it has no children left, a member can be attached to a parent, all at once
        $post(['children_sent' => '1', 'parents_sent' => '1', 'parents' => [$member_two->id]]);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame([], $children());
        $this->assertSame([], $load(self::notNull($second->id))->getParentIds());
        $this->assertSame([$member_two->id], $load($pid)->getParentIds());
    }

    /**
     * Test giving and taking back roles from the member edition form
     */
    public function testEditRoles(): void
    {
        $member_one = $this->getMemberOne();
        $roles = $this->container->get(\Galette\Access\Roles::class);
        $role = $this->container->make(\Galette\Access\Role::class);
        $role->setName('Treasurer');
        $this->assertTrue($role->save());
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Treasury');
        $this->assertTrue($group->store());

        $mdata = $this->dataAdherentOne();
        $mdata['id_adh'] = $member_one->id;
        $edit_args = ['id' => (string)$member_one->id];
        $given = (fn(): array => array_values(array_map(
            fn(array $assignment): ?int => $assignment['id_group'],
            $roles->getMembersOf($role->getId())
        )));

        //member cannot see nor change their roles
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $test_response = $this->app->handle($this->createRequest('editMember', $edit_args));
        $this->assertStringNotContainsString('id="roles_field"', (string)$test_response->getBody());
        $request = $this->createRequest('doEditMember', $edit_args, 'POST');
        $request = $request->withParsedBody($mdata + ['roles_sent' => '1', 'roles_adh' => [$role->getId() . '|']]);
        $this->app->handle($request);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $given_roles = $given();
        $this->assertSame([], $given_roles);
        $this->login->logout();

        $this->logSuperAdmin();
        $test_response = $this->app->handle($this->createRequest('editMember', $edit_args));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="roles_field"', $body);
        $this->assertStringContainsString('<option value="' . $role->getId() . '">Treasurer</option>', $body);
        //system roles are listed, but cannot be given
        $this->assertStringNotContainsString('>Group manager</option>', $body);
        //computed roles tell where they come from
        $this->assertStringContainsString('Every logged in member', $body);

        //give for all groups and for a group; system, unknown roles and groups are ignored
        $request = $this->createRequest('doEditMember', $edit_args, 'POST');
        $request = $request->withParsedBody($mdata + [
            'roles_sent' => '1',
            'roles_adh' => [
                $role->getId() . '|',
                $role->getId() . '|' . $group->getId(),
                '3|',
                '999|',
                $role->getId() . '|999'
            ]
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('member', $edit_args)]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $given_roles = $given();
        sort($given_roles);
        $this->assertSame([null, $group->getId()], $given_roles);
        $this->assertCount(0, $roles->getMembersOf(3));

        //roles not posted are kept
        $request = $this->createRequest('doEditMember', $edit_args, 'POST');
        $request = $request->withParsedBody($mdata);
        $this->app->handle($request);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertCount(2, $given());

        //take back
        $request = $this->createRequest('doEditMember', $edit_args, 'POST');
        $request = $request->withParsedBody($mdata + [
            'roles_sent' => '1',
            'roles_adh' => [$role->getId() . '|' . $group->getId()]
        ]);
        $this->app->handle($request);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame([$group->getId()], $given());

        $request = $this->createRequest('doEditMember', $edit_args, 'POST');
        $request = $request->withParsedBody($mdata + ['roles_sent' => '1']);
        $this->app->handle($request);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame([], $given());

        $this->assertTrue($role->delete());
    }

    /**
     * Test managed groups changed from the member edition form follow the groups
     * member:manage is granted on
     */
    public function testEditManagedGroupsScope(): void
    {
        $member_two = $this->getMemberTwo();
        $group = $this->logGroupManager();
        $member_one_id = (int)$this->login->id;
        $this->login->logOut();

        $this->logSuperAdmin();
        $other = $this->container->make(\Galette\Entity\Group::class);
        $other->setName('Also managed by member one');
        $this->assertTrue($other->store());
        $this->assertTrue($other->setManagers([$this->container->make(\Galette\Entity\Adherent::class, ['args' => $member_one_id])]));
        $this->assertTrue($group->setMembers([$member_two]));
        $not_managed = $this->container->make(\Galette\Entity\Group::class);
        $not_managed->setName('Not managed by member one');
        $this->assertTrue($not_managed->store());
        $this->assertTrue($not_managed->setMembers([$member_two]));
        //member two is not part of this one
        $unlinked = $this->container->make(\Galette\Entity\Group::class);
        $unlinked->setName('Unlinked, not managed by member one');
        $this->assertTrue($unlinked->store());
        $this->login->logOut();

        //member:manage is given on the first group, and on groups member one does not manage
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:edit');
        $insert = $this->zdb->insert(\Galette\Access\Roles::TABLE);
        $insert->values(['name' => 'Group keeper']);
        $this->zdb->execute($insert);
        $role_id = (int)$this->zdb->getLastGeneratedValue($this->container->make(\Galette\Access\Role::class));
        $insert = $this->zdb->insert(\Galette\Access\Roles::PERMISSIONS_TABLE);
        $insert->values([\Galette\Access\Roles::PK => $role_id, 'permission' => 'member:manage']);
        $this->zdb->execute($insert);
        $roles = $this->container->get(\Galette\Access\Roles::class);
        $this->assertTrue($roles->give($member_one_id, $role_id, (int)$group->getId()));
        $this->assertTrue($roles->give($member_one_id, $role_id, (int)$not_managed->getId()));
        $this->assertTrue($roles->give($member_one_id, $role_id, (int)$unlinked->getId()));
        $this->container->get(\Galette\Access\RoleResolver::class)->reset();

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        $edit_args = ['id' => (string)$member_two->id];
        $managed = function () use ($member_two): array {
            $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => (int)$member_two->id]);
            $ids = array_map(
                fn(\Galette\Entity\Group $managed): int => (int)$managed->getId(),
                array_values($member->getManagedGroups())
            );
            sort($ids);
            return $ids;
        };
        $post = $this->dataAdherentTwo() + [
            'id_adh' => $member_two->id,
            'groups_adh' => [$group->getId() . '|' . $group->getName()]
        ];
        $edit = function (array $groups) use ($edit_args, $post): void {
            $request = $this->createRequest('doEditMember', $edit_args, 'POST')
                ->withParsedBody($post + ['groups_managed_adh' => $groups]);
            $test_response = $this->app->handle($request);
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('member', $edit_args)]],
                $test_response->getHeaders()
            );
            $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        };

        //a group member two is not linked to can be added as manager only
        $test_response = $this->app->handle($this->createRequest('editMember', $edit_args));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="group_row_' . $unlinked->getId() . '"', $body);
        $this->assertStringContainsString('<option value="' . $unlinked->getId() . '">', $body);
        $this->assertMatchesRegularExpression(
            '/id="group_manager_' . $unlinked->getId() . '"(?:(?!\/>).)*data-editable="1"/s',
            $body
        );
        $this->assertDoesNotMatchRegularExpression(
            '/id="group_member_' . $unlinked->getId() . '"(?:(?!\/>).)*data-editable="1"/s',
            $body
        );

        //member two cannot be made manager of the other group, but can of the not managed one
        $edit([
            $group->getId() . '|' . $group->getName(),
            $other->getId() . '|' . $other->getName(),
            $not_managed->getId() . '|' . $not_managed->getName(),
            $unlinked->getId() . '|' . $unlinked->getName()
        ]);
        $this->assertSame(
            [(int)$group->getId(), (int)$not_managed->getId(), (int)$unlinked->getId()],
            $managed()
        );

        //and stays manager of the other group when it already is
        $this->login->logOut();
        $this->logSuperAdmin();
        $this->assertTrue($other->setManagers([
            $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member_one_id]),
            $member_two
        ]));
        $this->login->logOut();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        //manager checkbox is only enabled on groups member:manage is granted on,
        //including a group member two already manages
        $test_response = $this->app->handle($this->createRequest('editMember', $edit_args));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertMatchesRegularExpression(
            '/id="group_manager_' . $group->getId() . '"(?:(?!\/>).)*data-editable="1"/s',
            $body
        );
        $this->assertMatchesRegularExpression(
            '/id="group_manager_' . $other->getId() . '"(?:(?!\/>).)*disabled="disabled"/s',
            $body
        );
        $this->assertMatchesRegularExpression(
            '/id="group_manager_' . $not_managed->getId() . '"(?:(?!\/>).)*data-editable="1"/s',
            $body
        );

        $edit([]);
        $this->assertSame([(int)$other->getId()], $managed());

        $this->login->logOut();
    }

    /**
     * Test batch actions are offered from any permission that provides one
     */
    public function testListBatchActionsFromPermissions(): void
    {
        $member_two = $this->getMemberTwo();
        $group = $this->logGroupManager();
        $this->assertTrue($group->setMembers([$member_two]));
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, ['member:export', 'member:print', 'mailing:send']);
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:mass-edit');

        $test_response = $this->app->handle($this->createRequest('members'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('data-value="masschange"', $body);
        $this->assertStringNotContainsString('data-value="csv__directdownload"', $body);

        //no action, no selection
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:mass-edit');
        $test_response = $this->app->handle($this->createRequest('members'));
        $this->expectOK($test_response);
        $this->assertStringNotContainsString('batch-select-action', (string)$test_response->getBody());

        $this->login->logOut();
    }

    /**
     * Test members lists and mass changes follow permissions, not access levels
     */
    public function testListRoutesFromPermissions(): void
    {
        $this->getMemberTwo();
        $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());

        $routes = [
            'member:read' => ['members', 'advanced-search'],
            'member:create' => ['addMember'],
            'member:mass-edit' => ['masschangeMembers']
        ];
        try {
            //a simple member has none of them
            foreach ($routes as $names) {
                foreach ($names as $name) {
                    $this->expectAuthMiddlewareRefused($this->app->handle($this->createRequest($name)));
                }
            }

            //given from a role
            $this->grantToRole(\Galette\Access\Roles::MEMBER, array_keys($routes));
            foreach ($routes as $names) {
                foreach ($names as $name) {
                    $this->expectOK($this->app->handle($this->createRequest($name)));
                }
            }
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, array_keys($routes));
            $this->login->logOut();
        }
    }

    /**
     * Test show page of an attached member, with parent field visible
     */
    public function testShowPageWithVisibleParent(): void
    {
        $member_one = $this->getMemberOne();
        $child = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parents'       => [$member_one->id],
            'login_adh'     => 'child.johny.doe',
            'fingerprint'   => 'FAKER' . $this->seed
        ]);

        $fields_config = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $update = $this->zdb->update(\Galette\Entity\FieldsConfig::TABLE);
        $update->set(['visible' => \Galette\Entity\FieldsConfig::ADMIN])
            ->where(['field_id' => 'parent_id']);
        $this->zdb->execute($update);
        $fields_config->load();

        try {
            $this->logSuperAdmin();
            $request = $this->createRequest('member', ['id' => (string)$child->id]);
            $test_response = $this->app->handle($request);
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString($child->sfullname, $body);
            $this->assertStringContainsString(
                'href="' . $this->routeparser->urlFor('member', ['id' => (string)$member_one->id]) . '"',
                $body
            );
            $this->assertStringNotContainsString('{continue}', $body);
        } finally {
            $update = $this->zdb->update(\Galette\Entity\FieldsConfig::TABLE);
            $update->set(['visible' => \Galette\Entity\FieldsConfig::NOBODY])
                ->where(['field_id' => 'parent_id']);
            $this->zdb->execute($update);
            $fields_config->load();
            $this->login->logout();
        }
    }

    /**
     * Test values of fields group managers cannot see are not displayed to them
     */
    public function testHiddenValuesForGroupManagers(): void
    {
        $group = $this->logGroupManager();
        $this->login->logOut();
        $this->logSuperAdmin();
        $member = $this->createMember([
            'nom_adh' => 'Shown',
            'prenom_adh' => 'Name',
            'pseudo_adh' => 'hiddennick',
            'societe_adh' => 'Hidden company',
            'is_company' => true,
            'email_adh' => 'hidden.email@galette.eu',
            'tel_adh' => '0102030405',
            'gsm_adh' => '0607080910',
            'login_adh' => 'hidden.values',
            'fingerprint' => 'FAKER' . $this->seed
        ]);
        $this->assertTrue($group->setMembers([$member, $this->getMemberOne()]));
        $this->login->logOut();

        $own = $this->dataAdherentOne();
        $id = ['id' => (string)$member->id];
        $own_id = ['id' => (string)$this->getMemberOne()->id];
        $values = [
            'societe_adh' => 'Hidden company',
            'email_adh' => 'hidden.email@galette.eu',
            'tel_adh' => '0102030405',
            'gsm_adh' => '0607080910'
        ];
        $card = ['email_adh', 'tel_adh', 'gsm_adh'];
        $get = function (string $route, array $args = []): string {
            $test_response = $this->app->handle($this->createRequest($route, $args));
            $this->assertSame(200, $test_response->getStatusCode());
            return (string)$test_response->getBody();
        };
        $check = function (array $hidden) use ($get, $values, $card, $id): void {
            $pages = [
                'members' => [$get('members'), ['societe_adh', 'email_adh']],
                'member' => [$get('member', $id), $card],
                'memberVCard' => [$get('memberVCard', $id), $card]
            ];
            foreach ($pages as $page => [$body, $fields]) {
                $this->assertStringContainsStringIgnoringCase('Shown', $body);
                foreach ($fields as $field) {
                    $this->assertSame(
                        !in_array($field, $hidden, strict: true),
                        str_contains($body, $values[$field]),
                        $field . ' in ' . $page
                    );
                }
            }
            $qrcodes = $this->container->make(\Galette\Entity\Adherent::class, ['args' => (int)$id['id']])->getQrCodes();
            $this->assertSame(!in_array('email_adh', $hidden, strict: true), isset($qrcodes['email']));
            $this->assertSame(!in_array('tel_adh', $hidden, strict: true), isset($qrcodes['phone']));
            $this->assertSame(!in_array('gsm_adh', $hidden, strict: true), isset($qrcodes['gsm']));
        };

        //everything is displayed with default configuration
        $this->assertTrue($this->login->login($own['login_adh'], $own['mdp_adh']));
        $check([]);
        $this->assertStringContainsString('hiddennick', $get('memberVCard', $id));

        foreach (array_keys($values) as $hidden) {
            $this->setFieldsVisibleFor([$hidden => \Galette\Entity\FieldsConfig::STAFF]);
            $check([$hidden]);
            $this->setFieldsVisibleFor([$hidden => \Galette\Entity\FieldsConfig::MANAGER]);
            $check([]);
        }

        $this->setFieldsVisibleFor(array_fill_keys(
            array_merge(array_keys($values), ['pseudo_adh']),
            \Galette\Entity\FieldsConfig::STAFF
        ));
        $check(array_keys($values));
        $this->assertStringNotContainsString('hiddennick', $get('memberVCard', $id));

        //member form shows the same card
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:edit');
        $body = $get('editMember', $id);
        foreach ($card as $field) {
            $this->assertStringNotContainsString($values[$field], $body);
        }

        //nothing changes on their own card
        $this->assertStringContainsString($own['email_adh'], $get('member', $own_id));
        $this->assertStringContainsString($own['email_adh'], $get('memberVCard', $own_id));
        $this->login->logOut();

        //nor for administrators
        $this->logSuperAdmin();
        $check([]);
        $this->login->logOut();
    }

    /**
     * Test icons, nicknames and vCard respect fields visibility, for group managers and staff members
     */
    public function testHiddenIconsAndNicknames(): void
    {
        $group = $this->logGroupManager();
        $this->login->logOut();
        $this->logSuperAdmin();
        $data = [
            'prenom_adh' => 'Name',
            'pseudo_adh' => 'hiddennick',
            'sexe_adh' => \Galette\Entity\Adherent::WOMAN,
            'email_adh' => 'hidden.email@galette.eu',
            'tel_adh' => '0102030405',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $woman = $this->createMember(['nom_adh' => 'Shown', 'login_adh' => 'hidden.woman'] + $data);
        $company = $this->createMember([
            'nom_adh' => 'Shownco',
            'login_adh' => 'hidden.company',
            'email_adh' => 'hidden.company@galette.eu',
            'societe_adh' => 'Hidden company',
            'is_company' => true
        ] + $data);
        $this->assertTrue($group->setMembers([$woman, $company]));
        $this->login->logOut();

        $get = function (string $route, array $args = []): string {
            $test_response = $this->app->handle($this->createRequest($route, $args));
            $this->assertSame(200, $test_response->getStatusCode());
            return (string)$test_response->getBody();
        };
        $row = function (string $body, string $marker): string {
            $rows = array_filter(explode('<tr', $body), fn(string $row): bool => str_contains($row, $marker));
            $this->assertCount(1, $rows);
            return (string)reset($rows);
        };
        $check = function (bool $shown) use ($get, $row, $group, $woman, $company): void {
            $list = $get('members');
            $persons = $get('editGroup', ['id' => (string)$group->getId()]);
            $dropdown = $this->container->make(\Galette\Repository\Members::class)->getDropdownMembers();
            foreach ([[$woman, 'venus', 'female'], [$company, 'building', 'building']] as [$member, $icon, $group_icon]) {
                $id = ['id' => (string)$member->id];
                $person = $row($persons, 'id="person_row_' . $member->id . '"');
                $vcard = $get('memberVCard', $id);
                $this->assertSame($shown, str_contains($row($list, 'id="member_checkbox_' . $member->id . '"'), $icon));
                $this->assertSame($shown, str_contains($get('member', $id), 'ui ' . $icon));
                $this->assertSame($shown, str_contains($person, $group_icon));
                $this->assertSame($shown, str_contains($person, 'hiddennick'));
                $this->assertSame($shown, str_contains($dropdown[self::notNull($member->id)], 'hiddennick'));
                $this->assertSame($shown, str_contains($vcard, 'LANG'));
                $this->assertSame($shown, str_contains($vcard, '0102030405'));
                $this->assertStringContainsStringIgnoringCase('Shown', $dropdown[self::notNull($member->id)]);
            }
            $this->assertSame($shown, str_contains($get('member', ['id' => (string)$woman->id]), 'hidden.email@galette.eu'));
        };
        $fields = ['pseudo_adh', 'sexe_adh', 'societe_adh', 'pref_lang', 'email_adh', 'tel_adh'];

        $own = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($own['login_adh'], $own['mdp_adh']));
        $check(true);
        $this->setFieldsVisibleFor(array_fill_keys($fields, \Galette\Entity\FieldsConfig::STAFF));
        $check(false);
        $this->login->logOut();

        //staff members see their fields, not the administrators ones
        $this->getStaffMember($this->getMemberOne());
        $this->assertTrue($this->login->login($own['login_adh'], $own['mdp_adh']));
        $this->assertTrue($this->login->isStaff());
        $check(true);
        $this->setFieldsVisibleFor(array_fill_keys($fields, \Galette\Entity\FieldsConfig::ADMIN));
        $check(false);
        $this->login->logOut();

        $this->logSuperAdmin();
        $check(true);
        $this->login->logOut();
    }

    /**
     * Set visibility of members fields
     *
     * @param array<string,int> $visibilities Visibility per field name
     */
    private function setFieldsVisibleFor(array $visibilities): void
    {
        foreach ($visibilities as $field => $visible) {
            $update = $this->zdb->update(\Galette\Entity\FieldsConfig::TABLE);
            $update->set(['visible' => $visible])->where([
                'table_name' => \Galette\Entity\Adherent::TABLE,
                'field_id' => $field
            ]);
            $this->zdb->execute($update);
        }
        $this->container->get(\Galette\Entity\FieldsConfig::class)->load();
        $this->container->get(\Galette\Entity\ListsConfig::class)->load();
    }

    /**
     * Test "my" page
     */
    public function testShowMePage(): void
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

        $route_name = 'me';

        //login is required to access this page
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin has no "show me" page
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);
        $this->login->logout();

        //member can show his own information
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $request = $this->createRequest($route_name);

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(self::notNull($member_one->login), $body);
        $this->assertStringContainsString($member_one->name, $body);
        $this->assertStringContainsString($member_one->getEmail(), $body);
        $this->assertStringNotContainsString($member_two->getEmail(), $body);

        $this->login->logout();

        //another member can also show its own information
        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(self::notNull($member_two->login), $body);
        $this->assertStringContainsString($member_two->name, $body);
        $this->assertStringContainsString($member_two->getEmail(), $body);
        $this->assertStringNotContainsString($member_one->getEmail(), $body);

        $this->login->logout();
    }

    /**
     * Test add members
     */
    public function testAddMember(): void
    {
        $member_one = $this->getMemberOne();
        $mdata = $this->dataAdherentOne();

        $member_two = $this->getMemberTwo();
        $m2data = $this->dataAdherentTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());

        //add another member
        $m3data = [
            'nom_adh'       => 'Special',
            'prenom_adh'    => 'Member',
            'login_adh'     => 'special.member',
            'adresse_adh'   => 'A street',
            'cp_adh'        => '12345',
            'ville_adh'     => 'A town',
            'fingerprint' => 'FAKER' . $this->seed
        ];

        $route_name = 'doAddMember';

        $count_select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $count_select->where(['nom_adh' => $m3data['nom_adh']]);
        $remove_members = $this->zdb->delete(\Galette\Entity\Adherent::TABLE);
        $remove_members->where(['nom_adh' => $m3data['nom_adh']]);
        $result = $this->zdb->execute($count_select);
        $this->assertCount(0, $result);

        //login is required to access this page
        $request = $this->createRequest($route_name, [], 'POST');
        $request = $request->withParsedBody($m3data);
        $test_response = $this->app->handle($request);

        $result = $this->zdb->execute($count_select);
        $this->assertCount(0, $result);
        $this->expectLogin($test_response);

        //member cannot be added even if self subscription mode is on (not from doAdd route)
        $this->preferences->pref_bool_selfsubscribe = true;
        $this->assertTrue($this->preferences->store());

        $test_response = $this->app->handle($request);

        //Reset
        $this->preferences->pref_bool_selfsubscribe = false;
        $this->assertTrue($this->preferences->store());

        $result = $this->zdb->execute($count_select);
        $this->assertCount(0, $result);
        $this->expectLogin($test_response);

        $result = $this->zdb->execute($count_select);
        $this->assertCount(0, $result); //no member added

        //super-admin can add member
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $headers = $test_response->getHeaders();
        $this->assertCount(1, $headers);
        $this->assertArrayHasKey('Location', $headers);
        $this->assertStringStartsWith(
            $this->routeparser->urlFor('addContribution', ['type' => \Galette\Entity\Contribution::TYPE_FEE]) . '?id_adh=',
            $headers['Location'][0]
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['New member has been successfully added.']]);
        $this->login->logout();

        $result = $this->zdb->execute($count_select);
        $this->assertCount(1, $result); //one member added by super-admin
        $this->assertCount(1, $this->zdb->execute($remove_members));

        //test with simple member: no rights (will cause an exception)
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());

        $test_response = $this->app->handle($request);
        $this->assertSame(403, $test_response->getStatusCode());
        $this->login->logout();

        $result = $this->zdb->execute($count_select);
        $this->assertCount(0, $result); //no new member

        //set member as staff
        $staff_member = $this->getStaffMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $headers = $test_response->getHeaders();
        $this->assertCount(1, $headers);
        $this->assertArrayHasKey('Location', $headers);
        $this->assertStringStartsWith(
            $this->routeparser->urlFor('addContribution', ['type' => \Galette\Entity\Contribution::TYPE_FEE]) . '?id_adh=',
            $headers['Location'][0]
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['New member has been successfully added.']]);

        $this->login->logOut();
        //reset statut
        $this->resetStaffStatus($staff_member, $member_one);

        $result = $this->zdb->execute($count_select);
        $this->assertCount(1, $result); //new member added by staff member
        $this->assertCount(1, $this->zdb->execute($remove_members));

        //set member as admin
        $adm_member = $this->getAdminMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $headers = $test_response->getHeaders();
        $this->assertCount(1, $headers);
        $this->assertArrayHasKey('Location', $headers);
        $this->assertStringStartsWith(
            $this->routeparser->urlFor('addContribution', ['type' => \Galette\Entity\Contribution::TYPE_FEE]) . '?id_adh=',
            $headers['Location'][0]
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['New member has been successfully added.']]);
        $this->login->logOut();

        //reset admin status
        $this->resetAdminStatus($adm_member);

        $result = $this->zdb->execute($count_select);
        $this->assertCount(1, $result); //one member added by admin member
        $this->assertCount(1, $this->zdb->execute($remove_members));

        $this->logSuperAdmin();
        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));
        $this->login->logout();

        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //with default preferences, groups manager cannot add member (access denied)
        $test_response = $this->app->handle($request);
        $this->assertSame(403, $test_response->getStatusCode());

        $result = $this->zdb->execute($count_select);
        $this->assertCount(0, $result); //no member added

        //change preferences so managers can create members - but only attached to a group he owns
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:create');

        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:create');

        $this->assertSame(['Location' => [$this->routeparser->urlFor('addMember')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'You have to select a group you own!');
        $this->expectFlashData(['error_detected' => ['You have to select a group you own!']]);

        //test with group set
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:create');

        $request = $request->withParsedBody($m3data + ['groups_adh' => [$g1->getId() . '|' . $g1->getName()]]);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:create');

        $headers = $test_response->getHeaders();
        $this->assertCount(1, $headers);
        $this->assertArrayHasKey('Location', $headers);
        $this->assertStringStartsWith(
            $this->routeparser->urlFor('addContribution', ['type' => \Galette\Entity\Contribution::TYPE_FEE]) . '?id_adh=',
            $headers['Location'][0]
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['New member has been successfully added.']]);
        $this->login->logOut();

        $result = $this->zdb->execute($count_select);
        $this->assertCount(1, $result); //one member added by group manager
        $this->assertTrue($g1->setMembers([$member_one, $member_two])); //reset members
        $this->assertCount(1, $this->zdb->execute($remove_members));
    }

    /**
     * Test members adding their own children
     */
    public function testMemberAddChild(): void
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

        $route_name = 'doAddMemberChild';

        //login is required to access this page
        $request = $this->createRequest($route_name, [], 'POST');
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin cannot access add child page, since it's not a regular member
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

        //change preferences so members can create child members - route is still not accessible
        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

        $this->login->logout();

        //by default, simple members cannot add child members
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());
        $test_response = $this->app->handle($request);

        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

        //change preferences so members can create child members - route is now accessible
        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $child_data = [
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parents'       => [$member_one->id],
            'login_adh'     => 'child.johny.doe',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $request = $this->createRequest($route_name, [], 'POST');
        $request = $request->withParsedBody($child_data);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $headers = $test_response->getHeaders();
        $this->assertCount(1, $headers);
        $this->assertArrayHasKey('Location', $headers);
        $start_header = $this->routeparser->urlFor('addContribution', ['type' => \Galette\Entity\Contribution::TYPE_FEE]) . '?id_adh=';
        $this->assertStringStartsWith(
            $start_header,
            $headers['Location'][0]
        );
        $new_adh_id = (int)str_replace($start_header, '', $headers['Location'][0]);
        $this->expectNoLogEntry();
        $this->expectFlashData([
            'success_detected' => [
                'New member has been successfully added.'
            ]
        ]);

        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $new_adh_id]);
        $this->assertSame([$member_one->id], $member->getParentIds());

        //groups managers using addMemberChild route must be set as parent, as every other member
        $this->logSuperAdmin();
        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));
        $this->login->logout();

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //by default, groups managers like simple members cannot add child members
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

        //change preferences so managers can create child members
        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $child_data = [
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'login_adh'     => 'another.child.johny.doe',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $request = $this->createRequest($route_name, [], 'POST');
        $request = $request->withParsedBody($child_data);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $headers = $test_response->getHeaders();
        $this->assertCount(1, $headers);
        $this->assertArrayHasKey('Location', $headers);
        $start_header = $this->routeparser->urlFor('addContribution', ['type' => \Galette\Entity\Contribution::TYPE_FEE]) . '?id_adh=';
        $this->assertStringStartsWith(
            $start_header,
            $headers['Location'][0]
        );
        $new_adh_id = (int)str_replace($start_header, '', $headers['Location'][0]);
        $this->expectNoLogEntry();
        $this->expectFlashData([
            'success_detected' => [
                'New member has been successfully added.'
            ]
        ]);

        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $new_adh_id]);
        $this->assertSame([$member_two->id], $member->getParentIds());

        //creating another member goes back to the child form, the only one managers can reach
        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $child_data = [
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Jenny',
            'login_adh'     => 'another.child.jenny.doe',
            'redirect_on_create' => \Galette\Entity\Adherent::AFTER_ADD_NEW,
            'fingerprint' => 'FAKER' . $this->seed
        ];
        //the way to invite another parent is told as long as emails are sent
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_PHPMAIL;
        $this->recordMails();
        $request = $this->createRequest($route_name, [], 'POST');
        $request = $request->withParsedBody($child_data);
        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'member:create-child');

        $this->assertSame(['Location' => [$this->routeparser->urlFor('addMemberChild')]], $test_response->getHeaders());
        $this->expectNoLogEntry();
        $this->expectFlashData([
            'success_detected' => [
                'New member has been successfully added.',
                'You can invite another parent of this child from "My family".'
            ]
        ]);
    }

    /**
     * Forms are public routes: logged-in users send mails from them without any configured URL
     */
    public function testMailsFromForms(): void
    {
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_PHPMAIL;
        $this->preferences->pref_email = 'sender@example.com';
        $this->preferences->pref_bool_mailadh = false;
        $this->assertFalse($this->preferences->hasConfiguredURL());
        $this->recordMails();
        $this->logSuperAdmin();

        \Galette\Core\GaletteMail::trustRequest(trusted: false);
        $data = $this->dataAdherentOne();
        $request = $this->createRequest('doAddMember', [], 'POST')
            ->withParsedBody($data + ['mail_confirm' => '1']);
        $this->app->handle($request);
        $this->flash_data = [];
        $this->assertCount(1, $this->getRecordedMails());

        \Galette\Core\GaletteMail::trustRequest(trusted: false);
        $this->assertTrue($this->adh->loadFromLoginOrMail($data['email_adh']));
        $request = $this->createRequest('doEditMember', ['id' => (string)$this->adh->id], 'POST')
            ->withParsedBody($data + ['id_adh' => $this->adh->id, 'mail_confirm' => '1']);
        $this->app->handle($request);
        $this->flash_data = [];
        $mails = $this->getRecordedMails();
        $this->assertCount(2, $mails);
        $this->assertSame([$data['email_adh']], $mails[1]['recipients']);
    }

    /**
     * Test members self subscription
     */
    public function testMemberSelfSubscription(): void
    {
        $member_data = $this->dataAdherentOne();
        $route_name = 'storeselfmembers';

        $count_select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $result = $this->zdb->execute($count_select);
        $this->assertCount(0, $result);

        //preference is required to access this page
        $this->preferences->pref_bool_selfsubscribe = false;
        $this->assertTrue($this->preferences->store());

        $request = $this->createRequest($route_name, [], 'POST');
        $request = $request->withParsedBody($member_data);
        $test_response = $this->app->handle($request);

        $result = $this->zdb->execute($count_select);
        $this->assertCount(0, $result);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('slash')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        //member can be added when self subscription mode is on
        $this->preferences->pref_bool_selfsubscribe = true;
        $this->assertTrue($this->preferences->store());

        //setup captcha
        $gaptcha = new \Galette\Core\Gaptcha(new \Galette\Core\I18n());
        $rgaptcha = new \ReflectionClass($gaptcha);
        $current = $rgaptcha->getProperty('gaptcha');
        $current->setValue($gaptcha, 8);
        $this->assertTrue($gaptcha->check(8));
        $this->session->gaptcha = $gaptcha;

        $self_member_data = $this->dataAdherentOne();
        unset($self_member_data['mdp_adh'], $self_member_data['mdp_adh2']);
        $self_member_data['gaptcha'] = 8;
        $request = $this->createRequest($route_name, [], 'POST');
        $request = $request->withParsedBody($self_member_data);
        $test_response = $this->app->handle($request);

        //Reset
        $this->preferences->pref_bool_selfsubscribe = false;
        $this->assertTrue($this->preferences->store());

        $result = $this->zdb->execute($count_select);
        $this->assertCount(1, $result);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('login')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Your account has been created!']]);
    }

    /**
     * Without a valid captcha, only the captcha error is displayed
     */
    public function testSelfSubscriptionInvalidCaptcha(): void
    {
        $existing = $this->getMemberTwo();
        $this->login->logout();

        $this->preferences->pref_bool_selfsubscribe = true;
        $this->assertTrue($this->preferences->store());

        $data = $this->dataAdherentOne();
        unset($data['mdp_adh'], $data['mdp_adh2']);
        $data['login_adh'] = $existing->login;
        $data['email_adh'] = $existing->email;

        $newCaptcha = function (): void {
            $gaptcha = new \Galette\Core\Gaptcha(new \Galette\Core\I18n());
            (new \ReflectionClass($gaptcha))->getProperty('gaptcha')->setValue($gaptcha, 8);
            $this->session->gaptcha = $gaptcha;
        };
        $subscribe = function (array $data): void {
            $request = $this->createRequest('storeselfmembers', [], 'POST')->withParsedBody($data);
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => [$this->routeparser->urlFor('subscribe')]], $test_response->getHeaders());
            $this->assertSame(301, $test_response->getStatusCode());
            //details are for logs only
            $this->expectLogEntry(\Analog\Analog::ERROR, 'This username is already in use');
        };

        //wrong answer
        $newCaptcha();
        $subscribe(['gaptcha' => 9] + $data);
        $this->expectFlashData(['error_detected' => ['Invalid captcha']]);
        //values are kept to fill the form again
        $this->assertSame($data['nom_adh'], $this->session->form_values_member_subscribe['nom_adh']);

        //no answer
        $newCaptcha();
        $subscribe($data);
        $this->expectFlashData(['error_detected' => ['Invalid captcha']]);

        //right answer: the form is checked
        $newCaptcha();
        $subscribe(['gaptcha' => 8] + $data);
        $this->expectFlashData([
            'error_detected' => [
                '- This E-Mail address is already used by another member!',
                '- This username is already in use, please choose another one!'
            ]
        ]);

        //the same answer cannot be used again
        $subscribe(['gaptcha' => 8] + $data);
        $this->expectFlashData(['error_detected' => ['Invalid captcha']]);

        $this->preferences->pref_bool_selfsubscribe = false;
        $this->assertTrue($this->preferences->store());
    }

    /**
     * A self subscribed member cannot choose a parent
     */
    public function testSelfSubscriptionIgnoresParent(): void
    {
        $parent = $this->getMemberTwo();
        $this->login->logout();

        $this->preferences->pref_bool_selfsubscribe = true;
        $this->assertTrue($this->preferences->store());

        //setup captcha
        $gaptcha = new \Galette\Core\Gaptcha(new \Galette\Core\I18n());
        $rgaptcha = new \ReflectionClass($gaptcha);
        $current = $rgaptcha->getProperty('gaptcha');
        $current->setValue($gaptcha, 8);
        $this->session->gaptcha = $gaptcha;

        $self_member_data = $this->dataAdherentOne();
        unset($self_member_data['mdp_adh'], $self_member_data['mdp_adh2']);
        $self_member_data['gaptcha'] = 8;
        $self_member_data['parents_sent'] = 1;
        $self_member_data['parents'] = [$parent->id];
        $request = $this->createRequest('storeselfmembers', [], 'POST');
        $request = $request->withParsedBody($self_member_data);
        $test_response = $this->app->handle($request);

        //Reset
        $this->preferences->pref_bool_selfsubscribe = false;
        $this->assertTrue($this->preferences->store());

        $this->assertSame(['Location' => [$this->routeparser->urlFor('login')]], $test_response->getHeaders());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Your account has been created!']]);

        $rs = $this->adhOneExists();
        $this->assertNotFalse($rs);
        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => (int)self::notNull($rs->current())->id_adh]);
        $this->assertSame([], $member->getParentIds());
    }

    /**
     * Self registration of a member named as another one is stored, telling nothing to the visitor
     */
    public function testSelfSubscriptionHomonym(): void
    {
        $member_one = $this->getMemberOne();
        $this->preferences->pref_bool_selfsubscribe = true;

        $gaptcha = new \Galette\Core\Gaptcha(new \Galette\Core\I18n());
        (new \ReflectionProperty($gaptcha, 'gaptcha'))->setValue($gaptcha, 8);
        $this->session->gaptcha = $gaptcha;

        $values = [
            'nom_adh' => 'durand',
            'prenom_adh' => 'RENE',
            'login_adh' => 'self.homonym' . $this->seed,
            'email_adh' => 'self.homonym' . $this->seed . '@example.com',
            'adresse_adh' => 'A street',
            'cp_adh' => '12345',
            'ville_adh' => 'A town',
            'fingerprint' => 'FAKER' . $this->seed,
            'gaptcha' => 8
        ];
        $request = $this->createRequest('storeselfmembers', [], 'POST')->withParsedBody($values);
        $test_response = $this->app->handle($request);
        $this->preferences->pref_bool_selfsubscribe = false;

        $this->assertSame(['Location' => [$this->routeparser->urlFor('login')]], $test_response->getHeaders());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Your account has been created!']]);

        $select = $this->zdb->select(\Galette\Core\History::TABLE);
        $select->where(['action_log' => 'Members with the same name: #' . $member_one->id]);
        $this->assertCount(1, $this->zdb->execute($select));

        $this->cleanMembers();
    }

    /**
     * Subscribing is limited: the form is public, and each subscription
     * creates rows and sends mail
     */
    public function testSelfSubscriptionIsThrottled(): void
    {
        $this->preferences->pref_bool_selfsubscribe = true;
        $this->assertTrue($this->preferences->store());

        $throttle = new \Galette\Core\AuthThrottle($this->zdb, $this->preferences, clean: false);
        for ($i = 0; $i < $this->preferences->pref_throttle_subscribe_attempts; $i++) {
            $throttle->recordSubscribe();
        }
        $this->assertGreaterThan(0, $throttle->getSubscribeDelay());

        $gaptcha = new \Galette\Core\Gaptcha(new \Galette\Core\I18n());
        $rgaptcha = new \ReflectionClass($gaptcha);
        $rgaptcha->getProperty('gaptcha')->setValue($gaptcha, 8);
        $this->session->gaptcha = $gaptcha;

        $member_data = $this->dataAdherentOne();
        unset($member_data['mdp_adh'], $member_data['mdp_adh2']);
        $member_data['gaptcha'] = 8;

        $request = $this->createRequest('storeselfmembers', [], 'POST')->withParsedBody($member_data);
        $test_response = $this->app->handle($request);

        $this->preferences->pref_bool_selfsubscribe = false;
        $this->assertTrue($this->preferences->store());

        //sent back to the form, and nothing created
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('subscribe')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertCount(0, $this->zdb->execute($this->zdb->select(\Galette\Entity\Adherent::TABLE)));

        $flash = $this->flash_data['slimFlash']['error_detected'][0] ?? '';
        $this->assertStringContainsString('Too many requests', $flash);
        $this->flash_data = [];
        $this->expectNoLogEntry();

        //the counter is lifted, and it goes through
        $this->assertTrue($throttle->releaseAll());
        $this->assertSame(0, $throttle->getSubscribeDelay());
    }

    /**
     * Email and captcha are on the self subscription form
     * whatever their visibility; a hidden login is generated
     */
    public function testSelfSubscriptionWithRestrictedFields(): void
    {
        $this->preferences->pref_bool_selfsubscribe = true;
        $this->assertTrue($this->preferences->store());

        $fc = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $orig_fields = $fc->getCategorizedFields();
        $categorized_fields = $orig_fields;
        foreach ($categorized_fields as &$fieldset) {
            foreach ($fieldset as &$entry) {
                if (in_array($entry['field_id'], ['email_adh', 'login_adh', 'mdp_adh'])) {
                    $entry['visible'] = \Galette\Entity\FieldsConfig::STAFF;
                }
            }
        }
        unset($fieldset, $entry);
        $this->assertTrue($fc->setFields($categorized_fields));

        $test_response = $this->app->handle($this->createRequest('subscribe'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('name="gaptcha"', $body);
        $this->assertStringNotContainsString('name="login_adh"', $body);
        $this->assertStringContainsString('name="email_adh"', $body);

        $member_data = $this->dataAdherentOne();
        unset($member_data['mdp_adh'], $member_data['mdp_adh2']);

        //no captcha sent
        $this->session->gaptcha = new \Galette\Core\Gaptcha(new \Galette\Core\I18n());
        $request = $this->createRequest('storeselfmembers', [], 'POST')->withParsedBody($member_data);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('subscribe')]],
            $test_response->getHeaders()
        );
        $this->assertSame(['Invalid captcha'], $this->flash_data['slimFlash']['error_detected'] ?? []);
        $this->flash_data = [];
        $this->assertCount(0, $this->zdb->execute($this->zdb->select(\Galette\Entity\Adherent::TABLE)));

        //submitted values are displayed again
        $this->assertSame($member_data['email_adh'], $this->session->form_values_member_subscribe['email_adh']);
        $test_response = $this->app->handle($this->createRequest('subscribe'));
        $this->expectOK($test_response);
        $this->assertStringContainsString('value="' . $member_data['email_adh'] . '"', (string)$test_response->getBody());
        $this->assertNull($this->session->form_values_member_subscribe ?? null);

        //posted login is ignored, a random one is generated
        $gaptcha = new \Galette\Core\Gaptcha(new \Galette\Core\I18n());
        $rgaptcha = new \ReflectionClass($gaptcha);
        $rgaptcha->getProperty('gaptcha')->setValue($gaptcha, 8);
        $this->session->gaptcha = $gaptcha;
        $member_data['gaptcha'] = 8;
        $request = $this->createRequest('storeselfmembers', [], 'POST')->withParsedBody($member_data);
        $test_response = $this->app->handle($request);

        //reset
        $this->assertTrue($fc->setFields($orig_fields));
        $this->preferences->pref_bool_selfsubscribe = false;
        $this->assertTrue($this->preferences->store());

        $this->assertSame(['Location' => [$this->routeparser->urlFor('login')]], $test_response->getHeaders());
        $this->expectFlashData(['success_detected' => ['Your account has been created!']]);
        $this->expectNoLogEntry();

        $result = $this->zdb->execute($this->zdb->select(\Galette\Entity\Adherent::TABLE));
        $this->assertCount(1, $result);
        $stored = self::notNull($result->current());
        $this->assertNotEmpty($stored['login_adh']);
        $this->assertNotSame($member_data['login_adh'], $stored['login_adh']);
        $this->assertSame($member_data['email_adh'], $stored['email_adh']);
    }

    /**
     * Test member duplication route
     */
    public function testMemberDuplicate(): void
    {
        $member_one = $this->getMemberOne();

        $route_name = 'duplicateMember';
        $route_arguments = ['id_adh' => (string)$member_one->id];

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('addMember')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        //only the identifier is kept, the session can be stored
        $this->assertSame($member_one->id, $this->session->duplicate_member);
        $this->assertIsArray(unserialize(serialize($_SESSION)));

        $test_response = $this->app->handle($this->createRequest('addMember'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            htmlspecialchars(sprintf('Duplicated from %1$s (%2$s)', $member_one->sfullname, $member_one->id)),
            $body
        );
        $this->assertStringNotContainsString(self::notNull($member_one->email), $body);
        $this->assertNull($this->session->duplicate_member ?? null);
        $this->login->logout();
    }

    /**
     * Test groups links on a member profile follow group read permission, not groups managers status
     */
    public function testShowGroupsLinksFromRole(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->logSuperAdmin();
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Read from a role');
        $this->assertTrue($group->store());
        $this->assertTrue($group->setMembers([$member_two]));
        $this->login->logOut();

        //a role giving group and members read permissions, on that group only
        $insert = $this->zdb->insert(\Galette\Access\Roles::TABLE);
        $insert->values(['name' => 'Group readers', 'id_parent' => null]);
        $this->zdb->execute($insert);
        $role_id = (int)$this->zdb->getLastGeneratedValue($this->container->get(\Galette\Access\Roles::class));
        foreach (['group:read', 'member:read'] as $permission) {
            $insert = $this->zdb->insert(\Galette\Access\Roles::PERMISSIONS_TABLE);
            $insert->values([\Galette\Access\Roles::PK => $role_id, 'permission' => $permission]);
            $this->zdb->execute($insert);
        }
        $insert = $this->zdb->insert(\Galette\Access\Roles::MEMBERS_TABLE);
        $insert->values(['id_adh' => $member_one->id, \Galette\Access\Roles::PK => $role_id, 'id_group' => $group->getId()]);
        $this->zdb->execute($insert);
        $this->container->get(\Galette\Access\RoleResolver::class)->reset();

        try {
            $mdata = $this->dataAdherentOne();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $this->assertFalse($this->login->isGroupManager());

            $test_response = $this->app->handle($this->createRequest('member', ['id' => (string)$member_two->id]));
            $this->expectOK($test_response);
            $this->assertStringContainsString(
                'href="' . $this->routeparser->urlFor('groups', ['id' => (string)$group->getId()]) . '" class="ui label"',
                (string)$test_response->getBody()
            );
        } finally {
            $this->login->logOut();
        }
    }

    /**
     * Test member duplication is checked against the duplicated member
     */
    public function testMemberDuplicateGroupScope(): void
    {
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['member:create', 'member:manage']);
        try {
            $member_two = $this->getMemberTwo();
            $group = $this->logGroupManager();
            $duplicate_url = $this->routeparser->urlFor('duplicateMember', ['id_adh' => (string)$member_two->id]);

            //member two is not part of a managed group
            $request = $this->createRequest('duplicateMember', ['id_adh' => (string)$member_two->id]);
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
            $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

            $this->assertTrue($group->setMembers([$member_two]));
            $test_response = $this->app->handle(
                $this->createRequest('member', ['id' => (string)$member_two->id])
            );
            $this->assertSame(200, $test_response->getStatusCode());
            $this->assertStringContainsString($duplicate_url, (string)$test_response->getBody());

            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => [$this->routeparser->urlFor('addMember')]], $test_response->getHeaders());
            $this->expectNoLogEntry();
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MANAGER, ['member:create', 'member:manage']);
            $this->login->logOut();
        }
    }

    /**
     * Test values of a submission that could not be stored are displayed again
     */
    public function testKeepSubmittedValues(): void
    {
        $member_two = $this->getMemberTwo();
        $this->logSuperAdmin();

        $cases = [
            'new' => [
                'store' => $this->createRequest('doAddMember', [], 'POST'),
                'form' => $this->createRequest('addMember'),
                'values' => ['login_adh' => 'kept_login']
            ],
            (string)$member_two->id => [
                'store' => $this->createRequest('doEditMember', ['id' => (string)$member_two->id], 'POST'),
                'form' => $this->createRequest('editMember', ['id' => (string)$member_two->id]),
                'values' => [\Galette\Entity\Adherent::PK => (string)$member_two->id]
            ]
        ];

        foreach ($cases as $key => $case) {
            $values = $case['values'] + [
                'nom_adh' => 'Kept name',
                'ville_adh' => 'Kept town',
                'email_adh' => 'not an email',
                'mdp_adh' => 'a kept biscuit password',
                'mdp_adh2' => 'a kept biscuit password'
            ] + $this->dataAdherentOne();
            unset($values['date_crea_adh']);
            $test_response = $this->app->handle($case['store']->withParsedBody($values));
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a member');
            $this->expectFlashData(['error_detected' => ['- Non-valid E-Mail address! (E-Mail)']]);

            //only values are kept, passwords aside, and the session can be stored
            $kept = $this->session->{'form_values_member_' . $key};
            $this->assertIsArray($kept);
            $this->assertSame('Kept town', $kept['ville_adh']);
            $this->assertArrayNotHasKey('mdp_adh', $kept);
            $this->assertArrayNotHasKey('mdp_adh2', $kept);
            $this->assertIsArray(unserialize(serialize($_SESSION)));

            $test_response = $this->app->handle($case['form']);
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString('value="Kept town"', $body);
            $this->assertStringContainsString('value="not an email"', $body);
            $this->assertNull($this->session->{'form_values_member_' . $key} ?? null);
        }

        $this->login->logout();
    }

    /**
     * Test controls the member does not carry are displayed as submitted, and files are asked again
     */
    public function testKeepSubmittedControls(): void
    {
        $this->logSuperAdmin();
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Submitted group');
        $this->assertTrue($group->store());

        $mail_method = $this->preferences->pref_mail_method;
        $mailowner = $this->preferences->pref_bool_mailowner;
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_PHPMAIL;
        $this->preferences->pref_bool_mailowner = false;

        //values as kept by store()
        $this->session->form_values_member_new = [
            'nom_adh' => 'Kept name',
            'mail_confirm' => '1',
            'redirect_on_create' => (string)\Galette\Entity\Adherent::AFTER_ADD_LIST,
            'groups_adh' => [$group->getId() . '|' . $group->getName()]
        ];
        $this->session->form_files_member_new = ['photo' => '<b>me</b>.png'];

        $test_response = $this->app->handle($this->createRequest('addMember'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();

        $this->assertStringContainsString('id="mail_confirm" value="1" checked="checked"', $body);
        $this->assertStringContainsString(
            'value="' . \Galette\Entity\Adherent::AFTER_ADD_LIST . '" selected="selected"',
            $body
        );
        $this->assertStringNotContainsString(
            'value="' . \Galette\Entity\Adherent::AFTER_ADD_DEFAULT . '" selected="selected"',
            $body
        );
        //the group added before is displayed, checked, and cannot be added again
        $this->assertMatchesRegularExpression(
            '/<tr id="group_row_' . $group->getId() . '"[^>]*data-linked="0">/',
            $body
        );
        $this->assertMatchesRegularExpression(
            '/id="group_member_' . $group->getId() . '"\s+class="group-member"\s+value="[^"]+"\s+checked="checked"\s+data-editable="1"/',
            $body
        );
        $this->assertStringContainsString('<option value="' . $group->getId() . '" disabled="disabled">', $body);
        //the picture has to be selected again, its name is escaped
        $this->assertStringContainsString(
            'Files are not kept when a form is displayed again: select &lt;b&gt;me&lt;/b&gt;.png again.',
            $body
        );
        $this->assertMatchesRegularExpression('/<div class="field ui items[^"]*warning">/', $body);
        $this->assertNull($this->session->form_files_member_new ?? null);

        //an unchecked box stays unchecked, whatever the preference
        $this->preferences->pref_bool_mailowner = true;
        $this->session->form_values_member_new = ['nom_adh' => 'Kept name'];
        $test_response = $this->app->handle($this->createRequest('addMember'));
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="mail_confirm" value="1"/>', $body);
        $this->assertStringNotContainsString('Files are not kept', $body);
        $this->assertStringNotContainsString('<option value="' . $group->getId() . '" disabled="disabled">', $body);

        //without a submission, the preference applies
        $test_response = $this->app->handle($this->createRequest('addMember'));
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="mail_confirm" value="1" checked="checked"', $body);

        $this->preferences->pref_mail_method = $mail_method;
        $this->preferences->pref_bool_mailowner = $mailowner;
        $this->login->logout();
    }

    /**
     * Test a group manager gets the group they selected back, and nothing else
     */
    public function testKeepSubmittedGroupsForManager(): void
    {
        $member_two = $this->getMemberTwo();
        $group = $this->logGroupManager();
        $this->login->logOut();

        $this->logSuperAdmin();
        $not_managed = $this->container->make(\Galette\Entity\Group::class);
        $not_managed->setName('Not managed by member one');
        $this->assertTrue($not_managed->store());
        $this->assertTrue($not_managed->setMembers([$member_two]));
        //managers edit members of the groups they manage
        $this->assertTrue($group->setMembers([$member_two]));
        $this->login->logOut();

        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:create');
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:edit');
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        //new member: an error on another field keeps the selected group
        $values = [
            'nom_adh' => 'Kept by manager',
            'email_adh' => 'not an email',
            'groups_adh' => [$group->getId() . '|' . $group->getName()]
        ];
        $test_response = $this->app->handle(
            $this->createRequest('doAddMember', [], 'POST')->withParsedBody($values)
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a member');
        $this->flash_data = [];

        $test_response = $this->app->handle($this->createRequest('addMember'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertMatchesRegularExpression(
            '/id="group_member_' . $group->getId() . '"\s+class="group-member"\s+value="[^"]+"\s+checked="checked"\s+data-editable="1"/',
            $body
        );
        $this->assertStringNotContainsString('id="group_row_' . $not_managed->getId() . '"', $body);

        //edition: a group that cannot be changed is not posted, it stays as stored
        $edit_args = ['id' => (string)$member_two->id];
        $this->session->{'form_values_member_' . $member_two->id} = [
            'id_adh' => (string)$member_two->id,
            'groups_adh' => [$group->getId() . '|' . $group->getName()]
        ];
        $test_response = $this->app->handle($this->createRequest('editMember', $edit_args));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertMatchesRegularExpression(
            '/<tr id="group_row_' . $group->getId() . '"[^>]*data-linked="1">/',
            $body
        );
        $this->assertMatchesRegularExpression(
            '/id="group_member_' . $group->getId() . '"\s+class="group-member"\s+value="[^"]+"\s+checked="checked"\s+data-editable="1"/',
            $body
        );
        $this->assertMatchesRegularExpression(
            '/id="group_member_' . $not_managed->getId() . '"\s+class="group-member"\s+value="[^"]+"\s+checked="checked"\s+disabled="disabled"/',
            $body
        );

        //a managed group taken back comes back as removed, the other one stays
        $this->session->{'form_values_member_' . $member_two->id} = ['id_adh' => (string)$member_two->id];
        $test_response = $this->app->handle($this->createRequest('editMember', $edit_args));
        $body = (string)$test_response->getBody();
        $this->assertMatchesRegularExpression(
            '/<tr id="group_row_' . $group->getId() . '"[^>]*data-linked="1" data-removed="1">/',
            $body
        );
        $this->assertMatchesRegularExpression(
            '/id="group_member_' . $group->getId() . '"\s+class="group-member"\s+value="[^"]+"\s+disabled="disabled"\s+data-editable="1"/',
            $body
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<tr id="group_row_' . $not_managed->getId() . '"[^>]*data-removed/',
            $body
        );

        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:create');
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:edit');
        $this->login->logout();
    }

    /**
     * Test given roles of a submission displayed again
     */
    public function testKeepSubmittedRoles(): void
    {
        $member_one = $this->getMemberOne();
        $roles = $this->container->get(\Galette\Access\Roles::class);
        $kept = $this->container->make(\Galette\Access\Role::class);
        $kept->setName('Kept role');
        $this->assertTrue($kept->save());
        $taken = $this->container->make(\Galette\Access\Role::class);
        $taken->setName('Taken back role');
        $this->assertTrue($taken->save());
        $added = $this->container->make(\Galette\Access\Role::class);
        $added->setName('Added role');
        $this->assertTrue($added->save());
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Role group');
        $this->assertTrue($group->store());
        $this->assertTrue($roles->give((int)$member_one->id, $kept->getId(), null));
        $this->assertTrue($roles->give((int)$member_one->id, $taken->getId(), null));

        $this->logSuperAdmin();
        $edit_args = ['id' => (string)$member_one->id];
        $this->session->{'form_values_member_' . $member_one->id} = [
            'id_adh' => (string)$member_one->id,
            'roles_sent' => '1',
            'roles_adh' => [
                $kept->getId() . '|',
                $added->getId() . '|' . $group->getId(),
                //system, unknown roles and groups are ignored
                '3|',
                '999|',
                $added->getId() . '|999'
            ]
        ];
        $test_response = $this->app->handle($this->createRequest('editMember', $edit_args));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();

        $this->assertStringContainsString('<tr data-role="' . $kept->getId() . '|" data-linked="1">', $body);
        $this->assertStringContainsString(
            '<tr data-role="' . $taken->getId() . '|" data-linked="1" data-removed="1">',
            $body
        );
        $this->assertStringContainsString(
            'name="roles_adh[]" value="' . $taken->getId() . '|" disabled="disabled"/>',
            $body
        );
        $this->assertStringContainsString(
            '<tr data-role="' . $added->getId() . '|' . $group->getId() . '" data-linked="0">',
            $body
        );
        $this->assertStringNotContainsString('<tr data-role="3|"', $body);
        $this->assertStringNotContainsString('<tr data-role="999|"', $body);
        $this->assertStringNotContainsString('|999"', $body);

        //nothing has been stored
        $this->assertCount(0, $roles->getMembersOf($added->getId()));
        $this->assertCount(1, $roles->getMembersOf($taken->getId()));

        $this->login->logout();
    }

    /**
     * Test names of the files sent with a submission that could not be stored are kept, not the files
     */
    public function testKeepSubmittedFileNames(): void
    {
        $this->getMemberOne();
        $this->logSuperAdmin();

        copy(GALETTE_TESTS_PATH . '/fixtures/galette_pro.png', sys_get_temp_dir() . '/galette_pro.png');
        $request = $this->createRequest('doAddMember', [], 'POST')
            ->withParsedBody(['nom_adh' => 'Kept name', 'email_adh' => 'not an email'])
            ->withUploadedFiles([
                'photo' => new \Slim\Psr7\UploadedFile(
                    fileNameOrStream: sys_get_temp_dir() . '/galette_pro.png',
                    name: 'galette_pro.png',
                    type: 'image/png',
                    size: filesize(sys_get_temp_dir() . '/galette_pro.png'),
                    error: UPLOAD_ERR_OK
                ),
                'info_field_1_1' => new \Slim\Psr7\UploadedFile(
                    fileNameOrStream: sys_get_temp_dir() . '/galette_pro.png',
                    name: '',
                    type: '',
                    size: 0,
                    error: UPLOAD_ERR_NO_FILE
                )
            ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a member');
        $this->flash_data = [];

        //files are not part of the values checked again
        $this->assertArrayNotHasKey('photo', $this->session->form_values_member_new);
        $this->assertSame(['photo' => 'galette_pro.png'], $this->session->form_files_member_new);
        $this->assertIsArray(unserialize(serialize($_SESSION)));
        unset($this->session->form_values_member_new, $this->session->form_files_member_new);

        //displayed again for members with the same name: files are asked again as well
        $test_response = $this->app->handle($request->withParsedBody([
            'nom_adh' => 'DURAND',
            'prenom_adh' => 'rene',
            'login_adh' => 'homonym.file' . $this->seed,
            'adresse_adh' => 'A street',
            'cp_adh' => '12345',
            'ville_adh' => 'Kept town',
            'fingerprint' => 'FAKER' . $this->seed
        ]));
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame([$this->routeparser->urlFor('addMember')], $test_response->getHeader('Location'));
        $this->assertSame(['photo' => 'galette_pro.png'], $this->session->form_files_member_new);
        $this->assertArrayNotHasKey('confirm_homonym', $this->session->form_values_member_new);
        unset(
            $this->session->form_values_member_new,
            $this->session->form_files_member_new,
            $this->session->form_values_homonyms_member_new
        );

        $this->login->logout();
    }

    /**
     * Test members with the same name are to be confirmed as other persons
     */
    public function testHomonymsConfirmation(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->logSuperAdmin();

        $count_select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $count_select->where(['login_adh' => 'homonym' . $this->seed]);
        $values = [
            'nom_adh' => 'DURAND',
            'prenom_adh' => 'rene',
            'login_adh' => 'homonym' . $this->seed,
            'adresse_adh' => 'A street',
            'cp_adh' => '12345',
            'ville_adh' => 'Kept town',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $store = $this->createRequest('doAddMember', [], 'POST');

        //nothing stored, form is displayed again with members of the same name
        $test_response = $this->app->handle($store->withParsedBody($values));
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame([$this->routeparser->urlFor('addMember')], $test_response->getHeader('Location'));
        $this->assertCount(0, $this->zdb->execute($count_select));
        $this->expectNoLogEntry();

        $test_response = $this->app->handle($this->createRequest('addMember'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="homonyms"', $body);
        $this->assertStringContainsString(
            'href="' . $this->routeparser->urlFor('member', ['id' => (string)$member_one->id]) . '"',
            $body
        );
        $this->assertStringContainsString('DURAND René', $body);
        $this->assertStringContainsString('name="confirm_homonym"', $body);
        $this->assertStringContainsString('value="Kept town"', $body);
        //shown once
        $test_response = $this->app->handle($this->createRequest('addMember'));
        $this->assertStringNotContainsString('id="homonyms"', (string)$test_response->getBody());

        //confirmed as another person
        $test_response = $this->app->handle($store->withParsedBody($values + ['confirm_homonym' => '1']));
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['New member has been successfully added.']]);
        $this->assertCount(1, $this->zdb->execute($count_select));

        //not checked when turned off
        $this->preferences->pref_bool_dedup_check = false;
        $values['login_adh'] = 'homonym.off' . $this->seed;
        $test_response = $this->app->handle($store->withParsedBody($values));
        $this->preferences->pref_bool_dedup_check = true;
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['New member has been successfully added.']]);

        //editing a member is checked only when renamed
        $edit = $this->createRequest('doEditMember', ['id' => (string)$member_two->id], 'POST');
        $edit_values = [
            \Galette\Entity\Adherent::PK => (string)$member_two->id,
            'nom_adh' => 'Hoarau',
            'prenom_adh' => 'Lucas',
            'ville_adh' => 'Another town'
        ];
        $test_response = $this->app->handle($edit->withParsedBody($edit_values));
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);

        $test_response = $this->app->handle($edit->withParsedBody(['prenom_adh' => 'René', 'nom_adh' => 'Durand'] + $edit_values));
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(
            [$this->routeparser->urlFor('editMember', ['id' => (string)$member_two->id])],
            $test_response->getHeader('Location')
        );
        $this->assertTrue($member_two->load((int)$member_two->id));
        $this->assertSame('Lucas', $member_two->surname);
        $this->assertCount(3, $this->session->{'form_values_homonyms_member_' . $member_two->id}['members']);
        unset($this->session->{'form_values_homonyms_member_' . $member_two->id});
        unset($this->session->{'form_values_member_' . $member_two->id});

        $this->login->logout();
        $this->cleanMembers();
    }

    /**
     * Test edit members
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testEditMember(): void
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

        //add a child member to first member
        $child_data = [
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parents'       => [$member_one->id],
            'login_adh'     => 'child.johny.doe',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $child = $this->createMember($child_data);

        $mdata = $this->dataAdherentOne();
        $mdata['id_adh'] = $member_one->id;
        $mdata['nom_adh'] = 'Super changed name';
        $m2data = $this->dataAdherentTwo();

        $route_name = 'doEditMember';
        $route_arguments = ['id' => (string)$member_one->id];

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody($mdata);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can access edit page
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('member', ['id' => (string)$member_one->id])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->login->logout();

        //check member name has been changed
        $member_one->load(self::notNull($member_one->id));
        $this->assertSame('Super changed name', $member_one->name);

        //simple member can edit his own information
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());

        $mdata['nom_adh'] = 'Self changed name';
        $request = $request->withParsedBody($mdata);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('member', ['id' => (string)$member_one->id])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->login->logout();

        //check member name has been changed
        $member_one->load(self::notNull($member_one->id));
        $this->assertSame('Self changed name', $member_one->name);

        //another simple member cannot edit information
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());

        $mdata['nom_adh'] = 'Another changed name';
        $request = $request->withParsedBody($mdata);

        $test_response = $this->app->handle($request);
        $this->assertSame(403, $test_response->getStatusCode());

        $this->expectNoLogEntry();
        $this->expectFlashData([]);
        $this->login->logout();

        //check member name has *not* been changed
        $member_one->load(self::notNull($member_one->id));
        $this->assertSame('Self changed name', $member_one->name);

        //set member as staff
        $staff_member = $this->getStaffMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $mdata['nom_adh'] = 'Staff changed name';
        $request = $request->withParsedBody($mdata);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('member', ['id' => (string)$member_one->id])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->login->logout();

        //check member name has been changed
        $member_one->load(self::notNull($member_one->id));
        $this->assertSame('Staff changed name', $member_one->name);

        $this->login->logOut();
        //reset statut
        $this->resetStaffStatus($staff_member, $member_one);

        //set member as admin
        $adm_member = $this->getAdminMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $mdata['nom_adh'] = 'Admin changed name';
        $request = $request->withParsedBody($mdata);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('member', ['id' => (string)$member_one->id])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->login->logout();

        //check member name has been changed
        $member_one->load(self::notNull($member_one->id));
        $this->assertSame('Admin changed name', $member_one->name);

        $this->login->logOut();
        //reset admin status
        $this->resetAdminStatus($adm_member);

        //test with groups manager
        $mdata['nom_adh'] = 'Group manager changed name';
        $request = $request->withParsedBody($mdata);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        //groups manager: no right by default
        $test_response = $this->app->handle($request);
        $this->assertSame(403, $test_response->getStatusCode());

        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        //change preferences so managers can see and create group members contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:edit');

        $test_response = $this->app->handle($request);

        //Reset
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:edit');

        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('member', ['id' => (string)$member_one->id])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->login->logout();

        //check member name has been changed
        $member_one->load(self::notNull($member_one->id));
        $this->assertSame('Group manager changed name', $member_one->name);

        $this->login->logout();
        $this->assertTrue($g1->setManagers([]));

        //simple member can edit his child information
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());

        $child_data['id_adh'] = $child->id;
        $child_data['nom_adh'] = 'Parent changed name';

        $child_request = $this->createRequest($route_name, ['id' => (string)$child->id], 'POST');
        $child_request = $child_request->withParsedBody($child_data);
        $test_response = $this->app->handle($child_request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('member', ['id' => (string)$child->id])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->login->logout();

        //check member name has been changed
        $child->load(self::notNull($child->id));
        $this->assertSame('Parent changed name', $child->name);

        //another simple member cannot edit information
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());

        $child_data['nom_adh'] = 'Another changed name';
        $child_request = $child_request->withParsedBody($child_data);

        $test_response = $this->app->handle($child_request);
        $this->assertSame(403, $test_response->getStatusCode());

        $this->expectNoLogEntry();
        $this->expectFlashData([]);
        $this->login->logout();

        //check member name has *not* been changed
        $child->load(self::notNull($child->id));
        $this->assertSame('Parent changed name', $child->name);

        //check there is no privilege escalation
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());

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
                $fields[] = $field['field_id'];
            }
        }
        $fc->method('getAllowedFields')->willReturn($fields);
        $this->container->set(\Galette\Entity\FieldsConfig::class, $fc);

        $mdata['bool_admin_adh'] = true;
        $request = $request->withParsedBody($mdata);

        $test_response = $this->app->handle($request);
        $this->assertSame(500, $test_response->getStatusCode());

        $this->expectLogEntry(
            \Analog\Analog::CRITICAL,
            sprintf(
                'Non allowed user %1$s attempting to change member %1$s admin flag',
                $member_one->id,
            )
        );
        $this->expectFlashData([]);
        $this->login->logout();

        //check admin flag has not been changed
        $member_one->load(self::notNull($member_one->id));
        $this->assertFalse($member_one->isAdmin());

        //set member as staff
        $staff_member = $this->getStaffMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $mdata['nom_adh'] = 'Staff changed name';
        $mdata['bool_admin_adh'] = true;
        $request = $request->withParsedBody($mdata);

        //no right for staff member to set admin flag
        $test_response = $this->app->handle($request);
        $this->assertSame(500, $test_response->getStatusCode());
        $this->expectLogEntry(
            \Analog\Analog::CRITICAL,
            sprintf(
                'Non allowed user %1$s attempting to change member %1$s admin flag',
                $member_one->id,
            )
        );
        $this->expectFlashData([]);
        $this->resetStaffStatus($staff_member, $member_one);
    }

    /**
     * Test username, password and email address of a member who has more rights
     */
    public function testEditMemberCredentials(): void
    {
        $refused = '- You are not allowed to change the username, the password or the email address of this member.';
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $m2data = $this->dataAdherentTwo();
        $this->logSuperAdmin();
        $this->assertTrue($member_two->check(['pref_lang' => 'en_US', 'id_statut' => '1'], [], []));
        $this->assertTrue($member_two->store());
        $this->login->logout();
        $adm_member = $this->getAdminMember($member_one);
        $member_one->load((int)$member_one->id);

        $route_arguments = ['id' => (string)$member_one->id];
        $page = $this->createRequest('editMember', $route_arguments);
        $locked = '/<input[^>]+name="%1$s"[^>]+disabled="disabled"/';
        $fields = ['login_adh', 'email_adh', 'mdp_adh', 'mdp_adh2'];
        $recover_link = $this->routeparser->urlFor('retrieve-pass', $route_arguments);
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_PHPMAIL;

        $values = [
            'id_adh'    => (string)$member_one->id,
            'nom_adh'   => 'Staff changed name',
        ];
        $changes = [
            ['login_adh' => 'changed.login'],
            ['email_adh' => 'changed@example.org'],
            ['mdp_adh' => 'Ch@ng3d-passw0rd', 'mdp_adh2' => 'Ch@ng3d-passw0rd']
        ];

        //staff member, on an administrator
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isStaff());
        $this->assertFalse($this->login->isAdmin());

        $test_response = $this->app->handle($page);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        foreach ($fields as $field) {
            $this->assertMatchesRegularExpression(sprintf($locked, $field), $body);
        }
        $this->assertStringNotContainsString($recover_link, $body);

        foreach ($changes as $change) {
            $request = $this->createRequest('doEditMember', $route_arguments, 'POST')
                ->withParsedBody($values + $change);
            $test_response = $this->app->handle($request);
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('editMember', $route_arguments)]],
                $test_response->getHeaders()
            );
            $this->expectLogEntry(\Analog\Analog::ERROR, $refused);
            $this->expectFlashData(['error_detected' => [$refused]]);

            //nothing has been stored
            $stored = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member_one->id]);
            $this->assertSame($member_one->name, $stored->name);
            $this->assertSame($member_one->login, $stored->login);
            $this->assertSame($member_one->email, $stored->email);
            $this->assertSame($member_one->password, $stored->password);
        }

        //other fields can still be changed
        $request = $this->createRequest('doEditMember', $route_arguments, 'POST')->withParsedBody($values);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('member', $route_arguments)]],
            $test_response->getHeaders()
        );
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $stored = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member_one->id]);
        $this->assertSame('Staff changed name', $stored->name);
        $this->assertSame($member_one->login, $stored->login);
        $this->assertSame($member_one->email, $stored->email);
        $this->assertSame($member_one->password, $stored->password);
        $this->login->logout();

        //staff member, on a simple member
        $this->resetAdminStatus($adm_member);
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $test_response = $this->app->handle($page);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        foreach ($fields as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $body);
            $this->assertDoesNotMatchRegularExpression(sprintf($locked, $field), $body);
        }
        $this->assertStringContainsString($recover_link, $body);

        $request = $this->createRequest('doEditMember', $route_arguments, 'POST')
            ->withParsedBody($values + array_merge(...$changes));
        $this->app->handle($request);
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $stored = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member_one->id]);
        $this->assertSame('changed.login', $stored->login);
        $this->assertSame('changed@example.org', $stored->email);
        $this->assertTrue(password_verify('Ch@ng3d-passw0rd', (string)$stored->password));

        $this->login->logout();
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_DISABLED;
    }

    /**
     * Test activation and deactivation of the account of a member who has more rights
     */
    public function testActivationOfMemberWithMoreRights(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $simple = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'login_adh'     => 'simple.johny.doe',
            'adresse_adh'   => '1 street',
            'cp_adh'        => '69007',
            'ville_adh'     => 'Somewhere',
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $m2data = $this->dataAdherentTwo();
        $this->logSuperAdmin();
        $this->assertTrue($member_two->check(['pref_lang' => 'en_US', 'id_statut' => '1'], [], []));
        $this->assertTrue($member_two->store());
        $this->login->logout();
        $adm_member = $this->getAdminMember($member_one);
        $refused = '- You are not allowed to activate or deactivate the account of ' . $adm_member->sfullname . '.';

        $is_active = fn(int $id): bool => $this->container->make(\Galette\Entity\Adherent::class, ['args' => $id, 'deps' => false])->isActive();
        $edit = fn(int $id, array $values): \Psr\Http\Message\ResponseInterface => $this->app->handle(
            $this->createRequest('doEditMember', ['id' => (string)$id], 'POST')
                ->withParsedBody(['id_adh' => (string)$id] + $values)
        );
        $mass_change = fn(array $ids, array $values): \Psr\Http\Message\ResponseInterface => $this->app->handle(
            $this->createRequest('massstoremembers', [], 'POST')
                ->withParsedBody(['confirm' => 1, 'id' => $ids] + $values)
        );
        $locked = '/<select name="activite_adh"[^>]+disabled="disabled"/';
        $page = fn(int $id): string => (string)$this->app->handle(
            $this->createRequest('editMember', ['id' => (string)$id])
        )->getBody();

        //staff member cannot deactivate an administrator
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isStaff());
        $this->assertFalse($this->login->isAdmin());

        $this->assertDoesNotMatchRegularExpression($locked, $page((int)$simple->id));
        $this->assertMatchesRegularExpression($locked, $page((int)$adm_member->id));
        $edit((int)$adm_member->id, ['activite_adh' => '0']);
        $this->expectLogEntry(\Analog\Analog::ERROR, $refused);
        $this->expectFlashData(['error_detected' => [$refused]]);
        $this->session->member = null;
        $this->assertTrue($is_active((int)$adm_member->id));

        //other changes are accepted, with or without the current value
        foreach ([[], ['activite_adh' => '1']] as $values) {
            $edit((int)$adm_member->id, ['nom_adh' => 'Staff changed name'] + $values);
            $this->expectNoLogEntry();
            $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
            $this->assertTrue($is_active((int)$adm_member->id));
        }

        //mass change applies to other members only
        $adm_member->load((int)$adm_member->id);
        $refused = '- You are not allowed to activate or deactivate the account of ' . $adm_member->sfullname . '.';
        $mass_change([$simple->id, $adm_member->id], ['activite_adh' => '0']);
        $this->expectLogEntry(\Analog\Analog::ERROR, $refused);
        $this->expectFlashData([
            'success_detected' => ['1 member has been changed successfully!'],
            'error_detected' => [$refused]
        ]);
        $this->assertFalse($is_active((int)$simple->id));
        $this->assertTrue($is_active((int)$adm_member->id));

        //simple member can be activated again
        $edit((int)$simple->id, ['activite_adh' => '1']);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertTrue($is_active((int)$simple->id));
        $this->login->logout();

        //administrator can deactivate a staff member, and activate them again
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        foreach (['0', '1'] as $value) {
            $edit((int)$member_two->id, ['activite_adh' => $value]);
            $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
            $this->assertSame((bool)$value, $is_active((int)$member_two->id));
        }
        $this->login->logout();

        //staff member cannot activate an administrator that has been deactivated
        $this->logSuperAdmin();
        $edit((int)$adm_member->id, ['bool_admin_adh' => '1', 'activite_adh' => '0']);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertFalse($is_active((int)$adm_member->id));
        $this->login->logout();

        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $edit((int)$adm_member->id, ['activite_adh' => '1']);
        $this->expectLogEntry(\Analog\Analog::ERROR, $refused);
        $this->expectFlashData(['error_detected' => [$refused]]);
        $this->session->member = null;
        $this->assertFalse($is_active((int)$adm_member->id));
        $this->login->logout();
    }

    /**
     * Test a group manager on a staff member of the group: neither account activation nor credentials can be changed
     */
    public function testGroupManagerOnStaffMember(): void
    {
        $fc = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $fields = $fc->getCategorizedFields();
        foreach ($fields as &$fieldset) {
            foreach ($fieldset as &$field) {
                if ($field['field_id'] === 'activite_adh') {
                    $field['visible'] = \Galette\Entity\FieldsConfig::MANAGER;
                }
            }
        }
        unset($fieldset, $field);
        $this->assertTrue($fc->setFields($fields));

        $group = $this->logGroupManager();
        $this->login->logOut();
        $this->logSuperAdmin();
        $member_two = $this->getMemberTwo();
        $this->assertTrue($member_two->check(['pref_lang' => 'en_US', 'id_statut' => '1'], [], []));
        $this->assertTrue($member_two->store());
        $this->assertTrue($group->setMembers([$member_two]));
        $this->login->logOut();
        $id = (int)$member_two->id;

        $edit = fn(array $values): \Psr\Http\Message\ResponseInterface => $this->app->handle(
            $this->createRequest('doEditMember', ['id' => (string)$id], 'POST')
                ->withParsedBody(['id_adh' => (string)$id, 'groups_adh' => [$group->getId() . '|' . $group->getName()]] + $values)
        );
        $load = fn(): \Galette\Entity\Adherent => $this->container->make(\Galette\Entity\Adherent::class, ['args' => $id, 'deps' => false]);

        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['member:edit', 'member:manage']);
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isStaff());

        $body = (string)$this->app->handle($this->createRequest('editMember', ['id' => (string)$id]))->getBody();
        $refused = '- You are not allowed to change the username, the password or the email address of this member.';
        $changes = [
            [
                ['activite_adh' => '0'],
                '- You are not allowed to activate or deactivate the account of ' . $member_two->sfullname . '.'
            ],
            [['email_adh' => 'changed@example.org'], $refused],
            [['mdp_adh' => 'Ch@ng3d-passw0rd', 'mdp_adh2' => 'Ch@ng3d-passw0rd'], $refused]
        ];
        foreach ($changes as [$values, $message]) {
            $field = array_key_first($values);
            $this->assertMatchesRegularExpression('/<(select|input)[^>]+name="' . $field . '"[^>]+disabled="disabled"/', $body);

            $edit($values);
            $this->expectLogEntry(\Analog\Analog::ERROR, $message);
            $this->expectFlashData(['error_detected' => [$message]]);
            $this->session->member = null;

            $stored = $load();
            $this->assertTrue($stored->isActive());
            $this->assertSame($member_two->email, $stored->email);
            $this->assertSame($member_two->password, $stored->password);
        }

        //other fields can
        $edit(['nom_adh' => 'Changed name']);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame('Changed name', $load()->name);
        $this->login->logOut();
    }

    /**
     * Test a group manager on a member of the group who manages another one
     */
    public function testGroupManagerOnOtherManager(): void
    {
        $member_two = $this->getMemberTwo();
        $id = (int)$member_two->id;
        $group = $this->logGroupManager();
        $this->login->logOut();
        $this->logSuperAdmin();
        $this->assertTrue($group->setMembers([$member_two]));
        $other = $this->container->make(\Galette\Entity\Group::class);
        $other->setName('Managed by member two');
        $this->assertTrue($other->store());
        $this->assertTrue($other->setManagers([$member_two]));
        $this->login->logOut();
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['member:edit', 'member:delete']);

        $edit = fn(array $values): \Psr\Http\Message\ResponseInterface => $this->app->handle(
            $this->createRequest('doEditMember', ['id' => (string)$id], 'POST')
                ->withParsedBody(['id_adh' => (string)$id, 'groups_adh' => [$group->getId() . '|' . $group->getName()]] + $values)
        );
        $load = fn(): \Galette\Entity\Adherent => $this->container->make(\Galette\Entity\Adherent::class, ['args' => $id, 'deps' => false]);
        $log_manager = function (): void {
            $mdata = $this->dataAdherentOne();
            $this->container->get(\Galette\Access\RoleResolver::class)->reset();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $this->assertTrue($this->login->isGroupManager());
            $this->assertFalse($this->login->isStaff());
        };

        $log_manager();
        $refused = '- You are not allowed to change the username, the password or the email address of this member.';
        foreach ([['email_adh' => 'changed@example.org'], ['mdp_adh' => 'Ch@ng3d-passw0rd', 'mdp_adh2' => 'Ch@ng3d-passw0rd']] as $values) {
            $edit($values);
            $this->expectLogEntry(\Analog\Analog::ERROR, $refused);
            $this->expectFlashData(['error_detected' => [$refused]]);
            $this->session->member = null;
            $this->assertSame($member_two->email, $load()->email);
            $this->assertSame($member_two->password, $load()->password);
        }
        $this->assertFalse($load()->canDelete($this->login));

        //other fields can
        $edit(['nom_adh' => 'Changed name']);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame('Changed name', $load()->name);
        $this->login->logOut();

        //so can credentials, once both manage the other group
        $this->logSuperAdmin();
        $this->assertTrue($other->setManagers([$this->getMemberOne(), $member_two]));
        $this->login->logOut();
        $log_manager();
        $edit(['email_adh' => 'changed@example.org']);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame('changed@example.org', $load()->email);
        $this->login->logOut();
    }

    /**
     * Test member photo
     */
    public function testMemberPhoto(): void
    {
        $member_one = $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $mdata['id_adh'] = $member_one->id;

        $route_name = 'doEditMember';
        $route_arguments = ['id' => (string)$member_one->id];

        $this->logSuperAdmin();

        copy(GALETTE_TESTS_PATH . '/fixtures/galette_pro.png', sys_get_temp_dir() . '/galette_pro.png');
        $uploaded_files = [
            'photo' => new \Slim\Psr7\UploadedFile(
                fileNameOrStream: sys_get_temp_dir() . '/galette_pro.png',
                name: 'galette_pro.png',
                type: 'impage/png',
                size: filesize(sys_get_temp_dir() . '/galette_pro.png'),
                error: UPLOAD_ERR_OK
            )
        ];

        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody($mdata);
        $request = $request->withUploadedFiles($uploaded_files);

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('member', ['id' => (string)$member_one->id])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);

        //check photo is present
        $this->assertTrue(file_exists(GALETTE_PHOTOS_PATH . '/' . $member_one->id . '.png'));

        //Remove photo
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody($mdata + ['del_photo' => '1']);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('member', ['id' => (string)$member_one->id])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);

        $this->assertFalse(file_exists(GALETTE_PHOTOS_PATH . '/' . $member_one->id . '.png'));

        $this->login->logout();
    }

    /**
     * Test mass change page
     */
    public function testMassChangePage(): void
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

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($member_one->id), self::notNull($member_two->id)];
        $controller = new \Galette\Controllers\Crud\MembersController($this->container);
        $this->session->{$controller->getFilterName($controller->getDefaultFilterName(), ['suffix' => 'masschange'])} = $filters;
        $expected_title = 'Mass change ' . count($filters->selected) . ' members';

        $route_name = 'masschangeMembers';

        //login is required to access this page
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can access page
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($expected_title, $body);
        $this->login->logout();

        //member cannot access page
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
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($expected_title, $body);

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
        $this->assertStringContainsString($expected_title, $body);

        $this->login->logOut();
        //reset admin status
        $this->resetAdminStatus($adm_member);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        //mass changes require member:mass-edit, groups managers do not have it per default
        $this->expectAuthMiddlewareRefused($this->app->handle($request));
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:mass-edit');

        //given member:mass-edit, groups manager can access mass change page
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($expected_title, $body);
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:mass-edit');
        $this->login->logOut();

        //sub groups are displayed with their full name, without HTML entities
        $g2 = $this->container->make(\Galette\Entity\Group::class);
        $g2->setName('Group 2');
        $g2->setParentGroup((int)$g1->getId());
        $this->assertTrue($g2->store());

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertMatchesRegularExpression(
            sprintf('|<option\s+value="%1$s"\s*>\s*Group 1 / Group 2\s*</option>|', $g2->getId()),
            $body
        );
        $this->assertStringNotContainsString('&amp;raquo;', $body);
        $this->assertStringNotContainsString('&amp;nbsp;', $body);
    }

    /**
     * Test mass change validation page
     */
    public function testValidateMassChange(): void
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

        //add another member
        $m3data = [
            'nom_adh'       => 'Special',
            'prenom_adh'    => 'Member',
            'login_adh'     => 'special.member',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $member_three = $this->createMember($m3data);

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($member_one->id), self::notNull($member_two->id)];
        $controller = new \Galette\Controllers\Crud\MembersController($this->container);
        $this->session->{$controller->getFilterName($controller->getDefaultFilterName(), ['suffix' => 'masschange'])} = $filters;
        $expected_title = 'Review mass change ' . count($filters->selected) . ' members';

        $route_name = 'masschangeMembersReview';

        //login is required to access this page
        $request = $this->createRequest($route_name, [], 'POST');
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can access page
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);

        //confirmation is expected
        $this->assertSame([], $test_response->getHeaders());
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Mass changes has not been confirmed!']]);

        $request = $request->withParsedBody(['confirm' => 1]);
        $test_response = $this->app->handle($request);

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($expected_title, $body);
        $this->assertStringContainsString('No changes selected', $body);

        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $filters->selected,
            'mass_ville_adh' => 'on',
            'ville_adh' => 'Test New City'
        ]);
        $test_response = $this->app->handle($request);

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($expected_title, $body);
        $this->assertStringNotContainsString('No changes selected', $body);
        $this->assertStringContainsString('<input type="hidden" name="ville_adh" value="Test New City"/>', $body);
        $this->assertStringContainsString('City: Test New City', $body);

        $this->login->logout();

        //member cannot access page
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
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($expected_title, $body);
        $this->assertStringContainsString('<input type="hidden" name="ville_adh" value="Test New City"/>', $body);
        $this->assertStringContainsString('City: Test New City', $body);
        $this->assertStringContainsString(sprintf('<input type="hidden" name="id[]" value="%1$s"/>', $member_one->id), $body);
        $this->assertStringContainsString(sprintf('<input type="hidden" name="id[]" value="%1$s"/>', $member_two->id), $body);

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
        $this->assertStringContainsString($expected_title, $body);
        $this->assertStringContainsString('<input type="hidden" name="ville_adh" value="Test New City"/>', $body);
        $this->assertStringContainsString('City: Test New City', $body);
        $this->assertStringContainsString(sprintf('<input type="hidden" name="id[]" value="%1$s"/>', $member_one->id), $body);
        $this->assertStringContainsString(sprintf('<input type="hidden" name="id[]" value="%1$s"/>', $member_two->id), $body);

        $this->login->logOut();
        //reset admin status
        $this->resetAdminStatus($adm_member);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        //mass changes require member:mass-edit, groups managers do not have it per default
        $this->expectAuthMiddlewareRefused($this->app->handle($request));
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:mass-edit');

        //tets with group manager
        $filters->selected = [self::notNull($member_one->id), self::notNull($member_two->id), self::notNull($member_three->id)];
        $expected_title = 'Review mass change ' . count($filters->selected) . ' members';

        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $filters->selected,
            'mass_ville_adh' => 'on',
            'ville_adh' => 'Test New City',
            'mass_group_to_add' => 'on',
            'group_to_add' => $g1->getId()
        ]);

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($expected_title, $body);
        $this->assertStringContainsString('<input type="hidden" name="ville_adh" value="Test New City"/>', $body);
        $this->assertStringContainsString('City: Test New City', $body);
        $this->assertStringContainsString(sprintf('<input type="hidden" name="id[]" value="%1$s"/>', $member_one->id), $body);
        $this->assertStringContainsString(sprintf('<input type="hidden" name="id[]" value="%1$s"/>', $member_two->id), $body);
        $this->assertStringContainsString(sprintf('<input type="hidden" name="group_to_add" value="%1$s"/>', $g1->getId()), $body);
        $this->assertStringContainsString('Add to group ' . $g1->getName(), $body);

        //removal from a group only, without any group to add
        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $filters->selected,
            'mass_group_to_remove' => 'on',
            'group_to_remove' => $g1->getId()
        ]);

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString($expected_title, $body);
        $this->assertStringContainsString(sprintf('<input type="hidden" name="group_to_remove" value="%1$s"/>', $g1->getId()), $body);
        $this->assertStringContainsString('Remove from group ' . $g1->getName(), $body);
        $this->assertStringNotContainsString('name="group_to_add"', $body);

        //no group selected in the lists
        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $filters->selected,
            'mass_group_to_add' => 'on',
            'group_to_add' => 0,
            'mass_group_to_remove' => 'on',
            'group_to_remove' => 0
        ]);

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('No changes selected', $body);
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:mass-edit');
    }

    /**
     * Test mass change validation page without any selection in session
     */
    public function testValidateMassChangeWithoutSelection(): void
    {
        $controller = new \Galette\Controllers\Crud\MembersController($this->container);
        unset($this->session->{$controller->getFilterName($controller->getDefaultFilterName(), ['suffix' => 'masschange'])});

        $this->logSuperAdmin();
        $request = $this->createRequest('masschangeMembersReview', [], 'POST');
        $request = $request->withParsedBody(['confirm' => 1]);
        $test_response = $this->app->handle($request);

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Review mass change 0 members', $body);
        $this->assertStringContainsString('No changes selected', $body);
    }

    /**
     * Test mass change action
     */
    public function testDoMassChanges(): void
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

        //add another member
        $m3data = [
            'nom_adh'       => 'Special',
            'prenom_adh'    => 'Member',
            'login_adh'     => 'special.member',
            'fingerprint' => 'FAKER' . $this->seed
        ];
        $member_three = $this->createMember($m3data);

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($member_two->id), self::notNull($member_three->id)];
        $controller = new \Galette\Controllers\Crud\MembersController($this->container);
        $this->session->{$controller->getFilterName($controller->getDefaultFilterName(), ['suffix' => 'masschange'])} = $filters;

        $route_name = 'massstoremembers';

        //login is required to access this page
        $request = $this->createRequest($route_name, [], 'POST');
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can mass change members
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);

        //confirmation is expected
        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Mass changes has not been confirmed!']]);

        $request = $request->withParsedBody(['confirm' => 1]);
        $test_response = $this->app->handle($request);

        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Nothing to do!']]);

        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $filters->selected,
            'ville_adh' => 'Superadmin city'
        ]);
        $test_response = $this->app->handle($request);

        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['2 members has been changed successfully!']]);

        $this->assertTrue($member_three->load(self::notNull($member_three->id)));
        $this->assertSame('Superadmin city', $member_three->town);
        $this->assertTrue($member_two->load(self::notNull($member_two->id)));
        $this->assertSame('Superadmin city', $member_two->town);

        $this->login->logout();

        //member cannot access page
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

        $request = $this->createRequest($route_name, [], 'POST');
        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $filters->selected,
            'ville_adh' => 'Staff city'
        ]);
        $test_response = $this->app->handle($request);

        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['2 members has been changed successfully!']]);

        $this->login->logOut();
        //reset statut
        $this->resetStaffStatus($staff_member, $member_one);

        $this->assertTrue($member_three->load(self::notNull($member_three->id)));
        $this->assertSame('Staff city', $member_three->town);
        $this->assertTrue($member_two->load(self::notNull($member_two->id)));
        $this->assertSame('Staff city', $member_two->town);

        //set member as admin
        $adm_member = $this->getAdminMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $filters->selected,
            'ville_adh' => 'Admin city'
        ]);
        $test_response = $this->app->handle($request);

        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['2 members has been changed successfully!']]);

        $this->assertTrue($member_three->load(self::notNull($member_three->id)));
        $this->assertSame('Admin city', $member_three->town);
        $this->assertTrue($member_two->load(self::notNull($member_two->id)));
        $this->assertSame('Admin city', $member_two->town);
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:mass-edit');
        $this->login->logOut();
        //reset admin status
        $this->resetAdminStatus($adm_member);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_two]));

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($g1->getId()));
        $this->assertTrue($g1->setMembers([$member_one, $member_two]));

        //mass changes require member:mass-edit, groups managers do not have it per default
        $this->expectAuthMiddlewareRefused($this->app->handle($request));
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:mass-edit');

        //test with group manager
        $filters->selected = [self::notNull($member_two->id), self::notNull($member_three->id)];

        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $filters->selected,
            'ville_adh' => 'Group Manager City',
            'group_to_add' => $g1->getId() //to check there is no duplicated entry
        ]);

        $test_response = $this->app->handle($request);

        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['1 member has been changed successfully!']]); //only one member edited since member three is not in the group

        $this->assertTrue($member_three->load(self::notNull($member_three->id)));
        $this->assertSame('Admin city', $member_three->town);
        $this->assertTrue($member_two->load(self::notNull($member_two->id)));
        $this->assertSame('Group Manager City', $member_two->town);

        //try to mass change on an emty group
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:mass-edit');
        $this->logSuperAdmin();
        $g2 = $this->container->make(\Galette\Entity\Group::class);
        $g2->setName('Group 2');
        $this->assertTrue($g2->store());
        $filters->selected = [self::notNull($member_one->id), self::notNull($member_two->id), self::notNull($member_three->id)];

        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $filters->selected,
            'group_to_add' => $g2->getId()
        ]);

        $test_response = $this->app->handle($request);

        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['3 members has been changed successfully!']]); //only one member edited since member three is not in the group

        $this->assertTrue($g2->load(self::notNull($g2->getId())));
        $members = $g2->getMembers();
        $this->assertCount(3, $members);

        //remove members from a group, without any group to add
        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $filters->selected,
            'group_to_remove' => $g2->getId()
        ]);

        $test_response = $this->app->handle($request);

        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['3 members has been changed successfully!']]);

        //load groups again, members are cached on the instances above
        $reloaded_g2 = $this->container->make(\Galette\Entity\Group::class, ['args' => $g2->getId()]);
        $this->assertCount(0, $reloaded_g2->getMembers());
        //members are still in their other groups
        $reloaded_g1 = $this->container->make(\Galette\Entity\Group::class, ['args' => $g1->getId()]);
        $this->assertCount(2, $reloaded_g1->getMembers());

        //no group selected in the lists, nothing to do
        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => $filters->selected,
            'group_to_add' => 0,
            'group_to_remove' => 0
        ]);

        $test_response = $this->app->handle($request);

        $this->assertSame(['Location' => [$this->routeparser->urlFor('members')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Nothing to do!']]);

        $this->login->logout();
    }

    /**
     * Test mass changes leave not posted boolean dynamic fields untouched
     */
    public function testDoMassChangesKeepsDynamicBooleans(): void
    {
        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, \Galette\DynamicFields\DynamicField::BOOLEAN);
        $this->assertTrue(
            $df->store([
                'form_name'         => 'adh',
                'field_name'        => 'Volunteer',
                'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
                'field_type'        => \Galette\DynamicFields\DynamicField::BOOLEAN,
                'field_required'    => 0,
                'field_repeat'      => 1
            ]),
            implode(' ', $df->getErrors())
        );
        $bool_field = 'info_field_' . $df->getId() . '_1';

        $member_one = $this->getMemberOne();
        $this->assertTrue($member_one->check([$bool_field => '1'], [], []));
        $this->assertTrue($member_one->store());

        $this->logSuperAdmin();
        $request = $this->createRequest('massstoremembers', [], 'POST');
        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => [$member_one->id],
            'ville_adh' => 'Mass city'
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['1 member has been changed successfully!']]);

        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member_one->id, 'deps' => ['dynamics' => true]]);
        $this->assertSame('Mass city', $member->town);
        $values = $member->getDynamicFields()->getValues(self::notNull($df->getId()));
        $this->assertSame('1', (string)($values[0]['field_val'] ?? ''));

        //boolean dynamic field can still be mass unset
        $request = $request->withParsedBody([
            'confirm' => 1,
            'id' => [$member_one->id],
            $bool_field => 0
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['1 member has been changed successfully!']]);

        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member_one->id, 'deps' => ['dynamics' => true]]);
        $values = $member->getDynamicFields()->getValues(self::notNull($df->getId()));
        $this->assertSame('0', (string)($values[0]['field_val'] ?? ''));

        $this->login->logout();
    }

    /**
     * Test remove member page
     */
    public function testRemovePage(): void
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

        $route_name = 'removeMember';
        $route_arguments = ['id' => (string)$member_one->id];

        $request = $this->createRequest($route_name, $route_arguments);

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Remove member ' . $member_one->sfullname, $body);
        $this->expectOK($test_response);

        $batch_request = $this->createRequest('batch-memberslist', [], 'POST');
        $batch_request = $batch_request->withParsedBody([
            'delete' => true,
            'entries_sel' => [
                $member_one->id,
                $member_two->id
            ]
        ]);
        $test_response = $this->app->handle($batch_request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('removeMembers')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $remove_request = $this->createRequest('removeMembers');
        $test_response = $this->app->handle($remove_request);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('You are about to remove 2 members.', $body);
        $this->expectOK($test_response);

        $this->login->logout();

        //test with simple member: refused from authenticate middleware
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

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
        $this->assertStringContainsString('Remove member ' . $member_one->sfullname, $body);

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
        $this->assertStringContainsString('Remove member ' . $member_one->sfullname, $body);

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
     * Test delete member
     */
    public function testDeleteMember(): void
    {
        $member_two = $this->getMemberTwo();
        $member_one = $this->getMemberOne();

        $route_name = 'doRemoveMember';

        $request = $this->createRequest($route_name, [], 'POST');
        $request = $request->withParsedBody(['id' => [$member_one->id, $member_two->id]]);

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('members')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Removal has not been confirmed!']]);

        //make sure members still exists
        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE)
            ->where([\Galette\Entity\Adherent::PK => [$member_one->id, $member_two->id]]);
        $result = $this->zdb->execute($select);
        $this->assertCount(2, $result);

        $request = $request->withParsedBody(['id' => [$member_one->id, $member_two->id], 'confirm' => true]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('members')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);

        //make sure members no longer exists
        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE)
            ->where([\Galette\Entity\Adherent::PK => [$member_one->id, $member_two->id]]);
        $result = $this->zdb->execute($select);
        $this->assertCount(0, $result);
        $this->login->logout();

        //create members again
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        $request = $this->createRequest($route_name, [], 'POST');

        //test with simple member: refused from authenticate middleware
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        //set member as staff
        $request = $request->withParsedBody(['id' => [$member_two->id], 'confirm' => true]);
        $staff_member = $this->getStaffMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('members')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);

        //make sure member no longer exists
        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE)
            ->where([\Galette\Entity\Adherent::PK => [$member_two->id]]);
        $result = $this->zdb->execute($select);
        $this->assertCount(0, $result);
        $this->login->logout();
        //create member again
        $member_two = $this->getMemberTwo();

        $this->login->logOut();

        //reset statut
        $this->resetStaffStatus($staff_member, $member_one);

        //set member as admin
        $request = $request->withParsedBody(['id' => [$member_two->id], 'confirm' => true]);

        $adm_member = $this->getAdminMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('members')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);

        //make sure member no longer exists
        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE)
            ->where([\Galette\Entity\Adherent::PK => [$member_two->id]]);
        $result = $this->zdb->execute($select);
        $this->assertCount(0, $result);
        $this->login->logout();
        //create member again
        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());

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
     * Test a member whose given role grants more than staff: credentials, activation and removal
     */
    public function testMemberWithGivenRole(): void
    {
        $refused = '- You are not allowed to change the username, the password or the email address of this member.';
        $member_one = $this->getMemberOne();
        $member_one_id = (int)$member_one->id;
        $m2data = $this->dataAdherentTwo();
        $member_two = $this->getMemberTwo();
        $this->logSuperAdmin();
        $this->assertTrue($member_two->check(['pref_lang' => 'en_US', 'id_statut' => '1'], [], []));
        $this->assertTrue($member_two->store());
        $this->login->logout();

        $role = $this->container->make(\Galette\Access\Role::class);
        $role->setName('Webmaster');
        $role->setPermissions(['document:manage'], $this->container->get(\Galette\Access\Permissions::class));
        $this->assertTrue($role->save());
        $this->assertTrue($this->container->get(\Galette\Access\Roles::class)->give($member_one_id, $role->getId()));

        $edit = fn(array $values): \Psr\Http\Message\ResponseInterface => $this->app->handle(
            $this->createRequest('doEditMember', ['id' => (string)$member_one_id], 'POST')
                ->withParsedBody(['id_adh' => (string)$member_one_id] + $values)
        );
        $load = fn(): \Galette\Entity\Adherent => $this->container->make(
            \Galette\Entity\Adherent::class,
            ['args' => $member_one_id, 'deps' => false]
        );

        //staff members can manage documents as well
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isStaff());
        $edit(['email_adh' => 'first@example.org']);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame('first@example.org', $load()->email);

        //they cannot manage roles
        $role->setPermissions(['document:manage', 'role:manage'], $this->container->get(\Galette\Access\Permissions::class));
        $this->assertTrue($role->save());
        $this->container->get(\Galette\Access\RoleResolver::class)->reset();

        $edit(['email_adh' => 'second@example.org']);
        $this->expectLogEntry(\Analog\Analog::ERROR, $refused);
        $this->expectFlashData(['error_detected' => [$refused]]);
        $this->session->member = null;
        $this->assertSame('first@example.org', $load()->email);

        $refused = '- You are not allowed to activate or deactivate the account of ' . $load()->sfullname . '.';
        $edit(['activite_adh' => '0']);
        $this->expectLogEntry(\Analog\Analog::ERROR, $refused);
        $this->expectFlashData(['error_detected' => [$refused]]);
        $this->session->member = null;
        $this->assertTrue($load()->isActive());

        $this->app->handle(
            $this->createRequest('doRemoveMember', [], 'POST')
                ->withParsedBody(['id' => [(string)$member_one_id], 'confirm' => true])
        );
        $this->expectFlashData(['error_detected' => ['You are not allowed to remove ' . $load()->sfullname . '.']]);
        $this->assertSame($member_one_id, $load()->id);

        //other fields can still be changed
        $edit(['nom_adh' => 'Changed name']);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame('Changed name', $load()->name);
        $this->login->logout();

        //member themselves can change them
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $edit(['email_adh' => 'second@example.org']);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertSame('second@example.org', $load()->email);
        $this->login->logout();
    }

    /**
     * Test removal of a member who has more rights
     */
    public function testDeleteMemberWithMoreRights(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $simple = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'login_adh'     => 'simple.johny.doe',
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $m2data = $this->dataAdherentTwo();
        $this->logSuperAdmin();
        $this->assertTrue($member_two->check(['pref_lang' => 'en_US', 'id_statut' => '1'], [], []));
        $this->assertTrue($member_two->store());
        $this->login->logout();
        $adm_member = $this->getAdminMember($member_one);

        $count = function (int ...$ids): int {
            $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE)
                ->where([\Galette\Entity\Adherent::PK => $ids]);
            return $this->zdb->execute($select)->count();
        };
        $remove = fn(int ...$ids): \Psr\Http\Message\ResponseInterface => $this->app->handle(
            $this->createRequest('doRemoveMember', [], 'POST')
                ->withParsedBody(['id' => array_map(strval(...), $ids), 'confirm' => true])
        );
        $remove_link = fn(int $id): string => $this->routeparser->urlFor('removeMember', ['id' => (string)$id]);

        //staff member cannot remove an administrator
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isStaff());
        $this->assertFalse($this->login->isAdmin());

        $refused = ['error_detected' => ['You are not allowed to remove ' . $adm_member->sfullname . '.']];
        $test_response = $remove((int)$adm_member->id);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('members')]],
            $test_response->getHeaders()
        );
        $this->expectFlashData($refused);
        $this->assertSame(1, $count((int)$adm_member->id));

        //nobody is removed when one cannot be
        $remove((int)$simple->id, (int)$adm_member->id);
        $this->expectFlashData($refused);
        $this->assertSame(2, $count((int)$simple->id, (int)$adm_member->id));

        //action is not proposed
        $body = (string)$this->app->handle($this->createRequest('members'))->getBody();
        $this->assertStringContainsString($remove_link((int)$simple->id), $body);
        $this->assertStringNotContainsString($remove_link((int)$adm_member->id), $body);

        //simple member can be removed
        $remove((int)$simple->id);
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);
        $this->assertSame(0, $count((int)$simple->id));
        $this->login->logout();

        //administrator can remove a staff member
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());
        $remove((int)$member_two->id);
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);
        $this->assertSame(0, $count((int)$member_two->id));
        $this->login->logout();
    }

    /**
     * Test removal errors are displayed
     */
    public function testDeleteMemberErrorIsDisplayed(): void
    {
        $member = $this->getMemberOne();

        //add member as sender for a mailing
        $insert = $this->zdb->insert(\Galette\Core\MailingHistory::TABLE);
        $insert->values([
            'mailing_sender'            => $member->id,
            'mailing_sender_name'       => 'test',
            'mailing_sender_address'    => 'test@test.com',
            'mailing_subject'           => $this->seed,
            'mailing_body'              => 'a mailing',
            'mailing_date'              => '2015-01-01 00:00:00',
            'mailing_recipients'        => \Galette\Core\Galette::jsonEncode([]),
            'mailing_sent'              => true
        ]);
        $this->zdb->execute($insert);

        $this->logSuperAdmin();
        $request = $this->createRequest('doRemoveMember', [], 'POST');
        $request = $request->withParsedBody(['id' => [$member->id], 'confirm' => true]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData([
            'error_detected' => ['Cannot remove a member who still have dependencies (mailings, ...)']
        ]);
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
     * Test removing a member with attached members is refused with a message
     */
    public function testDeleteMemberWithChildren(): void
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

        $request = $this->createRequest('doRemoveMember', [], 'POST');
        $request = $request->withParsedBody(['id' => [$parent->id], 'confirm' => true]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([
            'error_detected' => ['Cannot remove the only parent of a member: detach or remove that member first']
        ]);

        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $select->where->in(\Galette\Entity\Adherent::PK, [$parent->id, $child->id]);
        $this->assertCount(2, $this->zdb->execute($select));
    }

    /**
     * Test members advanced search page
     */
    public function testAvancedSearchPage(): void
    {
        $member_one = $this->getMemberOne();

        $route_name = 'advanced-search';

        //login is required to access this page
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //super-admin can access add page
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $this->login->logout();

        //test with simple member: refused from authenticate middleware
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertFalse($this->login->isGroupManager());
        $request = $this->createRequest($route_name);

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        //set member as staff
        $staff_member = $this->getStaffMember($member_one);

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $request = $this->createRequest($route_name);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $this->login->logOut();

        //reset statut
        $this->resetStaffStatus($staff_member, $member_one);

        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Advanced search', $body);
    }

    /**
     * Test status and choices labels are displayed as text
     */
    public function testLabelsAreText(): void
    {
        $member = $this->getMemberOne();
        $this->logSuperAdmin();

        $status_table = \Galette\Entity\Status::TABLE;
        $status_pk = \Galette\Entity\Status::PK;
        $insert = $this->zdb->insert($status_table);
        $insert->values([$status_pk => 4242, 'libelle_statut' => 'A <b>bold</b> status', 'priorite_statut' => 99]);
        $this->zdb->execute($insert);
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update->set([$status_pk => 4242])->where([\Galette\Entity\Adherent::PK => $member->id]);
        $this->zdb->execute($update);

        $size = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::CHOICE,
            'Size',
            ['fixed_values' => "Small\n<b>Medium</b>"]
        );
        $this->storeDynamicValues([[self::notNull($member->id), $size, 1, '1']]);

        //columns order does not matter
        $lists_config = $this->container->get(\Galette\Entity\ListsConfig::class);
        $lists_config->load();
        $this->assertTrue($lists_config->setListFields(array_map(
            $lists_config->getField(...),
            ['id_adh', 'list_adh_name', 'list_adh_contribstatus', 'id_statut']
        )));
        $test_response = $this->app->handle($this->createRequest('members'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertMatchesRegularExpression('/<td data-col-label="Status[^"]*">\s*A &lt;b&gt;bold&lt;\/b&gt; status/', $body);
        $this->assertStringNotContainsString('<b>', $body);

        $test_response = $this->app->handle($this->createRequest('member', ['id' => (string)$member->id]));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('A &lt;b&gt;bold&lt;/b&gt; status', $body);
        $this->assertStringContainsString('&lt;b&gt;Medium&lt;/b&gt;', $body);
        $this->assertStringNotContainsString('<b>', $body);

        $test_response = $this->app->handle($this->createRequest('advanced-search'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('\\u003Cb\\u003Ebold', $body);
        $this->assertStringContainsString('\\u003Cb\\u003EMedium', $body);
        $this->assertStringNotContainsString('<b>', $body);

        $this->login->logOut();
    }

    /**
     * Test criteria on contributions need to be allowed to see contributions
     */
    public function testAdvancedSearchOnContributions(): void
    {
        $controller = new \Galette\Controllers\Crud\MembersController($this->container);
        $filter_name = $controller->getFilterName($controller::getDefaultFilterName());
        $advanced = \Galette\Filters\AdvancedMembersList::class;

        $group = $this->logGroupManager();
        $this->login->logOut();
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->assertTrue($group->setMembers([$member_one, $member_two]));
        $field = $this->createDynamicField(\Galette\DynamicFields\DynamicField::LINE, 'Contribution note', ['form_name' => 'contrib']);
        $contrib = $this->createContrib($this->getContribData());
        $this->storeDynamicValues([[(int)$contrib->id, $field, 1, 'needle']], 'contrib');
        $this->login->logOut();

        $begin = (new \Safe\DateTime('-2 years'))->format('Y-m-d');
        $end = (new \Safe\DateTime('+2 years'))->format('Y-m-d');
        $criteria = [
            ['contrib_min_amount' => '90'],
            ['contrib_max_amount' => '95'],
            ['contributions_types' => ['1']],
            ['payments_types' => ['3']],
            ['contrib_creation_date_begin' => $begin, 'contrib_creation_date_end' => $end],
            ['contrib_begin_date_begin' => $begin],
            ['contrib_end_date_end' => $end],
            ['cds_' . $field => 'needle'],
            ['membership_period_begin' => $begin, 'membership_period_end' => $end],
            ['first_membership_date_begin' => $begin, 'first_membership_date_end' => $end],
        ];
        $inputs = [
            'name="contrib_min_amount"',
            'name="contributions_types[]"',
            'name="payments_types[]"',
            'name="contrib_creation_date_begin"',
            'name="cds_' . $field . '"',
            'name="membership_period_begin"',
            'name="first_membership_date_begin"',
        ];

        $list = function (): array {
            $test_response = $this->app->handle($this->createRequest('members'));
            $this->assertSame(200, $test_response->getStatusCode());
            preg_match_all('/id="member_checkbox_(\d+)"/', (string)$test_response->getBody(), $matches);
            return array_map(intval(...), $matches[1]);
        };
        $search = function (array $post) use ($list, $filter_name): array {
            unset($this->session->$filter_name);
            $request = $this->createRequest('filter-memberslist', [], 'POST')
                ->withParsedBody(['advanced_filtering' => '1'] + $post);
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('members')]],
                $this->app->handle($request)->getHeaders()
            );
            return $list();
        };
        $check = function (bool $allowed) use ($criteria, $inputs, $search, $member_two): void {
            foreach ($criteria as $post) {
                $this->assertSame($allowed ? [$member_two->id] : [], $search($post), json_encode($post));
            }
            $test_response = $this->app->handle($this->createRequest('advanced-search'));
            $this->assertSame(200, $test_response->getStatusCode());
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString('name="due_date_begin"', $body);
            $this->assertStringContainsString('id="fs_sortable"', $body);
            foreach ($inputs as $input) {
                $this->assertSame($allowed, str_contains($body, $input), $input);
            }
        };

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        //group managers do not see contributions by default
        $check(false);

        //criteria they can use still apply
        $free = fn(string $name): array => [
            'free_field' => ['nom_adh'],
            'free_text' => [$name],
            'free_type' => ['0'],
            'free_logical_operator' => [(string)$advanced::OP_AND],
            'free_query_operator' => [(string)$advanced::OP_EQUALS]
        ];
        $this->assertSame([$member_two->id], $search($free('Hoarau')));
        $this->assertSame([], $search($free('Hoarau') + ['contrib_min_amount' => '1']));

        //submitting the form again forgets them all
        $request = $this->createRequest('filter-memberslist', [], 'POST')
            ->withParsedBody(['advanced_filtering' => '1']);
        $this->app->handle($request);
        $this->assertFalse($this->session->$filter_name->withinContributions());
        $this->assertCount(2, $list());

        //as from a saved search
        $filters = new $advanced($this->preferences);
        $filters->contributions_types = [1];
        $this->session->$filter_name = $filters;
        $this->assertSame([], $list());

        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'contribution:read');
        $check(true);
        $this->login->logOut();

        //administrators see contributions, whatever group managers can do
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:read');
        $this->logSuperAdmin();
        $check(true);
        $this->login->logOut();
        unset($this->session->$filter_name);

        //nothing is restricted when nobody is logged in, as from cron
        $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
        $this->assertCount(1, $members->getList());
    }

    /**
     * Test criteria on contributions only match members of the groups contributions can be read on
     */
    public function testAdvancedSearchOnSomeGroupsContributions(): void
    {
        $readable = $this->logGroupManager();
        $this->login->logOut();
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->createContrib($this->getContribData());
        $member_three = $this->createMember([
            'nom_adh' => 'Other',
            'prenom_adh' => 'Group',
            'login_adh' => 'other.group',
            'fingerprint' => 'FAKER' . $this->seed
        ]);
        $this->createContrib($this->getContribData());

        $other = $this->container->make(\Galette\Entity\Group::class);
        $other->setName('Contributions are not readable');
        $this->assertTrue($other->store());
        $this->assertTrue($other->setManagers([$member_one]));
        $this->assertTrue($other->setMembers([$member_three]));
        $this->assertTrue($readable->setMembers([$member_two]));

        $insert = $this->zdb->insert(\Galette\Access\Roles::TABLE);
        $insert->values(['name' => 'Contributions reader']);
        $this->zdb->execute($insert);
        $role_id = (int)$this->zdb->getLastGeneratedValue($this->container->make(\Galette\Access\Role::class));
        $insert = $this->zdb->insert(\Galette\Access\Roles::PERMISSIONS_TABLE);
        $insert->values([\Galette\Access\Roles::PK => $role_id, 'permission' => 'contribution:read']);
        $this->zdb->execute($insert);
        $roles = $this->container->get(\Galette\Access\Roles::class);
        $this->assertTrue($roles->give((int)$member_one->id, $role_id, (int)$readable->getId()));
        $this->container->get(\Galette\Access\RoleResolver::class)->reset();
        $this->login->logOut();

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $list = function (\Galette\Filters\AdvancedMembersList $filters): array {
            $members = $this->container->make(\Galette\Repository\Members::class, ['filters' => $filters]);
            $ids = array_map(
                fn(\Galette\Entity\Adherent $member): int => (int)$member->id,
                $members->getVisibleMembersList(as_members: true)
            );
            sort($ids);
            return $ids;
        };

        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $this->assertSame([$member_one->id, $member_two->id, $member_three->id], $list($filters));
        $filters->contrib_min_amount = 1.0;
        $this->assertSame([$member_two->id], $list($filters));
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->membership_period_begin = (new \Safe\DateTime('-2 years'))->format('Y-m-d');
        $this->assertSame([$member_two->id], $list($filters));
        $this->login->logOut();
    }

    /**
     * Test disabled fields are well handled
     */
    public function testDisabledFields(): void
    {
        $this->logSuperAdmin();
        $fc = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $orig_fields = $fc->getCategorizedFields();
        $fields = [];
        foreach ($orig_fields as $fieldset) {
            foreach ($fieldset as $field) {
                $fields[] = $field['field_id'];
            }
        }

        $route_name = 'addMember';
        $request = $this->createRequest($route_name);

        $excluded = [
            'id_adh',
            'fingerprint',
            'parent_id'
        ];

        $expected_defaults = $this->adh->getDefaultValues();

        $counter = 0;
        foreach ($fields as $key => $field) {
            if (in_array($field, $excluded)) {
                continue;
            }

            //change data
            $counter++;
            $data = $this->dataAdherentOne();
            $data['email_adh'] = sprintf('mail%1$s@domain.com', $counter);
            $data['login_adh'] = sprintf('login%1$s', $counter);

            //unset each field to be sure disabled fields are well handled
            $current_fields = $fields;
            unset($current_fields[$key]);
            unset($data[$field]);

            $fc = $this->container->get(\Galette\Entity\FieldsConfig::class);
            $fc->setFields($this->hideField($orig_fields, $field));

            $test_response = $this->app->handle($request);
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringNotContainsString(
                'name="' . $field . '"',
                $body,
                sprintf('Field %s is present in form', $field)
            );

            $adh = $this->container->make(\Galette\Entity\Adherent::class);
            $this->assertTrue($adh->check($data, [], []));
            $this->assertTrue($adh->store());

            $this->assertTrue($adh->load(self::notNull($adh->id)));
            $this->checkDisabledFieldValue($adh, $field, $expected_defaults);
        }

        //reset
        $fc->setFields($orig_fields);

        $this->login->logOut();
    }

    /**
     * Get fields configuration with one field hidden to everyone
     *
     * @param array<int, array<int, array<string, mixed>>> $orig_fields Categorized fields
     * @param string                                       $field       Field to hide
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function hideField(array $orig_fields, string $field): array
    {
        $categorized_fields = $orig_fields;
        foreach ($orig_fields as $fieldset_key => $fieldset) {
            foreach ($fieldset as $entry_key => $entry) {
                if ($entry['field_id'] == $field) {
                    $categorized_fields[$fieldset_key][$entry_key]['visible'] = \Galette\Entity\FieldsConfig::NOBODY;
                }
            }
        }
        return $categorized_fields;
    }

    /**
     * Check value of a member field stored while disabled
     *
     * @param \Galette\Entity\Adherent $adh               Stored member
     * @param string                   $field             Disabled field
     * @param array<string, mixed>     $expected_defaults Default values
     */
    private function checkDisabledFieldValue(\Galette\Entity\Adherent $adh, string $field, array $expected_defaults): void
    {
        if ($field === 'login_adh' || $field == 'mdp_adh') {
            //login and password are mandatory, they takes an automatic value if not set
            $this->assertNotEmpty($adh->login);
            return;
        }

        if ($field === 'photo') {
            //picture is stored apart
            $this->assertFalse($adh->hasPicture());
            return;
        }

        //check for expected default values
        $propname = $this->members_fields[$field]['propname'];
        if (!isset($expected_defaults[$propname])) {
            return;
        }

        $this->assertSame($expected_defaults[$propname], $adh->$propname, 'Disabled field ' . $field);
        if (in_array($propname, array_keys($adh->getDeprecatedProperties()))) {
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                sprintf(
                    'Calling property "%1$s" directly is discouraged.',
                    $propname,
                )
            );
        }
    }

    /**
     * Configure picture field
     *
     * @param int  $visible  Visibility
     * @param bool $required Is picture required
     */
    private function setPhotoField(int $visible, bool $required): void
    {
        $fc = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $fields = $fc->getCategorizedFields();
        foreach ($fields as &$fieldset) {
            foreach ($fieldset as &$field) {
                if ($field['field_id'] === 'photo') {
                    $field['visible'] = $visible;
                    $field['required'] = $required;
                }
            }
        }
        $this->assertTrue($fc->setFields($fields));
    }

    /**
     * Get an uploaded picture
     */
    private function getUploadedPhoto(): \Slim\Psr7\UploadedFile
    {
        copy(GALETTE_TESTS_PATH . '/fixtures/galette_pro.png', sys_get_temp_dir() . '/galette_pro.png');
        return new \Slim\Psr7\UploadedFile(
            fileNameOrStream: sys_get_temp_dir() . '/galette_pro.png',
            name: 'galette_pro.png',
            type: 'image/png',
            size: filesize(sys_get_temp_dir() . '/galette_pro.png'),
            error: UPLOAD_ERR_OK
        );
    }

    /**
     * Test required member picture
     */
    public function testRequiredPhoto(): void
    {
        $member_one = $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $mdata['id_adh'] = $member_one->id;
        $photo = GALETTE_PHOTOS_PATH . '/' . $member_one->id . '.png';
        $this->assertFalse($member_one->hasPicture());

        $route_name = 'doEditMember';
        $route_arguments = ['id' => (string)$member_one->id];
        $edit_url = $this->routeparser->urlFor('editMember', $route_arguments);
        $show_url = $this->routeparser->urlFor('member', $route_arguments);
        $missing = ['- Mandatory field <a href="#photo_new">Picture</a> empty.'];

        $this->logSuperAdmin();
        $this->setPhotoField(\Galette\Entity\FieldsConfig::USER_WRITE, required: true);

        //no picture sent
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody($mdata);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$edit_url]], $test_response->getHeaders());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a member');
        $this->expectFlashData(['error_detected' => $missing]);
        $this->assertFileDoesNotExist($photo);

        //picture sent
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody($mdata);
        $request = $request->withUploadedFiles(['photo' => $this->getUploadedPhoto()]);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$show_url]], $test_response->getHeaders());
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertFileExists($photo);

        //picture is kept on its own
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody($mdata);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$show_url]], $test_response->getHeaders());
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertFileExists($photo);

        //picture cannot be deleted
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody($mdata + ['del_photo' => '1']);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$edit_url]], $test_response->getHeaders());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a member');
        $this->expectFlashData(['error_detected' => $missing]);
        $this->assertFileExists($photo);

        //picture can be replaced
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody($mdata + ['del_photo' => '1']);
        $request = $request->withUploadedFiles(['photo' => $this->getUploadedPhoto()]);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$show_url]], $test_response->getHeaders());
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertFileExists($photo);

        $this->setPhotoField(\Galette\Entity\FieldsConfig::USER_WRITE, required: false);
        $this->assertTrue((new \Galette\Core\Picture($member_one->id))->delete());
        $this->login->logout();
    }

    /**
     * Test member picture follows its field visibility
     */
    public function testPhotoVisibility(): void
    {
        $member_one = $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $mdata['id_adh'] = $member_one->id;

        $fakedata = new \Galette\Util\FakeData();
        $this->assertTrue($fakedata->addPhoto($member_one));
        $this->assertTrue($member_one->hasPicture());
        $photo = (new \Galette\Core\Picture($member_one->id))->getPath(\Galette\Core\PictureSize::Thumb);

        $route_arguments = ['id' => (string)$member_one->id];
        $this->logSuperAdmin();

        //shown per default
        $test_response = $this->app->handle($this->createRequest('member', $route_arguments));
        $this->expectOK($test_response);
        $this->assertStringContainsString('id="photo_adh"', (string)$test_response->getBody());

        $this->setPhotoField(\Galette\Entity\FieldsConfig::NOBODY, required: false);

        $test_response = $this->app->handle($this->createRequest('member', $route_arguments));
        $this->expectOK($test_response);
        $this->assertStringNotContainsString('id="photo_adh"', (string)$test_response->getBody());

        $test_response = $this->app->handle($this->createRequest('editMember', $route_arguments));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('id="photo_adh"', $body);
        $this->assertStringNotContainsString('name="photo"', $body);

        //picture cannot be changed
        $request = $this->createRequest('doEditMember', $route_arguments, 'POST');
        $request = $request->withParsedBody($mdata + ['del_photo' => '1']);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('member', $route_arguments)]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertFileExists($photo);

        //nor sent, out of public pages
        $this->preferences->pref_bool_publicpages = false;
        $this->assertTrue($this->preferences->store());
        $test_response = $this->app->handle($this->createRequest('photo', $route_arguments));
        $this->assertNotSame(file_get_contents($photo), (string)$test_response->getBody());

        $this->setPhotoField(\Galette\Entity\FieldsConfig::USER_WRITE, required: false);

        $test_response = $this->app->handle($this->createRequest('photo', $route_arguments));
        $this->assertSame(file_get_contents($photo), (string)$test_response->getBody());

        $this->preferences->pref_bool_publicpages = true;
        $this->assertTrue($this->preferences->store());

        $this->assertTrue((new \Galette\Core\Picture($member_one->id))->delete());
        $this->login->logout();
    }

    /**
     * Test public gallery shows pictures whatever the picture field visibility
     *
     * Gallery follows its own preferences and members consent; the field visibility
     * only applies to member card and form.
     */
    public function testPhotoInPublicGallery(): void
    {
        $member_one = $this->createMember(['bool_exempt_adh' => true] + $this->dataAdherentOne());
        $this->assertTrue($member_one->appearsInMembersList());

        $fakedata = new \Galette\Util\FakeData();
        $this->assertTrue($fakedata->addPhoto($member_one));
        $photo = (new \Galette\Core\Picture($member_one->id))->getPath(\Galette\Core\PictureSize::Thumb);
        $route_arguments = ['id' => (string)$member_one->id];

        $gallery_visibility = $this->preferences->pref_publicpages_visibility_membersgallery;
        $this->preferences->pref_publicpages_visibility_membersgallery = \Galette\Enums\PublicPageVisibility::Everyone->value;
        $this->assertTrue($this->preferences->store());

        foreach ([\Galette\Entity\FieldsConfig::STAFF, \Galette\Entity\FieldsConfig::NOBODY] as $visible) {
            $this->setPhotoField($visible, required: false);
            $test_response = $this->app->handle($this->createRequest('photo', $route_arguments));
            $this->assertSame(file_get_contents($photo), (string)$test_response->getBody());
        }

        $this->setPhotoField(\Galette\Entity\FieldsConfig::USER_WRITE, required: false);
        $this->preferences->pref_publicpages_visibility_membersgallery = $gallery_visibility;
        $this->assertTrue($this->preferences->store());
        $this->assertTrue((new \Galette\Core\Picture($member_one->id))->delete());
    }

    /**
     * Test pages offer a picture twice as large to high density screens, and
     * member page the stored picture when it is larger than the displayed one
     */
    public function testPhotoSizesOffered(): void
    {
        $member_one = $this->createMember(['bool_exempt_adh' => true] + $this->dataAdherentOne());
        $id = (string)$member_one->id;
        $larger = 'srcset="' . $this->routeparser->urlFor('photo', ['id' => $id, 'size' => 'thumb2x']) . ' 2x"';
        $stored = '<a href="' . $this->routeparser->urlFor('photo', ['id' => $id, 'size' => 'full']) . '" class="image fullimage"';
        $picture = new \Galette\Core\Picture($member_one->id);

        $gallery_visibility = $this->preferences->pref_publicpages_visibility_membersgallery;
        $this->preferences->pref_publicpages_visibility_membersgallery = \Galette\Enums\PublicPageVisibility::Everyone->value;
        $this->assertTrue($this->preferences->store());

        try {
            //800x400
            $this->assertTrue((new \Galette\Util\FakeData())->addPhoto($member_one));

            //stored picture is not offered to gallery visitors
            $body = (string)$this->app->handle($this->createRequest('publicMembersGallery'))->getBody();
            $this->assertStringContainsString($larger, $body);
            $this->assertStringNotContainsString('fullimage', $body);

            $this->logSuperAdmin();
            $body = (string)$this->app->handle($this->createRequest('member', ['id' => $id]))->getBody();
            $this->assertStringContainsString($larger, $body);
            $this->assertStringContainsString($stored, $body);
            $this->assertStringContainsString('width="200"', $body);
            $this->assertStringContainsString('height="100"', $body);
            $this->login->logOut();

            //nor to members who see the page without being sent the stored picture
            $manager = $this->getMemberTwo();
            $group = $this->container->make(\Galette\Entity\Group::class);
            $group->setName('Photo viewers');
            $this->assertTrue($group->store());
            $this->assertTrue($group->setManagers([$manager]));
            $this->assertTrue($group->setMembers([$member_one]));
            $mdata = $this->dataAdherentTwo();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $this->assertFalse($member_one->canShowPhoto($this->login));
            $response = $this->app->handle($this->createRequest('member', ['id' => $id]));
            $this->expectOK($response);
            $body = (string)$response->getBody();
            $this->assertStringContainsString('id="photo_adh"', $body);
            $this->assertStringNotContainsString('fullimage', $body);
            $this->login->logOut();

            $this->logSuperAdmin();
            $this->assertTrue($member_one->canShowPhoto($this->login));

            //a picture that is not stored larger than it is displayed cannot be enlarged
            $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.png';
            imagepng(imagecreatetruecolor(150, 100), $source);
            $this->assertTrue($picture->storeFile(new \Slim\Psr7\UploadedFile(
                fileNameOrStream: $source,
                name: 'photo.png',
                size: filesize($source),
                error: UPLOAD_ERR_OK
            )));
            $body = (string)$this->app->handle($this->createRequest('member', ['id' => $id]))->getBody();
            $this->assertStringContainsString($larger, $body);
            $this->assertStringContainsString('id="photo_adh"', $body);
            $this->assertStringNotContainsString('fullimage', $body);
            $this->assertStringContainsString('width="150"', $body);
            $this->login->logOut();
        } finally {
            $this->preferences->pref_publicpages_visibility_membersgallery = $gallery_visibility;
            $this->assertTrue($this->preferences->store());
            $this->assertTrue($picture->delete());
        }
    }

    /**
     * Test members removal is checked against each member, for a role given on a group
     */
    public function testDeleteMemberWithGroupRole(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        $this->logSuperAdmin();
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Removal group');
        $this->assertTrue($group->store());
        $this->assertTrue($group->setMembers([$member_two]));
        $this->login->logOut();

        //member one can remove members of the group only
        $insert = $this->zdb->insert(\Galette\Access\Roles::TABLE);
        $insert->values(['name' => 'Remover']);
        $this->zdb->execute($insert);
        $role = (int)$this->zdb->getLastGeneratedValue(new \Galette\Access\Roles($this->zdb, new \Galette\Access\Permissions()));
        $insert = $this->zdb->insert(\Galette\Access\Roles::PERMISSIONS_TABLE);
        $insert->values([\Galette\Access\Roles::PK => $role, 'permission' => 'member:delete']);
        $this->zdb->execute($insert);
        $insert = $this->zdb->insert(\Galette\Access\Roles::MEMBERS_TABLE);
        $insert->values(['id_adh' => $member_one->id, \Galette\Access\Roles::PK => $role, 'id_group' => $group->getId()]);
        $this->zdb->execute($insert);

        $previous = $this->container->get(\Galette\Access\AccessControl::class);
        $this->container->set(
            \Galette\Access\AccessControl::class,
            new \Galette\Access\AccessControl(
                new \Galette\Access\Permissions(),
                new \Galette\Access\RoleResolver($this->zdb),
                $this->login
            )
        );
        try {
            $mdata = $this->dataAdherentOne();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $this->assertFalse($this->login->isStaff());

            //confirmation page does not disclose name of a member out of reach
            $test_response = $this->app->handle(
                $this->createRequest('removeMember', ['id' => (string)$member_one->id])
            );
            $this->expectOK($test_response);
            $this->assertStringNotContainsString($member_one->sfullname, (string)$test_response->getBody());

            //own card is not part of the group
            $request = $this->createRequest('doRemoveMember', [], 'POST')
                ->withParsedBody(['id' => [$member_two->id, $member_one->id], 'confirm' => true]);
            $test_response = $this->app->handle($request);
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                'Trying to remove member #' . $member_one->id . ' without appropriate ACLs'
            );
            $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE)
                ->where([\Galette\Entity\Adherent::PK => [$member_one->id, $member_two->id]]);
            $this->assertCount(2, $this->zdb->execute($select));

            $request = $request->withParsedBody(['id' => [$member_two->id], 'confirm' => true]);
            $test_response = $this->app->handle($request);
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);
            $this->assertCount(1, $this->zdb->execute($select));
        } finally {
            $this->container->set(\Galette\Access\AccessControl::class, $previous);
            $this->login->logOut();
        }
    }
}
