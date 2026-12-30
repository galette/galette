<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Migrations;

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
     * Database version while migrations run from a version that had none
     *
     * An interrupted update keeps it, and can be started again; a restored backup brings the
     * former version back.
     */
    public const string STARTED_VERSION = '1.900';

    /** Recorded along with migrations from their end until data have been initialized */
    private const string INITIALIZATION = 'initialization';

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
     * Record that data are to be initialized: the database is not up to date until they are,
     * even if there are no more migrations to run
     */
    public function startInitialization(): void
    {
        if (!$this->isInitializationPending()) {
            $this->zdb->dbal->insert(PREFIX_DB . Migrator::TABLE, ['version' => self::INITIALIZATION]);
        }
    }

    /**
     * Record that data have been initialized
     */
    public function endInitialization(): void
    {
        $this->zdb->dbal->delete(PREFIX_DB . Migrator::TABLE, ['version' => self::INITIALIZATION]);
    }

    /**
     * Has an update stopped before data were initialized?
     */
    public function isInitializationPending(): bool
    {
        return in_array(self::INITIALIZATION, $this->getRecorded() ?? [], strict: true);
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
        $this->endInitialization();
    }

    /**
     * Has the backup of a version without migrations been restored over a more recent database?
     *
     * Tables that did not exist in this version are still there, with the data of the former
     * database: tokens would give access to the accounts of whoever has the same identifiers now.
     *
     * @param string $version Database version
     */
    public function isRestored(string $version): bool
    {
        return $this->isFormer($version) && $this->zdb->tableExists(Migrator::TABLE);
    }

    /**
     * Prepare the database before running migrations: they can be started again from there
     *
     * @param string $version Database version
     */
    public function prepare(string $version): void
    {
        if ($this->isFormer($version)) {
            $this->zdb->dbal->executeStatement(
                'UPDATE ' . PREFIX_DB . 'database SET version = ' . self::STARTED_VERSION
            );
        }
    }

    /**
     * Does the database come from a version that had no migrations?
     *
     * @param string $version Database version
     */
    private function isFormer(string $version): bool
    {
        return (float)$version < (float)self::STARTED_VERSION;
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
        $versions = $this->getRecorded();
        return $versions === null ? null : array_values(array_filter(
            $versions,
            static fn(string $version): bool => str_starts_with($version, self::CORE_NAMESPACE . '\\')
        ));
    }

    /**
     * Get everything that is recorded in migrations table
     *
     * @return ?list<string> Null if there is no such table
     */
    private function getRecorded(): ?array
    {
        if (!$this->zdb->tableExists(Migrator::TABLE)) {
            return null;
        }
        return array_map(
            strval(...),
            $this->zdb->dbal->fetchFirstColumn('SELECT version FROM ' . PREFIX_DB . Migrator::TABLE)
        );
    }
}
