<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\Assets;
use Galette\Core\Themes;
use Galette\Tests\BaseGaletteTestCase;

use function Safe\file_put_contents;
use function Safe\mkdir;
use function Safe\rmdir;
use function Safe\unlink;

/**
 * Themes tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ThemesTest extends BaseGaletteTestCase
{
    /** @var string[] Directories to remove, deepest first */
    private array $created = [];

    /**
     * Remove created files and directories
     */
    public function tearDown(): void
    {
        foreach ($this->created as $path) {
            if (is_dir($path)) {
                rmdir($path);
            } elseif (file_exists($path)) {
                unlink($path);
            }
        }
        $this->created = [];
        Themes::setPreview(theme: null);
        parent::tearDown();
    }

    /**
     * Create a file, and the missing directories leading to it
     *
     * @param string $base Existing directory
     * @param string $path File path, relative to base directory
     */
    private function createFile(string $base, string $path): string
    {
        $dirs = [];
        $dir = $base;
        foreach (explode('/', dirname($path)) as $part) {
            $dir .= '/' . $part;
            if (!is_dir($dir)) {
                mkdir($dir);
                $dirs[] = $dir;
            }
        }
        $file = $base . '/' . $path;
        file_put_contents($file, 'test');
        $this->created = array_merge([$file], array_reverse($dirs), $this->created);
        return $file;
    }

    /**
     * Test current theme and names validation
     */
    public function testCurrentAndSanitize(): void
    {
        //tests run with the base theme
        $this->assertSame(Themes::BASE, Themes::current());

        $this->assertSame('biscuit', Themes::sanitize('biscuit'));
        $this->assertSame('my-theme_2', Themes::sanitize('my-theme_2'));
        $this->assertSame(Themes::BASE, Themes::sanitize(theme: null));
        $this->assertSame(Themes::BASE, Themes::sanitize(''));
        $this->assertSame(Themes::BASE, Themes::sanitize('../default'));
        $this->assertSame(Themes::BASE, Themes::sanitize('a/b'));
        $this->assertSame(Themes::BASE, Themes::sanitize("biscuit\n"));
        //former name of the base theme
        $this->assertSame(Themes::BASE, Themes::sanitize('default'));
    }

    /**
     * Test a previewed theme takes over the one of the instance, when it can be used
     */
    public function testPreview(): void
    {
        $this->assertNull(Themes::getPreviewLabel());

        Themes::setPreview(Themes::DEFAULT);
        $this->assertSame(Themes::DEFAULT, Themes::current());
        $this->assertSame('Biscuit', Themes::getPreviewLabel());

        //neither the theme of the instance, nor what is not a theme, are previews
        foreach ([Themes::BASE, 'unknown', '../biscuit', '', ['biscuit'], null] as $theme) {
            Themes::setPreview(Themes::DEFAULT);
            Themes::setPreview($theme);
            $this->assertSame(Themes::BASE, Themes::current());
            $this->assertNull(Themes::getPreviewLabel());
        }
    }

    /**
     * Test which themes can be used
     */
    public function testExistsAndList(): void
    {
        $themes_path = rtrim(GALETTE_THEMES_PATH, '/');
        $manifest = 'test_m' . uniqid();
        $style = 'test_s' . uniqid();
        $broken = 'test_b' . uniqid();
        $none = 'test_n' . uniqid();
        file_put_contents($this->createFile($themes_path, $manifest . '/theme.json'), '{"name": "My theme"}');
        $this->createFile($themes_path, $style . '/ui/semantic.min.css');
        file_put_contents($this->createFile($themes_path, $broken . '/theme.json'), '{');
        $this->createFile($themes_path, $none . '/images/favicon.png');

        $list = Themes::getList();
        $this->assertSame(Themes::BASE, array_key_first($list));
        $this->assertSame('Classic', $list[Themes::BASE]);
        $this->assertSame('My theme', $list[$manifest]);
        $this->assertSame(ucfirst($style), $list[$style]);
        $this->assertSame(ucfirst($broken), $list[$broken]);
        $this->assertArrayNotHasKey($none, $list);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Manifest of theme ' . $broken . ' cannot be read');

        foreach ([Themes::BASE, $manifest, $style] as $theme) {
            $this->assertTrue(Themes::exists($theme));
            $this->assertSame($theme, Themes::resolve($theme));
        }
        foreach ([$none, '', '../' . $style, 'unknown'] as $theme) {
            $this->assertFalse(Themes::exists($theme));
            $this->assertSame(Themes::BASE, Themes::resolve($theme));
        }
        $this->assertSame(Themes::BASE, Themes::resolve(theme: null));
    }

    /**
     * Test files of the former default theme, left by an update, do not make a theme
     */
    public function testLegacyDirectory(): void
    {
        if (!file_exists(GALETTE_THEMES_PATH . 'default/ui/semantic.min.css')) {
            $this->createFile(rtrim(GALETTE_THEMES_PATH, '/'), 'default/ui/semantic.min.css');
        }
        $this->assertFalse(Themes::exists('default'));
        $this->assertArrayNotHasKey('default', Themes::getList());
        $this->assertSame(Themes::BASE, Themes::resolve('default'));
    }

    /**
     * Test the tracking script is looked for in the common directory, then in former ones
     */
    public function testTrackingScript(): void
    {
        $themes_path = rtrim(GALETTE_THEMES_PATH, '/');
        $this->assertNull(Themes::trackingScriptUrl());
        $this->createFile($themes_path, 'default/tracking.js');
        $this->assertSame('themes/default/tracking.js', Themes::trackingScriptUrl());
        $this->createFile($themes_path, 'classic/tracking.js');
        $this->assertSame('themes/classic/tracking.js', Themes::trackingScriptUrl());
        $this->createFile($themes_path, 'local/tracking.js');
        $this->assertSame('themes/local/tracking.js', Themes::trackingScriptUrl());
    }

    /**
     * Check address of a theme file, which ends with its version
     *
     * @param string $expected File path, from the themes directory
     * @param string $url      Address
     */
    private function assertAssetUrl(string $expected, string $url): void
    {
        $this->assertSame('themes/' . $expected . Assets::version(GALETTE_THEMES_PATH . $expected), $url);
    }

    /**
     * Test public files of the base theme
     */
    public function testBaseAsset(): void
    {
        $this->assertAssetUrl('classic/images/favicon.png', Themes::assetUrl('images/favicon.png'));
        $this->assertAssetUrl('classic/images/favicon.png', Themes::assetUrl('/images/favicon.png'));
        $this->assertSame(
            GALETTE_THEMES_PATH . 'classic/images/favicon.png',
            Themes::assetPath('images/favicon.png')
        );
        $this->assertTrue(Themes::hasAsset('images/favicon.png'));
        $this->assertFalse(Themes::hasAsset('galette_local_' . uniqid() . '.css'));
    }

    /**
     * Test public files missing from a theme are taken from the base one,
     * and the ones it has are taken from it
     */
    public function testAssetFallback(): void
    {
        $theme = 'test_' . uniqid();

        //theme without any directory
        $this->assertAssetUrl('classic/images/favicon.png', Themes::assetUrl('images/favicon.png', $theme));
        $this->assertSame(
            GALETTE_THEMES_PATH . 'classic/images/default.png',
            Themes::assetPath('images/default.png', $theme)
        );

        //theme with its own favicon only
        $file = $this->createFile(rtrim(GALETTE_THEMES_PATH, '/'), $theme . '/images/favicon.png');
        $this->assertAssetUrl("$theme/images/favicon.png", Themes::assetUrl('images/favicon.png', $theme));
        $this->assertSame($file, Themes::assetPath('images/favicon.png', $theme));
        $this->assertAssetUrl('classic/images/default.png', Themes::assetUrl('images/default.png', $theme));

        //an invalid name is the base theme
        $this->assertAssetUrl('classic/images/favicon.png', Themes::assetUrl('images/favicon.png', '../' . $theme));

        //files added by the administrator are not taken from the base theme
        $local = $this->createFile(rtrim(GALETTE_THEMES_PATH, '/'), 'classic/galette_local.css');
        $this->assertTrue(Themes::hasAsset('galette_local.css', $theme));
        $this->assertFalse(Themes::hasAsset('galette_local.css', $theme, fallback: false));
        $this->assertAssetUrl("$theme/galette_local.css", Themes::assetUrl('galette_local.css', $theme, fallback: false));
        $this->assertTrue(Themes::hasAsset('galette_local.css', Themes::BASE, fallback: false));
        $this->assertSame($local, Themes::assetPath('galette_local.css', Themes::BASE, fallback: false));
    }

    /**
     * Test templates directories chain
     */
    public function testTemplatesPaths(): void
    {
        $root = sys_get_temp_dir() . '/galette-themes-' . uniqid();
        mkdir($root);
        $this->created[] = $root;
        $base_file = $this->createFile($root, 'templates/default/page.html.twig');
        $base = dirname($base_file);

        //no theme directory: base only, trailing slash or not
        $this->assertSame([$base], Themes::templatesPaths($base . '/', 'biscuit'));
        $this->assertSame([$base], Themes::templatesPaths($base, Themes::BASE));
        $this->assertSame([$base], Themes::templatesPaths($base));

        //theme directory first
        $override = dirname($this->createFile($root, 'templates/biscuit/page.html.twig'));
        $this->assertSame([$override, $base], Themes::templatesPaths($base, 'biscuit'));
        $this->assertSame([$base], Themes::templatesPaths($base, 'other'));
        $this->assertSame([$base], Themes::templatesPaths($base, '../templates/biscuit'));

        //a configured core directory, other than the base one, stays the only one with the base theme
        $custom = dirname($this->createFile($root, 'templates/custom/page.html.twig'));
        $this->assertSame([$custom], Themes::templatesPaths($custom, Themes::BASE));
        $this->assertSame([$override, $custom], Themes::templatesPaths($custom, 'biscuit'));

        //no base directory
        $this->assertSame([], Themes::templatesPaths($root . '/nonexistent/default', 'other'));
    }

    /**
     * Test links to stylesheets: light or dark as the device is
     */
    public function testStylesheetLinks(): void
    {
        $links = Themes::stylesheetLinks('./', rtl: false, theme: Themes::DEFAULT);
        $this->assertMatchesRegularExpression(
            '#href="\./themes/biscuit/ui/semantic\.min\.css[^"]*" media="\(prefers-color-scheme: light\)"#',
            $links
        );
        $this->assertMatchesRegularExpression(
            '#href="\./themes/biscuit/ui/semantic\.dark\.min\.css[^"]*" media="\(prefers-color-scheme: dark\)"#',
            $links
        );

        $links = Themes::stylesheetLinks('/', rtl: true, theme: Themes::DEFAULT);
        $this->assertStringContainsString('ui/semantic.rtl.min.css', $links);
        $this->assertStringContainsString('ui/semantic.dark.rtl.min.css', $links);
    }
}
