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
use Galette\Core\Galette;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Core\Mailing;
use Galette\Core\MailingRecipient;
use Galette\Core\MailingHistory;
use Galette\Core\MailingQueue;
use Galette\Filters\MailingsList;
use Galette\Filters\MembersList;
use Galette\IO\ServedFile;
use Galette\Middleware\PublicPages;
use Galette\Repository\Members;
use Slim\Exception\HttpNotFoundException;
use Analog\Analog;
use Galette\Core\Logs;
use Throwable;
use Galette\Helpers\ListFiltersHelper;

use function Safe\file_get_contents;

/**
 * Galette Mailing controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

#[Route(
    name: 'removeMailing',
    pattern: '/mailings/remove/{id:\d+}',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'doRemoveMailing',
    pattern: '/mailings/remove/{id:\d+}',
    methods: ['POST'],
    handler: 'delete'
)]
class MailingsController extends CrudController
{
    use ListFiltersHelper;

    /**
     * Attachment types shown in the browser; any other one is downloaded.
     *
     * An attachment is uploaded by whoever sends a mailing, and previewed by
     * whoever reads the history: rendered inline, an HTML or SVG file would run
     * its scripts within Galette, with the session of the reader.
     */
    private const array INLINE_ATTACHMENT_TYPES = [
        'application/pdf',
        'image/gif',
        'image/jpeg',
        'image/png',
        'image/webp',
        'text/plain',
    ];

    // CRUD - Create

    /**
     * Add page
     */
    #[Route(
        name: 'mailing',
        pattern: '/mailing',
        methods: ['GET']
    )]
    public function add(Request $request, Response $response): Response
    {
        if (!$this->accessControl->can('mailing:send')) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        $get = $request->getQueryParams();

        //We're done :-)
        if (
            isset($get['mailing_new'])
            || isset($get['reminder'])
        ) {
            //check for temporary attachments to remove
            $this->getKeptMailing()?->removeAttachments(true);
            $this->forgetMailing();
            $this->session->redirect_mailing = null;
            unset($this->session->redirect_mailing);
        }

        $params = [];

        if ($this->isMailingDisabled()) {
            $this->history->add(
                _T("Trying to load mailing while email is disabled in preferences.")
            );
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("Trying to load mailing while email is disabled in preferences.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        } else {
            //RKA\Session::__isset() reports whether the key exists, not
            //whether it holds something: a null has to be caught here.
            $filters = $this->session->{$this->getFilterName($this->getDefaultFilterName())} ?? new MembersList($this->preferences);

            $mailing = $this->getMailing($response, $get, $filters);
            if ($mailing instanceof Response) {
                return $mailing;
            }

            if ($mailing->current_step !== Mailing::STEP_SENT) {
                $this->keepMailing($mailing);
            }

            $params = array_merge(
                $params,
                [
                    'mailing'           => $mailing,
                    'attachments'       => $mailing->attachments,
                    'html_editor'       => true,
                    'html_editor_active' => $this->preferences->pref_editor_enabled,
                    'documentation'     => 'usermanual/adherents.html#e-mailing'
                ]
            );

            if ($mailing->current_step !== Mailing::STEP_SENT) {
                //members dropdown of the recipients selection
                $m = $this->factory->make(Members::class);
                $params['members'] = [
                    'list'      => $m->getDropdownMembers(),
                    'filters'   => $m->getFilters(),
                    'count'     => $m->getCount()
                ];
            }
        }

        // display page
        $this->view->render(
            $response,
            'pages/mailing_form.html.twig',
            array_merge(
                [
                    'page_title' => _T("Mailing")
                ],
                $params
            )
        );
        return $response;
    }

    /**
     * Get mailing to display: kept one, one from history, a reminder or a new one for selected members
     *
     * @param Response             $response PSR Response
     * @param array<string, mixed> $get      Query parameters
     * @param MembersList          $filters  Members filters
     *
     * @return Mailing|Response Response when user has to be redirected
     */
    private function getMailing(Response $response, array $get, MembersList $filters): Mailing|Response
    {
        if (
            !isset($get['from'])
            && !isset($get['reset'])
            && ($kept = $this->getKeptMailing()) !== null
        ) {
            return $kept;
        }

        if (isset($get['from']) && is_numeric($get['from'])) {
            return $this->getHistoryMailing($response, (int)$get['from']);
        }

        if (isset($get['reminder'])) {
            //FIXME: use a constant!
            $filters = new MembersList($this->preferences);
            $filters->membership_filter = Members::MEMBERSHIP_LATE;
            $filters->filter_account = Members::ACTIVE_ACCOUNT;
            $m = $this->factory->make(Members::class, ['filters' => $filters]);
            //remind only members current user can display and send mailings to
            $members = $m->getVisibleMembersList(as_members: true, count: false, permission: 'mailing:send');
            return $this->factory->make(Mailing::class, ['members' => $members]);
        }

        if (
            count($filters->selected) == 0
            && !isset($get['mailing_new'])
            && !isset($get['reminder'])
        ) {
            Analog::log(
                '[Mailings] No member selected for mailing',
                Analog::WARNING
            );

            $redirect_url = $this->session->redirect_mailing ?? $this->routeparser->urlFor('members');
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T('No member selected for mailing!')],
                redirect_url: $redirect_url
            );
        }
        $m = $this->factory->make(Members::class);
        $members = $m->getArrayList($filters->selected, permission: 'mailing:send');
        return $this->factory->make(Mailing::class, ['members' => ($members !== false) ? $members : []]);
    }

    /**
     * Get a mailing from history
     *
     * @param Response $response PSR Response
     * @param int      $from     Mailing history id
     *
     * @return Mailing|Response Response when user cannot access history entry
     */
    private function getHistoryMailing(Response $response, int $from): Mailing|Response
    {
        if (
            !MailingHistory::canAccess(
                zdb: $this->zdb,
                access: $this->accessControl,
                id: $from,
                login: $this->login
            )
        ) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }
        $mailing = $this->factory->make(Mailing::class, ['id' => $from]);
        MailingHistory::loadFrom(
            zdb: $this->zdb,
            id: $from,
            mailing: $mailing,
            members: $this->factory->make(Members::class)
        );
        return $mailing;
    }

    /**
     * Add action
     */
    #[Route(
        name: 'doMailing',
        pattern: '/mailing',
        methods: ['POST']
    )]
    public function doAdd(Request $request, Response $response): Response
    {
        if (!$this->accessControl->can('mailing:send')) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        $post = $this->getPostedData($request);
        $error_detected = [];
        $success_detected = [];

        $redirect_url = $this->session->redirect_mailing ?? $this->routeparser->urlFor('members');
        $history_url = $this->getHistoryUrl($redirect_url);
        $goto = $history_url;

        //We're done :-)
        if ($this->isEnding($post)) {
            return $this->endMailing($response, $redirect_url);
        }

        if ($this->isMailingDisabled()) {
            $this->history->add(
                _T("Trying to load mailing while email is disabled in preferences.")
            );
            return $this->redirect(
                response: $response,
                redirect_url: $this->routeparser->urlFor('slash'),
                successes: $success_detected,
                errors: [_T("Trying to load mailing while email is disabled in preferences.")]
            );
        }

        $mailing = $this->getComposedMailing();
        if ($mailing === null) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T('No member selected for mailing!')],
                redirect_url: $redirect_url
            );
        }

        if (isset($post['remove_attachment'])) {
            $mailing->removeAttachment((string)$post['remove_attachment']);
            $this->keepMailing($mailing);
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('mailing'));
        }

        if ($this->isComposing($post)) {
            $error_detected = $this->composeMailing(request: $request, mailing: $mailing, post: $post);
            //until mail is sent (above), we redirect to mailing page
            $goto = $this->routeparser->urlFor('mailing');
        }

        if (isset($post['mailing_confirm']) && Galette::isDemo()) {
            //a demo shows how a mailing is composed, it never sends nor queues it
            $error_detected[] = _T("Application runs under demo mode. This functionnality is not enabled, sorry.");
            $mailing->current_step = Mailing::STEP_PREVIEW;
        } elseif (isset($post['mailing_confirm']) && count($error_detected) == 0) {
            $this->restrictRecipients($mailing);
            $mailing->current_step = Mailing::STEP_SEND;

            //when hourly/daily limits are set, sending must be spread over
            //time: store the mailing and queue its recipients instead of
            //sending synchronously
            $queue = $this->factory->make(MailingQueue::class);

            if ($queue->mustQueue()) {
                return $this->queueMailing(response: $response, mailing: $mailing, queue: $queue);
            }

            $goto = $this->sendMailing(
                mailing: $mailing,
                errors: $error_detected,
                successes: $success_detected,
                urls: ['goto' => $goto, 'history' => $history_url, 'redirect' => $redirect_url]
            );
        }

        if ($mailing->current_step !== Mailing::STEP_SENT) {
            $this->keepMailing($mailing);
        }

        $post = $this->setEditorState($post);

        //user requested to save the mailing
        if (isset($post['mailing_save']) && $this->getMailingHistory($mailing)->storeMailing() !== false) {
            $success_detected[] = _T("Mailing has been successfully saved.");
            $this->forgetMailing();
            $this->session->redirect_mailing = null;
            $goto = $history_url;
        }

        return $this->redirect(
            response: $response,
            redirect_url: $goto,
            successes: $success_detected,
            errors: $error_detected
        );
    }

    /**
     * Get history URL; senders who cannot browse history go back where they came from
     *
     * @param string $redirect_url Redirection URL
     */
    private function getHistoryUrl(string $redirect_url): string
    {
        return $this->accessControl->can('mailing:history')
            ? $this->routeparser->urlFor('mailings')
            : $redirect_url;
    }

    /**
     * Is mailing disabled? It never is on demo
     */
    private function isMailingDisabled(): bool
    {
        return $this->preferences->pref_mail_method == Mailing::METHOD_DISABLED
            && !Galette::isDemo();
    }

    /**
     * Mailing is done or cancelled: cleanup and go back
     *
     * @param Response $response     PSR Response
     * @param string   $redirect_url Redirection URL
     */
    private function endMailing(Response $response, string $redirect_url): Response
    {
        //check for temporary attachments to remove
        $this->getKeptMailing()?->removeAttachments(true);
        $this->forgetMailing();
        $this->session->redirect_mailing = null;
        unset($this->session->redirect_mailing);
        $this->session->{$this->getFilterName($this->getDefaultFilterName())} = null;
        unset($this->session->{$this->getFilterName($this->getDefaultFilterName())});

        return $response
            ->withStatus(301)
            ->withHeader('Location', $redirect_url);
    }

    /**
     * Get mailing being composed, or a new one for selected members
     *
     * @return ?Mailing Mailing, null when no member is selected
     */
    private function getComposedMailing(): ?Mailing
    {
        $filters = $this->session->{$this->getFilterName($this->getDefaultFilterName())} ?? new MembersList($this->preferences);

        $mailing = $this->getKeptMailing();
        if ($mailing !== null) {
            return $mailing;
        }

        if (count($filters->selected) == 0) {
            Analog::log(
                '[Mailings] No member selected for mailing',
                Analog::WARNING
            );
            return null;
        }
        $m = $this->factory->make(Members::class);
        $members = $m->getArrayList($filters->selected, permission: 'mailing:send');
        return $this->factory->make(Mailing::class, ['members' => ($members !== false) ? $members : []]);
    }

    /**
     * Is mailing done, or cancelled?
     *
     * @param array<string,mixed> $post Posted values
     */
    private function isEnding(array $post): bool
    {
        return isset($post['mailing_done']) || isset($post['mailing_cancel']);
    }

    /**
     * Is mailing being composed?
     *
     * @param array<string,mixed> $post Posted values
     */
    private function isComposing(array $post): bool
    {
        return isset($post['mailing_go'])
            || isset($post['mailing_reset'])
            || isset($post['mailing_confirm'])
            || isset($post['mailing_save']);
    }

    /**
     * Set HTML editor state, defaults to preferences
     *
     * @param array<string,mixed> $post Posted values
     *
     * @return array<string,mixed>
     */
    private function setEditorState(array $post): array
    {
        if (
            !isset($post['html_editor_active'])
            || trim($post['html_editor_active']) == ''
        ) {
            $post['html_editor_active'] = $this->preferences->pref_editor_enabled;
        }
        return $post;
    }

    /**
     * Compose mailing from posted values
     *
     * @param Request             $request PSR Request
     * @param Mailing             $mailing Mailing
     * @param array<string,mixed> $post    Posted values
     *
     * @return array<string> Errors
     */
    private function composeMailing(Request $request, Mailing $mailing, array $post): array
    {
        $error_detected = [];
        if (trim((string)$post['mailing_objet']) == '') {
            $error_detected[] = _T("Please type an object for the message.");
        } else {
            $mailing->subject = $post['mailing_objet'];
        }

        if (trim((string)$post['mailing_corps']) == '') {
            $error_detected[] = _T("Please enter a message.");
        } else {
            $mailing->message = $post['mailing_corps'];
        }

        $mailing->html = isset($post['mailing_html']);
        //publishing is for those who can browse history; others leave the choice as it is
        if ($this->accessControl->can('mailing:history')) {
            $mailing->public = isset($post['mailing_public']);
        }

        //handle attachments
        $res = $mailing->upload($request->getUploadedFiles(), 'attachment');
        if (!$res) {
            $error_detected = array_merge($error_detected, $mailing->uploadErrors());
        }

        if (
            count($error_detected) == 0
            && !isset($post['mailing_reset'])
            && !isset($post['mailing_save'])
        ) {
            $mailing->current_step = Mailing::STEP_PREVIEW;
        } else {
            $mailing->current_step = Mailing::STEP_START;
        }
        return $error_detected;
    }

    /**
     * Store mailing and queue its recipients
     *
     * @param Response     $response PSR Response
     * @param Mailing      $mailing  Mailing
     * @param MailingQueue $queue    Mailing queue
     */
    private function queueMailing(Response $response, Mailing $mailing, MailingQueue $queue): Response
    {
        //the stored mailing and its recipients are one thing: a
        //history entry whose queue is half filled would be drained
        //by a cron job and reach only some of the members, with no
        //way to tell it apart from a complete one
        try {
            $this->zdb->beginTransaction();
            $this->getMailingHistory($mailing)->storeMailing(sent: false);
            $nb = $queue->enqueue((int)$mailing->id, $mailing->recipients);
            $this->zdb->commit();
        } catch (Throwable $e) {
            $this->zdb->rollback();
            Logs::exception($e, '[Mailings] Unable to queue mailing', Analog::ERROR);
            $mailing->current_step = Mailing::STEP_START;
            //what has been composed is kept, so it can be sent again
            $this->keepMailing($mailing);
            return $this->redirect(
                response: $response,
                redirect_url: $this->routeparser->urlFor('mailing'),
                errors: [_T("The mailing could not be queued, nothing has been sent.")]
            );
        }

        Analog::log(
            '[Mailings] ' . $nb . ' recipient(s) queued for mailing #' . $mailing->id,
            Analog::INFO
        );
        //cleanup and redirect to the progress page
        $this->forgetSentMailing();
        return $response
            ->withStatus(301)
            ->withHeader(
                'Location',
                $this->routeparser->urlFor('mailingQueue', ['id' => (string)$mailing->id])
            );
    }

    /**
     * Send mailing
     *
     * @param Mailing              $mailing   Mailing
     * @param array<string>        $errors    Errors
     * @param array<string>        $successes Successes
     * @param array<string,string> $urls      Current, history and redirection URLs
     *
     * @return string URL to go to
     */
    private function sendMailing(Mailing $mailing, array &$errors, array &$successes, array $urls): string
    {
        //ok... let's go for fun
        $sent = $mailing->send();
        if ($sent == Mailing::MAIL_PARTIAL) {
            //some of the messages have left and cannot be taken back:
            //offering the very same form again would send them twice.
            //Store what happened and send the user to the history.
            $this->getMailingHistory($mailing)->storeMailing(sent: false);
            Analog::log(
                '[Mailings] Message was only partly sent, to '
                . count($mailing->getSentRecipients()) . ' of '
                . count($mailing->recipients) . ' recipient(s). Errors: '
                . print_r($mailing->errors, return: true),
                Analog::ERROR
            );
            foreach ($mailing->errors as $e) {
                $errors[] = $e;
            }
            $errors[] = sprintf(
                //TRANS: first parameter is the number of recipients reached, second the total
                _T('The mailing has only been sent to %1$s recipient(s) out of %2$s. It has been stored, unsent, so you can check what has been delivered before sending it again.'),
                count($mailing->getSentRecipients()),
                count($mailing->recipients)
            );
            $mailing->current_step = Mailing::STEP_SENT;
            //cleanup
            $this->forgetSentMailing();
            return $urls['history'];
        }

        if ($sent == Mailing::MAIL_ERROR) {
            $mailing->current_step = Mailing::STEP_START;
            Analog::log(
                '[Mailings] Message was not sent. Errors: '
                . print_r($mailing->errors, return: true),
                Analog::ERROR
            );
            foreach ($mailing->errors as $e) {
                $errors[] = $e;
            }
            return $urls['goto'];
        }

        $this->getMailingHistory($mailing)->storeMailing(sent: true);
        Analog::log(
            '[Mailings] Message has been sent.',
            Analog::INFO
        );
        $mailing->current_step = Mailing::STEP_SENT;
        //cleanup
        $this->forgetSentMailing();
        $successes[] = _T("Mailing has been successfully sent!");
        return $urls['redirect'];
    }

    /**
     * Get mailing history for a mailing
     *
     * @param Mailing $mailing Mailing
     */
    private function getMailingHistory(Mailing $mailing): MailingHistory
    {
        return new MailingHistory(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: null,
            mailing: $mailing
        );
    }

    /**
     * Forget mailing once sent or queued, with its members selection
     */
    private function forgetSentMailing(): void
    {
        unset(
            $this->session->{$this->getFilterName($this->getDefaultFilterName())},
            $this->session->redirect_mailing
        );
        $this->forgetMailing();
    }


    // /CRUD - Create
    // CRUD - Read

    /**
     * Mailings history page
     *
     * @param string|null     $option One of 'page' or 'order'
     * @param int|string|null $value  Value of the option
     */
    #[Route(
        name: 'mailings',
        pattern: '/mailings[/{option:page|order|reset}/{value}]',
        methods: ['GET']
    )]
    public function list(Request $request, Response $response, ?string $option = null, int|string|null $value = null): Response
    {
        if (isset($this->session->{$this->getFilterName('mailings')})) {
            $filters = $this->session->{$this->getFilterName('mailings')};
        } else {
            $filters = new MailingsList($this->preferences);
        }

        if (isset($request->getQueryParams()['nbshow'])) {
            $filters->show = $request->getQueryParams()['nbshow'];
        }

        $mailhist = new MailingHistory(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: $filters
        );

        switch ($option) {
            case 'page':
                $filters->current_page = (int)$value;
                break;
            case 'order':
                $filters->orderby = $value;
                break;
            case 'reset':
                $mailhist->clean();
                //reinitialize object after flush
                $filters = new MailingsList($this->preferences);
                $mailhist = new MailingHistory(
                    zdb: $this->zdb,
                    login: $this->login,
                    preferences: $this->preferences,
                    filters: $filters
                );
                break;
            default:
                break;
        }

        $this->session->{$this->getFilterName('mailings')} = $filters;

        //assign pagination variables to the template and add pagination links
        $mailhist->filters->setViewPagination($this->routeparser, $this->view);
        $history_list = $mailhist->getHistory();
        //assign pagination variables to the template and add pagination links
        $mailhist->filters->setViewPagination($this->routeparser, $this->view);

        // display page
        $this->view->render(
            $response,
            'pages/mailings_list.html.twig',
            [
                'page_title'        => _T("Mailings"),
                'logs'              => $history_list,
                'history'           => $mailhist,
                'filters'           => $filters,
                'documentation'     => 'usermanual/adherents.html#e-mailing'
            ]
        );
        return $response;
    }

    /**
     * Mailings filtering
     */
    #[Route(
        name: 'mailings_filter',
        pattern: '/mailings/filter',
        methods: ['POST']
    )]
    public function filter(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);

        if ($this->session->{$this->getFilterName('mailings')} !== null) {
            $filters = $this->session->{$this->getFilterName('mailings')};
        } else {
            $filters = new MailingsList($this->preferences);
        }

        if (isset($post['clear_filter'])) {
            $filters = new MailingsList($this->preferences);
        } else {
            $this->setFilters($filters, $post);
        }

        $this->session->{$this->getFilterName('mailings')} = $filters;

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('mailings'));
    }

    /**
     * Set filters from posted data
     *
     * @param mixed               $filters Filters, as stored in session
     * @param array<string,mixed> $post    Posted data
     */
    private function setFilters(mixed $filters, array $post): void
    {
        $this->setShownRows($filters, $post);
        $this->setPeriod($filters, $post);

        $names = [
            'sender_filter',
            'sent_filter',
            'subject_filter'
        ];
        foreach ($names as $name) {
            if (isset($post[$name])) {
                $filters->$name = $post[$name];
            }
        }
    }

    /**
     * Edit page
     *
     * @param int $id Record id
     */
    public function edit(Request $request, Response $response, int $id): Response
    {
        //no edit page, just to satisfy inheritance
        return $response;
    }

    /**
     * Edit action
     *
     * @param int $id Record id
     */
    public function doEdit(Request $request, Response $response, int $id): Response
    {
        //no edit page, just to satisfy inheritance
        return $response;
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
        return $this->routeparser->urlFor('mailings');
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor(
            'doRemoveMailing',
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
        return sprintf(
            _T('Remove mailing #%1$s'),
            $args['id'] ?? ''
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
        $mailhist = new MailingHistory($this->zdb, $this->login, $this->preferences);
        return $mailhist->removeEntries((int)$args['id'], $this->history);
    }
    // /CRUD - Delete
    // /CRUD

    /**
     * Preview action
     *
     * @param ?int $id Mailing id
     */
    #[Route(
        name: 'mailingPreview',
        pattern: '/mailing/preview[/{id:\d+}]',
        methods: ['GET', 'POST']
    )]
    public function preview(Request $request, Response $response, ?int $id = null): Response
    {
        if ($id === null && !$this->accessControl->can('mailing:send')) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        $post = $this->getPostedData($request);
        // check for ajax mode
        $ajax = false;
        if (
            ($this->isAjax($request))
            || isset($post['ajax'])
            && $post['ajax'] == 'true'
        ) {
            $ajax = true;
        }

        if ($id !== null) {
            if (
                !MailingHistory::canAccess(
                    zdb: $this->zdb,
                    access: $this->accessControl,
                    id: $id,
                    login: $this->login
                )
            ) {
                return $this->redirectWithErrors(
                    response: $response,
                    errors: [_T("You do not have permission for requested URL.")],
                    redirect_url: $this->routeparser->urlFor('slash')
                );
            }
            $mailing = $this->factory->make(Mailing::class);
            MailingHistory::loadFrom(
                zdb: $this->zdb,
                id: $id,
                mailing: $mailing,
                members: $this->factory->make(Members::class),
                new: false
            );
        } else {
            $mailing = $this->getKeptMailing();
            if ($mailing === null) {
                return $this->withJson(
                    $response,
                    ['error' => _T("No mailing in progress.")],
                    400
                );
            }
            $mailing->subject = $post['subject'];
            $mailing->message = $post['body'];
            $mailing->html = ($post['html'] === 'true');
            $this->keepMailing($mailing);
        }
        $attachments = $mailing->attachments;

        // display page
        $this->view->render(
            $response,
            'modals/mailing_preview.html.twig',
            [
                'page_title'    => _T("Mailing preview"),
                'mailing_id'    => $id,
                'mode'          => ($ajax ? 'ajax' : ''),
                'mailing'       => $mailing,
                'recipients'    => $mailing->recipients,
                'show_emails'   => $this->login->isAdmin()
                    || $this->fields_config->isVisibleFor('email_adh', $this->login->getAccessLevel()),
                'sender'        => $mailing->getSender(stored: $id !== null),
                'attachments'   => $attachments

            ]
        );
        return $response;
    }

    /**
     * Preview attachment action
     *
     * @param int $id  Mailing id
     * @param int $pos Attachment position in list
     */
    #[Route(
        name: 'previewAttachment',
        pattern: '/mailing/preview/{id:\d+}/attachment/{pos:\d+}',
        methods: ['GET']
    )]
    public function previewAttachment(Request $request, Response $response, int $id, int $pos): Response
    {
        if (
            !MailingHistory::canAccess(
                zdb: $this->zdb,
                access: $this->accessControl,
                id: $id,
                login: $this->login
            )
        ) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }
        $mailing = $this->factory->make(Mailing::class);
        MailingHistory::loadFrom(
            zdb: $this->zdb,
            id: $id,
            mailing: $mailing,
            members: $this->factory->make(Members::class),
            new: false
        );
        return $this->withAttachment(request: $request, response: $response, mailing: $mailing, pos: $pos);
    }

    /**
     * Send a mailing attachment
     *
     * @param Mailing $mailing Mailing, loaded from history
     * @param int     $pos     Attachment position in list
     */
    private function withAttachment(Request $request, Response $response, Mailing $mailing, int $pos): Response
    {
        $attachments = $mailing->attachments;
        if (!isset($attachments[$pos])) {
            throw new HttpNotFoundException($request);
        }
        $attachment = $attachments[$pos];
        $filename = $attachment->getFileName() ?? throw new HttpNotFoundException($request);
        $filepath = $attachment->getDestDir() . $filename;
        $mime = ServedFile::getMimeType($filename);

        $response = $response
            ->withHeader('Content-type', $mime)
            //never let the browser guess another type than the one sent
            ->withHeader('X-Content-Type-Options', 'nosniff');
        if (!in_array($mime, self::INLINE_ATTACHMENT_TYPES, strict: true)) {
            $response = $response->withHeader(
                'Content-Disposition',
                "attachment; filename*=UTF-8''" . rawurlencode($filename)
            );
        }

        $body = $response->getBody();
        $body->write(file_get_contents($filepath));
        return $response;
    }

    /**
     * Make a mailing public or private, from mailings history
     *
     * @param int    $id    Mailing id
     * @param string $state Either 'public' or 'private'
     */
    #[Route(
        name: 'setMailingPublic',
        pattern: '/mailings/{id:\d+}/{state:public|private}',
        methods: ['POST']
    )]
    public function setPublic(Response $response, int $id, string $state): Response
    {
        $public = $state === 'public';
        $mailhist = new MailingHistory(zdb: $this->zdb, login: $this->login, preferences: $this->preferences);
        $done = $mailhist->setPublic($id, $public);
        $message = $public ? _T("Mailing is now public.") : _T("Mailing is now private.");

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('mailings'),
            successes: $done ? [$message] : [],
            errors: $done ? [] : [_T("Mailing does not exist.")]
        );
    }

    // Public pages

    /**
     * Get the session name of public mailings list filters
     */
    private function getPublicFilterName(): string
    {
        return $this->getFilterName('mailings', ['prefix' => 'public']);
    }

    /**
     * Public mailings list
     *
     * @param string|null $option One of 'page' or 'order'
     * @param int|null    $value  Value of the option
     */
    #[Route(
        name: 'publicMailingsList',
        pattern: '/public/mailings[/{option:page|order}/{value:\d+}]',
        methods: ['GET'],
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function publicList(Response $response, ?string $option = null, ?int $value = null): Response
    {
        $varname = $this->getPublicFilterName();
        $filters = $this->session->$varname ?? new MailingsList($this->preferences);

        if ($option === 'page') {
            $filters->current_page = $value;
        } elseif (
            $option === 'order'
            && in_array($value, [MailingsList::ORDERBY_DATE, MailingsList::ORDERBY_SUBJECT], strict: true)
        ) {
            //the other orders would tell about data that is not displayed
            $filters->orderby = $value;
        }

        $mailhist = new MailingHistory(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            filters: $filters
        );
        $mailings = $mailhist->getPublicList();
        $this->session->$varname = $filters;

        //assign pagination variables to the template and add pagination links
        $filters->setViewPagination($this->routeparser, $this->view);

        // display page
        $this->view->render(
            $response,
            'pages/public/mailings_list.html.twig',
            [
                'page_title'    => _T("Mailings"),
                'mailings'      => $mailings,
                'nb_mailings'   => $mailhist->getCount(),
                'filters'       => $filters
            ]
        );
        return $response;
    }

    /**
     * Set the number of public mailings per page
     *
     * Same path as the list: visibility of the page is found from it.
     */
    #[Route(
        name: 'filterPublicMailingsList',
        pattern: '/public/mailings',
        methods: ['POST'],
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function filterPublicList(Request $request, Response $response): Response
    {
        $varname = $this->getPublicFilterName();
        $filters = $this->session->$varname ?? new MailingsList($this->preferences);
        $this->setShownRows($filters, $this->getPostedData($request));
        $this->session->$varname = $filters;

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('publicMailingsList'));
    }

    /**
     * Public mailing page
     *
     * @param int $id Mailing id
     */
    #[Route(
        name: 'publicMailing',
        pattern: '/public/mailings/{id:\d+}',
        methods: ['GET'],
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function publicShow(Request $request, Response $response, int $id): Response
    {
        [$mailing, $date] = $this->getPublicMailing($request, $id);

        // display page
        $this->view->render(
            $response,
            'pages/public/mailing.html.twig',
            [
                'page_title'    => $mailing->subject,
                'mailing_id'    => $id,
                'mailing_date'  => $date,
                'mailing'       => $mailing,
                'attachments'   => $mailing->attachments
            ]
        );
        return $response;
    }

    /**
     * Attachment of a public mailing
     *
     * @param int $id  Mailing id
     * @param int $pos Attachment position in list
     */
    #[Route(
        name: 'publicMailingAttachment',
        pattern: '/public/mailings/{id:\d+}/attachment/{pos:\d+}',
        methods: ['GET'],
        requiresAuth: false,
        middleware: [PublicPages::class]
    )]
    public function publicAttachment(Request $request, Response $response, int $id, int $pos): Response
    {
        [$mailing] = $this->getPublicMailing($request, $id);
        return $this->withAttachment(request: $request, response: $response, mailing: $mailing, pos: $pos);
    }

    /**
     * Get a public mailing and its date
     *
     * Whether a mailing does not exist, is private or has not been sent, the
     * answer is the same: nothing tells which one it is.
     *
     * @param int $id Mailing id
     *
     * @return array{Mailing, string}
     *
     * @throws HttpNotFoundException
     */
    private function getPublicMailing(Request $request, int $id): array
    {
        $mailing = $this->factory->make(Mailing::class);
        $date = MailingHistory::loadPublic(
            zdb: $this->zdb,
            id: $id,
            mailing: $mailing,
            members: $this->factory->make(Members::class)
        );
        return [$mailing, $date ?? throw new HttpNotFoundException($request)];
    }

    /**
     * Keep only recipients current user can send mailings to
     *
     * Recipients come from the session, possibly restored from a stored
     * mailing: check them again, as mailing:send may be granted on some
     * groups only.
     *
     * @param Mailing $mailing Mailing to send
     */
    private function restrictRecipients(Mailing $mailing): void
    {
        if ($this->accessControl->getGroupScope(['member:read', 'mailing:send']) === null) {
            return;
        }

        $recipients = $mailing->recipients;
        if (count($recipients) === 0) {
            return;
        }

        $m = $this->factory->make(Members::class);
        $members = $m->getArrayList(
            ids: array_map(fn(MailingRecipient $recipient): int => $recipient->id, $recipients),
            dues: false,
            parent: true,
            permission: 'mailing:send'
        );
        $mailing->setRecipients($members !== false ? $members : []);
    }

    /**
     * Set recipients action
     */
    #[Route(
        name: 'mailingRecipients',
        pattern: '/ajax/mailing/set-recipients',
        methods: ['POST']
    )]
    public function setRecipients(Request $request, Response $response): Response
    {
        if (!$this->accessControl->can('mailing:send')) {
            return $this->withJson(
                $response,
                ['error' => _T("You do not have permission for requested URL.")],
                403
            );
        }

        $post = $this->getPostedData($request);
        $mailing = $this->getKeptMailing();
        if ($mailing === null) {
            return $this->withJson(
                $response,
                ['error' => _T("No mailing in progress.")],
                400
            );
        }

        $m = $this->factory->make(Members::class);
        $members = [];

        //an emptied selection posts no recipients at all
        if (isset($post['recipients'])) {
            $members = $m->getArrayList(
                ids: $post['recipients'],
                orderby: null,
                with_photos: false,
                as_members: true,
                fields: null,
                export: false,
                dues: false,
                parent: true,
                permission: 'mailing:send'
            );
        }
        $mailing->setRecipients($members !== false ? $members : []);

        $this->keepMailing($mailing);

        // display page
        $this->view->render(
            $response,
            'elements/mailing_recipients.html.twig',
            [
                'mailing'       => $mailing

            ]
        );
        return $response;
    }

    /**
     * Recipient row ajax loader, for a member added from the recipients selection
     */
    #[Route(
        name: 'mailingRecipientRow',
        pattern: '/ajax/mailing/recipient',
        methods: ['POST']
    )]
    public function recipientRow(Request $request, Response $response): Response
    {
        if (!$this->accessControl->can('mailing:send')) {
            return $this->withJson(
                $response,
                ['error' => _T("You do not have permission for requested URL.")],
                403
            );
        }

        $post = $this->getPostedData($request);
        $m = $this->factory->make(Members::class);
        //members list is restricted to the ones the sender can reach
        $members = $m->getArrayList(
            ids: [(int)($post['id_adh'] ?? 0)],
            permission: 'mailing:send'
        );
        if (!is_array($members) || count($members) === 0) {
            Analog::log(
                'Missing or unknown member for mailingRecipientRow',
                Analog::INFO
            );
            return $response->withStatus(404);
        }

        $recipient = MailingRecipient::fromMember(reset($members));

        // display page
        $this->view->render(
            $response,
            'elements/mailing_recipient_row.html.twig',
            [
                'person'    => $recipient,
                'reachable' => $recipient->isReachable(),
                'linked'    => false
            ]
        );
        return $response;
    }

    /**
     * Mailing queue progress page
     *
     * @param int $id Mailing history id
     */
    #[Route(
        name: 'mailingQueue',
        pattern: '/mailing/queue/{id:\d+}',
        methods: ['GET']
    )]
    public function queue(Response $response, int $id): Response
    {
        if (!$this->accessControl->can('mailing:send')) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        if (
            !MailingHistory::canAccess(
                zdb: $this->zdb,
                access: $this->accessControl,
                id: $id,
                login: $this->login
            )
        ) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T("You do not have permission for requested URL.")],
                redirect_url: $this->routeparser->urlFor('slash')
            );
        }

        $queue = $this->factory->make(MailingQueue::class);

        // display page
        $this->view->render(
            $response,
            'pages/mailing_queue.html.twig',
            [
                'page_title'    => _T("Sending mailing"),
                'mailing_id'    => $id,
                'process_url'   => $this->routeparser->urlFor('mailingProcessQueue'),
                'stats'         => $queue->getStats($id),
                'mail_usage'    => $queue->getUsage(),
                'batch_delay'   => (int)$this->preferences->pref_mail_batch_delay,
                'end_links'     => array_merge(
                    [
                        [
                            'url'   => $this->routeparser->urlFor('members'),
                            'label' => _T("Back to members list")
                        ]
                    ],
                    $this->accessControl->can('mailing:history') ? [
                        [
                            'url'   => $this->routeparser->urlFor('mailings'),
                            'label' => _T("Mailings history")
                        ]
                    ] : []
                ),
                'documentation' => 'usermanual/adherents.html#e-mailing'
            ]
        );
        return $response;
    }

    /**
     * Process a batch of the mailing queue (AJAX)
     */
    #[Route(
        name: 'mailingProcessQueue',
        pattern: '/ajax/mailing/process-queue',
        methods: ['POST']
    )]
    public function processQueue(Request $request, Response $response): Response
    {
        if (!$this->accessControl->can('mailing:send')) {
            return $this->withJson(
                $response,
                ['error' => _T("You do not have permission for requested URL.")],
                403
            );
        }

        $post = $this->getPostedData($request);
        $mailing_id = isset($post['id']) && is_numeric($post['id'])
            ? (int)$post['id']
            : null;

        if (
            !$this->accessControl->can('mailing:history')
            && ($mailing_id === null || !MailingHistory::canAccess(
                zdb: $this->zdb,
                access: $this->accessControl,
                id: $mailing_id,
                login: $this->login
            ))
        ) {
            return $this->withJson(
                $response,
                ['error' => _T("You do not have permission for requested URL.")],
                403
            );
        }

        $queue = $this->factory->make(MailingQueue::class);
        $progress = $queue->processBatch($mailing_id, MailingQueue::KIND_MAILING);

        return $this->withJson($response, $progress);
    }

    /**
     * Reminders queue progress page
     */
    #[Route(
        name: 'remindersQueue',
        pattern: '/reminders/queue',
        methods: ['GET']
    )]
    public function remindersQueue(Response $response): Response
    {
        $queue = $this->factory->make(MailingQueue::class);

        // display page
        $this->view->render(
            $response,
            'pages/mailing_queue.html.twig',
            [
                'page_title'    => _T("Sending reminders"),
                'mailing_id'    => null,
                'process_url'   => $this->routeparser->urlFor('remindersProcessQueue'),
                'stats'         => $queue->getStats(mailing_id: null, kind: MailingQueue::KIND_REMINDER),
                'mail_usage'    => $queue->getUsage(),
                'batch_delay'   => (int)$this->preferences->pref_mail_batch_delay,
                'end_links'     => [
                    [
                        'url'   => $this->routeparser->urlFor('members'),
                        'label' => _T("Back to members list")
                    ],
                    [
                        'url'   => $this->routeparser->urlFor('reminders'),
                        'label' => _T("Reminders")
                    ]
                ],
                'documentation' => 'usermanual/contributions.html#reminders'
            ]
        );
        return $response;
    }

    /**
     * Process a batch of the reminders queue (AJAX)
     */
    #[Route(
        name: 'remindersProcessQueue',
        pattern: '/ajax/reminders/process-queue',
        methods: ['POST']
    )]
    public function remindersProcessQueue(Response $response): Response
    {
        $queue = $this->factory->make(MailingQueue::class);
        $progress = $queue->processBatch(only_mailing_id: null, kind: MailingQueue::KIND_REMINDER);

        return $this->withJson($response, $progress);
    }

    /**
     * Get default filter name
     */
    public function getDefaultFilterName(): string
    {
        return 'members_sendmail';
    }
}
