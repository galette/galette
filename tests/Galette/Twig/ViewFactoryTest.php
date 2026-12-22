<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Twig;

use Galette\Core\Assets;
use Galette\Core\Plugins;
use Galette\Tests\GaletteTestCase;
use Galette\Twig\ThemeExtension;
use Galette\Twig\ViewFactory;
use Slim\Views\Twig;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

use function Safe\file_put_contents;
use function Safe\glob;
use function Safe\mkdir;
use function Safe\realpath;
use function Safe\rmdir;
use function Safe\unlink;

/**
 * Templates layers tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ViewFactoryTest extends GaletteTestCase
{
    private Plugins $test_plugins;
    private string $theme;
    private string $override_dir;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->test_plugins = new Plugins();
        $this->test_plugins
            ->setContainer($this->container)
            ->loadModules($this->preferences, GALETTE_PLUGINS_PATH);

        $this->theme = 'test_' . uniqid();
        $this->override_dir = GALETTE_PLUGINS_PATH . 'plugin-test1/templates/' . $this->theme;
    }

    /**
     * Remove theme templates
     */
    public function tearDown(): void
    {
        if (is_dir($this->override_dir)) {
            foreach (glob($this->override_dir . '/*') as $file) {
                unlink($file);
            }
            rmdir($this->override_dir);
        }
        parent::tearDown();
    }

    /**
     * Override a template of plugin-test1 in the test theme
     *
     * @param string $name     Template name
     * @param string $contents Template contents
     */
    private function overridePluginTemplate(string $name, string $contents): void
    {
        if (!is_dir($this->override_dir)) {
            mkdir($this->override_dir);
        }
        file_put_contents($this->override_dir . '/' . $name, $contents);
    }

    /**
     * Test a theme without templates falls back to the base ones,
     * for the core as for plugins
     */
    public function testFallbackToBase(): void
    {
        $factory = new ViewFactory();
        $plugin_base = realpath(GALETTE_PLUGINS_PATH . 'plugin-test1/templates/default');

        $base = rtrim(GALETTE_TPL_THEME_DIR, '/');
        $core_paths = [
            'default' => [$base],
            //has templates of its own in core, but none in the plugins
            'biscuit' => [dirname($base) . '/biscuit', $base],
            $this->theme => [$base]
        ];
        foreach ($core_paths as $theme => $expected) {
            $paths = $factory->getTemplatesPaths($this->test_plugins, $theme);
            $this->assertSame($expected, $paths['__main__']);
            //plugin without any theme directory is still found
            $this->assertSame([$plugin_base], array_map(realpath(...), $paths['PluginGalettePlugin1']));
            //plugins without templates have no namespace
            $this->assertArrayNotHasKey('PluginGalettePlugin2', $paths);
        }

        $twig = new Twig($factory->getLoader($this->test_plugins, 'biscuit'));
        $this->assertTrue($twig->getLoader()->exists('page.html.twig'));
        $this->assertTrue($twig->getLoader()->exists('@PluginGalettePlugin1/thing_show.html.twig'));
    }

    /**
     * Test templates overridden by a theme are taken first,
     * the other ones are still found in the base directory
     */
    public function testOverride(): void
    {
        $this->overridePluginTemplate('thing_show.html.twig', 'overridden');

        $factory = new ViewFactory();
        $paths = $factory->getTemplatesPaths($this->test_plugins, $this->theme);
        $this->assertSame(
            [realpath($this->override_dir), realpath(GALETTE_PLUGINS_PATH . 'plugin-test1/templates/default')],
            array_map(realpath(...), $paths['PluginGalettePlugin1'])
        );

        $twig = new Twig($factory->getLoader($this->test_plugins, $this->theme));
        $this->assertSame('overridden', $twig->fetch('@PluginGalettePlugin1/thing_show.html.twig'));
        $this->assertSame(
            realpath(GALETTE_PLUGINS_PATH . 'plugin-test1/templates/default/thing_form.html.twig'),
            realpath($twig->getLoader()->getSourceContext('@PluginGalettePlugin1/thing_form.html.twig')->getPath())
        );

        //other themes are not affected
        $twig = new Twig($factory->getLoader($this->test_plugins, 'biscuit'));
        $this->assertSame(
            realpath(GALETTE_PLUGINS_PATH . 'plugin-test1/templates/default/thing_show.html.twig'),
            realpath($twig->getLoader()->getSourceContext('@PluginGalettePlugin1/thing_show.html.twig')->getPath())
        );
    }

    /**
     * Test plugins headers and scripts are looked for with the templates loader
     */
    public function testHeadersAndScripts(): void
    {
        $factory = new ViewFactory();

        $loader = $factory->getLoader($this->test_plugins, $this->theme);
        $this->assertSame([], $this->test_plugins->getTplHeaders($loader));
        $this->assertSame([], $this->test_plugins->getTplScripts($loader));

        //only provided by the theme
        $this->overridePluginTemplate('headers.html.twig', '');
        $loader = $factory->getLoader($this->test_plugins, $this->theme);
        $this->assertSame(
            ['plugin-test1' => '@PluginGalettePlugin1/headers.html.twig'],
            $this->test_plugins->getTplHeaders($loader)
        );
        $this->assertSame([], $this->test_plugins->getTplScripts($loader));

        $loader = $factory->getLoader($this->test_plugins, 'biscuit');
        $this->assertSame([], $this->test_plugins->getTplHeaders($loader));
    }

    /**
     * Test theme_asset() Twig function
     */
    public function testThemeAssetFunction(): void
    {
        $twig = new Environment(new ArrayLoader([
            'base' => "{{ theme_asset('images/favicon.png') }}",
            'fallback' => "{{ theme_asset('images/favicon.png', 'biscuit') }}",
            'exists' => "{{ theme_asset_exists('images/favicon.png') ? 'yes' : 'no' }}",
            'missing' => "{{ theme_asset_exists('galette_local_" . uniqid() . ".css') ? 'yes' : 'no' }}",
        ]));
        $twig->addExtension(new ThemeExtension());

        $favicon = 'themes/classic/images/favicon.png'
            . Assets::version(GALETTE_THEMES_PATH . 'classic/images/favicon.png');
        $this->assertSame($favicon, $twig->render('base'));
        $this->assertSame($favicon, $twig->render('fallback'));
        $this->assertSame('yes', $twig->render('exists'));
        $this->assertSame('no', $twig->render('missing'));

        //registered in Galette view
        $this->assertSame(
            $favicon,
            $this->view->getEnvironment()->createTemplate("{{ theme_asset('images/favicon.png') }}")->render()
        );
    }
}
