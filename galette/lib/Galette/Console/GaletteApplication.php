<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console;

use Analog\Analog;
use DI\Container;
use Galette\Core\Galette;
use Galette\Core\Plugins;
use Galette\Core\Plugins\ConsoleCommandsProviderInterface;
use Galette\OAuth\ServerFactory;
use Psr\Container\ContainerInterface;
use Slim\App;
use Slim\Interfaces\RouteCollectorInterface;
use Symfony\Component\Console\Application;

/**
 * Galette console application
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class GaletteApplication extends Application
{
    /**
     * Default constructor
     *
     * @param string $basepath Base path to Galette installation
     */
    public function __construct(private readonly string $basepath)
    {
        parent::__construct('Galette', GALETTE_VERSION);
    }

    /**
     * Initialize application
     *
     * @param App<ContainerInterface> $app
     */
    public function init(Container $container, App $app, RouteCollectorInterface $routeCollector): void
    {
        Galette::loadRoutes($app);

        $pluginRoutes = array_column(
            $container->get(\Galette\Core\Plugins::class)->getModules(),
            'route'
        );

        $this->addCommands([
            $this->make($container, Command\Checks::class),
            $this->make($container, Command\Install::class),
            $this->make(
                $container,
                Command\FeatureStatus::class,
                defined('GALETTE_INSTALLER') ? [] : ['preferences' => $container->get(\Galette\Core\Preferences::class)]
            ),
            $this->make($container, Command\HeadersCheck::class),
            $this->make(
                $container,
                Command\CheckRoutes::class,
                ['routeCollector' => $routeCollector, 'pluginRoutes' => $pluginRoutes]
            )
        ]);
        if (!defined('GALETTE_INSTALLER')) {
            //cannot be added until Galette has been properly installed
            $this->addCommands([
                $this->make($container, Command\Plugins\PluginsList::class),
                $this->make($container, Command\Plugins\PluginEnable::class),
                $this->make($container, Command\Plugins\PluginDisable::class),
                $this->make($container, Command\Plugins\PluginInstallDb::class),
                $this->make($container, Command\SeedFixtures::class),
                $this->make($container, Command\SuperAdminPassword::class),
                $this->make($container, Command\TwoFactorReset::class),
                $this->make($container, Command\TwoFactorSuspend::class),
                $this->make($container, Command\SessionsClose::class),
                $this->make($container, Command\FeatureEnable::class),
                $this->make($container, Command\FeatureDisable::class),
                $this->make($container, Command\ProcessMailingQueue::class),
                $this->make($container, Command\ProcessWebhooks::class),
                $this->make($container, Command\WebhooksEnable::class),
                $this->make($container, Command\WebhooksDisable::class),
                $this->make($container, Command\SecretsEncrypt::class),
                $this->make($container, Command\SecretsStatus::class),
                $this->make($container, Command\Api\ApiEnable::class),
                $this->make($container, Command\Api\ApiDisable::class),
                $this->make($container, Command\Api\ApiStatus::class),
                $this->make($container, Command\Api\ApiTokenCreate::class),
                $this->make($container, Command\Api\ApiTokenList::class),
                $this->make($container, Command\Api\ApiTokenRevoke::class)
            ]);
            if (ServerFactory::isAvailable()) {
                $this->addCommands([
                    $this->make($container, Command\OAuth\OpenIdEnable::class),
                    $this->make($container, Command\OAuth\OpenIdDisable::class),
                    $this->make($container, Command\OAuth\KeyRotate::class),
                    $this->make($container, Command\OAuth\ImportPlugin::class)
                ]);
            }
            $this->addPluginsCommands($container, $container->get(Plugins::class));
        }
        $this->addCommand($this->make($container, Command\CacheClear::class));
        $this->addCommand($this->make($container, Command\MakeTwigCache::class));
        $this->addCommand($this->make($container, Command\TwigPotReferences::class));
        $this->addCommand($this->make($container, Command\CompileLocales::class));
    }

    /**
     * Add commands of active plugins
     *
     * A command is ignored if its name does not start with the plugin route
     * and a colon, or if it is already used: a plugin cannot replace a
     * command of Galette or of another plugin.
     *
     * @param Container $container Container instance
     * @param Plugins   $plugins   Plugins instance
     */
    public function addPluginsCommands(Container $container, Plugins $plugins): void
    {
        foreach ($plugins->getActiveModules() as $id => $module) {
            $plugin = $plugins->getPlugin($id);
            if (!$plugin instanceof ConsoleCommandsProviderInterface || !$plugin->isInstalled()) {
                continue;
            }

            $prefix = $module['route'] . ':';
            foreach ($plugin->getConsoleCommands() as $class) {
                $command = $this->make($container, $class);
                $name = (string)$command->getName();
                if (!str_starts_with($name, $prefix) || $this->has($name)) {
                    Analog::log(
                        sprintf(
                            'Command "%1$s" of plugin "%2$s" is ignored: its name must start with "%3$s", and not be used already.',
                            $name,
                            $id,
                            $prefix
                        ),
                        Analog::WARNING
                    );
                    continue;
                }
                $this->addCommand($command);
            }
        }
    }

    /**
     * Build a command from the container, so its dependencies are injected
     *
     * @template T of Command\AbstractCommand
     *
     * @param Container            $container  Container instance
     * @param class-string<T>      $class      Command class
     * @param array<string, mixed> $parameters Extra constructor parameters
     *
     * @return T
     */
    private function make(Container $container, string $class, array $parameters = []): Command\AbstractCommand
    {
        return $container->make($class, ['basepath' => $this->basepath] + $parameters);
    }
}
