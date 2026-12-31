<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Analog\Analog;
use Galette\Core\Db;
use Galette\Core\Db\Migrations\CoreMigrations;
use Galette\Core\Db\Migrations\Migrator;
use Galette\Core\I18n;
use Galette\Core\Install;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\Core\UpdateWizard;
use Galette\Migrations\Version202612281030;
use Galette\Tests\BaseGaletteTestCase;

/**
 * Update from the web installer tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @phpstan-import-type State from UpdateWizard
 */
class UpdateWizardTest extends BaseGaletteTestCase
{
    //changing tables implicitly commits transactions on MySQL
    protected bool $db_transactions = false;

    private Install $install;
    private string $enable_file;
    /** @var State */
    private array $state = [];
    /** @var list<array{state: State, step: string}> */
    private array $persisted = [];

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->state = [];
        $this->persisted = [];
        $this->install = new class extends Install {
            /**
             * What the installer really does requires its own context
             *
             * @param I18n  $i18n  I18n
             * @param Db    $zdb   Database instance
             * @param Login $login Logged in instance
             */
            public function initObjects(I18n $i18n, Db $zdb, Login $login): bool
            {
                $this->proceedReport('Initialization', res: true);
                return true;
            }
        };
        $this->install->setMode(Install::UPDATE);
        $this->install->atCheckStep();
        $this->enable_file = $this->install->getEnableInstallFilePath();
        \Safe\file_put_contents($this->enable_file, 'a code that is long enough');
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        if (file_exists($this->enable_file)) {
            \Safe\unlink($this->enable_file);
        }
        (new CoreMigrations($this->zdb))->getMigrator()->markAsDone();
        (new Install())->updateDbVersion($this->zdb, GALETTE_DB_VERSION);
        parent::tearDown();
    }

    /**
     * Run a request, with the state kept from the previous one
     *
     * @param array<string, mixed> $post Posted data
     * @param bool                 $done Whether something is expected to be done
     */
    private function request(array $post = [], bool $done = false): UpdateWizard
    {
        $wizard = new UpdateWizard(
            install: $this->install,
            container: $this->container,
            state: $this->state,
            persist: function (array $state): void {
                $this->persisted[] = [
                    'state' => $state,
                    'step' => $this->install->isCheckStep() ? 'check' : 'upgrade'
                ];
            }
        );
        $errors = [];
        $this->assertSame($done, $wizard->handle($post, $errors));
        $this->assertSame([], $errors);
        $this->state = $wizard->getState();
        return $wizard;
    }

    /**
     * Forget a migration, that can be run again
     */
    private function forgetMigration(): void
    {
        $this->zdb->dbal->delete(PREFIX_DB . Migrator::TABLE, ['version' => Version202612281030::class]);
    }

    /**
     * Nothing can be started when everything is up to date
     */
    public function testUpToDate(): void
    {
        $posts = [
            [],
            ['update_ok' => '1'],
            ['update_retry' => '1'],
            ['update_plugins' => '1'],
            ['send_telemetry' => '1'],
            ['refuse_telemetry' => '1'],
        ];
        foreach ($posts as $post) {
            $wizard = $this->request($post);
            $this->assertFalse($wizard->hasUpdates());
            $this->assertFalse($wizard->isReady());
            $this->assertNull($wizard->getConnectionError());
            $this->assertTrue($this->install->isCheckStep());
        }
        $this->assertSame([], $this->persisted);
        $this->assertFileExists($this->enable_file);
    }

    /**
     * Update Galette, then plugins, then show the result
     */
    public function testUpdate(): void
    {
        $this->forgetMigration();
        $this->assertTrue($this->request()->isReady());
        $this->assertCount(1, (new CoreMigrations($this->zdb))->getMissing());

        $this->request(['update_ok' => '1'], done: true);
        $this->assertTrue($this->install->isDbUpgradeStep());
        $this->assertTrue($this->state['core']['success'] ?? false);
        $this->assertSame([], (new CoreMigrations($this->zdb))->getMissing());
        $this->assertFileExists($this->enable_file);
        //if PHP had been stopped, the page would have been the first one
        $this->assertSame([['state' => ['core_started' => true], 'step' => 'check']], $this->persisted);

        //loading the page again does nothing
        $this->request();
        $this->assertTrue($this->install->isDbUpgradeStep());

        $wizard = $this->request(['update_plugins' => '1'], done: true);
        $this->assertTrue($this->install->isEndStep());
        $this->assertFalse($wizard->hasFailedPlugins());
        $this->assertFalse($this->state['enable_file_left'] ?? true);
        $this->assertFileDoesNotExist($this->enable_file);
        $this->assertTrue($this->persisted[1]['state']['plugins_started'] ?? false);

        $this->request();
        $this->assertTrue($this->install->isEndStep());
        $this->expectLogEntry(Analog::WARNING, 'Database has to be updated');
    }

    /**
     * An update that has been interrupted while data were initialized is not over
     */
    public function testInterruptedCore(): void
    {
        $this->state = ['core_started' => true];
        $wizard = $this->request();
        $this->assertTrue($wizard->isInterrupted());
        $this->assertTrue($wizard->isReady());

        $wizard = $this->request(['update_ok' => '1'], done: true);
        $this->assertFalse($wizard->isInterrupted());
        $this->assertContains('Initialization', array_column($this->state['core']['report'] ?? [], 'message'));
    }

    /**
     * Plugins that stopped PHP are not run again on their own
     */
    public function testInterruptedPlugins(): void
    {
        $this->install->atDbUpgradeStep();
        $this->state = ['core' => ['success' => true, 'report' => []], 'plugins_started' => true];
        $wizard = $this->request(done: true);
        $this->assertTrue($this->install->isEndStep());
        $this->assertTrue($wizard->hasFailedPlugins());
        $this->assertFileDoesNotExist($this->enable_file);

        $wizard = $this->request(['update_plugins' => '1'], done: true);
        $this->assertFalse($wizard->hasFailedPlugins());
    }

    /**
     * Telemetry can be refused once the update is over
     */
    public function testRefuseTelemetry(): void
    {
        $this->install->atEndStep();
        $this->assertTrue($this->request()->isTelemetryPending());
        $this->assertTrue((new Preferences($this->zdb))->pref_telemetry_enabled);

        try {
            $wizard = $this->request(['refuse_telemetry' => '1'], done: true);
            $this->assertTrue($this->state['telemetry_refused'] ?? false);
            $this->assertFalse((new Preferences($this->zdb))->pref_telemetry_enabled);
            $this->assertFalse($wizard->isTelemetryPending());

            //nothing is sent from the installer
            $this->request(['send_telemetry' => '1']);
            $this->assertFalse((new Preferences($this->zdb))->pref_telemetry_enabled);

            //nothing changes for an instance that sends telemetry already: it is told nothing
            $preferences = new Preferences($this->zdb);
            $preferences->updateTelemetryEnabled(enabled: true);
            $preferences->updateTelemetryDate();
            $this->assertFalse($this->request()->isTelemetryPending());
        } finally {
            $preferences = new Preferences($this->zdb);
            $preferences->updateTelemetryEnabled(enabled: true);
            $preferences->updateTelemetryReminder(reminder: null);
            $update = $this->zdb->update(Preferences::TABLE);
            $update->set(['val_pref' => ''])->where(['nom_pref' => 'pref_telemetry_date']);
            $this->zdb->execute($update);
        }
    }

    /**
     * A database from a newer version is refused
     */
    public function testRefused(): void
    {
        (new Install())->updateDbVersion($this->zdb, '9.000');
        $wizard = $this->request(['update_ok' => '1']);
        $this->assertFalse($wizard->isReady());
        $this->assertNotNull($wizard->getPlan()['refusal'] ?? null);
        $this->expectLogEntry(Analog::WARNING, 'Database version 9.000 does not match');
    }
}
