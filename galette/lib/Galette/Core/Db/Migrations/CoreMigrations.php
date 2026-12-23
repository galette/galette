<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Migrations;

use Galette\Core\Db;

use function Safe\glob;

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
     * Record what the update script used before migrations already did
     *
     * @param string $version Database version
     */
    public function adoptScripted(string $version): void
    {
        if ((float)$version >= 2.0 && $this->getDone() === null) {
            $this->getMigrator()->markAsDone(self::LAST_SCRIPTED);
        }
    }

    /**
     * Get migrations of this version
     *
     * @return list<string>
     */
    private function getAvailable(): array
    {
        return array_map(
            static fn(string $file): string => self::CORE_NAMESPACE . '\\' . basename($file, '.php'),
            glob(self::PATH . '/Version*.php')
        );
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
