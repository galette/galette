<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Tests\GaletteRoutingTestCase;

/**
 * PDF controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PdfController extends GaletteRoutingTestCase
{
    protected int $seed = 58144569971203;
    private string $is_pdf_regexp = '/^%PDF-\d\.\d/';

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->adh = $this->container->make(\Galette\Entity\Adherent::class);
    }

    /**
     * Test store models
     */
    public function testStoreModels(): void
    {
        $model = $this->container->make(\Galette\Entity\PdfInvoice::class);
        $this->assertSame('_T("Invoice") {CONTRIBUTION_YEAR}-{CONTRIBUTION_ID}', $model->title);

        $route_name = 'storePdfModels';
        $route_arguments = [];
        $request = $this->createRequest(
            route_name: $route_name,
            route_args: $route_arguments,
            method: 'POST',
            content_type: 'application/json'
        );
        $request = $request->withParsedBody(
            [
                'store' => true,
                'models_id' => \Galette\Entity\PdfModel::INVOICE_MODEL,
                'model_type' => \Galette\Entity\PdfModel::INVOICE_MODEL,
                'model_title' => 'DaTitle'
            ]
        );

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('pdfModels', ['id' => (string)$model->id])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(
            [
                'success_detected' => [
                    'Model has been successfully stored!'
                ]
            ]
        );

        $model = $this->container->make(\Galette\Entity\PdfInvoice::class);
        $this->assertSame('DaTitle', $model->title);
    }

    /**
     * Test display models
     */
    public function testDisplayModels(): void
    {
        $route_name = 'pdfModels';
        $route_arguments = [];
        $request = $this->createRequest($route_name, $route_arguments);

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame([], $test_response->getHeaders());
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            'PDF models',
            $body
        );
    }

    /**
     * Test membersCards
     */
    public function testMembersCards(): void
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
        $this->login->logOut();

        $route_name = 'pdf-members-cards';
        $route_arguments = [\Galette\Entity\Adherent::PK => (string)$member_one->id];

        $request = $this->createRequest($route_name, $route_arguments);

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with another simple member
        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => ['/member/me']], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(
            [
                'error_detected' => [
                    'You do not have permission for requested URL.'
                ]
            ]
        );
        $this->login->logout();

        //test no selection
        $this->logSuperAdmin();
        $test_request = $this->createRequest($route_name, []);
        $test_response = $this->app->handle($test_request);
        $this->assertSame(['Location' => ['/members']], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(
            [
                'error_detected' => [
                    'No member was selected, please check at least one name.'
                ]
            ]
        );
        $this->login->logout();

        //test with expected simple member
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        //member is not up-to-date, he cannot see his card
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => ['/']], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Member ' . $member_one->id . ' is not up to date; cannot get his PDF member card');

        //make member up-to-date
        $this->login->logout();
        $this->logSuperAdmin();
        $this->createContribution();
        $this->login->logout();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        //members cannot print their own card when preferences do not allow it
        $this->preferences->pref_card_self = false;
        try {
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => ['/member/me']], $test_response->getHeaders());
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(
                [
                    'error_detected' => [
                        'You do not have permission for requested URL.'
                    ]
                ]
            );
        } finally {
            $this->preferences->pref_card_self = true;
        }

        $test_response = $this->app->handle($request);
        $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody());

        $expected_headers = [
            'Content-type' => ['application/pdf'],
            'Content-Disposition' => ['attachment;filename="cards.pdf"']
        ];
        $this->expectOK($test_response, $expected_headers);
    }

    /**
     * Test filtered membersCards
     */
    public function testFilteredMembersCards(): void
    {
        $member_one = $this->getMemberOne();

        $route_name = 'pdf-members-cards';
        $route_arguments = [\Galette\Entity\Adherent::PK => (string)$member_one->id];
        $request = $this->createRequest($route_name, $route_arguments);

        //test logged-in as superadmin
        $this->logSuperAdmin();

        //test with filters
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($this->adh->id)];
        $controller = new \Galette\Controllers\PdfController($this->container);
        $this->session->{$controller->getFilterName('members')} = $filters;

        $test_response = $this->app->handle($request);
        $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody());

        unset($this->session->{$controller->getFilterName('members')});
        $expected_headers = [
            'Content-type' => ['application/pdf'],
            'Content-Disposition' => ['attachment;filename="cards.pdf"']
        ];
        $this->expectOK($test_response, $expected_headers);
    }

    /**
     * Test membersLabels
     */
    public function testMembersLabels(): void
    {
        $controller = new \Galette\Controllers\PdfController($this->container);
        unset($this->session->{$controller->getFilterName('members')});
        $member_one = $this->getMemberOne();

        $route_name = 'pdf-members-labels';
        $route_arguments = [\Galette\Entity\Adherent::PK => (string)$member_one->id];
        $request = $this->createRequest($route_name, $route_arguments);

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        $this->logSuperAdmin();
        //non member selected
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => ['/members']], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(
            [
                'error_detected' => [
                    'No member was selected, please check at least one name.'
                ]
            ]
        );

        //add selected member to filters
        $test_response = null;
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($this->adh->id)];
        $this->session->{$controller->getFilterName('members')} = $filters;

        $test_response = $this->app->handle($request);
        $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody());

        $expected_headers = [
            'Content-type' => ['application/pdf'],
            'Content-Disposition' => ['attachment;filename="labels_print_filename.pdf"']
        ];
        $this->expectOK($test_response, $expected_headers);
        unset($this->session->{$controller->getFilterName('members')});
    }

    /**
     * Test filtered membersLabels
     */
    public function testFilteredMembersLabels(): void
    {
        $controller = new \Galette\Controllers\PdfController($this->container);
        unset($this->session->{$controller->getFilterName('members')});
        $this->getMemberOne();

        $route_name = 'pdf-members-labels';
        $route_arguments = [];
        $request = $this->createRequest($route_name, $route_arguments, 'POST');

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test again from filters
        $this->logSuperAdmin();
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($this->adh->id)];
        $this->session->{$controller->getFilterName('members')} = $filters;

        $test_response = $this->app->handle($request);
        $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody());

        $expected_headers = [
            'Content-type' => ['application/pdf'],
            'Content-Disposition' => ['attachment;filename="labels_print_filename.pdf"']
        ];
        $this->expectOK($test_response, $expected_headers);
    }

    /**
     * Test a print grant is enough to print a member card, without edit permission
     */
    public function testMemberCardFromPrintGrant(): void
    {
        $this->grantToRole(\Galette\Access\Roles::MEMBER, ['member:read', 'member:print']);
        $this->preferences->pref_card_self = false;
        try {
            $member_one = $this->getMemberOne();
            $this->getMemberTwo();

            $mdata = $this->dataAdherentTwo();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            //member two speaks Catalan
            $this->i18n->changeLanguage('en_US');
            $this->assertFalse($member_one->canEdit($this->login));

            //link is disabled, member one is not up-to-date
            $test_response = $this->app->handle($this->createRequest('member', ['id' => (string)$member_one->id]));
            $this->expectOK($test_response);
            $this->assertStringContainsString('Generate Member Card', (string)$test_response->getBody());

            $test_response = $this->app->handle(
                $this->createRequest('pdf-members-cards', [\Galette\Entity\Adherent::PK => (string)$member_one->id])
            );
            $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody());
            $this->expectOK(
                $test_response,
                [
                    'Content-type' => ['application/pdf'],
                    'Content-Disposition' => ['attachment;filename="cards.pdf"']
                ]
            );
        } finally {
            $this->preferences->pref_card_self = true;
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, ['member:read', 'member:print']);
            $this->login->logOut();
        }
    }

    /**
     * Test groups PDF lists groups export is granted on by a role, for members who do not manage them
     */
    public function testGroupsPdfFromRole(): void
    {
        $this->grantToRole(\Galette\Access\Roles::MEMBER, ['group:read', 'group:export']);
        try {
            $this->logSuperAdmin();
            $group = $this->container->make(\Galette\Entity\Group::class);
            $group->setName('Exported from a role');
            $this->assertTrue($group->store());
            $this->getMemberTwo();
            $this->login->logOut();

            $mdata = $this->dataAdherentTwo();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            //member two speaks Catalan
            $this->i18n->changeLanguage('en_US');
            $this->assertFalse($this->login->isGroupManager());

            $test_response = $this->app->handle($this->createRequest('pdf_groups', ['id' => (string)$group->getId()]));
            $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody());
            $this->expectOK(
                $test_response,
                [
                    'Content-type' => ['application/pdf'],
                    'Content-Disposition' => ['attachment;filename="groups_list.pdf"']
                ]
            );
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, ['group:read', 'group:export']);
            $this->login->logOut();
        }
    }

    /**
     * Test groups PDF does not need groups to be readable, export is enough
     */
    public function testGroupsPdfFromExportOnly(): void
    {
        $this->grantToRole(\Galette\Access\Roles::MEMBER, ['group:export']);
        try {
            $this->logSuperAdmin();
            $group = $this->container->make(\Galette\Entity\Group::class);
            $group->setName('Exported without reading');
            $this->assertTrue($group->store());
            $this->getMemberTwo();
            $this->login->logOut();

            $mdata = $this->dataAdherentTwo();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            //member two speaks Catalan
            $this->i18n->changeLanguage('en_US');
            $this->assertFalse($this->login->isGroupManager());

            $test_response = $this->app->handle($this->createRequest('pdf_groups', ['id' => (string)$group->getId()]));
            $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody());
            $this->expectOK(
                $test_response,
                [
                    'Content-type' => ['application/pdf'],
                    'Content-Disposition' => ['attachment;filename="groups_list.pdf"']
                ]
            );
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, ['group:export']);
            $this->login->logOut();
        }
    }

    /**
     * Test reading every member does not widen printing, granted on some groups only
     */
    public function testMembersPdfPrintScope(): void
    {
        $controller = new \Galette\Controllers\PdfController($this->container);
        $this->grantToRole(\Galette\Access\Roles::MEMBER, ['member:read', 'group:read']);
        try {
            $this->logGroupManager();
            $member_two = $this->getMemberTwo();

            $filters = new \Galette\Filters\MembersList($this->preferences);
            $filters->selected = [self::notNull($member_two->id)];
            $this->session->{$controller->getFilterName('members')} = $filters;

            foreach (['pdf-members-cards', 'pdf-members-labels'] as $route_name) {
                $request = $this->createRequest($route_name, []);
                $test_response = $this->app->handle($request);
                $this->assertSame(['Location' => ['/members']], $test_response->getHeaders(), $route_name);
                $this->expectFlashData(
                    [
                        'error_detected' => [
                            'Unable to get members list.'
                        ]
                    ]
                );
                $this->expectLogEntry(\Analog\Analog::WARNING, 'requested 1 member(s), only 0 are accessible or exist.');
                $this->expectLogEntry(\Analog\Analog::ERROR, 'An error has occurred, unable to get members list.');
            }

            //groups export, on a group that is not managed
            $this->login->logOut();
            $this->logSuperAdmin();
            $group = $this->container->make(\Galette\Entity\Group::class);
            $group->setName('Not managed by member one');
            $this->assertTrue($group->store());
            $this->login->logOut();
            $mdata = $this->dataAdherentOne();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

            $request = $this->createRequest('pdf_groups', ['id' => (string)$group->getId()]);
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => ['/groups']], $test_response->getHeaders());
            $this->expectFlashData(
                [
                    'error_detected' => [
                        'Unable to get groups list.'
                    ]
                ]
            );
            $this->expectLogEntry(\Analog\Analog::ERROR, 'An error has occurred, unable to get groups list.');
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, ['member:read', 'group:read']);
            $this->login->logOut();
        }
    }

    /**
     * Test group managers cannot get PDF of members they do not manage
     */
    public function testMembersPdfGroupManagerScope(): void
    {
        $controller = new \Galette\Controllers\PdfController($this->container);
        $this->logGroupManager();
        $member_two = $this->getMemberTwo();

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($member_two->id)];
        $this->session->{$controller->getFilterName('members')} = $filters;

        foreach (['pdf-members-cards', 'pdf-members-labels'] as $route_name) {
            $request = $this->createRequest($route_name, []);
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => ['/members']], $test_response->getHeaders(), $route_name);
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(
                [
                    'error_detected' => [
                        'Unable to get members list.'
                    ]
                ]
            );
            $this->expectLogEntry(\Analog\Analog::WARNING, 'requested 1 member(s), only 0 are accessible or exist.');
            $this->expectLogEntry(\Analog\Analog::ERROR, 'An error has occurred, unable to get members list.');
        }

        //an arbitrary session entry is not used
        $this->session->not_a_filter = 'whatever';
        $request = $this->createRequest('pdf-members-labels', []);
        $request = $request->withQueryParams(['session_var' => 'not_a_filter']);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => ['/members']], $test_response->getHeaders());
        $this->expectFlashData(
            [
                'error_detected' => [
                    'Unable to get members list.'
                ]
            ]
        );
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Session entry "not_a_filter" is not a Galette\Filters\MembersList, ignored.');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'requested 1 member(s), only 0 are accessible or exist.');
        $this->expectLogEntry(\Analog\Analog::ERROR, 'An error has occurred, unable to get members list.');
        unset($this->session->not_a_filter);

        //attendance sheet
        $request = $this->createRequest(
            route_name: 'attendance_sheet',
            route_args: [],
            method: 'POST',
            content_type: 'application/json'
        );
        $request = $request->withParsedBody(['selection' => [$member_two->id]]);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => ['/members']], $test_response->getHeaders());
        $this->expectFlashData(
            [
                'error_detected' => [
                    'No member selected to generate attendance sheet'
                ]
            ]
        );
        $this->expectLogEntry(\Analog\Analog::WARNING, 'requested 1 member(s), only 0 are accessible or exist.');

        //exports disabled for group managers
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, ['member:export', 'member:print', 'group:export']);
        $requests = [
            $this->createRequest('pdf-members-cards', []),
            $this->createRequest('pdf-members-labels', []),
            $this->createRequest(route_name: 'attendance_sheet', route_args: [], method: 'POST'),
            $this->createRequest(route_name: 'attendance_sheet_details', route_args: [], method: 'POST'),
            $this->createRequest('pdf_groups', []),
        ];
        foreach ($requests as $request) {
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => ['/']], $test_response->getHeaders());
            $this->expectFlashData(
                [
                    'error_detected' => [
                        'You do not have permission for requested URL.'
                    ]
                ]
            );
        }
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['member:export', 'member:print', 'group:export']);

        unset($this->session->{$controller->getFilterName('members')});
        $this->login->logOut();
    }

    /**
     * Test values of fields group managers cannot see are not printed for them
     */
    public function testHiddenValuesForGroupManagers(): void
    {
        $group = $this->logGroupManager();
        $this->login->logOut();
        $this->logSuperAdmin();
        $values = [
            'num_adh' => 'HIDDENNUMBER',
            'pseudo_adh' => 'hiddennick',
            'email_adh' => 'hidden.email@galette.eu',
            'prof_adh' => 'Hidden job',
            'cp_adh' => '98765',
            'ville_adh' => 'Hiddentown',
            'tel_adh' => '0102030405',
            'gsm_adh' => '0607080910',
            'adresse_adh' => 'Hidden street'
        ];
        $member = $this->createMember([
            'nom_adh' => 'Shown',
            'prenom_adh' => 'Name',
            'login_adh' => 'hidden.values',
            'fingerprint' => 'FAKER' . $this->seed
        ] + $values);
        $member_one = $this->getMemberOne();
        $this->assertTrue($group->setMembers([$member, $member_one]));
        $this->login->logOut();

        //preference value => fields
        $addresses = [
            0 => ['email_adh'],
            5 => ['cp_adh', 'ville_adh'],
            6 => ['pseudo_adh'],
            7 => ['prof_adh'],
            8 => ['num_adh']
        ];
        $check_cards = function (bool $shown) use ($addresses, $values, $member): void {
            foreach ($addresses as $address => $fields) {
                $this->preferences->pref_card_address = $address;
                $text = $this->getCardsText([$member]);
                $this->assertStringContainsString('SHOWN', $text);
                foreach (array_merge($fields, ['num_adh']) as $field) {
                    $this->assertSame($shown, str_contains($text, $values[$field]), $field);
                }
            }
            $this->preferences->pref_card_address = 5;
            if ($shown) {
                $this->assertStringContainsString('98765 - Hiddentown', $this->getCardsText([$member]));
            }
        };
        $check_form = function (bool $shown) use ($values, $member): void {
            $model = $this->container->make(\Galette\Entity\PdfAdhesionFormModel::class);
            $model->body = '{NAME_ADH} {NUM_ADH} {NICKNAME_ADH} {EMAIL_ADH} {MAIL_ADH} {PROFESSION_ADH} {ZIP_ADH}'
                . ' {TOWN_ADH} {PHONE_ADH} {MOBILE_ADH} {ADDRESS_ADH} {ADDRESS_ADH_MULTI}';
            $model->setMember($member);
            $this->assertStringContainsString('SHOWN', $model->hbody);
            foreach ($values as $field => $value) {
                $this->assertSame($shown, str_contains($model->hbody, $value), $field);
            }
        };

        //everything is printed with default configuration
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $check_cards(true);
        $check_form(true);

        foreach (array_keys($values) as $field) {
            $update = $this->zdb->update(\Galette\Entity\FieldsConfig::TABLE);
            $update->set(['visible' => \Galette\Entity\FieldsConfig::STAFF])->where([
                'table_name' => \Galette\Entity\Adherent::TABLE,
                'field_id' => $field
            ]);
            $this->zdb->execute($update);
        }
        $this->container->get(\Galette\Entity\FieldsConfig::class)->load();

        $check_cards(false);
        $check_form(false);
        $this->assertStringContainsString('n° : ' . $member->id, $this->getCardsText([$member]));

        //nothing changes on their own card
        $this->preferences->pref_card_address = 0;
        $this->assertStringContainsString($mdata['email_adh'], $this->getCardsText([$member_one]));
        $this->login->logOut();

        //nor for administrators
        $this->logSuperAdmin();
        $check_cards(true);
        $check_form(true);
        $this->login->logOut();
    }

    /**
     * Test labels and groups PDF respect fields visibility, for group managers and staff members
     */
    public function testHiddenValuesOnLabelsAndGroups(): void
    {
        $group = $this->logGroupManager();
        $this->login->logOut();
        $this->logSuperAdmin();
        $values = [
            'societe_adh' => 'Hidden company',
            'adresse_adh' => 'Hidden street',
            'cp_adh' => '98765',
            'ville_adh' => 'Hiddentown',
            'pays_adh' => 'Hiddenland',
            'email_adh' => 'hidden.email@galette.eu',
            'tel_adh' => '0102030405',
            'gsm_adh' => '0607080910'
        ];
        $member = $this->createMember([
            'nom_adh' => 'Shown',
            'prenom_adh' => 'Name',
            'is_company' => true,
            'login_adh' => 'hidden.values',
            'fingerprint' => 'FAKER' . $this->seed
        ] + $values);
        $this->assertTrue($group->setMembers([$member]));
        $this->login->logOut();

        $check = function (array $hidden) use ($values, $member, $group): void {
            $labels = implode(PHP_EOL, ($this->container->make(\Galette\IO\PdfMembersLabels::class))->getLabelLines($member));
            $groups = $this->getGroupsText([$group]);
            $this->assertStringContainsString('SHOWN', $labels);
            $this->assertStringContainsString('SHOWN', $groups);
            foreach ($values as $field => $value) {
                $this->assertSame(
                    !in_array($field, $hidden, strict: true),
                    str_contains(in_array($field, ['email_adh', 'tel_adh', 'gsm_adh']) ? $groups : $labels, $value),
                    $field
                );
            }
        };
        $set_visible = function (string $field, int $visible): void {
            $update = $this->zdb->update(\Galette\Entity\FieldsConfig::TABLE);
            $update->set(['visible' => $visible])->where([
                'table_name' => \Galette\Entity\Adherent::TABLE,
                'field_id' => $field
            ]);
            $this->zdb->execute($update);
            $this->container->get(\Galette\Entity\FieldsConfig::class)->load();
        };

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $check([]);
        foreach (array_keys($values) as $field) {
            $set_visible($field, \Galette\Entity\FieldsConfig::STAFF);
            $check([$field]);
            $set_visible($field, \Galette\Entity\FieldsConfig::MANAGER);
        }
        $this->login->logOut();

        //staff members see their fields, not the administrators ones
        $this->getStaffMember($this->getMemberOne());
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isStaff());
        foreach (array_keys($values) as $field) {
            $set_visible($field, \Galette\Entity\FieldsConfig::STAFF);
        }
        $check([]);
        foreach (array_keys($values) as $field) {
            $set_visible($field, \Galette\Entity\FieldsConfig::ADMIN);
        }
        $check(array_keys($values));
        $this->login->logOut();

        $this->logSuperAdmin();
        $check([]);
        $this->login->logOut();
    }

    /**
     * Get texts printed on groups PDF
     *
     * @param array<\Galette\Entity\Group> $groups Groups
     */
    private function getGroupsText(array $groups): string
    {
        $pdf = new class (
            prefs: $this->preferences,
            i18n: $this->i18n,
            logo: $this->container->get(\Galette\Core\Logo::class),
            accessControl: $this->container->get(\Galette\Access\AccessControl::class)
        ) extends \Galette\IO\PdfGroups {
            public string $printed = '';

            /**
             * Keep printed text
             *
             * @param string $html HTML to print
             * @param ?float $x    Horizontal position
             * @param ?float $y    Vertical position
             * @param float  $w    Width
             * @param float  $h    Height
             */
            public function writeHTML(string $html, ?float $x = null, ?float $y = null, float $w = 0, float $h = 0): void
            {
                $this->printed .= $html;
                parent::writeHTML($html, $x, $y, $w, $h);
            }
        };
        $pdf->draw($groups);
        return $pdf->printed;
    }

    /**
     * Get texts printed on members cards
     *
     * @param array<\Galette\Entity\Adherent> $members Members
     */
    private function getCardsText(array $members): string
    {
        $pdf = new class (
            prefs: $this->preferences,
            i18n: $this->i18n,
            logo: $this->container->get(\Galette\Core\Logo::class),
            zdb: $this->zdb
        ) extends \Galette\IO\PdfMembersCards {
            public string $printed = '';

            /**
             * Keep printed text
             *
             * @param string  $text   Text to print
             * @param float   $w      Width
             * @param float   $h      Height
             * @param string  $align  Alignment
             * @param bool    $ln     Move to next line
             * @param string  $valign Vertical alignment
             * @param ?string $fill   Background color
             * @param string  $border Borders
             * @param ?float  $x      Horizontal position
             * @param ?float  $y      Vertical position
             * @param bool    $wrap   Wrap text
             */
            public function text(
                string $text,
                float $w = 0,
                float $h = 0,
                string $align = '',
                bool $ln = true,
                string $valign = 'T',
                ?string $fill = null,
                string $border = '',
                ?float $x = null,
                ?float $y = null,
                bool $wrap = true
            ): float {
                $this->printed .= $text . PHP_EOL;
                return parent::text($text, $w, $h, $align, $ln, $valign, $fill, $border, $x, $y, $wrap);
            }
        };
        $pdf->drawCards($members);
        return $pdf->printed;
    }

    /**
     * Test adhesionForm
     */
    public function testadhesionForm(): void
    {
        $controller = new \Galette\Controllers\PdfController($this->container);
        unset($this->session->{$controller->getFilterName('members')});
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());

        $route_name = 'adhesionForm';
        $route_arguments = [\Galette\Entity\Adherent::PK => (string)$member_one->id];
        $request = $this->createRequest($route_name, $route_arguments);

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with simple member: can show its own form only
        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => ['/member/me']], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(
            [
                'error_detected' => [
                    'You do not have permission for requested URL.'
                ]
            ]
        );
        $this->login->logOut();

        //test logged-in as member one
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $test_response = $this->app->handle($request);
        $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody());
        $expected_headers = [
            'Content-type' => ['application/pdf'],
            'Content-Disposition' => ['attachment;filename="adherent_form.' . $member_one->id . '.pdf"']
        ];
        $this->expectOK($test_response, $expected_headers);
        $this->login->logout();
    }

    /**
     * Parents who can only see their child still print its card and its adhesion form
     */
    public function testReadOnlyParentPrints(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $child = $this->createMember([
            'nom_adh'           => 'Doe',
            'prenom_adh'        => 'Johny',
            'parents'           => [$member_one->id, $member_two->id],
            'parents_rights'    => [$member_one->id => '0'],
            'bool_exempt_adh'   => true,
            'fingerprint'       => 'FAKER' . $this->seed
        ]);
        $arguments = [\Galette\Entity\Adherent::PK => (string)$child->id];

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($child->canEdit($this->login));
        foreach (['adhesionForm', 'pdf-members-cards'] as $route_name) {
            $test_response = $this->app->handle($this->createRequest($route_name, $arguments));
            $this->assertSame(200, $test_response->getStatusCode(), $route_name);
            $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody(), $route_name);
        }
        $this->expectFlashData([]);

        //members print cards only when preferences allow it
        $this->preferences->pref_card_self = false;
        try {
            $test_response = $this->app->handle($this->createRequest('pdf-members-cards', $arguments));
            $this->expectRedirect(
                $test_response,
                $this->routeparser->urlFor('me'),
                ['error_detected' => ['You do not have permission for requested URL.']]
            );
        } finally {
            $this->preferences->pref_card_self = true;
        }
        $this->login->logout();
    }

    /**
     * Test attendanceSheet
     */
    public function testAttendanceSheet(): void
    {
        $this->getMemberOne();

        $route_name = 'attendance_sheet';
        $route_arguments = [];
        $request = $this->createRequest(
            route_name: $route_name,
            route_args: $route_arguments,
            method: 'POST',
            content_type: 'application/json'
        );

        $this->logSuperAdmin();

        //test no selection
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => ['/members']], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(
            [
                'error_detected' => [
                    'No member selected to generate attendance sheet'
                ]
            ]
        );

        //test with selection
        $request = $request->withParsedBody(
            [
                'selection' => [$this->adh->id]
            ]
        );

        $test_response = $this->app->handle($request);
        $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody());

        $expected_headers = [
            'Content-type' => ['application/pdf'],
            'Content-Disposition' => ['attachment;filename="attendance_sheet.pdf"']
        ];
        $this->expectOK($test_response, $expected_headers);
    }

    /**
     * Test attendanceSheet with a date that cannot be read
     */
    public function testAttendanceSheetInvalidDate(): void
    {
        $this->getMemberOne();
        $this->logSuperAdmin();

        $request = $this->createRequest(
            route_name: 'attendance_sheet',
            route_args: [],
            method: 'POST',
            content_type: 'application/json'
        )->withParsedBody(
            [
                'selection' => [$this->adh->id],
                'sheet_date' => 'not a date'
            ]
        );

        //the date is ignored, the sheet is still generated
        $test_response = $this->app->handle($request);
        $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody());
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Attendance sheet date is not in Y-m-d format, it is ignored.'
        );
        $this->expectOK(
            $test_response,
            [
                'Content-type' => ['application/pdf'],
                'Content-Disposition' => ['attachment;filename="attendance_sheet.pdf"']
            ]
        );
    }

    /**
     * Test attendanceSheetConfig
     */
    public function testAttendanceSheetConfig(): void
    {
        $route_name = 'attendance_sheet_details';
        $route_arguments = [];
        $request = $this->createRequest(
            route_name: $route_name,
            route_args: $route_arguments,
            method: 'POST',
            content_type: 'application/json'
        );

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame([], $test_response->getHeaders());
        $this->expectOK($test_response);
        $this->expectNoLogEntry();
        $this->expectFlashData([]);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            'Attendance sheet configuration',
            $body
        );
    }

    /**
     * Test contribution
     */
    public function testContribution(): void
    {
        $this->logSuperAdmin();
        $this->getMemberOne();
        $this->createContribution();
        $contribution_one = $this->contrib;

        $member_two = $this->getMemberTwo();
        //change language
        $check = $member_two->check(['pref_lang' => 'en_US'], [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);
        $this->assertTrue($member_two->store());

        $this->login->logOut();

        $route_name = 'printContribution';
        $route_arguments = ['id' => (string)$contribution_one->id];
        $request = $this->createRequest($route_name, $route_arguments);

        //test No rights
        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => ['/contributions']], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'No contribution #' . $contribution_one->id);
        $this->expectFlashData(
            [
                'error_detected' => [
                    'Unable to load contribution #' . $contribution_one->id . '!'
                ]
            ]
        );

        //allowed to create contributions for anyone, not to read them: no print either
        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'contribution:create');
        $test_response = $this->app->handle($request);
        $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'contribution:create');
        $this->assertSame(['Location' => ['/contributions']], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(
            [
                'error_detected' => [
                    'Unable to load contribution #' . $contribution_one->id . '!'
                ]
            ]
        );
        $this->login->logOut();

        //test with correct member
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        $test_response = $this->app->handle($request);
        $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody());

        $expected_headers = [
            'Content-type' => ['application/pdf'],
            'Content-Disposition' => ['attachment;filename="contribution_' . $contribution_one->id . '_invoice.pdf"']
        ];
        $this->expectOK($test_response, $expected_headers);
    }

    /**
     * Test group
     */
    public function testGroup(): void
    {
        $route_name = 'pdf_groups';
        $route_arguments = [];
        $request = $this->createRequest($route_name, $route_arguments);

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);

        //no groups, no pdf
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'An error has occurred, unable to get groups list');
        $this->expectFlashData(['error_detected' => ['Unable to get groups list.']]);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());

        $test_response = $this->app->handle($request);
        $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody());
        $expected_headers = [
            'Content-type' => ['application/pdf'],
            'Content-Disposition' => ['attachment;filename="groups_list.pdf"']
        ];
        $this->expectOK($test_response, $expected_headers);
        $this->login->logOut();
    }

    /**
     * Test direct member card link
     */
    public function testDirectlinkDocumentMemberCard(): void
    {
        $member_one = $this->getMemberOne();
        $hash = base64_encode('FAKER' . $this->seed);

        $route_name = 'get-directlink';
        $route_arguments = ['hash' => $hash];
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody(['email' => $member_one->email]);

        //link does not exist
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('directlink', ['hash' => $hash])]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Invalid link!']]);

        //create a link
        $links = new \Galette\Core\Links($this->zdb);
        $hash = $links->generateNewLink(\Galette\Core\Links::TARGET_MEMBERCARD, self::notNull($member_one->id));
        $route_arguments = ['hash' => $hash];
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody(['email' => $member_one->email]);

        $test_response = $this->app->handle($request);
        $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody());
        $this->expectNoLogEntry();
        $expected_headers = [
            'Content-type' => ['application/pdf'],
            'Content-Disposition' => ['attachment;filename="cards.pdf"']
        ];
        $this->expectOK($test_response, $expected_headers);
    }

    /**
     * Test direct contribution link
     */
    public function testDirectlinkDocumentContribution(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $cdata = $this->getContribData();
        $cdata['id_type_cotis'] = 5; //donation
        $this->createContrib($cdata);
        $contribution_one = $this->contrib;
        $this->login->logOut();

        //create a link
        $links = new \Galette\Core\Links($this->zdb);
        $hash = $links->generateNewLink(\Galette\Core\Links::TARGET_RECEIPT, $contribution_one->id);
        $route_name = 'get-directlink';
        $route_arguments = ['hash' => $hash];
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $request = $request->withParsedBody(['email' => $member_one->email]);

        $test_response = $this->app->handle($request);
        $this->assertMatchesRegularExpression($this->is_pdf_regexp, (string)$test_response->getBody());
        $expected_headers = [
            'Content-type' => ['application/pdf'],
            'Content-Disposition' => ['attachment;filename="contribution_' . $contribution_one->id . '_receipt.pdf"']
        ];
        $this->expectOK($test_response, $expected_headers);
    }
}
