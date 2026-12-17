<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Preferences;

use Analog\Analog;
use Galette\Core\Logs;
use Galette\Core\Db;
use Galette\Core\PreferencesSchema;
use Galette\Core\SecretBox;
use Throwable;

/**
 * The preferences table
 *
 * Every statement run against galette_preferences lives here, so that reading
 * a preference, deciding what to write and knowing how it is stored stop being
 * the same piece of code.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class Storage
{
    public const string TABLE = 'preferences';
    public const string PK = 'id_pref';

    /** Rows that predate the autoincrement column */
    private const int LEGACY_ROWS = 7;

    private readonly SecretBox $secret_box;

    /**
     * Encrypted values as they were read, by preference name
     *
     * A secret that did not change is written back as it was read: it is not
     * encrypted again on every save, and one that could not be decrypted is
     * kept, to come back if its key is restored.
     *
     * @var array<string, array{value: string, stored: string}>
     */
    private array $sealed = [];

    /**
     * Values stored in clear, by preference name
     *
     * Those of secrets come from a version that did not encrypt. Which ones are
     * secrets is not known yet: plugins declare theirs after preferences are loaded.
     *
     * Encrypted on the next save; written back as they are when there is no
     * key, for the other preferences to be saved still.
     *
     * @var array<string, string>
     */
    private array $clear = [];

    /**
     * Constructor
     *
     * @param Db         $zdb        Db instance
     * @param ?SecretBox $secret_box Secrets encryption, the configured one by default
     */
    public function __construct(private readonly Db $zdb, ?SecretBox $secret_box = null)
    {
        $this->secret_box = $secret_box ?? SecretBox::fromConfig();
    }

    /**
     * Can secrets be stored? They are never stored in clear
     */
    public function canStoreSecrets(): bool
    {
        return $this->secret_box->isAvailable();
    }

    /**
     * Path of the key secrets are encrypted with
     */
    public function getKeyFile(): string
    {
        return $this->secret_box->getKeyFile();
    }

    /**
     * Read every stored preference
     *
     * @return array<string, string>|null Null when the table cannot be read
     */
    public function readAll(): ?array
    {
        try {
            $values = [];
            $this->sealed = [];
            $this->clear = [];
            foreach ($this->zdb->selectAll(self::TABLE) as $pref) {
                $values[$pref->nom_pref] = $this->fromStorage($pref->nom_pref, $pref->val_pref);
            }

            return $values;
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                'Preferences cannot be loaded. Galette should not work without preferences. Exiting.',
                Analog::URGENT
            );
            return null;
        }
    }

    /**
     * Add preferences the table does not hold yet
     *
     * @param array<string, mixed> $values Values to insert
     */
    public function insertMissing(array $values): bool
    {
        if ($values === []) {
            return true;
        }

        try {
            $this->zdb->handleSequence(self::TABLE, self::PK, self::LEGACY_ROWS);
            $this->insertAll($values);
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to add missing preferences.', Analog::WARNING);
            return false;
        }

        Analog::log(
            'Missing preferences were successfully stored into database.',
            Analog::INFO
        );

        return true;
    }

    /**
     * Drop every preference and store the given ones
     *
     * @param array<string, mixed> $values Values to store
     *
     * @throws Throwable
     */
    public function replaceAll(array $values): bool
    {
        try {
            $delete = $this->zdb->delete(self::TABLE);
            $this->zdb->execute($delete);

            $this->insertAll($values);
            $this->zdb->handleSequence(self::TABLE, self::PK, count($values));

            Analog::log(
                'Default preferences were successfully stored into database.',
                Analog::INFO
            );
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to initialize default preferences', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Write one preference
     *
     * @param string $name  Preference name
     * @param mixed  $value Value to store
     */
    public function updateOne(string $name, mixed $value): bool
    {
        try {
            $update = $this->zdb->update(self::TABLE);
            $update
                ->set(['val_pref' => $this->toStorage($name, $value)])
                ->where->equalTo('nom_pref', $name);
            $this->zdb->execute($update);

            Analog::log(sprintf('%s updated.', $name), Analog::INFO);
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, sprintf('Unable to store update field %s', $name), Analog::WARNING);
            return false;
        }
    }

    /**
     * Write several preferences at once
     *
     * @param array<string, mixed> $values Values to store
     */
    public function updateMany(array $values): bool
    {
        try {
            $this->zdb->beginTransaction();

            $update = $this->zdb->update(self::TABLE);
            $update->set(['val_pref' => ':val_pref'])->where->equalTo('nom_pref', ':nom_pref');
            $stmt = $this->zdb->sql->prepareStatementForSqlObject($update);

            foreach ($values as $name => $value) {
                Analog::log('Storing ' . $name, Analog::DEBUG);
                $stmt->execute(['val_pref' => $this->toStorage($name, $value), 'nom_pref' => $name]);
            }

            $this->zdb->commit();
            Analog::log(
                'Preferences were successfully stored into database.',
                Analog::INFO
            );
            return true;
        } catch (Throwable $e) {
            if ($this->zdb->inTransaction()) {
                $this->zdb->rollback();
            }

            Logs::exception($e, 'Unable to store preferences', Analog::WARNING);
            return false;
        }
    }

    /**
     * Insert a batch of preferences
     *
     * @param array<string, mixed> $values Values to insert
     *
     * @throws Throwable
     */
    private function insertAll(array $values): void
    {
        $insert = $this->zdb->insert(self::TABLE);
        $insert->values(['nom_pref' => ':nom_pref', 'val_pref' => ':val_pref']);
        $stmt = $this->zdb->sql->prepareStatementForSqlObject($insert);

        foreach ($values as $name => $value) {
            $stmt->execute(['nom_pref' => $name, 'val_pref' => $this->toStorage($name, $value)]);
        }
    }

    /**
     * Value of a preference as it is read
     *
     * Any encrypted value is decrypted, whether its preference is known yet or
     * not: plugins declare theirs after preferences are loaded.
     *
     * @param string $name   Preference name
     * @param mixed  $stored Stored value
     */
    private function fromStorage(string $name, mixed $stored): mixed
    {
        if (!is_string($stored) || !SecretBox::isSealed($stored)) {
            if (is_string($stored) && $stored !== '') {
                $this->clear[$name] = $stored;
            }
            return $stored;
        }

        $value = $this->secret_box->open($stored, self::encryptionContext($name));
        $this->sealed[$name] = ['value' => $value, 'stored' => $stored];
        return $value;
    }

    /**
     * Value of a preference as it is stored
     *
     * @param string $name  Preference name
     * @param mixed  $value Value
     */
    private function toStorage(string $name, mixed $value): mixed
    {
        if (!PreferencesSchema::isEncrypted($name) && !isset($this->sealed[$name])) {
            return $value;
        }

        $value = (string)$value;
        if (isset($this->sealed[$name]) && $this->sealed[$name]['value'] === $value) {
            return $this->sealed[$name]['stored'];
        }

        if (($this->clear[$name] ?? null) === $value && !$this->secret_box->isAvailable()) {
            return $value;
        }

        //throws when there is no key: a secret is never stored in clear
        $stored = $this->secret_box->seal($value, self::encryptionContext($name));
        unset($this->clear[$name]);
        if ($stored === '') {
            unset($this->sealed[$name]);
        } else {
            $this->sealed[$name] = ['value' => $value, 'stored' => $stored];
        }
        return $stored;
    }

    /**
     * Encryption context of a preference: its value cannot be moved to another one
     *
     * @param string $name Preference name
     */
    public static function encryptionContext(string $name): string
    {
        return 'preferences/' . $name;
    }
}
