<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Galette\Controllers\Attributes\Route;
use Galette\IO\PdfAdhesionForm;
use Throwable;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Analog\Analog;
use Galette\Core\Logs;
use Galette\Core\Links;
use Galette\Core\Login;
use Galette\Core\MailingRecipient;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\Group;
use Galette\Entity\PdfModel;
use Galette\Filters\MembersList;
use Galette\IO\Pdf;
use Galette\IO\PdfAttendanceSheet;
use Galette\IO\PdfContribution;
use Galette\IO\PdfGroups;
use Galette\IO\PdfMembersCards;
use Galette\IO\PdfMembersLabels;
use Galette\Repository\Members;
use Galette\Repository\Groups;
use Galette\Repository\PdfModels;
use RuntimeException;

/**
 * Galette PDF controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class PdfController extends AbstractController
{
    /**
     * Send response
     */
    protected function sendResponse(Response $response, Pdf $pdf): Response
    {
        try {
            $contents = $pdf->getContents();
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to generate PDF ' . $pdf->getFilename(), Analog::ERROR);
            return $this->redirectWithErrors(
                $response,
                [_T('Unable to generate PDF file.')],
                $_SERVER['HTTP_REFERER'] ?? $this->routeparser->urlFor('slash')
            );
        }

        $response = $response
            ->withHeader('Content-type', 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment;filename="' . $pdf->getFilename() . '"');
        $response->getBody()->write($contents);
        return $response;
    }

    /**
     * Check a single member card can be printed
     *
     * @param Response $response PSR Response
     * @param int      $id_adh   Member identifier
     *
     * @return ?Response Redirection when card cannot be printed, null otherwise
     */
    private function checkSingleCard(Response $response, int $id_adh): ?Response
    {
        $adh = $this->factory->make(Adherent::class);
        $adh->enableDep('dynamics');
        if ($this->login->id != $id_adh) {
            $adh->disableDep('dues');
        }
        $adh->load($id_adh);
        $can_print = $this->accessControl->can('member:read', $adh)
            && $this->accessControl->can('member:print', $adh);
        //members print their own cards, and their children ones, only when preferences allow it;
        //parents do not need to be allowed to change their child
        $can_self_print = $this->preferences->pref_card_self
            && ($adh->canEdit($this->login) || $adh->isOwnedBy($this->login));
        if (!$can_print && !$can_self_print) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('me')
            );
        }
        //check if member is up-to-date
        if ($this->login->id == $id_adh && !$adh->isUp2Date()) {
            Analog::log(
                'Member ' . $id_adh . ' is not up to date; cannot get his PDF member card',
                Analog::WARNING
            );
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('slash'));
        }
        return null;
    }

    /**
     * Members PDF card
     *
     * @param ?int $id_adh Member id
     */
    #[Route(
        name: 'pdf-members-cards',
        pattern: '/members/cards[/{' . Adherent::PK . ':\d+}]',
        methods: ['GET']
    )]
    public function membersCards(Response $response, ?int $id_adh = null): Response
    {
        if ($this->session->{$this->getFilterName(Crud\MembersController::getDefaultFilterName())}) {
            $filters = $this->session->{$this->getFilterName(Crud\MembersController::getDefaultFilterName())};
        } else {
            $filters = new MembersList($this->preferences);
        }

        if ($id_adh !== null && $id_adh > 0) {
            $denied = $this->checkSingleCard($response, $id_adh);
            if ($denied !== null) {
                return $denied;
            }
            // If we are called from a member's card, get unique id value
            $unique = $id_adh;
        } elseif (!$this->accessControl->can('member:print')) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        } elseif (count($filters->selected) == 0) {
            Analog::log(
                'No member selected to generate members cards',
                Analog::INFO
            );
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("No member was selected, please check at least one name.")],
                redirect_url: $this->routeparser->urlFor('members')
            );
        }

        // Fill array $selected with selected ids
        $selected = [];
        if (isset($unique)) {
            $selected[] = $unique;
        } else {
            $selected = $filters->selected;
        }

        $m = $this->factory->make(Members::class);
        $members = $m->getArrayList(
            ids: $selected,
            orderby: ['nom_adh', 'prenom_adh'],
            with_photos: true,
            //a single card follows its own rules, checked above
            permission: isset($unique) ? null : 'member:print'
        );

        if (!is_array($members) || count($members) < 1) {
            Analog::log(
                'An error has occurred, unable to get members list.',
                Analog::ERROR
            );

            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("Unable to get members list.")],
                redirect_url: $this->routeparser->urlFor('members')
            );
        }

        $pdf = $this->factory->make(PdfMembersCards::class);
        $pdf->drawCards($members);

        return $this->sendResponse($response, $pdf);
    }

    /**
     * Members PDF label
     */
    #[Route(
        name: 'pdf-members-labels',
        pattern: '/members/labels',
        methods: ['GET', 'POST']
    )]
    public function membersLabels(Request $request, Response $response): Response
    {
        if (!$this->accessControl->can('member:print')) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        $get = $request->getQueryParams();

        $filters = $this->getRequestedSessionFilter(
            $request,
            $this->getFilterName(Crud\MembersController::getDefaultFilterName()),
            MembersList::class
        );

        if (
            isset($get['from'])
            && $get['from'] === 'mailing'
        ) {
            //if we're from mailing, we have to retrieve
            //its unreachable members for labels
            $mailing = $this->getKeptMailing();
            $members = [];
            if ($mailing !== null && count($mailing->unreachables) > 0) {
                $m = $this->factory->make(Members::class);
                $members = $m->getArrayList(
                    array_map(fn(MailingRecipient $recipient): int => $recipient->id, $mailing->unreachables),
                    ['nom_adh', 'prenom_adh'],
                    permission: 'member:print'
                );
            }
        } else {
            if (count($filters->selected) == 0) {
                Analog::log('No member selected to generate labels', Analog::INFO);
                return $this->redirectWithErrors(
                    response: $response,
                    errors: [_T("No member was selected, please check at least one name.")],
                    redirect_url: $this->routeparser->urlFor('members')
                );
            }

            $m = $this->factory->make(Members::class);
            $members = $m->getArrayList(
                $filters->selected,
                ['nom_adh', 'prenom_adh'],
                permission: 'member:print'
            );
        }

        if (!is_array($members) || count($members) < 1) {
            Analog::log(
                'An error has occurred, unable to get members list.',
                Analog::ERROR
            );

            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("Unable to get members list.")],
                redirect_url: $this->routeparser->urlFor('members')
            );
        }

        $pdf = $this->factory->make(PdfMembersLabels::class);
        $pdf->drawLabels($members);

        return $this->sendResponse($response, $pdf);
    }

    /**
     * PDF adhesion form
     *
     * @param ?int $id_adh Member id
     */
    #[Route(
        name: 'adhesionForm',
        pattern: '/members/adhesion-form/{' . Adherent::PK . ':\d+}',
        methods: ['GET']
    )]
    #[Route(
        name: 'emptyAdhesionForm',
        pattern: '/members/empty-adhesion-form',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function adhesionForm(Response $response, ?int $id_adh = null): Response
    {
        $adh = $this->factory->make(Adherent::class, ['args' => $id_adh, 'deps' => ['dynamics' => true]]);

        //parents do not need to be allowed to change their child
        if ($id_adh !== null && !$adh->canEdit($this->login) && !$adh->isOwnedBy($this->login)) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('me')
            );
        }

        $form = $this->preferences->pref_adhesion_form;
        if (!is_a($form, PdfAdhesionForm::class, allow_string: true)) {
            throw new \RuntimeException('Invalid adhesion form class ' . $form);
        }
        $pdf = $this->factory->make($form, ['adh' => $adh]);

        return $this->sendResponse($response, $pdf);
    }

    /**
     * PDF attendance sheet configuration page
     */
    #[Route(
        name: 'attendance_sheet_details',
        pattern: '/attendance-sheet/details',
        methods: ['GET', 'POST']
    )]
    public function attendanceSheetConfig(Request $request, Response $response): Response
    {
        if (!$this->accessControl->can('member:print')) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        $post = $this->getPostedData($request);

        if ($this->session->{$this->getFilterName(Crud\MembersController::getDefaultFilterName())} !== null) {
            $filters = $this->session->{$this->getFilterName(Crud\MembersController::getDefaultFilterName())};
        } else {
            $filters = new MembersList($this->preferences);
        }

        // check for ajax mode
        $ajax = false;
        if (
            ($this->isAjax($request))
            || (isset($post['mode'])
            && $post['mode'] == 'ajax')
        ) {
            $ajax = true;

            //retrieve selected members
            $data = $post['selection'] ?? [];

            $filters->selected = $data;
            $this->session->{$this->getFilterName(Crud\MembersController::getDefaultFilterName())} = $filters;
        } else {
            $data = $filters->selected;
        }

        // display page
        $this->view->render(
            $response,
            'modals/members_attendance_sheet.html.twig',
            [
                'page_title'    => _T("Attendance sheet configuration"),
                'mode'          => $ajax,
                'data'          => $data
            ]
        );
        return $response;
    }

    /**
     * PDF attendance sheet
     */
    #[Route(
        name: 'attendance_sheet',
        pattern: '/attendance-sheet',
        methods: ['POST']
    )]
    public function attendanceSheet(Request $request, Response $response): Response
    {
        if (!$this->accessControl->can('member:print')) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        $post = $this->getPostedData($request);

        if ($this->session->{$this->getFilterName(Crud\MembersController::getDefaultFilterName())} !== null) {
            $filters = $this->session->{$this->getFilterName(Crud\MembersController::getDefaultFilterName())};
        } else {
            $filters = new MembersList($this->preferences);
        }

        //retrieve selected members
        $selection = $post['selection'] ?? [];

        $filters->selected = $selection;
        $this->session->{$this->getFilterName(Crud\MembersController::getDefaultFilterName())} = $filters;

        $m = $this->factory->make(Members::class);
        $members = $m->getArrayList(
            ids: $filters->selected,
            orderby: ['nom_adh', 'prenom_adh'],
            with_photos: true,
            permission: 'member:print'
        );

        if (!is_array($members) || count($members) < 1) {
            Analog::log('No member selected to generate attendance sheet', Analog::INFO);
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("No member selected to generate attendance sheet")],
                redirect_url: $this->routeparser->urlFor('members')
            );
        }

        $doc_title = _T("Attendance sheet");
        if (isset($post['sheet_type']) && trim($post['sheet_type']) != '') {
            $doc_title = $post['sheet_type'];
        }

        $data = [
            'doc_title' => $doc_title,
            'title'     => $post['sheet_title'] ?? null,
            'subtitle'  => $post['sheet_sub_title'] ?? null,
            'sheet_date' => $post['sheet_date'] ?? null
        ];
        $pdf = $this->factory->make(PdfAttendanceSheet::class, ['data' => $data]);
        //with or without images?
        if (isset($post['sheet_photos']) && $post['sheet_photos'] === '1') {
            $pdf->withImages();
        }
        $pdf->drawSheet($members);

        return $this->sendResponse($response, $pdf);
    }

    /**
     * Contribution PDF
     * @param int $id Contribution id
     */
    #[Route(
        name: 'printContribution',
        pattern: '/contribution/print/{id:\d+}',
        methods: ['GET']
    )]
    public function contribution(Response $response, int $id, Contribution $contribution): Response
    {
        //contributions are also loaded to be created on, or edited: print needs to read them,
        //refused like a missing contribution so its existence is not told
        if (!$contribution->load($id) || !$contribution->canShow($this->login)) {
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
                redirect_url: $this->routeparser->urlFor(
                    'contributions',
                    ['type' => 'contributions']
                )
            );
        }

        $pdf = $this->factory->make(PdfContribution::class, ['contrib' => $contribution]);
        return $this->sendResponse($response, $pdf);
    }

    /**
     * Groups PDF
     *
     * @param ?int $id Group id
     */
    #[Route(
        name: 'pdf_groups',
        pattern: '/pdf/groups[/{id:\d+}]',
        methods: ['GET']
    )]
    public function group(Response $response, Groups $groups, PdfGroups $pdf, ?int $id = null): Response
    {
        if (!$this->accessControl->can('group:export')) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        $groups_list = $groups->getList(full: true, id: $id, permission: 'group:export');
        //export may be granted on some groups only
        $groups_list = array_filter(
            $groups_list,
            fn(Group $group): bool => $this->accessControl->can('group:export', $group)
        );

        if (count($groups_list) < 1) {
            Analog::log(
                'An error has occurred, unable to get groups list.',
                Analog::ERROR
            );

            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("Unable to get groups list.")],
                redirect_url: $this->routeparser->urlFor('groups')
            );
        }

        $pdf->draw($groups_list);
        return $this->sendResponse($response, $pdf);
    }

    /**
     * PDF models list
     *
     * @param ?int $id Model id
     */
    #[Route(
        name: 'pdfModels',
        pattern: '/models/pdf[/{id:\d+}]',
        methods: ['GET']
    )]
    public function models(Request $request, Response $response, PdfModels $ms, ?int $id = null): Response
    {
        $mid = 1;
        if (isset($_POST[PdfModel::PK])) {
            $mid = (int)$_POST[PdfModel::PK];
        } elseif ($id !== null) {
            $mid = $id;
        }

        $models = $ms->getList();

        $model = null;
        foreach ($models as $m) {
            if ($m->id === $mid) {
                $model = $m;
                break;
            }
        }

        $params = ['model' => $model];

        //Render directly template if we called from ajax,
        //render in a full page otherwise
        if (
            ($this->isAjax($request))
            || (isset($request->getQueryParams()['ajax'])
            && $request->getQueryParams()['ajax'] == 'true')
        ) {
            $tpl = 'elements/edit_pdf_models.html.twig';
        } else {
            $tpl = 'pages/configuration_pdf_models.html.twig';
            $params += [
                'page_title'        => _T("PDF models"),
                'models'            => $models,
                'html_editor'       => true,
                'documentation'     => 'usermanual/pdf_models.html'
            ];
        }

        // display page
        $this->view->render(
            $response,
            $tpl,
            $params
        );
        return $response;
    }

    /**
     * Set PDF model fields from posted data
     *
     * @param PdfModel            $model PDF model
     * @param array<string,mixed> $post  Posted data
     */
    private function setModelFields(PdfModel $model, array $post): void
    {
        $fields = [
            'model_header'      => 'header',
            'model_footer'      => 'footer',
            'model_body'        => 'body',
            'model_title'       => 'title',
            'model_subtitle'    => 'subtitle',
            'model_styles'      => 'styles'
        ];

        foreach ($fields as $pvar => $prop) {
            if (isset($post[$pvar])) {
                // Do not store content used by summernote when empty.
                $model->$prop = $post[$pvar] == '<p><br></p>' ? '' : $post[$pvar];
            }
        }
    }

    /**
     * Store PDF models
     */
    #[Route(
        name: 'storePdfModels',
        pattern: '/models/pdf',
        methods: ['POST']
    )]
    public function storeModels(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        $error_detected = [];
        $success_detected = [];

        if (!isset($post['model_type'])) {
            $error_detected[] = _T("Missing PDF model type!");
        } else {
            $type = (int)$post['model_type'];
            $class = PdfModel::getTypeClass($type);
            if (isset($post[PdfModel::PK])) {
                $model = $this->factory->make($class, ['args' => (int)$post[PdfModel::PK]]);
            } else {
                $model = $this->factory->make($class);
            }

            try {
                $model->type = $type;
                $this->setModelFields($model, $post);

                $res = $model->store();
                if ($res === true) {
                    $success_detected[] = _T("Model has been successfully stored!");
                } else {
                    $error_detected[] = _T("Model has not been stored :(");
                }
            } catch (Throwable $e) {
                Logs::exception($e, 'Unable to store PDF model of type ' . $type, Analog::ERROR);
                $error_detected[] = $e->getMessage();
            }
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('pdfModels', isset($model->id) ? ['id' => (string)$model->id] : []),
            successes: $success_detected,
            errors: $error_detected
        );
    }


    /**
     * Get direct document
     */
    #[Route(
        name: 'get-directlink',
        pattern: '/document/download/{hash}',
        methods: ['POST'],
        requiresAuth: false
    )]
    public function directlinkDocument(
        Request $request,
        Response $response,
        string $hash,
        Links $links,
        Members $m
    ): Response {
        $post = $this->getPostedData($request);
        $email = $post['email'];

        $valid = $links->isHashValid($hash, $email);

        if ($valid === false) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("Invalid link!")],
                redirect_url: $this->routeparser->urlFor('directlink', ['hash' => $hash])
            );
        }

        $target = $valid[0];
        $id = (int)$valid[1];

        //get user information (like id...) from DB since its missing
        $select = $this->zdb->select(Adherent::TABLE, 'a');
        $select->where(['email_adh' => $post['email']]);
        $results = $this->zdb->execute($select);
        $row = $results->current()
            ?? throw new RuntimeException('No member found for direct link email');

        //create a new login instance, to not break current session if any
        //this will be passed directly to Contribution constructor
        $login = new Login(
            $this->zdb,
            $this->i18n
        );
        $login->setId((int)$row['id_adh']);

        if ($target === Links::TARGET_MEMBERCARD) {
            //access is granted by the direct link hash, not by current session
            $members = $m->getArrayList(
                ids: [$id],
                orderby: ['nom_adh', 'prenom_adh'],
                with_photos: true,
                unscoped: true
            );

            if (!is_array($members) || count($members) < 1) {
                Analog::log(
                    'An error has occurred, unable to get members list.',
                    Analog::ERROR
                );
                return $this->redirectWithErrors(
                    response: $response,
                    errors: [_T("Unable to get members list.")],
                    redirect_url: $this->routeparser->urlFor('directlink', ['hash' => $hash])
                );
            }

            $pdf = $this->factory->make(PdfMembersCards::class);
            $pdf->drawCards($members);
        } else {
            $contribution = $this->factory->make(Contribution::class, ['login' => $login]);
            if (!$contribution->load($id)) {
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
                    redirect_url: $this->routeparser->urlFor('directlink', ['hash' => $hash])
                );
            }
            $pdf = $this->factory->make(PdfContribution::class, ['contrib' => $contribution]);
        }

        return $this->sendResponse($response, $pdf);
    }
}
