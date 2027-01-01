<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\mkdir;
use function Safe\rmdir;
use function Safe\touch;
use function Safe\unlink;

/**
 * Plugins tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Plugins extends GaletteTestCase
{
    private int $count_modules = 12;
    private int $active_modules = 3;

    /** @var array<string, mixed> */
    private array $plugin2 = [
        'root'          => 'plugin-test2',
        'name'          => 'Galette Test2 Plugin',
        'desc'          => 'Test two plugin',
        'author'        => 'Johan Cwiklinski',
        'version'       => '1.0',
        'acls'          => [
            'plugin2_root'  => 'member',
            'plugin2_admin' => 'staff'
        ],
        'date'          => '2013-12-15',
        'priority'      => 1000,
        'route'         => 'plugin2',
        'dbversion'     => null,
        'repository'    => 'galette-plugins/plugin-test2'
    ];

    /**
     * Get instantiated plugins instance
     */
    private function getPlugins(): \Galette\Core\Plugins
    {
        $plugins = new \Galette\Core\Plugins();
        $plugins
            ->setContainer($this->container)
            ->loadModules($this->preferences, GALETTE_PLUGINS_PATH);
        return $plugins;
    }

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->plugins = $this->getPlugins();
        $this->plugin2['root'] = GALETTE_PLUGINS_PATH
            . $this->plugin2['root'];
    }

    /**
     * Tests plugins load
     */
    public function testLoadModules(): void
    {
        $this->getPlugins();
        $modules = $this->plugins->getModules();
        $this->assertCount($this->count_modules, $modules);

        //all plugins are present, but only 3 are active
        $this->assertEquals(
            [
                'plugin-invalid',
                'plugin-noreturn',
                'plugin-db-noversion',
                'plugin-db',
                'plugin-disabled',
                'plugin-integrated',
                'plugin-news',
                'plugin-noclass',
                'plugin-oldversion',
                'plugin-test1',
                'plugin-test2',
                'plugin-unversionned'
            ],
            array_keys($modules)
        );

        $active_modules = $this->plugins->getActiveModules();
        $this->assertCount($this->active_modules, $active_modules);

        $this->assertEquals(
            [
                'plugin-db',
                'plugin-test1',
                'plugin-test2'
            ],
            array_keys($active_modules)
        );

        $loaded_plugin = $this->plugins->getModule('plugin-test2');
        $loaded_plugin['date'] = $this->plugin2['date'];

        $this->assertSame($this->plugin2, $loaded_plugin);
    }

    /**
     * Test releases repository
     */
    public function testRepository(): void
    {
        //default repository, from plugin directory
        $this->assertSame('galette-plugins/plugin-test2', $this->plugins->getModule('plugin-test2')['repository'] ?? null);
        //declared repository
        $this->assertSame('galette/plugin-test-one', $this->plugins->getModule('plugin-test1')['repository'] ?? null);

        //invalid declared repository falls back to default one
        $id = new \ReflectionProperty($this->plugins, 'id');
        $id->setValue($this->plugins, 'plugin-renamed');
        $check = new \ReflectionMethod($this->plugins, 'checkRepository');
        $this->assertSame('galette-plugins/plugin-renamed', $check->invoke($this->plugins, 'Renamed', '1.0', null));
        $this->assertSame('someone/plugin', $check->invoke($this->plugins, 'Renamed', '1.0', 'someone/plugin'));
        $this->assertSame(
            'galette-plugins/plugin-renamed',
            $check->invoke($this->plugins, 'Renamed', '1.0', 'https://github.com/someone/plugin')
        );
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Plugin "Renamed" declares an invalid repository "https://github.com/someone/plugin", '
            . '"galette-plugins/plugin-renamed" will be used instead.'
        );
    }

    /**
     * Test plugins definitions, returned or registered from _define.php
     */
    public function testDefinition(): void
    {
        //returned definition: main class is guessed from name and route
        $this->assertSame('GaletteTest1Plugin', $this->plugins->getNamespace('plugin-test1'));
        $this->assertSame(
            \GaletteTest1Plugin\PluginGalettePlugin1::class,
            $this->plugins->getClassName('plugin-test1', full: true)
        );
        $this->assertSame('galette/plugin-test-one', $this->plugins->getModule('plugin-test1')['repository'] ?? null);
        $this->assertContains('/plugin1_webhook/', $this->plugins->getCsrfExclusions());

        //deprecated $this->register() call
        $this->assertSame('Galette Db No Version', $this->plugins->getModule('plugin-db-noversion')['name']);

        //disabled plugin: its CSRF exclusions do not apply
        $this->assertTrue($this->plugins->isDisabled('plugin-news'));
        $this->assertNotContains('/news_webhook/', $this->plugins->getCsrfExclusions());

        //invalid definition: listed, but disabled
        $this->assertSame('plugin-invalid', $this->plugins->getModule('plugin-invalid')['name']);
        $this->assertTrue($this->plugins->isDisabled('plugin-invalid'));

        //nothing returned nor registered: listed, but disabled
        $this->assertSame('plugin-noreturn', $this->plugins->getModule('plugin-noreturn')['name']);
        $this->assertTrue($this->plugins->isDisabled('plugin-noreturn'));
    }

    /**
     * Test default repository from directory names official archives extract to
     *
     * @return array<string, array{string, string, string}>
     */
    public static function defaultRepositoryProvider(): array
    {
        return [
            'renamed directory' => ['plugin-events', '2.3.0', 'galette-plugins/plugin-events'],
            'release archive' => ['galette-plugin-events-2.3.0', '2.3.0', 'galette-plugins/plugin-events'],
            'prefixed version' => ['plugin-events-v2.3.0', '2.3.0', 'galette-plugins/plugin-events'],
            'nightly archive' => ['galette-plugin-events-dev', '2.4.0-dev', 'galette-plugins/plugin-events'],
            'other version' => ['galette-plugin-events-2.3.0', '2.3.1', 'galette-plugins/plugin-events-2.3.0'],
            'not a plugin prefix' => ['galette-events', '2.3.0', 'galette-plugins/galette-events'],
        ];
    }

    /**
     * Test default repository from plugin directory
     *
     * @param string $directory Plugin directory
     * @param string $version   Plugin version
     * @param string $expected  Expected repository
     */
    #[DataProvider('defaultRepositoryProvider')]
    public function testDefaultRepository(string $directory, string $version, string $expected): void
    {
        $id = new \ReflectionProperty($this->plugins, 'id');
        $id->setValue($this->plugins, $directory);
        $check = new \ReflectionMethod($this->plugins, 'checkRepository');
        $this->assertSame($expected, $check->invoke($this->plugins, 'Events', $version, null));
    }

    /**
     * Test module existence
     */
    public function testModuleExists(): void
    {
        $this->assertTrue($this->plugins->moduleExists('plugin-test2'));
        $this->assertTrue($this->plugins->moduleExists('plugin-disabled'));
        $this->assertFalse($this->plugins->moduleExists('plugin-notaplugin'));
    }

    /**
     * Data provider for disabled modules test
     *
     * @return array<int, array{module: string, cause: int}>
     */
    public static function disabledModulesProvider(): array
    {
        return [
            [
                'module' => 'plugin-disabled',
                'cause' => \Galette\Core\Plugins::DISABLED_EXPLICIT],
            [
                'module' => 'plugin-unversionned',
                'cause' =>  \Galette\Core\Plugins::DISABLED_COMPAT
            ],
            [
                'module' => 'plugin-oldversion',
                'cause' =>  \Galette\Core\Plugins::DISABLED_COMPAT
            ],
            [
                'module' => 'plugin-news',
                'cause' =>  \Galette\Core\Plugins::DISABLED_EXPLICIT
            ],
            [
                'module' => 'plugin-noclass',
                'cause' =>  \Galette\Core\Plugins::DISABLED_MISS
            ],
            [
                'module' => 'plugin-db-noversion',
                'cause' => \Galette\Core\Plugins::DISABLED_DBVERSION
            ],
            [
                'module' => 'plugin-invalid',
                'cause' => \Galette\Core\Plugins::DISABLED_INVALID
            ],
            [
                'module' => 'plugin-noreturn',
                'cause' => \Galette\Core\Plugins::DISABLED_INVALID
            ],
            [
                'module' => 'plugin-integrated',
                'cause' => \Galette\Core\Plugins::DISABLED_INTEGRATED
            ]
        ];
    }

    /**
     * Test disabled plugin
     */
    #[DataProvider('disabledModulesProvider')]
    public function testDisabledModules(string $module, int $cause): void
    {
        $disabled_modules = $this->plugins->getDisabledModules();
        $this->assertTrue(isset($disabled_modules[$module]));
        $this->assertSame($cause, $this->plugins->getDisabledCause($module));
        $this->assertTrue(isset($disabled_modules['plugin-db-noversion']));
    }

    /**
     * Test a missing plugins directory is ignored
     */
    public function testMissingDirectory(): void
    {
        $plugins = new \Galette\Core\Plugins();
        $plugins
            ->setContainer($this->container)
            ->loadModules(
                $this->preferences,
                GALETTE_PLUGINS_PATH . 'missing-directory' . PATH_SEPARATOR . GALETTE_PLUGINS_PATH
            );

        $this->assertSame(
            array_keys($this->plugins->getModules()),
            array_keys($plugins->getModules())
        );
        $this->assertCount($this->active_modules, $plugins->getActiveModules());
    }

    /**
     * Test plugins directory given without trailing slash, holding a directory without definition
     */
    public function testParseDirectories(): void
    {
        $root = sys_get_temp_dir() . '/galette-plugins-' . uniqid();
        mkdir($root . '/plugin-nodefine', recursive: true);
        touch($root . '/plugin-nodefine/README');
        touch($root . '/not-a-directory');

        try {
            $plugins = new \Galette\Core\Plugins();
            $plugins
                ->setContainer($this->container)
                ->loadModules($this->preferences, $root);

            $this->assertSame(['plugin-nodefine'], array_keys($plugins->getModules()));
            $this->assertTrue($plugins->isDisabled('plugin-nodefine'));
            $this->assertSame(
                \Galette\Core\Plugins::DISABLED_MISS,
                $plugins->getDisabledCause('plugin-nodefine')
            );
            $this->assertSame([], $plugins->getActiveModules());
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Plugin "plugin-nodefine" is missing a _define.php file that is required.');
        } finally {
            unlink($root . '/plugin-nodefine/README');
            unlink($root . '/not-a-directory');
            rmdir($root . '/plugin-nodefine');
            rmdir($root);
        }
    }

    /**
     * Test module root
     */
    public function testModuleRoot(): void
    {
        $this->assertSame($this->plugin2['root'], $this->plugins->moduleRoot('plugin-test2'));
    }

    /**
     * Test templates and public files paths
     */
    public function testTemplatesAndWebrootPaths(): void
    {
        $root = GALETTE_PLUGINS_PATH . 'plugin-test1';

        //deprecated, base templates whatever the theme
        $this->assertSame(
            $root . '/templates/default',
            $this->plugins->getTemplatesPath('plugin-test1') // @phpstan-ignore method.deprecated (tests the deprecated API)
        );
        $this->assertSame(
            $root . '/templates/default',
            $this->plugins->getTemplatesPathFromName('Galette Test1 Plugin') // @phpstan-ignore method.deprecated (tests the deprecated API)
        );
        $this->assertSame(
            '',
            $this->plugins->getTemplatesPathFromName('Unknown plugin') // @phpstan-ignore method.deprecated (tests the deprecated API)
        );

        $this->assertSame([$root . '/templates/default'], $this->plugins->getTemplatesPaths('plugin-test1'));
        $this->assertSame([$root . '/templates/default'], $this->plugins->getTemplatesPaths('plugin-test1', 'biscuit'));
        //no templates at all
        $this->assertSame([], $this->plugins->getTemplatesPaths('plugin-test2'));
        $this->assertSame([], $this->plugins->getTemplatesPaths('plugin-unknown'));

        $this->assertSame($root . '/webroot', $this->plugins->getWebrootPath('plugin-test1'));
        $this->expectException(\Galette\Exception\MissingPluginException::class);
        $this->plugins->getWebrootPath('plugin-unknown');
    }

    /**
     * Test plugins headers and scripts, without templates loader
     */
    public function testTplHeadersAndScripts(): void
    {
        //plugin-test1 has a headers.tpl, from the Smarty days: not a Twig template
        $this->assertSame([], $this->plugins->getTplHeaders());
        $this->assertSame([], $this->plugins->getTplScripts());
    }

    /**
     * Test reset modules list
     */
    public function testResetModulesList(): void
    {
        $this->plugins->resetModulesList();

        $this->assertEmpty($this->plugins->getModules());
    }

    /**
     * Test plugin (des)activation
     */
    public function testModuleActivation(): void
    {
        $plugins = $this->getPlugins();
        $active_modules = $plugins->getActiveModules();
        $this->assertTrue(isset($active_modules['plugin-test2']));
        $plugins->deactivateModule('plugin-test2');

        $plugins = $this->getPlugins();
        $active_modules = $plugins->getActiveModules();
        $this->assertCount($this->active_modules - 1, $plugins->getActiveModules());
        $this->assertFalse(isset($active_modules['plugin-test2']));
        $plugins->activateModule('plugin-test2');

        $plugins = $this->getPlugins();
        $active_modules = $plugins->getActiveModules();
        $this->assertCount($this->active_modules, $active_modules);
        $this->assertTrue(isset($active_modules['plugin-test2']));
    }

    /**
     * Test forms of a deactivated plugin are no longer declared
     */
    public function testDeactivationDropsDynamicForms(): void
    {
        $plugins = $this->getPlugins();
        $this->assertNotNull(\Galette\Repository\DynamicFieldsSet::getFormProvider('plugin1'));

        try {
            $plugins->deactivateModule('plugin-test1');
            $this->assertNull(\Galette\Repository\DynamicFieldsSet::getFormProvider('plugin1'));
            $this->assertArrayNotHasKey('plugin1', \Galette\Repository\DynamicFieldsSet::getClasses());
        } finally {
            //only a reload knows the module is disabled
            $this->getPlugins()->activateModule('plugin-test1');
        }

        $this->getPlugins();
        $this->assertNotNull(\Galette\Repository\DynamicFieldsSet::getFormProvider('plugin1'));
    }

    /**
     * Test non-existant module activation
     */
    public function testNonExistantModuleActivation(): void
    {
        $plugins = $this->getPlugins();
        $this->expectExceptionMessage(_T('No such module.'));
        $plugins->activateModule('nonexistant');
    }

    /**
     * Test a module now part of Galette cannot be activated
     */
    public function testIntegratedModuleActivation(): void
    {
        $plugins = $this->getPlugins();
        $this->expectExceptionMessage(_T('Plugin features are part of Galette now, it cannot be enabled.'));
        $plugins->activateModule('plugin-integrated');
    }

    /**
     * Test non-existant module de-activation
     */
    public function testNonExistantModuleDeactivation(): void
    {
        $plugins = $this->getPlugins();
        $this->expectExceptionMessage(_T('No such module.'));
        $plugins->deactivateModule('nonexistant');
    }

    /**
     * Test if plugin needs database
     */
    public function testNeedDatabase(): void
    {
        $this->assertTrue($this->plugins->needsDatabase('plugin-db'));
        $this->assertFalse($this->plugins->needsDatabase('plugin-test2'));

        $plugins = $this->getPlugins();
        $this->expectExceptionMessage('Module "nonexistant" does not exist!');
        $plugins->needsDatabase('nonexistant');
    }

    /**
     * Test getInstalledDbVersion() for a module that is active and whose version
     * was auto-migrated into galette_plugins when loadModules() ran.
     */
    public function testGetInstalledDbVersionActivePlugin(): void
    {
        // plugin-db has dbver 0.1 and isInstalled()=true → auto-migrated on load
        $version = $this->plugins->getInstalledDbVersion('plugin-db');
        $this->assertSame('0.1', $version);
    }

    /**
     * Test getInstalledDbVersion() for a module that does not use a database.
     * It is never inserted into galette_plugins, so null is expected.
     */
    public function testGetInstalledDbVersionPluginWithoutDb(): void
    {
        $this->assertNull($this->plugins->getInstalledDbVersion('plugin-test2'));
    }

    /**
     * Test getInstalledDbVersion() throws for an unknown plugin identifier.
     */
    public function testGetInstalledDbVersionUnknownPlugin(): void
    {
        $this->expectException(\Galette\Exception\MissingPluginException::class);
        $this->plugins->getInstalledDbVersion('plugin-nonexistant');
    }

    /**
     * A plugin without a scripts/ directory whose isInstalled() returns false
     * must remain active. Marking such a plugin DISABLED_NOT_INSTALLED would
     * leave it unrecoverable through the UI: the init-db wizard rejects
     * plugins that do not need a database.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testCheckKeepsNonDbPluginActiveWhenIsInstalledFalse(): void
    {
        $plugin_class = \GaletteTest1Plugin\PluginGalettePlugin1::class;
        $mock = $this->getMockBuilder($plugin_class)
            ->onlyMethods(['isInstalled'])
            ->getMock();
        $mock->method('isInstalled')->willReturn(false);
        $this->container->set($plugin_class, $mock);

        $plugins = $this->getPlugins();

        $this->assertFalse($plugins->isDisabled('plugin-test1'));
        $this->assertArrayHasKey('plugin-test1', $plugins->getActiveModules());
    }

    /**
     * A plugin disabled by register() (e.g. for an incompatible compver) must
     * keep that original cause even when an explicit-disabled marker also
     * exists on disk — otherwise the surfaced cause hides the real problem.
     */
    public function testDisabledCompatNotOverwrittenByExplicit(): void
    {
        $marker = GALETTE_PLUGINS_DATA_PATH . '/plugin_plugin-oldversion_disabled';
        touch($marker);
        try {
            $plugins = $this->getPlugins();
            $this->assertSame(
                \Galette\Core\Plugins::DISABLED_COMPAT,
                $plugins->getDisabledCause('plugin-oldversion')
            );
        } finally {
            @unlink($marker);
        }
    }

    /**
     * Test getting installed plugins implementing an interface
     */
    public function testGetProviders(): void
    {
        $this->assertSame(
            ['plugin-test1' => \GaletteTest1Plugin\PluginGalettePlugin1::class],
            array_map(
                fn(object $plugin): string => $plugin::class,
                $this->plugins->getProviders(\Galette\Core\Plugins\PermissionsProviderInterface::class)
            )
        );
        $this->assertSame([], $this->plugins->getProviders(\Galette\Core\Plugins\MenuProviderInterface::class));
    }

    /**
     * Test plugin event provider is subscribed
     */
    public function testLoadEventProviders(): void
    {
        $dispatcher = new \League\Event\EventDispatcher();
        $plugins = new \Galette\Core\Plugins();
        $plugins
            ->setContainer($this->container)
            ->setEventDispatcher($dispatcher)
            ->loadModules($this->preferences, GALETTE_PLUGINS_PATH);

        \GaletteTest2Plugin\PluginEventProvider::$received = [];
        $object = new \stdClass();
        $dispatcher->dispatch(new \Galette\Events\GaletteEvent('plugin2.test', $object));

        $this->assertSame([$object], \GaletteTest2Plugin\PluginEventProvider::$received);
    }
}
