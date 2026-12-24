<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\IO;

use Galette\Access\AccessControl;
use Galette\Access\Roles;
use Galette\Core\GalettePlugin;
use Galette\Core\History;
use Galette\Core\Plugins;
use Galette\Core\Plugins\ExportableTable;
use Galette\Core\Plugins\ExportableTablesProviderInterface;
use Galette\Entity\Adherent;
use Galette\Entity\FieldsConfig;
use Galette\IO\TablesCsv;
use Galette\Tests\GaletteTestCase;

/**
 * Tables CSV exports tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class TablesCsvTest extends GaletteTestCase
{
    protected int $seed = 20261224174210;

    /**
     * Get tables export, with a plugin declaring some tables
     *
     * @param ExportableTable ...$tables Declared tables
     */
    private function getTablesCsv(ExportableTable ...$tables): TablesCsv
    {
        $plugin = new class ($tables) extends GalettePlugin implements ExportableTablesProviderInterface {
            /**
             * Constructor
             *
             * @param array<ExportableTable> $tables Declared tables
             */
            public function __construct(private readonly array $tables)
            {
            }

            /**
             * Get the tables of the plugin that can be exported
             *
             * @return array<ExportableTable>
             */
            public function getExportableTables(): array
            {
                return $this->tables;
            }

            /**
             * Is the plugin fully installed (including database, extra configuration, etc.)?
             */
            public function isInstalled(): bool
            {
                return true;
            }
        };
        $plugins = $this->createStub(Plugins::class);
        $plugins->method('getProviders')->willReturn([$plugin]);

        return new TablesCsv(
            zdb: $this->zdb,
            login: $this->login,
            fields_config: $this->container->get(FieldsConfig::class),
            accessControl: $this->container->get(AccessControl::class),
            plugins: $plugins
        );
    }

    /**
     * Test tables plugins declare can be exported, with the required permission
     */
    public function testPluginsTables(): void
    {
        //any table that core does not export will do
        $name = PREFIX_DB . History::TABLE;
        $tables_csv = $this->getTablesCsv(
            new ExportableTable(name: History::TABLE, permission: 'history:manage', excluded_columns: ['ip_log'])
        );

        $this->logSuperAdmin();
        $this->assertNotContains($name, $this->getTablesCsv()->getTables());
        $this->assertContains($name, $tables_csv->getTables());
        $columns = $tables_csv->getSelect($name)->getRawState(\Laminas\Db\Sql\Select::COLUMNS);
        $this->assertContains('id_log', $columns);
        $this->assertNotContains('ip_log', $columns);
        $this->login->logOut();

        $member_one = $this->getMemberOne();
        $staff_member = $this->getStaffMember($member_one);
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->revokeFromRole(Roles::STAFF, 'history:manage');
        $this->assertNotContains($name, $tables_csv->getTables());
        $this->grantToRole(Roles::STAFF, 'history:manage');
        $this->assertContains($name, $tables_csv->getTables());
        $this->login->logOut();
        $this->resetStaffStatus($staff_member, $member_one);
    }

    /**
     * Test plugins cannot change the rules of core tables
     */
    public function testPluginsCannotDeclareCoreTables(): void
    {
        $tables_csv = $this->getTablesCsv(
            new ExportableTable(name: Adherent::TABLE, permission: 'history:manage', excluded_columns: ['id_adh'])
        );

        $this->logSuperAdmin();
        $this->assertSame($this->getTablesCsv()->getTables(), $tables_csv->getTables());
        $columns = $tables_csv->getSelect(PREFIX_DB . Adherent::TABLE)
            ->getRawState(\Laminas\Db\Sql\Select::COLUMNS);
        $this->assertContains('id_adh', $columns);
        $this->assertNotContains('mdp_adh', $columns);
        $this->login->logOut();
    }
}
