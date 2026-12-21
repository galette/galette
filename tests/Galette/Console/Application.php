<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console;

use Galette\Console\Command\Plugins\PluginsList;
use Galette\Console\GaletteApplication;
use Galette\Tests\GaletteTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Console application tests: names, legacy names, development commands
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Application extends GaletteTestCase
{
    /**
     * Build the application
     *
     * @param bool $showDev Are development commands listed?
     */
    private function getApplication(bool $showDev = true): GaletteApplication
    {
        $application = new class (GALETTE_ROOT, $showDev) extends GaletteApplication {
            /**
             * Constructor
             *
             * @param string $basepath Base path to Galette installation
             * @param bool   $showDev  Are development commands listed?
             */
            public function __construct(string $basepath, private readonly bool $showDev)
            {
                parent::__construct($basepath);
            }

            /**
             * Are development commands listed?
             */
            protected function showsDevCommands(): bool
            {
                return $this->showDev;
            }
        };
        $application->setAutoExit(boolean: false);
        $application->init($this->container, $this->app, $this->app->getRouteCollector());
        return $application;
    }

    /**
     * Commands have no galette: prefix any more, and are all in a known group
     */
    public function testNames(): void
    {
        $application = $this->getApplication();
        foreach (array_keys($application->all()) as $name) {
            $name = (string)$name;
            if (in_array($name, ['completion', 'help', 'list', '_complete'], strict: true)) {
                continue;
            }
            $this->assertStringStartsNotWith('galette:', $name);
            if (str_contains($name, ':')) {
                $this->assertContains(
                    explode(':', $name)[0],
                    GaletteApplication::CORE_NAMESPACES,
                    sprintf('Group of "%1$s" is missing from CORE_NAMESPACES', $name)
                );
            }
        }
    }

    /**
     * Each legacy name leads to an existing command, which is listed under its new name only
     */
    public function testLegacyNames(): void
    {
        $application = $this->getApplication();
        foreach (GaletteApplication::LEGACY_NAMES as $legacy => $name) {
            $this->assertStringStartsWith('galette:', $legacy);
            $this->assertTrue($application->has($name), $name);
            $this->assertFalse($application->has($legacy), $legacy);
            $this->assertSame($application->get($name), $application->find($legacy));
            $this->assertSame($name, GaletteApplication::canonicalName($legacy));
        }
        $this->assertSame('plugins:list', GaletteApplication::canonicalName('plugins:list'));

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'list', '--raw' => true]);
        $this->assertStringNotContainsString('galette:', $tester->getDisplay());
    }

    /**
     * A legacy name runs the command, with a warning on the error output
     */
    public function testRunLegacyName(): void
    {
        $tester = new ApplicationTester($this->getApplication());
        $this->assertSame(
            0,
            $tester->run(['command' => 'galette:plugins:list'], ['capture_stderr_separately' => true])
        );
        $this->assertStringContainsString('Galette plugins', $tester->getDisplay());
        $this->assertStringNotContainsString('deprecated', $tester->getDisplay());
        $this->assertStringContainsString(
            'Command "galette:plugins:list" is deprecated, use "plugins:list" instead.',
            $tester->getErrorOutput()
        );

        //help as well
        $tester->run(['command' => 'help', 'command_name' => 'galette:plugins:list'], ['capture_stderr_separately' => true]);
        $this->assertStringContainsString('plugins:list', $tester->getDisplay());
        $this->assertStringContainsString('is deprecated', $tester->getErrorOutput());

        //no warning for the current name
        $tester->run(['command' => 'plugins:list'], ['capture_stderr_separately' => true]);
        $this->assertSame('', $tester->getErrorOutput());
    }

    /**
     * Development commands are hidden on production instances, but can still be run
     */
    public function testDevCommands(): void
    {
        $application = $this->getApplication(showDev: false);
        $dev = array_filter(
            $application->all(),
            fn(string $name): bool => str_starts_with($name, GaletteApplication::DEV_NAMESPACE . ':'),
            ARRAY_FILTER_USE_KEY
        );
        $this->assertNotEmpty($dev);
        foreach ($dev as $name => $command) {
            $this->assertTrue($command->isHidden(), $name);
        }
        $this->assertFalse($application->get('plugins:list')->isHidden());
        $this->assertInstanceOf(PluginsList::class, $application->find('plugins:list'));

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'list', '--raw' => true]);
        $this->assertStringNotContainsString('dev:', $tester->getDisplay());
        $this->assertStringContainsString('plugins:list', $tester->getDisplay());

        //still callable
        $this->assertSame(0, $tester->run(['command' => 'dev:routes']));

        $application = $this->getApplication(showDev: true);
        foreach (array_keys($dev) as $name) {
            $this->assertFalse($application->get($name)->isHidden(), $name);
        }
    }
}
