<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Tests\GaletteTestCase;

use function Safe\file_put_contents;
use function Safe\tempnam;
use function Safe\unlink;

/**
 * Mailing tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Mailing extends GaletteTestCase
{
    /**
     * Test setRecipients
     */
    public function testSetRecipients(): void
    {
        $mailing = $this->container->make(\Galette\Core\Mailing::class);
        $mailing->setRecipients([]);
        $this->expectNoLogEntry();

        $member = $this->container->make(\Galette\Entity\Adherent::class);
        $this->assertTrue($member->check(['email_adh' => 'contact@galette.eu'], [], []));
        $mailing->setRecipients([$member]); //just a valid email
        $this->assertSame([], $mailing->unreachables);
        $this->assertSame('contact@galette.eu', $mailing->recipients[0]->email);

        $recipient = new \Galette\Core\MailingRecipient(
            id: 42,
            name: 'Doe John',
            fullname: 'Mr. Doe John',
            email: 'contact.galette.eu'
        );
        $mailing->setRecipients([$recipient]); //invalid email
        $this->assertSame([], $mailing->recipients);
        $this->assertSame([$recipient], $mailing->unreachables);
    }

    /**
     * Test recipients are built from members
     */
    public function testRecipientFromMember(): void
    {
        $member = $this->container->make(\Galette\Entity\Adherent::class);
        $this->assertTrue($member->check(
            ['nom_adh' => 'Doe', 'prenom_adh' => 'John', 'email_adh' => 'john@galette.eu'],
            [],
            []
        ));
        $mailing = $this->container->make(\Galette\Core\Mailing::class, ['members' => [$member]]);

        $this->assertCount(1, $mailing->recipients);
        $recipient = $mailing->recipients[0];
        $this->assertSame(0, $recipient->id);
        $this->assertSame('DOE John', $recipient->name);
        $this->assertSame($member->sname, $recipient->name);
        $this->assertSame($member->sfullname, $recipient->fullname);
        $this->assertSame('john@galette.eu', $recipient->email);
        $this->assertTrue($recipient->isReachable());
    }

    /**
     * Test the mailing being composed is kept as data and restored
     */
    public function testDraft(): void
    {
        $reachable = new \Galette\Core\MailingRecipient(
            id: 1,
            name: 'DOE John',
            fullname: 'John Doe',
            email: 'john@galette.eu'
        );
        $unreachable = new \Galette\Core\MailingRecipient(
            id: 2,
            name: 'DOE Jane',
            fullname: 'Jane Doe',
            email: ''
        );
        $mailing = $this->container->make(\Galette\Core\Mailing::class, ['members' => [$reachable, $unreachable]]);
        $mailing->subject = 'Draft subject';
        $mailing->message = '<p>Draft message</p>';
        $mailing->html = true;
        $mailing->current_step = \Galette\Core\Mailing::STEP_PREVIEW;
        $mailing->setStoredSender('Sender', 'sender@galette.eu');

        //only data is kept
        $draft = unserialize(serialize($mailing->toDraft()));
        $this->assertIsArray($draft);

        $restored = ($this->container->make(\Galette\Core\Mailing::class))->restoreDraft($draft);
        $this->assertSame($mailing->id, $restored->id);
        $this->assertSame($mailing->tmp_path, $restored->tmp_path);
        $this->assertSame(\Galette\Core\Mailing::STEP_PREVIEW, $restored->current_step);
        $this->assertSame('Draft subject', $restored->subject);
        $this->assertSame('<p>Draft message</p>', $restored->message);
        $this->assertTrue($restored->html);
        $this->assertSame(['name' => 'Sender', 'address' => 'sender@galette.eu'], $restored->getStoredSender());
        $this->assertEquals([$reachable], $restored->recipients);
        $this->assertEquals([$unreachable], $restored->unreachables);
        $this->assertFalse($restored->existsInHistory());
    }

    /**
     * Test files attached to the mailing being composed are found again
     */
    public function testDraftAttachments(): void
    {
        $tmp = \Safe\tempnam(sys_get_temp_dir(), 'galette');
        \Safe\file_put_contents($tmp, 'Attached text');

        $mailing = $this->container->make(\Galette\Core\Mailing::class);
        $this->assertTrue(
            $mailing->storeFile(
                new \Slim\Psr7\UploadedFile(
                    fileNameOrStream: $tmp,
                    name: 'attached.txt',
                    type: 'text/plain',
                    size: \Safe\filesize($tmp)
                )
            )
        );

        $draft = unserialize(serialize($mailing->toDraft()));
        $restored = ($this->container->make(\Galette\Core\Mailing::class))->restoreDraft($draft);
        try {
            $this->assertCount(1, $restored->attachments);
            $attachment = $restored->attachments[0];
            $this->assertSame('attached.txt', $attachment->getFileName());
            $this->assertStringEqualsFile(
                $attachment->getDestDir() . $attachment->getFileName(),
                'Attached text'
            );
        } finally {
            $restored->removeAttachments(temp: true);
        }
        $this->assertDirectoryDoesNotExist((string)$mailing->tmp_path);
    }

    /**
     * Test cleanHTML
     */
    public function testCleanHTML(): void
    {
        $mailing = $this->container->make(\Galette\Core\Mailing::class);
        $html = '<html><body><h1>Hello</h1><script>alert("XSS")</script><p>Welcome to <a href="https://galette.eu" onclick="stealCookies()">Galette</a>!</p></body></html>';
        $mailing->setMessage($html);
        $expected = "# Hello\n\nWelcome to [Galette](https://galette.eu)!";
        $this->assertSame($expected, $mailing->alt_message);
    }

    /**
     * Test getPhpMailer
     */
    public function testGetPhpMailer(): void
    {
        $mailing = $this->container->make(\Galette\Core\Mailing::class);
        $this->assertSame('UTF-8', $mailing->mail->CharSet);
    }

    /**
     * Test __isset
     */
    public function testIsset(): void
    {
        $mailing = $this->container->make(\Galette\Core\Mailing::class);
        $this->assertFalse(isset($mailing->nonexistentProperty));
        $this->assertFalse(isset($mailing->ordered)); //explicitly forbidden
        $this->assertTrue(isset($mailing->alt_message)); //explicitly allowed
        $this->assertTrue(isset($mailing->mail)); //explicitly allowed
        $this->assertTrue(isset($mailing->current_step)); //@phpstan-ignore isset.property,method.alreadyNarrowedType
        $this->assertFalse(isset($mailing->history_id)); //@phpstan-ignore isset.property,method.impossibleType (private)
    }

    /**
     * Test getters and setters
     */
    public function testGetterSetters(): void
    {
        $mailing = $this->container->make(\Galette\Core\Mailing::class, ['id' => 42]);
        $this->assertFalse($mailing->tmp_path);

        $mailing = $this->container->make(\Galette\Core\Mailing::class);
        $this->assertSame('', $mailing->subject);
        $mailing->subject = 'My subject';
        $this->assertSame('My subject', $mailing->subject);

        $this->assertSame('', $mailing->message);
        $message = 'Galette is a membership management web application towards non profit organizations.';
        $mailing->message = $message;
        $this->assertSame($message, $mailing->message);
        $this->assertSame(
            "Galette is a membership management web application towards non profit\r\norganizations.\r\n",
            $mailing->wrapped_message
        );

        $this->assertFalse($mailing->html);
        $mailing->html = 'true'; // @phpstan-ignore assign.propertyType
        $this->expectLogEntry(\Analog\Analog::WARNING, '[Galette\Core\Mailing] Value for field `html` should be boolean - (string)true given');
        $mailing->html = true;
        $this->assertTrue($mailing->html);

        $this->assertSame(\Galette\Core\Mailing::STEP_START, $mailing->current_step);
        $mailing->current_step = 'invalid_step'; // @phpstan-ignore assign.propertyType (explicitly forbidden)
        $this->expectLogEntry(\Analog\Analog::WARNING, '[Galette\Core\Mailing] Value for field `current_step` should be integer and know - (string)invalid_step given');
        $mailing->current_step = 42;
        $this->expectLogEntry(\Analog\Analog::WARNING, '[Galette\Core\Mailing] Value for field `current_step` should be integer and know - (integer)42 given');
        $mailing->current_step = \Galette\Core\Mailing::STEP_PREVIEW;
        $this->assertSame(\Galette\Core\Mailing::STEP_PREVIEW, $mailing->current_step);
        $this->assertSame(\Galette\Core\Mailing::STEP_PREVIEW, $mailing->step);

        $this->assertNotEmpty($mailing->id);
        $mailing->id = 42;
        $this->assertSame(42, $mailing->id);

        $this->assertFalse($mailing->ordered); // @phpstan-ignore property.notFound (explicitly forbidden)
        $this->expectLogEntry(\Analog\Analog::ERROR, '[Galette\Core\Mailing] Unable to get ordered');

        $this->assertSame([], $mailing->errors);
        $this->assertSame([], $mailing->recipients);
        $this->assertSame([], $mailing->attachments);

        $this->assertSame($this->preferences->getDefaults()['pref_email_nom'], $mailing->sender_name);
        $this->assertSame($this->preferences->getDefaults()['pref_email'], $mailing->sender_address);

        $this->assertNotEmpty($mailing->tmp_path);
        $this->assertFalse($mailing->existsInHistory());
    }

    /**
     * An attachment over the limit is reported, not fatal
     *
     * Storage is delegated to a File instance, but the error it returns is
     * worded by the mailing: both have to know the limit.
     */
    public function testTooBigAttachmentIsReported(): void
    {
        $this->preferences->pref_upload_size_attachments = 42;
        $mailing = $this->container->make(\Galette\Core\Mailing::class);

        $this->assertSame(42, $mailing->getMaxLength());

        $message = new \ReflectionMethod($mailing, 'getErrorMessageFromCode');
        $this->assertSame(
            'File is too big. Maximum allowed size is 42 kB',
            $message->invoke($mailing, \Galette\Core\Mailing::FILE_TOO_BIG)
        );
    }

    /**
     * Test files a web server could run are refused as attachments
     */
    public function testUnsafeAttachmentIsRefused(): void
    {
        //no allowed list: the files a web server could run are refused all the same
        $this->preferences->pref_upload_extensions = '';
        $mailing = $this->container->make(\Galette\Core\Mailing::class);
        $tmp = tempnam(sys_get_temp_dir(), 'galette');
        file_put_contents($tmp, 'content');

        try {
            $this->assertSame(
                \Galette\Core\Mailing::INVALID_FILE,
                $mailing->storeFile(new \Slim\Psr7\UploadedFile(
                    fileNameOrStream: $tmp,
                    name: 'shell.php',
                    size: 7,
                    error: UPLOAD_ERR_OK
                ))
            );
            $this->assertFileExists($tmp);
            $this->assertSame([], $mailing->attachments);
            $this->expectLogEntry(\Analog\Analog::ERROR, 'Refused file shell.php, a web server could run it.');

            file_put_contents($tmp, '<?php echo "pwned";');
            $this->assertSame(
                \Galette\Core\Mailing::MIME_NOT_ALLOWED,
                $mailing->storeFile(new \Slim\Psr7\UploadedFile(
                    fileNameOrStream: $tmp,
                    name: 'notes.txt',
                    size: 19,
                    error: UPLOAD_ERR_OK
                ))
            );
            $this->assertSame([], $mailing->attachments);
            $this->expectLogEntry(\Analog\Analog::ERROR, 'Mimetype `text/x-php` not allowed');
            $this->expectNoLogEntry();
        } finally {
            if (file_exists($tmp)) {
                unlink($tmp);
            }
            $mailing->removeAttachments(temp: true);
        }
    }
}
