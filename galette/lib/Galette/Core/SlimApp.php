<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use DI\Bridge\Slim\Bridge;
use DI\Container;
use DI\ContainerBuilder;
use Galette\Debug\DebugBar;
use Galette\Handlers\ErrorHandler;
use Galette\Middleware\Csrf;
use Galette\Middleware\Language;
use Galette\Middleware\RouteGlobals;
use Galette\Middleware\SecurityHeaders;
use Galette\Middleware\Telemetry;
use Galette\Middleware\UpdateAndMaintenance;
use Galette\Renderers\Html;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RKA\SessionMiddleware;
use Slim\App;
use Slim\Middleware\ErrorMiddleware;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

use function DI\factory;
use function Safe\parse_url;

/**
 * Slim application
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @template TContainerInterface of (ContainerInterface|null)
 */
class SlimApp
{
    /** Database must be updated, only core routes are available */
    public const string MODE_NEED_UPDATE = 'NEED_UPDATE';
    /** Installation is running */
    public const string MODE_INSTALL = 'INSTALL';
    /** Running from a cron task */
    public const string MODE_CRON = 'CRON';

    /** @var App<TContainerInterface> */
    private readonly App $app;
    private readonly Container $container;

    /**
     * Create a new Slim application
     *
     * @param Plugins      $plugins     Plugins instance
     * @param string       $mode        Application mode: one of Galette::MODE_* or self::MODE_*
     * @param ?Db          $zdb         Database instance already opened while booting, not to connect twice
     * @param ?Preferences $preferences Preferences already loaded while booting, not to load them twice
     */
    public function __construct(
        protected Plugins $plugins,
        protected string $mode = GALETTE_MODE,
        private readonly ?Db $zdb = null,
        private readonly ?Preferences $preferences = null
    ) {
        $builder = new ContainerBuilder();
        $builder->useAttributes(bool: true);
        $builder->addDefinitions(require GALETTE_ROOT . 'includes/dependencies.php');
        $builder->addDefinitions($this->getContainerDefinitions());
        $this->container = $builder->build();
        DebugBar::setContainer($this->container);

        $this->app = Bridge::create($this->container);
        $this->registerTranslation();
        $this->exposeLegacyGlobals();
    }

    /**
     * Container definitions depending on runtime values
     *
     * @return array<string, mixed>
     */
    protected function getContainerDefinitions(): array
    {
        $booted = [];
        if ($this->zdb !== null) {
            $booted[Db::class] = $this->zdb;
        }
        if ($this->preferences !== null && $this->isFullyBooted()) {
            //built before the container, the booted instance lacks the properties autowiring
            //injects; injectOn() cannot help, it would read this very factory definition
            $preferences = $this->preferences;
            $booted[Preferences::class] = factory(
                fn(Container $c): Preferences => $preferences
                    ->setLogin($c->get(Login::class))
                    ->setI18n($c->get(I18n::class))
                    ->setPreferences($preferences)
            );
        }

        return $booted + [
            'galette.mode' => $this->mode,
            //preferences and plugins cannot be read before the database is up to date
            Csp::class => factory(
                fn(ContainerInterface $c): Csp => $this->isFullyBooted()
                    ? new Csp($c->get(Preferences::class), $c->get(Plugins::class))
                    : new Csp()
            ),
            Plugins::class => factory(function (ContainerInterface $c): Plugins {
                if ($this->isFullyBooted()) {
                    $this->plugins
                        ->setContainer($c)
                        ->loadModules(
                            $c->get(Preferences::class),
                            GALETTE_PLUGINS_PATH,
                            $c->get(I18n::class)->getLongID()
                        );
                }
                return $this->plugins;
            })
        ];
    }

    /**
     * Is application fully booted?
     *
     * Not while installing, nor when database needs an update: preferences,
     * login and plugins cannot be relied on then.
     */
    public function isFullyBooted(): bool
    {
        return $this->mode !== self::MODE_INSTALL
            && $this->mode !== self::MODE_NEED_UPDATE
            && !defined('GALETTE_INSTALLER');
    }

    /**
     * Register translation services the _T() family of functions relies on
     *
     * Translations stored in database are only looked for once it is up to date.
     */
    protected function registerTranslation(): void
    {
        Translation::register(
            $this->container->get(Translator::class),
            $this->isFullyBooted() ? $this->container->get(L10n::class) : null
        );
        $this->container->get(I18n::class)->updateEnv();
    }

    /**
     * Set legacy globals
     *
     * Code that is not built from the container still reads those: list
     * filters, and plugins. Deprecated, get services from the container.
     */
    protected function exposeLegacyGlobals(): void
    {
        //phpcs:disable SlevomatCodingStandard.Variables.UnusedVariable.UnusedVariable -- globals \o/
        global $i18n;
        if ($this->isFullyBooted()) {
            global $zdb, $preferences, $login;
            $zdb = $this->container->get(Db::class);
            $preferences = $this->container->get(Preferences::class);
            $login = $this->container->get(Login::class);
        }
        $i18n = $this->container->get(I18n::class);
        //phpcs:enable
    }

    /**
     * Configure web application: base path, middlewares, routes, error handling
     *
     * Slim runs middlewares last in, first out: the first added ones are the
     * closest to the routes.
     *
     * @param SessionMiddleware $session Session middleware
     * @param LoggerInterface   $logger  Logger for uncaught errors
     */
    public function configure(SessionMiddleware $session, LoggerInterface $logger): void
    {
        $this->app->setBasePath(self::detectBasePath());

        $this->app->add($session);
        $this->app->add(Csrf::class);

        if ($this->mode === self::MODE_NEED_UPDATE) {
            //plugins modules are not loaded before the database is up to date: only
            //core routes are declared, and the update middleware answers them all
            Galette::loadRoutes($this->app);
            $this->app->add($this->container->make(
                UpdateAndMaintenance::class,
                ['callback' => UpdateAndMaintenance::NEED_UPDATE]
            ));
            $this->app->add(SecurityHeaders::class);
            return;
        }

        if (Galette::isUnderMaintenance() && !$this->container->get(Login::class)->isSuperAdmin()) {
            $this->app->add($this->container->make(
                UpdateAndMaintenance::class,
                ['callback' => UpdateAndMaintenance::MAINTENANCE]
            ));
        }

        $this->app->add(Language::class);
        $this->app->add(Telemetry::class);

        Galette::loadRoutes($this->app);

        $this->app->add(RouteGlobals::class);
        $this->app->addRoutingMiddleware();
        //last, so it handles errors from all middlewares added before
        $this->addErrorHandling($logger);
        //after error handling, so it can be used to render errors
        $this->app->add(TwigMiddleware::createFromContainer($this->app, Twig::class));

        //Debug bar, outermost to see final responses
        if (DebugBar::isEnabled()) {
            $this->app->add(\Galette\Middleware\DebugBar::class);
        }

        //outermost, so error pages and debug bar get the headers too
        $this->app->add(SecurityHeaders::class);
    }

    /**
     * Add error middleware, rendering Galette error pages
     *
     * @param ?LoggerInterface $logger Logger; when null, errors are not logged
     */
    public function addErrorHandling(?LoggerInterface $logger): ErrorMiddleware
    {
        $log = $logger !== null;
        $errorMiddleware = $this->app->addErrorMiddleware(
            displayErrorDetails: Galette::isDebugEnabled(),
            logErrors: $log,
            logErrorDetails: $log,
            logger: $logger
        );

        if ($log) {
            $errorHandler = new ErrorHandler(
                $this->app->getCallableResolver(),
                $this->app->getResponseFactory(),
                $logger
            );
            $errorMiddleware->setDefaultErrorHandler($errorHandler);
        } else {
            /** @var \Slim\Handlers\ErrorHandler $errorHandler */
            $errorHandler = $errorMiddleware->getDefaultErrorHandler();
        }
        $errorHandler->registerErrorRenderer('text/html', Html::class);
        //also use Galette error pages for clients that do not negotiate content type (Accept: */*)
        $errorHandler->setDefaultErrorRenderer('text/html', Html::class);

        return $errorMiddleware;
    }

    /**
     * Detect application base path from current request
     */
    public static function detectBasePath(): string
    {
        $uri = (string)parse_url('http://a' . ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (stripos($uri, (string)$_SERVER['SCRIPT_NAME']) === 0) {
            return dirname((string)$_SERVER['SCRIPT_NAME']);
        }

        $scriptDir = str_replace('\\', '/', dirname((string)$_SERVER['SCRIPT_NAME']));
        if ($scriptDir !== '/' && stripos($uri, $scriptDir) === 0) {
            return $scriptDir;
        }

        return '';
    }

    /**
     * Get Slim application
     *
     * @return App<TContainerInterface>
     */
    public function getApp(): App
    {
        return $this->app;
    }

    /**
     * Get container
     */
    public function getContainer(): Container
    {
        return $this->container;
    }
}
