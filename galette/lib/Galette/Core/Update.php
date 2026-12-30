<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;
use Galette\Core\Db\Migrations\CoreMigrations;
use LogicException;
use Psr\Container\ContainerInterface;
use Throwable;

use function Safe\glob;
use function Safe\preg_match;

/**
 * Update of Galette and its plugins, from the installer or from the command line
 *
 * Neither preferences nor plugins can be used before Galette itself is up to date: they are
 * only taken from the container once it is.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @phpstan-type Report list<array{message: ?string, res: bool, debug?: string, query?: string, error?: string, type?: int}>
 * @phpstan-type PluginVersions array{name: string, from: ?string, to: ?string}
 * @phpstan-type Plan array{
 *     from: ?string,
 *     to: string,
 *     refusal: ?string,
 *     up_to_date: bool,
 *     plugins: array<string, PluginVersions>,
 *     incompatible: array<string, string>,
 *     integrated: array<string, string>
 * }
 * @phpstan-type CoreResult array{success: bool, report: Report}
 * @phpstan-type PluginResult array{
 *     name: string,
 *     from: ?string,
 *     to: ?string,
 *     upgrade: bool,
 *     success: bool,
 *     installed: bool,
 *     report: Report
 * }
 * @phpstan-type PluginsResult array{error: ?string, plugins: array<string, PluginResult>}
 */
class Update
{
    /** Older databases do not store their version */
    public const float FIRST_KNOWN_VERSION = 0.70;

    /**
     * Constructor
     *
     * @param Install $install Installer, that knows how to connect to the database
     * @param Db      $zdb     Database instance
     */
    public function __construct(
        private readonly Install $install,
        private readonly Db $zdb
    ) {
        $this->install->setMode(Install::UPDATE);
    }

    /**
     * Get what is to be updated, changing nothing
     *
     * - from: installed release, null when it is not known
     * - to: new release
     * - refusal: why the database cannot be updated, if so
     * - up_to_date: whether there is nothing to do for Galette itself
     * - plugins: plugins whose database is to be updated
     * - incompatible: names of plugins that will not be loaded
     * - integrated: names of plugins that are now part of Galette
     *
     * @param string $plugins_path Plugins path
     *
     * @return Plan
     */
    public function getPlan(string $plugins_path = GALETTE_PLUGINS_PATH): array
    {
        $supported = $this->zdb->isEngineSUpported();
        $version = $supported ? $this->getInstalledVersion() : null;

        $plan = [
            'from' => $version === null ? null : $this->getInstalledRelease($version),
            'to' => ltrim(GALETTE_VERSION, 'v'),
            'refusal' => $supported ? $this->install->getRefusal($this->zdb) : $this->zdb->getUnsupportedMessage(),
            'up_to_date' => $supported && $version !== null && $this->zdb->isUpToDate(),
            'plugins' => [],
            'incompatible' => [],
            'integrated' => [],
        ];

        $plugins = new Plugins();
        $plugins->readModules($this->zdb, $plugins_path);
        foreach ($plugins->getDisabledModules() as $id => $module) {
            switch ($plugins->getDisabledCause($id)) {
                case Plugins::DISABLED_NOT_UP2DATE:
                    $plan['plugins'][$id] = $this->getPluginVersions($plugins, $id);
                    break;
                case Plugins::DISABLED_INTEGRATED:
                    $plan['integrated'][$id] = $module['name'];
                    break;
                case Plugins::DISABLED_EXPLICIT:
                    break;
                default:
                    if (!file_exists($plugins->getDisabledPath($id))) {
                        $plan['incompatible'][$id] = $module['name'];
                    }
            }
        }

        return $plan;
    }

    /**
     * Get the installed release, as precisely as possible
     *
     * All releases of a series share the same database version, but each of them has its own
     * cache directory: the latest one is the installed one. There may be none, if data directory
     * has not been kept as is.
     *
     * @param string $version Database version
     */
    private function getInstalledRelease(string $version): string
    {
        $release = Install::getReleaseName($version);
        if (!str_ends_with($release, '.x')) {
            return $release;
        }

        $installed = null;
        $directories = glob(GALETTE_DATA_PATH . 'cache/v' . substr($release, 0, -1) . '*', GLOB_ONLYDIR);
        foreach ($directories as $directory) {
            $found = substr(basename($directory), 1);
            if (
                preg_match('/^\d+\.\d+\.\d+$/', $found) === 1
                && ($installed === null || version_compare($found, $installed, '>'))
            ) {
                $installed = $found;
            }
        }
        return $installed ?? $release;
    }

    /**
     * Get scripts and migrations that are to be run for Galette itself, in order
     *
     * @return list<string>
     */
    public function getOperations(): array
    {
        $this->setInstalledVersion();
        $operations = array_map(
            static fn(int|string $version): string => sprintf('Script %1$s', $version),
            array_keys($this->install->getScripts())
        );
        $migrations = new CoreMigrations($this->zdb);
        foreach ($migrations->getMigrator()->getPending() as $description) {
            $operations[] = $description;
        }
        if ($migrations->isInitializationPending()) {
            $operations[] = 'Data initialization, that has not been completed';
        }
        return $operations;
    }

    /**
     * Update Galette itself, up to the first failure
     *
     * Running it again starts from what has failed.
     *
     * @param I18n $i18n Current language
     *
     * @return CoreResult
     */
    public function runCore(I18n $i18n): array
    {
        $this->setInstalledVersion();

        try {
            $success = $this->install->executeScripts($this->zdb);
            $report = $this->install->getDbInstallReport();
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to update database', Analog::ERROR);
            return [
                'success' => false,
                'report' => [...$this->install->getDbInstallReport(), $this->getFailure($e)]
            ];
        }
        if (!$success) {
            return ['success' => false, 'report' => $report];
        }

        $this->install->reinitReport();
        $failure = [];
        $migrations = new CoreMigrations($this->zdb);
        try {
            //told by the database: it may be tried again from another session, or from command line
            $migrations->startInitialization();
            $success = $this->install->writeConfFile()
                && $this->install->initObjects($i18n, $this->zdb, new Login($this->zdb, $i18n));
            if ($success) {
                $migrations->endInitialization();
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to initialize Galette data', Analog::ERROR);
            $success = false;
            $failure[] = $this->getFailure($e);
        }
        foreach ([...$this->install->getInitializationReport(), ...$failure] as $entry) {
            if (isset($entry['error'])) {
                $entry['debug'] ??= $entry['error'];
            }
            $report[] = $entry;
        }

        if (PHP_SAPI !== 'cli') {
            //scripts of the previous version may still be cached, i.e. when a symlink has been switched;
            //the command line has a cache of its own
            (new Opcache())->reset();
        }

        return ['success' => $success, 'report' => $report];
    }

    /**
     * Update database of plugins, once Galette itself is up to date
     *
     * A failing plugin does not prevent others to be updated; if plugins cannot be loaded,
     * none is and the error tells why.
     *
     * @param ContainerInterface $container    Container
     * @param string             $plugins_path Plugins path
     *
     * @return PluginsResult
     */
    public function runPlugins(ContainerInterface $container, string $plugins_path = GALETTE_PLUGINS_PATH): array
    {
        try {
            $i18n = $container->get(I18n::class);
            $plugins = $container->get(Plugins::class);
            $plugins->resetModulesList();
            $plugins
                ->setContainer($container)
                ->loadModules($container->get(Preferences::class), $plugins_path, $i18n->getLongID());
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to load plugins', Analog::ERROR);
            return ['error' => $e->getMessage(), 'plugins' => []];
        }

        $versions = [];
        foreach ($plugins->getPendingDatabaseUpdates() as $id) {
            $versions[$id] = $this->getPluginVersions($plugins, $id);
        }

        $results = PluginInstall::runAll(
            zdb: $this->zdb,
            plugins: $plugins,
            i18n: $i18n,
            ids: array_keys($versions)
        );
        foreach ($results as $id => $result) {
            $results[$id] = $result + $versions[$id];
        }
        return ['error' => null, 'plugins' => $results];
    }

    /**
     * Get the installed version: the one that has been set, or the one of the database
     *
     * @return ?string Null when it is not known: databases older than 0.70 do not store it
     */
    public function getInstalledVersion(): ?string
    {
        $version = $this->install->getInstalledVersion();
        if ($version !== null) {
            return $version;
        }
        $version = $this->install->getCurrentVersion($this->zdb);
        return $version !== false && (float)$version >= self::FIRST_KNOWN_VERSION ? $version : null;
    }

    /**
     * Have the installer start from the installed version
     */
    private function setInstalledVersion(): void
    {
        if ($this->install->getInstalledVersion() === null) {
            $this->install->setInstalledVersion(
                $this->getInstalledVersion() ?? throw new LogicException('Installed version is not known.')
            );
        }
    }

    /**
     * Get name and database versions of a plugin
     *
     * @param Plugins $plugins Plugins
     * @param string  $id      Plugin ID
     *
     * @return PluginVersions
     */
    private function getPluginVersions(Plugins $plugins, string $id): array
    {
        $module = $plugins->getModule($id);
        return [
            'name' => $module['name'],
            'from' => $plugins->getInstalledDbVersion($id),
            'to' => $module['dbversion'] === null ? null : (string)$module['dbversion']
        ];
    }

    /**
     * Get report entry of an error that stopped the update
     *
     * @param Throwable $e Error
     *
     * @return array{message: string, res: false, debug: string}
     */
    private function getFailure(Throwable $e): array
    {
        return [
            'message' => _T('Database has not been upgraded!'),
            'res' => false,
            'debug' => $e->getMessage()
        ];
    }
}
