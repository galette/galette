<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\putenv;

/**
 * Mailing tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class GaletteMail extends GaletteTestCase
{
    use \Galette\Tests\Fixtures\RecordsMails;

    /**
     * Data provider for testIsURL
     *
     * @return array<array{string, bool}>
     */
    public static function urlProvider(): array
    {
        return [
            ['http://galette.eu', true],
            ['http://galette', true],
            ['https://galette.eu', true],
            ['ftp://galette.eu', false],
            ['http://galette.eu/somepath?query=string', true],
            ['not a url', false],
            ['http:/galette.eu', false],
            ['http//galette.eu', false],
            ['galette.eu', false],
            ['', false],
            ['any://galette.eu', false],
            ['http://256.256.256.256', true],
            ['https://www.galette.eu/~johan/page.html', true],
            ['https://user:pass@galette.eu/page.html', true],
            ['https://@galette.eu/page.html', false],
            ['https://[2001:470:30:84:e276:63ff:fe72:3900]/page.html', true]
        ];
    }

    /**
     * Test isURL
     *
     * @param string $url      URL to test
     * @param bool   $expected Expected result
     */
    #[DataProvider('urlProvider')]
    public function testIsURL(string $url, bool $expected): void
    {
        $this->assertSame($expected, \Galette\Core\GaletteMail::isURL($url));
    }

    /**
     * Data provider for testIsValidEmail
     *
     * @return array<array{string, bool}>
     */
    public static function emailProvider(): array
    {
        return [
            ['contact@galette.eu', true],
            ['sthing+contact@galette.eu', true],
            ['sthing+contact@my.galette.eu', true],
            ['contact@1.2.3.4', false], //valie IP, not between brackets
            ['contact@[1.2.3.4]', true],
            ['"contact"@galette.eu', true],
            ['contact', false],
            ['@galette.eu', false],
            ['contact.galette.eu', false],
            ['contact@galette', false], //should be true
            ['contact@galette,eu', false],
            ['contact@galette..eu', false],
            ['contact@.eu', false],
            ['contact@galette.u', true],
            ['contact@256.256.256.256', false], //invalid IP anyway
            ['"contact"@galette.eu', true],
            ['"conta ct"@galette.eu', false],
            ['"conta\\ct"@galette.eu', true],
            ['"conta ct"@gale tte.eu', false],
            ['あいうえお@galette.eu', false]
        ];
    }

    /**
     * Test isValidEmail
     *
     * @param string $email    Email to test
     * @param bool   $expected Expected result
     */
    #[DataProvider('emailProvider')]
    public function testIsValidEmail(string $email, bool $expected): void
    {
        $this->assertSame($expected, \Galette\Core\GaletteMail::isValidEmail($email));
    }

    /**
     * Test setRecipients
     */
    public function testSetRecipients(): void
    {
        $mail = $this->container->make(\Galette\Core\GaletteMail::class);
        $mail->setRecipients([]);
        $this->expectNoLogEntry();

        $mail->setRecipients(['contact@galette.eu' => 'Contact']); //just a valid email
        $this->expectNoLogEntry();

        $mail->setRecipients(['contact.galette.eu' => 'Contact']); //just an invalid email
        $this->expectLogEntry(\Analog\Analog::INFO, '[Galette\Core\GaletteMail] One of recipients address is not valid.');
    }

    /**
     * Test sender information getters
     */
    public function testGetSender(): void
    {
        $mail = $this->container->make(\Galette\Core\GaletteMail::class);
        $this->assertSame($this->preferences->getDefaults()['pref_email_nom'], $mail->getSenderName());
        $this->assertSame($this->preferences->getDefaults()['pref_email'], $mail->getSenderAddress());

        $expected = sprintf(
            '%s <%s>',
            $this->preferences->getDefaults()['pref_email_nom'],
            $this->preferences->getDefaults()['pref_email']
        );
        $this->assertSame($expected, $mail->getSender());
        //no sender stored: falls back to preferences
        $this->assertSame($expected, $mail->getSender(stored: true));

        $mail->setStoredSender('Former sender', 'former@galette.eu');
        $this->assertSame('Former sender <former@galette.eu>', $mail->getSender(stored: true));
        //sender actually used is still the one from preferences
        $this->assertSame($expected, $mail->getSender());
        $this->assertSame($this->preferences->getDefaults()['pref_email'], $mail->getSenderAddress());
    }

    /**
     * Test subject setter and getter
     */
    public function testSubject(): void
    {
        $mail = $this->container->make(\Galette\Core\GaletteMail::class);
        $this->assertSame('', $mail->getSubject());
        $mail->setSubject('My subject');
        $this->assertSame('My subject', $mail->getSubject());
    }

    /**
     * Test mail body
     */
    public function testMessage(): void
    {
        $mail = $this->container->make(\Galette\Core\GaletteMail::class);
        $this->assertSame('', $mail->getMessage());
        $message = 'Galette is a membership management web application towards non profit organizations.';
        $mail->setMessage($message);
        $this->assertSame($message, $mail->getMessage());
        $this->assertSame(
            "Galette is a membership management web application towards non profit\r\norganizations.\r\n",
            $mail->getWrappedMessage()
        );

        $this->preferences->pref_bool_wrap_mails = false; //disable word wrapping
        $mail = $this->container->make(\Galette\Core\GaletteMail::class);
        $message = 'Galette is a membership management web application towards non profit organizations.';
        $mail->setMessage($message);
        $this->assertSame($message, $mail->getWrappedMessage());
    }

    /**
     * Test isHtml
     */
    public function testIsHtml(): void
    {
        $mail = $this->container->make(\Galette\Core\GaletteMail::class);
        $this->assertFalse($mail->isHtml());
        $this->assertTrue($mail->isHTML(set: true));
        $this->assertTrue($mail->isHTML());
        $this->assertFalse($mail->isHtml(set: false));
        $this->assertFalse($mail->isHTML());
    }

    /**
     * Test various getters and setters
     */
    public function testGettersSetters(): void
    {
        $mail = $this->container->make(\Galette\Core\GaletteMail::class);
        $this->assertInstanceOf($mail::class, $mail->setTimeout(20)); //nothing testable
        $this->assertSame([], $mail->getErrors());
    }

    /**
     * Test connection check on a disabled emailing
     */
    public function testConnectionDisabled(): void
    {
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_DISABLED;
        $mail = $this->container->make(\Galette\Core\GaletteMail::class);

        $this->assertFalse($mail->testConnection());
        $this->assertSame(['Emailing has been disabled in the preferences.'], $mail->getErrors());
    }

    /**
     * Test connection check when PHP hands messages over on its own
     */
    public function testConnectionPhpMail(): void
    {
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_PHPMAIL;
        $mail = $this->container->make(\Galette\Core\GaletteMail::class);

        $this->assertTrue($mail->testConnection());
        $this->assertSame([], $mail->getErrors());

        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_DISABLED;
    }

    /**
     * Test connection check against a server that is not there
     */
    public function testConnectionSmtpRefused(): void
    {
        //nothing ever listens on port 1; the connection is refused right away
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_SMTP;
        $this->preferences->pref_mail_smtp_host = '127.0.0.1';
        $this->preferences->pref_mail_smtp_port = 1;
        $mail = $this->container->make(\Galette\Core\GaletteMail::class);

        $this->assertFalse($mail->testConnection());
        $errors = $mail->getErrors();
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Failed to connect to server', $errors[0]);

        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_DISABLED;
        $this->preferences->pref_mail_smtp_host = '';
        $this->preferences->pref_mail_smtp_port = 0;
    }

    /**
     * A SMTP password provided by the environment wins over the stored one
     */
    public function testProvidedSmtpPassword(): void
    {
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_SMTP;
        $this->preferences->pref_mail_smtp_host = '127.0.0.1';
        $this->preferences->pref_mail_smtp_port = 1;
        $this->preferences->pref_mail_smtp_auth = true;
        $this->preferences->pref_mail_smtp_password = 'stored';

        $password = function (): string {
            $mail = $this->container->make(\Galette\Core\GaletteMail::class);
            return (new \ReflectionMethod($mail, 'getPhpMailer'))->invoke($mail)->Password;
        };

        try {
            $this->assertSame('stored', $password());
            putenv(\Galette\Core\ProvidedSecret::SMTP_PASSWORD . '=provided');
            $this->assertSame('provided', $password());
        } finally {
            putenv(\Galette\Core\ProvidedSecret::SMTP_PASSWORD);
            $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_DISABLED;
            $this->preferences->pref_mail_smtp_host = '';
            $this->preferences->pref_mail_smtp_port = 0;
            $this->preferences->pref_mail_smtp_auth = false;
            $this->preferences->pref_mail_smtp_password = '';
        }
    }

    /**
     * Without an instance URL, links in mails come from the Host header of the
     * request: nothing leaves on an anonymous one
     */
    public function testAnonymousRequestNeedsInstanceURL(): void
    {
        if (defined('GALETTE_URI')) {
            $this->markTestSkipped('GALETTE_URI is defined in this environment');
        }
        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_PHPMAIL;
        $this->preferences->pref_galette_url = '';
        $this->recordMails();

        $send = function (): \Galette\Core\GaletteMail {
            $mail = $this->container->make(\Galette\Core\GaletteMail::class);
            $mail->setSubject('Subject');
            $mail->setMessage('Body');
            $mail->setRecipients(['member@example.org' => 'Member']);
            $mail->send();
            return $mail;
        };

        //anonymous request, no URL: refused
        \Galette\Core\GaletteMail::trustRequest(trusted: false);
        $this->assertFalse(\Galette\Core\GaletteMail::canBuildLinks($this->preferences));
        $mail = $send();
        $this->assertSame(['Email cannot be sent. Please contact an administrator.'], $mail->getErrors());
        $this->assertCount(0, $this->getRecordedMails());
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Email not sent: Galette base URL is not set and the request is anonymous.'
        );

        //URL set: sent
        $this->preferences->pref_galette_url = 'https://galette.example.org';
        $this->assertTrue(\Galette\Core\GaletteMail::canBuildLinks($this->preferences));
        $this->assertSame([], $send()->getErrors());
        $this->assertCount(1, $this->getRecordedMails());

        //no URL, but a logged in user: sent
        $this->preferences->pref_galette_url = '';
        \Galette\Core\GaletteMail::trustRequest();
        $this->assertTrue(\Galette\Core\GaletteMail::canBuildLinks($this->preferences));
        $this->assertSame([], $send()->getErrors());
        $this->assertCount(2, $this->getRecordedMails());

        $this->preferences->pref_mail_method = \Galette\Core\GaletteMail::METHOD_DISABLED;
    }
}
