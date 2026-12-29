<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use function Safe\realpath;

/**
 * Public files the administrator adds to an instance: stylesheets, tracking
 * script, and the images or fonts they use
 *
 * They are part of the configuration, in config/local/, and are served by
 * Galette since that directory is not exposed by the web server.
 *
 * A stylesheet applies to every theme (galette_local.css), or to the one its
 * name tells (galette_local.classic.css), which is then loaded after.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class LocalFiles
{
    /** Directory of local files, in the configuration one */
    public const string DIRECTORY = 'local/';

    /** Stylesheet added to every page */
    public const string STYLESHEET = 'galette_local.css';

    /** Stylesheet added to every page, when printed */
    public const string PRINT_STYLESHEET = 'galette_print_local.css';

    /** Script added to every page */
    public const string TRACKING_SCRIPT = 'tracking.js';

    /**
     * Types of files that can be served, by extension. Nothing else is.
     *
     * @var array<string, string>
     */
    private const array TYPES = [
        'css'   => 'text/css',
        'gif'   => 'image/gif',
        'ico'   => 'image/x-icon',
        'jpeg'  => 'image/jpeg',
        'jpg'   => 'image/jpeg',
        'js'    => 'text/javascript',
        'png'   => 'image/png',
        'svg'   => 'image/svg+xml',
        'webp'  => 'image/webp',
        'woff'  => 'font/woff',
        'woff2' => 'font/woff2',
    ];

    /**
     * Get the type of a file; null if such a file is not to be served
     *
     * @param string $file File name
     */
    public static function getMimeType(string $file): ?string
    {
        return self::TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;
    }

    /**
     * Get filesystem path of a local file; null if it does not exist, or is not to be served
     *
     * @param string $file File path, relative to the local files directory
     */
    public static function getPath(string $file): ?string
    {
        //no hidden file, no parent directory
        if (self::getMimeType($file) === null || str_contains($file, "\0") || str_contains('/' . $file, '/.')) {
            return null;
        }

        $directory = GALETTE_CONFIG_PATH . self::DIRECTORY;
        if (!is_file($directory . $file)) {
            return null;
        }

        //the configuration directory holds secrets: a link must not lead there
        $path = realpath($directory . $file);
        return str_starts_with($path, realpath($directory) . DIRECTORY_SEPARATOR) && self::getMimeType($path) !== null
            ? $path
            : null;
    }

    /**
     * Get name of a stylesheet for one theme only
     *
     * @param string $stylesheet One of the stylesheet constants
     * @param string $theme      Theme name
     */
    public static function themeStylesheet(string $stylesheet, string $theme): string
    {
        return basename($stylesheet, '.css') . '.' . $theme . '.css';
    }

    /**
     * Get existing stylesheets for the current theme, in the order they must be loaded
     *
     * @return array<array{file: string, version: string, print: bool}>
     */
    public static function getStylesheets(): array
    {
        $stylesheets = [];
        foreach ([self::STYLESHEET, self::PRINT_STYLESHEET] as $name) {
            foreach ([$name, self::themeStylesheet($name, Themes::current())] as $file) {
                $stylesheet = self::describe($file);
                if ($stylesheet !== null) {
                    $stylesheets[] = $stylesheet + ['print' => $name === self::PRINT_STYLESHEET];
                }
            }
        }
        return $stylesheets;
    }

    /**
     * Get the tracking script; null if there is none
     *
     * @return ?array{file: string, version: string}
     */
    public static function getTrackingScript(): ?array
    {
        return self::describe(self::TRACKING_SCRIPT);
    }

    /**
     * Get what is needed to link to a file; null if it cannot be served
     *
     * @param string $file File name
     *
     * @return ?array{file: string, version: string} The version is to be added to the address of the file
     */
    private static function describe(string $file): ?array
    {
        $path = self::getPath($file);
        return $path === null ? null : ['file' => $file, 'version' => Assets::version($path)];
    }
}
