<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Routing;

use Analog\Analog;
use Galette\Core\Logs;
use Slim\App;
use Slim\Interfaces\RouteCollectorInterface;
use Slim\Routing\Dispatcher;
use Throwable;

use function Safe\mkdir;
use function Safe\rename;
use function Safe\unlink;

/**
 * Keeps the data routes are dispatched with in cache directory
 *
 * Slim computes it again on every request from all registered routes. It can
 * read it from a file, but that file only maps patterns to routes identifiers,
 * which are the order routes were registered in: used with another set of
 * routes - a plugin turned on or off, a route registered on a condition - it
 * silently runs another route than the requested one.
 *
 * The cache file is therefore named after registered routes: another set of
 * routes gets another file, and nothing has to be invalidated. It must be
 * enabled once every route is registered.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class RouteCache
{
    /** Directory holding cache files, in cache directory */
    public const string DIRECTORY = 'routes';

    private string $cache_dir;

    /**
     * Default constructor
     *
     * @param ?string $cache_dir Directory to write cache files to;
     *                           by default, the one in GALETTE_CACHE_DIR
     */
    public function __construct(?string $cache_dir = null)
    {
        $this->cache_dir = rtrim(
            $cache_dir ?? rtrim(GALETTE_CACHE_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::DIRECTORY,
            DIRECTORY_SEPARATOR
        );
    }

    /**
     * Have routes of an application dispatched from cache
     *
     * Routes registered afterwards would not be known to the cache.
     * When the cache cannot be written, routes are dispatched as without it.
     *
     * @param App<\DI\Container> $app Slim application, all its routes registered
     *
     * @return bool Whether cache is used
     */
    public function enable(App $app): bool
    {
        $collector = $app->getRouteCollector();
        $file = $this->getCacheFile($collector);

        try {
            if (!is_file($file)) {
                $this->write($file, $collector);
            }
            $collector->setCacheFile($file);
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to cache routes', Analog::WARNING);
            return false;
        }
        return true;
    }

    /**
     * Get the cache file of registered routes
     *
     * @param RouteCollectorInterface $collector Routes collector
     */
    public function getCacheFile(RouteCollectorInterface $collector): string
    {
        //everything dispatch data is built from
        $hash = hash_init('xxh128');
        hash_update($hash, $collector->getBasePath());
        foreach ($collector->getRoutes() as $route) {
            hash_update(
                $hash,
                "\n" . $route->getIdentifier() . ' ' . implode(',', $route->getMethods()) . ' ' . $route->getPattern()
            );
        }
        return $this->cache_dir . DIRECTORY_SEPARATOR . hash_final($hash) . '.php';
    }

    /**
     * Have a cache file written
     *
     * Slim writes it in place when it builds its dispatcher, for a concurrent
     * request to read half-written: it is written aside, then renamed. It is
     * written from a copy of the collector, for a failure not to leave the
     * application's one on a partial file.
     *
     * @param string                  $file      Cache file
     * @param RouteCollectorInterface $collector Routes collector
     */
    private function write(string $file, RouteCollectorInterface $collector): void
    {
        if (!is_dir($this->cache_dir)) {
            try {
                mkdir($this->cache_dir, 0o755, recursive: true);
            } catch (Throwable $e) {
                //another request may have created it in between
                if (!is_dir($this->cache_dir)) {
                    throw $e;
                }
            }
        }

        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        try {
            $copy = clone $collector;
            $copy->setCacheFile($tmp);
            //the dispatcher is built, and the file written, the first time a route is looked for
            (new Dispatcher($copy))->dispatch('GET', '/');
            rename($tmp, $file);
        } finally {
            if (file_exists($tmp)) {
                unlink($tmp);
            }
        }
    }
}
