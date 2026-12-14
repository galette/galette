<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers\Crud;

use DI\Attribute\Inject;
use Galette\Entity\PaymentType;
use Galette\Entity\ScheduledPayment;
use Analog\Analog;
use Galette\DynamicFields\Boolean;
use Galette\Controllers\Attributes\Route;
use Galette\Controllers\CrudController;
use Galette\Filters\ContributionsList;
use Galette\Filters\TransactionsList;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\Transaction;
use Galette\Repository\Contributions;
use Galette\Repository\Members;
use Galette\Entity\ContributionsTypes;
use Galette\Repository\PaymentTypes;
use Galette\Repository\Transactions;
use Galette\Events\WebhookListener;
use Galette\Webhooks\WebhookEvent;

/**
 * Galette contributions controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

#[Route(
    name: 'removeContribution',
    pattern: '/{type:contributions|transactions}/remove/{id:\d+}',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'removeContributions',
    pattern: '/{type:contributions|transactions}/batch/remove',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'doRemoveContribution',
    pattern: '/{type:contributions|transactions}/remove[/{id}]',
    methods: ['POST'],
    handler: 'delete'
)]
class ContributionsController extends CrudController
{
    /** Mass changes disable events, mails would be sent for each of them: webhooks are notified on their own */
    #[Inject]
    protected WebhookListener $webhook_listener;

    // CRUD - Create

    /**
     * Get add/edit page title
     *
     * @param string       $type    Contribution type
     * @param Contribution $contrib Contribution instance
     */
    private function getPageTitle(string $type, Contribution $contrib): string
    {
        if (!$contrib->id) {
            return $type === Contribution::TYPE_FEE ? _T("New membership fee") : _T("New donation");
        }

        $member = $this->factory->make(Adherent::class);
        $member
            ->disableAllDeps()
            ->load($contrib->member ?? throw new \LogicException('Stored contribution has no member'));

        return sprintf(
            "%s %s (%s)",
            $type === Contribution::TYPE_FEE ? _T("Membership fee") : _T("Donation"),
            $member->sname,
            ($contrib->raw_date ?? throw new \LogicException('Stored contribution has no date'))->format(_T('Y-m-d'))
        );
    }

    /**
     * Set amount of a new contribution from its type, if not set yet
     *
     * @param Contribution                     $contrib             Contribution instance
     * @param array<int, array<string, mixed>> $contributions_types Contribution types
     */
    private function setDefaultAmount(Contribution $contrib, array $contributions_types): void
    {
        //add() refuses to show the form when there is no contribution type
        $type_amount = $contributions_types[array_key_first($contributions_types) ?? throw new \LogicException('No contribution type')]['amount'];
        if ($contrib->amount === null && $type_amount !== null) {
            $contrib->amount = $type_amount;
        }
    }

    /**
     * Add/Edit page
     *
     * Only a few things change in add and edit pages,
     * both methods will use this common one.
     *
     * @param string                $type       Contribution type
     * @param Contribution          $contrib    Contribution instance
     * @param ?array<string, mixed> $submitted  Values of a submission that could not be stored
     * @param array<string, string> $kept_files Names of the files sent with them, by field
     */
    public function addEditPage(
        Request $request,
        Response $response,
        string $type,
        Contribution $contrib,
        ?array $submitted = null,
        array $kept_files = []
    ): Response {
        $post = $this->getPostedData($request);

        // check for ajax mode
        $ajax = $this->isAjax($request)
            || isset($post['ajax'])
            && $post['ajax'] == 'true';

        // contribution types
        $ct = new ContributionsTypes($this->zdb);
        $contributions_types = $ct->getList($type === Contribution::TYPE_FEE);

        // template variable declaration
        $title = $this->getPageTitle($type, $contrib);

        if (!$contrib->id) {
            $this->setDefaultAmount($contrib, $contributions_types);
        }

        $params = [
            'page_title'        => $title,
            'required'          => $contrib->getRequired(),
            'contribution'      => $contrib,
            'adh_selected'      => $contrib->member,
            'type'              => $type,
            'submitted'         => $submitted,
            'kept_files'        => $kept_files,
            'warning_detected'  => $this->keptFilesWarnings($kept_files),
            'documentation'     => 'usermanual/contributions.html'
        ];

        // contribution types
        $params['type_cotis_options'] = $contributions_types;

        if ($contrib->id) {
            $params['scheduled'] = $this->factory->make(ScheduledPayment::class, ['args' => $contrib->id]);
        }

        // members
        $m = $this->factory->make(Members::class);
        $members = $m->getDropdownMembers($contrib->member > 0 ? $contrib->member : null);

        $params['members'] = [
            'filters'   => $m->getFilters(),
            'count'     => $m->getCount()
        ];

        if (count($members)) {
            $params['members']['list'] = $members;
        }

        $ext_membership = '';
        if ($contrib->isFee() || $type === Contribution::TYPE_FEE) {
            $ext_membership = $this->preferences->pref_membership_ext;
        }
        $params['pref_membership_ext'] = $ext_membership;
        $params['autocomplete_options'] = true;
        $params['mode'] = ($ajax ? 'ajax' : '');

        // display page
        $this->view->render(
            $response,
            'pages/contribution_form.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Add page
     *
     * @param string|null $type Contribution type
     */
    #[Route(
        name: 'addContribution',
        pattern: '/contribution/{type:' . Contribution::TYPE_FEE . '|' . Contribution::TYPE_DONATION . '}/add',
        methods: ['GET']
    )]
    public function add(Request $request, Response $response, ?string $type = null): Response
    {
        $type ??= throw new \LogicException('Route has no type');
        //values of a submission that could not be stored
        $kept = $this->pullFormValues('contribution_new');
        $kept_files = $this->pullFormFiles('contribution_new');
        if ($kept !== null) {
            $contrib = $this->newFromValues($kept);
            $contrib->check(values: $kept, required: $contrib->getRequired(), disabled: [], quiet: true);
        } else {
            $get = $request->getQueryParams();

            $ct = new ContributionsTypes($this->zdb);
            $contributions_types = $ct->getList($type === Contribution::TYPE_FEE);
            if (!count($contributions_types)) {
                return $this->redirectWithErrors(
                    response: $response,
                    errors: [_T('No related contribution type available, please create a new one.')],
                    redirect_url: $this->routeparser->urlFor('contributions', ['type' => 'contributions'])
                );
            }

            $cparams = ['type' => array_keys($contributions_types)[0]];

            //member id
            if (
                isset($get[Adherent::PK])
                && $get[Adherent::PK] > 0
                && $this->factory->make(
                    Adherent::class,
                    [
                        'args' => (int)$get[Adherent::PK],
                        'deps' => false
                    ]
                )->canShow($this->login)
            ) {
                $cparams['adh'] = (int)$get[Adherent::PK];
            }

            //transaction id
            if (isset($get[Transaction::PK]) && $get[Transaction::PK] > 0) {
                $cparams['trans'] = $get[Transaction::PK];
            }

            if (isset($get['montant_cotis']) && $get['montant_cotis'] > 0) {
                $cparams['amount'] = (int)$get['montant_cotis'];
            }

            $contrib = $this->factory->make(
                Contribution::class,
                ['args' => $cparams]
            );
        }

        if (!$contrib->canCreate($this->login)) {
            Analog::log(
                'Trying to add contribution without appropriate ACLs',
                Analog::WARNING
            );
            return $response
                ->withStatus(301)
                ->withHeader(
                    'Location',
                    $this->routeparser->urlFor('slash')
                );
        }

        return $this->addEditPage(
            request: $request,
            response: $response,
            type: $type,
            contrib: $contrib,
            submitted: $kept,
            kept_files: $kept_files
        );
    }

    /**
     * Add action
     *
     * @param string|null $type Contribution type
     */
    #[Route(
        name: 'doAddContribution',
        pattern: '/contribution/{type:' . Contribution::TYPE_FEE . '|' . Contribution::TYPE_DONATION . '}/add',
        methods: ['POST']
    )]
    public function doAdd(Request $request, Response $response, ?string $type = null): Response
    {
        $type ??= throw new \LogicException('Route has no type');
        $contrib = $this->newFromValues($this->getPostedData($request));

        //the member is checked with posted data, where groups managers are told to select one they manage
        if (!$this->accessControl->can('contribution:create')) {
            Analog::log(
                'Trying to add contribution without appropriate ACLs',
                Analog::WARNING
            );
            return $response
                ->withStatus(301)
                ->withHeader(
                    'Location',
                    $this->routeparser->urlFor('slash')
                );
        }

        return $this->store(request: $request, response: $response, action: 'add', type: $type, contrib: $contrib);
    }

    /**
     * Build a new contribution for submitted values
     *
     * @param array<string,mixed> $values Submitted values
     */
    private function newFromValues(array $values): Contribution
    {
        return $this->factory->make(
            Contribution::class,
            [
                'args' => [
                    'type' => $values[ContributionsTypes::PK],
                    'adh' => $values[Adherent::PK]
                ]
            ]
        );
    }

    /**
     * Choose contribution type to mass add contribution
     */
    #[Route(
        name: 'massAddContributionsChooseType',
        pattern: '/contribution/mass-add/choose-type',
        methods: ['GET']
    )]
    public function massAddChooseType(Request $request, Response $response): Response
    {
        $filters = $this->session->{$this->getFilterName('members')};
        $data = [
            'id'            => $filters->selected,
            'redirect_uri'  => $this->routeparser->urlFor('members')
        ];

        // display page
        $this->view->render(
            $response,
            'modals/mass_choose_contributions_type.html.twig',
            [
                'mode'          => ($this->isAjax($request)) ? 'ajax' : '',
                'page_title'   => sprintf(
                    _T('Mass add contribution on %1$s members'),
                    (string)count($data['id'])
                ),
                'data'          => $data,
                'form_url'      => $this->routeparser->urlFor('massAddContributions'),
                'cancel_uri'    => $this->routeparser->urlFor('members')
            ]
        );
        return $response;
    }

    /**
     * Massive change page
     */
    #[Route(
        name: 'massAddContributions',
        pattern: '/contribution/mass-add',
        methods: ['POST']
    )]
    public function massAddContributions(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        $filters = $this->session->{$this->getFilterName('members')};
        $type = $post['type'];

        $ct = new ContributionsTypes($this->zdb);
        $contributions_types = $ct->getList($type === Contribution::TYPE_FEE);

        $contribution = $this->factory->make(
            Contribution::class,
            ['args' => ['type' => array_keys($contributions_types)[0]]]
        );

        $data = [
            'id'            => $filters->selected,
            'redirect_uri'  => $this->routeparser->urlFor('members'),
            'type'          => $type
        ];

        // display page
        $this->view->render(
            $response,
            'modals/mass_add_contributions.html.twig',
            [
                'mode'          => ($this->isAjax($request)) ? 'ajax' : '',
                'page_title'    => sprintf(
                    _T('Mass add contribution on %1$s members'),
                    (string)count($data['id'])
                ),
                'form_url'      => $this->routeparser->urlFor('doMassAddContributions'),
                'cancel_uri'    => $this->routeparser->urlFor('members'),
                'data'          => $data,
                'contribution'  => $contribution,
                'type'          => $type,
                'require_mass'  => true,
                'required'      => $contribution->getRequired(),
                'type_cotis_options' => $contributions_types
            ]
        );
        return $response;
    }

    /**
     * Do massive contribution add
     */
    #[Route(
        name: 'doMassAddContributions',
        pattern: '/contribution/do-mass-add',
        methods: ['POST']
    )]
    public function doMassAddContributions(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        $members_ids = $post['id'];
        unset($post['id']);

        $error_detected = [];

        // flagging required fields for first step only
        $disabled = [];

        foreach ($members_ids as $member_id) {
            $post[Adherent::PK] = (int)$member_id;
            $contrib = $this->factory->make(Contribution::class);
            $contrib->disableEvents();

            // regular fields
            $valid = $contrib->check(
                values: $post,
                required: $contrib->getRequired(),
                disabled: $disabled,
                files: $request->getUploadedFiles()
            );
            if ($valid !== true) {
                $error_detected = array_merge($error_detected, $valid);
            }

            //all goes well, we can proceed
            if (count($error_detected) == 0) {
                $store = $contrib->store();
                if ($store === true) {
                    $this->webhook_listener->enqueue(WebhookEvent::ContributionCreated, $contrib);
                    $files_res = $contrib->handleFiles($request->getUploadedFiles());
                    if (is_array($files_res)) {
                        $error_detected = array_merge($error_detected, $files_res);
                    }
                }
            }
        }

        if (count($error_detected) == 0) {
            $redirect_url = $this->routeparser->urlFor('members');
        } else {
            //something went wrong.
            $redirect_url = $this->routeparser->urlFor('massAddContributions');
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            errors: $error_detected
        );
    }

    // /CRUD - Create
    // CRUD - Read

    /**
     * List page
     *
     * @param string|null     $option One of 'page', 'order' or 'member'
     * @param int|string|null $value  Value of the option
     * @param ?string         $type   One of 'transactions' or 'contributions'
     */
    #[Route(
        name: 'contributions',
        pattern: '/{type:transactions|contributions}[/{option:page|order|member}/{value:\d+|all}]',
        methods: ['GET']
    )]
    public function list(
        Request $request,
        Response $response,
        ?string $option = null,
        int|string|null $value = null,
        ?string $type = null
    ): Response {
        $ajax = false;
        $get = $request->getQueryParams();

        switch ($type) {
            case 'transactions':
                $raw_type = 'transactions';
                $documentation = 'usermanual/contributions.html#transactions';
                break;
            case 'contributions':
            default:
                $raw_type = 'contributions';
                $documentation = 'usermanual/contributions.html';
                break;
        }

        $filter_args = [];
        if (
            ($this->isAjax($request))
            || isset($get['ajax'])
            && $get['ajax'] == 'true'
        ) {
            $ajax = true;
            $filter_args['suffix'] = 'ajax';
        }
        $filter_name = $this->getFilterName($raw_type, $filter_args);

        if (isset($this->session->$filter_name)) {
            /** @var ContributionsList|TransactionsList $filters */
            $filters = $this->session->$filter_name;
        } else {
            $filter_class = '\\Galette\\Filters\\' . ucwords($raw_type . 'List');
            /** @var ContributionsList|TransactionsList $filters */
            $filters = new $filter_class($this->preferences);
        }

        $this->setListQueryFilters($filters, $get);
        $this->setListOption($filters, $option, $value);

        $read = $raw_type === 'contributions' ? 'contribution:read' : 'transaction:read';
        if ($this->accessControl->getGroupScope($read) !== null && $value != $this->login->id) {
            //FIXME: children is set here even for no parent members
            $filters->filtre_cotis_children = $this->getAllowedMemberId($value, $type);
        }

        //any member lists their own, and their children's, contributions; others are filtered above
        $class = $raw_type === 'transactions' ? Transactions::class : Contributions::class;
        $contrib = $this->factory->make($class, ['filters' => $filters]);
        $contribs_list = $contrib->getList(true);

        //store filters into session
        if ($ajax === false) {
            $this->session->$filter_name = $filters;
        }

        //assign pagination variables to the template and add pagination links
        $filters->setViewPagination($this->routeparser, $this->view);

        $tpl_vars = [
            'page_title'        => $raw_type === 'contributions'
                                    ? _T("List of contributions") : _T("List of transactions"),
            'contribs'          => $contrib,
            'list'              => $contribs_list,
            'nb'                => $contrib->getCount(),
            'filters'           => $filters,
            'mode'              => ($ajax === true ? 'ajax' : 'std'),
            'documentation'     => $documentation,
            'require_mass'      => $raw_type === 'contributions' && $ajax !== true
        ];

        $tpl_vars = array_merge($tpl_vars, $this->getListMembersVars($filters));

        // contribution types
        $ct = new ContributionsTypes($this->zdb);
        $contributions_types = $ct->getList();
        $tpl_vars['type_cotis_options'] = $contributions_types;

        // hide column action in ajax mode
        if ($ajax === true) {
            $tpl_vars['no_action'] = true;
        }

        // display page
        $this->view->render(
            $response,
            'pages/' . $raw_type . '_list.html.twig',
            $tpl_vars
        );
        return $response;
    }

    /**
     * Set list filters from query parameters
     *
     * @param ContributionsList|TransactionsList $filters Filters
     * @param array<string, mixed>               $get     Query parameters
     */
    private function setListQueryFilters(ContributionsList|TransactionsList $filters, array $get): void
    {
        //member id
        if (isset($get[Adherent::PK]) && $get[Adherent::PK] > 0) {
            $filters->filtre_cotis_adh = (int)$get[Adherent::PK];
        }

        if ($filters instanceof ContributionsList && isset($get['max_amount'])) {
            $filters->filtre_transactions = true;
            $filters->max_amount = (int)$get['max_amount'];
        }

        if ($filters instanceof ContributionsList && isset($get[Transaction::PK])) {
            $filters->from_transaction = (int)$get[Transaction::PK];
        }
    }

    /**
     * Set list filters from route option
     *
     * @param ContributionsList|TransactionsList $filters Filters
     * @param ?string                            $option  Option
     * @param int|string|null                    $value   Option value
     */
    private function setListOption(ContributionsList|TransactionsList $filters, ?string $option, int|string|null $value): void
    {
        switch ($option) {
            case 'page':
                $filters->current_page = (int)$value;
                break;
            case 'order':
                $filters->orderby = self::optionValue($value);
                break;
            case 'member':
                $filters->filtre_cotis_adh = ($value === 'all' ? null : (int)$value);
                break;
            default:
                break;
        }
    }

    /**
     * Get member whose list can be displayed: requested one if it is a child of current user, current user otherwise
     *
     * @param int|string|null $value Requested member
     * @param ?string         $type  Requested list type
     */
    private function getAllowedMemberId(int|string|null $value, ?string $type): int
    {
        if ($value === 'all' || empty($value)) {
            return (int)$this->login->id;
        }

        $member = $this->factory->make(
            Adherent::class,
            [
                'args' => (int)$value,
                'deps' => [
                    'picture' => false,
                    'groups' => false,
                    'dues' => false,
                    'parent' => true
                ]
            ]
        );
        if (
            !($member->parent instanceof Adherent)
            || $member->parent->id != $this->login->id
        ) {
            Analog::log(
                'Trying to display ' . $type . ' for member #' . $value
                . ' without appropriate ACLs',
                Analog::WARNING
            );
            return (int)$this->login->id;
        }
        return (int)$value;
    }

    /**
     * Get members displayed with the list
     *
     * @param ContributionsList|TransactionsList $filters Filters
     *
     * @return array<string, Adherent>
     */
    private function getListMembersVars(ContributionsList|TransactionsList $filters): array
    {
        $tpl_vars = [];
        if ($filters->filtre_cotis_adh != null) {
            $member = $this->factory->make(Adherent::class);
            $member->enableDep('children');
            $member->load($filters->filtre_cotis_adh);
            $tpl_vars['member'] = $member;
        }

        if ($filters->filtre_cotis_children !== false) {
            $member = $this->factory->make(
                Adherent::class,
                [
                    'args' => $filters->filtre_cotis_children,
                    'deps' => [
                        'picture'   => false,
                        'groups'    => false,
                        'dues'      => false,
                        'parent'    => true
                    ]
                ]
            );
            $tpl_vars['pmember'] = $member;
        }
        return $tpl_vars;
    }

    /**
     * Value of a list option, that the route pattern makes mandatory
     *
     * @param int|string|null $value Route value
     */
    private static function optionValue(int|string|null $value): int|string
    {
        return $value ?? throw new \LogicException('List option has no value');
    }

    /**
     * List page for logged-in member
     *
     * @param string|null $type One of 'transactions' or 'contributions'
     */
    #[Route(
        name: 'myContributions',
        pattern: '/{type:transactions|contributions}/mine',
        methods: ['GET']
    )]
    public function myList(Request $request, Response $response, ?string $type = null): Response
    {
        return $this->list(
            request: $request->withQueryParams(
                $request->getQueryParams() + [
                    Adherent::PK => $this->login->id
                ]
            ),
            response: $response,
            option: null,
            value: null,
            type: $type
        );
    }

    /**
     * Filtering
     *
     * @param string|null $type One of 'transactions' or 'contributions'
     */
    #[Route(
        name: 'filterContributions',
        pattern: '/{type:contributions|transactions}/filter',
        methods: ['POST']
    )]
    public function filter(Request $request, Response $response, ?string $type = null): Response
    {
        $type ??= throw new \LogicException('Route has no type');
        $ajax = false;
        $filter_args = [];
        if ($this->isAjax($request)) {
            $ajax = true;
            $filter_args['suffix'] = 'ajax';
        }
        $filter_name = $this->getFilterName($type, $filter_args);

        $post = $this->getPostedData($request);
        $error_detected = [];

        if ($this->session->$filter_name !== null) {
            $filters = $this->session->$filter_name;
        } else {
            $filter_class = '\\Galette\\Filters\\' . ucwords((string)$type) . 'List';
            $filters = new $filter_class($this->preferences);
        }

        if (isset($post['clear_filter'])) {
            $filters->reinit($ajax);
        } else {
            $error_detected = $this->setFilters($filters, $post);
        }

        $this->session->$filter_name = $filters;

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('contributions', ['type' => $type]),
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
        if (!isset($post['max_amount'])) {
            $filters->max_amount = null;
        }

        if (isset($post['nbshow']) && is_numeric($post['nbshow'])) {
            $filters->show = $post['nbshow'];
        }

        if (isset($post['date_field'])) {
            $filters->date_field = $post['date_field'];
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
            $error_detected = array_merge(
                $error_detected,
                $this->setPaymentTypeFilter($filters, (int)$post['payment_type_filter'])
            );
        }

        if (isset($post['contrib_type_filter'])) {
            $error_detected = array_merge(
                $error_detected,
                $this->setContribTypeFilter($filters, (int)$post['contrib_type_filter'])
            );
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
        $ptlist = $ptypes->getList();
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
     * Set contribution type filter
     *
     * @param mixed $filters Filters, as stored in session
     * @param int   $ctf     Posted contribution type
     *
     * @return array<string> Errors
     */
    private function setContribTypeFilter(mixed $filters, int $ctf): array
    {
        $ct = new ContributionsTypes($this->zdb);
        $ctlist = $ct->getList();
        if (isset($ctlist[$ctf])) {
            $filters->contrib_type_filter = $ctf;
        } elseif ($ctf == 0) {
            $filters->contrib_type_filter = null;
        } else {
            return [_T("- Unknown contribution type!")];
        }
        return [];
    }

    /**
     * Batch actions handler
     *
     * @param string $type One of 'transactions' or 'contributions'
     */
    #[Route(
        name: 'batch-contributionslist',
        pattern: '/{type:contributions|transactions}/batch',
        methods: ['POST']
    )]
    public function handleBatch(Request $request, Response $response, string $type): Response
    {
        $filter_name = $this->getFilterName($type);
        $post = $this->getPostedData($request);

        if (!$this->canBatch($post, $type)) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        if (isset($post['entries_sel'])) {
            $filter_class = '\\Galette\\Filters\\' . ucwords($type . 'List');
            $filters = $this->session->$filter_name ?? new $filter_class($this->preferences);
            $filters->selected = $post['entries_sel'];

            if (isset($post['csv']) && $type === 'contributions') {
                $this->session->{$this->getFilterName($type, ['suffix' => 'csvexport'])} = $filters;
                return $response
                    ->withStatus(301)
                    ->withHeader('Location', $this->routeparser->urlFor('csv-contributionslist'));
            }

            if (isset($post['delete'])) {
                $this->session->{$this->getFilterName($type, ['suffix' => 'delete'])} = $filters;
                return $response
                    ->withStatus(301)
                    ->withHeader('Location', $this->routeparser->urlFor('removeContributions', ['type' => $type]));
            }

            if (isset($post['masschange']) && $type === 'contributions') {
                $this->session->{$this->getFilterName($type, ['suffix' => 'masschange'])} = $filters;
                return $response
                    ->withStatus(301)
                    ->withHeader('Location', $this->routeparser->urlFor('masschangeContributions'));
            }

            throw new \RuntimeException('Does not know what to batch :(');
        } else {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("No contribution was selected, please check at least one.")],
                redirect_url: $this->routeparser->urlFor('contributions', ['type' => $type])
            );
        }
    }

    /**
     * Can current user run requested batch action?
     *
     * @param array<string,mixed> $post Posted data
     * @param string              $type One of 'transactions' or 'contributions'
     */
    private function canBatch(array $post, string $type): bool
    {
        $domain = $type === 'transactions' ? 'transaction' : 'contribution';

        return !(
            //transactions cannot be exported, like they cannot be changed in mass
            isset($post['csv']) && $type === 'contributions' && !$this->accessControl->can('contribution:export')
            || isset($post['delete']) && !$this->accessControl->can($domain . ':delete')
            || isset($post['masschange']) && !$this->accessControl->can($domain . ':edit')
        );
    }

    // /CRUD - Read
    // CRUD - Update

    /**
     * Edit page
     *
     * @param int         $id   Contribution id
     * @param string|null $type Contribution type
     */
    #[Route(
        name: 'editContribution',
        pattern: '/contribution/{type:' . Contribution::TYPE_FEE . '|' . Contribution::TYPE_DONATION . '}/edit/{id:\d+}',
        methods: ['GET']
    )]
    public function edit(Request $request, Response $response, int $id, ?string $type = null): Response
    {
        $type ??= throw new \LogicException('Route has no type');
        $contrib = $this->factory->make(Contribution::class);
        if (!$contrib->load($id)) {
            //not possible to load contribution, exit
            return $this->redirectWithErrors(
                response: $response,
                errors: [
                    sprintf(
                        //TRANS: parameter is the contribution identifier
                        _T('Unable to load contribution #%1$s!'),
                        $id
                    )
                ],
                redirect_url: $this->routeparser->urlFor('contributions', ['type' => 'contributions'])
            );
        }

        if (!$contrib->canEdit($this->login)) {
            Analog::log(
                'Trying to edit contribution without appropriate ACLs',
                Analog::WARNING
            );
            return $this->redirect(
                response: $response,
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        //values of a submission that could not be stored
        $kept = $this->pullFormValues('contribution_' . $id);
        $kept_files = $this->pullFormFiles('contribution_' . $id);
        if ($kept !== null) {
            $contrib->check(values: $kept, required: $contrib->getRequired(), disabled: [], quiet: true);
        }

        return $this->addEditPage(
            request: $request,
            response: $response,
            type: $type,
            contrib: $contrib,
            submitted: $kept,
            kept_files: $kept_files
        );
    }

    /**
     * Edit action
     *
     * @param int         $id   Contribution id
     * @param string|null $type Contribution type
     */
    #[Route(
        name: 'doEditContribution',
        pattern: '/contribution/{type:' . Contribution::TYPE_FEE . '|' . Contribution::TYPE_DONATION . '}/edit/{id:\d+}',
        methods: ['POST']
    )]
    public function doEdit(Request $request, Response $response, int $id, ?string $type = null): Response
    {
        $type ??= throw new \LogicException('Route has no type');
        $contrib = $this->factory->make(Contribution::class, ['args' => $id]);
        if (!$contrib->canEdit($this->login)) {
            Analog::log(
                'Trying to edit contribution without appropriate ACLs',
                Analog::WARNING
            );
            return $this->redirect(
                response: $response,
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        return $this->store(
            request: $request,
            response: $response,
            action: 'edit',
            type: $type,
            contrib: $contrib,
            id: $id
        );
    }

    /**
     * Store contribution (new or existing)
     *
     * @param string       $action  Action ('edit' or 'add')
     * @param string       $type    Contribution type
     * @param Contribution $contrib Contribution instance
     * @param ?int         $id      Contribution id
     */
    public function store(Request $request, Response $response, string $action, string $type, Contribution $contrib, ?int $id = null): Response
    {
        $post = $this->getPostedData($request);
        $url_args = [
            'action'    => $action,
            'type'      => $type
        ];
        if ($id !== null) {
            $url_args['id'] = (string)$id;
        }

        $disabled = [];

        // regular fields
        $valid = $contrib->check(
            values: $post,
            required: $contrib->getRequired(),
            disabled: $disabled,
            files: $request->getUploadedFiles()
        );
        $redirect_url = $this->routeparser->urlFor($action . 'Contribution', $url_args);

        if ($valid !== true) {
            $this->keepFormValues('contribution_' . ($id ?? 'new'), $post, $request->getUploadedFiles());
            return $this->redirectWithErrors(
                $response,
                $valid,
                $redirect_url
            );
        }

        // send email to member
        if (isset($post['mail_confirm']) && $post['mail_confirm'] == '1') {
            $contrib->setSendmail(); //flag to send creation email
        }

        //all goes well, we can proceed
        $store = $contrib->store();
        if (!$store) {
            //something went wrong :'(
            $this->keepFormValues('contribution_' . ($id ?? 'new'), $post, $request->getUploadedFiles());
            return $this->redirectWithErrors(
                $response,
                [_T("An error occurred while saving the contribution.")],
                $redirect_url
            );
        }

        $success_detected = [_T('Contribution has been successfully stored')];
        $error_detected = [];
        $files_res = $contrib->handleFiles($request->getUploadedFiles());
        if (is_array($files_res)) {
            foreach ($files_res as $res) {
                $error_detected[] = $res;
            }
        }

        if ($contrib->isTransactionPart() && $contrib->transaction->getMissingAmount() > 0) {
            //if part of a transaction, and transaction is not fully allocated, create a new contribution
            $redirect_url = $this->routeparser->urlFor(
                'addContribution',
                [
                    'type' => $post['contrib_type'] ?? $type
                ]
            ) . '?' . Transaction::PK . '=' . $contrib->transaction->id
            . '&' . Adherent::PK . '=' . $contrib->member;
        } elseif ($contrib->payment_type === PaymentType::SCHEDULED && !$contrib->isScheduleFullyAllocated()) {
            //if payment type is a payment schedule, and schedule is not fully allocated, create a new schedule entry
            $redirect_url = $this->routeparser->urlFor(
                'addScheduledPayment',
                [
                    Contribution::PK => (string)$contrib->id
                ]
            );
        } elseif ($this->accessControl->getGroupScope('contribution:read') === null) {
            //contributions list (for member if allowed to see all contributions)
            $redirect_url = $this->routeparser->urlFor(
                'contributions',
                [
                    'type'      => 'contributions'
                ]
            ) . '?' . Adherent::PK . '=' . $contrib->member;
        } else {
            $redirect_url = $this->routeparser->urlFor('slash');
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            successes: $success_detected,
            errors: $error_detected
        );
    }

    /**
     * Fields that can be changed at once on several contributions
     *
     * Member, amount, type, period dates and transaction are left out:
     * they would affect membership deadlines, overlapping periods or transactions amounts.
     *
     * @return array<string,string> Field name as key, label as value
     */
    private function getMassiveFields(): array
    {
        return [
            'type_paiement_cotis'   => _T("Payment type:"),
            'date_enreg'            => _T("Record date:"),
            'info_cotis'            => _T("Comments:")
        ];
    }

    /**
     * Massive change page
     */
    #[Route(
        name: 'masschangeContributions',
        pattern: '/contributions/mass-change',
        methods: ['GET']
    )]
    public function massChange(Request $request, Response $response): Response
    {
        $filters = $this->session->{$this->getFilterName('contributions', ['suffix' => 'masschange'])} ?? new ContributionsList($this->preferences);

        $data = [
            'id'            => $filters->selected,
            'redirect_uri'  => $this->routeparser->urlFor('contributions', ['type' => 'contributions'])
        ];

        //dynamic fields
        $contribution = $this->factory->make(Contribution::class);

        // display page
        $this->view->render(
            $response,
            'modals/mass_change_contributions.html.twig',
            [
                'mode'          => ($this->isAjax($request)) ? 'ajax' : '',
                'page_title'    => sprintf(
                    //TRANS: %1$s is the number of selected contributions
                    _T('Mass change %1$s contributions'),
                    (string)count($data['id'])
                ),
                'form_url'      => $this->routeparser->urlFor('masschangeContributionsReview'),
                'cancel_uri'    => $data['redirect_uri'],
                'data'          => $data,
                'contribution'  => $contribution,
                'mass_fields'   => $this->getMassiveFields(),
                'require_mass'  => true
            ]
        );
        return $response;
    }

    /**
     * Massive changes validation page
     */
    #[Route(
        name: 'masschangeContributionsReview',
        pattern: '/contributions/mass-change/validate',
        methods: ['POST']
    )]
    public function validateMassChange(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        $changes = [];

        if (!isset($post['confirm'])) {
            $this->flash->addMessage(
                'error_detected',
                _T("Mass changes has not been confirmed!")
            );
        } else {
            foreach ($this->getMassiveFields() as $field => $label) {
                if (isset($post['mass_' . $field], $post[$field])) {
                    $changes[$field] = [
                        'label' => $label,
                        'value' => $post[$field]
                    ];
                }
            }

            if (isset($changes['type_paiement_cotis'])) {
                $ptype = new PaymentType($this->zdb, (int)$changes['type_paiement_cotis']['value']);
                $changes['type_paiement_cotis']['display_value'] = $ptype->getName();
            }

            //handle dynamic fields
            $changes = array_merge($changes, $this->getDynamicMassChanges($post));
        }

        $filters = $this->session->{$this->getFilterName('contributions', ['suffix' => 'masschange'])} ?? new ContributionsList($this->preferences);
        $data = [
            'id'            => $filters->selected,
            'redirect_uri'  => $this->routeparser->urlFor('contributions', ['type' => 'contributions'])
        ];

        // display page
        $this->view->render(
            $response,
            'modals/mass_change_contributions.html.twig',
            [
                'mode'          => ($this->isAjax($request)) ? 'ajax' : '',
                'page_title'    => sprintf(
                    //TRANS: %1$s is the number of selected contributions
                    _T('Review mass change %1$s contributions'),
                    (string)count($data['id'])
                ),
                'form_url'      => $this->routeparser->urlFor('massstorecontributions'),
                'cancel_uri'    => $data['redirect_uri'],
                'data'          => $data,
                'changes'       => $changes
            ]
        );
        return $response;
    }

    /**
     * Get dynamic fields massive changes
     *
     * @param array<string,mixed> $post Posted data
     *
     * @return array<string,array<string,mixed>>
     */
    private function getDynamicMassChanges(array $post): array
    {
        $changes = [];
        $contribution = $this->factory->make(Contribution::class);
        $dynamic_fields = $contribution->getDynamicFields()->getFields();
        foreach ($dynamic_fields as $field) {
            $mass_id = 'mass_info_field_' . $field->getId();
            $field_id = 'info_field_' . $field->getId() . '_1';
            if (
                isset($post[$mass_id])
                && (isset($post[$field_id]) || $field instanceof Boolean)
            ) {
                $changes[$field_id] = [
                    'label' => $field->getName(),
                    'value' => $post[$field_id] ?? 0
                ];
            }
        }
        return $changes;
    }

    /**
     * Do massive changes
     */
    #[Route(
        name: 'massstorecontributions',
        pattern: '/contributions/mass-change',
        methods: ['POST']
    )]
    public function doMassChange(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        $redirect_url = $post['redirect_uri'] ?? $this->routeparser->urlFor('contributions', ['type' => 'contributions']);
        $error_detected = [];
        $mass = 0;

        unset($post['redirect_uri']);
        if (!isset($post['confirm'])) {
            $error_detected[] = _T("Mass changes has not been confirmed!");
        } else {
            $ids = $post['id'] ?? [];
            unset($post['confirm'], $post['id'], $post['ajax']);

            $contribution = $this->factory->make(Contribution::class);
            $dynamic_fields = $this->getMassDynamicFields($contribution);
            $allowed = array_merge($this->getMassiveFields(), $dynamic_fields);

            $post = $this->getAllowedMassValues($post, $allowed);

            if (!count($post)) {
                $error_detected[] = _T("Nothing to do!");
            } else {
                //every field that has not been posted must be left untouched
                $disabled = array_keys(array_diff_key(
                    array_merge($contribution->fields, $dynamic_fields),
                    $post
                ));
                $disabled = array_combine($disabled, $disabled);

                foreach ($ids as $id) {
                    $errors = $this->massChangeContribution($id, $post, $disabled);
                    if ($errors === true) {
                        ++$mass;
                    } elseif (is_array($errors)) {
                        $error_detected = array_merge($error_detected, $errors);
                    }
                }
            }
        }

        $error_detected = $this->flashMassChangeResult($mass, $error_detected);

        if (!$this->isAjax($request)) {
            return $response
                ->withStatus(301)
                ->withHeader('Location', $redirect_url);
        } else {
            return $this->withJson(
                $response,
                [
                    'success' => count($error_detected) === 0
                ]
            );
        }
    }

    /**
     * Get dynamic fields that can be changed in mass
     *
     * @param Contribution $contribution Contribution
     *
     * @return array<string, true>
     */
    private function getMassDynamicFields(Contribution $contribution): array
    {
        $dynamic_fields = [];
        foreach ($contribution->getDynamicFields()->getFields() as $field) {
            $dynamic_fields['info_field_' . $field->getId() . '_1'] = true;
        }
        return $dynamic_fields;
    }

    /**
     * Flash mass change result
     *
     * @param int           $mass           Number of changed contributions
     * @param array<string> $error_detected Errors
     *
     * @return array<string> Flashed errors
     */
    private function flashMassChangeResult(int $mass, array $error_detected): array
    {
        if ($mass !== 0) {
            $this->flash->addMessage(
                'success_detected',
                sprintf(
                    //TRANS: first parameter is the number of edited contributions
                    _Tn(
                        '%1$s contribution has been changed successfully!',
                        '%1$s contributions have been changed successfully!',
                        $mass
                    ),
                    $mass
                )
            );
        } elseif (!count($error_detected)) {
            $error_detected[] = _T('Something went wrong during mass edition!');
        }

        foreach ($error_detected as $error) {
            $this->flash->addMessage(
                'error_detected',
                $error
            );
        }

        return $error_detected;
    }

    /**
     * Keep only values of fields that can be changed in mass
     *
     * @param array<string, mixed> $post    Posted values
     * @param array<string, mixed> $allowed Fields that can be changed
     *
     * @return array<string, mixed>
     */
    private function getAllowedMassValues(array $post, array $allowed): array
    {
        foreach (array_keys($post) as $key) {
            if (!isset($allowed[$key])) {
                Analog::log(
                    'Permission issue mass editing field ' . $key,
                    Analog::WARNING
                );
                unset($post[$key]);
            }
        }
        return $post;
    }

    /**
     * Change a contribution in mass
     *
     * @param int|string            $id       Contribution id
     * @param array<string, mixed>  $post     Changed values
     * @param array<string, string> $disabled Fields left untouched
     *
     * @return bool|array<string> true when contribution has been changed, errors if any, false when skipped
     */
    private function massChangeContribution(int|string $id, array $post, array $disabled): bool|array
    {
        $contrib = $this->factory->make(Contribution::class);
        $contrib->disableEvents();
        if (!$contrib->load((int)$id) || !$contrib->canEdit($this->login)) {
            return false;
        }

        $valid = $contrib->check($post, [], $disabled);
        if ($valid !== true) {
            $error_detected = [];
            foreach ($valid as $error) {
                $error_detected[] = sprintf(
                    //TRANS: %1$s is the contribution id, %2$s the error message
                    _T('Contribution #%1$s: %2$s'),
                    $id,
                    ltrim($error, '- ')
                );
            }
            return $error_detected;
        }

        if ($contrib->store()) {
            $this->webhook_listener->enqueue(WebhookEvent::ContributionUpdated, $contrib);
        }
        return true;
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
        return $this->routeparser->urlFor('contributions', ['type' => $args['type']]);
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor(
            'doRemoveContribution',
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
        $raw_type = null;

        switch ($args['type']) {
            case 'transactions':
                $raw_type = 'transactions';
                break;
            case 'contributions':
                $raw_type = 'contributions';
                break;
        }

        if (isset($args['ids'])) {
            return sprintf(
                _T('Remove %1$s %2$s'),
                count($args['ids']),
                ($raw_type === 'contributions') ? _T('contributions') : _T('transactions')
            );
        } else {
            return sprintf(
                _T('Remove %1$s #%2$s'),
                ($raw_type === 'contributions') ? _T('contribution') : _T('transaction'),
                $args['id']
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
        $raw_type = match ($args['type']) {
            'transactions' => 'transactions',
            'contributions' => 'contributions',
            default => throw new \OverflowException('Unknown type ' . $args['type']),
        };

        $permission = $raw_type === 'transactions' ? 'transaction:delete' : 'contribution:delete';
        $ids = array_map(intval(...), (array)($args['ids'] ?? $args['id']));
        if (!$this->accessControl->can($permission) || !$this->canDeleteAll($raw_type, $ids)) {
            throw new \RuntimeException('Removal requires ' . $permission . ' permission');
        }

        $class = $raw_type === 'transactions' ? Transactions::class : Contributions::class;
        $contribs = $this->factory->make($class);
        return $contribs->remove($args['ids'] ?? (int)$args['id'], $this->history);
    }

    /**
     * Can current user delete every requested contribution or transaction?
     *
     * Delete permission may be granted on some groups only, so each one is
     * checked; as well as contributions attached to transactions, which are
     * removed with them.
     *
     * @param string     $raw_type Either 'contributions' or 'transactions'
     * @param array<int> $ids      Identifiers to delete
     */
    private function canDeleteAll(string $raw_type, array $ids): bool
    {
        $is_transactions = $raw_type === 'transactions';
        $select = $this->zdb->select($is_transactions ? Transaction::TABLE : Contribution::TABLE);
        $select->where->in($is_transactions ? Transaction::PK : Contribution::PK, $ids ?: [0]);
        foreach ($this->zdb->execute($select) as $row) {
            $entity = $is_transactions
                ? $this->factory->make(Transaction::class, ['args' => $row])
                : $this->factory->make(Contribution::class, ['args' => $row]);
            if (!$entity->canDelete($this->login)) {
                Analog::log(
                    'Trying to remove ' . $raw_type . ' #' . $entity->id . ' without appropriate permissions',
                    Analog::WARNING
                );
                return false;
            }
        }

        if ($is_transactions) {
            return $this->canDeleteAttachedContributions($ids);
        }

        return true;
    }

    /**
     * Can current user delete every contribution attached to requested transactions?
     *
     * @param array<int> $ids Transactions identifiers to delete
     */
    private function canDeleteAttachedContributions(array $ids): bool
    {
        $select = $this->zdb->select(Contribution::TABLE);
        $select->where->in(Transaction::PK, $ids ?: [0]);
        foreach ($this->zdb->execute($select) as $row) {
            $contribution = $this->factory->make(Contribution::class, ['args' => $row]);
            if (!$contribution->canDelete($this->login)) {
                Analog::log(
                    'Trying to remove contribution #' . $contribution->id
                        . ' attached to a transaction without appropriate permissions',
                    Analog::WARNING
                );
                return false;
            }
        }

        return true;
    }

    // /CRUD - Delete
    // /CRUD
}
