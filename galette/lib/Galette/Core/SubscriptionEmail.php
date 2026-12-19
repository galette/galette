<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;
use Galette\Entity\Adherent;
use Galette\Entity\Texts;
use Galette\Util\Password as PasswordUtil;
use RKA\Session;

use function Safe\preg_replace;

/**
 * Have visitors confirm their email address before they register
 *
 * There is no member yet: everything is kept in session, and nothing is stored
 * until the address is confirmed.
 *
 * Nothing displayed tells whether an address is the one of a member: the mail
 * sent there does, and only its owner reads it.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class SubscriptionEmail
{
    /** Codes sent to one address, over a window in seconds */
    private const int MAX_SENT = 5;
    private const int SENT_WINDOW = 3600;

    /**
     * Constructor
     *
     * @param Db            $zdb         Database instance
     * @param Preferences   $preferences Preferences instance
     * @param Session       $session     Session
     * @param I18n          $i18n        I18n instance
     * @param History       $history     History instance
     * @param ObjectFactory $factory     Objects factory
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Preferences $preferences,
        private readonly Session $session,
        private readonly I18n $i18n,
        private readonly History $history,
        private readonly ObjectFactory $factory
    ) {
    }

    /**
     * Must the address be confirmed? Only if a code can be sent to a visitor
     */
    public function isRequired(): bool
    {
        return $this->preferences->pref_mail_method > GaletteMail::METHOD_DISABLED
            && !Galette::isDemo()
            && GaletteMail::canBuildLinks($this->preferences);
    }

    /**
     * Address waiting for its code
     */
    public function getPending(): ?string
    {
        $kept = $this->read();
        return $kept === null || $kept['confirmed'] || $kept['date'] < time() - EmailCheck::VALIDITY
            ? null
            : $kept['email'];
    }

    /**
     * Address the visitor has confirmed
     */
    public function getConfirmed(): ?string
    {
        $kept = $this->read();
        return $kept !== null && $kept['confirmed'] ? $kept['email'] : null;
    }

    /**
     * Send a code, or tell the owner of the address they already have an account
     *
     * @param string $email Address to confirm
     *
     * @return ?string Error message, null once the mail is sent
     */
    public function send(string $email): ?string
    {
        $throttle = new AuthThrottle($this->zdb, $this->preferences);
        //a login cannot contain @: this is not the counter of an account
        $identifier = mb_strtolower($email);
        $delay = max(
            $throttle->getSubscribeDelay(),
            $throttle->getDelayForEvent(AuthThrottle::SCOPE_EMAIL_CHECK, $identifier)
        );
        if ($delay > 0) {
            $this->history->add(_T("Self registration throttled"));
            Analog::log('Self subscription throttled, ' . $delay . ' seconds left.', Analog::INFO);
            return _T("Too many requests. Please try again later.");
        }
        $throttle->recordSubscribe();
        $throttle->recordEvent(
            scope: AuthThrottle::SCOPE_EMAIL_CHECK,
            identifier: $identifier,
            attempts: self::MAX_SENT,
            window: self::SENT_WINDOW,
            lock: self::SENT_WINDOW
        );

        $code = EmailCheck::generateCode();
        $member = $this->factory->make(Adherent::class);
        $known = $member->loadFromLoginOrMail($email);

        $texts = $this->factory->make(Texts::class, ['preferences' => $this->preferences]);
        //for a visitor, the member is empty: every variable needs a value
        $texts->setMember($member)->setNoContribution();
        if ($known) {
            $texts->getTexts('emailknown', $member->language);
        } else {
            $texts->setEmailCode($code);
            $texts->getTexts('emailsubscribe', $this->i18n->getID());
        }

        $mail = $this->factory->make(GaletteMail::class);
        $mail->setSubject($texts->getSubject());
        $mail->setRecipients([$email => $known ? $member->sname : $email]);
        $mail->setMessage($texts->getBody());

        $this->reset();
        if ($mail->send() !== GaletteMail::MAIL_SENT) {
            $this->history->add(_T("Code to confirm an email address could not be sent"));
            return _T("The code could not be sent. Please try again later, or contact a staff member.");
        }

        //for a known address as well: this code has not been sent, no answer is accepted
        $this->write(['email' => $email, 'code' => PasswordUtil::hash($code), 'known' => $known]);
        return null;
    }

    /**
     * Check the code the visitor enters
     *
     * @param string $code Entered code
     */
    public function confirm(string $code): bool
    {
        $kept = $this->read();
        if ($kept === null || $this->getPending() === null || $this->isExhausted()) {
            return false;
        }

        ++$kept['attempts'];
        //codes are often pasted with spaces
        $kept['confirmed'] = password_verify(preg_replace('/\s+/', '', $code), $kept['code']) && !$kept['known'];
        $this->write($kept);
        return $kept['confirmed'];
    }

    /**
     * Has the code been tried too many times?
     */
    public function isExhausted(): bool
    {
        return ($this->read()['attempts'] ?? 0) >= EmailCheck::MAX_ATTEMPTS;
    }

    /**
     * Forget the address
     */
    public function reset(): void
    {
        unset($this->session->subscription_email);
    }

    /**
     * Read what is kept in session
     *
     * @return ?array{email: string, code: string, known: bool, attempts: int, date: int, confirmed: bool}
     */
    private function read(): ?array
    {
        return $this->session->subscription_email ?? null;
    }

    /**
     * Keep in session
     *
     * @param array{email: string, code: string, known: bool, attempts?: int, date?: int, confirmed?: bool} $values Values
     */
    private function write(array $values): void
    {
        $this->session->subscription_email = $values + ['attempts' => 0, 'date' => time(), 'confirmed' => false];
    }
}
