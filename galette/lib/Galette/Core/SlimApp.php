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
use Galette\Api\ErrorRenderer;
use Galette\Api\Middleware\FeatureEnabled;
use Galette\Api\Middleware\TokenAuthentication;
use Galette\Core\Routing\RouteCache;
use Galette\Core\Routing\RouteLoader;
use Galette\Debug\DebugBar;
use Galette\Handlers\ErrorHandler;
use Galette\Middleware\Csrf;
use Galette\Middleware\Language;
use Galette\Middleware\RouteGlobals;
use Galette\Middleware\SecurityHeaders;
use Galette\Middleware\Telemetry;
use Galette\Middleware\UpdateAndMaintenance;
use Galette\OAuth\OpenIdAuthentication;
use Galette\Renderers\Html;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RKA\SessionMiddleware;
use Slim\App;
use Slim\Flash\Messages;
use Slim\Routing\RouteCollectorProxy;
use Slim\Middleware\ErrorMiddleware;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

use function DI\factory;
use function Safe\parse_url;

/**
 * Slim application
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class SlimApp
{
    /** Database must be updated, only core routes are available */
    public const string MODE_NEED_UPDATE = 'NEED_UPDATE';
    /** Installation is running */
    public const string MODE_INSTALL = 'INSTALL';
    /** Running from a cron task */
    public const string MODE_CRON = 'CRON';
    /** Answering the REST API, without session */
    public const string MODE_API = 'API';

    /** Path API requests start with, after the base path */
    public const string API_PATH = '/api';
    /** Current API version path */
    public const string API_VERSION_PATH = '/v1';
    /**
     * OAuth endpoints applications call, after the base path: answered without
     * session as the API is, but they do not belong to it
     */
    public const array OAUTH_PATHS = ['/oauth/token', '/oauth/revoke', ...self::OPENID_PATHS];
    /** Those of them that are only needed to sign in, with OpenID Connect */
    public const array OPENID_PATHS = ['/.well-known/openid-configuration', '/oauth/keys', '/oauth/userinfo'];

    /** @var App<ContainerInterface> */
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
        if ($this->mode === self::MODE_API && !isset($_SESSION)) {
            //services built on the session (language, login) get an empty one,
            //never stored: no session is started, no cookie is sent
            $_SESSION = [];
        }

        $builder = new ContainerBuilder();
        $builder->useAttributes(bool: true);
        $builder->addDefinitions(require GALETTE_ROOT . 'includes/dependencies.php');
        $builder->addDefinitions($this->getContainerDefinitions());
        $this->container = $builder->build();
        DebugBar::setContainer($this->container);

        $this->app = Bridge::create($this->container);
        $this->registerTranslation();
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

        if ($this->mode === self::MODE_API) {
            //no session in the API: each request logs in from its token
            $booted[Login::class] = factory(
                fn(ContainerInterface $c): Login => new Login($c->get(Db::class), $c->get(I18n::class))
            );
            $booted[Messages::class] = factory(function (): FlashMessages {
                $storage = [];
                return new FlashMessages($storage);
            });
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
            (new RouteCache())->enable($this->app);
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
        //once every route is registered
        (new RouteCache())->enable($this->app);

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
     * Configure REST API application: base path, middlewares, routes, error handling
     *
     * No session, no CSRF protection, no templates: requests are authenticated
     * with a token each, and answered with JSON.
     *
     * @param ?LoggerInterface $logger Logger for uncaught errors; when null, errors are not logged
     */
    public function configureApi(?LoggerInterface $logger): void
    {
        $this->app->setBasePath(self::detectBasePath());

        $this->app->group(
            self::API_PATH . self::API_VERSION_PATH,
            function (RouteCollectorProxy $group): void {
                (new RouteLoader())->loadApi($group, TokenAuthentication::class);
            }
        );
        (new RouteLoader())->loadOAuth($this->app, OpenIdAuthentication::class);

        $this->app->addBodyParsingMiddleware();
        $this->app->addRoutingMiddleware();
        $this->addApiErrorHandling($logger);
        //outermost: nothing of the API answers while it is disabled; OAuth endpoints
        //are let through, they check it on their own
        $this->app->add(FeatureEnabled::class);
    }

    /**
     * Add error middleware, rendering problem details
     *
     * @param ?LoggerInterface $logger Logger; when null, errors are not logged
     */
    public function addApiErrorHandling(?LoggerInterface $logger): ErrorMiddleware
    {
        $errorMiddleware = $this->addErrorHandling($logger);
        /** @var \Slim\Handlers\ErrorHandler $errorHandler */
        $errorHandler = $errorMiddleware->getDefaultErrorHandler();
        $errorHandler->registerErrorRenderer(ErrorRenderer::CONTENT_TYPE, ErrorRenderer::class);
        $errorHandler->forceContentType(ErrorRenderer::CONTENT_TYPE);
        return $errorMiddleware;
    }

    /**
     * Is current request an API one, or one to an OAuth endpoint?
     *
     * Detected from the requested path, before anything is started: API
     * requests go through the same entry point as web pages, so that web
     * servers rewriting everything to index.php need no change.
     */
    public static function isApiRequest(): bool
    {
        if (!isset($_SERVER['REQUEST_URI'], $_SERVER['SCRIPT_NAME'])) {
            return false;
        }

        $path = (string)parse_url('http://a' . $_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (self::isOAuthPath($path)) {
            return true;
        }
        $path = substr($path, strlen(self::detectBasePath()));
        return $path === self::API_PATH || str_starts_with($path, self::API_PATH . '/');
    }

    /**
     * Is a requested path the one of an OAuth endpoint applications call?
     *
     * @param string       $path  Path, with the base path
     * @param list<string> $paths Paths to look for, all of them by default
     */
    public static function isOAuthPath(string $path, array $paths = self::OAUTH_PATHS): bool
    {
        return in_array(substr($path, strlen(self::detectBasePath())), $paths, strict: true);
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
     * @return App<ContainerInterface>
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
