<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Core\FlashMessages;
use Galette\Tests\GaletteRoutingTestCase;
use Safe\DateTime;

use function Safe\json_decode;

/**
* Galette ajax controller tests
*
* @author Johan Cwiklinski <johan@x-tnd.be>
*/
class AjaxControllerTest extends GaletteRoutingTestCase
{
    protected int $seed = 20250802103040;

    /**
     * Test news route
     */
    public function testNews(): void
    {
        $request = $this->createRequest('ajaxNews');

        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //superadmin gets Galette news, from the test feed
        $this->logSuperAdmin();

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Galette news', $body);
        $this->assertStringContainsString('Galette 1.0.0rc1', $body);

        //the fragment is not a full page
        $this->assertStringNotContainsString('<body', $body);
    }

    /**
     * Test contribution dates route is granted from any contribution permission
     */
    public function testContributionDates(): void
    {
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        //member two speaks catalan, messages are checked in english
        $this->assertTrue($member_two->check(['pref_lang' => 'en_US'], [], []));
        $this->assertTrue($member_two->store());

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Group 1');
        $this->assertTrue($group->store());
        $this->assertTrue($group->setManagers([$member_two]));
        $this->assertTrue($group->setMembers([$member_one, $member_two]));

        $request = $this->createRequest('contributionDates', method: 'POST')
            ->withParsedBody(['fee_id' => '1', 'member_id' => (string)$member_one->id]);

        $m2data = $this->dataAdherentTwo();
        $this->assertTrue($this->login->login($m2data['login_adh'], $m2data['mdp_adh']));
        $this->assertTrue($this->login->isGroupManager($group->getId()));

        //groups manager cannot create contributions with default preferences
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:create');
        $this->expectAuthMiddlewareRefused($this->app->handle($request));

        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);
        $test_response = $this->app->handle($request);

        $this->assertSame(200, $test_response->getStatusCode());
        $dates = json_decode((string)$test_response->getBody(), associative: true);
        $this->assertArrayHasKey('date_debut_cotis', $dates);
        $this->assertArrayHasKey('date_fin_cotis', $dates);
    }

    /**
     * Test contribution dates do not disclose due date of members out of reach
     */
    public function testContributionDatesMemberScope(): void
    {
        $member_two = $this->getMemberTwo();
        //due date is computed from contributions
        $insert = $this->zdb->insert(\Galette\Entity\Contribution::TABLE);
        $insert->values([
            \Galette\Entity\Adherent::PK => $member_two->id,
            \Galette\Entity\ContributionsTypes::PK => 1,
            'montant_cotis' => 10,
            'type_paiement_cotis' => \Galette\Entity\PaymentType::CASH,
            'info_cotis' => '',
            'date_enreg' => date('Y-m-d'),
            'date_debut_cotis' => date('Y-m-d'),
            'date_fin_cotis' => (new DateTime('+2 years'))->format('Y-m-d')
        ]);
        $this->zdb->execute($insert);

        $dates = function () use ($member_two): string {
            $request = $this->createRequest('contributionDates', [], 'POST')
                ->withParsedBody(['fee_id' => '1', 'member_id' => (string)$member_two->id]);
            $test_response = $this->app->handle($request);
            $this->assertSame(200, $test_response->getStatusCode());
            return (string)$test_response->getBody();
        };

        $this->logSuperAdmin();
        $expected = $dates();
        $this->login->logOut();

        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);
        $group = $this->logGroupManager();
        $this->assertNotSame($expected, $dates());

        $this->assertTrue($group->setMembers([$member_two]));
        $this->assertSame($expected, $dates());
        $this->login->logOut();
    }

    /**
     * Handle request and get JSON response
     *
     * @param \Slim\Psr7\Request $request Request
     *
     * @return array<string, mixed>
     */
    private function getJson(\Slim\Psr7\Request $request): array
    {
        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertSame(['application/json'], $test_response->getHeader('Content-Type'));
        return json_decode((string)$test_response->getBody(), associative: true);
    }

    /**
     * Messages from previous request are sent as JSON, then consumed
     */
    public function testMessages(): void
    {
        //messages set on previous request
        $storage = [
            'slimFlash' => [
                'loginfault' => ['Login fault'],
                'error_detected' => ['An error'],
                'error' => ['Another error'],
                'warning_detected' => ['A warning'],
                'warning' => ['Another warning'],
                'info_detected' => ['An information'],
                'info' => ['Another information'],
                'success_detected' => ['A success'],
                'succes' => ['Another success']
            ]
        ];
        $this->container->set(\Slim\Flash\Messages::class, new FlashMessages($storage));

        $this->assertSame(
            [
                'error' => [
                    'title' => '- ERROR -',
                    'icon' => 'exclamation circle',
                    'messages' => ['Login fault', 'An error', 'Another error']
                ],
                'warning' => [
                    'title' => '- WARNING -',
                    'icon' => 'exclamation triangle',
                    'messages' => ['A warning', 'Another warning']
                ],
                'info' => [
                    'title' => '',
                    'icon' => 'info',
                    'messages' => ['An information', 'Another information']
                ],
                'success' => [
                    'title' => '',
                    'icon' => 'check circle outline',
                    'messages' => ['A success', 'Another success']
                ]
            ],
            $this->getJson($this->createRequest('ajaxMessages'))
        );
        //read messages are not displayed again
        $this->assertSame([], $storage['slimFlash'] ?? null);
    }

    /**
     * Towns, countries and regions are suggested from members
     */
    public function testSuggestions(): void
    {
        $member = $this->getMemberOne();

        $suggestions = [
            'suggestTown' => ['artel', [['title' => 'Martel']]],
            'suggestCountry' => ['ntarct', [['title' => 'Antarctique']]],
            'suggestRegion' => ['aribb', [['title' => 'Caribbean']]],
        ];
        foreach ($suggestions as $route => [$term, $expected]) {
            $this->expectLogin($this->app->handle($this->createRequest($route, ['term' => $term], 'POST')));
        }

        $this->assertTrue($this->login->logIn(self::notNull($member->login), 'J^B-()f7kWz'));
        foreach ($suggestions as $route => [$term, $expected]) {
            $this->assertSame(
                ['success' => true, 'results' => $expected],
                $this->getJson($this->createRequest($route, ['term' => $term], 'POST')),
                $route
            );
            $this->assertSame(
                ['success' => true, 'results' => []],
                $this->getJson($this->createRequest($route, ['term' => 'nothing to suggest'], 'POST')),
                $route
            );
        }

        //towns are also suggested from birth places, for staff members only
        $request = $this->createRequest('suggestTown', ['term' => 'Meunier'], 'POST');
        $this->assertCount(0, $this->getJson($request)['results']);
        $this->login->logOut();
        $this->logSuperAdmin();
        $this->assertCount(1, $this->getJson($request)['results']);
    }

    /**
     * Telemetry information preview and registration
     */
    public function testTelemetry(): void
    {
        $requests = [
            $this->createRequest('telemetryInfos'),
            $this->createRequest('telemetryRegistration', [], 'POST'),
        ];
        foreach ($requests as $request) {
            $this->expectLogin($this->app->handle($request));
        }

        $this->logSuperAdmin();
        $test_response = $this->app->handle($requests[0]);
        $this->expectOK($test_response, ['Content-Type' => ['application/json']]);
        $infos = json_decode((string)$test_response->getBody(), associative: true);
        $this->assertArrayHasKey('galette', $infos);

        //registration form sent on the telemetry server, and confirmed (see Util\Telemetry::testCheckRegistration())
        $this->preferences->updateRegistrationDate();
        try {
            $this->assertSame(
                [
                    'registered'    => true,
                    'message'       => 'Thank you for registering!',
                    //the preferences page shows it in place of "Not registered"
                    'date'          => $this->preferences->getRegistrationDate()
                ],
                $this->getJson($requests[1])
            );
        } finally {
            $update = $this->zdb->update(\Galette\Core\Preferences::TABLE);
            $update->set(['val_pref' => ''])->where(['nom_pref' => 'pref_registration_date']);
            $this->zdb->execute($update);
            $this->preferences->load();
        }
    }

    /**
     * Telemetry is refused in one request, and sent again on purpose only
     */
    public function testTelemetryRefuse(): void
    {
        $request = $this->createRequest('telemetryRefuse', [], 'POST');
        $this->expectLogin($this->app->handle($request));
        $this->assertTrue($this->preferences->pref_telemetry_enabled);

        $this->logSuperAdmin();
        try {
            $this->assertSame(
                ['success' => true, 'message' => 'Telemetry is disabled.'],
                $this->getJson($request)
            );
            $this->preferences->load();
            $this->assertFalse($this->preferences->pref_telemetry_enabled);
            //asked again a year later
            $this->assertGreaterThan(
                new \Safe\DateTime('+1 year -1 minute'),
                new \Safe\DateTime($this->preferences->pref_telemetry_reminder)
            );

            //the server cannot be reached from tests: still refused
            $json = $this->getJson($this->createRequest('telemetrySend', [], 'POST'));
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Unable to send telemetry data');
            $this->assertFalse($json['success']);
            $this->preferences->load();
            $this->assertFalse($this->preferences->pref_telemetry_enabled);
        } finally {
            $this->preferences->updateTelemetryEnabled(enabled: true);
            $this->preferences->updateTelemetryReminder(reminder: null);
        }
    }

    /**
     * Members proposed for a contribution
     */
    public function testContributionMembers(): void
    {
        $member = $this->getMemberOne();

        $request = $this->createRequest('contributionMembers', [], 'POST')
            ->withParsedBody(['search' => 'Durand']);
        $this->expectLogin($this->app->handle($request));

        $this->logSuperAdmin();
        $json = $this->getJson($request);
        $this->assertSame(1, $json['pages']);
        $this->assertContains($member->id, array_column($json['results'], 'value'));

        //search on identifier
        $results = $this->getJson(
            $this->createRequest('contributionMembers', [], 'POST')
                ->withParsedBody(['search' => (string)$member->id, 'page' => '1'])
        )['results'];
        $this->assertSame([$member->id], array_column($results, 'value'));

        //search from route
        $results = $this->getJson(
            $this->createRequest('contributionMembers', ['page' => '1', 'search' => 'Durand'], 'POST')
                ->withParsedBody([])
        )['results'];
        $this->assertContains($member->id, array_column($results, 'value'));
    }

    /**
     * Members proposed as parent: neither attached members, nor the member itself
     */
    public function testContributionMembersAsParents(): void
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

        $values = fn(array $post): array => array_column(
            $this->getJson($this->createRequest('contributionMembers', [], 'POST')->withParsedBody($post))['results'],
            'value'
        );

        //every member is proposed otherwise
        $all = $values([]);
        $this->assertContains($parent->id, $all);
        $this->assertContains($other->id, $all);
        $this->assertContains($child->id, $all);

        //parents of a new member
        $candidates = $values(['parent_for' => '']);
        $this->assertContains($parent->id, $candidates);
        $this->assertContains($other->id, $candidates);
        $this->assertNotContains($child->id, $candidates);

        //parents of an existing member
        $candidates = $values(['parent_for' => (string)$other->id]);
        $this->assertContains($parent->id, $candidates);
        $this->assertNotContains($other->id, $candidates);
        $this->assertNotContains($child->id, $candidates);

        //search is restricted the same way
        $this->assertSame([], $values(['parent_for' => '', 'search' => (string)$child->id]));

        //children of a new member, and of an existing one
        $candidates = $values(['child_for' => '']);
        $this->assertNotContains($parent->id, $candidates);
        $this->assertContains($other->id, $candidates);
        $this->assertContains($child->id, $candidates);

        $candidates = $values(['child_for' => (string)$other->id]);
        $this->assertNotContains($parent->id, $candidates);
        $this->assertNotContains($other->id, $candidates);
        $this->assertContains($child->id, $candidates);
        $this->assertSame([], $values(['child_for' => '', 'search' => (string)$parent->id]));
    }

    /**
     * Password strength is checked against preferences, possibly not yet saved
     */
    public function testPasswordStrength(): void
    {
        $request = $this->createRequest('checkPassword', [], 'POST');

        $result = $this->getJson($request->withParsedBody([
            'value' => 'short',
            'pref_password_length' => '12',
            'pref_password_strength' => (string)\Galette\Enums\PasswordStrength::Strong->value,
            'pref_password_blacklist' => '0'
        ]));
        $this->assertFalse($result['valid']);
        $this->assertSame(\Galette\Enums\PasswordStrength::Strong->value, $result['required']);
        $this->assertNotEmpty($result['errors']);
        $this->assertSame(
            ['7 more characters are needed.', 'Passwords have at least 12 characters.'],
            $result['summary']
        );
        $this->assertStringStartsWith('guessed in', $result['guess_time']);
        $this->assertSame(0, $result['score']);
        $this->assertSame('Very weak', $result['level']);
        $this->assertSame(
            ['Common words are easy to guess.', 'Add another word or two, uncommon words are better.'],
            $result['feedback']
        );

        $result = $this->getJson($request->withParsedBody([
            'value' => 'Th1s-1s/A_Str0ng*Passw0rd',
            'pref_password_length' => '12',
            'pref_password_strength' => (string)\Galette\Enums\PasswordStrength::Strong->value
        ]));
        $this->assertTrue($result['valid']);
        $this->assertSame([], $result['errors']);
        $this->assertSame([], $result['feedback']);
        $this->assertGreaterThanOrEqual(\Galette\Enums\PasswordStrength::Strong->value, $result['score']);

        //what the form knows about the account is easy to guess
        $values = ['value' => 'Durand-en-2026', 'pref_password_blacklist' => '0'];
        $result = $this->getJson($request->withParsedBody($values));
        $this->assertTrue($result['valid']);

        $result = $this->getJson($request->withParsedBody($values + ['personal' => ['Durand', ['ignored'], '']]));
        $this->assertFalse($result['valid']);
        $this->assertContains('Your personal information is easy to guess.', $result['feedback']);

        //same information as when the member is stored: birth date, initials
        $member = ['name' => 'Durand', 'surname' => 'Jean', 'birthdate' => '1980-05-01', 'town' => ['ignored']];
        foreach (['19800501-ab', '01051980-ab', 'JDurand-ab'] as $value) {
            $result = $this->getJson($request->withParsedBody(['value' => $value, 'member' => $member]));
            $this->assertFalse($result['valid'], $value);
            $this->assertContains(
                'Do not use any of your personal information as password!',
                $result['errors'],
                $value
            );
        }

        //only strings can be checked
        $result = $this->getJson($request->withParsedBody(['value' => ['Durand']]));
        $this->assertFalse($result['valid']);
    }

    /**
     * Information the form does not display is known for those who can change the password only
     */
    public function testPasswordStrengthOnMember(): void
    {
        $member = $this->getMemberTwo();
        //member two speaks catalan, messages are checked in english
        $this->assertTrue($member->check(['pref_lang' => 'en_US'], [], []));
        $this->assertTrue($member->store());
        $request = $this->createRequest('checkPassword', [], 'POST');
        $birthdate = (new DateTime(self::notNull($member->rbirthdate)))->format('dmY') . '-ab';
        $error = 'Do not use any of your personal information as password!';

        $errors = fn(string $value, array $post = []): array => $this->getJson(
            $request->withParsedBody(['value' => $value, 'id_adh' => (string)$member->id] + $post)
        )['errors'];

        //nobody is logged in
        $this->assertNotContains($error, $errors($birthdate));

        //member one manages a group the member does not belong to, then belongs to
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['member:edit']);
        $group = $this->logGroupManager();
        $this->assertNotContains($error, $errors($birthdate));
        $this->assertTrue($group->setMembers([$member]));
        $this->assertContains($error, $errors($birthdate));
        $this->login->logOut();

        //the member
        $this->assertTrue($this->login->logIn(self::notNull($member->login), $this->dataAdherentTwo()['mdp_adh']));
        $this->assertContains($error, $errors($birthdate));

        //what has been entered replaces what is stored, even when emptied
        $this->assertNotContains($error, $errors($birthdate, ['member' => ['birthdate' => '']]));
        $this->assertContains($error, $errors($member->name . '-ab'));
        $this->assertNotContains($error, $errors($member->name . '-ab', ['member' => [
            'name' => 'Skywalker', 'surname' => '', 'nickname' => '', 'login' => '', 'email' => ''
        ]]));
        $this->assertContains($error, $errors('Skywalker-ab', ['member' => ['name' => 'Skywalker']]));
        $this->login->logOut();

        //unknown members are ignored
        $this->logSuperAdmin();
        $this->assertContains($error, $errors($birthdate));
        foreach (['0', '999999999', '99999999999999999999', '-1', 'abc', ['1']] as $id) {
            $result = $this->getJson($request->withParsedBody(['value' => $birthdate, 'id_adh' => $id]));
            $this->assertNotContains($error, $result['errors']);
        }
        $this->expectLogEntry(\Analog\Analog::ERROR, 'No member #999999999');
    }

    /**
     * Recovery page does not know the member, their information is refused nevertheless
     */
    public function testPasswordStrengthOnRecovery(): void
    {
        $member = $this->getMemberOne();
        $recovery = $this->container->get(\Galette\Core\Password::class);
        $this->assertTrue($recovery->generateNewPassword(self::notNull($member->id)));

        $request = $this->createRequest('checkPassword', [], 'POST');
        $values = ['value' => $member->name . '-en-2026'];
        $this->assertTrue($this->getJson($request->withParsedBody($values + ['hash' => 'unknown']))['valid']);

        $result = $this->getJson($request->withParsedBody($values + ['hash' => $recovery->getToken()]));
        $this->assertFalse($result['valid']);
        $this->assertContains('Your personal information is easy to guess.', $result['feedback']);
    }
}
