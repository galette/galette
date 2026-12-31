<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Analog\Analog;
use Galette\Access\Ownership;
use Galette\Controllers\Attributes\Route;
use Galette\Core\AuthThrottle;
use Galette\Core\GaletteMail;
use Galette\Core\ParentInvitations;
use Galette\Entity\Adherent;
use Galette\Entity\Texts;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

/**
 * Family of the logged in member: their children, and invitations between parents
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class FamilyController extends AbstractController
{
    /** Invitations one account can send in an hour, whatever happens to them */
    private const int MAX_SENT = 10;
    private const int SENT_WINDOW = 3600;

    /**
     * Children of the logged in member, invitations received and sent
     */
    #[Route(
        name: 'myFamily',
        pattern: '/family',
        methods: 'GET',
        description: 'Children of the logged in member, and invitations between parents'
    )]
    public function show(Request $request, Response $response, ParentInvitations $invitations): Response
    {
        $me = $this->getMe($request);
        $member = $this->factory->make(Adherent::class);
        $member->enableDep('children');
        if (!$member->load($me)) {
            throw new HttpNotFoundException($request);
        }

        $received = $invitations->getReceived($me);
        $sent = $invitations->getSent($me);
        $names = Adherent::getSNames(
            $this->zdb,
            array_merge(
                array_column($received, 'child'),
                array_column($received, 'inviter'),
                array_column($sent, 'child')
            )
        );

        $this->view->render(
            $response,
            'pages/family.html.twig',
            [
                'page_title' => _T("My family"),
                'children'   => $member->children,
                'editable'   => (new Ownership($this->zdb))->childrenIds($me, write: true),
                'can_invite' => $this->accessControl->can('member:invite-parent'),
                'can_add'    => $this->accessControl->can('member:create-child'),
                'received'   => $received,
                'sent'       => $sent,
                'names'      => $names,
                'selected_child' => (int)($request->getQueryParams()['child'] ?? 0)
            ]
        );
        return $response;
    }

    /**
     * Invite another member to become a parent of a child
     */
    #[Route(
        name: 'inviteParent',
        pattern: '/family/invite',
        methods: 'POST',
        description: 'Invite another member to become a parent of a child'
    )]
    public function invite(Request $request, Response $response, ParentInvitations $invitations): Response
    {
        $me = $this->getMe($request);
        $post = $this->getPostedData($request);
        $id = (int)filter_var($post['child'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $child = $this->factory->make(Adherent::class);
        if (
            !$this->accessControl->can('member:invite-parent')
            || !$child->load($id)
            || !(new Ownership($this->zdb))->owns($this->login, $id, write: true)
        ) {
            throw new HttpNotFoundException($request);
        }

        $email = is_string($post['email'] ?? null) ? trim($post['email']) : '';
        if (!GaletteMail::isValidEmail($email)) {
            return $this->backToFamily($response, errors: [_T("Please enter the email address of the member to invite.")]);
        }

        $throttle = new AuthThrottle($this->zdb, $this->preferences);
        $account = (string)$this->login->login;
        if ($throttle->getDelayForEvent(AuthThrottle::SCOPE_PARENT_INVITATION, $account) > 0) {
            Analog::log('Invitations to become a parent throttled for `' . $account . '`.', Analog::INFO);
            return $this->backToFamily($response, errors: [_T("Too many requests. Please try again later.")]);
        }
        $throttle->recordEvent(
            scope: AuthThrottle::SCOPE_PARENT_INVITATION,
            identifier: $account,
            attempts: self::MAX_SENT,
            window: self::SENT_WINDOW,
            lock: self::SENT_WINDOW
        );

        if ($invitations->isFull($id)) {
            return $this->backToFamily(
                $response,
                errors: [
                    sprintf(
                        //TRANS: %1$s is the name of a member
                        _T('Too many invitations are waiting for %1$s. Cancel one, or wait for an answer.'),
                        $child->sname
                    )
                ]
            );
        }

        $invited = $invitations->invite(
            child: $child,
            inviter_id: $me,
            email: $email,
            can_edit: ($post['right'] ?? '1') !== '0'
        );
        if ($invited !== null) {
            $this->tell($invited, $child);
        }
        $this->history->add(_T("Invitation to become a parent sent"), $child->sname);

        //the same answer whether a member has this address or not
        return $this->backToFamily(
            $response,
            successes: [
                sprintf(
                    //TRANS: %1$s is an email address, %2$s the name of a member
                    _T('If %1$s is the email address of a member, they are now invited to become a parent of %2$s.'),
                    $email,
                    $child->sname
                )
            ]
        );
    }

    /**
     * Accept an invitation
     */
    #[Route(
        name: 'acceptParentInvitation',
        pattern: '/family/invitation/{id:\d+}/accept',
        methods: 'POST',
        description: 'Accept to become a parent of a member'
    )]
    public function accept(Request $request, Response $response, ParentInvitations $invitations, int $id): Response
    {
        $me = $this->getMe($request);
        $child = $this->factory->make(Adherent::class);
        //the child is not one of theirs yet: only its name is read
        $child->disableAllDeps();
        if (!$invitations->accept($id, $me, $child)) {
            return $this->backToFamily($response, errors: [$this->getGoneMessage()]);
        }

        $this->history->add(_T("Invitation to become a parent accepted"), $child->sname);
        return $this->backToFamily(
            $response,
            //TRANS: %1$s is the name of a member
            successes: [sprintf(_T('You are now a parent of %1$s.'), $child->sname)]
        );
    }

    /**
     * Refuse an invitation
     */
    #[Route(
        name: 'refuseParentInvitation',
        pattern: '/family/invitation/{id:\d+}/refuse',
        methods: 'POST',
        description: 'Refuse to become a parent of a member'
    )]
    public function refuse(Request $request, Response $response, ParentInvitations $invitations, int $id): Response
    {
        if (!$invitations->refuse($id, $this->getMe($request))) {
            return $this->backToFamily($response, errors: [$this->getGoneMessage()]);
        }
        return $this->backToFamily($response, successes: [_T("The invitation has been refused.")]);
    }

    /**
     * Cancel an invitation the logged in member has sent
     */
    #[Route(
        name: 'cancelParentInvitation',
        pattern: '/family/invitation/{id:\d+}/cancel',
        methods: 'POST',
        description: 'Cancel an invitation to become a parent of a child'
    )]
    public function cancel(Request $request, Response $response, ParentInvitations $invitations, int $id): Response
    {
        if (!$invitations->cancel($id, $this->getMe($request))) {
            return $this->backToFamily($response, errors: [$this->getGoneMessage()]);
        }
        return $this->backToFamily($response, successes: [_T("The invitation has been cancelled.")]);
    }

    /**
     * Get the identifier of the logged in member
     *
     * @param Request $request PSR Request
     *
     * @throws HttpNotFoundException for the super administrator, who is not a member
     */
    private function getMe(Request $request): int
    {
        if ($this->login->isSuperAdmin() || (int)$this->login->id === 0) {
            throw new HttpNotFoundException($request);
        }
        return (int)$this->login->id;
    }

    /**
     * Tell a member they are invited; the invitation waits for them even when the email cannot be sent
     *
     * @param int      $invited_id Identifier of the invited member
     * @param Adherent $child      Child
     */
    private function tell(int $invited_id, Adherent $child): void
    {
        if ($this->preferences->pref_mail_method == GaletteMail::METHOD_DISABLED) {
            return;
        }
        $invited = $this->factory->make(Adherent::class);
        $invited->disableAllDeps();
        if (!$invited->load($invited_id) || !GaletteMail::isValidEmail((string)$invited->email)) {
            return;
        }
        $inviter = $this->factory->make(Adherent::class);
        $inviter->disableAllDeps();
        $inviter->load((int)$this->login->id);

        $texts = $this->factory->make(Texts::class, ['preferences' => $this->preferences]);
        $texts
            ->setMember($invited)
            ->setNoContribution()
            ->setParentInvitation($inviter->sname, $child->sname);
        $texts->getTexts('parentinvite', $invited->language);

        $mail = $this->factory->make(GaletteMail::class);
        $mail->setSubject($texts->getSubject());
        $mail->setRecipients([$invited->email => $invited->sname]);
        $mail->setMessage($texts->getBody());
        if ($mail->send() !== GaletteMail::MAIL_SENT) {
            $this->history->add(_T("Invitation to become a parent could not be sent by email"), $child->sname);
        }
    }

    /**
     * Message when an invitation is not there anymore
     */
    private function getGoneMessage(): string
    {
        return _T("This invitation is no longer valid.");
    }

    /**
     * Go back to the family page
     *
     * @param Response $response  PSR Response
     * @param string[] $successes Successes to report
     * @param string[] $errors    Errors to report
     */
    private function backToFamily(Response $response, array $successes = [], array $errors = []): Response
    {
        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('myFamily'),
            successes: $successes,
            errors: $errors
        );
    }
}
