<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers\Crud;

use DI\Attribute\Inject;
use Galette\Controllers\Attributes\Route;
use Galette\Controllers\CrudController;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Util\Currency;
use Analog\Analog;

/**
 * Galette contributions types controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

#[Route(
    name: 'removeContributionType',
    pattern: '/contributions-types/remove/{id:\d+}',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'doRemoveContributionType',
    pattern: '/contributions-types/remove/{id:\d+}',
    methods: ['POST'],
    handler: 'delete'
)]
class ContributionsTypesController extends CrudController
{
    #[Inject]
    protected Currency $currency;

    // CRUD - Create

    /**
     * Add page
     */
    #[Route(
        name: 'addContributionType',
        pattern: '/contributions-types/add',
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
        name: 'doAddContributionType',
        pattern: '/contributions-types/add',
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
        name: 'contributionsTypes',
        pattern: '/contributions-types',
        methods: ['GET']
    )]
    public function list(
        Request $request,
        Response $response,
        ?string $option = null,
        int|string|null $value = null,
    ): Response {
        $ctypes = new ContributionsTypes($this->zdb);
        $params['page_title'] = _T("Contributions types");

        $list = $ctypes->getCompleteList();
        $params['entries'] = $list;
        $params += ContributionsTypes::getExtensionChoices($this->preferences);

        $params['html_editor'] = true;
        $params['documentation'] = 'usermanual/contributions.html#contributions-types';

        if (count($ctypes->getErrors()) > 0) {
            foreach ($ctypes->getErrors() as $error) {
                $this->flash->addMessage(
                    'error_detected',
                    $error
                );
            }
        }

        // display page
        $this->view->render(
            $response,
            'pages/contributions_types_list.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Contributions types filtering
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
     * @param int $id Contribution type id
     */
    #[Route(
        name: 'editContributionType',
        pattern: '/contributions-types/edit/{id:\d+}',
        methods: ['GET']
    )]
    public function edit(Request $request, Response $response, int $id): Response
    {
        $ctype = new ContributionsTypes($this->zdb);
        $params['page_title'] = sprintf('%1$s - %2$s', _T('Contribution type'), $ctype->getLabel($id));

        $entry = $ctype->get($id);
        $params['entry'] = $entry;
        $params['label_is_core'] = $entry && $this->l10n->isCoreString($entry->libelle_type_cotis);
        $params += ContributionsTypes::getExtensionChoices($this->preferences);

        $params['html_editor'] = true;
        $params['mode'] = $this->isAjax($request) ? 'ajax' : '';

        // display page
        $this->view->render(
            $response,
            'pages/contribution_type_form.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Edit action
     *
     * @param int $id Contribution type id
     */
    #[Route(
        name: 'doEditContributionType',
        pattern: '/contributions-types/edit/{id:\d+}',
        methods: ['POST']
    )]
    public function doEdit(Request $request, Response $response, int $id): Response
    {
        return $this->store($request, $response, $id);
    }

    /**
     * Store
     *
     * @param ?int   $id     Contribution type id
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
            return $this->redirectToCancelUri($request, $response);
        }

        $error_detected = [];
        $success_detected = [];

        $msg = null;
        $ctype = new ContributionsTypes($this->zdb);

        $label = trim((string)$post['libelle_type_cotis']);

        $amount_error = $this->checkPostedAmount($ctype, $post, $id);
        if ($amount_error !== null) {
            Analog::log('Store contribution type: refused (' . $amount_error . ')', Analog::INFO);
            $ret = false;
            $error_detected[] = $amount_error;
        } elseif ($label != '') {
            $ret = $this->saveContributionType(ctype: $ctype, label: $label, post: $post, id: $id, action: $action);
        } else {
            $ret = false;
            $error_detected[] = _T('Missing required contribution type name!');
        }
        $redirect_uri = $this->routeparser->urlFor('contributionsTypes');

        if ($ret !== true) {
            $error_detected[] = $action === 'add'
                ? _T("Contribution type has not been added :(")
                : sprintf(
                    //TRANS: parameter is the contribution type identifier
                    _T('Contribution type #%1$s has not been updated'),
                    $id
                );
            if ($action === 'edit') {
                $redirect_uri = $this->routeparser->urlFor('editContributionType', ['id' => (string)$id]);
            }
        } else {
            $msg = $action === 'add'
                ? _T("Contribution type has been successfully added!")
                : sprintf(
                    //TRANS: parameter is the contribution type identifier
                    _T('Contribution type #%1$s has been successfully updated!'),
                    $id
                );
        }

        if (count($error_detected) == 0) {
            $success_detected[] = $msg;
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_uri,
            successes: $success_detected,
            errors: $error_detected,
        );
    }

    /**
     * Posted amount, with a dot as decimal separator
     *
     * @param array<string,mixed> $post Posted data
     */
    private function getPostedAmount(array $post): string
    {
        return str_replace(',', '.', trim((string)($post['amount'] ?? '')));
    }

    /**
     * Check posted amount
     *
     * @param ContributionsTypes  $ctype Contribution types instance
     * @param array<string,mixed> $post  Posted data
     * @param ?int                $id    Contribution type id
     *
     * @return ?string Error message, null when the amount is correct
     */
    private function checkPostedAmount(ContributionsTypes $ctype, array $post, ?int $id): ?string
    {
        $amount = $this->getPostedAmount($post);
        if ($amount === '') {
            return null;
        }
        if (!is_numeric($amount) || (float)$amount < 0) {
            return _T('Amount must be a positive number');
        }
        $current = $id === null ? null : ($ctype->get($id)->amount ?? null);
        return $this->currency->checkDecimals((float)$amount, $current === null ? null : (float)$current);
    }

    /**
     * Add or update contribution type from posted data
     *
     * @param ContributionsTypes  $ctype  Contribution types instance
     * @param string              $label  Contribution type label
     * @param array<string,mixed> $post   Posted data
     * @param ?int                $id     Contribution type id
     * @param string              $action Action
     */
    private function saveContributionType(
        ContributionsTypes $ctype,
        string $label,
        array $post,
        ?int $id,
        string $action
    ): bool|int {
        $description = (string)($post['description'] ?? '');
        $field = (int)trim((string)($post['cotis_extension'] ?? 0));
        //the kind wins over the extension: a donation never extends membership, a fee always does
        if (($post['cotis_kind'] ?? null) === Contribution::TYPE_DONATION) {
            $field = ContributionsTypes::DONATION_TYPE;
        } elseif (($post['cotis_kind'] ?? null) === Contribution::TYPE_FEE && $field <= ContributionsTypes::DONATION_TYPE) {
            $field = ContributionsTypes::DEFAULT_TYPE;
        }
        $amount = $this->getPostedAmount($post);
        $amount = $amount === '' ? null : (float)$amount;

        if ($action === 'add') {
            return $ctype->add(label: $label, description: $description, amount: $amount, extension: $field);
        }

        return $ctype->update(
            id: $id ?? throw new \LogicException('A contribution type id is required to update it.'),
            label: $label,
            description: $description,
            amount: $amount,
            extension: $field,
            keep_translations: isset($post['keep_translations'])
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
        return $this->routeparser->urlFor('contributionsTypes');
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor(
            'doRemoveContributionType',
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
        $ctype = new ContributionsTypes($this->zdb);
        $label = $ctype->getLabel((int)$args['id']);

        return sprintf(
            //TRANS: parameter is the contribution type label
            _T('Remove contribution type \'%1$s\''),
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
        $ctype = new ContributionsTypes($this->zdb);
        if ($ctype->delete((int)$args['id']) !== true) {
            foreach ($ctype->getErrors() as $error) {
                $this->flash->addMessage(
                    'error_detected',
                    $error
                );
            }
            Analog::log(
                'Delete contribution type #' . (int)$args['id'] . ': not deleted. ' . implode(' ', $ctype->getErrors()),
                Analog::INFO
            );
            return false;
        }

        return true;
    }

    // CRUD - Delete
}
