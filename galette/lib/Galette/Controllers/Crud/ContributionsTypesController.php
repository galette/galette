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
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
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
        $params += $this->getExtensionParams();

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
        $params += $this->getExtensionParams();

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

        if ($label != '') {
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
        $amount = null;
        if (isset($post['amount']) && $post['amount'] !== '') {
            $amount = (float)$post['amount'];
        }

        return ($action === 'add' ? $ctype->add(label: $label, description: $description, amount: $amount, extension: $field) : $ctype->update(
            id: $id ?? throw new \LogicException('A contribution type id is required to update it.'),
            label: $label,
            description: $description,
            amount: $amount,
            extension: $field,
            keep_translations: isset($post['keep_translations'])
        ));
    }

    /**
     * Kinds and membership extensions offered for contribution types
     *
     * The default extension is named after what it does, according to the
     * preferences: a number of months, or up to the end of the membership
     * period. With a beginning of membership date, a number of months is not
     * used, so the default extension is the only one offered.
     *
     * @return array{kinds: array<string, string>, extensions: array<int, string>, fixed_period: bool}
     */
    private function getExtensionParams(): array
    {
        $fixed_period = $this->preferences->pref_beg_membership != '';
        if ($fixed_period) {
            [$day, $month] = array_map(intval(...), explode('/', (string)$this->preferences->pref_beg_membership));
            //a year that is not a leap one: the period of a March 1st beginning ends on February 28th
            $end = (new \Safe\DateTimeImmutable())->setDate(2001, $month, $day)->modify('-1 day');
            $extensions = [
                ContributionsTypes::DEFAULT_TYPE => sprintf(
                    //TRANS: parameter is the last day of the membership period, as dd/mm
                    _T('Until the end of the membership period (%1$s)'),
                    $end->format('d/m')
                ),
            ];
        } else {
            $months = (int)$this->preferences->pref_membership_ext;
            $extensions = [
                ContributionsTypes::DEFAULT_TYPE => sprintf(
                    //TRANS: parameter is a number of months, such as "12 months"
                    _T('As set in preferences (%1$s)'),
                    sprintf(_Tn('%1$s month', '%1$s months', $months), $months)
                ),
            ];
            for ($m = 1; $m <= 11; ++$m) {
                $extensions[$m] = sprintf(_Tn('%1$s month', '%1$s months', $m), $m);
            }
        }

        return [
            'kinds' => [
                Contribution::TYPE_FEE => _T('Membership fee'),
                Contribution::TYPE_DONATION => _T('Donation'),
            ],
            'extensions' => $extensions,
            'fixed_period' => $fixed_period,
        ];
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
