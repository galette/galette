<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Events;

use Galette\Core\Db;
use Galette\Core\ObjectFactory;
use Galette\Core\GaletteMail;
use Galette\Core\History;
use Galette\Core\Login;
use Galette\Core\Password;
use Galette\Core\Preferences;
use Galette\Entity\Adherent;
use Galette\Entity\Texts;
use Analog\Analog;
use League\Event\ListenerRegistry;
use League\Event\ListenerSubscriber;
use Slim\Flash\Messages;
use Slim\Routing\RouteParser;

/**
 * Event listener for members
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MemberListener implements ListenerSubscriber
{
    /**
     * Constructor
     *
     * @param Preferences   $preferences Preferences instance
     * @param RouteParser   $routeparser RouteParser instance
     * @param History       $history     History instance
     * @param Messages      $flash       Messages instance
     * @param Login         $login       Login instance
     * @param Db            $zdb         Db instance
     * @param ObjectFactory $factory     Objects factory
     */
    public function __construct(
        private readonly Preferences $preferences,
        private readonly RouteParser $routeparser,
        private readonly History $history,
        private readonly Messages $flash,
        private readonly Login $login,
        private readonly Db $zdb,
        private readonly ObjectFactory $factory
    ) {
    }

    /**
     * Set up member listeners
     *
     * @param ListenerRegistry $acceptor Listener
     */
    public function subscribeListeners(ListenerRegistry $acceptor): void
    {
        $acceptor->subscribeTo(
            'member.add',
            function (GaletteEvent $event): void {
                $member = $event->getObject();
                if (!$member instanceof Adherent) {
                    throw new \LogicException('member.add event must carry a member');
                }
                $this->memberAdded($member);
            }
        );

        $acceptor->subscribeTo(
            'member.edit',
            function (GaletteEvent $event): void {
                $member = $event->getObject();
                if (!$member instanceof Adherent) {
                    throw new \LogicException('member.edit event must carry a member');
                }
                $this->memberEdited($member);
            }
        );
    }

    /**
     * Member added listener
     *
     * @param Adherent $member Added member
     */
    public function memberAdded(Adherent $member): void
    {
        Analog::log(
            '[' . static::class . '] Event member.add emitted for ' . $member->sfullname,
            Analog::DEBUG
        );

        if ($member->sendEMail()) {
            $this->sendMemberEmail($member, new: true);
        }

        $homonyms = $this->preferences->pref_bool_dedup_check
            ? $member->findHomonyms(any_scope: true)['members']
            : [];
        if ($homonyms !== []) {
            //confirmed from the member form, or stored without asking (self registrations, children): keep track
            $this->history->add(
                sprintf(
                    //TRANS: %1$s is a list of members identifiers
                    _T('Members with the same name: %1$s'),
                    implode(', ', array_map(static fn(array $homonym): string => '#' . $homonym['id'], $homonyms))
                ),
                $member->sname
            );
        }

        $this->sendAdminEmail($member, new: true, homonyms: $homonyms);
    }

    /**
     * Member edited listener
     *
     * @param Adherent $member Added member
     */
    public function memberEdited(Adherent $member): void
    {
        Analog::log(
            '[' . static::class . '] Event member.edit emitted for ' . $member->sfullname,
            Analog::DEBUG
        );

        if ($member->sendEMail()) {
            $this->sendMemberEmail($member, new: false);
        }

        $this->warnFormerEmail($member);

        $this->sendAdminEmail($member, new: false);
    }

    /**
     * Tell the former address it has been replaced: the only sign of a stolen account for its owner
     *
     * @param Adherent $member Member
     */
    private function warnFormerEmail(Adherent $member): void
    {
        $former = $member->getFormerEmail();
        if (
            !GaletteMail::isValidEmail($former)
            || $this->preferences->pref_mail_method == GaletteMail::METHOD_DISABLED
        ) {
            return;
        }

        $texts = $this->factory->make(Texts::class, ['preferences' => $this->preferences, 'routeparser' => $this->routeparser]);
        $texts->setMember($member)->setNoContribution();
        $texts->getTexts('emailchanged', $member->language);

        $mail = $this->createMail();
        $mail->setSubject($texts->getSubject());
        $mail->setRecipients([$former => $member->sname]);
        $mail->setMessage($texts->getBody());
        $sent = $mail->send() === GaletteMail::MAIL_SENT;

        $this->history->add(
            $sent
                ? _T("Former email address told about its replacement")
                : _T("Former email address could not be told about its replacement"),
            $member->sname
        );
    }

    /**
     * Send account email to member
     *
     * @param Adherent $member Member
     * @param bool     $new    New member or editing existing one
     */
    private function sendMemberEmail(Adherent $member, bool $new): void
    {
        if ($this->preferences->pref_mail_method == GaletteMail::METHOD_DISABLED) {
            //if email has been disabled in the preferences, we should not be here ;
            //we do not throw an error, just a simple warning that will be show later
            $msg = _T("You asked Galette to send a confirmation email to the member, but email has been disabled in the preferences.");
            $this->flash->addMessage(
                'warning_detected',
                $msg
            );
            return;
        }

        //a member without email address is written to through its parents: each of them gets its own message.
        //A new account comes with a link to set its password: only for parents that can change the member
        $recipients = $member->getEmailRecipients(editors: $new);
        if ($recipients === [] && !$member->self_adh) {
            $this->flash->addMessage(
                'error_detected',
                _T("- You can't send a confirmation by email if the member hasn't got an address!")
            );
            return;
        }
        if ($recipients === []) {
            $recipients = ['' => null];
        }

        // Get email text in database
        $texts = $this->factory->make(Texts::class, ['preferences' => $this->preferences, 'routeparser' => $this->routeparser]);

        $texts->setMember($member)->setNoContribution();

        if ($new) {
            $password = new Password($this->zdb);
            $res = $password->generateNewPassword($member->id ?? throw new \LogicException('Stored member has no identifier'));
            if ($res === true) {
                $texts
                    ->setLinkValidity()
                    ->setChangePasswordURI($password);
            } else {
                $str = str_replace(
                    '%s',
                    $member->sfullname,
                    _T("An error occurred storing temporary password for %s. Please inform an admin.")
                );
                $this->history->add($str);
                $this->flash->addMessage(
                    'error_detected',
                    $str
                );
            }
        }

        $mlang = $member->language;
        $texts->getTexts(
            (($new) ? 'sub' : 'accountedited'),
            $mlang
        );

        foreach ($recipients as $email => $parent_id) {
            //contact details the member does not have are the ones of the parent written to
            $member->setContactParent($parent_id);
            $this->sendMemberEmailTo(email: (string)$email, parent_id: $parent_id, member: $member, texts: $texts, new: $new);
        }
        $member->setContactParent(parent_id: null);
    }

    /**
     * Send account email to an address
     *
     * @param string   $email     Email address
     * @param ?int     $parent_id Parent the address is the one of, if any
     * @param Adherent $member    Member
     * @param Texts    $texts     Texts, ready but for the member
     * @param bool     $new       New member or editing existing one
     */
    private function sendMemberEmailTo(string $email, ?int $parent_id, Adherent $member, Texts $texts, bool $new): void
    {
        //history keeps the address; the user is not told the address of a parent that is not theirs to see
        $shown = $member->getRecipientLabel($email, $parent_id);

        $texts->setMember($member);

        $mail = $this->createMail();
        $mail->setSubject($texts->getSubject());
        $mail->setRecipients([$email => $member->sname]);
        $mail->setMessage($texts->getBody());
        $sent = $mail->send();

        if ($sent == GaletteMail::MAIL_SENT) {
            $msg = ($new)
                ? _T("New account email sent to '%s'.") : _T("Account modification email sent to '%s'.");
            $this->history->add(str_replace('%s', $member->sname . ' (' . $email . ')', $msg));
            $this->flash->addMessage(
                'success_detected',
                str_replace('%s', $member->sname . ' (' . $shown . ')', $msg)
            );
            return;
        }

        $str = _T("A problem happened while sending account email to '%s'");
        $this->history->add(str_replace('%s', $member->sname . ' (' . $email . ')', $str));
        $this->flash->addMessage(
            'warning_detected',
            str_replace('%s', $member->sname . ' (' . $shown . ')', $str)
        );
    }

    /**
     * Send account email to admin
     *
     * @param Adherent                                                                    $member   Member
     * @param bool                                                                        $new      New member or editing existing one
     * @param list<array{id: int, name: string, birthdate: string, same_birthdate: bool}> $homonyms Members with the same name
     */
    private function sendAdminEmail(Adherent $member, bool $new, array $homonyms = []): void
    {
        if (
            $this->preferences->pref_mail_method == GaletteMail::METHOD_DISABLED
            || !$this->preferences->pref_bool_mailadh
            || (!$new && $member->id != $this->login->id)
        ) {
            return;
        }


        $texts = $this->factory->make(Texts::class, ['preferences' => $this->preferences, 'routeparser' => $this->routeparser]);
        $texts->setMember($member)->setNoContribution();

        if ($new) {
            $txt_id = ($member->self_adh ? 'newselfadh' : 'newadh');
        } else {
            $txt_id = 'admaccountedited';
        }

        $mlang = $this->preferences->pref_lang;
        $texts->getTexts(
            $txt_id,
            $mlang
        );

        $mail = $this->createMail();
        $mail->setSubject($texts->getSubject());
        $recipients = [];
        foreach ($this->preferences->vpref_email_newadh as $pref_email) {
            $recipients[$pref_email] = $pref_email;
        }
        $mail->setRecipients($recipients);
        $mail->setMessage($texts->getBody() . $this->getHomonymsNotice($homonyms));
        $sent = $mail->send();

        if ($sent == GaletteMail::MAIL_SENT) {
            $msg = $new
                ? str_replace(
                    '%s',
                    $member->sname . ' (' . $member->email . ')',
                    _T("New account email sent to admin for '%s'.")
                ) : _T("Account modification email sent to admin.");

            $this->history->add($msg);
            $this->flash->addMessage(
                'success_detected',
                $msg
            );
        } else {
            $msg = $new
                ? str_replace(
                    '%s',
                    $member->sname . ' (' . $member->email . ')',
                    _T("A problem happened while sending email to admin for account '%s'.")
                ) : _T("A problem happened while sending account email to admin");

            $this->history->add($msg);
            $this->flash->addMessage(
                'warning_detected',
                $msg
            );
        }
    }

    /**
     * Members with the same name, as text to append to an email
     *
     * @param list<array{id: int, name: string, birthdate: string, same_birthdate: bool}> $homonyms Members with the same name
     */
    private function getHomonymsNotice(array $homonyms): string
    {
        if ($homonyms === []) {
            return '';
        }

        $notice = "\n\n" . _T('Members with the same name already exist') . "\n";
        foreach ($homonyms as $homonym) {
            $notice .= "\n- " . $homonym['name'];
            if ($homonym['birthdate'] !== '') {
                $notice .= ' (' . _T('Birth date:') . ' ' . $homonym['birthdate'] . ')';
            }
            $notice .= ' ' . $this->preferences->getURL()
                . $this->routeparser->urlFor('member', ['id' => (string)$homonym['id']]);
        }
        return $notice;
    }

    /**
     * Create the email to send
     * Extracted as a seam so tests can inject a mail that does not
     * actually send anything.
     */
    protected function createMail(): GaletteMail
    {
        return $this->factory->make(GaletteMail::class);
    }
}
