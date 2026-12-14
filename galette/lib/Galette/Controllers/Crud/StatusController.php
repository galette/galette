<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers\Crud;

use Galette\Controllers\Attributes\Route;
use Galette\Controllers\CrudController;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Entity\Status;
use Galette\Repository\Members;
use Analog\Analog;

/**
 * Galette status controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property int    $id
 * @property string $label
 * @property string $libelle
 * @property string $priority
 */

#[Route(
    name: 'removeStatus',
    pattern: '/status/remove/{id:\d+}',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'doRemoveStatus',
    pattern: '/status/remove/{id:\d+}',
    methods: ['POST'],
    handler: 'delete'
)]
class StatusController extends CrudController
{
    // CRUD - Create

    /**
     * Add page
     */
    #[Route(
        name: 'addStatus',
        pattern: '/status/add',
        methods: ['GET']
    )]
    public function add(Request $request, Response $response): Response
    {
        //no new page (included on list), just to satisfy inheritance
        return $response;
    }

    /**
     * Add action
     */
    #[Route(
        name: 'doAddStatus',
        pattern: '/status/add',
        methods: ['POST']
    )]
    public function doAdd(Request $request, Response $response): Response
    {
        return $this->store(request: $request, response: $response, id: null, action: 'add');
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
        name: 'status',
        pattern: '/status',
        methods: ['GET']
    )]
    public function list(
        Request $request,
        Response $response,
        ?string $option = null,
        int|string|null $value = null,
    ): Response {

        $status = new Status($this->zdb);
        $params['page_title'] = _T("User statuses");
        $params['non_staff_priority'] = Members::NON_STAFF_MEMBERS;

        $list = $status->getCompleteList();
        $params['entries'] = $list;

        if (count($status->getErrors()) > 0) {
            foreach ($status->getErrors() as $error) {
                $this->flash->addMessage(
                    'error_detected',
                    $error
                );
            }
        }

        // display page
        $this->view->render(
            $response,
            'pages/status_list.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Mailings filtering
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
     * @param int $id Status id
     */
    #[Route(
        name: 'editStatus',
        pattern: '/status/edit/{id:\d+}',
        methods: ['GET']
    )]
    public function edit(Request $request, Response $response, int $id): Response
    {
        $status = new Status($this->zdb);
        $params['page_title'] = _T("Edit status");
        $params['non_staff_priority'] = Members::NON_STAFF_MEMBERS;


        $entry = $status->get($id);
        $params['entry'] = $entry;
        $params['label_is_core'] = $entry && $this->l10n->isCoreString($entry->libelle_statut);

        $params['mode'] = $this->isAjax($request) ? 'ajax' : '';

        // display page
        $this->view->render(
            $response,
            'pages/status_form.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Edit action
     *
     * @param int $id Status id
     */
    #[Route(
        name: 'doEditStatus',
        pattern: '/status/edit/{id:\d+}',
        methods: ['POST']
    )]
    public function doEdit(Request $request, Response $response, int $id): Response
    {
        return $this->store($request, $response, $id);
    }

    /**
     * Store
     *
     * @param ?int   $id     Status id
     * @param string $action Action
     */
    public function store(
        Request $request,
        Response $response,
        ?int $id = null,
        string $action = 'edit'
    ): Response {
        $post = $this->getPostedData($request);

        if (isset($post['cancel'])) {
            return $this->redirect(
                response: $response,
                redirect_url: $this->cancelUri($this->getArgs($request))
            );
        }

        $error_detected = [];
        $success_detected = [];
        $msg = null;
        $status = new Status($this->zdb);

        $label = trim((string)$post['libelle_statut']);
        $field = (int)trim($post['priorite_statut'] ?? 0);

        if ($label != '') {
            $ret = ($action === 'add' ? $status->add($label, $field) : $status->update(
                id: $id ?? throw new \LogicException('A status id is required to update it.'),
                label: $label,
                extra: $field,
                keep_translations: isset($post['keep_translations'])
            ));
        } else {
            $ret = false;
            $error_detected[] = _T('Missing required status name!');
        }
        $redirect_uri = $this->routeparser->urlFor('status');

        if ($ret !== true) {
            $error_detected[] = $action === 'add'
                ? _T("Status has not been added :(")
                : sprintf(
                    //TRANS: parameter is the status identifier
                    _T('Status #%1$s has not been updated'),
                    $id
                );
            if ($action === 'edit') {
                $redirect_uri = $this->routeparser->urlFor('editStatus', ['id' => (string)$id]);
            }
        } else {
            $msg = $action === 'add'
                ? _T("Status has been successfully added!")
                : sprintf(
                    //TRANS: parameter is the status identifier
                    _T('Status #%1$s has been successfully updated!'),
                    $id
                );
        }

        if (count($error_detected) === 0) {
            $success_detected[] = $msg;
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_uri,
            successes: $success_detected,
            errors: $error_detected
        );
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
        return $this->routeparser->urlFor('status');
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor(
            'doRemoveStatus',
            [
                'id'    => $args['id']
            ]
        );
    }

    /**
     * Get confirmation removal page title
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function confirmRemoveTitle(array $args): string
    {
        $class = new Status($this->zdb);
        $label = $class->getLabel((int)$args['id']);

        return sprintf(
            //TRANS: parameter is the status label
            _T('Remove status \'%1$s\''),
            $label
        );
    }

    /**
     * Remove object
     *
     * @param array<string,mixed> $args Route arguments
     * @param array<string,mixed> $post POST values
     */
    protected function doDelete(array $args, array $post): bool
    {
        $class = new Status($this->zdb);

        if ($class->delete((int)$args['id']) !== true) {
            foreach ($class->getErrors() as $error) {
                $this->flash->addMessage(
                    'error_detected',
                    $error
                );
            }
            Analog::log(
                'Delete status #' . (int)$args['id'] . ': not deleted. ' . implode(' ', $class->getErrors()),
                Analog::INFO
            );
            return false;
        }

        return true;
    }

    // CRUD - Delete
}
