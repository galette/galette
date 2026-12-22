<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use function Safe\preg_match;

/**
 * Themes: public files and templates layers
 *
 * A theme is made of public files (stylesheets, scripts, images) in
 * webroot/themes/<name>/, and may override some templates in
 * templates/<name>/, of the core as of plugins.
 * Anything a theme does not provide is taken from the base one.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class Themes
{
    /** Theme providing every file other themes do not */
    public const string BASE = 'default';

    /**
     * Current theme name
     *
     * It is chosen when Galette boots, from preferences; the base theme is
     * used while Galette is installed or updated.
     */
    public static function current(): string
    {
        if (defined('GALETTE_THEME')) {
            return self::sanitize(basename((string)GALETTE_THEME));
        }
        return self::BASE;
    }

    /**
     * Get a valid theme name; the base one if the name is not valid
     *
     * @param ?string $theme Theme name
     */
    public static function sanitize(?string $theme): string
    {
        if ($theme === null || !preg_match('/^[a-z0-9_-]+$/i', $theme)) {
            return self::BASE;
        }
        return $theme;
    }

    /**
     * Get name of the theme providing a public file: the requested theme
     * if it has the file, the base one otherwise
     *
     * @param string  $asset    File path, relative to the theme directory (images/favicon.png)
     * @param ?string $theme    Theme name, current one if null
     * @param bool    $fallback Use the base theme file if the theme has none
     */
    private static function assetTheme(string $asset, ?string $theme, bool $fallback): string
    {
        $theme = self::sanitize($theme ?? self::current());
        if ($fallback && $theme !== self::BASE && !file_exists(GALETTE_THEMES_PATH . $theme . '/' . $asset)) {
            return self::BASE;
        }
        return $theme;
    }

    /**
     * Get filesystem path of a theme public file, with the base theme as a fallback
     *
     * The path is returned even if the file does not exist in the base theme either.
     *
     * @param string  $asset    File path, relative to the theme directory (images/favicon.png)
     * @param ?string $theme    Theme name, current one if null
     * @param bool    $fallback Use the base theme file if the theme has none; not for
     *                          files the administrator adds to a theme (galette_local.css)
     */
    public static function assetPath(string $asset, ?string $theme = null, bool $fallback = true): string
    {
        $asset = ltrim($asset, '/');
        return GALETTE_THEMES_PATH . self::assetTheme($asset, $theme, $fallback) . '/' . $asset;
    }

    /**
     * Get path of a theme public file, relative to Galette base URL,
     * with the base theme as a fallback
     *
     * @param string  $asset    File path, relative to the theme directory (images/favicon.png)
     * @param ?string $theme    Theme name, current one if null
     * @param bool    $fallback Use the base theme file if the theme has none; not for
     *                          files the administrator adds to a theme (galette_local.css)
     */
    public static function assetUrl(string $asset, ?string $theme = null, bool $fallback = true): string
    {
        $asset = ltrim($asset, '/');
        return 'themes/' . self::assetTheme($asset, $theme, $fallback) . '/' . $asset;
    }

    /**
     * Does a theme public file exist, in the theme or in the base one?
     *
     * @param string  $asset    File path, relative to the theme directory (images/favicon.png)
     * @param ?string $theme    Theme name, current one if null
     * @param bool    $fallback Use the base theme file if the theme has none; not for
     *                          files the administrator adds to a theme (galette_local.css)
     */
    public static function hasAsset(string $asset, ?string $theme = null, bool $fallback = true): bool
    {
        return file_exists(self::assetPath($asset, $theme, $fallback));
    }

    /**
     * Get templates directories, by priority: the theme one if it exists,
     * then the base one
     *
     * Works for the core and for plugins, which both have their base templates
     * in a templates/default/ directory. The base theme adds no directory:
     * a configured core directory (GALETTE_TPL_THEME_DIR) stays the only one.
     *
     * @param string  $base_dir Base templates directory (.../templates/default)
     * @param ?string $theme    Theme name, current one if null
     *
     * @return string[]
     */
    public static function templatesPaths(string $base_dir, ?string $theme = null): array
    {
        $base_dir = rtrim($base_dir, '/');
        $theme = self::sanitize($theme ?? self::current());

        $paths = [];
        $theme_dir = dirname($base_dir) . '/' . $theme;
        if ($theme !== self::BASE && $theme !== basename($base_dir) && is_dir($theme_dir)) {
            $paths[] = $theme_dir;
        }
        if (is_dir($base_dir)) {
            $paths[] = $base_dir;
        }
        return $paths;
    }
}
