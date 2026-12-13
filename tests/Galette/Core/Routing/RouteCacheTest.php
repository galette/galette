<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core\Routing;

use Analog\Analog;
use Analog\Handler\LevelName;
use Analog\Handler\Variable;
use DI\Bridge\Slim\Bridge;
use DI\Container;
use Galette\Core\Routing\RouteCache;
use PHPUnit\Framework\TestCase;
use Slim\App;

use function Safe\chmod;
use function Safe\glob;
use function Safe\mkdir;
use function Safe\rmdir;
use function Safe\touch;
use function Safe\unlink;

/**
 * Routes cache tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class RouteCacheTest extends TestCase
{
    private string $dir;

    /**
     * Set up a cache directory
     */
    public function setUp(): void
    {
        $this->dir = GALETTE_DATA_PATH . 'routecache-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0o755, recursive: true);

        //logs where tests read them, whichever test ran before
        global $galette_log_var;
        $galette_log_var = null;
        Analog::handler(LevelName::init(Variable::init($galette_log_var)));
    }

    /**
     * Remove the cache directory
     */
    public function tearDown(): void
    {
        foreach (glob($this->dir . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /**
     * Get an application
     *
     * @param array<string, string> $routes Patterns, per route name; registered in that order
     *
     * @return App<Container>
     */
    private function getApp(array $routes): App
    {
        $app = Bridge::create();
        foreach ($routes as $name => $pattern) {
            $app->get($pattern, static fn() => null)->setName($name);
        }
        return $app;
    }

    /**
     * Get the name of the route a path is dispatched to
     *
     * @param App<Container> $app  Application
     * @param string         $path Requested path
     */
    private function dispatch(App $app, string $path): ?string
    {
        $results = $app->getRouteResolver()->computeRoutingResults($path, 'GET');
        $identifier = $results->getRouteIdentifier();
        return $identifier === null ? null : $app->getRouteCollector()->lookupRoute($identifier)->getName();
    }

    /**
     * Routes are dispatched from cache as they are without it
     */
    public function testDispatch(): void
    {
        $routes = ['members' => '/members', 'member' => '/member/{id:\d+}', 'plugin' => '/plugins/{name}'];
        $cache = new RouteCache($this->dir);

        //first application writes the cache, second one reads it
        foreach (['written', 'read'] as $pass) {
            $app = $this->getApp($routes);
            $this->assertTrue($cache->enable($app), $pass);
            $this->assertSame($cache->getCacheFile($app->getRouteCollector()), $app->getRouteCollector()->getCacheFile());
            $this->assertSame('members', $this->dispatch($app, '/members'), $pass);
            $this->assertSame('member', $this->dispatch($app, '/member/12'), $pass);
            $this->assertSame('plugin', $this->dispatch($app, '/plugins/maps'), $pass);
            $this->assertNull($this->dispatch($app, '/member/twelve'), $pass);
            $this->assertCount(1, glob($this->dir . '/*.php'));
            $this->assertSame([], glob($this->dir . '/*.tmp'));
        }
    }

    /**
     * Another set of routes never reads the cache of the previous one
     */
    public function testRoutesChange(): void
    {
        $cache = new RouteCache($this->dir);

        $app = $this->getApp(['first' => '/first', 'second' => '/second', 'third' => '/third']);
        $cache->enable($app);
        $this->assertSame('second', $this->dispatch($app, '/second'));

        //a route less, as when a plugin is turned off: identifiers shift
        $app = $this->getApp(['first' => '/first', 'third' => '/third']);
        $cache->enable($app);
        $this->assertSame('third', $this->dispatch($app, '/third'));
        $this->assertNull($this->dispatch($app, '/second'));

        //same patterns, registered in another order
        $app = $this->getApp(['third' => '/third', 'first' => '/first']);
        $cache->enable($app);
        $this->assertSame('third', $this->dispatch($app, '/third'));
        $this->assertSame('first', $this->dispatch($app, '/first'));

        //same routes, served from another base path
        $app = $this->getApp(['third' => '/third', 'first' => '/first']);
        $app->setBasePath('/galette');
        $cache->enable($app);
        $this->assertSame('first', $this->dispatch($app, '/galette/first'));

        $this->assertCount(4, glob($this->dir . '/*.php'));
    }

    /**
     * Routes are dispatched even though the cache cannot be written
     */
    public function testUnwritableCache(): void
    {
        //a file where the cache directory is expected
        touch($this->dir . '/file');
        $cache = new RouteCache($this->dir . '/file');

        $app = $this->getApp(['first' => '/first']);
        $this->assertFalse($cache->enable($app));
        $this->assertNull($app->getRouteCollector()->getCacheFile());
        $this->assertSame('first', $this->dispatch($app, '/first'));

        //reported; drained, for next tests not to find it
        global $galette_log_var;
        $this->assertStringContainsString('WARNING - Unable to cache routes', (string)$galette_log_var);
        $galette_log_var = null;
    }

    /**
     * A cache that fails once written leaves routes dispatched as without it
     */
    public function testFailedWrite(): void
    {
        $cache = new RouteCache($this->dir);
        $app = $this->getApp(['first' => '/first']);

        //a directory where the cache file is expected: written aside, it cannot be renamed
        $file = $cache->getCacheFile($app->getRouteCollector());
        mkdir($file);
        try {
            $this->assertFalse($cache->enable($app));
            $this->assertNull($app->getRouteCollector()->getCacheFile());
            $this->assertSame('first', $this->dispatch($app, '/first'));
            $this->assertSame([], glob($this->dir . '/*.tmp'));
        } finally {
            rmdir($file);
        }

        //reported; drained, for next tests not to find it
        global $galette_log_var;
        $this->assertStringContainsString('WARNING - Unable to cache routes', (string)$galette_log_var);
        $galette_log_var = null;
    }

    /**
     * A cache that cannot be read leaves routes dispatched as without it
     */
    public function testUnreadableCache(): void
    {
        $cache = new RouteCache($this->dir);
        $app = $this->getApp(['first' => '/first']);

        $file = $cache->getCacheFile($app->getRouteCollector());
        touch($file);
        chmod($file, 0o000);
        if (is_readable($file)) {
            $this->markTestSkipped('Files are readable whatever their permissions');
        }

        $this->assertFalse($cache->enable($app));
        $this->assertNull($app->getRouteCollector()->getCacheFile());
        $this->assertSame('first', $this->dispatch($app, '/first'));

        //reported; drained, for next tests not to find it
        global $galette_log_var;
        $this->assertStringContainsString('WARNING - Unable to cache routes', (string)$galette_log_var);
        $galette_log_var = null;
    }
}
