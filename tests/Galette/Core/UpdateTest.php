<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Analog\Analog;
use Galette\Core\Db\Migrations\CoreMigrations;
use Galette\Core\Db\Migrations\Migrator;
use Galette\Core\I18n;
use Galette\Core\Install;
use Galette\Core\Login;
use Galette\Core\Plugins;
use Galette\Core\Update;
use Galette\Migrations\Version202612281030;
use Galette\Tests\BaseGaletteTestCase;
use GaletteDbUpgradePlugin\PluginGalettePlugdbupgrade;

/**
 * Update of Galette and its plugins tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UpdateTest extends BaseGaletteTestCase
{
    //changing tables implicitly commits transactions on MySQL
    protected bool $db_transactions = false;

    private const string PLUGINS_PATH = GALETTE_TESTS_PATH . '/plugins-installdb/';
    private const string CRASHING_PATH = GALETTE_TESTS_PATH . '/plugins-installdb-crashing/';
    private const string PLUGIN_INSTALL_ID = 'plugin-db-install';
    private const string PLUGIN_UPGRADE_ID = 'plugin-db-upgrade';

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        (new CoreMigrations($this->zdb))->markAsNew();
        (new Install())->updateDbVersion($this->zdb, GALETTE_DB_VERSION);
        foreach (['plugin_db_install_test', 'plugin_db_upgrade_test', 'plugin_db_upgrade_detail_test'] as $table) {
            $this->zdb->dbal->executeStatement('DROP TABLE IF EXISTS ' . PREFIX_DB . $table);
        }
        $this->zdb->dbal->executeStatement(
            'DELETE FROM ' . PREFIX_DB . Plugins::TABLE . " WHERE plugin_id LIKE 'plugin-db-%'"
        );
        $disabled = (new Plugins())->getDisabledPath(self::PLUGIN_UPGRADE_ID);
        if (file_exists($disabled)) {
            \Safe\unlink($disabled);
        }
        PluginGalettePlugdbupgrade::$upgrade_fails = false;
        parent::tearDown();
    }

    /**
     * Get an update of current database
     *
     * @param Install $install Installer
     */
    private function getUpdate(Install $install = new Install()): Update
    {
        $errors = [];
        $this->assertTrue($install->loadExistingConfigForUpdate($errors), implode("\n", $errors));
        return new Update($install, $this->zdb);
    }

    /**
     * Store a version for a plugin
     *
     * @param string $id      Plugin ID
     * @param string $version Database version
     */
    private function seedVersion(string $id, string $version): void
    {
        $this->zdb->dbal->insert(PREFIX_DB . Plugins::TABLE, [Plugins::PK => $id, 'version' => $version]);
    }

    /**
     * Get the database version stored for a plugin
     *
     * @param string $id Plugin ID
     */
    private function getStoredVersion(string $id): float
    {
        return (float)$this->zdb->dbal->fetchOne(
            'SELECT version FROM ' . PREFIX_DB . Plugins::TABLE . ' WHERE plugin_id = ?',
            [$id]
        );
    }

    /**
     * Put the database back to a version without migrations
     *
     * @param string $version Database version
     */
    private function setFormerVersion(string $version): void
    {
        $this->zdb->dbal->executeStatement('DROP TABLE ' . PREFIX_DB . Migrator::TABLE);
        (new Install())->updateDbVersion($this->zdb, $version);
    }

    /**
     * Nothing to do
     */
    public function testPlanUpToDate(): void
    {
        $update = $this->getUpdate();
        $plan = $update->getPlan(self::PLUGINS_PATH);
        $this->assertTrue($plan['up_to_date']);
        $this->assertNull($plan['refusal']);
        $this->assertSame(ltrim(GALETTE_VERSION, 'v'), $plan['to']);
        $this->assertSame([], $plan['plugins']);
        $this->assertSame([], $plan['incompatible']);
        $this->assertSame([], $plan['integrated']);
        $this->assertSame([], $update->getOperations());
    }

    /**
     * An old database, along with an outdated plugin: nothing is changed
     */
    public function testPlanOutdated(): void
    {
        $this->setFormerVersion('1.200');
        $this->seedVersion(self::PLUGIN_UPGRADE_ID, '0.1');
        $tables = $this->zdb->getTables();

        $update = $this->getUpdate();
        $plan = $update->getPlan(self::PLUGINS_PATH);
        $this->assertSame('1.2.x', $plan['from']);
        $this->assertFalse($plan['up_to_date']);
        $this->assertNull($plan['refusal']);
        $this->assertSame(
            [self::PLUGIN_UPGRADE_ID => ['name' => 'Galette Db Upgrade Plugin', 'from' => '0.1', 'to' => '0.3']],
            $plan['plugins']
        );

        $operations = $update->getOperations();
        $this->assertSame(['Script 1.201', 'Script 1.21', 'Script 1.30'], array_slice($operations, 0, 3));
        $this->assertCount(3 + 9, $operations);

        $this->assertSame('1.200', $this->zdb->getDbVersion());
        $this->assertSame($tables, $this->zdb->getTables());
        $this->expectLogEntry(Analog::WARNING, 'Database version 1.200 does not match');
    }

    /**
     * The exact release is known from cache directories
     */
    public function testPlanInstalledRelease(): void
    {
        $this->setFormerVersion('1.200');
        $directories = [];
        try {
            foreach (['v1.2.2', 'v1.2.10', 'v1.2.9', 'v1.2.11-dev', 'v1.20.1', 'v1.3.7'] as $name) {
                $directories[] = $directory = GALETTE_DATA_PATH . 'cache/' . $name;
                \Safe\mkdir($directory);
            }
            $this->assertSame('1.2.10', $this->getUpdate()->getPlan(self::PLUGINS_PATH)['from']);
        } finally {
            array_map(\Safe\rmdir(...), array_filter($directories, is_dir(...)));
        }
        $this->assertSame('1.2.x', $this->getUpdate()->getPlan(self::PLUGINS_PATH)['from']);
        $this->expectLogEntry(Analog::WARNING, 'Database version 1.200 does not match');
    }

    /**
     * Databases older than 0.70 do not store their version
     */
    public function testPlanUnknownVersion(): void
    {
        $this->setFormerVersion('0.630');
        $update = $this->getUpdate(new Install());
        $plan = $update->getPlan(self::PLUGINS_PATH);
        $this->assertNull($plan['from']);
        $this->assertFalse($plan['up_to_date']);
        $this->assertStringContainsString('No version of Galette has been found', (string)$plan['refusal']);

        $this->expectException(\LogicException::class);
        $update->runCore($this->container->get(I18n::class));
    }

    /**
     * A more recent database is left as it is
     */
    public function testPlanRefused(): void
    {
        (new Install())->updateDbVersion($this->zdb, '9.000');
        $plan = $this->getUpdate()->getPlan(self::PLUGINS_PATH);
        $this->assertStringContainsString('comes from a newer version of Galette', (string)$plan['refusal']);
        $this->assertFalse($plan['up_to_date']);
        $this->expectLogEntry(Analog::WARNING, 'Database version 9.000 does not match');
    }

    /**
     * Plugins that will not work are told apart, unless they have been disabled
     */
    public function testPlanPluginsState(): void
    {
        $plan = $this->getUpdate()->getPlan(GALETTE_TESTS_PATH . '/plugins/');
        $this->assertSame(['plugin-integrated'], array_keys($plan['integrated']));
        $this->assertArrayHasKey('plugin-oldversion', $plan['incompatible']);
        $this->assertArrayHasKey('plugin-unversionned', $plan['incompatible']);
        $this->assertArrayNotHasKey('plugin-disabled', $plan['incompatible']);
        $this->assertArrayNotHasKey('plugin-test1', $plan['incompatible']);
        global $galette_log_var;
        $galette_log_var = null;

        $this->seedVersion(self::PLUGIN_UPGRADE_ID, '0.1');
        $disabled = (new Plugins())->getDisabledPath(self::PLUGIN_UPGRADE_ID);
        \Safe\file_put_contents($disabled, '');
        $plan = $this->getUpdate()->getPlan(self::PLUGINS_PATH);
        $this->assertSame([], $plan['plugins']);
        $this->assertSame([], $plan['incompatible']);

        //a plugin that crashes once loaded does not prevent anything from being read
        \Safe\unlink($disabled);
        $this->seedVersion('plugin-db-crashing', '0.05');
        $plan = $this->getUpdate()->getPlan(self::CRASHING_PATH);
        $this->assertSame(['plugin-db-crashing'], array_keys($plan['plugins']));
        $this->expectLogEntry(Analog::WARNING, 'database needs to be updated.');
    }

    /**
     * An update that failed is tried again from there
     */
    public function testCoreFailureThenRetry(): void
    {
        $this->zdb->dbal->delete(PREFIX_DB . Migrator::TABLE, ['version' => Version202612281030::class]);
        $install = new class extends Install {
            public bool $fails = true;

            /**
             * Fail once; what the installer really does requires its own context
             *
             * @param I18n             $i18n  I18n
             * @param \Galette\Core\Db $zdb   Database instance
             * @param Login            $login Logged in instance
             */
            public function initObjects(I18n $i18n, \Galette\Core\Db $zdb, Login $login): bool
            {
                if ($this->fails) {
                    throw new \RuntimeException('Not this time');
                }
                $this->proceedReport('Initialized', res: true);
                return true;
            }
        };
        $update = $this->getUpdate($install);
        $this->assertCount(1, $update->getOperations());

        $i18n = $this->container->get(I18n::class);
        $result = $update->runCore($i18n);
        $this->assertFalse($result['success']);
        $failed = array_values(array_filter($result['report'], static fn(array $entry): bool => !$entry['res']));
        $this->assertCount(1, $failed);
        $this->assertSame('Not this time', $failed[0]['debug'] ?? null);
        $this->expectLogEntry(Analog::ERROR, 'Unable to initialize Galette data');
        $this->assertSame(['Data initialization, that has not been completed'], $update->getOperations());
        //whoever asks
        $this->assertFalse($this->getUpdate()->getPlan(self::PLUGINS_PATH)['up_to_date']);
        $this->expectLogEntry(Analog::WARNING, 'data have not been initialized');

        $install->fails = false;
        $result = $update->runCore($i18n);
        $this->assertTrue($result['success']);
        $this->assertTrue($this->zdb->isUpToDate());
        $this->assertSame([true], array_values(array_unique(array_column($result['report'], 'res'))));
        $this->assertContains('Initialized', array_column($result['report'], 'message'));
    }

    /**
     * A script that cannot even be run is reported
     */
    public function testScriptsError(): void
    {
        $install = new class extends Install {
            /**
             * Never run
             *
             * @param \Galette\Core\Db $zdb   Database instance
             * @param ?string          $spath Path to scripts
             */
            public function executeScripts(\Galette\Core\Db $zdb, ?string $spath = null): bool
            {
                throw new \RuntimeException('Unable to read SQL script');
            }
        };
        $result = $this->getUpdate($install)->runCore($this->container->get(I18n::class));
        $this->assertFalse($result['success']);
        $this->assertSame(['Unable to read SQL script'], array_column($result['report'], 'debug'));
        $this->expectLogEntry(Analog::ERROR, 'Unable to update database');
    }

    /**
     * A failing plugin does not prevent others to be updated, and can be tried again
     */
    public function testPlugins(): void
    {
        $this->seedVersion(self::PLUGIN_UPGRADE_ID, '0.1');
        $this->seedVersion(self::PLUGIN_INSTALL_ID, '0.05');
        PluginGalettePlugdbupgrade::$upgrade_fails = true;

        //tables of this one exist, it is seen as installed
        $this->zdb->dbal->executeStatement('CREATE TABLE ' . PREFIX_DB . 'plugin_db_install_test (label VARCHAR(50))');

        $update = $this->getUpdate();
        $result = $update->runPlugins($this->container, self::PLUGINS_PATH);
        $this->assertNull($result['error']);
        $this->assertEqualsCanonicalizing(
            [self::PLUGIN_INSTALL_ID, self::PLUGIN_UPGRADE_ID],
            array_keys($result['plugins'])
        );
        $this->assertTrue($result['plugins'][self::PLUGIN_INSTALL_ID]['success']);
        $this->assertSame(0.1, $this->getStoredVersion(self::PLUGIN_INSTALL_ID));
        $failed = $result['plugins'][self::PLUGIN_UPGRADE_ID];
        $this->assertFalse($failed['success']);
        $this->assertSame('Galette Db Upgrade Plugin', $failed['name']);
        $this->assertSame('0.1', $failed['from']);
        $this->assertSame('0.3', $failed['to']);
        $this->assertSame(0.1, $this->getStoredVersion(self::PLUGIN_UPGRADE_ID));
        $this->expectLogEntry(Analog::ERROR, 'Unable to run 0.3 update script');

        //only the one that failed
        PluginGalettePlugdbupgrade::$upgrade_fails = false;
        foreach (['plugin_db_upgrade_test', 'plugin_db_upgrade_detail_test'] as $table) {
            $this->zdb->dbal->executeStatement('DROP TABLE IF EXISTS ' . PREFIX_DB . $table);
        }
        $result = $update->runPlugins($this->container, self::PLUGINS_PATH);
        $this->assertSame([self::PLUGIN_UPGRADE_ID], array_keys($result['plugins']));
        $this->assertTrue($result['plugins'][self::PLUGIN_UPGRADE_ID]['success']);
        $this->assertSame(0.3, $this->getStoredVersion(self::PLUGIN_UPGRADE_ID));
        $this->expectLogEntry(Analog::WARNING, 'database needs to be updated.');
    }

    /**
     * Plugins that cannot be loaded are reported
     */
    public function testCrashingPlugin(): void
    {
        $result = $this->getUpdate()->runPlugins($this->container, self::CRASHING_PATH);
        $this->assertSame(['error' => 'Crashing plugin', 'plugins' => []], $result);
        $this->expectLogEntry(Analog::ERROR, 'Unable to load plugins');
    }
}
