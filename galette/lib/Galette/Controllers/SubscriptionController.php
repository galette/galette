<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Galette\Controllers\Attributes\Route;
use Galette\Core\GaletteMail;
use Galette\Core\Gaptcha;
use Galette\Core\SubscriptionEmail;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

/**
 * Confirmation of the email address, before registering online
 *
 * Every step is displayed on the self subscription page.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class SubscriptionController extends AbstractController
{
    /**
     * Send a code to the address the visitor enters, or another one to the same address
     */
    #[Route(
        name: 'sendSubscribeCode',
        pattern: '/subscribe/email',
        methods: 'POST',
        description: 'Send a code to the email address of a visitor who registers',
        requiresAuth: false
    )]
    public function send(Request $request, Response $response, SubscriptionEmail $confirmation): Response
    {
        if (!$this->isOpen($confirmation)) {
            return $this->backToSubscription($response);
        }

        $post = $this->getPostedData($request);
        if (isset($post['again'])) {
            $email = $confirmation->getPending();
            if ($email === null) {
                return $this->backToSubscription($response, [$this->getExpiredMessage()]);
            }
        } else {
            $email = is_string($post['email'] ?? null) ? trim(strip_tags($post['email'])) : '';
            $errors = $this->check($email, $post['gaptcha'] ?? null);
            if ($errors !== []) {
                $this->keepFormValues('subscribe_email', ['email' => $email]);
                return $this->backToSubscription($response, $errors);
            }
        }

        $error = $confirmation->send($email);
        return $this->backToSubscription($response, $error === null ? [] : [$error]);
    }

    /**
     * Check the code the visitor enters
     */
    #[Route(
        name: 'checkSubscribeCode',
        pattern: '/subscribe/code',
        methods: 'POST',
        description: 'Check the code sent to a visitor who registers',
        requiresAuth: false
    )]
    public function confirm(Request $request, Response $response, SubscriptionEmail $confirmation): Response
    {
        if (!$this->isOpen($confirmation) || $confirmation->getConfirmed() !== null) {
            return $this->backToSubscription($response);
        }
        if ($confirmation->getPending() === null) {
            return $this->backToSubscription($response, [$this->getExpiredMessage()]);
        }

        $code = $this->getPostedData($request)['code'] ?? '';
        if ($confirmation->confirm(is_string($code) ? $code : '')) {
            return $this->backToSubscription($response);
        }
        return $this->backToSubscription($response, [
            $confirmation->isExhausted()
                ? _T("Too many wrong codes. Please ask for a new one.")
                : _T("This is not the code we have sent. Please check it.")
        ]);
    }

    /**
     * Start again with another address
     */
    #[Route(
        name: 'changeSubscribeEmail',
        pattern: '/subscribe/email/change',
        methods: 'POST',
        description: 'Register with another email address',
        requiresAuth: false
    )]
    public function change(Response $response, SubscriptionEmail $confirmation): Response
    {
        $confirmation->reset();
        return $this->backToSubscription($response);
    }

    /**
     * Is there an address to confirm here?
     *
     * @param SubscriptionEmail $confirmation Address confirmation
     */
    private function isOpen(SubscriptionEmail $confirmation): bool
    {
        return $this->preferences->pref_bool_selfsubscribe
            && !$this->login->isLogged()
            && $confirmation->isRequired();
    }

    /**
     * Check the address and the captcha
     *
     * @param string $email   Entered address
     * @param mixed  $gaptcha Entered captcha
     *
     * @return string[] Errors
     */
    private function check(string $email, mixed $gaptcha): array
    {
        $errors = [];
        if (!GaletteMail::isValidEmail($email)) {
            $errors[] = _T("- Non-valid E-Mail address!");
        }
        $expected = $this->session->gaptcha ?? null;
        //an answer is only valid once, the form asks another question
        $this->session->gaptcha = null;
        if (!is_numeric($gaptcha) || !$expected instanceof Gaptcha || !$expected->check((int)$gaptcha)) {
            $errors[] = _T('Invalid captcha');
        }
        return $errors;
    }

    /**
     * Message when there is nothing to confirm
     */
    private function getExpiredMessage(): string
    {
        return _T("This code is no longer valid. Please start again.");
    }

    /**
     * Display the current step
     *
     * @param Response $response PSR Response
     * @param string[] $errors   Errors to report
     */
    private function backToSubscription(Response $response, array $errors = []): Response
    {
        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('subscribe'),
            errors: $errors
        );
    }
}
