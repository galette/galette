<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Galette\Controllers\Attributes\Route;
use Galette\Core\EmailCheck;
use Galette\Core\EmailConfirmation;
use Galette\Entity\Adherent;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

/**
 * Confirmation of members email addresses
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class EmailCheckController extends AbstractController
{
    /**
     * Ask for the code received by email
     */
    #[Route(
        name: 'emailCheck',
        pattern: '/member/{id:\d+}/email',
        methods: 'GET',
        description: 'Ask for the code sent to an email address'
    )]
    public function show(Request $request, Response $response, EmailConfirmation $confirmation, int $id): Response
    {
        $member = $this->getMember($request, $confirmation, $id);
        $email = $confirmation->getPendingEmail($member);
        if ($email === null) {
            return $this->redirectToMember($response, $id, errors: [$this->getExpiredMessage()]);
        }

        $this->view->render(
            $response,
            'pages/email_check.html.twig',
            [
                'page_title' => _T("Confirm the email address"),
                'member'     => $member,
                'email'      => $email
            ]
        );
        return $response;
    }

    /**
     * Check the code, and use the address
     */
    #[Route(
        name: 'doEmailCheck',
        pattern: '/member/{id:\d+}/email',
        methods: 'POST',
        description: 'Check the code sent to an email address'
    )]
    public function check(
        Request $request,
        Response $response,
        EmailConfirmation $confirmation,
        EmailCheck $check,
        int $id
    ): Response {
        $member = $this->getMember($request, $confirmation, $id);
        if ($confirmation->getPendingEmail($member) === null) {
            return $this->redirectToMember($response, $id, errors: [$this->getExpiredMessage()]);
        }

        $code = $this->getPostedData($request)['code'] ?? '';
        $email = $check->confirm($id, is_string($code) ? $code : '');
        if ($email === null) {
            return $this->redirect(
                response: $response,
                redirect_url: $this->routeparser->urlFor('emailCheck', ['id' => (string)$id]),
                errors: [
                    $check->isExhausted($id)
                        ? _T("Too many wrong codes. Please ask for a new one.")
                        : _T("This is not the code we have sent. Please check it.")
                ]
            );
        }

        if (!$member->storeVerifiedEmail($email)) {
            return $this->redirectToMember(
                $response,
                $id,
                errors: [_T("- This E-Mail address is already used by another member!")]
            );
        }
        return $this->redirectToMember($response, $id, successes: [_T("The email address has been confirmed.")]);
    }

    /**
     * Send a code: another one for the new address, or one for the current address
     */
    #[Route(
        name: 'sendEmailCheck',
        pattern: '/member/{id:\d+}/email/send',
        methods: 'POST',
        description: 'Send a code to confirm an email address'
    )]
    public function send(Request $request, Response $response, EmailConfirmation $confirmation, int $id): Response
    {
        $member = $this->getMember($request, $confirmation, $id);
        $pending = $confirmation->getPendingEmail($member);
        if ($pending === null && isset($this->getPostedData($request)['again'])) {
            //never send to the current address a code asked for the new one
            return $this->redirectToMember($response, $id, errors: [$this->getExpiredMessage()]);
        }
        $email = $pending ?? $member->email ?? '';
        if ($email === '' || $email === $member->email && $member->isEmailVerified()) {
            return $this->redirectToMember($response, $id);
        }

        $error = $confirmation->send($member, $email);
        if ($error !== null) {
            return $this->redirectToMember($response, $id, errors: [$error]);
        }
        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('emailCheck', ['id' => (string)$id])
        );
    }

    /**
     * Keep the current address
     */
    #[Route(
        name: 'cancelEmailCheck',
        pattern: '/member/{id:\d+}/email/cancel',
        methods: 'POST',
        description: 'Give up confirming an email address'
    )]
    public function cancel(
        Request $request,
        Response $response,
        EmailConfirmation $confirmation,
        EmailCheck $check,
        int $id
    ): Response {
        $this->getMember($request, $confirmation, $id);
        $check->cancel($id);
        return $this->redirectToMember($response, $id);
    }

    /**
     * Get the member whose address is confirmed
     *
     * @param Request           $request      PSR Request
     * @param EmailConfirmation $confirmation Email confirmation
     * @param int               $id           Member identifier
     *
     * @throws HttpNotFoundException when logged-in user cannot confirm it
     */
    private function getMember(Request $request, EmailConfirmation $confirmation, int $id): Adherent
    {
        $member = $this->factory->make(Adherent::class);
        if (!$member->load($id) || !$confirmation->isAllowed($member)) {
            throw new HttpNotFoundException($request);
        }
        return $member;
    }

    /**
     * Message when there is nothing to confirm
     */
    private function getExpiredMessage(): string
    {
        return _T("This code is no longer valid. Please start again.");
    }

    /**
     * Go back to the member card
     *
     * @param Response $response  PSR Response
     * @param int      $id        Member identifier
     * @param string[] $successes Successes to report
     * @param string[] $errors    Errors to report
     */
    private function redirectToMember(Response $response, int $id, array $successes = [], array $errors = []): Response
    {
        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('member', ['id' => (string)$id]),
            successes: $successes,
            errors: $errors
        );
    }
}
