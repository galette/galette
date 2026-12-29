<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Schema;

use Analog\Analog;
use Galette\Core\Db;
use Galette\Core\Db\Migrations\Report;
use Galette\Core\Logs;
use Throwable;

/**
 * Create the tables of a new instance, along with the rows Galette cannot work without
 *
 * Tables of a former instance that has the same prefix are replaced.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @phpstan-import-type ReportEntry from Report
 */
class SchemaInstaller
{
    private readonly CoreSchema $schema;
    private readonly Report $report;

    /**
     * Constructor
     *
     * @param Db     $zdb    Database instance
     * @param string $prefix Tables prefix
     */
    public function __construct(private readonly Db $zdb, private readonly string $prefix)
    {
        $this->schema = new CoreSchema($prefix, $zdb->dbal->getDatabasePlatform());
        $this->report = new Report();
    }

    /**
     * Create the database
     */
    public function run(): bool
    {
        if ($this->zdb->isPostgres()) {
            return $this->runInTransaction();
        }

        //MySQL commits on each change of structure, a transaction would be of no use
        try {
            return $this->create();
        } finally {
            $this->checkForeignKeys(check: true);
        }
    }

    /**
     * Get the report of what has been done
     *
     * @return list<ReportEntry>
     */
    public function getReport(): array
    {
        return $this->report->getEntries();
    }

    /**
     * Create the database, or leave it as it was
     */
    private function runInTransaction(): bool
    {
        $level = $this->zdb->dbal->getTransactionNestingLevel();
        $this->zdb->beginTransaction();
        try {
            $done = $this->create();
            if ($done) {
                $this->zdb->commit();
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to create database', Analog::ERROR);
            $this->report->error(_T('Tables Creation'), $e->getMessage());
            $done = false;
        }
        //nothing to roll back when committing is what failed
        if (!$done && $this->zdb->dbal->getTransactionNestingLevel() > $level) {
            try {
                $this->zdb->rollback();
            } catch (Throwable $e) {
                //connection may be lost: the server rolls back on its own
                Logs::exception($e, 'Unable to roll back database creation', Analog::ERROR);
            }
        }
        return $done;
    }

    /**
     * Replace tables, then add the first rows
     *
     * The version comes last: without it, an interrupted installation is not taken for a database to update.
     */
    private function create(): bool
    {
        //tables of a former instance, or of its plugins, reference each other
        $this->checkForeignKeys(check: false);
        if (!$this->execute(_T('Removal of former tables'), $this->schema->getDropQueries())) {
            return false;
        }
        foreach ($this->schema->getTablesQueries() as $table => $queries) {
            //TRANS: %1$s is a table name
            if (!$this->execute(sprintf(_T('Table %1$s'), $table), $queries)) {
                return false;
            }
        }
        //MariaDB does not store the same rules without these checks
        $this->checkForeignKeys(check: true);
        return $this->execute(_T('Links between tables'), $this->schema->getForeignKeysQueries())
            && $this->execute(_T('Default data'), $this->getRowsQueries());
    }

    /**
     * Run queries, up to the first failure, and report them as a whole
     *
     * @param string       $message What the queries do
     * @param list<string> $queries Queries
     */
    private function execute(string $message, array $queries): bool
    {
        try {
            foreach ($queries as $query) {
                $this->zdb->dbal->executeStatement($query);
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to create database', Analog::ERROR);
            $this->report->error($message, $e->getMessage());
            return false;
        }
        $this->report->success($message);
        return true;
    }

    /**
     * Get the queries that add the first rows; others come from Galette\Defaults
     *
     * @return list<string>
     */
    private function getRowsQueries(): array
    {
        return [
            //Galette mobile application; a public one, it has no secret
            'INSERT INTO ' . $this->prefix . 'oauth_clients (name, client_id, redirect_uris, scopes, creation_date)'
            . " VALUES ('Galette Mobile', 'galette-mobile', 'eu.galette:/oauth', 'read', CURRENT_TIMESTAMP)",
            'INSERT INTO ' . $this->prefix . 'database (version) VALUES (' . GALETTE_DB_VERSION . ')'
        ];
    }

    /**
     * Enable or disable checks of foreign keys on MySQL; PostgreSQL drops them along with tables
     *
     * @param bool $check Whether to check them
     */
    private function checkForeignKeys(bool $check): void
    {
        if ($this->zdb->isPostgres()) {
            return;
        }
        try {
            $this->zdb->dbal->executeStatement('SET FOREIGN_KEY_CHECKS=' . (int)$check);
        } catch (Throwable $e) {
            //connection may be lost: next query fails too, and is the one reported
            Logs::exception($e, 'Unable to change checks of foreign keys', Analog::ERROR);
        }
    }
}
