<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\Themes;
use PHPUnit\Framework\TestCase;

use function Safe\file_put_contents;
use function Safe\mkdir;
use function Safe\rmdir;
use function Safe\unlink;

/**
 * Themes tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ThemesTest extends TestCase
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
    }

    /**
     * Test public files of the base theme
     */
    public function testBaseAsset(): void
    {
        $this->assertSame('themes/default/images/favicon.png', Themes::assetUrl('images/favicon.png'));
        $this->assertSame('themes/default/images/favicon.png', Themes::assetUrl('/images/favicon.png'));
        $this->assertSame(
            GALETTE_THEMES_PATH . 'default/images/favicon.png',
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
        $this->assertSame('themes/default/images/favicon.png', Themes::assetUrl('images/favicon.png', $theme));
        $this->assertSame(
            GALETTE_THEMES_PATH . 'default/images/default.png',
            Themes::assetPath('images/default.png', $theme)
        );

        //theme with its own favicon only
        $file = $this->createFile(rtrim(GALETTE_THEMES_PATH, '/'), $theme . '/images/favicon.png');
        $this->assertSame("themes/$theme/images/favicon.png", Themes::assetUrl('images/favicon.png', $theme));
        $this->assertSame($file, Themes::assetPath('images/favicon.png', $theme));
        $this->assertSame('themes/default/images/default.png', Themes::assetUrl('images/default.png', $theme));

        //an invalid name is the base theme
        $this->assertSame('themes/default/images/favicon.png', Themes::assetUrl('images/favicon.png', '../' . $theme));

        //files added by the administrator are not taken from the base theme
        $local = $this->createFile(rtrim(GALETTE_THEMES_PATH, '/'), 'default/galette_local.css');
        $this->assertTrue(Themes::hasAsset('galette_local.css', $theme));
        $this->assertFalse(Themes::hasAsset('galette_local.css', $theme, fallback: false));
        $this->assertSame("themes/$theme/galette_local.css", Themes::assetUrl('galette_local.css', $theme, fallback: false));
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
}
