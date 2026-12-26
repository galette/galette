<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Core\GaletteMail;
use Galette\Core\Mailing;
use Galette\Core\MailingHistory;
use Galette\Core\MailingQueue;
use Galette\Entity\Reminder;
use Galette\Enums\PublicPageVisibility;
use Galette\Filters\MembersList;
use Galette\Tests\Fixtures\RecordsMails;
use Galette\Tests\GaletteRoutingTestCase;

use function Safe\json_decode;
use function Safe\preg_match_all;

/**
 * Mailings controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MailingsController extends GaletteRoutingTestCase
{
    use RecordsMails;

    protected int $seed = 20260915103000;

    /** @var array<string, mixed> Preferences changed by sending tests */
    private array $mail_preferences = [];

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        foreach (
            [
                'pref_mail_method',
                'pref_mail_batch_size',
                'pref_mail_batch_delay',
                'pref_mail_hourly_limit',
                'pref_mail_daily_limit'
            ] as $pref
        ) {
            $this->mail_preferences[$pref] = $this->preferences->$pref;
        }
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        foreach ($this->mail_preferences as $pref => $value) {
            $this->preferences->$pref = $value;
        }
        $this->zdb->execute($this->zdb->delete(MailingQueue::TABLE));
        $this->zdb->execute($this->zdb->delete(MailingHistory::TABLE));
        parent::tearDown();
    }

    /**
     * Prepare a mailing to members one and two, as a super admin, with mails recorded
     *
     * @param array<int, int> $fail_on Messages, 1-based, that must fail instead of leaving
     *
     * @return array<int, string> Recipients addresses
     */
    private function prepareMailing(array $fail_on = []): array
    {
        $this->recordMails($fail_on);
        $this->preferences->pref_mail_method = GaletteMail::METHOD_PHPMAIL;
        $this->preferences->pref_mail_batch_size = 0;
        $this->preferences->pref_mail_batch_delay = 0;
        $this->preferences->pref_mail_hourly_limit = 0;
        $this->preferences->pref_mail_daily_limit = 0;

        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->logSuperAdmin();

        $filters = new MembersList($this->preferences);
        $filters->selected = [self::notNull($member_one->id), self::notNull($member_two->id)];
        $this->session->{$this->getMailingFilterName()} = $filters;
        unset($this->session->mailing_draft);

        return [$member_one->getEmail(), $member_two->getEmail()];
    }

    /**
     * Get the session name of members selected for mailing
     */
    private function getMailingFilterName(): string
    {
        $controller = new \Galette\Controllers\Crud\MailingsController($this->container);
        return $controller->getFilterName($controller->getDefaultFilterName());
    }

    /**
     * Build a mailing form request
     *
     * @param string               $action Submit button name
     * @param array<string, mixed> $values Additional values
     */
    private function mailingRequest(string $action, array $values = []): \Psr\Http\Message\ServerRequestInterface
    {
        return $this->createRequest('doMailing', [], 'POST')
            ->withParsedBody(
                $values + [
                    $action => '1',
                    'mailing_objet' => 'Test mailing subject',
                    'mailing_corps' => 'Test mailing body'
                ]
            );
    }

    /**
     * Get stored mailings
     *
     * @return array<int, \ArrayObject<string, mixed>>
     */
    private function getStoredMailings(): array
    {
        $mailings = [];
        foreach ($this->zdb->execute($this->zdb->select(MailingHistory::TABLE)) as $row) {
            $mailings[] = $row;
        }
        return $mailings;
    }

    /**
     * Test the mailing form is still reachable once a mailing has been sent
     *
     * Sending a mailing used to leave the members filters at null in the
     * session; the key was still there, so the form took the null for a
     * filters instance.
     */
    public function testAddAfterSentMailing(): void
    {
        $mail_method = $this->preferences->pref_mail_method;
        $this->preferences->pref_mail_method = GaletteMail::METHOD_PHPMAIL;

        $controller = new \Galette\Controllers\Crud\MailingsController($this->container);
        $filter_name = $controller->getFilterName($controller->getDefaultFilterName());

        $this->logSuperAdmin();
        $this->session->$filter_name = null;

        $request = $this->createRequest('mailing', query_params: ['mailing_new' => '1']);
        $test_response = $this->app->handle($request);

        $this->preferences->pref_mail_method = $mail_method;
        $this->expectOK($test_response);
        $this->assertStringContainsString('name="mailing_objet"', (string)$test_response->getBody());
    }

    /**
     * Displaying the mailings history, whatever the address, keeps it
     */
    public function testListKeepsHistory(): void
    {
        $insert = $this->zdb->insert(MailingHistory::TABLE);
        $insert->values([
            'mailing_sender' => null,
            'mailing_subject' => 'Kept in history',
            'mailing_body' => 'Any body',
            'mailing_date' => '2026-01-01 00:00:00',
            'mailing_recipients' => '[]',
            'mailing_sent' => true
        ]);
        $this->zdb->execute($insert);
        $this->assertCount(1, $this->getStoredMailings());

        $this->logSuperAdmin();
        $test_response = $this->app->handle($this->createRequest('mailings'));
        $this->expectOK($test_response);
        $this->assertStringContainsString('Kept in history', (string)$test_response->getBody());

        $request = $this->createRequest('mailings', ['option' => 'reset', 'value' => '1']);
        $this->assertSame('/mailings/reset/1', $request->getUri()->getPath());
        $this->assertSame(404, $this->app->handle($request)->getStatusCode());
        $this->assertCount(1, $this->getStoredMailings());
        $this->flash_data = [];

        $this->login->logOut();
    }

    /**
     * Test group managers can only reuse mailings they sent
     */
    public function testGroupManagerMailingsHistory(): void
    {
        $mail_method = $this->preferences->pref_mail_method;
        $this->preferences->pref_mail_method = GaletteMail::METHOD_PHPMAIL;
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'mailing:send');

        $member_two = $this->getMemberTwo();
        $insert = $this->zdb->insert(\Galette\Core\MailingHistory::TABLE);
        $insert->values([
            'mailing_sender' => null,
            'mailing_subject' => 'Sent by an admin',
            'mailing_body' => 'Not for group managers',
            'mailing_date' => '2026-01-01 00:00:00',
            'mailing_recipients' => \Safe\json_encode([$member_two->id => $member_two->email]),
            'mailing_sent' => true
        ]);
        $this->zdb->execute($insert);
        $select = $this->zdb->select(\Galette\Core\MailingHistory::TABLE);
        $select->where(['mailing_subject' => 'Sent by an admin']);
        $mailing_id = (int)$this->zdb->executeRow($select)->mailing_id;
        $this->assertGreaterThan(0, $mailing_id);

        $this->logGroupManager();
        $requests = [
            $this->createRequest('mailing', query_params: ['from' => (string)$mailing_id]),
            $this->createRequest('mailingPreview', ['id' => (string)$mailing_id]),
            $this->createRequest('previewAttachment', ['id' => (string)$mailing_id, 'pos' => '0']),
            $this->createRequest('mailingQueue', ['id' => (string)$mailing_id]),
        ];
        foreach ($requests as $request) {
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => ['/']], $test_response->getHeaders());
            $this->assertStringNotContainsString('Not for group managers', (string)$test_response->getBody());
            $this->expectFlashData(
                [
                    'error_detected' => [
                        'You do not have permission for requested URL.'
                    ]
                ]
            );
        }

        $request = $this->createRequest('mailingProcessQueue', [], 'POST');
        $request = $request->withParsedBody(['id' => (string)$mailing_id]);
        $test_response = $this->app->handle($request);
        $this->assertSame(403, $test_response->getStatusCode());

        //mailings disabled for group managers
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'mailing:send');
        $request = $this->createRequest('mailing', query_params: ['mailing_new' => '1']);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => ['/']], $test_response->getHeaders());
        $this->expectFlashData(
            [
                'error_detected' => [
                    'You do not have permission for requested URL.'
                ]
            ]
        );

        $this->preferences->pref_mail_method = $mail_method;
        $this->login->logOut();
    }

    /**
     * Test mailings history is for staff, while senders preview their own mailings
     */
    public function testMailingsHistoryAccess(): void
    {
        $mail_method = $this->preferences->pref_mail_method;
        $this->preferences->pref_mail_method = GaletteMail::METHOD_PHPMAIL;
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'mailing:send');

        $member_one = $this->getMemberOne();
        $mailing_ids = [];
        $senders = ['Sent by an admin' => null, 'Sent by a group manager' => $member_one->id];
        foreach ($senders as $subject => $sender) {
            $insert = $this->zdb->insert(\Galette\Core\MailingHistory::TABLE);
            $insert->values([
                'mailing_sender' => $sender,
                'mailing_subject' => $subject,
                'mailing_body' => 'History access body',
                'mailing_date' => '2026-01-01 00:00:00',
                //recipients are loaded within the scope of current user
                'mailing_recipients' => \Safe\json_encode([]),
                'mailing_sent' => true
            ]);
            $this->zdb->execute($insert);
            $select = $this->zdb->select(\Galette\Core\MailingHistory::TABLE);
            $select->where(['mailing_subject' => $subject]);
            $mailing_ids[$subject] = (int)$this->zdb->executeRow($select)->mailing_id;
        }

        //staff browses history and previews every mailing, sending is not required
        //(history comes first: a paginated list cannot be rendered after another page in the same test)
        $staff_member = $this->getStaffMember($member_one);
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isStaff());

        $test_response = $this->app->handle($this->createRequest('mailings'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Sent by an admin', $body);
        $this->assertStringContainsString('Sent by a group manager', $body);

        $test_response = $this->app->handle(
            $this->createRequest('mailingPreview', ['id' => (string)$mailing_ids['Sent by an admin']])
        );
        $this->expectOK($test_response);
        $this->assertStringContainsString('Sent by an admin', (string)$test_response->getBody());
        $this->login->logOut();

        $this->resetStaffStatus($staff_member, $member_one);

        $this->logGroupManager();
        //group managers preview the mailings they sent
        $test_response = $this->app->handle(
            $this->createRequest('mailingPreview', ['id' => (string)$mailing_ids['Sent by a group manager']])
        );
        $this->expectOK($test_response);
        $this->assertStringContainsString('Sent by a group manager', (string)$test_response->getBody());

        //but cannot browse nor clean history
        foreach (['mailings' => [], 'removeMailing' => ['id' => (string)$mailing_ids['Sent by a group manager']]] as $route => $args) {
            $this->expectAuthMiddlewareRefused($this->app->handle($this->createRequest($route, $args)));
        }

        //nor preview their own mailings once mailings are disabled for them
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'mailing:send');
        $this->expectAuthMiddlewareRefused($this->app->handle(
            $this->createRequest('mailingPreview', ['id' => (string)$mailing_ids['Sent by a group manager']])
        ));
        $this->login->logOut();

        $delete = $this->zdb->delete(\Galette\Core\MailingHistory::TABLE);
        $delete->where->in(\Galette\Core\MailingHistory::PK, array_values($mailing_ids));
        $this->zdb->execute($delete);
        $this->preferences->pref_mail_method = $mail_method;
    }

    /**
     * Test email addresses of recipients respect fields visibility in the preview
     */
    public function testPreviewHiddenEmails(): void
    {
        $mail_method = $this->preferences->pref_mail_method;
        $this->preferences->pref_mail_method = GaletteMail::METHOD_PHPMAIL;
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'mailing:send');
        $group = $this->logGroupManager();
        $sender_id = $this->login->id;
        $this->login->logOut();
        $member_two = $this->getMemberTwo();
        $this->logSuperAdmin();
        $this->assertTrue($group->setMembers([$member_two]));
        $this->login->logOut();

        $insert = $this->zdb->insert(\Galette\Core\MailingHistory::TABLE);
        $insert->values([
            'mailing_sender' => $sender_id,
            'mailing_subject' => 'Hidden emails',
            'mailing_body' => 'Mailing body',
            'mailing_date' => '2026-01-01 00:00:00',
            'mailing_recipients' => \Safe\json_encode([$member_two->id => $member_two->email]),
            'mailing_sent' => true
        ]);
        $this->zdb->execute($insert);
        $select = $this->zdb->select(\Galette\Core\MailingHistory::TABLE);
        $select->where(['mailing_subject' => 'Hidden emails']);
        $mailing_id = (string)$this->zdb->executeRow($select)->mailing_id;

        $check = function (int $visible, bool $shown) use ($member_two, $mailing_id): void {
            $update = $this->zdb->update(\Galette\Entity\FieldsConfig::TABLE);
            $update->set(['visible' => $visible])->where([
                'table_name' => \Galette\Entity\Adherent::TABLE,
                'field_id' => 'email_adh'
            ]);
            $this->zdb->execute($update);
            $this->container->get(\Galette\Entity\FieldsConfig::class)->load();

            $test_response = $this->app->handle($this->createRequest('mailingPreview', ['id' => $mailing_id]));
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString($member_two->sname, $body);
            $this->assertSame($shown, str_contains($body, self::notNull($member_two->email)));
        };

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $check(\Galette\Entity\FieldsConfig::MANAGER, true);
        $check(\Galette\Entity\FieldsConfig::STAFF, false);
        $this->login->logOut();

        $this->getStaffMember($this->getMemberOne());
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isStaff());
        $check(\Galette\Entity\FieldsConfig::STAFF, true);
        $check(\Galette\Entity\FieldsConfig::ADMIN, false);
        $this->login->logOut();

        $this->logSuperAdmin();
        $check(\Galette\Entity\FieldsConfig::ADMIN, true);
        $this->login->logOut();

        $this->preferences->pref_mail_method = $mail_method;
    }

    /**
     * Test group managers only remind late members of groups they manage
     */
    public function testGroupManagerReminder(): void
    {
        $mail_method = $this->preferences->pref_mail_method;
        $this->preferences->pref_mail_method = GaletteMail::METHOD_PHPMAIL;
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'mailing:send');

        $member_two = $this->getMemberTwo();
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update
            ->set(['date_echeance' => '2020-01-01'])
            ->where([\Galette\Entity\Adherent::PK => $member_two->id]);
        $this->zdb->execute($update);

        $group = $this->logGroupManager();
        $reminded = function () use ($member_two): bool {
            $request = $this->createRequest('mailing', query_params: ['reminder' => '1']);
            $this->expectOK($this->app->handle($request));
            $mailing = self::notNull($this->getKeptMailing());
            $ids = array_map(
                fn($member) => $member->id,
                array_merge($mailing->recipients, $mailing->unreachables)
            );
            return in_array($member_two->id, $ids, strict: true);
        };

        //late member is not part of a managed group
        $this->assertFalse($reminded());

        //reading every member does not widen recipients
        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'member:read');
        try {
            $this->assertFalse($reminded());

            $request = $this->createRequest('mailingRecipients', [], 'POST')
                ->withParsedBody(['recipients' => [(string)$member_two->id]]);
            $this->assertSame(200, $this->app->handle($request)->getStatusCode());
            $mailing = self::notNull($this->getKeptMailing());
            $this->assertSame([], array_merge($mailing->recipients, $mailing->unreachables));
            $this->expectLogEntry(\Analog\Analog::WARNING, 'requested 1 member(s), only 0 are accessible or exist.');
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'member:read');
        }

        $this->assertTrue($group->setMembers([$member_two]));
        $this->assertTrue($reminded());

        $this->preferences->pref_mail_method = $mail_method;
        $this->login->logOut();
    }

    /**
     * Test recipients selection: dropdown, added rows and stored recipients
     */
    public function testRecipientsSelection(): void
    {
        $mail_method = $this->preferences->pref_mail_method;
        $this->preferences->pref_mail_method = GaletteMail::METHOD_PHPMAIL;

        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        //member two cannot be reached by email
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update
            ->set(['email_adh' => ''])
            ->where([\Galette\Entity\Adherent::PK => $member_two->id]);
        $this->zdb->execute($update);

        $this->logSuperAdmin();

        //no mailing in progress
        unset($this->session->mailing_draft);
        $request = $this->createRequest('mailingRecipients', [], 'POST')
            ->withParsedBody(['recipients' => [(string)$member_one->id]]);
        $test_response = $this->app->handle($request);
        $this->assertSame(400, $test_response->getStatusCode());

        $this->session->mailing_draft = $this->container->make(\Galette\Core\Mailing::class, ['members' => [$member_one]])->toDraft();
        $request = $this->createRequest('mailing');
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="mailing_recipients_modal"', $body);
        $this->assertStringContainsString('id="recipient_add"', $body);
        $this->assertStringContainsString('id="recipient_row_' . $member_one->id . '"', $body);
        $this->assertStringNotContainsString('id="recipient_row_' . $member_two->id . '"', $body);

        $request = $this->createRequest('mailingRecipientRow', [], 'POST')
            ->withParsedBody(['id_adh' => (string)$member_two->id]);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="recipient_row_' . $member_two->id . '"', $body);
        $this->assertStringContainsString('data-linked="0"', $body);
        $this->assertStringContainsString('dont red icon', $body);

        $request = $this->createRequest('mailingRecipientRow', [], 'POST')
            ->withParsedBody(['id_adh' => '0']);
        $test_response = $this->app->handle($request);
        $this->assertSame(404, $test_response->getStatusCode());

        $request = $this->createRequest('mailingRecipients', [], 'POST')
            ->withParsedBody(['recipients' => [(string)$member_one->id, (string)$member_two->id]]);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $mailing = self::notNull($this->getKeptMailing());
        $this->assertSame([$member_one->id], array_map(fn($member) => $member->id, $mailing->recipients));
        $this->assertSame([$member_two->id], array_map(fn($member) => $member->id, $mailing->unreachables));
        //the mailing in progress is kept in session as data: it must be serializable
        $this->assertIsArray(unserialize(serialize($this->session->mailing_draft)));

        //every recipient removed
        $request = $this->createRequest('mailingRecipients', [], 'POST')
            ->withParsedBody([]);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $this->assertStringContainsString('No member selected (yet).', (string)$test_response->getBody());
        $this->assertCount(0, self::notNull($this->getKeptMailing())->recipients);
        $this->assertCount(0, self::notNull($this->getKeptMailing())->unreachables);

        unset($this->session->mailing_draft);
        $this->preferences->pref_mail_method = $mail_method;
        $this->login->logOut();
    }

    /**
     * Test group managers can only add members of groups they manage as recipients
     */
    public function testGroupManagerRecipientsSelection(): void
    {
        $mail_method = $this->preferences->pref_mail_method;
        $this->preferences->pref_mail_method = GaletteMail::METHOD_PHPMAIL;
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'mailing:send');

        $member_two = $this->getMemberTwo();
        $group = $this->logGroupManager();
        $this->session->mailing_draft = $this->container->make(\Galette\Core\Mailing::class, ['members' => []])->toDraft();

        //member two is not part of a managed group
        $request = $this->createRequest('mailingRecipientRow', [], 'POST')
            ->withParsedBody(['id_adh' => (string)$member_two->id]);
        $test_response = $this->app->handle($request);
        $this->assertSame(404, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'requested 1 member(s), only 0 are accessible or exist.');

        $request = $this->createRequest('mailingRecipients', [], 'POST')
            ->withParsedBody(['recipients' => [(string)$member_two->id]]);
        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'requested 1 member(s), only 0 are accessible or exist.');
        $this->assertCount(0, self::notNull($this->getKeptMailing())->recipients);

        $this->assertTrue($group->setMembers([$member_two]));
        $request = $this->createRequest('mailingRecipientRow', [], 'POST')
            ->withParsedBody(['id_adh' => (string)$member_two->id]);
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $this->assertStringContainsString(
            'id="recipient_row_' . $member_two->id . '"',
            (string)$test_response->getBody()
        );

        //mailings disabled for group managers
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'mailing:send');
        $this->expectAuthMiddlewareRefused($this->app->handle($request));

        unset($this->session->mailing_draft);
        $this->preferences->pref_mail_method = $mail_method;
        $this->login->logOut();
    }

    /**
     * Get the mailing kept in session, if any
     */
    private function getKeptMailing(): ?Mailing
    {
        $draft = $this->session->mailing_draft ?? null;
        if (!is_array($draft)) {
            return null;
        }
        return $this->container->make(Mailing::class)->restoreDraft($draft);
    }

    /**
     * Compose a mailing: checks, preview, reset and save
     */
    public function testCompose(): void
    {
        $this->prepareMailing();

        $request = $this->mailingRequest('mailing_go', ['mailing_objet' => ' ', 'mailing_corps' => '']);
        $this->expectRedirect(
            $this->app->handle($request),
            $this->routeparser->urlFor('mailing'),
            ['error_detected' => ['Please type an object for the message.', 'Please enter a message.']]
        );
        $this->assertSame(Mailing::STEP_START, self::notNull($this->getKeptMailing())->current_step);

        $this->expectRedirect(
            $this->app->handle($this->mailingRequest('mailing_go')),
            $this->routeparser->urlFor('mailing')
        );
        $mailing = self::notNull($this->getKeptMailing());
        $this->assertSame(Mailing::STEP_PREVIEW, $mailing->current_step);
        $this->assertSame('Test mailing subject', $mailing->subject);
        $this->assertCount(2, $mailing->recipients);

        $test_response = $this->app->handle($this->createRequest('mailing'));
        $this->expectOK($test_response);
        $this->assertStringContainsString('Test mailing subject', (string)$test_response->getBody());

        $this->expectRedirect(
            $this->app->handle($this->mailingRequest('mailing_reset')),
            $this->routeparser->urlFor('mailing')
        );
        $this->assertSame(Mailing::STEP_START, self::notNull($this->getKeptMailing())->current_step);

        $this->expectRedirect(
            $this->app->handle($this->mailingRequest('mailing_save')),
            $this->routeparser->urlFor('mailings'),
            ['success_detected' => ['Mailing has been successfully saved.']]
        );
        $this->assertNull($this->getKeptMailing());
        $stored = $this->getStoredMailings();
        $this->assertCount(1, $stored);
        $this->assertSame('Test mailing subject', $stored[0]->mailing_subject);
        $this->assertEmpty($stored[0]->mailing_sent);

        //nothing has been sent
        $this->assertSame([], $this->getRecordedMails());
    }

    /**
     * Mailing cannot start without recipients, nor with email disabled
     */
    public function testCannotStart(): void
    {
        $this->prepareMailing();

        $this->session->{$this->getMailingFilterName()} = new MembersList($this->preferences);
        $this->expectRedirect(
            $this->app->handle($this->mailingRequest('mailing_go')),
            $this->routeparser->urlFor('members'),
            ['error_detected' => ['No member selected for mailing!']]
        );
        $this->expectLogEntry(\Analog\Analog::WARNING, 'No member selected for mailing');

        $this->preferences->pref_mail_method = GaletteMail::METHOD_DISABLED;
        $this->expectRedirect(
            $this->app->handle($this->mailingRequest('mailing_confirm')),
            $this->routeparser->urlFor('slash'),
            ['error_detected' => ['Trying to load mailing while email is disabled in preferences.']]
        );

        $this->assertSame([], $this->getRecordedMails());
        $this->assertSame([], $this->getStoredMailings());
    }

    /**
     * HTML choice is kept from the preview step, displayed when JavaScript is disabled
     */
    public function testPreviewStepKeepsHtml(): void
    {
        foreach ([true, false] as $html) {
            foreach (['mailing_confirm', 'mailing_reset'] as $action) {
                $this->prepareMailing();
                $this->expectRedirect(
                    $this->app->handle(
                        $this->mailingRequest('mailing_go', $html ? ['mailing_html' => '1'] : [])
                    ),
                    $this->routeparser->urlFor('mailing')
                );

                $test_response = $this->app->handle($this->createRequest('mailing'));
                $this->expectOK($test_response);

                //post back what the preview step holds, as a browser would do
                preg_match_all(
                    '/<input type="hidden" name="([^"]+)" value="([^"]*)"/',
                    (string)$test_response->getBody(),
                    $fields
                );
                $values = array_map(html_entity_decode(...), array_combine($fields[1], $fields[2]));
                $this->assertSame('Test mailing subject', $values['mailing_objet']);

                $this->app->handle(
                    $this->createRequest('doMailing', [], 'POST')->withParsedBody($values + [$action => '1'])
                );
                $this->flash_data = [];

                if ($action === 'mailing_reset') {
                    $this->assertSame($html, self::notNull($this->getKeptMailing())->html);
                    continue;
                }
                $mails = $this->getRecordedMails();
                $this->assertCount(1, $mails);
                $this->assertSame($html, str_contains($mails[0]['body'], '<div'));
            }
        }
    }

    /**
     * Send a mailing
     */
    public function testSend(): void
    {
        $recipients = $this->prepareMailing();
        $this->session->redirect_mailing = $this->routeparser->urlFor('mailings');

        $this->expectRedirect(
            $this->app->handle($this->mailingRequest('mailing_confirm', ['mailing_html' => '1'])),
            $this->routeparser->urlFor('mailings'),
            ['success_detected' => ['Mailing has been successfully sent!']]
        );

        $mails = $this->getRecordedMails();
        $this->assertCount(1, $mails);
        $mail = $mails[0];
        $this->assertTrue($mail['ok']);
        $this->assertSame('Test mailing subject', $mail['subject']);
        $this->assertStringContainsString('Test mailing body', $mail['body']);
        //members are hidden from each other, the sender is the main recipient
        $this->assertSame(1, $mail['to']);
        $this->assertSame(2, $mail['bcc']);
        $this->assertSame([$this->preferences->pref_email], array_slice($mail['recipients'], 0, 1));
        $this->assertEqualsCanonicalizing($recipients, array_slice($mail['recipients'], 1));

        $stored = $this->getStoredMailings();
        $this->assertCount(1, $stored);
        $this->assertNotEmpty($stored[0]->mailing_sent);
        $this->assertNull($this->getKeptMailing());
        $this->assertNull($this->session->redirect_mailing ?? null);
    }

    /**
     * A mailing that could not be sent can be sent again
     */
    public function testSendError(): void
    {
        $this->prepareMailing(fail_on: [1]);

        $this->expectRedirect(
            $this->app->handle($this->mailingRequest('mailing_confirm')),
            $this->routeparser->urlFor('mailing'),
            ['error_detected' => ['Recorded failure for message 1']]
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, '[Mailings] Message was not sent.');

        //what has been composed is kept, nothing is stored
        $this->assertSame(Mailing::STEP_START, self::notNull($this->getKeptMailing())->current_step);
        $this->assertSame('Test mailing subject', self::notNull($this->getKeptMailing())->subject);
        $this->assertSame([], $this->getStoredMailings());
        $this->assertCount(1, $this->getRecordedMails());
    }

    /**
     * A mailing that has partly left is stored, and not offered again
     */
    public function testSendPartial(): void
    {
        $recipients = $this->prepareMailing(fail_on: [2]);
        $this->preferences->pref_mail_batch_size = 1;

        $this->expectRedirect(
            $this->app->handle($this->mailingRequest('mailing_confirm')),
            $this->routeparser->urlFor('mailings'),
            [
                'error_detected' => [
                    'Recorded failure for message 2',
                    'The mailing has only been sent to 1 recipient(s) out of 2. It has been stored, unsent, so you can check what has been delivered before sending it again.'
                ]
            ]
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, '[Mailings] Message was only partly sent, to 1 of 2 recipient(s).');

        $mails = $this->getRecordedMails();
        $this->assertCount(2, $mails);
        $this->assertSame([true, false], array_column($mails, 'ok'));
        $this->assertSame(1, $mails[0]['bcc']);
        $this->assertSame(1, $mails[1]['bcc']);

        $stored = $this->getStoredMailings();
        $this->assertCount(1, $stored);
        $this->assertEmpty($stored[0]->mailing_sent);
        $this->assertNull($this->getKeptMailing());
        $this->assertCount(2, $recipients);
    }

    /**
     * With sending limits, mailing is queued then sent from the progress page
     */
    public function testQueued(): void
    {
        $recipients = $this->prepareMailing();
        $this->preferences->pref_mail_daily_limit = 10;

        $test_response = $this->app->handle($this->mailingRequest('mailing_confirm'));
        $stored = $this->getStoredMailings();
        $this->assertCount(1, $stored);
        $mailing_id = (int)$stored[0]->mailing_id;
        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('mailingQueue', ['id' => (string)$mailing_id])
        );
        $this->assertEmpty($stored[0]->mailing_sent);
        $this->assertNull($this->getKeptMailing());
        //nothing has been sent yet
        $this->assertSame([], $this->getRecordedMails());

        $test_response = $this->app->handle($this->createRequest('mailingQueue', ['id' => (string)$mailing_id]));
        $this->expectOK($test_response);

        $request = $this->createRequest('mailingProcessQueue', [], 'POST')
            ->withParsedBody(['id' => (string)$mailing_id]);
        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $progress = json_decode((string)$test_response->getBody(), associative: true);
        $this->assertSame(2, $progress['batch_sent']);
        $this->assertSame(0, $progress['batch_failed']);
        $this->assertTrue($progress['done']);

        $mails = $this->getRecordedMails();
        $this->assertCount(1, $mails);
        $this->assertSame('Test mailing subject', $mails[0]['subject']);
        $this->assertEqualsCanonicalizing($recipients, array_slice($mails[0]['recipients'], 1));
        $this->assertNotEmpty($this->getStoredMailings()[0]->mailing_sent);
    }

    /**
     * Queued mailing that fails to leave stays in queue
     */
    public function testQueuedError(): void
    {
        $this->prepareMailing(fail_on: [1]);
        $this->preferences->pref_mail_daily_limit = 10;

        $this->app->handle($this->mailingRequest('mailing_confirm'));
        $mailing_id = (int)$this->getStoredMailings()[0]->mailing_id;

        $request = $this->createRequest('mailingProcessQueue', [], 'POST')
            ->withParsedBody(['id' => (string)$mailing_id]);
        $progress = json_decode((string)$this->app->handle($request)->getBody(), associative: true);
        $this->assertSame(0, $progress['batch_sent']);
        $this->assertFalse($progress['done']);
        $this->assertSame(2, $progress['remaining']);

        $select = $this->zdb->select(MailingQueue::TABLE);
        $select->where(['mailing_id' => $mailing_id]);
        foreach ($this->zdb->execute($select) as $row) {
            $this->assertSame(MailingQueue::STATUS_PENDING, (int)$row->status);
            $this->assertSame(1, (int)$row->attempts);
            $this->assertSame('Recorded failure for message 1', $row->last_error);
        }
        $this->assertEmpty($this->getStoredMailings()[0]->mailing_sent);
    }

    /**
     * Done and cancel give up current mailing
     */
    public function testDoneCancel(): void
    {
        $this->prepareMailing();

        foreach (['mailing_done' => 'mailings', 'mailing_cancel' => 'members'] as $action => $route) {
            //where the mailing has been started from, members list by default
            if ($route === 'mailings') {
                $this->session->redirect_mailing = $this->routeparser->urlFor($route);
            }
            $this->app->handle($this->mailingRequest('mailing_go'));
            $this->assertNotNull($this->getKeptMailing());

            $this->expectRedirect(
                $this->app->handle($this->mailingRequest($action)),
                $this->routeparser->urlFor($route)
            );
            $this->assertNull($this->getKeptMailing());
            $this->assertNull($this->session->redirect_mailing ?? null);
            $this->assertNull($this->session->{$this->getMailingFilterName()} ?? null);

            //selection is gone, restore it
            $filters = new MembersList($this->preferences);
            $filters->selected = [self::notNull($this->getMemberOne()->id)];
            $this->session->{$this->getMailingFilterName()} = $filters;
        }
        $this->assertSame([], $this->getRecordedMails());
    }

    /**
     * Queued reminders are sent one by one from the progress page
     */
    public function testRemindersQueue(): void
    {
        $this->prepareMailing();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        $reminders = [];
        foreach ([$member_one, $member_two] as $member) {
            $reminder = $this->container->make(Reminder::class);
            $reminder->type = Reminder::LATE;
            $reminder->dest = $member;
            $reminders[] = $reminder;
        }
        $queue = $this->container->make(MailingQueue::class);
        $this->assertSame(2, $queue->enqueueReminders($reminders));

        $test_response = $this->app->handle($this->createRequest('remindersQueue'));
        $this->expectOK($test_response);
        $this->assertStringContainsString('Sending reminders', (string)$test_response->getBody());

        $request = $this->createRequest('remindersProcessQueue', [], 'POST');
        $progress = json_decode((string)$this->app->handle($request)->getBody(), associative: true);
        $this->assertSame(1, $progress['batch_sent']);
        $this->assertFalse($progress['done']);

        $progress = json_decode((string)$this->app->handle($request)->getBody(), associative: true);
        $this->assertSame(1, $progress['batch_sent']);
        $this->assertTrue($progress['done']);

        $mails = $this->getRecordedMails();
        $this->assertCount(2, $mails);
        $this->assertEqualsCanonicalizing(
            [[$member_one->getEmail()], [$member_two->getEmail()]],
            array_column($mails, 'recipients')
        );
        $this->assertSame([1, 1], array_column($mails, 'to'));
    }

    /**
     * Attachments that could run scripts are downloaded, not shown
     */
    public function testPreviewAttachmentTypes(): void
    {
        $member_two = $this->getMemberTwo();
        $insert = $this->zdb->insert(MailingHistory::TABLE);
        $insert->values([
            'mailing_sender' => null,
            'mailing_subject' => 'With attachments',
            'mailing_body' => 'See attached files',
            'mailing_date' => '2026-01-01 00:00:00',
            'mailing_recipients' => \Safe\json_encode([$member_two->id => $member_two->email]),
            'mailing_sent' => true
        ]);
        $this->zdb->execute($insert);
        $select = $this->zdb->select(MailingHistory::TABLE);
        $select->where(['mailing_subject' => 'With attachments']);
        $mailing_id = (int)$this->zdb->executeRow($select)->mailing_id;

        //listed in alphabetical order
        $files = [
            'a.pdf' => ["%PDF-1.4\n%%EOF\n", 'application/pdf', ''],
            'b.html' => [
                '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>',
                'application/octet-stream',
                "attachment; filename*=UTF-8''b.html"
            ],
            'c.svg' => [
                '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
                'application/octet-stream',
                "attachment; filename*=UTF-8''c.svg"
            ],
            'd.txt' => ['Some text', 'text/plain', ''],
            //type comes from the name, not from the contents
            'e.txt' => ['<!DOCTYPE html><html><body>Some text</body></html>', 'text/plain', ''],
        ];
        $dir = GALETTE_ATTACHMENTS_PATH . $mailing_id . '/';
        \Safe\mkdir($dir, recursive: true);
        foreach ($files as $name => [$contents]) {
            \Safe\file_put_contents($dir . $name, $contents);
        }

        try {
            $this->logSuperAdmin();
            $pos = 0;
            foreach ($files as $name => [$contents, $mime, $disposition]) {
                $request = $this->createRequest(
                    'previewAttachment',
                    ['id' => (string)$mailing_id, 'pos' => (string)$pos++]
                );
                $test_response = $this->app->handle($request);

                $this->assertSame(200, $test_response->getStatusCode(), $name);
                $this->assertSame($mime, $test_response->getHeaderLine('Content-Type'), $name);
                $this->assertSame('nosniff', $test_response->getHeaderLine('X-Content-Type-Options'), $name);
                $this->assertSame($disposition, $test_response->getHeaderLine('Content-Disposition'), $name);
                $this->assertSame($contents, (string)$test_response->getBody(), $name);
            }

            //no such attachment
            $request = $this->createRequest('previewAttachment', ['id' => (string)$mailing_id, 'pos' => '42']);
            $this->assertSame(404, $this->app->handle($request)->getStatusCode());
        } finally {
            $this->login->logOut();
            foreach (array_keys($files) as $name) {
                \Safe\unlink($dir . $name);
            }
            \Safe\rmdir($dir);
        }
    }

    /**
     * Store a mailing
     *
     * @param string               $subject Subject
     * @param array<string, mixed> $values  Other values
     *
     * @return int Mailing identifier
     */
    private function insertMailing(string $subject, array $values = []): int
    {
        $member_two = $this->getMemberTwo();
        $insert = $this->zdb->insert(MailingHistory::TABLE);
        $insert->values(
            $values + [
                'mailing_sender' => $this->getMemberOne()->id,
                'mailing_sender_name' => 'Secret Sender',
                'mailing_sender_address' => 'secret.sender@galette.eu',
                'mailing_subject' => $subject,
                'mailing_body' => 'Tom &amp; Jerry' . "\n" . 'second line',
                'mailing_date' => '2026-01-01 00:00:00',
                'mailing_recipients' => \Safe\json_encode([$member_two->id => 'Secret Recipient <' . $member_two->email . '>']),
                'mailing_sent' => true,
                'mailing_public' => true
            ]
        );
        $this->zdb->execute($insert);
        $select = $this->zdb->select(MailingHistory::TABLE);
        $select->where(['mailing_subject' => $subject]);
        return (int)$this->zdb->executeRow($select)->mailing_id;
    }

    /**
     * Test the public choice is kept from the form to the sent mailing
     */
    public function testComposePublic(): void
    {
        //private by default
        $this->prepareMailing();
        $this->app->handle($this->mailingRequest('mailing_confirm'));
        $this->expectFlashData(['success_detected' => ['Mailing has been successfully sent!']]);
        $stored = $this->getStoredMailings();
        $this->assertCount(1, $stored);
        $this->assertFalse((bool)$stored[0]['mailing_public']);
        $this->zdb->execute($this->zdb->delete(MailingHistory::TABLE));

        //previewed, then sent
        $this->prepareMailing();
        $this->app->handle($this->mailingRequest('mailing_go', ['mailing_public' => '1']));
        $this->assertTrue(self::notNull($this->getKeptMailing())->public);
        $body = (string)$this->app->handle($this->createRequest('mailing'))->getBody();
        $this->assertStringContainsString('<input type="hidden" name="mailing_public" value="1"/>', $body);
        $this->app->handle($this->mailingRequest('mailing_confirm', ['mailing_public' => '1']));
        $this->expectFlashData(['success_detected' => ['Mailing has been successfully sent!']]);
        $stored = $this->getStoredMailings();
        $this->assertCount(1, $stored);
        $this->assertTrue((bool)$stored[0]['mailing_public']);
        $this->zdb->execute($this->zdb->delete(MailingHistory::TABLE));

        //queued
        $this->prepareMailing();
        $this->preferences->pref_mail_hourly_limit = 10;
        $this->app->handle($this->mailingRequest('mailing_confirm', ['mailing_public' => '1']));
        $stored = $this->getStoredMailings();
        $this->assertCount(1, $stored);
        $this->assertTrue((bool)$stored[0]['mailing_public']);
        $this->assertFalse((bool)$stored[0]['mailing_sent']);
    }

    /**
     * Test the public choice is reserved to those who can browse mailings history
     */
    public function testComposePublicWithoutHistory(): void
    {
        $this->prepareMailing();
        $this->assertStringContainsString(
            'name="mailing_public"',
            (string)$this->app->handle($this->createRequest('mailing'))->getBody()
        );
        $filters = $this->session->{$this->getMailingFilterName()};
        $this->login->logOut();

        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'mailing:send');
        $this->logGroupManager();
        //the only one of the group
        $filters->selected = [self::notNull($this->getMemberOne()->id)];
        $this->session->{$this->getMailingFilterName()} = $filters;
        unset($this->session->mailing_draft);

        $test_response = $this->app->handle($this->createRequest('mailing'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('name="mailing_objet"', $body);
        $this->assertStringNotContainsString('mailing_public', $body);

        //neither can it be forged
        $this->app->handle($this->mailingRequest('mailing_go', ['mailing_public' => '1']));
        $mailing = self::notNull($this->getKeptMailing());
        $this->assertSame('Test mailing subject', $mailing->subject);
        $this->assertFalse($mailing->public);

        //a choice already made is left as it is
        $mailing->public = true;
        $this->session->mailing_draft = $mailing->toDraft();
        $this->app->handle($this->mailingRequest('mailing_go'));
        $this->assertTrue(self::notNull($this->getKeptMailing())->public);
    }

    /**
     * Test making a mailing public or private from the history
     */
    public function testSetPublic(): void
    {
        $id = $this->insertMailing('To publish', ['mailing_public' => false]);
        $is_public = fn(): bool => (bool)$this->getStoredMailings()[0]['mailing_public'];
        $request = fn(string $state, int $mailing_id): \Psr\Http\Message\ServerRequestInterface
            => $this->createRequest('setMailingPublic', ['id' => (string)$mailing_id, 'state' => $state], 'POST');

        //sending mailings is not enough
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'mailing:send');
        $this->logGroupManager();
        $this->expectAuthMiddlewareRefused($this->app->handle($request('public', $id)));
        $this->assertFalse($is_public());
        $this->login->logOut();

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request('public', $id));
        $this->assertSame(['Location' => [$this->routeparser->urlFor('mailings')]], $test_response->getHeaders());
        $this->expectFlashData(['success_detected' => ['Mailing is now public.']]);
        $this->assertTrue($is_public());

        $this->app->handle($request('private', $id));
        $this->expectFlashData(['success_detected' => ['Mailing is now private.']]);
        $this->assertFalse($is_public());

        $this->app->handle($request('public', $id + 1000));
        $this->expectFlashData(['error_detected' => ['Mailing does not exist.']]);
    }

    /**
     * Test public pages, as an anonymous visitor
     */
    public function testPublicPages(): void
    {
        $public = $this->insertMailing('Public one');
        $script = $this->insertMailing('Public HTML', ['mailing_body' => '<p>Hello</p><script>alert(1)</script>']);
        $hidden = [
            $this->insertMailing('Private one', ['mailing_public' => false]),
            $this->insertMailing('Public draft', ['mailing_sent' => false]),
            $public + 1000
        ];
        $dirs = [];
        foreach ([$public, $hidden[0], $hidden[1]] as $id) {
            $dirs[] = $dir = GALETTE_ATTACHMENTS_PATH . $id . '/';
            \Safe\mkdir($dir, recursive: true);
            \Safe\file_put_contents($dir . 'a.html', '<!DOCTYPE html><html><body>Attached</body></html>');
        }

        $secrets = [
            'Secret Sender',
            'secret.sender@galette.eu',
            'Secret Recipient',
            $this->getMemberOne()->getEmail(),
            $this->getMemberTwo()->getEmail()
        ];
        $this->login->logOut();
        $this->preferences->pref_bool_publicpages = true;
        $this->preferences->pref_publicpages_visibility_generic = PublicPageVisibility::Hidden->value;
        $this->preferences->pref_publicpages_visibility_mailings = PublicPageVisibility::Everyone->value;

        try {
            $test_response = $this->app->handle($this->createRequest('publicMailingsList'));
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString('Public one', $body);
            $this->assertStringContainsString($this->routeparser->urlFor('publicMailing', ['id' => (string)$public]), $body);
            $this->assertStringNotContainsString('Private one', $body);
            $this->assertStringNotContainsString('Public draft', $body);
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $body);
            }

            $test_response = $this->app->handle($this->createRequest('publicMailing', ['id' => (string)$public]));
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString("Tom &amp; Jerry<br />\nsecond line", $body);
            $this->assertStringContainsString('2026-01-01', $body);
            $this->assertStringContainsString('a.html', $body);
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $body);
            }

            //messages from former releases are cleaned as well
            $test_response = $this->app->handle($this->createRequest('publicMailing', ['id' => (string)$script]));
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString('<p>Hello</p>', $body);
            $this->assertStringNotContainsString('alert(1)', $body);

            $test_response = $this->app->handle(
                $this->createRequest('publicMailingAttachment', ['id' => (string)$public, 'pos' => '0'])
            );
            $this->assertSame(200, $test_response->getStatusCode());
            $this->assertStringContainsString('Attached', (string)$test_response->getBody());
            $this->assertSame('nosniff', $test_response->getHeaderLine('X-Content-Type-Options'));
            $this->assertStringStartsWith('attachment;', $test_response->getHeaderLine('Content-Disposition'));

            $test_response = $this->app->handle(
                $this->createRequest('publicMailingAttachment', ['id' => (string)$public, 'pos' => '42'])
            );
            $this->assertSame(404, $test_response->getStatusCode());

            //private, not sent and unknown mailings all get the same answer
            foreach ($hidden as $id) {
                $test_response = $this->app->handle($this->createRequest('publicMailing', ['id' => (string)$id]));
                $this->assertSame(404, $test_response->getStatusCode());
                $test_response = $this->app->handle(
                    $this->createRequest('publicMailingAttachment', ['id' => (string)$id, 'pos' => '0'])
                );
                $this->assertSame(404, $test_response->getStatusCode());
                $this->assertStringNotContainsString('Attached', (string)$test_response->getBody());
            }
        } finally {
            foreach ($dirs as $dir) {
                \Safe\unlink($dir . 'a.html');
                \Safe\rmdir($dir);
            }
            $this->preferences->load();
        }
    }

    /**
     * Test order and number of rows of the public list
     */
    public function testPublicListOptions(): void
    {
        $this->login->logOut();
        $this->preferences->pref_bool_publicpages = true;
        $this->preferences->pref_publicpages_visibility_generic = PublicPageVisibility::Hidden->value;
        $this->preferences->pref_publicpages_visibility_mailings = PublicPageVisibility::Everyone->value;
        $filters = fn(): \Galette\Filters\MailingsList => $this->session->public_mailings_filter;

        try {
            $test_response = $this->app->handle(
                $this->createRequest('filterPublicMailingsList', [], 'POST')->withParsedBody(['nbshow' => '50'])
            );
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('publicMailingsList')]],
                $test_response->getHeaders()
            );
            $this->assertSame(50, $filters()->show);

            //only what is displayed can be ordered
            $sender = (string)\Galette\Filters\MailingsList::ORDERBY_SENDER;
            $this->expectOK($this->app->handle($this->createRequest('publicMailingsList', ['option' => 'order', 'value' => $sender])));
            $this->assertSame(\Galette\Filters\MailingsList::ORDERBY_DATE, $filters()->orderby);
        } finally {
            $this->preferences->load();
        }
    }

    /**
     * Every public mailings route follows the visibility of the page, not the default one
     */
    public function testPublicPagesVisibility(): void
    {
        $id = (string)$this->insertMailing('Public one');
        $this->login->logOut();
        $this->preferences->pref_bool_publicpages = true;
        $this->preferences->pref_publicpages_visibility_generic = PublicPageVisibility::Everyone->value;
        $this->preferences->pref_publicpages_visibility_mailings = PublicPageVisibility::Hidden->value;

        try {
            $requests = [
                $this->createRequest('publicMailingsList'),
                $this->createRequest('publicMailingsList', ['option' => 'page', 'value' => '1']),
                $this->createRequest('filterPublicMailingsList', [], 'POST')->withParsedBody(['nbshow' => '50']),
                $this->createRequest('publicMailing', ['id' => $id]),
                $this->createRequest('publicMailingAttachment', ['id' => $id, 'pos' => '0'])
            ];
            foreach ($requests as $request) {
                $test_response = $this->app->handle($request);
                $this->assertSame(302, $test_response->getStatusCode());
                $this->assertSame(['Location' => ['/']], $test_response->getHeaders());
                $this->expectFlashData(['error_detected' => ['Unauthorized']]);
            }
        } finally {
            $this->preferences->load();
        }
    }

    /**
     * Attachments are removed from a POST request only
     */
    public function testRemoveAttachment(): void
    {
        $this->logSuperAdmin();
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_PHPMAIL;

        $insert = $this->zdb->insert(MailingHistory::TABLE);
        $insert->values([
            'mailing_sender' => null,
            'mailing_subject' => 'Draft with attachment',
            'mailing_body' => 'See attached file',
            'mailing_date' => '2026-01-01 00:00:00',
            'mailing_recipients' => '[]',
            'mailing_sent' => false
        ]);
        $this->zdb->execute($insert);
        $select = $this->zdb->select(MailingHistory::TABLE);
        $select->where(['mailing_subject' => 'Draft with attachment']);
        $mailing_id = (int)$this->zdb->executeRow($select)->mailing_id;

        $dir = GALETTE_ATTACHMENTS_PATH . $mailing_id . '/';
        \Safe\mkdir($dir, recursive: true);
        \Safe\file_put_contents($dir . 'note.txt', 'Some text');

        try {
            $test_response = $this->app->handle($this->createRequest(
                route_name: 'mailing',
                query_params: ['from' => (string)$mailing_id, 'remove_attachment' => 'note.txt']
            ));
            $this->assertSame(200, $test_response->getStatusCode());
            $this->assertFileExists($dir . 'note.txt');

            $test_response = $this->app->handle(
                $this->createRequest('doMailing', [], 'POST')->withParsedBody(['remove_attachment' => 'note.txt'])
            );
            $this->assertSame(301, $test_response->getStatusCode());
            $this->assertSame($this->routeparser->urlFor('mailing'), $test_response->getHeaderLine('Location'));
            $this->assertFileDoesNotExist($dir . 'note.txt');
        } finally {
            unset($this->session->mailing_draft);
            $this->login->logOut();
            if (file_exists($dir . 'note.txt')) {
                \Safe\unlink($dir . 'note.txt');
            }
            \Safe\rmdir($dir);
        }
    }
}
