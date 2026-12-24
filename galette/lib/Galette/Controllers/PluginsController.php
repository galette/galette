<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Galette\Controllers\Attributes\Route;
use Galette\Core\Plugins;
use Throwable;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Core\Galette;
use Galette\Core\PluginInstall;
use Analog\Analog;
use Galette\Core\Logs;
use Galette\Util\Release;

use function Safe\file_get_contents;

/**
 * Galette plugins controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class PluginsController extends AbstractController
{
    /**
     * Plugins page
     */
    #[Route(
        name: 'plugins',
        pattern: '/plugins',
        methods: ['GET']
    )]
    public function showPlugins(Response $response, Release $release): Response
    {
        $plugins = $this->plugins;

        $plugins_list = $plugins->getActiveModules();
        $disabled_plugins = $plugins->getDisabledModules();

        $plugins_updates = [];
        $plugins_releases_status = [];
        try {
            $plugins_updates = $release->getPluginsUpdates();
            $plugins_releases_status = $release->getPluginsReleasesStatus();
        } catch (Throwable $e) {
            Logs::exception($e, 'Error looking for new plugins releases', Analog::ERROR);
        }

        // display page
        $this->view->render(
            $response,
            'pages/plugins.html.twig',
            [
                'page_title'            => _T("Plugins"),
                'plugins_list'          => $plugins_list,
                'plugins_disabled_list' => $disabled_plugins,
                'plugins_updates'       => $plugins_updates,
                'plugins_releases_status' => $plugins_releases_status,
                'pending_db_updates'    => $plugins->getPendingDatabaseUpdates(),
                'documentation'         => 'plugins/#plugins-management-interface'
            ]
        );
        return $response;
    }

    /**
     * Plugins activation/deactivation
     */
    #[Route(
        name: 'pluginsActivation',
        pattern: '/plugins/{action:activate|deactivate}/{module_id}',
        methods: ['POST']
    )]
    public function togglePlugin(Response $response, string $action, string $module_id): Response
    {
        $error_detected = [];
        $success_detected = [];
        $warning_detected = [];
        $redirect_url = $this->routeparser->urlFor('plugins');

        if (!Galette::isDemo()) {
            $done = $this->switchPlugin(
                action: $action,
                module_id: $module_id,
                successes: $success_detected,
                errors: $error_detected
            );
            $db_warning = $done && $action == 'activate' ? $this->getPendingDbInitMessage($module_id) : null;
            if ($db_warning !== null) {
                //plugin is not enabled yet: its database comes first
                $success_detected = [];
                $warning_detected[] = $db_warning;
                $redirect_url .= '?' . http_build_query(['initdb' => $module_id]);
            }
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            successes: $success_detected,
            warnings: $warning_detected,
            errors: $error_detected
        );
    }

    /**
     * Activate or deactivate a plugin, then reload plugins
     *
     * @param string   $action    Either activate or deactivate
     * @param string   $module_id Plugin identifier
     * @param string[] $successes Successes to report
     * @param string[] $errors    Errors to report
     *
     * @return bool true if plugin has been activated or deactivated
     */
    private function switchPlugin(string $action, string $module_id, array &$successes, array &$errors): bool
    {
        try {
            if ($action == 'activate') {
                $this->plugins->activateModule($module_id);
                $successes[] = sprintf(_T('Plugin %1$s has been enabled'), $module_id);
            } else {
                $this->plugins->deactivateModule($module_id);
                $successes[] = sprintf(_T('Plugin %1$s has been disabled'), $module_id);
            }
        } catch (Throwable $e) {
            Logs::exception($e, sprintf('Unable to %1$s plugin %2$s', $action, $module_id), Analog::ERROR);
            $errors[] = $e->getMessage();
            return false;
        }

        //plugins have to be reloaded once one has been (de)activated,
        //from scratch: their previous disabled causes are outdated
        $this->plugins->resetModulesList();
        $this->plugins->loadModules($this->preferences, GALETTE_PLUGINS_PATH, $this->i18n->getLongID());
        return true;
    }

    /**
     * Message explaining a plugin database must be installed or updated before it can be used
     *
     * @param string $module_id Plugin identifier
     *
     * @return ?string null if plugin database does not need to be installed nor updated
     */
    private function getPendingDbInitMessage(string $module_id): ?string
    {
        if (!$this->plugins->moduleExists($module_id) || !$this->plugins->isDisabled($module_id)) {
            return null;
        }

        return match ($this->plugins->getDisabledCause($module_id)) {
            Plugins::DISABLED_NOT_INSTALLED => sprintf(
                _T('Plugin %1$s database must be installed before it can be used.'),
                $module_id
            ),
            Plugins::DISABLED_NOT_UP2DATE => sprintf(
                _T('Plugin %1$s database must be updated before it can be used.'),
                $module_id
            ),
            default => null,
        };
    }

    /**
     * Plugins database activation
     *
     * @param string $id Plugin id
     */
    #[Route(
        name: 'pluginInitDb',
        pattern: '/plugins/initialize-database/{id}',
        methods: ['GET', 'POST']
    )]
    public function initPluginDb(Request $request, Response $response, string $id): Response
    {
        if (Galette::isDemo()) {
            Analog::log(
                'Trying to access plugin database initialization in DEMO mode.',
                Analog::WARNING
            );
            throw new HttpForbiddenException($request);
        }

        $this->checkPluginDbInitAllowed($request, $id);
        $plugin = $this->plugins->getModule($id);

        return $this->initPluginsDb(
            request: $request,
            response: $response,
            ids: [$id],
            form_url: $this->routeparser->urlFor('pluginInitDb', ['id' => $id]),
            page_title: sprintf(_T('Plugin database initialization: %1$s'), $plugin['name'])
        );
    }

    /**
     * Update database of all plugins that are not up to date
     */
    #[Route(
        name: 'pluginsUpdateAllDb',
        pattern: '/plugins/update-db',
        methods: ['GET', 'POST']
    )]
    public function updateAllPluginsDb(Request $request, Response $response): Response
    {
        if (Galette::isDemo()) {
            Analog::log(
                'Trying to access plugins database update in DEMO mode.',
                Analog::WARNING
            );
            throw new HttpForbiddenException($request);
        }

        $ids = $this->plugins->getPendingDatabaseUpdates();
        if ($request->getMethod() === 'POST') {
            //only plugins that were displayed for confirmation, not those that became outdated meanwhile
            $confirmed = array_map(strval(...), (array)($this->getPostedData($request)['plugins'] ?? []));
            $ids = array_values(array_intersect($ids, $confirmed));
        }
        if ($ids === []) {
            Analog::log('No plugin database to update.', Analog::WARNING);
            throw new HttpNotFoundException($request);
        }

        return $this->initPluginsDb(
            request: $request,
            response: $response,
            ids: $ids,
            form_url: $this->routeparser->urlFor('pluginsUpdateAllDb'),
            page_title: _T('Plugins database update')
        );
    }

    /**
     * Confirm, check permissions, then install or update database of plugins
     *
     * Each plugin is installed or updated depending on its current state.
     *
     * @param Request      $request    PSR Request
     * @param Response     $response   PSR Response
     * @param list<string> $ids        Plugins identifiers, already checked
     * @param string       $form_url   URL the confirmation is posted to
     * @param string       $page_title Page title
     */
    private function initPluginsDb(
        Request $request,
        Response $response,
        array $ids,
        string $form_url,
        string $page_title
    ): Response {
        $params = [];
        [$items, $checker] = $this->preparePluginsDb($ids);
        if ($checker === null) {
            throw new HttpNotFoundException($request);
        }

        $step = 'confirm';
        $post = $this->getPostedData($request);
        if ($request->getMethod() === 'POST' && isset($post['confirm'])) {
            $db_checks = $checker->checkDbPermissions($this->zdb);
            if (!$db_checks['ok']) {
                $step = 'perms';
                $params['db_checks'] = $db_checks;
                if (!$db_checks['supported']) {
                    $params['unsupported_message'] = $this->zdb->getUnsupportedMessage();
                }
            } else {
                $step = 'done';
                $params['results'] = PluginInstall::runAll(
                    zdb: $this->zdb,
                    plugins: $this->plugins,
                    i18n: $this->i18n,
                    ids: $ids
                );
            }
        }

        $params += [
            'page_title'    => $page_title,
            'step'          => $step,
            'items'         => $items,
            'upgrade'       => $checker->isUpgrade(),
            'form_url'      => $form_url,
            'mode'          => (($this->isAjax($request)) ? 'ajax' : ''),
            'install'       => $checker,
        ];

        // display page
        $this->view->render(
            $response,
            'modals/plugin_initdb.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Prepare database installation of plugins
     *
     * @param list<string> $ids Plugins identifiers
     *
     * @return array{array<string, array{name: string, upgrade: bool, installed_version: ?string, dbversion: ?float}>, ?PluginInstall}
     *         Plugins to display, and installation to check database permissions with
     */
    private function preparePluginsDb(array $ids): array
    {
        $items = [];
        $checker = null;
        foreach ($ids as $plugid) {
            $install = (new PluginInstall())->prepareFor($this->plugins, $plugid, $this->i18n);
            $module = $this->plugins->getModule($plugid);
            $items[$plugid] = [
                'name' => $module['name'],
                'upgrade' => $install->isUpgrade(),
                'installed_version' => $install->isUpgrade() ? $this->plugins->getInstalledDbVersion($plugid) : null,
                'dbversion' => $module['dbversion'],
            ];
            //updates require more permissions (ALTER) than installations
            if ($checker === null || $install->isUpgrade()) {
                $checker = $install;
            }
        }
        return [$items, $checker];
    }

    /**
     * Check plugin database can be initialized
     *
     * @param Request $request PSR Request
     * @param string  $plugid  Plugin identifier
     */
    private function checkPluginDbInitAllowed(Request $request, string $plugid): void
    {
        if (!$this->plugins->moduleExists($plugid)) {
            Analog::log(
                'Unable to load plugin `' . $plugid . '`!',
                Analog::URGENT
            );
            throw new HttpNotFoundException($request);
        }

        // Reject plugins that are up to date, or that cannot be installed or updated
        // due to missing files or incompatibility. Only plugins that are
        // installable/upgradable should reach the database initialization step.
        if (!$this->plugins->isDisabled($plugid)) {
            Analog::log(
                'Plugin `' . $plugid . '` is up to date and cannot be initialized.',
                Analog::WARNING
            );

            throw new HttpNotFoundException($request);
        }
        if (!in_array($this->plugins->getDisabledCause($plugid), [Plugins::DISABLED_NOT_INSTALLED, Plugins::DISABLED_NOT_UP2DATE], strict: true)) {
            Analog::log(
                'Plugin `' . $plugid . '` is disabled and cannot be initialized (reason: '
                . $this->plugins->getDisabledCause($plugid) . ').',
                Analog::WARNING
            );

            throw new HttpNotFoundException($request);
        }

        // If available, ensure the plugin actually uses a database before offering
        // database initialization.
        if (!$this->plugins->needsDatabase($plugid)) {
            Analog::log(
                'Database initialization requested for plugin `' . $plugid
                . '` that does not require a database.',
                Analog::WARNING
            );

            throw new HttpBadRequestException($request);
        }
    }

    /**
     * Plugin info page
     *
     * @param string $route Plugin route identifier
     */
    #[Route(
        name: 'pluginInfo',
        pattern: '/plugins/{route}',
        methods: ['GET'],
        fallback: true
    )]
    public function pluginInfo(Request $request, Response $response, Release $release, string $route): Response
    {
        $module = null;
        $module_id = null;
        foreach ($this->plugins->getActiveModules() as $id => $mod) {
            if ($mod['route'] === $route) {
                $module = $mod;
                $module_id = $id;
                break;
            }
        }

        if ($module === null) {
            throw new HttpNotFoundException($request);
        }

        $params = [
            'page_title' => $module['name'],
            'name'       => $module['name'],
            'version'    => $module['version'],
            'date'       => $module['date'],
            'author'     => $module['author'],
        ];
        if ($this->accessControl->can('plugin:manage')) {
            $params['module'] = $module;
            try {
                $params['release_update'] = $release->getPluginsUpdates()[$module_id] ?? null;
                $params['release_status'] = $release->getPluginsReleasesStatus()[$module_id] ?? null;
            } catch (Throwable $e) {
                Logs::exception($e, 'Error looking for new plugin release', Analog::ERROR);
            }
        }

        $this->view->render(
            $response,
            'pages/plugin_info.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Serve a plugin static resource (CSS, JS, image, font, ...).
     *
     * @param string $plugin Plugin identifier
     * @param string $path   Path of the resource within the plugin
     */
    #[Route(
        name: 'plugin_res',
        pattern: '/plugins/{plugin}/res/{path:.*}',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function resource(Request $request, Response $response, string $plugin, string $path): Response
    {
        $ext = pathinfo($path)['extension'] ?? '';
        $auth_ext = [
            'js'    => 'text/javascript',
            'css'   => 'text/css',
            'png'   => 'image/png',
            'jpg'   => 'image/jpg',
            'jpeg'  => 'image/jpg',
            'gif'   => 'image/gif',
            'svg'   => 'image/svg+xml',
            'map'   => 'application/json',
            'woff'  => 'application/font-woff',
            'woff2' => 'application/font-woff2'
        ];
        if (str_contains($path, '../') || !isset($auth_ext[$ext])) {
            Analog::log(
                sprintf('Invalid extension %1$s (%2$s)!', $ext, $path),
                Analog::WARNING
            );
            throw new HttpNotFoundException($request);
        }

        try {
            $file = $this->plugins->getFile($plugin, $path);
        } catch (Throwable $e) {
            Analog::log(
                sprintf(
                    'Unable to serve resource `%1$s` from plugin `%2$s`: %3$s',
                    $path,
                    $plugin,
                    $e->getMessage()
                ),
                Analog::WARNING
            );
            throw new HttpNotFoundException($request, previous: $e);
        }

        $response = $response->withHeader('Content-type', $auth_ext[$ext]);
        $response->getBody()->write(file_get_contents($file));
        return $response;
    }
}
