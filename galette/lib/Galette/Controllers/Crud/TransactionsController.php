<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers\Crud;

use Analog\Analog;
use Galette\Controllers\Attributes\Route;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\Transaction;
use Galette\Repository\Contributions;
use Galette\Repository\Members;

/**
 * Galette transactions controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class TransactionsController extends ContributionsController
{
    // CRUD - Create

    /**
     * Add page
     *
     * @param ?string $type Contribution type
     */
    #[Route(
        name: 'addTransaction',
        pattern: '/transaction/add',
        methods: ['GET']
    )]
    public function add(Request $request, Response $response, ?string $type = null): Response
    {
        return $this->edit(request: $request, response: $response, id: null, action: 'add');
    }

    /**
     * Add action
     *
     * @param ?string $type Contribution type
     */
    #[Route(
        name: 'doAddTransaction',
        pattern: '/transaction/add',
        methods: ['POST']
    )]
    public function doAdd(Request $request, Response $response, ?string $type = null): Response
    {
        $trans = $this->factory->make(Transaction::class);
        if (!$trans->canCreate($this->login)) {
            Analog::log(
                'Trying to add transaction without appropriate ACLs',
                Analog::WARNING
            );
            return $response
                ->withStatus(301)
                ->withHeader(
                    'Location',
                    $this->routeparser->urlFor('slash')
                );
        }

        return $this->storeTransaction(request: $request, response: $response, action: 'add', trans: $trans);
    }

    // /CRUD - Create
    // CRUD - Read

    //ContributionsController manages both lists and filter

    // /CRUD - Read
    // CRUD - Update

    /**
     * Read-only details, displayed in a popup from contribution form
     *
     * Errors are not redirections: they would be followed, and their page displayed in the popup.
     *
     * @param int $id Transaction id
     */
    private function detailsPopup(Response $response, int $id): Response
    {
        $trans = $this->factory->make(Transaction::class);
        if (!$trans->load($id)) {
            return $response->withStatus(404);
        }

        if (!$trans->canEdit($this->login) && !$trans->canAttachAndDetach($this->login)) {
            Analog::log(
                'Trying to edit transaction without appropriate ACLs',
                Analog::WARNING
            );
            return $response->withStatus(403);
        }

        $this->view->render(
            $response,
            'modals/transaction_details.html.twig',
            [
                'transaction'   => $trans,
                'contribs'      => $this->factory->make(Contributions::class)->getListFromTransaction($id)
            ]
        );
        return $response;
    }

    /**
     * Edit page
     *
     * @param ?int    $id     Transaction id
     * @param ?string $action Action
     */
    #[Route(
        name: 'editTransaction',
        pattern: '/transaction/edit/{id:\d+}',
        methods: ['GET']
    )]
    public function edit(Request $request, Response $response, ?int $id = null, ?string $action = 'edit'): Response
    {
        if ($id !== null && $this->isAjax($request)) {
            return $this->detailsPopup($response, $id);
        }

        $trans = $this->factory->make(Transaction::class);

        // flagging required fields
        $required = [
            'trans_amount'  =>  1,
            'trans_date'    =>  1,
            'trans_desc'    =>  1,
            'id_adh'        =>  1
        ];

        if ($action === 'edit') {
            // initialize transactions structure with database values
            $trans->load($id ?? throw new \LogicException('Transaction edit page needs an id'));
            if ($trans->id == '') {
                //not possible to load transaction, exit
                return $this->redirectWithErrors(
                    response: $response,
                    errors: [
                        sprintf(
                            //TRANS: parameter is the transaction identifier
                            _T('Unable to load transaction #%1$s!'),
                            $id
                        )
                    ],
                    redirect_url: $this->routeparser->urlFor(
                        'contributions',
                        ['type' => 'transactions']
                    )
                );
            }
            if (!$trans->canEdit($this->login) && !$trans->canAttachAndDetach($this->login)) {
                Analog::log(
                    'Trying to edit transaction without appropriate ACLs',
                    Analog::WARNING
                );
                return $response
                    ->withStatus(301)
                    ->withHeader(
                        'Location',
                        $this->routeparser->urlFor('slash')
                    );
            }
        } elseif (!$trans->canCreate($this->login)) {
            Analog::log(
                'Trying to add transaction without appropriate ACLs',
                Analog::WARNING
            );
            return $response
                ->withStatus(301)
                ->withHeader(
                    'Location',
                    $this->routeparser->urlFor('slash')
                );
        }

        //values of a submission that could not be stored
        $kept = $this->pullFormValues('transaction_' . ($id ?? 'new'));
        $kept_files = $this->pullFormFiles('transaction_' . ($id ?? 'new'));
        if ($kept !== null) {
            $trans->check(values: $kept, required: $required, disabled: [], quiet: true);
        }

        // template variable declaration
        if ($trans->id) {
            $member = $this->factory->make(Adherent::class);
            $member
                ->disableAllDeps()
                ->load($trans->member ?? throw new \LogicException('Stored transaction has no member'));

            $title = sprintf(
                "%s %s (%s, %s)",
                _T("Transaction"),
                $member->sname,
                $trans->getDate('date'),
                $trans->amount
            );
        } else {
            $title = _T("New transaction");
        }

        $params = [
            'page_title'        => $title,
            'required'          => $required,
            'transaction'       => $trans,
            'submitted'         => $kept,
            'kept_files'        => $kept_files,
            'warning_detected'  => $this->keptFilesWarnings($kept_files),
            'documentation'     => 'usermanual/contributions.html#transactions'
        ];

        if ($trans->id != '') {
            $contribs = $this->factory->make(Contributions::class);
            $params['contribs'] = $contribs->getListFromTransaction($trans->id);
        }
        $params['contribution'] = $this->factory->make(Contribution::class);

        // members
        $m = $this->factory->make(Members::class);
        $members = $m->getDropdownMembers($trans->member);

        $params['members'] = [
            'filters'   => $m->getFilters(),
            'count'     => $m->getCount()
        ];

        if (count($members)) {
            $params['members']['list'] = $members;
        }

        // display page
        $this->view->render(
            $response,
            'pages/transaction_form.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Edit action
     *
     * @param int     $id   Transaction id
     * @param ?string $type Transaction type
     */
    #[Route(
        name: 'doEditTransaction',
        pattern: '/transaction/edit/{id:\d+}',
        methods: ['POST']
    )]
    public function doEdit(Request $request, Response $response, int $id, ?string $type = null): Response
    {
        $trans = $this->factory->make(Transaction::class);

        // initialize transactions structure with database values
        if (!$trans->load($id)) {
            //not possible to load transaction, exit
            return $this->redirectWithErrors(
                response: $response,
                errors: [
                    sprintf(
                        //TRANS: parameter is the transaction identifier
                        _T('Unable to load transaction #%1$s!'),
                        $id
                    )
                ],
                redirect_url: $this->routeparser->urlFor(
                    'contributions',
                    ['type' => 'transactions']
                )
            );
        }
        if (!$trans->canEdit($this->login)) {
            Analog::log(
                'Trying to edit transaction without appropriate ACLs',
                Analog::WARNING
            );
            return $response
                ->withStatus(301)
                ->withHeader(
                    'Location',
                    $this->routeparser->urlFor('slash')
                );
        }

        return $this->storeTransaction(
            request: $request,
            response: $response,
            action: 'edit',
            trans: $trans,
            id: $id
        );
    }

    /**
     * Store contribution (new or existing)
     *
     * @param string      $action Action ('edit' or 'add')
     * @param Transaction $trans  Transaction instance
     * @param ?int        $id     Contribution id
     */
    public function storeTransaction(Request $request, Response $response, string $action, Transaction $trans, ?int $id = null): Response
    {
        $post = $this->getPostedData($request);
        // flagging required fields
        $required = [
            'trans_amount'  =>  1,
            'trans_date'    =>  1,
            'trans_desc'    =>  1,
            'id_adh'        =>  1
        ];
        $disabled = [];

        $args = [];
        if ($id !== null) {
            $args['id'] = (string)$id;
        }
        $redirect_url = $this->routeparser->urlFor(
            ($action == 'add' ? 'addTransaction' : 'editTransaction'),
            $args
        );

        // regular fields
        $valid = $trans->check(
            values: $post,
            required: $required,
            disabled: $disabled,
            files: $request->getUploadedFiles()
        );
        if ($valid !== true) {
            $this->keepFormValues('transaction_' . ($id ?? 'new'), $post, $request->getUploadedFiles());
            return $this->redirectWithErrors(
                $response,
                $valid,
                $redirect_url
            );
        }

        //all goes well, we can proceed
        if (!$trans->store($this->history)) {
            //something went wrong :'(
            $this->keepFormValues('transaction_' . ($id ?? 'new'), $post, $request->getUploadedFiles());
            return $this->redirectWithErrors(
                $response,
                [_T("An error occurred while saving the transaction.")],
                $redirect_url
            );
        }

        $this->flash->addMessage(
            'success_detected',
            _T("Transaction has been successfully stored")
        );

        //get back to transactions list
        $redirect_url = $this->routeparser->urlFor('contributions', ['type' => 'transactions']);
        if ($this->accessControl->getGroupScope('transaction:read') !== null) {
            //or slash URL for those not allowed to see all transactions
            $redirect_url = $this->routeparser->urlFor('slash');
        }

        $files_res = $trans->handleFiles($request->getUploadedFiles());
        if (is_array($files_res)) {
            foreach ($files_res as $res) {
                $this->flash->addMessage(
                    'error_detected',
                    $res
                );
            }
        }

        if (isset($post['contrib_type']) && $trans->getMissingAmount() > 0) {
            $rparams = [
                'type' => $post['contrib_type']
            ];

            if (isset($trans->member)) {
                $rparams['id_adh'] = (string)$trans->member;
            }

            $redirect_url = $this->routeparser->urlFor(
                'addContribution',
                $rparams
            ) . '?' . Transaction::PK . '=' . $trans->id
                . '&' . Adherent::PK . '=' . $trans->member;
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $redirect_url);
    }

    /**
     * Attach action
     *
     * @param int $id  Transaction id
     * @param int $cid Contribution id
     */
    #[Route(
        name: 'attach_contribution',
        pattern: '/transaction/{id}/attach/{cid}',
        methods: ['POST']
    )]
    public function attach(Response $response, int $id, int $cid): Response
    {
        $transaction = $this->factory->make(Transaction::class, ['args' => $id]);
        $done = false;
        if ($transaction->canAttachAndDetach($this->login)) {
            $contribution = $this->factory->make(Contribution::class, ['args' => $cid]);
            if (
                $contribution->canShow($this->login)
                //a contribution is part of one transaction only
                && !$contribution->isTransactionPart()
                //and cannot exceed what remains to dispatch
                && round((float)$contribution->amount - $transaction->getMissingAmount(), 2) <= 0
                && $contribution->setTransactionPart($id)
            ) {
                $done = true;
                $this->flash->addMessage(
                    'success_detected',
                    _T("Contribution has been successfully attached to current transaction")
                );
            }
        }

        if (!$done) {
            $this->flash->addMessage(
                'error_detected',
                _T("Unable to attach contribution to transaction")
            );
        }

        $redirect_url = $this->routeparser->urlFor('slash');
        if ($transaction->canEdit($this->login)) {
            $redirect_url = $this->routeparser->urlFor(
                'editTransaction',
                ['id' => (string)$id]
            );
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $redirect_url);
    }

    /**
     * Detach action
     *
     * @param int $id  Transaction id
     * @param int $cid Contribution id
     */
    #[Route(
        name: 'detach_contribution',
        pattern: '/transaction/{id}/detach/{cid}',
        methods: ['POST']
    )]
    public function detach(Response $response, int $id, int $cid): Response
    {
        $transaction = $this->factory->make(Transaction::class, ['args' => $id]);
        $done = false;
        if ($transaction->canAttachAndDetach($this->login)) {
            $contribution = $this->factory->make(Contribution::class, ['args' => $cid]);
            if ($contribution->canShow($this->login) && $contribution->unsetTransactionPart($id)) {
                $done = true;
                $this->flash->addMessage(
                    'success_detected',
                    _T("Contribution has been successfully detached from current transaction")
                );
            }
        }

        if (!$done) {
            $this->flash->addMessage(
                'error_detected',
                _T("Unable to detach contribution from transaction")
            );
        }

        $redirect_url = $this->routeparser->urlFor('slash');
        if ($transaction->canEdit($this->login)) {
            $redirect_url = $this->routeparser->urlFor(
                'editTransaction',
                ['id' => (string)$id]
            );
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $redirect_url);
    }

    // /CRUD - Update
    // CRUD - Delete

    //all inherited

    // /CRUD - Delete
    // /CRUD
}
