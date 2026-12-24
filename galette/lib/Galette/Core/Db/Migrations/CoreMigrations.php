<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Migrations;

use Analog\Analog;
use Galette\Core\Db;

use function Safe\scandir;

/**
 * Migrations of Galette itself
 *
 * Tells whether the database is up to date without loading any migration: this is checked
 * on each request.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class CoreMigrations
{
    public const string CORE_NAMESPACE = 'Galette\Migrations';
    public const string PATH = GALETTE_ROOT . 'lib/Galette/Migrations';
    /**
     * Last migration development databases already had, from the update script used before
     * migrations: they are in version 2.000 without any recorded migration
     */
    private const string LAST_SCRIPTED = self::CORE_NAMESPACE . '\Version202612231150';

    /**
     * Database version while migrations run from a version that had none
     *
     * A restored backup brings the former version back, but leaves the table of migrations as it
     * is: what it tells does not match the database anymore. An interrupted update keeps this one.
     */
    public const string STARTED_VERSION = '1.900';

    /**
     * Tables that migrations create, those that reference others first
     *
     * No backup of a version without migrations has them: restoring one leaves them as they are.
     */
    public const array ADDED_TABLES = [
        'oauth_refresh_tokens',
        'oauth_codes',
        'oauth_consents',
        'oauth_keys',
        'api_tokens',
        'oauth_clients',
        'webhooks_deliveries',
        'webhooks',
        'email_checks',
        'members_roles',
        'roles_permissions',
        'known_permissions',
        'roles',
        'positions'
    ];

    /**
     * Constructor
     *
     * @param Db $zdb Database instance
     */
    public function __construct(private Db $zdb)
    {
    }

    /**
     * Get migrations that have not been run
     *
     * @return list<string>
     */
    public function getMissing(): array
    {
        return array_values(array_diff($this->getAvailable(), $this->getDone() ?? []));
    }

    /**
     * Get migrations that have been run, but that this version of Galette does not know:
     * the database comes from a newer one
     *
     * @return list<string>
     */
    public function getUnknown(): array
    {
        return array_values(array_diff($this->getDone() ?? [], $this->getAvailable()));
    }

    /**
     * Get what runs migrations
     */
    public function getMigrator(): Migrator
    {
        return new Migrator($this->zdb, self::CORE_NAMESPACE, self::PATH);
    }

    /**
     * Record all migrations for a new instance, that may replace a former one
     *
     * Those it had run and that this version does not know are forgotten.
     */
    public function markAsNew(): void
    {
        foreach ($this->getUnknown() as $version) {
            $this->zdb->dbal->delete(PREFIX_DB . Migrator::TABLE, ['version' => $version]);
        }
        $this->getMigrator()->markAsDone();
    }

    /**
     * Does the database come from a version that had no migrations?
     *
     * Those that are recorded, if any, are not the ones of this database.
     *
     * @param string $version Database version
     */
    public static function isFormer(string $version): bool
    {
        return (float)$version < (float)self::STARTED_VERSION;
    }

    /**
     * Prepare the database before running migrations: record what the update script used before
     * them already did, or forget those that had been run before a backup was restored
     *
     * @param string $version Database version
     */
    public function prepare(string $version): void
    {
        if (self::isFormer($version)) {
            $recorded = $this->getDone();
            if ($recorded !== null) {
                $this->dropAddedTables();
            }
            foreach ($recorded ?? [] as $done) {
                $this->zdb->dbal->delete(PREFIX_DB . Migrator::TABLE, ['version' => $done]);
            }
            //comes last: if interrupted before, everything is forgotten again
            $this->zdb->dbal->executeStatement(
                'UPDATE ' . PREFIX_DB . 'database SET version = ' . self::STARTED_VERSION
            );
        } elseif ((float)$version >= 2.0 && $this->getDone() === null) {
            $this->getMigrator()->markAsDone(self::LAST_SCRIPTED);
        }
    }

    /**
     * Drop tables a restored backup left behind
     *
     * Their rows are about members of the former database: tokens would give access to the
     * accounts of whoever has the same identifiers now.
     */
    private function dropAddedTables(): void
    {
        $postgres = $this->zdb->isPostgres();
        if (!$postgres) {
            //tables of plugins may reference them
            $this->zdb->dbal->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        }
        try {
            foreach (self::ADDED_TABLES as $table) {
                if ($this->zdb->tableExists($table)) {
                    $this->zdb->dbal->executeStatement(
                        'DROP TABLE ' . PREFIX_DB . $table . ($postgres ? ' CASCADE' : '')
                    );
                    Analog::log(
                        'Table ' . PREFIX_DB . $table . ' does not come from the restored database, it has been dropped.',
                        Analog::INFO
                    );
                }
            }
        } finally {
            if (!$postgres) {
                $this->zdb->dbal->executeStatement('SET FOREIGN_KEY_CHECKS=1');
            }
        }
    }

    /**
     * Get migrations of this version
     *
     * @return list<string>
     */
    private function getAvailable(): array
    {
        //glob() would take brackets in the path for a pattern
        $files = array_filter(
            scandir(self::PATH),
            static fn(string $file): bool => str_starts_with($file, 'Version') && str_ends_with($file, '.php')
        );
        return array_values(array_map(
            static fn(string $file): string => self::CORE_NAMESPACE . '\\' . basename($file, '.php'),
            $files
        ));
    }

    /**
     * Get migrations that have been run, those of plugins aside
     *
     * @return ?list<string> Null if none has ever been
     */
    private function getDone(): ?array
    {
        if (!$this->zdb->tableExists(Migrator::TABLE)) {
            return null;
        }
        $versions = $this->zdb->dbal->fetchFirstColumn('SELECT version FROM ' . PREFIX_DB . Migrator::TABLE);
        return array_values(array_filter(
            array_map(strval(...), $versions),
            static fn(string $version): bool => str_starts_with($version, self::CORE_NAMESPACE . '\\')
        ));
    }
}
