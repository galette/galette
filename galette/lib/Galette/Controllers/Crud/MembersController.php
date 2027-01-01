<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers\Crud;

use DI\Attribute\Inject;
use Galette\Access\Role;
use Galette\Access\Roles;
use Galette\Controllers\Attributes\Route;
use Galette\Controllers\CrudController;
use Slim\Exception\HttpForbiddenException;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Core\AuthThrottle;
use Galette\Core\EmailConfirmation;
use Galette\Core\GaletteMail;
use Galette\Core\Gaptcha;
use Galette\Core\ParentInvitations;
use Galette\Core\SubscriptionEmail;
use Galette\Entity\Adherent;
use Galette\Events\WebhookListener;
use Galette\Webhooks\WebhookEvent;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Entity\DynamicFieldsHandle;
use Galette\Entity\Group;
use Galette\Entity\Status;
use Galette\Entity\FieldsConfig;
use Galette\Entity\ListsConfig;
use Galette\Entity\Social;
use Galette\Helpers\MassChangesHelper;
use Galette\Filters\AdvancedMembersList;
use Galette\Util\RelativeDate;
use Galette\Filters\MembersList;
use Galette\Maps\Coordinates;
use Galette\Maps\TileProviders;
use Galette\Middleware\PublicPages;
use Galette\Repository\DynamicFieldsSet;
use Galette\Repository\Groups;
use Galette\Repository\Members;
use Galette\Repository\PaymentTypes;
use Galette\Repository\Titles;
use Analog\Analog;

use function Safe\preg_match;
use function Safe\preg_replace;

/**
 * Galette members controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

#[Route(
    name: 'removeMember',
    pattern: '/member/remove/{id:\d+}',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'removeMembers',
    pattern: '/members/remove',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'doRemoveMember',
    pattern: '/member/remove[/{id:\d+}]',
    methods: ['POST'],
    handler: 'delete'
)]
class MembersController extends CrudController
{
    use MassChangesHelper;

    private bool $is_self_membership = false;
    /** Address confirmed before self subscription, null when there is none to confirm */
    private ?string $confirmed_email = null;
    private bool $add_child = false;

    #[Inject]
    protected Status $status;

    #[Inject]
    protected Roles $roles;

    #[Inject]
    protected Coordinates $coordinates;

    /** Mass changes disable events, mails would be sent for each of them: webhooks are notified on their own */
    #[Inject]
    protected WebhookListener $webhook_listener;

    // CRUD - Create

    /**
     * Add page
     */
    #[Route(
        name: 'addMember',
        pattern: '/member/add',
        methods: ['GET']
    )]
    public function add(Request $request, Response $response): Response
    {
        return $this->edit(request: $request, response: $response, id: null, action: 'add');
    }

    /**
     * Add child page
     */
    #[Route(
        name: 'addMemberChild',
        pattern: '/member/add/child',
        methods: ['GET']
    )]
    public function addChild(Request $request, Response $response): Response
    {
        if (!$this->accessControl->can('member:create-child') || $this->login->isSuperAdmin()) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }
        $this->setAddChild();
        return $this->edit(request: $request, response: $response, id: null, action: 'add');
    }

    /**
     * Self subscription page
     */
    #[Route(
        name: 'subscribe',
        pattern: '/subscribe',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function selfSubscribe(Response $response, SubscriptionEmail $confirmation): Response
    {
        if (!$this->preferences->pref_bool_selfsubscribe || $this->login->isLogged()) {
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('slash'));
        }

        $confirmed_email = null;
        if ($confirmation->isRequired()) {
            $confirmed_email = $confirmation->getConfirmed();
            if ($confirmed_email === null) {
                return $this->askSubscriptionEmail($response, $confirmation);
            }
        }

        $member = $this->factory->make(Adherent::class);
        $member->enableDep('dynamics');

        //mark as self membership
        $member->setSelfMembership();

        $submitted = $this->replayFormValues($member, 'member_subscribe');
        $kept_files = $this->pullFormFiles('member_subscribe');

        // flagging required fields
        $fc = $this->fields_config;
        $form_elements = $fc->getFormElements($this->login, new: true, selfs: true);
        if ($confirmed_email !== null) {
            $member->setVerifiedEmail($confirmed_email);
            $form_elements['fieldsets'] = $this->lockConfirmedEmail($form_elements['fieldsets']);
        }

        // members
        $m = $this->factory->make(Members::class);
        $members = $m->getDropdownMembers();

        $params = [
            'members' => [
                'filters'   => $m->getFilters(),
                'count'     => $m->getCount()
            ]
        ];

        if (count($members)) {
            $params['members']['list'] = $members;
        }

        $gaptcha = $confirmed_email === null ? $this->newGaptcha() : null;

        $titles = new Titles($this->zdb);

        // display page
        $this->view->render(
            $response,
            'pages/member_form.html.twig',
            [
                'page_title'           => _T("Registration"),
                'parent_tpl'           => 'public_page.html.twig',
                'member'               => $member,
                'self_adh'             => true,
                'autocomplete_options' => true,
                'osocials'             => new Social($this->zdb),
                // pseudo random int
                'time'                 => time(),
                'titles_list'          => $titles->getList(),
                'fieldsets'            => $form_elements['fieldsets'],
                'hidden_elements'      => $form_elements['hiddens'],
                'submitted'            => $submitted,
                'kept_files'           => $kept_files,
                'warning_detected'     => $this->keptFilesWarnings($kept_files),
                //self_adh specific
                'show_family'          => false,
                'edit_family'          => false,
                'gaptcha'              => $gaptcha,
                'confirmed_email'      => $confirmed_email
            ] + $params
        );
        return $response;
    }

    /**
     * First steps of self subscription: ask for the email address, then for the code sent there
     *
     * @param Response          $response     PSR Response
     * @param SubscriptionEmail $confirmation Address confirmation
     */
    private function askSubscriptionEmail(Response $response, SubscriptionEmail $confirmation): Response
    {
        $pending = $confirmation->getPending();
        $this->view->render(
            $response,
            'pages/subscribe_email.html.twig',
            [
                'page_title' => _T("Registration"),
                'pending'    => $pending,
                'email'      => $this->pullFormValues('subscribe_email')['email'] ?? '',
                'gaptcha'    => $pending === null ? $this->newGaptcha() : null
            ]
        );
        return $response;
    }

    /**
     * The confirmed address cannot be changed in the form, and there is no need for another captcha
     *
     * @param array<int, \stdClass> $fieldsets Form fieldsets
     *
     * @return array<int, \stdClass>
     */
    private function lockConfirmedEmail(array $fieldsets): array
    {
        foreach ($fieldsets as $fieldset) {
            if (isset($fieldset->elements['email_adh'])) {
                $fieldset->elements['email_adh']->readonly = true;
            }
            //on self subscription, this is where the captcha is
            unset($fieldset->elements['mdp_adh']);
        }
        return array_values(array_filter($fieldsets, static fn(\stdClass $fieldset): bool => $fieldset->elements !== []));
    }

    /**
     * Get a new captcha, and remember its answer
     */
    private function newGaptcha(): Gaptcha
    {
        $gaptcha = new Gaptcha($this->i18n);
        $this->session->gaptcha = $gaptcha;
        return $gaptcha;
    }

    /**
     * Add action
     */
    #[Route(
        name: 'doAddMember',
        pattern: '/member/store',
        methods: 'POST',
        description: 'Process member creation',
        requiresAuth: false
    )]
    public function doAdd(Request $request, Response $response): Response
    {
        return $this->store($request, $response);
    }

    /**
     * Add child action
     */
    #[Route(
        name: 'doAddMemberChild',
        pattern: '/member/store/child',
        methods: 'POST',
        description: 'Process child member creation'
    )]
    public function doAddChild(Request $request, Response $response): Response
    {
        if (!$this->accessControl->can('member:create-child') || $this->login->isSuperAdmin()) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }
        $this->setAddChild();
        return $this->store($request, $response);
    }

    /**
     * Self subscription add action
     */
    #[Route(
        name: 'storeselfmembers',
        pattern: '/subscribe/store',
        methods: 'POST',
        description: 'Process self-subscription form',
        requiresAuth: false
    )]
    public function doSelfSubscribe(
        Request $request,
        Response $response,
        AuthThrottle $throttle,
        SubscriptionEmail $confirmation
    ): Response {
        if (!$this->preferences->pref_bool_selfsubscribe || $this->login->isLogged()) {
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('slash'));
        }

        $this->setSelfMembership();
        if ($confirmation->isRequired()) {
            $this->confirmed_email = $confirmation->getConfirmed();
            if ($this->confirmed_email === null) {
                return $this->redirectWithErrors(
                    response: $response,
                    errors: [_T("Please confirm your email address first.")],
                    redirect_url: $this->routeparser->urlFor('subscribe')
                );
            }
            //the code sent to that address has already been counted, and no other address can be posted
            $post = ['email_adh' => $this->confirmed_email] + $this->getPostedData($request);
            return $this->doAdd($request->withParsedBody($post), $response);
        }

        //anybody can subscribe, and every subscription creates rows and sends
        //mail. The arithmetic question of the form stops a careless robot, not
        //one written for this form.
        $delay = $throttle->getSubscribeDelay();
        if ($delay > 0) {
            $this->flash->addMessage(
                'error_detected',
                _T("Too many requests. Please try again later.")
            );
            $this->history->add(_T("Self registration throttled"));
            Analog::log(
                'Self subscription throttled, ' . $delay . ' seconds left.',
                Analog::INFO
            );
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('subscribe'));
        }
        $throttle->recordSubscribe();

        return $this->doAdd($request, $response);
    }


    /**
     * Duplicate action
     *
     * @param int $id_adh Member ID to duplicate
     */
    #[Route(
        name: 'duplicateMember',
        pattern: '/members/duplicate/{' . Adherent::PK . ':\d+}',
        methods: ['GET']
    )]
    public function duplicate(Response $response, int $id_adh): Response
    {
        $adh = $this->factory->make(
            Adherent::class,
            [
                'args' => $id_adh,
                'deps' => ['dynamics' => true, 'parent' => true]
            ]
        );
        //the copy carries administrative information: the source must be managed, not only any member
        if (
            !$this->accessControl->can('member:create')
            || $adh->id === null
            || !$this->accessControl->can('member:manage', $adh)
        ) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        //the form page duplicates it
        $this->session->duplicate_member = (int)$adh->id;

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('addMember'));
    }

    // /CRUD - Create
    // CRUD - Read

    /**
     * Display member card
     *
     * @param int $id Member ID
     */
    #[Route(
        name: 'member',
        pattern: '/member/{id:\d+}',
        methods: 'GET',
        description: 'Display member details card'
    )]
    public function show(Response $response, int $id): Response
    {
        $member = $this->factory->make(Adherent::class);
        $member
            ->enableAllDeps()
            ->load($id);

        if (!$member->canShow($this->login)) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('me')
            );
        }

        if ($member->id == null) {
            //member does not exist!
            return $this->redirectNoMember($response, $id);
        }

        // flagging fields visibility
        $fc = $this->fields_config;
        $display_elements = $fc->getDisplayElements($this->login);
        $can_manage_roles = $this->accessControl->can('role:manage');

        $maps = [];
        if ($this->preferences->pref_maps_enabled) {
            $maps = $this->getMapsParams() + [
                'member_position'   => $this->coordinates->get($member->id),
                'can_edit_position' => $member->canEdit($this->login)
            ];
        }

        // display page
        $this->view->render(
            $response,
            'pages/member_show.html.twig',
            $maps + [
                'page_title'        => sprintf('%s - %s', $member->sfullname, _T("Profile")),
                'member'            => $member,
                'pref_lang'         => $this->i18n->getNameFromId($member->language),
                'pref_card_self'    => $this->preferences->pref_card_self,
                'groups'            => Groups::getSimpleList($this->zdb),
                'readable_groups'   => $this->accessControl->getGroupScope('group:read'),
                'time'              => time(),
                'display_elements'  => $display_elements,
                'email_check'       => $this->getEmailCheckParams($member),
                'show_photo'        => $fc->isVisibleFor('photo', $this->login->getAccessLevel()),
                'osocials'          => new Social($this->zdb),
                'navigate'          => $this->handleNavigationLinks($member->id),
                'member_roles'      => $can_manage_roles ? $this->roles->getRolesOf($member) : [],
                'assignable_roles'  => $can_manage_roles ? array_filter(
                    $this->roles->getList(),
                    fn(Role $role): bool => !$role->isSystem()
                ) : []
            ]
        );
        return $response;
    }

    /**
     * Get member VCard
     *
     * @param int $id Member ID
     */
    #[Route(
        name: 'memberVCard',
        pattern: '/member/vcard/{id:\d+}',
        methods: 'GET',
        description: 'Export member as vCard'
    )]
    public function vcard(Response $response, int $id): Response
    {
        $member = $this->factory->make(Adherent::class);
        $member
            ->enableAllDeps()
            ->load($id);

        if (!$member->canShow($this->login)) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('me')
            );
        }

        if ($member->id == null) {
            //member does not exist!
            return $this->redirectNoMember($response, $id);
        }

        $response = $response
            ->withHeader('Content-type', 'text/x-vcard')
            ->withHeader('Content-Disposition', 'attachment;filename="vcard_member_' . $member->id . '.vcf"');
        $response->getBody()->write($member->getVCard()->serialize());
        return $response;
    }

    /**
     * Own card show
     */
    #[Route(
        name: 'me',
        pattern: '/member/me',
        methods: 'GET',
        description: 'Display current logged-in member card'
    )]
    public function showMe(Response $response): Response
    {
        if ($this->login->isSuperAdmin()) {
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('slash'));
        }
        return $this->show($response, $this->login->id ?? throw new \LogicException('Logged-in member has no id'));
    }

    /**
     * Redirect former public members list URLs
     *
     * "list" is deprecated since 1.2.0, "members" since 0.9.3
     *
     * @param string|null $option One of 'page' or 'order'
     * @param string|null $value  Value of the option
     */
    #[Route(
        name: 'publicMembersListLegacy',
        pattern: '/public/{orig:list|members}[/{option:page|order}/{value:\d+|\w+}]',
        methods: ['GET'],
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function legacyPublicMembersList(
        Response $response,
        ?string $option = null,
        ?string $value = null
    ): Response {
        $args = [];
        if ($option !== null && $value !== null) {
            $args['option'] = $option;
            $args['value'] = $value;
        }
        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('publicMembersList', $args));
    }

    /**
     * Redirect former public members gallery URLs
     *
     * "trombi" is deprecated since 1.2.0, "trombinoscope" since 0.9.3
     */
    #[Route(
        name: 'publicMembersGalleryLegacy',
        pattern: '/public/{orig:trombinoscope|trombi}',
        methods: ['GET'],
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function legacyPublicMembersGallery(Response $response): Response
    {
        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('publicMembersGallery'));
    }

    /**
     * Public members list
     *
     * @param string|null     $option One of 'page' or 'order'
     * @param string|int|null $value  Value of the option
     */
    #[Route(
        name: 'publicMembersList',
        pattern: '/public/members/list[/{option:page|order}/{value:\d+|\w+}]',
        methods: ['GET'],
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function publicMembersList(
        Response $response,
        ?string $option = null,
        string|int|null $value = null,
    ): Response {
        return $this->publicList(
            response: $response,
            args: [
                'filter_name' => $this->getFilterName(static::getDefaultFilterName(), ['prefix' => 'public', 'suffix' => 'list']),
                'with_photos' => false,
                'page_title' => _T("Members"),
                'template' => 'pages/public/members_list.html.twig',
                'html_class' => '',
            ],
            option: $option,
            value: $value
        );
    }

    /**
     * Public members gallery
     *
     * @param string|null     $option One of 'page' or 'order'
     * @param string|int|null $value  Value of the option
     */
    #[Route(
        name: 'publicMembersGallery',
        pattern: '/public/members/gallery[/{option:page|order}/{value:\d+|\w+}]',
        methods: ['GET'],
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function publicMembersGallery(
        Response $response,
        ?string $option = null,
        string|int|null $value = null,
    ): Response {
        return $this->publicList(
            response: $response,
            args: [
                'filter_name' => $this->getFilterName(static::getDefaultFilterName(), ['prefix' => 'public', 'suffix' => 'trombi']),
                'with_photos' => true,
                'page_title' => _T("Gallery"),
                'template' => 'pages/public/members_gallery.html.twig',
                'html_class' => 'gallery',
            ],
            option: $option,
            value: $value
        );
    }

    /**
     * Public staff list
     *
     * @param string|null     $option One of 'page' or 'order'
     * @param string|int|null $value  Value of the option
     */
    #[Route(
        name: 'publicStaffList',
        pattern: '/public/staff/list[/{option:page|order}/{value:\d+|\w+}]',
        methods: ['GET'],
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function publicStaffList(
        Response $response,
        ?string $option = null,
        string|int|null $value = null,
    ): Response {
        $filter_name = $this->getFilterName(static::getDefaultFilterName(), ['prefix' => 'public', 'suffix' => 'stafflist']);
        $filters = new MembersList($this->preferences);
        $this->session->$filter_name = $filters;

        return $this->publicList(
            response: $response,
            args: [
                'filter_name' => $filter_name,
                'with_photos' => false,
                'page_title' => _T("Staff"),
                'template' => 'pages/public/staff_list.html.twig',
                'html_class' => '',
                'staff' => true,
            ],
            option: $option,
            value: $value
        );
    }

    /**
     * Public staff gallery
     *
     * @param string|null     $option One of 'page' or 'order'
     * @param string|int|null $value  Value of the option
     */
    #[Route(
        name: 'publicStaffGallery',
        pattern: '/public/staff/gallery[/{option:page|order}/{value:\d+|\w+}]',
        methods: ['GET'],
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function publicStaffGallery(
        Response $response,
        ?string $option = null,
        string|int|null $value = null,
    ): Response {
        $filter_name = $this->getFilterName(static::getDefaultFilterName(), ['prefix' => 'public', 'suffix' => 'stafftrombi']);
        $filters = new MembersList($this->preferences);
        $this->session->$filter_name = $filters;

        return $this->publicList(
            response: $response,
            args: [
                'filter_name' => $filter_name,
                'with_photos' => true,
                'page_title' => _T("Staff gallery"),
                'template' => 'pages/public/staff_gallery.html.twig',
                'html_class' => 'gallery',
                'staff' => true,
            ],
            option: $option,
            value: $value
        );
    }

    /**
     * Public pages (gallery, list)
     *
     * @param array<string, mixed> $args   Route arguments
     * @param string|null          $option One of 'page' or 'order'
     * @param string|int|null      $value  Value of the option
     */
    private function publicList(
        Response $response,
        array $args,
        ?string $option = null,
        string|int|null $value = null,
    ): Response {
        $varname = $args['filter_name'];
        $filters = $this->session->$varname ?? new MembersList($this->preferences);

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

        $m = $this->factory->make(Members::class, ['filters' => $filters]);
        if ($args['staff'] ?? false) {
            $members = $m->getPublicStaffList($args['with_photos'] ?? false);
        } else {
            $members = $m->getPublicList($args['with_photos'] ?? false);
        }

        $this->session->$varname = $filters;

        //assign pagination variables to the template and add pagination links
        $filters->setViewPagination($this->routeparser, $this->view, false);

        // display page
        $this->view->render(
            $response,
            $args['template'],
            [
                'page_title' => $args['page_title'],
                'additional_html_class' => $args['html_class'] ?? '',
                'members' => $members,
                'nb_members' => $m->getCount(),
                'filters' => $filters,
                // pseudo random int
                'time' => time(),
            ]
        );
        return $response;
    }

    /**
     * Filter public members list
     */
    #[Route(
        name: 'filterPublicMembersList',
        pattern: '/public/members/list/filter[/{from}]',
        methods: ['POST'],
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function filterPublicMembersList(Request $request, Response $response): Response
    {
        return $this->filterPublicList(
            request: $request,
            response: $response,
            type: 'list',
            route: 'publicMembersList'
        );
    }

    /**
     * Filter public members gallery
     */
    #[Route(
        name: 'filterPublicMembersGallery',
        pattern: '/public/members/gallery/filter[/{from}]',
        methods: ['POST'],
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function filterPublicMembersGallery(Request $request, Response $response): Response
    {
        return $this->filterPublicList(
            request: $request,
            response: $response,
            type: 'trombi',
            route: 'publicMembersGallery'
        );
    }

    /**
     * Public pages filtering (gallery, list)
     *
     * @param string $type  Type
     * @param string $route Filter route
     */
    private function filterPublicList(Request $request, Response $response, string $type, string $route): Response
    {
        $post = $this->getPostedData($request);

        $varname = $this->getFilterName(static::getDefaultFilterName(), ['prefix' => 'public', 'suffix' => $type]);
        $filters = $this->session->$varname ?? new MembersList($this->preferences);

        //reintialize filters
        if (isset($post['clear_filter'])) {
            $filters = new MembersList($this->preferences);
        } elseif (isset($post['nbshow'])) {
            //number of rows to show
            $filters->show = (int)$post['nbshow'];
        }

        $this->session->$varname = $filters;

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor($route));
    }

    /**
     * Members list
     *
     * @param string|null     $option One of 'page' or 'order'
     * @param int|string|null $value  Value of the option
     */
    #[Route(
        name: 'members',
        pattern: '/members[/{option:page|order}/{value:\d+|\w+}]',
        methods: ['GET']
    )]
    public function list(Request $request, Response $response, ?string $option = null, int|string|null $value = null): Response
    {
        if (isset($this->session->{$this->getFilterName(static::getDefaultFilterName())})) {
            $filters = $this->session->{$this->getFilterName(static::getDefaultFilterName())};
        } else {
            $filters = new MembersList($this->preferences);
        }

        if ($option !== null) {
            switch ($option) {
                case 'page':
                    $filters->current_page = (int)$value;
                    break;
                case 'order':
                    $filters->orderby = $value;
                    break;
            }
        }

        $members = $this->factory->make(Members::class, ['filters' => $filters]);

        $members_list = $members->getVisibleMembersList(as_members: true);
        $members->setListData($members_list);

        $galette_list = $this->lists_config->getDisplayElements($this->login);
        $dynamic_values = $this->getListDynamicValues($galette_list, $members_list);

        $groups = $this->factory->make(Groups::class);
        $groups_list = $groups->getList();

        //assign pagination variables to the template and add pagination links
        $filters->setViewPagination($this->routeparser, $this->view, false);
        $filters->setViewCommonsFilters($this->view, $members);

        $this->session->{$this->getFilterName(static::getDefaultFilterName())} = $filters;

        // display page
        $this->view->render(
            $response,
            'pages/members_list.html.twig',
            ($this->preferences->pref_maps_enabled ? $this->getMapsParams() : []) + [
                'page_title'            => _T("List of members"),
                'require_mass'          => true,
                'members'               => $members_list,
                'filter_groups_options' => $groups_list,
                'nb_members'            => $members->getCount(),
                'filters'               => $filters,
                'adv_filters'           => $filters instanceof AdvancedMembersList,
                'galette_list'          => $galette_list,
                'dynamic_values'        => $dynamic_values,
                'documentation'         => 'usermanual/adherents.html#members-list'
            ]
        );
        return $response;
    }

    /**
     * Get dynamic fields values displayed in members list
     *
     * @param array<int,\stdClass> $galette_list List display elements
     * @param array<Adherent>      $members      Displayed members
     *
     * @return array<int, array<string, array{full: string, short: string}>> values per member id and list field
     */
    private function getListDynamicValues(array $galette_list, array $members): array
    {
        $fields = [];
        foreach ($galette_list as $column) {
            if ($column->is_dynamic ?? false) {
                $fields[$column->dynamic_id] = $column;
            }
        }
        if (count($fields) === 0 || count($members) === 0) {
            return [];
        }

        $fieldset = new DynamicFieldsSet($this->zdb, $this->login);
        $values = $fieldset->getValuesFor(
            'adh',
            array_map(fn(Adherent $member) => (int)$member->id, $members),
            array_keys($fields)
        );

        $dynamic_values = [];
        foreach ($values as $field_id => $members_values) {
            $column = $fields[$field_id];
            foreach ($members_values as $member_id => $occurrences) {
                $texts = array_map(
                    fn(string $value) => DynamicFieldsSet::getTextValue($column->field, $value),
                    $occurrences
                );
                $full = trim(preg_replace('/\s+/u', ' ', implode(', ', $texts)));
                if ($full === '') {
                    continue;
                }
                $short = $full;
                if (mb_strlen($full) > ListsConfig::DYNAMIC_VALUE_LENGTH) {
                    $short = rtrim(mb_substr($full, 0, ListsConfig::DYNAMIC_VALUE_LENGTH)) . '…';
                }
                $dynamic_values[$member_id][$column->field_id] = [
                    'full'  => $full,
                    'short' => $short
                ];
            }
        }

        return $dynamic_values;
    }

    /**
     * Members filtering
     */
    #[Route(
        name: 'filter-memberslist',
        pattern: '/members/filter',
        methods: ['POST']
    )]
    public function filter(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        $filters = $this->session->{$this->getFilterName(static::getDefaultFilterName())} ?? new MembersList($this->preferences);

        //reinitialize filters
        if (isset($post['clear_filter'])) {
            $filters = new MembersList($this->preferences);
        } elseif (isset($post['clear_adv_filter']) || isset($post['adv_criteria'])) {
            if (isset($post['clear_adv_filter'])) {
                $this->session->{$this->getFilterName(static::getDefaultFilterName())} = null;
                unset($this->session->{$this->getFilterName(static::getDefaultFilterName())});
            }

            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('advanced-search'));
        } else {
            $this->setSimpleFilters($filters, $post);

            if (isset($post['advanced_filtering'])) {
                //Advanced filters
                unset($post['advanced_filtering']);
                $filters = $this->getAdvancedFilters($post);
            }
        }

        if (isset($post['savesearch'])) {
            //307: criteria must be posted again
            return $response
                ->withStatus(307)
                ->withHeader('Location', $this->routeparser->urlFor('saveSearch'));
        }

        //setting criteria only checks their form
        $discarded = $filters->validate($this->zdb, $this->preferences, $this->login);
        if ($discarded !== []) {
            $this->flash->addMessage(
                'warning_detected',
                sprintf(
                    //TRANS: %1$s is the list of ignored criteria
                    _T('Some search criteria have been ignored: %1$s'),
                    implode(', ', $discarded)
                )
            );
        }

        $this->session->{$this->getFilterName(static::getDefaultFilterName())} = $filters;

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('members'));
    }

    /**
     * Set simple filters from posted values
     *
     * @param MembersList         $filters Filters to set
     * @param array<string,mixed> $post    Posted values
     */
    private function setSimpleFilters(MembersList $filters, array $post): void
    {
        //string to filter
        if (isset($post['filter_str'])) { //filter search string
            $filters->filter_str = $post['filter_str'];
        }
        //field to filter
        if (isset($post['field_filter']) && is_numeric($post['field_filter'])) {
            $filters->field_filter = (int)$post['field_filter'];
        }
        //membership to filter
        if (isset($post['membership_filter']) && is_numeric($post['membership_filter'])) {
            $filters->membership_filter = (int)$post['membership_filter'];
        }
        //account status to filter
        if (isset($post['filter_account']) && is_numeric($post['filter_account'])) {
            $filters->filter_account = (int)$post['filter_account'];
        }
        //email filter
        if (isset($post['email_filter'])) {
            $filters->email_filter = (int)$post['email_filter'];
        }
        //group filter
        if (isset($post['group_filter'])) {
            $group_filter = (int)$post['group_filter'];
            $filters->group_filter = $group_filter > 0 || $group_filter === Members::GROUP_NONE
                ? $group_filter
                : null;
        }
        //number of rows to show
        if (isset($post['nbshow'])) {
            $filters->show = (int)$post['nbshow'];
        }
    }

    /**
     * Advanced filters from posted values
     *
     * @param array<string,mixed> $post Posted values
     */
    private function getAdvancedFilters(array $post): AdvancedMembersList
    {
        $filters = new AdvancedMembersList($this->preferences);
        $freed = false;
        foreach ($post as $k => $v) {
            if (str_starts_with($k, 'free_')) {
                if (!$freed) {
                    $this->setFreeSearch($filters, $post);
                    $freed = true;
                }
            } elseif ($k == 'groups_search') {
                $this->setGroupsSearch($filters, $post);
            } elseif ($k !== 'groups_logical_operator') {
                //groups logical operator is set along with groups searched
                $this->setAdvancedFilter($filters, $k, $v);
            }
        }
        return $filters;
    }

    /**
     * Set an advanced filter from its posted value
     *
     * @param AdvancedMembersList $filters Filters to set
     * @param string              $k       Filter name
     * @param mixed               $v       Posted value
     */
    private function setAdvancedFilter(AdvancedMembersList $filters, string $k, mixed $v): void
    {
        switch ($k) {
            case 'contrib_min_amount':
            case 'contrib_max_amount':
                $v = trim($v) !== '' ? (float)str_replace(',', '.', trim($v)) : null;
                break;
        }
        $filters->$k = $v;
    }

    /**
     * Set free search criteria from posted values
     *
     * @param AdvancedMembersList $filters Filters to set
     * @param array<string,mixed> $post    Posted values
     */
    private function setFreeSearch(AdvancedMembersList $filters, array $post): void
    {
        $i = 0;
        foreach ($post['free_field'] as $f) {
            $qry_op = (int)$post['free_query_operator'][$i];
            //emptiness operators do not need any value
            $no_value = in_array(
                $qry_op,
                [AdvancedMembersList::OP_IS_EMPTY, AdvancedMembersList::OP_IS_NOT_EMPTY],
                strict: true
            );
            if (
                trim((string)$f) !== ''
                && ($no_value || trim((string)($post['free_text'][$i] ?? '')) !== '')
            ) {
                $fs_search = $no_value ? '' : (string)$post['free_text'][$i];
                $log_op
                    = (int)$post['free_logical_operator'][$i];
                $type = (int)$post['free_type'][$i];
                $fs = [
                    'idx'       => $i,
                    'field'     => $f,
                    'type'      => $type,
                    'search'    => $fs_search,
                    'log_op'    => $log_op,
                    'qry_op'    => $qry_op
                ];
                $filters->free_search = $fs;
            }
            $i++;
        }
    }

    /**
     * Set groups search criteria from posted values
     *
     * @param AdvancedMembersList $filters Filters to set
     * @param array<string,mixed> $post    Posted values
     */
    private function setGroupsSearch(AdvancedMembersList $filters, array $post): void
    {
        $i = 0;
        $filters->groups_search_log_op = (int)$post['groups_logical_operator'];
        foreach ($post['groups_search'] as $g) {
            if (trim((string)$g) !== '') {
                $gs = [
                    'idx'       => $i,
                    'group'     => $g
                ];
                $filters->groups_search = $gs;
            }
            $i++;
        }
    }

    /**
     * Advanced search page
     */
    #[Route(
        name: 'advanced-search',
        pattern: '/advanced-search',
        methods: ['GET']
    )]
    public function advancedSearch(Response $response): Response
    {
        if (isset($this->session->{$this->getFilterName(static::getDefaultFilterName())})) {
            $filters = $this->session->{$this->getFilterName(static::getDefaultFilterName())};
            if (!$filters instanceof AdvancedMembersList) {
                $filters = new AdvancedMembersList($this->preferences, $filters);
            }
        } else {
            $filters = new AdvancedMembersList($this->preferences);
        }

        $groups = $this->factory->make(Groups::class);
        $groups_list = $groups->getList();

        //we want only visible fields
        $fields = array_filter($this->members_fields, FieldsConfig::isColumn(...));
        $fc = $this->fields_config;
        $fc->filterVisible($this->login, $fields);

        //dynamic fields
        $member = $this->factory->make(Adherent::class);
        $member
            ->disableAllDeps()
            ->enableDep('dynamics')
            ->loadFromLoginOrMail($this->login->login ?? '');
        $adh_dynamics = new DynamicFieldsHandle($this->zdb, $this->login, $member);

        $contrib = $this->factory->make(Contribution::class);
        $contrib_dynamics = new DynamicFieldsHandle($this->zdb, $this->login, $contrib);

        //Contributions types
        $ct = new ContributionsTypes($this->zdb);

        //Payment types
        $ptypes = new PaymentTypes(
            $this->zdb,
            $this->preferences,
            $this->login
        );
        $ptlist = $ptypes->getList();

        $filters->setViewCommonsFilters(
            $this->view,
            $this->factory->make(Members::class, ['filters' => $filters])
        );

        //known membership periods, most recent first
        $oldest = Members::getOldestMembershipDate($this->zdb);
        $membership_periods = $oldest === null
            ? []
            : array_reverse($this->preferences->getMembershipPeriods($oldest));

        $social = new Social($this->zdb);
        $types = $member->getMemberRegisteredTypes();
        $social_types = [];
        foreach ($types as $type) {
            $social_types[$type] = $social->getSystemType($type);
        }

        // display page
        $this->view->render(
            $response,
            'pages/advanced_search.html.twig',
            [
                'page_title'            => _T("Advanced search"),
                'filter_groups_options' => $groups_list,
                'search_fields'         => $fields,
                'adh_dynamics'          => $adh_dynamics->getSearchFields(),
                'contrib_dynamics'      => $contrib_dynamics->getSearchFields(),
                'adh_socials'           => $social_types,
                'statuts'               => $this->status->getList(),
                'contributions_types'   => $ct->getList(),
                'contributions_filters' => $this->factory->make(Members::class)->canFilterOnContributions(),
                'filters'               => $filters,
                'payments_types'        => $ptlist,
                'membership_periods'    => $membership_periods,
                'relative_anchors'      => RelativeDate::getAnchors(
                    $this->preferences->getMembershipPeriodStart() !== null
                ),
                'relative_units'        => RelativeDate::getUnits(),
                'documentation'         => 'usermanual/recherche.html#advanced-search'
            ]
        );
        return $response;
    }

    /**
     * Batch actions handler
     */
    #[Route(
        name: 'batch-memberslist',
        pattern: '/members/batch',
        methods: ['POST']
    )]
    public function handleBatch(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);

        if (isset($post['entries_sel'])) {
            if (isset($this->session->{$this->getFilterName(static::getDefaultFilterName())})) {
                $filters = $this->session->{$this->getFilterName(static::getDefaultFilterName())};
            } else {
                $filters = new MembersList($this->preferences);
            }

            $filters->selected = $post['entries_sel'];
            $knowns = [
                'cards' => 'pdf-members-cards',
                'labels' => 'pdf-members-labels',
                'sendmail' => 'mailing',
                'attendance_sheet' => 'attendance_sheet_details',
                'csv' => 'csv-memberslist',
                'delete' => 'removeMembers',
                'masschange' => 'masschangeMembers',
                'masscontributions' => 'massAddContributionsChooseType'
            ];

            foreach ($knowns as $known => $redirect_url) {
                if (isset($post[$known])) {
                    $this->session->{$this->getFilterName(static::getDefaultFilterName(), ['suffix' => $known])} = $filters;
                    $redirect_url = $this->routeparser->urlFor($redirect_url);
                    if ($known === 'sendmail') {
                        $redirect_url .= '?mailing_new=new';
                    }
                    return $response
                        ->withStatus(301)
                        ->withHeader('Location', $redirect_url);
                }
            }

            throw new \RuntimeException('Does not know what to batch :(');
        } else {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("No member was selected, please check at least one name.")],
                redirect_url: $this->routeparser->urlFor('members')
            );
        }
    }

    // /CRUD - Read
    // CRUD - Update

    /**
     * Edit page
     *
     * @param ?int   $id     Member id/array of members id
     * @param string $action null or 'add'
     */
    #[Route(
        name: 'editMember',
        pattern: '/member/edit/{id:\d+}',
        methods: ['GET']
    )]
    public function edit(
        Request $request,
        Response $response,
        ?int $id = null,
        string $action = 'edit'
    ): Response {
        //instantiate member object
        $member = $this->factory->make(Adherent::class)->enableAllDeps();

        //member to duplicate, from duplicate action
        $duplicate = $this->session->duplicate_member ?? null;
        unset($this->session->duplicate_member);

        $can = $this->loadEditedMember($member, $id, $duplicate);
        if ($can === null) {
            //not possible to load member, exit
            return $this->redirectNoMember($response, (int)$id);
        }

        if (!$can) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('me')
            );
        }

        //if adding a child, force parent here
        if ($this->isAddChild()) {
            $member->setParents([(int)$this->login->id]);
        }

        $submitted = $this->replayFormValues($member, 'member_' . ($id ?? 'new'));
        $kept_files = $this->pullFormFiles('member_' . ($id ?? 'new'));
        // parents, or children
        $route_params = $this->getFamilyParams($member);
        $homonyms = $this->pullFormValues('homonyms_member_' . ($id ?? 'new'));
        if ($homonyms !== null) {
            $route_params['homonyms'] = $homonyms;
        }

        // flagging required fields
        $fc = $this->fields_config;

        // password required if we create a new member
        if ($id !== null) {
            $fc->setNotRequired('mdp_adh');
        }

        //handle requirements for parent fields
        $tpl_parent_fields = $this->getRequiredParentFields($member); //for JS when detaching

        // flagging required fields invisible to members
        if ($this->accessControl->can('member:manage')) {
            $fc->setNotRequired('activite_adh');
            $fc->setNotRequired('id_statut');
        }

        // template variable declaration
        $title = $member->id != ''
            ? sprintf('%s - %s', $member->sfullname, _T("Edit profile"))
            : _T("New member");

        //Titles
        $titles = new Titles($this->zdb);

        //Groups
        $groups = $this->factory->make(Groups::class);
        $groups_list = $groups->getAll();

        $form_elements = $fc->getFormElements(
            $this->login,
            $id === null
        );

        if ($action === 'edit') {
            $route_params['navigate'] = $this->handleNavigationLinks(
                $member->id ?? throw new \LogicException('Edited member has no id')
            );
        }

        if ($member->id && $this->preferences->pref_maps_enabled) {
            $route_params += $this->getMapsParams() + [
                'member_position'   => $this->coordinates->get($member->id),
                'can_edit_position' => $member->canEdit($this->login)
            ];
        }

        if ($member->id && $this->accessControl->can('role:manage')) {
            $route_params += $this->getRolesParams($member, $submitted);
        }

        //groups of a submission displayed again; inputs that could not be changed are not posted
        if ($submitted !== null) {
            $route_params['submitted_groups'] = array_keys(Group::parsePosted($submitted['groups_adh'] ?? []));
            $route_params['submitted_managed_groups'] = array_keys(
                Group::parsePosted($submitted['groups_managed_adh'] ?? [])
            );
        }

        $route_params['email_check'] = $this->getEmailCheckParams($member);

        // display page
        $this->view->render(
            $response,
            'pages/member_form.html.twig',
            [
                'parent_tpl'        => 'page.html.twig',
                'autocomplete_options'      => true,
                'page_title'        => $title,
                'member'            => $member,
                'self_adh'          => false,
                // pseudo random int
                'time'              => time(),
                'titles_list'       => $titles->getList(),
                'statuts'           => $this->status->getList(),
                'groups'            => $groups_list,
                'fieldsets'         => $form_elements['fieldsets'],
                'hidden_elements'   => $form_elements['hiddens'],
                'parent_fields'     => $tpl_parent_fields,
                'addchild'          => $this->isAddChild(),
                'show_photo'        => $fc->isVisibleFor('photo', $this->login->getAccessLevel()),
                'osocials'          => new Social($this->zdb),
                'submitted'         => $submitted,
                'kept_files'        => $kept_files,
                'warning_detected'  => $this->keptFilesWarnings($kept_files),
                'documentation'     => 'usermanual/adherents.html'
            ] + $route_params
        );
        return $response;
    }

    /**
     * What the pages of a member need to have the email address confirmed
     *
     * @param Adherent $member Member
     *
     * @return array{allowed: bool, pending: ?string}
     */
    private function getEmailCheckParams(Adherent $member): array
    {
        $confirmation = $this->factory->make(EmailConfirmation::class);
        return [
            'allowed' => $confirmation->isAllowed($member),
            'pending' => $confirmation->getPendingEmail($member)
        ];
    }

    /**
     * Keep the current address when members have to confirm the new one; everything else is stored
     *
     * @param Adherent $member Member
     *
     * @return ?string Address to confirm
     */
    private function holdEmailToConfirm(Adherent $member): ?string
    {
        return $this->factory->make(EmailConfirmation::class)->isRequired($member)
            ? $member->holdEmail()
            : null;
    }

    /**
     * Send a code to the new address, once the member is stored
     *
     * @param Adherent $member       Member
     * @param ?string  $email        Address to confirm, if any
     * @param string   $redirect_url Where to go without any address to confirm
     *
     * @return array{0: string, 1: array<string>} Where to go, errors
     */
    private function sendEmailToConfirm(Adherent $member, ?string $email, string $redirect_url): array
    {
        if ($email === null) {
            return [$redirect_url, []];
        }
        $error = $this->factory->make(EmailConfirmation::class)->send($member, $email);
        return $error === null
            ? [$this->routeparser->urlFor('emailCheck', ['id' => (string)$member->id]), []]
            : [$redirect_url, [$error]];
    }

    /**
     * Load edited member, and check it can be edited
     *
     * @param Adherent $member    Member
     * @param ?int     $id        Requested member id
     * @param mixed    $duplicate Member to duplicate
     *
     * @return ?bool null if requested member cannot be loaded
     */
    private function loadEditedMember(Adherent $member, ?int $id, mixed $duplicate): ?bool
    {
        if ($id !== null) {
            //load requested member
            if (!$member->load($id)) {
                return null;
            }
            return $member->canEdit($this->login);
        }

        if ($duplicate !== null) {
            //the copy carries administrative information: the source must be managed
            $can = $member->load((int)$duplicate)
                && $this->canCreate($member)
                && $this->accessControl->can('member:manage', $member);
            $member->setDuplicate();
            return $can;
        }

        return $this->canCreate($member);
    }

    /**
     * Get required fields that come from parent; they are not required when member has a parent
     *
     * @param Adherent $member Member
     *
     * @return array<string>
     */
    private function getRequiredParentFields(Adherent $member): array
    {
        $fc = $this->fields_config;
        $tpl_parent_fields = [];
        foreach ($member->getParentFields() as $field) {
            if ($fc->isRequired($field)) {
                $tpl_parent_fields[] = $field;
                if ($member->hasParent()) {
                    $fc->setNotRequired($field);
                }
            }
        }
        return $tpl_parent_fields;
    }

    /**
     * Get what the form shows of the family of a member: its parents and its children
     *
     * Both are chosen by those who manage the member; a child is added to its parent only.
     *
     * @param Adherent $member Member
     *
     * @return array<string, mixed>
     */
    private function getFamilyParams(Adherent $member): array
    {
        $edit = !$this->isAddChild() && $this->accessControl->can('member:manage', $member);
        if (!$edit) {
            return [
                'edit_family'   => false,
                'show_family'   => $member->hasChildren() || $member->hasParent()
            ];
        }

        return [
            'edit_family'           => true,
            'show_family'           => true,
            'members'               => $this->getFamilyDropdownParams($member, parents: true),
            'children_candidates'   => $this->getFamilyDropdownParams($member, parents: false),
            'parents_rows'          => $this->getFamilyRows(
                $member->getParentIds(),
                $member->getStoredParentIds(),
                ['can_edit' => $member->getParentsRights(), 'stored_can_edit' => $member->getStoredParentsRights()]
            ),
            'children_rows'         => $this->getFamilyRows($member->getChildrenIds(), $member->getStoredChildrenIds())
        ];
    }

    /**
     * Get parents or children to list in the form: stored ones, and those a submission displayed again
     * or a duplication adds; "removed" ones are stored, and were not posted
     *
     * @param list<int>                      $current Identifiers of members, as they are set
     * @param list<int>                      $stored  Identifiers of members, as they are stored
     * @param array<string, array<int,bool>> $rights  What parents can do, as it is set (can_edit) and
     *                                                as it is stored (stored_can_edit); none for children
     *
     * @return list<array{id: int, name: string, state: ?string, can_edit?: bool, stored_can_edit?: bool}>
     */
    private function getFamilyRows(array $current, array $stored, array $rights = []): array
    {
        $ids = array_values(array_unique([...$stored, ...$current]));
        $names = Adherent::getSNames($this->zdb, $ids);
        $rows = [];
        foreach ($ids as $id) {
            $row = [
                'id'    => $id,
                'name'  => trim($names[$id] ?? '#' . $id),
                'state' => match (true) {
                    !in_array($id, $stored, strict: true) => 'added',
                    !in_array($id, $current, strict: true) => 'removed',
                    default => null
                }
            ];
            if ($rights !== []) {
                //a parent can change the member unless told otherwise
                $row['stored_can_edit'] = $rights['stored_can_edit'][$id] ?? true;
                $row['can_edit'] = $rights['can_edit'][$id] ?? $row['stored_can_edit'];
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Get members that can be chosen as parent, or as child
     *
     * @param Adherent $member  Member
     * @param bool     $parents Whether parents are chosen, children otherwise
     *
     * @return array<string, mixed>
     */
    private function getFamilyDropdownParams(Adherent $member, bool $parents): array
    {
        $m = $this->factory->make(Members::class);
        $members = $parents
            ? $m->getDropdownMembers(parents: true, child: $member->id)
            : $m->getDropdownMembers(children: true, parent: $member->id);

        //the list is always there: both dropdowns are built even when there is nobody to propose
        return [
            'filters'   => $m->getFilters(),
            'count'     => $m->getCount(),
            'list'      => $members
        ];
    }

    /**
     * Get member roles parameters
     *
     * @param Adherent              $member    Member
     * @param ?array<string, mixed> $submitted Submitted values displayed again
     *
     * @return array<string, mixed>
     */
    private function getRolesParams(Adherent $member, ?array $submitted): array
    {
        $route_params = [];
        $route_params['member_roles'] = $this->roles->getRolesOf($member);
        $route_params['assignable_roles'] = array_filter(
            $this->roles->getList(),
            fn(Role $role): bool => !$role->isSystem()
        );
        $route_params['groups_names'] = Groups::getSimpleList($this->zdb);
        if (isset($submitted['roles_sent'])) {
            $route_params['member_roles'] = $this->replayGivenRoles(
                member_roles: $route_params['member_roles'],
                assignable: $route_params['assignable_roles'],
                group_names: $route_params['groups_names'],
                posted: $submitted['roles_adh'] ?? []
            );
        }
        return $route_params;
    }

    /**
     * Edit action
     *
     * @param int $id Member id
     */
    #[Route(
        name: 'doEditMember',
        pattern: '/member/store/{id:\d+}',
        methods: ['POST'],
        requiresAuth: false
    )]
    public function doEdit(Request $request, Response $response, int $id): Response
    {
        return $this->store($request, $response);
    }

    /**
     * Massive change page
     */
    #[Route(
        name: 'masschangeMembers',
        pattern: '/members/mass-change',
        methods: ['GET']
    )]
    public function massChange(Request $request, Response $response): Response
    {
        $filters = $this->session->{$this->getFilterName(static::getDefaultFilterName(), ['suffix' => 'masschange'])} ?? new MembersList($this->preferences);

        $data = [
            'id'            => $filters->selected,
            'redirect_uri'  => $this->routeparser->urlFor('members')
        ];

        $fc = $this->fields_config;
        $form_elements = $fc->getMassiveFormElements($this->members_fields, $this->login);

        //dynamic fields
        $member = $this->factory->make(Adherent::class);
        $member->disableAllDeps()->enableDep('dynamics');

        //Titles
        $titles = new Titles($this->zdb);

        //Groups
        $groups = $this->factory->make(Groups::class);
        $groups_list = $groups->getList();

        // display page
        $this->view->render(
            $response,
            'modals/mass_change_members.html.twig',
            [
                'mode'          => ($this->isAjax($request)) ? 'ajax' : '',
                'page_title'    => sprintf(
                    _T('Mass change %1$s members'),
                    (string)count($data['id'])
                ),
                'form_url'      => $this->routeparser->urlFor('masschangeMembersReview'),
                'cancel_uri'    => $this->routeparser->urlFor('members'),
                'data'          => $data,
                'member'        => $member,
                'fieldsets'     => $form_elements['fieldsets'],
                'titles_list'   => $titles->getList(),
                'statuts'       => $this->status->getList(),
                'require_mass'  => true,
                'groups'        => $groups_list
            ]
        );
        return $response;
    }

    /**
     * Massive changes validation page
     */
    #[Route(
        name: 'masschangeMembersReview',
        pattern: '/members/mass-change/validate',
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
            $changes = array_merge(
                $this->getMassFieldsChanges($post),
                $this->getMassGroupsChanges($post),
                $this->getDynamicFieldsMassChanges($this->getMembersDynamicFields(), $post)
            );
        }

        $filters = $this->session->{$this->getFilterName(static::getDefaultFilterName(), ['suffix' => 'masschange'])} ?? new MembersList($this->preferences);
        $data = [
            'id'            => $filters->selected,
            'redirect_uri'  => $this->routeparser->urlFor('members')
        ];

        //Titles
        $titles = new Titles($this->zdb);

        // display page
        $this->view->render(
            $response,
            'modals/mass_change_members.html.twig',
            [
                'mode'          => ($this->isAjax($request)) ? 'ajax' : '',
                'page_title'    => sprintf(
                    _T('Review mass change %1$s members'),
                    (string)count($data['id'])
                ),
                'form_url'      => $this->routeparser->urlFor('massstoremembers'),
                'cancel_uri'    => $this->routeparser->urlFor('members'),
                'data'          => $data,
                'titles_list'   => $titles->getList(),
                'statuts'       => $this->status->getList(),
                'changes'       => $changes
            ]
        );
        return $response;
    }

    /**
     * Get core fields mass changes
     *
     * @param array<string, mixed> $post Posted data
     *
     * @return array<string, array<string, mixed>>
     */
    private function getMassFieldsChanges(array $post): array
    {
        $changes = [];
        //we want only visibles fields
        $fc = $this->fields_config;
        $form_elements = $fc->getMassiveFormElements($this->members_fields, $this->login);

        foreach ($form_elements['fieldsets'] as $form_element) {
            foreach ($form_element->elements as $field) {
                if (
                    isset($post['mass_' . $field->field_id])
                    && (isset($post[$field->field_id]) || $field->type === FieldsConfig::TYPE_BOOL)
                ) {
                    $changes[$field->field_id] = [
                        'label' => $field->label,
                        'value' => $post[$field->field_id] ?? 0
                    ];
                }
            }
        }

        return $changes;
    }

    /**
     * Get groups mass changes
     *
     * @param array<string, mixed> $post Posted data
     *
     * @return array<string, array<string, mixed>>
     */
    private function getMassGroupsChanges(array $post): array
    {
        $changes = [];
        //handle groups to add
        if (isset($post['mass_group_to_add']) && (int)($post['group_to_add'] ?? 0) > 0) {
            $group = $this->factory->make(Group::class, ['args' => (int)$post['group_to_add']]);
            $changes['group_to_add'] = [
                'label' => _T('Add to group'),
                'value' => (int)$post['group_to_add'],
                'display_value' => $group->getFullName()
            ];
        }

        //handle groups to remove
        if (isset($post['mass_group_to_remove']) && (int)($post['group_to_remove'] ?? 0) > 0) {
            $group = $this->factory->make(Group::class, ['args' => (int)$post['group_to_remove']]);
            $changes['group_to_remove'] = [
                'label' => _T('Remove from group'),
                'value' => (int)$post['group_to_remove'],
                'display_value' => $group->getFullName()
            ];
        }

        return $changes;
    }

    /**
     * Do massive changes
     */
    #[Route(
        name: 'massstoremembers',
        pattern: '/members/mass-change',
        methods: ['POST']
    )]
    public function doMassChange(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        $redirect_url = $post['redirect_uri'] ?? $this->redirectUri([]);
        $error_detected = [];
        $mass = 0;

        unset($post['redirect_uri']);
        if (!isset($post['confirm'])) {
            $error_detected[] = _T("Mass changes has not been confirmed!");
        } else {
            unset($post['confirm']);
            $ids = $post['id'] ?? [];
            unset($post['id']);

            [$post, $disabled] = $this->getMassChangedValues($post);

            if (!count($post)) {
                $error_detected[] = _T("Nothing to do!");
            } else {
                [$mass, $errors] = $this->massChangeMembers($ids, $post, $disabled);
                array_push($error_detected, ...$errors);
            }
        }

        $error_detected = $this->flashMassChangeResult(
            $mass,
            $error_detected,
            sprintf(
                //TRANS: first parameter is the number of edited members
                _Tn(
                    '%1$s member has been changed successfully!',
                    '%1$s members has been changed successfully!',
                    $mass
                ),
                $mass
            )
        );

        return $this->getMassChangeResponse(
            request: $request,
            response: $response,
            redirect_url: $redirect_url,
            errors: $error_detected
        );
    }

    /**
     * Posted values current login can mass change, and fields to leave untouched
     *
     * @param array<string,mixed> $post Posted values
     *
     * @return array{0: array<string,mixed>, 1: array<string,mixed>} Values to change, disabled fields
     */
    private function getMassChangedValues(array $post): array
    {
        $fc = $this->fields_config;
        $form_elements = $fc->getMassiveFormElements($this->members_fields, $this->login);
        $disabled = $this->members_fields;
        $dynamic_keys = null;
        foreach (array_keys($post) as $key) {
            $found = $this->isMassFormElement($form_elements, $key);

            if (!$found && ($key == 'group_to_add' || $key == 'group_to_remove')) {
                //try to check group to add or remove
                $post[$key] = (int)$post[$key];
                if ($post[$key] === 0) {
                    //no group has been selected, nothing to do
                    unset($post[$key]);
                    continue;
                }
                $found = $this->login->isGroupManager($post[$key]);
            }

            if (!$found) {
                //try on dynamic fields
                $dynamic_keys ??= $this->getDynamicFieldsMassKeys($this->getMembersDynamicFields());
                $found = isset($dynamic_keys[$key]);
            }

            if (!$found) {
                Analog::log(
                    'Permission issue mass editing field ' . $key,
                    Analog::WARNING
                );
                unset($post[$key]);
            } else {
                unset($disabled[$key]);
            }
        }

        //dynamic fields that have not been posted must be left untouched
        $dynamic_keys ??= $this->getDynamicFieldsMassKeys($this->getMembersDynamicFields());
        foreach (array_keys(array_diff_key($dynamic_keys, $post)) as $field_id) {
            //value is the key as well: Adherent::check() looks for values, dynamics for keys
            $disabled[$field_id] = $field_id;
        }

        return [$post, $disabled];
    }

    /**
     * Whether a field is one of the mass change form elements
     *
     * @param array<string,mixed> $form_elements Mass change form elements
     * @param string              $key           Field name
     */
    private function isMassFormElement(array $form_elements, string $key): bool
    {
        foreach ($form_elements['fieldsets'] as $fieldset) {
            if (isset($fieldset->elements[$key])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Members dynamic fields
     *
     * @return array<int,\Galette\DynamicFields\DynamicField>
     */
    private function getMembersDynamicFields(): array
    {
        $member = $this->factory->make(Adherent::class);
        $member
            ->enableAllDeps();
        return $member->getDynamicFields()->getFields();
    }

    /**
     * Change members
     *
     * @param array<int|string>   $ids      Members identifiers
     * @param array<string,mixed> $post     Values to change
     * @param array<string,mixed> $disabled Fields to leave untouched
     *
     * @return array{0: int, 1: array<string>} Number of changed members, errors
     */
    private function massChangeMembers(array $ids, array $post, array $disabled): array
    {
        $mass = 0;
        $errors = [];
        $is_manager = $this->login->isGroupManager();
        foreach ($ids as $id) {
            $member = $this->factory->make(Adherent::class);
            $member
                ->disableAllDeps()
                ->disableEvents();
            if ($is_manager) {
                $member->enableDep('groups');
            }
            $member->load((int)$id);
            if (!$member->canEdit($this->login)) {
                continue;
            }

            $valid = $member->check($post, [], $disabled);
            if ($valid !== true) {
                $errors = array_merge($errors, $valid);
                continue;
            }

            $done = $member->store();
            if (!$done) {
                $errors[] = _T("An error occurred while saving the member.");
                continue;
            }

            $this->webhook_listener->enqueue(WebhookEvent::MemberUpdated, $member);
            if (!$this->massChangeGroups($member, $post)) {
                $errors[] = _T("An error occurred adding member to its groups.");
            }
            ++$mass;
        }
        return [$mass, $errors];
    }

    /**
     * Add member to, or remove it from, the posted group
     *
     * @param Adherent            $member Member
     * @param array<string,mixed> $post   Values to change
     */
    private function massChangeGroups(Adherent $member, array $post): bool
    {
        if (
            !(isset($post['group_to_add'])
            && $this->login->isGroupManager((int)$post['group_to_add'])
            || isset($post['group_to_remove'])
            && $this->login->isGroupManager((int)$post['group_to_remove']))
        ) {
            return true;
        }

        $current_groups = $member->getGroups();
        $groups_adh = [];
        foreach ($current_groups as $group) {
            if (
                (
                    !isset($post['group_to_remove'])
                    || $group->getId() !== (int)$post['group_to_remove']
                )
                && (
                    !isset($post['group_to_add'])
                    || $group->getId() !== (int)$post['group_to_add']
                )
            ) {
                $groups_adh[] = $group->getId() . '|' . $group->getName();
            }
        }

        if (isset($post['group_to_add'])) {
            $new_group = $this->factory->make(Group::class, ['args' => (int)$post['group_to_add']]);
            $groups_adh[] = $new_group->getId() . '|' . $new_group->getName();
        }

        return $this->factory->make(Groups::class)->addMemberToGroups(
            $member,
            $groups_adh
        );
    }

    /**
     * Store
     */
    public function store(Request $request, Response $response): Response
    {
        if (!($this->login->isLogged() || $this->preferences->pref_bool_selfsubscribe && $this->isSelfMembership())) {
            $this->flash->addMessage('error_detected', _T("Login required"));
            return $response
                ->withStatus(302)
                ->withHeader('Location', $this->routeparser->urlFor('slash'));
        }
        if ($this->login->isLogged()) {
            //public routes, shared with self subscription: the authentication middleware did not trust them
            GaletteMail::trustRequest();
        }

        $post = $this->getPostedData($request);
        $member = $this->factory->make(Adherent::class);
        $member
            ->enableAllDeps();

        $success_detected = [];
        $error_detected = $this->checkSelfSubscription($member, $post);

        //if adding a child, force parent here
        if ($this->isAddChild()) {
            $member->setParents([(int)$this->login->id]);
        }

        $this->loadStoredMember($request, $member, $post);
        //name as stored, to warn about homonyms only when it changes
        $stored_name_key = $member->id ? $member->getNameKey() : '';

        [$post, $required, $disabled, $photo_editable] = $this->getStoredFields($member, $post);

        $this->flagSendmail($member, $post);

        // Validation
        $redirect_url = $this->routeparser->urlFor('member', ['id' => (string)$member->id]);

        //picture can only be changed if its field is in the form
        $files = $request->getUploadedFiles();
        if (!$photo_editable) {
            unset($files['photo'], $post['del_photo']);
        }

        // regular fields
        $valid = $member->check(
            values: $post,
            required: $required,
            disabled: $disabled,
            files: $files
        );
        $error_detected = $this->getCheckErrors($error_detected, $valid);

        $homonyms = count($error_detected) === 0
            ? $this->getHomonymsToConfirm($member, $post, $stored_name_key)
            : null;
        if ($homonyms !== null) {
            return $this->redirectToHomonyms(response: $response, member: $member, post: $post, files: $files, homonyms: $homonyms);
        }

        $email_to_confirm = null;
        if (count($error_detected) == 0) {
            //all goes well, we can proceed
            $email_to_confirm = $this->holdEmailToConfirm($member);
            [$success_detected, $error_detected] = $this->storeMember($member, $post);
        }

        if (count($error_detected) === 0) {
            $error_detected = $this->storeMemberFiles($member, $post, $files);
        }

        $error_detected = $this->replaceMembersUrls($error_detected);

        if (count($error_detected) === 0) {
            $redirect_url = $this->getStoredRedirectUrl($member, $post, $redirect_url);
            [$redirect_url, $error_detected] = $this->sendEmailToConfirm($member, $email_to_confirm, $redirect_url);
        } else {
            $redirect_url = $this->keepFailedStore($member, $post, $files);
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            successes: $success_detected,
            //the member may be stored even if something failed afterwards
            warnings: $success_detected !== [] ? $this->getStoredWarnings($member) : [],
            errors: $error_detected
        );
    }

    /**
     * Send email to member; on self subscription, only when emailing is enabled
     *
     * @param Adherent            $member Member
     * @param array<string,mixed> $post   Posted values
     */
    private function flagSendmail(Adherent $member, array $post): void
    {
        if (
            $this->isSelfMembership() && $this->preferences->pref_mail_method > GaletteMail::METHOD_DISABLED
            || isset($post['mail_confirm']) && $post['mail_confirm'] == '1'
        ) {
            $member->setSendmail(); //flag to send creation email
        }
    }

    /**
     * Get the errors to display once posted values have been checked
     *
     * Without a valid captcha, values are only kept to fill the form again.
     *
     * @param array<string>      $errors Errors on self subscription
     * @param true|array<string> $valid  Result of the check of posted values
     *
     * @return array<string> Errors
     */
    private function getCheckErrors(array $errors, true|array $valid): array
    {
        return $errors !== [] || $valid === true ? $errors : $valid;
    }

    /**
     * Mark self subscription, and check its captcha
     *
     * @param Adherent            $member Member
     * @param array<string,mixed> $post   Posted values
     *
     * @return array<string> Errors
     */
    private function checkSelfSubscription(Adherent $member, array $post): array
    {
        $errors = [];
        if ($this->isSelfMembership() && !isset($post[Adherent::PK])) {
            //mark as self membership
            $member->setSelfMembership();
            if ($this->confirmed_email !== null) {
                $member->setVerifiedEmail($this->confirmed_email);
                //captcha has been checked before the code was sent
                return $errors;
            }

            //check captcha; an answer is only valid once, the form asks another question
            /** @var ?Gaptcha $gaptcha */
            $gaptcha = $this->session->gaptcha;
            $this->session->gaptcha = null;
            if ($gaptcha === null || !isset($post['gaptcha']) || !$gaptcha->check((int)$post['gaptcha'])) {
                $errors[] = _T('Invalid captcha');
            }
        }
        return $errors;
    }

    /**
     * Nothing stored: display the form again, with the homonyms to check
     *
     * @param Response                                                                                                 $response PSR Response
     * @param Adherent                                                                                                 $member   Member
     * @param array<string,mixed>                                                                                      $post     Posted values
     * @param array<string,\Psr\Http\Message\UploadedFileInterface>                                                    $files    Uploaded files
     * @param array{members: list<array{id: int, name: string, birthdate: string, same_birthdate: bool}>, hidden: int} $homonyms Homonyms to check
     */
    private function redirectToHomonyms(Response $response, Adherent $member, array $post, array $files, array $homonyms): Response
    {
        unset($post['mdp_adh'], $post['mdp_adh2']);
        $form = 'member_' . ($member->id ?? 'new');
        $this->keepFormValues($form, $post, $files);
        $this->keepFormValues('homonyms_' . $form, $homonyms);
        return $this->redirect(
            response: $response,
            redirect_url: $member->id
                ? $this->routeparser->urlFor('editMember', ['id' => (string)$member->id])
                : $this->routeparser->urlFor('addMember')
        );
    }

    /**
     * Load the edited member, or check a new member can be created
     *
     * @param Request             $request PSR Request
     * @param Adherent            $member  Member
     * @param array<string,mixed> $post    Posted values
     *
     * @throws HttpForbiddenException
     */
    private function loadStoredMember(Request $request, Adherent $member, array $post): void
    {
        // new or edit
        if (isset($post['id_adh'])) {
            $member->load((int)$post['id_adh']);
            if (!$member->canEdit($this->login)) {
                //redirection should have been done before. Just deny access.
                throw new HttpForbiddenException(
                    $request,
                    str_replace(
                        '%id',
                        (string)$member->id,
                        'No right to store member #%id'
                    )
                );
            }
        } elseif (!$this->isSelfMembership() && !$this->canCreate($member)) {
            //redirection should have been done before. Just deny access.
            throw new HttpForbiddenException($request, 'No right to store new member!');
        }
    }

    /**
     * Flag fields that are not required when storing a member
     *
     * @param Adherent            $member Member
     * @param array<string,mixed> $post   Posted values
     */
    private function flagNotRequiredFields(Adherent $member, array $post): void
    {
        $fc = $this->fields_config;

        // password required if we create a new member but not from self subscription
        if ($member->id != '' || $this->isSelfMembership()) {
            $fc->setNotRequired('mdp_adh');
        }

        //posted parents are only read from those who manage the member, see Adherent::check()
        $has_parents = isset($post['parents_sent']) && $this->accessControl->can('member:manage', $member)
            ? !empty($post['parents'])
            : $member->hasParent();
        if ($has_parents) {
            $parent_fields = $member->getParentFields();
            foreach ($parent_fields as $field) {
                if ($fc->isRequired($field)) {
                    $fc->setNotRequired($field);
                }
            }
        }

        // flagging required fields invisible to members
        if ($this->accessControl->can('member:manage')) {
            $fc->setNotRequired('activite_adh');
            $fc->setNotRequired('id_statut');
        }
    }

    /**
     * Required and disabled fields of the stored member form
     *
     * @param Adherent            $member Member
     * @param array<string,mixed> $post   Posted values
     *
     * @return array{0: array<string,mixed>, 1: array<string,bool>, 2: array<int,string>, 3: bool}
     *     Posted values with unchecked booleans, required fields, disabled fields, whether picture is editable
     */
    private function getStoredFields(Adherent $member, array $post): array
    {
        // flagging required fields
        $this->flagNotRequiredFields($member, $post);

        $form_elements = $this->fields_config->getFormElements(
            $this->login,
            $member->id == '',
            $this->isSelfMembership()
        );
        $fieldsets     = $form_elements['fieldsets'];
        $required      = [];
        $disabled      = [];
        $photo_editable = false;

        foreach ($fieldsets as $category) {
            if (isset($category->elements['photo']) && !$category->elements['photo']->disabled) {
                $photo_editable = true;
            }
            foreach ($category->elements as $field) {
                if ($field->required) {
                    $required[$field->field_id] = true;
                }
                if ($field->disabled) {
                    $disabled[] = $field->field_id;
                } elseif (
                    !isset($post[$field->field_id])
                    && in_array($field->field_id, ['bool_admin_adh', 'bool_exempt_adh', 'bool_display_info'], strict: true)
                ) {
                    //unchecked booleans are not sent from form
                    $post[$field->field_id] = false;
                }
            }
        }

        return [$post, $required, $disabled, $photo_editable];
    }

    /**
     * Store member, its groups and roles
     *
     * @param Adherent            $member Member
     * @param array<string,mixed> $post   Posted values
     *
     * @return array{0: array<string>, 1: array<string>} Successes, errors
     */
    private function storeMember(Adherent $member, array $post): array
    {
        $new = false;
        if ($member->id == '') {
            $new = true;
        }

        $store = $member->store();
        if ($store !== true) {
            //something went wrong :'(
            return [[], [_T("An error occurred while saving the member.")]];
        }

        //member has been stored :)
        if ($this->isSelfMembership()) {
            $this->factory->make(SubscriptionEmail::class)->reset();
        }
        if (!$new && !empty($post['mdp_adh'])) {
            $this->login->passwordChanged($member->id);
        }
        $successes = $this->getStoredMessages($member, $new);
        $errors = [];

        if ($this->login->isGroupManager()) {
            //add/remove user from groups
            $groups_adh = $post['groups_adh'] ?? [];
            $add_groups = $this->factory->make(Groups::class)->addMemberToGroups(
                $member,
                $groups_adh
            );

            if ($add_groups === false) {
                $errors[] = _T("An error occurred adding member to its groups.");
            }
        }
        if ($member->id && isset($post['roles_sent']) && $this->accessControl->can('role:manage')) {
            $this->storeGivenRoles($member, $post);
        }
        if ($this->accessControl->can('member:manage')) {
            //add/remove manager from groups member:manage is granted on, as from groups pages;
            //others are kept as they are
            $add_groups = $this->factory->make(Groups::class)->addMemberToGroups(
                adh: $member,
                groups: $post['groups_managed_adh'] ?? [],
                manager: true,
                scope: $this->accessControl->getGroupScope('member:manage')
            );
            $member->loadGroups();

            if ($add_groups === false) {
                $errors[] = _T("An error occurred adding member to its groups as manager.");
            }
        }

        return [$successes, $errors];
    }

    /**
     * Success messages once member has been stored
     *
     * @param Adherent $member Member
     * @param bool     $new    Whether member has been added
     *
     * @return array<string>
     */
    private function getStoredMessages(Adherent $member, bool $new): array
    {
        if (!$new) {
            return [_T("Member account has been modified.")];
        }

        if (!$this->isSelfMembership()) {
            $successes = [_T("New member has been successfully added.")];
            if (
                $this->isAddChild()
                && ParentInvitations::areOpen($this->preferences)
                && $this->accessControl->can('member:invite-parent')
            ) {
                $successes[] = _T('You can invite another parent of this child from "My family".');
            }
            return $successes;
        }

        $successes = [_T("Your account has been created!")];
        if (
            $this->preferences->pref_mail_method > GaletteMail::METHOD_DISABLED
            && $member->getEmail() != ''
        ) {
            $successes[] = _T("An email has been sent to you, check your inbox.");
        }
        return $successes;
    }

    /**
     * Warnings once member has been stored
     *
     * @param Adherent $member Member
     *
     * @return list<string>
     */
    private function getStoredWarnings(Adherent $member): array
    {
        $is_own = (int)$member->id === (int)$this->login->id;
        return $is_own && $member->isPasswordChanged() ? $this->getPasswordChangeWarnings((int)$member->id) : [];
    }

    /**
     * Store roles given to member
     *
     * @param Adherent            $member Member
     * @param array<string,mixed> $post   Posted values
     */
    private function storeGivenRoles(Adherent $member, array $post): void
    {
        //given roles
        $wanted = array_values($this->parsePostedRoles($post['roles_adh'] ?? []));
        $changes = $this->roles->setGiven((int)$member->id, $wanted);
        if ($changes['added'] + $changes['removed'] > 0) {
            $this->history->add(
                sprintf(
                    //TRANS: %1$d is the number of roles given, %2$d the number taken back, %3$d the member identifier
                    _T('%1$d role(s) given, %2$d taken back for member #%3$d'),
                    $changes['added'],
                    $changes['removed'],
                    $member->id
                )
            );
        }
    }

    /**
     * Store member files, and delete its picture if requested
     *
     * @param Adherent                                              $member Member
     * @param array<string,mixed>                                   $post   Posted values
     * @param array<string,\Psr\Http\Message\UploadedFileInterface> $files  Uploaded files
     *
     * @return array<string> Errors
     */
    private function storeMemberFiles(Adherent $member, array $post, array $files): array
    {
        $errors = [];
        $cropping = null;
        if ($this->preferences->pref_force_picture_ratio == 1) {
            $cropping = [];
            $cropping['ratio'] = $this->preferences->pref_member_picture_ratio ?? 'square_ratio';
            $cropping['focus'] = $post['crop_focus'] ?? 'center';
        }
        $files_res = $member->handleFiles($files, $cropping);
        if (is_array($files_res)) {
            $errors = array_merge($errors, $files_res);
        }

        //a new picture replaces the deleted one
        $new_photo = isset($files['photo']) && $files['photo']->getError() === UPLOAD_ERR_OK;
        if (isset($post['del_photo']) && !$new_photo && !$member->getPicture()->delete()) {
            $errors[] = _T("Delete failed");
            $str_adh = $member->id . ' (' . $member->sname . ' ' . ')';
            Analog::log(
                'Unable to delete picture for member ' . $str_adh,
                Analog::ERROR
            );
        }
        return $errors;
    }

    /**
     * Replace members URLs placeholders in errors
     *
     * @param array<string> $errors Errors
     *
     * @return array<string>
     */
    private function replaceMembersUrls(array $errors): array
    {
        foreach ($errors as &$error) {
            if (preg_match('/%member_url_(\d+)/', $error, $matches)) {
                $url = $this->routeparser->urlFor('member', ['id' => $matches[1]]);
                $error = str_replace(
                    '%member_url_' . $matches[1],
                    $url,
                    $error
                );
            }
        }
        return $errors;
    }

    /**
     * Where to go once member has been stored
     *
     * @param Adherent            $member       Member
     * @param array<string,mixed> $post         Posted values
     * @param string              $redirect_url Default URL
     */
    private function getStoredRedirectUrl(Adherent $member, array $post, string $redirect_url): string
    {
        if ($this->isSelfMembership()) {
            return $this->routeparser->urlFor('login');
        }

        if (
            isset($post['redirect_on_create'])
            && $post['redirect_on_create'] > Adherent::AFTER_ADD_DEFAULT
        ) {
            //posted value is a string: compare loosely
            $redirect = $post['redirect_on_create'];
            return match (true) {
                $redirect == Adherent::AFTER_ADD_TRANS => $this->routeparser->urlFor('addTransaction'),
                //members allowed to create children only cannot reach the members form
                $redirect == Adherent::AFTER_ADD_NEW => $this->routeparser->urlFor($this->isAddChild() ? 'addMemberChild' : 'addMember'),
                $redirect == Adherent::AFTER_ADD_SHOW => $this->routeparser->urlFor('member', ['id' => (string)$member->id]),
                $redirect == Adherent::AFTER_ADD_LIST => $this->routeparser->urlFor('members'),
                $redirect == Adherent::AFTER_ADD_HOME => $this->routeparser->urlFor('slash'),
                default => $redirect_url,
            };
        }

        if (!isset($post['id_adh']) && !$member->isDueFree()) {
            return $this->routeparser->urlFor(
                'addContribution',
                ['type' => 'fee']
            ) . '?id_adh=' . $member->id;
        }

        return $this->routeparser->urlFor('member', ['id' => (string)$member->id]);
    }

    /**
     * Keep submitted values, passwords aside, to display the form again
     *
     * @param Adherent                                              $member Member
     * @param array<string,mixed>                                   $post   Posted values
     * @param array<string,\Psr\Http\Message\UploadedFileInterface> $files  Uploaded files
     *
     * @return string URL of the form
     */
    private function keepFailedStore(Adherent $member, array $post, array $files): string
    {
        unset($post['mdp_adh'], $post['mdp_adh2']);
        $this->keepFormValues(
            $this->isSelfMembership() ? 'member_subscribe' : 'member_' . ($member->id ?? 'new'),
            $post,
            $files
        );
        return $this->getStoreFailedRedirectUrl($member, $post);
    }

    /**
     * Where to go when member has not been stored
     *
     * @param Adherent            $member Member
     * @param array<string,mixed> $post   Posted values
     */
    private function getStoreFailedRedirectUrl(Adherent $member, array $post): string
    {
        if ($this->isSelfMembership()) {
            return $this->routeparser->urlFor('subscribe');
        }

        if ($member->id) {
            return $this->routeparser->urlFor(
                'editMember',
                ['id'    => (string)$member->id]
            );
        }

        return $this->routeparser->urlFor((isset($post['addchild']) ? 'addMemberChild' : 'addMember'));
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
        return $this->routeparser->urlFor('members');
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor(
            'doRemoveMember',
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
        if (isset($args['id_adh']) || isset($args['id'])) {
            //one member removal
            $id_adh = $args['id_adh'] ?? $args['id'];
            $adh = $this->factory->make(Adherent::class, ['args' => (int)$id_adh]);
            return sprintf(
                _T('Remove member %1$s'),
                //do not disclose name of a member that cannot be removed
                $this->accessControl->can('member:delete', $adh) ? $adh->sfullname : '#' . (int)$id_adh
            );
        } else {
            //batch members removal
            $filters = $this->session->{$this->getFilterName(static::getDefaultFilterName(), ['suffix' => 'delete'])};
            $this->session->{$this->getFilterName(static::getDefaultFilterName(), ['suffix' => 'delete'])} = $filters;
            return sprintf(
                _T('You are about to remove %1$s members.'),
                (string)count($filters->selected)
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
        if (isset($this->session->{$this->getFilterName(static::getDefaultFilterName(), ['suffix' => 'delete'])})) {
            $filters = $this->session->{$this->getFilterName(static::getDefaultFilterName(), ['suffix' => 'delete'])};
        } else {
            $filters = new MembersList($this->preferences);
        }
        $members = $this->factory->make(Members::class, ['filters' => $filters]);

        //members that are checked must be the ones that are removed
        $ids = array_map(intval(...), (array)$post['id']);
        foreach ($ids as $id) {
            $member = $this->factory->make(Adherent::class, ['args' => $id, 'deps' => false]);
            if (!$this->accessControl->can('member:delete', $member)) {
                Analog::log(
                    'Trying to remove member #' . $id . ' without appropriate ACLs',
                    Analog::WARNING
                );
                $this->flash->addMessage(
                    'error_detected',
                    _T("You do not have permission for requested URL.")
                );
                return false;
            }
            if ($member->outranks($this->login)) {
                $this->flash->addMessage(
                    'error_detected',
                    sprintf(
                        //TRANS: parameter is the member name
                        _T('You are not allowed to remove %1$s.'),
                        $member->sfullname
                    )
                );
                return false;
            }
        }

        $removed = $members->removeMembers($ids);
        foreach ($members->getErrors() as $error) {
            $this->flash->addMessage('error_detected', $error);
        }

        return $removed;
    }

    // CRUD - Delete

    /**
     * Set self memebrship flag
     */
    private function setSelfMembership(): MembersController
    {
        $this->is_self_membership = true;
        return $this;
    }

    /**
     * Is self membership?
     */
    private function isSelfMembership(): bool
    {
        return $this->is_self_membership;
    }

    /**
     * Set add child flag
     */
    private function setAddChild(): MembersController
    {
        $this->add_child = true;
        return $this;
    }

    /**
     * Is adding child?
     */
    private function isAddChild(): bool
    {
        return $this->add_child;
    }

    /**
     * Can current user create a member, or a child member?
     *
     * @param Adherent $member New member
     */
    private function canCreate(Adherent $member): bool
    {
        return $this->isAddChild()
            ? $this->accessControl->can('member:create-child')
            : $member->canCreate($this->login);
    }

    /**
     * Check values kept from a failed submission again, to display them in the form
     *
     * @param Adherent $member Member
     * @param string   $form   Form name, as given to keepFormValues()
     *
     * @return ?array<string, mixed> Submitted values, for the form controls the member does not carry
     */
    private function replayFormValues(Adherent $member, string $form): ?array
    {
        $kept = $this->pullFormValues($form);
        if ($kept === null) {
            return null;
        }

        $member->check(values: $kept, required: [], disabled: [], quiet: true);
        return $kept;
    }

    /**
     * Members with the same name, to be confirmed as other persons before storing
     *
     * Self registrations and children are stored without asking.
     *
     * @param Adherent            $member          Member to store, with submitted values
     * @param array<string,mixed> $post            Submitted values
     * @param string              $stored_name_key Name key of the member as stored, empty for a new one
     *
     * @return ?array{members: list<array{id: int, name: string, birthdate: string, same_birthdate: bool}>, hidden: int}
     *         Null when there is nothing to confirm
     */
    private function getHomonymsToConfirm(Adherent $member, array $post, string $stored_name_key): ?array
    {
        if (
            !$this->preferences->pref_bool_dedup_check
            || $this->isSelfMembership()
            || $this->isAddChild()
            || isset($post['confirm_homonym'])
            || $member->getNameKey() === $stored_name_key
        ) {
            return null;
        }

        $homonyms = $member->findHomonyms();
        if ($homonyms['members'] === [] && $homonyms['hidden'] === 0) {
            return null;
        }
        return $homonyms;
    }

    /**
     * Read roles posted by the member form, each one as "role|group"
     *
     * @param mixed $values Posted values
     *
     * @return array<string, array{0: int, 1: ?int}> Role and group identifiers, by posted value
     */
    private function parsePostedRoles(mixed $values): array
    {
        $roles = [];
        foreach (is_array($values) ? $values : [] as $value) {
            if (!is_scalar($value)) {
                continue;
            }
            [$role, $group] = array_pad(explode('|', (string)$value, 2), 2, '');
            $group = (int)$group > 0 ? (int)$group : null;
            $roles[(int)$role . '|' . ($group ?? '')] = [(int)$role, $group];
        }
        return $roles;
    }

    /**
     * Given roles of a submission displayed again: stored ones that were taken back are
     * marked as removed, posted ones that are not stored yet as added.
     *
     * Nothing is granted here: storing checks the permission again.
     *
     * @param array<array<string, mixed>> $member_roles Roles of the member, see Roles::getRolesOf()
     * @param array<Role>                 $assignable   Roles that can be given
     * @param array<int, string>          $group_names  Group names, by id
     * @param mixed                       $posted       Posted roles
     *
     * @return array<array<string, mixed>>
     */
    private function replayGivenRoles(array $member_roles, array $assignable, array $group_names, mixed $posted): array
    {
        $wanted = $this->parsePostedRoles($posted);

        $roles = [];
        foreach ($member_roles as $member_role) {
            $key = $member_role['given'] === true && $member_role['role'] instanceof Role
                ? $member_role['role']->getId() . '|' . ($member_role['id_group'] ?? '')
                : null;
            if ($key !== null && !isset($wanted[$key])) {
                $member_role['state'] = 'removed';
            }
            unset($wanted[$key ?? '']);
            $roles[] = $member_role;
        }

        $assignable_by_id = array_combine(
            array_map(fn(Role $role): int => $role->getId(), $assignable),
            $assignable
        );
        foreach ($wanted as [$role_id, $group_id]) {
            $role = $assignable_by_id[$role_id] ?? null;
            if ($role === null || ($group_id !== null && !isset($group_names[$group_id]))) {
                continue;
            }
            $roles[] = [
                'role' => $role,
                'group' => $group_id === null ? null : $group_names[$group_id],
                'id_group' => $group_id,
                'given' => true,
                'assignment' => null,
                'state' => 'added'
            ];
        }

        return $roles;
    }

    /**
     * Handle navigation links
     *
     * @param int $id_adh Current member ID
     *
     * @return array<string,int>
     */
    private function handleNavigationLinks(int $id_adh): array
    {
        $navigate = [];

        $stored = $this->session->{$this->getFilterName(static::getDefaultFilterName())} ?? null;
        $filters = $stored instanceof MembersList ? clone $stored : new MembersList($this->preferences);
        //we must navigate between all members
        $filters->show = 0;

        if ($this->accessControl->getGroupScope('member:read') === []) {
            return $navigate;
        }

        $m = $this->factory->make(Members::class, ['filters' => $filters]);

        $fields = [Adherent::PK, 'nom_adh', 'prenom_adh'];
        $ids = $m->getVisibleMembersList(as_members: false, fields: $fields);

        $ids = $ids->toArray();
        foreach ($ids as $k => $m) {
            if ($m['id_adh'] == $id_adh) {
                $navigate = [
                    'cur'  => $m['id_adh'],
                    'count' => $filters->counter,
                    'pos' => $k + 1
                ];
                if ($k > 0) {
                    $navigate['prev'] = $ids[$k - 1]['id_adh'];
                }
                if ($k < count($ids) - 1) {
                    $navigate['next'] = $ids[$k + 1]['id_adh'];
                }
                break;
            }
        }

        return $navigate;
    }

    /**
     * Get default filter name
     */
    public static function getDefaultFilterName(): string
    {
        return 'members';
    }

    /**
     * Redirection when member does not exist
     *
     * @param Response $response PSR Response
     * @param int      $id       Requested member id
     */
    private function redirectNoMember(Response $response, int $id): Response
    {
        return $this->redirectWithErrors(
            response: $response,
            errors: [sprintf(
                //TRANS: parameter is the member identifier
                _T('No member #%1$s.'),
                $id
            )],
            redirect_url: $this->routeparser->urlFor('slash')
        );
    }

    /**
     * Parameters of pages opening a member position in a modal
     *
     * @return array<string, mixed>
     */
    private function getMapsParams(): array
    {
        return [
            'require_maps'  => true,
            'maps_locate'   => true,
            'tiles'         => TileProviders::resolve($this->preferences)
        ];
    }
}
