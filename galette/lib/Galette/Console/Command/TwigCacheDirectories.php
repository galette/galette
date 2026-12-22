<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use Symfony\Component\Console\Exception\InvalidOptionException;

use function Safe\glob;
use function Safe\realpath;

/**
 * Directories used to extract strings from Twig templates, for the core or a plugin
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
trait TwigCacheDirectories
{
    /** Directory, below the compiled templates one, of templates overridden by themes */
    private const string OVERRIDES_CACHE_DIRECTORY = '_themes';

    /**
     * Get templates directory
     *
     * @param ?string $plugin Plugin directory name, null for the core
     */
    protected function getTemplatesDirectory(?string $plugin): string
    {
        $directory_path = sprintf(
            '%s/../../../../templates/default',
            __DIR__,
        );
        if ($plugin) {
            $directory_path = sprintf(
                '%s/../../../../plugins/%s/templates/default',
                __DIR__,
                $plugin
            );
        }

        $directory = realpath($directory_path);
        if (!is_dir($directory) || !is_readable($directory)) {
            throw new InvalidOptionException(
                sprintf('Unable to read templates directory "%s"', $directory_path)
            );
        }

        return $directory;
    }

    /**
     * Get directories of templates overridden by themes, next to the base one
     *
     * @param ?string $plugin Plugin directory name, null for the core
     *
     * @return array<string, string> Directories, indexed by theme name
     */
    protected function getOverridesDirectories(?string $plugin): array
    {
        $base = $this->getTemplatesDirectory($plugin);
        $directories = [];
        foreach (glob(dirname($base) . '/*', GLOB_ONLYDIR) as $entry) {
            //theme name is the entry one, a link may point to any directory
            $theme = basename($entry);
            $directory = realpath($entry);
            if ($directory === $base || !is_readable($directory)) {
                continue;
            }
            //an empty override directory changes nothing
            if (!$this->hasTemplatesFiles($directory)) {
                continue;
            }
            $directories[$theme] = $directory;
        }
        ksort($directories);
        return $directories;
    }

    /**
     * Get directory where templates overridden by a theme are compiled,
     * relative to the compiled templates directory
     *
     * @param string $theme Theme name
     */
    protected function getOverridesCacheSubdirectory(string $theme): string
    {
        return self::OVERRIDES_CACHE_DIRECTORY . '/' . $theme;
    }

    /**
     * Does a directory contain templates files?
     *
     * @param string $directory Directory path
     */
    protected function hasTemplatesFiles(string $directory): bool
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if ($file->isFile()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get directory where templates are compiled
     *
     * @param ?string $plugin Plugin directory name, null for the core
     */
    protected function getCacheDirectory(?string $plugin): string
    {
        $cache_dir_path = sprintf(
            '%s/../../../../..',
            __DIR__,
        );
        if ($plugin) {
            $cache_dir_path = sprintf(
                '%s/../../../../plugins/%s',
                __DIR__,
                $plugin
            );
        }

        $cache_dir = realpath($cache_dir_path);
        if (!is_dir($cache_dir) || !is_readable($cache_dir)) {
            throw new InvalidOptionException(
                sprintf('Unable to read cache directory "%s"', $cache_dir_path)
            );
        }

        return $cache_dir . '/tempcache';
    }
}
