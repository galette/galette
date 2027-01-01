<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Events;

use Galette\Core\ObjectFactory;
use Galette\Core\Db;
use Galette\Core\GaletteMail;
use Galette\Core\History;
use Galette\Core\Links;
use Galette\Core\Login;
use Galette\Core\Logs;
use Galette\Core\Preferences;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\Texts;
use Analog\Analog;
use League\Event\ListenerRegistry;
use League\Event\ListenerSubscriber;
use Slim\Flash\Messages;
use Slim\Routing\RouteParser;
use Throwable;

/**
 * Event listener for contributions
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ContribListener implements ListenerSubscriber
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
     * Set up contribution listeners
     *
     * @param ListenerRegistry $acceptor Listener
     */
    public function subscribeListeners(ListenerRegistry $acceptor): void
    {
        $acceptor->subscribeTo(
            'contribution.add',
            function (GaletteEvent $event): void {
                $contrib = $event->getObject();
                if (!$contrib instanceof Contribution) {
                    throw new \LogicException('contribution.add event must carry a contribution');
                }
                $this->notifyOnceCommitted($contrib);
            }
        );
    }

    /**
     * Notify a contribution has been added, once nothing can be rolled back anymore
     *
     * The contribution may be stored within a larger transaction: emails and the
     * post contribution script wait for its end, and are dropped with it.
     *
     * @param Contribution $contrib Added contribution
     */
    private function notifyOnceCommitted(Contribution $contrib): void
    {
        if (!$this->zdb->inTransaction()) {
            $this->contributionAdded($contrib);
            return;
        }

        $this->zdb->afterCommit(function () use ($contrib): void {
            try {
                $this->contributionAdded($contrib);
            } catch (Throwable $e) {
                //everything is stored: whoever committed must not believe it failed
                Logs::exception($e, 'Unable to notify that contribution #' . $contrib->id . ' has been added');
            }
        });
    }

    /**
     * Contribution added listener
     *
     * @param Contribution $contrib Added contribution
     */
    public function contributionAdded(Contribution $contrib): void
    {
        Analog::log(
            '[' . static::class . '] Event contribution.add emitted for #' . $contrib->id,
            Analog::DEBUG
        );

        $this->callPostContributionScript($contrib);

        if ($contrib->sendEMail()) {
            $this->sendContribEmail($contrib);
        }
        $this->sendAdminEmail($contrib, new: true);
    }

    /**
     * Send account email to member
     *
     * @param Contribution $contrib Contribution
     */
    private function sendContribEmail(Contribution $contrib): void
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

        // Get member information
        $member_id = $contrib->member ?? throw new \LogicException('Stored contribution has no member');
        $member = $this->factory->make(Adherent::class);
        $member->load($member_id);

        //a member without email address is written to through its parents: each of them gets its own message
        $recipients = $member->getEmailRecipients();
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

        $texts = $this->factory->make(Texts::class, ['preferences' => $this->preferences, 'routeparser' => $this->routeparser]);
        $texts
            ->setMember($member)
            ->setContribution($contrib);

        $text = 'contrib';
        if (!$contrib->isFee()) {
            $text = 'donation';
        }
        $mtxt = $texts->getTexts($text, $member->language);

        $link_card = '';
        if (str_contains($mtxt->tbody, '{LINK_MEMBERCARD}')) {
            //member card link is present in mail model, let's add it
            $links = new Links($this->zdb);
            if ($hash = $links->generateNewLink(Links::TARGET_MEMBERCARD, $member_id)) {
                $link_card = $this->preferences->getURL()
                    . $this->routeparser->urlFor('directlink', ['hash' => $hash]);
            }
        }
        $texts->setMemberCardLink($link_card);

        $link_pdf = '';
        if (str_contains($mtxt->tbody, '{LINK_CONTRIBPDF}')) {
            //contribution receipt link is present in mail model, let's add it
            $links = new Links($this->zdb);
            $ltype = $contrib->isFee() ? Links::TARGET_INVOICE : Links::TARGET_RECEIPT;
            if ($hash = $links->generateNewLink($ltype, $contrib->id)) {
                $link_pdf = $this->preferences->getURL()
                    . $this->routeparser->urlFor('directlink', ['hash' => $hash]);
            }
        }
        $texts->setContribLink($link_pdf);

        foreach ($recipients as $email => $parent_id) {
            //contact details the member does not have are the ones of the parent written to
            $member->setContactParent($parent_id);
            $this->sendContribEmailTo(email: (string)$email, parent_id: $parent_id, member: $member, texts: $texts);
        }
        $member->setContactParent(parent_id: null);
    }

    /**
     * Send contribution email to an address
     *
     * @param string   $email     Email address
     * @param ?int     $parent_id Parent the address is the one of, if any
     * @param Adherent $member    Member
     * @param Texts    $texts     Texts, ready but for the member
     */
    private function sendContribEmailTo(string $email, ?int $parent_id, Adherent $member, Texts $texts): void
    {
        $texts->setMember($member);

        $mail = $this->createMail();
        $mail->setSubject($texts->getSubject());
        $mail->setRecipients([$email => $member->sname]);
        $mail->setMessage($texts->getBody());
        $sent = $mail->send();

        //a batched sending that only partly left is not a success: MAIL_PARTIAL
        //is a status of its own, and it is truthy
        if ($sent === GaletteMail::MAIL_SENT) {
            $this->history->add(
                sprintf(
                    //TRANS: first parameter is the use name, second his email address
                    _T('Email sent to user %1$s (%2$s)'),
                    $member->sname,
                    $email
                )
            );
            return;
        }

        //TRANS: first parameter is the use name, second his email address
        $txt = _T('A problem happened while sending contribution receipt to user %1$s (%2$s)');
        $this->history->add(sprintf($txt, $member->sname, $email));
        //history keeps the address; the user is not told the address of a parent that is not theirs to see
        $this->flash->addMessage(
            'warning_detected',
            sprintf($txt, $member->sname, $member->getRecipientLabel($email, $parent_id))
        );
    }

    /**
     * Send new contribution email to admin
     *
     * @param Contribution $contrib Contribution
     * @param bool         $new     New contribution or editing existing one
     */
    private function sendAdminEmail(Contribution $contrib, bool $new): void
    {
        if (
            $this->preferences->pref_mail_method == GaletteMail::METHOD_DISABLED
            || !$this->preferences->pref_bool_mailadh
            || (!$new && $contrib->member != $this->login->id)
        ) {
            return;
        }

        // Get member information
        $member_id = $contrib->member ?? throw new \LogicException('Stored contribution has no member');
        $member = $this->factory->make(Adherent::class);
        $member->load($member_id);

        $texts = $this->factory->make(Texts::class, ['preferences' => $this->preferences, 'routeparser' => $this->routeparser]);
        $texts
            ->setMember($member)
            ->setContribution($contrib);

        // Sent email to admin if pref checked
        // Get email text in database
        $text = 'newcont';
        if (!$contrib->isFee()) {
            $text = 'newdonation';
        }
        $texts->getTexts($text, $this->preferences->pref_lang);

        $mail = $this->createMail();
        $mail->setSubject($texts->getSubject());

        $recipients = [];
        foreach ($this->preferences->vpref_email_newadh as $pref_email) {
            $recipients[$pref_email] = $pref_email;
        }
        $mail->setRecipients($recipients);

        $mail->setMessage($texts->getBody());
        $sent = $mail->send();

        //several administrators may be notified at once: a partly delivered
        //message has to be reported, not counted as sent
        if ($sent === GaletteMail::MAIL_SENT) {
            $this->history->add(
                sprintf(
                    //TRANS: first parameter is member name, second his email address
                    _T('Email sent to admin for user %1$s (%2$s)'),
                    $member->sname,
                    $member->getEmail()
                )
            );
        } else {
            $txt = sprintf(
                //TRANS: first parameter is member name, second his email address
                _T('A problem happened while sending to admin notification for user %1$s (%2$s) contribution'),
                $member->sname,
                $member->getEmail()
            );
            $this->history->add($txt);
            $this->flash->addMessage(
                'warning_detected',
                $txt
            );
        }
    }

    /**
     * Call post contribution script from Preferences
     *
     * @param Contribution $contrib Added contribution
     *
     * @deprecated 2.0.0 Webhooks replace the post contribution script, removed in 2.1
     */
    private function callPostContributionScript(Contribution $contrib): void
    {
        //if an external script has been configured, we call it
        if ($this->preferences->pref_new_contrib_script) {
            Analog::log(
                'The post contribution script is deprecated and will be removed in Galette 2.1, use webhooks instead.',
                Analog::WARNING
            );
            $es = new \Galette\IO\ExternalScript($this->preferences);
            $res = $contrib->executePostScript($es);

            if ($res !== true) {
                //send admin an email with all details
                if ($this->preferences->pref_mail_method > GaletteMail::METHOD_DISABLED) {
                    $mail = $this->createMail();
                    $mail->setSubject(
                        _T("Post contribution script failed")
                    );

                    $recipients = [];
                    foreach ($this->preferences->vpref_email_newadh as $pref_email) {
                        $recipients[$pref_email] = $pref_email;
                    }
                    $mail->setRecipients($recipients);

                    $message = _T("The configured post contribution script has failed.");
                    $message .= "\n" . _T("You can find contribution information and script output below.");
                    $message .= "\n\n";
                    $message .= $res;

                    $mail->setMessage($message);
                    $sent = $mail->send();

                    if ($sent !== GaletteMail::MAIL_SENT) {
                        $txt = _T('Post contribution script has failed.');
                        $this->history->add($txt, $message);
                        $this->flash->addMessage(
                            'warning_detected',
                            $txt
                        );
                        //Mails are disabled... We log (not safe, but)...
                        Analog::log(
                            'Email to admin has not been sent. Here was the data: '
                            . "\n" . print_r($res, return: true),
                            Analog::ERROR
                        );
                    }
                } else {
                    //Mails are disabled... We log (not safe, but)...
                    Analog::log(
                        'Post contribution script has failed. Here was the data: '
                        . "\n" . print_r($res, return: true),
                        Analog::ERROR
                    );
                }
            }
        }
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
