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

/**
 * Have members confirm their email address, with a code they receive there
 *
 * Staff members are not asked for anything: they often fill in cards of people
 * who are not there. Addresses they enter are used right away, not verified.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class EmailConfirmation
{
    /** Codes one account can ask for, over a window in seconds */
    private const int MAX_SENT = 5;
    private const int SENT_WINDOW = 3600;

    /**
     * Constructor
     *
     * @param Db            $zdb         Database instance
     * @param Preferences   $preferences Preferences instance
     * @param Login         $login       Login instance
     * @param History       $history     History instance
     * @param ObjectFactory $factory     Objects factory
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Preferences $preferences,
        private readonly Login $login,
        private readonly History $history,
        private readonly ObjectFactory $factory
    ) {
    }

    /**
     * Can logged-in user confirm the address of a member: their own, or the one of their children?
     *
     * @param Adherent $member Member
     */
    public function isAllowed(Adherent $member): bool
    {
        $id = (int)$this->login->id;
        return $member->id !== null
            && $id > 0
            && $this->preferences->pref_mail_method > GaletteMail::METHOD_DISABLED
            && ($member->id === $id || $member->parent_id === $id);
    }

    /**
     * Must the new address of an edited member be confirmed before it is used?
     *
     * @param Adherent $member Member, with the new address
     */
    public function isRequired(Adherent $member): bool
    {
        return $member->isEmailChanged()
            && ($member->email ?? '') !== ''
            && $this->isAllowed($member)
            //staff members who happen to be the parent act as staff members
            && ($member->id === (int)$this->login->id || !$member->isManagedBy($this->login));
    }

    /**
     * Address waiting for its code
     *
     * @param Adherent $member Member
     */
    public function getPendingEmail(Adherent $member): ?string
    {
        return $this->isAllowed($member) ? (new EmailCheck($this->zdb))->getEmail((int)$member->id) : null;
    }

    /**
     * Send a code
     *
     * @param Adherent $member Member
     * @param string   $email  Address to confirm
     *
     * @return ?string Error message, null once the code is sent
     */
    public function send(Adherent $member, string $email): ?string
    {
        $throttle = new AuthThrottle($this->zdb, $this->preferences);
        $account = (string)$this->login->login;
        $delay = $throttle->getDelayForEvent(AuthThrottle::SCOPE_EMAIL_CHECK, $account);
        if ($delay > 0) {
            Analog::log(
                'Email confirmation throttled for `' . $account . '`, ' . $delay . ' seconds left.',
                Analog::INFO
            );
            return _T("Too many requests. Please try again later.");
        }
        $throttle->recordEvent(
            scope: AuthThrottle::SCOPE_EMAIL_CHECK,
            identifier: $account,
            attempts: self::MAX_SENT,
            window: self::SENT_WINDOW,
            lock: self::SENT_WINDOW
        );

        $check = new EmailCheck($this->zdb);
        $code = $check->start((int)$member->id, $email);

        $texts = $this->factory->make(Texts::class, ['preferences' => $this->preferences]);
        $texts
            ->setMember($member)
            ->setNoContribution()
            ->setEmailCode($code);
        $texts->getTexts('emailcheck', $member->language);

        $mail = $this->factory->make(GaletteMail::class);
        $mail->setSubject($texts->getSubject());
        $mail->setRecipients([$email => $member->sname]);
        $mail->setMessage($texts->getBody());

        if ($mail->send() !== GaletteMail::MAIL_SENT) {
            $check->cancel((int)$member->id);
            $this->history->add(_T("Code to confirm an email address could not be sent"), $member->sname);
            return _T("The code could not be sent: your email address has not been confirmed. Please try again later, or contact a staff member.");
        }

        $this->history->add(_T("Code sent to confirm an email address"), $member->sname);
        return null;
    }
}
