<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;
use Safe\Exceptions\FilesystemException;
use Safe\Exceptions\JsonException;

use function Safe\file_get_contents;
use function Safe\json_decode;
use function Safe\preg_match;
use function Safe\scandir;

/**
 * Themes: public files and templates layers
 *
 * A theme is made of public files (stylesheets, scripts, images) in
 * webroot/themes/<name>/, and may override some templates in
 * templates/<name>/, of the core as of plugins.
 * Any public file a theme does not provide is taken from the base one, and any
 * template from templates/default/, which belongs to no theme.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class Themes
{
    /** Theme providing every file other themes do not */
    public const string BASE = 'classic';

    /** Theme of new instances, and of pages displayed without preferences */
    public const string DEFAULT = 'biscuit';

    /** Directory of base templates, whatever the theme is */
    public const string TEMPLATES_BASE = 'default';

    /** Name of the base theme before Galette 2.0; its directory may remain after an update */
    public const string LEGACY = 'default';

    /** Directory, next to themes ones, of files the administrator adds whatever the theme is */
    public const string LOCAL = 'local';

    /** Picture of a theme, displayed where it is chosen */
    public const string PREVIEW = 'images/preview.svg';

    /** Script the administrator may add to every page */
    public const string TRACKING_SCRIPT = 'tracking.js';

    /** Session key holding the theme an administrator previews */
    public const string SESSION_PREVIEW = 'theme_preview';

    /** Form field asking for a preview: the theme to display */
    public const string PREVIEW_FIELD = 'preview_theme';

    /** Theme displayed instead of the one of the instance */
    private static ?string $preview = null;

    /**
     * Current theme name
     *
     * It is chosen when Galette boots, from preferences; the base theme is
     * used while Galette is installed or updated. An administrator may preview
     * another one, for their session only.
     */
    public static function current(): string
    {
        return self::$preview ?? self::ofInstance();
    }

    /**
     * Name of the theme of the instance, whatever is previewed
     */
    private static function ofInstance(): string
    {
        if (defined('GALETTE_THEME')) {
            return self::sanitize(basename((string)GALETTE_THEME));
        }
        return self::BASE;
    }

    /**
     * Display a theme instead of the one of the instance
     *
     * To be called before the view is built, which holds the templates of the
     * current theme. A theme that cannot be used, or that is the one of the
     * instance, is not a preview.
     *
     * @param mixed $theme Theme name, as found in session; null for no preview
     */
    public static function setPreview(mixed $theme): void
    {
        self::$preview = is_string($theme) && self::exists($theme) && $theme !== self::ofInstance() ? $theme : null;
    }

    /**
     * Get displayed name of the previewed theme, null if there is none
     */
    public static function getPreviewLabel(): ?string
    {
        return self::$preview !== null ? self::getLabel(self::$preview) : null;
    }

    /**
     * Get a valid theme name; the base one if the name is not valid
     *
     * @param ?string $theme Theme name
     */
    public static function sanitize(?string $theme): string
    {
        if ($theme === null || $theme === self::LEGACY || !preg_match('/^[a-z0-9_-]+$/iD', $theme)) {
            return self::BASE;
        }
        return $theme;
    }

    /**
     * Can that theme be used?
     *
     * The base theme always can; any other one needs a manifest (theme.json),
     * or at least its stylesheet.
     *
     * @param string $theme Theme name
     */
    public static function exists(string $theme): bool
    {
        if ($theme === self::BASE) {
            return true;
        }
        if (self::sanitize($theme) !== $theme) {
            return false;
        }
        $path = GALETTE_THEMES_PATH . $theme . '/';
        return file_exists($path . 'theme.json') || file_exists($path . 'ui/semantic.min.css');
    }

    /**
     * Get the theme to use: the requested one, or the base one if it cannot be used
     *
     * @param ?string $theme Theme name
     */
    public static function resolve(?string $theme): string
    {
        return $theme !== null && self::exists($theme) ? $theme : self::BASE;
    }

    /**
     * Get themes that can be used
     *
     * @return array<string, string> Displayed names, indexed by theme name; base theme first
     */
    public static function getList(): array
    {
        $themes = [];
        foreach (scandir(GALETTE_THEMES_PATH) as $entry) {
            if ($entry !== self::BASE && self::exists($entry)) {
                $themes[$entry] = self::getLabel($entry);
            }
        }
        asort($themes);
        return [self::BASE => self::getLabel(self::BASE)] + $themes;
    }

    /**
     * Get displayed name of a theme: from its manifest, or from its directory name
     *
     * @param string $theme Theme name
     */
    private static function getLabel(string $theme): string
    {
        if ($theme === self::BASE) {
            //TRANS: name of a theme, the historical look of Galette
            return _T("Classic");
        }

        $manifest = GALETTE_THEMES_PATH . $theme . '/theme.json';
        if (file_exists($manifest)) {
            try {
                $content = json_decode(file_get_contents($manifest), associative: true);
                if (is_array($content) && is_string($content['name'] ?? null) && trim($content['name']) !== '') {
                    return trim($content['name']);
                }
            } catch (FilesystemException | JsonException $e) {
                Logs::exception($e, sprintf('Manifest of theme %1$s cannot be read', $theme), Analog::WARNING);
            }
        }
        return ucfirst($theme);
    }

    /**
     * Get path of the script the administrator adds to every page, relative to Galette base URL
     *
     * It does not depend on the theme, and is looked for in themes/local/. It used
     * to be in the theme directory, where it is still found. As the theme does not
     * matter, the base theme and former default one directories are looked up too:
     * this is not the fallback of theme files.
     *
     * @return ?string null if there is none
     */
    public static function trackingScriptUrl(): ?string
    {
        foreach (array_unique([self::LOCAL, self::current(), self::BASE, self::LEGACY]) as $directory) {
            $script = $directory . '/' . self::TRACKING_SCRIPT;
            if (file_exists(GALETTE_THEMES_PATH . $script)) {
                return 'themes/' . $script;
            }
        }
        return null;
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
     * It ends with the version of the file: browsers load it again once changed.
     *
     * @param string  $asset    File path, relative to the theme directory (images/favicon.png)
     * @param ?string $theme    Theme name, current one if null
     * @param bool    $fallback Use the base theme file if the theme has none; not for
     *                          files the administrator adds to a theme (galette_local.css)
     */
    public static function assetUrl(string $asset, ?string $theme = null, bool $fallback = true): string
    {
        $asset = ltrim($asset, '/');
        return 'themes/' . self::assetTheme($asset, $theme, $fallback) . '/' . $asset
            . Assets::version(self::assetPath($asset, $theme, $fallback));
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
     * Get links to the stylesheets, light or dark as the device is
     *
     * For pages displayed while the database may be missing: there is no choice
     * from a member to follow.
     *
     * @param string  $path  Base path, with an ending /
     * @param bool    $rtl   Right to left language
     * @param ?string $theme Theme name, current one if null
     */
    public static function stylesheetLinks(string $path, bool $rtl, ?string $theme = null): string
    {
        $suffix = ($rtl ? '.rtl' : '') . '.min.css';
        $light = 'ui/semantic' . $suffix;
        $dark = 'ui/semantic.dark' . $suffix;
        $link = static fn(string $asset, string $media): string
            => '        <link rel="stylesheet" type="text/css" href="' . $path . self::assetUrl($asset, $theme) . '"' . $media . '/>';

        //a theme without a dark stylesheet keeps its light one
        if (!self::hasAsset($dark, $theme, fallback: false)) {
            return $link($light, '');
        }
        return $link($light, ' media="(prefers-color-scheme: light)"') . "\n"
            . $link($dark, ' media="(prefers-color-scheme: dark)"');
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
