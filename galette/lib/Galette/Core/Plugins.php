<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Composer\Autoload\ClassLoader;
use DI\Attribute\Inject;
use Exception;
use Analog\Analog;
use Galette\Access\Permission;
use Galette\Core\Plugins\PluginDefinition;
use Galette\Exception\MissingPluginException;
use Galette\Repository\DynamicFieldsSet;
use League\Event\EventDispatcher;
use League\Event\ListenerSubscriber;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use RuntimeException;
use Safe\Exceptions\FilesystemException;
use Throwable;
use Twig\Loader\LoaderInterface;

use function Safe\dir;
use function Safe\file_put_contents;
use function Safe\preg_match;
use function Safe\preg_replace;
use function Safe\realpath;

/**
 * Plugins class for galette
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 * @phpstan-type ModuleId string
 * @phpstan-type Module array{
 *      root: string,
 *      name: string,
 *      desc: string,
 *      author: string,
 *      version: string,
 *      acls: ?array<string,string>,
 *      date: ?string,
 *      priority: int,
 *      route: ?string,
 *      dbversion: ?float,
 *      repository?: string
 *  }
 * @phpstan-type Modules array<ModuleId, Module>
 */

class Plugins
{
    public const string TABLE = 'plugins';
    public const string PK = 'plugin_id';
    public const int DISABLED_COMPAT   = 0;
    public const int DISABLED_MISS     = 1;
    public const int DISABLED_EXPLICIT = 2;
    public const int DISABLED_DBVERSION = 3;
    public const int DISABLED_NOT_INSTALLED = 4;
    public const int DISABLED_NOT_UP2DATE = 5;
    public const int DISABLED_INVALID = 6;
    public const int DISABLED_INTEGRATED = 7;

    /**
     * Plugins whose features are now part of Galette, by route => Galette version
     *
     * Such a plugin is never loaded: it would declare the same routes and
     * preferences as the core.
     */
    public const array INTEGRATED = [
        'maps' => '2.0.0',
    ];

    /** @var array<string> */
    protected array $path;
    /** @var Modules */
    protected array $modules = [];
    /** @var array<ModuleId, self::DISABLED_*> */
    protected array $disabled = [];
    /** @var array<ModuleId, ?float> */
    protected array $db_existing = [];
    /** @var array<ModuleId, string[]> */
    protected array $csrf_exclusions = [];

    protected ?string $id = null;
    protected ?string $mroot = null;

    #[Inject]
    protected Preferences $preferences;
    protected bool $autoload = false;
    /** Whether plugins are only read, see readModules() */
    private bool $read_only = false;

    #[Inject]
    protected Translator $translator;

    #[Inject]
    protected EventDispatcher $event_dispatcher;

    #[Inject]
    protected Db $zdb;

    private ContainerInterface $container;

    /** @var array<string, true> lib/ dirs already registered to avoid double-registration */
    private array $registeredLibDirs = [];

    /**
     * Register autoloader for all plugins
     *
     * This method must be called before session start so that plugin classes
     * stored in session can be properly deserialized. It scans plugin directories
     * and registers class loaders for each plugin's lib/ directory without
     * requiring the database or plugins definitions.
     *
     * Plugin namespaces are added to the Composer PSR-4 loader already present
     * on the SPL stack so that a single autoloader handles both core and plugin
     * classes.
     *
     * @param string $path could be a separated list of paths
     *                     (path separator depends on your OS).
     */
    public function autoload(string $path): void
    {
        $this->path = explode(PATH_SEPARATOR, $path);
        $this->autoload = true;

        foreach ($this->path as $root) {
            $this->registerPluginClassLoaders($root);
        }
    }

    /**
     * Find the Composer ClassLoader from the SPL autoload stack.
     *
     * Galette requires Composer unconditionally: vendor/autoload.php is loaded
     * before any plugin code runs, so the Composer ClassLoader is always present
     * on the SPL stack. Throws a RuntimeException if it cannot be found, which
     * would indicate a misconfigured environment.
     */
    private function findClassLoader(): ClassLoader
    {
        foreach (spl_autoload_functions() as $func) {
            if (is_array($func) && $func[0] instanceof ClassLoader) {
                return $func[0];
            }
        }
        throw new RuntimeException(
            'Composer ClassLoader not found on the SPL autoload stack. '
            . 'Make sure vendor/autoload.php is loaded before calling Plugins::autoload().'
        );
    }

    /**
     * Scan a plugins root directory and register a class loader for every
     * namespace directory found inside each plugin's lib/ subdirectory.
     *
     * Plugin namespaces are added via Composer's addPsr4() so that all class
     * resolution stays within the single existing Composer autoload function.
     *
     * Already-registered lib/ directories are skipped to prevent duplicate
     * entries when loadModules() calls autoload() a second time.
     */
    private function registerPluginClassLoaders(string $root): void
    {
        if (!str_ends_with($root, '/')) {
            $root .= '/';
        }

        if (!is_dir($root)) {
            return;
        }

        $composerLoader = $this->findClassLoader();

        foreach (new \DirectoryIterator($root) as $entry) {
            if ($entry->isDot() || !$entry->isDir()) {
                continue;
            }

            $lib_dir = $entry->getPathname() . '/lib';
            if (!is_dir($lib_dir)) {
                continue;
            }

            // Skip if already registered (second call from loadModules())
            if (isset($this->registeredLibDirs[$lib_dir])) {
                continue;
            }
            $this->registeredLibDirs[$lib_dir] = true;

            $this->registerLibNamespaces($composerLoader, $lib_dir);
        }
    }

    /**
     * Register every namespace directory found inside a plugin lib/ directory
     *
     * @param ClassLoader $composerLoader Composer class loader
     * @param string      $lib_dir        Plugin lib/ directory
     */
    private function registerLibNamespaces(ClassLoader $composerLoader, string $lib_dir): void
    {
        foreach (new \DirectoryIterator($lib_dir) as $ns_entry) {
            if ($ns_entry->isDot() || !$ns_entry->isDir()) {
                continue;
            }

            $namespace = $ns_entry->getFilename();
            $ns_dir = $ns_entry->getPathname();

            // Add to the existing Composer PSR-4 loader.
            // PSR-4 strips the namespace prefix, so the base path must
            // point to the namespace directory itself:
            //   GaletteActivities\ => lib/GaletteActivities/
            $composerLoader->addPsr4($namespace . '\\', $ns_dir);
        }
    }

    /**
     * Load modules from database
     */
    protected function loadDbModules(): void
    {
        try {
            $select = $this->zdb->select(self::TABLE, 'p');
            $results = $this->zdb->execute($select);
            foreach ($results as $result) {
                $this->db_existing[$result['plugin_id']] = $result['version'] !== null ? (float)$result['version'] : null;
            }
        } catch (Throwable $e) {
            //Laminas wraps PDOException in InvalidQueryException (which does not extend PDOException),
            //so catching Throwable and delegating recognition to Db::isMissingTableException() is required.
            if (!$this->zdb->isMissingTableException($e)) {
                throw $e;
            }
            Analog::log(
                'Cannot load plugins from database: ' . $e->getMessage(),
                Analog::WARNING
            );
        }
    }

    /**
     * Parse modules in current path
     */
    protected function parseModules(): void
    {
        foreach ($this->path as $root) {
            if (!str_ends_with($root, '/')) {
                $root .= '/';
            }

            if (!is_dir($root)) {
                // no log: missing plugins directory, nothing to load from there
                continue;
            }
            $d = dir($root);

            while (($entry = $d->read()) !== false) {
                $full_entry = realpath($root . $entry);
                if ($entry != '.' && $entry != '..' && is_dir($full_entry)) {
                    $this->id = $entry;
                    $this->mroot = $full_entry;
                    if ($this->autoload === true) {
                        $this->parseModule($entry, $full_entry);
                    }
                }
            }
            $d->close();
        }
    }

    /**
     * Load a plugin from its directory
     *
     * @param string $entry      Plugin directory name
     * @param string $full_entry Plugin directory path
     */
    private function parseModule(string $entry, string $full_entry): void
    {
        if (!file_exists($full_entry . '/_define.php')) {
            //plugin is not compatible with that version of galette.
            Analog::log(
                sprintf('Plugin "%s" is missing a _define.php file that is required.', $entry),
                Analog::WARNING
            );
            $this->setInvalid(self::DISABLED_MISS);
            return;
        }

        $this->loadDefinition($full_entry . '/_define.php');
        if ($this->moduleExists($entry)) {
            if (!$this->checkModule($entry, $full_entry)) {
                return;
            }
        } else {
            Analog::log(
                sprintf('Plugin "%s" is not loaded', $entry),
                Analog::ERROR
            );
        }
        $this->id = null;
        $this->mroot = null;
    }

    /**
     * Check a registered plugin
     *
     * @param string $entry      Plugin directory name
     * @param string $full_entry Plugin directory path
     *
     * @return bool false if plugin is disabled
     */
    private function checkModule(string $entry, string $full_entry): bool
    {
        if ($this->isDisabled($entry)) {
            //register() already disabled the plugin (e.g. DISABLED_COMPAT):
            //do not let isExplicitlyDisabled() overwrite the root cause.
            return false;
        }
        if ($this->read_only) {
            $this->readModuleState($entry);
            return true;
        }
        if ($this->isExplicitlyDisabled()) {
            Analog::log(
                sprintf('Plugin "%s" is explicitly disabled', $entry),
                Analog::INFO
            );
            $this->setDisabled(self::DISABLED_EXPLICIT);
            return false;
        }
        if (file_exists($full_entry . '/_config.inc.php')) {
            //include plugin configuration file if exists; it often declares constants that may be used in self::check(),
            //and by update scripts of plugins that are not up to date
            require_once $full_entry . '/_config.inc.php';
        }
        $this->postRegistrationChecks();

        if ($this->isDisabled($entry)) {
            return false;
        }
        $this->check();
        return true;
    }

    /**
     * Read modules definitions, and the version of their database, without building any
     * plugin nor writing anything
     *
     * For databases that are not up to date: a plugin may need preferences or tables that are
     * not there yet. Whether a plugin has been installed is only known from its version: those
     * installed before versions were stored are not told apart. Use another instance to load them.
     *
     * @param Db     $zdb  Database instance
     * @param string $path could be a separated list of paths
     *                     (path separator depends on your OS).
     */
    public function readModules(Db $zdb, string $path): void
    {
        $this->read_only = true;
        $this->setDb($zdb);
        $this->autoload($path);
        $this->loadDbModules();
        $this->parseModules();
        uasort($this->modules, $this->sortModules(...));
    }

    /**
     * Set the state of a module that is only read
     *
     * @param string $id Module ID
     */
    private function readModuleState(string $id): void
    {
        if (file_exists($this->getDisabledPath($id)) || file_exists($this->getCurrentRoot() . '/_disabled')) {
            $this->setDisabled(self::DISABLED_EXPLICIT);
            return;
        }
        $this->postRegistrationChecks();
    }

    /**
     * Loads modules.
     *
     * @param Preferences $preferences Galette's Preferences
     * @param string      $path        could be a separated list of paths
     *                                 (path separator depends on your OS).
     * @param ?string     $lang        Indicates if we need to load a lang file on plugin
     *                                 loading.
     */
    public function loadModules(Preferences $preferences, string $path, ?string $lang = null): void
    {
        $this->preferences = $preferences;
        $this->autoload($path);
        $this->loadDbModules();
        $this->parseModules();

        // Sort plugins
        uasort($this->modules, $this->sortModules(...));

        // Load translation, _prepend and ns_file
        $declared = false;
        foreach (array_keys($this->getActiveModules()) as $id) {
            if ($lang !== null) {
                $this->loadModuleL10N($id, $lang);
            }
            $this->loadEventProviders($id);
            $this->overridePrefs($id);
            $declared = $this->registerPreferences($id) || $declared;
            $this->registerDynamicForms($id);
        }

        if ($declared) {
            //preferences were built before any plugin was known
            $this->preferences->refreshSchema();
        }
    }

    /**
     * Register the preferences and public pages a module declares
     *
     * @param string $id Module ID
     *
     * @return bool Whether the module declared any
     */
    private function registerPreferences(string $id): bool
    {
        $class = $this->getClassName($id, full: true);
        if (!self::isSubclassOf($class, GalettePlugin::class)) {
            return false;
        }

        $plugin = $this->container->get($class);
        if (
            !$plugin instanceof Plugins\PreferencesProviderInterface
            && !$plugin instanceof Plugins\PublicPagesProviderInterface
        ) {
            return false;
        }

        //a registration replaces the previous one: both go in a single call
        PreferencesSchema::register(
            $this->getModuleRoute($id),
            $plugin instanceof Plugins\PreferencesProviderInterface ? $plugin->getPreferences() : [],
            $plugin instanceof Plugins\PublicPagesProviderInterface ? $plugin->getPublicPages() : []
        );
        return true;
    }

    /**
     * Register the dynamic forms a module declares
     *
     * @param string $id Module ID
     */
    private function registerDynamicForms(string $id): void
    {
        $class = $this->getClassName($id, full: true);
        if (!self::isSubclassOf($class, GalettePlugin::class)) {
            return;
        }

        $plugin = $this->container->get($class);
        if ($plugin instanceof Plugins\DynamicFormsProviderInterface) {
            DynamicFieldsSet::registerForms($this->getModuleRoute($id), $plugin);
        }
    }

    /**
     * Load a module definition from its _define.php file
     *
     * The file returns a PluginDefinition; it may still call the deprecated $this->register().
     *
     * @param string $file Definition file path
     */
    private function loadDefinition(string $file): void
    {
        try {
            $definition = include $file;
        } catch (Throwable $e) {
            Logs::exception($e, sprintf('Plugin "%s" definition is invalid', $this->id));
            $this->setInvalid(self::DISABLED_INVALID);
            return;
        }

        if ($definition instanceof PluginDefinition) {
            $this->registerDefinition($definition);
            return;
        }

        if (!$this->moduleExists((string)$this->id)) {
            //neither returned nor registered, a missing return is likely
            Analog::log(
                sprintf('Plugin "%s" _define.php file does not return a PluginDefinition.', $this->id),
                Analog::ERROR
            );
            $this->setInvalid(self::DISABLED_INVALID);
            return;
        }

        if (Galette::isDebugEnabled()) {
            //log level is not applied: do not flood production logs
            Analog::log(
                sprintf(
                    'Plugin "%s" calls $this->register() from its _define.php file, which is deprecated; '
                    . 'please return a PluginDefinition instead.',
                    $this->id
                ),
                Analog::NOTICE
            );
        }
    }

    /**
     * Get identifier of the module being registered
     *
     * @throws \LogicException when no module is being registered
     */
    private function getCurrentId(): string
    {
        return $this->id ?? throw new \LogicException('No plugin is being registered');
    }

    /**
     * Get root directory of the module being registered
     *
     * @throws \LogicException when no module is being registered
     */
    private function getCurrentRoot(): string
    {
        return $this->mroot ?? throw new \LogicException('No plugin is being registered');
    }

    /**
     * Disable a module that cannot be registered
     *
     * @param self::DISABLED_* $cause Disabling cause
     */
    private function setInvalid(int $cause): void
    {
        $id = $this->getCurrentId();
        // Ensure plugin appears in modules list even if it cannot be registered.
        $this->modules[$id] ??= [
            'name'      => $id,
            'desc'      => '',
            'author'    => '',
            'version'   => '',
            'acls'      => null,
            'date'      => '',
            'priority'  => 0,
            'root'      => $this->getCurrentRoot(),
            'route'     => null,
            'dbversion' => null,
        ];
        $this->setDisabled($cause);
    }

    /**
     * This method registers a module in modules list. You should use this to
     * register a new module.
     *
     * <var>$permissions</var> is a comma separated list of permissions for your
     * module. If <var>$permissions</var> is null, only super admin has access to
     * this module.
     *
     * <var>$priority</var> is an integer. Modules are sorted by priority and name.
     * Lowest priority comes first.
     *
     * @param string                $name       Module name
     * @param string                $desc       Module description
     * @param string                $author     Module author name
     * @param string                $version    Module version
     * @param ?string               $compver    Galette version compatibility
     * @param ?string               $route      Module route name
     * @param ?string               $date       Module release date
     * @param ?array<string,string> $acls       Module routes ACLs
     * @param ?int                  $priority   Module priority
     * @param ?float                $dbver      Module database version
     * @param ?string               $repository GitHub repository releases are published on,
     *                                          as owner/name. Defaults to galette-plugins/<plugin directory>
     *
     * @deprecated 2.0.0 Return a PluginDefinition from _define.php
     */
    public function register(
        string $name,
        string $desc,
        string $author,
        string $version,
        ?string $compver = null,
        ?string $route = null,
        ?string $date = null,
        ?array $acls = null,
        ?int $priority = 1000,
        ?float $dbver = null,
        ?string $repository = null
    ): void {
        $this->registerDefinition(
            new PluginDefinition(
                name: $name,
                desc: $desc,
                author: $author,
                version: $version,
                compver: $compver,
                route: $route,
                date: $date,
                acls: $acls,
                priority: $priority,
                dbver: $dbver,
                repository: $repository
            )
        );
    }

    /**
     * Register a module from its definition
     *
     * @param PluginDefinition $definition Module definition
     */
    private function registerDefinition(PluginDefinition $definition): void
    {
        $id = $this->getCurrentId();
        $name = $definition->name;
        $compver = $definition->compver;

        //store module information
        $this->modules[$id] = [
            'root'          => $this->getCurrentRoot(),
            'name'          => $name,
            'desc'          => $definition->desc,
            'author'        => $definition->author,
            'version'       => $definition->version,
            'acls'          => $definition->acls,
            'date'          => $definition->date,
            'priority'      => $definition->priority ?? 1000,
            'route'         => $definition->route,
            'dbversion'     => $definition->dbver,
            'repository'    => $this->checkRepository($name, $definition->version, $definition->repository)
        ];

        $route = $definition->route;
        if ($route !== null && isset(self::INTEGRATED[$route])) {
            Analog::log(
                sprintf(
                    'Plugin "%s" features are part of Galette since %s, it will not be loaded. You can remove it.',
                    $name,
                    self::INTEGRATED[$route]
                ),
                Analog::WARNING
            );
            $this->setDisabled(self::DISABLED_INTEGRATED);
            return;
        }

        if ($definition->csrf_exclusions !== null) {
            $this->setCsrfExclusions($definition->csrf_exclusions);
        }

        //check compatibility
        if ($compver === null) {
            //plugin compatibility missing!
            Analog::log(
                sprintf(
                    'Plugin "%s" does not contain mandatory version compatibility information. Please contact the author.',
                    $name
                ),
                Analog::ERROR
            );
            $this->setDisabled(self::DISABLED_COMPAT);
            return;
        }

        if (version_compare($compver, GALETTE_COMPAT_VERSION, '<')) {
            //plugin is not compatible with that version of galette.
            Analog::log(
                sprintf(
                    'Plugin "%s" is known to be compatible with Galette %s only, but you current installation requires a plugin compatible with at least %s',
                    $name,
                    $compver,
                    GALETTE_COMPAT_VERSION
                ),
                Analog::WARNING
            );
            $this->setDisabled(self::DISABLED_COMPAT);
        }
    }

    /**
     * Get repository to check for new releases, falling back to the official plugins organization
     *
     * @param string  $name       Module name
     * @param string  $version    Module version
     * @param ?string $repository Repository declared by the module
     */
    private function checkRepository(string $name, string $version, ?string $repository): string
    {
        $default = 'galette-plugins/' . $this->getDefaultRepositoryName($version);
        if ($repository === null) {
            return $default;
        }

        if (preg_match('|^[\w.-]+/[\w.-]+$|', $repository) !== 1) {
            Analog::log(
                sprintf(
                    'Plugin "%1$s" declares an invalid repository "%2$s", "%3$s" will be used instead.',
                    $name,
                    $repository,
                    $default
                ),
                Analog::WARNING
            );
            return $default;
        }

        return $repository;
    }

    /**
     * Get default repository name from plugin directory
     *
     * Official archives extract to galette-plugin-<name>-<version> (or galette-plugin-<name>-dev
     * for nightly builds), while repositories are named plugin-<name>.
     *
     * @param string $version Module version
     */
    private function getDefaultRepositoryName(string $version): string
    {
        $id = $this->getCurrentId();
        $name = preg_replace('/^galette-(?=plugin-)/', '', $id);
        $suffixes = ['dev'];
        if ($version !== '') {
            $suffixes[] = 'v?' . preg_quote($version, '/');
        }
        return preg_replace('/(?<=.)-(?:' . implode('|', $suffixes) . ')$/', '', $name);
    }

    /**
     * Perform post plugin registration checks
     */
    private function postRegistrationChecks(): void
    {
        $id = $this->getCurrentId();
        if ($this->isDisabled($id)) {
            //already disabled; ignore
            return;
        }
        if ($this->modules[$id]['dbversion'] === null && $this->needsDatabase($id)) {
            //plugin needs a database but no version is provided
            Analog::log(
                sprintf(
                    'Plugin "%s" needs a database but no version is provided.',
                    $this->modules[$id]['name']
                ),
                Analog::ERROR
            );
            $this->setDisabled(self::DISABLED_DBVERSION);
            return;
        }

        if (
            $this->needsDatabase($id)
            && isset($this->db_existing[$id])
            && $this->modules[$id]['dbversion'] < $this->db_existing[$id]
        ) {
            //plugin has been downgraded: its code does not know its database
            Analog::log(
                sprintf(
                    'Plugin "%1$s" database version %2$s is newer than the one it supports (%3$s), it has been disabled.',
                    $this->modules[$id]['name'],
                    $this->db_existing[$id],
                    $this->modules[$id]['dbversion']
                ),
                Analog::ERROR
            );
            $this->setDisabled(self::DISABLED_COMPAT);
            return;
        }

        if (
            $this->needsDatabase($id)
            && isset($this->db_existing[$id])
            && $this->modules[$id]['dbversion'] != $this->db_existing[$id]
        ) {
            //plugin database needs an update
            Analog::log(
                sprintf(
                    'Plugin "%s" database needs to be updated.',
                    $this->modules[$id]['name']
                ),
                Analog::WARNING
            );
            $this->markToUpdate();
        }
    }

    /**
     * Post plugin initialization checks
     */
    private function check(): void
    {
        $id = $this->getCurrentId();
        $plugin_class = $this->getClassName($id, full: true);
        if (
            !self::isSubclassOf($plugin_class, GalettePlugin::class)
        ) {
            //plugin is missing its mandatory class or does not extend GalettePlugin
            Analog::log(
                sprintf(
                    'Plugin "%s" class "%s" is missing or it does not extend GalettePlugin.',
                    $this->modules[$id]['name'],
                    $plugin_class
                ),
                Analog::ERROR
            );
            $this->setDisabled(self::DISABLED_MISS);
            return;
        }

        /** @var GalettePlugin $plugin */
        $plugin = $this->container->get($plugin_class);
        $is_installed = $plugin->isInstalled();
        $needs_database = $this->needsDatabase($id);

        if (!$is_installed && $needs_database) {
            //FIXME: plugin may not be installed again if it's just missing in db_existing, creation script may remove existing tables!
            //plugin database has not been installed
            Analog::log(
                sprintf(
                    'Plugin "%s" has not been installed.',
                    $this->modules[$id]['name']
                ),
                Analog::WARNING
            );
            $this->markDbMissing();
        } elseif ($is_installed && $needs_database && !array_key_exists($id, $this->db_existing)) {
            $this->autoMigratePluginVersion($plugin->getLegacyDbVersion());
        }
    }

    /**
     * Reset modules list, along with their disabled causes
     */
    public function resetModulesList(): void
    {
        $this->modules = [];
        $this->disabled = [];
        PreferencesSchema::reset();
    }

    /**
     * Deactivate specified module
     *
     * @param string $id Module's ID
     *
     * @throws Exception
     */
    public function deactivateModule(string $id): void
    {
        if (!isset($this->modules[$id])) {
            throw new Exception(_T("No such module."));
        }

        try {
            $this->createDisabledFile($id);
        } catch (Exception $e) {
            throw new Exception(_T("Cannot deactivate plugin."), $e->getCode(), $e);
        }

        PreferencesSchema::unregister($this->getModuleRoute($id));
        DynamicFieldsSet::unregisterForms($this->getModuleRoute($id));
    }

    /**
     * Create the disabled file for a specified module
     *
     * @param string $id Module's ID
     *
     * @throws Exception
     */
    protected function createDisabledFile(string $id): void
    {
        try {
            file_put_contents($this->getDisabledPath($id), '');
        } catch (FilesystemException $e) {
            throw new Exception("Cannot create disabled file for plugin " . $id, 0, $e);
        }
    }

    /**
     * Remove the disabled file for a specified module
     *
     * @param string $id Module's ID
     *
     * @throws Exception
     */
    protected function removeDisabledFile(string $id): void
    {
        $module = $this->getModule($id);
        $legacy_file = $module['root'] . '/_disabled';
        //try to remove the old file
        if (file_exists($legacy_file) && @unlink($legacy_file) === false) { //@phpstan-ignore theCodingMachineSafe.function
            Analog::log(
                sprintf(
                    'Plugin %1$s was disabled from its own directory, that is deprecated. Migration has been done, please remove the file %2$s manually.',
                    $this->id,
                    $legacy_file
                ),
                Analog::WARNING
            );
            throw new Exception("Cannot unlink legacy disabled file for plugin " . $id);
        }

        if (file_exists($this->getDisabledPath($id)) && @unlink($this->getDisabledPath($id)) === false) { //@phpstan-ignore theCodingMachineSafe.function
            throw new Exception("Cannot unlink disabled file for plugin " . $id);
        }
    }

    /**
     * Activate specified module
     *
     * @param string $id Module's ID
     *
     * @throws Exception
     */
    public function activateModule(string $id): void
    {
        if (!isset($this->disabled[$id])) {
            throw new Exception(_T("No such module."));
        }

        if ($this->disabled[$id] === self::DISABLED_INTEGRATED) {
            //nothing to remove: it would be refused again on next load
            throw new Exception(_T("Plugin features are part of Galette now, it cannot be enabled."));
        }

        try {
            $this->removeDisabledFile($id);
        } catch (Exception $e) {
            throw new Exception(_T("Cannot activate plugin."), $e->getCode(), $e);
        }
    }

    /**
     * This method will search for file <var>$file</var> in language
     * <var>$lang</var> for module <var>$id</var>.
     * <var>$file</var> should not have any extension.
     *
     * @param string $id       Module ID
     * @param string $language Language code
     */
    public function loadModuleL10N(string $id, string $language): void
    {
        if (empty($language) || !isset($this->modules[$id])) {
            return;
        }

        $domains = [
            $this->getModuleRoute($id)
        ];
        foreach ($domains as $domain) {
            //load translation file for domain
            $this->translator->addTranslationFilePattern(
                type: CachedGettextLoader::class,
                baseDir: $this->modules[$id]['root'] . '/lang/',
                pattern: '/%s/LC_MESSAGES/' . $domain . '.mo',
                textDomain: $domain
            );

            //check if a local lang file exists and load it
            $this->translator->addTranslationFilePattern(
                type: 'phparray',
                baseDir: $this->modules[$id]['root'] . '/lang/',
                pattern: $domain . '_%s_local_lang.php',
                textDomain: $domain
            );

            I18n::checkCompiledTranslations($this->modules[$id]['root'] . '/lang/', $domain, $language);
        }
    }

    /**
     * Loads event provider
     *
     * Plugin may provide a PluginEventProvider class in its namespace,
     * implementing League\Event\ListenerSubscriber. It is built from
     * the container, so its dependencies are injected.
     *
     * @param string $id Module ID
     */
    public function loadEventProviders(string $id): void
    {
        $providerClassName = '\\' . $this->getNamespace($id) . '\\' . 'PluginEventProvider';
        if (self::isSubclassOf($providerClassName, ListenerSubscriber::class)) {
            /** @var ListenerSubscriber $provider */
            $provider = $this->container->get($providerClassName);
            $this->event_dispatcher->subscribeListenersFrom($provider);
        }
    }

    /**
     * Returns requested module
     *
     * @param string $id Module ID
     *
     * @return Module
     */
    public function getModule(string $id): array
    {
        if (isset($this->modules[$id])) {
            return $this->modules[$id];
        }
        throw new MissingPluginException($id);
    }

    /**
     * List of all modules
     *
     * @return Modules
     */
    public function getModules(): array
    {
        return $this->modules;
    }

    /**
     * List of all active modules
     *
     * @return Modules
     */
    public function getActiveModules(): array
    {
        $active_modules = $this->modules;
        foreach (array_keys($active_modules) as $id) {
            if ($this->isDisabled($id)) {
                unset($active_modules[$id]);
            }
        }

        return $active_modules;
    }

    /**
     * Check if a module exists
     *
     * @param string $id Module ID
     */
    public function moduleExists(string $id): bool
    {
        return isset($this->modules[$id]);
    }

    /**
     * List of all disabled modules
     *
     * @return Modules
     */
    public function getDisabledModules(): array
    {
        return array_filter($this->modules, $this->isDisabled(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Identifiers of plugins whose database must be updated
     *
     * Plugins that are not installed yet are not part of it: installing them
     * is a choice made plugin by plugin.
     *
     * @return list<string>
     */
    public function getPendingDatabaseUpdates(): array
    {
        return array_keys(array_filter(
            $this->disabled,
            fn(int $cause): bool => $cause === self::DISABLED_NOT_UP2DATE
        ));
    }

    /**
     * Get installed database version for a plugin
     *
     * Returns the version stored in the database for the given plugin ID,
     * or null if the plugin has no database entry yet.
     *
     * @param string $id Plugin identifier
     */
    public function getInstalledDbVersion(string $id): ?string
    {
        if (!$this->moduleExists($id)) {
            throw new MissingPluginException($id);
        }
        $version = $this->db_existing[$id] ?? null;
        return $version !== null ? (string)$version : null;
    }

    /**
     * Get cause for a plugin to be disabled
     */
    public function getDisabledCause(string $id): int
    {
        if (!$this->moduleExists($id)) {
            throw new MissingPluginException($id);
        }
        if (!isset($this->disabled[$id])) {
            throw new \LogicException(
                sprintf('Module "%s" is not disabled!', $id)
            );
        }
        return $this->disabled[$id];
    }

    /**
     * Is module disabled
     *
     * @param string $id Module ID
     */
    public function isDisabled(string $id): bool
    {
        return isset($this->disabled[$id]);
    }

    /**
     * Get a module root path
     *
     * @param string $id Module ID
     */
    public function moduleRoot(string $id): ?string
    {
        return $this->moduleInfo($id, 'root');
    }

    /**
     * Returns a module information that could be:
     * - root
     * - name
     * - desc
     * - author
     * - version
     * - date
     * - permissions
     * - priority
     *
     * @param string $id   Module ID
     * @param string $info Information to retrieve
     *
     * @return mixed module's information
     */
    public function moduleInfo(string $id, string $info): mixed
    {
        return $this->modules[$id][$info] ?? null;
    }

    /**
     * Sort modules by priority, then name
     *
     * @param array<string, mixed> $a A module
     * @param array<string, mixed> $b Another module
     *
     * @return int 1|-1 1 if "a" has the highest priority, -1 otherwise
     */
    private function sortModules(array $a, array $b): int
    {
        if ($a['priority'] == $b['priority']) {
            return strcasecmp((string)$a['name'], (string)$b['name']);
        }

        return ($a['priority'] < $b['priority']) ? -1 : 1;
    }

    /**
     * Get the base templates path for a specified module
     *
     * @param string $id Module's ID
     *
     * @return string  Base templates path for requested module
     *
     * @deprecated 2.0.0 Templates may be overridden by the theme, use getTemplatesPaths()
     */
    public function getTemplatesPath(string $id): string
    {
        return $this->moduleRoot($id) . '/templates/' . Themes::TEMPLATES_BASE;
    }

    /**
     * Get the templates paths for a specified module, by priority:
     * the current theme ones if they exist, then the base ones
     *
     * @param string  $id    Module's ID
     * @param ?string $theme Theme name, current one if null
     *
     * @return string[] Existing templates paths for requested module
     */
    public function getTemplatesPaths(string $id, ?string $theme = null): array
    {
        $root = $this->moduleRoot($id);
        if ($root === null) {
            return [];
        }
        return Themes::templatesPaths($root . '/templates/' . Themes::TEMPLATES_BASE, $theme);
    }

    /**
     * Get the base templates path for a specified module name
     *
     * @param string $name Module's name
     *
     * @return string Base templates path for requested module
     *
     * @deprecated 2.0.0 Use getWebrootPath() for public files, getTemplatesPaths() for templates
     */
    public function getTemplatesPathFromName(string $name): string
    {
        foreach ($this->getActiveModules() as $r => $mod) {
            if ($mod['name'] === $name) {
                return $this->moduleRoot($r) . '/templates/' . Themes::TEMPLATES_BASE;
            }
        }
        return '';
    }

    /**
     * Get the public files (webroot) directory of a module
     *
     * @param string $id Module's ID
     *
     * @throws MissingPluginException
     */
    public function getWebrootPath(string $id): string
    {
        if (!$this->moduleExists($id)) {
            throw new MissingPluginException($id);
        }
        return $this->modules[$id]['root'] . '/webroot';
    }

    /**
     * For each module, returns the headers template file namespaced path, if present.
     *
     * @param ?LoaderInterface $loader Twig templates loader; checked from the module templates paths if null
     *
     * @return array<string> of headers to include for all modules
     */
    public function getTplHeaders(?LoaderInterface $loader = null): array
    {
        return $this->getTplIncludes('headers', $loader);
    }

    /**
     * For each module, returns the scripts template file namespaced path, if present.
     *
     * @param ?LoaderInterface $loader Twig templates loader; checked from the module templates paths if null
     *
     * @return array<string> of scripts to include for all modules
     */
    public function getTplScripts(?LoaderInterface $loader = null): array
    {
        return $this->getTplIncludes('scripts', $loader);
    }

    /**
     * For each module, returns a template file namespaced path, if present.
     *
     * @param string           $name   Template name, without extension
     * @param ?LoaderInterface $loader Twig templates loader; checked from the module templates paths if null
     *
     * @return array<string> of templates to include for all modules
     */
    private function getTplIncludes(string $name, ?LoaderInterface $loader): array
    {
        $templates = [];
        foreach (array_keys($this->getActiveModules()) as $key) {
            $template = sprintf('@%s/%s.html.twig', $this->getClassName($key), $name);
            if ($loader !== null) {
                $exists = $loader->exists($template);
            } else {
                $exists = false;
                foreach ($this->getTemplatesPaths($key) as $path) {
                    if (file_exists($path . '/' . $name . '.html.twig')) {
                        $exists = true;
                        break;
                    }
                }
            }
            if ($exists) {
                $templates[$key] = $template;
            }
        }
        return $templates;
    }

    /**
     * Does module need a database?
     *
     * @param string $id Module's ID
     */
    public function needsDatabase(string $id): bool
    {
        if ($this->moduleExists($id)) {
            $d = $this->modules[$id]['root'] . '/scripts/';
            return file_exists($d);
        } else {
            throw new MissingPluginException($id);
        }
    }

    /**
     * Override preferences from plugin
     *
     * @param string $id Module ID
     */
    public function overridePrefs(string $id): void
    {
        $overridables = ['pref_adhesion_form'];

        $f = $this->modules[$id]['root'] . '/_preferences.php';
        if (file_exists($f)) {
            include_once $f;
            if (isset($_preferences)) {
                foreach ($_preferences as $k => $v) {
                    if (in_array($k, $overridables)) {
                        $this->preferences->$k = $v;
                    }
                }
            }
        }
    }

    /**
     * Automatically migrate plugin version to core table
     *
     * Version is the plugin one, unless it reports its tables are older.
     *
     * @param ?float $legacy_version Version of existing tables, if older than the plugin one
     */
    private function autoMigratePluginVersion(?float $legacy_version): void
    {
        $id = $this->getCurrentId();
        try {
            $module = $this->getModule($id);
            $version = $legacy_version ?? $module['dbversion'];
            $insert = $this->zdb->insert(self::TABLE);
            $insert->values([
                'plugin_id' => $id,
                'version' => $version,
            ]);
            $this->zdb->execute($insert);
            Analog::log(
                sprintf(
                    'Plugin "%s" automatically migrated to core table.',
                    $this->modules[$id]['name']
                ),
                Analog::INFO
            );
            $this->db_existing[$id] = $version;
            if ($version != $module['dbversion']) {
                $this->markToUpdate();
            }
        } catch (Throwable $e) {
            if (!$this->zdb->isMissingTableException($e)) {
                //plugins table may be missing while updating
                throw $e;
            }
        }
    }

    /**
     * Get plugins routes ACLs
     *
     * @return array<string>
     */
    public function getAcls(): array
    {
        $acls = [];
        foreach ($this->getActiveModules() as $module) {
            $acls = array_merge($acls, $module['acls'] ?? []);
        }
        return $acls;
    }

    /**
     * Get the permissions active plugins declare, by plugin domain - their route name
     *
     * @return array<string, array{label: string, permissions: array<Permission>}>
     */
    public function getPermissions(): array
    {
        $domains = [];
        foreach ($this->getActiveModules() as $id => $module) {
            $class = $this->getClassName($id, full: true);
            if (!self::isSubclassOf($class, GalettePlugin::class)) {
                continue;
            }

            $plugin = $this->container->get($class);
            if ($plugin instanceof Plugins\PermissionsProviderInterface) {
                $domains[$this->getModuleRoute($id)] = [
                    'label' => $module['name'],
                    'permissions' => $plugin->getPermissions()
                ];
            }
        }
        return $domains;
    }

    /**
     * Get route of a module, which is also its translation domain
     *
     * @param ModuleId $id Module ID
     *
     * @throws \LogicException when the module has no route
     */
    private function getModuleRoute(string $id): string
    {
        return $this->modules[$id]['route'] ?? throw new \LogicException('Plugin ' . $id . ' has no route');
    }

    /**
     * Get the public pages active plugins declare, as the settings page lists them
     *
     * Only the pages the schema accepted are listed. Labels are asked for
     * here, once translations are loaded, rather than at registration time.
     *
     * @return list<array{name: string, label: string, plugin: string}>
     */
    public function getPublicPages(): array
    {
        $pages = [];
        foreach ($this->getActiveModules() as $id => $module) {
            $class = $this->getClassName($id, full: true);
            if (!self::isSubclassOf($class, GalettePlugin::class)) {
                continue;
            }

            $plugin = $this->container->get($class);
            if (!$plugin instanceof Plugins\PublicPagesProviderInterface) {
                continue;
            }

            foreach (array_keys($plugin->getPublicPages()) as $page) {
                $name = PreferencesSchema::getPublicPageName(plugin: $this->getModuleRoute($id), id: (string)$page);
                if (!PreferencesSchema::isPublicPage($name)) {
                    continue;
                }
                $pages[] = [
                    'name' => $name,
                    'label' => $plugin->getPublicPageLabel((string)$page),
                    'plugin' => $module['name'],
                ];
            }
        }

        return $pages;
    }

    /**
     * Get fixtures providers of active plugins
     *
     * They live in a `Fixtures` class of the plugin namespace, not in its main
     * class; see FixturesProviderInterface.
     *
     * @return array<string, Plugins\FixturesProviderInterface> Providers, indexed by module id
     */
    public function getFixturesProviders(): array
    {
        $providers = [];
        foreach (array_keys($this->getActiveModules()) as $id) {
            $class = sprintf('%s\\Fixtures', $this->getNamespace($id));
            if (!self::isSubclassOf($class, Plugins\FixturesProviderInterface::class)) {
                continue;
            }

            $provider = $this->container->get($class);
            if ($provider instanceof Plugins\FixturesProviderInterface) {
                $providers[$id] = $provider;
            }
        }

        return $providers;
    }

    /**
     * Retrieve a file that should be publicly exposed
     *
     * @param string $id   Module id
     * @param string $path File path
     */
    public function getFile(string $id, string $path): string
    {
        if (!$this->moduleExists($id)) {
            throw new MissingPluginException($id);
        }

        if ($this->isDisabled($id)) {
            throw new RuntimeException(
                sprintf('Trying to access file "%s" from module "%s" that is disabled.', $path, $id)
            );
        }

        $file = $this->modules[$id]['root'] . '/webroot/' . $path;
        if (file_exists($file)) {
            return $file;
        } else {
            throw new RuntimeException(_T("File not found!"));
        }
    }

    /**
     * Set a module as disabled
     *
     * @param self::DISABLED_* $cause Disabling cause
     */
    private function setDisabled(int $cause): void
    {
        $this->disabled[$this->id] = $cause;
    }

    /**
     * Mark a module as needing an update
     */
    private function markToUpdate(): void
    {
        $this->setDisabled(self::DISABLED_NOT_UP2DATE);
    }

    /**
     * Mark a module as not installed
     */
    private function markDbMissing(): void
    {
        $this->setDisabled(self::DISABLED_NOT_INSTALLED);
    }

    /**
     * Get module namespace
     *
     * @param string $id Module ID
     */
    public function getNamespace(string $id): string
    {
        return str_replace(' ', '', $this->modules[$id]['name']);
    }

    /**
     * Get the plugin descriptor of an active module
     *
     * @param string $id Module ID
     */
    public function getPlugin(string $id): GalettePlugin
    {
        $plugin = $this->container->get($this->getClassName($id, full: true));
        if (!$plugin instanceof GalettePlugin) {
            throw new RuntimeException(sprintf('Module "%1$s" has no plugin descriptor.', $id));
        }
        return $plugin;
    }

    /**
     * Get the plugin descriptors of the installed modules implementing an interface
     *
     * @template T of object
     *
     * @param class-string<T> $interface Interface, one of Plugins\*ProviderInterface
     *
     * @return array<string, GalettePlugin&T> Descriptors, indexed by module ID
     */
    public function getProviders(string $interface): array
    {
        $providers = [];
        foreach (array_keys($this->getActiveModules()) as $module_id) {
            $plugin = $this->getPlugin($module_id);
            if ($plugin instanceof $interface && $plugin->isInstalled()) {
                $providers[$module_id] = $plugin;
            }
        }
        return $providers;
    }

    /**
     * Get module class name
     *
     * @param string $id   Module ID
     * @param bool   $full Include namespace, defaults to false
     */
    public function getClassName(string $id, bool $full = false): string
    {
        $class = sprintf('PluginGalette%1$s', ucfirst((string)$this->modules[$id]['route']));
        if ($full === true) {
            return sprintf('%s\%s', $this->getNamespace($id), $class);
        }
        return $class;
    }

    /**
     * Set CSRF excluded routes for one plugin
     *
     * @param array<string> $exclusions Array of regular expressions patterns to be excluded
     */
    public function setCsrfExclusions(array $exclusions): self
    {
        $id = (string)$this->id;
        $this->csrf_exclusions[$id] = array_merge($this->csrf_exclusions[$id] ?? [], $exclusions);
        return $this;
    }

    /**
     * Get CSRF excluded routes patterns, from active plugins only
     *
     * @return array<string>
     */
    public function getCsrfExclusions(): array
    {
        $exclusions = [];
        foreach ($this->csrf_exclusions as $id => $patterns) {
            //exclusions are declared before compatibility checks and explicit disabling
            if (!$this->isDisabled((string)$id)) {
                $exclusions = array_merge($exclusions, $patterns);
            }
        }
        return $exclusions;
    }

    /**
     * Is the current module explicitly disabled?
     */
    public function isExplicitlyDisabled(): bool
    {
        $id = $this->getCurrentId();
        if (file_exists($this->getDisabledPath($id))) {
            return true;
        }

        //keep the old way of disabling a plugin for backward compatibility
        $legacy_file = $this->mroot . '/_disabled';
        if (file_exists($legacy_file)) {
            try {
                //disable module the new way
                $this->createDisabledFile($id);
                //try to remove the old file
                if (@unlink($legacy_file) === false) { //@phpstan-ignore theCodingMachineSafe.function
                    Analog::log(
                        sprintf(
                            'Plugin %1$s was disabled from its own directory, that is deprecated. Migration has been done, please remove the file %2$s manually.',
                            $id,
                            $legacy_file
                        ),
                        Analog::WARNING
                    );
                }
            } catch (Exception $e) {
                //the module stays disabled anyway, from its legacy file
                Logs::exception($e, 'Unable to migrate disabled file of plugin ' . $id, Analog::WARNING);
            }

            return true;
        }

        return false;
    }

    /**
     * Get path for disabled file
     *
     * @param string $id Module ID
     */
    public function getDisabledPath(string $id): string
    {
        return sprintf(
            '%1$s/plugin_%2$s_disabled',
            GALETTE_PLUGINS_DATA_PATH,
            $id
        );
    }

    /**
     * Set translator
     *
     * @param Translator $translator Translator instance
     */
    public function setTranslator(Translator $translator): self
    {
        $this->translator = $translator;
        return $this;
    }

    /**
     * Set event dispatcher
     *
     * @param EventDispatcher $dispatcher Event dispatcher instance
     */
    public function setEventDispatcher(EventDispatcher $dispatcher): self
    {
        $this->event_dispatcher = $dispatcher;
        return $this;
    }

    /**
     * Set container, and required dependencies
     *
     * Automatic injection is not possible since Plugins must be initialized
     * before the dependency injection.
     */
    public function setContainer(ContainerInterface $container): self
    {
        $this->container = $container;
        $this->setTranslator($container->get(Translator::class));
        $this->setEventDispatcher($container->get(EventDispatcher::class));
        $this->setDb($container->get(Db::class));
        return $this;
    }

    /**
     * Set database instance
     *
     * @param Db $db Database instance
     */
    public function setDb(Db $db): self
    {
        $this->zdb = $db;
        return $this;
    }

    /**
     * Whether a class extends a class or implements an interface, without instantiating it
     *
     * @param string       $class  Class name, that may not exist
     * @param class-string $parent Parent class or interface
     */
    private static function isSubclassOf(string $class, string $parent): bool
    {
        return class_exists($class) && (new ReflectionClass($class))->isSubclassOf($parent);
    }
}
