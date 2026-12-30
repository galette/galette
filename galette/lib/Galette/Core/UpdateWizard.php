<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;
use Closure;
use Galette\Util\Telemetry;
use Psr\Container\ContainerInterface;
use Throwable;

use function Safe\preg_match;

/**
 * Update from the web installer: what to do on each request, and what to show then
 *
 * Steps of the installer are:
 * - checks: what is to be updated, before anything is changed;
 * - version selection: only if the installed version is not known;
 * - database upgrade: Galette itself has been updated, or not; plugins are updated by another
 *   request, that starts with the code and the database of the new version;
 * - end: the result.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @phpstan-import-type Plan from Update
 * @phpstan-import-type CoreResult from Update
 * @phpstan-import-type PluginsResult from Update
 * @phpstan-type State array{
 *     credentials?: bool,
 *     core_started?: bool,
 *     core?: CoreResult,
 *     plugins?: PluginsResult,
 *     plugins_started?: bool,
 *     plugins_interrupted?: bool,
 *     telemetry?: bool,
 *     enable_file_left?: bool
 * }
 */
class UpdateWizard
{
    /** What the server lacks, if so */
    private ?Requirements $requirements = null;
    private ?string $connection_error = null;
    /** @var list<array{message: string, res: bool, debug?: string}> */
    private array $permissions = [];
    /** @var ?Plan */
    private ?array $plan = null;
    private ?Db $zdb = null;

    /**
     * Constructor
     *
     * @param Install              $install   Installer
     * @param ContainerInterface   $container Container
     * @param State                $state     State kept from previous requests
     * @param Closure(State): void $persist   Keep state right now, whatever happens next
     */
    public function __construct(
        private readonly Install $install,
        private readonly ContainerInterface $container,
        private array $state,
        private readonly Closure $persist
    ) {
    }

    /**
     * Do what is asked for, or prepare what is to be shown
     *
     * @param array<string, mixed> $post   Posted data
     * @param array<int, string>   $errors Errors array
     *
     * @return bool Whether something has been done: the page can then be loaded again, without posted data
     */
    public function handle(array $post, array &$errors): bool
    {
        if ($this->install->isCheckStep()) {
            return $this->prepare($errors) && isset($post['update_ok']) && $this->start();
        }
        if ($this->install->isVersionSelectionStep()) {
            return isset($post['previous_version']) && $this->selectVersion($post['previous_version']);
        }
        if ($this->install->isDbUpgradeStep()) {
            return $this->continueUpdate($post);
        }
        if ($this->install->isEndStep()) {
            if (isset($post['update_plugins'])) {
                return $this->updatePlugins();
            }
            if (isset($post['update_telemetry'])) {
                return $this->sendTelemetry();
            }
        }
        return false;
    }

    /**
     * Database information has been entered: use it, as the configuration file cannot be
     */
    public function useCredentials(): void
    {
        $this->state = ['credentials' => true];
    }

    /**
     * Get state to keep for next requests
     *
     * @return State
     */
    public function getState(): array
    {
        return $this->state;
    }

    /**
     * Get checks of the server, if some have failed
     */
    public function getFailedRequirements(): ?Requirements
    {
        return $this->requirements;
    }

    /**
     * Get why the database cannot be reached, if so
     */
    public function getConnectionError(): ?string
    {
        return $this->connection_error;
    }

    /**
     * Get checks of the rights on the database, if some are missing
     *
     * @return list<array{message: string, res: bool, debug?: string}>
     */
    public function getFailedPermissions(): array
    {
        return $this->permissions;
    }

    /**
     * Get what is to be updated, if database can be read
     *
     * @return ?Plan
     */
    public function getPlan(): ?array
    {
        return $this->plan;
    }

    /**
     * Can the update be started?
     */
    public function isReady(): bool
    {
        return $this->plan !== null
            && $this->plan['refusal'] === null
            && $this->requirements === null
            && $this->permissions === []
            && $this->hasUpdates();
    }

    /**
     * Has the update been interrupted before its end?
     */
    public function isInterrupted(): bool
    {
        return $this->state['core_started'] ?? false;
    }

    /**
     * Is there something to update?
     */
    public function hasUpdates(): bool
    {
        return $this->plan !== null && (!$this->plan['up_to_date'] || $this->plan['plugins'] !== []);
    }

    /**
     * Are there plugins that can be tried again?
     */
    public function hasFailedPlugins(): bool
    {
        $result = $this->state['plugins'] ?? null;
        return $result !== null
            && ($result['error'] !== null || in_array(needle: false, haystack: array_column($result['plugins'], 'success'), strict: true));
    }

    /**
     * Check everything the update relies on
     *
     * @param array<int, string> $errors Errors array
     *
     * @return bool Whether the update can be started
     */
    private function prepare(array &$errors): bool
    {
        $credentials = $this->state['credentials'] ?? false;
        $config_errors = [];
        if ($this->install->loadExistingConfigForUpdate($config_errors)) {
            $credentials = false;
        } elseif (!$credentials) {
            $errors = array_merge($errors, $config_errors);
            $this->install->atDbStep();
            return false;
        }
        //anything left by a former update is forgotten, unless it has been interrupted
        $interrupted = $this->isInterrupted();
        $this->state = [];
        if ($credentials) {
            $this->state['credentials'] = true;
        }
        if ($interrupted) {
            $this->state['core_started'] = true;
        }
        $this->install->setInstalledVersion(version: null);

        $requirements = new Requirements();
        if (!$requirements->areMet()) {
            $this->requirements = $requirements;
        }

        try {
            $zdb = $this->getDb();
            $this->plan = $this->getUpdate()->getPlan();
            if ($interrupted) {
                //data may not have been initialized, even if there are no more migrations to run
                $this->plan['up_to_date'] = false;
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to prepare update', Analog::ERROR);
            if ($credentials) {
                //what has been entered is wrong: ask again
                $errors[] = _T("Unable to connect to the database");
                $errors[] = $e->getMessage();
                $this->state = [];
                $this->install->atDbStep();
                return false;
            }
            $this->connection_error = $e->getMessage();
            return false;
        }

        if ($this->plan['refusal'] === null && $this->hasUpdates()) {
            $checks = $this->install->checkDbPermissions($zdb);
            $this->permissions = $checks['ok'] ? [] : $checks['checks'];
        }
        return $this->isReady();
    }

    /**
     * Start the update, once it has been prepared
     */
    private function start(): bool
    {
        if ($this->plan === null) {
            return false;
        }
        if ($this->plan['up_to_date']) {
            //only plugins are to be updated
            return $this->updatePlugins();
        }
        if ($this->plan['from'] === null) {
            $this->install->atVersionSelection();
            return true;
        }
        return $this->updateCore();
    }

    /**
     * Start the update from the selected version
     *
     * @param mixed $version Selected version
     */
    private function selectVersion(mixed $version): bool
    {
        if (!is_string($version) || preg_match('/^\d+(\.\d+)?$/', $version) !== 1) {
            return false;
        }
        $this->install->setInstalledVersion($version);
        return $this->updateCore();
    }

    /**
     * Update Galette itself
     */
    private function updateCore(): bool
    {
        //server may stop PHP: loading the page again then shows what remains to be done
        $this->install->atCheckStep();
        $this->state['core_started'] = true;
        ($this->persist)($this->state);

        $this->state['core'] = $this->getUpdate()->runCore($this->container->get(I18n::class));
        unset($this->state['core_started']);
        $this->install->atDbUpgradeStep();
        return true;
    }

    /**
     * Try again to update Galette itself, or go on with plugins
     *
     * @param array<string, mixed> $post Posted data
     */
    private function continueUpdate(array $post): bool
    {
        if (!($this->state['core']['success'] ?? false)) {
            return isset($post['update_retry']) && $this->updateCore();
        }
        if ($this->state['plugins_started'] ?? false) {
            //starting again would fail the same way
            $this->state['plugins_interrupted'] = true;
            $this->finish(['error' => _T("The update of plugins has been interrupted."), 'plugins' => []]);
            return true;
        }
        return isset($post['update_plugins']) && $this->updatePlugins();
    }

    /**
     * Update plugins: all of them, or those that failed the last time
     */
    private function updatePlugins(): bool
    {
        $previous = $this->state['plugins']['plugins'] ?? [];

        //a plugin may stop PHP
        $this->install->atDbUpgradeStep();
        $this->state['core'] ??= ['success' => true, 'report' => []];
        $this->state['plugins_started'] = true;
        unset($this->state['plugins_interrupted']);
        ($this->persist)($this->state);

        $result = $this->getUpdate()->runPlugins($this->container);
        $result['plugins'] += $previous;
        $this->finish($result);
        return true;
    }

    /**
     * Update is over, even if plugins failed: the installer is closed
     *
     * @param PluginsResult $result Plugins result
     */
    private function finish(array $result): void
    {
        $this->state['plugins'] = $result;
        unset($this->state['plugins_started']);
        $this->state['enable_file_left'] = !$this->install->disableInstaller();
        $this->install->atEndStep();
    }

    /**
     * Send telemetry data
     */
    private function sendTelemetry(): bool
    {
        try {
            $this->getTelemetry()->send();
            $this->state['telemetry'] = true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to send telemetry', Analog::ERROR);
            $this->state['telemetry'] = false;
        }
        return true;
    }

    /**
     * Get telemetry data, for them to be reviewed before they are sent
     *
     * @return ?array<string, mixed>
     */
    public function getTelemetryInfos(): ?array
    {
        try {
            return $this->getTelemetry()->getTelemetryInfos();
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to get telemetry data', Analog::ERROR);
            return null;
        }
    }

    /**
     * Get telemetry
     */
    protected function getTelemetry(): Telemetry
    {
        $zdb = $this->getDb();
        $plugins = new Plugins();
        $plugins->readModules($zdb, GALETTE_PLUGINS_PATH);
        return new Telemetry($zdb, new Preferences($zdb), $plugins);
    }

    /**
     * Get update of current database
     */
    protected function getUpdate(): Update
    {
        return new Update($this->install, $this->getDb());
    }

    /**
     * Get database instance
     */
    private function getDb(): Db
    {
        if ($this->zdb === null) {
            $this->install->initDbConstants();
            $this->zdb = new Db();
        }
        return $this->zdb;
    }
}
