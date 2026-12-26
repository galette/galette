<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers\tests\units;

use Analog\Analog;
use Galette\Core\EmailCheck;
use Galette\Core\GaletteMail;
use Galette\Core\Gaptcha;
use Galette\Core\I18n;
use Galette\Entity\Adherent;
use Galette\Tests\Fixtures\RecordsMails;
use Galette\Tests\GaletteRoutingTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

use function Safe\preg_match;

/**
 * Confirmation of the email address before registering tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class SubscriptionControllerTest extends GaletteRoutingTestCase
{
    use RecordsMails;

    private const string EMAIL = 'new.visitor@example.com';
    protected int $seed = 20261220101112;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->preferences->pref_bool_selfsubscribe = true;
        $this->preferences->pref_mail_method = GaletteMail::METHOD_PHPMAIL;
        $this->preferences->pref_email = 'sender@example.com';
        $this->preferences->pref_bool_mailadh = false;
        $this->preferences->pref_galette_url = 'https://galette.example.com';
        $this->recordMails();
    }

    /**
     * Post to a route
     *
     * @param string              $route Route name
     * @param array<string,mixed> $post  Posted values
     */
    private function post(string $route, array $post = []): ResponseInterface
    {
        return $this->app->handle($this->createRequest($route, [], 'POST')->withParsedBody($post));
    }

    /**
     * Get the registration page, whatever the step
     */
    private function getPage(): string
    {
        $test_response = $this->app->handle($this->createRequest('subscribe'));
        $this->expectOK($test_response);
        return (string)$test_response->getBody();
    }

    /**
     * Ask for a code
     *
     * @param string              $email Address
     * @param array<string,mixed> $post  Other values
     */
    private function askCode(string $email, array $post = []): ResponseInterface
    {
        $gaptcha = new Gaptcha(new I18n());
        (new \ReflectionProperty($gaptcha, 'gaptcha'))->setValue($gaptcha, 8);
        $this->session->gaptcha = $gaptcha;
        return $this->post('sendSubscribeCode', $post + ['email' => $email, 'gaptcha' => '8']);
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
     * Expect to be back on the registration page
     *
     * @param ResponseInterface $test_response Response
     * @param string[]          $errors        Expected errors
     */
    private function expectBack(ResponseInterface $test_response, array $errors = []): void
    {
        $this->expectRedirect(
            $test_response,
            $this->routeparser->urlFor('subscribe'),
            $errors === [] ? [] : ['error_detected' => $errors]
        );
    }

    /**
     * Values of the registration form
     *
     * @return array<string,mixed>
     */
    private function getFormValues(): array
    {
        $values = $this->dataAdherentOne();
        unset($values['mdp_adh'], $values['mdp_adh2'], $values['email_adh']);
        return $values;
    }

    /**
     * Count stored members
     */
    private function countMembers(): int
    {
        return $this->zdb->execute($this->zdb->select(Adherent::TABLE))->count();
    }

    /**
     * Address is confirmed, then the form is displayed, and the member is stored with a verified address
     */
    public function testSubscribe(): void
    {
        $body = $this->getPage();
        $this->assertStringContainsString('name="email"', $body);
        $this->assertStringContainsString('name="gaptcha"', $body);
        $this->assertStringNotContainsString('name="nom_adh"', $body);

        $this->expectBack($this->askCode(self::EMAIL));
        $mails = $this->getRecordedMails();
        $this->assertCount(1, $mails);
        $this->assertSame([self::EMAIL], $mails[0]['recipients']);
        $this->assertStringNotContainsString('{', $mails[0]['subject'] . $mails[0]['body']);
        $code = $this->lastCode();

        $body = $this->getPage();
        $this->assertStringContainsString('name="code"', $body);
        $this->assertStringContainsString(self::EMAIL, $body);

        $wrong = $code === '000000' ? '000001' : '000000';
        $this->expectBack(
            $this->post('checkSubscribeCode', ['code' => $wrong]),
            ['This is not the code we have sent. Please check it.']
        );
        $this->expectBack($this->post('checkSubscribeCode', ['code' => substr($code, 0, 3) . ' ' . substr($code, 3)]));

        $body = $this->getPage();
        $this->assertStringContainsString('name="nom_adh"', $body);
        $this->assertStringNotContainsString('name="gaptcha"', $body);
        $this->assertSame(1, preg_match('/<input[^>]+name="email_adh"[^>]+>/', $body, $matches));
        $this->assertStringContainsString('value="' . self::EMAIL . '"', $matches[0] ?? '');
        $this->assertStringContainsString('readonly="readonly"', $matches[0] ?? '');

        //a refused form keeps the confirmed address, whatever is posted
        $this->expectBack(
            $this->post('storeselfmembers', ['nom_adh' => '', 'email_adh' => 'other@example.com'] + $this->getFormValues()),
            ['- Mandatory field <a href="#nom_adh">Name</a> empty.']
        );
        $this->expectLogEntry(Analog::ERROR, 'Some errors has been thew attempting to edit/store a member');
        $body = $this->getPage();
        $this->assertStringContainsString('value="' . self::EMAIL . '"', $body);
        $this->assertStringNotContainsString('other@example.com', $body);
        $this->assertSame(0, $this->countMembers());

        $this->expectRedirect(
            $this->post(
                'storeselfmembers',
                ['email_adh' => 'other@example.com', 'email_verified' => 'other@example.com'] + $this->getFormValues()
            ),
            $this->routeparser->urlFor('login'),
            [
                'success_detected' => [
                    "New account email sent to 'DURAND René (" . self::EMAIL . ")'.",
                    'Your account has been created!',
                    'An email has been sent to you, check your inbox.'
                ]
            ]
        );

        $this->assertSame(1, $this->countMembers());
        $member = $this->container->make(Adherent::class);
        $this->assertTrue($member->loadFromLoginOrMail(self::EMAIL));
        $this->assertTrue($member->isEmailVerified());
        $this->assertSame(date('Y-m-d'), $member->getEmailVerifiedDate());

        //another visitor on the same computer starts from the beginning
        $this->assertStringContainsString('name="gaptcha"', $this->getPage());
    }

    /**
     * Form cannot be posted without a confirmed address
     */
    public function testSkippedStep(): void
    {
        $values = ['email_adh' => self::EMAIL, 'gaptcha' => '8'] + $this->getFormValues();
        $errors = ['Please confirm your email address first.'];
        $this->expectBack($this->post('storeselfmembers', $values), $errors);

        $this->expectBack($this->askCode(self::EMAIL));
        $this->expectBack($this->post('storeselfmembers', $values), $errors);

        $this->expectBack($this->post('checkSubscribeCode', ['code' => $this->lastCode()]));
        $this->expectBack($this->post('changeSubscribeEmail'));
        $this->expectBack($this->post('storeselfmembers', $values), $errors);
        $this->assertSame(0, $this->countMembers());
    }

    /**
     * Pages are the same for the address of a member, who is told by email
     */
    public function testKnownAddress(): void
    {
        $member = $this->getMemberOne();
        $email = (string)$member->email;

        $this->expectBack($this->askCode(self::EMAIL));
        $unknown = $this->getPage();
        $this->expectBack($this->post('changeSubscribeEmail'));

        $this->expectBack($this->askCode($email));
        $this->assertSame(
            str_replace(self::EMAIL, '', $unknown),
            str_replace($email, '', $this->getPage())
        );

        $mails = $this->getRecordedMails();
        $this->assertCount(2, $mails);
        $this->assertSame([$email], $mails[1]['recipients']);
        $this->assertStringContainsString((string)$member->login, $mails[1]['body']);
        $this->assertStringContainsString('https://galette.example.com', $mails[1]['body']);
        $this->assertStringNotContainsString('{', $mails[1]['subject'] . $mails[1]['body']);
        $this->assertSame(0, preg_match('/\b\d{6}\b/', $mails[1]['body']));

        //no code is right, even the one kept in session
        $kept = $this->session->subscription_email;
        $kept['code'] = password_hash('123456', PASSWORD_BCRYPT, ['cost' => 4]);
        $this->session->subscription_email = $kept;
        for ($i = 1; $i < EmailCheck::MAX_ATTEMPTS; ++$i) {
            $this->expectBack(
                $this->post('checkSubscribeCode', ['code' => '123456']),
                ['This is not the code we have sent. Please check it.']
            );
        }
        $this->expectBack(
            $this->post('checkSubscribeCode', ['code' => '123456']),
            ['Too many wrong codes. Please ask for a new one.']
        );
    }

    /**
     * Right code is refused after too many tries, or once expired; another one can be sent
     */
    public function testRefusedCodes(): void
    {
        $this->expectBack($this->askCode(self::EMAIL));
        $code = $this->lastCode();
        $wrong = $code === '000000' ? '000001' : '000000';
        for ($i = 0; $i < EmailCheck::MAX_ATTEMPTS; ++$i) {
            $this->post('checkSubscribeCode', ['code' => $wrong]);
            $this->flash_data = [];
        }
        $this->expectBack(
            $this->post('checkSubscribeCode', ['code' => $code]),
            ['Too many wrong codes. Please ask for a new one.']
        );

        $this->expectBack($this->post('sendSubscribeCode', ['again' => '1']));
        $mails = $this->getRecordedMails();
        $this->assertCount(2, $mails);
        $this->assertSame([self::EMAIL], $mails[1]['recipients']);

        $kept = $this->session->subscription_email;
        $kept['date'] -= EmailCheck::VALIDITY + 1;
        $this->session->subscription_email = $kept;
        $expired = ['This code is no longer valid. Please start again.'];
        $this->expectBack($this->post('checkSubscribeCode', ['code' => $this->lastCode()]), $expired);
        $this->expectBack($this->post('sendSubscribeCode', ['again' => '1']), $expired);
        $this->assertCount(2, $this->getRecordedMails());
        $this->assertStringContainsString('name="gaptcha"', $this->getPage());
    }

    /**
     * Address and captcha are checked before anything is sent
     */
    public function testInvalid(): void
    {
        $this->expectBack(
            $this->askCode('not an address', ['gaptcha' => '7']),
            ['- Non-valid E-Mail address!', 'Invalid captcha']
        );
        $this->expectBack($this->askCode(self::EMAIL, ['gaptcha' => '7']), ['Invalid captcha']);
        $this->assertCount(0, $this->getRecordedMails());
        //address does not have to be entered again
        $this->assertStringContainsString('value="' . self::EMAIL . '"', $this->getPage());

        unset($this->session->gaptcha);
        $this->expectBack(
            $this->post('sendSubscribeCode', ['email' => self::EMAIL, 'gaptcha' => '8']),
            ['Invalid captcha']
        );

        //the same answer cannot be used again
        $this->expectBack($this->askCode(self::EMAIL));
        $this->assertCount(1, $this->getRecordedMails());
        $this->expectBack(
            $this->post('sendSubscribeCode', ['email' => self::EMAIL, 'gaptcha' => '8']),
            ['Invalid captcha']
        );
        $this->assertCount(1, $this->getRecordedMails());
    }

    /**
     * Nothing to confirm when the code could not be sent
     */
    public function testNotSent(): void
    {
        $this->recordMails([1]);
        $this->expectBack(
            $this->askCode(self::EMAIL),
            ['The code could not be sent. Please try again later, or contact a staff member.']
        );
        $this->assertStringContainsString('name="gaptcha"', $this->getPage());
    }

    /**
     * Codes are sent a few times only, from one place or to one address
     */
    public function testThrottled(): void
    {
        $throttled = ['Too many requests. Please try again later.'];
        $this->preferences->pref_throttle_subscribe_attempts = 3;
        for ($i = 0; $i < 3; ++$i) {
            $this->expectBack($this->askCode('visitor' . $i . '@example.com'));
        }
        $this->expectBack($this->askCode(self::EMAIL), $throttled);

        $this->preferences->pref_throttle_subscribe_attempts = 50;
        $this->zdb->execute($this->zdb->delete(\Galette\Core\AuthThrottle::TABLE));
        for ($i = 0; $i < 5; ++$i) {
            $this->expectBack($this->askCode(self::EMAIL));
        }
        $this->expectBack($this->askCode(ucfirst(self::EMAIL)), $throttled);
        $this->expectBack($this->askCode('another@example.com'));
        $this->assertCount(9, $this->getRecordedMails());
    }

    /**
     * Cases where no code can be sent
     *
     * @return array<string, array{array<string,mixed>, ?string}>
     */
    public static function noCodeProvider(): array
    {
        return [
            'mails disabled' => [['pref_mail_method' => GaletteMail::METHOD_DISABLED], null],
            'address of the instance not set' => [
                ['pref_galette_url' => ''],
                'Email not sent: Galette base URL is not set and the request is anonymous.'
            ]
        ];
    }

    /**
     * Without any way to send a code, registration works as it always did
     *
     * @param array<string,mixed> $preferences Preferences
     * @param ?string             $log         Expected warning
     */
    #[DataProvider('noCodeProvider')]
    public function testNoCode(array $preferences, ?string $log): void
    {
        foreach ($preferences as $name => $value) {
            $this->preferences->$name = $value;
        }
        //other tests rely on it, a visitor never is
        GaletteMail::trustRequest(trusted: false);
        try {
            $body = $this->getPage();
            $this->assertStringContainsString('name="nom_adh"', $body);
            $this->assertStringContainsString('name="gaptcha"', $body);

            $this->expectBack($this->askCode(self::EMAIL));
            $this->assertCount(0, $this->getRecordedMails());

            $this->post('storeselfmembers', ['email_adh' => self::EMAIL, 'gaptcha' => '8'] + $this->getFormValues());
        } finally {
            GaletteMail::trustRequest();
        }
        $this->assertSame('Your account has been created!', $this->flash_data['slimFlash']['success_detected'][0] ?? null);
        $this->flash_data = [];
        if ($log !== null) {
            $this->expectLogEntry(Analog::WARNING, $log);
        }
        $member = $this->container->make(Adherent::class);
        $this->assertTrue($member->loadFromLoginOrMail(self::EMAIL));
        $this->assertFalse($member->isEmailVerified());
    }

    /**
     * Nothing is sent when registration is closed
     */
    public function testClosed(): void
    {
        $this->preferences->pref_bool_selfsubscribe = false;
        $this->expectBack($this->askCode(self::EMAIL));
        $this->assertCount(0, $this->getRecordedMails());
    }
}
