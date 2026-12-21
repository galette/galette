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
use Override;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Galette console application
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class GaletteApplication extends Application
{
    /**
     * Names commands had before 2.0, with the name they have now
     *
     * Still accepted, with a deprecation warning; they are listed nowhere.
     *
     * @var array<string, string>
     */
    public const array LEGACY_NAMES = [
        'galette:install' => 'install',
        'galette:checks' => 'checks',
        'galette:cache:clear' => 'cache:clear',
        'galette:plugins:list' => 'plugins:list',
        'galette:plugins:enable' => 'plugins:enable',
        'galette:plugins:disable' => 'plugins:disable',
        'galette:plugins:install-db' => 'plugins:install-db',
        'galette:feature:status' => 'feature:status',
        'galette:feature:enable' => 'feature:enable',
        'galette:feature:disable' => 'feature:disable',
        'galette:api:enable' => 'api:enable',
        'galette:api:disable' => 'api:disable',
        'galette:api:status' => 'api:status',
        'galette:api:token:create' => 'api:token:create',
        'galette:api:token:list' => 'api:token:list',
        'galette:api:token:revoke' => 'api:token:revoke',
        'galette:webhooks:enable' => 'webhooks:enable',
        'galette:webhooks:disable' => 'webhooks:disable',
        'galette:webhooks:process' => 'webhooks:process',
        'galette:mailing:process-queue' => 'mailing:process',
        'galette:openid:enable' => 'openid:enable',
        'galette:openid:disable' => 'openid:disable',
        'galette:oauth:key:rotate' => 'oauth:key:rotate',
        'galette:oauth:import-plugin' => 'oauth:import-plugin',
        'galette:secrets:encrypt' => 'secrets:encrypt',
        'galette:secrets:status' => 'secrets:status',
        'galette:superadmin:password' => 'superadmin:password',
        'galette:twofactor:reset' => 'twofactor:reset',
        'galette:twofactor:suspend' => 'twofactor:suspend',
        'galette:sessions:close' => 'sessions:close',
        'galette:headers:check' => 'dev:headers',
        'galette:check-routes' => 'dev:routes',
        'galette:twig-pot-references' => 'dev:pot-references',
        'galette:seed-fixtures' => 'dev:seed-fixtures',
        'galette:compile-locales' => 'dev:compile-locales',
        'galette:twig-cache' => 'dev:twig-cache',
    ];

    /**
     * Groups of commands of Galette, which a plugin cannot use as its prefix
     *
     * @var list<string>
     */
    public const array CORE_NAMESPACES = [
        'api',
        'cache',
        'dev',
        'feature',
        'galette',
        'mailing',
        'oauth',
        'openid',
        'plugins',
        'secrets',
        'sessions',
        'superadmin',
        'twofactor',
        'webhooks',
    ];

    /** Group of development commands, hidden from the list on production instances */
    public const string DEV_NAMESPACE = 'dev';

    private ?OutputInterface $output = null;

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
     * Get the current name of a command, from a name it had before 2.0
     *
     * @param string $name Command name, legacy or not
     */
    public static function canonicalName(string $name): string
    {
        return self::LEGACY_NAMES[$name] ?? $name;
    }

    /**
     * Initialize application
     *
     * @param App<ContainerInterface> $app
     */
    public function init(Container $container, App $app, RouteCollectorInterface $routeCollector): void
    {
        Galette::loadRoutes($app);

        $installed = !defined('GALETTE_INSTALLER');
        $showDev = $this->showsDevCommands();
        foreach ($this->getCoreCommands($container, $routeCollector) as $class => $definition) {
            if (($definition['installed'] ?? false) && !$installed) {
                //cannot be added until Galette has been properly installed
                continue;
            }
            if (!($definition['available'] ?? true)) {
                continue;
            }
            $parameters = isset($definition['parameters']) ? $definition['parameters']() : [];
            $command = $this->make($container, $class, $parameters);
            if (!$showDev && $this->extractNamespace((string)$command->getName(), 1) === self::DEV_NAMESPACE) {
                $command->setHidden();
            }
            $this->addCommand($command);
        }

        if ($installed) {
            $this->addPluginsCommands($container, $container->get(Plugins::class));
        }
    }

    /**
     * Commands of Galette
     *
     * - installed: the command needs an installed Galette (default false);
     * - available: the command is added only when true (default true);
     * - parameters: extra constructor parameters, computed only when the command is added.
     *
     * @param Container               $container      Container instance
     * @param RouteCollectorInterface $routeCollector Route collector
     *
     * @return array<class-string<Command\AbstractCommand>, array{installed?: bool, available?: bool, parameters?: callable(): array<string, mixed>}>
     */
    private function getCoreCommands(Container $container, RouteCollectorInterface $routeCollector): array
    {
        $oauth = ServerFactory::isAvailable();

        return [
            Command\Checks::class => [],
            Command\Install::class => [],
            Command\CacheClear::class => [],
            Command\Status::class => ['installed' => true],
            Command\Cron::class => ['installed' => true],
            Command\FeatureStatus::class => [
                'parameters' => fn(): array => defined('GALETTE_INSTALLER')
                    ? []
                    : ['preferences' => $container->get(\Galette\Core\Preferences::class)]
            ],
            Command\FeatureEnable::class => ['installed' => true],
            Command\FeatureDisable::class => ['installed' => true],
            Command\Plugins\PluginsList::class => ['installed' => true],
            Command\Plugins\PluginEnable::class => ['installed' => true],
            Command\Plugins\PluginDisable::class => ['installed' => true],
            Command\Plugins\PluginInstallDb::class => ['installed' => true],
            Command\SuperAdminPassword::class => ['installed' => true],
            Command\TwoFactorReset::class => ['installed' => true],
            Command\TwoFactorSuspend::class => ['installed' => true],
            Command\SessionsClose::class => ['installed' => true],
            Command\ProcessMailingQueue::class => ['installed' => true],
            Command\ProcessWebhooks::class => ['installed' => true],
            Command\WebhooksEnable::class => ['installed' => true],
            Command\WebhooksDisable::class => ['installed' => true],
            Command\SecretsEncrypt::class => ['installed' => true],
            Command\SecretsStatus::class => ['installed' => true],
            Command\Api\ApiEnable::class => ['installed' => true],
            Command\Api\ApiDisable::class => ['installed' => true],
            Command\Api\ApiStatus::class => ['installed' => true],
            Command\Api\ApiTokenCreate::class => ['installed' => true],
            Command\Api\ApiTokenList::class => ['installed' => true],
            Command\Api\ApiTokenRevoke::class => ['installed' => true],
            Command\OAuth\OpenIdEnable::class => ['installed' => true, 'available' => $oauth],
            Command\OAuth\OpenIdDisable::class => ['installed' => true, 'available' => $oauth],
            Command\OAuth\KeyRotate::class => ['installed' => true, 'available' => $oauth],
            Command\OAuth\ImportPlugin::class => ['installed' => true, 'available' => $oauth],
            //development
            Command\HeadersCheck::class => [],
            Command\CheckRoutes::class => [
                'parameters' => fn(): array => [
                    'routeCollector' => $routeCollector,
                    'pluginRoutes' => array_column($container->get(Plugins::class)->getModules(), 'route')
                ]
            ],
            Command\SeedFixtures::class => ['installed' => true],
            Command\MakeTwigCache::class => [],
            Command\TwigPotReferences::class => [],
            Command\CompileLocales::class => [],
        ];
    }

    /**
     * Are development commands listed?
     *
     * They are on a git clone, or in development mode; they can be run anyway.
     */
    protected function showsDevCommands(): bool
    {
        return file_exists(\dirname($this->basepath) . '/.git')
            || (defined('GALETTE_MODE') && GALETTE_MODE === Galette::MODE_DEV);
    }

    /**
     * Run the application, keeping the output for deprecation warnings
     *
     * @param InputInterface  $input  Input
     * @param OutputInterface $output Output
     */
    #[Override]
    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        $this->output = $output;
        return parent::doRun($input, $output);
    }

    /**
     * Find a command, accepting the names commands had before 2.0
     *
     * @param string $name Command name, or abbreviation
     */
    #[Override]
    public function find(string $name): SymfonyCommand
    {
        $canonical = self::canonicalName($name);
        if ($canonical !== $name && $this->output !== null) {
            $output = $this->output instanceof ConsoleOutputInterface
                ? $this->output->getErrorOutput()
                : $this->output;
            $output->writeln(sprintf(
                '<comment>Command "%1$s" is deprecated, use "%2$s" instead.</comment>',
                $name,
                $canonical
            ));
        }
        return parent::find($canonical);
    }

    /**
     * Add commands of active plugins
     *
     * A command is ignored if its name does not start with the plugin route
     * and a colon, or if it is already used: a plugin cannot replace a
     * command of Galette or of another plugin. Commands of a plugin whose
     * route is a group of Galette commands are all ignored.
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

            if (in_array($module['route'], self::CORE_NAMESPACES, strict: true)) {
                Analog::log(
                    sprintf(
                        'Commands of plugin "%1$s" are ignored: "%2$s" is a group of commands of Galette.',
                        $id,
                        $module['route']
                    ),
                    Analog::WARNING
                );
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
