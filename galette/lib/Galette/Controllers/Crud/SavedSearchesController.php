<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers\Crud;

use Throwable;
use Galette\Controllers\Attributes\Route;
use Galette\Controllers\CrudController;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Entity\SavedSearch;
use Galette\Filters\AdvancedMembersList;
use Galette\Filters\MembersList;
use Galette\Filters\SavedSearchesList;
use Galette\Repository\SavedSearches;
use Analog\Analog;
use Galette\Core\Logs;

use function Safe\json_encode;

/**
 * Galette saved searches controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

#[Route(
    name: 'removeSearch',
    pattern: '/search/remove/{id:\d+}',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'removeSearches',
    pattern: '/searches/remove',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'doRemoveSearch',
    pattern: '/search/remove[/{id:\d+}]',
    methods: ['POST'],
    handler: 'delete'
)]
class SavedSearchesController extends CrudController
{
    // CRUD - Create

    /**
     * Add page
     */
    public function add(Request $request, Response $response): Response
    {
        //no new page (included on list), just to satisfy inheritance
        return $response;
    }

    /**
     * Add action
     */
    #[Route(
        name: 'saveSearch',
        pattern: '/save-search',
        methods: ['GET', 'POST'],
        requiresAuth: true
    )]
    public function doAdd(Request $request, Response $response): Response
    {
        $post = $request->getMethod() === 'POST' ? $this->getPostedData($request) : $request->getQueryParams();

        $name = null;
        if (isset($post['search_title'])) {
            $name = $post['search_title'];
            unset($post['search_title']);
        }

        //when using advanced search, no parameters are sent
        if (isset($post['advanced_search'])) {
            $post = $this->getCurrentSearchParameters() ?? [];
        }

        //reformat, add required infos
        $post = [
            'parameters'    => $post,
            'form'          => 'Adherent',
            'name'          => $name
        ];

        $sco = new SavedSearch($this->zdb, $this->login, $this->preferences);
        if ($check = $sco->check($post)) {
            if (!$sco->store()) {
                $this->flash->addMessage(
                    'warning_detected',
                    _T("This search is already saved.")
                );
            } else {
                $this->flash->addMessage(
                    'success_detected',
                    _T("Search has been saved.")
                );
            }
        } else {
            //report errors
            foreach ($sco->getErrors() as $error) {
                $this->flash->addMessage(
                    'error_detected',
                    $error
                );
            }
        }

        if ($request->getMethod() === 'GET') {
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor(MembersController::getDefaultFilterName()));
        } else {
            //called from ajax, return json
            return $this->withJson($response, ['success' => $check]);
        }
    }

    // /CRUD - Create
    // CRUD - Read

    /**
     * List page
     *
     * @param string|null     $option One of 'page' or 'order'
     * @param int|string|null $value  Value of the option
     */
    #[Route(
        name: 'searches',
        pattern: '/saved-searches[/{option:page|order}/{value:\d+}]',
        methods: ['GET'],
        requiresAuth: true
    )]
    public function list(Request $request, Response $response, ?string $option = null, int|string|null $value = null): Response
    {
        if (isset($this->session->{$this->getFilterName(static::getDefaultFilterName())})) {
            $filters = $this->session->{$this->getFilterName(static::getDefaultFilterName())};
        } else {
            $filters = new SavedSearchesList($this->preferences);
        }

        switch ($option) {
            case 'page':
                $filters->current_page = (int)$value;
                break;
            case 'order':
                $filters->orderby = $value;
                break;
            default:
                break;
        }

        $searches = new SavedSearches(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: $filters
        );
        $list = $searches->getList(as_search: true);

        //assign pagination variables to the template and add pagination links
        $filters->setViewPagination($this->routeparser, $this->view, false);

        $this->session->{$this->getFilterName(static::getDefaultFilterName())} = $filters;

        // display page
        $this->view->render(
            $response,
            'pages/saved_searches_list.html.twig',
            [
                'page_title'        => _T("Saved searches"),
                'searches'          => $list,
                'nb'                => $searches->getCount(),
                'filters'           => $filters,
                'documentation'     => 'usermanual/recherche.html#saved-searches'
            ]
        );
        return $response;
    }

    /**
     * Filtering
     */
    public function filter(Request $request, Response $response): Response
    {
        //no filters
        return $response;
    }

    // /CRUD - Read
    // CRUD - Update

    /**
     * Edit page
     *
     * @param int $id Record id
     */
    #[Route(
        name: 'editSearch',
        pattern: '/search/edit/{id:\d+}',
        methods: ['GET'],
        requiresAuth: true
    )]
    public function edit(Request $request, Response $response, int $id): Response
    {
        try {
            $sco = new SavedSearch(
                zdb: $this->zdb,
                login: $this->login,
                preferences: $this->preferences,
                args: $id
            );
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to load saved search #' . $id, Analog::WARNING);
            $this->flash->addMessage(
                'error_detected',
                _T("Saved search does not exist.")
            );
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('searches'));
        }

        // display page
        $this->view->render(
            $response,
            'pages/saved_search_form.html.twig',
            [
                'page_title'        => _T("Edit saved search"),
                'search'            => $sco,
                'can_replace'       => $this->getCurrentSearchParameters() !== null
            ]
        );
        return $response;
    }

    /**
     * Edit action
     *
     * @param int $id Record id
     */
    #[Route(
        name: 'doEditSearch',
        pattern: '/search/edit/{id:\d+}',
        methods: ['POST'],
        requiresAuth: true
    )]
    public function doEdit(Request $request, Response $response, int $id): Response
    {
        $post = $this->getPostedData($request);

        if (isset($post['cancel'])) {
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('searches'));
        }

        try {
            $sco = new SavedSearch(
                zdb: $this->zdb,
                login: $this->login,
                preferences: $this->preferences,
                args: $id
            );
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to load saved search #' . $id, Analog::WARNING);
            $this->flash->addMessage(
                'error_detected',
                _T("Saved search does not exist.")
            );
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('searches'));
        }

        $values = [
            'form'  => $sco->form,
            'name'  => $post['name'] ?? ''
        ];
        if (isset($post['replace_parameters'])) {
            $parameters = $this->getCurrentSearchParameters();
            if ($parameters !== null) {
                $values['parameters'] = $parameters;
            }
        }

        if ($sco->check($values) && $sco->store()) {
            $this->flash->addMessage(
                'success_detected',
                _T("Search has been saved.")
            );
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('searches'));
        }

        foreach ($sco->getErrors() as $error) {
            $this->flash->addMessage(
                'error_detected',
                $error
            );
        }
        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('editSearch', ['id' => (string)$id]));
    }

    /**
     * Parameters of the advanced search currently in use on members list
     *
     * @return ?array<string, mixed>
     */
    private function getCurrentSearchParameters(): ?array
    {
        $filters = $this->session->{$this->getFilterName(MembersController::getDefaultFilterName())} ?? null;
        if (!$filters instanceof AdvancedMembersList) {
            return null;
        }

        return $filters->getSearchParameters();
    }

    // /CRUD - Update
    // CRUD - Delete

    /**
     * Get redirection URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function redirectUri(array $args): string
    {
        return $this->routeparser->urlFor('searches');
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor(
            'doRemoveSearch',
            ['id' => $args['id'] ?? null]
        );
    }

    /**
     * Get confirmation removal page title
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function confirmRemoveTitle(array $args): string
    {
        if (isset($args['id'])) {
            return _T('Remove saved search');
        } else {
            //batch saved search removal
            $filters = $this->session->{$this->getFilterName(static::getDefaultFilterName(), ['suffix' => 'delete'])};
            return sprintf(
                _T('You are about to remove %1$s searches.'),
                (string)count($filters->selected),
            );
        }
    }

    /**
     * Remove object
     *
     * @param array<string,mixed> $args Route arguments
     * @param array<string,mixed> $post POST values
     */
    protected function doDelete(array $args, array $post): bool
    {
        if (isset($this->session->{$this->getFilterName(static::getDefaultFilterName())})) {
            $filters = $this->session->{$this->getFilterName(static::getDefaultFilterName())};
        } else {
            $filters = new SavedSearchesList($this->preferences);
        }
        $searches = new SavedSearches(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: $filters
        );

        $ids = !is_array($post['id']) ? (array)$post['id'] : $post['id'];

        return $searches->remove($ids, $this->history);
    }

    // CRUD - Delete

    /**
     * Load saved search
     *
     * @param int $id Saved search id
     */
    #[Route(
        name: 'loadSearch',
        pattern: '/save-search/{id}',
        methods: ['GET'],
        requiresAuth: true
    )]
    public function load(Response $response, int $id): Response
    {
        try {
            $sco = new SavedSearch(
                zdb: $this->zdb,
                login: $this->login,
                preferences: $this->preferences,
                args: $id
            );
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to load saved search #' . $id, Analog::WARNING);
            $this->flash->addMessage(
                'error_detected',
                _T("Saved search does not exist.")
            );
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('searches'));
        }

        $parameters = $sco->parameters;

        if (isset($parameters['free_search'])) {
            $filters = new AdvancedMembersList($this->preferences);
        } else {
            $filters = new MembersList($this->preferences);
        }

        //a criteria that cannot be set must not prevent the others to load
        $invalid = [];
        foreach ($parameters as $key => $value) {
            try {
                $filters->$key = $value;
            } catch (Throwable $e) {
                Logs::exception($e, 'Unable to set `' . $key . '` from saved search #' . $id, Analog::WARNING);
                $invalid[] = sprintf(
                    //TRANS: %1$s is the search criteria name, %2$s its value
                    _T('%1$s: invalid value "%2$s"'),
                    $key,
                    is_scalar($value) ? (string)$value : json_encode($value)
                );
            }
        }
        $this->session->{$this->getFilterName(MembersController::getDefaultFilterName())} = $filters;

        $discarded = array_merge(
            $filters->validate($this->zdb, $this->preferences, $this->login),
            $invalid
        );
        if (count($discarded)) {
            $this->flash->addMessage(
                'warning_detected',
                sprintf(
                    //TRANS: %1$s is the list of ignored criteria
                    _T('Saved search loaded, but some of its criteria have been ignored: %1$s'),
                    implode(', ', $discarded)
                )
            );
        } else {
            $this->flash->addMessage(
                'success_detected',
                _T("Saved search loaded")
            );
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('members'));
    }

    /**
     * Get default filter name
     */
    public static function getDefaultFilterName(): string
    {
        return 'savedsearch';
    }
}
