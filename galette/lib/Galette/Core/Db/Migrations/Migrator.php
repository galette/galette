<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Migrations;

use Analog\Analog;
use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ExistingConfiguration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Metadata\AvailableMigration;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Direction;
use Doctrine\Migrations\Version\ExecutionResult;
use Doctrine\Migrations\Version\MigrationFactory as DoctrineFactory;
use Galette\Core\Db;
use Galette\Core\Logs;
use Psr\Log\NullLogger;
use Safe\DateTimeImmutable;
use Throwable;

/**
 * Run the migrations of Galette, or of a plugin
 *
 * All of them are recorded in the same table.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @phpstan-import-type ReportEntry from Report
 */
class Migrator
{
    /** Table of migrations that have been run, without prefix */
    public const string TABLE = 'migrations';

    private readonly DependencyFactory $factory;
    private readonly Report $report;

    /**
     * Constructor
     *
     * @param Db     $zdb       Database instance
     * @param string $namespace Migrations namespace
     * @param string $path      Migrations directory
     */
    public function __construct(Db $zdb, string $namespace, string $path)
    {
        $storage = new TableMetadataStorageConfiguration();
        $storage->setTableName(PREFIX_DB . self::TABLE);

        $configuration = new Configuration();
        $configuration->addMigrationsDirectory($namespace, $path);
        $configuration->setMetadataStorageConfiguration($storage);

        //failures are logged from here, with their context
        $logger = new NullLogger();
        $this->report = new Report();
        $this->factory = DependencyFactory::fromConnection(
            new ExistingConfiguration($configuration),
            new ExistingConnection($zdb->dbal),
            $logger
        );
        $this->factory->setService(DoctrineFactory::class, new MigrationFactory($zdb, $this->report, $logger));
    }

    /**
     * Get migrations to run
     *
     * @return array<string, string> Descriptions, by version
     */
    public function getPending(): array
    {
        $pending = [];
        foreach ($this->getNewMigrations() as $migration) {
            $pending[(string)$migration->getVersion()] = $migration->getMigration()->getDescription();
        }
        return $pending;
    }

    /**
     * Run pending migrations, up to the first failure
     *
     * Each one is recorded once done: running again starts from the one that failed.
     */
    public function run(): bool
    {
        $this->factory->getMetadataStorage()->ensureInitialized();

        foreach ($this->getNewMigrations() as $migration) {
            $description = $migration->getMigration()->getDescription();
            try {
                $this->factory->getMigrator()->migrate(
                    $this->factory->getMigrationPlanCalculator()->getPlanForVersions(
                        [$migration->getVersion()],
                        Direction::UP
                    ),
                    new MigratorConfiguration()
                );
            } catch (Throwable $e) {
                Logs::exception($e, 'Unable to run migration ' . $migration->getVersion(), Analog::ERROR);
                $this->report->error($description, $e->getMessage());
                return false;
            }
            $this->report->success($description);
        }
        return true;
    }

    /**
     * Record pending migrations as done, without running them: the database is already up to date
     */
    public function markAsDone(): void
    {
        $storage = $this->factory->getMetadataStorage();
        $storage->ensureInitialized();
        foreach ($this->getNewMigrations() as $migration) {
            $storage->complete(new ExecutionResult(
                $migration->getVersion(),
                Direction::UP,
                new DateTimeImmutable()
            ));
        }
    }

    /**
     * Get the report of what has been run
     *
     * @return list<ReportEntry>
     */
    public function getReport(): array
    {
        return $this->report->getEntries();
    }

    /**
     * Get migrations that have not been run
     *
     * @return AvailableMigration[]
     */
    private function getNewMigrations(): array
    {
        return $this->factory->getMigrationStatusCalculator()->getNewMigrations()->getItems();
    }
}
