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
use Galette\Controllers\CrudController;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\ScheduledPayment;
use Galette\Filters\ScheduledPaymentsList;
use Galette\Repository\ScheduledPayments;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Repository\PaymentTypes;

/**
 * Galette payment types controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

#[Route(
    name: 'removeScheduledPayment',
    pattern: '/scheduled-payment/remove/{id:\d+}',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'removeScheduledPayments',
    pattern: '/scheduled-payment/batch/remove',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'doRemoveScheduledPayment',
    pattern: '/scheduled-payment/remove[/{id}]',
    methods: ['POST'],
    handler: 'delete'
)]
class ScheduledPaymentController extends CrudController
{
    private bool $show_mine = false;

    // CRUD - Create

    /**
     * Add page
     *
     * @param int $id_cotis Contribution id
     */
    #[Route(
        name: 'addScheduledPayment',
        pattern: '/scheduled-payment/{id_cotis:\d+}/add',
        methods: ['GET']
    )]
    public function add(Request $request, Response $response, int $id_cotis = 0): Response
    {
        $scheduled = $this->factory->make(ScheduledPayment::class);
        //values of a submission that could not be stored
        $kept = $this->pullFormValues('scheduled_payment_new');
        if ($kept !== null) {
            $scheduled->check($kept);
        }
        $contribution = $this->factory->make(Contribution::class);
        if (!$contribution->load($id_cotis) || !$contribution->canSchedule($this->login)) {
            return $this->refuseSchedule($response, 'contribution #' . $id_cotis);
        }
        $scheduled->setContribution($contribution);
        $mode = $this->isAjax($request) ? 'ajax' : '';

        if ($scheduled->getMissingAmount() == 0) {
            $this->redirectWithErrors(
                response: $response,
                errors: [_T("Contribution is fully scheduled!")],
                redirect_url: $this->routeparser->urlFor(
                    'editContribution',
                    [
                        'type' => ($scheduled->getContribution()->isFee() ? Contribution::TYPE_FEE : Contribution::TYPE_DONATION),
                        'id' => (string)$id_cotis
                    ]
                )
            );
        }

        // display page
        $this->view->render(
            $response,
            'pages/scheduledpayment_form.html.twig',
            [
                'page_title'    => _T("Add scheduled payment"),
                'scheduled'     => $scheduled,
                'mode'          => $mode,
                'documentation' => 'usermanual/contributions.html#scheduled-payments'
            ]
        );
        return $response;
    }

    /**
     * Add action
     */
    #[Route(
        name: 'doAddScheduledPayment',
        pattern: '/scheduled-payments/{id_cotis:\d+}/add',
        methods: ['POST']
    )]
    public function doAdd(Request $request, Response $response): Response
    {
        return $this->store($request, $response, id: null);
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
        name: 'scheduledPayments',
        pattern: '/scheduled-payments[/{option:page|order|member}/{value:\d+|all}]',
        methods: ['GET']
    )]
    public function list(Request $request, Response $response, ?string $option = null, int|string|null $value = null): Response
    {
        $get = $request->getQueryParams();
        $ajax = false;

        $filter_args = [];
        if (
            ($this->isAjax($request))
            || isset($get['ajax'])
            && $get['ajax'] == 'true'
        ) {
            $ajax = true;
            $filter_args['suffix'] = 'ajax';
        }
        $session_varname = $this->getFilterName(static::getDefaultFilterName(), $filter_args);

        if (isset($this->session->$session_varname)) {
            $filters = $this->session->$session_varname;
        } else {
            $filters = new ScheduledPaymentsList($this->preferences);
        }

        if (isset($get[Contribution::PK])) {
            $filters->from_contribution = (int)$get[Contribution::PK];
        }

        switch ($option) {
            case 'page':
                $filters->current_page = (int)$value;
                break;
            case 'order':
                $filters->orderby = $value;
                break;
            case 'member':
                $filters->member_filter = ($value === 'all' ? null : (int)$value);
                break;
            default:
                break;
        }

        $scheduled = $this->factory->make(ScheduledPayments::class, ['filters' => $filters]);
        $list = $scheduled->getList();

        //store filters into session
        $this->session->$session_varname = $filters;

        //assign pagination variables to the template and add pagination links
        $filters->setViewPagination($this->routeparser, $this->view);

        $tpl_vars = [
            'page_title'        => _T("List of scheduled payments"),
            'scheduled'         => $scheduled,
            'list'              => $list,
            'nb'                => $scheduled->getCount(),
            'filters'           => $filters,
            'mode'              => $ajax ? 'ajax' : '',
            'documentation'     => 'usermanual/contributions.html#scheduled-payments',
            'show_mine'         => $this->show_mine
        ];

        if ($filters->member_filter != null) {
            $member = $this->factory->make(Adherent::class);
            $member->enableDep('children');
            $member->load($filters->member_filter);
            $tpl_vars['member'] = $member;
        }

        // display page
        $this->view->render(
            $response,
            'pages/scheduledpayments_list.html.twig',
            $tpl_vars
        );
        return $response;
    }

    /**
     * List page for logged-in member
     */
    #[Route(
        name: 'myScheduledPayments',
        pattern: '/scheduled-payments/mine',
        methods: ['GET']
    )]
    public function myList(Request $request, Response $response): Response
    {
        $this->show_mine = true;
        return $this->list(
            $request->withQueryParams(
                $request->getQueryParams() + [
                    Adherent::PK => $this->login->id
                ]
            ),
            $response
        );
    }

    /**
     * Scheduled payments filtering (for logged-in member)
     */
    #[Route(
        name: 'filterMyScheduledPayments',
        pattern: '/scheduled-payments/mine/filter',
        methods: ['POST']
    )]
    public function myFilter(Request $request, Response $response): Response
    {
        $this->show_mine = true;
        return $this->filter(
            $request->withQueryParams(
                $request->getQueryParams() + [
                    Adherent::PK => $this->login->id
                ]
            ),
            $response
        );
    }

    /**
     * Scheduled payments filtering
     */
    #[Route(
        name: 'filterScheduledPayments',
        pattern: '/scheduled-payments/filter',
        methods: ['POST']
    )]
    public function filter(Request $request, Response $response): Response
    {
        $ajax = false;
        $filter_args = [];
        if ($this->isAjax($request)) {
            $ajax = true;
            $filter_args['suffix'] = 'ajax';
        }
        $filter_name = $this->getFilterName(static::getDefaultFilterName(), $filter_args);

        $post = $this->getPostedData($request);
        $error_detected = [];

        if ($this->session->$filter_name !== null) {
            $filters = $this->session->$filter_name;
        } else {
            $filters = new ScheduledPaymentsList($this->preferences);
        }

        if (isset($post['clear_filter'])) {
            $filters->reinit($ajax);
        } else {
            $error_detected = $this->setFilters($filters, $post);
        }

        $this->session->$filter_name = $filters;

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor($this->show_mine ? 'myScheduledPayments' : 'scheduledPayments'),
            errors: $error_detected
        );
    }

    /**
     * Set filters from posted data
     *
     * @param mixed                $filters Filters, as stored in session
     * @param array<string, mixed> $post    Posted data
     *
     * @return array<string> Errors
     */
    private function setFilters(mixed $filters, array $post): array
    {
        $error_detected = [];
        if (isset($post['nbshow']) && is_numeric($post['nbshow'])) {
            $filters->show = $post['nbshow'];
        }

        if (isset($post['date_field'])) {
            $filters->date_field = (int)$post['date_field'];
        }

        if (isset($post['end_date_filter']) || isset($post['start_date_filter'])) {
            if (isset($post['start_date_filter'])) {
                $filters->start_date_filter = $post['start_date_filter'];
            }
            if (isset($post['end_date_filter'])) {
                $filters->end_date_filter = $post['end_date_filter'];
            }
        }

        if (isset($post['payment_type_filter'])) {
            $error_detected = $this->setPaymentTypeFilter($filters, (int)$post['payment_type_filter']);
        }

        if (isset($post['paid_filter'])) {
            $filters->paid = (int)$post['paid_filter'];
        }

        return $error_detected;
    }

    /**
     * Set payment type filter
     *
     * @param mixed $filters Filters, as stored in session
     * @param int   $ptf     Posted payment type
     *
     * @return array<string> Errors
     */
    private function setPaymentTypeFilter(mixed $filters, int $ptf): array
    {
        $ptypes = new PaymentTypes(
            $this->zdb,
            $this->preferences,
            $this->login
        );
        $ptlist = $ptypes->getList(schedulable: false);
        if (isset($ptlist[$ptf])) {
            $filters->payment_type_filter = $ptf;
        } elseif ($ptf == -1) {
            $filters->payment_type_filter = null;
        } else {
            return [_T("- Unknown payment type!")];
        }
        return [];
    }

    /**
     * Batch actions handler
     */
    #[Route(
        name: 'batch-scheduledPaymentslist',
        pattern: '/scheduled-payments/batch',
        methods: ['POST']
    )]
    public function handleBatch(Request $request, Response $response): Response
    {
        $filter_name = $this->getFilterName(static::getDefaultFilterName());
        $post = $this->getPostedData($request);

        if (isset($post['entries_sel'])) {
            $filters = $this->session->$filter_name ?? new ScheduledPaymentsList($this->preferences);
            $filters->selected = $post['entries_sel'];

            if (isset($post['csv'])) {
                $this->session->{$this->getFilterName(static::getDefaultFilterName(), ['suffix' => 'csvexport'])} = $filters;
                return $response
                    ->withStatus(301)
                    ->withHeader('Location', $this->routeparser->urlFor('csv-scheduledPaymentslist'));
            }

            if (isset($post['delete'])) {
                $this->session->{$this->getFilterName(static::getDefaultFilterName(), ['suffix' => 'delete'])} = $filters;
                return $response
                    ->withStatus(301)
                    ->withHeader('Location', $this->routeparser->urlFor('removeScheduledPayments'));
            }

            throw new \RuntimeException('Does not know what to batch :(');
        } else {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("No scheduled payment was selected, please check at least one.")],
                redirect_url: $this->routeparser->urlFor('scheduledPayments')
            );
        }
    }

    // /CRUD - Read
    // CRUD - Update

    /**
     * Edit page
     *
     * @param int $id Scheduled payment id
     */
    #[Route(
        name: 'editScheduledPayment',
        pattern: '/scheduled-payment/edit/{id:\d+}',
        methods: ['GET']
    )]
    public function edit(Request $request, Response $response, int $id): Response
    {
        $scheduled = $this->factory->make(ScheduledPayment::class, ['args' => $id]);
        if (!$this->canSchedule($scheduled)) {
            return $this->refuseSchedule($response, 'scheduled payment #' . $id);
        }
        //values of a submission that could not be stored
        $kept = $this->pullFormValues('scheduled_payment_' . $id);
        if ($kept !== null) {
            $scheduled->check($kept);
        }
        $mode = $this->isAjax($request) ? 'ajax' : '';

        // display page
        $this->view->render(
            $response,
            'pages/scheduledpayment_form.html.twig',
            [
                'page_title'    => _T("Edit scheduled payment"),
                'scheduled'     => $scheduled,
                'mode'          => $mode
            ]
        );
        return $response;
    }

    /**
     * Edit action
     *
     * @param int $id Type id
     */
    #[Route(
        name: 'doEditScheduledPayment',
        pattern: '/scheduled-payments/edit/{id:\d+}',
        methods: ['POST']
    )]
    public function doEdit(Request $request, Response $response, int $id): Response
    {
        return $this->store($request, $response, $id);
    }

    /**
     * Store
     *
     * @param ?int $id Type id
     */
    public function store(Request $request, Response $response, ?int $id = null): Response
    {
        $post = $this->getPostedData($request);

        if (isset($post['cancel'])) {
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->cancelUri($this->getArgs($request)));
        }

        $error_detected = [];
        $success_detected = [];

        $redirect_uri = $this->redirectUri($this->getArgs($request));
        $scheduled = $this->factory->make(ScheduledPayment::class, ['args' => $id]);
        if ($id !== null && !$this->canSchedule($scheduled)) {
            return $this->refuseSchedule($response, 'scheduled payment #' . $id);
        }

        if (!$scheduled->check($post)) {
            $this->keepFormValues('scheduled_payment_' . ($id ?? 'new'), $post);
            $redirect_uri = $this->getStoreFormUri($scheduled, $id, $post);
            $error_detected = $scheduled->getErrors();
        } else {
            $res = $scheduled->store();
            if (!$res) {
                $this->keepFormValues('scheduled_payment_' . ($id ?? 'new'), $post);
                if ($id === null) {
                    $error_detected[] = _T("Scheduled payment has not been added!");
                } else {
                    $error_detected[] = _T("Scheduled payment has not been modified!");
                    //redirect to edition
                    $redirect_uri = $this->routeparser->urlFor('editScheduledPayment', ['id' => (string)$id]);
                }
            } elseif ($id === null) {
                $success_detected[] = _T("Scheduled payment has been successfully added.");
            } else {
                $success_detected[] = _T("Scheduled payment has been successfully modified.");
            }
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_uri,
            successes: $success_detected,
            errors: $error_detected
        );
    }

    /**
     * Get the form URI to go back to when scheduled payment check fails
     *
     * @param ScheduledPayment    $scheduled Scheduled payment
     * @param ?int                $id        Scheduled payment id
     * @param array<string,mixed> $post      Posted data
     */
    private function getStoreFormUri(ScheduledPayment $scheduled, ?int $id, array $post): string
    {
        if ($id === null) {
            return $this->routeparser->urlFor(
                'addScheduledPayment',
                [
                    Contribution::PK => $post[Contribution::PK]
                ]
            );
        }

        return $this->routeparser->urlFor(
            'editScheduledPayment',
            [
                'id' => (string)$scheduled->getId()
            ]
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
        return $this->routeparser->urlFor('scheduledPayments');
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor(
            'doRemoveScheduledPayment',
            $args
        );
    }

    /**
     * Get confirmation removal page title
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function confirmRemoveTitle(array $args): string
    {
        return _Tn('Remove scheduled payment', 'Remove scheduled payments', (count($args['ids'] ?? []) > 1 ? 3 : 1));
    }

    /**
     * Remove object
     *
     * @param array<string,mixed> $args Route arguments
     * @param array<string,mixed> $post POST values
     */
    protected function doDelete(array $args, array $post): bool
    {
        $ids = (array)($args['ids'] ?? (int)$args['id']);
        foreach ($ids as $id) {
            //permission may be granted on some groups only: check every target
            if (!$this->canSchedule($this->factory->make(ScheduledPayment::class, ['args' => (int)$id]))) {
                Analog::log(
                    'Trying to remove scheduled payment #' . $id . ' without appropriate permissions',
                    Analog::WARNING
                );
                throw new \RuntimeException('Removal requires contribution:schedule permission');
            }
        }

        $scheduleds = $this->factory->make(ScheduledPayments::class);
        return $scheduleds->remove($ids, $this->history);
    }

    // CRUD - Delete

    /**
     * Can current user manage given scheduled payment?
     *
     * @param ScheduledPayment $scheduled Scheduled payment
     */
    private function canSchedule(ScheduledPayment $scheduled): bool
    {
        //contribution is loaded only when it is visible
        return $scheduled->getId() !== null
            && $scheduled->getContribution()->id !== null
            && $scheduled->getContribution()->canSchedule($this->login);
    }

    /**
     * Refuse access to a scheduled payment
     *
     * @param Response $response PSR Response
     * @param string   $target   Target description, for logs
     */
    private function refuseSchedule(Response $response, string $target): Response
    {
        Analog::log(
            'Trying to manage scheduled payments of ' . $target . ' without appropriate permissions',
            Analog::WARNING
        );
        return $this->redirectWithErrors(
            response: $response,
            errors: [_T("You do not have permission for requested URL.")],
            redirect_url: $this->routeparser->urlFor('slash')
        );
    }

    /**
     * Get default filter name
     */
    public static function getDefaultFilterName(): string
    {
        return 'scheduled_payments';
    }
}
