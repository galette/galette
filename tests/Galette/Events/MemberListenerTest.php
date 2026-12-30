<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Events;

use Galette\Core\GaletteMail;
use Galette\Tests\Fixtures\RecordingMemberListener;
use Galette\Tests\GaletteTestCase;

/**
 * Member events listener tests
 *
 * Emails are recorded instead of being sent.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MemberListenerTest extends GaletteTestCase
{
    protected int $seed = 20261031101512;

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->cleanMembers();
        parent::tearDown();
    }

    /**
     * Get listener, with emailing enabled
     */
    private function getListener(): RecordingMemberListener
    {
        $this->preferences->pref_mail_method = GaletteMail::METHOD_SMTP;
        $this->preferences->pref_email = 'sender@example.com';
        $this->preferences->pref_email_newadh = 'admin1@example.com,admin2@example.com';
        $this->preferences->pref_bool_mailadh = false;

        return new RecordingMemberListener(
            preferences: $this->preferences,
            routeparser: $this->routeparser,
            history: $this->history,
            flash: $this->flash,
            login: $this->login,
            zdb: $this->zdb,
            factory: $this->container->get(\Galette\Core\ObjectFactory::class)
        );
    }

    /**
     * Get flash messages added during the test
     *
     * @return array<string, array<int, string>>
     */
    private function getFlashMessages(): array
    {
        return $this->flash_data['slimFlash'] ?? [];
    }

    /**
     * Get history entries actions
     *
     * @return array<int, string>
     */
    private function getHistoryActions(): array
    {
        $select = $this->zdb->select(\Galette\Core\History::TABLE);
        $select->columns(['action_log']);
        $actions = [];
        foreach ($this->zdb->execute($select) as $row) {
            $actions[] = $row->action_log;
        }
        return $actions;
    }

    /**
     * New member gets their account email
     */
    public function testMemberAddedSendsAccountEmail(): void
    {
        $member = $this->getMemberOne();
        $listener = $this->getListener();

        $member->setSendmail();
        $listener->memberAdded($member);

        $sent = $listener->getSentMessages();
        $this->assertCount(1, $sent);
        $this->assertTrue($sent[0]['ok']);
        $this->assertSame([$member->getEmail()], $sent[0]['recipients']);
        $this->assertStringContainsString('Your identifiers', $sent[0]['subject']);
        //password link and username are set
        $this->assertStringContainsString(self::notNull($member->login), $sent[0]['body']);
        $this->assertStringNotContainsString('{CHG_PWD_URI}', $sent[0]['body']);
        $this->assertStringNotContainsString('{LINK_VALIDITY}', $sent[0]['body']);

        $expected = "New account email sent to '" . $member->sname . ' (' . $member->getEmail() . ")'.";
        $this->assertSame(
            ['success_detected' => [$expected]],
            $this->getFlashMessages()
        );
        $this->assertContains($expected, $this->getHistoryActions());
    }

    /**
     * Nothing is sent to the member when they have not asked for it
     */
    public function testMemberAddedWithoutSendmail(): void
    {
        $member = $this->getMemberOne();
        $listener = $this->getListener();

        $listener->memberAdded($member);

        $this->assertCount(0, $listener->mails);
        $this->assertSame([], $this->getFlashMessages());
    }

    /**
     * Administrators are notified of new members
     */
    public function testMemberAddedNotifiesAdmins(): void
    {
        $member = $this->getMemberOne();
        $listener = $this->getListener();
        $this->preferences->pref_bool_mailadh = true;

        $listener->memberAdded($member);

        $sent = $listener->getSentMessages();
        $this->assertCount(1, $sent);
        $this->assertTrue($sent[0]['ok']);
        $this->assertContains('admin1@example.com', $sent[0]['recipients']);
        $this->assertContains('admin2@example.com', $sent[0]['recipients']);
        $this->assertNotContains($member->getEmail(), $sent[0]['recipients']);
        $this->assertStringContainsString(
            'New registration from ' . $member->sname,
            $sent[0]['subject']
        );

        $expected = "New account email sent to admin for '" . $member->sname . ' (' . $member->getEmail() . ")'.";
        $this->assertSame(
            ['success_detected' => [$expected]],
            $this->getFlashMessages()
        );
        $this->assertContains($expected, $this->getHistoryActions());
    }

    /**
     * Members with the same name are logged, and listed in administrators email,
     * even when nobody is logged in, as on self registration
     */
    public function testMemberAddedWithHomonyms(): void
    {
        $member_one = $this->getMemberOne();
        $homonym = $this->createMember([
            'nom_adh' => 'DURAND',
            'prenom_adh' => 'rene',
            'login_adh' => 'homonym' . $this->seed,
            'fingerprint' => 'FAKER' . $this->seed
        ]);
        $this->assertFalse($this->login->isLogged());
        $history_entry = 'Members with the same name: #' . $member_one->id;
        $member_url = $this->routeparser->urlFor('member', ['id' => (string)$member_one->id]);

        //storing has already been notified
        $this->zdb->execute($this->zdb->delete(\Galette\Core\History::TABLE));
        $listener = $this->getListener();
        $this->preferences->pref_bool_mailadh = true;
        $listener->memberAdded($homonym);

        $sent = $listener->getSentMessages();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('Members with the same name already exist', $sent[0]['body']);
        $this->assertStringContainsString('- DURAND René (Birth date: ', $sent[0]['body']);
        $this->assertStringContainsString($member_url, $sent[0]['body']);
        $this->assertContains($history_entry, $this->getHistoryActions());

        //nothing when turned off
        $this->zdb->execute($this->zdb->delete(\Galette\Core\History::TABLE));
        $this->preferences->pref_bool_dedup_check = false;
        $listener = $this->getListener();
        $this->preferences->pref_bool_mailadh = true;
        $listener->memberAdded($homonym);
        $this->preferences->pref_bool_dedup_check = true;

        $sent = $listener->getSentMessages();
        $this->assertCount(1, $sent);
        $this->assertStringNotContainsString('Members with the same name', $sent[0]['body']);
        $this->assertNotContains($history_entry, $this->getHistoryActions());
    }

    /**
     * Member gets an email when their account has been edited
     */
    public function testMemberEditedSendsEmail(): void
    {
        $member = $this->getMemberOne();
        $listener = $this->getListener();
        $this->preferences->pref_bool_mailadh = true;

        $member->setSendmail();
        $listener->memberEdited($member);

        //admins are not told about an edition made by someone else
        $sent = $listener->getSentMessages();
        $this->assertCount(1, $sent);
        $this->assertSame([$member->getEmail()], $sent[0]['recipients']);
        $this->assertStringContainsString('Your account has been modified', $sent[0]['subject']);

        $expected = "Account modification email sent to '" . $member->sname . ' (' . $member->getEmail() . ")'.";
        $this->assertSame(
            ['success_detected' => [$expected]],
            $this->getFlashMessages()
        );
    }

    /**
     * Administrators are notified when a member edits their own account
     */
    public function testOwnAccountEditionNotifiesAdmins(): void
    {
        $member = $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $listener = $this->getListener();
        $this->preferences->pref_bool_mailadh = true;

        $listener->memberEdited($member);

        $sent = $listener->getSentMessages();
        $this->assertCount(1, $sent);
        $this->assertContains('admin1@example.com', $sent[0]['recipients']);
        $this->assertContains('admin2@example.com', $sent[0]['recipients']);
        $this->assertStringContainsString(
            'Account ' . $member->sname . ' has been modified',
            $sent[0]['subject']
        );
        $this->assertSame(
            ['success_detected' => ['Account modification email sent to admin.']],
            $this->getFlashMessages()
        );
    }

    /**
     * Sending failures are reported
     */
    public function testSendingFailures(): void
    {
        $member = $this->getMemberOne();
        $listener = $this->getListener();
        $listener->fail = true;
        $this->preferences->pref_bool_mailadh = true;

        $member->setSendmail();
        $listener->memberAdded($member);

        //both messages have been tried
        $sent = $listener->getSentMessages();
        $this->assertCount(2, $sent);
        $this->assertFalse($sent[0]['ok']);
        $this->assertFalse($sent[1]['ok']);

        $member_str = $member->sname . ' (' . $member->getEmail() . ')';
        $expected = [
            "A problem happened while sending account email to '" . $member_str . "'",
            "A problem happened while sending email to admin for account '" . $member_str . "'."
        ];
        $this->assertSame(
            ['warning_detected' => $expected],
            $this->getFlashMessages()
        );
        $actions = $this->getHistoryActions();
        foreach ($expected as $msg) {
            $this->assertContains($msg, $actions);
        }

        //edition failures
        $listener->mails = [];
        $this->flash_data['slimFlash'] = [];
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $listener->memberEdited($member);
        $this->assertCount(2, $listener->getSentMessages());
        $this->assertSame(
            [
                'warning_detected' => [
                    "A problem happened while sending account email to '" . $member_str . "'",
                    'A problem happened while sending account email to admin'
                ]
            ],
            $this->getFlashMessages()
        );
    }

    /**
     * Nothing is sent when emailing is disabled
     */
    public function testMailDisabled(): void
    {
        $member = $this->getMemberOne();
        $listener = $this->getListener();
        $this->preferences->pref_bool_mailadh = true;
        $this->preferences->pref_mail_method = GaletteMail::METHOD_DISABLED;

        $member->setSendmail();
        $listener->memberAdded($member);

        $this->assertCount(0, $listener->mails);
        $this->assertSame(
            [
                'warning_detected' => [
                    'You asked Galette to send a confirmation email to the member, but email has been disabled in the preferences.'
                ]
            ],
            $this->getFlashMessages()
        );
    }

    /**
     * Storing a new member reaches the listener from the container dispatcher
     */
    public function testAddReachesListener(): void
    {
        $this->preferences->pref_mail_method = GaletteMail::METHOD_DISABLED;
        $this->preferences->pref_bool_mailadh = false;

        $this->logSuperAdmin();
        $member = $this->container->make(\Galette\Entity\Adherent::class);
        $this->assertTrue($member->check($this->dataAdherentOne(), [], []));
        $member->setSendmail();
        $this->assertTrue($member->store());
        $this->login->logOut();

        $this->assertContains(
            'You asked Galette to send a confirmation email to the member, but email has been disabled in the preferences.',
            $this->getFlashMessages()['warning_detected'] ?? []
        );
    }

    /**
     * Storing an existing member reaches the listener from the container dispatcher
     */
    public function testStoreReachesListener(): void
    {
        $member = $this->getMemberOne();
        $this->preferences->pref_mail_method = GaletteMail::METHOD_DISABLED;
        $this->preferences->pref_bool_mailadh = false;

        $this->logSuperAdmin();
        $member->setSendmail();
        $this->assertTrue($member->store());
        $this->login->logOut();

        $this->assertContains(
            'You asked Galette to send a confirmation email to the member, but email has been disabled in the preferences.',
            $this->getFlashMessages()['warning_detected'] ?? []
        );
    }

    /**
     * A member without email address is written to through its parents
     */
    public function testMemberEmailsToParents(): void
    {
        $this->logSuperAdmin();
        $cid = self::notNull($this->createChildOfBoth(first_readonly: true, data: ['login_adh' => 'johny' . $this->seed])->id);
        $first = $this->getMemberOne();
        $second = $this->getMemberTwo();
        $child = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $cid]);
        $listener = $this->getListener();

        //the new account comes with a link to set its password: only for the parent that can change the member
        $child->setSendmail();
        $listener->memberAdded($child);
        $sent = $listener->getSentMessages();
        $this->assertCount(1, $sent);
        $this->assertSame([$second->email], $sent[0]['recipients']);
        $this->assertStringContainsString('Your identifiers', $sent[0]['subject']);
        $this->assertContains(
            "New account email sent to '" . $child->sname . ' (' . $second->email . ")'.",
            $this->getHistoryActions()
        );

        //both parents are told the account has been changed, each in its own message
        $listener = $this->getListener();
        $listener->memberEdited($child);
        $sent = $listener->getSentMessages();
        $this->assertCount(2, $sent);
        $this->assertSame([$first->email], $sent[0]['recipients']);
        $this->assertSame([$second->email], $sent[1]['recipients']);
        $actions = $this->getHistoryActions();
        $this->assertContains("Account modification email sent to '" . $child->sname . ' (' . $first->email . ")'.", $actions);
        $this->assertContains("Account modification email sent to '" . $child->sname . ' (' . $second->email . ")'.", $actions);

        //nobody to write to when no parent can change the member
        $update = $this->zdb->update(\Galette\Entity\Adherent::PARENTS_TABLE);
        $update->set(['can_edit' => false])->where(['id_adh' => $cid]);
        $this->zdb->execute($update);
        $child = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $cid]);
        $child->setSendmail();
        $listener = $this->getListener();
        $listener->memberAdded($child);
        $this->assertCount(0, $listener->getSentMessages());
        $this->assertContains(
            "- You can't send a confirmation by email if the member hasn't got an address!",
            $this->getFlashMessages()['error_detected'] ?? []
        );
    }
}
