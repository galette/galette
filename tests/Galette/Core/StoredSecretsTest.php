<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Console\Command\SecretsEncrypt;
use Galette\Console\Command\SecretsStatus;
use Galette\Core\StoredSecrets;
use Galette\Core\Preferences;
use Galette\Core\Preferences\Storage;
use Galette\Core\ProvidedSecret;
use Galette\Core\SecretBox;
use Galette\Core\TwoFactorSecret;
use Galette\Entity\Webhook;
use Galette\Tests\GaletteTestCase;
use Galette\Updater\AbstractUpdater;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function Safe\chmod;
use function Safe\mkdir;
use function Safe\putenv;
use function Safe\rmdir;
use function Safe\touch;
use function Safe\unlink;

/**
 * Encryption of the secrets stored in clear, on upgrade or from command line
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class StoredSecretsTest extends GaletteTestCase
{
    protected int $seed = 20261217;

    private const string TOTP = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private int $id_adh;
    private int $id_webhook;
    private string $webhook_secret;

    /**
     * Store one secret of each kind in clear, as versions before 1.4.0 did
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->storeRaw(Storage::TABLE, ['val_pref' => 'sekret'], ['nom_pref' => 'pref_mail_smtp_password']);

        $member = $this->createMember($this->dataAdherentOne());
        $this->id_adh = self::notNull($member->id);
        $this->assertTrue((new TwoFactorSecret($this->zdb))->create($this->id_adh, self::TOTP));
        $this->storeRaw(TwoFactorSecret::TABLE, ['secret' => self::TOTP], [TwoFactorSecret::PK => $this->id_adh]);

        $webhook = $this->container->make(Webhook::class);
        $webhook->setName('receiver')->setUrl('https://example.com/hooks/galette');
        $this->assertTrue($webhook->save());
        $this->id_webhook = $webhook->getId();
        $this->webhook_secret = $webhook->getSecret();
        $this->storeRaw(Webhook::TABLE, ['secret' => $this->webhook_secret], [Webhook::PK => $this->id_webhook]);
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->zdb->execute($this->zdb->delete(Webhook::TABLE));
        $this->cleanMembers();
        $this->storeRaw(Storage::TABLE, ['val_pref' => ''], ['nom_pref' => 'pref_mail_smtp_password']);
        parent::tearDown();
    }

    /**
     * Write a raw value
     *
     * @param string               $table  Table name
     * @param array<string, mixed> $values Values
     * @param array<string, mixed> $where  Row
     */
    private function storeRaw(string $table, array $values, array $where): void
    {
        $update = $this->zdb->update($table);
        $update->set($values)->where($where);
        $this->zdb->execute($update);
    }

    /**
     * Read a raw value
     *
     * @param string               $table  Table name
     * @param string               $column Column
     * @param array<string, mixed> $where  Row
     */
    private function storedValue(string $table, string $column, array $where): string
    {
        $select = $this->zdb->select($table);
        $select->where($where);
        return (string)self::notNull($this->zdb->execute($select)->current())->$column;
    }

    /**
     * Are every one of the stored secrets encrypted?
     */
    private function assertAllSealed(): void
    {
        $this->assertTrue(SecretBox::isSealed(
            $this->storedValue(Storage::TABLE, 'val_pref', ['nom_pref' => 'pref_mail_smtp_password'])
        ));
        $this->assertTrue(SecretBox::isSealed(
            $this->storedValue(TwoFactorSecret::TABLE, 'secret', [TwoFactorSecret::PK => $this->id_adh])
        ));
        $this->assertTrue(SecretBox::isSealed(
            $this->storedValue(Webhook::TABLE, 'secret', [Webhook::PK => $this->id_webhook])
        ));

        //and read as they were
        $this->assertSame('sekret', (new Preferences($this->zdb))->pref_mail_smtp_password);
        $twofactor = new TwoFactorSecret($this->zdb);
        $this->assertTrue($twofactor->load($this->id_adh));
        $this->assertSame(self::TOTP, $twofactor->getSecret());
        $this->assertSame(
            $this->webhook_secret,
            $this->container->make(Webhook::class, ['args' => $this->id_webhook])->getSecret()
        );
    }

    /**
     * Secrets in clear are encrypted, once
     */
    public function testEncrypt(): void
    {
        $secrets = new StoredSecrets($this->zdb);
        $this->assertSame(['preferences' => 1, 'twofactor' => 1, 'webhooks' => 1], $secrets->countClear());

        $this->assertSame(['preferences' => 1, 'twofactor' => 1, 'webhooks' => 1], $secrets->encrypt());
        $this->assertSame(['preferences' => 0, 'twofactor' => 0, 'webhooks' => 0], $secrets->countClear());
        $this->assertAllSealed();

        //running it again changes nothing
        $stored = $this->storedValue(Storage::TABLE, 'val_pref', ['nom_pref' => 'pref_mail_smtp_password']);
        $this->assertSame(['preferences' => 0, 'twofactor' => 0, 'webhooks' => 0], $secrets->encrypt());
        $this->assertSame(
            $stored,
            $this->storedValue(Storage::TABLE, 'val_pref', ['nom_pref' => 'pref_mail_smtp_password'])
        );
    }

    /**
     * Without a key, nothing is changed
     */
    public function testEncryptWithoutKey(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can write anywhere');
        }

        $dir = GALETTE_CACHE_DIR . 'readonly-' . $this->seed;
        mkdir($dir, 0o500);
        try {
            $secrets = new StoredSecrets($this->zdb, new SecretBox($dir . '/' . SecretBox::KEY_FILE));
            $this->assertNull($secrets->encrypt());
            $this->assertSame(['preferences' => 1, 'twofactor' => 1, 'webhooks' => 1], $secrets->countClear());
            $this->assertSame(
                'sekret',
                $this->storedValue(Storage::TABLE, 'val_pref', ['nom_pref' => 'pref_mail_smtp_password'])
            );
        } finally {
            rmdir($dir);
        }
    }

    /**
     * Command line
     */
    public function testCommand(): void
    {
        $command = $this->container->make(SecretsEncrypt::class, ['basepath' => GALETTE_ROOT]);
        $tester = new CommandTester($command);

        $tester->execute([]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('Stored secrets have been encrypted.', $tester->getDisplay());
        $this->assertStringContainsString(SecretBox::KEY_FILE, $tester->getDisplay());
        $this->assertAllSealed();

        $tester->execute([]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('No secret is stored in clear', $tester->getDisplay());
    }

    /**
     * 1.40 upgrade script
     */
    public function testUpgrade(): void
    {
        include_once GALETTE_BASE_PATH . 'install/scripts/upgrade-to-1.40.php';
        $updater = new \Galette\Updates\UpgradeTo140();
        $zdb = new \ReflectionProperty($updater, 'zdb');
        $zdb->setValue($updater, $this->zdb);

        $encrypt = new \ReflectionMethod($updater, 'encryptSecrets');
        $encrypt->invoke($updater);
        $this->assertAllSealed();
        $this->assertSame(
            [['message' => 'Stored secrets have been encrypted.', 'type' => AbstractUpdater::REPORT_SUCCESS]],
            array_map(
                fn(array $entry): array => ['message' => $entry['message'], 'type' => $entry['type']],
                $updater->getReport()
            )
        );

        //nothing left to report
        $encrypt->invoke($updater);
        $this->assertCount(1, $updater->getReport());
    }

    /**
     * Status tells what is in clear, and what cannot be read
     */
    public function testStatus(): void
    {
        $secrets = new StoredSecrets($this->zdb);
        $status = $secrets->status();
        $this->assertSame(SecretBox::fromConfig()->getKeyFile(), $status['key_file']);
        $this->assertSame(SecretBox::isNative(), $status['native']);
        $this->assertSame(['preferences' => 1, 'twofactor' => 1, 'webhooks' => 1], $status['clear']);
        $this->assertSame(['preferences' => 0, 'twofactor' => 0, 'webhooks' => 0], $status['unreadable']);
        $this->assertFalse(StoredSecrets::isSound($status));

        $this->assertNotNull($secrets->encrypt());
        $status = $secrets->status();
        $this->assertTrue($status['key_exists']);
        $this->assertNotNull($status['key_id']);
        $this->assertTrue(StoredSecrets::isSound($status));

        //encrypted with another key
        $other_key = GALETTE_CACHE_DIR . 'other-' . $this->seed . '.key';
        $sealed = (new SecretBox($other_key))->seal('sekret', 'preferences/pref_mail_smtp_password');
        unlink($other_key);
        $this->storeRaw(Storage::TABLE, ['val_pref' => $sealed], ['nom_pref' => 'pref_mail_smtp_password']);
        $status = $secrets->status();
        $this->assertSame(['preferences' => 1, 'twofactor' => 0, 'webhooks' => 0], $status['unreadable']);
        $this->assertFalse(StoredSecrets::isSound($status));

        //without a key, nothing can be read, and no key is created
        $dir = GALETTE_CACHE_DIR . 'nokey-' . $this->seed;
        mkdir($dir, 0o700);
        try {
            $status = (new StoredSecrets($this->zdb, new SecretBox($dir . '/' . SecretBox::KEY_FILE)))->status();
            $this->assertFalse($status['key_exists']);
            $this->assertNull($status['key_id']);
            $this->assertSame(['preferences' => 1, 'twofactor' => 1, 'webhooks' => 1], $status['unreadable']);
            $this->assertFileDoesNotExist($dir . '/' . SecretBox::KEY_FILE);
        } finally {
            rmdir($dir);
        }
    }

    /**
     * Status from command line fails when something has to be done
     */
    public function testStatusCommand(): void
    {
        $command = $this->container->make(SecretsStatus::class, ['basepath' => GALETTE_ROOT]);
        $tester = new CommandTester($command);

        $tester->execute([]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('galette:secrets:encrypt', $tester->getDisplay());

        $this->assertNotNull((new StoredSecrets($this->zdb))->encrypt());
        $tester->execute([]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('Every secret is encrypted with the current key.', $tester->getDisplay());
    }

    /**
     * Files any user of the server can read are told, those out of reach are not
     */
    public function testExposedFiles(): void
    {
        $dir = GALETTE_CACHE_DIR . 'exposed-' . $this->seed;
        $file = $dir . '/secret';
        mkdir($dir);
        touch($file);
        try {
            chmod($dir, 0o755);
            chmod($file, 0o644);
            $this->assertSame([$file], StoredSecrets::exposedFiles([$file, $dir . '/missing']));

            chmod($file, 0o640);
            $this->assertSame([], StoredSecrets::exposedFiles([$file]));

            chmod($file, 0o644);
            chmod($dir, 0o750);
            $this->assertSame([], StoredSecrets::exposedFiles([$file]));
        } finally {
            unlink($file);
            rmdir($dir);
        }
    }

    /**
     * Secrets provided by the environment are named, never shown
     */
    public function testProvidedSecrets(): void
    {
        $this->assertNotNull((new StoredSecrets($this->zdb))->encrypt());
        putenv(ProvidedSecret::SMTP_PASSWORD . '=sekret');
        try {
            $command = $this->container->make(SecretsStatus::class, ['basepath' => GALETTE_ROOT]);
            $tester = new CommandTester($command);
            $tester->execute([]);
            $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
            $this->assertStringContainsString(ProvidedSecret::SMTP_PASSWORD, $tester->getDisplay());
            $this->assertStringNotContainsString('sekret', $tester->getDisplay());
        } finally {
            putenv(ProvidedSecret::SMTP_PASSWORD);
        }
    }
}
