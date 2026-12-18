<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers\Crud;

use Analog\Analog;
use DI\Attribute\Inject;
use Galette\Controllers\Attributes\Route;
use Galette\Controllers\CrudController;
use Galette\Entity\ApiToken;
use Galette\Entity\OAuthClient;
use Galette\OAuth\ApplicationModel;
use Galette\OAuth\ImportedApplication;
use Galette\OAuth\MemberAccess;
use Galette\OAuth\OpenIdProvider;
use Galette\OAuth\PluginImport;
use Galette\OAuth\ServerFactory;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Symfony\Component\Yaml\Exception\ParseException;

/**
 * Applications members can give an access to the API
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[Route(
    name: 'removeOauthClient',
    pattern: '/oauth/clients/remove/{id:\d+}',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'doRemoveOauthClient',
    pattern: '/oauth/clients/remove/{id:\d+}',
    methods: ['POST'],
    handler: 'delete'
)]
class OAuthClientsController extends CrudController
{
    #[Inject]
    protected ServerFactory $server_factory;
    #[Inject]
    protected OpenIdProvider $provider;
    #[Inject]
    protected PluginImport $plugin_import;

    // CRUD - Create

    /**
     * Add page
     */
    #[Route(
        name: 'addOauthClient',
        pattern: '/oauth/clients/add',
        methods: ['GET']
    )]
    public function add(Request $request, Response $response): Response
    {
        $this->ensureEnabled($request);
        $client = new OAuthClient($this->zdb);
        if (!$this->provider->isAvailable()) {
            return $this->renderForm($response, $client);
        }

        $model = $this->getModel($request->getQueryParams());
        if ($model === null) {
            $this->view->render(
                $response,
                'pages/oauth_client_model.html.twig',
                [
                    'page_title' => _T('New application'),
                    'models' => ApplicationModel::cases(),
                    'needs_url' => $this->needsURL()
                ]
            );
            return $response;
        }
        $client
            ->setName($model->getName())
            ->setScopes($model->getScopes())
            ->setConfidential(confidential: true);
        return $this->renderForm($response, $client, $model);
    }

    /**
     * Add action
     */
    #[Route(
        name: 'doAddOauthClient',
        pattern: '/oauth/clients/add',
        methods: ['POST']
    )]
    public function doAdd(Request $request, Response $response): Response
    {
        $this->ensureEnabled($request);
        return $this->store($request, $response, new OAuthClient($this->zdb));
    }

    // /CRUD - Create
    // CRUD - Read

    /**
     * Applications list page
     *
     * @param string|null     $option Unused
     * @param int|string|null $value  Unused
     */
    #[Route(
        name: 'oauthClients',
        pattern: '/oauth/clients',
        methods: ['GET']
    )]
    public function list(Request $request, Response $response, ?string $option = null, int|string|null $value = null): Response
    {
        $this->ensureEnabled($request);
        $this->view->render(
            $response,
            'pages/oauth_clients_list.html.twig',
            [
                'page_title' => _T('Applications'),
                'clients' => OAuthClient::getList($this->zdb),
                'levels' => MemberAccess::describeLevels(),
                'importable' => $this->readPlugin() !== [],
                'needs_url' => $this->needsURL(),
                'api_disabled' => !$this->preferences->pref_api_enabled
                    && in_array(ApiToken::SCOPE_READ, $this->server_factory->getScopes(), strict: true),
                'sign_in_disabled' => $this->provider->isAvailable() && !$this->provider->isEnabled()
            ]
        );
        return $response;
    }

    /**
     * Show what would be imported from the OAuth2 plugin
     */
    #[Route(
        name: 'importOauthClients',
        pattern: '/oauth/clients/import',
        methods: ['GET']
    )]
    public function import(Request $request, Response $response): Response
    {
        $this->ensureEnabled($request);
        $applications = $this->readPlugin();
        if ($applications === []) {
            throw new HttpNotFoundException($request);
        }
        $this->view->render(
            $response,
            'pages/oauth_clients_import.html.twig',
            [
                'page_title' => _T('Import applications of the OAuth2 plugin'),
                'applications' => $applications,
                'levels' => MemberAccess::describeLevels(),
                'scopes_labels' => OpenIdProvider::describeScopes()
            ]
        );
        return $response;
    }

    /**
     * Import applications from the OAuth2 plugin
     */
    #[Route(
        name: 'doImportOauthClients',
        pattern: '/oauth/clients/import',
        methods: ['POST']
    )]
    public function doImport(Request $request, Response $response): Response
    {
        $this->ensureEnabled($request);
        $count = $this->plugin_import->import($this->readPlugin());
        return $this->redirect(
            response: $response,
            redirect_url: $this->redirectUri([]),
            successes: [
                sprintf(
                    //TRANS: %1$d is the number of applications
                    _Tn('%1$d application has been imported.', '%1$d applications have been imported.', $count),
                    $count
                )
            ]
        );
    }

    /**
     * Get the applications of the OAuth2 plugin
     *
     * @return list<ImportedApplication> Empty as well when all of them have been imported
     */
    private function readPlugin(): array
    {
        $file = $this->provider->isAvailable() ? $this->plugin_import->findFile() : null;
        if ($file === null) {
            return [];
        }
        try {
            $applications = $this->plugin_import->read($file);
        } catch (ParseException $e) {
            // no log: the exception quotes the file, that holds secrets
            Analog::log(
                sprintf('Configuration of the OAuth2 plugin cannot be read, see line %d.', $e->getParsedLine()),
                Analog::WARNING
            );
            return [];
        }
        $left = array_filter($applications, static fn(ImportedApplication $application): bool => $application->client !== null);
        return $left === [] ? [] : $applications;
    }

    /**
     * Filtering: no filters
     */
    public function filter(Request $request, Response $response): Response
    {
        throw new HttpNotFoundException($request);
    }

    // /CRUD - Read
    // CRUD - Update

    /**
     * Edit page
     *
     * @param int $id Application id
     */
    #[Route(
        name: 'editOauthClient',
        pattern: '/oauth/clients/edit/{id:\d+}',
        methods: ['GET']
    )]
    public function edit(Request $request, Response $response, int $id): Response
    {
        $this->ensureEnabled($request);
        return $this->renderForm($response, $this->loadClient($id) ?? throw new HttpNotFoundException($request));
    }

    /**
     * Edit action
     *
     * @param int $id Application id
     */
    #[Route(
        name: 'doEditOauthClient',
        pattern: '/oauth/clients/edit/{id:\d+}',
        methods: ['POST']
    )]
    public function doEdit(Request $request, Response $response, int $id): Response
    {
        $this->ensureEnabled($request);
        return $this->store($request, $response, $this->loadClient($id) ?? throw new HttpNotFoundException($request));
    }

    /**
     * Replace the secret of an application, and show the new one this once
     *
     * @param int $id Application id
     */
    #[Route(
        name: 'doRenewOauthClientSecret',
        pattern: '/oauth/clients/secret/{id:\d+}',
        methods: ['POST']
    )]
    public function renewSecret(Request $request, Response $response, int $id): Response
    {
        $this->ensureEnabled($request);
        $client = $this->loadClient($id) ?? throw new HttpNotFoundException($request);
        if (!isset($this->getPostedData($request)['confirm'])) {
            return $this->redirect(
                response: $response,
                redirect_url: $this->routeparser->urlFor('editOauthClient', ['id' => (string)$id]),
                errors: [_T('Confirm that you can change the settings of the application.')]
            );
        }
        if (!$client->renewSecret()) {
            throw new HttpNotFoundException($request);
        }
        $this->history->add(_T('Secret of an application replaced'), $client->getName());
        return $this->renderSecret($response, $client, _T('New secret'));
    }

    // /CRUD - Update
    // CRUD - Delete

    /**
     * Removal confirmation
     */
    public function confirmDelete(Request $request, Response $response): Response
    {
        $this->ensureExists($request);
        return parent::confirmDelete($request, $response);
    }

    /**
     * Removal
     */
    public function delete(Request $request, Response $response): Response
    {
        $this->ensureExists($request);
        return parent::delete($request, $response);
    }

    /**
     * Get redirection URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function redirectUri(array $args): string
    {
        return $this->routeparser->urlFor('oauthClients');
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor('doRemoveOauthClient', ['id' => (string)$args['id']]);
    }

    /**
     * Get confirmation removal page title
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function confirmRemoveTitle(array $args): string
    {
        return sprintf(
            //TRANS: %1$s is the name of an application
            _T('Remove application %1$s, and revoke all its accesses'),
            $this->loadClient((int)$args['id'])?->getName() ?? ''
        );
    }

    /**
     * Remove an application, along with the tokens it has been given
     *
     * @param array<string,mixed> $args Route arguments
     * @param array<string,mixed> $post POST values
     */
    protected function doDelete(array $args, array $post): bool
    {
        $client = $this->loadClient((int)$args['id']);
        if ($client === null || !$client->delete()) {
            return false;
        }
        $this->history->add(_T('Application removed'), $client->getName());
        return true;
    }

    // /CRUD - Delete

    /**
     * Store an application from posted values
     *
     * @param Request     $request  Request
     * @param Response    $response Response
     * @param OAuthClient $client   Application
     */
    private function store(Request $request, Response $response, OAuthClient $client): Response
    {
        $post = $this->getPostedData($request);
        if (isset($post['cancel'])) {
            return $this->redirectToCancelUri($request, $response);
        }

        $is_new = $client->isNew();
        $model = $is_new ? $this->getModel($post) : null;
        $address = trim((string)($post['address'] ?? ''));
        $client
            ->setName((string)($post['name'] ?? ''))
            ->setConfidential(isset($post['confidential']))
            ->setActive(isset($post['active']))
            ->setTrusted(isset($post['trusted']))
            ->setAccessLevel((string)($post['access_level'] ?? $client->getAccessLevel()))
            ->setScopes($this->getPostedScopes($post, $client));
        $this->setAddresses(client: $client, post: $post, model: $model, address: $address);

        $errors = $client->validate();
        if ($errors === [] && !$client->save()) {
            $errors[] = _T('An error occurred while storing the application.');
        }
        if ($errors !== []) {
            foreach ($errors as $error) {
                //messages are displayed as HTML, and some hold what was submitted
                $this->flash->addMessageNow('error_detected', htmlspecialchars($error));
            }
            return $this->renderForm(response: $response, client: $client, model: $model, address: $address);
        }

        $this->history->add($is_new ? _T('Application added') : _T('Application changed'), $client->getName());

        if ($is_new) {
            return $this->renderSecret($response, $client, _T('Application added'));
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->redirectUri([]),
            successes: [_T('Application has been stored.')]
        );
    }

    /**
     * Set where members are sent back to: from the address of a common site, or as it has been typed
     *
     * @param OAuthClient          $client  Application
     * @param array<string, mixed> $post    Posted values
     * @param ?ApplicationModel    $model   Kind of site being added
     * @param string               $address Address of the site
     */
    private function setAddresses(OAuthClient $client, array $post, ?ApplicationModel $model, string $address): void
    {
        if ($model !== null && $model !== ApplicationModel::Other) {
            $client
                ->setRedirectUris(implode("\n", $address !== '' ? $model->getRedirectUris($address) : []))
                ->setLogoutUris(implode("\n", $address !== '' ? $model->getLogoutUris($address, $this->preferences->pref_lang) : []));
        } else {
            $client->setRedirectUris((string)($post['redirect_uris'] ?? ''));
            if (isset($post['logout_uris'])) {
                //not on the form while signing in is turned off
                $client->setLogoutUris((string)$post['logout_uris']);
            }
        }
    }

    /**
     * Display what must be entered in the settings of an application
     *
     * Rendered straight away rather than through a redirect: the secret is only
     * ever held in this response, never in the session.
     *
     * @param Response    $response Response
     * @param OAuthClient $client   Application
     * @param string      $title    Page title
     */
    private function renderSecret(Response $response, OAuthClient $client, string $title): Response
    {
        $this->view->render(
            $response,
            'pages/oauth_client_created.html.twig',
            [
                'page_title' => $title,
                'client' => $client,
                'issuer' => $this->provider->isAvailable() ? $this->provider->getIssuer() : null
            ]
        );
        return $response;
    }

    /**
     * Get the kind of site being added
     *
     * @param array<string, mixed> $params Query parameters, or posted values
     */
    private function getModel(array $params): ?ApplicationModel
    {
        $model = $params['model'] ?? null;
        return is_string($model) && $this->provider->isAvailable() ? ApplicationModel::tryFrom($model) : null;
    }

    /**
     * Get the scopes chosen for an application
     *
     * @param array<string, mixed> $post   Posted values
     * @param OAuthClient          $client Application
     *
     * @return list<string>
     */
    private function getPostedScopes(array $post, OAuthClient $client): array
    {
        $enabled = $this->server_factory->getScopes();
        if (count($enabled) === 1) {
            //no choice on the form
            return $client->isNew() ? $enabled : $client->getScopes();
        }

        $posted = is_array($post['scopes'] ?? null) ? $post['scopes'] : [];
        $scopes = array_values(array_intersect($enabled, $posted));
        if (array_intersect($scopes, OpenIdProvider::SCOPES) !== []) {
            //data only goes to sites members sign in on
            array_unshift($scopes, OpenIdProvider::SCOPE_OPENID);
        }
        //those of a feature turned off for now are kept
        return array_values(array_unique([...$scopes, ...array_diff($client->isNew() ? [] : $client->getScopes(), $enabled)]));
    }

    /**
     * Must the address of the instance be set before anybody can sign in?
     */
    private function needsURL(): bool
    {
        return $this->provider->isAvailable() && $this->provider->getIssuer() === null;
    }

    /**
     * Display form
     *
     * @param Response          $response Response
     * @param OAuthClient       $client   Application
     * @param ?ApplicationModel $model    Kind of site being added
     * @param string            $address  Address of the site
     */
    private function renderForm(
        Response $response,
        OAuthClient $client,
        ?ApplicationModel $model = null,
        string $address = ''
    ): Response {
        $this->view->render(
            $response,
            'pages/oauth_client_form.html.twig',
            [
                'page_title' => $client->isNew() ? _T('New application') : _T('Edit application'),
                'client' => $client,
                'model' => $model,
                'address' => $address,
                'levels' => MemberAccess::describeLevels(),
                'openid' => $this->provider->isAvailable(),
                'scopes' => $this->server_factory->getScopes(),
                'scopes_labels' => OpenIdProvider::describeScopes(),
                'needs_url' => $this->needsURL()
            ]
        );
        return $response;
    }

    /**
     * Load an application, without complaining when it does not exist
     *
     * @param int $id Application id
     */
    private function loadClient(int $id): ?OAuthClient
    {
        $select = $this->zdb->select(OAuthClient::TABLE);
        $select->where([OAuthClient::PK => $id]);
        $row = $this->zdb->execute($select)->current();
        return $row === null ? null : new OAuthClient($this->zdb, $row);
    }

    /**
     * Answer 404 when applications cannot be authorized
     *
     * @param Request $request Request
     */
    private function ensureEnabled(Request $request): void
    {
        if (!$this->server_factory->isEnabled()) {
            throw new HttpNotFoundException($request);
        }
    }

    /**
     * Answer 404 for an application that does not exist
     *
     * @param Request $request Request
     */
    private function ensureExists(Request $request): void
    {
        $this->ensureEnabled($request);
        if ($this->loadClient((int)($this->getArgs($request)['id'] ?? 0)) === null) {
            throw new HttpNotFoundException($request);
        }
    }
}
