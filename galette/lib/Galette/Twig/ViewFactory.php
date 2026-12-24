<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Twig;

use Galette\Core\Db;
use Galette\Core\FirstLaunch;
use Galette\Core\Galette;
use Galette\Core\I18n;
use Galette\Core\Install;
use Galette\Core\Login;
use Galette\Core\Logo;
use Galette\Core\Plugins;
use Galette\Core\Preferences;
use Galette\Core\Themes;
use Galette\Debug\DebugBar;
use Galette\Util\Telemetry;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RKA\Session;
use Slim\Flash\Messages;
use Slim\Views\Twig;
use Twig\Extension\DebugExtension;
use Twig\Loader\FilesystemLoader;
use Twig\Extra\Intl\IntlExtension;
use Twig\Extra\String\StringExtension;

/**
 * Builds the Twig view: templates paths (core and plugins), extensions and globals
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ViewFactory
{
    /**
     * Create the Twig view
     *
     * @param ContainerInterface $c Container instance
     */
    public function create(ContainerInterface $c): Twig
    {
        /** @var Plugins $plugins */
        $plugins = $c->get(Plugins::class);
        /** @var Preferences $preferences */
        $preferences = $c->get(Preferences::class);
        /** @var I18n $i18n */
        $i18n = $c->get(I18n::class);
        /** @var Login $login */
        $login = $c->get(Login::class);

        $view = new Twig(
            $this->getLoader($plugins, Themes::current()),
            [
                'cache' => rtrim(GALETTE_CACHE_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'templates',
                'debug' => Galette::isDebugEnabled(),
                'strict_variables' => Galette::isDebugEnabled()
            ]
        );

        //Twig extensions
        $view->addExtension($c->get(GettextExtension::class));
        $view->addExtension($c->get(StaticExtension::class));
        $view->addExtension($c->get(CspExtension::class));
        $view->addExtension($c->get(AccessControlExtension::class));
        $view->addExtension($c->get(NavigationExtension::class));
        $view->addExtension($c->get(CurrencyExtension::class));
        $view->addExtension(new ThemeExtension());
        $view->addExtension(new StringExtension());
        $view->addExtension(new IntlExtension());
        if (Galette::isDebugEnabled()) {
            $view->addExtension(new DebugExtension());
            if (class_exists(\AlisQI\TwigQI\Extension::class)) {
                $view->addExtension(new \AlisQI\TwigQI\Extension($c->get(LoggerInterface::class)));
            }
            $profiler = DebugBar::getTwigExtension();
            if ($profiler !== null) {
                $view->addExtension($profiler);
            }
        }

        //Twig globals
        $env = $view->getEnvironment();
        $env->addGlobal('flash', $c->get(Messages::class));
        $env->addGlobal('login', $login);
        $env->addGlobal('logo', $c->get(Logo::class));
        $env->addGlobal('plugin_headers', $plugins->getTplHeaders($view->getLoader()));
        $env->addGlobal('plugin_scripts', $plugins->getTplScripts($view->getLoader()));
        $env->addGlobal('display_version', Galette::gitVersion(time: false));
        $env->addGlobal('languages', $i18n->getList());
        $env->addGlobal('i18n', $i18n);
        $env->addGlobal('plugins', $plugins);
        $env->addGlobal('preferences', $preferences);
        $env->addGlobal('first_launch_assistant', $c->get(FirstLaunch::class));
        $env->addGlobal('existing_mailing', $c->get(Session::class)->mailing !== null);
        $env->addGlobal('installer_enabled', (new Install())->isInstallEnabled());
        $env->addGlobal('html_editor', value: false);
        $env->addGlobal('require_charts', value: false);
        $env->addGlobal('require_mass', value: false);
        $env->addGlobal('require_maps', value: false);
        $env->addGlobal('autocomplete', value: false);
        $env->addGlobal('debugbar_available', DebugBar::isEnabled());
        $env->addGlobal('debugbar_active', DebugBar::isActive($c->get(Session::class), $login));
        if ($login->isAdmin() && $preferences->pref_telemetry_date) {
            $telemetry = new Telemetry(
                $c->get(Db::class),
                $preferences,
                $plugins
            );
            if ($telemetry->shouldRenew()) {
                $env->addGlobal('renew_telemetry', value: true);
            }
        }

        $env->addGlobal('cur_route', value: null);
        $env->addGlobal('cur_subroute', value: null);
        $env->addGlobal('navigate', value: null);

        //TRANS: see https://fomantic-ui.com/modules/calendar.html#custom-format - must be the same as Y-m-d for PHP https://www.php.net/manual/datetime.format.php
        $env->addGlobal('fui_dateformatter', __("YYYY-MM-DD"));

        return $view;
    }

    /**
     * Get templates loader, with the templates paths of the core and plugins for a theme
     *
     * @param Plugins $plugins Plugins instance
     * @param string  $theme   Theme name
     */
    public function getLoader(Plugins $plugins, string $theme): FilesystemLoader
    {
        $loader = new FilesystemLoader();
        foreach ($this->getTemplatesPaths($plugins, $theme) as $namespace => $paths) {
            $loader->setPaths($paths, $namespace);
        }
        return $loader;
    }

    /**
     * Get templates paths for each Twig namespace, by priority:
     * the theme ones if they exist, then the base ones.
     * Twig takes the first template found: a theme only overrides what it needs.
     *
     * @param Plugins $plugins Plugins instance
     * @param string  $theme   Theme name
     *
     * @return array<string, string[]>
     */
    public function getTemplatesPaths(Plugins $plugins, string $theme): array
    {
        $templates = ['__main__' => Themes::templatesPaths(GALETTE_TPL_THEME_DIR, $theme)];
        foreach (array_keys($plugins->getActiveModules()) as $module_id) {
            $paths = $plugins->getTemplatesPaths($module_id, $theme);
            if ($paths === []) {
                continue;
            }
            $templates[$plugins->getClassName($module_id)] = $paths;
        }
        return $templates;
    }
}
