<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;
use RuntimeException;
use Throwable;

use function Safe\base64_decode;
use function Safe\chmod;
use function Safe\fclose;
use function Safe\fflush;
use function Safe\file_get_contents;
use function Safe\fwrite;
use function Safe\sodium_crypto_aead_xchacha20poly1305_ietf_decrypt;
use function Safe\sodium_crypto_aead_xchacha20poly1305_ietf_encrypt;
use function Safe\unlink;

/**
 * Encryption of the secrets Galette has to read back, such as the SMTP password
 *
 * They cannot be hashed, so a dump of the database used to give them away. They
 * are now encrypted with a key kept in the configuration directory, out of the
 * database: a dump, a backup or a read-only SQL injection is no longer enough.
 * A compromised web server still is, the key being readable there.
 *
 * XChaCha20-Poly1305, from the sodium extension, or from its polyfill where the
 * extension is missing, as it often is on shared hosting: slower, but secrets are
 * seldom encrypted or decrypted.
 *
 * The key is created by the installer, or the first time a secret is stored.
 * Without it, a secret is refused, never stored in clear. A value stored in clear
 * by a version that did not encrypt is read as it is, until it is encrypted on
 * upgrade.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class SecretBox
{
    /** Marks an encrypted value; its version says how it was encrypted */
    public const string PREFIX = '$gx1$';
    /** Key file name, in the configuration directory */
    public const string KEY_FILE = 'encryption.key';

    /** @var array<string, self> Instances by key file, the key is read once per request */
    private static array $instances = [];

    private ?string $key = null;
    private bool $key_read = false;

    /**
     * Constructor
     *
     * @param string $key_file Path of the key file, created when missing
     */
    public function __construct(private readonly string $key_file)
    {
    }

    /**
     * Instance using the key of the configuration directory
     */
    public static function fromConfig(): self
    {
        $key_file = GALETTE_CONFIG_PATH . self::KEY_FILE;
        return self::$instances[$key_file] ??= new self($key_file);
    }

    /**
     * Is value encrypted?
     *
     * @param string $value Stored value
     */
    public static function isSealed(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }

    /**
     * Identifier of the key an encrypted value was encrypted with
     *
     * @param string $value Stored value
     *
     * @return ?string null when value is not encrypted
     */
    public static function sealedKeyId(string $value): ?string
    {
        if (!self::isSealed($value)) {
            return null;
        }
        return explode('$', substr($value, strlen(self::PREFIX)), 2)[0];
    }

    /**
     * Is the sodium extension loaded, rather than its slower polyfill?
     */
    public static function isNative(): bool
    {
        return extension_loaded('sodium');
    }

    /**
     * Encrypt a secret
     *
     * @param string $value   Secret
     * @param string $context What the secret is, such as the preference it is
     *                        stored in: a value copied elsewhere will not decrypt
     *
     * @throws RuntimeException When there is no key to encrypt with
     */
    public function seal(string $value, string $context): string
    {
        if ($value === '' || self::isSealed($value)) {
            return $value;
        }

        $key = $this->key(create: true);
        if ($key === null) {
            throw new RuntimeException(sprintf(
                'Secret for %1$s cannot be stored: encryption key %2$s is not available.',
                $context,
                $this->key_file
            ));
        }

        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $encrypted = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            message: $value,
            additional_data: $context,
            nonce: $nonce,
            key: $key
        );

        return self::PREFIX . self::keyIdOf($key) . '$' . base64_encode($nonce . $encrypted);
    }

    /**
     * Decrypt a secret
     *
     * A value that was never encrypted is returned as it is. One that cannot be
     * decrypted, with a lost or another key, reads as empty: it has to be
     * entered again.
     *
     * @param string $value   Stored value
     * @param string $context Context the value was encrypted with
     */
    public function open(string $value, string $context): string
    {
        if (!self::isSealed($value)) {
            return $value;
        }

        $parts = explode('$', substr($value, strlen(self::PREFIX)), 2);
        $key = $this->key(create: false);
        if ($key === null || count($parts) !== 2 || $parts[0] !== self::keyIdOf($key)) {
            Analog::log(
                sprintf(
                    'Secret for %1$s cannot be decrypted: encryption key %2$s is missing or is not the one it was encrypted with.',
                    $context,
                    $this->key_file
                ),
                Analog::ERROR
            );
            return '';
        }

        try {
            $raw = base64_decode($parts[1], strict: true);
            $nonce_length = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
            if (strlen($raw) < $nonce_length + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
                throw new RuntimeException('Encrypted value is too short.');
            }
            return sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                ciphertext: substr($raw, $nonce_length),
                additional_data: $context,
                nonce: substr($raw, 0, $nonce_length),
                key: $key
            );
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                sprintf('Secret for %1$s cannot be decrypted: it has been altered.', $context),
                Analog::ERROR
            );
            return '';
        }
    }

    /**
     * Can secrets be encrypted?
     *
     * Creates the key if it is missing.
     */
    public function isAvailable(): bool
    {
        return $this->key(create: true) !== null;
    }

    /**
     * Identifier of the key in use, stored along with the values it encrypted
     *
     * @return ?string null when there is no valid key
     */
    public function keyId(): ?string
    {
        $key = $this->key(create: false);
        return $key === null ? null : self::keyIdOf($key);
    }

    /**
     * Derive a key for another purpose, such as another encryption library
     *
     * Creates the key if it is missing. The one in use cannot be found back from
     * a derived key.
     *
     * @param string $purpose What the derived key is for
     *
     * @return ?string 32 bytes, null when there is no valid key
     */
    public function deriveKey(string $purpose): ?string
    {
        $key = $this->key(create: true);
        return $key === null ? null : hash_hkdf(algo: 'sha256', key: $key, length: 32, info: 'galette ' . $purpose);
    }

    /**
     * Path of the key file
     */
    public function getKeyFile(): string
    {
        return $this->key_file;
    }

    /**
     * Identifier of a key
     *
     * A keyed hash: it says which key encrypted a value without telling
     * anything about that key.
     *
     * @param string $key Key
     */
    private static function keyIdOf(string $key): string
    {
        return substr(hash_hmac('sha256', 'galette encryption key', $key), 0, 8);
    }

    /**
     * Get the key, read once
     *
     * @param bool $create Create the key when there is none
     */
    private function key(bool $create): ?string
    {
        if (!$this->key_read || ($this->key === null && $create)) {
            $this->key_read = true;
            $this->key = $this->readKey();
            if ($this->key === null && $create && !file_exists($this->key_file)) {
                $this->key = $this->createKey() ?? $this->readKey();
            }
        }

        return $this->key;
    }

    /**
     * Read the key file
     */
    private function readKey(): ?string
    {
        if (!file_exists($this->key_file)) {
            return null;
        }

        try {
            $key = base64_decode(trim(file_get_contents($this->key_file)), strict: true);
        } catch (Throwable $e) {
            Logs::exception($e, sprintf('Encryption key %1$s cannot be read.', $this->key_file), Analog::ERROR);
            return null;
        }

        if (strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            Analog::log(sprintf('Encryption key %1$s is not valid.', $this->key_file), Analog::ERROR);
            return null;
        }

        return $key;
    }

    /**
     * Create the key file
     *
     * Never replaces an existing one, even unreadable: secrets it encrypted
     * would be lost for good.
     */
    private function createKey(): ?string
    {
        if (!is_writable(dirname($this->key_file))) {
            return null;
        }

        $key = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        try {
            //'x' fails when the file exists: another request may just have created it
            $fd = @\fopen($this->key_file, 'x'); //@phpstan-ignore theCodingMachineSafe.function
            if ($fd === false) {
                return null;
            }
            try {
                chmod($this->key_file, 0o600);
            } catch (Throwable $e) {
                Logs::exception(
                    $e,
                    sprintf('Encryption key %1$s cannot be made private.', $this->key_file),
                    Analog::WARNING
                );
            }
            $this->writeKey($fd, base64_encode($key) . "\n");
        } catch (Throwable $e) {
            Logs::exception($e, sprintf('Encryption key %1$s cannot be created.', $this->key_file), Analog::ERROR);
            return null;
        }

        Analog::log(sprintf('Encryption key %1$s has been created.', $this->key_file), Analog::INFO);
        return $key;
    }

    /**
     * Write the key in the file just created
     *
     * An incomplete file is removed: it would be kept as an invalid key, and
     * prevent from creating another one.
     *
     * @param resource $fd   File, closed afterwards
     * @param string   $data Data to write
     */
    private function writeKey($fd, string $data): void
    {
        $written = false;
        try {
            $length = fwrite($fd, $data);
            fflush($fd);
            $written = $length === strlen($data);
        } finally {
            fclose($fd);
            if (!$written) {
                unlink($this->key_file);
            }
        }

        if (!$written) {
            throw new RuntimeException('Encryption key could not be written.');
        }
    }
}
