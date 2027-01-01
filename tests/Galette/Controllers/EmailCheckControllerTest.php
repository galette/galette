<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers\tests\units;

use Galette\Core\AuthThrottle;
use Galette\Core\EmailCheck;
use Galette\Core\GaletteMail;
use Galette\Entity\Adherent;
use Galette\Tests\Fixtures\RecordsMails;
use Galette\Tests\GaletteRoutingTestCase;
use Psr\Http\Message\ResponseInterface;

use function Safe\preg_match;

/**
 * Confirmation of email addresses tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class EmailCheckControllerTest extends GaletteRoutingTestCase
{
    use RecordsMails;

    private const string NEW_EMAIL = 'brand.new@example.com';
    protected int $seed = 20261219111213;
    private Adherent $member;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->member = $this->getMemberOne();
        $this->preferences->pref_mail_method = GaletteMail::METHOD_PHPMAIL;
        $this->preferences->pref_email = 'sender@example.com';
        $this->preferences->pref_bool_mailadh = false;
        $this->recordMails();
    }

    /**
     * Log member one in
     */
    private function logMember(): void
    {
        $data = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($data['login_adh'], $data['mdp_adh']));
    }

    /**
     * Post to a route
     *
     * @param string              $route Route name
     * @param array<string,mixed> $post  Posted values
     * @param ?int                $id    Member identifier, member one per default
     */
    private function post(string $route, array $post = [], ?int $id = null): ResponseInterface
    {
        $request = $this->createRequest($route, ['id' => (string)($id ?? $this->member->id)], 'POST');
        return $this->app->handle($request->withParsedBody($post));
    }

    /**
     * Post the form of member one
     *
     * @param array<string,mixed> $changes Changed values
     */
    private function postMember(array $changes): ResponseInterface
    {
        return $this->post(
            'doEditMember',
            $changes + ['id_adh' => $this->member->id] + $this->dataAdherentOne()
        );
    }

    /**
     * Get a page
     *
     * @param string $route Route name
     */
    private function get(string $route): string
    {
        $test_response = $this->app->handle($this->createRequest($route, ['id' => (string)$this->member->id]));
        $this->expectOK($test_response);
        return (string)$test_response->getBody();
    }

    /**
     * Get the code of the last sent mail
     */
    private function lastCode(): string
    {
        $mails = $this->getRecordedMails();
        $this->assertNotEmpty($mails);
        $this->assertSame(1, preg_match('/\b\d{6}\b/', $mails[array_key_last($mails)]['body'], $matches));
        return $matches[0] ?? '';
    }

    /**
     * Read member one again
     */
    private function reload(): Adherent
    {
        $member = $this->container->make(Adherent::class);
        $this->assertTrue($member->load((int)$this->member->id));
        return $member;
    }

    /**
     * Get an URL about member one
     *
     * @param string $route Route name
     */
    private function url(string $route): string
    {
        return $this->routeparser->urlFor($route, ['id' => (string)$this->member->id]);
    }

    /**
     * New address is used once confirmed, and the former one is told
     */
    public function testChange(): void
    {
        $former = (string)$this->member->email;
        $this->logMember();

        $test_response = $this->postMember(['email_adh' => self::NEW_EMAIL, 'ville_adh' => 'Elsewhere']);
        $this->expectRedirect(
            $test_response,
            $this->url('emailCheck'),
            ['success_detected' => ['Member account has been modified.']]
        );

        //everything but the address is stored
        $member = $this->reload();
        $this->assertSame('Elsewhere', $member->town);
        $this->assertSame($former, $member->email);
        $this->assertFalse($member->isEmailVerified());

        $mails = $this->getRecordedMails();
        $this->assertCount(1, $mails);
        $this->assertSame([self::NEW_EMAIL], $mails[0]['recipients']);
        $this->assertStringNotContainsString('{', $mails[0]['body']);
        $code = $this->lastCode();

        foreach (['emailCheck', 'member', 'editMember'] as $route) {
            $this->assertStringContainsString(self::NEW_EMAIL, $this->get($route));
        }

        //storing the card again does not change anything
        $this->postMember([]);
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertCount(1, $this->getRecordedMails());

        $wrong = $code === '000000' ? '000001' : '000000';
        $this->expectRedirect(
            $this->post('doEmailCheck', ['code' => $wrong]),
            $this->url('emailCheck'),
            ['error_detected' => ['This is not the code we have sent. Please check it.']]
        );
        $this->assertSame($former, $this->reload()->email);

        $this->expectRedirect(
            $this->post('doEmailCheck', ['code' => $code]),
            $this->url('member'),
            ['success_detected' => ['The email address has been confirmed.']]
        );
        $member = $this->reload();
        $this->assertSame(self::NEW_EMAIL, $member->email);
        $this->assertTrue($member->isEmailVerified());
        $this->assertSame(date('Y-m-d'), $member->getEmailVerifiedDate());
        $this->assertStringContainsString('Address verified on', $this->get('member'));

        $mails = $this->getRecordedMails();
        $this->assertCount(2, $mails);
        $this->assertSame([$former], $mails[1]['recipients']);
        $this->assertStringNotContainsString(self::NEW_EMAIL, $mails[1]['body']);
        $this->assertStringNotContainsString('{', $mails[1]['body']);
    }

    /**
     * Members confirm their current address from their card
     */
    public function testConfirmCurrent(): void
    {
        $email = $this->member->email;
        $this->logMember();
        $this->assertStringContainsString($this->url('sendEmailCheck'), $this->get('member'));

        $this->expectRedirect($this->post('sendEmailCheck'), $this->url('emailCheck'));
        $this->expectRedirect(
            $this->post('doEmailCheck', ['code' => $this->lastCode()]),
            $this->url('member'),
            ['success_detected' => ['The email address has been confirmed.']]
        );
        $this->assertTrue($this->reload()->isEmailVerified());

        //same address: nobody to tell, and nothing left to confirm
        $mails = $this->getRecordedMails();
        $this->assertCount(1, $mails);
        $this->assertSame([$email], $mails[0]['recipients']);
        $this->assertStringNotContainsString($this->url('sendEmailCheck'), $this->get('member'));
        $this->expectRedirect($this->post('sendEmailCheck'), $this->url('member'));
        $this->assertCount(1, $this->getRecordedMails());
    }

    /**
     * Staff members change addresses right away: they are not verified
     */
    public function testStaffChange(): void
    {
        $former = (string)$this->member->email;
        $this->assertTrue($this->member->storeVerifiedEmail($former));
        $this->assertTrue($this->reload()->isEmailVerified());
        $check = new EmailCheck($this->zdb);
        $check->start((int)$this->member->id, 'pending@example.com');

        $this->logSuperAdmin();
        $this->expectRedirect(
            $this->postMember(['email_adh' => self::NEW_EMAIL]),
            $this->url('member'),
            ['success_detected' => ['Member account has been modified.']]
        );
        $member = $this->reload();
        $this->assertSame(self::NEW_EMAIL, $member->email);
        $this->assertFalse($member->isEmailVerified());
        $this->assertNull($check->getEmail((int)$this->member->id));

        $mails = $this->getRecordedMails();
        $this->assertCount(1, $mails);
        $this->assertSame([$former], $mails[0]['recipients']);

        //proof does not come back along with the address
        $this->postMember(['email_adh' => $former]);
        $this->flash_data = [];
        $this->assertFalse($this->reload()->isEmailVerified());
    }

    /**
     * Address changed outside Galette is no longer verified, and cannot be posted as verified
     */
    public function testNotVerifiedFromElsewhere(): void
    {
        $this->assertTrue($this->member->storeVerifiedEmail((string)$this->member->email));
        $update = $this->zdb->update(Adherent::TABLE);
        $update->set(['email_adh' => self::NEW_EMAIL])->where([Adherent::PK => $this->member->id]);
        $this->zdb->execute($update);
        $this->assertFalse($this->reload()->isEmailVerified());

        $this->logSuperAdmin();
        $this->postMember([
            'email_adh' => self::NEW_EMAIL,
            'email_verified' => self::NEW_EMAIL,
            'date_email_verified' => '2026-01-01'
        ]);
        $this->flash_data = [];
        $this->assertFalse($this->reload()->isEmailVerified());
    }

    /**
     * Address taken by another member in the meantime is refused
     */
    public function testTakenMeanwhile(): void
    {
        $former = $this->member->email;
        $other = $this->getMemberTwo();
        $this->logMember();
        $this->postMember(['email_adh' => self::NEW_EMAIL]);
        $this->flash_data = [];

        $update = $this->zdb->update(Adherent::TABLE);
        $update->set(['email_adh' => self::NEW_EMAIL])->where([Adherent::PK => $other->id]);
        $this->zdb->execute($update);

        $this->expectRedirect(
            $this->post('doEmailCheck', ['code' => $this->lastCode()]),
            $this->url('member'),
            ['error_detected' => ['- This E-Mail address is already used by another member!']]
        );
        $this->assertSame($former, $this->reload()->email);
    }

    /**
     * Nobody else can do anything about the address of a member
     */
    public function testNotAllowed(): void
    {
        (new EmailCheck($this->zdb))->start((int)$this->member->id, self::NEW_EMAIL);
        $this->getMemberTwo();
        $data = $this->dataAdherentTwo();

        foreach ([false, true] as $staff) {
            if ($staff) {
                $this->logSuperAdmin();
                $this->assertStringNotContainsString(self::NEW_EMAIL, $this->get('member'));
            } else {
                $this->assertTrue($this->login->login($data['login_adh'], $data['mdp_adh']));
            }
            foreach (['doEmailCheck', 'sendEmailCheck', 'cancelEmailCheck'] as $route) {
                $this->assertSame(404, $this->post($route)->getStatusCode(), $route);
            }
            $request = $this->createRequest('emailCheck', ['id' => (string)$this->member->id]);
            $this->assertSame(404, $this->app->handle($request)->getStatusCode());
            $this->login->logOut();
        }
        $this->assertCount(0, $this->getRecordedMails());
        $this->assertSame(self::NEW_EMAIL, (new EmailCheck($this->zdb))->getEmail((int)$this->member->id));
    }

    /**
     * Parents confirm the address of their children
     */
    public function testChild(): void
    {
        $child = $this->createMember([
            'nom_adh' => 'Doe',
            'prenom_adh' => 'Johny',
            'parents' => [$this->member->id],
            'login_adh' => 'child.johny.doe',
            'fingerprint' => 'FAKER' . $this->seed
        ]);
        $this->logMember();
        $this->post(
            'doEditMember',
            ['id_adh' => $child->id, 'nom_adh' => 'Doe', 'prenom_adh' => 'Johny', 'login_adh' => 'child.johny.doe', 'email_adh' => self::NEW_EMAIL],
            $child->id
        );
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $mails = $this->getRecordedMails();
        $this->assertCount(1, $mails);
        $this->assertSame([self::NEW_EMAIL], $mails[0]['recipients']);

        $this->post('doEmailCheck', ['code' => $this->lastCode()], $child->id);
        $this->expectFlashData(['success_detected' => ['The email address has been confirmed.']]);
        $this->assertTrue($child->load((int)$child->id));
        $this->assertSame(self::NEW_EMAIL, $child->email);
        $this->assertTrue($child->isEmailVerified());
        //it had no address of its own
        $this->assertCount(1, $this->getRecordedMails());

        //a parent who can only see their child does not confirm its address
        $confirmation = $this->container->get(\Galette\Core\EmailConfirmation::class);
        $this->assertTrue($confirmation->isAllowed($child));
        $update = $this->zdb->update(\Galette\Entity\Adherent::PARENTS_TABLE);
        $update->set(['can_edit' => false])->where([\Galette\Entity\Adherent::PK => $child->id]);
        $this->zdb->execute($update);
        $this->assertTrue($child->load((int)$child->id));
        $this->assertFalse($confirmation->isAllowed($child));
        $this->assertTrue($confirmation->isAllowed($this->member));
    }

    /**
     * Nothing changes when the code cannot be sent; asking for another one or giving up is possible
     */
    public function testFailureAndCancel(): void
    {
        $former = $this->member->email;
        $this->logMember();
        $this->recordMails([1]);
        $this->expectRedirect(
            $this->postMember(['email_adh' => self::NEW_EMAIL]),
            $this->url('member'),
            [
                'success_detected' => ['Member account has been modified.'],
                'error_detected' => ['The code could not be sent: your email address has not been confirmed. Please try again later, or contact a staff member.']
            ]
        );
        $this->assertSame($former, $this->reload()->email);
        $check = new EmailCheck($this->zdb);
        $this->assertNull($check->getEmail((int)$this->member->id));

        $this->recordMails();
        $this->postMember(['email_adh' => self::NEW_EMAIL]);
        $this->flash_data = [];
        $this->expectRedirect($this->post('sendEmailCheck'), $this->url('emailCheck'));
        $mails = $this->getRecordedMails();
        $this->assertCount(2, $mails);
        $this->assertSame([self::NEW_EMAIL], $mails[1]['recipients']);

        $this->expectRedirect($this->post('cancelEmailCheck'), $this->url('member'));
        $this->assertNull($check->getEmail((int)$this->member->id));
        $this->expectRedirect(
            $this->post('doEmailCheck', ['code' => $this->lastCode()]),
            $this->url('member'),
            ['error_detected' => ['This code is no longer valid. Please start again.']]
        );
    }

    /**
     * Codes are sent a few times only
     */
    public function testThrottled(): void
    {
        $this->logMember();
        for ($i = 0; $i < 5; ++$i) {
            $this->expectRedirect($this->post('sendEmailCheck'), $this->url('emailCheck'));
        }
        $this->expectRedirect(
            $this->post('sendEmailCheck'),
            $this->url('member'),
            ['error_detected' => ['Too many requests. Please try again later.']]
        );
        $this->assertCount(5, $this->getRecordedMails());

        //for an hour, whatever the delay set for authentication
        $this->assertLessThan(3000, $this->preferences->pref_throttle_delay);
        $throttle = new AuthThrottle($this->zdb, $this->preferences);
        $this->assertGreaterThan(3000, $throttle->getDelayForEvent(AuthThrottle::SCOPE_EMAIL_CHECK, (string)$this->login->login));
    }

    /**
     * Another code for an address that is no longer waiting is not sent to the current one
     */
    public function testSendAgainOnceExpired(): void
    {
        $this->logMember();
        $this->postMember(['email_adh' => self::NEW_EMAIL]);
        $this->flash_data = [];
        $this->assertStringContainsString('name="again"', $this->get('emailCheck'));
        $this->expectRedirect($this->post('sendEmailCheck', ['again' => '1']), $this->url('emailCheck'));
        $this->assertCount(2, $this->getRecordedMails());

        $update = $this->zdb->update(EmailCheck::TABLE);
        $update->set(['creation_date' => date('Y-m-d H:i:s', time() - EmailCheck::VALIDITY - 1)]);
        $this->zdb->execute($update);
        $this->expectRedirect(
            $this->post('sendEmailCheck', ['again' => '1']),
            $this->url('member'),
            ['error_detected' => ['This code is no longer valid. Please start again.']]
        );
        $this->assertCount(2, $this->getRecordedMails());
    }

    /**
     * Without emails, addresses are changed as they always were
     */
    public function testMailDisabled(): void
    {
        $this->preferences->pref_mail_method = GaletteMail::METHOD_DISABLED;
        $this->logMember();
        $this->expectRedirect(
            $this->postMember(['email_adh' => self::NEW_EMAIL]),
            $this->url('member'),
            ['success_detected' => ['Member account has been modified.']]
        );
        $member = $this->reload();
        $this->assertSame(self::NEW_EMAIL, $member->email);
        $this->assertFalse($member->isEmailVerified());
        $this->assertStringNotContainsString($this->url('sendEmailCheck'), $this->get('member'));
        $this->assertCount(0, $this->getRecordedMails());
    }
}
