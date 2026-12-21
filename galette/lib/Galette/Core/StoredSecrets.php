<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Galette\Core\Preferences\Storage;
use Galette\Entity\Webhook;

use function Safe\fileperms;

/**
 * Secrets stored in database, and how they are stored
 *
 * Tells how many are still in clear, stored before encryption existed, and how
 * many were encrypted with another key, which cannot be read anymore. Secrets in
 * clear are encrypted on upgrade, and from the command line.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class StoredSecrets
{
    public const string PREFERENCES = 'preferences';
    public const string TWOFACTOR = 'twofactor';
    public const string WEBHOOKS = 'webhooks';

    private SecretBox $secret_box;

    /**
     * Constructor
     *
     * @param Db         $zdb        Database instance
     * @param ?SecretBox $secret_box Secrets encryption, the configured one by default
     */
    public function __construct(private Db $zdb, ?SecretBox $secret_box = null)
    {
        $this->secret_box = $secret_box ?? SecretBox::fromConfig();
    }

    /**
     * How secrets are stored
     *
     * Never creates the key.
     *
     * @return array{key_file: string, key_exists: bool, key_id: ?string, native: bool, clear: array{preferences: int, twofactor: int, webhooks: int}, unreadable: array{preferences: int, twofactor: int, webhooks: int}, provided: list<string>, exposed: list<string>}
     */
    public function status(): array
    {
        return [
            'key_file' => $this->secret_box->getKeyFile(),
            'key_exists' => file_exists($this->secret_box->getKeyFile()),
            'key_id' => $this->secret_box->keyId(),
            'native' => SecretBox::isNative(),
            'clear' => $this->countClear(),
            'unreadable' => $this->countUnreadable(),
            'provided' => array_values(array_filter(
                [ProvidedSecret::DATABASE_PASSWORD, ProvidedSecret::SMTP_PASSWORD],
                ProvidedSecret::isProvided(...)
            )),
            'exposed' => self::exposedFiles([
                GALETTE_CONFIG_PATH . 'config.inc.php',
                $this->secret_box->getKeyFile(),
            ]),
        ];
    }

    /**
     * Files any user of the server can read, among those holding secrets
     *
     * Only told: permissions that suit a server depend on how it runs PHP.
     * Windows has no such permissions, PHP makes them up there.
     *
     * @param list<string> $files Paths
     *
     * @return list<string>
     */
    public static function exposedFiles(array $files): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return [];
        }

        return array_values(array_filter(
            $files,
            //a file is out of reach when its directory cannot be entered
            fn(string $file): bool => file_exists($file)
                && (fileperms($file) & 0o004) !== 0
                && (fileperms(dirname($file)) & 0o001) !== 0
        ));
    }

    /**
     * Is everything in order: a valid key, no secret in clear nor unreadable?
     *
     * @param array{key_id: ?string, clear: array<string, int>, unreadable: array<string, int>} $status Status
     */
    public static function isSound(array $status): bool
    {
        return self::problems($status) === [];
    }

    /**
     * What is wrong with how secrets are stored
     *
     * @param array{key_id: ?string, clear: array<string, int>, unreadable: array<string, int>} $status Status
     *
     * @return array{key?: string, clear?: string, unreadable?: string} Messages, none when sound
     */
    public static function problems(array $status): array
    {
        $problems = [];
        if ($status['key_id'] === null) {
            $problems['key'] = 'There is no valid encryption key: secrets cannot be stored. Restore the key from a backup, '
                . 'or make the configuration directory writable for a new one to be created.';
        }
        if (array_sum($status['clear']) > 0) {
            $problems['clear'] = 'Some secrets are stored in clear: run secrets:encrypt.';
        }
        if (array_sum($status['unreadable']) > 0) {
            $problems['unreadable'] = 'Some secrets were encrypted with another key: restore that key, or enter them again.';
        }
        return $problems;
    }

    /**
     * Count secrets still stored in clear
     *
     * @return array{preferences: int, twofactor: int, webhooks: int}
     */
    public function countClear(): array
    {
        return $this->countWhere(fn(string $value): bool => !SecretBox::isSealed($value));
    }

    /**
     * Count secrets encrypted with another key than the current one: they cannot be read
     *
     * Without a key, every encrypted secret is counted.
     *
     * @return array{preferences: int, twofactor: int, webhooks: int}
     */
    public function countUnreadable(): array
    {
        $key_id = $this->secret_box->keyId();
        return $this->countWhere(
            fn(string $value): bool => SecretBox::isSealed($value) && SecretBox::sealedKeyId($value) !== $key_id
        );
    }

    /**
     * Encrypt secrets still stored in clear
     *
     * @return array{preferences: int, twofactor: int, webhooks: int}|null How many
     *         have been encrypted; null when they cannot be
     */
    public function encrypt(): ?array
    {
        if (!$this->secret_box->isAvailable()) {
            return null;
        }

        $preferences = $this->clearOnly($this->preferences());
        foreach ($preferences as $name => $value) {
            $this->seal(
                table: Storage::TABLE,
                column: 'val_pref',
                where: ['nom_pref' => $name],
                value: $value,
                context: Storage::encryptionContext($name)
            );
        }

        $twofactor = $this->clearOnly($this->read(TwoFactorSecret::TABLE, TwoFactorSecret::PK));
        foreach ($twofactor as $id => $value) {
            $this->seal(
                table: TwoFactorSecret::TABLE,
                column: 'secret',
                where: [TwoFactorSecret::PK => $id],
                value: $value,
                context: TwoFactorSecret::encryptionContext($id)
            );
        }

        $webhooks = $this->clearOnly($this->read(Webhook::TABLE, Webhook::PK));
        foreach ($webhooks as $id => $value) {
            $this->seal(
                table: Webhook::TABLE,
                column: 'secret',
                where: [Webhook::PK => $id],
                value: $value,
                context: Webhook::SECRET_CONTEXT
            );
        }

        return [
            self::PREFERENCES => count($preferences),
            self::TWOFACTOR => count($twofactor),
            self::WEBHOOKS => count($webhooks),
        ];
    }

    /**
     * Encrypt one stored secret, only if it did not change meanwhile
     *
     * @param string               $table   Table name
     * @param string               $column  Column holding the secret
     * @param array<string, mixed> $where   Row
     * @param string               $value   Secret, in clear
     * @param string               $context Encryption context
     */
    private function seal(string $table, string $column, array $where, string $value, string $context): void
    {
        $update = $this->zdb->update($table);
        $update
            ->set([$column => $this->secret_box->seal($value, $context)])
            ->where($where + [$column => $value]);
        $this->zdb->execute($update);
    }

    /**
     * Count secrets matching a condition, by kind
     *
     * @param callable(string): bool $condition Condition on the stored value
     *
     * @return array{preferences: int, twofactor: int, webhooks: int}
     */
    private function countWhere(callable $condition): array
    {
        return [
            self::PREFERENCES => count(array_filter($this->preferences(), $condition)),
            self::TWOFACTOR => count(array_filter($this->read(TwoFactorSecret::TABLE, TwoFactorSecret::PK), $condition)),
            self::WEBHOOKS => count(array_filter($this->read(Webhook::TABLE, Webhook::PK), $condition)),
        ];
    }

    /**
     * Keep secrets stored in clear
     *
     * @template T of array-key
     *
     * @param array<T, string> $values Stored values
     *
     * @return array<T, string>
     */
    private function clearOnly(array $values): array
    {
        return array_filter($values, fn(string $value): bool => !SecretBox::isSealed($value));
    }

    /**
     * Secret preferences, empty ones aside
     *
     * @return array<string, string> Values by preference name
     */
    private function preferences(): array
    {
        $names = array_values(array_filter(
            array_keys(PreferencesSchema::getAll()),
            PreferencesSchema::isEncrypted(...)
        ));
        if ($names === []) {
            return [];
        }

        $select = $this->zdb->select(Storage::TABLE);
        $select->columns(['nom_pref', 'val_pref'])->where(['nom_pref' => $names]);

        $values = [];
        foreach ($this->zdb->execute($select) as $row) {
            $value = (string)$row->val_pref;
            if ($value !== '') {
                $values[(string)$row->nom_pref] = $value;
            }
        }
        return $values;
    }

    /**
     * Secrets of a table, empty ones aside
     *
     * @param string $table Table name
     * @param string $pk    Primary key
     *
     * @return array<int, string> Values by identifier
     */
    private function read(string $table, string $pk): array
    {
        $select = $this->zdb->select($table);
        $select->columns([$pk, 'secret']);

        $values = [];
        foreach ($this->zdb->execute($select) as $row) {
            $value = (string)$row->secret;
            if ($value !== '') {
                $values[(int)$row->$pk] = $value;
            }
        }
        return $values;
    }
}
