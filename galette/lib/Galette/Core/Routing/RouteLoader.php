<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Routing;

use Galette\Controllers\AjaxController;
use Galette\Controllers\Attributes\Route;
use Galette\Core\Galette;
use Galette\Core\PhpExtensions;
use Galette\Core\Plugins;
use Galette\Core\Plugins\ApiProviderInterface;
use Galette\Middleware\Authenticate;
use Galette\Repository\DynamicFieldsSet;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Slim\Interfaces\RouteCollectorProxyInterface;
use Slim\Interfaces\RouteInterface;
use Slim\Routing\RouteCollectorProxy;

use function Safe\glob;

/**
 * Registers routes declared with Route attributes on controllers methods
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class RouteLoader
{
    /**
     * Collected routes, per directory
     *
     * @var array<string, list<array{class: class-string, method: string, route: Route}>>
     */
    private static array $collected = [];

    /**
     * Controllers excluded from cron
     *
     * @var class-string[]
     */
    private const array CRON_EXCLUSIONS = [
        AjaxController::class
    ];

    /**
     * Registered routes whose pattern holds the dynamic forms placeholder
     *
     * @var list<RouteInterface>
     */
    private array $dynamic_forms_routes = [];

    /**
     * Register all routes
     *
     * @template TContainerInterface of (\Psr\Container\ContainerInterface|null)
     *
     * @param RouteCollectorProxyInterface<TContainerInterface> $app  Application (or any route collector proxy)
     * @param bool                                              $cron Load only routes cron tasks may need
     */
    public function load(RouteCollectorProxyInterface $app, bool $cron = false): void
    {
        $routes = $this->collect(GALETTE_ROOT . 'lib/Galette/Controllers', 'Galette\\Controllers');
        if ($cron) {
            $routes = array_filter(
                $routes,
                static fn(array $entry): bool => !in_array($entry['class'], self::CRON_EXCLUSIONS, strict: true)
            );
        }
        [$routes, $fallbacks] = $this->splitFallbacks($routes);
        $this->register($app, $routes);

        if (!$cron) {
            $this->loadPlugins($app);
        }

        $this->register($app, $fallbacks);
        $this->setDynamicFormsPatterns();
    }

    /**
     * Make routes of dynamic forms match the declared forms
     *
     * Done once all routes are registered, plugins are loaded then and have
     * declared their forms; the router is only built on first dispatch.
     */
    private function setDynamicFormsPatterns(): void
    {
        $forms_pattern = DynamicFieldsSet::getFormsRoutePattern();
        foreach ($this->dynamic_forms_routes as $route) {
            $route->setPattern(
                str_replace(DynamicFieldsSet::FORMS_PLACEHOLDER, $forms_pattern, $route->getPattern())
            );
        }
        $this->dynamic_forms_routes = [];
    }

    /**
     * Register API routes, under the given collector (the /api/v1 group)
     *
     * @template TContainerInterface of (\Psr\Container\ContainerInterface|null)
     *
     * @param RouteCollectorProxyInterface<TContainerInterface> $app            Route collector proxy
     * @param string                                            $authentication Middleware authenticating requests
     */
    public function loadApi(RouteCollectorProxyInterface $app, string $authentication): void
    {
        $this->register(
            $app,
            $this->collect(GALETTE_ROOT . 'lib/Galette/Api/Actions', 'Galette\\Api\\Actions'),
            $authentication
        );
        $this->loadPluginsApi($app, $authentication);
    }

    /**
     * Register API routes of plugins, each under /plugins/{plugin route}
     *
     * Only for installed plugins that implement ApiProviderInterface.
     *
     * @template TContainerInterface of (\Psr\Container\ContainerInterface|null)
     *
     * @param RouteCollectorProxyInterface<TContainerInterface> $app            Route collector proxy
     * @param string                                            $authentication Middleware authenticating requests
     */
    private function loadPluginsApi(RouteCollectorProxyInterface $app, string $authentication): void
    {
        /** @var \DI\Container $container */
        $container = $app->getContainer();
        $plugins = $container->get(Plugins::class);

        foreach (array_keys($plugins->getProviders(ApiProviderInterface::class)) as $module_id) {
            $module = $plugins->getModule($module_id);
            $route = $module['route'];
            if ($route === null) {
                continue;
            }

            $this->declarePlugin($container, $module, $module_id);
            [$routes, $fallbacks] = $this->splitFallbacks($this->collectPluginApi($module['root'], $route));
            $app->group(
                '/plugins/' . $route,
                function (RouteCollectorProxy $app) use ($routes, $fallbacks, $authentication): void {
                    $this->register($app, $routes, $authentication);
                    $this->register($app, $fallbacks, $authentication);
                }
            );
        }
    }

    /**
     * Collect API routes declared on a plugin actions
     *
     * Actions are expected in lib/{Namespace}/Api/Actions/. Their routes all
     * need a token, and are named after the plugin not to clash with the core
     * ones, nor with another plugin ones.
     *
     * @param string $root  Plugin root directory
     * @param string $route Plugin route
     *
     * @return list<array{class: class-string, method: string, route: Route}>
     *
     * @throws RuntimeException
     */
    public function collectPluginApi(string $root, string $route): array
    {
        $prefix = 'api.' . $route . '.';
        $routes = $this->collectPlugin($root, 'Api/Actions');
        foreach ($routes as $entry) {
            $where = sprintf('%1$s::%2$s()', $entry['class'], $entry['method']);
            if (!str_starts_with($entry['route']->name, $prefix)) {
                throw new RuntimeException(sprintf(
                    'Route "%1$s" declared for %2$s must have a name that starts with "%3$s"',
                    $entry['route']->name,
                    $where,
                    $prefix
                ));
            }
            if (!$entry['route']->requiresAuth) {
                throw new RuntimeException(sprintf(
                    'Route "%1$s" declared for %2$s must require authentication, as every plugin API route',
                    $entry['route']->name,
                    $where
                ));
            }
        }
        return $routes;
    }

    /**
     * Give plugin information to its controllers and actions, see PluginControllerTrait
     *
     * @param \DI\Container        $container Container
     * @param array<string, mixed> $module    Plugin information
     * @param string               $module_id Plugin identifier
     */
    private function declarePlugin(\DI\Container $container, array $module, string $module_id): void
    {
        $container->set('Plugin ' . $module['name'], ['module' => $module, 'module_id' => $module_id]);
    }

    /**
     * Register OAuth endpoints applications call, at the root of the instance
     *
     * @template TContainerInterface of (\Psr\Container\ContainerInterface|null)
     *
     * @param RouteCollectorProxyInterface<TContainerInterface> $app            Application
     * @param string                                            $authentication Middleware authenticating requests
     */
    public function loadOAuth(RouteCollectorProxyInterface $app, string $authentication): void
    {
        $this->register(
            $app,
            $this->collect(GALETTE_ROOT . 'lib/Galette/OAuth/Actions', 'Galette\\OAuth\\Actions'),
            $authentication
        );
    }

    /**
     * Register plugins routes
     *
     * Resources and information pages routes are declared on PluginsController.
     *
     * @template TContainerInterface of (\Psr\Container\ContainerInterface|null)
     *
     * @param RouteCollectorProxyInterface<TContainerInterface> $app Application
     */
    protected function loadPlugins(RouteCollectorProxyInterface $app): void
    {
        $app->group(
            '/plugins',
            function (RouteCollectorProxy $app): void {
                /** @var \DI\Container $container */
                $container = $app->getContainer();
                $modules = $container->get(Plugins::class)->getActiveModules();

                //Declare routes for each plugin, relative to its own route
                foreach ($modules as $module_id => $module) {
                    $this->declarePlugin($container, $module, $module_id);

                    $app->group(
                        '/' . $module['route'],
                        function (RouteCollectorProxy $app) use ($module, $module_id): void {
                            [$routes, $fallbacks] = $this->splitFallbacks($this->collectPlugin($module['root']));
                            $this->register($app, $routes);
                            $this->includePluginRoutesFile($app, $module, $module_id);
                            $this->register($app, $fallbacks);
                        }
                    );
                }
            }
        );
    }

    /**
     * Collect routes declared on a plugin controllers, or on its API actions
     *
     * Controllers are expected in lib/{Namespace}/Controllers/.
     *
     * @param string $root      Plugin root directory
     * @param string $directory Directory to scan, under the one of the plugin namespace
     *
     * @return list<array{class: class-string, method: string, route: Route}>
     */
    protected function collectPlugin(string $root, string $directory = 'Controllers'): array
    {
        $routes = [];
        foreach (glob($root . '/lib/*', GLOB_ONLYDIR) as $namespace_directory) {
            if (!is_dir($namespace_directory . '/' . $directory)) {
                continue;
            }
            $namespace = basename($namespace_directory) . '\\' . str_replace('/', '\\', $directory);
            array_push($routes, ...$this->collect($namespace_directory . '/' . $directory, $namespace));
        }
        return $routes;
    }

    /**
     * Include plugin routes file, if any
     *
     * For routes that cannot be declared with attributes. The file has access
     * to $app (the plugin routes group), $module (plugin information),
     * $module_id and $container; the two latter are kept for compatibility
     * with existing plugins.
     *
     * @param RouteCollectorProxy<\Psr\Container\ContainerInterface|null> $app       Plugin routes group
     * @param array<string, mixed>                                        $module    Plugin information
     * @param string                                                      $module_id Plugin identifier
     */
    protected function includePluginRoutesFile(RouteCollectorProxy $app, array $module, string $module_id): void
    {
        $file = $module['root'] . '/_routes.php';
        if (file_exists($file)) {
            (static function (
                RouteCollectorProxy $app,
                array $module,
                string $module_id,
                ?\Psr\Container\ContainerInterface $container
            ) use ($file): void {
                require $file;
            })($app, $module, $module_id, $app->getContainer());
        }
    }

    /**
     * Separate fallback routes, to be registered last
     *
     * FastRoute rejects a static route declared after a variable one matching it.
     *
     * @param array<array{class: class-string, method: string, route: Route}> $routes Routes
     *
     * @return array{0: array<array{class: class-string, method: string, route: Route}>, 1: array<array{class: class-string, method: string, route: Route}>}
     */
    private function splitFallbacks(array $routes): array
    {
        $fallbacks = array_filter($routes, static fn(array $entry): bool => $entry['route']->fallback);
        return [array_diff_key($routes, $fallbacks), $fallbacks];
    }

    /**
     * Register collected routes
     *
     * @template TContainerInterface of (\Psr\Container\ContainerInterface|null)
     *
     * @param RouteCollectorProxyInterface<TContainerInterface>               $app            Route collector proxy
     * @param array<array{class: class-string, method: string, route: Route}> $routes         Routes to register
     * @param string                                                          $authentication Middleware added to routes requiring authentication
     */
    public function register(
        RouteCollectorProxyInterface $app,
        array $routes,
        string $authentication = Authenticate::class
    ): void {
        foreach ($routes as $entry) {
            $route = $entry['route'];
            if (!$this->isDeclared($route)) {
                continue;
            }

            $slim_route = $app->map(
                $route->getMethods(),
                $route->pattern,
                [$entry['class'], $entry['method']]
            )->setName($route->name);
            if (str_contains($route->pattern, DynamicFieldsSet::FORMS_PLACEHOLDER)) {
                $this->dynamic_forms_routes[] = $slim_route;
            }

            foreach ($route->middleware as $middleware) {
                $slim_route->add($middleware);
            }
            if ($route->requiresAuth) {
                $slim_route->add($authentication);
            }
        }
    }

    /**
     * Is a route declared here? Not in production when it is for debugging, nor
     * without the PHP extensions it needs
     *
     * @param Route $route Route
     */
    private function isDeclared(Route $route): bool
    {
        if ($route->debugOnly && !Galette::isDebugEnabled()) {
            return false;
        }
        foreach ($route->extensions as $extension) {
            if (!PhpExtensions::isLoaded($extension)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Collect routes declared on controllers from a directory
     *
     * @param string $directory Directory to scan
     * @param string $namespace Namespace matching directory (PSR-4)
     *
     * @return list<array{class: class-string, method: string, route: Route}>
     */
    public function collect(string $directory, string $namespace): array
    {
        $directory = rtrim($directory, '/');
        if (isset(self::$collected[$directory])) {
            return self::$collected[$directory];
        }

        $routes = [];
        $names = [];
        foreach ($this->getPhpFiles($directory) as $file) {
            $relative = substr($file, strlen($directory) + 1, -4);
            $class = $namespace . '\\' . str_replace('/', '\\', $relative);
            if (!class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract()) {
                continue;
            }

            $declared = [
                ...$this->getClassRoutes($reflection, $class),
                ...$this->getMethodsRoutes($reflection, $class)
            ];

            foreach ($declared as [$handler, $route]) {
                if (isset($names[$route->name])) {
                    throw new RuntimeException(sprintf(
                        'Route "%1$s" is declared twice: for %2$s and for %3$s::%4$s()',
                        $route->name,
                        $names[$route->name],
                        $class,
                        $handler
                    ));
                }
                $names[$route->name] = $class . '::' . $handler . '()';
                $routes[] = [
                    'class' => $class,
                    'method' => $handler,
                    'route' => $route
                ];
            }
        }

        self::$collected[$directory] = $routes;
        return $routes;
    }

    /**
     * Get PHP files of a directory, recursively, in a stable order
     *
     * @param string $directory Directory to scan
     *
     * @return list<string>
     */
    private function getPhpFiles(string $directory): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        //registration order matters for overlapping patterns: keep it stable
        sort($files);
        return $files;
    }

    /**
     * Get routes declared on a class, naming their handler
     *
     * @param ReflectionClass<object> $reflection Controller class
     * @param string                  $class      Controller class name
     *
     * @return list<array{string, Route}> Handler method and route
     */
    private function getClassRoutes(ReflectionClass $reflection, string $class): array
    {
        $declared = [];
        foreach ($reflection->getAttributes(Route::class) as $attribute) {
            $route = $attribute->newInstance();
            if ($route->handler === null || !$reflection->hasMethod($route->handler)) {
                throw new RuntimeException(sprintf(
                    'Route "%1$s" declared on class %2$s must name an existing method as handler',
                    $route->name,
                    $class
                ));
            }
            $declared[] = [$route->handler, $route];
        }
        return $declared;
    }

    /**
     * Get routes declared on public methods of a class
     *
     * @param ReflectionClass<object> $reflection Controller class
     * @param string                  $class      Controller class name
     *
     * @return list<array{string, Route}> Handler method and route
     */
    private function getMethodsRoutes(ReflectionClass $reflection, string $class): array
    {
        $declared = [];
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            //inherited methods routes are declared on the classes that use them
            if ($method->getDeclaringClass()->getName() !== $class) {
                continue;
            }
            foreach ($method->getAttributes(Route::class) as $attribute) {
                $route = $attribute->newInstance();
                if ($route->handler !== null) {
                    throw new RuntimeException(sprintf(
                        'Route "%1$s" declared on method %2$s::%3$s() cannot name a handler',
                        $route->name,
                        $class,
                        $method->getName()
                    ));
                }
                $declared[] = [$method->getName(), $route];
            }
        }
        return $declared;
    }
}
