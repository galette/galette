<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\SecretBox;
use PHPUnit\Framework\TestCase;

use function Safe\base64_decode;
use function Safe\chmod;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\fopen;
use function Safe\fileperms;
use function Safe\glob;
use function Safe\mkdir;
use function Safe\rmdir;
use function Safe\unlink;

/**
 * Secrets encryption tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class SecretBoxTest extends TestCase
{
    private const string SECRET = 'my SMTP password';
    private const string CONTEXT = 'preferences/pref_mail_smtp_password';

    private string $dir;

    /**
     * Set up a directory for the key
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/galette-secretbox-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700);
    }

    /**
     * Remove the key directory
     */
    public function tearDown(): void
    {
        parent::tearDown();
        //failures are logged on purpose here: they must not reach the next test checking its logs
        global $galette_log_var;
        $galette_log_var = null;
        chmod($this->dir, 0o700);
        foreach (glob($this->dir . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /**
     * Get the key file path
     */
    private function keyFile(): string
    {
        return $this->dir . '/' . SecretBox::KEY_FILE;
    }

    /**
     * A secret is read back as it was, and never stored in clear
     */
    public function testRoundTrip(): void
    {
        $box = new SecretBox($this->keyFile());
        $sealed = $box->seal(self::SECRET, self::CONTEXT);

        $this->assertTrue(SecretBox::isSealed($sealed));
        $this->assertStringNotContainsString(self::SECRET, $sealed);
        $this->assertStringStartsWith(SecretBox::PREFIX . $box->keyId() . '$', $sealed);
        $this->assertSame($box->keyId(), SecretBox::sealedKeyId($sealed));
        $this->assertNull(SecretBox::sealedKeyId(self::SECRET));
        $this->assertSame(self::SECRET, $box->open($sealed, self::CONTEXT));

        //a new instance reads the same key
        $this->assertSame(self::SECRET, (new SecretBox($this->keyFile()))->open($sealed, self::CONTEXT));

        //every encryption differs, the same secret cannot be spotted
        $this->assertNotSame($sealed, $box->seal(self::SECRET, self::CONTEXT));
    }

    /**
     * The key is created once, readable by its owner only
     */
    public function testKeyCreation(): void
    {
        $this->assertFileDoesNotExist($this->keyFile());

        $box = new SecretBox($this->keyFile());
        $this->assertNull($box->keyId());
        $this->assertTrue($box->isAvailable());
        $this->assertFileExists($this->keyFile());
        $this->assertSame(0o600, fileperms($this->keyFile()) & 0o777);
        $this->assertSame(32, strlen(base64_decode(trim(file_get_contents($this->keyFile())), strict: true)));

        $key_id = (new SecretBox($this->keyFile()))->keyId();
        $this->assertNotNull($key_id);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $key_id);
    }

    /**
     * Empty values and values already encrypted are left alone
     */
    public function testNothingToSeal(): void
    {
        $box = new SecretBox($this->keyFile());
        $this->assertSame('', $box->seal('', self::CONTEXT));
        //no key is created for nothing
        $this->assertFileDoesNotExist($this->keyFile());

        $sealed = $box->seal(self::SECRET, self::CONTEXT);
        $this->assertSame($sealed, $box->seal($sealed, self::CONTEXT));
    }

    /**
     * A value stored before encryption existed is read as it is
     */
    public function testLegacyClearValue(): void
    {
        $box = new SecretBox($this->keyFile());
        $this->assertSame(self::SECRET, $box->open(self::SECRET, self::CONTEXT));
        $this->assertSame('', $box->open('', self::CONTEXT));
    }

    /**
     * A value copied to another place does not decrypt
     */
    public function testContextIsBound(): void
    {
        $box = new SecretBox($this->keyFile());
        $sealed = $box->seal(self::SECRET, self::CONTEXT);
        $this->assertSame('', $box->open($sealed, 'preferences/pref_2fa_superadmin_secret'));
    }

    /**
     * An altered value does not decrypt
     */
    public function testAlteredValue(): void
    {
        $box = new SecretBox($this->keyFile());
        $sealed = $box->seal(self::SECRET, self::CONTEXT);

        [$prefix, $data] = explode('$', substr($sealed, strlen(SecretBox::PREFIX)), 2);
        $raw = base64_decode($data, strict: true);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
        $altered = SecretBox::PREFIX . $prefix . '$' . base64_encode($raw);
        $this->assertSame('', $box->open($altered, self::CONTEXT));

        $this->assertSame('', $box->open(SecretBox::PREFIX . $prefix . '$not base64!', self::CONTEXT));
        $this->assertSame('', $box->open(SecretBox::PREFIX . $prefix . '$' . base64_encode('short'), self::CONTEXT));
        $this->assertSame('', $box->open(SecretBox::PREFIX . 'garbage', self::CONTEXT));
    }

    /**
     * A value encrypted with another key, or a lost one, reads as empty
     */
    public function testLostKey(): void
    {
        $sealed = (new SecretBox($this->keyFile()))->seal(self::SECRET, self::CONTEXT);
        $key = file_get_contents($this->keyFile());
        unlink($this->keyFile());

        //key lost: nothing to decrypt with
        $box = new SecretBox($this->keyFile());
        $this->assertSame('', $box->open($sealed, self::CONTEXT));
        $this->assertFileDoesNotExist($this->keyFile());

        //another key has been created meanwhile
        $this->assertTrue($box->isAvailable());
        $this->assertSame('', $box->open($sealed, self::CONTEXT));

        //original key restored
        unlink($this->keyFile());
        file_put_contents($this->keyFile(), $key);
        $this->assertSame(self::SECRET, (new SecretBox($this->keyFile()))->open($sealed, self::CONTEXT));
    }

    /**
     * An existing key is never replaced, even an invalid one
     */
    public function testInvalidKeyIsKept(): void
    {
        file_put_contents($this->keyFile(), 'not a key');

        $box = new SecretBox($this->keyFile());
        $this->assertFalse($box->isAvailable());
        $this->assertNull($box->keyId());
        try {
            $box->seal(self::SECRET, self::CONTEXT);
            $this->fail('A secret must never be stored in clear');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cannot be stored', $e->getMessage());
        }
        $this->assertSame('not a key', file_get_contents($this->keyFile()));
    }

    /**
     * A key that could not be written does not prevent from creating another one
     */
    public function testIncompleteKeyIsRemoved(): void
    {
        file_put_contents($this->keyFile(), '');
        $box = new SecretBox($this->keyFile());
        $write = new \ReflectionMethod($box, 'writeKey');

        try {
            //writing fails, file being open to read only
            $write->invoke($box, fopen($this->keyFile(), 'r'), 'a key');
            $this->fail('Key has been written');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        }

        $this->assertFileDoesNotExist($this->keyFile());
        $this->assertTrue($box->isAvailable());
    }

    /**
     * Without a key, secrets are refused, never stored in clear
     */
    public function testNoWritableDirectory(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can write anywhere');
        }

        chmod($this->dir, 0o500);
        $box = new SecretBox($this->keyFile());
        $this->assertFalse($box->isAvailable());
        $this->assertFileDoesNotExist($this->keyFile());
        //nothing to encrypt is fine
        $this->assertSame('', $box->seal('', self::CONTEXT));

        $this->expectException(\RuntimeException::class);
        $box->seal(self::SECRET, self::CONTEXT);
    }
}
