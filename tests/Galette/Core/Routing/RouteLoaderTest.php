<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core\Routing;

use Galette\Access\Permissions;
use Galette\Core\Plugins;
use Galette\Core\Routing\RouteLoader;
use Galette\Core\SlimApp;
use Galette\Middleware\Authenticate;
use Galette\Tests\GaletteTestCase;

/**
 * Routes loading from attributes tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class RouteLoaderTest extends GaletteTestCase
{
    protected bool $load_plugins = true;

    /**
     * Every route requiring authentication must have an ACL, a known level or
     * permission, or Authenticate throws when the route is called.
     */
    public function testAuthenticatedRoutesHaveAcl(): void
    {
        $authenticate = $this->container->get(Authenticate::class);
        $permissions = $this->container->get(Permissions::class);
        $levels = ['superadmin', 'admin', 'staff', 'groupmanager', 'member'];

        $routes = (new RouteLoader())->collect(GALETTE_ROOT . 'lib/Galette/Controllers', 'Galette\\Controllers');
        $this->assertGreaterThan(200, count($routes));

        $missing = [];
        foreach ($routes as $entry) {
            if (!$entry['route']->requiresAuth) {
                continue;
            }
            try {
                $acl = $authenticate->getAclFor($entry['route']->name);
                if (in_array($acl, $levels, strict: true)) {
                    continue;
                }
                //or permissions, any of them granting access
                foreach (explode('|', $acl) as $permission) {
                    if (!$permissions->has($permission)) {
                        $missing[] = $entry['route']->name . ' (unknown level or permission ' . $permission . ')';
                    }
                }
            } catch (\RuntimeException) {
                $missing[] = $entry['route']->name;
            }
        }

        $this->assertSame([], $missing, 'Routes requiring authentication without ACL');
    }

    /**
     * Routes are registered with their middlewares
     */
    public function testRegisteredRoutes(): void
    {
        $collector = $this->app->getRouteCollector();

        $route = $collector->getNamedRoute('publicMembersList');
        $this->assertSame('/public/members/list[/{option:page|order}/{value:\d+|\w+}]', $route->getPattern());
        $this->assertSame(['GET'], $route->getMethods());

        //route declared on class for an inherited method
        $route = $collector->getNamedRoute('removeTitle');
        $this->assertSame(
            [\Galette\Controllers\Crud\TitlesController::class, 'confirmDelete'],
            $route->getCallable()
        );

        //debug routes are not registered outside debug mode
        $this->expectException(\RuntimeException::class);
        $collector->getNamedRoute('debugPhpinfo');
    }

    /**
     * Dynamic fields routes match the forms the core and active plugins declare, and only them
     */
    public function testDynamicFormsRoutes(): void
    {
        $collector = $this->app->getRouteCollector();
        $resolver = $this->app->getRouteResolver();

        $route = $collector->getNamedRoute('getDynamicFile');
        $this->assertSame(
            '/{form_name:adh|contrib|trans|prefs|plugin1}/{id:\\d+}/file/{fid:\\d+}/{pos:\\d+}/{name}',
            $route->getPattern()
        );

        $results = $resolver->computeRoutingResults('/plugin1/1/file/2/1/thing.png', 'GET');
        $this->assertSame(\Slim\Routing\RoutingResults::FOUND, $results->getRouteStatus());
        $results = $resolver->computeRoutingResults('/plugin2/1/file/2/1/thing.png', 'GET');
        $this->assertSame(\Slim\Routing\RoutingResults::NOT_FOUND, $results->getRouteStatus());
        $results = $resolver->computeRoutingResults('/fields/dynamic/configure/plugin1', 'GET');
        $this->assertSame(\Slim\Routing\RoutingResults::FOUND, $results->getRouteStatus());
        $results = $resolver->computeRoutingResults('/fields/dynamic/configure/adherents', 'GET');
        $this->assertSame(\Slim\Routing\RoutingResults::NOT_FOUND, $results->getRouteStatus());
    }

    /**
     * A plugin root page is not shadowed by the generic plugin information page
     */
    public function testPluginRootRoute(): void
    {
        $resolver = $this->app->getRouteResolver();
        $collector = $this->app->getRouteCollector();

        $results = $resolver->computeRoutingResults('/plugins/plugdb', 'GET');
        $this->assertSame('plugdb_root', $collector->lookupRoute(self::notNull($results->getRouteIdentifier()))->getName());

        $results = $resolver->computeRoutingResults('/plugins/plugin2', 'GET');
        $this->assertSame('pluginInfo', $collector->lookupRoute(self::notNull($results->getRouteIdentifier()))->getName());
    }

    /**
     * Plugins routes come from their controllers attributes, and from their
     * routes file when they have one
     */
    public function testPluginRoutes(): void
    {
        $collector = $this->app->getRouteCollector();

        $route = $collector->getNamedRoute('plugin1_public_page');
        $this->assertSame('/plugins/plugin1/public/page', $route->getPattern());
        $this->assertSame([\GaletteTest1Plugin\Controllers\PublicController::class, 'page'], $route->getCallable());

        $route = $collector->getNamedRoute('plugin1_public_other');
        $this->assertSame('/plugins/plugin1/public/other', $route->getPattern());

        //routes files still get $module_id and $container
        $route = $collector->getNamedRoute('plugin1_legacy_plugin-test1');
        $this->assertSame('/plugins/plugin1/legacy', $route->getPattern());
    }

    /**
     * Plugin fallback routes do not shadow its routes file ones
     */
    public function testPluginFallbackRoute(): void
    {
        $resolver = $this->app->getRouteResolver();
        $collector = $this->app->getRouteCollector();

        $results = $resolver->computeRoutingResults('/plugins/plugin1/legacy', 'GET');
        $this->assertSame(
            'plugin1_legacy_plugin-test1',
            $collector->lookupRoute(self::notNull($results->getRouteIdentifier()))->getName()
        );

        $results = $resolver->computeRoutingResults('/plugins/plugin1/other', 'GET');
        $this->assertSame('plugin1_any_page', $collector->lookupRoute(self::notNull($results->getRouteIdentifier()))->getName());
    }

    /**
     * Cron tasks do not need ajax routes
     */
    public function testCronRoutes(): void
    {
        $app = (new SlimApp(new Plugins()))->getApp();
        (new RouteLoader())->load($app, cron: true);
        $collector = $app->getRouteCollector();

        $this->assertSame('/', $collector->getNamedRoute('slash')->getPattern());
        $this->expectException(\RuntimeException::class);
        $collector->getNamedRoute('ajaxMessages');
    }

    /**
     * Two routes cannot share a name
     */
    public function testDuplicateNames(): void
    {
        $dir = GALETTE_TESTS_PATH . '/fixtures/routes/duplicates';
        require_once $dir . '/First.php';
        require_once $dir . '/Second.php';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Route "same" is declared twice');
        (new RouteLoader())->collect($dir, 'Galette\\Tests\\Fixtures\\Routes\\Duplicates');
    }

    /**
     * A route declared on a class must name its handler
     */
    public function testClassRouteWithoutHandler(): void
    {
        $dir = GALETTE_TESTS_PATH . '/fixtures/routes/nohandler';
        require_once $dir . '/Inherited.php';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must name an existing method as handler');
        (new RouteLoader())->collect($dir, 'Galette\\Tests\\Fixtures\\Routes\\Nohandler');
    }

    /**
     * A route declared on a method cannot name another handler
     */
    public function testMethodRouteWithHandler(): void
    {
        $dir = GALETTE_TESTS_PATH . '/fixtures/routes/methodhandler';
        require_once $dir . '/Named.php';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot name a handler');
        (new RouteLoader())->collect($dir, 'Galette\\Tests\\Fixtures\\Routes\\Methodhandler');
    }
}
